<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;

/** A distance correction is a signed rate boundary, never an invoice rewrite. */
final class StudentDistanceChange
{
    private static function scope(int $uid,int $aid): void {
        Authorization::requireAgencyAccess($uid,$aid);
        foreach(['students.manage','services.manage','finance.manage'] as $permission)
            Authorization::requirePermission($uid,$permission);
    }

    public static function input(array $body): array {
        $distance=$body['distanceKm']??null;
        if((!is_int($distance)&&!is_string($distance))||!preg_match('/^[1-9][0-9]{0,2}$/D',(string)$distance))
            throw new AuthException(422,'مسافت باید عدد صحیح بین ۱ تا ۹۹۹ کیلومتر باشد.','INVALID_STUDENT_DISTANCE');
        $date=VehicleClassEffectiveDates::requireDate($body['effectiveDate']??null,'تاریخ اثر تغییر مسافت');
        $reason=$body['reason']??null;
        if(!is_string($reason)||mb_strlen(trim($reason))<5||mb_strlen(trim($reason))>500)
            throw new AuthException(422,'علت تغییر مسافت را بین ۵ تا ۵۰۰ نویسه بنویسید.','DISTANCE_REASON_REQUIRED');
        $input=['distanceKm'=>(int)$distance,'effectiveDate'=>$date,'reason'=>trim($reason)];
        if(array_key_exists('historicalEvidence',$body))
            $input['historicalEvidence']=HistoricalStudentDistanceChange::evidence($body['historicalEvidence']);
        return $input;
    }

