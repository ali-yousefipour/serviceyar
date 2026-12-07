<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

final class StudentDiscountMath
{
    // Rate is thousandths of one percent: 20% = 20000.
    // Bases must be undiscounted by this specific discount, after ordinary tariff rules.
    public static function calculate(int $studentBase, int $driverBase, int $rate, bool $student, bool $driver): array
    {
        if ($studentBase < 0 || $driverBase < 0 || $rate <= 0 || $rate > 100000 || (!$student && !$driver)) {
            throw new \InvalidArgumentException('Invalid discount bases, rate or scope');
        }
        $s = $student ? self::amount($studentBase, $rate) : 0;
        $d = $driver ? self::amount($driverBase, $rate) : 0;
        return ['studentDiscount'=>$s,'driverDiscount'=>$d,'studentNet'=>$studentBase-$s,'driverNet'=>$driverBase-$d,'companyShare'=>($studentBase-$s)-($driverBase-$d)];
    }

    /** Discount only the effective rate on each overlapping service day.
     * The denominator is the full accounting period, not the discount span. */
    public static function driverPeriodDiscount(string $lo,string $hi,int $periodDays,int $base,array $history,int $rate):int
    {
        if($periodDays<1||$periodDays>31||$lo>$hi)throw new \InvalidArgumentException('Invalid discount period');
        if($base<0||$rate<1||$rate>100000)throw new \InvalidArgumentException('Invalid discount bases or rate');
        $total=new Math\Fraction(0);
        $weight=new Math\Fraction($rate,100000*$periodDays);
        for($day=new \DateTimeImmutable($lo);$day->format('Y-m-d')<=$hi;$day=$day->modify('+1 day')){
            $date=$day->format('Y-m-d');
            $dailyMonthly=$history?VehicleClassEffectiveDates::blendedRate($date,$date,$base,$history):$base;
            if($dailyMonthly<0)throw new \InvalidArgumentException('Invalid documented monthly rate');
            $total=$total->add((new Math\Fraction($dailyMonthly))->mul($weight));
        }
        return MoneyRoundingPolicy::roundFinal($total);
    }

    private static function amount(int $base, int $rate): int
    {
        // Split before multiplying to avoid overflow and round half up to the base currency unit.
        return intdiv($base,100000)*$rate + intdiv(($base%100000)*$rate+50000,100000);
    }
}
