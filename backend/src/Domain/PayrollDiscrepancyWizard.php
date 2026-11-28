<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/**
 * Server-side, read-only wizard preflight. A proposal is not a correction:
 * the write must go through the existing authorized service/vehicle workflow.
 */
final class PayrollDiscrepancyWizard
{
    /**
     * Commit only documented service history, never a financial adjustment.
     * Compare the reviewed evidence again inside the write transaction.
     */
    public static function apply(int $userId,int $agencyId,array $request): array
    {
        Authorization::requireAgencyAccess($userId,$agencyId);
        Authorization::requirePermission($userId,'finance.manage');
        Authorization::requirePermission($userId,'services.manage');
        $reason=$request['startReason']??null;
        $version=$request['previewVersion']??null;
        if(($request['confirmed']??false)!==true || !is_string($reason) ||
            trim($reason)==='' || mb_strlen(trim($reason))>500 ||
            !is_string($version) || !preg_match('/^[a-f0-9]{64}$/D',$version) ||
            ($request['reasonCode']??null)!=='HISTORICAL_SERVICE_DAYS_UNVERIFIED')
            throw new AuthException(422,'تأیید و مستند اصلاح تاریخ الزامی است.','INVALID_REMEDIATION_CONFIRMATION');
        return OperationsService::transaction(static function(PDO $pdo)use($userId,$agencyId,$request,$reason,$version):array{
            $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $q->execute([$agencyId]);
            $q=$pdo->prepare('SELECT id FROM services WHERE agency_id=? AND id=? FOR UPDATE');
            $q->execute([$agencyId,(int)($request['serviceId']??0)]);
            if(!$q->fetchColumn())throw new AuthException(404,'سرویس یافت نشد.','SERVICE_NOT_FOUND');
            $q=$pdo->prepare('SELECT id FROM students WHERE agency_id=? AND id=? FOR UPDATE');
            $q->execute([$agencyId,(int)($request['studentId']??0)]);
            if(!$q->fetchColumn())throw new AuthException(404,'دانش‌آموز یافت نشد.','STUDENT_NOT_FOUND');
            $token=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL FOR UPDATE');
            $token->execute([hash('sha256',$version),$agencyId,$userId]);
            $evidence=$token->fetchColumn();
            if($evidence===false)throw new AuthException(409,'پیش‌نمایش منقضی یا استفاده شده است؛ دوباره بررسی کنید.','EXPIRED_PAYROLL_REMEDIATION');
            $plan=self::plan($userId,$agencyId,$request,false);
            if($plan['resolved'])return ['updated'=>false,'resolved'=>true];
            if(!hash_equals((string)($plan['evidenceHash']??''),(string)$evidence))
                throw new AuthException(409,'اطلاعات پیش‌نمایش تغییر کرده است؛ دوباره بررسی کنید.','STALE_PAYROLL_REMEDIATION');
            $pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([hash('sha256',$version)]);
            PayrollAssignmentDates::record($pdo,$userId,$agencyId,(int)$request['serviceId'],
                (int)$request['studentId'],$request['actualServiceStart'],trim($reason));
            $health=PayrollHealthCheck::report($userId,$agencyId,['from'=>$request['from'],'to'=>$request['to']]);
            $remaining=false;
            foreach($health['groups']??[] as $g){
                if((int)$g['serviceId']===(int)$request['serviceId'] &&
                   (int)$g['driverId']===(int)$request['driverId'] &&
                   $g['reasonCode']===$request['reasonCode'])$remaining=true;
            }
            return ['updated'=>true,'resolved'=>!$remaining,'health'=>$health];
        });
    }

