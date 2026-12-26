<?php
declare(strict_types=1);

namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/**
 * Documentary service changes are independent of contract and payment ledgers.
 * All writes are company-scoped, reviewed against a fresh preview and serialized.
 */
final class SchoolServiceChangeCenter
{
    private const TYPES=[
        'terminate'=>'خاتمه خدمت',
        'detach'=>'حذف تخصیص با ثبت پایان واقعی',
        'suspend'=>'تعلیق خدمت',
        'resume'=>'شروع مجدد خدمت',
        'schedule_end'=>'زمان‌بندی پایان خدمت',
        'absence'=>'غیبت دانش‌آموز',
        'school_closure'=>'تعطیلی مدرسه',
        'direction_cancel'=>'عدم ارائه مسیر رفت یا برگشت',
        'temporary_driver'=>'راننده و خودروی جایگزین موقت',
        'transfer'=>'انتقال دانش‌آموز بین سرویس‌ها',
        'school_transfer'=>'تغییر مدرسه و انتقال تاریخ‌دار سرویس',
        'void_test_assignment'=>'ابطال تخصیص آزمایشی بدون روز خدمت',
    ];
    private const CAUSES=['driver_resignation','student_absence','vehicle_failure',
        'official_school_closure','emergency_closure','parent_request','other'];

    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM school_service_change_events LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }
    private static function authorize(int $user,int $agency,bool $write):PDO
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.'.($write?'manage':'view'));
        // Preview/history disclose contractual fees, driver gross and signed
        // parent adjustment effects. A service-only viewer must not obtain
        // sensitive financial data through a less privileged endpoint.
        Authorization::requirePermission($user,'finance.'.($write?'manage':'view'));
        $pdo=Connection::get();
        if(!self::schemaReady($pdo)||!PayrollAssignmentDates::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۸۵ و میگریشن تاریخ خدمت ۰۱۷۲ باید اجرا شوند.','SERVICE_CHANGE_SCHEMA_REQUIRED');
        return $pdo;
    }
    public static function types():array {return self::TYPES;}
    private static function input(array $input):array
    {
        $type=$input['type']??null;
        $service=filter_var($input['serviceId']??null,FILTER_VALIDATE_INT);
        $student=filter_var($input['studentId']??null,FILTER_VALIDATE_INT);
        $from=$input['from']??null;$to=$type==='void_test_assignment'?null:($input['to']??null);
        $reason=$input['reason']??null;$cause=$input['cause']??'other';
        if(!is_string($type)||!isset(self::TYPES[$type])||!$service||!$student||
            !is_string($from)||!OperationsService::validDate($from)||
            ($to!==null&&($to===''||!is_string($to)||!OperationsService::validDate($to)||$to<$from))||
            !is_string($reason)||trim($reason)===''||mb_strlen(trim($reason))>500||
            !is_string($cause)||!in_array($cause,self::CAUSES,true))
            throw new AuthException(422,'نوع عملیات، سرویس، دانش‌آموز، بازه و مستند باید معتبر باشند.','SERVICE_CHANGE_INVALID');
        if($type==='void_test_assignment'&&($input['confirmedNoService']??false)!==true)
            throw new AuthException(422,'تأیید صریح انجام‌نشدن حتی یک روز خدمت الزامی است.','TEST_ASSIGNMENT_NO_SERVICE_CONFIRMATION_REQUIRED');
        if($type==='void_test_assignment'&&mb_strlen(trim($reason))<10)
            throw new AuthException(422,'برای ابطال تخصیص آزمایشی، مستند حداقل ۱۰ نویسه‌ای لازم است.','TEST_ASSIGNMENT_EVIDENCE_REQUIRED');
        if($type==='void_test_assignment'&&($input['confirmedTestAssignment']??false)!==true)
            throw new AuthException(422,'برای ابطال، تأیید صریح آزمایشی بودن همین تخصیص الزامی است.','TEST_ASSIGNMENT_TEST_CONFIRMATION_REQUIRED');
        if(in_array($type,['absence','school_closure','direction_cancel'],true)&&$to===null)
            throw new AuthException(422,'برای وقفه موقت تاریخ پایان الزامی است.','SERVICE_CHANGE_END_REQUIRED');
        if($type==='direction_cancel'&&!in_array($input['direction']??null,['outbound','inbound'],true))
            throw new AuthException(422,'مسیر رفت یا برگشت باید انتخاب شود.','SERVICE_CHANGE_DIRECTION_REQUIRED');
        if(in_array($type,['transfer','school_transfer'],true)&&!empty($input['direction']))
            throw new AuthException(422,'مدل فعلی انتقال، کل تخصیص دانش‌آموز را جابه‌جا می‌کند و تفکیک راننده مسیر رفت و برگشت را پشتیبانی نمی‌کند.','SERVICE_TRANSFER_DIRECTION_UNSUPPORTED');
        $temporaryDriver=null;$temporaryMonthly=null;
        if($type==='temporary_driver'){
            $temporaryDriver=filter_var($input['temporaryDriverId']??null,FILTER_VALIDATE_INT);
            $temporaryMonthly=$input['temporaryMonthlyIrr']??null;
            if(!$temporaryDriver||!is_int($temporaryMonthly)||$temporaryMonthly<=0||
               $temporaryMonthly>1000000000000||$to===null)
                throw new AuthException(422,'راننده موقت، نرخ ناخالص ریالی مستقل و تاریخ بازگشت الزامی است.','TEMPORARY_DRIVER_INPUT_REQUIRED');
        }
        $newSchool=null;
        if($type==='school_transfer'){
            $newSchool=filter_var($input['newSchoolId']??null,FILTER_VALIDATE_INT);
            if(!$newSchool)
                throw new AuthException(422,'مدرسه مقصد برای انتقال تحصیلی الزامی است.','NEW_SCHOOL_REQUIRED');
        }
        $targetStart=null;
        if(in_array($type,['transfer','school_transfer'],true) && isset($input['targetStart'])){
            $targetStart=$input['targetStart'];
            if(!is_string($targetStart)||!OperationsService::validDate($targetStart)||
               $targetStart<=(string)$from||
               $targetStart>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d'))
                throw new AuthException(422,'اولین روز سرویس مقصد باید پس از آخرین روز سرویس مبدأ و حداکثر امروز باشد.','TRANSFER_TARGET_START_INVALID');
        }
        $target=null;
        if(in_array($type,['transfer','school_transfer'],true)){
            $target=filter_var($input['targetServiceId']??null,FILTER_VALIDATE_INT);
            if(!$target||$target===$service)
                throw new AuthException(422,'سرویس مقصد معتبر و متفاوت از مبدأ انتخاب کنید.','SERVICE_TRANSFER_DESTINATION_REQUIRED');
        }
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if(in_array($type,['terminate','detach','suspend','transfer','school_transfer','resume','temporary_driver','void_test_assignment'],true)&&$from>$today)
            throw new AuthException(422,'تاریخ آینده فقط از مسیر زمان‌بندی‌شده مجاز است.','FUTURE_SERVICE_CHANGE_REQUIRES_SCHEDULE');
        if($type==='temporary_driver'&&$to>$today)
            throw new AuthException(422,'ثبت کارکرد جایگزین موقت فقط برای بازه انجام‌شده مجاز است.','TEMPORARY_DRIVER_FUTURE_END');
        if(in_array($type,['absence','school_closure','direction_cancel'],true)&&$to>$today)
            throw new AuthException(422,'غیبت و تعطیلی آینده باید ابتدا زمان‌بندی و پس از وقوع تأیید شوند.','FUTURE_CALENDAR_EVENT_NOT_OCCURRED');
        if($type==='schedule_end'&&$from<=$today)
            throw new AuthException(422,'پایان زمان‌بندی‌شده باید بعد از امروز باشد.','SCHEDULED_END_NOT_FUTURE');
        $key=$input['requestKey']??null;
        if($key!==null&&(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)))
            throw new AuthException(422,'شناسه یکتای درخواست معتبر نیست.','INVALID_REQUEST_KEY');
        return ['type'=>$type,'serviceId'=>$service,'studentId'=>$student,'from'=>$from,
            'to'=>$type==='void_test_assignment'?$from:$to,
            'confirmedNoService'=>$type==='void_test_assignment',
            'confirmedTestAssignment'=>$type==='void_test_assignment',
            'reason'=>trim($reason),'cause'=>$cause,'direction'=>$type==='direction_cancel'?$input['direction']:null,
            'targetServiceId'=>$target,'targetStart'=>$targetStart,'newSchoolId'=>$newSchool,'temporaryDriverId'=>$temporaryDriver,
            'temporaryMonthlyIrr'=>$temporaryMonthly,'requestKey'=>$key];
    }
    /** Snapshot under a locking read in apply(), nonlocking in preview(). */
    private static function snapshot(PDO $pdo,int $agency,array $b,bool $lock):array
    {
        $q=$pdo->prepare('SELECT id,driver_id,school_id,capacity,status,is_active,fee_source FROM services
             WHERE id=? AND agency_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$b['serviceId'],$agency]);$service=$q->fetch(PDO::FETCH_ASSOC);
        if(!$service||(int)$service['is_active']!==1)
            throw new AuthException(404,'سرویس مبدأ فعال یافت نشد.','NOT_FOUND');
        $q=$pdo->prepare('SELECT id,agency_id,school_id,monthly_fee,driver_base_monthly,academic_year,is_active,
                    tariff_distance_km,tariff_vehicle_class,fee_source,tariff_calculated_at
             FROM students WHERE id=? AND agency_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$b['studentId'],$agency]);$student=$q->fetch(PDO::FETCH_ASSOC);
        if(!$student||(int)$student['is_active']!==1)
            throw new AuthException(404,'دانش‌آموز فعال یافت نشد.','NOT_FOUND');
        $q=$pdo->prepare('SELECT service_id FROM service_students WHERE student_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$b['studentId']]);$assignments=$q->fetchAll(PDO::FETCH_COLUMN);
        $q=$pdo->prepare('SELECT id,effective_from,effective_to,reason FROM service_assignment_effective_dates
          WHERE agency_id=? AND service_id=? AND student_id=? ORDER BY effective_from,id'.($lock?' FOR UPDATE':''));
        $q->execute([$agency,$b['serviceId'],$b['studentId']]);$periods=$q->fetchAll(PDO::FETCH_ASSOC);
        $open=array_values(array_filter($periods,static fn($r)=>$r['effective_to']===null));
        if(count($open)>1)throw new AuthException(409,'برای دانش‌آموز چند دوره باز وجود دارد.','OVERLAPPING_SERVICE_PERIODS');
        $completedDetach=false;
        if($b['type']==='detach'&&!$open){
            $closed=array_values(array_filter($periods,static fn($r)=>$r['effective_to']!==null));
            usort($closed,static fn($a,$c)=>strcmp((string)$c['effective_to'],(string)$a['effective_to'])?:((int)$c['id']<=>(int)$a['id']));
            if(!$closed||(string)$closed[0]['effective_to']!==$b['from'])
                throw new AuthException(409,'برای حذف تخصیص خاتمه‌یافته، تاریخ باید با آخرین روز پایان ثبت‌شده برابر باشد.','COMPLETED_SERVICE_END_DATE_MISMATCH');
            $q=$pdo->prepare('SELECT id FROM school_service_identity_periods
                WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL LIMIT 1'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['studentId']]);
            if($q->fetchColumn())
                throw new AuthException(409,'دوره هویت راننده باز است اما دوره خدمت خاتمه یافته؛ ابتدا سوابق هویت را بررسی کنید.','COMPLETED_SERVICE_IDENTITY_STILL_OPEN');
            $completedDetach=true;
        }
        $calendarType=in_array($b['type'],['absence','school_closure','direction_cancel'],true);
        if(!in_array($b['serviceId'],array_map('intval',$assignments),true)&&!$calendarType)
            throw new AuthException(409,'دانش‌آموز به سرویس مبدأ تخصیص ندارد.','SERVICE_MEMBERSHIP_REQUIRED');
        if($b['type']==='resume'&&$open)
            throw new AuthException(409,'دوره قبلی هنوز باز است.','SERVICE_ALREADY_ACTIVE');
        if(in_array($b['type'],['terminate','detach','suspend','schedule_end','transfer','school_transfer'],true)&&!$open&&!$completedDetach)
            throw new AuthException(409,'دوره خدمت فعال برای خاتمه وجود ندارد.','OPEN_SERVICE_PERIOD_REQUIRED');
        if($open&&in_array($b['type'],['terminate','detach','suspend','transfer','school_transfer'],true)&&
            $b['from']<$open[0]['effective_from'])
            throw new AuthException(422,'آخرین روز خدمت قبل از تاریخ شروع دوره است.','SERVICE_END_BEFORE_START');
        if($b['type']==='void_test_assignment'){
            if(!$open||count($periods)!==1||(string)$open[0]['effective_from']!==$b['from'])
                throw new AuthException(409,'ابطال فقط برای تخصیص یگانه و باز با همان تاریخ شروع ثبت‌شده مجاز است.','TEST_ASSIGNMENT_PERIOD_NOT_VOIDABLE');
            if(($service['status']??null)!=='active')
                throw new AuthException(409,'ابطال تخصیص آزمایشی فقط برای سرویس فعال انجام می‌شود.','TEST_ASSIGNMENT_SERVICE_NOT_ACTIVE');
            $q=$pdo->prepare('SELECT id FROM school_service_change_events
                WHERE agency_id=? AND service_id=? AND student_id=?'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['studentId']]);
            if($q->fetchColumn())
                throw new AuthException(409,'برای این تخصیص سابقهٔ تغییر خدمت ثبت شده است؛ ابطال مستقیم مجاز نیست.','TEST_ASSIGNMENT_HAS_SERVICE_EVENTS');

            if((int)($service['driver_id']??0)<1)
                throw new AuthException(409,'رانندهٔ سرویس مشخص نیست؛ امکان بررسی کامل اسناد حقوق وجود ندارد.','TEST_ASSIGNMENT_DRIVER_REQUIRED');
            foreach([
                ['school_service_identity_periods','id'],
                ['service_student_temporary_drivers','id'],
                ['service_assignment_date_audit','id'],
                ['student_service_debt_invoices','invoice_id'],
                ['invoices','issue_date'],
                ['payroll_service_day_snapshots','document_id'],
                ['payroll_documents','date_from'],
                ['payroll_document_lines','driver_id'],
                ['payroll_authorized_gross','members_json']
            ] as [$table,$column]){
                try{$pdo->query("SELECT {$column} FROM {$table} LIMIT 0");}
                catch(\PDOException $e){
                    if(in_array((int)($e->errorInfo[1]??0),[1054,1146],true))
                        throw new AuthException(503,'ساختارهای لازم برای بررسی تخصیص، مالی و حقوق کامل نیستند؛ سلامت داده را بررسی کنید.','TEST_ASSIGNMENT_DEPENDENCY_SCHEMA_REQUIRED');
                    throw $e;
                }
            }

            $q=$pdo->prepare('SELECT id FROM school_service_identity_periods
                WHERE agency_id=? AND service_id=? AND student_id=? LIMIT 1'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['studentId']]);
            if($q->fetchColumn())
                throw new AuthException(409,'برای این تخصیص سابقهٔ هویت راننده ثبت شده است؛ ابطال مستقیم مجاز نیست.','TEST_ASSIGNMENT_HAS_IDENTITY_HISTORY');

            $q=$pdo->prepare('SELECT id FROM service_student_temporary_drivers
                WHERE agency_id=? AND service_id=? AND student_id=? LIMIT 1'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['studentId']]);
            if($q->fetchColumn())
                throw new AuthException(409,'برای این تخصیص رانندهٔ جایگزین ثبت شده است؛ ابطال مستقیم مجاز نیست.','TEST_ASSIGNMENT_HAS_TEMPORARY_DRIVER');

            $q=$pdo->prepare('SELECT old_effective_from,new_effective_from FROM service_assignment_date_audit
                WHERE agency_id=? AND service_id=? AND student_id=?'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['studentId']]);
            $dateAudit=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($dateAudit)!==1||$dateAudit[0]['old_effective_from']!==null||
                (string)$dateAudit[0]['new_effective_from']!==$b['from'])
                throw new AuthException(409,'تاریخ شروع این تخصیص اصلاح شده یا سابقهٔ تاریخ کامل نیست؛ ابطال مستقیم مجاز نیست.','TEST_ASSIGNMENT_DATE_HISTORY_CHANGED');

            $q=$pdo->prepare('SELECT invoice_id FROM student_service_debt_invoices
                WHERE agency_id=? AND service_id=? AND student_id=? LIMIT 1'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['studentId']]);
            if($q->fetchColumn())
                throw new AuthException(409,'برای همین تخصیص فاکتور سرویس ثبت شده است؛ سند مالی باید جداگانه بررسی شود.','TEST_ASSIGNMENT_HAS_SERVICE_INVOICE');

            $q=$pdo->prepare("SELECT i.id FROM invoices i
                WHERE i.agency_id=? AND i.party_type='student' AND i.party_id=?
                  AND i.issue_date>=?
                  AND NOT EXISTS(SELECT 1 FROM student_service_debt_invoices bound
                    WHERE bound.invoice_id=i.id)
                LIMIT 1".($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['studentId'],$b['from']]);
            if($q->fetchColumn())
                throw new AuthException(409,'فاکتور دانش‌آموز در بازهٔ تخصیص ثبت شده اما به سرویس مشخصی پیوند ندارد؛ ابتدا حساب را بررسی کنید.','TEST_ASSIGNMENT_HAS_UNLINKED_INVOICE');

            $q=$pdo->prepare('SELECT snapshot.id FROM payroll_service_day_snapshots snapshot
                JOIN payroll_documents document ON document.id=snapshot.document_id AND document.agency_id=?
                WHERE snapshot.service_id=? AND document.date_to>=?
                LIMIT 1'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['from']]);
            if($q->fetchColumn())
                throw new AuthException(409,'مبنای این سرویس در سند حقوق دوره‌ای ثبت شده است؛ ابتدا سند حقوق را بازبینی کنید.','TEST_ASSIGNMENT_HAS_PAYROLL_SNAPSHOT');

            $driverId=(int)($service['driver_id']??0);
            if($driverId>0){
                $q=$pdo->prepare('SELECT document.id FROM payroll_documents document
                    JOIN payroll_document_lines line ON line.document_id=document.id
                    WHERE document.agency_id=? AND line.driver_id=?
                      AND document.date_to>=?
                      AND NOT EXISTS(SELECT 1 FROM payroll_service_day_snapshots any_snapshot
                        WHERE any_snapshot.document_id=document.id)
                    LIMIT 1'.($lock?' FOR UPDATE':''));
                $q->execute([$agency,$driverId,$b['from']]);
                if($q->fetchColumn())
                    throw new AuthException(409,'سند حقوق هم‌پوشان بدون تفکیک سرویس وجود دارد؛ ابتدا مبنای آن را بررسی کنید.','TEST_ASSIGNMENT_HAS_UNSCOPED_PAYROLL');

                $q=$pdo->prepare('SELECT members_json FROM payroll_authorized_gross
                    WHERE agency_id=? AND driver_id=? AND period_to>=?'.($lock?' FOR UPDATE':''));
                $q->execute([$agency,$driverId,$b['from']]);
                foreach($q->fetchAll(PDO::FETCH_COLUMN) as $membersJson){
                    $members=json_decode((string)$membersJson,true,512,JSON_THROW_ON_ERROR);
                    if(!is_array($members)||isset($members['archivedDecision']))continue;
                    foreach($members as $member){
                        if(is_array($member)&&
                            (int)($member['serviceId']??0)===$b['serviceId']&&
                            (int)($member['studentId']??0)===$b['studentId'])
                            throw new AuthException(409,'مبنای حقوق تأییدشده به این تخصیص وابسته است؛ پیش از هر اصلاح، سند حقوق را بررسی کنید.','TEST_ASSIGNMENT_HAS_AUTHORIZED_PAYROLL');
                    }
                }
            }
        }
        if(in_array($b['type'],['terminate','detach','suspend','transfer','school_transfer'],true)
            &&ServiceTemporaryDrivers::schemaReady($pdo)){
            $q=$pdo->prepare('SELECT id FROM service_student_temporary_drivers
                WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to>?
                LIMIT 1'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['studentId'],$b['from']]);
            if($q->fetchColumn())
                throw new AuthException(409,'پایان خدمت با راننده موقت ثبت‌شده در روزهای بعد تداخل دارد؛ ابتدا بازه جایگزین را مغایرت‌گیری کنید.','TEMPORARY_DRIVER_END_CONFLICT');
        }
        $target=null;
        if($b['targetServiceId']){
            $q=$pdo->prepare('SELECT id,school_id,driver_id,capacity,status,is_active,fee_source FROM services
                WHERE agency_id=? AND id=?'.($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['targetServiceId']]);$target=$q->fetch(PDO::FETCH_ASSOC);
            if(!$target||(int)$target['is_active']!==1||$target['status']!=='active')
                throw new AuthException(409,'سرویس مقصد فعال نیست.','TARGET_SERVICE_NOT_ACTIVE');
            // Use the same inclusive end-date rule as the assignment writer.
            // A documented former passenger cannot reserve a destination seat.
            $targetStart=$b['targetStart']??EffectiveDatedFinancialTimeline::next($b['from']);
            $q=$pdo->prepare("SELECT COUNT(*) FROM service_students ss WHERE ss.service_id=?
                AND ss.student_id<>? AND (NOT EXISTS (
                    SELECT 1 FROM service_assignment_effective_dates ad
                    WHERE ad.agency_id=? AND ad.service_id=ss.service_id AND ad.student_id=ss.student_id
                ) OR EXISTS (
                    SELECT 1 FROM service_assignment_effective_dates ad
                    WHERE ad.agency_id=? AND ad.service_id=ss.service_id AND ad.student_id=ss.student_id
                      AND (ad.effective_to IS NULL OR ad.effective_to>=?)
                ))");
            $q->execute([$b['targetServiceId'],$b['studentId'],$agency,$agency,$targetStart]);$occupied=(int)$q->fetchColumn();
            if($occupied>=(int)$target['capacity'])
                throw new AuthException(409,'ظرفیت سرویس مقصد تکمیل است.','CAPACITY_EXCEEDED');
            $q=$pdo->prepare('SELECT school_id FROM service_schools WHERE service_id=?');
            $q->execute([$b['targetServiceId']]);$schools=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
            $schools[]=(int)$target['school_id'];
            $requestedSchool=$b['type']==='school_transfer'?(int)$b['newSchoolId']:(int)$student['school_id'];
            if(!in_array($requestedSchool,$schools,true))
                throw new AuthException(409,'مدرسه انتخاب‌شده با مدارس سرویس مقصد تطابق ندارد.','SCHOOL_MISMATCH');
            if($b['type']==='school_transfer'){
                if($requestedSchool===(int)$student['school_id'])
                    throw new AuthException(422,'مدرسه جدید باید با مدرسه فعلی متفاوت باشد.','SAME_SCHOOL');
                $q=$pdo->prepare('SELECT id FROM schools WHERE id=? AND agency_id=? AND is_active=1');
                $q->execute([$requestedSchool,$agency]);
                if(!$q->fetchColumn())throw new AuthException(404,'مدرسه جدید فعال نیست.','NEW_SCHOOL_NOT_FOUND');
                $q=$pdo->prepare('SELECT id FROM school_service_school_transfers LIMIT 0');
                try{$q->execute();}catch(\PDOException $e){
                    if((int)($e->errorInfo[1]??0)===1146)
                        throw new AuthException(503,'میگریشن ۰۱۹۰ تغییر مدرسه باید اجرا شود.','SCHOOL_TRANSFER_SCHEMA_REQUIRED');
                    throw $e;
                }
            }
        }
        $temporary=null;
        if($b['type']==='temporary_driver')
            $temporary=ServiceTemporaryDrivers::assertEligible($pdo,$agency,$b['serviceId'],
                $b['studentId'],$b['temporaryDriverId'],$b['from'],$b['to']);
        $calendarPolicy=['configured'=>false,'parentCreditBps'=>0,
            'driverReductionBps'=>0,'eventType'=>$b['type'],'cause'=>$b['cause'],
            'direction'=>$b['direction']??'both','policyId'=>null];
        if(in_array($b['type'],['absence','school_closure','direction_cancel'],true)){
            $served=false;
            foreach($periods as $period){
                if($period['effective_from']<=$b['from']&&
                   ($period['effective_to']===null||$period['effective_to']>=$b['to'])){
                    $served=true;break;
                }
            }
            if(!$served)
                throw new AuthException(409,'تمام روزهای تعطیلی یا غیبت باید داخل یک دوره خدمت مستند باشند.','CALENDAR_EVENT_OUTSIDE_SERVICE');
            $calendarPolicy=SchoolServiceCalendarPolicy::configured($pdo,$agency,
                $b['type'],$b['cause'],$b['direction']);
            // Avoid billing the same day twice under several calendar causes.
            // Outbound and inbound may co-exist, but identical directions or
            // an overlapping full-service event are conflicting corrections.
            $q=$pdo->prepare("SELECT id,event_type,payload_json FROM school_service_change_events
                WHERE agency_id=? AND service_id=? AND student_id=? AND status='applied'
                  AND event_type IN ('absence','school_closure','direction_cancel')
                  AND effective_from<=? AND effective_to>=?".($lock?' FOR UPDATE':''));
            $q->execute([$agency,$b['serviceId'],$b['studentId'],$b['to'],$b['from']]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $existingEvent){
                if($b['type']!=='direction_cancel'||$existingEvent['event_type']!=='direction_cancel')
                    throw new AuthException(409,'در این بازه غیبت، تعطیلی یا عدم ارائه خدمت دیگری ثبت شده است.','SERVICE_CALENDAR_EVENT_OVERLAP');
                $former=json_decode((string)$existingEvent['payload_json'],true,512,JSON_THROW_ON_ERROR);
                if(($former['direction']??null)===$b['direction'])
                    throw new AuthException(409,'مسیر رفت یا برگشت در این روز قبلاً لغو شده است.','SERVICE_CALENDAR_EVENT_OVERLAP');
            }

        }
        $contractEvidence=['status'=>'not_applicable','canEstimate'=>false,'contract'=>null];
        if(in_array($b['type'],['terminate','detach','schedule_end'],true)||
           ($calendarPolicy['parentCreditBps']>0||$calendarPolicy['driverReductionBps']>0))
            $contractEvidence=SchoolServiceContractImpact::fetch($pdo,$agency,$b['studentId'],$b['from']);
        $transferTariffEvidence=in_array($b['type'],['transfer','school_transfer'],true)
            ?self::selectedTariffEvidence($pdo,$agency,$student):null;
        return ['service'=>$service,'student'=>$student,'assignments'=>$assignments,
            'periods'=>$periods,'open'=>$open[0]??null,'completedDetach'=>$completedDetach,'target'=>$target,'temporary'=>$temporary,
            'contractEvidence'=>$contractEvidence,'calendarPolicy'=>$calendarPolicy,
            'transferTariffEvidence'=>$transferTariffEvidence];
    }
    /**
     * Preserve exactly what the operator's transaction observed. In a
     * retroactive transfer this is not proof that the observed rate applied
     * on every earlier day; consumers must still resolve dated rate evidence.
     */
    private static function selectedTariffEvidence(PDO $pdo,int $agency,array $student):?array
    {
        try{
            $source=ServicePricing::source($student['fee_source']??null);
            if(!in_array($source,['taxi','agency'],true))return null;
            $class=(int)($student['tariff_vehicle_class']??0);
            if(!in_array($class,[1,2,3],true))return null;
            $quote=ServiceFinancialBasis::quoteStudent($pdo,$agency,$student,$source,$class);
        }catch(AuthException $e){
            if($e->status===422)return null;
            throw $e;
        }
        if(!is_numeric($student['monthly_fee']??null)||!is_numeric($student['driver_base_monthly']??null)
            ||(int)$quote['monthlyFee']!==(int)$student['monthly_fee']
            ||(int)$quote['driverBaseMonthly']!==(int)$student['driver_base_monthly'])return null;
        $year=$source==='taxi'?(string)($quote['academicYear']??TaxiOrganizationTariffs::YEAR)
            :(string)(($student['academic_year']??null)?:AgencySchoolTariffs::YEAR);
        return ['feeSource'=>$source,'schoolId'=>(int)$student['school_id'],
            'academicYear'=>$year,
            'distanceKm'=>$student['tariff_distance_km'],'vehicleClass'=>$class,
            'parentMonthlyIrr'=>(int)$quote['monthlyFee'],'driverMonthlyIrr'=>(int)$quote['driverBaseMonthly']];
    }

    private static function observedBasis(array $student,array $service,?array $tariffEvidence=null):array
    {
        return ['agencyId'=>(int)$student['agency_id'],'studentId'=>(int)$student['id'],'schoolId'=>(int)$student['school_id'],
            'serviceId'=>(int)$service['id'],'driverId'=>(int)($service['driver_id']??0),
            'academicYear'=>$student['academic_year'],'distanceKm'=>$student['tariff_distance_km'],
            'vehicleClass'=>$student['tariff_vehicle_class'],'studentFeeSource'=>$student['fee_source'],
            'serviceFeeSource'=>$service['fee_source'],'parentMonthlyIrr'=>$student['monthly_fee']===null?null:(int)$student['monthly_fee'],
            'driverMonthlyIrr'=>$student['driver_base_monthly']===null?null:(int)$student['driver_base_monthly'],
            'tariffCalculatedAt'=>$student['tariff_calculated_at'],
            'tariffScheduleEvidence'=>$tariffEvidence,
            'evidenceKind'=>$tariffEvidence?'selected_tariff_snapshot_matches_cache':'observed_cache_not_dated_rate'];
    }

    private static function impact(array $b,array $snapshot):array
    {
        $monthlyParent=(int)$snapshot['student']['monthly_fee'];
        $monthlyDriver=$snapshot['student']['driver_base_monthly']===null?null:(int)$snapshot['student']['driver_base_monthly'];
        if($b['type']==='void_test_assignment')return [
            'serviceState'=>'voided','contractChanged'=>false,'invoiceChanged'=>false,
            'settledPayrollChanged'=>false,'requiresFinancialReconciliation'=>false,
            'parentMonthlyBasisIrr'=>$monthlyParent,'driverMonthlyBasisIrr'=>$monthlyDriver,
            'observedSourceBasis'=>self::observedBasis($snapshot['student'],$snapshot['service'],$snapshot['transferTariffEvidence']??null),
            'recordedServiceDays'=>0,'membershipRemoved'=>true,'preservedFinancialRecords'=>true,
            'serviceSummary'=>'rebuilt_from_remaining_members',
            'explanation'=>'فقط تخصیص آزمایشیِ بدون روز خدمت و تاریخ شروع آن از محاسبات جاری حذف می‌شود. سابقهٔ ابطال برای حسابرسی باقی می‌ماند؛ دوره‌های پیشین، قراردادها، فاکتورها، دریافت‌ها و اسناد حقوق تغییر نمی‌کنند. جمع سرویس با مبنای اعضای باقی‌مانده بازسازی می‌شود؛ اگر مبنای عضوی ناقص باشد، ابطال ثبت می‌شود و بازسازی جمع و بررسی حقوق جداگانه علامت‌گذاری می‌شود.'
        ];
        $contractImpact=SchoolServiceContractImpact::estimate($snapshot['contractEvidence'],$monthlyParent,$b['from']);
        $calendarImpact=SchoolServiceCalendarPolicy::estimate($b,$snapshot['student'],
            $snapshot['calendarPolicy'],$snapshot['contractEvidence']);
        $state=in_array($b['type'],['terminate','detach','transfer','school_transfer'],true)?'terminated':
            ($b['type']==='suspend'?'suspended':($b['type']==='schedule_end'?'pending':'active'));
        return [
            'serviceState'=>$state,'contractChanged'=>false,'invoiceChanged'=>false,
            'settledPayrollChanged'=>false,'requiresFinancialReconciliation'=>true,
            'completedMembershipCleanup'=>!empty($snapshot['completedDetach']),
            'preservedClosedServicePeriods'=>!empty($snapshot['completedDetach']),
            'parentMonthlyBasisIrr'=>$monthlyParent,'driverMonthlyBasisIrr'=>$monthlyDriver,
            'observedSourceBasis'=>self::observedBasis($snapshot['student'],$snapshot['service'],$snapshot['transferTariffEvidence']??null),
            'estimatedRefundIrr'=>null,'contractImpact'=>$contractImpact,'calendarImpact'=>$calendarImpact,
            'illustrativeUnservedValueIrr'=>$contractImpact['illustrativeUnservedValueIrr'],
            'refundPolicy'=>'manual_review_required',
            'explanation'=>!empty($snapshot['completedDetach'])?'پایان خدمت قبلاً ثبت شده است. فقط عضویت باقی‌مانده از فهرست جاری سرویس برداشته می‌شود؛ تاریخ‌های بسته و سوابق مالی قطعی دست‌نخورده می‌مانند و جمع جاری سرویس و مبنای آتی حقوق دوباره محاسبه می‌شود.':
                ($b['type']==='temporary_driver'?'راننده اصلی در این بازه برای دانش‌آموز انتخابی حقوق نمی‌گیرد و از روز بعد به صورت مستند بازمی‌گردد؛ قرارداد و فاکتور تغییری نمی‌کنند. حقوق مستند بازه موقت جداگانه برآورد می‌شود.':'حقوق روزهای واقعی و اصلاحیه قرارداد/بدهی/استرداد باید جداگانه با مستندات مالی تأیید شوند؛ اسناد قطعی بازنویسی نمی‌شوند.')
        ];
    }
    /** Rebuild service payroll summaries only when every member has an explicit basis. */
    private static function refreshTransferServiceSummaries(PDO $pdo,int $agency,array $serviceIds):array
    {
        $result=['updated'=>[],'needsBasisReview'=>[]];
        foreach(array_values(array_unique(array_map('intval',$serviceIds))) as $serviceId){
            try{
                $net=ServiceFinancialBasis::payableOfService($pdo,$agency,$serviceId)['net_earned'];
                $pdo->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')
                    ->execute([$net,$serviceId,$agency]);
                $result['updated'][]=$serviceId;
            }catch(AuthException $e){
                if($e->codeName!=='DRIVER_BASE_MONTHLY_REQUIRED')throw $e;
                $result['needsBasisReview'][]=$serviceId;
            }
        }
        return $result;
    }
    /** A missing basis in another member must not erase valid dated service evidence. */
    private static function refreshServiceSnapshot(PDO $pdo,int $agency,int $service):?array
    {
        try{
            $net=ServiceFinancialBasis::payableOfService($pdo,$agency,$service)['net_earned'];
            $pdo->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')
                ->execute([$net,$service,$agency]);
            return null;
        }catch(AuthException $e){
            if($e->codeName!=='DRIVER_BASE_MONTHLY_REQUIRED')throw $e;
            return ['stage'=>'service_snapshot','serviceId'=>$service,'code'=>$e->codeName,
                'message'=>$e->getMessage()];
        }
    }
    /** Keep dated service writes atomic while isolating an incomplete payroll rebuild. */
    private static function reconcilePayroll(PDO $pdo,int $user,int $agency,string $effectiveFrom):array
    {
        $savepoint='service_change_payroll_reconcile';
        $pdo->exec('SAVEPOINT '.$savepoint);
        try{
            $items=PayrollDatedTariffPolicy::reconcile($pdo,$user,$agency,$effectiveFrom);
            $pdo->exec('RELEASE SAVEPOINT '.$savepoint);
            return ['items'=>$items,'review'=>[]];
        }catch(AuthException $e){
            $pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);
            $pdo->exec('RELEASE SAVEPOINT '.$savepoint);
            if($e->codeName!=='DRIVER_BASE_MONTHLY_REQUIRED')throw $e;
            return ['items'=>[],'review'=>[['stage'=>'payroll_reconciliation',
                'code'=>$e->codeName,'message'=>$e->getMessage()]]];
        }
    }
    private static function storeFinancialReview(PDO $pdo,int $agency,int $event,array $impact,array $review):array
    {
        if(!$review)return $impact;
        $impact['financialReviewRequired']=true;
        $impact['financialReview']=$review;
        $pdo->prepare('UPDATE school_service_change_events SET impact_json=? WHERE agency_id=? AND id=?')
            ->execute([json_encode($impact,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$agency,$event]);
        return $impact;
    }
    private static function fingerprint(int $user,int $agency,array $b,array $snapshot):string
    {
        unset($b['requestKey']);
        return hash('sha256',json_encode([$user,$agency,$b,$snapshot],JSON_THROW_ON_ERROR));
    }
    public static function preview(int $user,int $agency,array $input):array
    {
        $pdo=self::authorize($user,$agency,false);
        $b=self::input($input);$snapshot=self::snapshot($pdo,$agency,$b,false);
        return ['type'=>$b['type'],'label'=>self::TYPES[$b['type']],
            'operation'=>$b,'impact'=>self::impact($b,$snapshot),
            'previewFingerprint'=>self::fingerprint($user,$agency,$b,$snapshot),
            'requiresConfirmation'=>true];
    }
    public static function history(int $user,int $agency,int $service):array
    {
        $pdo=self::authorize($user,$agency,false);
        $q=$pdo->prepare('SELECT * FROM school_service_change_events
            WHERE agency_id=? AND service_id=? ORDER BY id DESC LIMIT 200');
        $q->execute([$agency,$service]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    /** Snapshot actual identity on first change; subsequent changes close its open period. */
    private static function closeIdentity(PDO $pdo,int $agency,int $service,int $student,
        string $actualStart,string $end,int $event,int $user,string $state,
        ?int $currentDriver,?int $currentVehicle):void
    {
        $q=$pdo->prepare('SELECT id,effective_from FROM school_service_identity_periods
            WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL
            ORDER BY id DESC FOR UPDATE');
        $q->execute([$agency,$service,$student]);$open=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($open)>1)throw new AuthException(409,'چند دوره هویت باز یافت شد؛ اصلاح سوابق لازم است.','OVERLAPPING_SERVICE_IDENTITY_PERIODS');
        if($open){
            if($end<(string)$open[0]['effective_from'])
                throw new AuthException(409,'تاریخ خاتمه قبل از شروع دوره هویت فعال است.','IDENTITY_END_BEFORE_START');
            $pdo->prepare('UPDATE school_service_identity_periods SET effective_to=?,service_state=?,
                change_event_id=? WHERE id=? AND agency_id=? AND effective_to IS NULL')
                ->execute([$end,$state,$event,(int)$open[0]['id'],$agency]);
            return;
        }
        // Older members have no identity snapshots. Use their documented
        // actual start, never approximate from creation/review timestamps.
        $pdo->prepare('INSERT INTO school_service_identity_periods
          (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,
           service_state,change_event_id,recorded_by) VALUES(?,?,?,?,?,?,?,?,?,?)')
          ->execute([$agency,$service,$student,$currentDriver,$currentVehicle,$actualStart,
              $end,$state,$event,$user]);
    }

    private static function startIdentity(PDO $pdo,int $agency,int $service,int $student,
        string $start,int $event,int $user,?int $driver,?int $vehicle):void
    {
        $q=$pdo->prepare('SELECT id FROM school_service_identity_periods
          WHERE agency_id=? AND student_id=? AND effective_to IS NULL FOR UPDATE');
        $q->execute([$agency,$student]);
        if($q->fetchColumn())
            throw new AuthException(409,'برای دانش‌آموز دوره هویت باز دیگری وجود دارد.','ACTIVE_SERVICE_IDENTITY_CONFLICT');
        $pdo->prepare('INSERT INTO school_service_identity_periods
          (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,
           service_state,change_event_id,recorded_by) VALUES(?,?,?,?,?, ?,NULL,\'active\',?,?)')
          ->execute([$agency,$service,$student,$driver,$vehicle,$start,$event,$user]);
    }

    /** Execute due, previously reviewed end dates; never close in advance. */
    public static function processDue(int $user,int $agency):array
    {
        $pdo=self::authorize($user,$agency,true);
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency):array{
            $agencyLock=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $agencyLock->execute([$agency]);$agencyLock->fetchColumn();
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
            $q=$pdo->prepare("SELECT * FROM school_service_change_events
                WHERE agency_id=? AND event_type='schedule_end' AND status='pending'
                  AND effective_from<=? ORDER BY effective_from,id LIMIT 100 FOR UPDATE");
            $q->execute([$agency,$today]);$due=$q->fetchAll(PDO::FETCH_ASSOC);
            $applied=0;$conflicts=[];
            foreach($due as $event){
                $service=(int)$event['service_id'];$student=(int)$event['student_id'];
                $q=$pdo->prepare('SELECT ad.id,ad.effective_from FROM service_assignment_effective_dates ad
                    JOIN service_students ss ON ss.service_id=ad.service_id AND ss.student_id=ad.student_id
                    WHERE ad.agency_id=? AND ad.service_id=? AND ad.student_id=?
                      AND ad.effective_to IS NULL FOR UPDATE');
                $q->execute([$agency,$service,$student]);$openRows=$q->fetchAll(PDO::FETCH_ASSOC);
                $open=$openRows[0]??null;
                $end=(string)$event['effective_from'];
                if(count($openRows)!==1 || $open['effective_from']>$end){
                    $conflicts[]=(int)$event['id'];continue;
                }
                $q=$pdo->prepare("SELECT id FROM school_service_change_events
                    WHERE agency_id=? AND service_id=? AND student_id=? AND id>?
                      AND event_type IN ('resume','transfer','school_transfer','detach','suspend','terminate')
                      AND status='applied' LIMIT 1");
                $q->execute([$agency,$service,$student,(int)$event['id']]);
                if($q->fetchColumn()){
                    $conflicts[]=(int)$event['id'];continue;
                }
                PayrollAssignmentDates::endAt($pdo,$user,$agency,$service,$student,$end,
                    'پایان زمان‌بندی‌شده شماره '.$event['id'].'؛ '.$event['reason']);
                $pdo->prepare("UPDATE school_service_change_events SET status='applied',applied_at=NOW()
                    WHERE id=? AND agency_id=? AND status='pending'")
                    ->execute([(int)$event['id'],$agency]);
                $current=$pdo->prepare('SELECT sv.driver_id,d.vehicle_id FROM services sv
                    LEFT JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
                    WHERE sv.id=? AND sv.agency_id=?');
                $current->execute([$service,$agency]);$identity=$current->fetch(PDO::FETCH_ASSOC);
                self::closeIdentity($pdo,$agency,$service,$student,(string)$open['effective_from'],
                    $end,(int)$event['id'],$user,'terminated',
                    empty($identity['driver_id'])?null:(int)$identity['driver_id'],
                    empty($identity['vehicle_id'])?null:(int)$identity['vehicle_id']);
                $net=ServiceFinancialBasis::payableOfService($pdo,$agency,$service)['net_earned'];
                $pdo->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')
                    ->execute([$net,$service,$agency]);
                OperationsService::audit($user,$agency,'school_service_scheduled_end','services',$service);
                $applied++;
            }
            if($applied)PayrollDatedTariffPolicy::reconcile($pdo,$user,$agency);
            return ['applied'=>$applied,'conflictIds'=>$conflicts,'checked'=>count($due)];
        });
    }


    /**
     * A signed parent-account correction is not a cash refund. Two deliberate
     * writes are required: proposal, then final financial approval.
     * The issued invoice/contract and historic payment always remain intact.
     */
    public static function proposeAdjustment(int $user,int $agency,array $body):array
    {
        $pdo=self::authorize($user,$agency,true);
        $eventId=filter_var($body['changeEventId']??null,FILTER_VALIDATE_INT);
        $kind=$body['kind']??null;
        $amount=$body['amountIrr']??null;
        $reason=$body['evidence']??null;
        if(!$eventId||!in_array($kind,['debt_correction','student_credit','payroll_correction','refund_due'],true)
            ||!is_int($amount)||$amount===0||abs($amount)>1000000000000
            ||!is_string($reason)||mb_strlen(trim($reason))<10||mb_strlen(trim($reason))>500)
            throw new AuthException(422,'شناسه رخداد، مبلغ صحیح ریالی و مستند حداقل ۱۰ نویسه‌ای لازم است.','SERVICE_FINANCE_PROPOSAL_INVALID');
        if(in_array($kind,['student_credit','refund_due'],true)&&$amount>=0)
            throw new AuthException(422,'اعتبار و تعهد استرداد، اصلاحیه منفی بدهی هستند.','SERVICE_FINANCE_CREDIT_SIGN');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$eventId,$kind,$amount,$reason):array{
            $agencyLock=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $agencyLock->execute([$agency]);$agencyLock->fetchColumn();
            $q=$pdo->prepare('SELECT id,student_id,effective_from,status,event_type FROM school_service_change_events
                WHERE agency_id=? AND id=? FOR UPDATE');
            $q->execute([$agency,$eventId]);$event=$q->fetch(PDO::FETCH_ASSOC);
            if(!$event)throw new AuthException(404,'رخداد تغییر سرویس پیدا نشد.','NOT_FOUND');
            if($event['status']!=='applied')
                throw new AuthException(409,'برای رخداد اعمال‌نشده اصلاحیه مالی صادر نمی‌شود.','SERVICE_CHANGE_NOT_APPLIED');
            if($event['event_type']==='void_test_assignment')
                throw new AuthException(409,'ابطال تخصیص بدون روز خدمت، مبنای اصلاحیه مالی نیست؛ اسناد پیشین مستقل و محفوظ‌اند.','TEST_ASSIGNMENT_FINANCIAL_ADJUSTMENT_NOT_APPLICABLE');
            if($event['student_id']===null)
                throw new AuthException(409,'رخداد باید به دانش‌آموز مشخص متصل باشد.','SERVICE_FINANCE_STUDENT_REQUIRED');
            $q=$pdo->prepare('INSERT INTO school_service_change_adjustments
                (agency_id,change_event_id,student_id,adjustment_kind,amount_irr,evidence,status)
                VALUES (?,?,?,?,?,? ,\'pending\')');
            try{
                $q->execute([$agency,$eventId,(int)$event['student_id'],$kind,$amount,trim($reason)]);
            }catch(\PDOException $e){
                if((int)($e->errorInfo[1]??0)!==1062)throw $e;
                $old=$pdo->prepare('SELECT id,amount_irr,evidence,status FROM school_service_change_adjustments
                    WHERE change_event_id=? AND student_id=? AND adjustment_kind=? FOR UPDATE');
                $old->execute([$eventId,(int)$event['student_id'],$kind]);
                $existing=$old->fetch(PDO::FETCH_ASSOC);
                if(!$existing||(int)$existing['amount_irr']!==$amount||
                    (string)$existing['evidence']!==trim($reason))
                    throw new AuthException(409,'برای این رخداد اصلاحیه متفاوتی از قبل ثبت شده است.','SERVICE_FINANCE_PROPOSAL_CONFLICT');
                return ['id'=>(int)$existing['id'],'status'=>$existing['status'],'alreadyProposed'=>true];
            }
            $id=(int)$pdo->lastInsertId();
            OperationsService::audit($user,$agency,'school_service_financial_proposal','school_service_change_adjustments',$id);
            return ['id'=>$id,'status'=>'pending','alreadyProposed'=>false];
        });
    }

    public static function adjustmentHistory(int $user,int $agency,int $student):array
    {
        $pdo=self::authorize($user,$agency,false);
        Authorization::requirePermission($user,'finance.view');
        $q=$pdo->prepare('SELECT adj.id,adj.change_event_id,adj.student_id,adj.adjustment_kind,
            adj.amount_irr,adj.status,adj.evidence,adj.created_at,adj.approved_at,adj.approved_by,
            event.effective_from,event.event_type
            FROM school_service_change_adjustments adj
            JOIN school_service_change_events event ON event.id=adj.change_event_id
                 AND event.agency_id=adj.agency_id
            WHERE adj.agency_id=? AND adj.student_id=? ORDER BY adj.id DESC LIMIT 200');
        $q->execute([$agency,$student]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function decideAdjustment(int $user,int $agency,int $adjustmentId,string $decision):array
    {
        $pdo=self::authorize($user,$agency,true);
        if(!in_array($decision,['approved','rejected'],true))
            throw new AuthException(422,'تصمیم مالی معتبر نیست.','SERVICE_FINANCE_DECISION_INVALID');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$adjustmentId,$decision):array{
            $lock=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $lock->execute([$agency]);$lock->fetchColumn();
            $q=$pdo->prepare('SELECT adj.*,event.status AS event_status,event.effective_from
                FROM school_service_change_adjustments adj
                JOIN school_service_change_events event ON event.id=adj.change_event_id
                   AND event.agency_id=adj.agency_id
                WHERE adj.id=? AND adj.agency_id=? FOR UPDATE');
            $q->execute([$adjustmentId,$agency]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new AuthException(404,'اصلاحیه مالی یافت نشد.','NOT_FOUND');
            if($row['status']!=='pending')
                throw new AuthException(409,'اصلاحیه مالی قبلاً بررسی شده است.','SERVICE_FINANCE_ALREADY_REVIEWED');
            if($row['event_status']!=='applied')
                throw new AuthException(409,'رخداد اصلی هنوز اعمال نشده است.','SERVICE_CHANGE_NOT_APPLIED');
            $pdo->prepare('UPDATE school_service_change_adjustments SET status=?,approved_at=NOW(),approved_by=?
                WHERE id=? AND agency_id=? AND status=\'pending\'')
                ->execute([$decision,$user,$adjustmentId,$agency]);
            OperationsService::audit($user,$agency,'school_service_financial_'.$decision,
                'school_service_change_adjustments',$adjustmentId);
            return ['id'=>$adjustmentId,'status'=>$decision,
                'studentId'=>(int)$row['student_id'],'amountIrr'=>(int)$row['amount_irr'],
                'accountEffect'=>$decision==='approved'&&$row['adjustment_kind']!=='payroll_correction'];
        });
    }

    public static function apply(int $user,int $agency,array $input):array
    {
        $pdo=self::authorize($user,$agency,true);
        $b=self::input($input);$accepted=$input['previewFingerprint']??null;
        if(($input['confirmed']??false)!==true||!is_string($accepted)||!preg_match('/^[a-f0-9]{64}$/D',$accepted))
            throw new AuthException(422,'پیش‌نمایش و تأیید آگاهانه ضروری است.','SERVICE_CHANGE_CONFIRMATION_REQUIRED');
        if($b['requestKey']===null)
            throw new AuthException(422,'برای جلوگیری از ثبت تکراری شناسه درخواست الزامی است.','SERVICE_CHANGE_IDEMPOTENCY_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$b,$accepted):array{
            $lock=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $lock->execute([$agency]);$lock->fetchColumn();
            $existing=$pdo->prepare('SELECT id,status,payload_json FROM school_service_change_events WHERE agency_id=? AND request_key=?');
            $existing->execute([$agency,$b['requestKey']]);$prior=$existing->fetch(PDO::FETCH_ASSOC);
            if($prior){
                if(json_decode((string)$prior['payload_json'],true,512,JSON_THROW_ON_ERROR)!==$b)
                    throw new AuthException(409,'شناسه درخواست قبلاً برای تغییر متفاوتی استفاده شده است.','SERVICE_CHANGE_IDEMPOTENCY_CONFLICT');
                return ['id'=>(int)$prior['id'],'status'=>$prior['status'],'alreadyApplied'=>true];
            }
            $snapshot=self::snapshot($pdo,$agency,$b,true);
            if(!hash_equals(self::fingerprint($user,$agency,$b,$snapshot),$accepted))
                throw new AuthException(409,'وضعیت سرویس پس از پیش‌نمایش تغییر کرده است. دوباره بررسی کنید.','STALE_SERVICE_CHANGE_PREVIEW');
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
            $status=$b['type']==='schedule_end'?'pending':'applied';
            $impact=self::impact($b,$snapshot);
            $q=$pdo->prepare('INSERT INTO school_service_change_events
              (agency_id,service_id,student_id,event_type,effective_from,effective_to,status,reason,payload_json,impact_json,request_key,recorded_by,applied_at)
              VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$agency,$b['serviceId'],$b['studentId'],$b['type'],$b['from'],$b['to'],
                $status,$b['reason'],json_encode($b,JSON_THROW_ON_ERROR),
                json_encode($impact,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                $b['requestKey'],$user,$status==='applied'?$today:null]);
            $event=(int)$pdo->lastInsertId();
            if($b['type']!=='void_test_assignment')
                SchoolServiceCalendarPolicy::createPending($pdo,$agency,$event,$b['studentId'],
                    $impact['calendarImpact']);

            if($b['type']==='void_test_assignment'){
                $date=$pdo->prepare('DELETE FROM service_assignment_effective_dates
                    WHERE agency_id=? AND service_id=? AND student_id=? AND effective_from=? AND effective_to IS NULL');
                $date->execute([$agency,$b['serviceId'],$b['studentId'],$b['from']]);
                if($date->rowCount()!==1)
                    throw new AuthException(409,'تاریخ شروع تخصیص تغییر کرده است؛ پیش‌نمایش را دوباره بررسی کنید.','STALE_TEST_ASSIGNMENT_PERIOD');
                $member=$pdo->prepare('DELETE ss FROM service_students ss
                    JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=?
                    JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id
                    WHERE ss.service_id=? AND ss.student_id=?');
                $member->execute([$agency,$b['serviceId'],$b['studentId']]);
                if($member->rowCount()!==1)
                    throw new AuthException(409,'عضویت دانش‌آموز در سرویس تغییر کرده است؛ پیش‌نمایش را دوباره بررسی کنید.','STALE_TEST_ASSIGNMENT_MEMBERSHIP');
                $pdo->prepare("UPDATE students st SET service_status='waiting'
                    WHERE st.id=? AND st.agency_id=? AND st.is_active=1
                      AND NOT EXISTS(SELECT 1 FROM service_students ss JOIN services sv
                        ON sv.id=ss.service_id AND sv.agency_id=st.agency_id
                        WHERE ss.student_id=st.id AND sv.is_active=1 AND sv.status<>'cancelled')")
                    ->execute([$b['studentId'],$agency]);
                $auditReason='ابطال تخصیص آزمایشی بدون انجام خدمت؛ تاریخ شروع حذف‌شده '.$b['from'].'؛ '.$b['reason'];
                $pdo->prepare('INSERT INTO service_assignment_date_audit
                    (agency_id,service_id,student_id,changed_by,old_effective_from,new_effective_from,reason)
                    VALUES(?,?,?,?,?,?,?)')
                    ->execute([$agency,$b['serviceId'],$b['studentId'],$user,$b['from'],$b['from'],$auditReason]);
            } elseif(in_array($b['type'],['terminate','detach','suspend','transfer','school_transfer'],true)){
                if(empty($snapshot['completedDetach']))
                    PayrollAssignmentDates::endAt($pdo,$user,$agency,$b['serviceId'],$b['studentId'],$b['from'],$b['reason']);
                if($b['type']==='detach'){
                    $pdo->prepare('DELETE FROM service_students WHERE service_id=? AND student_id=?')
                        ->execute([$b['serviceId'],$b['studentId']]);
                    $pdo->prepare("UPDATE students st SET service_status='waiting'
                        WHERE st.id=? AND st.agency_id=?
                          AND NOT EXISTS(SELECT 1 FROM service_students ss JOIN services sv
                            ON sv.id=ss.service_id AND sv.agency_id=st.agency_id
                            WHERE ss.student_id=st.id AND sv.is_active=1)")
                        ->execute([$b['studentId'],$agency]);
                }
                if(in_array($b['type'],['transfer','school_transfer'],true)){
                    if($b['type']==='school_transfer'){
                        Authorization::requirePermission($user,'students.manage');
                        $pdo->prepare('UPDATE students SET school_id=? WHERE id=? AND agency_id=?')
                            ->execute([$b['newSchoolId'],$b['studentId'],$agency]);
                    }
                    $pdo->prepare('DELETE FROM service_students WHERE service_id=? AND student_id=?')
                        ->execute([$b['serviceId'],$b['studentId']]);
                    $newStart=$b['targetStart']??(new \DateTimeImmutable($b['from']))->modify('+1 day')->format('Y-m-d');
                    OperationsService::assign($user,$agency,$b['targetServiceId'],$b['studentId'],null,null,
                        $newStart,'انتقال مستند از سرویس '.$b['serviceId'].'؛ '.$b['reason'],null,null,true);
                    // Store the destination basis as it was actually assigned,
                    // not a reconstruction using a later mutable student cache.
                    $basis=$pdo->prepare('SELECT id,school_id,monthly_fee,driver_base_monthly,academic_year,
                        tariff_distance_km,tariff_vehicle_class,fee_source,tariff_calculated_at
                        FROM students WHERE agency_id=? AND id=? FOR UPDATE');
                    $basis->execute([$agency,$b['studentId']]);
                    $destinationStudent=$basis->fetch(PDO::FETCH_ASSOC);
                    if(!$destinationStudent)throw new \LogicException('Transfer destination basis missing');
                    $impact['observedTargetBasis']=self::observedBasis($destinationStudent,$snapshot['target']);
                    $impact['observedTargetBasis']['assignmentStarts']=$newStart;
                    $impact['observedSourceBasis']['assignmentEnds']=$b['from'];
                    $pdo->prepare('UPDATE school_service_change_events SET impact_json=? WHERE agency_id=? AND id=?')
                        ->execute([json_encode($impact,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$agency,$event]);
                    if($b['type']==='school_transfer'){
                        $pdo->prepare('INSERT INTO school_service_school_transfers
                           (agency_id,student_id,source_service_id,target_service_id,
                            old_school_id,new_school_id,last_old_service_date,first_new_service_date,event_id,recorded_by)
                           VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$agency,$b['studentId'],$b['serviceId'],
                                $b['targetServiceId'],(int)$snapshot['student']['school_id'],(int)$b['newSchoolId'],
                                $b['from'],$newStart,$event,$user]);
                    }
                }
            } elseif($b['type']==='temporary_driver'){
                ServiceTemporaryDrivers::record($pdo,$agency,$b['serviceId'],$b['studentId'],
                    $event,$user,$b['temporaryDriverId'],$b['temporaryMonthlyIrr'],
                    $b['from'],$b['to']);
            } elseif($b['type']==='resume'){
                PayrollAssignmentDates::record($pdo,$user,$agency,$b['serviceId'],$b['studentId'],$b['from'],$b['reason']);
            }
            $driverId=(int)($snapshot['service']['driver_id']??0);
            $vehicleId=null;
            if($driverId){
                $query=$pdo->prepare('SELECT vehicle_id FROM drivers WHERE agency_id=? AND id=?');
                $query->execute([$agency,$driverId]);$vehicleId=$query->fetchColumn()?:null;
            }
            $financialReview=[];
            if(in_array($b['type'],['terminate','detach','suspend','resume','void_test_assignment'],true)){
                $snapshotReview=self::refreshServiceSnapshot($pdo,$agency,$b['serviceId']);
                if($snapshotReview)$financialReview[]=$snapshotReview;
            }
            if(in_array($b['type'],['terminate','detach','suspend','transfer','school_transfer'],true)&&
               empty($snapshot['completedDetach'])){
                self::closeIdentity($pdo,$agency,$b['serviceId'],$b['studentId'],
                    (string)$snapshot['open']['effective_from'],$b['from'],$event,$user,
                    $impact['serviceState'],$driverId?:null,$vehicleId===null?null:(int)$vehicleId);
                if(in_array($b['type'],['transfer','school_transfer'],true)){
                    $start=$b['targetStart']??(new \DateTimeImmutable($b['from']))->modify('+1 day')->format('Y-m-d');
                    $targetDriver=(int)($snapshot['target']['driver_id']??0);
                    $targetVehicle=null;
                    if($targetDriver){
                        $q=$pdo->prepare('SELECT vehicle_id FROM drivers WHERE agency_id=? AND id=?');
                        $q->execute([$agency,$targetDriver]);$targetVehicle=$q->fetchColumn()?:null;
                    }
                    self::startIdentity($pdo,$agency,(int)$b['targetServiceId'],$b['studentId'],
                        $start,$event,$user,$targetDriver?:null,
                        $targetVehicle===null?null:(int)$targetVehicle);
                }
            } elseif($b['type']==='resume'){
                self::startIdentity($pdo,$agency,$b['serviceId'],$b['studentId'],
                    $b['from'],$event,$user,$driverId?:null,$vehicleId===null?null:(int)$vehicleId);
            }
            $serviceSummary=null;
            if(in_array($b['type'],['transfer','school_transfer'],true)){
                $serviceSummary=self::refreshTransferServiceSummaries($pdo,$agency,
                    [$b['serviceId'],$b['targetServiceId']]);
                foreach($serviceSummary['needsBasisReview'] as $serviceId)
                    $financialReview[]=['stage'=>'service_snapshot','serviceId'=>(int)$serviceId,
                        'code'=>'DRIVER_BASE_MONTHLY_REQUIRED',
                        'message'=>'مبنای حقوق این سرویس ناقص است؛ جمع جاری پس از تکمیل مبنا قابل بازسازی است.'];
            } elseif(in_array($b['type'],['terminate','detach','suspend','resume','void_test_assignment'],true)){
                $needsReview=(bool)array_filter($financialReview,static fn($item)=>$item['stage']==='service_snapshot');
                $serviceSummary=['updated'=>$needsReview?[]:[$b['serviceId']],
                    'needsBasisReview'=>$needsReview?[$b['serviceId']]:[]];
            }
            $datedPayrollReview=null;
            $datedPayroll=[];
            if(in_array($b['type'],['transfer','school_transfer'],true)){
                try{
                    // Reconcile only periods affected by the transfer. A nested
                    // savepoint prevents partial payroll updates if legacy rate
                    // evidence is incomplete; the service membership can still
                    // be recorded for separate financial review.
                    $datedPayroll=OperationsService::transaction(fn(PDO $tx)=>
                        PayrollDatedTariffPolicy::reconcile($tx,$user,$agency,$b['from']));
                }catch(AuthException $e){
                    if($e->codeName!=='DRIVER_BASE_MONTHLY_REQUIRED')throw $e;
                    $datedPayroll=[];
                    $datedPayrollReview=['code'=>$e->codeName,'message'=>'مبنای حقوق در برخی دوره‌های متأثر کامل نیست؛ انتقال ثبت شد و بازبینی حقوق جداگانه لازم است.'];
                }
            }elseif($b['type']==='void_test_assignment'){
                // This workflow explicitly preserves every prior fiscal and
                // payroll artifact; its verified zero-day removal needs no
                // reconciliation of historical payroll documents.
                $datedPayroll=[];
            }else{
                $reconciled=self::reconcilePayroll($pdo,$user,$agency,$b['from']);
                $datedPayroll=$reconciled['items'];
                $financialReview=array_merge($financialReview,$reconciled['review']);
            }
            OperationsService::audit($user,$agency,'school_service_change_'.$b['type'],'services',$b['serviceId']);
            if($datedPayrollReview)$financialReview[]=['stage'=>'payroll_reconciliation',
                'code'=>$datedPayrollReview['code'],'message'=>$datedPayrollReview['message']];
            $impact=self::storeFinancialReview($pdo,$agency,$event,$impact,$financialReview);
            return ['id'=>$event,'status'=>$status,'alreadyApplied'=>false,'impact'=>$impact,
                'datedPayroll'=>$datedPayroll,'datedPayrollReview'=>$datedPayrollReview,
                'serviceSummary'=>$serviceSummary,'serviceSummaryRebuilt'=>$b['type']==='void_test_assignment',
                'financialReviewRequired'=>(bool)$financialReview,'financialReview'=>$financialReview];
        });
    }
}
