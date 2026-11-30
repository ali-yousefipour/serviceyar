<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Domain\Math\Fraction;
use ServiceYar\Domain\Math\FractionOverflowGuard as Guard;

/** Only final posting may turn exact amounts into integer rials. */
final class MoneyRoundingPolicy
{
    public static function roundFinal(Fraction $value): int
    {
        $n=Guard::magnitude($value->num);
        $q=intdiv($n,$value->den);
        $r=$n%$value->den;
        // Compare with half without multiplying the remainder by two.
        if ($r >= $value->den-$r) $q=Guard::add($q,1);
        return $value->num<0 ? -$q : $q;
    }

    public static function allocateRemainder(array $parts, Fraction $targetTotal): array
    {
        return self::allocateToTarget($parts,self::roundFinal($targetTotal));
    }

    public static function allocateToTarget(array $parts,int $target): array
    {
        $floor=[];$remainders=[];$sum=0;
        foreach($parts as $key=>$value){
            if(!$value instanceof Fraction||$value->num<0)
                throw new \InvalidArgumentException('Nonnegative fraction required');
            $floor[$key]=intdiv($value->num,$value->den);
            $sum=Guard::add($sum,$floor[$key]);
            $remainders[$key]=new Fraction($value->num%$value->den,$value->den);
        }
        if($target<$sum)throw new \LogicException('Target below floors');
        $remaining=$target-$sum;
        $keys=array_keys($remainders);
        usort($keys,static fn($a,$b)=>$remainders[$b]->compare($remainders[$a])?:strcmp((string)$a,(string)$b));
        foreach($keys as $key){
            if($remaining===0)break;
            if($remainders[$key]->num===0)continue;
            $floor[$key]=Guard::add($floor[$key],1);$remaining--;
        }
        if($remaining!==0)throw new \LogicException('Unreconcilable final rounding target');
        return $floor;
    }
}
