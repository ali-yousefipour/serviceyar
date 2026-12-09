<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\OperationsService;

final class SchoolOperationsReport
{
    private const SCHOOL=['school_id'=>'شناسه مدرسه','school_name'=>'نام فعلی مدرسه','region'=>'ناحیه فعلی'];
    private const SERVICE=['service_id'=>'شناسه سرویس','service_name'=>'عنوان فعلی سرویس'];
    private const DATES=['effective_from'=>'تاریخ اثر','effective_to'=>'پایان بازه'];
    private static function d(string $title,string $module,array $fields,array $filters,string $note,array $permissions=[],array $money=[]):array
    {
        $columns=[];foreach(['id'=>'شناسه ردیف']+$fields as $key=>$label)$columns[$key]=['label'=>$label,'sql'=>'r.'.$key,'money'=>in_array($key,$money,true)];
        return ['title'=>$title,'module'=>$module,'schoolOperations'=>true,'columns'=>$columns,'default'=>array_keys($columns),'filters'=>$filters,'note'=>$note,'additionalPermissions'=>$permissions];
    }
    public static function definitions():array
    {
        $school=self::SCHOOL;$service=self::SERVICE;$dates=self::DATES;$period=['dateFrom','dateTo'];
        $coverage=['registered_count'=>'پرونده فعال','applicant_count'=>'متقاضی ثبت‌شده فعال','assigned_count'=>'متقاضی با تخصیص یکتا به سرویس فعال','unassigned_count'=>'متقاضی بدون تخصیص فعال','conflict_count'=>'متقاضی با تخصیص متعارض','coverage_percent'=>'پوشش تخصیص متقاضیان (درصد)'];
        $note='آمار جاری پرونده‌های فعال و متقاضیان دارای وضعیت درخواست؛ تخصیص یکتا به سرویس فعال معیار پوشش تخصیص است، نه حضور واقعی یا پوشش کل جمعیت مدرسه. نبود متقاضی به معنی پوشش صددرصد نیست.';
        $svcNote='برنامه فعلی در تاریخ امروز یا آینده؛ هر عضو فقط از مدرسه خودش و شیفت مستند استفاده می‌کند. ظرفیت اسمی سرویس با ظرفیت فیزیکی خودرو یکسان نیست. تداخل زمان ثبت‌شده اثبات تداخل مسیر یا زمان سفر نیست. شواهد ناقص مانع اعلام ظرفیت آزاد است.';
        $dossier=['school_id'=>'مدرسه','service_id'=>'سرویس','section'=>'بخش پرونده','event_type'=>'عنوان مستند','effective_from'=>'از تاریخ','effective_to'=>'تا تاریخ','recorded_at'=>'زمان ثبت','user_id'=>'کاربر','status'=>'وضعیت یا اعتبار','count_value'=>'تعداد یا شاخص','amount'=>'مبلغ اول (ریال)','secondary_amount'=>'مبلغ دوم (ریال)','detail'=>'شرح و مبنای گزارش'];
        $dossierNote='پرونده ترکیبی از گزارش‌های موجود؛ بخش جاری مستقل از دوره تاریخچه است. مبالغ دو ستون در هر ردیف معنای شرح همان ردیف را دارند و قابل جمع نیستند. اطلاعات مالی فقط با مجوز مالی و سود فقط از ثبت‌های تخصیص‌یافته حسابداری. نبود مستند، صفر قطعی نیست.';
        return [
            'school-dossier'=>self::d('پرونده جامع عملیاتی و مالی مدرسه','schools',$dossier,['schoolId','section',...$period],$dossierNote,['students.view','services.view','drivers.view'],['amount','secondary_amount']),
            'service-dossier'=>self::d('پرونده جامع عملیاتی و مالی سرویس','services',$dossier,['serviceId','section',...$period],$dossierNote,['students.view','schools.view','drivers.view'],['amount','secondary_amount']),
            'school-agency-overview'=>self::d('خلاصه یکتای عملیاتی شرکت','schools',['company_name'=>'شرکت','school_count'=>'مدارس فعال','active_services'=>'سرویس فعال متمایز','driver_count'=>'رانندگان اصلی متمایز','vehicle_count'=>'خودروهای اصلی متمایز','temporary_driver_count'=>'رانندگان جایگزین مستند امروز','temporary_vehicle_count'=>'خودروهای جایگزین مستند امروز','unique_driver_count'=>'رانندگان اصلی و موقت یکتا','unique_vehicle_count'=>'خودروهای اصلی و موقت یکتا']+$coverage,['academicYear'],$note.' دارایی‌های اصلی و جایگزین در ستون‌های یکتا یک‌بار شمرده می‌شوند. فیلتر سال فقط بر آمار دانش‌آموزان اثر دارد.',['students.view','services.view','drivers.view']),
            'school-coverage'=>self::d('پوشش متقاضیان و ظرفیت مدارس','schools',$school+$coverage+['active_services'=>'سرویس فعال متمایز','exclusive_services'=>'سرویس اختصاصی','shared_services'=>'سرویس مشترک','exclusive_capacity'=>'ظرفیت اسمی سرویس اختصاصی','shared_capacity'=>'ظرفیت اسمی مشترک (غیرقابل جمع)','driver_count'=>'رانندگان اصلی متمایز','vehicle_count'=>'خودروهای اصلی متمایز','school_state'=>'وضعیت مدرسه'],['schoolId','region','schoolState','coverageState','academicYear'],$note.' ظرفیت سرویس مشترک فقط برای اطلاع است و بین مدارس قابل جمع نیست. ظرفیت‌ها اسمی‌اند؛ ظرفیت آزاد واقعی در گزارش سرویس و ناوگان.', ['students.view','services.view','drivers.view']),
            'school-capacity-status'=>self::d('ظرفیت تکمیل‌شده و آزاد مدارس','schools',$school+['as_of'=>'تاریخ برنامه','active_services'=>'سرویس‌های فعال','free_services'=>'سرویس‌های با ظرفیت آزاد','full_services'=>'سرویس‌های تکمیل ظرفیت','over_capacity_services'=>'سرویس‌های اضافه‌ظرفیت','conflict_services'=>'سرویس‌های دارای تداخل','unverified_services'=>'سرویس‌های با شواهد ناقص','exclusive_free_capacity'=>'جمع ظرفیت اسمی آزاد سرویس اختصاصی','shared_services'=>'سرویس‌های مشترک'],['schoolId','region','asOf','weekAnchor'],$svcNote.' شمارش سرویس‌ها در هر مدرسه یکتا است؛ سرویس مشترک و خودرو مشترک بین مدارس قابل جمع نیست. جمع ظرفیت آزاد فقط ظرفیت اسمی سرویس اختصاصی با شواهد کافی است، نه صندلی فیزیکی مستقل.', ['students.view','services.view','drivers.view']),
            'school-grade-shift'=>self::d('متقاضیان مدارس به تفکیک پایه و شیفت','schools',$school+['grade'=>'پایه','shift'=>'شیفت فعلی','academic_year'=>'سال ثبت‌شده']+$coverage,['schoolId','region','grade','shift','academicYear'],$note,['students.view','services.view']),
            'school-region-comparison'=>self::d('مقایسه نواحی آموزشی','schools',['region'=>'ناحیه فعلی','school_count'=>'مدارس فعال','active_services'=>'سرویس فعال متمایز','driver_count'=>'رانندگان اصلی متمایز','vehicle_count'=>'خودروهای اصلی متمایز']+$coverage,['region','academicYear'],$note.' سرویس، راننده و خودرو در هر ناحیه یکتا هستند؛ نواحی دارای دارایی مشترک قابل جمع نیستند.',['students.view','services.view','drivers.view']),
            'school-company-comparison'=>self::d('شرکت‌های خدمت‌رسان مدرسه مشترک (کاتالوگ)','schools',['catalog_school_id'=>'شناسه مدرسه مرجع','school_name'=>'مدرسه مرجع','region'=>'ناحیه مرجع','company_id'=>'شناسه شرکت','company_name'=>'شرکت','school_records'=>'مدارس متصل متمایز','active_services'=>'سرویس فعال متمایز']+$coverage,['catalogSchoolId','companyId','region','academicYear'],$note.' فقط شرکت‌هایی که کاربر مجوز دسترسی دارد؛ تطبیق مدرسه با پیوند کاتالوگ، نه نام مشابه. شمارش بین شرکت‌ها جمع نمی‌شود زیرا هویت دانش‌آموزان بین شرکت‌ها یکپارچه نیست.',['students.view','services.view']),
            'service-operations'=>self::d('آمادگی، ظرفیت و بهره‌وری سرویس‌ها','services',$service+['as_of'=>'تاریخ برنامه','status'=>'وضعیت ثبت','is_active'=>'فعال بودن','driver_id'=>'راننده اصلی فعلی','vehicle_id'=>'خودروی اصلی فعلی','school_count'=>'مدارس مرتبط','shift'=>'شیفت سرویس','nominal_capacity'=>'ظرفیت اسمی سرویس','student_count'=>'اعضای فعال یکتا','documented_members'=>'اعضای دارای شواهد معتبر','unknown_members'=>'اعضای با نقص یا تعارض','peak_used'=>'اوج استفاده مستند','free_capacity'=>'ظرفیت اسمی آزاد در اوج','utilization_percent'=>'بهره‌گیری ظرفیت اسمی (درصد)','vehicle_overload'=>'خودرو با اضافه‌ظرفیت برنامه','conflict_count'=>'سرویس‌های دارای تداخل ثبت‌شده','capacity_state'=>'وضعیت ظرفیت','operation_state'=>'آمادگی عملیاتی'],['schoolId','region','serviceId','driverId','vehicleId','shift','status','capacityState','operationState','asOf','weekAnchor'],$svcNote,['students.view','schools.view','drivers.view']),
            'service-shift-conflicts'=>self::d('تداخل برنامه ثبت‌شده سرویس‌ها','services',$service+['related_service_id'=>'سرویس دیگر','related_service_name'=>'عنوان سرویس دیگر','as_of'=>'تاریخ برنامه','driver_id'=>'راننده مشترک (در صورت وجود)','vehicle_id'=>'خودرو مشترک (در صورت وجود)','overlap_start'=>'آغاز تداخل','overlap_end'=>'پایان تداخل'],['serviceId','driverId','vehicleId','asOf','weekAnchor'],$svcNote.' هر زوج سرویس و بازه مشترک یک ردیف؛ زمان رفت‌وآمد و موقعیت مسیر بررسی نشده است.',['students.view','schools.view','drivers.view']),
            'service-activity-history'=>self::d('سوابق فعال‌سازی، توقف و عملیات سرویس','services',$service+['event_type'=>'عملیات ثبت‌شده','effective_from'=>'تاریخ ثبت (نه تاریخ اثر)','recorded_at'=>'زمان ثبت','user_id'=>'کاربر','status'=>'وضعیت صریح در عملیات'],['serviceId','eventType',...$period],'دفتر عملیات کاربران؛ فقط عملیات صریح تغییر وضعیت به عنوان وضعیت ثبت‌شده تفسیر می‌شود. ثبت یا ویرایش عمومی تاریخ اثر یا وضعیت پیشین را اثبات نمی‌کند.'),
            'service-historical-identity'=>self::d('تاریخچه مستند هویت و وضعیت سرویس','services',$service+$dates+['student_id'=>'دانش‌آموز','driver_id'=>'راننده تاریخی','vehicle_id'=>'خودروی تاریخی','service_state'=>'وضعیت مستند','event_id'=>'رویداد تغییر','recorded_at'=>'زمان ثبت','user_id'=>'کاربر'],['serviceId','driverId','vehicleId',...$period],'دوره‌های هویت ثبت‌شده؛ تخصیص فعلی به گذشته تعمیم داده نمی‌شود. گزارش انتقال و رویدادهای دانش‌آموزان برای جزئیات تکمیلی.',['students.view','drivers.view']),
            'school-service-movements'=>self::d('رویدادهای ثبت‌نام، انتقال و توقف خدمت','schools',$school+$service+$dates+['student_id'=>'دانش‌آموز','event_type'=>'نوع رویداد','status'=>'وضعیت ثبت','target_service_id'=>'سرویس مقصد مستند','target_school_id'=>'مدرسه مقصد مستند','recorded_at'=>'زمان ثبت','user_id'=>'کاربر'],['schoolId','region','serviceId','eventType',...$period],'ثبت پرونده با تقاضا یا آغاز خدمت یکی نیست؛ مدرسه ثبت‌نام تاریخی از مدرسه فعلی حدس زده نمی‌شود. مدرسه رویداد فقط از انتقال مستند؛ رویداد فاقد مدرسه مستند با شناسه خالی نمایش داده می‌شود.',['students.view','services.view']),
            'school-parent-feedback'=>self::d('گزارش والدین به تفکیک مدرسه فعلی','schools',$school+['feedback_count'=>'گزارش فعال والدین','student_count'=>'دانش‌آموز متمایز','status'=>'وضعیت ثبت گزارش','parent_score_count'=>'تعداد امتیاز صریح معتبر','parent_average_score'=>'میانگین امتیاز صریح از پنج'],['schoolId','region','status',...$period],'مدرسه فعلی دانش‌آموز است نه مدرسه تاریخی واقعه. گزارش متنی امتیاز یا شکایت تأییدشده محسوب نمی‌شود. امتیازهای صریح تنها با انتساب تاریخی معتبر و جدا از شمارش گزارش‌ها.',['students.view','messages.view']),
            'service-tariff-review'=>self::d('مسافت و مقایسه نرخ جاری با نرخ مرجع','services',$school+$service+['student_id'=>'دانش‌آموز','driver_id'=>'راننده اصلی فعلی','academic_year'=>'سال ثبت‌شده','distance_km'=>'مسافت تعرفه','vehicle_class'=>'کلاس ثبت‌شده','rate_source'=>'منشأ نرخ اعمال‌شده','applied_parent'=>'شهریه ماهانه ثبت‌شده','applied_driver'=>'مبنای ماهانه راننده ثبت‌شده','reference_parent'=>'نرخ مرجع جاری والدین','reference_driver'=>'نرخ مرجع جاری راننده','parent_difference'=>'اختلاف نرخ والدین','driver_difference'=>'اختلاف نرخ راننده','audit_state'=>'اعتبار مقایسه'],['schoolId','region','serviceId','driverId','academicYear'],'مقایسه صرفاً با نرخ‌نامه جاری و خدمت عادی، نه بازسازی نرخ تاریخی یا تشخیص تخلف؛ نرخ توافقی، خدمت ویژه، تخفیف و تغییرات تاریخی نیاز به بررسی مستند مستقل دارند. تخصیص متعارض وارد مقایسه نمی‌شود.',['finance.view','students.view','schools.view','drivers.view'],['applied_parent','applied_driver','reference_parent','reference_driver','parent_difference','driver_difference']),
            'service-financial-evidence'=>self::d('آثار مستند مالی سرویس (نرخ و تعدیلات)','services',$service+$dates+['student_id'=>'دانش‌آموز مستند','driver_id'=>'راننده مستند','run_id'=>'شناسه بازسازی','rate_source'=>'مبنای نرخ','distance_km'=>'مسافت مستند','vehicle_class'=>'کلاس تاریخی','parent_monthly_irr'=>'نرخ ماهانه والدین','driver_monthly_irr'=>'نرخ ماهانه راننده','parent_delta_irr'=>'اختلاف محاسباتی والدین','payroll_gross_irr'=>'اختلاف محاسباتی ناخالص حقوق','recorded_at'=>'زمان اعمال بازسازی'],['serviceId','driverId',...$period],'فقط ردیف بازسازی اعمال‌شده؛ انتهای بازه انحصاری است. نرخ اسمی و اختلاف محاسباتی درآمد یا سود قطعی نیست؛ نسخه‌ها و بازه‌ها قابل جمع نیستند. برای تطبیق سند مالی به FM-01/07/08/11 و صورت‌وضعیت مراجعه کنید.',['finance.view','students.view','drivers.view'],['parent_monthly_irr','driver_monthly_irr','parent_delta_irr','payroll_gross_irr']),
        ];
    }
    public static function requireSchema(PDO $p):void
    {
        $tables=['service_schools','agency_school_catalog','school_catalog','school_shift_plans','service_assignment_effective_dates','school_service_identity_periods','service_student_temporary_drivers','school_service_change_events','school_service_school_transfers','financial_reconstruction_lines','financial_reconstruction_runs'];
        $q=$p->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('.implode(',',array_fill(0,count($tables),'?')).')');$q->execute($tables);
        if((int)$q->fetchColumn()!==count($tables))throw new AuthException(503,'ساختار سوابق مدارس و سرویس‌ها کامل نیست.','SCHOOL_OPERATIONS_SCHEMA_REQUIRED');
    }
    private static function invalid():never{throw new AuthException(422,'فیلتر یا ستون گزارش مدارس و سرویس‌ها معتبر نیست.','INVALID_REPORT_QUERY');}
    private static function today():string{return (new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');}
    private static function relations(string $scope):string
    {
        return "SELECT s.agency_id,s.id service_id,sc.id school_id FROM services s JOIN schools sc ON sc.id=s.school_id AND sc.agency_id=s.agency_id WHERE s.agency_id IN ($scope)
            UNION SELECT s.agency_id,s.id,sc.id FROM services s JOIN service_schools ss ON ss.service_id=s.id JOIN schools sc ON sc.id=ss.school_id AND sc.agency_id=s.agency_id WHERE s.agency_id IN ($scope)";
    }
    private static function countFields(string $x='p'):string
    {
        return "COUNT($x.student_id) registered_count,COALESCE(SUM($x.applicant),0) applicant_count,
            COALESCE(SUM(CASE WHEN $x.applicant=1 AND $x.assignment_count=1 AND $x.valid_count=1 THEN 1 ELSE 0 END),0) assigned_count,
            COALESCE(SUM(CASE WHEN $x.applicant=1 AND $x.assignment_count=0 THEN 1 ELSE 0 END),0) unassigned_count,
            COALESCE(SUM(CASE WHEN $x.applicant=1 AND ($x.assignment_count>1 OR ($x.assignment_count=1 AND $x.valid_count<>1)) THEN 1 ELSE 0 END),0) conflict_count,
            ROUND(100*SUM(CASE WHEN $x.applicant=1 AND $x.assignment_count=1 AND $x.valid_count=1 THEN 1 ELSE 0 END)/NULLIF(SUM($x.applicant),0),2) coverage_percent";
    }
    private static function schoolBase(string $scope,array $q,array &$params):string
    {
        $year='';if(isset($q['academicYear'])){$year=' AND st.academic_year=:coverage_year';$params['coverage_year']=$q['academicYear'];}
        return "WITH relations AS (".self::relations($scope)."), membership AS (
            SELECT st.id student_id,COUNT(DISTINCT s.id) assignment_count,COUNT(DISTINCT CASE WHEN rel.school_id IS NOT NULL THEN s.id END) valid_count
            FROM students st JOIN service_students ss ON ss.student_id=st.id JOIN services s ON s.id=ss.service_id AND s.agency_id=st.agency_id AND s.is_active=1 AND s.status='active'
            LEFT JOIN relations rel ON rel.agency_id=s.agency_id AND rel.service_id=s.id AND rel.school_id=st.school_id
            WHERE st.agency_id IN ($scope) GROUP BY st.id
        ), pupils AS (
            SELECT st.id student_id,st.agency_id,st.school_id,st.grade,st.shift,st.academic_year,
                CASE WHEN st.service_status IN ('pending','prepayment','waiting','assigned') THEN 1 ELSE 0 END applicant,
                COALESCE(m.assignment_count,0) assignment_count,COALESCE(m.valid_count,0) valid_count
            FROM students st JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
            LEFT JOIN membership m ON m.student_id=st.id WHERE st.agency_id IN ($scope) AND st.is_active=1 $year
        ), school_counts AS (
            SELECT s.agency_id,s.id service_id,COUNT(DISTINCT rel.school_id) school_count FROM services s JOIN relations rel ON rel.service_id=s.id AND rel.agency_id=s.agency_id
            WHERE s.agency_id IN ($scope) AND s.is_active=1 AND s.status='active' GROUP BY s.agency_id,s.id
        ), assets AS (
            SELECT DISTINCT rel.agency_id,rel.school_id,s.id service_id,s.capacity,sc.school_count,d.id driver_id,v.id vehicle_id
            FROM relations rel JOIN services s ON s.id=rel.service_id AND s.agency_id=rel.agency_id AND s.is_active=1 AND s.status='active'
            JOIN school_counts sc ON sc.service_id=s.id AND sc.agency_id=s.agency_id
            LEFT JOIN drivers d ON d.id=s.driver_id AND d.agency_id=s.agency_id AND d.is_active=1 AND d.status='active'
            LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=s.agency_id AND v.is_active=1
        ) ";
    }
    private static function coverage(int $a,int $uid,string $key,array $q,array &$params):string
    {
        $scope=(string)$a;
        if($key==='school-company-comparison'){
            if(Authorization::isSuperAdmin($uid))$scope='SELECT id FROM agencies';
            else $scope='SELECT agency_id FROM agency_users WHERE user_id='.(int)$uid;
        }
        $base=self::schoolBase($scope,$q,$params);$counts=self::countFields();
        if($key==='school-agency-overview'){
            $today=self::today();
            return $base.", driver_assets AS (
                SELECT d.id FROM services s JOIN drivers d ON d.id=s.driver_id AND d.agency_id=$a AND d.is_active=1 AND d.status='active' WHERE s.agency_id=$a AND s.is_active=1 AND s.status='active'
                UNION SELECT d.id FROM service_student_temporary_drivers t JOIN drivers d ON d.id=t.temporary_driver_id AND d.agency_id=$a AND d.is_active=1 AND d.status='active'
                    JOIN services s ON s.id=t.service_id AND s.agency_id=$a AND s.is_active=1 AND s.status='active' WHERE t.agency_id=$a AND t.effective_from<='$today' AND t.effective_to>='$today'
            ), vehicle_assets AS (
                SELECT v.id FROM services s JOIN drivers d ON d.id=s.driver_id AND d.agency_id=$a AND d.is_active=1 AND d.status='active'
                    JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=$a AND v.is_active=1 WHERE s.agency_id=$a AND s.is_active=1 AND s.status='active'
                UNION SELECT v.id FROM service_student_temporary_drivers t JOIN vehicles v ON v.id=t.temporary_vehicle_id AND v.agency_id=$a AND v.is_active=1
                    JOIN services s ON s.id=t.service_id AND s.agency_id=$a AND s.is_active=1 AND s.status='active' WHERE t.agency_id=$a AND t.effective_from<='$today' AND t.effective_to>='$today'
            ) SELECT a.id,a.name company_name,(SELECT COUNT(*) FROM driver_assets) unique_driver_count,(SELECT COUNT(*) FROM vehicle_assets) unique_vehicle_count,
                (SELECT COUNT(*) FROM schools sc WHERE sc.agency_id=$a AND sc.is_active=1) school_count,
                (SELECT COUNT(*) FROM services s WHERE s.agency_id=$a AND s.is_active=1 AND s.status='active') active_services,
                (SELECT COUNT(DISTINCT d.id) FROM services s JOIN drivers d ON d.id=s.driver_id AND d.agency_id=$a AND d.is_active=1 AND d.status='active' WHERE s.agency_id=$a AND s.is_active=1 AND s.status='active') driver_count,
                (SELECT COUNT(DISTINCT v.id) FROM services s JOIN drivers d ON d.id=s.driver_id AND d.agency_id=$a AND d.is_active=1 AND d.status='active' JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=$a AND v.is_active=1 WHERE s.agency_id=$a AND s.is_active=1 AND s.status='active') vehicle_count,
                (SELECT COUNT(DISTINCT t.temporary_driver_id) FROM service_student_temporary_drivers t WHERE t.agency_id=$a AND t.effective_from<='$today' AND t.effective_to>='$today') temporary_driver_count,
                (SELECT COUNT(DISTINCT t.temporary_vehicle_id) FROM service_student_temporary_drivers t WHERE t.agency_id=$a AND t.effective_from<='$today' AND t.effective_to>='$today') temporary_vehicle_count,$counts
                FROM agencies a LEFT JOIN pupils p ON p.agency_id=a.id WHERE a.id=$a GROUP BY a.id,a.name";
        }
        if($key==='school-grade-shift')return $base."SELECT CONCAT(sc.id,':',COALESCE(p.grade,''),':',COALESCE(p.shift,''),':',COALESCE(p.academic_year,'')) id,
            sc.id school_id,sc.name school_name,sc.region,p.grade,p.shift,p.academic_year,$counts
            FROM pupils p JOIN schools sc ON sc.id=p.school_id AND sc.agency_id=p.agency_id WHERE sc.is_active=1
            GROUP BY sc.id,sc.name,sc.region,p.grade,p.shift,p.academic_year";
        if($key==='school-region-comparison')return $base.", regional_assets AS (
            SELECT sc.region,COUNT(DISTINCT x.service_id) active_services,COUNT(DISTINCT x.driver_id) driver_count,COUNT(DISTINCT x.vehicle_id) vehicle_count
            FROM schools sc LEFT JOIN assets x ON x.school_id=sc.id AND x.agency_id=sc.agency_id WHERE sc.agency_id=$a AND sc.is_active=1 GROUP BY sc.region
        ) SELECT CASE WHEN sc.region IS NULL THEN 'region:null' ELSE CONCAT('region:',sc.region) END id,sc.region,COUNT(DISTINCT sc.id) school_count,MAX(x.active_services) active_services,MAX(x.driver_count) driver_count,MAX(x.vehicle_count) vehicle_count,$counts
            FROM schools sc LEFT JOIN pupils p ON p.school_id=sc.id AND p.agency_id=sc.agency_id LEFT JOIN regional_assets x ON x.region<=>sc.region
            WHERE sc.agency_id=$a AND sc.is_active=1 GROUP BY sc.region";
        if($key==='school-company-comparison')return $base.", links AS (
            SELECT DISTINCT l.agency_id,l.catalog_school_id,l.linked_school_id school_id FROM agency_school_catalog l
            JOIN schools sc ON sc.id=l.linked_school_id AND sc.agency_id=l.agency_id AND sc.is_active=1 WHERE l.agency_id IN ($scope)
        ), company_assets AS (
            SELECT l.agency_id,l.catalog_school_id,COUNT(DISTINCT x.service_id) active_services FROM links l LEFT JOIN assets x ON x.agency_id=l.agency_id AND x.school_id=l.school_id GROUP BY l.agency_id,l.catalog_school_id
        ) SELECT CONCAT(c.id,':',l.agency_id) id,c.id catalog_school_id,c.name school_name,c.region,l.agency_id company_id,a.name company_name,
            COUNT(DISTINCT l.school_id) school_records,MAX(x.active_services) active_services,$counts
            FROM links l JOIN school_catalog c ON c.id=l.catalog_school_id JOIN agencies a ON a.id=l.agency_id
            LEFT JOIN pupils p ON p.agency_id=l.agency_id AND p.school_id=l.school_id LEFT JOIN company_assets x ON x.agency_id=l.agency_id AND x.catalog_school_id=l.catalog_school_id
            GROUP BY c.id,c.name,c.region,l.agency_id,a.name";
        return $base.", school_assets AS (
            SELECT school_id,COUNT(*) active_services,COUNT(CASE WHEN school_count=1 THEN 1 END) exclusive_services,COUNT(CASE WHEN school_count>1 THEN 1 END) shared_services,
            SUM(CASE WHEN school_count=1 THEN capacity ELSE 0 END) exclusive_capacity,SUM(CASE WHEN school_count>1 THEN capacity ELSE 0 END) shared_capacity,
            COUNT(DISTINCT driver_id) driver_count,COUNT(DISTINCT vehicle_id) vehicle_count FROM assets GROUP BY school_id
        ) SELECT sc.id,sc.id school_id,sc.name school_name,sc.region,$counts,
            COALESCE(MAX(x.active_services),0) active_services,COALESCE(MAX(x.exclusive_services),0) exclusive_services,COALESCE(MAX(x.shared_services),0) shared_services,
            COALESCE(MAX(x.exclusive_capacity),0) exclusive_capacity,COALESCE(MAX(x.shared_capacity),0) shared_capacity,
            COALESCE(MAX(x.driver_count),0) driver_count,COALESCE(MAX(x.vehicle_count),0) vehicle_count,IF(sc.is_active=1,'active','inactive') school_state
            FROM schools sc LEFT JOIN pupils p ON p.school_id=sc.id AND p.agency_id=sc.agency_id LEFT JOIN school_assets x ON x.school_id=sc.id
            WHERE sc.agency_id=$a GROUP BY sc.id,sc.name,sc.region,sc.is_active";
    }

    private static function serviceBase(int $a,string $date,?string $anchor):string
    {
        $at="'$date'";
        return "WITH relations AS (".self::relations((string)$a)."), assignments AS (
            SELECT student_id,COUNT(*) n,MIN(service_id) service_id FROM service_assignment_effective_dates WHERE agency_id=$a AND effective_from<=$at AND (effective_to IS NULL OR effective_to>=$at) GROUP BY student_id
        ), active_membership AS (
            SELECT ss.student_id,COUNT(DISTINCT s.id) n FROM service_students ss JOIN services s ON s.id=ss.service_id AND s.agency_id=$a AND s.is_active=1 AND s.status='active' GROUP BY ss.student_id
        ), replacements AS (
            SELECT service_id,student_id,COUNT(*) n,MIN(temporary_driver_id) driver_id,MIN(temporary_vehicle_id) vehicle_id FROM service_student_temporary_drivers
            WHERE agency_id=$a AND effective_from<=$at AND effective_to>=$at GROUP BY service_id,student_id
        ), members AS (
            SELECT s.id service_id,st.id student_id,st.school_id,
                CASE WHEN s.shift='both' THEN st.shift WHEN st.shift IS NULL OR st.shift='' OR st.shift=s.shift THEN s.shift ELSE NULL END shift,
                CASE WHEN t.n=1 THEN td.id ELSE d.id END driver_id,
                CASE WHEN t.n=1 THEN tv.id ELSE v.id END vehicle_id,
                CASE WHEN rel.school_id IS NULL OR COALESCE(h.n,0)<>1 OR h.service_id<>s.id OR COALESCE(am.n,0)<>1 OR COALESCE(t.n,0)>1
                    OR EXISTS(SELECT 1 FROM service_driver_transitions tr WHERE tr.agency_id=$a AND tr.service_id=s.id AND tr.new_first_service_date>$at AND (tr.old_last_service_date<$at OR tr.old_driver_id<>s.driver_id))
                    OR (t.n=1 AND (td.id IS NULL OR tv.id IS NULL)) OR (COALESCE(t.n,0)=0 AND (d.id IS NULL OR v.id IS NULL))
                    THEN 1 ELSE 0 END uncertain
            FROM services s JOIN service_students ss ON ss.service_id=s.id JOIN students st ON st.id=ss.student_id AND st.agency_id=s.agency_id AND st.is_active=1 AND st.service_status<>'cancelled'
            LEFT JOIN relations rel ON rel.service_id=s.id AND rel.agency_id=s.agency_id AND rel.school_id=st.school_id
            LEFT JOIN assignments h ON h.student_id=st.id LEFT JOIN active_membership am ON am.student_id=st.id LEFT JOIN replacements t ON t.student_id=st.id AND t.service_id=s.id
            LEFT JOIN drivers d ON d.id=s.driver_id AND d.agency_id=s.agency_id AND d.is_active=1 AND d.status='active'
            LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=s.agency_id AND v.is_active=1
            LEFT JOIN drivers td ON td.id=t.driver_id AND td.agency_id=s.agency_id AND td.is_active=1 AND td.status='active'
            LEFT JOIN vehicles tv ON tv.id=t.vehicle_id AND tv.agency_id=s.agency_id AND tv.is_active=1
            WHERE s.agency_id=$a AND s.is_active=1 AND s.status='active'
        ), loads AS (
            SELECT service_id,school_id,shift,driver_id,vehicle_id,COUNT(*) member_count,SUM(uncertain) uncertain_count,COUNT(CASE WHEN uncertain=0 THEN 1 END) used_count
            FROM members GROUP BY service_id,school_id,shift,driver_id,vehicle_id
        ), plans AS (
            SELECT l.*,j.start_time,j.end_time,j.pattern,j.holidays,
                COUNT(j.name) OVER(PARTITION BY l.service_id,l.school_id,l.shift,l.driver_id,l.vehicle_id) plan_count
            FROM loads l LEFT JOIN school_shift_plans sp ON sp.school_id=l.school_id
            LEFT JOIN JSON_TABLE(CASE WHEN JSON_VALID(sp.plan_json) THEN sp.plan_json ELSE '[]' END,'$[*]' COLUMNS(
                name VARCHAR(80) PATH '$.name',start_time VARCHAR(5) PATH '$.start',end_time VARCHAR(5) PATH '$.end',pattern VARCHAR(24) PATH '$.pattern',holidays JSON PATH '$.holidays')) j ON BINARY j.name=BINARY l.shift
        ), slots AS (
            SELECT p.*,".FleetReportSource::slotStateSql($date,$anchor)." slot_state FROM plans p
        ), valid_slots AS (
            SELECT DISTINCT service_id,school_id,shift,driver_id,vehicle_id,start_time,end_time,used_count FROM slots WHERE slot_state='on' AND used_count>0
        ), conflicts AS (
            SELECT DISTINCT x.service_id,y.service_id related_service_id,
                CASE WHEN x.driver_id=y.driver_id THEN x.driver_id END driver_id,CASE WHEN x.vehicle_id=y.vehicle_id THEN x.vehicle_id END vehicle_id,
                GREATEST(x.start_time,y.start_time) overlap_start,LEAST(x.end_time,y.end_time) overlap_end
            FROM valid_slots x JOIN valid_slots y ON x.service_id<y.service_id AND (x.driver_id=y.driver_id OR x.vehicle_id=y.vehicle_id)
                AND x.start_time<y.end_time AND y.start_time<x.end_time
        ), conflict_pairs AS (
            SELECT service_id,related_service_id FROM conflicts UNION SELECT related_service_id,service_id FROM conflicts
        ), conflict_counts AS (SELECT service_id,COUNT(*) conflict_count FROM conflict_pairs GROUP BY service_id),
        service_edges AS (
            SELECT service_id,start_time boundary,used_count delta FROM valid_slots UNION ALL SELECT service_id,end_time,-used_count FROM valid_slots
        ), service_steps AS (SELECT service_id,boundary,SUM(delta) delta FROM service_edges GROUP BY service_id,boundary),
        service_running AS (SELECT service_id,SUM(delta) OVER(PARTITION BY service_id ORDER BY boundary) used_now FROM service_steps),
        service_peaks AS (SELECT service_id,MAX(used_now) peak_used FROM service_running GROUP BY service_id),
        vehicle_edges AS (
            SELECT vehicle_id,start_time boundary,used_count delta FROM valid_slots UNION ALL SELECT vehicle_id,end_time,-used_count FROM valid_slots
        ), vehicle_steps AS (SELECT vehicle_id,boundary,SUM(delta) delta FROM vehicle_edges GROUP BY vehicle_id,boundary),
        vehicle_running AS (SELECT vehicle_id,SUM(delta) OVER(PARTITION BY vehicle_id ORDER BY boundary) used_now FROM vehicle_steps),
        vehicle_peaks AS (SELECT vehicle_id,MAX(used_now) peak_used FROM vehicle_running GROUP BY vehicle_id),
        overloaded AS (
            SELECT DISTINCT s.service_id FROM valid_slots s JOIN vehicle_peaks p ON p.vehicle_id=s.vehicle_id JOIN vehicles v ON v.id=p.vehicle_id AND v.agency_id=$a
            WHERE p.peak_used>v.capacity
        ), member_counts AS (
            SELECT service_id,COUNT(*) student_count,COUNT(CASE WHEN uncertain=0 THEN 1 END) documented_members,SUM(uncertain) unknown_members FROM members GROUP BY service_id
        ), unknown_slots AS (
            SELECT DISTINCT service_id FROM slots WHERE slot_state='unknown' OR uncertain_count>0
        ) ";
    }
    private static function operations(int $a,string $key,string $date,?string $anchor):string
    {
        $base=self::serviceBase($a,$date,$anchor);
        if($key==='service-shift-conflicts')return $base."SELECT CONCAT(c.service_id,':',c.related_service_id,':',COALESCE(c.driver_id,0),':',COALESCE(c.vehicle_id,0),':',c.overlap_start,':',c.overlap_end) id,
            c.service_id,s.title service_name,c.related_service_id,y.title related_service_name,'$date' as_of,c.driver_id,c.vehicle_id,c.overlap_start,c.overlap_end
            FROM conflicts c JOIN services s ON s.id=c.service_id AND s.agency_id=$a JOIN services y ON y.id=c.related_service_id AND y.agency_id=$a";
        return $base.", school_counts AS (SELECT service_id,COUNT(*) school_count FROM relations GROUP BY service_id),
        facts AS (
            SELECT s.id,s.id service_id,s.title service_name,'$date' as_of,s.status,s.is_active,s.driver_id,d.vehicle_id,
                COALESCE(sc.school_count,0) school_count,s.shift,s.capacity nominal_capacity,
                (SELECT COUNT(DISTINCT st.id) FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=s.agency_id AND st.is_active=1 AND st.service_status<>'cancelled' WHERE ss.service_id=s.id) student_count,COALESCE(m.documented_members,0) documented_members,COALESCE(m.unknown_members,0) unknown_members,
                CASE WHEN s.is_active=1 AND s.status='active' THEN COALESCE(p.peak_used,0) END peak_used,
                IF(o.service_id IS NULL,0,1) vehicle_overload,COALESCE(c.conflict_count,0) conflict_count,
                CASE WHEN s.is_active<>1 OR s.status<>'active' THEN 'inactive'
                    WHEN d.id IS NULL THEN 'no_driver' WHEN v.id IS NULL THEN 'no_vehicle' WHEN COALESCE(sc.school_count,0)=0 THEN 'missing_school'
                    WHEN COALESCE(m.student_count,0)=0 THEN 'no_students' WHEN u.service_id IS NOT NULL OR s.capacity<=0 THEN 'unverified' ELSE 'ready' END operation_state
            FROM services s LEFT JOIN drivers d ON d.id=s.driver_id AND d.agency_id=s.agency_id AND d.is_active=1 AND d.status='active'
            LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=s.agency_id AND v.is_active=1
            LEFT JOIN school_counts sc ON sc.service_id=s.id LEFT JOIN member_counts m ON m.service_id=s.id LEFT JOIN service_peaks p ON p.service_id=s.id
            LEFT JOIN overloaded o ON o.service_id=s.id LEFT JOIN conflict_counts c ON c.service_id=s.id LEFT JOIN unknown_slots u ON u.service_id=s.id
            WHERE s.agency_id=$a
        ) SELECT f.*,
            CASE WHEN operation_state='ready' AND vehicle_overload=0 AND conflict_count=0 THEN GREATEST(0,CAST(nominal_capacity AS SIGNED)-CAST(peak_used AS SIGNED)) END free_capacity,
            CASE WHEN operation_state='ready' THEN ROUND(100*peak_used/NULLIF(nominal_capacity,0),2) END utilization_percent,
            CASE WHEN operation_state='inactive' THEN 'inactive' WHEN peak_used>nominal_capacity OR vehicle_overload=1 THEN 'over_capacity'
                WHEN operation_state<>'ready' THEN 'unverified' WHEN conflict_count>0 THEN 'overlap' WHEN peak_used=nominal_capacity THEN 'full' ELSE 'free' END capacity_state
            FROM facts f";
    }
    private static function schoolCapacity(int $a,string $date,?string $anchor):string
    {
        $rel=self::relations((string)$a);$ops=self::operations($a,'service-operations',$date,$anchor);
        return "SELECT sc.id,sc.id school_id,sc.name school_name,sc.region,'$date' as_of,
            COUNT(CASE WHEN o.operation_state<>'inactive' THEN 1 END) active_services,
            COUNT(CASE WHEN o.capacity_state='free' THEN 1 END) free_services,
            COUNT(CASE WHEN o.capacity_state='full' THEN 1 END) full_services,
            COUNT(CASE WHEN o.capacity_state='over_capacity' THEN 1 END) over_capacity_services,
            COUNT(CASE WHEN o.conflict_count>0 THEN 1 END) conflict_services,
            COUNT(CASE WHEN o.capacity_state='unverified' THEN 1 END) unverified_services,
            CASE WHEN COUNT(CASE WHEN o.operation_state<>'inactive' AND o.school_count=1 AND o.free_capacity IS NULL THEN 1 END)=0
                THEN COALESCE(SUM(CASE WHEN o.school_count=1 THEN o.free_capacity END),0) END exclusive_free_capacity,
            COUNT(CASE WHEN o.operation_state<>'inactive' AND o.school_count>1 THEN 1 END) shared_services
            FROM schools sc LEFT JOIN ($rel) rel ON rel.school_id=sc.id AND rel.agency_id=sc.agency_id
            LEFT JOIN ($ops) o ON o.service_id=rel.service_id WHERE sc.agency_id=$a AND sc.is_active=1
            GROUP BY sc.id,sc.name,sc.region";
    }
    private static function serviceActivity(int $a):string
    {
        return "SELECT l.id,s.id service_id,s.title service_name,l.action event_type,DATE(l.created_at) effective_from,l.created_at recorded_at,l.user_id,
            CASE l.action WHEN 'bulk_status_active' THEN 'active' WHEN 'bulk_status_inactive' THEN 'inactive' WHEN 'bulk_status_draft' THEN 'draft' END status
            FROM activity_logs l JOIN services s ON s.id=l.entity_id AND s.agency_id=l.agency_id WHERE l.agency_id=$a AND l.entity_type='services'";
    }

    private static function historical(int $a):string
    {
        return "SELECT i.id,i.service_id,s.title service_name,i.student_id,i.driver_id,i.vehicle_id,i.effective_from,i.effective_to,i.service_state,i.change_event_id event_id,i.created_at recorded_at,i.recorded_by user_id
            FROM school_service_identity_periods i JOIN services s ON s.id=i.service_id AND s.agency_id=i.agency_id WHERE i.agency_id=$a";
    }
    private static function movements(int $a):string
    {
        return "SELECT CONCAT('registration:',st.id) id,NULL school_id,NULL school_name,NULL region,NULL service_id,NULL service_name,st.id student_id,
            DATE(st.created_at) effective_from,NULL effective_to,'registration' event_type,'recorded' status,NULL target_service_id,NULL target_school_id,st.created_at recorded_at,NULL user_id
            FROM students st WHERE st.agency_id=$a
            UNION ALL SELECT CONCAT('event:',e.id),tr.old_school_id,sc.name,sc.region,e.service_id,s.title,e.student_id,e.effective_from,e.effective_to,e.event_type,e.status,
            COALESCE(tr.target_service_id,CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(e.payload_json,'$.targetServiceId')) REGEXP '^[1-9][0-9]{0,17}$' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload_json,'$.targetServiceId')) AS UNSIGNED) END),tr.new_school_id,e.created_at,e.recorded_by
            FROM school_service_change_events e JOIN services s ON s.id=e.service_id AND s.agency_id=e.agency_id
            LEFT JOIN school_service_school_transfers tr ON tr.event_id=e.id AND tr.agency_id=e.agency_id
            LEFT JOIN schools sc ON sc.id=tr.old_school_id AND sc.agency_id=e.agency_id WHERE e.agency_id=$a";
    }
    private static function feedback(int $a,array $q):string
    {
        $range='';foreach(['dateFrom'=>'>=','dateTo'=>'<='] as $name=>$op)if(isset($q[$name]))$range.=" AND DATE(p.created_at)$op'{$q[$name]}'";
        // Reuse fleet verification predicate; score attribution uses service date,
        // report count uses record date, so these metrics are not a combined rate.
        $ready=\ServiceYar\Domain\FleetHistoricalEvidence::ready(Connection::get());
        $join=$ready?" LEFT JOIN (".FleetReportSource::parentFeedbackSql($a,[]).") f ON f.parent_report_id=p.id AND f.verified=1":"";
        $scores=$ready?'COUNT(f.score) parent_score_count,AVG(f.score) parent_average_score':'NULL parent_score_count,NULL parent_average_score';
        return "SELECT CONCAT(sc.id,':',p.status) id,sc.id school_id,sc.name school_name,sc.region,p.status,
            COUNT(*) feedback_count,COUNT(DISTINCT p.student_id) student_count,$scores
            FROM parent_reports p JOIN students st ON st.id=p.student_id AND st.agency_id=p.agency_id JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=p.agency_id
            $join WHERE p.agency_id=$a AND p.is_active=1 $range GROUP BY sc.id,sc.name,sc.region,p.status";
    }
    /** Quote each distinct standard tariff bracket once using the existing
     * canonical rate engine. Values are reference comparisons, not charges. */
    private static function tariff(int $a,array $q,array &$params):string
    {
        $p=Connection::get();$rate=\ServiceYar\Domain\TaxiOrganizationTariffs::class;
        $year=$rate::YEAR;
        $base="SELECT st.id,st.id student_id,sc.id school_id,sc.name school_name,sc.region,s.id service_id,s.title service_name,s.driver_id,st.academic_year,
            st.tariff_distance_km distance_km,st.tariff_vehicle_class vehicle_class,st.fee_source rate_source,st.monthly_fee applied_parent,st.driver_base_monthly applied_driver,
            CASE WHEN st.tariff_distance_km>0 AND st.tariff_distance_km<=200 THEN GREATEST(3,CEIL(st.tariff_distance_km)) END bracket
            FROM students st JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
            JOIN (SELECT ss.student_id,MIN(s.id) service_id FROM service_students ss JOIN services s ON s.id=ss.service_id AND s.agency_id=$a AND s.is_active=1 AND s.status='active' GROUP BY ss.student_id HAVING COUNT(*)=1) h ON h.student_id=st.id
            JOIN services s ON s.id=h.service_id AND s.agency_id=st.agency_id
            WHERE st.agency_id=$a AND st.is_active=1 AND st.service_status<>'cancelled'";
        $keys=$p->query("SELECT DISTINCT region,vehicle_class,bracket FROM ($base) x WHERE academic_year='$year' AND rate_source='taxi' AND bracket IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        $quotes=[];$cache=[];
        foreach($keys as $k){
            try{
                $district=$rate::district($k['region']);$cacheKey=$district.':'.$k['vehicle_class'].':'.$k['bracket'];
                if(!isset($cache[$cacheKey]))$cache[$cacheKey]=$rate::quote($p,$district,$k['vehicle_class'],$k['bracket']);
                $ref=$cache[$cacheKey];$quotes[]=['region'=>$k['region'],'class'=>(string)$k['vehicle_class'],'bracket'=>(int)$k['bracket'],'parent'=>$ref['parentMonthly'],'driver'=>$ref['driverMonthly']];
            }catch(AuthException $e){if($e->status!==422)throw $e;}
        }
        $params['tariff_quotes']=json_encode($quotes,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        return "SELECT x.*,j.parent reference_parent,j.driver reference_driver,
            CASE WHEN j.parent IS NOT NULL AND x.applied_parent>0 THEN x.applied_parent-j.parent END parent_difference,
            CASE WHEN j.driver IS NOT NULL AND x.applied_driver>0 THEN x.applied_driver-j.driver END driver_difference,
            CASE WHEN x.rate_source<>'taxi' THEN 'REVIEW' WHEN j.parent IS NULL OR x.applied_parent IS NULL OR x.applied_parent<=0 OR x.applied_driver IS NULL OR x.applied_driver<=0 THEN 'UNVERIFIED'
                WHEN x.applied_parent=j.parent AND x.applied_driver=j.driver THEN 'MATCHED' ELSE 'REVIEW' END audit_state
            FROM ($base) x LEFT JOIN JSON_TABLE(:tariff_quotes,'$[*]' COLUMNS(region VARCHAR(100) PATH '$.region',class VARCHAR(40) PATH '$.class',bracket INT PATH '$.bracket',parent DECIMAL(20,2) PATH '$.parent',driver DECIMAL(20,2) PATH '$.driver')) j
              ON BINARY j.region=BINARY x.region AND BINARY j.class=BINARY CAST(x.vehicle_class AS CHAR) AND j.bracket=x.bracket AND x.academic_year='$year' AND x.rate_source='taxi'";
    }

    private static function finance(int $a):string
    {
        return "SELECT l.id,l.service_id,s.title service_name,l.student_id,l.driver_id,l.run_id,l.effective_from,l.effective_to,l.rate_source,l.distance_km,l.vehicle_class,
            l.parent_monthly_irr,l.driver_monthly_irr,l.parent_delta_irr,l.payroll_gross_irr,r.applied_at recorded_at
            FROM financial_reconstruction_lines l JOIN financial_reconstruction_runs r ON r.id=l.run_id AND r.agency_id=l.agency_id AND r.status='applied'
            JOIN services s ON s.id=l.service_id AND s.agency_id=l.agency_id WHERE l.agency_id=$a";
    }
    /** Compose already authorized report projections under the common
     * repeatable-read snapshot. Keep each source independent, not additive. */
    private static function dossier(int $uid,int $a,string $key,array $q,array &$params):string
    {
        $school=$key==='school-dossier';$filterKey=$school?'schoolId':'serviceId';
        if(!isset($q[$filterKey]))self::invalid();
        $id=(int)$q[$filterKey];$table=$school?'schools':'services';
        $p=Connection::get();$check=$p->prepare("SELECT id FROM $table WHERE agency_id=? AND id=?");$check->execute([$a,$id]);
        if(!$check->fetchColumn())throw new AuthException(404,'پرونده در شرکت انتخابی یافت نشد.','NOT_FOUND');
        $permissions=Authorization::permissions($uid);$finance=in_array('finance.view',$permissions,true);$parent=in_array('messages.view',$permissions,true);
        $scope=[$filterKey=>(string)$id];$period=array_intersect_key($q,array_flip(['dateFrom','dateTo']));
        $parts=[];$seq=0;
        $fields=['id','school_id','service_id','section','event_type','effective_from','effective_to','recorded_at','user_id','status','count_value','amount','secondary_amount','detail'];
        $add=static function(string $source,array $values)use(&$parts,$fields):void{
            $select=[];foreach($fields as $f){
                $expr=$values[$f]??'NULL';
                if(in_array($f,['id','section','event_type','status','detail'],true))$expr="CAST($expr AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci";
                if(in_array($f,['amount','secondary_amount'],true))$expr="CAST($expr AS DECIMAL(30,2))";
                $select[]="$expr $f";
            }
            $parts[]='SELECT '.implode(',',$select).' FROM '.$source;
        };
        $source=static function(string $resource,array $filters,array $columns,bool $summary=false)use($uid,$a,&$params,&$seq):string{
            $plan=ReportEngine::plan($uid,$a,$resource,$filters+['columns'=>implode(',',$columns)]);
            if(isset($plan['rowTransform'])||isset($plan['rowSql']))throw new \LogicException('Dossier source must be documentary SQL');
            $sql=$summary?$plan['summarySql']:$plan['sql'];$seq++;
            $map=[];foreach($plan['params'] as $name=>$value){$new='dos'.$seq.'_'.$name;$map[$name]=$new;$params[$new]=$value;}
            $sql=preg_replace_callback('/(?<![A-Za-z0-9_]):([A-Za-z_][A-Za-z0-9_]*)/',static fn($m)=>isset($map[$m[1]])?':'.$map[$m[1]]:$m[0],$sql);
            return "($sql) x";
        };
        if($school){
            $src=$source('school-coverage',$scope,['id','school_id','school_name','registered_count','applicant_count','assigned_count','unassigned_count','conflict_count','coverage_percent','active_services']);
            $add($src,['id'=>"CONCAT('school:',x.id)",'school_id'=>'x.school_id','section'=>"'identity'",'event_type'=>"'پوشش فعلی متقاضیان'",'count_value'=>'x.applicant_count','detail'=>"CONCAT_WS(' | ',x.school_name,CONCAT('پرونده فعال: ',x.registered_count),CONCAT('تخصیص: ',x.assigned_count),CONCAT('بدون تخصیص: ',x.unassigned_count),CONCAT('تعارض: ',x.conflict_count),CONCAT('پوشش: ',COALESCE(x.coverage_percent,'—')),CONCAT('سرویس فعال: ',x.active_services))"]);
            $src=$source('school-grade-shift',$scope,['id','school_id','grade','shift','academic_year','applicant_count','assigned_count']);
            $add($src,['id'=>"CONCAT('grade:',x.id)",'school_id'=>'x.school_id','section'=>"'operations'",'event_type'=>"'پایه و شیفت فعلی'",'count_value'=>'x.applicant_count','detail'=>"CONCAT_WS(' | ',COALESCE(x.grade,'پایه نامشخص'),COALESCE(x.shift,'شیفت نامشخص'),COALESCE(x.academic_year,'سال نامشخص'),CONCAT('تخصیص یکتا: ',x.assigned_count))"]);
        }
        $src=$source('service-operations',$scope,['id','service_id','service_name','as_of','school_count','student_count','nominal_capacity','peak_used','free_capacity','operation_state','capacity_state']);
        $add($src,['id'=>"CONCAT('service:',x.id)",'school_id'=>$school?(string)$id:'NULL','service_id'=>'x.service_id','section'=>"'operations'",'event_type'=>"'برنامه جاری سرویس'",'effective_from'=>'x.as_of','status'=>'x.operation_state','count_value'=>'x.student_count','detail'=>"CONCAT_WS(' | ',x.service_name,CONCAT('مدارس مرتبط: ',x.school_count),CONCAT('ظرفیت اسمی: ',x.nominal_capacity),CONCAT('اوج: ',COALESCE(x.peak_used,'—')),CONCAT('آزاد: ',COALESCE(x.free_capacity,'—')),x.capacity_state,'آمار کل سرویس است')"]);
        $src=$source('school-service-movements',$scope+$period,['id','school_id','service_id','student_id','event_type','effective_from','effective_to','status','target_school_id','target_service_id','recorded_at','user_id']);
        $add($src,['id'=>"CONCAT('movement:',x.id)",'school_id'=>'x.school_id','service_id'=>'x.service_id','section'=>"'history'",'event_type'=>'x.event_type','effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','recorded_at'=>'x.recorded_at','user_id'=>'x.user_id','status'=>'x.status','detail'=>"CONCAT_WS(' | ',CONCAT('دانش‌آموز: ',COALESCE(x.student_id,'—')),CONCAT('سرویس مقصد: ',COALESCE(x.target_service_id,'—')),CONCAT('مدرسه مقصد: ',COALESCE(x.target_school_id,'—')))"]);
        if(!$school){
            $src=$source('service-historical-identity',$scope+$period,['id','service_id','student_id','driver_id','vehicle_id','effective_from','effective_to','service_state','recorded_at','user_id']);
            $add($src,['id'=>"CONCAT('identity:',x.id)",'service_id'=>'x.service_id','section'=>"'history'",'event_type'=>"'هویت مستند تخصیص'",'effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','recorded_at'=>'x.recorded_at','user_id'=>'x.user_id','status'=>'x.service_state','detail'=>"CONCAT_WS(' | ',CONCAT('دانش‌آموز: ',x.student_id),CONCAT('راننده: ',COALESCE(x.driver_id,'—')),CONCAT('خودرو: ',COALESCE(x.vehicle_id,'—')))"]);
            $src=$source('service-activity-history',$scope+$period,['id','service_id','event_type','effective_from','recorded_at','user_id','status']);
            $add($src,['id'=>"CONCAT('activity:',x.id)",'service_id'=>'x.service_id','section'=>"'history'",'event_type'=>'x.event_type','effective_from'=>'x.effective_from','recorded_at'=>'x.recorded_at','user_id'=>'x.user_id','status'=>'x.status','detail'=>"'تاریخ ثبت عملیات، نه تاریخ اثر'"]);
        }elseif($parent){
            $src=$source('school-parent-feedback',$scope+$period,['id','school_id','status','feedback_count','student_count','parent_score_count','parent_average_score']);
            $add($src,['id'=>"CONCAT('feedback:',x.id)",'school_id'=>'x.school_id','section'=>"'performance'",'event_type'=>"'بازخورد والدین (مدرسه فعلی)'",'status'=>'x.status','count_value'=>'x.feedback_count','detail'=>"CONCAT_WS(' | ',CONCAT('دانش‌آموزان یکتا: ',x.student_count),CONCAT('امتیاز صریح: ',COALESCE(x.parent_score_count,'—')),CONCAT('میانگین: ',COALESCE(x.parent_average_score,'—')))"]);
        }
        if($finance){
            if($school){
                $src=$source('student-balances',$scope,['id','billed','received','receivable','credit_balance'],true);
                $add($src,['id'=>"'balance:current'",'school_id'=>(string)$id,'section'=>"'finance'",'event_type'=>"'مانده حساب فعلی دانش‌آموزان'",'count_value'=>'x.total','amount'=>'x.receivable','secondary_amount'=>'x.credit_balance','detail'=>"CONCAT_WS(' | ',CONCAT('بدهی مستند: ',x.billed),CONCAT('دریافت خالص: ',x.received),'مبلغ اول: بدهکار؛ مبلغ دوم: بستانکار؛ مدرسه فعلی')"]);
            }else{
                $src=$source('service-financial-evidence',$scope+$period,['id','service_id','student_id','driver_id','effective_from','effective_to','parent_delta_irr','payroll_gross_irr','run_id','rate_source']);
                $add($src,['id'=>"CONCAT('financial:',x.id)",'service_id'=>'x.service_id','section'=>"'finance'",'event_type'=>"'اختلاف محاسباتی بازسازی'",'effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','amount'=>'x.parent_delta_irr','secondary_amount'=>'x.payroll_gross_irr','detail'=>"CONCAT_WS(' | ',CONCAT('بازسازی: ',x.run_id),CONCAT('دانش‌آموز: ',x.student_id),x.rate_source,'مبلغ اول: تغییر والدین؛ مبلغ دوم: تغییر ناخالص حقوق؛ نه پرداخت قطعی')"]);
            }
            if(count($period)===2&&\ServiceYar\Domain\ReportingEvidence::ready($p)){
                $src=$source($school?'profit-by-school':'profit-by-service',$scope+$period,['id','income','expense','profit','allocation_state','unclassified']);
                $add($src,['id'=>"'profit:documented'",$school?'school_id':'service_id'=>(string)$id,'section'=>"'finance'",'event_type'=>"'درآمد و هزینه تخصیص‌یافته مستند'",'effective_from'=>"'{$period['dateFrom']}'",'effective_to'=>"'{$period['dateTo']}'",'status'=>'x.allocation_state','amount'=>'x.income','secondary_amount'=>'x.expense','detail'=>"CONCAT_WS(' | ','مبلغ اول: درآمد؛ مبلغ دوم: هزینه',CONCAT('نتیجه ثبت‌شده: ',COALESCE(x.profit,'نامشخص')),CONCAT('طبقه‌بندی‌نشده: ',x.unclassified),'گردش تخصیص‌نیافته شرکت در گزارش اصلی مستقل است')"]);
            }else{
                $add("$table t WHERE t.agency_id=$a AND t.id=$id",['id'=>"'profit:unverified'",$school?'school_id':'service_id'=>(string)$id,'section'=>"'finance'",'event_type'=>"'سودآوری مستند'",'status'=>"'UNVERIFIED'",'detail'=>"'بازه مالی کامل و ساختار مستند تخصیص حسابداری لازم است؛ مبلغ صفر فرض نمی‌شود.'"]);
            }
        }
        return implode(' UNION ALL ',$parts);
    }
    public static function plan(int $uid,int $a,string $key,array $d,array $filter):array
    {
        $raw=$filter['columns']??implode(',',$d['default']);if(!is_string($raw))self::invalid();$cols=explode(',',$raw);
        if(count(array_unique($cols))!==count($cols)||array_diff($cols,array_keys($d['columns'])))self::invalid();
        $sort=$filter['sortBy']??'id';$dir=$filter['sortDir']??'desc';
        if(!is_string($sort)||!isset($d['columns'][$sort])||!is_string($dir)||!in_array(strtolower($dir),['asc','desc'],true))self::invalid();
        $q=[];$params=[];$where=[];
        foreach($filter as $name=>$value){
            if($value===''||in_array($name,['resource','agencyId','agency_id','format','columns','sortBy','sortDir','page','limit','summaryVersion'],true))continue;
            if(!in_array($name,$d['filters'],true)||!is_scalar($value)||mb_strlen((string)$value)>100)self::invalid();$q[$name]=(string)$value;
        }
        foreach(['asOf','weekAnchor','dateFrom','dateTo'] as $name)if(isset($q[$name])&&!OperationsService::validDate($q[$name]))self::invalid();
        foreach(['schoolId','serviceId','driverId','vehicleId','catalogSchoolId','companyId'] as $name)if(isset($q[$name])&&!preg_match('/^[1-9][0-9]{0,17}$/D',$q[$name]))self::invalid();
        if(isset($q['dateFrom'],$q['dateTo'])&&$q['dateFrom']>$q['dateTo'])self::invalid();
        $date=$q['asOf']??self::today();$operations=in_array($key,['service-operations','service-shift-conflicts','school-capacity-status'],true);
        if($operations&&($date<self::today()||$date>(new \DateTimeImmutable(self::today()))->modify('+366 days')->format('Y-m-d')))self::invalid();
        if(isset($q['weekAnchor'])&&($q['weekAnchor']>$date||(new \DateTimeImmutable($q['weekAnchor']))->format('w')!=='6'))self::invalid();
        $dossier=in_array($key,['school-dossier','service-dossier'],true);
        if($dossier&&isset($q['section'])){
            $allowed=['identity','operations','history'];
            $permissions=Authorization::permissions($uid);if(in_array('messages.view',$permissions,true))$allowed[]='performance';if(in_array('finance.view',$permissions,true))$allowed[]='finance';
            if(!in_array($q['section'],$allowed,true))self::invalid();
        }
        $sql=match($key){
            'school-dossier','service-dossier'=>self::dossier($uid,$a,$key,$q,$params),
            'school-agency-overview','school-coverage','school-grade-shift','school-region-comparison','school-company-comparison'=>self::coverage($a,$uid,$key,$q,$params),
            'service-operations','service-shift-conflicts'=>self::operations($a,$key,$date,$q['weekAnchor']??null),
            'school-capacity-status'=>self::schoolCapacity($a,$date,$q['weekAnchor']??null),'service-activity-history'=>self::serviceActivity($a),
            'service-historical-identity'=>self::historical($a),'school-service-movements'=>self::movements($a),'school-parent-feedback'=>self::feedback($a,$q),
            'service-tariff-review'=>self::tariff($a,$q,$params),'service-financial-evidence'=>self::finance($a),default=>throw new \LogicException('Unregistered school report')};
        if($key==='service-operations'&&(isset($q['schoolId'])||isset($q['region']))){
            $rel=self::relations((string)$a);$conditions=[];
            if(isset($q['schoolId'])){$conditions[]='rel.school_id=:related_school';$params['related_school']=$q['schoolId'];unset($q['schoolId']);}
            if(isset($q['region'])){$conditions[]='sc.region=:related_region';$params['related_region']=$q['region'];unset($q['region']);}
            $where[]="EXISTS(SELECT 1 FROM ($rel) rel JOIN schools sc ON sc.id=rel.school_id AND sc.agency_id=rel.agency_id WHERE rel.service_id=r.service_id AND ".implode(' AND ',$conditions).")";
        }
        if($key==='service-operations'){
            foreach(['driverId'=>'temporary_driver_id','vehicleId'=>'temporary_vehicle_id'] as $name=>$col){
                if(!isset($q[$name]))continue;
                $original=$name==='driverId'?'driver_id':'vehicle_id';
                $where[]="(r.$original=:original_$name OR EXISTS(SELECT 1 FROM service_student_temporary_drivers t WHERE t.agency_id=$a AND t.service_id=r.service_id AND t.effective_from<='$date' AND t.effective_to>='$date' AND t.$col=:temporary_$name))";
                $params['original_'.$name]=$q[$name];$params['temporary_'.$name]=$q[$name];unset($q[$name]);
            }
        }
        if($key==='school-coverage'&&isset($q['coverageState'])){
            $where[]=match($q['coverageState']){'no_service'=>'r.active_services=0','unassigned'=>'r.unassigned_count>0','conflict'=>'r.conflict_count>0','complete'=>'r.applicant_count>0 AND r.assigned_count=r.applicant_count','no_applicants'=>'r.applicant_count=0',default=>self::invalid()};
        }
        if($dossier){
            if(isset($q['section'])){$where[]='r.section=:section';$params['section']=$q['section'];}
            unset($q['schoolId'],$q['serviceId']);
        }
        foreach(['schoolId'=>'school_id','serviceId'=>'service_id','driverId'=>'driver_id','vehicleId'=>'vehicle_id','catalogSchoolId'=>'catalog_school_id','companyId'=>'company_id','region'=>'region','grade'=>'grade','shift'=>'shift','status'=>'status','schoolState'=>'school_state','operationState'=>'operation_state','capacityState'=>'capacity_state','eventType'=>'event_type'] as $name=>$col){
            if(!isset($q[$name]))continue;
            if($key==='service-shift-conflicts'&&$name==='serviceId'){$where[]='(r.service_id=:service_first OR r.related_service_id=:service_second)';$params['service_first']=$q[$name];$params['service_second']=$q[$name];}
            elseif($key==='school-service-movements'&&in_array($name,['schoolId','serviceId'],true)){$other=$name==='schoolId'?'target_school_id':'target_service_id';$where[]="(r.$col=:$name OR r.$other=:target_$name)";$params[$name]=$q[$name];$params['target_'.$name]=$q[$name];}
            else{$where[]="r.$col=:$name";$params[$name]=$q[$name];}
        }
        if($key==='service-tariff-review'&&isset($q['academicYear'])){$where[]='r.academic_year=:tariff_year';$params['tariff_year']=$q['academicYear'];}
        if(in_array($key,['service-historical-identity','service-activity-history','school-service-movements','service-financial-evidence'],true)){
            if(isset($q['dateFrom'])){$where[]=$key==='service-financial-evidence'?'r.effective_to>:dateFrom':($key==='service-historical-identity'?'(r.effective_to IS NULL OR r.effective_to>=:dateFrom)':($key==='service-activity-history'?'r.effective_from>=:dateFrom':'COALESCE(r.effective_to,r.effective_from)>=:dateFrom'));$params['dateFrom']=$q['dateFrom'];}
            if(isset($q['dateTo'])){$where[]='r.effective_from<=:dateTo';$params['dateTo']=$q['dateTo'];}
        }
        $from=" FROM ($sql) r".($where?' WHERE '.implode(' AND ',$where):'');$labels=[];$money=[];$select=[];
        foreach($cols as $col){$labels[$col]=$d['columns'][$col]['label'];$select[]='r.'.$col;if($d['columns'][$col]['money'])$money[]=$col;}
        return ['sql'=>'SELECT r.id __report_id,'.implode(',',$select).$from.' ORDER BY r.'.$sort.' '.strtoupper($dir).',r.id DESC',
            'summarySql'=>'SELECT COUNT(*) total'.$from,'params'=>$params,'columns'=>$labels,'money'=>$money,'key'=>$key,'title'=>$d['title'],'note'=>$d['note']];
    }
}
