<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

/** Payroll-only policy. Never use this to price parent tuition. */
final class PayrollEngine
{
    public const VERSION='gross-188-v1';
    public const RATES=['supervision'=>30,'coordination'=>10,'overhead'=>70,'insurance'=>78];

    /** Exact milli-rial integers for integer-rial gross; no intermediate rounding. */
    public static function exact(int $gross):array
    {
        if($gross<0||$gross>intdiv(PHP_INT_MAX,1000))
            throw new \InvalidArgumentException('Invalid payroll gross');
        $parts=[];
        foreach(self::RATES as $key=>$rate)$parts[$key.'_deduction']=$gross*$rate;
        $total=array_sum($parts);
        return $parts+['gross'=>$gross*1000,'total_deductions'=>$total,'net_earned'=>$gross*1000-$total];
    }

    /** Finalize one selected document batch, preserving its rounded aggregate. */
    public static function finalize(array $grossByDriver):array
    {
        $exact=[];$totals=[];
        foreach($grossByDriver as $id=>$gross){
            if(!is_int($gross))throw new \InvalidArgumentException('Integer rial gross required');
            $exact[$id]=self::exact($gross);$totals[$id]=$exact[$id]['total_deductions'];
        }
        $allocated=MoneyRoundingPolicy::allocate($totals);
        $result=[];
        foreach($exact as $id=>$row){
            $parts=array_intersect_key($row,array_flip(array_map(static fn($k)=>$k.'_deduction',array_keys(self::RATES))));
            $parts=MoneyRoundingPolicy::allocate($parts,$allocated[$id]);
            $gross=$grossByDriver[$id];
            $result[$id]=$parts+['earned'=>$gross,'gross_earned'=>$gross,'total_deductions'=>$allocated[$id],
                'net_earned'=>$gross-$allocated[$id],'deductible_gross'=>$gross,'exempt_gross'=>0,
                'deduction_rate'=>18.8,'supervision_rate'=>3.0,'coordination_rate'=>1.0,
                'overhead_rate'=>7.0,'insurance_rate'=>7.8,'policy_version'=>self::VERSION,
                'deduction_origin'=>self::VERSION];
        }
        return $result;
    }
}
