<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;

/** Explicit dates, no inference from created_at and no destructive backfill. */
final class PayrollAssignmentDates
{
    public static function schemaReady(PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT effective_from FROM service_assignment_effective_dates LIMIT 0');
            return true;
        } catch (\PDOException $e) {
            if((int)($e->errorInfo[1]??0)===1146)return false;
            throw $e;
        }
    }

    public static function record(PDO $pdo,int $user,int $agency,int $service,int $student,
        string $date,string $reason): void
    {
        if(!$pdo->inTransaction())throw new \LogicException('Assignment date requires a transaction');
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.manage');
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'ابتدا میگریشن ۰۱۷۲ مربوط به تاریخ واقعی شروع سرویس را اجرا کنید.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
        if(!OperationsService::validDate($date))
            throw new AuthException(422,'تاریخ شروع واقعی سرویس معتبر نیست.','INVALID_SERVICE_START_DATE');
        $reason=trim($reason);
        if($reason===''||mb_strlen($reason)>500)
            throw new AuthException(422,'ثبت علت تعیین تاریخ شروع واقعی سرویس الزامی است.','SERVICE_START_REASON_REQUIRED');
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if($date<$today)Authorization::requirePermission($user,'finance.manage');
        $q=$pdo->prepare('SELECT 1 FROM service_students ss
            JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=?
            JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id
            WHERE ss.service_id=? AND ss.student_id=? LIMIT 1');
        $q->execute([$agency,$service,$student]);
        if(!$q->fetchColumn())
            throw new AuthException(409,'برای تعیین شروع خدمت ابتدا دانش‌آموز را به سرویس تخصیص دهید.','ASSIGNMENT_REQUIRED');
        $q=$pdo->prepare('SELECT id,effective_from FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL FOR UPDATE');
        $q->execute([$agency,$service,$student]);
        $old=$q->fetch(PDO::FETCH_ASSOC);
        // Do not insert a new backdated period that overlaps a closed one.
        $conflict=$pdo->prepare('SELECT id FROM service_assignment_effective_dates
            WHERE agency_id=? AND service_id=? AND student_id=? AND id<>?
             AND (effective_to IS NULL OR effective_to>=?) LIMIT 1');
        $conflict->execute([$agency,$service,$student,$old['id']??0,$date]);
        if($conflict->fetchColumn())
            throw new AuthException(409,'تاریخ جدید با دوره پیشین خدمت تداخل دارد.','OVERLAPPING_SERVICE_ASSIGNMENT_DATES');
        // A student must never earn driver entitlement from two distinct
        // services on the same calendar day. Including closed historic rows
        // prevents a backdated transfer from silently double-paying drivers.
        $cross=$pdo->prepare('SELECT service_id,effective_from,effective_to
            FROM service_assignment_effective_dates
            WHERE agency_id=? AND student_id=? AND service_id<>?
              AND (effective_to IS NULL OR effective_to>=?) LIMIT 1 FOR UPDATE');
        $cross->execute([$agency,$student,$service,$date]);
        if($cross->fetch(PDO::FETCH_ASSOC))
            throw new AuthException(409,'شروع خدمت با دوره تاریخی یا فعال سرویس دیگری برای همین دانش‌آموز هم‌پوشانی دارد.','CROSS_SERVICE_HISTORICAL_OVERLAP');
        if($old && $old['effective_from']===$date)return;
        if($old){
            $q=$pdo->prepare('UPDATE service_assignment_effective_dates SET effective_from=?,recorded_by=?,reason=?,updated_at=NOW() WHERE id=? AND agency_id=?');
            $q->execute([$date,$user,$reason,$old['id'],$agency]);
        } else {
            $q=$pdo->prepare('INSERT INTO service_assignment_effective_dates (agency_id,service_id,student_id,effective_from,recorded_by,reason) VALUES(?,?,?,?,?,?)');
            $q->execute([$agency,$service,$student,$date,$user,$reason]);
        }
        $q=$pdo->prepare('INSERT INTO service_assignment_date_audit (agency_id,service_id,student_id,changed_by,old_effective_from,new_effective_from,reason) VALUES (?,?,?,?,?,?,?)');
        $q->execute([$agency,$service,$student,$user,$old['effective_from']??null,$date,$reason]);
        OperationsService::audit($user,$agency,'service_actual_start_change','service_students',$student);
    }
    /**
     * Record the final day actually served (inclusive), independently of any
     * student's contract expiry. Retain the service and financial documents.
     * A later driver replacement must have its own dated assignment evidence.
     */
    public static function endAt(PDO $pdo,int $user,int $agency,int $service,int $student,
        string $lastDay,string $reason): void
    {
        if(!$pdo->inTransaction())throw new \LogicException('Service end date requires a transaction');
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.manage');
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'ابتدا میگریشن ۰۱۷۲ مربوط به تاریخ واقعی خدمت را اجرا کنید.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
        if(!OperationsService::validDate($lastDay))
            throw new AuthException(422,'تاریخ واقعی پایان خدمت معتبر نیست.','INVALID_SERVICE_END_DATE');
        $reason=trim($reason);
        if($reason===''||mb_strlen($reason)>400)
            throw new AuthException(422,'علت خاتمه خدمت الزامی است (حداکثر ۵۰۰ نویسه).','SERVICE_END_REASON_REQUIRED');
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if($lastDay>$today)
            throw new AuthException(422,'پایان خدمت در آینده باید از مسیر زمان‌بندی‌شده ثبت شود.','FUTURE_SERVICE_END_SCHEDULING_REQUIRED');
        if($lastDay<$today)Authorization::requirePermission($user,'finance.manage');
        $q=$pdo->prepare('SELECT ad.id,ad.effective_from FROM service_assignment_effective_dates ad
            JOIN service_students ss ON ss.service_id=ad.service_id AND ss.student_id=ad.student_id
            JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=ad.agency_id
            WHERE ad.agency_id=? AND ad.service_id=? AND ad.student_id=?
              AND ad.effective_to IS NULL FOR UPDATE');
        $q->execute([$agency,$service,$student]);
        $active=$q->fetch(PDO::FETCH_ASSOC);
        if(!$active)throw new AuthException(409,'برای این دانش‌آموز دوره خدمت باز و دارای تاریخ شروع وجود ندارد.','OPEN_SERVICE_PERIOD_REQUIRED');
        if($lastDay<(string)$active['effective_from'])
            throw new AuthException(422,'تاریخ پایان نمی‌تواند پیش از شروع واقعی خدمت باشد.','SERVICE_END_BEFORE_START');
        $q=$pdo->prepare('UPDATE service_assignment_effective_dates
            SET effective_to=?,updated_at=NOW() WHERE id=? AND agency_id=? AND effective_to IS NULL');
        $q->execute([$lastDay,$active['id'],$agency]);
        $q=$pdo->prepare('INSERT INTO service_assignment_date_audit (agency_id,service_id,student_id,changed_by,old_effective_from,new_effective_from,reason) VALUES (?,?,?,?,?,?,?)');
        $q->execute([$agency,$service,$student,$user,$active['effective_from'],$active['effective_from'],'پایان خدمت در '.$lastDay.'؛ '.$reason]);
        OperationsService::audit($user,$agency,'service_actual_end','services',$service);
    }

    /** Ends the currently open service period, without deleting historical dates. */
    public static function close(PDO $pdo,int $agency,int $service,int $student): void
    {
        if(!self::schemaReady($pdo))return;
        $q=$pdo->prepare('SELECT id,effective_from FROM service_assignment_effective_dates
            WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL FOR UPDATE');
        $q->execute([$agency,$service,$student]);$active=$q->fetch(PDO::FETCH_ASSOC);
        if(!$active)return;
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if((string)$active['effective_from']>$today)
            throw new AuthException(409,'شروع خدمت آینده است و نمی‌توان آن را با تاریخ امروز خاتمه داد.','SERVICE_END_BEFORE_START');
        $to=$today;
        $q=$pdo->prepare('UPDATE service_assignment_effective_dates SET effective_to=?,updated_at=NOW()
            WHERE id=? AND agency_id=? AND effective_to IS NULL');
        $q->execute([$to,$active['id'],$agency]);
    }

}
