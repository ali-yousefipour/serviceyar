<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Domain\Math\Fraction;

/**
 * Exact, pre-rounding driver gross resolver. Parent fares and separately
 * published taxi tariff shares must never be supplied as driver gross.
 * A component is an approved driver monthly rate, inclusive service days,
 * accounting-period days and an optional exact driver-side discount.
 */
final class GrossResolver
{
    public static function resolve(array $components): array
    {
        $gross=new Fraction(0);
        $resolved=[];
        foreach($components as $index=>$component){
            if(!is_array($component))throw new \InvalidArgumentException('Invalid gross component');
            $monthly=$component['monthly']??null;
            $days=$component['days']??null;
            $period=$component['period']??null;
            if(!is_int($monthly)||!is_int($days)||!is_int($period)
                ||$monthly<0||$days<0||$period<1||$days>$period||$period>31)
                throw new \InvalidArgumentException('Invalid driver amount or service period');
            $discount=$component['discount']??new Fraction(0);
            if(!$discount instanceof Fraction||$discount->num<0)
                throw new \InvalidArgumentException('Discount must be an exact nonnegative fraction');
            $rate=new Fraction($monthly);
            $beforeDiscount=$rate->mul(new Fraction($days,$period));
            if($discount->compare($beforeDiscount)>0)
                throw new \InvalidArgumentException('Discount exceeds driver gross');
            $amount=$beforeDiscount->sub($discount);
            $gross=$gross->add($amount);
            $resolved[]=['index'=>$index,'gross'=>$amount,'before_discount'=>$beforeDiscount,
                'discount'=>$discount,'days'=>$days,'period'=>$period];
        }
        return ['gross'=>$gross,'components'=>$resolved,'policy_version'=>PayrollEngine::VERSION];
    }
}
