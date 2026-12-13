<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\Math\Fraction;

/** A separately posted entitlement difference, never a modification of salary or payment. */
final class FinalizedPayrollDistanceAdjustment
{
    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM financial_reconstruction_finalized_payroll_deltas LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }

    private static function rows(PDO $pdo,string $sql,array $args):array
    {
        $q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function amount(mixed $v):?int
    {
        if(!is_int($v)&&!is_string($v))return null;
        if(!preg_match('/^(0|[1-9][0-9]{0,15})(?:\.0{1,2})?$/D',(string)$v,$m))return null;
        return (int)$m[1];
    }

    private static function blocked(int $doc,string $why):never
    {
        throw new AuthException(409,'سند قطعی حقوق در بازه اصلاح وجود دارد؛ مبنای ثبت‌شده آن باید پیش از ثبت تعدیل تطبیق داده شود.',
            'DISTANCE_FINALIZED_PAYROLL_EVIDENCE_REQUIRED',['documentId'=>$doc,'reasonCode'=>$why]);
    }

    /** Exact entitlement before and after, for one documentary assignment
     * within a complete accounting month. The correction never crosses the
     * assigned end date. Prior signed rates remain authoritative before it. */
    public static function memberAmounts(string $periodFrom,string $periodTo,string $assignedFrom,string $assignedTo,
        string $changeDate,int $old,int $new,array $prior,array $corrections=[],?string $changeEnd=null):array
    {
        $den=EffectiveDatedFinancialTimeline::days($periodFrom,EffectiveDatedFinancialTimeline::next($periodTo));
        if($den<28||$den>31||min($old,$new)<0)throw new \InvalidArgumentException('Invalid finalized period');
        $from=max($periodFrom,$assignedFrom);$to=min($periodTo,$assignedTo);
        if($from>$to)return ['before'=>0,'after'=>0,'days'=>0];
        $before=new Fraction(0);$after=new Fraction(0);$days=0;
        usort($prior,static fn($a,$b)=>strcmp($a['effective_date'],$b['effective_date']));
        for($day=$from;$day<=$to;$day=EffectiveDatedFinancialTimeline::next($day)){
            $rate=$prior?(int)$prior[0]['old_monthly_irr']:$old;
            foreach($prior as $p){if($p['effective_date']>$day)break;$rate=(int)$p['new_monthly_irr'];}
            $before=$before->add(new Fraction($rate,$den));
            $corrected=$corrections?$rate:($day>=$changeDate&&($changeEnd===null||$day<=$changeEnd)?$new:$rate);
            foreach($corrections as $segment){
                if($segment['from']<=$day&&$segment['to']>$day){
                    $corrected=$segment['archive']['evidence']['newDriver'];break;
                }
            }
            $after=$after->add(new Fraction($corrected,$den));
            $days++;
        }
        return ['before'=>MoneyRoundingPolicy::roundFinal($before),'after'=>MoneyRoundingPolicy::roundFinal($after),'days'=>$days,
            'beforeExact'=>(string)$before,'afterExact'=>(string)$after];
    }

    /** Exact change of served days with one independently documented rate.
     * Reuse the canonical period-rate and final rounding policy. */
    public static function startAmounts(string $periodFrom,string $periodTo,string $oldStart,string $newStart,int $monthly,?string $assignmentEnd=null):array
    {
        $den=EffectiveDatedFinancialTimeline::days($periodFrom,EffectiveDatedFinancialTimeline::next($periodTo));
        if($den<28||$den>31||$monthly<0)throw new \InvalidArgumentException('Invalid actual-start period');
        $servedTo=$assignmentEnd===null?$periodTo:min($periodTo,$assignmentEnd);
        $amount=static function(string $start)use($periodFrom,$servedTo,$monthly,$den):Fraction{
            $lo=max($periodFrom,$start);
            return $lo>$servedTo?new Fraction(0):VehicleClassEffectiveDates::exactPeriodRate($lo,$servedTo,$monthly,[],$den);
        };
        $before=$amount($oldStart);$after=$amount($newStart);
        $days=max($periodFrom,$oldStart)>$servedTo?0:EffectiveDatedFinancialTimeline::days(max($periodFrom,$oldStart),EffectiveDatedFinancialTimeline::next($servedTo));
        return ['before'=>MoneyRoundingPolicy::roundFinal($before),'after'=>MoneyRoundingPolicy::roundFinal($after),
            'days'=>$days,'beforeExact'=>(string)$before,'afterExact'=>(string)$after];
    }

    /** Actual-start changes use the same immutable approved-member and
     * historical deduction-policy verification as distance adjustments. */
    public static function planActualStart(PDO $pdo,int $agency,int $student,int $service,int $driver,
        string $oldStart,string $newStart,array $month,int $monthly,string $feeSource,?string $assignmentEnd=null):array
    {
        if($oldStart===$newStart)return [];
        $from=max($month['from'],min($oldStart,$newStart));
        $last=min($month['to'],(new \DateTimeImmutable(max($oldStart,$newStart)))->modify('-1 day')->format('Y-m-d'));
        if($from>$last)return [];
        return self::plan($pdo,$agency,$student,$service,$driver,
            ['effective_from'=>$oldStart,'effective_to'=>$assignmentEnd??$month['to']],$from,$last,
            ['oldDriver'=>$monthly,'newDriver'=>$monthly,'feeSource'=>$feeSource],[],[],[],$newStart);
    }

    /** Only approved, matching per-member snapshots justify an automatic
     * difference. Taxi driver shares are exempt from a second deduction.
     * Other sources require an immutable, matching approval-time policy vector. */
    public static function plan(PDO $pdo,int $agency,int $student,int $service,int $driver,array $assignment,
        string $date,string $end,array $e,array $periods,array $batchPrior=[],array $corrections=[],?string $newStart=null):array
    {
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۹۶ تعدیلات حقوق قطعی را اجرا کنید.','FINALIZED_PAYROLL_DELTA_SCHEMA_REQUIRED');
        if($newStart===null&&!$corrections&&$e['oldDriver']===$e['newDriver'])return [];
        $docs=self::rows($pdo,"SELECT d.id,d.document_no,d.date_from,d.date_to,d.status,l.earned,l.net_earned,l.deductible_gross,
            l.exempt_gross,l.total_deductions,l.policy_version,l.supervision_deduction,l.coordination_deduction,
            l.overhead_deduction,l.insurance_deduction,r.source_mode,r.details_json
            FROM payroll_documents d JOIN payroll_document_lines l ON l.document_id=d.id AND l.driver_id=?
            LEFT JOIN payroll_report_detail_snapshots r ON r.document_id=d.id AND r.driver_id=l.driver_id
            WHERE d.agency_id=? AND d.status='approved' AND d.date_from<=? AND d.date_to>=?
            ORDER BY d.date_from,d.id FOR UPDATE",[$driver,$agency,$end,$date]);
        $out=[];$previousEnd=null;
        foreach($docs as $doc){
            $id=(int)$doc['id'];
            $lo=max($date,$doc['date_from']);$hi=min($end,$doc['date_to']);
            if($previousEnd!==null&&$lo<=$previousEnd)self::blocked($id,'OVERLAPPING_APPROVED_PERIODS');
            $previousEnd=$hi;
            if($doc['source_mode']!=='assignment_estimate'||!is_string($doc['details_json']))
                self::blocked($id,'MISSING_APPROVED_ASSIGNMENT_SNAPSHOT');
            $taxi=$e['feeSource']==='taxi';
            // Authorized aggregate payroll is not the standard per-member fee-source policy.
            if($doc['policy_version']===PayrollAuthorizedBasis::VERSION)self::blocked($id,'AUTHORIZED_GROSS_RECONCILIATION_REQUIRED');
            $policy=$taxi?null:ApprovedPayrollDeductionPolicy::load($pdo,$agency,$id,$driver,$doc);
            if(!$taxi&&$policy===null)self::blocked($id,'HISTORICAL_DEDUCTION_POLICY_REQUIRED');
            $earned=self::amount($doc['earned']);$net=self::amount($doc['net_earned']);
            $deductible=self::amount($doc['deductible_gross']);$exempt=self::amount($doc['exempt_gross']);$deductions=self::amount($doc['total_deductions']);
            if($earned===null||$net===null||$deductible===null||$exempt===null||$deductions===null
                ||$earned!==$deductible+$exempt||$net!==$earned-$deductions||$deductions>$deductible||!$doc['policy_version'])
                self::blocked($id,'INVALID_POSTED_POLICY_SNAPSHOT');
            $details=json_decode($doc['details_json'],true,512,JSON_THROW_ON_ERROR);
            $services=array_values(array_filter($details,static fn($r)=>(int)($r['serviceId']??0)===$service));
            if(count($services)!==1||(int)($services[0]['days']??0)!==30)
                self::blocked($id,'MISSING_OR_MANUALLY_PRORATED_SERVICE');
            $members=array_values(array_filter($services[0]['members']??[],static fn($r)=>(int)($r['id']??0)===$student));
            if(count($members)!==1)self::blocked($id,'MISSING_APPROVED_STUDENT_BASIS');
            $m=$members[0];
            $prior=array_values(array_filter($periods,static fn($p)=>$p['subject_type']==='driver_pay'));
            try{$amount=$newStart===null?self::memberAmounts($doc['date_from'],$doc['date_to'],$assignment['effective_from'],$assignment['effective_to'],
                $date,$e['oldDriver'],$e['newDriver'],$prior,$corrections,$end):self::startAmounts($doc['date_from'],$doc['date_to'],$assignment['effective_from'],$newStart,$e['oldDriver'],$assignment['effective_to']);}
            catch(\InvalidArgumentException $x){self::blocked($id,'INVALID_ACCOUNTING_PERIOD');}
            if(($m['feeSource']??null)!==$e['feeSource']||!empty($m['grossBasisType'])||(int)($m['serviceDays']??0)!==30
                ||!isset($m['activeDays'],$m['periodDiscount'],$m['periodGross'],$m['earnedGross'],$m['deductibleGross'])
                ||(int)$m['activeDays']!==$amount['days']||self::amount($m['periodDiscount'])!==0
                ||self::amount($m['periodGross'])!==$amount['before']||self::amount($m['earnedGross'])!==$amount['before']
                ||self::amount($m['deductibleGross'])!==($taxi?0:$amount['before'])||$amount['before']>($taxi?$exempt:$deductible))
                self::blocked($id,'APPROVED_MEMBER_AMOUNT_MISMATCH');
            $delta=$amount['after']-$amount['before'];
            $priorDeltas=self::rows($pdo,'SELECT id,gross_delta_irr,net_delta_irr FROM financial_reconstruction_finalized_payroll_deltas
                WHERE agency_id=? AND document_id=? AND driver_id=? AND service_id=? AND student_id=? FOR UPDATE',
                [$agency,$id,$driver,$service,$student]);
            if($priorDeltas)self::blocked($id,'PRIOR_FINALIZED_MEMBER_ADJUSTMENT');
            $deductionsDelta=0;$netDelta=$delta;$policyEvidence=null;
            if(!$taxi){
                // Other students' deltas on the same approved driver line
                // affect its aggregate rounding. Never deduct each delta alone.
                $posted=self::rows($pdo,"SELECT a.gross_delta_irr,a.deductions_delta_irr,a.evidence_json
                    FROM financial_reconstruction_finalized_payroll_deltas a JOIN financial_reconstruction_runs r
                      ON r.id=a.run_id AND r.agency_id=a.agency_id AND r.status='applied'
                    WHERE a.agency_id=? AND a.document_id=? AND a.driver_id=? ORDER BY a.id FOR UPDATE",
                    [$agency,$id,$driver]);
                $priorAmounts=[];
                foreach($posted as $a){
                    $proof=json_decode($a['evidence_json'],true,512,JSON_THROW_ON_ERROR);
                    $basisDelta=$proof['deductibleDeltaIrr']??(($proof['source']??'')==='approved_assignment_taxi_driver_share'?0:null);
                    if(!is_int($basisDelta))self::blocked($id,'PRIOR_DEDUCTION_EVIDENCE_REQUIRED');
                    $priorAmounts[]=['gross'=>(int)$a['gross_delta_irr'],'deductible'=>$basisDelta,'deductions'=>(int)$a['deductions_delta_irr']];
                }
                foreach($batchPrior[$id.':'.$driver]??[] as $planned)$priorAmounts[]=$planned;
                try{$change=ApprovedPayrollDeductionPolicy::difference($doc,$policy['rates'],$priorAmounts,$delta,$delta);}
                catch(\InvalidArgumentException|\OverflowException $x){self::blocked($id,'HISTORICAL_DEDUCTION_POLICY_CONFLICT');}
                $deductionsDelta=$change['deductionsDeltaIrr'];$netDelta=$change['netDeltaIrr'];
                $policyEvidence=$policy+['settlement'=>$change,'prior'=>$priorAmounts];
            }
            $out[]=['documentId'=>$id,'documentNo'=>$doc['document_no'],'serviceId'=>$service,'studentId'=>$student,'driverId'=>$driver,
                'from'=>$lo,'to'=>EffectiveDatedFinancialTimeline::next($hi),'oldMemberGrossIrr'=>$amount['before'],'newMemberGrossIrr'=>$amount['after'],
                'grossDeltaIrr'=>$delta,'deductibleDeltaIrr'=>$taxi?0:$delta,'deductionsDeltaIrr'=>$deductionsDelta,'netDeltaIrr'=>$netDelta,'evidence'=>$amount,
                'deductionPolicyEvidence'=>$policyEvidence,
                'originalDocumentEarnedIrr'=>$earned,'originalDocumentNetIrr'=>$net,'source'=>$taxi?'approved_assignment_taxi_driver_share':'approved_assignment_deductible_gross',
                'memberSnapshot'=>$m,'policyVersion'=>$doc['policy_version'],'correctionKind'=>$newStart===null?'distance':'actual_start'];
        }
        return $out;
    }

    public static function post(PDO $pdo,int $agency,int $run,int $user,array $rows):void
    {
        if(!$pdo->inTransaction())throw new \LogicException('Finalized payroll adjustment requires transaction');
        $q=$pdo->prepare('INSERT INTO financial_reconstruction_finalized_payroll_deltas(agency_id,run_id,document_id,service_id,student_id,driver_id,
            effective_from,effective_to,old_member_gross_irr,new_member_gross_irr,gross_delta_irr,deductions_delta_irr,net_delta_irr,evidence_json,recorded_by)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach($rows as $r){
            if($r['grossDeltaIrr']===0)continue;
            $q->execute([$agency,$run,$r['documentId'],$r['serviceId'],$r['studentId'],$r['driverId'],$r['from'],$r['to'],
                $r['oldMemberGrossIrr'],$r['newMemberGrossIrr'],$r['grossDeltaIrr'],$r['deductionsDeltaIrr'],$r['netDeltaIrr'],
                json_encode($r,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$user]);
        }
    }

    public static function forDocument(PDO $pdo,int $agency,int $doc):array
    {
        if(!self::schemaReady($pdo))return [];
        return self::rows($pdo,"SELECT a.id,a.run_id,a.driver_id,a.student_id,a.service_id,a.effective_from,a.effective_to,
            a.old_member_gross_irr,a.new_member_gross_irr,a.gross_delta_irr,a.deductions_delta_irr,a.net_delta_irr,a.recorded_by,a.created_at
            FROM financial_reconstruction_finalized_payroll_deltas a JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id
            WHERE a.agency_id=? AND a.document_id=? AND r.status='applied' ORDER BY a.id",[$agency,$doc]);
    }
}