    private static function plan(PDO $pdo,int $aid,int $sid,array $input,array $batchPrior=[]): array {
        $q=$pdo->prepare('SELECT * FROM students WHERE agency_id=? AND id=? AND is_active=1 FOR UPDATE');
        $q->execute([$aid,$sid]);$student=$q->fetch(PDO::FETCH_ASSOC);
        if(!$student)throw new AuthException(404,'دانش‌آموز فعال یافت نشد.','STUDENT_NOT_FOUND');
        // Resolve the documented assignment on the requested day, not
        // membership status today. Keep legacy missing-history diagnostics.
        $q=$pdo->prepare("SELECT ad.service_id,ad.effective_from,ad.effective_to
            FROM service_assignment_effective_dates ad
            JOIN services sv ON sv.id=ad.service_id AND sv.agency_id=ad.agency_id
            WHERE ad.agency_id=? AND ad.student_id=?
            ORDER BY ad.effective_from,ad.id FOR UPDATE");
        $q->execute([$aid,$sid]);$history=$q->fetchAll(PDO::FETCH_ASSOC);
        $dated=EffectiveDatedFinancialTimeline::assignmentOn($history,$input['effectiveDate']);
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $q=$pdo->prepare("SELECT sv.* FROM service_students ss JOIN services sv ON sv.id=ss.service_id
            WHERE ss.student_id=? AND sv.agency_id=? AND sv.is_active=1 AND sv.status='active'
            AND (NOT EXISTS (
                SELECT 1 FROM service_assignment_effective_dates ad
                WHERE ad.agency_id=sv.agency_id AND ad.service_id=sv.id AND ad.student_id=ss.student_id
            ) OR EXISTS (
                SELECT 1 FROM service_assignment_effective_dates ad
                WHERE ad.agency_id=sv.agency_id AND ad.service_id=sv.id AND ad.student_id=ss.student_id
                  AND (ad.effective_to IS NULL OR ad.effective_to>=?)
            )) ORDER BY sv.id FOR UPDATE");
        $q->execute([$sid,$aid,$today]);$services=$q->fetchAll(PDO::FETCH_ASSOC);
        if($dated===null){
            if(count($services)!==1)
                throw new AuthException(409,'برای تاریخ انتخابی تخصیص مستند خدمت یافت نشد.','DISTANCE_ASSIGNMENT_REQUIRED',
                    ['historicalAssignments'=>$history]);
            $service=$services[0];
            $assignmentPeriods=array_values(array_filter($history,static fn(array $r):bool=>(int)$r['service_id']===(int)$service['id']));
            try{self::assertAssignmentDate($assignmentPeriods,$input['effectiveDate'],(int)$service['id']);}
            catch(AuthException $e){throw new AuthException(409,$e->getMessage(),$e->codeName,$e->context+[
                'historicalAssignments'=>array_values(array_filter($history,static fn(array $r):bool=>(int)$r['service_id']!==(int)$service['id'])),
                'currentDriverId'=>(int)$service['driver_id']]);}
        }else{
            $q=$pdo->prepare('SELECT * FROM services WHERE agency_id=? AND id=? FOR UPDATE');
            $q->execute([$aid,$dated['service_id']]);$service=$q->fetch(PDO::FETCH_ASSOC);
            if(!$service)throw new AuthException(409,'سرویس مستند یافت نشد.','DISTANCE_ASSIGNMENT_REQUIRED');
            $assignmentPeriods=array_values(array_filter($history,static fn(array $r):bool=>(int)$r['service_id']===(int)$service['id']));
            // The existing writer changes the current rate cache and charges
            // through contract end. It is safe only for the current open
            // assignment; historical selections need a bounded reconstruction.
            if($dated['effective_to']!==null||count($services)!==1||(int)$services[0]['id']!==(int)$service['id'])
                return HistoricalStudentDistanceChange::plan($pdo,$aid,$student,$service,$dated,$history,$input,$batchPrior);

        }
        // Closed historical assignments are valid evidence, but a second
        // assignment covering the effective day must never be priced twice.
        $cross=$pdo->prepare('SELECT service_id,effective_from,effective_to FROM service_assignment_effective_dates
            WHERE agency_id=? AND student_id=? AND service_id<>?
              AND effective_from<=? AND (effective_to IS NULL OR effective_to>=?)
            ORDER BY effective_from,id FOR UPDATE');
        $cross->execute([$aid,$sid,$service['id'],$input['effectiveDate'],$input['effectiveDate']]);
        $conflicts=$cross->fetchAll(PDO::FETCH_ASSOC);
        if($conflicts)throw new AuthException(409,
            'تاریخ اثر با سابقه خدمت سرویس دیگری هم‌پوشانی دارد؛ اصلاح مستند بازه‌ها ضروری است.',
            'DISTANCE_ASSIGNMENT_OVERLAP',['serviceId'=>(int)$service['id'],
                'requestedDate'=>$input['effectiveDate'],'historicalAssignments'=>$conflicts]);
        if(isset($input['historicalEvidence']))
            throw new AuthException(422,'مستند نرخ تاریخی فقط برای بازه خاتمه‌یافته قابل استفاده است.','DISTANCE_HISTORICAL_EVIDENCE_NOT_APPLICABLE');
        $q=$pdo->prepare('SELECT v.* FROM drivers d JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id WHERE d.id=? AND d.agency_id=? AND d.is_active=1 AND v.is_active=1 FOR UPDATE');
        $q->execute([$service['driver_id'],$aid]);$vehicle=$q->fetch(PDO::FETCH_ASSOC);
        if(!$vehicle||!in_array((int)$student['tariff_vehicle_class'],[1,2,3],true))
            throw new AuthException(409,'راننده، خودرو و کلاس تعرفه معتبر برای اصلاح مسافت لازم است.','DISTANCE_VEHICLE_REQUIRED');
        $source=ServicePricing::source($service['fee_source']);
        $year=ContractBilling::year((string)$student['academic_year']);
        $bounds=ContractBilling::defaults($year,false);
        if($input['effectiveDate']<$bounds['startDate']||$input['effectiveDate']>$bounds['endDate'])
            throw new AuthException(422,'تاریخ اثر باید در دوره خدمت سال تحصیلی دانش‌آموز باشد.','DISTANCE_OUTSIDE_YEAR');
        if($student['driver_base_monthly']===null||$student['tariff_distance_km']===null)
            throw new AuthException(409,'مسافت قبلی و مبنای حقوق راننده باید مستند باشند.','DISTANCE_OLD_BASIS_REQUIRED');
        // A student's current cached rate is not historical evidence when
        // a different service already has a recorded financial boundary.
        // Refuse to price across that boundary until it is reconciled.
        $prior=$pdo->prepare("SELECT p.service_id,p.subject_type,p.effective_date
            FROM vehicle_class_rate_periods p JOIN services sv ON sv.id=p.service_id AND sv.agency_id=p.agency_id
            WHERE p.agency_id=? AND p.subject_id=? AND p.service_id<>?
              AND p.subject_type IN ('student_debt','driver_pay')
              AND EXISTS (SELECT 1 FROM service_assignment_effective_dates ad
                WHERE ad.agency_id=p.agency_id AND ad.student_id=p.subject_id
                  AND ad.service_id=p.service_id
                  AND ad.effective_from<=p.effective_date
                  AND (ad.effective_to IS NULL OR ad.effective_to>=p.effective_date))
            ORDER BY p.effective_date,p.id FOR UPDATE");
        $prior->execute([$aid,$sid,$service['id']]);
        $priorBoundaries=$prior->fetchAll(PDO::FETCH_ASSOC);
        foreach($priorBoundaries as $boundary){
            if($boundary['effective_date'] >= $input['effectiveDate'])
                throw new AuthException(409,'تغییر نرخ در سرویس قبلی با تاریخ اثر انتخابی تداخل دارد؛ ابتدا بازسازی مستند نرخ انجام شود.',
                    'DISTANCE_RATE_OVERLAP',['historicalRatePeriods'=>$priorBoundaries]);
        }
        $next=$student;$next['tariff_distance_km']=$input['distanceKm'];
        $rate=['student'=>$student,'serviceId'=>(int)$service['id'],'source'=>$source,
            'oldParent'=>(int)$student['monthly_fee'],
            'oldDriver'=>(int)$student['driver_base_monthly']];
        $oldDistance=(int)$student['tariff_distance_km'];
        $q=$pdo->prepare('SELECT p.subject_type,p.effective_date,p.new_monthly_irr,p.new_class,ch.decision_snapshot FROM vehicle_class_rate_periods p JOIN vehicle_class_changes ch ON ch.id=p.change_id AND ch.agency_id=p.agency_id WHERE p.agency_id=? AND p.subject_id=? AND p.service_id=? ORDER BY p.effective_date,p.id FOR UPDATE');
        $q->execute([$aid,$sid,$service['id']]);$periods=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($periods as $period){
            if($period['effective_date']>=$input['effectiveDate'])
                throw new AuthException(409,'تاریخ اثر با تغییر نرخ ثبت‌شده تداخل دارد؛ تاریخ باید پس از آخرین تغییر باشد.','DISTANCE_RATE_OVERLAP');
            $rate[$period['subject_type']==='student_debt'?'oldParent':'oldDriver']=(int)$period['new_monthly_irr'];
            if($period['subject_type']==='student_debt')$next['tariff_vehicle_class']=(int)$period['new_class'];
            $decision=json_decode($period['decision_snapshot'],true);
            if(($decision['source']??'')==='student_distance')$oldDistance=(int)$decision['input']['distanceKm'];
        }
        if($oldDistance===$input['distanceKm'])throw new AuthException(409,'مسافت جدید با آخرین مسافت مصوب یکسان است.','DISTANCE_NOT_CHANGED');
        $quote=$source==='agreed'
            ?['monthlyFee'=>$rate['oldParent'],'driverBaseMonthly'=>$rate['oldDriver']]
            :ServicePricing::quote($pdo,$aid,$next,$source);
        $rate['newParent']=(int)$quote['monthlyFee'];$rate['newDriver']=(int)$quote['driverBaseMonthly'];
        $student['tariff_vehicle_class']=$next['tariff_vehicle_class'];
        $q=$pdo->prepare("SELECT c.id,c.contract_no,c.start_date,c.end_date,c.amount,c.snapshot_json,c.rendered_html,m.invoice_id,i.amount AS invoice_amount,i.status AS invoice_status
            FROM contracts c JOIN student_contract_invoices m ON m.contract_id=c.id AND m.agency_id=c.agency_id AND m.student_id=c.party_id
            JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=m.agency_id AND i.party_type='student' AND i.party_id=m.student_id
            WHERE c.agency_id=? AND c.party_type='student' AND c.party_id=? AND c.status='active' AND i.status<>'cancelled'
            AND ".StudentBalance::yearSql('m.academic_year')."=? ORDER BY c.id FOR UPDATE");
        $q->execute([$aid,$sid,$year]);$contracts=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($contracts)!==1)throw new AuthException(409,'برای اصلاح مسافت باید یک قرارداد فعال با فاکتور یکتای همان سال وجود داشته باشد؛ ابتدا اسناد مالی را تطبیق دهید.','DISTANCE_CONTRACT_REQUIRED');
        $contract=$contracts[0];
        if($input['effectiveDate']<$contract['start_date']||$input['effectiveDate']>$contract['end_date'])
            throw new AuthException(422,'تاریخ اثر باید داخل بازه قرارداد باشد.','DISTANCE_OUTSIDE_CONTRACT');
        // The legacy writer posts one rate through the end of the contract.
        // Do not let a later assignment or a real service gap turn that
        // single-rate correction into an undocumented cross-service charge.
        $assignmentTimeline=EffectiveDatedFinancialTimeline::assignmentPartition(
            $history,$input['effectiveDate'],EffectiveDatedFinancialTimeline::next($contract['end_date']));
        foreach($assignmentTimeline as $segment){
            if($segment['serviceId']!==(int)$service['id'])
                throw new AuthException(409,'بازه اصلاح شامل انتقال یا وقفه خدمت است؛ بازسازی مالی تاریخ‌دار لازم است.',
                    'DISTANCE_HISTORICAL_RECONSTRUCTION_REQUIRED',['serviceId'=>(int)$service['id'],
                    'requestedDate'=>$input['effectiveDate'],'assignmentTimeline'=>$assignmentTimeline]);
        }
        $days=ContractBilling::quote($year,$input['effectiveDate'],$contract['end_date'],0)['days'];
        $delta=self::difference($rate['oldParent'],$rate['newParent'],$days);
        $q=$pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE agency_id=? AND invoice_id=?');
        $q->execute([$aid,$contract['invoice_id']]);$paid=(int)$q->fetchColumn();
        $q=$pdo->prepare('SELECT COALESCE(SUM(amount_irr),0) FROM vehicle_class_debt_adjustments WHERE agency_id=? AND student_id=? AND '.StudentBalance::yearSql('academic_year').'=?');
        $q->execute([$aid,$sid,$year]);$adjustments=(int)$q->fetchColumn();
        $adjustments+=StudentInvoiceAdjustments::reconstructionForInvoices($pdo,$aid,[(int)$contract['invoice_id']])[(int)$contract['invoice_id']]??0;
        $adjustments-=StudentInvoiceAdjustments::forInvoices($pdo,$aid,[(int)$contract['invoice_id']])[(int)$contract['invoice_id']]??0;
        $data=compact('input','student','service','vehicle','rate','contract','periods','paid','adjustments','days','delta','oldDistance','assignmentPeriods','assignmentTimeline');
        $data['fingerprint']=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        return $data;
    }

    public static function difference(int $old,int $new,int $days): int {
        return MoneyRoundingPolicy::roundFinal((new \ServiceYar\Domain\Math\Fraction($new-$old))->mul(new \ServiceYar\Domain\Math\Fraction($days,30)));
    }

    /** Explain missing evidence separately from an actual out-of-period date. */
    public static function assertAssignmentDate(array $periods,string $date,int $serviceId): void {
        $matching=0;
        foreach($periods as $period){
            if($period['effective_from']<=$date&&($period['effective_to']===null||$period['effective_to']>=$date))$matching++;
        }
        if($matching>1)throw new AuthException(409,
            'برای تاریخ انتخابی چند دوره خدمت هم‌پوشان ثبت شده است؛ ابتدا سوابق را با مستند معتبر اصلاح کنید.',
            'DISTANCE_ASSIGNMENT_OVERLAP',['serviceId'=>$serviceId,'requestedDate'=>$date]);
        if($matching===1)return;
        $context=['serviceId'=>$serviceId,'requestedDate'=>$date,
            'assignmentPeriods'=>array_map(static fn($p)=>['from'=>$p['effective_from'],'to'=>$p['effective_to']],array_slice($periods,0,20))];
        if(!$periods)throw new AuthException(409,
            'تاریخ واقعی شروع خدمت این دانش‌آموز در سرویس ثبت نشده است؛ ابتدا با مستند معتبر تاریخ تخصیص را ثبت کنید. تاریخ صدور قرارداد جایگزین تاریخ شروع خدمت نیست.',
            'DISTANCE_ASSIGNMENT_HISTORY_REQUIRED',$context);
        throw new AuthException(409,
            'تاریخ اثر انتخابی خارج از دوره مستند خدمت این دانش‌آموز در سرویس فعلی است. بازه‌های ثبت‌شده را بررسی کنید؛ اگر تاریخ شروع خدمت اشتباه ثبت شده، ابتدا آن را با مستند معتبر اصلاح کنید.',
            'DISTANCE_OUTSIDE_ASSIGNMENT',$context);
    }

    private static function summary(array $p): array {
        return ['studentId'=>(int)$p['student']['id'],'studentName'=>trim($p['student']['first_name'].' '.$p['student']['last_name']),
            'oldDistanceKm'=>$p['oldDistance'],'distanceKm'=>$p['input']['distanceKm'],
            'effectiveDate'=>$p['input']['effectiveDate'],'reason'=>$p['input']['reason'],'rates'=>$p['rate']?array_intersect_key($p['rate'],array_flip(['oldParent','newParent','oldDriver','newDriver','source'])):[],
            'contractNo'=>$p['contract']['contract_no'],'invoiceId'=>(int)$p['contract']['invoice_id'],
            'originalAmountIrr'=>(int)$p['contract']['invoice_amount'],'existingAdjustmentsIrr'=>$p['adjustments'],
            'adjustmentIrr'=>$p['delta'],'paidIrr'=>$p['paid'],
            'projectedRemainingIrr'=>(int)$p['contract']['invoice_amount']+$p['adjustments']+$p['delta']-$p['paid'],
            'assignmentTimeline'=>$p['assignmentTimeline'],
            'historical'=>!empty($p['historical']),'historicalEnd'=>$p['historicalEnd']??null,
            'historicalTariffArchiveId'=>$p['tariffArchive']['archiveId']??null,
            'historicalEvidenceReference'=>$p['historicalEvidence']['reference']??null,
            'historicalSegments'=>array_map(static fn($r)=>['from'=>$r['from'],'to'=>$r['to'],'vehicleClass'=>$r['vehicleClass'],
                'oldParent'=>$r['archive']['evidence']['oldParent'],'newParent'=>$r['archive']['evidence']['newParent'],
                'oldDriver'=>$r['archive']['evidence']['oldDriver'],'newDriver'=>$r['archive']['evidence']['newDriver'],
                'archiveId'=>$r['archive']['archiveId'],'parentDeltaIrr'=>$r['parentDeltaIrr'],'grossIrr'=>$r['grossIrr']],$p['historicalSegments']??[]),
            'payrollReconciliationRequired'=>!empty($p['historical']),
            'finalizedPayrollAdjustments'=>array_map(static fn($r)=>array_intersect_key($r,array_flip(
                ['documentId','documentNo','driverId','from','to','oldMemberGrossIrr','newMemberGrossIrr','grossDeltaIrr','deductionsDeltaIrr','netDeltaIrr'])),
                $p['finalizedPayrollAdjustments']??[]),
            'remainingDays'=>$p['days'],'previewFingerprint'=>$p['fingerprint'],'readOnly'=>true];
    }

    public static function preview(int $uid,int $aid,int $sid,array $body): array {
        self::scope($uid,$aid);$input=self::input($body);
        return OperationsService::transaction(fn(PDO $pdo)=>self::summary(self::plan($pdo,$aid,$sid,$input)));
    }

    /** Read-only, deterministic batch preview. All approved driver-line
     * deductions are planned in student ID order against one aggregate basis.
     * Only bounded historical corrections are eligible; no current-rate cache
     * is mutated by a batch. */
    private static function batchInput(array $body):array
    {
        $items=$body['items']??null;
        if(!is_array($items)||!array_is_list($items)||!$items||count($items)>50)
            throw new AuthException(422,'حداکثر ۵۰ پرونده برای اصلاح گروهی انتخاب کنید.','INVALID_DISTANCE_BATCH');
        $out=[];
        foreach($items as $item){
            if(!is_array($item)||!is_int($item['studentId']??null)||$item['studentId']<1||isset($out[$item['studentId']]))
                throw new AuthException(422,'شناسه دانش‌آموز نامعتبر یا تکراری است.','INVALID_DISTANCE_BATCH');
            $out[$item['studentId']]=self::input($item);
        }
        ksort($out,SORT_NUMERIC);return $out;
    }

    private static function batchPlan(PDO $pdo,int $aid,array $items):array
    {
        $plans=[];$rows=[];$prior=[];$debt=0;$gross=0;$deductions=0;$net=0;$blocked=0;
        foreach($items as $sid=>$input){
            try{
                $p=self::plan($pdo,$aid,$sid,$input,$prior);
                if(empty($p['historical']))
                    throw new AuthException(409,'اصلاح گروهی این مسیر فقط برای بازه خاتمه‌یافته است؛ اصلاح جاری را جداگانه ثبت کنید.','DISTANCE_BATCH_HISTORICAL_ONLY');
            }catch(AuthException $e){
                if($e->status>=500)throw $e;
                $rows[]=['studentId'=>$sid,'status'=>'blocked','code'=>$e->codeName,'message'=>$e->getMessage()];
                $blocked++;continue;
            }
            $plans[$sid]=$p;$rows[]=['status'=>'ready']+self::summary($p);
            $debt=Math\FractionOverflowGuard::add($debt,$p['delta']);
            foreach($p['finalizedPayrollAdjustments'] as $a){
                $key=$a['documentId'].':'.$a['driverId'];
                $prior[$key][]=['gross'=>$a['grossDeltaIrr'],'deductible'=>$a['deductibleDeltaIrr'],'deductions'=>$a['deductionsDeltaIrr']];
                $gross=Math\FractionOverflowGuard::add($gross,$a['grossDeltaIrr']);
                $deductions=Math\FractionOverflowGuard::add($deductions,$a['deductionsDeltaIrr']);
                $net=Math\FractionOverflowGuard::add($net,$a['netDeltaIrr']);
            }
        }
        $summary=['items'=>$rows,'ready'=>count($plans),'blocked'=>$blocked,'studentDebtDeltaIrr'=>$debt,
            'grossDeltaIrr'=>$gross,'deductionsDeltaIrr'=>$deductions,'netDeltaIrr'=>$net,'readOnly'=>true];
        $summary['previewFingerprint']=hash('sha256',json_encode([$items,$summary],JSON_THROW_ON_ERROR));
        return ['plans'=>$plans,'summary'=>$summary];
    }

    private static function batchSchema(PDO $pdo):void
    {
        try{$pdo->query('SELECT id FROM historical_distance_batches LIMIT 0');}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;
            throw new AuthException(503,'میگریشن اصلاح گروهی مسافت تاریخی لازم است.','DISTANCE_BATCH_SCHEMA_REQUIRED');}
    }

    public static function batchPreview(int $uid,int $aid,array $body):array
    {
        self::scope($uid,$aid);$items=self::batchInput($body);
        return OperationsService::transaction(static function(PDO $pdo)use($aid,$items){
            self::batchSchema($pdo);$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);
            return self::batchPlan($pdo,$aid,$items)['summary'];
        });
    }

    public static function batchApply(int $uid,int $aid,array $body):array
    {
        self::scope($uid,$aid);$items=self::batchInput($body);
        $key=$body['requestKey']??null;$fingerprint=$body['previewFingerprint']??null;
        if(($body['confirmed']??null)!==true||!is_string($key)||!preg_match('/^[a-zA-Z0-9-]{16,80}$/D',$key)
            ||!is_string($fingerprint)||!preg_match('/^[a-f0-9]{64}$/D',$fingerprint))
            throw new AuthException(422,'تأیید صریح و پیش‌نمایش گروهی لازم است.','DISTANCE_BATCH_CONFIRMATION_REQUIRED');
        $requestHash=hash('sha256',json_encode($items,JSON_THROW_ON_ERROR));
        return OperationsService::transaction(static function(PDO $pdo)use($uid,$aid,$items,$key,$fingerprint,$requestHash){
            self::batchSchema($pdo);$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);
            $q=$pdo->prepare('SELECT id,request_hash,result_json FROM historical_distance_batches WHERE agency_id=? AND request_key=? FOR UPDATE');
            $q->execute([$aid,$key]);$old=$q->fetch(PDO::FETCH_ASSOC);
            if($old){
                if(!hash_equals($old['request_hash'],$requestHash))
                    throw new AuthException(409,'شناسه گروه قبلاً برای پرونده‌های دیگری مصرف شده است.','DISTANCE_BATCH_REQUEST_CONFLICT');
                return json_decode($old['result_json'],true,512,JSON_THROW_ON_ERROR)+['alreadyApplied'=>true];
            }
            $batch=self::batchPlan($pdo,$aid,$items);$summary=$batch['summary'];
            if($summary['blocked']||!hash_equals($summary['previewFingerprint'],$fingerprint))
                throw new AuthException(409,'پیش‌نمایش گروه تغییر کرده یا پرونده مسدود دارد؛ هیچ اصلاحی ثبت نشد.','DISTANCE_BATCH_PREVIEW_STALE');
            $result=[];
            foreach($batch['plans'] as $sid=>$p){
                $rowKey='batch-'.hash('sha256',$aid.'|'.$key.'|'.$sid);
                $q=$pdo->prepare("SELECT id FROM vehicle_class_changes WHERE agency_id=? AND JSON_UNQUOTE(JSON_EXTRACT(decision_snapshot,'$.requestKey'))=? FOR UPDATE");
                $q->execute([$aid,$rowKey]);
                if($q->fetchColumn())throw new AuthException(409,'شناسه یکی از اصلاحات قبلاً مصرف شده است.','DISTANCE_BATCH_REQUEST_CONFLICT');
                $result[]=['studentId'=>$sid]+FinancialReconstructionService::applyHistoricalDistance($pdo,$uid,$aid,$p,$rowKey);
            }
            $saved=['items'=>$result,'summary'=>$summary,'applied'=>count($result),
                'datedPayroll'=>PayrollDatedTariffPolicy::reconcile($pdo,$uid,$aid)];
            $pdo->prepare('INSERT INTO historical_distance_batches(agency_id,request_key,request_hash,preview_hash,result_json,created_by) VALUES(?,?,?,?,?,?)')
                ->execute([$aid,$key,$requestHash,$fingerprint,json_encode($saved,JSON_THROW_ON_ERROR),$uid]);
            return $saved+['alreadyApplied'=>false];
        });
    }

    public static function history(int $uid,int $aid,int $sid): array {
        self::scope($uid,$aid);
        $pdo=\ServiceYar\Database\Connection::get();
        $reconstructionDebt=FinancialReconstructionService::schemaReady($pdo)?"+COALESCE((SELECT SUM(a.amount_irr)
            FROM financial_reconstruction_student_debt_adjustments a JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id
            WHERE r.agency_id=ch.agency_id AND r.source_type='student_distance' AND r.source_id=ch.id
              AND r.status='applied' AND a.student_id=CAST(JSON_UNQUOTE(JSON_EXTRACT(ch.decision_snapshot,'$.studentId')) AS UNSIGNED)),0)":"";
        $q=$pdo->prepare("SELECT ch.id,ch.created_at,ch.created_by,ch.decision_snapshot,
            (COALESCE((SELECT SUM(d.amount_irr) FROM vehicle_class_debt_adjustments d WHERE d.change_id=ch.id AND d.agency_id=ch.agency_id),0)$reconstructionDebt) AS adjustment_irr,
            (SELECT COUNT(*) FROM vehicle_class_rate_periods p WHERE p.change_id=ch.id AND p.agency_id=ch.agency_id AND p.applied_at IS NULL) AS pending_rates
            FROM vehicle_class_changes ch WHERE ch.agency_id=?
            AND JSON_UNQUOTE(JSON_EXTRACT(ch.decision_snapshot,'$.source'))='student_distance'
            AND JSON_UNQUOTE(JSON_EXTRACT(ch.decision_snapshot,'$.studentId'))=? ORDER BY ch.id DESC LIMIT 100");
        $q->execute([$aid,(string)$sid]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$row){$row['decision']=json_decode($row['decision_snapshot'],true,512,JSON_THROW_ON_ERROR);unset($row['decision_snapshot']);}
        unset($row);return $rows;
    }

