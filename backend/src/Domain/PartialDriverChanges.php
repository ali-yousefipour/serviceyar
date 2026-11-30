<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/** Partial changes are student transfers, not changes of the shared service driver. */
final class PartialDriverChanges
{
    public static function schemaReady(PDO $pdo):bool
    {
        try{
            $pdo->query('SELECT partial_transfer,target_service_id FROM driver_changes LIMIT 0');
            $pdo->query('SELECT id FROM driver_change_student_transfers LIMIT 0');
            return true;
        }catch(\PDOException $e){
            if(in_array((int)($e->errorInfo[1]??0),[1054,1146],true))return false;
            throw $e;
        }
    }

    /** Filter partial changes out of legacy whole-service historical rollover. */
    public static function wholeServicePredicate(PDO $pdo,string $alias='dc'):string
    {
        if(!preg_match('/^[a-z][a-z0-9_]*$/D',$alias))throw new \InvalidArgumentException('Invalid alias');
        return self::schemaReady($pdo)?' AND '.$alias.'.partial_transfer=0':'';
    }

    public static function validate(PDO $pdo,int $agency,array $change,array $ids,int $target):array
    {
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۹۱ تغییر راننده بخشی باید اجرا شود.','PARTIAL_DRIVER_SCHEMA_REQUIRED');
        if($target<1||(int)$change['service_id']===$target||!$ids||count($ids)>100||!array_is_list($ids))
            throw new AuthException(422,'سرویس مقصد و اعضای انتخابی برای تغییر بخشی معتبر نیستند.','PARTIAL_DRIVER_TARGET_INVALID');
        $q=$pdo->prepare('SELECT id,driver_id,capacity,is_active,status FROM services
          WHERE id=? AND agency_id=? FOR UPDATE');
        $q->execute([$target,$agency]);$service=$q->fetch(PDO::FETCH_ASSOC);
        if(!$service||(int)$service['driver_id']!==(int)$change['new_driver_id']||
           (int)$service['is_active']!==1||$service['status']!=='active')
            throw new AuthException(409,'سرویس مقصد باید فعال و متعلق به راننده جایگزین باشد.','PARTIAL_DRIVER_TARGET_MISMATCH');
        $q=$pdo->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=?');
        $q->execute([$target]);
        if((int)$q->fetchColumn()+count($ids)>(int)$service['capacity'])
            throw new AuthException(409,'ظرفیت سرویس مقصد برای افراد منتخب کافی نیست.','CAPACITY_EXCEEDED');
        $q=$pdo->prepare('SELECT student_id FROM service_students
          WHERE service_id=? ORDER BY student_id FOR UPDATE');
        $q->execute([(int)$change['service_id']]);
        $existing=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        $selected=[];
        foreach($ids as $raw){
            $id=filter_var($raw,FILTER_VALIDATE_INT);
            if(!$id||$id<=0||isset($selected[$id])||!in_array($id,$existing,true))
                throw new AuthException(422,'هر دانش‌آموز باید دقیقاً یک‌بار از اعضای فعلی سرویس انتخاب شود.','PARTIAL_DRIVER_MEMBERS_INVALID');
            $selected[$id]=true;
        }
        if(count($selected)>=count($existing))
            throw new AuthException(422,'برای تغییر همه اعضا از فرایند تغییر راننده کل سرویس استفاده کنید.','PARTIAL_DRIVER_ALL_MEMBERS');
        $ids=array_keys($selected);sort($ids,SORT_NUMERIC);
        return $ids;
    }
}
