<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/** Preserve each signed class/rate transition and use documentary alternate
 * rates on its exact interval. The original signed rate rows stay immutable. */
final class HistoricalDistanceTimeline
{
    private static function conflict(string $why,array $context=[]):never
    {
        throw new AuthException(409,'بازسازی چندبازه‌ای به زنجیره نرخ و کلاس مستند و پیوسته نیاز دارد.',
            'DISTANCE_MULTI_TARIFF_ARCHIVES_REQUIRED',['reasonCode'=>$why]+$context);
    }

    /** Validate both original signed streams and construct a common partition. */
    public static function original(array $periods,int $driver,int $vehicle,string $from,string $to):array
    {
        $streams=['student_debt'=>[],'driver_pay'=>[]];
        foreach($periods as $p){
            $kind=$p['subject_type'];
            if(!isset($streams[$kind]))continue;
            if((int)$p['driver_id']!==$driver||(int)$p['vehicle_id']!==$vehicle)
                self::conflict('IDENTITY_CHANGED');
            $old=(int)$p['old_monthly_irr'];$new=(int)$p['new_monthly_irr'];
            if($old<0||$new<0||!in_array((int)$p['old_class'],[1,2,3],true)||!in_array((int)$p['new_class'],[1,2,3],true))
                self::conflict('INVALID_SIGNED_RATE');
            $last=end($streams[$kind]);
            if($last&&($last['effective_date']>=$p['effective_date']||(int)$last['new_monthly_irr']!==$old||
                (int)$last['new_class']!==(int)$p['old_class']||$last['fee_source']!==$p['fee_source']))
                self::conflict('DISCONTINUOUS_SIGNED_RATE');
            $streams[$kind][]=$p;
        }
        if(!$streams['student_debt']||!$streams['driver_pay'])self::conflict('MISSING_SIGNED_STREAM');
        $boundaries=[$from=>$from,$to=>$to];
        foreach($streams as $stream)foreach($stream as $p){
            $d=$p['effective_date'];if($d>$from&&$d<$to)$boundaries[$d]=$d;
        }
        ksort($boundaries);$dates=array_values($boundaries);$out=[];$source=null;
        foreach(array_slice($dates,0,-1) as $i=>$date){
            $values=[];
            foreach($streams as $kind=>$stream){
                $first=$stream[0];$rate=(int)$first['old_monthly_irr'];$class=(int)$first['old_class'];$fee=$first['fee_source'];
                foreach($stream as $p){
                    if($p['effective_date']>$date)break;
                    $rate=(int)$p['new_monthly_irr'];$class=(int)$p['new_class'];$fee=$p['fee_source'];
                }
                $values[$kind]=['rate'=>$rate,'class'=>$class,'source'=>$fee];
            }
            $a=$values['student_debt'];$b=$values['driver_pay'];
            if($a['class']!==$b['class']||$a['source']!==$b['source']||($source!==null&&$source!==$a['source']))
                self::conflict('DIVERGENT_CLASS_OR_FEE_SOURCE',['from'=>$date]);
            $source=$a['source'];
            $out[]=['from'=>$date,'to'=>$dates[$i+1],'vehicleClass'=>$a['class'],'feeSource'=>$source,
                'oldParent'=>$a['rate'],'oldDriver'=>$b['rate']];
        }
        return $out;
    }

    public static function resolve(PDO $pdo,int $agency,int $student,int $service,array $assignment,int $driver,int $vehicle,
        string $from,string $to,int $newDistance,array $periods):array
    {
        $segments=self::original($periods,$driver,$vehicle,$from,$to);$originalDistance=null;
        foreach($segments as &$segment){
            $archive=HistoricalAssignmentTariffArchive::resolve($pdo,$agency,$student,$service,$assignment,$driver,$vehicle,
                $segment['from'],$segment['to'],$newDistance);
            if(!$archive)self::conflict('MISSING_ARCHIVE',$segment);
            $e=$archive['evidence'];
            if($e['vehicleClass']!==$segment['vehicleClass']||$e['feeSource']!==$segment['feeSource']||
                $e['oldParent']!==$segment['oldParent']||$e['oldDriver']!==$segment['oldDriver']||
                ($originalDistance!==null&&$originalDistance!==$e['oldDistanceKm']))
                self::conflict('ARCHIVE_SIGNED_RATE_MISMATCH',$segment);
            $originalDistance=$e['oldDistanceKm'];$segment['archive']=$archive;
        }unset($segment);
        return $segments;
    }
}
