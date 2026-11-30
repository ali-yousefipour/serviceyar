<?php
declare(strict_types=1);
namespace ServiceYar\Domain\Math;

/**
 * Exact signed arithmetic. Intermediate multiplication and addition can use
 * little-endian 16-bit limbs (no float, BCMath or external extensions).
 * Public Fraction values remain signed 64-bit: a final non-representable
 * rational explicitly fails instead of silently becoming a float.
 */
final class FractionOverflowGuard
{
    private const RADIX=65536;

    public static function magnitude(int $n): int
    {
        if ($n === PHP_INT_MIN) throw new \OverflowException('Unsupported integer magnitude');
        return $n < 0 ? -$n : $n;
    }
    public static function add(int $a, int $b): int
    {
        self::magnitude($a); self::magnitude($b);
        if (($b > 0 && $a > PHP_INT_MAX - $b) ||
            ($b < 0 && $a < -PHP_INT_MAX - $b)) {
            throw new \OverflowException('Fraction addition overflow');
        }
        return $a + $b;
    }
    public static function mul(int $a, int $b): int
    {
        $x = self::magnitude($a); $y = self::magnitude($b);
        if ($x !== 0 && $y > intdiv(PHP_INT_MAX, $x)) {
            throw new \OverflowException('Fraction multiplication overflow');
        }
        return $a * $b;
    }
    public static function gcd(int $a, int $b): int
    {
        $a = self::magnitude($a); $b = self::magnitude($b);
        while ($b !== 0) { $r = $a % $b; $a = $b; $b = $r; }
        return $a;
    }

    private static function trim(array $words): array
    {
        while(count($words)>1&&end($words)===0)array_pop($words);
        return $words?:[0];
    }

    /**
     * Full signed 128-bit intermediate product, as 16-bit chunks.
     * The return is ['sign'=>-1|0|1,'words'=>[least..most]].
     * All intermediate limb sums are below 2^34, even for 64-bit operands.
     */
    public static function mulChunked(int $a,int $b): array
    {
        $x=self::magnitude($a);$y=self::magnitude($b);
        if($x===0||$y===0)return ['sign'=>0,'words'=>[0]];
        $left=[];$right=[];
        while($x>0){$left[]=$x%self::RADIX;$x=intdiv($x,self::RADIX);}
        while($y>0){$right[]=$y%self::RADIX;$y=intdiv($y,self::RADIX);}
        $words=array_fill(0,count($left)+count($right),0);
        foreach($left as $i=>$l){
            $carry=0;
            foreach($right as $j=>$r){
                $k=$i+$j;$sum=$words[$k]+$l*$r+$carry;
                $words[$k]=$sum%self::RADIX;$carry=intdiv($sum,self::RADIX);
            }
            $k=$i+count($right);
            while($carry>0){
                $sum=$words[$k]+$carry;
                $words[$k]=$sum%self::RADIX;
                $carry=intdiv($sum,self::RADIX);$k++;
            }
        }
        return ['sign'=>($a<0 xor $b<0)?-1:1,'words'=>self::trim($words)];
    }

    private static function compareMagnitude(array $a,array $b): int
    {
        $a=self::trim($a);$b=self::trim($b);
        if(count($a)!==count($b))return count($a)<=>count($b);
        for($i=count($a)-1;$i>=0;$i--)if($a[$i]!==$b[$i])return $a[$i]<=>$b[$i];
        return 0;
    }
    private static function addMagnitude(array $a,array $b): array
    {
        $length=max(count($a),count($b));$out=[];$carry=0;
        for($i=0;$i<$length;$i++){
            $value=($a[$i]??0)+($b[$i]??0)+$carry;
            $out[]=$value%self::RADIX;$carry=intdiv($value,self::RADIX);
        }
        if($carry)$out[]=$carry;
        return self::trim($out);
    }
    /** Assumes a >= b in magnitude. */
    private static function subtractMagnitude(array $a,array $b): array
    {
        $out=[];$borrow=0;
        for($i=0;$i<count($a);$i++){
            $value=$a[$i]-($b[$i]??0)-$borrow;
            if($value<0){$value+=self::RADIX;$borrow=1;}
            else $borrow=0;
            $out[]=$value;
        }
        return self::trim($out);
    }
    public static function addChunked(array $a,array $b): array
    {
        if(!$a['sign'])return $b;
        if(!$b['sign'])return $a;
        if($a['sign']===$b['sign'])
            return ['sign'=>$a['sign'],'words'=>self::addMagnitude($a['words'],$b['words'])];
        $cmp=self::compareMagnitude($a['words'],$b['words']);
        if($cmp===0)return ['sign'=>0,'words'=>[0]];
        return $cmp>0
            ?['sign'=>$a['sign'],'words'=>self::subtractMagnitude($a['words'],$b['words'])]
            :['sign'=>$b['sign'],'words'=>self::subtractMagnitude($b['words'],$a['words'])];
    }

    /** Divide a signed 128-bit intermediate by a positive signed 64-bit int. */
    public static function divideChunked(array $value,int $divisor): array
    {
        if($divisor<1)throw new \InvalidArgumentException('Positive divisor required');
        $words=$value['words'];$remainder=0;$quotient=array_fill(0,count($words),0);
        for($i=count($words)-1;$i>=0;$i--){
            $word=$words[$i];$out=0;
            for($bit=15;$bit>=0;$bit--){
                // rem*2+nextBit without the overflow of a signed 64-bit int.
                if($remainder >= $divisor-$remainder){
                    $remainder=$remainder-($divisor-$remainder);$qbit=1;
                }else{$remainder*=2;$qbit=0;}
                if(($word & (1<<$bit))!==0){
                    if($remainder===$divisor-1){$remainder=0;$qbit=1;}
                    else $remainder++;
                }
                if($qbit)$out|=1<<$bit;
            }
            $quotient[$i]=$out;
        }
        return ['quotient'=>['sign'=>$value['sign'],'words'=>self::trim($quotient)],
            'remainder'=>$remainder];
    }

    /** Final Fraction limbs must fit the supported symmetric signed int. */
    public static function chunkedToInt(array $value): int
    {
        $n=0;
        for($i=count($value['words'])-1;$i>=0;$i--){
            $n=self::add(self::mul($n,self::RADIX),$value['words'][$i]);
        }
        return $value['sign']<0?-$n:$n;
    }
}
