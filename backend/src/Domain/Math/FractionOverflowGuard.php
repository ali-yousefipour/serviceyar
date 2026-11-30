<?php
declare(strict_types=1);
namespace ServiceYar\Domain\Math;

/** Symmetric signed integer domain; never allow PHP to promote a result to float. */
final class FractionOverflowGuard
{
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
}
