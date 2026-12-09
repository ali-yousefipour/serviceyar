<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Domain\Math\FractionOverflowGuard as Guard;

/** Compare issued payroll to independent reference rows. No mutation or guessing. */
final class PayrollPeriodAudit
{
    public const COLUMNS=['driver_id','gross_irr','supervision_irr','coordination_irr','overhead_irr','insurance_irr','deductions_irr','net_irr'];
    private const MAP=['gross_irr'=>'earned','supervision_irr'=>'supervision_deduction','coordination_irr'=>'coordination_deduction',
        'overhead_irr'=>'overhead_deduction','insurance_irr'=>'insurance_deduction','deductions_irr'=>'total_deductions','net_irr'=>'net_earned'];

    private static function integer(mixed $value):int
    {
        if(!is_int($value)&&!is_string($value))throw new \InvalidArgumentException('Exact whole IRR required');
        $s=(string)$value;
        if(!preg_match('/^(0|[1-9][0-9]{0,15})(?:\.0{1,2})?$/D',$s,$m))
            throw new \InvalidArgumentException('Invalid nonnegative whole IRR');
        return (int)$m[1];
    }
    private static function index(array $rows,bool $reference):array
    {
        $out=[];
        foreach($rows as $row){
            $id=self::integer($row['driver_id']??null);
            if(!$id||isset($out[$id]))throw new \InvalidArgumentException('Missing or duplicate driver identity');
            foreach(self::MAP as $field=>$posted)$out[$id][$field]=self::integer($row[$reference?$field:$posted]??null);
            $v=$out[$id];
            $ded=0;foreach(['supervision_irr','coordination_irr','overhead_irr','insurance_irr'] as $k)$ded=Guard::add($ded,$v[$k]);
            if($ded!==$v['deductions_irr']||$ded>$v['gross_irr']||$v['gross_irr']-$ded!==$v['net_irr'])
                throw new \InvalidArgumentException(($reference?'Reference':'Posted').' conservation failed for driver '.$id);
        }
        ksort($out,SORT_NUMERIC);return $out;
    }

    public static function compare(array $posted,array $reference):array
    {
        if(!$reference||!$posted)throw new \InvalidArgumentException('Both actual document and independent reference required');
        $a=self::index($posted,false);$b=self::index($reference,true);
        $totals=[];$diffs=[];$items=[];$matched=0;$unverified=0;
        foreach(self::MAP as $field=>$unused)$totals[$field]=['posted'=>0,'reference'=>0,'delta'=>0];
        $ids=array_unique(array_merge(array_keys($a),array_keys($b)));sort($ids,SORT_NUMERIC);
        foreach($ids as $id){
            $x=$a[$id]??null;$y=$b[$id]??null;$delta=[];$allDelta=[];
            foreach(self::MAP as $field=>$unused){
                if($x!==null)$totals[$field]['posted']=Guard::add($totals[$field]['posted'],$x[$field]);
                if($y!==null)$totals[$field]['reference']=Guard::add($totals[$field]['reference'],$y[$field]);
                // A missing driver is not proof of zero entitlement. Retain
                // observed source totals, but suppress the unmatched delta.
                $allDelta[$field]=$x===null||$y===null?null:$x[$field]-$y[$field];
                if($allDelta[$field]!==null&&$allDelta[$field]!==0)$delta[$field]=$allDelta[$field];
            }
            $status=$x===null?'missing_posted':($y===null?'missing_reference':($delta?'amount_mismatch':'matched'));
            $state=$x===null||$y===null?'UNVERIFIED':($delta?'REVIEW':'MATCHED');
            if($state==='UNVERIFIED')$unverified++;
            if($state==='MATCHED')$matched++;
            else $diffs[]=['driverId'=>$id,'status'=>$status,'audit_state'=>$state,'delta'=>$state==='UNVERIFIED'?null:$delta];
            $items[]=['driverId'=>$id,'status'=>$status,'audit_state'=>$state,'posted'=>$x,'reference'=>$y,'delta'=>$allDelta];
        }
        foreach($totals as &$total)$total['delta']=$unverified?null:$total['posted']-$total['reference'];
        unset($total);
        return ['pass'=>!$diffs,'readOnly'=>true,'audit_state'=>$unverified?'UNVERIFIED':($diffs?'REVIEW':'MATCHED'),
            'postedCount'=>count($a),'referenceCount'=>count($b),'matchedCount'=>$matched,'unverifiedCount'=>$unverified,
            'mismatchCount'=>count($diffs),'totals'=>$totals,'differences'=>$diffs,'items'=>$items];
    }
}
