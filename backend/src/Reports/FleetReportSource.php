<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\OperationsService;
use ServiceYar\Domain\DriverPaymentEvidence;
use ServiceYar\Domain\FleetHistoricalEvidence;
use ServiceYar\Database\Connection;

/** Read-only projections. Current plans are not historical vehicle assignments;
 * recorded cash, approved payroll and nominal tariff effects stay separate. */
final class FleetReportSource
{
    private const DRIVER=['driver_id'=>'شناسه راننده','driver_name'=>'نام فعلی راننده'];
    private const VEHICLE=['vehicle_id'=>'شناسه خودرو','plate'=>'پلاک فعلی','model'=>'مدل فعلی'];
    private const DATE=['effective_from'=>'تاریخ اثر','effective_to'=>'پایان (شامل)'];
    private const CAP=['as_of'=>'تاریخ برنامه','vehicle_id'=>'خودرو','plate'=>'پلاک','model'=>'مدل','capacity'=>'ظرفیت اسمی','driver_count'=>'تعداد رانندگان فعلی','service_count'=>'تعداد سرویس مرتبط','peak_used'=>'اوج ظرفیت مستند','free_capacity'=>'ظرفیت آزاد در اوج','unknown_services'=>'سرویس با شواهد ناقص','overlap_peak'=>'اوج سرویس همزمان','capacity_state'=>'وضعیت ظرفیت','fleet_state'=>'وضعیت خودرو'];
    private static function d(string $title,array $fields,array $filters,string $note,bool $finance=false,array $money=[]):array
    {
        $columns=[];foreach(['id'=>'شناسه ردیف']+$fields as $k=>$label)$columns[$k]=['label'=>$label,'sql'=>'r.'.$k,'money'=>in_array($k,$money,true)];
        return ['title'=>$title,'module'=>'drivers','fleetSource'=>true,'requiresFinance'=>$finance,'columns'=>$columns,'default'=>array_keys($columns),'filters'=>$filters,'note'=>$note];
    }
    public static function definitions():array
    {
        $d=self::DRIVER;$v=self::VEHICLE;$dates=self::DATE;$period=['dateFrom','dateTo'];
        $capFilters=['driverId','vehicleId','schoolId','serviceId','shift','academicYear','capacityState','asOf','weekAnchor'];
        $note='برنامه فعلی برای تاریخ امروز یا آینده؛ برنامه تاریخی شیفت و ظرفیت اسمی گذشته بایگانی نشده است. اوج مستند در صورت شواهد ناقص حد پایین است؛ ظرفیت آزاد فقط با شواهد کامل تعیین می‌شود. مدرسه/شیفت/سال، خودرو یا راننده را انتخاب می‌کند؛ اوج کل خودرو تغییر نمی‌کند. ظرفیت خودرو مشترک بین رانندگان قابل جمع نیست.';
        return [
            'fleet-capacity'=>self::d('ظرفیت و تداخل برنامه ناوگان',self::CAP+['vehicle_type'=>'نوع خودرو','make_year'=>'سال ساخت شمسی','age_years'=>'سن تقریبی خودرو','tariff_vehicle_class'=>'کلاس تعرفه'],[...$capFilters,'fleetState','vehicleClass','vehicleType','model','makeYear'],$note.' سن خودرو شاخص سنی است نه حکم قانونی فرسودگی.'),
            'fleet-historical-capacity'=>self::d('ظرفیت تاریخی مستند خودرو',$v+['as_of'=>'تاریخ خدمت','version_id'=>'شناسه نسخه مستند','nominal_capacity'=>'ظرفیت اسمی ثبت‌شده','member_count'=>'تعداد اعضای مستند','peak_used'=>'اوج استفاده مستند','overlap_peak'=>'اوج سرویس همزمان','free_capacity'=>'ظرفیت آزاد مستند','unknown_members'=>'اعضای دارای تعارض','capacity_state'=>'وضعیت ظرفیت','recorded_at'=>'زمان بایگانی','user_id'=>'کاربر ثبت‌کننده'],['asOf','vehicleId','capacityState'],'برای هر خودرو آخرین نسخه همان روز؛ نبود سند، نامشخص است. ظرفیت آزاد فقط با تأیید کامل بودن فهرست مستقل و فقدان تعارض در هویت تاریخی. ظرفیت اسمی و ساعت‌های امروز جایگزین سابقه نمی‌شوند.')+['fleetEvidenceRequired'=>true],
            'fleet-condition'=>self::d('وضعیت مستند بهره‌برداری و فرسودگی',$v+['as_of'=>'تاریخ بررسی','effective_from'=>'تاریخ اثر مستند','version_id'=>'شناسه نسخه','operational_state'=>'وضعیت بهره‌برداری مستند','regulatory_state'=>'نظر مرجع ذی‌صلاح','recorded_at'=>'زمان ثبت','user_id'=>'کاربر ثبت‌کننده'],['asOf','vehicleId','operationalState','regulatoryState'],'آخرین سند مؤثر تا روز انتخابی. وضعیت قانونی فقط نظر مستند ثبت‌شده است؛ سن خودرو یا غیرفعال بودن به معنی فرسودگی قانونی نیست.')+['fleetEvidenceRequired'=>true],
            'driver-capacity'=>self::d('رانندگان بدون سرویس و ظرفیت آزاد',$d+['driver_state'=>'وضعیت راننده','driver_services'=>'تعداد سرویس فعلی راننده','driver_assignment'=>'تخصیص راننده']+self::CAP,[...$capFilters,'driverState','driverAssignment'],$note),
            'driver-document-status'=>self::d('مدارک رانندگان و هشدار انقضا',$d+['document_type'=>'نوع مدرک','expires_at'=>'تاریخ انقضا','recorded_status'=>'وضعیت ثبت','document_state'=>'اعتبار مدرک','days_remaining'=>'روز باقی‌مانده'],['driverId','documentState','documentType','asOf'],'کنترل مدارک ثبت‌شده، نه فهرست کامل الزامات قانونی؛ برای یافتن رانندگان فاقد نوع مشخص، نوع مدرک را وارد کنید. وضعیت ثبت فعلی است و تاریخ انتخابی فقط برای سنجش انقضاست.'),
            'vehicle-document-status'=>self::d('مدارک خودرو و هشدار بیمه و معاینه فنی',$v+['document_type'=>'نوع مدرک','reference_present'=>'وجود شماره ثبت‌شده','document_state'=>'اعتبار مستند','effective_from'=>'تاریخ اثر مدرک','expires_at'=>'تاریخ انقضا','days_remaining'=>'روز باقی‌مانده','recorded_at'=>'تاریخ ثبت','user_id'=>'کاربر ثبت‌کننده'],['vehicleId','documentState','documentType','asOf'],'آخرین مدرک ثبت‌شده با تاریخ اثر حداکثر تاریخ انتخابی؛ مدارک سابق بدون تاریخ معتبر فرض نمی‌شوند. اعتبار بیمه از شماره یا مدارک راننده حدس زده نمی‌شود.'),
            'driver-transitions'=>self::d('تغییر و انتقال رانندگان',$d+['effective_from'=>'آخرین روز راننده پیشین','effective_to'=>'اولین روز راننده جدید']+['service_id'=>'سرویس مبدأ','target_service_id'=>'سرویس مقصد','old_driver_id'=>'راننده پیشین','new_driver_id'=>'راننده بعدی','student_id'=>'دانش‌آموز انتقال جزئی','event_type'=>'نوع تغییر','recorded_status'=>'وضعیت ثبت','recorded_at'=>'زمان ثبت','user_id'=>'کاربر','audit_state'=>'اعتبار شواهد'],['driverId','serviceId',...$period],'تاریخ تأیید جایگزین تاریخ خدمت نیست. برای تغییر کامل یک ردیف، انتقال جزئی به تفکیک دانش‌آموز؛ فیلتر راننده هر دو طرف انتقال را پوشش می‌دهد.'),
            'driver-temporary-activity'=>self::d('جایگزینی موقت و مدت مستند خدمت',$d+$v+$dates+['original_driver_id'=>'راننده اصلی','service_id'=>'سرویس','student_id'=>'دانش‌آموز','days_count'=>'روزهای تقویمی بازه','recorded_at'=>'زمان ثبت','user_id'=>'کاربر'],['driverId','vehicleId','serviceId',...$period],'مدت بازه جایگزینی هر دانش‌آموز، نه حضور واقعی یا کارکرد قابل پرداخت. روزهای چند دانش‌آموز قابل جمع به عنوان روزهای راننده نیست.'),
            'driver-temporary-summary'=>self::d('خلاصه مدت جایگزینی بدون دوباره‌شماری',$d+['date_from'=>'ابتدای بازه گزارش','date_to'=>'پایان بازه گزارش','student_count'=>'دانش‌آموزان متمایز','service_count'=>'سرویس‌های متمایز','vehicle_count'=>'خودروهای متمایز','documented_days'=>'روزهای تقویمی یکتای جایگزینی','recorded_work_days'=>'روز دارای کارکرد تأییدشده مرتبط'],['driverId','vehicleId','serviceId',...$period],'بازه‌های جایگزینی هر راننده به‌صورت اجتماع بازه‌ها محاسبه می‌شوند؛ همزمانی چند دانش‌آموز روز اضافی ایجاد نمی‌کند. ثبت کارکرد تأییدشده در همان سرویس و بازه، شاهد کارکرد ثبت‌شده است نه تأیید حضور فیزیکی.'),
            'driver-performance'=>self::d('کارنامه امتیاز مستند رانندگان',$d+['rating_count'=>'تعداد امتیاز معتبر','average_score'=>'میانگین از پنج','invalid_rating_count'=>'امتیاز نامعتبر','parent_feedback_count'=>'بازخورد منتسب معتبر','parent_score_count'=>'تعداد امتیاز صریح والدین','parent_average_score'=>'میانگین امتیاز صریح والدین','parent_unverified_count'=>'انتساب نیازمند بازبینی','audit_state'=>'اعتبار داده'],['driverId',...$period],'امتیازهای فعال ثبت‌شده بین صفر تا پنج؛ فقدان امتیاز نامشخص است. بازخورد والدین فقط با هویت یکتای تاریخی و مدرک صریح امتیاز وارد میانگین مستقل می‌شود؛ پیام بدون امتیاز و فقدان شواهد، صفر نیست.'),
            'driver-work-summary'=>self::d('کارکرد ثبت‌شده روزانه، ماهانه و سالانه',$d+['period'=>'دوره شمسی','amount_basis'=>'نوع مبنای مبلغ','recorded_status'=>'وضعیت کارکرد','work_days'=>'روزهای دارای ثبت','work_count'=>'تعداد ردیف','amount'=>'مبلغ ثبت‌شده'],['driverId','serviceId','schoolId','periodKind','status',...$period],'فقط ردیف‌های ثبت‌شده، گروه‌بندی بر مبنای مبلغ و وضعیت؛ جمع مبانی متفاوت حقوق نیست. روزهای گروه‌های مختلف قابل جمع نیستند.',true,['amount']),
            'driver-payroll-estimate'=>self::d('پیش‌نمایش برآورد حقوق از موتور اصلی',$d+['date_from'=>'ابتدای دوره','date_to'=>'پایان دوره','calculation_state'=>'مبنای محاسبه','gross'=>'ناخالص محاسبه‌شده','supervision_deduction'=>'کسور نظارت','coordination_deduction'=>'کسور هماهنگی','overhead_deduction'=>'کسور سربار','insurance_deduction'=>'کسور بیمه','total_deductions'=>'جمع کسور','net_earned'=>'خالص محاسبه‌شده','ordinary_paid'=>'پرداخت عادی دوره طبق موتور','provisional_balance'=>'مانده محاسباتی غیرقطعی','audit_state'=>'اعتبار مبلغ'],['driverId',...$period],'خروجی مستقیم موتور اصلی برآورد حقوق با تنظیم پیش‌فرض روزهای خدمت، بدون ایجاد سند. ردیف فاقد مبنای معتبر یا مبلغ قابل نمایش دقیق، نامشخص است. مجموع مستقل گزارش قطعی نیست و پرداخت عادی با تسویه تعدیلات تاریخی یکی نیست.',true,['gross','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions','net_earned','ordinary_paid','provisional_balance']),
            'driver-payroll-monthly'=>self::d('مقایسه ماهانه حقوق قطعی رانندگان',$d+['period'=>'ماه شمسی پایان سند','document_count'=>'تعداد اسناد قطعی','covered_days'=>'روزهای مستند بدون تداخل','overlap_count'=>'اسناد متداخل','cross_month_count'=>'اسناد عبوری از ماه','earned'=>'مبنای ناخالص سند','supervision_deduction'=>'کسور نظارت','coordination_deduction'=>'کسور هماهنگی','overhead_deduction'=>'کسور سربار','insurance_deduction'=>'کسور بیمه','total_deductions'=>'جمع کسور مستند','net_earned'=>'خالص محاسبه‌شده سند','salary'=>'حقوق قطعی','paid'=>'پرداخت در زمان سند','adjustment_net'=>'خالص تعدیلات ثبت‌شده','audit_state'=>'اعتبار تجمیع'],['driverId',...$period],'اسناد قطعی بر اساس ماه پایان سند؛ سند عبوری از ماه یا دوره متداخل قابل تجمیع ماهانه نیست. فقدان کسورات مستند با صفر جایگزین نمی‌شود. پرداخت زمان سند با وجه امروز متفاوت است؛ مانده از گزارش تطبیق مانده مستند.',true,['earned','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions','net_earned','salary','paid','adjustment_net']),
            'vehicle-history'=>self::d('سوابق هویت خودرو و تغییر کلاس',$d+$v+$dates+['event_type'=>'نوع سابقه','service_id'=>'سرویس','student_id'=>'دانش‌آموز','old_class'=>'کلاس قبل','new_class'=>'کلاس بعد','old_model'=>'مدل قبل','new_model'=>'مدل بعد','recorded_at'=>'زمان ثبت','user_id'=>'کاربر','audit_state'=>'اعتبار شواهد'],['driverId','vehicleId','serviceId',...$period],'دوره‌های هویت و تغییرات مستند؛ مدل و ظرفیت فعلی به گذشته تعمیم داده نمی‌شوند. آثار مالی نرخ و الحاقیه در FM-01، FM-08 و FM-11.'),
            'driver-dossier'=>self::d('پرونده جامع راننده',$d+$v+['section'=>'بخش پرونده','event_type'=>'نوع سابقه','effective_from'=>'تاریخ اثر','effective_to'=>'پایان بازه','service_id'=>'سرویس','document_id'=>'سند مرتبط','recorded_at'=>'زمان ثبت','user_id'=>'کاربر','detail'=>'شرح مستند','amount'=>'مبلغ منبع','secondary_amount'=>'مبلغ دوم'],['driverId','section',...$period],'شناسه راننده الزامی است. مبالغ و سوابق مستقل و غیرقابل جمع؛ اطلاعات مالی فقط با مجوز مالی. مانده مستند از DriverPaymentEvidence.',false,['amount','secondary_amount']),
            'vehicle-dossier'=>self::d('پرونده جامع خودرو',$d+$v+['section'=>'بخش پرونده','event_type'=>'نوع سابقه','effective_from'=>'تاریخ اثر','effective_to'=>'پایان بازه','service_id'=>'سرویس','document_id'=>'سند مرتبط','recorded_at'=>'زمان ثبت','user_id'=>'کاربر','detail'=>'شرح مستند','amount'=>'مبلغ منبع','secondary_amount'=>'مبلغ دوم'],['vehicleId','section',...$period],'شناسه خودرو الزامی است. سوابق هویت مستند با مالکیت فعلی تفکیک می‌شود؛ ارقام مستقل قابل جمع نیستند.',false,['amount','secondary_amount']),
        ];
    }
    public static function requireSchema(PDO $pdo):void
    {
        $tables=['school_shift_plans','service_assignment_effective_dates','school_service_identity_periods','service_student_temporary_drivers','service_driver_transitions','driver_change_student_transfers','vehicle_class_changes','vehicle_class_contract_appendices','vehicle_class_debt_adjustments','vehicle_class_rate_periods','financial_reconstruction_finalized_payroll_deltas','finalized_payroll_adjustment_settlements'];
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('.implode(',',array_fill(0,count($tables),'?')).')');$q->execute($tables);
        if((int)$q->fetchColumn()!==count($tables))throw new AuthException(503,'ساختار سوابق ناوگان کامل نیست.','FLEET_REPORT_SCHEMA_REQUIRED');
    }
    private static function today():string{return (new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');}
    private static function name(string $alias):string{return "CONCAT_WS(' ',$alias.first_name,$alias.last_name)";}
    /** Shared registered-school schedule predicate for fleet and service reports. */
    public static function slotStateSql(string $date,?string $anchor):string
    {
        $day=new \DateTimeImmutable($date);$weekday=((int)$day->format('w')+1)%7;
        $week=$anchor===null?null:intdiv((int)(new \DateTimeImmutable($anchor))->diff($day)->days,7)+1;
        $weekSql=$week===null?'NULL':(string)($week%2);
        $dayKey=['sat','sun','mon','tue','wed','thu','fri'][$weekday];
        return "CASE WHEN plan_count<>1 OR start_time IS NULL OR end_time IS NULL OR start_time NOT REGEXP '^[0-2][0-9]:[0-5][0-9]$'
                OR end_time NOT REGEXP '^[0-2][0-9]:[0-5][0-9]$' OR start_time>='24:00' OR end_time>='24:00' OR start_time>=end_time
                OR holidays IS NULL OR JSON_TYPE(holidays)<>'ARRAY' OR pattern IS NULL OR pattern NOT IN ('all','even_days','odd_days','even_weeks','odd_weeks','sat','sun','mon','tue','wed','thu','fri') THEN 'unknown'
                WHEN JSON_CONTAINS(holidays,CAST($weekday AS CHAR),'$') THEN 'off'
                WHEN pattern IN ('even_weeks','odd_weeks') AND $weekSql IS NULL THEN 'unknown'
                WHEN pattern='all' OR (pattern='even_days' AND MOD($weekday,2)=0) OR (pattern='odd_days' AND MOD($weekday,2)=1)
                    OR (pattern='even_weeks' AND $weekSql=0) OR (pattern='odd_weeks' AND $weekSql=1) OR pattern='$dayKey' THEN 'on'
                ELSE 'off' END";
    }
    /** Sweep exact half-open time intervals. Membership overlap is not resolved
     * by arbitrarily choosing one service. Unknown schedule never yields free seats. */
    private static function capacity(int $a,string $date,?string $anchor,bool $driver):string
    {
        $at="'$date'";$day=new \DateTimeImmutable($date);$weekday=((int)$day->format('w')+1)%7;
        $week=$anchor===null?null:intdiv((int)(new \DateTimeImmutable($anchor))->diff($day)->days,7)+1;
        $weekSql=$week===null?'NULL':(string)($week%2);
        $dayKey=['sat','sun','mon','tue','wed','thu','fri'][$weekday];
        $year=(int)strtr(substr(ExcelLocalization::jalali($date),0,8),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
        $base="WITH assignments AS (
            SELECT student_id,COUNT(*) n,MIN(service_id) service_id FROM service_assignment_effective_dates
            WHERE agency_id=$a AND effective_from<=$at AND (effective_to IS NULL OR effective_to>=$at) GROUP BY student_id
        ), replacements AS (
            SELECT service_id,student_id,COUNT(*) n,MIN(temporary_driver_id) driver_id,MIN(temporary_vehicle_id) vehicle_id
            FROM service_student_temporary_drivers WHERE agency_id=$a AND effective_from<=$at AND effective_to>=$at GROUP BY service_id,student_id
        ), members AS (
            SELECT sv.id service_id,sv.school_id,sv.shift,sv.driver_id original_driver,ss.student_id,
                CASE WHEN t.n=1 THEN t.driver_id ELSE sv.driver_id END driver_id,
                CASE WHEN t.n=1 THEN t.vehicle_id ELSE d.vehicle_id END vehicle_id,
                CASE WHEN ss.student_id IS NULL THEN 0
                    WHEN st.id IS NULL OR st.is_active<>1 OR COALESCE(h.n,0)<>1 OR h.service_id<>sv.id OR COALESCE(t.n,0)>1 THEN 1
                    WHEN t.n=1 AND (td.id IS NULL OR td.is_active<>1 OR td.status<>'active') THEN 1
                    WHEN COALESCE(t.n,0)=0 AND (d.id IS NULL OR d.is_active<>1 OR d.status<>'active' OR EXISTS(
                        SELECT 1 FROM service_driver_transitions tr WHERE tr.agency_id=$a AND tr.service_id=sv.id AND
                        (tr.old_last_service_date<$at AND tr.new_first_service_date>$at OR tr.new_first_service_date>$at AND tr.old_driver_id<>sv.driver_id)
                    )) THEN 1 ELSE 0 END uncertain,
                st.academic_year
            FROM services sv LEFT JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
            LEFT JOIN service_students ss ON ss.service_id=sv.id
            LEFT JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id
            LEFT JOIN assignments h ON h.student_id=ss.student_id
            LEFT JOIN replacements t ON t.student_id=ss.student_id AND t.service_id=sv.id
            LEFT JOIN drivers td ON td.id=t.driver_id AND td.agency_id=sv.agency_id
            WHERE sv.agency_id=$a AND sv.is_active=1 AND sv.status<>'cancelled'
        ), loads AS (
            SELECT vehicle_id,service_id,school_id,shift,COUNT(DISTINCT CASE WHEN uncertain=0 THEN student_id END) used_count,
                MAX(uncertain) uncertain
            FROM members WHERE vehicle_id IS NOT NULL GROUP BY vehicle_id,service_id,school_id,shift
        ), plans AS (
            SELECT l.*,j.start_time,j.end_time,j.pattern,j.holidays,
                COUNT(j.name) OVER(PARTITION BY l.vehicle_id,l.service_id) plan_count
            FROM loads l LEFT JOIN schools sc ON sc.id=l.school_id AND sc.agency_id=$a
            LEFT JOIN school_shift_plans sp ON sp.school_id=sc.id
            LEFT JOIN JSON_TABLE(CASE WHEN JSON_VALID(sp.plan_json) THEN sp.plan_json ELSE '[]' END,'$[*]' COLUMNS(
                name VARCHAR(80) PATH '$.name',start_time VARCHAR(5) PATH '$.start',end_time VARCHAR(5) PATH '$.end',
                pattern VARCHAR(24) PATH '$.pattern',holidays JSON PATH '$.holidays')) j ON BINARY j.name=BINARY l.shift
        ), slots AS (
            SELECT p.*,
            ".self::slotStateSql($date,$anchor)." slot_state FROM plans p
        ), boundaries AS (
            SELECT vehicle_id,start_time boundary,used_count delta,1 service_delta FROM slots WHERE slot_state='on'
            UNION ALL SELECT vehicle_id,end_time,-used_count,-1 FROM slots WHERE slot_state='on'
        ), steps AS (
            SELECT vehicle_id,boundary,SUM(delta) delta,SUM(service_delta) service_delta FROM boundaries GROUP BY vehicle_id,boundary
        ), running AS (
            SELECT vehicle_id,SUM(delta) OVER(PARTITION BY vehicle_id ORDER BY boundary) used_now,
                SUM(service_delta) OVER(PARTITION BY vehicle_id ORDER BY boundary) services_now FROM steps
        ), peaks AS (
            SELECT vehicle_id,MAX(used_now) peak_used,MAX(services_now) overlap_peak FROM running GROUP BY vehicle_id
        ), coverage AS (
            SELECT vehicle_id,COUNT(DISTINCT service_id) service_count,COUNT(DISTINCT CASE WHEN slot_state='unknown' OR (slot_state='on' AND uncertain=1) THEN service_id END) unknown_services
            FROM slots GROUP BY vehicle_id
        ), driver_counts AS (
            SELECT vehicle_id,COUNT(*) driver_count FROM drivers WHERE agency_id=$a AND is_active=1 GROUP BY vehicle_id
        ), fleet AS (
            SELECT v.id vehicle_id,v.plate,v.model,v.capacity,v.vehicle_type,v.make_year,v.tariff_vehicle_class,
                CASE WHEN v.make_year BETWEEN 1300 AND $year THEN $year-v.make_year END age_years,
                COALESCE(dc.driver_count,0) driver_count,COALESCE(c.service_count,0) service_count,
                COALESCE(p.peak_used,0) peak_used,COALESCE(c.unknown_services,0) unknown_services,COALESCE(p.overlap_peak,0) overlap_peak,
                CASE WHEN v.is_active<>1 THEN 'inactive' WHEN COALESCE(dc.driver_count,0)=0 THEN 'no_driver' WHEN COALESCE(c.service_count,0)=0 THEN 'no_service' ELSE 'active' END fleet_state,
                CASE WHEN v.is_active<>1 OR v.capacity<=0 THEN NULL WHEN COALESCE(c.unknown_services,0)>0 THEN NULL ELSE GREATEST(0,v.capacity-COALESCE(p.peak_used,0)) END free_capacity,
                CASE WHEN v.is_active<>1 THEN 'inactive' WHEN v.capacity<=0 THEN 'unverified' WHEN COALESCE(p.peak_used,0)>v.capacity THEN 'over_capacity'
                    WHEN COALESCE(c.unknown_services,0)>0 THEN 'unverified' WHEN COALESCE(p.overlap_peak,0)>1 THEN 'overlap'
                    WHEN COALESCE(c.service_count,0)=0 THEN 'no_service' WHEN COALESCE(p.peak_used,0)<v.capacity THEN 'free' ELSE 'full' END capacity_state
            FROM vehicles v LEFT JOIN driver_counts dc ON dc.vehicle_id=v.id LEFT JOIN coverage c ON c.vehicle_id=v.id LEFT JOIN peaks p ON p.vehicle_id=v.id WHERE v.agency_id=$a
        ) ";
        if(!$driver)return $base."SELECT f.vehicle_id id,$at as_of,f.* FROM fleet f";
        return $base."SELECT d.id,d.id driver_id,".self::name('d')." driver_name,CASE WHEN d.is_active<>1 THEN 'inactive' ELSE d.status END driver_state,
            (SELECT COUNT(*) FROM services s WHERE s.agency_id=$a AND s.is_active=1 AND s.status<>'cancelled' AND s.driver_id=d.id) driver_services,
            CASE WHEN EXISTS(SELECT 1 FROM members m WHERE m.driver_id=d.id AND m.student_id IS NOT NULL AND m.uncertain=0)
                OR EXISTS(SELECT 1 FROM services s WHERE s.agency_id=$a AND s.is_active=1 AND s.status<>'cancelled' AND s.driver_id=d.id)
                THEN 'assigned' ELSE 'unassigned' END driver_assignment,
            $at as_of,f.vehicle_id,f.plate,f.model,f.capacity,f.driver_count,f.service_count,f.peak_used,f.free_capacity,f.unknown_services,f.overlap_peak,
            COALESCE(f.capacity_state,'unverified') capacity_state,COALESCE(f.fleet_state,'no_vehicle') fleet_state
            FROM drivers d LEFT JOIN fleet f ON f.vehicle_id=d.vehicle_id WHERE d.agency_id=$a";
    }
    private static function documents(int $a,string $date,bool $expected=false):string
    {
        $type=$expected?'COALESCE(x.document_type,:expected_doc_label)':'x.document_type';
        $condition=$expected?' AND BINARY x.document_type=BINARY :expected_doc_type':'';
        return "SELECT CONCAT('doc:',d.id,':',COALESCE(x.id,0)) id,d.id driver_id,".self::name('d')." driver_name,$type document_type,x.expires_at,x.status recorded_status,
            CASE WHEN x.id IS NULL OR NULLIF(TRIM(x.document_no),'') IS NULL THEN 'missing'
                WHEN x.status='expired' THEN 'expired' WHEN x.status<>'valid' THEN 'invalid' WHEN x.expires_at IS NULL THEN 'unverified'
                WHEN x.expires_at<'$date' THEN 'expired' WHEN x.expires_at<=DATE_ADD('$date',INTERVAL 30 DAY) THEN 'expiring' ELSE 'valid' END document_state,
            DATEDIFF(x.expires_at,'$date') days_remaining
            FROM drivers d LEFT JOIN driver_documents x ON x.driver_id=d.id$condition WHERE d.agency_id=$a";
    }
    private static function vehicleDocuments(int $a,string $date):string
    {
        // Older installations retain a read-only, explicit missing-evidence
        // fallback; there is never a read-time schema creation or backfill.
        $types="SELECT CONVERT('insurance' USING utf8mb4) COLLATE utf8mb4_unicode_ci document_type UNION ALL SELECT CONVERT('inspection' USING utf8mb4) COLLATE utf8mb4_unicode_ci";
        if(!\ServiceYar\Domain\VehicleDocumentEvidence::ready(\ServiceYar\Database\Connection::get()))
            return "SELECT CONCAT(v.id,':',k.document_type) id,v.id vehicle_id,v.plate,v.model,k.document_type,
                CASE WHEN k.document_type='insurance' THEN IF(NULLIF(TRIM(v.insurance_number),'') IS NULL,0,1) END reference_present,
                CASE WHEN k.document_type='insurance' AND NULLIF(TRIM(v.insurance_number),'') IS NULL THEN 'missing' ELSE 'unverified' END document_state,
                NULL effective_from,NULL expires_at,NULL days_remaining,NULL recorded_at,NULL user_id
                FROM vehicles v CROSS JOIN ($types) k WHERE v.agency_id=$a";
        $keys="SELECT v.id vehicle_id,k.document_type FROM vehicles v CROSS JOIN ($types) k WHERE v.agency_id=$a
            UNION SELECT vehicle_id,CONVERT(document_type USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM vehicle_document_evidence WHERE agency_id=$a AND effective_from<='$date'";
        $latest="SELECT x.*,ROW_NUMBER() OVER(PARTITION BY vehicle_id,document_type ORDER BY effective_from DESC,id DESC) rn
            FROM vehicle_document_evidence x WHERE agency_id=$a AND effective_from<='$date'";
        return "SELECT CONCAT(v.id,':',k.document_type) id,v.id vehicle_id,v.plate,v.model,k.document_type,
            CASE WHEN x.id IS NOT NULL THEN 1 WHEN k.document_type='insurance' THEN IF(NULLIF(TRIM(v.insurance_number),'') IS NULL,0,1) END reference_present,
            CASE WHEN x.id IS NULL AND k.document_type='insurance' AND NULLIF(TRIM(v.insurance_number),'') IS NULL THEN 'missing'
                WHEN x.id IS NULL THEN 'unverified' WHEN x.status='expired' THEN 'expired' WHEN x.status<>'valid' THEN 'invalid'
                WHEN x.expires_at IS NULL THEN 'unverified' WHEN x.expires_at<'$date' THEN 'expired'
                WHEN x.expires_at<=DATE_ADD('$date',INTERVAL 30 DAY) THEN 'expiring' ELSE 'valid' END document_state,
            x.effective_from,x.expires_at,DATEDIFF(x.expires_at,'$date') days_remaining,x.created_at recorded_at,x.recorded_by user_id
            FROM ($keys) k JOIN vehicles v ON v.id=k.vehicle_id AND v.agency_id=$a
            LEFT JOIN ($latest) x ON x.vehicle_id=v.id AND BINARY x.document_type=BINARY k.document_type AND x.rn=1";
    }
    private static function transitions(int $a):string
    {
        return "SELECT CONCAT('change:',c.id,':',COALESCE(t.id,0)) id,c.new_driver_id driver_id,".self::name('d')." driver_name,
            COALESCE(x.old_last_service_date,t.last_old_service_date) effective_from,COALESCE(x.new_first_service_date,t.first_new_service_date) effective_to,
            c.service_id,t.target_service_id,c.old_driver_id,c.new_driver_id,t.student_id,
            CASE WHEN c.partial_transfer=1 THEN 'partial_transfer' ELSE 'driver_handover' END event_type,c.status recorded_status,c.created_at recorded_at,c.reviewed_by user_id,
            CASE WHEN c.status<>'approved' THEN 'REVIEW' WHEN x.id IS NULL AND t.id IS NULL THEN 'UNVERIFIED' ELSE 'RECORDED' END audit_state
            FROM driver_changes c LEFT JOIN service_driver_transitions x ON x.driver_change_id=c.id AND x.agency_id=c.agency_id
            LEFT JOIN driver_change_student_transfers t ON t.driver_change_id=c.id AND t.agency_id=c.agency_id
            LEFT JOIN drivers d ON d.id=c.new_driver_id AND d.agency_id=c.agency_id WHERE c.agency_id=$a";
    }
    private static function temporary(int $a):string
    {
        return "SELECT t.id,t.temporary_driver_id driver_id,".self::name('d')." driver_name,t.temporary_vehicle_id vehicle_id,v.plate,v.model,
            t.effective_from,t.effective_to,t.original_driver_id,t.service_id,t.student_id,DATEDIFF(t.effective_to,t.effective_from)+1 days_count,t.created_at recorded_at,t.recorded_by user_id
            FROM service_student_temporary_drivers t JOIN drivers d ON d.id=t.temporary_driver_id AND d.agency_id=t.agency_id
            JOIN vehicles v ON v.id=t.temporary_vehicle_id AND v.agency_id=t.agency_id WHERE t.agency_id=$a";
    }
    private static function temporarySummary(int $a,array $q,bool $finance):string
    {
        if(!isset($q['dateFrom'],$q['dateTo']))self::invalid();
        $from=$q['dateFrom'];$to=$q['dateTo'];$filters='';
        foreach(['driverId'=>'temporary_driver_id','vehicleId'=>'temporary_vehicle_id','serviceId'=>'service_id'] as $name=>$col)
            if(isset($q[$name]))$filters.=" AND t.$col=".(int)$q[$name];
        $work=$finance?"(SELECT COUNT(DISTINCT w.work_date) FROM driver_work w
            WHERE w.agency_id=$a AND w.driver_id=x.driver_id AND w.status='approved'
              AND EXISTS(SELECT 1 FROM periods p WHERE p.driver_id=w.driver_id AND p.service_id=w.service_id AND w.work_date BETWEEN p.date_start AND p.date_end))":"NULL";
        return "WITH periods AS (
            SELECT t.id,t.temporary_driver_id driver_id,t.student_id,t.service_id,t.temporary_vehicle_id vehicle_id,
                GREATEST(t.effective_from,'$from') date_start,LEAST(t.effective_to,'$to') date_end
            FROM service_student_temporary_drivers t WHERE t.agency_id=$a AND t.effective_from<='$to' AND t.effective_to>='$from' $filters
        ), ordered AS (
            SELECT p.*,MAX(date_end) OVER(PARTITION BY driver_id ORDER BY date_start,date_end,id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) prior_end FROM periods p
        ), blocks AS (
            SELECT o.*,SUM(CASE WHEN prior_end IS NULL OR DATEDIFF(date_start,prior_end)>1 THEN 1 ELSE 0 END)
                OVER(PARTITION BY driver_id ORDER BY date_start,date_end,id ROWS UNBOUNDED PRECEDING) block_no FROM ordered o
        ), merged AS (
            SELECT driver_id,block_no,MIN(date_start) date_start,MAX(date_end) date_end FROM blocks GROUP BY driver_id,block_no
        ), days AS (
            SELECT driver_id,SUM(DATEDIFF(date_end,date_start)+1) documented_days FROM merged GROUP BY driver_id
        ), metrics AS (
            SELECT driver_id,COUNT(DISTINCT student_id) student_count,COUNT(DISTINCT service_id) service_count,COUNT(DISTINCT vehicle_id) vehicle_count
            FROM periods GROUP BY driver_id
        )
        SELECT x.driver_id id,x.driver_id,".self::name('d')." driver_name,'$from' date_from,'$to' date_to,x.student_count,x.service_count,x.vehicle_count,
            y.documented_days,$work recorded_work_days FROM metrics x JOIN days y ON y.driver_id=x.driver_id JOIN drivers d ON d.id=x.driver_id AND d.agency_id=$a";
    }
    /** Export only decimal values that faithfully represent the main engine
     * output. Do not recalculate or silently round legacy fractional values. */
    private static function estimateAmount(mixed $v):?string
    {
        if(is_int($v)||is_string($v)){
            $s=(string)$v;return preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,2})?$/D',$s)?$s:null;
        }
        if(!is_float($v)||!is_finite($v)||abs($v)>999999999999999)return null;
        if(floor($v)===$v)return (string)(int)$v;
        $s=sprintf('%.2F',$v);
        return abs($v)<=1000000000000&&(float)$s===$v?$s:null;
    }
    private static function estimate(int $uid,int $a,array $q,array &$params):string
    {
        if(!isset($q['dateFrom'],$q['dateTo']))self::invalid();
        $result=OperationsService::payroll($uid,$a,['from'=>$q['dateFrom'],'to'=>$q['dateTo'],'calculationMode'=>'assignment_estimate']);
        $fields=['gross'=>'gross_earned','supervision_deduction'=>'supervision_deduction','coordination_deduction'=>'coordination_deduction','overhead_deduction'=>'overhead_deduction','insurance_deduction'=>'insurance_deduction','total_deductions'=>'total_deductions','net_earned'=>'net_earned','ordinary_paid'=>'paid','provisional_balance'=>'balance'];
        $rows=[];
        foreach($result['items'] as $r){
            if(isset($q['driverId'])&&(int)$q['driverId']!==(int)$r['id'])continue;
            if(empty($r['service_details'])&&empty($r['recorded_work_count'])&&(float)($r['paid']??0)===0.0)continue;
            $estimate=!empty($r['estimate_requires_confirmation']);
            $authorized=($r['gross_basis_type']??null)==='authorized_period_gross';
            $invalid=!empty($r['recorded_basis_review_required'])||(!$estimate&&!$authorized&&empty($r['recorded_work_count']));
            $row=['id'=>(int)$r['id'],'driver_id'=>(int)$r['id'],'driver_name'=>trim($r['first_name'].' '.$r['last_name']),
                'date_from'=>$q['dateFrom'],'date_to'=>$q['dateTo'],'calculation_state'=>$invalid?'unverified':($authorized?'authorized_basis':($estimate?'estimate':'recorded'))];
            foreach($fields as $key=>$field){
                $row[$key]=self::estimateAmount($r[$field]??null);
                if($row[$key]===null)$invalid=true;
            }
            if($invalid){
                $row['calculation_state']='unverified';
                foreach($fields as $key=>$field)if($key!=='ordinary_paid')$row[$key]=null;
            }
            $row['audit_state']=$invalid?'UNVERIFIED':'REVIEW';$rows[]=$row;
        }
        $params['estimate_payload']=json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $columns=["id BIGINT PATH '$.id'","driver_id BIGINT PATH '$.driver_id'","driver_name VARCHAR(255) PATH '$.driver_name'",
            "date_from DATE PATH '$.date_from'","date_to DATE PATH '$.date_to'","calculation_state VARCHAR(16) PATH '$.calculation_state'","audit_state VARCHAR(16) PATH '$.audit_state'"];
        foreach(array_keys($fields) as $key)$columns[]="$key DECIMAL(20,2) PATH '$.$key'";
        return "SELECT j.* FROM JSON_TABLE(:estimate_payload,'$[*]' COLUMNS(".implode(',',$columns).")) j";
    }

    private static function historicalCapacity(int $a,string $date):string
    {
        return "SELECT v.id,v.id vehicle_id,v.plate,v.model,'$date' as_of,e.id version_id,e.nominal_capacity,e.member_count,e.peak_used,e.overlap_peak,
            CASE WHEN SHA2(e.slots_json,256)=e.payload_hash AND e.roster_complete=1 AND e.unknown_members=0 THEN GREATEST(0,CAST(e.nominal_capacity AS SIGNED)-CAST(e.peak_used AS SIGNED)) END free_capacity,e.unknown_members,
            CASE WHEN e.id IS NULL OR SHA2(e.slots_json,256)<>e.payload_hash THEN 'unverified' WHEN e.peak_used>e.nominal_capacity THEN 'over_capacity'
                WHEN e.roster_complete<>1 OR e.unknown_members<>0 THEN 'unverified' WHEN e.overlap_peak>1 THEN 'overlap'
                WHEN e.overlap_peak=0 THEN 'no_service' WHEN e.peak_used=e.nominal_capacity THEN 'full' ELSE 'free' END capacity_state,
            e.created_at recorded_at,e.recorded_by user_id
            FROM vehicles v LEFT JOIN fleet_capacity_evidence e ON e.id=(SELECT MAX(x.id) FROM fleet_capacity_evidence x
                WHERE x.agency_id=v.agency_id AND x.vehicle_id=v.id AND x.service_date='$date')
            WHERE v.agency_id=$a";
    }
    private static function condition(int $a,string $date):string
    {
        return "SELECT v.id,v.id vehicle_id,v.plate,v.model,'$date' as_of,e.effective_from,e.id version_id,
            COALESCE(e.operational_state,'unknown') operational_state,COALESCE(e.regulatory_state,'unknown') regulatory_state,
            e.created_at recorded_at,e.recorded_by user_id
            FROM vehicles v LEFT JOIN fleet_condition_evidence e ON e.id=(SELECT x.id FROM fleet_condition_evidence x
                WHERE x.agency_id=v.agency_id AND x.vehicle_id=v.id AND x.effective_from<='$date' ORDER BY x.effective_from DESC,x.id DESC LIMIT 1)
            WHERE v.agency_id=$a";
    }
    public static function parentFeedbackSql(int $a,array $q):string
    {
        $range=self::range('f.service_date',$q);
        return "SELECT f.id,f.parent_report_id,f.driver_id,f.service_id,f.service_date,f.score,f.created_at,f.recorded_by,
            CASE WHEN p.id IS NOT NULL AND p.is_active=1 AND p.student_id=f.student_id
              AND i.id IS NOT NULL AND i.student_id=f.student_id AND i.service_id=f.service_id AND i.driver_id=f.driver_id
              AND i.service_state='active' AND i.effective_from<=f.service_date AND (i.effective_to IS NULL OR i.effective_to>=f.service_date)
              AND (SELECT COUNT(*) FROM school_service_identity_periods k WHERE k.agency_id=f.agency_id AND k.student_id=f.student_id AND k.effective_from<=f.service_date AND (k.effective_to IS NULL OR k.effective_to>=f.service_date))=1
              AND (SELECT COUNT(*) FROM service_assignment_effective_dates h WHERE h.agency_id=f.agency_id AND h.student_id=f.student_id AND h.effective_from<=f.service_date AND (h.effective_to IS NULL OR h.effective_to>=f.service_date))=1
              AND EXISTS(SELECT 1 FROM service_assignment_effective_dates h WHERE h.agency_id=f.agency_id AND h.student_id=f.student_id AND h.service_id=f.service_id AND h.effective_from<=f.service_date AND (h.effective_to IS NULL OR h.effective_to>=f.service_date))
              THEN 1 ELSE 0 END verified
            FROM fleet_parent_feedback_evidence f
            JOIN (SELECT MAX(id) id FROM fleet_parent_feedback_evidence WHERE agency_id=$a GROUP BY parent_report_id) latest ON latest.id=f.id
            LEFT JOIN parent_reports p ON p.id=f.parent_report_id AND p.agency_id=f.agency_id
            LEFT JOIN school_service_identity_periods i ON i.id=f.identity_id AND i.agency_id=f.agency_id
            WHERE f.agency_id=$a AND f.state='attributed' $range";
    }
    private static function performance(int $a,array $q,bool $parent):string
    {
        $range=self::range('DATE(x.created_at)',$q);
        $ready=$parent&&FleetHistoricalEvidence::ready(Connection::get());
        $parentFields=$ready?"COALESCE(MAX(f.feedback_count),0) parent_feedback_count,COALESCE(MAX(f.score_count),0) parent_score_count,MAX(f.average_score) parent_average_score,COALESCE(MAX(f.invalid_count),0) parent_unverified_count,":"NULL parent_feedback_count,NULL parent_score_count,NULL parent_average_score,NULL parent_unverified_count,";
        $parentJoin=$ready?" LEFT JOIN (SELECT driver_id,COUNT(CASE WHEN verified=1 THEN 1 END) feedback_count,
            COUNT(CASE WHEN verified=1 AND score BETWEEN 0 AND 5 THEN 1 END) score_count,
            AVG(CASE WHEN verified=1 AND score BETWEEN 0 AND 5 THEN score END) average_score,
            COUNT(CASE WHEN verified=0 THEN 1 END) invalid_count FROM (".self::parentFeedbackSql($a,$q).") f GROUP BY driver_id) f ON f.driver_id=d.id ":"";
        $bad=$ready?" OR COALESCE(MAX(f.invalid_count),0)>0":"";
        $valid=$ready?" AND COALESCE(MAX(f.score_count),0)=0":"";
        return "SELECT d.id,d.id driver_id,".self::name('d')." driver_name,
            COUNT(CASE WHEN x.score BETWEEN 0 AND 5 THEN 1 END) rating_count,
            AVG(CASE WHEN x.score BETWEEN 0 AND 5 THEN x.score END) average_score,
            COUNT(CASE WHEN x.score NOT BETWEEN 0 AND 5 THEN 1 END) invalid_rating_count,
            $parentFields
            CASE WHEN COUNT(CASE WHEN x.score NOT BETWEEN 0 AND 5 THEN 1 END)>0 $bad THEN 'REVIEW'
                WHEN COUNT(CASE WHEN x.score BETWEEN 0 AND 5 THEN 1 END)=0 $valid THEN 'UNVERIFIED' ELSE 'RECORDED' END audit_state
            FROM drivers d LEFT JOIN driver_ratings x ON x.driver_id=d.id AND x.agency_id=d.agency_id AND x.is_active=1 $range $parentJoin WHERE d.agency_id=$a GROUP BY d.id,d.first_name,d.last_name";
    }
    private static function range(string $col,array $q):string
    {
        return (isset($q['dateFrom'])?" AND $col>='{$q['dateFrom']}'":'').(isset($q['dateTo'])?" AND $col<='{$q['dateTo']}'":'');
    }
    private static function work(int $a,array $q):string
    {
        if(!isset($q['dateFrom'],$q['dateTo']))self::invalid();
        $start=new \DateTimeImmutable($q['dateFrom']);$end=new \DateTimeImmutable($q['dateTo']);$kind=$q['periodKind']??'monthly';
        if($start->diff($end)->days>3660||($kind==='daily'&&$start->diff($end)->days>366))self::invalid();
        $parts=[];$last=null;
        for($d=$start;$d<=$end;$d=$d->modify('+1 day')){
            $date=$d->format('Y-m-d');$label=strtr(ExcelLocalization::jalali($date),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
            $label=substr($label,0,match($kind){'daily'=>10,'monthly'=>7,'yearly'=>4});
            if($label!==$last){$parts[]=['from'=>$date,'label'=>$label];$last=$label;}
        }
        $case='CASE';foreach($parts as $i=>$p){$next=$parts[$i+1]['from']??$end->modify('+1 day')->format('Y-m-d');$case.=" WHEN w.work_date<'$next' THEN '{$p['label']}'";}$case.=' END';
        $filter='';foreach(['driverId'=>'w.driver_id','serviceId'=>'w.service_id','schoolId'=>'s.school_id'] as $name=>$col)if(isset($q[$name]))$filter.=" AND $col=".(int)$q[$name];
        if(isset($q['status']))$filter.=" AND w.status='{$q['status']}'";
        return "SELECT CONCAT(w.driver_id,':',$case,':',w.amount_basis,':',w.status) id,w.driver_id,".self::name('d')." driver_name,$case period,w.amount_basis,w.status recorded_status,
            COUNT(DISTINCT w.work_date) work_days,COUNT(*) work_count,SUM(w.amount) amount
            FROM driver_work w JOIN drivers d ON d.id=w.driver_id AND d.agency_id=w.agency_id LEFT JOIN services s ON s.id=w.service_id AND s.agency_id=w.agency_id
            WHERE w.agency_id=$a".self::range('w.work_date',$q).$filter." GROUP BY w.driver_id,d.first_name,d.last_name,period,w.amount_basis,w.status";
    }
    /** Approved documentary amounts, never a parallel wage calculator. */
    private static function monthlyPayroll(int $a,array $q):string
    {
        if(!isset($q['dateFrom'],$q['dateTo']))self::invalid();
        $start=new \DateTimeImmutable($q['dateFrom']);$end=new \DateTimeImmutable($q['dateTo']);
        if($start->diff($end)->days>3660)self::invalid();
        // Full Gregorian boundaries of Persian months, including the
        // partial months at the selected filter edges.
        $months=[];$lo=$start->modify('-31 days');$hi=$end->modify('+31 days');
        for($d=$lo;$d<=$hi;$d=$d->modify('+1 day')){
            $date=$d->format('Y-m-d');$label=strtr(ExcelLocalization::jalali($date),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
            $key=substr($label,0,7);$months[$key]??=[$date,$date];$months[$key][1]=$date;
        }
        $parts=[];foreach($months as $label=>[$from,$to])if($to>=$q['dateFrom']&&$from<=$q['dateTo']){
            if(!preg_match('~^[0-9]{4}/[0-9]{2}$~D',$label))self::invalid();
            $parts[]="SELECT '$label' period,'$from' month_from,'$to' month_to";
        }
        $adjust="SELECT x.document_id,x.driver_id,SUM(x.net_delta_irr) adjustment_net
            FROM financial_reconstruction_finalized_payroll_deltas x JOIN financial_reconstruction_runs r ON r.id=x.run_id AND r.agency_id=x.agency_id AND r.status='applied'
            WHERE x.agency_id=$a GROUP BY x.document_id,x.driver_id";
        $fields=['earned','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions','net_earned','salary','paid','adjustment_net'];
        $select=[];foreach($fields as $field)$select[]="CASE WHEN SUM(x.overlap_flag+x.cross_month)>0 OR COUNT(x.$field)<>COUNT(*) THEN NULL ELSE SUM(x.$field) END $field";
        $base="SELECT m.period,l.driver_id, d.first_name,d.last_name,p.date_from,p.date_to,l.earned,l.supervision_deduction,l.coordination_deduction,l.overhead_deduction,l.insurance_deduction,l.total_deductions,l.net_earned,l.salary,l.paid,
            COALESCE(adj.adjustment_net,0) adjustment_net,
            CASE WHEN p.date_from<m.month_from OR p.date_to>m.month_to OR p.date_from>p.date_to THEN 1 ELSE 0 END cross_month,
            CASE WHEN EXISTS(SELECT 1 FROM payroll_document_lines other JOIN payroll_documents op ON op.id=other.document_id AND op.agency_id=$a AND op.status='approved'
                WHERE other.driver_id=l.driver_id AND op.id<>p.id AND op.date_from<=p.date_to AND op.date_to>=p.date_from) THEN 1 ELSE 0 END overlap_flag
            FROM payroll_document_lines l JOIN payroll_documents p ON p.id=l.document_id AND p.agency_id=$a AND p.status='approved'
            JOIN drivers d ON d.id=l.driver_id AND d.agency_id=$a
            JOIN (".implode(' UNION ALL ',$parts).") m ON p.date_to BETWEEN m.month_from AND m.month_to
            LEFT JOIN ($adjust) adj ON adj.document_id=p.id AND adj.driver_id=l.driver_id WHERE 1=1".self::range('p.date_to',$q);
        return "SELECT CONCAT(x.driver_id,':',x.period) id,x.driver_id,".self::name('x')." driver_name,x.period,COUNT(*) document_count,
            CASE WHEN SUM(x.overlap_flag+x.cross_month)=0 THEN SUM(DATEDIFF(x.date_to,x.date_from)+1) END covered_days,
            SUM(x.overlap_flag) overlap_count,SUM(x.cross_month) cross_month_count,".implode(',',$select).",
            CASE WHEN SUM(x.overlap_flag)>0 THEN 'ERROR' WHEN SUM(x.cross_month)>0 OR COUNT(x.total_deductions)<>COUNT(*) OR COUNT(x.net_earned)<>COUNT(*) THEN 'UNVERIFIED' ELSE 'RECORDED' END audit_state
            FROM ($base) x GROUP BY x.driver_id,x.first_name,x.last_name,x.period";
    }

    private static function history(int $a):string
    {
        return "SELECT CONCAT('identity:',x.id) id,x.driver_id,".self::name('d')." driver_name,x.vehicle_id,v.plate,v.model,x.effective_from,x.effective_to,
            'vehicle_identity' event_type,x.service_id,x.student_id,NULL old_class,NULL new_class,NULL old_model,NULL new_model,x.created_at recorded_at,x.recorded_by user_id,
            CASE WHEN v.id IS NULL OR d.id IS NULL THEN 'UNVERIFIED' ELSE 'RECORDED' END audit_state
            FROM school_service_identity_periods x LEFT JOIN drivers d ON d.id=x.driver_id AND d.agency_id=x.agency_id
            LEFT JOIN vehicles v ON v.id=x.vehicle_id AND v.agency_id=x.agency_id WHERE x.agency_id=$a
            UNION ALL SELECT CONCAT('class:',x.id),x.driver_id,".self::name('d').",x.vehicle_id,v.plate,v.model,x.contract_effective_date,NULL,
            'vehicle_class_change',NULL,NULL,x.old_vehicle_class,x.new_vehicle_class,x.old_vehicle_model,x.new_vehicle_model,x.created_at,x.created_by,
            CASE WHEN x.contract_effective_date IS NULL THEN 'UNVERIFIED' ELSE 'RECORDED' END
            FROM vehicle_class_changes x LEFT JOIN drivers d ON d.id=x.driver_id AND d.agency_id=x.agency_id
            LEFT JOIN vehicles v ON v.id=x.vehicle_id AND v.agency_id=x.agency_id WHERE x.agency_id=$a AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(x.decision_snapshot,'$.source')),'')<>'student_distance'";
    }
    private static function dossier(int $a,int $id,bool $driver,bool $finance,bool $parent):string
    {
        $cols=['id','driver_id','vehicle_id','section','event_type','effective_from','effective_to','service_id','document_id','recorded_at','user_id','detail','amount','secondary_amount'];$parts=[];
        $add=static function(string $from,array $values)use(&$parts,$cols):void{$select=[];foreach($cols as $col)$select[]=($values[$col]??'NULL').' '.$col;$parts[]='SELECT '.implode(',',$select).' FROM '.$from;};
        $identity=$driver?"d.id=$id":"d.vehicle_id=$id";
        $add("drivers d WHERE d.agency_id=$a AND $identity",['id'=>"CONCAT('driver:',d.id)",'driver_id'=>'d.id','vehicle_id'=>'d.vehicle_id','section'=>"'identity'",'event_type'=>"'current_driver'",'recorded_at'=>'d.updated_at','detail'=>"CONCAT('وضعیت فعلی: ',d.status)"]);
        if(!$driver)$add("vehicles v WHERE v.agency_id=$a AND v.id=$id",['id'=>"CONCAT('vehicle:',v.id)",'vehicle_id'=>'v.id','section'=>"'identity'",'event_type'=>"'current_vehicle'",'recorded_at'=>'v.updated_at','detail'=>"CONCAT_WS(' | ',CONCAT('ظرفیت: ',v.capacity),CONCAT('سال ساخت: ',COALESCE(v.make_year,'—')),CONCAT('کلاس: ',COALESCE(v.tariff_vehicle_class,'—')),IF(v.is_active=1,'فعال','غیرفعال'))"]);
        $h=self::history($a);$scope=$driver?"x.driver_id=$id":"x.vehicle_id=$id";
        $add("($h) x WHERE $scope",['id'=>'x.id','driver_id'=>'x.driver_id','vehicle_id'=>'x.vehicle_id','section'=>"'history'",'event_type'=>'x.event_type','effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','service_id'=>'x.service_id','recorded_at'=>'x.recorded_at','user_id'=>'x.user_id','detail'=>"CONCAT_WS(' | ',CONCAT('دانش‌آموز: ',COALESCE(x.student_id,'—')),CONCAT('مدل ',COALESCE(x.old_model,'—'),' ← ',COALESCE(x.new_model,'—')),CONCAT('کلاس ',COALESCE(x.old_class,'—'),' ← ',COALESCE(x.new_class,'—')),x.audit_state)"]);
        $t=self::temporary($a);
        $add("($t) x WHERE ".($driver?"(x.driver_id=$id OR x.original_driver_id=$id)":"x.vehicle_id=$id"),['id'=>"CONCAT('temp:',x.id)",'driver_id'=>'x.driver_id','vehicle_id'=>'x.vehicle_id','section'=>"'history'",'event_type'=>"'temporary_driver'",'effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','service_id'=>'x.service_id','recorded_at'=>'x.recorded_at','user_id'=>'x.user_id','detail'=>"CONCAT('راننده اصلی: ',x.original_driver_id,'؛ دانش‌آموز: ',x.student_id)"]);
        if($driver){
            $tr=self::transitions($a);
            $add("($tr) x WHERE x.old_driver_id=$id OR x.new_driver_id=$id",['id'=>'x.id','driver_id'=>'x.driver_id','section'=>"'history'",'event_type'=>'x.event_type','effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','service_id'=>'x.service_id','recorded_at'=>'x.recorded_at','user_id'=>'x.user_id','detail'=>"CONCAT_WS(' | ',CONCAT('راننده ',x.old_driver_id,' ← ',x.new_driver_id),x.recorded_status,x.audit_state)"]);
            $docs=self::documents($a,self::today());
            $add("($docs) x WHERE x.driver_id=$id",['id'=>'x.id','driver_id'=>'x.driver_id','section'=>"'documents'",'event_type'=>'x.document_type','effective_to'=>'x.expires_at','detail'=>'x.document_state']);
            $add("driver_ratings x WHERE x.agency_id=$a AND x.driver_id=$id AND x.is_active=1 AND x.score BETWEEN 0 AND 5",['id'=>"CONCAT('rating:',x.id)",'driver_id'=>'x.driver_id','section'=>"'performance'",'event_type'=>"'rating'",'effective_from'=>'DATE(x.created_at)','recorded_at'=>'x.created_at','detail'=>"CONCAT('امتیاز از پنج: ',x.score)"]);
            if($parent&&FleetHistoricalEvidence::ready(Connection::get())){
                $feedback=self::parentFeedbackSql($a,[]);
                $add("($feedback) x WHERE x.driver_id=$id",['id'=>"CONCAT('parent-feedback:',x.id)",'driver_id'=>'x.driver_id','section'=>"'performance'",'event_type'=>"'parent_feedback'",'effective_from'=>'x.service_date','service_id'=>'x.service_id','recorded_at'=>'x.created_at','user_id'=>'x.recorded_by','detail'=>"CASE WHEN x.verified=0 THEN 'انتساب نیازمند بازبینی' WHEN x.score IS NULL THEN 'بازخورد بدون امتیاز صریح' ELSE CONCAT('امتیاز صریح والدین از پنج: ',x.score) END"]);
            }
            if($finance){
                $add("payroll_document_lines l JOIN payroll_documents p ON p.id=l.document_id WHERE p.agency_id=$a AND l.driver_id=$id AND p.status='approved'",['id'=>"CONCAT('payroll:',l.id)",'driver_id'=>'l.driver_id','section'=>"'finance'",'event_type'=>"'approved_payroll'",'effective_from'=>'p.date_from','effective_to'=>'p.date_to','document_id'=>'p.id','recorded_at'=>'p.created_at','user_id'=>'p.created_by','detail'=>"'حقوق مصوب / پرداخت در زمان سند'",'amount'=>'l.salary','secondary_amount'=>'l.paid']);
                $add("driver_work x WHERE x.agency_id=$a AND x.driver_id=$id",['id'=>"CONCAT('work:',x.id)",'driver_id'=>'x.driver_id','section'=>"'finance'",'event_type'=>"'recorded_work'",'effective_from'=>'x.work_date','service_id'=>'x.service_id','recorded_at'=>'x.created_at','detail'=>"CONCAT_WS(' | ',x.amount_basis,x.status)",'amount'=>'x.amount']);
                $cash=DriverPaymentEvidence::union($a);
                $add("($cash) x WHERE x.driver_id=$id",['id'=>"CONCAT('cash:',x.resource,':',x.source_id)",'driver_id'=>'x.driver_id','section'=>"'finance'",'event_type'=>'x.resource','effective_from'=>'x.cash_date','amount'=>'x.signed_amount']);
                $add("financial_reconstruction_finalized_payroll_deltas x JOIN financial_reconstruction_runs r ON r.id=x.run_id AND r.agency_id=x.agency_id AND r.status='applied' JOIN payroll_documents p ON p.id=x.document_id AND p.agency_id=x.agency_id AND p.status='approved' WHERE x.agency_id=$a AND x.driver_id=$id",['id'=>"CONCAT('delta:',x.id)",'driver_id'=>'x.driver_id','section'=>"'finance'",'event_type'=>"'payroll_adjustment'",'effective_from'=>'x.effective_from','document_id'=>'x.document_id','service_id'=>'x.service_id','amount'=>'x.net_delta_irr','secondary_amount'=>'x.gross_delta_irr','detail'=>"'تعدیل مستقل خالص / ناخالص'"]);
                $balances=DriverPaymentEvidence::reviewSql($a);
                $add("($balances) x WHERE x.id=$id",['id'=>"CONCAT('balance:',x.id)",'driver_id'=>'x.id','section'=>"'finance'",'event_type'=>"'documented_balance'",'detail'=>'x.review_state','amount'=>'x.documented_balance']);
            }
        }else{
            if(FleetHistoricalEvidence::ready(Connection::get())){
                $add("fleet_capacity_evidence x WHERE x.agency_id=$a AND x.vehicle_id=$id",['id'=>"CONCAT('capacity-evidence:',x.id)",'vehicle_id'=>'x.vehicle_id','section'=>"'history'",'event_type'=>"'historical_capacity'",'effective_from'=>'x.service_date','recorded_at'=>'x.created_at','user_id'=>'x.recorded_by','detail'=>"CONCAT_WS(' | ',CONCAT('ظرفیت اسمی مستند: ',x.nominal_capacity),CONCAT('اوج مستند: ',x.peak_used),IF(x.roster_complete=1 AND x.unknown_members=0,'فهرست تأییدشده','شواهد ناقص'))"]);
                $add("fleet_condition_evidence x WHERE x.agency_id=$a AND x.vehicle_id=$id",['id'=>"CONCAT('condition-evidence:',x.id)",'vehicle_id'=>'x.vehicle_id','section'=>"'history'",'event_type'=>"'vehicle_condition'",'effective_from'=>'x.effective_from','recorded_at'=>'x.created_at','user_id'=>'x.recorded_by','detail'=>"CONCAT_WS(' | ',x.operational_state,x.regulatory_state)"]);
            }
            $docs=self::vehicleDocuments($a,self::today());
            $add("($docs) x WHERE x.vehicle_id=$id",['id'=>'x.id','vehicle_id'=>'x.vehicle_id','section'=>"'documents'",'event_type'=>'x.document_type','effective_from'=>'x.effective_from','effective_to'=>'x.expires_at','recorded_at'=>'x.recorded_at','user_id'=>'x.user_id','detail'=>'x.document_state']);
            if(\ServiceYar\Domain\VehicleDocumentEvidence::ready(\ServiceYar\Database\Connection::get()))
                $add("vehicle_document_evidence x WHERE x.agency_id=$a AND x.vehicle_id=$id",['id'=>"CONCAT('vehicle-document:',x.id)",'vehicle_id'=>'x.vehicle_id','section'=>"'documents'",'event_type'=>'x.document_type','effective_from'=>'x.effective_from','effective_to'=>'x.expires_at','recorded_at'=>'x.created_at','user_id'=>'x.recorded_by','detail'=>'x.status']);
        }
        if($finance){
            $scope=$driver?"c.driver_id=$id":"c.vehicle_id=$id";
            $add("vehicle_class_rate_periods x JOIN vehicle_class_changes c ON c.id=x.change_id AND c.agency_id=x.agency_id WHERE x.agency_id=$a AND $scope",['id'=>"CONCAT('rate:',x.id)",'driver_id'=>'c.driver_id','vehicle_id'=>'c.vehicle_id','section'=>"'finance'",'event_type'=>'x.subject_type','effective_from'=>'x.effective_date','service_id'=>'x.service_id','recorded_at'=>'x.applied_at','user_id'=>'c.created_by','detail'=>"'نرخ اسمی ماهانه قبل / بعد، نه درآمد تحقق‌یافته'",'amount'=>'x.old_monthly_irr','secondary_amount'=>'x.new_monthly_irr']);
            $add("vehicle_class_contract_appendices x JOIN vehicle_class_changes c ON c.id=x.change_id AND c.agency_id=x.agency_id WHERE x.agency_id=$a AND $scope",['id'=>"CONCAT('appendix:',x.id)",'driver_id'=>'c.driver_id','vehicle_id'=>'c.vehicle_id','section'=>"'finance'",'event_type'=>"'contract_appendix'",'effective_from'=>'x.effective_date','document_id'=>'x.contract_id','recorded_at'=>'x.created_at','user_id'=>'c.created_by','detail'=>"CONCAT('کلاس ',COALESCE(x.old_class,'—'),' ← ',x.new_class)"]);
            $add("vehicle_class_debt_adjustments x JOIN vehicle_class_changes c ON c.id=x.change_id AND c.agency_id=x.agency_id WHERE x.agency_id=$a AND $scope",['id'=>"CONCAT('debt:',x.id)",'driver_id'=>'c.driver_id','vehicle_id'=>'c.vehicle_id','section'=>"'finance'",'event_type'=>"'receivable_adjustment'",'effective_from'=>'x.effective_date','service_id'=>'x.service_id','recorded_at'=>'x.created_at','user_id'=>'c.created_by','amount'=>'x.amount_irr','detail'=>"'اصلاح ثبت‌شده بدهی، نه درآمد تحقق‌یافته'"]);
        }
        $type=$driver?'drivers':'vehicles';
        $add("activity_logs x WHERE x.agency_id=$a AND x.entity_type='$type' AND x.entity_id=$id",['id'=>"CONCAT('audit:',x.id)",$driver?'driver_id':'vehicle_id'=>(string)$id,'section'=>"'audit'",'event_type'=>'x.action','effective_from'=>'DATE(x.created_at)','recorded_at'=>'x.created_at','user_id'=>'x.user_id']);
        return "SELECT x.*,".self::name('d')." driver_name,v.plate,v.model FROM (".implode(' UNION ALL ',$parts).") x LEFT JOIN drivers d ON d.id=x.driver_id AND d.agency_id=$a LEFT JOIN vehicles v ON v.id=x.vehicle_id AND v.agency_id=$a";
    }
    private static function invalid():never{throw new AuthException(422,'فیلتر یا ستون گزارش ناوگان معتبر نیست.','INVALID_REPORT_QUERY');}
    public static function plan(int $a,string $key,array $d,array $filter,int $uid=0):array
    {
        $raw=$filter['columns']??implode(',',$d['default']);if(!is_string($raw))self::invalid();$cols=explode(',',$raw);
        if(count(array_unique($cols))!==count($cols)||array_diff($cols,array_keys($d['columns'])))self::invalid();
        $sort=$filter['sortBy']??'id';$dir=$filter['sortDir']??'desc';
        if(!is_string($sort)||!isset($d['columns'][$sort])||!is_string($dir)||!in_array(strtolower($dir),['asc','desc'],true))self::invalid();
        $q=[];$where=[];$params=[];
        foreach($filter as $name=>$value){
            if($value===''||in_array($name,['resource','agencyId','agency_id','format','columns','sortBy','sortDir','page','limit','summaryVersion'],true))continue;
            if(!in_array($name,$d['filters'],true)||!is_scalar($value)||mb_strlen((string)$value)>100)self::invalid();$q[$name]=(string)$value;
        }
        foreach(['asOf','weekAnchor','dateFrom','dateTo'] as $name)if(isset($q[$name])&&!OperationsService::validDate($q[$name]))self::invalid();
        foreach(['driverId','vehicleId','serviceId','schoolId'] as $name)if(isset($q[$name])&&!preg_match('/^[1-9][0-9]{0,17}$/D',$q[$name]))self::invalid();
        foreach(['periodKind'=>['daily','monthly','yearly'],'driverAssignment'=>['assigned','unassigned'],'status'=>['pending','approved','rejected','cancelled','draft'],'capacityState'=>['free','full','over_capacity','overlap','unverified','no_service','inactive'],'documentState'=>['valid','invalid','missing','unverified','expired','expiring'],'operationalState'=>['operational','maintenance','out_of_service','retired','unknown'],'regulatoryState'=>['eligible','restricted','retirement_required','unknown']] as $name=>$allowed)
            if(isset($q[$name])&&!in_array($q[$name],$allowed,true))self::invalid();
        if(isset($q['dateFrom'],$q['dateTo'])&&$q['dateFrom']>$q['dateTo'])self::invalid();
        $date=$q['asOf']??self::today();$capacity=in_array($key,['fleet-capacity','driver-capacity'],true);
        if(in_array($key,['fleet-historical-capacity','fleet-condition'],true)&&$date>self::today())self::invalid();
        if($capacity&&($date<self::today()||$date>(new \DateTimeImmutable(self::today()))->modify('+366 days')->format('Y-m-d')))self::invalid();
        if(isset($q['weekAnchor'])&&($q['weekAnchor']>$date||(new \DateTimeImmutable($q['weekAnchor']))->format('w')!=='6'))self::invalid();
        $finance=!empty($d['financeAllowed']);$dossier=in_array($key,['driver-dossier','vehicle-dossier'],true);
        if($dossier&&!isset($q[$key==='driver-dossier'?'driverId':'vehicleId']))self::invalid();
        if($dossier&&isset($q['section'])&&!in_array($q['section'],$finance?['identity','history','documents','performance','finance','audit']:['identity','history','documents','performance','audit'],true))self::invalid();
        $sql=match($key){
            'fleet-historical-capacity'=>self::historicalCapacity($a,$date),'fleet-condition'=>self::condition($a,$date),
            'fleet-capacity'=>self::capacity($a,$date,$q['weekAnchor']??null,false),'driver-capacity'=>self::capacity($a,$date,$q['weekAnchor']??null,true),
            'driver-document-status'=>self::documents($a,$date,isset($q['documentType'])),'vehicle-document-status'=>self::vehicleDocuments($a,$date),
            'driver-transitions'=>self::transitions($a),'driver-temporary-activity'=>self::temporary($a),'driver-temporary-summary'=>self::temporarySummary($a,$q,$finance),'driver-performance'=>self::performance($a,$q,!empty($d['parentAllowed'])),
            'driver-work-summary'=>self::work($a,$q),'driver-payroll-estimate'=>self::estimate($uid,$a,$q,$params),'driver-payroll-monthly'=>self::monthlyPayroll($a,$q),'vehicle-history'=>self::history($a),
            'driver-dossier'=>self::dossier($a,(int)$q['driverId'],true,$finance,!empty($d['parentAllowed'])),'vehicle-dossier'=>self::dossier($a,(int)$q['vehicleId'],false,$finance,false),
            default=>throw new \LogicException('Unregistered fleet report')};
        if($key==='driver-document-status'&&isset($q['documentType'])){
            $params['expected_doc_label']=$q['documentType'];$params['expected_doc_type']=$q['documentType'];unset($q['documentType']);
        }
        if($capacity){
            $conditions=[];
            foreach(['schoolId'=>'s.school_id','serviceId'=>'s.id','shift'=>'s.shift'] as $name=>$col)if(isset($q[$name])){$conditions[]="$col=:related_$name";$params['related_'.$name]=$q[$name];}
            if(isset($q['academicYear'])){$conditions[]="EXISTS(SELECT 1 FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=$a WHERE ss.service_id=s.id AND st.academic_year=:related_academicYear)";$params['related_academicYear']=$q['academicYear'];}
            if($conditions){
                $owner=$key==='driver-capacity'?'d.id=r.driver_id':'d.vehicle_id=r.vehicle_id';
                $replacement=$key==='driver-capacity'?'tr.temporary_driver_id=r.driver_id':'tr.temporary_vehicle_id=r.vehicle_id';
                $where[]="EXISTS(SELECT 1 FROM services s LEFT JOIN drivers d ON d.id=s.driver_id AND d.agency_id=s.agency_id
                    WHERE s.agency_id=$a AND s.is_active=1 AND s.status<>'cancelled' AND ($owner OR EXISTS(
                        SELECT 1 FROM service_student_temporary_drivers tr WHERE tr.agency_id=$a AND tr.service_id=s.id AND tr.effective_from<='$date' AND tr.effective_to>='$date' AND $replacement
                    )) AND ".implode(' AND ',$conditions).")";
            }
            if($key==='fleet-capacity'&&isset($q['driverId'])){$where[]="EXISTS(SELECT 1 FROM drivers d WHERE d.agency_id=$a AND d.vehicle_id=r.vehicle_id AND d.id=:owner_driver)";$params['owner_driver']=$q['driverId'];unset($q['driverId']);}
        }
        if(!in_array($key,['driver-work-summary','driver-temporary-summary','driver-payroll-estimate'],true)&&!$dossier){
            foreach(['driverId'=>'driver_id','vehicleId'=>'vehicle_id','serviceId'=>'service_id','capacityState'=>'capacity_state','fleetState'=>'fleet_state','driverState'=>'driver_state','driverAssignment'=>'driver_assignment','vehicleClass'=>'tariff_vehicle_class','vehicleType'=>'vehicle_type','model'=>'model','makeYear'=>'make_year','documentType'=>'document_type','documentState'=>'document_state','operationalState'=>'operational_state','regulatoryState'=>'regulatory_state'] as $name=>$col){
                if(!isset($q[$name])||($capacity&&$name==='serviceId'))continue;
                if($key==='driver-transitions'&&$name==='driverId'){$where[]='(r.old_driver_id=:driver_old OR r.new_driver_id=:driver_new)';$params['driver_old']=$q[$name];$params['driver_new']=$q[$name];}
                else{$where[]="r.$col=:$name";$params[$name]=$q[$name];}
            }
        }
        if($dossier&&isset($q['section'])){$where[]='r.section=:section';$params['section']=$q['section'];}
        if(!$capacity&&!in_array($key,['driver-performance','driver-work-summary','driver-temporary-summary','driver-payroll-estimate','driver-payroll-monthly','driver-document-status','vehicle-document-status'],true)){
            if(isset($q['dateFrom'])){$where[]=$key==='vehicle-history'?'(r.event_type=\'vehicle_identity\' AND r.effective_to IS NULL OR COALESCE(r.effective_to,r.effective_from)>=:dateFrom)':'COALESCE(r.effective_to,r.effective_from)>=:dateFrom';$params['dateFrom']=$q['dateFrom'];}
            if(isset($q['dateTo'])){$where[]='r.effective_from<=:dateTo';$params['dateTo']=$q['dateTo'];}
        }
        $from=" FROM ($sql) r".($where?' WHERE '.implode(' AND ',$where):'');$labels=[];$money=[];$select=[];
        foreach($cols as $col){$labels[$col]=$d['columns'][$col]['label'];$select[]='r.'.$col;if($d['columns'][$col]['money'])$money[]=$col;}
        return ['sql'=>'SELECT r.id __report_id,'.implode(',',$select).$from.' ORDER BY r.'.$sort.' '.strtoupper($dir).',r.id DESC',
            'summarySql'=>'SELECT COUNT(*) total'.$from,'params'=>$params,'columns'=>$labels,'money'=>$money,'key'=>$key,'title'=>$d['title'],'note'=>$d['note']];
    }
}
