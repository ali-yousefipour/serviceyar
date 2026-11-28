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
             AND (effective_to IS NULL OR effective_to>?) LIMIT 1');
        $conflict->execute([$agency,$service,$student,$old['id']??0,$date]);
        if($conflict->fetchColumn())
            throw new AuthException(409,'تاریخ جدید با دوره پیشین خدمت تداخل دارد.','OVERLAPPING_SERVICE_ASSIGNMENT_DATES');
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
    /** Ends the currently open service period, without deleting historical dates. */
    public static function close(PDO $pdo,int $agency,int $service,int $student): void
    {
        if(!self::schemaReady($pdo))return;
        $q=$pdo->prepare('SELECT id,effective_from FROM service_assignment_effective_dates
            WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL FOR UPDATE');
        $q->execute([$agency,$service,$student]);$active=$q->fetch(PDO::FETCH_ASSOC);
        if(!$active)return;
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $to=max($today,(string)$active['effective_from']);
        $q=$pdo->prepare('UPDATE service_assignment_effective_dates SET effective_to=?,updated_at=NOW()
            WHERE id=? AND agency_id=? AND effective_to IS NULL');
        $q->execute([$to,$active['id'],$agency]);
    }

}
