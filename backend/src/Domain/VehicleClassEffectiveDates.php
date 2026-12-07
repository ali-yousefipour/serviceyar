<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use DateTimeImmutable;
use DateTimeZone;
use ServiceYar\Auth\AuthException;

/**
 * Pure effective-date and proration rules for vehicle-class changes.
 * This does not mutate student invoices, immutable contracts, or payroll.
 * Financial services must consume frozen rate periods rather than current vehicle class.
 */
final class VehicleClassEffectiveDates
{
    public static function parseChoices(array $body): array
    {
        $contractChoice=self::boolChoice($body,'updateContract');
        $contract=$contractChoice
            ?self::requireDate($body['contractEffectiveDate']??null,'تاریخ اعمال تغییر کلاس در قرارداد')
            :null;
        $debt=self::boolChoice($body,'updateStudentDebt');
        $pay=self::boolChoice($body,'updateDriverPay');
        return [
            'updateContract'=>$contractChoice,
            'contractEffectiveDate'=>$contract,
            'updateStudentDebt'=>$debt,
            'studentDebtEffectiveDate'=>$debt
                ?self::requireDate($body['studentDebtEffectiveDate']??null,'تاریخ اعمال نرخ جدید بدهی دانش‌آموز')
                :null,
            'updateDriverPay'=>$pay,
            'driverPayEffectiveDate'=>$pay
                ?self::requireDate($body['driverPayEffectiveDate']??null,'تاریخ اعمال نرخ جدید حقوق راننده')
                :null,
        ];
    }

    private static function boolChoice(array $body,string $name): bool
    {
        if(!array_key_exists($name,$body)||!is_bool($body[$name]))
            throw new AuthException(422,'تصمیم اعمال تغییرات مالی باید صریحاً با بله یا خیر ثبت شود.','VEHICLE_CLASS_CHOICE_REQUIRED');
        return $body[$name];
    }

