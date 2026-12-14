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


    /**
     * Resolve an inclusive assignment date using documentary rows, regardless
     * of current membership or service status. Duplicate days are invalid.
     */
    public static function assignmentOn(array $periods,string $date):?array
    {
        self::date($date);
        $match=null;
        foreach($periods as $row){
            $from=self::date((string)$row['effective_from']);
            $end=$row['effective_to']===null?null:self::date((string)$row['effective_to']);
            if($end!==null&&$end<$from)
                throw new AuthException(409,'بازه مستند خدمت نامعتبر است.','INVALID_FINANCIAL_INTERVAL');
            if($from>$date||($end!==null&&$end<$date))continue;
            if($match!==null)
                throw new AuthException(409,'دوره‌های مستند خدمت هم‌پوشانی دارند.','DISTANCE_ASSIGNMENT_OVERLAP');
            $match=$row;
        }
        return $match;
    }

    /**
     * Partition dated assignments into half-open service intervals and explicit
     * gaps. A closed/inactive service remains evidence; service status is not
     * an input. A gap describes missing membership, not permission to assume
     * a zero parent charge or zero driver entitlement without further evidence.
     */
    public static function assignmentPartition(array $periods,string $from,string $to):array
    {
        self::date($from);self::date($to);
        if($from>=$to)throw new AuthException(422,'بازه مالی نامعتبر است.','INVALID_FINANCIAL_INTERVAL');
        $rows=[];
        foreach($periods as $period){
            $start=self::date((string)$period['effective_from']);
            $end=$period['effective_to']===null?null:self::date((string)$period['effective_to']);
            $service=(int)$period['service_id'];
            if($service<1||($end!==null&&$end<$start))
                throw new AuthException(409,'بازه مستند خدمت نامعتبر است.','INVALID_FINANCIAL_INTERVAL');
            $lo=max($from,$start);$hi=$end===null?$to:min($to,self::next($end));
            if($lo<$hi)$rows[]=['from'=>$lo,'to'=>$hi,'serviceId'=>$service,'kind'=>'assignment'];
        }
        usort($rows,static fn(array $a,array $b):int=>[$a['from'],$a['to'],$a['serviceId']]<=>[$b['from'],$b['to'],$b['serviceId']]);
        $cursor=$from;$result=[];
        foreach($rows as $row){
            if($row['from']<$cursor)
                throw new AuthException(409,'بازه‌های مستند خدمت در دوره اصلاح هم‌پوشانی دارند.','DISTANCE_ASSIGNMENT_OVERLAP',
                    ['overlapFrom'=>$row['from'],'overlapTo'=>min($cursor,$row['to']),'serviceId'=>$row['serviceId']]);
            if($row['from']>$cursor)$result[]=['from'=>$cursor,'to'=>$row['from'],'serviceId'=>0,'kind'=>'unassigned'];
            $result[]=$row;$cursor=$row['to'];
        }
        if($cursor<$to)$result[]=['from'=>$cursor,'to'=>$to,'serviceId'=>0,'kind'=>'unassigned'];
        return $result;
    }

    /** True only when documented assignment rows cover every inclusive day. */
    public static function assignmentsCoverPeriod(array $periods,string $from,string $to):bool
    {
        $serviceIds=[];
        foreach($periods as $period){
            $serviceId=(int)($period['service_id']??0);
            if($serviceId<1)return false;
            $serviceIds[$serviceId]=true;
        }
        if(count($serviceIds)!==1)return false;
        $partition=self::assignmentPartition($periods,$from,self::next($to));
        if(!$partition)return false;
        foreach($partition as $segment)if($segment['kind']!=='assignment')return false;
        return true;
    }

    /**
     * Price a complete documentary partition for one accounting period.
     * Each row supplies independent, already resolved parent and driver
     * monthly rates (after applicable discounts), and the approved day basis.
     * Gaps require explicit no-service rows with zero rates.
     * Aggregate exact fractions before final rounding.
     */
    public static function pricePartition(string $from,string $to,array $segments):array
    {
        self::date($from);self::date($to);
        if($from>=$to)throw new AuthException(422,'بازه مالی نامعتبر است.','INVALID_FINANCIAL_INTERVAL');
        usort($segments,static fn(array $a,array $b):int=>strcmp($a['from'],$b['from']));
        $cursor=$from;$parent=new Math\Fraction(0);$drivers=[];$served=0;$unserved=0;
        foreach($segments as $row){
            $start=self::date($row['from']);$end=self::date($row['to']);
            if($start!==$cursor||$end<=$start||$end>$to)
                throw new AuthException(409,'خط زمانی دارای تداخل یا وقفه نامستند است.','INCOMPLETE_FINANCIAL_PARTITION');
            foreach(['serviceId','driverId','parentMonthly','driverMonthly','denominator'] as $key){
                if(!isset($row[$key])||!is_int($row[$key])||$row[$key]<0)
                    throw new AuthException(422,'مبنای مالی مستند نامعتبر است.','INVALID_FINANCIAL_BASIS');
            }
            $days=self::days($start,$end);$basis=$row['denominator'];
            if($basis<1||$basis>366||$days>$basis||!is_string($row['evidence']??null)||trim($row['evidence'])==='')
                throw new AuthException(422,'مبنای روز یا مستند نرخ معتبر نیست.','INVALID_FINANCIAL_BASIS');
            $driver=$row['driverId'];
            if($driver===0){
                if($row['serviceId']!==0||$row['parentMonthly']!==0||$row['driverMonthly']!==0)
                    throw new AuthException(409,'وقفه خدمت باید مبنای مالی مصوب داشته باشد.','INVALID_NO_SERVICE_BASIS');
                $unserved+=$days;
            }else{
                if($row['serviceId']===0)throw new AuthException(422,'شناسه سرویس لازم است.','INVALID_FINANCIAL_BASIS');
                $weight=new Math\Fraction($days,$basis);
                $parent=$parent->add((new Math\Fraction($row['parentMonthly']))->mul($weight));
                $drivers[$driver]=($drivers[$driver]??new Math\Fraction(0))->add((new Math\Fraction($row['driverMonthly']))->mul($weight));
                $served+=$days;
            }
            $cursor=$end;
        }
        if($cursor!==$to)throw new AuthException(409,'خط زمانی کامل نیست.','INCOMPLETE_FINANCIAL_PARTITION');
        ksort($drivers);
        return ['servedDays'=>$served,'unservedDays'=>$unserved,'parentExact'=>(string)$parent,
            'parentIrr'=>MoneyRoundingPolicy::roundFinal($parent),
            'driverExact'=>array_map(static fn(Math\Fraction $f):string=>(string)$f,$drivers),
            'driverGrossIrr'=>array_map(static fn(Math\Fraction $f):int=>MoneyRoundingPolicy::roundFinal($f),$drivers)];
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