    public static function apply(int $uid,int $aid,int $sid,array $body): array {
        self::scope($uid,$aid);$input=self::input($body);
        $key=$body['requestKey']??null;
        if(($body['confirmed']??null)!==true||!is_string($key)||!preg_match('/^[a-zA-Z0-9-]{16,80}$/D',$key)||!is_string($body['previewFingerprint']??null))
            throw new AuthException(422,'پیش‌نمایش، شناسه درخواست و تأیید صریح الزامی است.','DISTANCE_CONFIRMATION_REQUIRED');
        return OperationsService::transaction(function(PDO $pdo)use($uid,$aid,$sid,$body,$input,$key){
            // The request key is agency-scoped, not student-scoped. Lock the
            // tenant before the student so concurrent cross-student retries
            // cannot both pass the JSON-ledger lookup.
            $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);
            // Serialize requests for this student, including duplicate retries.
            $q=$pdo->prepare('SELECT id FROM students WHERE id=? AND agency_id=? FOR UPDATE');$q->execute([$sid,$aid]);
            if(!$q->fetchColumn())throw new AuthException(404,'دانش‌آموز یافت نشد.','STUDENT_NOT_FOUND');
            $q=$pdo->prepare("SELECT id,decision_snapshot FROM vehicle_class_changes WHERE agency_id=? AND JSON_UNQUOTE(JSON_EXTRACT(decision_snapshot,'$.source'))='student_distance' AND JSON_UNQUOTE(JSON_EXTRACT(decision_snapshot,'$.requestKey'))=?");
            $q->execute([$aid,$key]);$old=$q->fetch(PDO::FETCH_ASSOC);
            if($old){
                $decision=json_decode($old['decision_snapshot'],true,512,JSON_THROW_ON_ERROR);
                if(($decision['studentId']??null)!==$sid||($decision['input']??null)!==$input)
                    throw new AuthException(409,'شناسه درخواست قبلاً برای تغییر دیگری استفاده شده است.','DISTANCE_REQUEST_CONFLICT');
                return ['changeId'=>(int)$old['id'],'alreadyApplied'=>true];
            }
            $p=self::plan($pdo,$aid,$sid,$input);
            if(!hash_equals($p['fingerprint'],$body['previewFingerprint']))
                throw new AuthException(409,'اطلاعات مالی تغییر کرده است؛ پیش‌نمایش جدید بگیرید.','DISTANCE_PREVIEW_STALE');
            $result=!empty($p['historical'])
                ?FinancialReconstructionService::applyHistoricalDistance($pdo,$uid,$aid,$p,$key)
                :VehicleClassChangeWorkflow::applyStudentDistance($pdo,$uid,$aid,$p,$key);
            return $result+['preview'=>self::summary($p),'alreadyApplied'=>false,
                'datedPayroll'=>PayrollDatedTariffPolicy::reconcile($pdo,$uid,$aid)];
        });
    }
}
