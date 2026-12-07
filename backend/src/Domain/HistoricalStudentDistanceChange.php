<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/** Bounded, documented correction of one closed assignment. Never reads today's tariff as history. */
final class HistoricalStudentDistanceChange
{
    public static function evidence(mixed $raw):array
    {
        if(!is_array($raw))throw new AuthException(422,'مستند نرخ تاریخی معتبر نیست.','INVALID_HISTORICAL_DISTANCE_EVIDENCE');
        $out=[];
        foreach(['oldDistanceKm','vehicleClass','oldParent','newParent','oldDriver','newDriver'] as $name){
            $v=$raw[$name]??null;
            $min=in_array($name,['oldDistanceKm','vehicleClass'],true)?1:0;
            $max=$name==='vehicleClass'?3:($name==='oldDistanceKm'?999:999999999999);
            if((!is_int($v)&&!is_string($v))||!preg_match('/^(0|[1-9][0-9]*)$/D',(string)$v)
                ||filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]])===false)
                throw new AuthException(422,'مبالغ مستند و کلاس و مسافت قبلی باید اعداد صحیح معتبر باشند.','INVALID_HISTORICAL_DISTANCE_EVIDENCE',['field'=>$name]);
            $out[$name]=(int)$v;
        }
        if(!is_string($raw['feeSource']??null)||!in_array($raw['feeSource'],ServicePricing::SOURCES,true))
            throw new AuthException(422,'منبع نرخ تاریخی معتبر نیست.','INVALID_HISTORICAL_DISTANCE_EVIDENCE');
        $out['feeSource']=$raw['feeSource'];
        $ref=$raw['reference']??null;
        if(!is_string($ref)||mb_strlen(trim($ref))<10||mb_strlen(trim($ref))>500)
            throw new AuthException(422,'شماره یا شرح سند معتبر نرخ قبلی و جدید را وارد کنید.','HISTORICAL_DISTANCE_REFERENCE_REQUIRED');
        $out['reference']=trim($ref);
        if($out['feeSource']==='agreed'&&($out['oldParent']!==$out['newParent']||$out['oldDriver']!==$out['newDriver']))
            throw new AuthException(422,'تغییر مسافت به‌تنهایی نرخ توافقی را تغییر نمی‌دهد.','HISTORICAL_AGREED_RATE_CHANGE_FORBIDDEN');
        return $out;
    }

    private static function rows(PDO $pdo,string $sql,array $args):array
    {
        $q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function plan(PDO $pdo,int $aid,array $student,array $service,array $assignment,array $history,array $input,array $batchPrior=[]):array
    {
        $sid=(int)$student['id'];$sv=(int)$service['id'];$date=$input['effectiveDate'];
        $contracts=self::rows($pdo,"SELECT c.id,c.contract_no,c.start_date,c.end_date,c.amount,c.snapshot_json,c.rendered_html,
            m.academic_year,m.invoice_id,i.amount AS invoice_amount,i.status AS invoice_status
            FROM student_contract_invoices m JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id
              AND c.party_type='student' AND c.party_id=m.student_id
            JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=m.agency_id AND i.party_type='student' AND i.party_id=m.student_id
            WHERE m.agency_id=? AND m.student_id=? AND c.status<>'cancelled' AND i.status<>'cancelled'
              AND c.start_date<=? AND c.end_date>=? ORDER BY c.id FOR UPDATE",[$aid,$sid,$date,$date]);
        $context=['serviceId'=>$sv,'requestedDate'=>$date,'historicalAssignments'=>$history];
        if(count($contracts)!==1)
            throw new AuthException(409,'قرارداد و فاکتور یکتای دوره تاریخی لازم است.','DISTANCE_CONTRACT_REQUIRED',$context);
        $contract=$contracts[0];$year=ContractBilling::year((string)$contract['academic_year']);
        $assignmentTimeline=EffectiveDatedFinancialTimeline::assignmentPartition($history,$date,EffectiveDatedFinancialTimeline::next($contract['end_date']));
        $context['assignmentTimeline']=$assignmentTimeline;
        $context['contractId']=(int)$contract['id'];
        $e=$input['historicalEvidence']??null;
        if($assignment['effective_to']===null)
            throw new AuthException(409,'پایان مستند بازه مبدأ لازم است.','DISTANCE_HISTORICAL_RECONSTRUCTION_REQUIRED',$context);
        $historicalEnd=min($assignment['effective_to'],$contract['end_date']);
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if($historicalEnd>=$today)
            throw new AuthException(409,'فقط اصلاح متفاوت یک بازه خاتمه‌یافته مجاز است.','INVALID_HISTORICAL_DISTANCE_INTERVAL',$context);
        // The signed legacy rate stream cannot distinguish a second membership
        // in the same service. Do not write a boundary that would leak into it.
        $same=array_values(array_filter($history,static fn($r)=>(int)$r['service_id']===$sv));
        if(count($same)!==1)
            throw new AuthException(409,'عضویت مجدد در همین سرویس نیازمند بازسازی چندبازه‌ای است.','DISTANCE_HISTORICAL_RECONSTRUCTION_REQUIRED',$context);
        if(!SchoolServiceChangeCenter::schemaReady($pdo))
            throw new AuthException(503,'مهاجرت هویت تاریخی سرویس لازم است.','FINANCIAL_RECONSTRUCTION_SCHEMA_REQUIRED');
        $identity=self::rows($pdo,'SELECT id,driver_id,vehicle_id,effective_from,effective_to,change_event_id
            FROM school_service_identity_periods WHERE agency_id=? AND service_id=? AND student_id=?
            AND effective_from<=? AND effective_to>=? ORDER BY id FOR UPDATE',
            [$aid,$sv,$sid,$assignment['effective_from'],$historicalEnd]);
        if(count($identity)!==1||!(int)$identity[0]['driver_id']||!(int)$identity[0]['vehicle_id'])
            throw new AuthException(409,'هویت مستند راننده و خودرو در کل بازه مبدأ لازم است.','DISTANCE_HISTORICAL_IDENTITY_REQUIRED',$context);
        $driver=(int)$identity[0]['driver_id'];$vehicleId=(int)$identity[0]['vehicle_id'];
        $periods=self::rows($pdo,"SELECT p.*,ch.driver_id,ch.vehicle_id,ch.decision_snapshot FROM vehicle_class_rate_periods p
            JOIN vehicle_class_changes ch ON ch.id=p.change_id AND ch.agency_id=p.agency_id
            WHERE p.agency_id=? AND p.service_id=? AND p.subject_id=? ORDER BY p.effective_date,p.id FOR UPDATE",[$aid,$sv,$sid]);
        $multiSegment=false;
        foreach($periods as $period){
            if($period['effective_date']>=$date){
                $multiSegment=true;break;
            }
        }
        // An explicitly recorded later distance choice supersedes this
        // correction; a later class change does not. Never rewrite its rows.
        if($multiSegment){
            foreach($periods as $period){
                $decision=json_decode((string)$period['decision_snapshot'],true,512,JSON_THROW_ON_ERROR);
                if(($decision['source']??'')==='student_distance'&&$period['effective_date']>=$date){
                    if($period['effective_date']===$date)
                        throw new AuthException(409,'اصلاح مسافت در همین روز ثبت شده است.','DISTANCE_RATE_OVERLAP',$context);
                    $historicalEnd=min($historicalEnd,(new \DateTimeImmutable($period['effective_date']))->modify('-1 day')->format('Y-m-d'));
                }
            }
        }
        // A single signed rate has no independent end marker. Do not let
        // a correction bounded by an earlier contract end leak into later
        // service days; a dated multi-rate overlay can represent that bound.
        if(!$multiSegment&&$historicalEnd!==$assignment['effective_to'])
            throw new AuthException(409,'پایان قرارداد پیش از پایان خدمت است؛ نرخ مستقل بازه بعدی باید مستند شود.','DISTANCE_HISTORICAL_RECONSTRUCTION_REQUIRED',$context);
        $segments=[];
        if($multiSegment){
            if($e!==null)throw new AuthException(409,'برای تغییرات چندبازه‌ای نرخ‌نامه هر بازه را جداگانه بایگانی کنید.','DISTANCE_MULTI_TARIFF_ARCHIVES_REQUIRED',$context);
            $segments=HistoricalDistanceTimeline::resolve($pdo,$aid,$sid,$sv,$assignment,$driver,$vehicleId,$date,
                EffectiveDatedFinancialTimeline::next($historicalEnd),$input['distanceKm'],$periods);
            $archive=$segments[0]['archive'];$e=$archive['evidence'];
        }else $archive=HistoricalAssignmentTariffArchive::resolve($pdo,$aid,$sid,$sv,$assignment,$driver,$vehicleId,
            $date,EffectiveDatedFinancialTimeline::next($historicalEnd),$input['distanceKm']);
        if(!$multiSegment&&$archive!==null){
            if($e!==null&&$e!==$archive['evidence'])
                throw new AuthException(409,'مبالغ واردشده با نرخ‌نامه بایگانی‌شده مغایرت دارد.','HISTORICAL_TARIFF_ARCHIVE_CONFLICT',$context);
            $e=$archive['evidence'];
        }
        $legacyEvidence=null;
        if($e===null){
            $legacyEvidence=HistoricalDistanceEvidence::collect($pdo,$aid,$sid,$sv,$driver,$vehicleId,
                $contract,$periods,$date,EffectiveDatedFinancialTimeline::next($historicalEnd));
            $old=$legacyEvidence['signedOldBasis'];
            if($old&&$old['feeSource']==='agreed'){
                // An unchanged documented agreement has no distance tariff.
                $e=self::evidence($old+['newParent'=>$old['oldParent'],'newDriver'=>$old['oldDriver'],
                    'reference'=>'مبنای توافقی مستند: '.implode(',',$old['signedRateIds'])]);
                $legacyEvidence['alternateRateRequired']=false;
            }else{
                throw new AuthException(409,'نرخ‌نامه یا توافق مستند مسافت قبلی و جدید در این بازه را وارد کنید. نرخ امروز جایگزین سند گذشته نیست.',
                    'DISTANCE_HISTORICAL_RATE_EVIDENCE_REQUIRED',$context+['historicalEnd'=>$historicalEnd,'historicalStart'=>$assignment['effective_from'],
                        'legacyEvidence'=>$legacyEvidence]);
            }
        }
        if($e['oldDistanceKm']===$input['distanceKm'])
            throw new AuthException(409,'مسافت جدید با مسافت تاریخی یکسان است.','INVALID_HISTORICAL_DISTANCE_INTERVAL',$context);
        if(!filter_var(($_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']??(getenv('SERVICEYAR_FINANCIAL_RECONSTRUCTION')?:'0')),FILTER_VALIDATE_BOOLEAN)
            ||!FinancialReconstructionService::schemaReady($pdo)||!SchoolServiceChangeCenter::schemaReady($pdo))
            throw new AuthException(503,'مسیر بازسازی مالی تاریخ‌دار باید پس از آزمون فعال شود.','FINANCIAL_RECONSTRUCTION_DISABLED');
        // Current driver/vehicle identity is used only as a guard for the
        // existing report reader, never to derive the historical price.
        $vehicle=self::rows($pdo,'SELECT id,model FROM vehicles WHERE agency_id=? AND id=? FOR UPDATE',[$aid,$vehicleId]);
        $drivers=self::rows($pdo,'SELECT id FROM drivers WHERE agency_id=? AND id=? FOR UPDATE',[$aid,$driver]);
        if(count($vehicle)!==1||count($drivers)!==1||(int)$service['driver_id']!==$driver)
            throw new AuthException(409,'تغییر هویت راننده به بازسازی مستقل نیاز دارد.','DISTANCE_HISTORICAL_RECONSTRUCTION_REQUIRED',$context);
        $last=[];
        foreach($multiSegment?[]:$periods as $p){
            if($p['effective_date']>=$date)
                throw new AuthException(409,'تغییر نرخ مستقل بعدی در سرویس مبدأ وجود دارد؛ بازسازی چندبازه‌ای لازم است.','DISTANCE_RATE_OVERLAP',$context);
            $key=$p['subject_type'];
            if(isset($last[$key])&&((int)$last[$key]['new_monthly_irr']!==(int)$p['old_monthly_irr']||$last[$key]['effective_date']===$p['effective_date']))
                throw new AuthException(409,'زنجیره نرخ تاریخی ناسازگار است.','DISTANCE_HISTORICAL_RATE_CONFLICT',$context);
            $last[$key]=$p;
        }
        foreach($last as $key=>$p){
            $old=$key==='student_debt'?'oldParent':'oldDriver';
            $decision=json_decode((string)$p['decision_snapshot'],true,512,JSON_THROW_ON_ERROR);
            $snapshot=json_decode((string)$p['calculation_snapshot'],true,512,JSON_THROW_ON_ERROR);
            $km=($decision['source']??'')==='student_distance'?($decision['input']['distanceKm']??null):($snapshot['student']['tariff_distance_km']??null);
            if((int)$p['new_monthly_irr']!==$e[$old]||(int)$p['new_class']!==$e['vehicleClass']
                ||(int)$p['driver_id']!==$driver||(int)$p['vehicle_id']!==$vehicleId||$p['fee_source']!==$e['feeSource']
                ||($km!==null&&(int)$km!==$e['oldDistanceKm']))
                throw new AuthException(409,'نرخ ارائه‌شده با آخرین سند ثبت‌شده مبدأ تطبیق ندارد.','DISTANCE_HISTORICAL_RATE_CONFLICT',$context);
        }
        // Independent calendar, discount, substitution and prior reconstruction
        // effects require their own net difference calculation; never double post.
        $endExclusive=EffectiveDatedFinancialTimeline::next($historicalEnd);
        StudentDiscountSchema::requireReady($pdo);
        if(StudentDiscountRepository::overlapping($pdo,$aid,$sid,$date,$endExclusive))
            throw new AuthException(409,'تخفیف مؤثر در بازه باید هم‌زمان بازسازی شود.','DISTANCE_HISTORICAL_DISCOUNT_REVIEW_REQUIRED',$context);
        if(!ServiceTemporaryDrivers::schemaReady($pdo))
            throw new AuthException(503,'میگریشن راننده موقت لازم است.','TEMPORARY_DRIVER_SCHEMA_REQUIRED');
        if(self::rows($pdo,'SELECT id FROM service_student_temporary_drivers
            WHERE agency_id=? AND service_id=? AND student_id=? AND effective_from<=? AND effective_to>=? FOR UPDATE',[$aid,$sv,$sid,$historicalEnd,$date]))
            throw new AuthException(409,'راننده موقت در این بازه نیازمند بازسازی هم‌زمان است.','DISTANCE_HISTORICAL_RECONSTRUCTION_REQUIRED',$context);
        if(self::rows($pdo,"SELECT id FROM school_service_change_events WHERE agency_id=? AND service_id=? AND student_id=?
            AND status='applied' AND event_type IN ('absence','school_closure','direction_cancel') AND effective_from<=?
            AND (effective_to IS NULL OR effective_to>=?) FOR UPDATE",[$aid,$sv,$sid,$historicalEnd,$date]))
            throw new AuthException(409,'رویداد تقویمی مؤثر نیازمند تطبیق مالی است.','DISTANCE_HISTORICAL_RECONSTRUCTION_REQUIRED',$context);
        if(self::rows($pdo,"SELECT l.id FROM financial_reconstruction_lines l JOIN financial_reconstruction_runs r ON r.id=l.run_id AND r.agency_id=l.agency_id
            WHERE l.agency_id=? AND l.service_id=? AND l.student_id=? AND r.status='applied'
            AND l.effective_from<? AND l.effective_to>? FOR UPDATE",[$aid,$sv,$sid,$endExclusive,$date]))
            throw new AuthException(409,'بازسازی قبلی در بازه وجود دارد؛ تعدیل نسخه‌ای لازم است.','DISTANCE_RATE_OVERLAP',$context);
        $days=ContractBilling::quote($year,$date,$historicalEnd,0)['days'];
        $rate=['serviceId'=>$sv,'source'=>$e['feeSource'],'oldParent'=>$e['oldParent'],'newParent'=>$e['newParent'],
            'oldDriver'=>$e['oldDriver'],'newDriver'=>$e['newDriver']];
        $delta=StudentDistanceChange::difference($rate['oldParent'],$rate['newParent'],$days);
        if($multiSegment){
            $weights=ContractBilling::partitionWeights($year,$date,$historicalEnd,$segments);
            $parts=[];$driverParts=[];$sum=new Math\Fraction(0);$driverSum=new Math\Fraction(0);
            foreach($segments as $i=>&$segment){
                $evidence=$segment['archive']['evidence'];
                $parts[$i]=(new Math\Fraction($evidence['newParent']-$evidence['oldParent']))->mul($weights[$i]['parent']);
                $driverParts[$i]=(new Math\Fraction($evidence['newDriver']))->mul($weights[$i]['driver']);
                $sum=$sum->add($parts[$i]);$driverSum=$driverSum->add($driverParts[$i]);
                $segment['parentExact']=(string)$parts[$i];$segment['grossExact']=(string)$driverParts[$i];
            }unset($segment);
            $parentPosted=MoneyRoundingPolicy::allocateRemainder($parts,$sum);
            $driverPosted=MoneyRoundingPolicy::allocateRemainder($driverParts,$driverSum);
            foreach($segments as $i=>&$segment){
                $segment['parentDeltaIrr']=$parentPosted[$i];$segment['grossIrr']=$driverPosted[$i];
            }unset($segment);
            $delta=MoneyRoundingPolicy::roundFinal($sum);
        }
        $q=$pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE agency_id=? AND invoice_id=?');
        $q->execute([$aid,$contract['invoice_id']]);$paid=(int)$q->fetchColumn();
        $q=$pdo->prepare('SELECT COALESCE(SUM(amount_irr),0) FROM vehicle_class_debt_adjustments WHERE agency_id=? AND student_id=? AND '.StudentBalance::yearSql('academic_year').'=?');
        $q->execute([$aid,$sid,$year]);$adjustments=(int)$q->fetchColumn();
        $q=$pdo->prepare("SELECT COALESCE(SUM(a.amount_irr),0) FROM financial_reconstruction_student_debt_adjustments a
            JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id AND r.status='applied'
            WHERE a.agency_id=? AND a.student_id=? AND a.academic_year=?");
        $q->execute([$aid,$sid,$year]);$adjustments+=(int)$q->fetchColumn();
        $discounts=StudentInvoiceAdjustments::forInvoices($pdo,$aid,[(int)$contract['invoice_id']]);
        $adjustments-=$discounts[(int)$contract['invoice_id']]??0;
        $finalizedPayrollAdjustments=FinalizedPayrollDistanceAdjustment::plan(
            $pdo,$aid,$sid,$sv,$driver,$assignment,$date,$historicalEnd,$e,$periods,$batchPrior,$segments);
        $oldDistance=$e['oldDistanceKm'];$vehicle=$vehicle[0];$historical=true;
        $data=compact('historical','historicalEnd','student','service','input','contract','year','assignment','assignmentTimeline',
            'identity','driver','vehicle','rate','periods','paid','adjustments','days','delta','oldDistance','finalizedPayrollAdjustments');
        $data['historicalEvidence']=$e;
        $data['tariffArchive']=$archive;
        $data['multiSegment']=$multiSegment;$data['historicalSegments']=$segments;
        $data['legacyEvidence']=$legacyEvidence;
        $data['fingerprint']=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        return $data;
    }
}