    public static function plan(int $userId,int $agencyId,array $request,bool $issueToken=true): array
    {
        Authorization::requireAgencyAccess($userId,$agencyId);
        Authorization::requirePermission($userId,'finance.view');
        $serviceId=filter_var($request['serviceId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $driverId=filter_var($request['driverId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        $reasonCode=$request['reasonCode']??null;
        $from=$request['from']??null;
        $to=$request['to']??null;
        if(!$serviceId||$driverId===false||!is_string($reasonCode)||
            !preg_match('/^[A-Z][A-Z0-9_]{2,99}$/D',$reasonCode)||
            !is_string($from)||!is_string($to)||
            !OperationsService::validDate($from)||!OperationsService::validDate($to)) {
            throw new AuthException(422,'پارامترهای ویزارد مغایرت نامعتبر است.','INVALID_PAYROLL_REMEDIATION_SCOPE');
        }

        // Recheck the authoritative payroll engine. A stale group must never
        // permit a financial or history edit.
        $current=PayrollHealthCheck::report($userId,$agencyId,[
            'from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'
        ]);
        $group=null;
        foreach($current['groups']??[] as $candidate) {
            if((int)$candidate['serviceId']===(int)$serviceId &&
                (int)$candidate['driverId']===(int)$driverId &&
                (string)$candidate['reasonCode']===$reasonCode) {
                $group=$candidate;
                break;
            }
        }
        if(!$group) {
            return ['resolved'=>true,'reasonCode'=>$reasonCode,
                'message'=>'این مغایرت دیگر در محاسبه فعلی وجود ندارد.'];
        }

        $pdo=Connection::get();
        $q=$pdo->prepare('SELECT sv.id,sv.title,sv.fee_source,sv.driver_id,
            d.first_name driver_first_name,d.last_name driver_last_name,
            d.vehicle_id,v.model vehicle_model,v.plate vehicle_plate,
            v.tariff_vehicle_class vehicle_class,v.is_active vehicle_active
            FROM services sv
            LEFT JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
            LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=sv.agency_id
            WHERE sv.id=? AND sv.agency_id=?');
        $q->execute([$serviceId,$agencyId]);$service=$q->fetch(PDO::FETCH_ASSOC);
        if(!$service)throw new AuthException(404,'سرویس موردنظر پیدا نشد.','SERVICE_NOT_FOUND');

        $hasAssignmentDates=PayrollAssignmentDates::schemaReady($pdo);
        $assignmentColumn=$hasAssignmentDates?'ad.effective_from documented_start':'NULL documented_start';
        $assignmentJoin=$hasAssignmentDates?' LEFT JOIN service_assignment_effective_dates ad
                  ON ad.agency_id=st.agency_id AND ad.student_id=st.id
                  AND ad.service_id=ss.service_id AND ad.effective_to IS NULL':'';
        $students=[];
        $requestedStudentIds=array_column($group['students']??[],'id');
        foreach($requestedStudentIds as $studentId){
            $q=$pdo->prepare("SELECT st.id,st.first_name,st.last_name,
                st.driver_base_monthly,st.created_at,
                {$assignmentColumn}
                FROM service_students ss
                JOIN students st ON st.id=ss.student_id AND st.agency_id=?
                {$assignmentJoin}
                WHERE ss.service_id=? AND st.id=?");
            $q->execute([$agencyId,$serviceId,$studentId]);
            $student=$q->fetch(PDO::FETCH_ASSOC);
            if($student)$students[]=$student;
        }
        $action=match(true) {
            $reasonCode==='HISTORICAL_SERVICE_DAYS_UNVERIFIED'=>'document_actual_start',
            in_array($reasonCode,['DRIVER_VEHICLE_MISSING','DRIVER_VEHICLE_INACTIVE',
                'VEHICLE_CLASS_MISSING','VEHICLE_CLASS_INVALID'],true)=>'review_vehicle',
            in_array($reasonCode,['VEHICLE_RATE_MISSING','DRIVER_BASE_MONTHLY_REQUIRED',
                'INVALID_HISTORIC_DRIVER_RATE'],true)=>'review_rate',
            default=>'manual_review'
        };
        $proposed=$request['actualServiceStart']??null;
        $selected=$request['studentId']??null;
        $preview=null;
        if($proposed!==null || $selected!==null) {
            if(!$hasAssignmentDates)
                throw new AuthException(503,'ابتدا میگریشن ۰۱۷۲ تاریخ واقعی شروع خدمت را اجرا کنید.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
            if($action!=='document_actual_start'||!is_string($proposed)||
                !OperationsService::validDate($proposed)||
                !filter_var($selected,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])) {
                throw new AuthException(422,'تاریخ یا دانش‌آموز پیشنهادی معتبر نیست.','INVALID_PAYROLL_REMEDIATION_DATE');
            }
            $match=null;
            foreach($students as $student)if((int)$student['id']===(int)$selected)$match=$student;
            if(!$match)throw new AuthException(409,'دانش‌آموز دیگر در گروه مغایرت نیست.','STALE_PAYROLL_REMEDIATION');
            $days=(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days+1;
            $activeFrom=max($from,$proposed);
            $activeDays=$proposed>$to?0:
                (new \DateTimeImmutable($activeFrom))->diff(new \DateTimeImmutable($to))->days+1;
            $base=$match['driver_base_monthly'];
            $preview=['studentId'=>(int)$selected,'actualServiceStart'=>$proposed,
                'periodFrom'=>$from,'periodTo'=>$to,'periodDays'=>$days,
                'estimatedActiveDays'=>$activeDays,'monthlyDriverBasisIrr'=>$base===null?null:(int)$base,
                'calculatedAfterRials'=>null,
                'financialImpactVerified'=>false,
                'reason'=>'مبلغ قطعی با توجه به تاریخچه نرخ، خودرو، تخفیف و کارکرد باید پس از ثبت مجدد محاسبه شود.',
                'willChange'=>['documented service start date','service assignment audit log'],
                'willNotChange'=>['approved payroll','issued invoices','historical payments']];
        }
        $evidenceHash=$preview===null?null:hash('sha256',json_encode(
            [$userId,$agencyId,$group,$service,$students,$preview],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        $token=null;
        if($issueToken&&$evidenceHash!==null){
            Authorization::requirePermission($userId,'finance.manage');
            Authorization::requirePermission($userId,'services.manage');
            $token=bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
                ->execute([hash('sha256',$token),$agencyId,$userId,$evidenceHash]);
        }
        return ['resolved'=>false,'reasonCode'=>$reasonCode,'action'=>$action,
            'group'=>$group,'service'=>$service,'students'=>$students,
            'preview'=>$preview,'previewVersion'=>$token,'evidenceHash'=>$evidenceHash,
            'previewTtlSeconds'=>$token===null?null:600,
            'requiresUserConfirmation'=>true,
            'changesDocumentsAutomatically'=>false];
    }
}
