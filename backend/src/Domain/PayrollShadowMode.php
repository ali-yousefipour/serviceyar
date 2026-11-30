<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Domain\Math\Fraction;

/**
 * Read-only comparison of the historical settlement policy against the exact
 * gross-based policy. This never changes balances, draft lines or payroll
 * documents. Unverified records prevent a rollout rather than being guessed.
 */
final class PayrollShadowMode
{
    /** Read-only operational probe: totals alone are NOT a 129-driver fixture. */
    public static function probeOperational(array $items): array
    {
        $records=[];$skipped=0;
        foreach($items as $row){
            if(empty($row['estimate_requires_confirmation'])
                ||!is_array($row['service_details']??null)||!$row['service_details']){
                $skipped++;continue;
            }
            $components=[];$sources=[];$sum=0;$valid=true;
            // Taxi service shares are reported net of a parent-side tariff
            // bridge in legacy data. Treating that driver_share as contractual
            // GROSS would deduct 18.8% a second time. A signed source gross
            // is mandatory before computing a salary shadow for these rows.
            if(array_filter($row['service_details'], static function($service):bool {
                // A service-level source can conceal mixed student sources.
                if(!is_array($service)||($service['feeSource']??null)==='taxi')return true;
                $earned=self::integerRials($service['earnedGross']??null);
                $deductible=self::integerRials($service['deductibleGross']??null);
                return $earned===null||$deductible===null||$earned!==$deductible;
            })){
                $skipped++;continue;
            }
            foreach($row['service_details'] as $service){
                if((int)($service['days']??-1)!==30
                    ||!in_array($service['feeSource']??null,['taxi','agency','agreed'],true)){
                    $valid=false;break;
                }
                $monthly=self::integerRials($service['monthlyGross']??null);
                if($monthly===null){$valid=false;break;}
                $components[]=['monthly'=>$monthly,'days'=>30,'period'=>30];
                $sources[]=$service['feeSource'];
                $sum+=$monthly;
            }
            $gross=self::integerRials($row['gross_earned']??null);
            $net=self::integerRials($row['net_earned']??null);
            $deductions=self::integerRials($row['total_deductions']??null);
            $id=(int)($row['id']??0);
            if(!$valid||!$components||$id<1||$gross===null||$gross!==$sum
                ||$net===null||$deductions===null||$net+$deductions!==$gross){
                $skipped++;continue;
            }
            $records[]=[
                'driver_id'=>$id,'gross'=>$gross,
                'expected_net'=>$net,'expected_deductions'=>$deductions,
                'source'=>count(array_unique($sources))===1?$sources[0]:'agency',
                'components'=>$components
            ];
        }
        $report=self::compare($records);
        $report['summary']['skipped']=$skipped;
        $report['can_promote']=false;
        $report['provenance']='operational_aggregates_not_verified_source_fixture';
        return $report;
    }

    /** Strict, bounded integer conversion at a legacy read boundary only. */
    private static function integerRials(mixed $value): ?int
    {
        if(is_int($value))return $value>=0?$value:null;
        if(!is_string($value)&&!is_float($value))return null;
        $text=(string)$value;
        if(!preg_match('/^([0-9]+)(?:\\.0+)?$/D',$text,$match))return null;
        $digits=ltrim($match[1],'0');
        if($digits==='')return 0;
        if(strlen($digits)>strlen((string)PHP_INT_MAX)
            ||(strlen($digits)===strlen((string)PHP_INT_MAX)
                &&strcmp($digits,(string)PHP_INT_MAX)>0))return null;
        return (int)$digits;
    }

    public static function compare(array $records): array
    {
        $exact=[];$reference=[];$failures=[];
        foreach($records as $row){
            if(!is_array($row))throw new \InvalidArgumentException('Invalid shadow record');
            $id=$row['driver_id']??null;
            if(!is_int($id)||$id<1||isset($exact[$id])||isset($reference[$id]))
                throw new \InvalidArgumentException('Unique positive driver ID required');
            if(!isset($row['components'])||!is_array($row['components'])
                ||!isset($row['expected_net'],$row['expected_deductions'])
                ||!is_int($row['expected_net'])||!is_int($row['expected_deductions'])
                ||$row['expected_net']<0||$row['expected_deductions']<0)
                throw new \InvalidArgumentException('Audited shadow evidence is incomplete');
            if(!in_array($row['source']??null,['taxi','agency','agreed','unverified_excel_row'],true))
                throw new \InvalidArgumentException('Financial source must be documented');
            if(!isset($row['gross'])||!is_int($row['gross'])||$row['gross']<0
                ||$row['expected_net']+$row['expected_deductions']!==$row['gross'])
                throw new \InvalidArgumentException('Legacy gross, net and deductions do not reconcile');
            $gross=GrossResolver::resolve($row['components'])['gross'];
            if(!isset($row['gross'])||!is_int($row['gross'])||$row['gross']<0)
                throw new \InvalidArgumentException('Gross control must be a nonnegative integer');
            // Exact pre-rounding gross may be fractional. Its individual
            // posted value is verified AFTER largest-remainder batch allocation.
            $exact[$id]=$gross;
            $reference[$id]=$row;
        }
        $new=PayrollEngine::finalize($exact);
        $differences=[];$summary=['drivers'=>count($new),'gross'=>0,
            'deductions'=>0,'net'=>0,'unexplained'=>0,'intentional_policy_changes'=>0];
        foreach($new as $id=>$result){
            $legacy=$reference[$id];
            $gross=$result['gross_earned'];$deductions=$result['total_deductions'];$net=$result['net_earned'];
            $difference=$deductions-$legacy['expected_deductions'];
            $grossDifference=$gross-$legacy['gross'];
            // The old taxi exemption is intentionally different. All other
            // differences require documented reconciliation before rollout.
            $type=$grossDifference!==0?'unexplained_gross'
                :($difference===0?'matched'
                :(($legacy['source']??null)==='taxi' && $legacy['expected_deductions']===0
                    && $legacy['expected_net']===$legacy['gross']
                    ?'intentional_taxi_exemption_removal':'unexplained'));
            if($type==='unexplained'||$type==='unexplained_gross')$summary['unexplained']++;
            if($type==='intentional_taxi_exemption_removal')$summary['intentional_policy_changes']++;
            $differences[]=['driver_id'=>$id,'gross'=>$gross,
                'legacy_deductions'=>$legacy['expected_deductions'],'legacy_net'=>$legacy['expected_net'],
                'new_deductions'=>$deductions,'new_net'=>$net,
                'gross_delta'=>$grossDifference,'deduction_delta'=>$difference,'net_delta'=>$net-$legacy['expected_net'],
                'classification'=>$type,'policy_version'=>$result['policy_version']];
            $summary['gross']+=$gross;
            $summary['deductions']+=$deductions;
            $summary['net']+=$net;
        }
        $allSourcesVerified=!in_array('unverified_excel_row',array_column($reference,'source'),true);
        return ['summary'=>$summary,'rows'=>$differences,
            'can_promote'=>$allSourcesVerified&&$summary['drivers']===129&&$summary['unexplained']===0
                &&$summary['gross']===13390714045
                &&$summary['deductions']===2517454240
                &&$summary['net']===10873259805];
    }
}
