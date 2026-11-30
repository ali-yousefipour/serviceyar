<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

/** Pure arithmetic: one student may generate multiple driver's statement rows. */
final class MonthlyStatementDriverAllocation
{
    public const COMPONENTS=[
        'driver_fee','oversight_3pct','municipality_2_75pct',
        'municipality_vat_10pct','road_police_0_25pct','education_1pct',
        'company_7pct','certificate_fee','insurance_fee','parent_total',
        'statement_excluding_certificate_insurance'
    ];
    public static function split(array $reference,array $members):array
    {
        $days=[];
        foreach($members as $member){
            $id=(int)($member['driver_id']??0);
            if($id<=0)continue;
            $days[$id]=($days[$id]??0)+max(0,(int)($member['activeDays']??0));
        }
        $total=array_sum($days);
        if($total<=0)return [];
        $remaining=$reference;$result=[];$ids=array_keys($days);
        foreach($ids as $i=>$id){
            $last=$i===count($ids)-1;
            $part=$reference;
            foreach([...self::COMPONENTS,'service_days'] as $field){
                $value=(float)($reference[$field]??0);
                $share=$last?(float)($remaining[$field]??0):round($value*$days[$id]/$total,6);
                $part[$field]=$share;
                $remaining[$field]=(float)($remaining[$field]??0)-$share;
            }
            $result[$id]=['driverId'=>$id,'activeDays'=>$days[$id],'reference'=>$part];
        }
        return $result;
    }
}
