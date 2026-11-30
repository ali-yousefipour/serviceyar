<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Domain\Math\Fraction;

/** Payroll-only policy. Never use this to price parent tuition. */
final class PayrollEngine
{
    public const VERSION='gross-188-rational-v2';
    public const RATES=['supervision'=>30,'coordination'=>10,'overhead'=>70,'insurance'=>78];

    public static function exact(int|Fraction $gross):array
    {
        $gross=is_int($gross)?new Fraction($gross):$gross;
        if($gross->num<0)throw new \InvalidArgumentException('Invalid payroll gross');
        $parts=[];$total=new Fraction(0);
        foreach(self::RATES as $key=>$rate){
            $part=$gross->mul(new Fraction($rate,1000));
            $parts[$key.'_deduction']=$part;
            $total=$total->add($part);
        }
        return $parts+['gross'=>$gross,'total_deductions'=>$total,'net_earned'=>$gross->sub($total)];
    }

    /** Each supplied rate is the original monthly driver basis, not parent tuition. */
    public static function calculateFromComponents(array $components):array
    {
        $gross=new Fraction(0);
        foreach($components as $component){
            $monthly=$component['monthly'];$days=$component['days'];$period=$component['period'];
            if(!is_int($monthly)||!is_int($days)||!is_int($period)||$monthly<0||$days<0||$period<1||$days>$period)
                throw new \InvalidArgumentException('Invalid payroll period component');
            $discount=$component['discount']??new Fraction(0);
            $base=(new Fraction($monthly))->mul(new Fraction($days,$period));
            if(!$discount instanceof Fraction||$discount->num<0||$discount->compare($base)>0)
                throw new \InvalidArgumentException('Invalid component discount');
            $gross=$gross->add($base->sub($discount));
        }
        return self::exact($gross);
    }

    /** Finalize one selected batch, allocating exact gross and deductions together. */
    public static function finalize(array $grossByDriver):array
    {
        $exact=[];$totals=[];$grosses=[];$total=new Fraction(0);$grossTotal=new Fraction(0);
        foreach($grossByDriver as $id=>$gross){
            if(!is_int($gross)&&!$gross instanceof Fraction)throw new \InvalidArgumentException('Exact gross required');
            $exact[$id]=self::exact($gross);
            $grosses[$id]=$exact[$id]['gross'];
            $totals[$id]=$exact[$id]['total_deductions'];
            $total=$total->add($totals[$id]);$grossTotal=$grossTotal->add($grosses[$id]);
        }
        $allocated=MoneyRoundingPolicy::allocateRemainder($totals,$total);
        $finalGross=MoneyRoundingPolicy::allocateRemainder($grosses,$grossTotal);
        $result=[];
        foreach($exact as $id=>$row){
            $parts=array_intersect_key($row,array_flip(array_map(static fn($k)=>$k.'_deduction',array_keys(self::RATES))));
            $parts=MoneyRoundingPolicy::allocateToTarget($parts,$allocated[$id]);
            $gross=$finalGross[$id];
            if($allocated[$id]>$gross)throw new \LogicException('Deduction exceeds finalized gross');
            $result[$id]=$parts+['earned'=>$gross,'gross_earned'=>$gross,'total_deductions'=>$allocated[$id],
                'net_earned'=>$gross-$allocated[$id],'deductible_gross'=>$gross,'exempt_gross'=>0,
                'deduction_rate'=>'18.8','supervision_rate'=>'3','coordination_rate'=>'1',
                'overhead_rate'=>'7','insurance_rate'=>'7.8','policy_version'=>self::VERSION,
                'deduction_origin'=>self::VERSION];
        }
        return $result;
    }
}
