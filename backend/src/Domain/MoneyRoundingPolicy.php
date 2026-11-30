<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

/** Final posting boundary: deterministic largest remainder, stable key tie-break. */
final class MoneyRoundingPolicy
{
    public static function allocate(array $milli,?int $target=null):array
    {
        $floor=[];$remainders=[];$sum=0;
        foreach($milli as $key=>$value){
            if(!is_int($value)||$value<0||$value>PHP_INT_MAX-$sum)
                throw new \InvalidArgumentException('Invalid exact money');
            $sum+=$value;$floor[$key]=intdiv($value,1000);$remainders[$key]=$value%1000;
        }
        $target??=intdiv($sum,1000)+(($sum%1000)>=500?1:0);
        $remaining=$target-array_sum($floor);
        $keys=array_keys($remainders);
        usort($keys,static fn($a,$b)=>($remainders[$b]<=>$remainders[$a])?:strcmp((string)$a,(string)$b));
        foreach($keys as $key){
            if($remaining===0)break;
            if($remainders[$key]===0)continue;
            $floor[$key]++;$remaining--;
        }
        if($remaining!==0)throw new \LogicException('Unreconcilable final rounding target');
        return $floor;
    }
}
