<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/**
 * An actual, per-student substitution does not change services.driver_id.
 * Current/temporary driver history is immutable and never inferred from
 * approval or record creation timestamps.
 */
final class ServiceTemporaryDrivers
{
    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM service_student_temporary_drivers LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }
    public static function assertEligible(PDO $pdo,int $agency,int $service,int $student,
        int $replacement,string $from,string $to):array
    {
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۸۶ راننده موقت را اجرا کنید.','TEMPORARY_DRIVER_SCHEMA_REQUIRED');
        $q=$pdo->prepare('SELECT sv.id,sv.driver_id,sv.capacity,od.vehicle_id original_vehicle_id,
            ov.tariff_vehicle_class original_class,ov.is_active original_vehicle_active
            FROM services sv JOIN drivers od ON od.id=sv.driver_id AND od.agency_id=sv.agency_id
            LEFT JOIN vehicles ov ON ov.id=od.vehicle_id AND ov.agency_id=od.agency_id
            WHERE sv.agency_id=? AND sv.id=? AND sv.is_active=1');
        $q->execute([$agency,$service]);$owner=$q->fetch(PDO::FETCH_ASSOC);
        if(!$owner||!$owner['driver_id']||$replacement===(int)$owner['driver_id'])
            throw new AuthException(422,'راننده موقت باید با راننده اصلی معتبر و متفاوت باشد.','TEMPORARY_DRIVER_INVALID');
        $q=$pdo->prepare("SELECT d.id,d.vehicle_id,v.capacity,v.tariff_vehicle_class
          FROM drivers d JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id
          WHERE d.agency_id=? AND d.id=? AND d.is_active=1 AND d.status='active'
            AND v.is_active=1");
        $q->execute([$agency,$replacement]);$substitute=$q->fetch(PDO::FETCH_ASSOC);
        if(!$substitute)throw new AuthException(422,'راننده موقت باید فعال و دارای خودروی فعال باشد.','TEMPORARY_DRIVER_NOT_ELIGIBLE');
        if((int)$substitute['capacity']<(int)$owner['capacity'])
            throw new AuthException(409,'ظرفیت خودرو موقت از ظرفیت سرویس کمتر است.','TEMPORARY_DRIVER_CAPACITY');
        if(empty($owner['original_vehicle_id'])||!$owner['original_vehicle_active']||
          !in_array((int)$owner['original_class'],[1,2,3],true)||
          (int)$substitute['tariff_vehicle_class']!==(int)$owner['original_class'])
            throw new AuthException(409,'کلاس و وضعیت خودروی جایگزین باید با خودرو اصلی یکسان باشد؛ تغییر تعرفه نیازمند ویزارد مجزا است.','TEMPORARY_VEHICLE_CLASS_REVIEW_REQUIRED');
        $q=$pdo->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
          WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL');
        $q->execute([$agency,$service,$student]);$period=$q->fetch(PDO::FETCH_ASSOC);
        if(!$period||$period['effective_from']>=$from)
            throw new AuthException(409,'شروع خدمت مستند باید قبل از شروع راننده موقت باشد.','TEMPORARY_DRIVER_ACTIVE_PERIOD_REQUIRED');
        $q=$pdo->prepare('SELECT 1 FROM service_student_temporary_drivers
          WHERE agency_id=? AND service_id=? AND student_id=?
            AND effective_from<=? AND effective_to>=? LIMIT 1');
        $q->execute([$agency,$service,$student,$to,$from]);
        if($q->fetchColumn())
            throw new AuthException(409,'این دانش‌آموز در بازه انتخابی راننده موقت دیگری دارد.','TEMPORARY_DRIVER_PERIOD_OVERLAP');
        // An existing driver handover must be reconciled separately before
        // applying substitution to the same historical window.
        if(ServiceDriverTransitions::schemaReady($pdo)){
            $q=$pdo->prepare('SELECT 1 FROM service_driver_transitions
                WHERE agency_id=? AND service_id=?
                  AND old_last_service_date<=? AND new_first_service_date>=? LIMIT 1');
            $q->execute([$agency,$service,$to,$from]);
            if($q->fetchColumn())
                throw new AuthException(409,'در این دوره تغییر رسمی راننده نیز ثبت شده است. ابتدا سوابق را مغایرت‌گیری کنید.','TEMPORARY_DRIVER_TRANSITION_CONFLICT');
        }
        return [
            'originalDriverId'=>(int)$owner['driver_id'],
            'originalVehicleId'=>(int)$owner['original_vehicle_id'],
            'temporaryDriverId'=>(int)$substitute['id'],
            'temporaryVehicleId'=>(int)$substitute['vehicle_id'],
            'vehicleClass'=>(int)$owner['original_class'],
            'activeStart'=>(string)$period['effective_from'],
        ];
    }
    public static function record(PDO $pdo,int $agency,int $service,int $student,int $event,
        int $user,int $replacement,int $monthly,string $from,string $to):void
    {
        if(!$pdo->inTransaction())throw new \LogicException('Temporary driver requires transaction');
        $s=self::assertEligible($pdo,$agency,$service,$student,$replacement,$from,$to);
        $pdo->prepare('INSERT INTO service_student_temporary_drivers
          (agency_id,service_id,student_id,original_driver_id,temporary_driver_id,
            temporary_vehicle_id,effective_from,effective_to,temporary_monthly_irr,change_event_id,recorded_by)
          VALUES(?,?,?,?,?,?,?,?,?,?,?)')
          ->execute([$agency,$service,$student,$s['originalDriverId'],$replacement,
            $s['temporaryVehicleId'],$from,$to,$monthly,$event,$user]);
        $q=$pdo->prepare('SELECT id,effective_from,driver_id FROM school_service_identity_periods
          WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL FOR UPDATE');
        $q->execute([$agency,$service,$student]);$open=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($open)>1||($open&&(int)$open[0]['driver_id']!==$s['originalDriverId']))
            throw new AuthException(409,'هویت فعال راننده اصلی با تاریخچه تطبیق ندارد.','TEMPORARY_DRIVER_IDENTITY_CONFLICT');
        $previous=(new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
        if($open){
            if($open[0]['effective_from']>$previous)
                throw new AuthException(409,'بازه هویت اولیه با جایگزینی تداخل دارد.','TEMPORARY_DRIVER_IDENTITY_CONFLICT');
            $pdo->prepare('UPDATE school_service_identity_periods SET effective_to=? WHERE id=? AND agency_id=?')
                ->execute([$previous,$open[0]['id'],$agency]);
        }else{
            $pdo->prepare("INSERT INTO school_service_identity_periods
                (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,service_state,change_event_id,recorded_by)
                VALUES(?,?,?,?,?,?,?,'active',?,?)")
                ->execute([$agency,$service,$student,$s['originalDriverId'],$s['originalVehicleId'],
                    $s['activeStart'],$previous,$event,$user]);
        }
        $pdo->prepare("INSERT INTO school_service_identity_periods
            (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,service_state,change_event_id,recorded_by)
            VALUES(?,?,?,?,?,?,?,'active',?,?)")
            ->execute([$agency,$service,$student,$replacement,$s['temporaryVehicleId'],$from,$to,$event,$user]);
        $return=(new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
        $pdo->prepare("INSERT INTO school_service_identity_periods
            (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,service_state,change_event_id,recorded_by)
            VALUES(?,?,?,?,?, ?,NULL,'active',?,?)")
            ->execute([$agency,$service,$student,$s['originalDriverId'],$s['originalVehicleId'],$return,$event,$user]);
    }
    /** Fetch all overlap and original identifiers with a single indexed query. */
    public static function load(PDO $pdo,int $agency,string $from,string $to):array
    {
        if(!self::schemaReady($pdo))return [];
        $q=$pdo->prepare("SELECT t.* FROM service_student_temporary_drivers t
            JOIN school_service_change_events e ON e.id=t.change_event_id
                 AND e.agency_id=t.agency_id AND e.status='applied'
            WHERE t.agency_id=? AND t.effective_from<=? AND t.effective_to>=?
            ORDER BY t.service_id,t.student_id,t.effective_from,t.id");
        $q->execute([$agency,$to,$from]);$result=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)
            $result[(int)$r['service_id'].':'.(int)$r['student_id']][]=$r;
        return $result;
    }
}
