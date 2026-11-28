<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Documented, append-only corrections to existing driver-pay rate amounts.
 * The original approved vehicle-class record, invoices and payroll stay unchanged.
 */
final class PayrollHistoricalRates
{
    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM payroll_historical_rate_corrections LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }

    private static function requireSchema(PDO $pdo):void
    {
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'ابتدا میگریشن ۰۱۷۶ اصلاح تاریخچه نرخ حقوق را اجرا کنید.','PAYROLL_HISTORICAL_RATE_SCHEMA_REQUIRED');
        try{$pdo->query('SELECT token_hash FROM payroll_remediation_previews LIMIT 0');}
        catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)===1146)
                throw new AuthException(503,'ابتدا میگریشن ۰۱۷۵ پیش‌نمایش اصلاح حقوق را اجرا کنید.','PAYROLL_REMEDIATION_PREVIEW_SCHEMA_REQUIRED');
            throw $e;
        }
    }

    /** Apply only the latest correction whose original evidence still matches. */
    public static function overlay(PDO $pdo,int $agency,array $rows):array
    {
        if(!$rows||!self::schemaReady($pdo))return $rows;
        $q=$pdo->prepare('SELECT c.* FROM payroll_historical_rate_corrections c
            JOIN (SELECT rate_period_id,MAX(id) id FROM payroll_historical_rate_corrections
                  WHERE agency_id=? GROUP BY rate_period_id) latest ON latest.id=c.id
            WHERE c.agency_id=?');
        $q->execute([$agency,$agency]);$byId=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $c)$byId[(int)$c['rate_period_id']]=$c;
        foreach($rows as &$row){
            $row['original_old_monthly_irr']=(string)$row['old_monthly_irr'];
            $row['original_new_monthly_irr']=(string)$row['new_monthly_irr'];
            $row['correction_id']=null;
            $c=$byId[(int)$row['id']]??null;
            if(!$c||(int)$c['driver_id']!==(int)$row['rate_driver_id']||
                (int)$c['service_id']!==(int)$row['service_id']||(int)$c['student_id']!==(int)$row['subject_id']||
                $c['original_effective_date']!==$row['effective_date']||
                (string)$c['original_old_monthly_irr']!==$row['original_old_monthly_irr']||
                (string)$c['original_new_monthly_irr']!==$row['original_new_monthly_irr'])continue;
            $row['old_monthly_irr']=(string)$c['corrected_old_monthly_irr'];
            $row['new_monthly_irr']=(string)$c['corrected_new_monthly_irr'];
            $row['correction_id']=(int)$c['id'];
        }
        unset($row);
        return $rows;
    }

    public static function history(PDO $pdo,int $agency,int $service,int $driver,int $student):array
    {
        if(!VehicleClassSchema::exists($pdo))return [];
        $q=$pdo->prepare("SELECT rp.id,rp.subject_id,rp.service_id,rp.effective_date,
            rp.old_monthly_irr,rp.new_monthly_irr,ch.driver_id AS rate_driver_id
            FROM vehicle_class_rate_periods rp JOIN vehicle_class_changes ch ON ch.id=rp.change_id
                AND ch.agency_id=rp.agency_id AND ch.update_driver_pay=1
            WHERE rp.agency_id=? AND rp.subject_type='driver_pay' AND rp.service_id=?
                AND ch.driver_id=? AND rp.subject_id=? ORDER BY rp.effective_date,rp.id");
        $q->execute([$agency,$service,$driver,$student]);
        return self::overlay($pdo,$agency,$q->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function scope(int $user,int $agency,array $request):array
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'finance.manage');
        Authorization::requirePermission($user,'services.manage');
        $ids=[];
        foreach(['serviceId','driverId','studentId'] as $key){
            $ids[$key]=filter_var($request[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($ids[$key]===false)throw new AuthException(422,'شناسه اصلاح نرخ نامعتبر است.','INVALID_HISTORICAL_RATE_CORRECTION');
        }
        $from=$request['from']??null;$to=$request['to']??null;
        $reason=$request['startReason']??null;
        if(($request['reasonCode']??null)!=='INVALID_HISTORIC_DRIVER_RATE'||
            !is_string($from)||!is_string($to)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from)||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$to)||!OperationsService::validDate($from)||
            !OperationsService::validDate($to)||$from>$to||!is_string($reason)||trim($reason)===''||mb_strlen(trim($reason))>500)
            throw new AuthException(422,'دوره و علت مستند اصلاح نرخ را تکمیل کنید.','INVALID_HISTORICAL_RATE_CORRECTION');
        return $ids+['from'=>$from,'to'=>$to,'reason'=>trim($reason)];
    }

    private static function normalize(array $history,mixed $proposed):array
    {
        if(!$history||count($history)>100||!is_array($proposed)||!array_is_list($proposed)||count($history)!==count($proposed))
            throw new AuthException(422,'تمام دوره‌های نرخ این دانش‌آموز باید بررسی شوند.','INVALID_HISTORICAL_RATE_CORRECTION');
        $byId=[];
        foreach($proposed as $row){
            if(!is_array($row))throw new AuthException(422,'ردیف نرخ نامعتبر است.','INVALID_HISTORICAL_RATE_CORRECTION');
            $id=filter_var($row['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $old=filter_var($row['oldMonthlyIrr']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>999999999999]]);
            $new=filter_var($row['newMonthlyIrr']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>999999999999]]);
            if($id===false||$old===false||$new===false||isset($byId[$id]))
                throw new AuthException(422,'مبلغ صحیح ریالی و شناسه یکتا الزامی است.','INVALID_HISTORICAL_RATE_CORRECTION');
            $byId[$id]=['id'=>$id,'oldMonthlyIrr'=>$old,'newMonthlyIrr'=>$new];
        }
        $normalized=[];$previous=null;$changed=false;
        foreach($history as $row){
            $id=(int)$row['id'];$rate=$byId[$id]??null;
            if(!$rate||($previous!==null&&$rate['oldMonthlyIrr']!==$previous))
                throw new AuthException(422,'نرخ قبل هر دوره باید با نرخ بعد دوره قبلی یکسان باشد.','DISCONTINUOUS_HISTORICAL_RATE_CORRECTION');
            $previous=$rate['newMonthlyIrr'];
            $changed=$changed||(int)$row['old_monthly_irr']!==$rate['oldMonthlyIrr']||(int)$row['new_monthly_irr']!==$rate['newMonthlyIrr'];
            $normalized[]=$rate;
        }
        if(!$changed)throw new AuthException(422,'هیچ مبلغی اصلاح نشده است.','INVALID_HISTORICAL_RATE_CORRECTION');
        return $normalized;
    }

    private static function build(int $user,int $agency,array $request,array $scope):array
    {
        $base=PayrollDiscrepancyWizard::plan($user,$agency,[
            'serviceId'=>$scope['serviceId'],'driverId'=>$scope['driverId'],
            'reasonCode'=>'INVALID_HISTORIC_DRIVER_RATE','from'=>$scope['from'],'to'=>$scope['to']],false);
        if($base['resolved']||!in_array($scope['studentId'],array_map('intval',array_column($base['students'],'id')),true))
            throw new AuthException(409,'مغایرت نرخ دیگر فعال نیست.','STALE_PAYROLL_REMEDIATION');
        $history=self::history(Connection::get(),$agency,$scope['serviceId'],$scope['driverId'],$scope['studentId']);
        $rates=self::normalize($history,$request['rates']??null);
        $financial=OperationsService::previewHistoricalRateCorrection($user,$agency,$scope['from'],$scope['to'],
            $scope['serviceId'],$scope['studentId'],$scope['driverId'],$rates);
        if(in_array('INVALID_HISTORIC_DRIVER_RATE',$financial['targetBlockingReasonCodes']??[],true))
            throw new AuthException(422,'تاریخچه نرخ پیشنهادی همچنان نامعتبر است.','INVALID_HISTORICAL_RATE_CORRECTION');
        $hash=hash('sha256',json_encode(['historical-rate-v1',$user,$agency,$scope,$base['group'],$base['service'],
            $base['students'],$history,$rates,$financial],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        return ['resolved'=>false,'rates'=>$rates,'history'=>$history,'driverPeriodEstimate'=>$financial,
            'financialImpactVerified'=>$financial['verified'],'evidenceHash'=>$hash,'requiresUserConfirmation'=>true,
            'changesDocumentsAutomatically'=>false];
    }

    public static function preview(int $user,int $agency,array $request):array
    {
        $scope=self::scope($user,$agency,$request);$pdo=Connection::get();self::requireSchema($pdo);
        $plan=self::build($user,$agency,$request,$scope);
        $token=bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
            ->execute([hash('sha256',$token),$agency,$user,$plan['evidenceHash']]);
        $plan['previewVersion']=$token;$plan['previewTtlSeconds']=600;
        return $plan;
    }

    public static function apply(int $user,int $agency,array $request):array
    {
        $scope=self::scope($user,$agency,$request);$token=$request['previewVersion']??null;
        if(($request['confirmed']??false)!==true||!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))
            throw new AuthException(422,'تأیید و پیش‌نمایش معتبر الزامی است.','INVALID_REMEDIATION_CONFIRMATION');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$request,$scope,$token):array{
            self::requireSchema($pdo);
            $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');$q->execute([$agency]);$q->fetchColumn();
            foreach(['services'=>'serviceId','students'=>'studentId'] as $table=>$field){
                $q=$pdo->prepare('SELECT id FROM '.$table.' WHERE agency_id=? AND id=? FOR UPDATE');
                $q->execute([$agency,$scope[$field]]);
                if(!$q->fetchColumn())throw new AuthException(404,'رکورد اصلاح پیدا نشد.','NOT_FOUND');
            }
            $q=$pdo->prepare('SELECT rp.id FROM vehicle_class_rate_periods rp JOIN vehicle_class_changes ch ON ch.id=rp.change_id AND ch.agency_id=rp.agency_id
                WHERE rp.agency_id=? AND rp.service_id=? AND rp.subject_id=? AND rp.subject_type="driver_pay" AND ch.driver_id=?
                ORDER BY rp.id FOR UPDATE');
            $q->execute([$agency,$scope['serviceId'],$scope['studentId'],$scope['driverId']]);$q->fetchAll(PDO::FETCH_COLUMN);
            $q=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL FOR UPDATE');
            $tokenHash=hash('sha256',$token);$q->execute([$tokenHash,$agency,$user]);$hash=$q->fetchColumn();
            if($hash===false)throw new AuthException(409,'پیش‌نمایش منقضی یا مصرف شده است.','EXPIRED_PAYROLL_REMEDIATION');
            $plan=self::build($user,$agency,$request,$scope);
            if(!hash_equals($plan['evidenceHash'],(string)$hash))
                throw new AuthException(409,'شواهد پیش‌نمایش تغییر کرده است.','STALE_PAYROLL_REMEDIATION');
            $insert=$pdo->prepare('INSERT INTO payroll_historical_rate_corrections
                (agency_id,rate_period_id,driver_id,service_id,student_id,original_effective_date,
                 original_old_monthly_irr,original_new_monthly_irr,previous_old_monthly_irr,previous_new_monthly_irr,
                 corrected_old_monthly_irr,corrected_new_monthly_irr,reason,actor_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach($plan['history'] as $i=>$row){
                $rate=$plan['rates'][$i];
                if((int)$row['old_monthly_irr']===$rate['oldMonthlyIrr']&&(int)$row['new_monthly_irr']===$rate['newMonthlyIrr'])continue;
                $insert->execute([$agency,(int)$row['id'],$scope['driverId'],$scope['serviceId'],$scope['studentId'],
                    $row['effective_date'],$row['original_old_monthly_irr']??$row['old_monthly_irr'],
                    $row['original_new_monthly_irr']??$row['new_monthly_irr'],$row['old_monthly_irr'],$row['new_monthly_irr'],
                    $rate['oldMonthlyIrr'],$rate['newMonthlyIrr'],$scope['reason'],$user]);
                OperationsService::audit($user,$agency,'payroll_historical_rate_correction','vehicle_class_rate_periods',(int)$row['id']);
            }
            $pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$tokenHash]);
            $health=PayrollHealthCheck::report($user,$agency,['from'=>$scope['from'],'to'=>$scope['to']]);
            foreach($health['conflicts']??[] as $conflict)
                if((int)$conflict['studentId']===$scope['studentId']&&(int)$conflict['serviceId']===$scope['serviceId']&&
                    $conflict['reasonCode']==='INVALID_HISTORIC_DRIVER_RATE')
                    throw new AuthException(409,'اصلاح نرخ موفق نبود؛ هیچ تغییری ثبت نشد.','STALE_PAYROLL_REMEDIATION');
            return ['updated'=>true,'health'=>$health];
        });
    }
}
