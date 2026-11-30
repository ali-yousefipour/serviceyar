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
        $n = FractionOverflowGuard::add(FractionOverflowGuard::mul($this->num, $b),
            FractionOverflowGuard::mul($o->num, $a));
        $h = FractionOverflowGuard::gcd($n, $g);
        return new self(intdiv($n, $h), FractionOverflowGuard::mul($a, intdiv($o->den, $h)));
    }
    public function sub(self $o): self { return $this->add(new self(-$o->num, $o->den)); }
    public function mul(self $o): self
    {
        $g = FractionOverflowGuard::gcd($this->num, $o->den);
        $h = FractionOverflowGuard::gcd($o->num, $this->den);
        return new self(FractionOverflowGuard::mul(intdiv($this->num,$g),intdiv($o->num,$h)),
            FractionOverflowGuard::mul(intdiv($this->den,$h),intdiv($o->den,$g)));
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
