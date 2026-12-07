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
        $totals=[];$diffs=[];$matched=0;
        foreach(self::MAP as $field=>$unused)$totals[$field]=['posted'=>0,'reference'=>0,'delta'=>0];
        foreach(array_unique(array_merge(array_keys($a),array_keys($b))) as $id){
            $x=$a[$id]??null;$y=$b[$id]??null;$delta=[];
            foreach(self::MAP as $field=>$unused){
                $v=$x[$field]??0;$w=$y[$field]??0;
                $totals[$field]['posted']=Guard::add($totals[$field]['posted'],$v);
                $totals[$field]['reference']=Guard::add($totals[$field]['reference'],$w);
                $totals[$field]['delta']=Guard::add($totals[$field]['delta'],$v-$w);
                if($v!==$w)$delta[$field]=$v-$w;
            }
            if($x===null||$y===null||$delta)$diffs[]=['driverId'=>$id,'status'=>$x===null?'missing_posted':($y===null?'missing_reference':'amount_mismatch'),'delta'=>$delta];
            else $matched++;
        }
        return ['pass'=>!$diffs,'readOnly'=>true,'postedCount'=>count($a),'referenceCount'=>count($b),'matchedCount'=>$matched,
            'mismatchCount'=>count($diffs),'totals'=>$totals,'differences'=>$diffs];
    }
}
