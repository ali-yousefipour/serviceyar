<?php
declare(strict_types=1);

namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/** Effective-dated route overrides; never duplicates a student's billing membership. */
final class SchoolServiceRouteAssignment
{
    public static function schemaReady(PDO $pdo): bool
    {
        try { $pdo->query('SELECT id FROM service_student_route_assignments LIMIT 0'); return true; }
        catch (\PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) === 1146) return false; throw $e; }
    }

    private static function authorize(int $user, int $agency, bool $write): PDO
    {
        Authorization::requireAgencyAccess($user, $agency);
        Authorization::requirePermission($user, 'services.'.($write ? 'manage' : 'view'));
        Authorization::requirePermission($user, 'finance.'.($write ? 'manage' : 'view'));
        $pdo = Connection::get();
        if (!SchoolServiceChangeCenter::schemaReady($pdo) || !PayrollAssignmentDates::schemaReady($pdo))
            throw new AuthException(503, 'میگریشن‌های تغییر سرویس و تاریخ خدمت باید اجرا شوند.', 'SERVICE_CHANGE_SCHEMA_REQUIRED');
        if (!self::schemaReady($pdo))
            throw new AuthException(503, 'میگریشن ۰۲۰۸ تخصیص مسیر باید اجرا شود.', 'SERVICE_ROUTE_SCHEMA_REQUIRED');
        return $pdo;
    }

    private static function input(array $input): array
    {
        $service = filter_var($input['serviceId'] ?? null, FILTER_VALIDATE_INT);
        $target = filter_var($input['targetServiceId'] ?? null, FILTER_VALIDATE_INT);
        $student = filter_var($input['studentId'] ?? null, FILTER_VALIDATE_INT);
        $direction = $input['direction'] ?? null;
        $from = $input['from'] ?? null;
        $reason = $input['reason'] ?? null;
        $key = $input['requestKey'] ?? null;
        if (!$service || !$target || !$student || $service === $target ||
            !is_string($direction) || !in_array($direction, ['outbound','inbound'], true) ||
            !is_string($from) || !OperationsService::validDate($from) ||
            !is_string($reason) || mb_strlen(trim($reason)) < 5 || mb_strlen(trim($reason)) > 500 ||
            ($key !== null && (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key))))
            throw new AuthException(422, 'سرویس، دانش‌آموز، جهت مسیر، تاریخ اثر و مستند معتبر لازم است.', 'SERVICE_ROUTE_INPUT_INVALID');
        return ['type'=>'route_transfer','serviceId'=>$service,'targetServiceId'=>$target,
            'studentId'=>$student,'direction'=>$direction,'from'=>$from,
            'reason'=>trim($reason),'cause'=>(string)($input['cause'] ?? 'other'),
            'requestKey'=>$key];
    }

    /** Resolve explicit direction first, then the student's one billing/service membership. */
    private static function resolve(PDO $pdo, int $agency, int $student, string $direction, string $date, bool $lock): int
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $q = $pdo->prepare('SELECT service_id FROM service_student_route_assignments
            WHERE agency_id=? AND student_id=? AND direction=? AND effective_from<=?
              AND (effective_to IS NULL OR effective_to>=?) ORDER BY effective_from DESC,id DESC'.$suffix);
        $q->execute([$agency,$student,$direction,$date,$date]);
        $routes = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if (count($routes) > 1) throw new AuthException(409, 'برای این مسیر بازه‌های تخصیص هم‌پوشان است؛ ابتدا سابقه را مغایرت‌گیری کنید.', 'ROUTE_ASSIGNMENT_OVERLAP');
        if ($routes) return $routes[0];

        $q = $pdo->prepare('SELECT service_id FROM service_assignment_effective_dates
            WHERE agency_id=? AND student_id=? AND effective_from<=?
              AND (effective_to IS NULL OR effective_to>=?) ORDER BY effective_from DESC,id DESC'.$suffix);
        $q->execute([$agency,$student,$date,$date]);
        $base = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if (count($base) > 1) throw new AuthException(409, 'عضویت پایه دانش‌آموز در این تاریخ چندگانه است.', 'OVERLAPPING_SERVICE_ASSIGNMENTS');
        if ($base) return $base[0];

        $q = $pdo->prepare('SELECT ss.service_id FROM service_students ss
            JOIN services s ON s.id=ss.service_id AND s.agency_id=?
            WHERE ss.student_id=? AND NOT EXISTS (
              SELECT 1 FROM service_assignment_effective_dates ad
              WHERE ad.agency_id=s.agency_id AND ad.service_id=ss.service_id AND ad.student_id=ss.student_id
            ) ORDER BY ss.service_id'.$suffix);
        $q->execute([$agency,$student]);
        $legacy = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if (count($legacy) !== 1) throw new AuthException(409, 'عضویت پایه برای این مسیر روشن نیست؛ ابتدا تخصیص سرویس دانش‌آموز را بررسی کنید.', 'SERVICE_MEMBERSHIP_REQUIRED');
        return $legacy[0];
    }

    private static function snapshot(PDO $pdo, int $agency, array $b, bool $lock): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $q = $pdo->prepare('SELECT id,school_id,driver_id,capacity,status,is_active,title,code
            FROM services WHERE id=? AND agency_id=?'.$suffix);
        $q->execute([$b['serviceId'],$agency]); $source = $q->fetch(PDO::FETCH_ASSOC);
        if (!$source || (int)$source['is_active'] !== 1) throw new AuthException(404, 'سرویس مبدأ فعال یافت نشد.', 'NOT_FOUND');
        $q->execute([$b['targetServiceId'],$agency]); $target = $q->fetch(PDO::FETCH_ASSOC);
        if (!$target || (int)$target['is_active'] !== 1 || $target['status'] !== 'active' || !(int)$target['driver_id'])
            throw new AuthException(409, 'سرویس مقصد فعال و دارای راننده نیست.', 'TARGET_SERVICE_NOT_ACTIVE');
        $q = $pdo->prepare('SELECT id,school_id,first_name,last_name,grade,national_code,is_active
            FROM students WHERE id=? AND agency_id=?'.$suffix);
        $q->execute([$b['studentId'],$agency]); $student = $q->fetch(PDO::FETCH_ASSOC);
        if (!$student || (int)$student['is_active'] !== 1) throw new AuthException(404, 'دانش‌آموز فعال یافت نشد.', 'NOT_FOUND');
        $sourceRoute = self::resolve($pdo,$agency,$b['studentId'],$b['direction'],$b['from'],$lock);
        if ($sourceRoute !== $b['serviceId'])
            throw new AuthException(409, 'سرویس مبدأ با راننده ثبت‌شده برای این مسیر و تاریخ تطابق ندارد؛ فهرست را تازه‌سازی کنید.', 'STALE_ROUTE_SOURCE');
        $school = (int)$student['school_id'];
        if ((int)$source['school_id'] !== $school && !self::serviceHasSchool($pdo,$b['serviceId'],$school))
            throw new AuthException(409, 'مدرسه دانش‌آموز با سرویس مبدأ همخوان نیست.', 'SCHOOL_MISMATCH');
        if ((int)$target['school_id'] !== $school && !self::serviceHasSchool($pdo,$b['targetServiceId'],$school))
            throw new AuthException(409, 'مدرسه دانش‌آموز با سرویس مقصد همخوان نیست.', 'SCHOOL_MISMATCH');
        if ($sourceRoute === $b['targetServiceId']) throw new AuthException(422, 'سرویس مقصد همین راننده این مسیر است.', 'SAME_ROUTE_DESTINATION');

        $q = $pdo->prepare('SELECT COUNT(DISTINCT st.id) FROM students st
            WHERE st.agency_id=? AND st.is_active=1 AND st.id<>? AND COALESCE(
              (SELECT ra.service_id FROM service_student_route_assignments ra
                WHERE ra.agency_id=st.agency_id AND ra.student_id=st.id AND ra.direction=?
                  AND ra.effective_from<=? AND (ra.effective_to IS NULL OR ra.effective_to>=?)
                ORDER BY ra.effective_from DESC,ra.id DESC LIMIT 1),
              (SELECT ad.service_id FROM service_assignment_effective_dates ad
                WHERE ad.agency_id=st.agency_id AND ad.student_id=st.id
                  AND ad.effective_from<=? AND (ad.effective_to IS NULL OR ad.effective_to>=?)
                ORDER BY ad.effective_from DESC,ad.id DESC LIMIT 1),
              (SELECT ss.service_id FROM service_students ss
                JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=st.agency_id
                WHERE ss.student_id=st.id AND NOT EXISTS (
                  SELECT 1 FROM service_assignment_effective_dates ad2
                  WHERE ad2.agency_id=sv.agency_id AND ad2.student_id=st.id AND ad2.service_id=sv.id
                ) ORDER BY ss.service_id LIMIT 1)
            )=?');
        $q->execute([$agency,$b['studentId'],$b['direction'],$b['from'],$b['from'],$b['from'],$b['from'],$b['targetServiceId']]);
        $occupied = (int)$q->fetchColumn();
        if ((int)$target['capacity'] > 0 && $occupied >= (int)$target['capacity'])
            throw new AuthException(409, 'ظرفیت سرویس مقصد برای این مسیر تکمیل است.', 'CAPACITY_EXCEEDED');
        $q = $pdo->prepare('SELECT driver_id,first_name,last_name FROM drivers WHERE id=? AND agency_id=? AND is_active=1');
        $q->execute([(int)$source['driver_id'],$agency]); $sourceDriver = $q->fetch(PDO::FETCH_ASSOC);
        $q->execute([(int)$target['driver_id'],$agency]); $targetDriver = $q->fetch(PDO::FETCH_ASSOC);
        if (!$targetDriver) throw new AuthException(409, 'راننده مقصد غیرفعال یا خارج از شرکت است.', 'TARGET_DRIVER_NOT_ACTIVE');
        $q = $pdo->prepare('SELECT id,effective_from,effective_to FROM service_student_route_assignments
            WHERE agency_id=? AND student_id=? AND direction=? AND effective_from>=?
            ORDER BY effective_from,id LIMIT 1'.$suffix);
        $q->execute([$agency,$b['studentId'],$b['direction'],$b['from']]); $future = $q->fetch(PDO::FETCH_ASSOC);
        if ($future) throw new AuthException(409, 'برای این تاریخ یا پس از آن تخصیص مسیر ثبت شده است؛ سابقه را از تاریخچه بررسی کنید.', 'ROUTE_PERIOD_CONFLICT');
        return ['source'=>$source,'target'=>$target,'student'=>$student,'sourceDriver'=>$sourceDriver,
            'targetDriver'=>$targetDriver,'occupied'=>$occupied,'resolvedSourceServiceId'=>$sourceRoute];
    }

    private static function serviceHasSchool(PDO $pdo, int $service, int $school): bool
    {
        $q=$pdo->prepare('SELECT 1 FROM service_schools WHERE service_id=? AND school_id=? LIMIT 1');
        $q->execute([$service,$school]); return (bool)$q->fetchColumn();
    }

    /** Keep active route rosters resolvable until they are explicitly moved. */
    public static function assertServiceCanBeDeactivated(PDO $pdo,int $agency,int $service):void
    {
        if(!self::schemaReady($pdo))return;
        $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$agency]);
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $q=$pdo->prepare('SELECT ra.id,ra.direction FROM service_student_route_assignments ra
            WHERE ra.agency_id=? AND (ra.service_id=? OR EXISTS(
              SELECT 1 FROM service_student_route_assignments explicit_route
              JOIN service_students ss ON ss.student_id=explicit_route.student_id
              JOIN services base_service ON base_service.id=ss.service_id AND base_service.agency_id=ra.agency_id
              WHERE explicit_route.agency_id=ra.agency_id AND explicit_route.student_id=ra.student_id
                AND (explicit_route.effective_to IS NULL OR explicit_route.effective_to>=?)
                AND ss.service_id=?
            )) AND (ra.effective_to IS NULL OR ra.effective_to>=?)
            ORDER BY ra.id LIMIT 1 FOR UPDATE');
        $q->execute([$agency,$service,$today,$service,$today]);$active=$q->fetch(PDO::FETCH_ASSOC);
        if($active)throw new AuthException(409,
            'این سرویس هنوز مبدأ یا مقصد یک مسیر فعال است؛ ابتدا تغییر راننده همان مسیر را با تاریخ اثر ثبت کنید.','SERVICE_HAS_ACTIVE_ROUTE_ASSIGNMENTS',
            ['direction'=>$active['direction']]);
    }

    private static function fingerprint(int $user, int $agency, array $b, array $snapshot): string
    {
        unset($b['requestKey']);
        return hash('sha256',json_encode([$user,$agency,$b,$snapshot],JSON_THROW_ON_ERROR));
    }

    public static function preview(int $user, int $agency, array $input): array
    {
        $pdo=self::authorize($user,$agency,false); $b=self::input($input); $snapshot=self::snapshot($pdo,$agency,$b,false);
        return ['type'=>'route_transfer','label'=>'تغییر راننده یک مسیر','operation'=>$b,
            'impact'=>['sourceDriver'=>self::driverName($snapshot['sourceDriver']),
                'targetDriver'=>self::driverName($snapshot['targetDriver']),
                'billingMembershipUnchanged'=>true,'payrollBasis'=>'recorded_work_required',
                'financialDocumentsChanged'=>false,
                'explanation'=>'این تغییر فقط راننده مسیر انتخابی را از تاریخ اثر عوض می‌کند. عضویت مالی دانش‌آموز، بدهی، دریافت و اسناد قطعی دست‌نخورده می‌مانند. تا تعریف مبلغ مستقل برای هر مسیر، حقوق این دانش‌آموز را با کارکرد ثبت‌شده محاسبه کنید.'],
            'previewFingerprint'=>self::fingerprint($user,$agency,$b,$snapshot),'requiresConfirmation'=>true];
    }

    private static function driverName(?array $driver): string
    {
        return $driver ? trim((string)$driver['first_name'].' '.(string)$driver['last_name']) : 'ثبت نشده';
    }

    public static function apply(int $user, int $agency, array $input): array
    {
        $pdo=self::authorize($user,$agency,true); $b=self::input($input);
        $accepted=$input['previewFingerprint']??null;
        if (($input['confirmed']??false)!==true || !is_string($accepted) || !preg_match('/^[a-f0-9]{64}$/D',$accepted))
            throw new AuthException(422,'پیش‌نمایش و تأیید آگاهانه ضروری است.','SERVICE_CHANGE_CONFIRMATION_REQUIRED');
        if ($b['requestKey']===null) throw new AuthException(422,'شناسه یکتای درخواست لازم است.','SERVICE_CHANGE_IDEMPOTENCY_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$b,$accepted):array{
            $lock=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE'); $lock->execute([$agency]); $lock->fetchColumn();
            $existing=$pdo->prepare('SELECT id,status,payload_json FROM school_service_change_events WHERE agency_id=? AND request_key=?');
            $existing->execute([$agency,$b['requestKey']]); $prior=$existing->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                if (json_decode((string)$prior['payload_json'],true,512,JSON_THROW_ON_ERROR)!==$b)
                    throw new AuthException(409,'شناسه درخواست برای تغییر دیگری استفاده شده است.','SERVICE_CHANGE_IDEMPOTENCY_CONFLICT');
                return ['id'=>(int)$prior['id'],'status'=>$prior['status'],'alreadyApplied'=>true];
            }
            $snapshot=self::snapshot($pdo,$agency,$b,true);
            if (!hash_equals(self::fingerprint($user,$agency,$b,$snapshot),$accepted))
                throw new AuthException(409,'وضعیت مسیر پس از پیش‌نمایش تغییر کرده است؛ دوباره بررسی کنید.','STALE_SERVICE_CHANGE_PREVIEW');
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
            $q=$pdo->prepare('SELECT id,effective_from,effective_to,change_event_id FROM service_student_route_assignments
                WHERE agency_id=? AND student_id=? AND direction=? AND effective_from<=?
                  AND (effective_to IS NULL OR effective_to>=?) FOR UPDATE');
            $q->execute([$agency,$b['studentId'],$b['direction'],$b['from'],$b['from']]); $open=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach($open as $period){
                if ((string)$period['effective_from'] >= $b['from'])
                    throw new AuthException(409,'تخصیص مسیر از این تاریخ یا بعد از آن قبلاً ثبت شده است.', 'ROUTE_PERIOD_CONFLICT');
                $end=(new \DateTimeImmutable($b['from']))->modify('-1 day')->format('Y-m-d');
                $pdo->prepare('UPDATE service_student_route_assignments SET effective_to=? WHERE id=? AND agency_id=?')
                    ->execute([$end,(int)$period['id'],$agency]);
                $pdo->prepare('UPDATE school_service_change_events SET effective_to=?
                    WHERE id=? AND agency_id=? AND event_type=\'route_transfer\'')
                    ->execute([$end,(int)$period['change_event_id'],$agency]);
            }
            $status=$b['from']>$today?'pending':'applied';
            $impact=['sourceDriver'=>self::driverName($snapshot['sourceDriver']),
                'targetDriver'=>self::driverName($snapshot['targetDriver']),'billingMembershipUnchanged'=>true,
                'payrollBasis'=>'recorded_work_required','financialDocumentsChanged'=>false];
            $pdo->prepare('INSERT INTO school_service_change_events
                (agency_id,service_id,student_id,event_type,effective_from,effective_to,status,reason,payload_json,impact_json,request_key,recorded_by,applied_at)
                VALUES(?,?,?,\'route_transfer\',?,NULL,?,?,?,?,?,?,?)')
                ->execute([$agency,$b['serviceId'],$b['studentId'],$b['from'],$status,$b['reason'],
                    json_encode($b,JSON_THROW_ON_ERROR),json_encode($impact,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                    $b['requestKey'],$user,$status==='applied'?$today:null]);
            $event=(int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO service_student_route_assignments
                (agency_id,student_id,direction,service_id,effective_from,effective_to,change_event_id,recorded_by,reason)
                VALUES(?,?,?,?,?,NULL,?,?,?)')->execute([$agency,$b['studentId'],$b['direction'],
                    $b['targetServiceId'],$b['from'],$event,$user,$b['reason']]);
            OperationsService::audit($user,$agency,'school_service_route_transfer','services',$b['targetServiceId']);
            return ['id'=>$event,'status'=>$status,'alreadyApplied'=>false,'impact'=>$impact,
                'direction'=>$b['direction'],'effectiveFrom'=>$b['from'],'sourceServiceId'=>$b['serviceId'],
                'targetServiceId'=>$b['targetServiceId']];
        });
    }

    /** Close route overrides when the student's whole service membership ends or moves. */
    public static function closeForMembershipChange(PDO $pdo,int $agency,int $student,string $lastDay):void
    {
        if(!self::schemaReady($pdo))return;
        $q=$pdo->prepare('SELECT id,effective_from,effective_to,change_event_id FROM service_student_route_assignments
            WHERE agency_id=? AND student_id=? FOR UPDATE');
        $q->execute([$agency,$student]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){
            if((string)$row['effective_from']>$lastDay)
                throw new AuthException(409,'تغییر کل سرویس با تخصیص مسیر زمان‌بندی‌شده تداخل دارد؛ تاریخچه مسیر را بررسی کنید.','ROUTE_PERIOD_CONFLICT');
            if($row['effective_to']===null||(string)$row['effective_to']>$lastDay)
                $pdo->prepare('UPDATE service_student_route_assignments SET effective_to=? WHERE id=? AND agency_id=?')
                    ->execute([$lastDay,(int)$row['id'],$agency]);
            if($row['effective_to']===null||(string)$row['effective_to']>$lastDay)
                $pdo->prepare('UPDATE school_service_change_events SET effective_to=?
                    WHERE id=? AND agency_id=? AND event_type=\'route_transfer\'')
                    ->execute([$lastDay,(int)$row['change_event_id'],$agency]);
        }
    }

    /** Read a route-specific roster while keeping ordinary service rosters unchanged. */
    public static function members(int $user,int $agency,int $serviceId,string $direction,string $date):array
    {
        $pdo=self::authorize($user,$agency,false);
        if($serviceId<1||!in_array($direction,['outbound','inbound'],true)||!OperationsService::validDate($date))
            throw new AuthException(422,'سرویس، جهت مسیر و تاریخ معتبر لازم است.','SERVICE_ROUTE_INPUT_INVALID');
        $q=$pdo->prepare('SELECT id FROM services WHERE id=? AND agency_id=? AND is_active=1');
        $q->execute([$serviceId,$agency]);
        if(!$q->fetchColumn())throw new AuthException(404,'سرویس فعال یافت نشد.','NOT_FOUND');
        $overlap=$pdo->prepare('SELECT student_id FROM service_student_route_assignments
            WHERE agency_id=? AND direction=? AND effective_from<=? AND (effective_to IS NULL OR effective_to>=?)
            GROUP BY student_id HAVING COUNT(*)>1 LIMIT 1');
        $overlap->execute([$agency,$direction,$date,$date]);
        if($overlap->fetchColumn())throw new AuthException(409,'سابقهٔ مسیر هم‌پوشانی دارد؛ فهرست را نمی‌توان با اطمینان نمایش داد.','ROUTE_ASSIGNMENT_OVERLAP');
        $sql="SELECT roster.*,? AS route_direction FROM (
            SELECT st.id,st.uuid,st.first_name,st.last_name,st.grade,st.national_code,st.is_active,
              st.school_id,st.address,st.mobile,st.academic_year,
              COALESCE(
                (SELECT ra.service_id FROM service_student_route_assignments ra
                  WHERE ra.agency_id=st.agency_id AND ra.student_id=st.id AND ra.direction=?
                    AND ra.effective_from<=? AND (ra.effective_to IS NULL OR ra.effective_to>=?)
                  ORDER BY ra.effective_from DESC,ra.id DESC LIMIT 1),
                (SELECT ad.service_id FROM service_assignment_effective_dates ad
                  WHERE ad.agency_id=st.agency_id AND ad.student_id=st.id
                    AND ad.effective_from<=? AND (ad.effective_to IS NULL OR ad.effective_to>=?)
                  ORDER BY ad.effective_from DESC,ad.id DESC LIMIT 1),
                (SELECT ss.service_id FROM service_students ss JOIN services sv
                    ON sv.id=ss.service_id AND sv.agency_id=st.agency_id
                  WHERE ss.student_id=st.id AND NOT EXISTS (
                    SELECT 1 FROM service_assignment_effective_dates ad2
                    WHERE ad2.agency_id=st.agency_id AND ad2.student_id=st.id
                  ) ORDER BY ss.service_id LIMIT 1)
              ) AS route_service_id,
              (SELECT ra.effective_from FROM service_student_route_assignments ra
                WHERE ra.agency_id=st.agency_id AND ra.student_id=st.id AND ra.direction=?
                  AND ra.effective_from<=? AND (ra.effective_to IS NULL OR ra.effective_to>=?)
                ORDER BY ra.effective_from DESC,ra.id DESC LIMIT 1) AS route_effective_from
            FROM students st
            WHERE st.agency_id=? AND st.is_active=1 AND st.service_status<>'cancelled'
          ) roster WHERE roster.route_service_id=? ORDER BY roster.last_name,roster.first_name,roster.id";
        $q=$pdo->prepare($sql);
        $q->execute([$direction,$direction,$date,$date,$date,$date,$direction,$date,$date,$agency,$serviceId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
