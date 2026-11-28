<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;

/**
 * Cross-category atomic remediation. The existing specialized handlers remain
 * the only writers. A rehearsal uses transactional writes rolled back to a
 * savepoint; only the short-lived batch receipt persists after preview.
 */
final class PayrollMixedRemediation
{
    private const MAX_ITEMS=20;
    private const WRITERS=['agencies','services','students','activity_logs','service_assignment_effective_dates',
        'service_assignment_date_audit','financial_dependency_change_audit','payroll_remediation_previews',
        'payroll_historical_rate_corrections','payroll_historical_assignment_evidence'];
    private const HANDLERS=[
        'HISTORICAL_SERVICE_DAYS_UNVERIFIED'=>PayrollDiscrepancyWizard::class,
        'VEHICLE_RATE_MISSING'=>PayrollDriverBasisCorrection::class,
        'DRIVER_BASE_MONTHLY_REQUIRED'=>PayrollDriverBasisCorrection::class,
        'INVALID_HISTORIC_DRIVER_RATE'=>PayrollHistoricalRates::class,
        'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED'=>PayrollHistoricalAssignments::class,
    ];

    private static function validate(int $user,int $agency,array $body):array
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'finance.manage');
        Authorization::requirePermission($user,'services.manage');
        $items=$body['items']??null;
        if(!is_array($items)||!array_is_list($items)||!count($items)||count($items)>self::MAX_ITEMS)
            throw new AuthException(422,'از یک تا بیست اصلاح مستند انتخاب کنید.','INVALID_MIXED_REMEDIATION');
        $out=[];$seen=[];$period=null;
        foreach($items as $item){
            if(!is_array($item)||!is_string($item['reasonCode']??null)||!isset(self::HANDLERS[$item['reasonCode']]))
                throw new AuthException(422,'نوع اصلاح در ثبت گروهی مجاز نیست.','INVALID_MIXED_REMEDIATION');
            $code=$item['reasonCode'];$r=['reasonCode'=>$code];
            foreach(['serviceId','studentId','driverId'] as $k){
                $v=$item[$k]??null;
                if(!is_int($v)&&(!is_string($v)||!preg_match('/^[1-9][0-9]*$/D',$v)))
                    throw new AuthException(422,'شناسه اصلاح گروهی نامعتبر است.','INVALID_MIXED_REMEDIATION');
                $id=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if($id===false)throw new AuthException(422,'شناسه اصلاح گروهی نامعتبر است.','INVALID_MIXED_REMEDIATION');
                $r[$k]=$id;
            }
            foreach(['from','to'] as $k){
                $v=$item[$k]??null;
                if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)||!OperationsService::validDate($v))
                    throw new AuthException(422,'دوره اصلاح گروهی نامعتبر است.','INVALID_MIXED_REMEDIATION');
                $r[$k]=$v;
            }
            $reason=$item['startReason']??null;
            if($r['from']>$r['to']||!is_string($reason)||trim($reason)===''||mb_strlen(trim($reason))>500)
                throw new AuthException(422,'دوره و مستند مستقل هر اصلاح الزامی است.','INVALID_MIXED_REMEDIATION');
            $r['startReason']=trim($reason);
            $p=[$r['from'],$r['to']];
            if($period!==null&&$p!==$period)throw new AuthException(422,'دوره تمام اصلاحات باید یکسان باشد.','INVALID_MIXED_REMEDIATION');
            $period=$p;
            // One independent correction per student in this batch. A newly
            // exposed conflict must be reviewed in a subsequent batch.
            if(isset($seen[$r['studentId']]))throw new AuthException(422,'دانش‌آموز تکراری در صف اصلاح است.','DUPLICATE_REMEDIATION_ITEM');
            $seen[$r['studentId']]=true;
            $field=match($code){
                'HISTORICAL_SERVICE_DAYS_UNVERIFIED'=>'actualServiceStart',
                'INVALID_HISTORIC_DRIVER_RATE'=>'rates',
                'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED'=>'segments',
                default=>'monthlyIrr',
            };
            $r[$field]=$item[$field]??null;
            if($field==='segments'&&(!is_array($r[$field])||!array_is_list($r[$field])||count($r[$field])>31))
                throw new AuthException(422,'بازه‌های تخصیص معتبر نیستند.','INVALID_MIXED_REMEDIATION');
            if(self::HANDLERS[$code]===PayrollDriverBasisCorrection::class)
                Authorization::requirePermission($user,'students.manage');
            $out[]=$r;
        }
        return $out;
    }

    private static function lock(PDO $pdo,int $agency,array $items):void
    {
        // Rehearsal is only safe when all touched tables are transactional.
        // Reject unexpected triggers rather than assuming their side effects.
        $marks=implode(',',array_fill(0,count(self::WRITERS),'?'));
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ($marks) AND ENGINE='InnoDB'");
        $q->execute(self::WRITERS);
        if((int)$q->fetchColumn()!==count(self::WRITERS))
            throw new AuthException(503,'جداول تراکنشی لازم برای اصلاح گروهی آماده نیستند.','MIXED_REMEDIATION_SCHEMA_REQUIRED');
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ($marks)");
        $q->execute(self::WRITERS);
        if((int)$q->fetchColumn()!==0)
            throw new AuthException(503,'اصلاح گروهی با تریگر سفارشی نیازمند بررسی مدیر فنی است.','MIXED_REMEDIATION_TRIGGER_REVIEW');
        $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');$q->execute([$agency]);
        if(!$q->fetchColumn())throw new AuthException(404,'شرکت یافت نشد.','NOT_FOUND');
        foreach(['services'=>'serviceId','students'=>'studentId'] as $table=>$field){
            $ids=array_values(array_unique(array_column($items,$field)));sort($ids,SORT_NUMERIC);
            $q=$pdo->prepare('SELECT id FROM '.$table.' WHERE agency_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY id FOR UPDATE');
            $q->execute(array_merge([$agency],$ids));
            if(count($q->fetchAll(PDO::FETCH_COLUMN))!==count($ids))
                throw new AuthException(404,'رکورد اصلاح در شرکت یافت نشد.','NOT_FOUND');
        }
    }

    private static function execute(PDO $pdo,int $user,int $agency,array $items):array
    {
        $evidence=[];$changes=[];$driverIds=[];
        foreach($items as $item){
            $driverIds[$item['driverId']]=true;
            foreach($item['segments']??[] as $segment)
                if(is_array($segment)&&isset($segment['driverId'])&&is_scalar($segment['driverId'])&&(int)$segment['driverId']>0)
                    $driverIds[(int)$segment['driverId']]=true;
        }
        $from=$items[0]['from'];$to=$items[0]['to'];
        $before=array_column(OperationsService::previewDriverTotals($user,$agency,$from,$to,array_keys($driverIds)),null,'driverId');
        foreach($items as $index=>$item){
            $handler=self::HANDLERS[$item['reasonCode']];
            try{
                $plan=$handler===PayrollDiscrepancyWizard::class
                    ?$handler::plan($user,$agency,$item):$handler::preview($user,$agency,$item);
                if(($plan['resolved']??false)||empty($plan['previewVersion'])||empty($plan['evidenceHash']))
                    throw new AuthException(409,'مغایرت دیگر فعال نیست.','STALE_PAYROLL_REMEDIATION');
                $result=$handler::apply($user,$agency,$item+['confirmed'=>true,'previewVersion'=>$plan['previewVersion']]);
                if(($result['updated']??false)!==true)
                    throw new AuthException(409,'اصلاح ثبت نشد.','STALE_PAYROLL_REMEDIATION');
                foreach($result['health']['conflicts']??[] as $conflict)
                    if((int)$conflict['serviceId']===$item['serviceId']&&(int)$conflict['studentId']===$item['studentId']&&
                        $conflict['reasonCode']===$item['reasonCode'])
                        throw new AuthException(409,'مغایرت انتخاب‌شده همچنان باقی است.','STALE_PAYROLL_REMEDIATION');
                // Internal receipts are not exposed and are superseded by the
                // outer reviewed receipt; retain normal financial audit rows.
                $pdo->prepare('DELETE FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND consumed_at IS NOT NULL')
                    ->execute([hash('sha256',$plan['previewVersion']),$agency,$user]);
                $evidence[]=$plan['evidenceHash'];
                $changes[]=['studentId'=>$item['studentId'],'serviceId'=>$item['serviceId'],'driverId'=>$item['driverId'],
                    'reasonCode'=>$item['reasonCode'],'resolved'=>true];
                $driverIds[$item['driverId']]=true;
                foreach($plan['segments']??[] as $s)if((int)$s['driverId']>0)$driverIds[(int)$s['driverId']]=true;
            }catch(AuthException $e){
                throw new AuthException($e->status,$e->getMessage(),$e->codeName,
                    array_merge($e->context,['itemIndex'=>$index,'studentId'=>$item['studentId']]));
            }
        }
        $filter=['from'=>$items[0]['from'],'to'=>$items[0]['to'],'calculationMode'=>'assignment_estimate'];
        $health=PayrollHealthCheck::report($user,$agency,$filter);
        // Recompute from the complete transaction, not a sum of individual
        // previews. Independent verified drivers remain visible even when
        // another driver has an unresolved conflict.
        $estimates=OperationsService::previewDriverTotals($user,$agency,$from,$to,array_keys($driverIds));
        foreach($estimates as &$row)$row['before']=$before[$row['driverId']]??['verified'=>false,'blockingReasonCodes'=>['PAYROLL_ESTIMATE_UNAVAILABLE']];
        unset($row);
        $verified=!!$estimates&&!array_filter($estimates,static fn($row)=>!$row['verified']);
        $hash=hash('sha256',json_encode(['mixed-v2',$user,$agency,$items,$evidence,$health,$estimates],
            JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        return ['items'=>$changes,'health'=>$health,'financialImpactVerified'=>$verified,
            'driverEstimates'=>$estimates,'evidenceHash'=>$hash,'changesDocumentsAutomatically'=>false];
    }

    public static function preview(int $user,int $agency,array $body):array
    {
        $items=self::validate($user,$agency,$body);
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$items):array{
            self::lock($pdo,$agency,$items);
            $point='mixed_'.bin2hex(random_bytes(8));$pdo->exec('SAVEPOINT '.$point);
            try{$plan=self::execute($pdo,$user,$agency,$items);}
            finally{
                if($pdo->inTransaction()){
                    $pdo->exec('ROLLBACK TO SAVEPOINT '.$point);$pdo->exec('RELEASE SAVEPOINT '.$point);
                }
            }
            $token=bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
                ->execute([hash('sha256',$token),$agency,$user,$plan['evidenceHash']]);
            return $plan+['batchPreviewVersion'=>$token,'previewTtlSeconds'=>600,'requiresUserConfirmation'=>true];
        });
    }

    public static function apply(int $user,int $agency,array $body):array
    {
        $items=self::validate($user,$agency,$body);$token=$body['batchPreviewVersion']??null;
        if(($body['confirmed']??false)!==true||!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))
            throw new AuthException(422,'تأیید پیش‌نمایش گروهی الزامی است.','INVALID_REMEDIATION_CONFIRMATION');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$items,$token):array{
            self::lock($pdo,$agency,$items);
            $tokenHash=hash('sha256',$token);
            $q=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL FOR UPDATE');
            $q->execute([$tokenHash,$agency,$user]);$hash=$q->fetchColumn();
            if($hash===false)throw new AuthException(409,'پیش‌نمایش گروهی منقضی یا مصرف شده است.','EXPIRED_PAYROLL_REMEDIATION');
            $plan=self::execute($pdo,$user,$agency,$items);
            if(!hash_equals($plan['evidenceHash'],(string)$hash))
                throw new AuthException(409,'شواهد یا مبلغ پیش‌نمایش گروهی تغییر کرده است؛ همه اصلاحات برگشت داده شدند.','STALE_PAYROLL_REMEDIATION');
            $pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$tokenHash]);
            return $plan+['updated'=>true];
        });
    }
}
