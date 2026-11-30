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
            if(!in_array($row['source']??null,['taxi','agency','agreed'],true))
                throw new \InvalidArgumentException('Financial source must be documented');
            if(!isset($row['gross'])||!is_int($row['gross'])||$row['gross']<0
                ||$row['expected_net']+$row['expected_deductions']!==$row['gross'])
                throw new \InvalidArgumentException('Legacy gross, net and deductions do not reconcile');
            $gross=GrossResolver::resolve($row['components'])['gross'];
            if(!isset($row['gross'])||!is_int($row['gross'])
                ||$gross->compare(new Fraction($row['gross']))!==0)
                throw new \InvalidArgumentException('Gross control total must reconcile exactly');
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
            // The old taxi exemption is intentionally different. All other
            // differences require documented reconciliation before rollout.
            $type=$difference===0?'matched'
                :(($legacy['source']??null)==='taxi' && $legacy['expected_deductions']===0
                    && $legacy['expected_net']===$legacy['gross']
                    ?'intentional_taxi_exemption_removal':'unexplained');
            if($type==='unexplained')$summary['unexplained']++;
            if($type==='intentional_taxi_exemption_removal')$summary['intentional_policy_changes']++;
            $differences[]=['driver_id'=>$id,'gross'=>$gross,
                'legacy_deductions'=>$legacy['expected_deductions'],'legacy_net'=>$legacy['expected_net'],
                'new_deductions'=>$deductions,'new_net'=>$net,
                'deduction_delta'=>$difference,'net_delta'=>$net-$legacy['expected_net'],
                'classification'=>$type,'policy_version'=>$result['policy_version']];
            $summary['gross']+=$gross;
            $summary['deductions']+=$deductions;
            $summary['net']+=$net;
        }
        return ['summary'=>$summary,'rows'=>$differences,
            'can_promote'=>$summary['drivers']===129&&$summary['unexplained']===0
                &&$summary['gross']===13390714045
                &&$summary['deductions']===2517454240
                &&$summary['net']===10873259805];
    }
}
