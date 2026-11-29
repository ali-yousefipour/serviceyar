<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Restore an invalid independent driver basis, not the student's tuition.
 * Official tariff sources must match the canonical quote; an agreed rate
 * requires explicit documented evidence. Never rewrite issued documents.
 */
final class PayrollDriverBasisCorrection
{
    public static function quote(PDO $pdo,int $agency,int $service,int $student):array
    {
        $q=$pdo->prepare("SELECT st.id,st.school_id,st.academic_year,st.tariff_distance_km,st.tariff_vehicle_class,
            st.monthly_fee,st.driver_base_monthly,sv.fee_source,sv.driver_id,v.tariff_vehicle_class AS actual_class
            FROM students st JOIN service_students ss ON ss.student_id=st.id
            JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=st.agency_id
            LEFT JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
            LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=sv.agency_id AND v.is_active=1
            WHERE st.agency_id=? AND st.id=? AND sv.id=? AND st.is_active=1 AND sv.is_active=1 AND sv.status='active'");
        $q->execute([$agency,$student,$service]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new AuthException(409,'تخصیص فعال دانش‌آموز یافت نشد.','STALE_PAYROLL_REMEDIATION');
        $source=ServicePricing::source($row['fee_source']);
        $result=['available'=>true,'source'=>$source,'suggestedMonthlyIrr'=>null,
            'recordedBasis'=>$row['driver_base_monthly'],'parentMonthlyIrr'=>$row['monthly_fee'],'sourceRecord'=>$row];
        if($source==='agreed')return $result;
        if($source==='taxi'&&(string)$row['academic_year']!==TaxiOrganizationTariffs::YEAR)
            throw new AuthException(422,'نرخ‌نامه تاکسیرانی برای سال تحصیلی این دانش‌آموز تأیید نشده است.','INVALID_TARIFF_YEAR');
        $class=$source==='taxi'?(int)$row['actual_class']:(int)($row['actual_class']??$row['tariff_vehicle_class']);
        $quote=ServiceFinancialBasis::quoteStudent($pdo,$agency,$row,$source,$class);
        $result['suggestedMonthlyIrr']=(int)$quote['driverBaseMonthly'];
        $result['tariffQuote']=$quote;
        return $result;
    }

    private static function requireSchema(PDO $pdo):void
    {
        foreach(['payroll_remediation_previews'=>'۰۱۷۵','financial_dependency_change_audit'=>'۰۱۷۴'] as $table=>$number){
            try{$pdo->query('SELECT 1 FROM '.$table.' LIMIT 0');}
            catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)
                throw new AuthException(503,'ابتدا میگریشن '.$number.' را اجرا کنید.','PAYROLL_BASIS_MIGRATION_REQUIRED');throw $e;}
        }
    }

