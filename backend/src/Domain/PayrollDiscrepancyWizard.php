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
    public static function plan(int $userId,int $agencyId,array $request): array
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
            $simulation=self::simulate($userId,$agencyId,(int)$driverId,(int)$serviceId,(int)$selected,$from,$to,$proposed);
            $previewVersion=hash('sha256',json_encode([$agencyId,$userId,$group,$service,$students,$simulation,$proposed],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $preview=['studentId'=>(int)$selected,'actualServiceStart'=>$proposed,
                'periodFrom'=>$from,'periodTo'=>$to,'periodDays'=>$days,
                'estimatedActiveDays'=>$activeDays,'monthlyDriverBasisIrr'=>$base===null?null:(int)$base,
                'calculatedAfterRials'=>$simulation['grossRials'],
                'calculatedAfterNetRials'=>$simulation['netRials'],
                'financialImpactVerified'=>$simulation['verified'],
                'remainingConflicts'=>$simulation['remainingConflicts'],
                'previewVersion'=>$previewVersion,
                'reason'=>$simulation['verified']?'برآورد حقوق راننده با موتور اصلی محاسبه شد؛ مبلغ قطعی نیست.':'به علت مغایرت‌های باقی‌مانده، برآورد کامل حقوق این راننده قابل تأیید نیست.',
                'willChange'=>['documented service start date','service assignment audit log'],
                'willNotChange'=>['approved payroll','issued invoices','historical payments']];
        }
        return ['resolved'=>false,'reasonCode'=>$reasonCode,'action'=>$action,
            'group'=>$group,'service'=>$service,'students'=>$students,
            'preview'=>$preview,'requiresUserConfirmation'=>true,
            'changesDocumentsAutomatically'=>false];
    }
    private static function simulate(int $uid,int $aid,int $driver,int $service,int $student,string $from,string $to,string $date): array
    {
        $result=['verified'=>false,'grossRials'=>null,'netRials'=>null,'remainingConflicts'=>[]];
        try {
            $estimate=OperationsService::payroll($uid,$aid,['from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'],[$service.':'.$student=>$date]);
            foreach($estimate['items'] as $row){
                if((int)$row['id']!==$driver)continue;
                return ['verified'=>true,'grossRials'=>(int)round((float)$row['gross_earned']),
                    'netRials'=>(int)round((float)$row['net_earned']),'remainingConflicts'=>[]];
            }
        } catch(AuthException $e) {
            if($e->status!==409||$e->codeName!=='DRIVER_BASE_MONTHLY_REQUIRED')throw $e;
            foreach($e->context['conflicts']??[] as $conflict)
                if((int)$conflict['driverId']===$driver)$result['remainingConflicts'][]=$conflict;
            foreach($e->context['provisionalDrivers']??[] as $row){
                if((int)$row['driverId']!==$driver||$result['remainingConflicts'])continue;
                $result['verified']=true;
                $result['grossRials']=(int)round((float)$row['grossRials']);
                $result['netRials']=(int)round((float)$row['netRials']);
            }
        }
        return $result;
    }

    public static function apply(int $uid,int $aid,array $request): array
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,'services.manage');
        Authorization::requirePermission($uid,'finance.manage');
        $version=$request['previewVersion']??null;
        $reason=$request['startReason']??null;
        if(($request['confirmed']??false)!==true||!is_string($version)||!preg_match('/^[a-f0-9]{64}$/D',$version)||
            !is_string($reason)||trim($reason)===''||mb_strlen($reason)>500||
            ($request['reasonCode']??null)!=='HISTORICAL_SERVICE_DAYS_UNVERIFIED')
            throw new AuthException(422,'تأیید، پیش‌نمایش معتبر و مستند اصلاح الزامی است.','INVALID_PAYROLL_REMEDIATION_CONFIRMATION');
        $service=filter_var($request['serviceId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $student=filter_var($request['studentId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$service||!$student)throw new AuthException(422,'شناسه اصلاح نامعتبر است.','INVALID_PAYROLL_REMEDIATION_SCOPE');
        return OperationsService::transaction(static function(PDO $pdo)use($uid,$aid,$request,$version,$reason,$service,$student):array{
            $lock=$pdo->prepare('SELECT id FROM services WHERE agency_id=? AND id=? FOR UPDATE');
            $lock->execute([$aid,$service]);
            if(!$lock->fetchColumn())throw new AuthException(404,'سرویس یافت نشد.','SERVICE_NOT_FOUND');
            $lock=$pdo->prepare('SELECT id FROM students WHERE agency_id=? AND id=? FOR UPDATE');
            $lock->execute([$aid,$student]);
            if(!$lock->fetchColumn())throw new AuthException(404,'دانش‌آموز یافت نشد.','STUDENT_NOT_FOUND');
            $plan=self::plan($uid,$aid,$request);
            if($plan['resolved'])return ['updated'=>false,'resolved'=>true,'alreadyResolved'=>true];
            if(!hash_equals($plan['preview']['previewVersion']??'', $version))
                throw new AuthException(409,'اطلاعات پیش‌نمایش تغییر کرده است؛ دوباره بررسی کنید.','STALE_PAYROLL_REMEDIATION');
            PayrollAssignmentDates::record($pdo,$uid,$aid,$service,$student,(string)$request['actualServiceStart'],$reason);
            $scope=$request;
            unset($scope['studentId'],$scope['actualServiceStart'],$scope['previewVersion']);
            $after=self::plan($uid,$aid,$scope);
            return ['updated'=>true,'resolved'=>$after['resolved'],'remaining'=>$after];
        });
    }

}
