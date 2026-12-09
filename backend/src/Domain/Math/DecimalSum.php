<?php
declare(strict_types=1);
namespace ServiceYar\Domain\Math;

/** Exact decimal aggregation of persisted report amounts.
 * No tariff, allocation, or rounding policy is implemented here.
 * Digitwise addition/subtraction does not depend on PHP_INT_MAX or BCMath. */
final class DecimalSum
{
    private static function parts(string|int $value):array
    {
        $s=(string)$value;
        if(!preg_match('/^(-?)(\d+)(?:\.(\d+))?$/D',$s,$m))
            throw new \InvalidArgumentException('Exact decimal value required');
        $fraction=$m[3]??'';
        $digits=ltrim($m[2].$fraction,'0')?:'0';
        return [$digits==='0'?1:($m[1]==='-'?-1:1),$digits,strlen($fraction)];
    }

    private static function magnitudeCompare(string $a,string $b):int
    {
        $a=ltrim($a,'0')?:'0';$b=ltrim($b,'0')?:'0';
        return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
    }

    private static function magnitudeAdd(string $a,string $b):string
    {
        $i=strlen($a)-1;$j=strlen($b)-1;$carry=0;$out='';
        while($i>=0||$j>=0||$carry){
            $v=$carry+($i>=0?ord($a[$i--])-48:0)+($j>=0?ord($b[$j--])-48:0);
            $out.=chr(48+$v%10);$carry=intdiv($v,10);
        }
        return ltrim(strrev($out),'0')?:'0';
    }

    /** Requires a >= b. */
    private static function magnitudeSubtract(string $a,string $b):string
    {
        $i=strlen($a)-1;$j=strlen($b)-1;$borrow=0;$out='';
        while($i>=0){
            $v=ord($a[$i--])-48-$borrow-($j>=0?ord($b[$j--])-48:0);
            $borrow=$v<0?1:0;
            $out.=chr(48+$v+10*$borrow);
        }
        if($borrow)throw new \LogicException('Negative decimal magnitude');
        return ltrim(strrev($out),'0')?:'0';
    }

    public static function add(string|int $left,string|int $right):string
    {
        [$signA,$a,$scaleA]=self::parts($left);
        [$signB,$b,$scaleB]=self::parts($right);
        $scale=max($scaleA,$scaleB);
        $a.=str_repeat('0',$scale-$scaleA);$b.=str_repeat('0',$scale-$scaleB);
        $sign=$signA;
        if($signA===$signB)$result=self::magnitudeAdd($a,$b);
        elseif(self::magnitudeCompare($a,$b)>=0)$result=self::magnitudeSubtract($a,$b);
        else{$result=self::magnitudeSubtract($b,$a);$sign=$signB;}
        $prefix=$sign<0&&$result!=='0'?'-':'';
        if(!$scale)return $prefix.$result;
        $result=str_pad($result,$scale+1,'0',STR_PAD_LEFT);
        return $prefix.substr($result,0,-$scale).'.'.substr($result,-$scale);
    }

    public static function subtract(string|int $left,string|int $right):string
    {
        $s=(string)$right;
        return self::add($left,str_starts_with($s,'-')?substr($s,1):'-'.$s);
    }

    public static function excelNumericSafe(string|int $value):bool
    {
        [, $digits, $scale]=self::parts($value);
        // Excel supports only 15 significant decimal digits. Trailing
        // fractional zeroes are not significant; integer digits are retained.
        while($scale>0&&str_ends_with($digits,'0')){$digits=substr($digits,0,-1);$scale--;}
        return strlen($digits)<=15;
    }
}
