<?php
declare(strict_types=1);
namespace ServiceYar\Domain\Math;

final class Fraction
{
    public readonly int $num;
    public readonly int $den;

    public function __construct(int $num, int $den = 1)
    {
        FractionOverflowGuard::magnitude($num);
        FractionOverflowGuard::magnitude($den);
        if ($den === 0) throw new \InvalidArgumentException('Denominator zero');
        if ($den < 0) { $num = -$num; $den = -$den; }
        $g = FractionOverflowGuard::gcd($num, $den);
        $this->num = intdiv($num, $g);
        $this->den = intdiv($den, $g);
    }
    public function add(self $o): self
    {
        $g = FractionOverflowGuard::gcd($this->den, $o->den);
        $a = intdiv($this->den, $g);
        $b = intdiv($o->den, $g);
        try {
            $n = FractionOverflowGuard::add(FractionOverflowGuard::mul($this->num, $b),
                FractionOverflowGuard::mul($o->num, $a));
            $h = FractionOverflowGuard::gcd($n, $g);
            return new self(intdiv($n, $h), FractionOverflowGuard::mul($a, intdiv($o->den, $h)));
        }catch(\OverflowException $overflow){
            // Intermediate cross-products can exceed signed 64-bit even when
            // their sum cancels or reduces to a representable exact rational.
            $left=FractionOverflowGuard::mulChunked($this->num,$b);
            $right=FractionOverflowGuard::mulChunked($o->num,$a);
            $numerator=FractionOverflowGuard::addChunked($left,$right);
            if($numerator['sign']===0)return new self(0,1);
            $remainder=FractionOverflowGuard::divideChunked($numerator,$g)['remainder'];
            $h=FractionOverflowGuard::gcd($remainder,$g);
            $divided=FractionOverflowGuard::divideChunked($numerator,$h);
            if($divided['remainder']!==0)throw new \LogicException('Invalid exact fraction reduction');
            $num=FractionOverflowGuard::chunkedToInt($divided['quotient']);
            $den=FractionOverflowGuard::chunkedToInt(
                FractionOverflowGuard::mulChunked($a,intdiv($o->den,$h)));
            return new self($num,$den);
        }
    }
    public function sub(self $o): self { return $this->add(new self(-$o->num, $o->den)); }
    public function mul(self $o): self
    {
        $g = FractionOverflowGuard::gcd($this->num, $o->den);
        $h = FractionOverflowGuard::gcd($o->num, $this->den);
        $na=intdiv($this->num,$g);$nb=intdiv($o->num,$h);
        $da=intdiv($this->den,$h);$db=intdiv($o->den,$g);
        try{
            return new self(FractionOverflowGuard::mul($na,$nb),FractionOverflowGuard::mul($da,$db));
        }catch(\OverflowException $overflow){
            // Cross-cancellation already made this irreducible. If the final
            // chunks cannot fit signed int, reject rather than return a float.
            return new self(
                FractionOverflowGuard::chunkedToInt(FractionOverflowGuard::mulChunked($na,$nb)),
                FractionOverflowGuard::chunkedToInt(FractionOverflowGuard::mulChunked($da,$db))
            );
        }
    }
    public function div(self $o): self
    {
        if ($o->num === 0) throw new \InvalidArgumentException('Division by zero');
        return $this->mul(new self($o->den,$o->num));
    }
    /** Continued-fraction comparison avoids overflowing cross products. */
    public function compare(self $o): int
    {
        if ($this->num < 0 && $o->num >= 0) return -1;
        if ($this->num >= 0 && $o->num < 0) return 1;
        $sign = $this->num < 0 ? -1 : 1;
        $a=FractionOverflowGuard::magnitude($this->num); $b=$this->den;
        $c=FractionOverflowGuard::magnitude($o->num); $d=$o->den;
        while (true) {
            $q=intdiv($a,$b); $p=intdiv($c,$d);
            if ($q !== $p) return $sign * ($q <=> $p);
            $r=$a%$b; $s=$c%$d;
            if ($r === 0 || $s === 0) return $sign * ($r <=> $s);
            [$a,$b]=[$b,$r]; [$c,$d]=[$d,$s]; $sign=-$sign;
        }
    }
    public function __toString(): string { return $this->num . '/' . $this->den; }
}
