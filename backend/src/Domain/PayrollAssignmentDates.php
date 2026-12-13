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

    /** Read-only entry point shared by the student and service views. */
    public static function history(PDO $pdo,int $user,int $agency,int $student): array
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.manage');
        Authorization::requirePermission($user,'finance.manage');
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'ساختار تاریخ خدمت نصب نشده است.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
        $q=$pdo->prepare('SELECT id,first_name,last_name,school_id FROM students WHERE agency_id=? AND id=?');
        $q->execute([$agency,$student]);
        $pupil=$q->fetch(PDO::FETCH_ASSOC);
        if(!$pupil)throw new AuthException(404,'دانش‌آموز یافت نشد.','NOT_FOUND');
        $q=$pdo->prepare('SELECT ad.id,ad.service_id,ad.effective_from,ad.effective_to,sv.title,
            sv.driver_id AS current_driver_id,dr.first_name AS driver_first_name,dr.last_name AS driver_last_name
            FROM service_assignment_effective_dates ad
            JOIN services sv ON sv.id=ad.service_id AND sv.agency_id=ad.agency_id
            LEFT JOIN drivers dr ON dr.id=sv.driver_id AND dr.agency_id=sv.agency_id
            WHERE ad.agency_id=? AND ad.student_id=? ORDER BY ad.effective_from DESC,ad.id DESC');
        $q->execute([$agency,$student]);
        $periods=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$pdo->prepare('SELECT sv.id AS service_id,sv.title,sv.driver_id AS current_driver_id
            FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=?
            WHERE ss.student_id=? ORDER BY sv.id');
        $q->execute([$agency,$student]);
        return ['student'=>$pupil,'periods'=>$periods,'currentServices'=>$q->fetchAll(PDO::FETCH_ASSOC)];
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
        // Serialize corrections for the same pupil across different services.
        // Lock the pupil before checking the complete assignment history.
        $lock=$pdo->prepare('SELECT id FROM students WHERE agency_id=? AND id=? FOR UPDATE');
        $lock->execute([$agency,$student]);
        if(!$lock->fetchColumn())throw new AuthException(404,'دانش‌آموز یافت نشد.','NOT_FOUND');
        $q=$pdo->prepare('SELECT id,effective_from FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL FOR UPDATE');
        $q->execute([$agency,$service,$student]);
        $old=$q->fetch(PDO::FETCH_ASSOC);
        $conflict=$pdo->prepare('SELECT ad.id,ad.service_id,ad.effective_from,ad.effective_to,sv.title,
            sv.driver_id AS current_driver_id
            FROM service_assignment_effective_dates ad
            JOIN services sv ON sv.id=ad.service_id AND sv.agency_id=ad.agency_id
            WHERE ad.agency_id=? AND ad.student_id=? AND ad.id<>?
              AND (ad.effective_to IS NULL OR ad.effective_to>=?)
            ORDER BY ad.effective_from,ad.id FOR UPDATE');
        $conflict->execute([$agency,$student,$old['id']??0,$date]);
        $periods=$conflict->fetchAll(PDO::FETCH_ASSOC);
        if($periods){
            $details=[];
            foreach($periods as $period){
                $from=max($date,(string)$period['effective_from']);
                $to=$period['effective_to'];
                $details[]=['id'=>(int)$period['id'],'serviceId'=>(int)$period['service_id'],
                    'serviceTitle'=>$period['title'],'currentDriverId'=>(int)$period['current_driver_id'],
                    'from'=>$period['effective_from'],'to'=>$to,'overlapFrom'=>$from,
                    'overlapTo'=>$to,'overlapDays'=>$to===null?null:
                        (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days+1];
            }
            $first=$details[0];
            $same=$first['serviceId']===$service;
            throw new AuthException(409,'تاریخ پیشنهادی با دوره مستند دیگری تداخل دارد؛ ابتدا بازه‌های مرتبط را با مدارک تاریخی بررسی کنید.',
                $same?'OVERLAPPING_SERVICE_ASSIGNMENT_DATES':'CROSS_SERVICE_HISTORICAL_OVERLAP',
                ['period'=>['id'=>$first['id'],'from'=>$first['from'],'to'=>$first['to']],
                 'restoreCandidate'=>$same&&!$old&&$first['from']===$date&&$first['to']!==null,
                 'serviceId'=>$service,'studentId'=>$student,'proposedStart'=>$date,'conflicts'=>$details,
                 'suggestedAction'=>'اصلاح مستند دوره‌های متداخل از مسیر بازسازی تاریخی؛ هیچ دوره‌ای حذف نمی‌شود.']);
        }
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

    /** Undo an erroneous legacy detachment, keeping the original period and audit. */
    public static function restoreDetached(PDO $pdo,int $user,int $agency,int $service,int $student,
        string $date,string $reason,int $periodId,string $expectedEnd): void
    {
        if(!$pdo->inTransaction())throw new \LogicException('Restoration requires a transaction');
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.manage');
        Authorization::requirePermission($user,'finance.manage');
        if(!self::schemaReady($pdo))throw new AuthException(503,'ساختار تاریخ خدمت نصب نشده است.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
        $reason=trim($reason);
        if(!OperationsService::validDate($date)||!OperationsService::validDate($expectedEnd)||mb_strlen($reason)<5||mb_strlen($reason)>350)
            throw new AuthException(422,'علت مستند بازیابی (۵ تا ۳۵۰ نویسه) و تاریخ معتبر ضروری است.','RESTORE_EVIDENCE_REQUIRED');
        $q=$pdo->prepare('SELECT id FROM students WHERE agency_id=? AND id=? AND is_active=1 FOR UPDATE');
        $q->execute([$agency,$student]);
        if(!$q->fetchColumn())throw new AuthException(404,'دانش‌آموز یافت نشد.','NOT_FOUND');
        $q=$pdo->prepare('SELECT id,effective_from,effective_to FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=? AND id=? FOR UPDATE');
        $q->execute([$agency,$service,$student,$periodId]);$period=$q->fetch(PDO::FETCH_ASSOC);
        if(!$period||$period['effective_from']!==$date||$period['effective_to']!==$expectedEnd)
            throw new AuthException(409,'دوره قبلی تغییر کرده است؛ دوباره بررسی کنید.','STALE_RESTORE_PERIOD');
        $q=$pdo->prepare('SELECT id FROM service_assignment_effective_dates WHERE agency_id=? AND student_id=? AND id<>? AND (effective_to IS NULL OR effective_to>=?) LIMIT 1 FOR UPDATE');
        $q->execute([$agency,$student,$periodId,$date]);
        if($q->fetchColumn())throw new AuthException(409,'بازیابی با دوره دیگری تداخل دارد.','RESTORE_HISTORICAL_OVERLAP');
        // Explicitly documented lifecycle changes must not be silently reversed.
        if(SchoolServiceChangeCenter::schemaReady($pdo)){
            $q=$pdo->prepare('SELECT id FROM school_service_change_events WHERE agency_id=? AND student_id=? AND service_id=? AND effective_from>=? LIMIT 1 FOR UPDATE');
            $q->execute([$agency,$student,$service,$date]);
            if($q->fetchColumn())throw new AuthException(409,'برای این دوره رخداد مستند تغییر خدمت وجود دارد؛ اصلاح تخصصی سوابق لازم است.','RESTORE_DOCUMENTED_CHANGE');
            $q=$pdo->prepare('SELECT id FROM school_service_identity_periods WHERE agency_id=? AND student_id=? AND service_id=? AND (effective_to IS NULL OR effective_to>=?) LIMIT 1 FOR UPDATE');
            $q->execute([$agency,$student,$service,$date]);
            if($q->fetchColumn())throw new AuthException(409,'دوره دارای تاریخچه هویت راننده است؛ اصلاح تخصصی لازم است.','RESTORE_DOCUMENTED_IDENTITY');
        }
        $q=$pdo->prepare("SELECT id FROM driver_changes WHERE agency_id=? AND service_id=? AND status='approved' AND reviewed_at>=? LIMIT 1 FOR UPDATE");
        $q->execute([$agency,$service,$date]);
        if($q->fetchColumn())throw new AuthException(409,'سرویس دارای تغییر راننده مستند است؛ بازیابی مستقیم مجاز نیست.','RESTORE_DRIVER_CHANGE');
        $q=$pdo->prepare('SELECT ss.student_id FROM service_students ss JOIN services sv ON sv.id=ss.service_id WHERE ss.student_id=? AND sv.agency_id=? LIMIT 1 FOR UPDATE');
        $q->execute([$student,$agency]);
        if($q->fetchColumn())throw new AuthException(409,'دانش‌آموز هنوز تخصیص دیگری دارد.','ALREADY_ASSIGNED');
        $q=$pdo->prepare('UPDATE service_assignment_effective_dates SET effective_to=NULL,updated_at=NOW() WHERE id=? AND agency_id=? AND effective_to=?');
        $q->execute([$periodId,$agency,$expectedEnd]);
        if($q->rowCount()!==1)throw new AuthException(409,'دوره قبلی تغییر کرده است.','STALE_RESTORE_PERIOD');
        $audit='بازیابی تخصیص حذف‌شده؛ دوره '.$periodId.'؛ پایان قبلی '.$expectedEnd.'؛ '.$reason;
        $pdo->prepare('INSERT INTO service_assignment_date_audit (agency_id,service_id,student_id,changed_by,old_effective_from,new_effective_from,reason) VALUES (?,?,?,?,?,?,?)')
            ->execute([$agency,$service,$student,$user,$date,$date,$audit]);
        OperationsService::audit($user,$agency,'restore_detached_assignment','service_students',$student);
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