    public static function requireDate(mixed $date,string $title): string
    {
        if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))
            throw new AuthException(422,$title.' معتبر نیست.','INVALID_EFFECTIVE_DATE');
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('UTC'));
        if(!$parsed||$parsed->format('Y-m-d')!==$date)
            throw new AuthException(422,$title.' معتبر نیست.','INVALID_EFFECTIVE_DATE');
        return $date;
    }

    /** Distribute historical vehicle classes over a calendar statement month. */
    public static function tariffWeights(string $from,string $to,array $periods,int $fallbackClass,int $currentDistance): array
    {
        self::requireDate($from,'شروع دوره');self::requireDate($to,'پایان دوره');
        $first=new DateTimeImmutable($from);$last=new DateTimeImmutable($to);
        if($first>$last||$first->diff($last)->days>30)
            throw new AuthException(422,'دوره تعرفه باید حداکثر یک ماه باشد.','INVALID_RATE_PERIOD');
        usort($periods,static fn($a,$b)=>strcmp($a['effective_date'],$b['effective_date'])?:((int)$a['id']<=>(int)$b['id']));
        $initialDistance=$currentDistance;
        foreach($periods as $period){
            $decision=json_decode((string)($period['decision_snapshot']??'{}'),true);
            if(($decision['source']??'')==='student_distance'){$initialDistance=(int)$decision['oldDistanceKm'];break;}
        }
        $days=(int)$first->diff($last)->days+1;$weights=[];
        for($day=$first;$day<=$last;$day=$day->modify('+1 day')){
            $class=(int)($periods[0]['old_class']??$fallbackClass);$distance=$initialDistance;
            foreach($periods as $period){
                if($period['effective_date']>$day->format('Y-m-d'))break;
                $class=(int)$period['new_class'];
                $decision=json_decode((string)($period['decision_snapshot']??'{}'),true);
                if(($decision['source']??'')==='student_distance')$distance=(int)$decision['input']['distanceKm'];
            }
            $key=$class.':'.$distance;
            if(!isset($weights[$key]))$weights[$key]=['class'=>$class,'distance'=>$distance,'share'=>0];
            $weights[$key]['share']+=1/$days;
        }
        return array_values($weights);
    }

    public static function classWeights(string $from,string $to,array $periods,int $fallbackClass): array
    {
        self::requireDate($from,'شروع دوره');self::requireDate($to,'پایان دوره');
        if($from>$to)throw new AuthException(422,'بازه محاسبه نامعتبر است.','INVALID_RATE_PERIOD');
        if(!$periods)return [$fallbackClass=>1.0];
        usort($periods,static fn($a,$b)=>strcmp((string)$a['effective_date'],(string)$b['effective_date'])
            ?:((int)($a['id']??0)<=>(int)($b['id']??0)));
        $start=new DateTimeImmutable($from.'T12:00:00+00:00');
        $end=new DateTimeImmutable($to.'T12:00:00+00:00');
        $days=(int)$start->diff($end)->days+1;
        if($days>31)throw new AuthException(422,'دوره باید حداکثر یک ماه باشد.','INVALID_RATE_PERIOD');
        $totals=[];
        for($date=$start;$date<=$end;$date=$date->modify('+1 day')){
            $day=$date->format('Y-m-d');
            $class=(int)($periods[0]['old_class']??$fallbackClass);
            foreach($periods as $period){
                if((string)$period['effective_date']>$day)break;
                $class=(int)$period['new_class'];
            }
            if(!in_array($class,[1,2,3],true))
                throw new AuthException(422,'کلاس خودروی سابق در تاریخچه معتبر نیست.','INVALID_HISTORIC_CLASS');
            $totals[$class]=($totals[$class]??0)+1;
        }
        return array_map(static fn(int $daysForClass)=>$daysForClass/$days,$totals);
    }

    /**
     * Project the full contracted school year by successive signed rate
     * periods. The academic-year boundaries and 8.5/9 month rule come from
     * ContractBilling, so the source invoice is never recalculated in place.
     */
    public static function annualEntitlement(string $year,bool $primary,int $currentMonthly,array $periods): int
    {
        $bounds=ContractBilling::defaults($year,$primary);
        $start=$bounds['startDate'];$end=$bounds['endDate'];
        if(!$periods){
            $days=ContractBilling::quote($year,$start,$end,0)['days'];
            return MoneyRoundingPolicy::roundFinal((new Math\Fraction($currentMonthly))->mul(new Math\Fraction($days,30)));
        }
        usort($periods,static fn($a,$b)=>strcmp((string)$a['effective_date'],(string)$b['effective_date'])
            ?:((int)($a['id']??0)<=>(int)($b['id']??0)));
        $rate=(int)$periods[0]['old_monthly_irr'];
        $cursor=$start;$total=new Math\Fraction(0);
        foreach($periods as $period){
            $effective=self::requireDate($period['effective_date'],'تاریخ دوره');
            if($effective>$cursor){
                $last=min($end,(new DateTimeImmutable($effective))->modify('-1 day')->format('Y-m-d'));
                if($cursor<=$last)
                    $total=$total->add((new Math\Fraction($rate))->mul(new Math\Fraction(ContractBilling::quote($year,$cursor,$last,0)['days'],30)));
            }
            $cursor=max($cursor,$effective);
            $rate=(int)$period['new_monthly_irr'];
            if($cursor>$end)break;
        }
        if($cursor<=$end)$total=$total->add((new Math\Fraction($rate))->mul(new Math\Fraction(ContractBilling::quote($year,$cursor,$end,0)['days'],30)));
        return MoneyRoundingPolicy::roundFinal($total);
    }

    /**
     * Prorate a continuous ISO date period [start,end] with old/new monthly
     * rates. The caller supplies ONE complete accounting month (normally
     * a Jalali month converted to ISO). Denominator is the actual day count
     * of that accounting period; final rounding happens only once.
     * This routine must never be called across multiple accounting months.
     */
    /**
     * Blend multiple successive class changes within one accounting period.
     * The periods must be ordered chronologically; the oldest entry contains
     * the immutable rate that applied before the first change.
     * Returns the existing monthly rate when no approved changes exist.
     */
    public static function blendedRate(string $from,string $to,int $currentMonthly,array $periods): int
    {
        self::requireDate($from,'شروع دوره');self::requireDate($to,'پایان دوره');
        if($from>$to)throw new AuthException(422,'بازه محاسبه نامعتبر است.','INVALID_RATE_PERIOD');
        $days=EffectiveDatedFinancialTimeline::days($from,EffectiveDatedFinancialTimeline::next($to));
        return MoneyRoundingPolicy::roundFinal(self::exactPeriodRate($from,$to,$currentMonthly,$periods,$days));
    }

    /** Sum exact day fractions over the actual served subset of a full
     * accounting month. No monthly-average rounding before part-month pay. */
    public static function exactPeriodRate(string $from,string $to,int $currentMonthly,array $periods,int $denominator):Math\Fraction
    {
        self::requireDate($from,'شروع دوره');self::requireDate($to,'پایان دوره');
        if($from>$to||$currentMonthly<0||$denominator<1||$denominator>31)
            throw new AuthException(422,'بازه یا مبلغ محاسبه نامعتبر است.','INVALID_RATE_PERIOD');
        $days=EffectiveDatedFinancialTimeline::days($from,EffectiveDatedFinancialTimeline::next($to));
        if($days>$denominator)
            throw new AuthException(422,'بازه یا مبلغ محاسبه نامعتبر است.','INVALID_RATE_PERIOD');
        if(!$periods)return (new Math\Fraction($currentMonthly))->mul(new Math\Fraction($days,$denominator));
        usort($periods,static fn($a,$b)=>strcmp((string)$a['effective_date'],(string)$b['effective_date'])
            ?: ((int)($a['id']??0)<=>(int)($b['id']??0)));
        $total=new Math\Fraction(0);
        for($day=$from;$day<=$to;$day=EffectiveDatedFinancialTimeline::next($day)){
            $rate=(int)$periods[0]['old_monthly_irr'];
            foreach($periods as $period){
                if((string)$period['effective_date']>$day)break;
                $rate=(int)$period['new_monthly_irr'];
            }
            if($rate<0)throw new AuthException(409,'نرخ مستند منفی است.','INVALID_HISTORIC_DRIVER_RATE');
            $total=$total->add(new Math\Fraction($rate,$denominator));
        }
        return $total;
    }

    public static function splitRates(string $start,string $end,string $effectiveDate,
        int $oldMonthly,int $newMonthly): array
    {
        foreach([[$start,'شروع دوره'],[$end,'پایان دوره'],[$effectiveDate,'تاریخ تغییر']] as [$date,$name])
            self::requireDate($date,$name);
        if($start>$end||$oldMonthly<0||$newMonthly<0)
            throw new AuthException(422,'بازه یا مبلغ دوره نامعتبر است.','INVALID_RATE_PERIOD');
        $cursor=new DateTimeImmutable($start.'T12:00:00+00:00');
        $last=new DateTimeImmutable($end.'T12:00:00+00:00');
        $oldDays=0;$newDays=0;
        $totalDays=(int)$cursor->diff($last)->days+1;
        if($totalDays>31)throw new AuthException(422,'دوره محاسبه باید حداکثر یک ماه باشد.','INVALID_RATE_PERIOD');
        while($cursor<=$last){
            $day=$cursor->format('Y-m-d');
            if($day<$effectiveDate)$oldDays++;
            else $newDays++;
            $cursor=$cursor->modify('+1 day');
        }
        return [
            'startDate'=>$start,'endDate'=>$end,'effectiveDate'=>$effectiveDate,
            'oldDays'=>$oldDays,'newDays'=>$newDays,'totalDays'=>$totalDays,
            'oldMonthlyIrr'=>$oldMonthly,'newMonthlyIrr'=>$newMonthly,
            'amountIrr'=>MoneyRoundingPolicy::roundFinal(
                (new Math\Fraction($oldMonthly))->mul(new Math\Fraction($oldDays,$totalDays))
                    ->add((new Math\Fraction($newMonthly))->mul(new Math\Fraction($newDays,$totalDays)))),
        ];
    }
}