    private static function scope(int $user,int $agency,array $request):array
    {
        Authorization::requireAgencyAccess($user,$agency);
        foreach(['finance.manage','services.manage','students.manage'] as $permission)Authorization::requirePermission($user,$permission);
        $ids=[];
        foreach(['serviceId','studentId','driverId'] as $field){
            $ids[$field]=filter_var($request[$field]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($ids[$field]===false)throw new AuthException(422,'شناسه اصلاح مبنا معتبر نیست.','INVALID_DRIVER_BASIS_CORRECTION');
        }
        $from=$request['from']??null;$to=$request['to']??null;$reason=$request['startReason']??null;
        $code=$request['reasonCode']??null;$raw=$request['monthlyIrr']??null;
        $amount=(is_int($raw)||(is_string($raw)&&preg_match('/^(?:0|[1-9][0-9]*)$/D',$raw)))
            ?filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>999999999999]]):false;
        if(!in_array($code,['VEHICLE_RATE_MISSING','DRIVER_BASE_MONTHLY_REQUIRED'],true)||$amount===false||
            !is_string($from)||!is_string($to)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$to)||
            !OperationsService::validDate($from)||!OperationsService::validDate($to)||$from>$to||
            !is_string($reason)||trim($reason)===''||mb_strlen(trim($reason))>500)
            throw new AuthException(422,'مبلغ صحیح ریالی، دوره و مستند اصلاح الزامی است.','INVALID_DRIVER_BASIS_CORRECTION');
        return $ids+['from'=>$from,'to'=>$to,'reasonCode'=>$code,'monthlyIrr'=>$amount,'reason'=>trim($reason)];
    }

    private static function build(int $user,int $agency,array $scope):array
    {
        $base=PayrollDiscrepancyWizard::plan($user,$agency,['serviceId'=>$scope['serviceId'],'driverId'=>$scope['driverId'],
            'reasonCode'=>$scope['reasonCode'],'from'=>$scope['from'],'to'=>$scope['to']],false);
        if($base['resolved']||!in_array($scope['studentId'],array_map('intval',array_column($base['students'],'id')),true))
            throw new AuthException(409,'مغایرت مبنا دیگر فعال نیست.','STALE_PAYROLL_REMEDIATION');
        $quote=self::quote(Connection::get(),$agency,$scope['serviceId'],$scope['studentId']);
        if($quote['suggestedMonthlyIrr']!==null&&$scope['monthlyIrr']!==$quote['suggestedMonthlyIrr'])
            throw new AuthException(422,'مبلغ باید با نرخ‌نامه معتبر محاسبه‌شده یکسان باشد.','DRIVER_BASIS_TARIFF_MISMATCH',
                ['expectedMonthlyIrr'=>$quote['suggestedMonthlyIrr']]);
        $old=$quote['recordedBasis'];
        if($old!==null&&$old!==''&&is_numeric($old)&&(float)$old>=0)
            throw new AuthException(409,'مبنای معتبر دیگری ثبت شده است؛ این اصلاح مجاز نیست.','STALE_PAYROLL_REMEDIATION');
        $estimate=OperationsService::previewDriverBasisCorrection($user,$agency,$scope['from'],$scope['to'],
            $scope['serviceId'],$scope['studentId'],$scope['driverId'],$scope['monthlyIrr']);
        if(!$estimate['matched'])throw new AuthException(409,'اصلاح مبنا با تخصیص جاری تطبیق ندارد.','STALE_PAYROLL_REMEDIATION');
        $hash=hash('sha256',json_encode(['driver-basis-v1',$user,$agency,$scope,$base['group'],$base['service'],$base['students'],
            $quote,$estimate],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        return ['resolved'=>false,'oldMonthlyIrr'=>$old,'newMonthlyIrr'=>$scope['monthlyIrr'],
            'parentMonthlyIrr'=>$quote['parentMonthlyIrr'],'source'=>$quote['source'],
            'driverPeriodEstimate'=>$estimate,'financialImpactVerified'=>$estimate['verified'],
            'evidenceHash'=>$hash,'changesDocumentsAutomatically'=>false,'requiresUserConfirmation'=>true];
    }

    public static function preview(int $user,int $agency,array $request):array
    {
        $scope=self::scope($user,$agency,$request);$pdo=Connection::get();self::requireSchema($pdo);
        $plan=self::build($user,$agency,$scope);$token=bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
            ->execute([hash('sha256',$token),$agency,$user,$plan['evidenceHash']]);
        return $plan+['previewVersion'=>$token,'previewTtlSeconds'=>600];
    }

    public static function apply(int $user,int $agency,array $request):array
    {
        $scope=self::scope($user,$agency,$request);$token=$request['previewVersion']??null;
        if(($request['confirmed']??false)!==true||!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))
            throw new AuthException(422,'تأیید و پیش‌نمایش معتبر الزامی است.','INVALID_REMEDIATION_CONFIRMATION');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$scope,$token):array{
            self::requireSchema($pdo);
            $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');$q->execute([$agency]);$q->fetchColumn();
            foreach(['services'=>'serviceId','students'=>'studentId'] as $table=>$field){
                $q=$pdo->prepare('SELECT id FROM '.$table.' WHERE agency_id=? AND id=? FOR UPDATE');$q->execute([$agency,$scope[$field]]);
                if(!$q->fetchColumn())throw new AuthException(404,'رکورد اصلاح پیدا نشد.','NOT_FOUND');
            }
            $tokenHash=hash('sha256',$token);
            $q=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL FOR UPDATE');
            $q->execute([$tokenHash,$agency,$user]);$hash=$q->fetchColumn();
            if($hash===false)throw new AuthException(409,'پیش‌نمایش منقضی یا مصرف شده است.','EXPIRED_PAYROLL_REMEDIATION');
            $plan=self::build($user,$agency,$scope);
            if(!hash_equals($plan['evidenceHash'],(string)$hash))throw new AuthException(409,'شواهد اصلاح مبنا تغییر کرده است.','STALE_PAYROLL_REMEDIATION');
            $q=$pdo->prepare('UPDATE students SET driver_base_monthly=? WHERE agency_id=? AND id=? AND (driver_base_monthly IS NULL OR driver_base_monthly<0)');
            $q->execute([$scope['monthlyIrr'],$agency,$scope['studentId']]);
            if($q->rowCount()!==1)throw new AuthException(409,'مبنای حقوق تغییر کرده است.','STALE_PAYROLL_REMEDIATION');
            // Refresh the service cache only if all member bases are valid.
            $cacheRefreshed=false;$changes=[['field'=>'driver_base_monthly','before'=>$plan['oldMonthlyIrr'],
                'after'=>$scope['monthlyIrr'],'source'=>$plan['source'],'periodFrom'=>$scope['from'],'periodTo'=>$scope['to']]];
            try{$gross=ServiceFinancialBasis::grossOfService($pdo,$agency,$scope['serviceId']);}
            catch(AuthException $e){if($e->codeName!=='DRIVER_BASE_MONTHLY_REQUIRED')throw $e;$gross=null;}
            if($gross!==null){
                $q=$pdo->prepare('SELECT monthly_fee FROM services WHERE agency_id=? AND id=?');$q->execute([$agency,$scope['serviceId']]);$before=$q->fetchColumn();
                $net=ServiceFinancialBasis::payableOfService($pdo,$agency,$scope['serviceId'])['net_earned'];
                $pdo->prepare('UPDATE services SET monthly_fee=? WHERE agency_id=? AND id=?')->execute([$net,$agency,$scope['serviceId']]);
                $changes[]=['field'=>'service_monthly_fee_cache','serviceId'=>$scope['serviceId'],'before'=>$before,'after'=>$net];
                $cacheRefreshed=true;
            }
            FinancialDependencyReview::recordApproval($pdo,$user,$agency,'students',$scope['studentId'],
                ['reason'=>$scope['reason'],'changes'=>$changes,'affectedRecords'=>$cacheRefreshed?2:1]);
            OperationsService::audit($user,$agency,'payroll_driver_basis_correction','students',$scope['studentId']);
            $pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$tokenHash]);
            $health=PayrollHealthCheck::report($user,$agency,['from'=>$scope['from'],'to'=>$scope['to']]);
            return ['updated'=>true,'serviceCacheRefreshed'=>$cacheRefreshed,'health'=>$health];
        });
    }
}
