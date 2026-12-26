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
        return self::applyBatch($userId,$agencyId,['items'=>[$request]])['items'][0];
    }

    /**
     * Validate every independent receipt before writing any service history.
     * A failure in any row rolls back both the changes and receipt consumption.
     */
    public static function applyBatch(int $userId,int $agencyId,array $body): array
    {
        Authorization::requireAgencyAccess($userId,$agencyId);
        Authorization::requirePermission($userId,'finance.manage');
        Authorization::requirePermission($userId,'services.manage');
        $items=$body['items']??null;
        if(!is_array($items)||!array_is_list($items)||count($items)<1||count($items)>50)
            throw new AuthException(422,'بین یک تا پنجاه اصلاح مستند انتخاب کنید.','INVALID_REMEDIATION_BATCH');
        $batchVersion=$body['batchPreviewVersion']??null;
        if($batchVersion!==null&&(!is_string($batchVersion)||!preg_match('/^[a-f0-9]{64}$/D',$batchVersion)))
            throw new AuthException(422,'شناسه پیش‌نمایش گروهی نامعتبر است.','INVALID_REMEDIATION_CONFIRMATION');
        $seen=[];$tokens=[];
        foreach($items as $item){
            if(!is_array($item))throw new AuthException(422,'ردیف اصلاح نامعتبر است.','INVALID_REMEDIATION_BATCH');
            $reason=$item['startReason']??null;
            $version=$item['previewVersion']??null;
            if(($item['confirmed']??false)!==true||!is_string($reason)||
                trim($reason)===''||mb_strlen(trim($reason))>500||
                ($batchVersion===null&&(!is_string($version)||!preg_match('/^[a-f0-9]{64}$/D',$version)))||
                ($item['reasonCode']??null)!=='HISTORICAL_SERVICE_DAYS_UNVERIFIED')
                throw new AuthException(422,'تأیید و مستند مستقل هر اصلاح الزامی است.','INVALID_REMEDIATION_CONFIRMATION');
            if(!self::validRequestDate($item['from']??null)||!self::validRequestDate($item['to']??null)||
                $item['from']>$item['to'])
                throw new AuthException(422,'بازه تاریخ اصلاح نامعتبر است.','INVALID_PAYROLL_REMEDIATION_SCOPE');
            if(!self::validRequestDate($item['actualServiceStart']??null))
                throw new AuthException(422,'تاریخ واقعی شروع خدمت معتبر نیست.','INVALID_PAYROLL_REMEDIATION_DATE');
            foreach(['serviceId','studentId','driverId'] as $field){
                if(filter_var($item[$field]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$field==='driverId'?0:1]])===false)
                    throw new AuthException(422,'شناسه اصلاح نامعتبر است.','INVALID_REMEDIATION_BATCH');
            }
            $key=(int)$item['studentId'];
            if(isset($seen[$key])||($batchVersion===null&&isset($tokens[$version])))
                throw new AuthException(422,'دانش‌آموز یا پیش‌نمایش تکراری است.','DUPLICATE_REMEDIATION_ITEM');
            $seen[$key]=true;if($batchVersion===null)$tokens[$version]=true;
            if(($item['from']??null)!==($items[0]['from']??null)||($item['to']??null)!==($items[0]['to']??null))
                throw new AuthException(422,'دوره مالی تمام اصلاحات باید یکسان باشد.','INVALID_REMEDIATION_BATCH');
        }
        return OperationsService::transaction(static function(PDO $pdo)use($userId,$agencyId,$items,$batchVersion):array{
            self::requirePreviewSchema($pdo);
            $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $q->execute([$agencyId]);
            $ordered=$items;
            usort($ordered,static fn($a,$b)=>[(int)$a['serviceId'],(int)$a['studentId']]<=>[(int)$b['serviceId'],(int)$b['studentId']]);
            foreach($ordered as $item){
                $q=$pdo->prepare('SELECT id FROM services WHERE agency_id=? AND id=? FOR UPDATE');
                $q->execute([$agencyId,(int)$item['serviceId']]);
                if(!$q->fetchColumn())throw new AuthException(404,'سرویس یافت نشد.','SERVICE_NOT_FOUND');
                $q=$pdo->prepare('SELECT id FROM students WHERE agency_id=? AND id=? FOR UPDATE');
                $q->execute([$agencyId,(int)$item['studentId']]);
                if(!$q->fetchColumn())throw new AuthException(404,'دانش‌آموز یافت نشد.','STUDENT_NOT_FOUND');
            }
            $validated=[];
            if($batchVersion!==null){
                $token=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL FOR UPDATE');
                $token->execute([hash('sha256',$batchVersion),$agencyId,$userId]);
                $evidence=$token->fetchColumn();
                if($evidence===false)throw new AuthException(409,'پیش‌نمایش گروهی منقضی یا استفاده شده است.','EXPIRED_PAYROLL_REMEDIATION');
                $plan=self::buildBatchPlan($userId,$agencyId,$items);
                if(!hash_equals($plan['evidenceHash'],(string)$evidence))
                    throw new AuthException(409,'پیش‌نمایش گروهی تغییر کرده است؛ دوباره بررسی کنید.','STALE_PAYROLL_REMEDIATION');
                $validated=$items;
            }else foreach($items as $item){
                $token=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL FOR UPDATE');
                $token->execute([hash('sha256',$item['previewVersion']),$agencyId,$userId]);
                $evidence=$token->fetchColumn();
                if($evidence===false)throw new AuthException(409,'پیش‌نمایش منقضی یا استفاده شده است؛ دوباره بررسی کنید.','EXPIRED_PAYROLL_REMEDIATION');
                $plan=self::plan($userId,$agencyId,$item,false);
                if($plan['resolved']||!hash_equals((string)($plan['evidenceHash']??''),(string)$evidence))
                    throw new AuthException(409,'اطلاعات پیش‌نمایش تغییر کرده است؛ دوباره بررسی کنید.','STALE_PAYROLL_REMEDIATION');
                $validated[]=$item;
            }
            foreach($validated as $item){
                if($batchVersion===null)$pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([hash('sha256',$item['previewVersion'])]);
                PayrollAssignmentDates::record($pdo,$userId,$agencyId,(int)$item['serviceId'],
                    (int)$item['studentId'],$item['actualServiceStart'],trim($item['startReason']));
            }
            if($batchVersion!==null)$pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([hash('sha256',$batchVersion)]);
            $health=PayrollHealthCheck::report($userId,$agencyId,['from'=>$items[0]['from'],'to'=>$items[0]['to']]);
            $results=[];
            foreach($validated as $item){
                $remaining=false;$studentRemaining=false;
                foreach($health['groups']??[] as $g){
                    if((int)$g['serviceId']===(int)$item['serviceId'] &&
                       (int)$g['driverId']===(int)$item['driverId'] &&
                       $g['reasonCode']===$item['reasonCode']){
                        $remaining=true;
                        foreach($g['students']??[] as $student)
                            if((int)$student['id']===(int)$item['studentId'])$studentRemaining=true;
                    }
                }
                $results[]=['studentId'=>(int)$item['studentId'],'serviceId'=>(int)$item['serviceId'],
                    'updated'=>true,'resolved'=>!$remaining,'studentResolved'=>!$studentRemaining,'health'=>$health];
            }
            return ['items'=>$results,'health'=>$health];
        });
    }

    /** One reviewed financial result and one receipt for all selected students. */
    public static function planBatch(int $userId,int $agencyId,array $body): array
    {
        Authorization::requireAgencyAccess($userId,$agencyId);
        Authorization::requirePermission($userId,'finance.manage');
        Authorization::requirePermission($userId,'services.manage');
        $items=$body['items']??null;
        if(!is_array($items))
            throw new AuthException(422,'اصلاحات گروهی معتبر نیست.','INVALID_REMEDIATION_BATCH');
        $plan=self::buildBatchPlan($userId,$agencyId,$items);
        $pdo=Connection::get();self::requirePreviewSchema($pdo);
        $token=bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
            ->execute([hash('sha256',$token),$agencyId,$userId,$plan['evidenceHash']]);
        $plan['batchPreviewVersion']=$token;$plan['previewTtlSeconds']=600;
        return $plan;
    }

    private static function buildBatchPlan(int $userId,int $agencyId,array $items): array
    {
        if(!array_is_list($items)||count($items)<1||count($items)>50||!is_array($items[0]))
            throw new AuthException(422,'بین یک تا پنجاه اصلاح مستند انتخاب کنید.','INVALID_REMEDIATION_BATCH');
        $first=$items[0];$from=$first['from']??null;$to=$first['to']??null;
        $serviceId=filter_var($first['serviceId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $driverId=filter_var($first['driverId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($serviceId===false||$driverId===false||!self::validRequestDate($from)||!self::validRequestDate($to)||$from>$to)
            throw new AuthException(422,'بازه یا شناسه گروه نامعتبر است.','INVALID_REMEDIATION_BATCH');
        $normalized=[];
        foreach($items as $item){
            if(!is_array($item)||filter_var($item['serviceId']??null,FILTER_VALIDATE_INT)!==$serviceId||
                filter_var($item['driverId']??null,FILTER_VALIDATE_INT)!==$driverId||
                ($item['from']??null)!==$from||($item['to']??null)!==$to||
                ($item['reasonCode']??null)!=='HISTORICAL_SERVICE_DAYS_UNVERIFIED')
                throw new AuthException(422,'تمام اصلاحات باید متعلق به یک گروه و دوره باشند.','INVALID_REMEDIATION_BATCH');
            $student=filter_var($item['studentId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $date=$item['actualServiceStart']??null;$reason=$item['startReason']??null;
            if($student===false||isset($normalized[$student])||!self::validRequestDate($date)||
                !is_string($reason)||trim($reason)===''||mb_strlen(trim($reason))>500)
                throw new AuthException(422,'دانش‌آموز، تاریخ یا مستند اصلاح گروهی معتبر نیست.','INVALID_REMEDIATION_BATCH');
            $normalized[$student]=['serviceId'=>$serviceId,'studentId'=>$student,'start'=>$date,'reason'=>trim($reason)];
        }
        ksort($normalized,SORT_NUMERIC);
        $base=self::plan($userId,$agencyId,['serviceId'=>$serviceId,'driverId'=>$driverId,
            'reasonCode'=>'HISTORICAL_SERVICE_DAYS_UNVERIFIED','from'=>$from,'to'=>$to],false);
        if($base['resolved'])
            throw new AuthException(409,'گروه مغایرت دیگر فعال نیست.','STALE_PAYROLL_REMEDIATION');
        if(!PayrollAssignmentDates::schemaReady(Connection::get()))
            throw new AuthException(503,'ابتدا میگریشن ۰۱۷۲ تاریخ واقعی شروع خدمت را اجرا کنید.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
        $members=array_fill_keys(array_map('intval',array_column($base['students'],'id')),true);
        $rows=[];
        foreach($normalized as $student=>$proposal){
            if(!isset($members[$student]))
                throw new AuthException(409,'دانش‌آموز دیگر در گروه مغایرت نیست.','STALE_PAYROLL_REMEDIATION');
            $date=$proposal['start'];$activeFrom=max($from,$date);
            $days=$date>$to?0:(new \DateTimeImmutable($activeFrom))->diff(new \DateTimeImmutable($to))->days+1;
            $rows[]=['preview'=>['studentId'=>$student,'actualServiceStart'=>$date,'estimatedActiveDays'=>$days]];
        }
        $financial=OperationsService::previewAssignmentStarts($userId,$agencyId,$from,$to,$driverId,array_values($normalized));
        $hash=hash('sha256',json_encode(['batch-v1',$userId,$agencyId,$from,$to,$base['group'],
            $base['service'],$base['students'],array_values($normalized),$financial],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        return ['resolved'=>false,'items'=>$rows,'driverPeriodEstimate'=>$financial,
            'financialImpactVerified'=>$financial['verified'],'evidenceHash'=>$hash,
            'requiresUserConfirmation'=>true,'changesDocumentsAutomatically'=>false];
    }

    private static function requirePreviewSchema(PDO $pdo): void
    {
        try {
            $pdo->query('SELECT token_hash,evidence_hash,expires_at,consumed_at FROM payroll_remediation_previews LIMIT 0');
        } catch (\PDOException $e) {
            if((int)($e->errorInfo[1]??0)===1146)
                throw new AuthException(503,'ابتدا میگریشن ۰۱۷۵ پیش‌نمایش اصلاح حقوق را اجرا کنید.','PAYROLL_REMEDIATION_PREVIEW_SCHEMA_REQUIRED');
            throw $e;
        }
    }

    /** Reject malformed client dates before invoking PHP's date parser. */
    private static function validRequestDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)===1
            && OperationsService::validDate($value);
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
            !self::validRequestDate($from)||!self::validRequestDate($to)||$from>$to) {
            throw new AuthException(422,'پارامترهای ویزارد مغایرت نامعتبر است.','INVALID_PAYROLL_REMEDIATION_SCOPE');
        }

        $proposed=$request['actualServiceStart']??null;
        $selected=$request['studentId']??null;
        if(($proposed!==null || $selected!==null) &&
            (!self::validRequestDate($proposed)||
             !filter_var($selected,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))) {
            throw new AuthException(422,'تاریخ یا دانش‌آموز پیشنهادی معتبر نیست.','INVALID_PAYROLL_REMEDIATION_DATE');
        }

        $startReason=$request['startReason']??null;
        if(($proposed!==null||$selected!==null)&&
            (!is_string($startReason)||trim($startReason)===''||mb_strlen(trim($startReason))>500))
            throw new AuthException(422,'مستند تاریخ شروع خدمت الزامی است.','SERVICE_START_REASON_REQUIRED');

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
                st.driver_base_monthly,st.monthly_fee,st.fee_source,st.created_at,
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
        $assignmentHistory=$reasonCode==='HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED'
            ?PayrollHistoricalAssignments::history($pdo,$agencyId,(int)$serviceId,(int)$driverId,$from):null;
        // Current official tariff is a proposal, not proof of historic rates.
        // Never use the parent's tuition or a different driver's current vehicle as historical evidence.
        if($assignmentHistory!==null){
            $assignmentHistory['rateSuggestions']=[];
            $transitions=$assignmentHistory['transitions'];
            // A current student basis and today's tariff can describe the new
            // driver only from that driver's documented first day. Never offer
            // them for a period that starts before the handover.
            $currentDriverCoversPeriod=PayrollHistoricalAssignments::currentDriverCoversPeriod(
                $transitions,(int)$driverId,$from);
            foreach($students as $student){
                $sid=(int)$student['id'];
                // Signed rate records are stronger evidence than a current tariff proposal.
                foreach($assignmentHistory['drivers'] as $historicalDriver){
                    $did=(int)$historicalDriver['id'];
                    $rates=PayrollHistoricalRates::history($pdo,$agencyId,(int)$serviceId,$did,$sid);
                    if($rates)$assignmentHistory['signedRates'][$sid][$did]=$rates;
                }
                // The new driver's signed handover row contains the outgoing
                // driver's rate in old_monthly_irr, not in a row owned by him.
                foreach($assignmentHistory['transitions'] as $transition){
                    if((string)$transition['new_first_service_date']>$to||
                        (string)$transition['old_last_service_date']<$from)continue;
                    $oldId=(int)$transition['old_driver_id'];$newId=(int)$transition['new_driver_id'];
                    $boundary=array_values(array_filter($assignmentHistory['signedRates'][$sid][$newId]??[],
                        static fn(array $rate):bool=>$rate['effective_date']===$transition['new_first_service_date']));
                    if(count($boundary)===1){
                        $oldRate=filter_var($boundary[0]['old_monthly_irr'],FILTER_VALIDATE_INT,
                            ['options'=>['min_range'=>0,'max_range'=>999999999999]]);
                        if($oldRate!==false)$assignmentHistory['rateSuggestions'][$sid][$oldId]=[
                            'monthlyIrr'=>$oldRate,'source'=>'signed_handover_old_rate',
                            'reason'=>'نرخ قبلی مستند در سند تغییر راننده به تاریخ '.$transition['new_first_service_date']];
                    }
                    if(!isset($assignmentHistory['rateSuggestions'][$sid][$oldId])){
                        $fallback=PayrollHistoricalAssignments::serviceFeeProposal($student['monthly_fee'],
                            (string)$student['fee_source']);
                        if($fallback!==null)$assignmentHistory['rateSuggestions'][$sid][$oldId]=$fallback;
                    }
                }
                $recorded=filter_var($student['driver_base_monthly'],FILTER_VALIDATE_INT,
                    ['options'=>['min_range'=>0,'max_range'=>999999999999]]);
                if($currentDriverCoversPeriod){
                    if($student['driver_base_monthly']!==null&&$recorded!==false){
                        $assignmentHistory['rateSuggestions'][$sid][(int)$driverId]=[
                            'monthlyIrr'=>$recorded,'source'=>'recorded_driver_basis',
                            'reason'=>'مبنای مستقل حقوق ثبت‌شده دانش‌آموز؛ انتساب آن به دوره و راننده جاری باید تأیید شود.'
                        ];
                    }
                    try{
                        $quote=PayrollDriverBasisCorrection::quote($pdo,$agencyId,(int)$serviceId,$sid);
                        $amount=$quote['suggestedMonthlyIrr'];
                        if($amount!==null){
                            $assignmentHistory['rateSuggestions'][$sid][(int)$driverId]=[
                                'monthlyIrr'=>$amount,'source'=>'current_tariff','recordedMonthlyIrr'=>$recorded===false?null:$recorded,
                                'differsFromRecorded'=>$recorded!==false&&$amount!==$recorded,
                                'reason'=>'پیشنهاد نرخ‌نامه فعلی برای کلاس خودروی راننده جاری؛ تأیید مطابقت با دوره خدمت الزامی است.'
                            ];
                        }
                    }catch(AuthException $e){
                        $assignmentHistory['rateSuggestionErrors'][$sid]=$e->getMessage();
                    }
                }
            }
        }
        $basisQuotes=[];
        if(in_array($reasonCode,['VEHICLE_RATE_MISSING','DRIVER_BASE_MONTHLY_REQUIRED'],true)){
            foreach($students as $student){
                $id=(int)$student['id'];
                try{$quote=PayrollDriverBasisCorrection::quote($pdo,$agencyId,(int)$serviceId,$id);
                    unset($quote['sourceRecord'],$quote['tariffQuote']);$basisQuotes[$id]=$quote;}
                catch(AuthException $e){$basisQuotes[$id]=['available'=>false,'message'=>$e->getMessage(),'code'=>$e->codeName];}
            }
        }
        $historicalRates=[];
        if($reasonCode==='INVALID_HISTORIC_DRIVER_RATE'){
            foreach($students as $student)
                $historicalRates[(int)$student['id']]=PayrollHistoricalRates::history($pdo,$agencyId,(int)$serviceId,(int)$driverId,(int)$student['id']);
        }
        $preview=null;
        if($proposed!==null || $selected!==null) {
            if(!$hasAssignmentDates)
                throw new AuthException(503,'ابتدا میگریشن ۰۱۷۲ تاریخ واقعی شروع خدمت را اجرا کنید.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
            if($action!=='document_actual_start') {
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
            $financial=OperationsService::previewAssignmentStart($userId,$agencyId,$from,$to,
                (int)$serviceId,(int)$selected,(int)$driverId,$proposed);
            $preview=['studentId'=>(int)$selected,'actualServiceStart'=>$proposed,
                'periodFrom'=>$from,'periodTo'=>$to,'periodDays'=>$days,
                'estimatedActiveDays'=>$activeDays,'monthlyDriverBasisIrr'=>$base===null?null:(int)$base,
                'calculatedAfterRials'=>$financial['netRials']??null,
                'financialImpactVerified'=>$financial['verified'],
                'driverPeriodEstimate'=>$financial,
                'reason'=>$financial['verified']
                    ?'برآورد حقوق کل راننده با موتور اصلی و تاریخ پیشنهادی؛ سند قطعی نیست.'
                    :'تا رفع سایر مغایرت‌های راننده، برآورد مالی قابل تأیید نیست.',
                'willChange'=>['documented service start date','service assignment audit log'],
                'willNotChange'=>['approved payroll','issued invoices','historical payments']];
        }
        $evidenceHash=$preview===null?null:hash('sha256',json_encode(
            ['actual-start-v2',$userId,$agencyId,$group,$service,$students,$preview,trim($startReason)],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        $token=null;
        if($issueToken&&$evidenceHash!==null){
            Authorization::requirePermission($userId,'finance.manage');
            Authorization::requirePermission($userId,'services.manage');
            self::requirePreviewSchema($pdo);
            $token=bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
                ->execute([hash('sha256',$token),$agencyId,$userId,$evidenceHash]);
        }
        return ['resolved'=>false,'reasonCode'=>$reasonCode,'action'=>$action,
            'group'=>$group,'service'=>$service,'students'=>$students,'historicalRates'=>$historicalRates,'assignmentHistory'=>$assignmentHistory,'basisQuotes'=>$basisQuotes,
            'preview'=>$preview,'previewVersion'=>$token,'evidenceHash'=>$evidenceHash,
            'previewTtlSeconds'=>$token===null?null:600,
            'requiresUserConfirmation'=>true,
            'changesDocumentsAutomatically'=>false];
    }
}
