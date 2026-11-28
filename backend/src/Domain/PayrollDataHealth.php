<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

/**
 * Pre-payroll data health: explain observable failures without assigning blame.
 * No mutation, no invented rate and no automatic correction of historic records.
 */
final class PayrollDataHealth
{
    public static function vehicleIssue(array $row): ?array
    {
        if ($row['driver_id']===null || $row['driver_active']===null ||
            (int)$row['driver_active']!==1 || (string)$row['driver_status']!=='active') {
            return self::issue('INVALID_DRIVER_ASSIGNMENT','driver_id',
                'راننده فعال و تأییدشده به سرویس تخصیص ندارد.',
                'در صفحه سرویس‌ها، تخصیص راننده و وضعیت فعال او را بررسی کنید.');
        }
        if (($row['fee_source']??'')!=='taxi') return null;
        if ($row['vehicle_id']===null) {
            return self::issue('DRIVER_VEHICLE_MISSING','vehicle_id',
                'برای راننده این سرویس خودرو ثبت نشده است.',
                'در پرونده راننده، خودروی معتبر را انتخاب و تخصیص را ثبت کنید.');
        }
        if ((int)$row['vehicle_active']!==1) {
            return self::issue('DRIVER_VEHICLE_INACTIVE','vehicle_id',
                'خودروی تخصیص‌یافته به راننده غیرفعال است.',
                'وضعیت و تاریخ اعتبار خودرو را بررسی و خودرو را با سند معتبر جایگزین کنید.');
        }
        if ($row['vehicle_class']===null || $row['vehicle_class']==='') {
            return self::issue('VEHICLE_CLASS_MISSING','tariff_vehicle_class',
                'کلاس تعرفه خودروی فعال ثبت نشده است.',
                'کلاس معتبر خودرو را در پرونده خودرو تکمیل کنید.');
        }
        if (!in_array((string)$row['vehicle_class'],['1','2','3'],true)) {
            return self::issue('VEHICLE_CLASS_INVALID','tariff_vehicle_class',
                'کلاس خودروی ثبت‌شده خارج از کلاس‌های معتبر سامانه است.',
                'کلاس خودرو را با مستندات تعرفه و تاریخ مؤثر اصلاح کنید.');
        }
        return null;
    }

    private static function issue(string $code,string $field,string $message,string $action): array
    {
        return ['code'=>$code,'field'=>$field,'message'=>$message,
            'suggestedAction'=>$action,'blocking'=>true,
            'source'=>'record_validation','attribution'=>'undetermined'];
    }

    /** A historical conflict can affect both current and former drivers. */
    public static function affectedDriverIds(array $conflict,array $changes=[]):array
    {
        $ids=[(int)($conflict['driverId']??0)];
        foreach($changes as $change){
            $ids[]=(int)($change['old_driver_id']??0);
            $ids[]=(int)($change['new_driver_id']??0);
        }
        $ids=array_values(array_unique(array_filter($ids,static fn(int $id):bool=>$id>0)));
        sort($ids,SORT_NUMERIC);
        return $ids;
    }

    public static function affectsDriver(array $conflict,int $driverId):bool
    {
        return (int)($conflict['driverId']??0)===$driverId ||
            in_array($driverId,$conflict['affectedDriverIds']??[],true);
    }

    public static function groups(array $conflicts): array
    {
        $groups=[];
        foreach($conflicts as $row){
            $code=(string)($row['reasonCode']??'UNKNOWN');
            $service=(int)($row['serviceId']??0);
            $driver=(int)($row['driverId']??0);
            $key=$code.':'.$service.':'.$driver;
            if(!isset($groups[$key])){
                $groups[$key]=[
                    'key'=>$key,'reasonCode'=>$code,'serviceId'=>$service,
                    'serviceName'=>(string)($row['serviceName']??''),
                    'driverId'=>$driver,'driverName'=>(string)($row['driverName']??''),
                    'reason'=>(string)($row['reason']??''),
                    'suggestedAction'=>(string)($row['suggestedAction']??''),
                    'field'=>$row['field']??null,'blocking'=>true,
                    'students'=>[]
                ];
            }
            $student=(int)($row['studentId']??0);
            $groups[$key]['students'][$student]=[
                'id'=>$student,'name'=>(string)($row['studentName']??'')
            ];
        }
        foreach($groups as &$group){
            $group['students']=array_values($group['students']);
            $group['affectedStudents']=count($group['students']);
        }
        unset($group);
        return array_values($groups);
    }
}
