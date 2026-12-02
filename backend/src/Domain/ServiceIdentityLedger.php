<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/**
 * Append-only, per-student vehicle and driver provenance for permanent
 * handovers. Caller MUST hold the agency lock in an active transaction.
 * Inferred historical identity is prohibited: the old period start comes
 * strictly from a dated service assignment, never from row creation time.
 */
final class ServiceIdentityLedger
{
    public static function schemaReady(PDO $pdo):bool
    {
        try {
            $pdo->query('SELECT driver_change_id FROM school_service_identity_periods LIMIT 0');
            return true;
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1]??0)===1146
                || (int)($e->errorInfo[1]??0)===1054) return false;
            throw $e;
        }
    }

    /**
     * Freeze the physical service identity when a dated student joins.
     * Legacy undated assignments remain explicitly unverified.
     */
    public static function recordAssignment(PDO $pdo,int $actor,int $agency,
        int $service,int $student,string $effectiveFrom):void
    {
        if(!$pdo->inTransaction())throw new \LogicException('Dated assignment identity requires transaction');
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۹۳ تاریخچه مستقل راننده و خودرو لازم است.','SERVICE_IDENTITY_HANDOVER_SCHEMA_REQUIRED');
        if(!OperationsService::validDate($effectiveFrom))
            throw new AuthException(422,'تاریخ شروع هویت خدمت نامعتبر است.','SERVICE_IDENTITY_START_INVALID');
        $q=$pdo->prepare('SELECT s.driver_id,d.vehicle_id FROM services s
            LEFT JOIN drivers d ON d.id=s.driver_id AND d.agency_id=s.agency_id
            WHERE s.id=? AND s.agency_id=? FOR UPDATE');
        $q->execute([$service,$agency]);$identity=$q->fetch(PDO::FETCH_ASSOC);
        if(!$identity)
            throw new AuthException(404,'سرویس جهت ثبت هویت یافت نشد.','NOT_FOUND');
        $check=$pdo->prepare('SELECT id FROM school_service_identity_periods
            WHERE agency_id=? AND student_id=? AND effective_to IS NULL FOR UPDATE');
        $check->execute([$agency,$student]);
        if($check->fetchColumn())
            throw new AuthException(409,'دانش‌آموز قبلاً دوره هویت فعال دارد.','SERVICE_IDENTITY_ACTIVE_ASSIGNMENT');
        $history=$pdo->prepare('SELECT id FROM school_service_identity_periods
            WHERE agency_id=? AND student_id=? AND (effective_to IS NULL OR effective_to>=?)
            LIMIT 1 FOR UPDATE');
        $history->execute([$agency,$student,$effectiveFrom]);
        if($history->fetchColumn())
            throw new AuthException(409,'زمان شروع دانش‌آموز با هویت قبلی هم‌پوشانی دارد.','SERVICE_IDENTITY_HISTORICAL_OVERLAP');
        $pdo->prepare('INSERT INTO school_service_identity_periods
            (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,
             effective_to,service_state,change_event_id,driver_change_id,recorded_by)
            VALUES(?,?,?,?,?,?,NULL,\'active\',NULL,NULL,?)')
            ->execute([$agency,$service,$student,
                $identity['driver_id']===null?null:(int)$identity['driver_id'],
                $identity['vehicle_id']===null?null:(int)$identity['vehicle_id'],
                $effectiveFrom,$actor]);
    }

    /**
     * Invoke after payroll periods have been split and before the service
     * driver pointer is changed. All records succeed together or roll back.
     *
     * @param int[] $studentIds
     */
    public static function recordHandover(PDO $pdo,int $actor,int $agency,
        int $service,int $driverChangeId,array $studentIds,int $oldDriver,
        int $newDriver,?int $oldVehicle,?int $newVehicle,
        string $lastOld,string $firstNew):void
    {
        if (!$pdo->inTransaction())throw new \LogicException('Identity handover requires transaction');
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۹۳ تاریخچه مستقل راننده و خودرو لازم است.','SERVICE_IDENTITY_HANDOVER_SCHEMA_REQUIRED');
        if(!$oldDriver||!$newDriver||$oldDriver===$newDriver ||
           !OperationsService::validDate($lastOld) ||
           !OperationsService::validDate($firstNew) || $lastOld >= $firstNew ||
           !$studentIds)
            throw new AuthException(422,'بازه و رانندگان تغییر هویت خدمت نامعتبر هستند.','SERVICE_IDENTITY_HANDOVER_INVALID');
        $oldPeriod=$pdo->prepare('SELECT effective_from
            FROM service_assignment_effective_dates
            WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to=?
            ORDER BY effective_from DESC,id DESC LIMIT 1 FOR UPDATE');
        $newPeriod=$pdo->prepare('SELECT id FROM service_assignment_effective_dates
            WHERE agency_id=? AND service_id=? AND student_id=?
              AND effective_from=? AND effective_to IS NULL LIMIT 1 FOR UPDATE');
        $open=$pdo->prepare('SELECT id,driver_id,effective_from FROM school_service_identity_periods
            WHERE agency_id=? AND service_id=? AND student_id=?
              AND effective_to IS NULL FOR UPDATE');
        $conflict=$pdo->prepare('SELECT id FROM school_service_identity_periods
            WHERE agency_id=? AND student_id=? AND effective_from<=?
              AND (effective_to IS NULL OR effective_to>=?) LIMIT 1 FOR UPDATE');
        $close=$pdo->prepare("UPDATE school_service_identity_periods
            SET effective_to=?,service_state='terminated'
            WHERE id=? AND agency_id=? AND effective_to IS NULL");
        $insert=$pdo->prepare('INSERT INTO school_service_identity_periods
            (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,
             effective_to,service_state,change_event_id,driver_change_id,recorded_by)
            VALUES(?,?,?,?,?,?,?,?,NULL,?,?)');
        foreach($studentIds as $studentId) {
            $studentId=(int)$studentId;
            $oldPeriod->execute([$agency,$service,$studentId,$lastOld]);
            $oldStart=$oldPeriod->fetchColumn();
            $newPeriod->execute([$agency,$service,$studentId,$firstNew]);
            if(!$newPeriod->fetchColumn())
                throw new AuthException(409,'دوره واقعی شروع راننده جدید ثبت نشده است.','SERVICE_IDENTITY_ASSIGNMENT_DATE_MISMATCH');
            $open->execute([$agency,$service,$studentId]);
            $identities=$open->fetchAll(PDO::FETCH_ASSOC);
            if(count($identities)>1)
                throw new AuthException(409,'بیش از یک هویت جاری برای دانش‌آموز وجود دارد.','SERVICE_IDENTITY_MULTIPLE_OPEN');
            if($identities) {
                if((int)$identities[0]['driver_id']!==$oldDriver ||
                   $identities[0]['effective_from']>$lastOld)
                    throw new AuthException(409,'هویت فعلی راننده با دوره مستند خدمت مطابقت ندارد.','SERVICE_IDENTITY_STALE_DRIVER');
                $close->execute([$lastOld,(int)$identities[0]['id'],$agency]);
                if($close->rowCount()!==1)
                    throw new AuthException(409,'هویت خدمت هم‌زمان تغییر کرده است.','SERVICE_IDENTITY_STALE_PERIOD');
            }elseif($oldStart!==false){
                // Older undocumented service days cannot be fabricated.
                // For legacy rows without a dated old period, persist only
                // the new confirmed driver's identity and transition audit.
                $conflict->execute([$agency,$studentId,$lastOld,(string)$oldStart]);
                if($conflict->fetchColumn())
                    throw new AuthException(409,'دوره قبلی راننده با هویت ثبت‌شده دیگری هم‌پوشانی دارد.','SERVICE_IDENTITY_HISTORICAL_OVERLAP');
                $insert->execute([$agency,$service,$studentId,$oldDriver,$oldVehicle,
                    (string)$oldStart,$lastOld,'terminated',$driverChangeId,$actor]);
            }
            $conflict->execute([$agency,$studentId,$firstNew,$firstNew]);
            if($conflict->fetchColumn())
                throw new AuthException(409,'هویت جدید با دوره خدمت دیگری هم‌پوشانی دارد.','SERVICE_IDENTITY_NEW_PERIOD_OVERLAP');
            $insert->execute([$agency,$service,$studentId,$newDriver,$newVehicle,
                $firstNew,null,'active',$driverChangeId,$actor]);
        }
    }
}
