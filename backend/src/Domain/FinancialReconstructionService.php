<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/**
 * Documentary reconstruction of an approved, effective-dated driver handover.
 * No mutation of finalized financial documents. Rates and liabilities remain
 * independently sourced; the driver base is never mistaken for parent tuition.
 */
final class FinancialReconstructionService
{
    private static function json(mixed $value):string
    {
        return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    }

    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM financial_reconstruction_runs LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }

    private static function access(int $user,int $agency,bool $write):PDO
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.'.($write?'manage':'view'));
        Authorization::requirePermission($user,'finance.'.($write?'manage':'view'));
        $pdo=Connection::get();
        FinancialProductionReadiness::requireReady($pdo);
        if(!self::schemaReady($pdo)||!ServiceDriverTransitions::schemaReady($pdo)||
            !PayrollAssignmentDates::schemaReady($pdo)||!VehicleClassSchema::exists($pdo))
            throw new AuthException(503,'مهاجرت‌های تاریخچه نرخ، خدمت و بازسازی مالی را اجرا کنید.','FINANCIAL_RECONSTRUCTION_SCHEMA_REQUIRED');
        return $pdo;
    }

    private static function scope(array $request):array
    {
        $id=filter_var($request['changeRequestId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $version=filter_var($request['version']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
        $historicalClass=$request['historicalVehicleClass']??null;
        $newClass=$request['newVehicleClass']??null;
        foreach([$historicalClass,$newClass] as $choice){
            if($choice!==null&&!in_array((string)$choice,['1','2','3'],true))
                throw new AuthException(422,'کلاس تاریخی باید یکی از ۱، ۲ یا ۳ باشد.','INVALID_HISTORICAL_CLASS');
        }
        $evidence=trim((string)($request['historicalEvidence']??''));
        if(($historicalClass!==null||$newClass!==null)
            &&(mb_strlen($evidence)<10||mb_strlen($evidence)>500))
            throw new AuthException(422,'برای تأیید کلاس تاریخی، مرجع مستند ۱۰ تا ۵۰۰ نویسه لازم است.','HISTORICAL_CLASS_EVIDENCE_REQUIRED');
        if($id===false||$version===false)
            throw new AuthException(422,'شناسه درخواست تغییر یا نسخه معتبر نیست.','INVALID_RECONSTRUCTION_SCOPE');
        return ['changeRequestId'=>(int)$id,'version'=>(int)$version,
            'historicalVehicleClass'=>$historicalClass===null?null:(int)$historicalClass,
            'newVehicleClass'=>$newClass===null?null:(int)$newClass,
            'historicalEvidence'=>$evidence];
    }

    /** Evidence is intentionally read from dated sources, not from services.driver_id. */
    private static function source(PDO $pdo,int $agency,int $id):array
    {
        $q=$pdo->prepare("SELECT dc.id,dc.agency_id,dc.service_id,dc.old_driver_id,dc.new_driver_id,
            dc.reviewed_at,dc.partial_transfer,dc.target_service_id,
            t.old_last_service_date,t.new_first_service_date,t.id AS transition_id
            FROM driver_changes dc
            LEFT JOIN service_driver_transitions t ON t.driver_change_id=dc.id AND t.agency_id=dc.agency_id
            WHERE dc.agency_id=? AND dc.id=? AND dc.status='approved'");
        $q->execute([$agency,$id]);$source=$q->fetch(PDO::FETCH_ASSOC);
        if(!$source)throw new AuthException(404,'درخواست تغییر راننده تأییدشده یافت نشد.','DRIVER_CHANGE_NOT_APPROVED');
        if((int)$source['partial_transfer']===1)
            throw new AuthException(409,'برای انتقال بخشی از دانش‌آموزان، بازسازی باید بر اساس سوابق جداگانه سرویس مقصد انجام شود.','PARTIAL_TRANSFER_RECONSTRUCTION_REQUIRES_SERVICE_EVENT');
        if(!$source['transition_id'])
            throw new AuthException(409,'این تغییر فاقد سند تاریخ پایان و شروع واقعی خدمت است.','UNDATED_DRIVER_CHANGE');
        $q=$pdo->prepare("SELECT sv.id,sv.fee_source,sv.status,sv.is_active,
            od.first_name AS old_first,od.last_name AS old_last,nd.first_name AS new_first,nd.last_name AS new_last,
            ov.tariff_vehicle_class AS current_old_class,nv.tariff_vehicle_class AS current_new_class
            FROM services sv
            JOIN drivers od ON od.id=? AND od.agency_id=sv.agency_id
            JOIN drivers nd ON nd.id=? AND nd.agency_id=sv.agency_id
            LEFT JOIN vehicles ov ON ov.id=od.vehicle_id AND ov.agency_id=sv.agency_id
            LEFT JOIN vehicles nv ON nv.id=nd.vehicle_id AND nv.agency_id=sv.agency_id
            WHERE sv.agency_id=? AND sv.id=?");
        $q->execute([(int)$source['old_driver_id'],(int)$source['new_driver_id'],$agency,(int)$source['service_id']]);
        $service=$q->fetch(PDO::FETCH_ASSOC);
        if(!$service)throw new AuthException(409,'سرویس یا راننده تاریخی یافت نشد.','MISSING_DRIVER_EVIDENCE');
        $q=$pdo->prepare("SELECT vc.id,vc.old_vehicle_class,vc.new_vehicle_class,vc.created_at
            FROM vehicle_class_changes vc
            WHERE vc.agency_id=? AND JSON_UNQUOTE(JSON_EXTRACT(vc.decision_snapshot,'$.driverChangeId'))=?
            ORDER BY vc.id DESC");
        $q->execute([$agency,(string)$id]);$classEvidence=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($classEvidence)>1)
            throw new AuthException(409,'بیش از یک تغییر کلاس برای همین انتقال ثبت شده است.','AMBIGUOUS_CLASS_HANDOVER');
        return ['change'=>$source,'service'=>$service,'classEvidence'=>$classEvidence[0]??null];
    }

    private static function historicalClass(array $context,?int $confirmedOld,?int $confirmedNew):array
    {
        $document=$context['classEvidence'];
        $old=$document?($document['old_vehicle_class']===null?0:(int)$document['old_vehicle_class']):0;
        $new=$document?(int)$document['new_vehicle_class']:0;
        $source=$document?'signed_vehicle_class_change':'unresolved';
        // Never reinterpret the *current* vehicle link as proof of a historical
        // class. If there was no class-change document, confirm both sides once.
        if(!in_array($old,[1,2,3],true)&&$confirmedOld!==null){
            $old=$confirmedOld;$source='one_time_historical_class_evidence';
        }
        if(!in_array($new,[1,2,3],true)&&$confirmedNew!==null){
            $new=$confirmedNew;$source='one_time_historical_class_evidence';
        }
        if($document && (
            ($confirmedOld!==null&&$confirmedOld!==$old)||
            ($confirmedNew!==null&&$confirmedNew!==$new)))
            throw new AuthException(409,'کلاس تأییدشده با تاریخچه امضاشده خودرو مطابقت ندارد.','HISTORICAL_CLASS_EVIDENCE_CONFLICT');
        if(!in_array($old,[1,2,3],true)||!in_array($new,[1,2,3],true))
            throw new AuthException(409,'کلاس تاریخی معتبر راننده قبلی/جدید یافت نشد؛ هر دو کلاس را با سند یک بار تأیید کنید.','HISTORICAL_CLASS_CONFIRMATION_REQUIRED');
        return ['old'=>$old,'new'=>$new,'source'=>$source];
    }

    private static function signedRates(PDO $pdo,int $agency,int $service,int $student,?int $classChange):array
    {
        if(!$classChange)return [];
        $q=$pdo->prepare("SELECT subject_type,old_monthly_irr,new_monthly_irr,
            old_class,new_class,effective_date,calculation_snapshot
            FROM vehicle_class_rate_periods
            WHERE agency_id=? AND service_id=? AND subject_id=? AND change_id=?
            ORDER BY id");
        $q->execute([$agency,$service,$student,$classChange]);$found=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$found[$row['subject_type']]=$row;
        return $found;
    }

    /** Return a deterministic preview; no financial write is performed here. */
    private static function build(PDO $pdo,int $agency,array $scope):array
    {
        $context=self::source($pdo,$agency,$scope['changeRequestId']);
        $change=$context['change'];$service=$context['service'];$serviceId=(int)$change['service_id'];
        $oldEnd=(string)$change['old_last_service_date'];$newStart=(string)$change['new_first_service_date'];
        EffectiveDatedFinancialTimeline::date($oldEnd);
        EffectiveDatedFinancialTimeline::date($newStart);
        if($oldEnd >= $newStart)throw new AuthException(409,'تاریخ‌های خدمت هم‌پوشانی دارند.','OVERLAPPING_DRIVER_HANDOVER');
        $class=self::historicalClass($context,$scope['historicalVehicleClass'],$scope['newVehicleClass']);
        // Only students with documentary service-day membership are considered.
        $q=$pdo->prepare("SELECT DISTINCT st.*,sc.school_type,sc.education_levels
            FROM service_assignment_effective_dates ad
            JOIN students st ON st.id=ad.student_id AND st.agency_id=ad.agency_id
            JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
            WHERE ad.agency_id=? AND ad.service_id=?
              AND ad.effective_from<=? AND (ad.effective_to IS NULL OR ad.effective_to>=?)
            ORDER BY st.id");
        $q->execute([$agency,$serviceId,$newStart,$oldEnd]);
        $students=$q->fetchAll(PDO::FETCH_ASSOC);
        if(!$students)throw new AuthException(409,'هیچ بازه خدمت مستندی برای دانش‌آموزان این انتقال وجود ندارد.','MISSING_DOCUMENTED_MEMBERSHIP');
        $membership=$pdo->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
            WHERE agency_id=? AND service_id=? AND student_id=? ORDER BY effective_from');
        $contracts=$pdo->prepare("SELECT m.academic_year,m.invoice_id,c.id AS contract_id,c.start_date,c.end_date,c.amount AS contract_amount,
            i.amount AS invoice_amount
            FROM student_contract_invoices m
            JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id AND c.status<>'cancelled'
            JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=m.agency_id AND i.status<>'cancelled'
            WHERE m.agency_id=? AND m.student_id=?
            ORDER BY m.id DESC");
        $existing=$pdo->prepare("SELECT COALESCE(SUM(a.amount_irr),0)
            FROM vehicle_class_debt_adjustments a WHERE a.agency_id=? AND a.service_id=?
              AND a.student_id=? AND a.change_id=?");
        // A later version posts only the difference from all earlier applied
        // versions. Agency locking in approve/apply serializes these reads.
        $prior=$pdo->prepare("SELECT COALESCE(SUM(a.amount_irr),0)
            FROM financial_reconstruction_student_debt_adjustments a
            JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id
            WHERE a.agency_id=? AND r.source_type='driver_change' AND r.source_id=?
              AND r.status='applied' AND r.version<>? AND a.student_id=? AND a.academic_year=?");
        $laterHandover=$pdo->prepare("SELECT 1 FROM service_driver_transitions
            WHERE agency_id=? AND service_id=? AND driver_change_id<>?
              AND new_first_service_date>? AND old_last_service_date<? LIMIT 1");
        $rows=[];$adjustments=[];$summaries=[];$grossByDriver=[];$grossParts=[];$totalDelta=0;
        foreach($students as $student){
            $studentId=(int)$student['id'];
            $contracts->execute([$agency,$studentId]);
            $matches=$contracts->fetchAll(PDO::FETCH_ASSOC);
            // The dated contract, not the student's current academic year,
            // identifies the historical accounting period.
            $matches=array_values(array_filter($matches,static fn(array $r):bool=>
                (string)$r['start_date']<=$oldEnd && (string)$r['end_date']>=$newStart));
            if(count($matches)!==1)
                throw new AuthException(409,'برای همه دانش‌آموزان باید دقیقاً یک قرارداد و فاکتور مستند در سال تحصیلی وجود داشته باشد.','HISTORICAL_CONTRACT_REQUIRED',
                    ['studentId'=>$studentId]);
            $contract=$matches[0];
            $year=ContractBilling::year((string)$contract['academic_year']);
            $start=(string)$contract['start_date'];$end=(string)$contract['end_date'];
            if($start===''||$end===''||$end<$start)
                throw new AuthException(409,'تاریخ‌های قرارداد معتبر نیستند.','INVALID_HISTORICAL_CONTRACT');
            if($start>$oldEnd||$end<$newStart)
                throw new AuthException(409,'قرارداد دانش‌آموز بازه تغییر راننده را پوشش نمی‌دهد.','CONTRACT_HANDOVER_MISMATCH',
                    ['studentId'=>$studentId]);
            $laterHandover->execute([$agency,$serviceId,$scope['changeRequestId'],$newStart,$end]);
            if($laterHandover->fetchColumn())
                throw new AuthException(409,'تغییر راننده دیگری در همین قرارداد وجود دارد؛ بازسازی مستقل مجاز نیست.','MULTIPLE_HANDOVERS_REQUIRE_TIMELINE');
            $membership->execute([$agency,$serviceId,$studentId]);$periods=$membership->fetchAll(PDO::FETCH_ASSOC);
            // The assignment may have several dated rows for the old and new
            // driver, but each must have an explicit start; never guess one.
            if(!$periods||$periods[0]['effective_from']>$start)
                throw new AuthException(409,'شروع واقعی خدمت پیش از انتقال مستند نشده است.','HISTORICAL_ASSIGNMENT_START_REQUIRED',
                    ['studentId'=>$studentId]);
            // The single-handover implementation cannot safely assign a full
            // contract if a pupil has an unrelated gap or early termination.
            EffectiveDatedFinancialTimeline::assertHandoverMembership($periods,$start,$end,$oldEnd,$newStart);
            $signed=self::signedRates($pdo,$agency,$serviceId,$studentId,
                $context['classEvidence']?(int)$context['classEvidence']['id']:null);
            $completeSigned=isset($signed['student_debt']['old_monthly_irr'],$signed['student_debt']['new_monthly_irr'],
                $signed['driver_pay']['old_monthly_irr'],$signed['driver_pay']['new_monthly_irr']);
            // Current distance, fee source and school do not prove historical rates.
            // Do not silently use today's tariff even after class confirmation.
            if(!$completeSigned)
                throw new AuthException(409,'نرخ تاریخی کامل و مستند والدین و راننده یافت نشد.','HISTORICAL_RATE_EVIDENCE_REQUIRED',
                    ['studentId'=>$studentId]);
            $oldParent=(int)$signed['student_debt']['old_monthly_irr'];
            $newParent=(int)$signed['student_debt']['new_monthly_irr'];
            $oldDriver=(int)$signed['driver_pay']['old_monthly_irr'];
            $newDriver=(int)$signed['driver_pay']['new_monthly_irr'];
            if(min($oldParent,$newParent,$oldDriver,$newDriver)<0)
                throw new AuthException(409,'نرخ منفی در سند تاریخی وجود دارد.','INVALID_HISTORICAL_RATE');
            $endExclusive=EffectiveDatedFinancialTimeline::next($end);
            $segments=EffectiveDatedFinancialTimeline::handover($start,$endExclusive,$oldEnd,$newStart,
                (int)$change['old_driver_id'],(int)$change['new_driver_id'],$class['old'],$class['new']);
            $lineRows=[];
            foreach($segments as $segment){
                $driver=(int)$segment['driverId'];
                // Contractual parent tuition remains subject to its own refund policy
                // during a no-driver gap; only driver entitlement must be zero.
                $parent=$driver===(int)$change['old_driver_id']?$oldParent:($driver===0?$oldParent:$newParent);
                $driverRate=$driver===(int)$change['old_driver_id']?$oldDriver:($driver===0?0:$newDriver);
                $billableDays=ContractBilling::quote($year,$segment['from'],
                    EffectiveDatedFinancialTimeline::date((new \DateTimeImmutable($segment['to']))->modify('-1 day')->format('Y-m-d')),0)['days'];
                $grossExact=(new Math\Fraction($driverRate))->mul(new Math\Fraction($billableDays,30));
                if($driver>0){
                    $grossByDriver[$driver]=($grossByDriver[$driver]??new Math\Fraction(0))->add($grossExact);
                    $grossParts[$driver][count($rows)+count($lineRows)]=$grossExact;
                }
                $lineRows[]=$segment+[
                    'serviceId'=>$serviceId,'studentId'=>$studentId,'parentMonthlyIrr'=>$parent,
                    'driverMonthlyIrr'=>$driverRate,'grossIrr'=>0,'grossExact'=>(string)$grossExact,
                    'distanceKm'=>$student['tariff_distance_km'],
                    'rateSource'=>$signed?'signed_vehicle_class_rate_period':'documented_'. $class['source']];
            }
            $existing->execute([$agency,$serviceId,$studentId,(int)($context['classEvidence']['id']??0)]);
            $alreadyPosted=(int)$existing->fetchColumn();
            $prior->execute([$agency,$scope['changeRequestId'],$scope['version'],$studentId,$year]);
            $previousReconstruction=(int)$prior->fetchColumn();
            $effectiveFrom=max($newStart,$start);
            $proposed=ContractBilling::quote($year,$effectiveFrom,$end,$newParent)['amount']
                -ContractBilling::quote($year,$effectiveFrom,$end,$oldParent)['amount'];
            // An auto-posted class-change adjustment already affects the account.
            // Post only the residual, never the gross proposed difference again.
            $delta=$proposed-$alreadyPosted-$previousReconstruction;
            $totalDelta+=$delta;
            $rows=array_merge($rows,$lineRows);
            $adjustments[]=[
                'studentId'=>$studentId,'studentName'=>trim($student['first_name'].' '.$student['last_name']),
                'academicYear'=>$year,'contractId'=>(int)$contract['contract_id'],
                'invoiceId'=>(int)$contract['invoice_id'],'serviceId'=>$serviceId,
                'effectiveFrom'=>$effectiveFrom,'oldClass'=>$class['old'],'newClass'=>$class['new'],
                'oldParentMonthlyIrr'=>$oldParent,'newParentMonthlyIrr'=>$newParent,
                'oldDriverMonthlyIrr'=>$oldDriver,'newDriverMonthlyIrr'=>$newDriver,
                'alreadyPostedIrr'=>$alreadyPosted,'previousReconstructionIrr'=>$previousReconstruction,'proposedDeltaIrr'=>$proposed,'residualDeltaIrr'=>$delta];
            $summaries[]=['studentId'=>$studentId,'daysWithoutDriver'=>EffectiveDatedFinancialTimeline::days(
                EffectiveDatedFinancialTimeline::next($oldEnd),$newStart),'segments'=>$lineRows];
        }
        // Allocate only after the exact driver total is known. Both persisted
        // lines and student summaries must use the same allocated rials.
        foreach($grossParts as $driver=>$parts){
            foreach(MoneyRoundingPolicy::allocateRemainder($parts,$grossByDriver[$driver]) as $index=>$amount)
                $rows[$index]['grossIrr']=$amount;
        }
        $byStudent=[];
        foreach($rows as $row)$byStudent[$row['studentId']][]=$row;
        foreach($summaries as &$summary)$summary['segments']=$byStudent[$summary['studentId']];
        unset($summary);
        $plan=['sourceType'=>'driver_change','sourceId'=>(int)$change['id'],'version'=>$scope['version'],
            'serviceId'=>$serviceId,'oldDriverId'=>(int)$change['old_driver_id'],'newDriverId'=>(int)$change['new_driver_id'],
            'oldDriverName'=>trim($service['old_first'].' '.$service['old_last']),
            'newDriverName'=>trim($service['new_first'].' '.$service['new_last']),
            'previousEnd'=>$oldEnd,'effectiveStart'=>$newStart,
            'oldVehicleClass'=>$class['old'],'newVehicleClass'=>$class['new'],
            'vehicleClassEvidence'=>$class['source'],'students'=>$summaries,'adjustments'=>$adjustments,
            'grossByDriver'=>array_map(static fn(Math\Fraction $amount):int=>MoneyRoundingPolicy::roundFinal($amount),$grossByDriver),'studentDebtDeltaIrr'=>$totalDelta,'lines'=>$rows,
            'originalDocumentsPreserved'=>true,'idempotencyVersion'=>$scope['version']];
        $plan['evidenceHash']=hash('sha256',self::json([$scope,$context,$students,$plan]));
        return $plan;
    }

    private static function audit(PDO $pdo,int $run,int $agency,int $source,string $action,int $user,string $hash,array $details=[]):void
    {
        $pdo->prepare('INSERT INTO financial_reconstruction_audit
            (run_id,agency_id,source_type,source_id,action,user_id,evidence_hash,detail_json)
            VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$run,$agency,'driver_change',$source,$action,$user,$hash,self::json($details)]);
    }

    public static function validate(int $user,int $agency,array $request):array
    {
        $scope=self::scope($request);$pdo=self::access($user,$agency,false);
        return self::build($pdo,$agency,$scope);
    }

    public static function preview(int $user,int $agency,array $request):array
    {
        $scope=self::scope($request);$pdo=self::access($user,$agency,false);
        Authorization::requirePermission($user,'services.manage');
        Authorization::requirePermission($user,'finance.manage');
        $plan=self::build($pdo,$agency,$scope);
        $key=hash('sha256','driver_change|'.$agency.'|'.$scope['changeRequestId'].'|'.$scope['version']);
        $json=self::json($plan);
        $pdo->prepare("INSERT INTO financial_reconstruction_runs
            (agency_id,source_type,source_id,version,request_key,status,evidence_hash,options_json,preview_json,created_by)
            VALUES(?,'driver_change',?,? ,?,'preview',?,?,?,?)
            ON DUPLICATE KEY UPDATE
              evidence_hash=IF(status IN ('draft','preview','failed'),VALUES(evidence_hash),evidence_hash),
              preview_json=IF(status IN ('draft','preview','failed'),VALUES(preview_json),preview_json),
              options_json=IF(status IN ('draft','preview','failed'),VALUES(options_json),options_json),
              status=IF(status IN ('draft','preview','failed'),'preview',status)")
            ->execute([$agency,$scope['changeRequestId'],$scope['version'],$key,$plan['evidenceHash'],
                self::json($scope),$json,$user]);
        $q=$pdo->prepare("SELECT id,status,evidence_hash,preview_json FROM financial_reconstruction_runs
            WHERE agency_id=? AND source_type='driver_change' AND source_id=? AND version=?");
        $q->execute([$agency,$scope['changeRequestId'],$scope['version']]);$run=$q->fetch(PDO::FETCH_ASSOC);
        if(!$run)throw new \LogicException('Failed to store reconstruction preview');
        self::audit($pdo,(int)$run['id'],$agency,$scope['changeRequestId'],'preview',$user,$plan['evidenceHash']);
        $stored=json_decode((string)$run['preview_json'],true,512,JSON_THROW_ON_ERROR);
        return $stored+['runId'=>(int)$run['id'],'status'=>$run['status'],'currentEvidenceHash'=>$plan['evidenceHash']];
    }

    public static function approve(int $user,int $agency,array $request):array
    {
        $scope=self::scope($request);self::access($user,$agency,true);
        $fingerprint=$request['evidenceHash']??null;
        if(($request['confirmed']??false)!==true||!is_string($fingerprint)||
            !preg_match('/^[a-f0-9]{64}$/D',$fingerprint))
            throw new AuthException(422,'پیش‌نمایش و تأیید مالی معتبر الزامی است.','RECONSTRUCTION_CONFIRMATION_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$scope,$fingerprint):array{
            $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$agency]);
            $q=$pdo->prepare("SELECT * FROM financial_reconstruction_runs
                WHERE agency_id=? AND source_type='driver_change' AND source_id=? AND version=? FOR UPDATE");
            $q->execute([$agency,$scope['changeRequestId'],$scope['version']]);$run=$q->fetch(PDO::FETCH_ASSOC);
            if(!$run)throw new AuthException(404,'ابتدا پیش‌نمایش مالی تهیه کنید.','RECONSTRUCTION_PREVIEW_REQUIRED');
            if($run['status']==='applied')return ['runId'=>(int)$run['id'],'status'=>'applied','alreadyApplied'=>true];
            if($run['status']==='approved'&&hash_equals((string)$run['evidence_hash'],$fingerprint))
                return ['runId'=>(int)$run['id'],'status'=>'approved','alreadyApproved'=>true];
            if($run['status']!=='preview'||!hash_equals((string)$run['evidence_hash'],$fingerprint))
                throw new AuthException(409,'نسخه پیش‌نمایش تغییر کرده است.','STALE_RECONSTRUCTION_PREVIEW');
            $plan=self::build($pdo,$agency,$scope);
            if(!hash_equals($fingerprint,$plan['evidenceHash']))
                throw new AuthException(409,'اطلاعات مالی تغییر کرده است. دوباره پیش‌نمایش بگیرید.','STALE_RECONSTRUCTION_PREVIEW');
            $pdo->prepare("UPDATE financial_reconstruction_runs SET status='approved',
                approved_by=?,approved_at=UTC_TIMESTAMP(6) WHERE id=?")
                ->execute([$user,$run['id']]);
            self::audit($pdo,(int)$run['id'],$agency,$scope['changeRequestId'],'approve',$user,$fingerprint);
            return ['runId'=>(int)$run['id'],'status'=>'approved','evidenceHash'=>$fingerprint];
        });
    }

    public static function apply(int $user,int $agency,array $request):array
    {
        $scope=self::scope($request);self::access($user,$agency,true);
        $hash=$request['evidenceHash']??null;
        if(($request['confirmed']??false)!==true||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))
            throw new AuthException(422,'تأیید آگاهانه اثر مالی لازم است.','RECONSTRUCTION_CONFIRMATION_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$scope,$hash):array{
            $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$agency]);
            $q=$pdo->prepare("SELECT * FROM financial_reconstruction_runs
                WHERE agency_id=? AND source_type='driver_change' AND source_id=? AND version=? FOR UPDATE");
            $q->execute([$agency,$scope['changeRequestId'],$scope['version']]);$run=$q->fetch(PDO::FETCH_ASSOC);
            if(!$run)throw new AuthException(404,'پیش‌نمایش یافت نشد.','RECONSTRUCTION_PREVIEW_REQUIRED');
            if($run['status']==='applied')return ['runId'=>(int)$run['id'],'status'=>'applied','alreadyApplied'=>true];
            if($run['status']!=='approved'||!hash_equals((string)$run['evidence_hash'],$hash))
                throw new AuthException(409,'ابتدا نسخه فعلی را تأیید مالی کنید.','RECONSTRUCTION_APPROVAL_REQUIRED');
            $plan=self::build($pdo,$agency,$scope);
            if(!hash_equals($hash,$plan['evidenceHash']))
                throw new AuthException(409,'اطلاعات مالی از زمان تأیید تغییر کرده است.','STALE_RECONSTRUCTION_PREVIEW');
            $id=(int)$run['id'];
            $line=$pdo->prepare('INSERT INTO financial_reconstruction_lines
                (run_id,agency_id,service_id,student_id,driver_id,effective_from,effective_to,
                 vehicle_class,distance_km,rate_source,parent_monthly_irr,driver_monthly_irr,
                 payroll_gross_irr,evidence_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $pay=$pdo->prepare('INSERT INTO financial_reconstruction_payroll_adjustments
                (run_id,agency_id,service_id,student_id,driver_id,effective_from,effective_to,gross_irr,evidence_json)
                VALUES(?,?,?,?,?,?,?,?,?)');
            foreach($plan['lines'] as $r){
                $line->execute([$id,$agency,$r['serviceId'],$r['studentId'],$r['driverId']?:null,$r['from'],$r['to'],
                    $r['vehicleClass']?:null,$r['distanceKm'],$r['rateSource'],$r['parentMonthlyIrr'],
                    $r['driverMonthlyIrr'],$r['grossIrr'],self::json($r)]);
                if($r['driverId'])
                    $pay->execute([$id,$agency,$r['serviceId'],$r['studentId'],$r['driverId'],$r['from'],$r['to'],
                        $r['grossIrr'],self::json($r)]);
            }
            $amend=$pdo->prepare('INSERT INTO financial_reconstruction_contract_amendments
                (run_id,agency_id,contract_id,student_id,effective_from,change_snapshot) VALUES(?,?,?,?,?,?)');
            $debt=$pdo->prepare('INSERT INTO financial_reconstruction_student_debt_adjustments
                (run_id,agency_id,student_id,academic_year,effective_from,amount_irr,evidence_json) VALUES(?,?,?,?,?,?,?)');
            $invoice=$pdo->prepare('INSERT INTO financial_reconstruction_invoice_adjustments
                (run_id,agency_id,invoice_id,student_id,effective_from,amount_irr) VALUES(?,?,?,?,?,?)');
            foreach($plan['adjustments'] as $a){
                $amend->execute([$id,$agency,$a['contractId'],$a['studentId'],$a['effectiveFrom'],self::json($a)]);
                if($a['residualDeltaIrr']!==0){
                    $debt->execute([$id,$agency,$a['studentId'],$a['academicYear'],$a['effectiveFrom'],
                        $a['residualDeltaIrr'],self::json($a)]);
                    $invoice->execute([$id,$agency,$a['invoiceId'],$a['studentId'],$a['effectiveFrom'],
                        $a['residualDeltaIrr']]);
                }
            }
            $pdo->prepare("UPDATE financial_reconstruction_runs SET status='applied',
                applied_by=?,applied_at=UTC_TIMESTAMP(6) WHERE id=? AND status='approved'")
                ->execute([$user,$id]);
            self::audit($pdo,$id,$agency,$scope['changeRequestId'],'apply',$user,$hash,
                ['students'=>count($plan['adjustments']),'residualDebtIrr'=>$plan['studentDebtDeltaIrr']]);
            OperationsService::audit($user,$agency,'financial_reconstruction_applied','driver_changes',$scope['changeRequestId']);
            return ['runId'=>$id,'status'=>'applied','alreadyApplied'=>false,
                'students'=>count($plan['adjustments']),'studentDebtDeltaIrr'=>$plan['studentDebtDeltaIrr']];
        });
    }

    /** Historical distance correction: all writes belong to the caller's locked
     * transaction. The signed rate stream supplies historical estimates; the
     * reconstruction ledger alone posts the debt, invoice link and appendix.
     * Finalized payroll documents are not changed by this operation. */
    public static function applyHistoricalDistance(PDO $pdo,int $user,int $agency,array $p,string $key):array
    {
        if(!$pdo->inTransaction()||empty($p['historical']))throw new \LogicException('Historical distance transaction required');
        $sid=(int)$p['student']['id'];$service=(int)$p['service']['id'];$driver=$p['driver'];
        $date=$p['input']['effectiveDate'];$end=$p['historicalEnd'];$e=$p['historicalEvidence'];$class=$e['vehicleClass'];
        $decision=['source'=>'student_distance','studentId'=>$sid,'input'=>$p['input'],'oldDistanceKm'=>$p['oldDistance'],
            'requestKey'=>$key,'approvedBy'=>$user,'historical'=>true,'historicalEnd'=>$end,
            'evidenceKind'=>$p['tariffArchive']?'archived_operator_attested_rate':(!empty($p['legacyEvidence'])?'signed_unchanged_agreement':'operator_documented_historical_rate'),
            'legacyEvidence'=>$p['legacyEvidence']??null,
            'resolvedHistoricalEvidence'=>$e,'tariffArchive'=>$p['tariffArchive'],
            'multiSegment'=>$p['multiSegment']??false,'historicalSegments'=>$p['historicalSegments']??[],
            'payrollReconciliationRequired'=>true];
        $vehicle=$p['vehicle']+['tariff_vehicle_class'=>$class];
        $q=$pdo->prepare("INSERT INTO vehicle_class_changes(agency_id,driver_id,vehicle_id,old_vehicle_model,new_vehicle_model,
            old_vehicle_class,new_vehicle_class,contract_effective_date,update_student_debt,student_debt_effective_date,
            update_driver_pay,driver_pay_effective_date,old_vehicle_snapshot,new_vehicle_snapshot,decision_snapshot,created_by)
            VALUES(?,?,?,?,?,?,?,?,1,?,1,?,?,?,?,?)");
        $q->execute([$agency,$driver,$vehicle['id'],$vehicle['model'],$vehicle['model'],$class,$class,$date,$date,$date,
            self::json($vehicle),self::json($vehicle),self::json($decision),$user]);
        $change=(int)$pdo->lastInsertId();
        $q=$pdo->prepare("INSERT INTO financial_reconstruction_runs(agency_id,source_type,source_id,version,request_key,status,evidence_hash,
            options_json,preview_json,created_by,approved_by,applied_by,approved_at,applied_at)
            VALUES(?,'student_distance',?,1,?,'applied',?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $q->execute([$agency,$change,hash('sha256','student_distance|'.$agency.'|'.$key),$p['fingerprint'],
            self::json($decision),self::json($p),$user,$user,$user]);
        $run=(int)$pdo->lastInsertId();
        $rate=$pdo->prepare("INSERT INTO vehicle_class_rate_periods(agency_id,change_id,subject_type,subject_id,service_id,effective_date,
            old_class,new_class,old_monthly_irr,new_monthly_irr,fee_source,calculation_snapshot,applied_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())");
        if(empty($p['multiSegment']))foreach(['student_debt'=>['oldParent','newParent'],'driver_pay'=>['oldDriver','newDriver']] as $type=>[$old,$new])
            $rate->execute([$agency,$change,$type,$sid,$service,$date,$class,$class,$e[$old],$e[$new],$e['feeSource'],self::json($decision)]);
        $amend=['studentId'=>$sid,'serviceId'=>$service,'effectiveFrom'=>$date,'effectiveToInclusive'=>$end,
            'oldDistanceKm'=>$p['oldDistance'],'newDistanceKm'=>$p['input']['distanceKm'],
            'oldParentMonthlyIrr'=>$e['oldParent'],'newParentMonthlyIrr'=>$e['newParent'],
            'oldDriverMonthlyIrr'=>$e['oldDriver'],'newDriverMonthlyIrr'=>$e['newDriver'],
            'reference'=>$e['reference'],'residualDeltaIrr'=>$p['delta'],
            'historicalSegments'=>$p['historicalSegments']??[]];
        $pdo->prepare('INSERT INTO financial_reconstruction_contract_amendments(run_id,agency_id,contract_id,student_id,effective_from,change_snapshot)
            VALUES(?,?,?,?,?,?)')->execute([$run,$agency,$p['contract']['id'],$sid,$date,self::json($amend)]);
        if($p['delta']!==0){
            $pdo->prepare('INSERT INTO financial_reconstruction_student_debt_adjustments(run_id,agency_id,student_id,academic_year,effective_from,amount_irr,evidence_json)
                VALUES(?,?,?,?,?,?,?)')->execute([$run,$agency,$sid,$p['year'],$date,$p['delta'],self::json($amend)]);
            $pdo->prepare('INSERT INTO financial_reconstruction_invoice_adjustments(run_id,agency_id,invoice_id,student_id,effective_from,amount_irr)
                VALUES(?,?,?,?,?,?)')->execute([$run,$agency,$p['contract']['invoice_id'],$sid,$date,$p['delta']]);
        }
        $insert=$pdo->prepare('INSERT INTO financial_reconstruction_lines(run_id,agency_id,service_id,student_id,driver_id,effective_from,effective_to,
            vehicle_class,distance_km,rate_source,parent_monthly_irr,driver_monthly_irr,parent_delta_irr,payroll_gross_irr,evidence_json)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        if(!empty($p['multiSegment'])){
            foreach($p['historicalSegments'] as $segment){
                $rates=$segment['archive']['evidence'];
                $line=['studentId'=>$sid,'serviceId'=>$service,'effectiveFrom'=>$segment['from'],'effectiveToExclusive'=>$segment['to'],
                    'oldDistanceKm'=>$rates['oldDistanceKm'],'newDistanceKm'=>$p['input']['distanceKm'],
                    'oldParentMonthlyIrr'=>$rates['oldParent'],'newParentMonthlyIrr'=>$rates['newParent'],
                    'oldDriverMonthlyIrr'=>$rates['oldDriver'],'newDriverMonthlyIrr'=>$rates['newDriver'],
                    'driverId'=>$driver,'vehicleId'=>$vehicle['id'],'vehicleClass'=>$rates['vehicleClass'],
                    'feeSource'=>$rates['feeSource'],'archive'=>$segment['archive'],'grossExact'=>$segment['grossExact'],
                    'parentExact'=>$segment['parentExact'],'multiSegment'=>true,'payrollReconciliationRequired'=>true];
                $insert->execute([$run,$agency,$service,$sid,$driver,$segment['from'],$segment['to'],$rates['vehicleClass'],
                    $p['input']['distanceKm'],'documented_'.$rates['feeSource'],$rates['newParent'],$rates['newDriver'],
                    $segment['parentDeltaIrr'],$segment['grossIrr'],self::json($line)]);
            }
        }else{
            $grossExact=(new Math\Fraction($e['newDriver']))->mul(new Math\Fraction($p['days'],30));
            $gross=MoneyRoundingPolicy::roundFinal($grossExact);
            $line=$amend+['driverId'=>$driver,'vehicleId'=>$vehicle['id'],'vehicleClass'=>$class,'feeSource'=>$e['feeSource'],
                'grossExact'=>(string)$grossExact,'payrollReconciliationRequired'=>true];
            $insert->execute([$run,$agency,$service,$sid,$driver,$date,EffectiveDatedFinancialTimeline::next($end),
                $class,$p['input']['distanceKm'],'documented_'.$e['feeSource'],$e['newParent'],$e['newDriver'],$p['delta'],$gross,self::json($line)]);
        }
        FinalizedPayrollDistanceAdjustment::post($pdo,$agency,$run,$user,$p['finalizedPayrollAdjustments']);
        $pdo->prepare('INSERT INTO financial_reconstruction_audit(run_id,agency_id,source_type,source_id,action,user_id,evidence_hash,detail_json)
            VALUES(?,?,?,?,?,?,?,?)')->execute([$run,$agency,'student_distance',$change,'apply',$user,$p['fingerprint'],self::json($amend)]);
        OperationsService::audit($user,$agency,'historical_student_distance_applied','students',$sid);
        return ['changeId'=>$change,'runId'=>$run,'affectedStudents'=>1,'historical'=>true,'payrollReconciliationRequired'=>true,
            'finalizedPayrollAdjustments'=>$p['finalizedPayrollAdjustments']];
    }

    /** Append the independently reviewed actual-start contract delta to
     * the existing reconstruction ledger, never to the original documents.
     * The assignment itself remains the payroll date authority; these
     * evidence lines must not be interpreted as replacement rate overlays. */
    public static function postActualStart(PDO $pdo,int $user,int $agency,int $assignmentAudit,
        int $service,int $student,int $driver,array $review,string $fingerprint,string $receiptHash):int
    {
        if(!$pdo->inTransaction()||empty($review['canApply'])||
            (empty($review['contractAdjustment'])&&empty($review['finalizedPayroll'])))
            throw new \LogicException('Verified actual-start correction transaction required');
        FinancialProductionReadiness::requireReady($pdo);
        $c=$review['contractAdjustment'];$finalized=$review['finalizedPayrolls']??($review['finalizedPayroll']===null?[]:[$review['finalizedPayroll']]);$basis=$review['basis'];
        $old=$review['period']['effective_from'];$new=$review['proposedStart'];
        $from=min($old,$new);$to=max($old,$new);
        if($from>=$to)throw new \LogicException('Actual-start change interval required');
        $amend=($c??[])+['source'=>'actual_start','assignmentAuditId'=>$assignmentAudit,'serviceId'=>$service,
            'studentId'=>$student,'driverId'=>$driver,'oldStart'=>$old,'newStart'=>$new,
            'effectiveFrom'=>$from,'effectiveToExclusive'=>$to,
            'residualDeltaIrr'=>$c['deltaRials']??0,'oldParentMonthlyIrr'=>(int)$basis['parentMonthlyRials'],
            'newParentMonthlyIrr'=>(int)$basis['parentMonthlyRials'],'originalDocumentsPreserved'=>true,
            'grossDeltaIrr'=>array_sum(array_map(static fn($period)=>(int)$period['after']['grossRials']-(int)$period['before']['grossRials'],$review['months'])),
            'months'=>$review['months']];
        $pdo->prepare("INSERT INTO financial_reconstruction_runs(agency_id,source_type,source_id,version,request_key,status,evidence_hash,
            options_json,preview_json,created_by,approved_by,applied_by,approved_at,applied_at)
            VALUES(?,'actual_start',?,1,?,'applied',?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
            ->execute([$agency,$assignmentAudit,hash('sha256','actual_start|'.$agency.'|'.$receiptHash),$fingerprint,
                self::json(['source'=>'actual_start','assignmentAuditId'=>$assignmentAudit,'basis'=>$basis]),self::json($review),$user,$user,$user]);
        $run=(int)$pdo->lastInsertId();
        if($c!==null){
            $pdo->prepare('INSERT INTO financial_reconstruction_contract_amendments(run_id,agency_id,contract_id,student_id,effective_from,change_snapshot)
                VALUES(?,?,?,?,?,?)')->execute([$run,$agency,$c['contractId'],$student,$from,self::json($amend)]);
            if($c['deltaRials']!==0){
                $pdo->prepare('INSERT INTO financial_reconstruction_student_debt_adjustments(run_id,agency_id,student_id,academic_year,effective_from,amount_irr,evidence_json)
                    VALUES(?,?,?,?,?,?,?)')->execute([$run,$agency,$student,$c['academicYear'],$from,$c['deltaRials'],self::json($amend)]);
                $pdo->prepare('INSERT INTO financial_reconstruction_invoice_adjustments(run_id,agency_id,invoice_id,student_id,effective_from,amount_irr)
                    VALUES(?,?,?,?,?,?)')->execute([$run,$agency,$c['invoiceId'],$student,$from,$c['deltaRials']]);
            }
        }
        $pdo->prepare('INSERT INTO financial_reconstruction_lines(run_id,agency_id,service_id,student_id,driver_id,effective_from,effective_to,
            vehicle_class,distance_km,rate_source,parent_monthly_irr,driver_monthly_irr,parent_delta_irr,payroll_gross_irr,evidence_json)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$run,$agency,$service,$student,$driver,$from,$to,
                $basis['vehicleClass']?:null,$basis['distanceKm'],'documented_agreed_start',(int)$basis['parentMonthlyRials'],
                (int)$basis['driverMonthlyRials'],$amend['residualDeltaIrr'],$amend['grossDeltaIrr'],self::json($amend)]);
        foreach($finalized as $final){
            FinalizedPayrollDistanceAdjustment::post($pdo,$agency,$run,$user,$final['deltas']);
            $actual=FinalizedPayrollDistanceAdjustment::forDocument($pdo,$agency,$final['documentId']);
            $actual=array_values(array_filter($actual,static fn($r)=>(int)$r['run_id']===$run));
            $expected=array_values(array_filter($final['deltas'],static fn($r)=>$r['grossDeltaIrr']!==0));
            if(count($actual)!==count($expected))
                throw new AuthException(409,'تعدیل قطعی حقوق ثبت نشده است.','START_FINALIZED_RECONCILIATION_FAILED');
            foreach($expected as $i=>$delta)
                foreach(['gross_delta_irr'=>'grossDeltaIrr','deductions_delta_irr'=>'deductionsDeltaIrr','net_delta_irr'=>'netDeltaIrr'] as $column=>$field)
                    if((int)$actual[$i][$column]!==$delta[$field])
                        throw new AuthException(409,'تعدیل ثبت‌شده حقوق با پیش‌نمایش یکسان نیست.','START_FINALIZED_RECONCILIATION_FAILED');
        }
        $pdo->prepare('INSERT INTO financial_reconstruction_audit(run_id,agency_id,source_type,source_id,action,user_id,evidence_hash,detail_json)
            VALUES(?,?,?,?,?,?,?,?)')->execute([$run,$agency,'actual_start',$assignmentAudit,'apply',$user,$fingerprint,self::json($amend+['finalizedPayroll'=>$finalized])]);
        if($c!==null){
            // Verify both canonical account and invoice projections after posting.
            $q=$pdo->prepare('SELECT '.StudentBalance::invoicesSql().' AS charged,'.StudentBalance::receiptsSql().
                ' AS received FROM students WHERE agency_id=? AND id=?');
            $q->execute([$agency,$student]);$account=$q->fetch(PDO::FETCH_ASSOC);
            $delta=StudentInvoiceAdjustments::reconstructionForInvoices($pdo,$agency,[$c['invoiceId']])[$c['invoiceId']]??0;
            if(!$account||(float)$account['charged']!==(float)$c['afterAmountRials']||
                (float)$account['received']!==(float)$c['paidRials']||$delta!==$c['deltaRials'])
                throw new AuthException(409,'حساب دانش‌آموز و اصلاحیه فاکتور پس از ثبت تطبیق ندارند؛ عملیات بازگشت داده شد.','START_CONTRACT_RECONCILIATION_FAILED');
        }
        return $run;
    }

    public static function status(int $user,int $agency,int $changeId):array
    {
        $pdo=self::access($user,$agency,false);
        if($changeId<1)throw new AuthException(422,'شناسه تغییر نامعتبر است.','INVALID_CHANGE_REQUEST');
        $q=$pdo->prepare("SELECT id,status,version,evidence_hash,created_at,approved_at,applied_at,failure_code
            FROM financial_reconstruction_runs WHERE agency_id=? AND source_type='driver_change' AND source_id=?
            ORDER BY version DESC");
        $q->execute([$agency,$changeId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Read only immutable, applied multi-rate distance overlays. A closed
     * source's independent signed rate stream supplies all unaffected days. */
    public static function distanceRateOverlays(PDO $pdo,int $agency,string $from,string $to):array
    {
        // A write feature flag must never hide already posted entitlements.
        if(!self::schemaReady($pdo))return [];
        $q=$pdo->prepare("SELECT l.service_id,l.student_id,l.driver_id,l.effective_from,l.effective_to,l.driver_monthly_irr,l.evidence_json
            FROM financial_reconstruction_lines l JOIN financial_reconstruction_runs r ON r.id=l.run_id AND r.agency_id=l.agency_id
            WHERE l.agency_id=? AND r.status='applied' AND r.source_type='student_distance'
              AND JSON_UNQUOTE(JSON_EXTRACT(r.options_json,'$.multiSegment'))='true'
              AND l.effective_from<=? AND l.effective_to>? ORDER BY l.effective_from,l.id");
        $q->execute([$agency,$to,$from]);$out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            $e=json_decode($r['evidence_json'],true,512,JSON_THROW_ON_ERROR);
            $key=(int)$r['student_id'].':'.(int)$r['service_id'].':'.(int)$r['driver_id'];
            $out[$key][]=['from'=>$r['effective_from'],'to'=>$r['effective_to'],'oldDriver'=>(int)$e['oldDriverMonthlyIrr'],
                'newDriver'=>(int)$r['driver_monthly_irr'],'feeSource'=>$e['feeSource'],
                'oldDistanceKm'=>(int)$e['oldDistanceKm'],'newDistanceKm'=>(int)$e['newDistanceKm']];
        }
        return $out;
    }

    /** Applied daily evidence for the payroll engine. Never mutate posted payroll. */
    public static function payrollSegments(PDO $pdo,int $agency,int $service,int $student,string $from,string $to):?array
    {
        // Already applied evidence remains authoritative with writes disabled.
        if(!self::schemaReady($pdo))return null;
        $q=$pdo->prepare("SELECT l.driver_id,l.driver_monthly_irr,l.effective_from,l.effective_to,
            r.applied_at,l.id
            FROM financial_reconstruction_lines l
            JOIN financial_reconstruction_runs r ON r.id=l.run_id AND r.agency_id=l.agency_id
            WHERE l.agency_id=? AND l.service_id=? AND l.student_id=?
              AND r.status='applied' AND l.effective_from<=? AND l.effective_to>?
              AND r.source_type<>'actual_start'
              AND NOT (r.source_type='student_distance' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.options_json,'$.multiSegment')),'false')='true')
            ORDER BY r.applied_at DESC,l.id DESC");
        $q->execute([$agency,$service,$student,$to,$from]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);if(!$rows)return null;
        $result=[];
        for($day=$from;$day<=$to;$day=EffectiveDatedFinancialTimeline::next($day)){
            $chosen=null;
            foreach($rows as $r)if($r['effective_from']<=$day&&$r['effective_to']>$day){$chosen=$r;break;}
            if(!$chosen)return null;
            $driver=(int)$chosen['driver_id'];$rate=(int)$chosen['driver_monthly_irr'];
            $last=count($result)-1;
            if($last>=0&&$result[$last]['driverId']===$driver&&$result[$last]['monthlyIrr']===$rate){
                $result[$last]['to']=$day;
            }else{
                $result[]=['from'=>$day,'to'=>$day,'driverId'=>$driver,'monthlyIrr'=>$rate];
            }
        }
        return $result;
    }
}
