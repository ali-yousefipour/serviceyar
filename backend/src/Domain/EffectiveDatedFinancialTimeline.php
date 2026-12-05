<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use DateTimeImmutable;
use DateTimeZone;
use ServiceYar\Auth\AuthException;

/**
 * Immutable civil-day partitions. Dates are Gregorian service dates in
 * Asia/Tehran; instants/audit timestamps are UTC. Each interval is [from,to).
 * Never infer a driver from a currently assigned vehicle.
 */
final class EffectiveDatedFinancialTimeline
{
    public static function date(string $date): string
    {
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Asia/Tehran'));
        if (!$parsed || $parsed->format('Y-m-d')!==$date)
            throw new AuthException(422,'تاریخ واقعی خدمت نامعتبر است.','INVALID_EFFECTIVE_DATE');
        return $date;
    }

    public static function next(string $day): string
    {
        return (new DateTimeImmutable(self::date($day).' 12:00:00',new DateTimeZone('Asia/Tehran')))
            ->modify('+1 day')->format('Y-m-d');
    }

    public static function days(string $from,string $to): int
    {
        self::date($from);self::date($to);
        if($to<$from)throw new AuthException(422,'پایان بازه قبل از شروع آن است.','INVALID_FINANCIAL_INTERVAL');
        $a=new DateTimeImmutable($from.' 12:00:00',new DateTimeZone('Asia/Tehran'));
        $b=new DateTimeImmutable($to.' 12:00:00',new DateTimeZone('Asia/Tehran'));
        return (int)$a->diff($b)->days;
    }

    /** Partition a documented handover; oldEnd is inclusive; newStart is inclusive. */
    public static function handover(string $start,string $endExclusive,string $oldLast,string $newFirst,
        int $oldDriver,int $newDriver,int $oldClass,int $newClass):array
    {
        self::date($start);self::date($endExclusive);
        self::date($oldLast);self::date($newFirst);
        if($start >= $endExclusive || $oldLast >= $newFirst ||
            $oldDriver<1 || $newDriver<1)
            throw new AuthException(422,'مدارک انتقال راننده یا بازه مالی ناسازگار هستند.','INVALID_DRIVER_HANDOVER');
        $oldTo=self::next($oldLast);
        $rows=[
            ['from'=>$start,'to'=>min($endExclusive,$oldTo),'driverId'=>$oldDriver,'vehicleClass'=>$oldClass,'kind'=>'old_driver'],
            ['from'=>max($start,$oldTo),'to'=>min($endExclusive,$newFirst),'driverId'=>0,'vehicleClass'=>0,'kind'=>'no_driver'],
            ['from'=>max($start,$newFirst),'to'=>$endExclusive,'driverId'=>$newDriver,'vehicleClass'=>$newClass,'kind'=>'new_driver'],
        ];
        $rows=array_values(array_filter($rows,static fn(array $r):bool=>$r['from']<$r['to']));
        if(!$rows||$rows[0]['from']!==$start || $rows[count($rows)-1]['to']!==$endExclusive)
            throw new AuthException(409,'بازه خدمت با تاریخچه موجود کامل پوشش داده نمی‌شود.','INCOMPLETE_DRIVER_HANDOVER');
        foreach($rows as $i=>$row){
            if($i>0&&$rows[$i-1]['to']!==$row['from'])
                throw new AuthException(409,'بازه خدمت پیوسته نیست.','INCOMPLETE_DRIVER_HANDOVER');
            if($row['driverId']>0&&!in_array($row['vehicleClass'],[1,2,3],true))
                throw new AuthException(409,'کلاس مستند خودرو برای بازه لازم است.','MISSING_HISTORICAL_VEHICLE_CLASS');
        }
        return $rows;
    }

    /**
     * Whole-rial half-up proration without floating point or multiplying
     * an unbounded large monetary amount by a scaling constant.
     */
    public static function prorate(int $monthly,int $numerator,int $denominator):int
    {
        if($monthly<0||$monthly>999999999999||$denominator<1||$denominator>366||
            $numerator<0||$numerator>$denominator)
            throw new AuthException(422,'مبلغ یا تعداد روزهای محاسبه معتبر نیست.','INVALID_PRORATION');
        return intdiv($monthly,$denominator)*$numerator+
            intdiv(($monthly%$denominator)*$numerator+intdiv($denominator,2),$denominator);
    }

    /** Existing assignment rows have inclusive ends. Only the documented
     * handover gap may be absent from an otherwise complete membership. */
    public static function assertHandoverMembership(array $periods,string $start,string $end,string $oldLast,string $newFirst):void
    {
        $cursor=self::date($start);
        $limit=self::next($end);
        $gapFrom=self::next($oldLast);
        foreach($periods as $period){
            $from=max($start,self::date((string)$period['effective_from']));
            $to=$period['effective_to']===null?$limit:min($limit,self::next((string)$period['effective_to']));
            if($from >= $to)continue;
            if($from<$cursor || ($from>$cursor && !($cursor >= $gapFrom && $from <= $newFirst)))
                throw new AuthException(409,'بازه عضویت دارای تداخل یا وقفه مستقل است.','COMPLEX_MEMBERSHIP_REQUIRES_TIMELINE');
            $cursor=$to;
        }
        if($cursor!==$limit)
            throw new AuthException(409,'عضویت تا پایان قرارداد ادامه ندارد.','COMPLEX_MEMBERSHIP_REQUIRES_TIMELINE');
    }

    public static function aggregate(array $segments):array
    {
        $totals=[];
        foreach($segments as $segment){
            $driver=(int)$segment['driverId'];
            if($driver===0)continue;
            $totals[$driver]=($totals[$driver]??0)+(int)$segment['grossIrr'];
        }
        return $totals;
    }
}
