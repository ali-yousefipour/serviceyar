<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\OperationsService;
use ServiceYar\Domain\StudentBalance;

/** Documentary student reports. Current directory data is never silently
 * substituted for a missing historical assignment, school or driver. */
final class StudentReportSource
{
    private const PERSON=['student_id'=>'شناسه دانش‌آموز','student_name'=>'نام فعلی دانش‌آموز'];
    private const DATES=['effective_from'=>'از تاریخ','effective_to'=>'تا تاریخ (شامل)'];
    private static function d(string $title,array $fields,array $filters,string $note,bool $finance=false,array $money=[]):array
    {
        $columns=[];
        foreach(['id'=>'شناسه ردیف']+$fields as $key=>$label)$columns[$key]=['label'=>$label,'sql'=>'r.'.$key,'money'=>in_array($key,$money,true)];
        return ['title'=>$title,'module'=>'students','studentSource'=>true,'requiresFinance'=>$finance,
            'columns'=>$columns,'default'=>array_keys($columns),'filters'=>$filters,'note'=>$note];
    }
    public static function definitions():array
    {
        $person=self::PERSON;$dates=self::DATES;
        $definitions=[
            'student-effective-roster'=>self::d('وضعیت مستند دانش‌آموزان در تاریخ انتخابی',$person+['as_of'=>'تاریخ اثر','service_id'=>'سرویس مستند','driver_id'=>'راننده مستند','driver_name'=>'نام فعلی راننده','school_id'=>'مدرسه مستند انتقال','school_name'=>'نام فعلی مدرسه مستند','assignment_count'=>'تعداد تخصیص در تاریخ','service_state'=>'وضعیت مستند','audit_state'=>'اعتبار شواهد'],['asOf','studentId','serviceId','driverId','schoolId','serviceState'],'هر دانش‌آموز یک ردیف؛ نبود سابقه به معنای انصراف نیست. مدرسه تاریخی فقط از انتقال مستند و راننده از دوره هویت/انتقال مستند تعیین می‌شود.'),
            'student-service-events'=>self::d('ثبت‌نام و رویدادهای خدمت دانش‌آموزان',$person+$dates+['event_type'=>'نوع رویداد','service_id'=>'سرویس مبدأ','target_service_id'=>'سرویس مقصد','status'=>'وضعیت ثبت','recorded_at'=>'زمان ثبت','user_id'=>'کاربر ثبت‌کننده'],['studentId','serviceId','eventType','dateFrom','dateTo'],'ثبت پرونده با شروع خدمت یکسان نیست؛ رویدادهای مؤثر از دفتر تغییر خدمت خوانده می‌شوند. پایان بازه تخصیص شامل است.'),
            'student-monthly-movement'=>self::d('ثبت‌نام و ریزش ماهانه دانش‌آموزان',['period'=>'ماه شمسی','registered_count'=>'پرونده ثبت‌شده','terminated_count'=>'خاتمه خدمت (افراد یکتا)','detached_count'=>'حذف تخصیص (افراد یکتا)','suspended_count'=>'توقف موقت','resumed_count'=>'بازگشت','transfer_count'=>'انتقال','event_count'=>'تعداد رویداد'],['dateFrom','dateTo'],'ثبت پرونده بر اساس زمان ثبت؛ سایر شمارش‌ها بر اساس تاریخ اثر رویداد اعمال‌شده. خاتمه و حذف تخصیص الزاماً خروج از شرکت نیست؛ شمارش دسته‌ها مستقل است و نباید جمع شود.'),
            'student-data-quality'=>self::d('کنترل نقص و ناسازگاری پرونده دانش‌آموز',$person+['school_id'=>'مدرسه فعلی','academic_year'=>'سال ثبت‌شده','missing_identity'=>'نقص اطلاعات هویتی','missing_school'=>'مدرسه نامعتبر','missing_service_history'=>'عضویت بدون تاریخ مستند','duplicate_count'=>'تعداد کد ملی همسان','audit_state'=>'نتیجه'],['studentId','schoolId','academicYear'],'فقط نشانه‌های قابل مشاهده، بدون نمایش کد ملی و بدون حذف خودکار. کد ملی تکراری نامزد بررسی است.'),
            'student-year-comparison'=>self::d('مقایسه سال‌های تحصیلی مستند',['academic_year'=>'سال تحصیلی','current_records'=>'پرونده با سال فعلی ثبت‌شده','contract_records'=>'افراد دارای پیوند قرارداد سال','invoice_records'=>'افراد دارای پیوند فاکتور سال','documented_students'=>'افراد یکتا در شواهد سال'],['academicYear'],'شواهد ثبت‌شده از پرونده و پیوند اسناد؛ سال قبل از روی تاریخ امروز یا مدرسه فعلی حدس زده نمی‌شود. این اعداد شمارش قطعی ثبت‌نام تاریخی نیستند.',true),
            'student-contract-status'=>self::d('قراردادها و فاکتورهای دانش‌آموزان',$person+['contract_id'=>'قرارداد','contract_no'=>'شماره قرارداد','contract_status'=>'وضعیت فعلی قرارداد','start_date'=>'شروع قرارداد','end_date'=>'پایان قرارداد','academic_year'=>'سال مستند قرارداد','invoice_id'=>'فاکتور مرتبط','invoice_status'=>'وضعیت فاکتور','validity'=>'اعتبار فعلی','amendment_count'=>'الحاقیه بازسازی ثبت‌شده','issue'=>'نتیجه کنترل'],['studentId','academicYear','contractState','validity','dateFrom','dateTo'],'وضعیت فعلی سند با دوره معتبر آن جداست؛ قرارداد یا فاکتور ابطال‌شده تعهد معتبر نیست. گزارش FM-08 برای کنترل الحاقیه استفاده شود.',true),
            'student-distance-history'=>self::d('تغییر مسافت و آثار مالی مستند دانش‌آموز',$person+['change_id'=>'شناسه اصلاح','run_id'=>'شناسه بازسازی','effective_from'=>'تاریخ اثر','effective_to'=>'پایان تاریخی (شامل)','recorded_at'=>'زمان ثبت','user_id'=>'کاربر ثبت‌کننده','service_id'=>'سرویس مستند','driver_id'=>'راننده مستند','old_distance'=>'مسافت قبل','new_distance'=>'مسافت بعد','parent_delta'=>'اصلاح ثبت‌شده بدهی','payroll_gross_delta'=>'تعدیل قطعی مبنای حقوق','payroll_net_delta'=>'تعدیل قطعی خالص حقوق','pending_rates'=>'نرخ‌های در انتظار اجرا','audit_state'=>'اعتبار شواهد'],['studentId','serviceId','driverId','dateFrom','dateTo','distanceMin','distanceMax'],'یک ردیف برای هر اصلاح مستند؛ آثار بدهی و حقوق مستقل‌اند. فقدان ردیف بدهی یا تعدیل قطعی حقوق به معنی صفر بودن اثر نیست. نرخ و تاریخ جاری جایگزین سابقه نمی‌شوند.',true,['parent_delta','payroll_gross_delta','payroll_net_delta']),
            'student-dossier'=>self::d('پرونده جامع عملیاتی و مالی دانش‌آموز',$person+['section'=>'بخش پرونده','event_type'=>'نوع سابقه','effective_from'=>'تاریخ اثر / ثبت','effective_to'=>'پایان بازه','recorded_at'=>'زمان ثبت','service_id'=>'سرویس','driver_id'=>'راننده','contract_id'=>'قرارداد','invoice_id'=>'فاکتور','document_id'=>'سند حسابداری','user_id'=>'کاربر','status'=>'وضعیت','detail'=>'شرح مستند','amount'=>'مبلغ منبع (ریال)','secondary_amount'=>'مبلغ دوم (ریال)','national_code'=>'کد ملی (اطلاعات فعلی)','mobile'=>'همراه (اطلاعات فعلی)','address'=>'نشانی (اطلاعات فعلی)'],['studentId','section','dateFrom','dateTo'],'شناسه دانش‌آموز الزامی است. ارقام انواع منابع مستقل‌اند و جمع کل ندارند؛ مانده از StudentBalance و وضعیت اسناد فعلی است. سوابق مالی ابطال‌شده فقط برای تاریخچه نمایش داده می‌شوند.',false,['amount','secondary_amount']),
        ];
        foreach(['contract_id','invoice_id','document_id','amount','secondary_amount'] as $field)
            $definitions['student-dossier']['columns'][$field]['permission']='finance.view';
        foreach(['national_code','mobile','address'] as $field){
            $definitions['student-dossier']['columns'][$field]['permission']='students.manage';
            $definitions['student-dossier']['default']=array_values(array_diff($definitions['student-dossier']['default'],[$field]));
        }
        return $definitions;
    }

    public static function requireSchema(PDO $pdo):void
    {
        $tables=['service_assignment_effective_dates','school_service_identity_periods','service_student_temporary_drivers','service_driver_transitions','school_service_change_events','school_service_school_transfers','student_contract_invoices','student_service_debt_invoices','student_discounts','student_discount_financial_effects','financial_reconstruction_lines','financial_reconstruction_contract_amendments','financial_reconstruction_runs','school_service_change_adjustments','vehicle_class_rate_periods','vehicle_class_changes','service_assignment_date_audit','contract_revisions','vehicle_class_debt_adjustments','driver_change_student_transfers','student_discount_audit_logs','financial_reconstruction_student_debt_adjustments','financial_reconstruction_finalized_payroll_deltas'];
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('.implode(',',array_fill(0,count($tables),'?')).')');
        $q->execute($tables);if((int)$q->fetchColumn()!==count($tables))throw new AuthException(503,'ساختار سوابق دانش‌آموز کامل نیست.','STUDENT_REPORT_SCHEMA_REQUIRED');
    }

    /** Current-directory flags, separate from dated evidence. */
    public static function currentAssignmentSql():string
    {
        $all="(SELECT COUNT(*) FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=students.agency_id WHERE ss.student_id=students.id)";
        $active="EXISTS(SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=students.agency_id WHERE ss.student_id=students.id AND sv.is_active=1 AND sv.status<>'cancelled')";
        return "(CASE WHEN $all>1 THEN 'overlap' WHEN $all=0 THEN 'unassigned' WHEN $active THEN 'assigned' ELSE 'inactive_service' END)";
    }
    public static function currentContractSql():string
    {
        $base="c.agency_id=students.agency_id AND c.party_type='student' AND c.party_id=students.id";
        $today="DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE)";
        return "(CASE WHEN EXISTS(SELECT 1 FROM contracts c WHERE $base AND c.status='active' AND c.start_date<=$today AND c.end_date>=$today) THEN 'valid'
            WHEN NOT EXISTS(SELECT 1 FROM contracts c WHERE $base) THEN 'missing'
            WHEN EXISTS(SELECT 1 FROM contracts c WHERE $base AND c.status='active' AND (c.start_date IS NULL OR c.end_date IS NULL OR c.start_date>c.end_date)) THEN 'unverified' ELSE 'invalid' END)";
    }
    public static function currentInvoiceSql():string
    {
        $base="i.agency_id=students.agency_id AND i.party_type='student' AND i.party_id=students.id";
        $year=StudentBalance::invoiceYearSql('i');$current=StudentBalance::yearSql('students.academic_year');
        $linkedValid="NOT EXISTS(SELECT 1 FROM student_contract_invoices cm LEFT JOIN contracts cc ON cc.id=cm.contract_id AND cc.agency_id=cm.agency_id AND cc.party_type='student' AND cc.party_id=cm.student_id WHERE cm.agency_id=i.agency_id AND cm.invoice_id=i.id AND (cm.student_id<>i.party_id OR cc.id IS NULL OR cc.status<>'active'))";
        return "(CASE WHEN EXISTS(SELECT 1 FROM invoices i WHERE $base AND i.status<>'cancelled' AND $year=$current AND NULLIF($current,'') IS NOT NULL AND i.amount>=0 AND $linkedValid) THEN 'valid'
            WHEN NOT EXISTS(SELECT 1 FROM invoices i WHERE $base) THEN 'missing'
            WHEN EXISTS(SELECT 1 FROM invoices i WHERE $base AND i.status<>'cancelled' AND ($year IS NULL OR NULLIF($current,'') IS NULL)) THEN 'unverified' ELSE 'invalid' END)";
    }

    private static function roster(int $a,string $date):string
    {
        // Date is validated by plan, never arbitrary SQL.
        $at="'$date'";
        $assign="SELECT student_id,COUNT(*) n,CASE WHEN COUNT(*)=1 THEN MIN(service_id) END service_id FROM service_assignment_effective_dates
            WHERE agency_id=$a AND effective_from<=$at AND (effective_to IS NULL OR effective_to>=$at) GROUP BY student_id";
        $identity="SELECT student_id,service_id,COUNT(*) n,CASE WHEN COUNT(*)=1 THEN MIN(driver_id) END driver_id
            FROM school_service_identity_periods WHERE agency_id=$a AND effective_from<=$at AND (effective_to IS NULL OR effective_to>=$at) GROUP BY student_id,service_id";
        $temporary="SELECT student_id,service_id,COUNT(*) n,CASE WHEN COUNT(*)=1 THEN MIN(temporary_driver_id) END driver_id
            FROM service_student_temporary_drivers WHERE agency_id=$a AND effective_from<=$at AND effective_to>=$at GROUP BY student_id,service_id";
        // Full-service handovers: a documented gap is not a driver. A
        // legacy undated approved change prevents assigning a historical driver.
        $transition="SELECT service_id,COUNT(*) n,
            SUM(old_last_service_date<$at AND new_first_service_date>$at) gap_count,
            MAX(CASE WHEN new_first_service_date<=$at THEN new_first_service_date END) prior_date,
            MIN(CASE WHEN old_last_service_date>=$at THEN old_last_service_date END) next_date
            FROM service_driver_transitions WHERE agency_id=$a GROUP BY service_id";
        $lastEvent="SELECT e.student_id,e.event_type FROM school_service_change_events e
            WHERE e.agency_id=$a AND e.student_id IS NOT NULL AND e.status='applied' AND e.effective_from<=$at
            AND e.event_type IN ('terminate','detach','suspend','resume','transfer','school_transfer')
            AND NOT EXISTS(SELECT 1 FROM school_service_change_events e2 WHERE e2.agency_id=e.agency_id AND e2.student_id=e.student_id AND e2.status='applied'
                AND e2.event_type IN ('terminate','detach','suspend','resume','transfer','school_transfer') AND e2.effective_from<=$at
                AND (e2.effective_from>e.effective_from OR (e2.effective_from=e.effective_from AND e2.id>e.id)))";
        $school="(SELECT CASE WHEN x.first_new_service_date<=$at THEN x.new_school_id WHEN x.last_old_service_date>=$at THEN x.old_school_id END
            FROM school_service_school_transfers x WHERE x.agency_id=$a AND x.student_id=s.id AND h.n=1
            AND ((x.first_new_service_date<=$at AND x.target_service_id=h.service_id) OR (x.last_old_service_date>=$at AND x.source_service_id=h.service_id))
            ORDER BY CASE WHEN x.first_new_service_date<=$at THEN 0 ELSE 1 END,
                CASE WHEN x.first_new_service_date<=$at THEN x.first_new_service_date END DESC,x.first_new_service_date ASC,x.id ASC LIMIT 1)";
        $base="SELECT s.id,s.id student_id,CONCAT_WS(' ',s.first_name,s.last_name) student_name,$at as_of,
            h.service_id,COALESCE(h.n,0) assignment_count,$school school_id,
            CASE WHEN h.n<>1 OR h.n IS NULL THEN NULL WHEN COALESCE(t.n,0)>1 OR COALESCE(i.n,0)>1 THEN NULL
                WHEN t.n=1 THEN t.driver_id
                WHEN EXISTS(SELECT 1 FROM driver_changes dc WHERE dc.agency_id=$a AND dc.service_id=h.service_id AND dc.status='approved' AND dc.partial_transfer=0
                    AND NOT EXISTS(SELECT 1 FROM service_driver_transitions dt WHERE dt.agency_id=dc.agency_id AND dt.driver_change_id=dc.id)) THEN NULL
                WHEN COALESCE(tr.gap_count,0)>0 THEN NULL
                WHEN tr.prior_date IS NOT NULL AND tr.next_date IS NOT NULL AND
                    (SELECT CASE WHEN COUNT(*)=1 THEN MIN(new_driver_id) END FROM service_driver_transitions z WHERE z.agency_id=$a AND z.service_id=h.service_id AND z.new_first_service_date=tr.prior_date)
                    <>(SELECT CASE WHEN COUNT(*)=1 THEN MIN(old_driver_id) END FROM service_driver_transitions z WHERE z.agency_id=$a AND z.service_id=h.service_id AND z.old_last_service_date=tr.next_date) THEN NULL
                WHEN tr.prior_date IS NOT NULL THEN (SELECT CASE WHEN COUNT(*)=1 THEN MIN(new_driver_id) END FROM service_driver_transitions z WHERE z.agency_id=$a AND z.service_id=h.service_id AND z.new_first_service_date=tr.prior_date)
                WHEN tr.next_date IS NOT NULL THEN (SELECT CASE WHEN COUNT(*)=1 THEN MIN(old_driver_id) END FROM service_driver_transitions z WHERE z.agency_id=$a AND z.service_id=h.service_id AND z.old_last_service_date=tr.next_date)
                WHEN i.n=1 THEN i.driver_id END driver_id,
            CASE WHEN h.n>1 THEN 'overlap' WHEN h.n=1 AND COALESCE(tr.gap_count,0)>0 AND COALESCE(t.n,0)=0 THEN 'driver_gap'
                WHEN h.n=1 THEN 'assigned' WHEN e.event_type='suspend' THEN 'suspended'
                WHEN e.event_type IN ('terminate','detach') THEN 'ended' WHEN e.event_type IN ('transfer','school_transfer') THEN 'gap' ELSE 'unknown' END service_state
            FROM students s LEFT JOIN ($assign) h ON h.student_id=s.id
            LEFT JOIN ($identity) i ON i.student_id=s.id AND i.service_id=h.service_id
            LEFT JOIN ($temporary) t ON t.student_id=s.id AND t.service_id=h.service_id
            LEFT JOIN ($transition) tr ON tr.service_id=h.service_id
            LEFT JOIN ($lastEvent) e ON e.student_id=s.id WHERE s.agency_id=$a";
        return "SELECT b.*,CONCAT_WS(' ',d.first_name,d.last_name) driver_name,sc.name school_name,
            CASE WHEN b.service_state='overlap' THEN 'ERROR' WHEN b.service_state='unknown' OR (b.service_state='assigned' AND b.driver_id IS NULL) OR b.school_id IS NULL THEN 'UNVERIFIED'
                WHEN b.service_state IN ('gap','driver_gap') THEN 'REVIEW' ELSE 'RECORDED' END audit_state
            FROM ($base) b LEFT JOIN drivers d ON d.id=b.driver_id AND d.agency_id=$a LEFT JOIN schools sc ON sc.id=b.school_id AND sc.agency_id=$a";
    }

    private static function events(int $a):string
    {
        return "SELECT CONCAT('registration:',s.id) id,s.id student_id,CONCAT_WS(' ',s.first_name,s.last_name) student_name,
            DATE(s.created_at) effective_from,NULL effective_to,'registration' event_type,NULL service_id,NULL target_service_id,'recorded' status,s.created_at recorded_at,NULL user_id FROM students s WHERE s.agency_id=$a
            UNION ALL SELECT CONCAT('event:',e.id),e.student_id,CONCAT_WS(' ',s.first_name,s.last_name),e.effective_from,e.effective_to,e.event_type,e.service_id,
            CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(e.payload_json,'$.targetServiceId')) REGEXP '^[1-9][0-9]{0,18}$' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload_json,'$.targetServiceId')) AS UNSIGNED) END,
            e.status,e.created_at,e.recorded_by FROM school_service_change_events e JOIN students s ON s.id=e.student_id AND s.agency_id=e.agency_id WHERE e.agency_id=$a";
    }

    private static function quality(int $a):string
    {
        $base="SELECT s.id,s.id student_id,CONCAT_WS(' ',s.first_name,s.last_name) student_name,s.school_id,s.academic_year,
            CASE WHEN NULLIF(TRIM(s.first_name),'') IS NULL OR NULLIF(TRIM(s.last_name),'') IS NULL OR NULLIF(TRIM(s.mobile),'') IS NULL OR NULLIF(TRIM(s.national_code),'') IS NULL THEN 1 ELSE 0 END missing_identity,
            CASE WHEN sc.id IS NULL THEN 1 ELSE 0 END missing_school,
            CASE WHEN EXISTS(SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=$a WHERE ss.student_id=s.id
                AND NOT EXISTS(SELECT 1 FROM service_assignment_effective_dates h WHERE h.agency_id=$a AND h.student_id=s.id AND h.service_id=ss.service_id AND h.effective_to IS NULL)) THEN 1 ELSE 0 END missing_service_history,
            COALESCE(du.n,0) duplicate_count
            FROM students s LEFT JOIN schools sc ON sc.id=s.school_id AND sc.agency_id=s.agency_id
            LEFT JOIN (SELECT TRIM(national_code) code,COUNT(*) n FROM students WHERE agency_id=$a AND NULLIF(TRIM(national_code),'') IS NOT NULL GROUP BY TRIM(national_code) HAVING COUNT(*)>1) du ON du.code=TRIM(s.national_code)
            WHERE s.agency_id=$a";
        return "SELECT b.*,CASE WHEN missing_school=1 THEN 'ERROR' WHEN missing_identity=1 OR missing_service_history=1 THEN 'UNVERIFIED' ELSE 'REVIEW' END audit_state FROM ($base) b
            WHERE missing_identity=1 OR missing_school=1 OR missing_service_history=1 OR duplicate_count>1";
    }

    private static function years(int $a):string
    {
        $year=StudentBalance::yearSql('academic_year');
        $facts="SELECT id student_id,$year academic_year,1 current_record,0 contract_record,0 invoice_record FROM students WHERE agency_id=$a
            UNION ALL SELECT m.student_id,".StudentBalance::yearSql('m.academic_year').",0,1,1 FROM student_contract_invoices m
            JOIN students s ON s.id=m.student_id AND s.agency_id=m.agency_id
            JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id AND c.party_type='student' AND c.party_id=m.student_id
            JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=m.agency_id AND i.party_type='student' AND i.party_id=m.student_id WHERE m.agency_id=$a
            UNION ALL SELECT l.student_id,".StudentBalance::yearSql('l.academic_year').",0,0,1 FROM student_service_debt_invoices l
            JOIN students s ON s.id=l.student_id AND s.agency_id=l.agency_id JOIN invoices i ON i.id=l.invoice_id AND i.agency_id=l.agency_id AND i.party_type='student' AND i.party_id=l.student_id WHERE l.agency_id=$a";
        return "SELECT COALESCE(NULLIF(academic_year,''),'unknown') id,COALESCE(NULLIF(academic_year,''),'unknown') academic_year,
            COUNT(DISTINCT CASE WHEN current_record=1 THEN student_id END) current_records,COUNT(DISTINCT CASE WHEN contract_record=1 THEN student_id END) contract_records,
            COUNT(DISTINCT CASE WHEN invoice_record=1 THEN student_id END) invoice_records,COUNT(DISTINCT student_id) documented_students FROM ($facts) f GROUP BY COALESCE(NULLIF(academic_year,''),'unknown')";
    }

    private static function contracts(int $a):string
    {
        $today="DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE)";
        return "SELECT CONCAT('contract:',c.id) id,s.id student_id,CONCAT_WS(' ',s.first_name,s.last_name) student_name,c.id contract_id,c.contract_no,c.status contract_status,c.start_date,c.end_date,
            ".StudentBalance::yearSql('m.academic_year')." academic_year,i.id invoice_id,i.status invoice_status,
            CASE WHEN c.status='cancelled' THEN 'cancelled' WHEN c.status<>'active' THEN 'not_active' WHEN c.start_date IS NULL OR c.end_date IS NULL OR c.start_date>c.end_date THEN 'unverified'
                WHEN c.start_date>$today OR c.end_date<$today THEN 'outside_period' ELSE 'valid' END validity,
            (SELECT COUNT(*) FROM financial_reconstruction_contract_amendments x JOIN financial_reconstruction_runs r ON r.id=x.run_id AND r.agency_id=x.agency_id AND r.status='applied' WHERE x.agency_id=$a AND x.contract_id=c.id AND x.student_id=s.id) amendment_count,
            CASE WHEN i.id IS NULL THEN 'missing_invoice_link' WHEN i.status='cancelled' THEN 'cancelled_invoice' WHEN c.status<>'active' THEN 'inactive_contract' ELSE 'linked' END issue
            FROM students s JOIN contracts c ON c.agency_id=s.agency_id AND c.party_type='student' AND c.party_id=s.id
            LEFT JOIN student_contract_invoices m ON m.agency_id=s.agency_id AND m.contract_id=c.id AND m.student_id=s.id
            LEFT JOIN invoices i ON i.agency_id=s.agency_id AND i.id=m.invoice_id AND i.party_type='student' AND i.party_id=s.id WHERE s.agency_id=$a
            UNION ALL SELECT CONCAT('missing:',s.id),s.id,CONCAT_WS(' ',s.first_name,s.last_name),NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'missing',0,'no_contract'
            FROM students s WHERE s.agency_id=$a AND NOT EXISTS(SELECT 1 FROM contracts c WHERE c.agency_id=s.agency_id AND c.party_type='student' AND c.party_id=s.id)";
    }

    /** Same append-only distance history sources used by StudentDistanceChange.
     * The report does not reprice or infer an unsettled payroll delta. */
    private static function distances(int $a):string
    {
        $decision="CASE WHEN JSON_VALID(c.decision_snapshot) THEN c.decision_snapshot ELSE '{}' END";
        $json=static fn(string $path):string=>"NULLIF(JSON_UNQUOTE(JSON_EXTRACT($decision,'$path')),'null')";
        $num=static fn(string $path):string=>"CASE WHEN ".$json($path)." REGEXP '^[0-9]{1,6}([.][0-9]{1,3})?$' THEN CAST(".$json($path)." AS DECIMAL(12,3)) END";
        $legacy="SELECT change_id,student_id,SUM(amount_irr) delta,COUNT(*) n FROM vehicle_class_debt_adjustments WHERE agency_id=$a GROUP BY change_id,student_id";
        $recon="SELECT r.source_id change_id,x.student_id,SUM(x.amount_irr) delta,COUNT(*) n FROM financial_reconstruction_student_debt_adjustments x
            JOIN financial_reconstruction_runs r ON r.id=x.run_id AND r.agency_id=x.agency_id AND r.source_type='student_distance' AND r.status='applied' WHERE x.agency_id=$a GROUP BY r.source_id,x.student_id";
        $runs="SELECT source_id,CASE WHEN COUNT(*)=1 THEN MIN(id) END run_id,COUNT(*) n FROM financial_reconstruction_runs WHERE agency_id=$a AND source_type='student_distance' AND status='applied' GROUP BY source_id";
        $payroll="SELECT r.source_id change_id,x.student_id,SUM(x.gross_delta_irr) gross_delta,SUM(x.net_delta_irr) net_delta
            FROM financial_reconstruction_finalized_payroll_deltas x JOIN financial_reconstruction_runs r ON r.id=x.run_id AND r.agency_id=x.agency_id AND r.source_type='student_distance' AND r.status='applied'
            WHERE x.agency_id=$a GROUP BY r.source_id,x.student_id";
        $services="SELECT change_id,student_id,CASE WHEN COUNT(DISTINCT service_id)=1 THEN MIN(service_id) END service_id,SUM(pending) pending_rates FROM (
            SELECT p.change_id,p.subject_id student_id,p.service_id,IF(p.applied_at IS NULL,1,0) pending FROM vehicle_class_rate_periods p WHERE p.agency_id=$a AND p.subject_type IN ('student_debt','driver_pay')
            UNION ALL SELECT r.source_id,l.student_id,l.service_id,0 FROM financial_reconstruction_lines l JOIN financial_reconstruction_runs r ON r.id=l.run_id AND r.agency_id=l.agency_id AND r.source_type='student_distance' AND r.status='applied' WHERE l.agency_id=$a
            ) q GROUP BY change_id,student_id";
        $sid=$json('$.studentId');$historicalEnd=$json('$.historicalEnd');
        $base="SELECT c.id,c.id change_id,s.id student_id,CONCAT_WS(' ',s.first_name,s.last_name) student_name,c.driver_id,sv.service_id,rr.run_id,
            c.contract_effective_date effective_from,CASE WHEN $historicalEnd REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN $historicalEnd END effective_to,
            c.created_at recorded_at,c.created_by user_id,".$num('$.oldDistanceKm')." old_distance,".$num('$.input.distanceKm')." new_distance,
            CASE WHEN COALESCE(l.n,0)>0 AND COALESCE(d.n,0)>0 THEN NULL WHEN d.n>0 THEN d.delta WHEN l.n>0 THEN l.delta
                ELSE NULL END parent_delta,
            p.gross_delta payroll_gross_delta,p.net_delta payroll_net_delta,COALESCE(sv.pending_rates,0) pending_rates,
            CASE WHEN COALESCE(l.n,0)>0 AND COALESCE(d.n,0)>0 OR COALESCE(rr.n,0)>1 THEN 'ERROR'
                WHEN sv.service_id IS NULL OR ".$num('$.oldDistanceKm')." IS NULL OR ".$num('$.input.distanceKm')." IS NULL THEN 'UNVERIFIED'
                WHEN COALESCE(sv.pending_rates,0)>0 THEN 'REVIEW'
                WHEN COALESCE(l.n,0)=0 AND COALESCE(d.n,0)=0 THEN 'UNVERIFIED' ELSE 'RECORDED' END audit_state
            FROM vehicle_class_changes c JOIN students s ON s.agency_id=c.agency_id AND s.id=CASE WHEN $sid REGEXP '^[1-9][0-9]{0,17}$' THEN CAST($sid AS UNSIGNED) END
            LEFT JOIN ($legacy) l ON l.change_id=c.id AND l.student_id=s.id
            LEFT JOIN ($recon) d ON d.change_id=c.id AND d.student_id=s.id
            LEFT JOIN ($runs) rr ON rr.source_id=c.id
            LEFT JOIN ($payroll) p ON p.change_id=c.id AND p.student_id=s.id
            LEFT JOIN ($services) sv ON sv.change_id=c.id AND sv.student_id=s.id
            WHERE c.agency_id=$a AND ".$json('$.source')."='student_distance'";
        return $base;
    }

    private static function dossier(int $a,int $id,bool $finance):string
    {
        // A single, explicit projection avoids sensitive raw snapshots and
        // prevents one-to-many joins multiplying any source amounts.
        $cols=['id','student_id','section','event_type','effective_from','effective_to','recorded_at','service_id','driver_id','contract_id','invoice_id','document_id','user_id','status','detail','amount','secondary_amount'];
        $parts=[];
        $add=static function(string $from,array $values)use(&$parts,$cols):void{
            $select=[];foreach($cols as $col)$select[]=($values[$col]??'NULL').' '.$col;
            $parts[]='SELECT '.implode(',',$select).' FROM '.$from;
        };
        $scope="agency_id=$a AND student_id=$id";
        $add("students s LEFT JOIN schools sc ON sc.id=s.school_id AND sc.agency_id=s.agency_id WHERE s.agency_id=$a AND s.id=$id",[
            'id'=>"CONCAT('student:',s.id)",'student_id'=>'s.id','section'=>"'identity'",'event_type'=>"'current_profile'",'recorded_at'=>'s.updated_at','status'=>"IF(s.is_active=1,'active','inactive')",
            'detail'=>"CONCAT_WS(' | ',CONCAT('مدرسه فعلی: ',COALESCE(sc.name,'—')),CONCAT('پایه: ',COALESCE(s.grade,'—')),CONCAT('سال: ',COALESCE(s.academic_year,'—')),CONCAT('شیفت: ',COALESCE(s.shift,'—')),CONCAT('مسافت فعلی: ',COALESCE(s.tariff_distance_km,'—')))"]);
        $add("service_assignment_effective_dates x WHERE x.$scope",['id'=>"CONCAT('assignment:',x.id)",'student_id'=>'x.student_id','section'=>"'service'",'event_type'=>"'assignment'",'effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','recorded_at'=>'x.created_at','service_id'=>'x.service_id','user_id'=>'x.recorded_by','detail'=>'x.reason']);
        $add("school_service_identity_periods x WHERE x.$scope",['id'=>"CONCAT('identity:',x.id)",'student_id'=>'x.student_id','section'=>"'service'",'event_type'=>"'driver_identity'",'effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','recorded_at'=>'x.created_at','service_id'=>'x.service_id','driver_id'=>'x.driver_id','user_id'=>'x.recorded_by','status'=>'x.service_state','detail'=>"CONCAT('شناسه خودرو: ',COALESCE(x.vehicle_id,'—'))"]);
        $add("school_service_change_events x WHERE x.$scope",['id'=>"CONCAT('event:',x.id)",'student_id'=>'x.student_id','section'=>"'service'",'event_type'=>'x.event_type','effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','recorded_at'=>'x.created_at','service_id'=>'x.service_id','user_id'=>'x.recorded_by','status'=>'x.status','detail'=>'x.reason']);
        $add("school_service_school_transfers x WHERE x.$scope",['id'=>"CONCAT('school:',x.id)",'student_id'=>'x.student_id','section'=>"'service'",'event_type'=>"'school_transfer_evidence'",'effective_from'=>'x.first_new_service_date','recorded_at'=>'x.created_at','service_id'=>'x.target_service_id','user_id'=>'x.recorded_by','detail'=>"CONCAT('مدرسه ',x.old_school_id,' ← ',x.new_school_id,'؛ سرویس ',x.source_service_id,' ← ',x.target_service_id)"]);
        $add("service_student_temporary_drivers x WHERE x.$scope",['id'=>"CONCAT('temporary:',x.id)",'student_id'=>'x.student_id','section'=>"'service'",'event_type'=>"'temporary_driver'",'effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','recorded_at'=>'x.created_at','service_id'=>'x.service_id','driver_id'=>'x.temporary_driver_id','user_id'=>'x.recorded_by','detail'=>"CONCAT('راننده اصلی: ',x.original_driver_id)",'amount'=>'x.temporary_monthly_irr']);
        $add("service_assignment_date_audit x WHERE x.$scope",['id'=>"CONCAT('assignment-audit:',x.id)",'student_id'=>'x.student_id','section'=>"'audit'",'event_type'=>"'assignment_start_correction'",'effective_from'=>'x.new_effective_from','recorded_at'=>'x.created_at','service_id'=>'x.service_id','user_id'=>'x.changed_by','detail'=>"CONCAT_WS(' | ',CONCAT('شروع قبلی: ',COALESCE(x.old_effective_from,'—')),x.reason)"]);
        $add("driver_change_student_transfers x JOIN driver_changes c ON c.id=x.driver_change_id AND c.agency_id=x.agency_id WHERE x.agency_id=$a AND x.student_id=$id",[
            'id'=>"CONCAT('driver-transfer:',x.id)",'student_id'=>'x.student_id','section'=>"'service'",'event_type'=>"'driver_transfer'",'effective_from'=>'x.first_new_service_date','recorded_at'=>'x.created_at','service_id'=>'x.target_service_id','driver_id'=>'c.new_driver_id','user_id'=>'c.reviewed_by','status'=>'c.status',
            'detail'=>"CONCAT('راننده ',COALESCE(c.old_driver_id,'—'),' ← ',COALESCE(c.new_driver_id,'—'),'؛ سرویس ',x.source_service_id,' ← ',x.target_service_id)"]);
        $add("service_driver_transitions x WHERE x.agency_id=$a AND EXISTS(SELECT 1 FROM service_assignment_effective_dates h WHERE h.agency_id=$a AND h.student_id=$id AND h.service_id=x.service_id AND h.effective_from<=x.new_first_service_date AND (h.effective_to IS NULL OR h.effective_to>=x.old_last_service_date))",[
            'id'=>"CONCAT('handover:',x.id)",'student_id'=>(string)$id,'section'=>"'service'",'event_type'=>"'driver_handover'",'effective_from'=>'x.new_first_service_date','recorded_at'=>'x.created_at','service_id'=>'x.service_id','driver_id'=>'x.new_driver_id','user_id'=>'x.recorded_by',
            'detail'=>"CONCAT('راننده قبلی: ',x.old_driver_id,'؛ آخرین روز: ',x.old_last_service_date)"]);
        if($finance){
        $add("contracts c WHERE c.agency_id=$a AND c.party_type='student' AND c.party_id=$id",['id'=>"CONCAT('contract:',c.id)",'student_id'=>'c.party_id','section'=>"'contract'",'event_type'=>"'contract'",'effective_from'=>'c.start_date','effective_to'=>'c.end_date','recorded_at'=>'c.created_at','contract_id'=>'c.id','status'=>'c.status','detail'=>'c.contract_no','amount'=>'c.amount']);
        $add("invoices i WHERE i.agency_id=$a AND i.party_type='student' AND i.party_id=$id",['id'=>"CONCAT('invoice:',i.id)",'student_id'=>'i.party_id','section'=>"'finance'",'event_type'=>"'invoice'",'effective_from'=>'i.issue_date','effective_to'=>'i.due_date','recorded_at'=>'i.created_at','invoice_id'=>'i.id','status'=>'i.status','detail'=>"'مبلغ اولیه فاکتور؛ ابطال در مانده تعهد لحاظ نمی‌شود'",'amount'=>'i.amount']);
        $add("payments p JOIN invoices i ON i.id=p.invoice_id AND i.agency_id=p.agency_id WHERE p.agency_id=$a AND i.party_type='student' AND i.party_id=$id",['id'=>"CONCAT('payment:',p.id)",'student_id'=>'i.party_id','section'=>"'finance'",'event_type'=>"'payment'",'effective_from'=>'p.payment_date','recorded_at'=>'p.created_at','invoice_id'=>'p.invoice_id','status'=>'i.status','amount'=>'p.amount','detail'=>'p.method']);
        $add("ledger_entries x WHERE x.agency_id=$a AND x.party_type='student' AND x.party_id=$id",['id'=>"CONCAT('ledger:',x.id)",'student_id'=>'x.party_id','section'=>"'finance'",'event_type'=>'x.direction','effective_from'=>'x.entry_date','recorded_at'=>'x.created_at','user_id'=>'x.created_by','status'=>"IF(x.is_active=1,'active','inactive')",'amount'=>'x.amount']);
        $add("student_discounts x WHERE x.$scope",['id'=>"CONCAT('discount:',x.id)",'student_id'=>'x.student_id','section'=>"'discount'",'event_type'=>"'discount_period'",'effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','recorded_at'=>'x.created_at','contract_id'=>'x.contract_id','user_id'=>'x.created_by','status'=>'x.status','detail'=>"CONCAT('نرخ هزارم درصد: ',x.rate_milli_percent,'؛ پایان غیرشامل')"]);
        $add("student_discount_financial_effects x WHERE x.$scope",['id'=>"CONCAT('discount-effect:',x.id)",'student_id'=>'x.student_id','section'=>"'discount'",'event_type'=>'x.event_type','effective_from'=>'x.effective_date','recorded_at'=>'x.created_at','service_id'=>'x.service_id','driver_id'=>'x.driver_id','contract_id'=>'x.contract_id','invoice_id'=>'x.invoice_id','document_id'=>'x.journal_document_id','amount'=>'x.student_discount_irr','secondary_amount'=>'x.driver_discount_irr','detail'=>"'اثر والدین / راننده؛ نوع رویداد تعیین‌کننده علامت است'"]);
        $distanceSource=self::distances($a);
        $add("($distanceSource) x WHERE x.student_id=$id",[
            'id'=>"CONCAT('distance:',x.change_id)",'student_id'=>'x.student_id','section'=>"'correction'",'event_type'=>"'distance_change'",'effective_from'=>'x.effective_from','effective_to'=>'x.effective_to','recorded_at'=>'x.recorded_at','service_id'=>'x.service_id','driver_id'=>'x.driver_id','user_id'=>'x.user_id','status'=>'x.audit_state','detail'=>"CONCAT('مسافت قبل: ',COALESCE(x.old_distance,'—'),'؛ بعد: ',COALESCE(x.new_distance,'—'),'؛ اصلاح شماره ',x.change_id,'؛ مبالغ: بدهی / تعدیل خالص حقوق')",'amount'=>'x.parent_delta','secondary_amount'=>'x.payroll_net_delta']);
        $add("vehicle_class_rate_periods x JOIN vehicle_class_changes c ON c.id=x.change_id AND c.agency_id=x.agency_id WHERE x.agency_id=$a AND x.subject_id=$id AND x.subject_type IN ('student_debt','driver_pay')",[
            'id'=>"CONCAT('rate:',x.id)",'student_id'=>'x.subject_id','section'=>"'correction'",'event_type'=>'x.subject_type','effective_from'=>'x.effective_date','recorded_at'=>'x.applied_at','service_id'=>'x.service_id','driver_id'=>'c.driver_id',
            'status'=>"IF(x.applied_at IS NULL,'pending','applied')",'detail'=>"CONCAT('نرخ ماهانه قبل / بعد؛ منشأ ',x.fee_source,'؛ کلاس ',x.old_class,' ← ',x.new_class)",'amount'=>'x.old_monthly_irr','secondary_amount'=>'x.new_monthly_irr']);
        $add("financial_reconstruction_lines x JOIN financial_reconstruction_runs r ON r.id=x.run_id AND r.agency_id=x.agency_id AND r.status='applied' WHERE x.agency_id=$a AND x.student_id=$id",['id'=>"CONCAT('reconstruction:',x.id)",'student_id'=>'x.student_id','section'=>"'correction'",'event_type'=>'r.source_type','effective_from'=>'x.effective_from','effective_to'=>'DATE_SUB(x.effective_to,INTERVAL 1 DAY)','recorded_at'=>'r.applied_at','service_id'=>'x.service_id','driver_id'=>'x.driver_id','user_id'=>'r.applied_by','status'=>'r.status','detail'=>"CONCAT('بازسازی ',x.run_id,'؛ مسافت ',COALESCE(x.distance_km,'—'),'؛ منشأ ',x.rate_source)",'amount'=>'x.parent_delta_irr','secondary_amount'=>'x.payroll_gross_irr']);
        $add("financial_reconstruction_contract_amendments x JOIN financial_reconstruction_runs r ON r.id=x.run_id AND r.agency_id=x.agency_id AND r.status='applied' WHERE x.agency_id=$a AND x.student_id=$id",['id'=>"CONCAT('amendment:',x.id)",'student_id'=>'x.student_id','section'=>"'contract'",'event_type'=>"'amendment'",'effective_from'=>'x.effective_from','recorded_at'=>'x.created_at','contract_id'=>'x.contract_id','user_id'=>'r.applied_by','detail'=>"CONCAT('بازسازی ',x.run_id)"]);
        $add("school_service_change_adjustments x JOIN school_service_change_events e ON e.id=x.change_event_id AND e.agency_id=x.agency_id WHERE x.agency_id=$a AND x.student_id=$id",['id'=>"CONCAT('adjustment:',x.id)",'student_id'=>'x.student_id','section'=>"'correction'",'event_type'=>'x.adjustment_kind','effective_from'=>'e.effective_from','recorded_at'=>'x.created_at','service_id'=>'e.service_id','user_id'=>'x.approved_by','status'=>'x.status','amount'=>'x.amount_irr']);
        $add("contract_revisions x JOIN contracts c ON c.id=x.contract_id AND c.agency_id=x.agency_id WHERE x.agency_id=$a AND c.party_type='student' AND c.party_id=$id",[
            'id'=>"CONCAT('contract-revision:',x.id)",'student_id'=>'c.party_id','section'=>"'audit'",'event_type'=>"'contract_revision'",'effective_from'=>'DATE(x.created_at)','recorded_at'=>'x.created_at','contract_id'=>'x.contract_id','user_id'=>'x.edited_by']);
        $add("student_discount_audit_logs x JOIN student_discounts d ON d.id=x.discount_id WHERE d.agency_id=$a AND d.student_id=$id",[
            'id'=>"CONCAT('discount-audit:',x.id)",'student_id'=>'d.student_id','section'=>"'audit'",'event_type'=>'x.action','effective_from'=>'DATE(x.created_at)','recorded_at'=>'x.created_at','contract_id'=>'d.contract_id','user_id'=>'x.actor_id']);
        $add("vehicle_class_debt_adjustments x WHERE x.$scope",[
            'id'=>"CONCAT('class-debt:',x.id)",'student_id'=>'x.student_id','section'=>"'correction'",'event_type'=>"'class_debt_adjustment'",'effective_from'=>'x.effective_date','service_id'=>'x.service_id','amount'=>'x.amount_irr','detail'=>"'اصلاح ثبت‌شده بدهی تعرفه'"]);
        }
        $activityScope="(x.entity_type='students' AND x.entity_id=$id)";
        if($finance)$activityScope.=" OR (x.entity_type='contracts' AND EXISTS(SELECT 1 FROM contracts c WHERE c.agency_id=$a AND c.party_type='student' AND c.party_id=$id AND c.id=x.entity_id)) OR (x.entity_type='invoices' AND EXISTS(SELECT 1 FROM invoices i WHERE i.agency_id=$a AND i.party_type='student' AND i.party_id=$id AND i.id=x.entity_id))";
        $add("activity_logs x WHERE x.agency_id=$a AND ($activityScope)",['id'=>"CONCAT('activity:',x.id)",'student_id'=>(string)$id,'section'=>"'audit'",'event_type'=>'x.action','effective_from'=>'DATE(x.created_at)','recorded_at'=>'x.created_at','user_id'=>'x.user_id','detail'=>"CONCAT(x.entity_type,' #',x.entity_id)"]);
        if($finance){
        $balances=StudentBalance::groupedSql($a);
        $add("students s LEFT JOIN ($balances) b ON b.student_id=s.id WHERE s.agency_id=$a AND s.id=$id",['id'=>"CONCAT('balance:',s.id)",'student_id'=>'s.id','section'=>"'balance'",'event_type'=>"'current_balance'",'status'=>"'current'",'detail'=>"'بدهی / بستانکاری ثبت‌شده فعلی طبق موتور حساب؛ اعتبار پیوند قرارداد و فاکتور جداگانه بررسی شود'",'amount'=>'GREATEST(0,COALESCE(b.billed,0)-COALESCE(b.received,0))','secondary_amount'=>'GREATEST(0,COALESCE(b.received,0)-COALESCE(b.billed,0))']);
        }
        return "SELECT x.*,CONCAT_WS(' ',s.first_name,s.last_name) student_name,
            CASE WHEN x.section='identity' THEN s.national_code END national_code,
            CASE WHEN x.section='identity' THEN s.mobile END mobile,
            CASE WHEN x.section='identity' THEN s.address END address
            FROM (".implode(' UNION ALL ',$parts).") x JOIN students s ON s.id=x.student_id AND s.agency_id=$a";
    }

    private static function monthly(int $a,string $from,string $to):string
    {
        // Map each date to its Jalali month using the existing calendar helper.
        $start=new \DateTimeImmutable($from);$end=new \DateTimeImmutable($to);
        if($start->diff($end)->days>3660)self::invalid();
        $months=[];
        for($d=$start;$d<=$end;$d=$d->modify('+1 day')){
            $date=$d->format('Y-m-d');$label=strtr(ExcelLocalization::jalali($date),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
            $month=substr($label,0,7);$months[$month]??=[$date,$date];$months[$month][1]=$date;
        }
        $parts=[];foreach($months as $label=>[$lo,$hi]){
            if(!preg_match('~^[0-9]{4}/[0-9]{2}$~D',$label))self::invalid();
            $parts[]="SELECT '$label' period,'$lo' lo,'$hi' hi";
        }
        $events=self::events($a);
        return "SELECT m.period id,m.period,
            COUNT(DISTINCT CASE WHEN e.event_type='registration' THEN e.student_id END) registered_count,
            COUNT(DISTINCT CASE WHEN e.event_type='terminate' THEN e.student_id END) terminated_count,
            COUNT(DISTINCT CASE WHEN e.event_type='detach' THEN e.student_id END) detached_count,
            COUNT(DISTINCT CASE WHEN e.event_type='suspend' THEN e.student_id END) suspended_count,
            COUNT(DISTINCT CASE WHEN e.event_type='resume' THEN e.student_id END) resumed_count,
            COUNT(DISTINCT CASE WHEN e.event_type IN ('transfer','school_transfer') THEN e.student_id END) transfer_count,COUNT(e.id) event_count
            FROM (".implode(' UNION ALL ',$parts).") m LEFT JOIN ($events) e ON e.effective_from BETWEEN m.lo AND m.hi AND e.status IN ('recorded','applied') GROUP BY m.period";
    }

    private static function invalid():never
    {throw new AuthException(422,'فیلتر یا ستون گزارش دانش‌آموز معتبر نیست.','INVALID_REPORT_QUERY');}
    public static function plan(int $aid,string $key,array $d,array $filter):array
    {
        $raw=$filter['columns']??implode(',',$d['default']);
        if(!is_string($raw))self::invalid();$cols=explode(',',$raw);
        if(count(array_unique($cols))!==count($cols)||array_diff($cols,array_keys($d['columns'])))self::invalid();
        $sort=$filter['sortBy']??'id';$dir=$filter['sortDir']??'desc';
        if(!is_string($sort)||!isset($d['columns'][$sort])||!is_string($dir)||!in_array(strtolower($dir),['asc','desc'],true))self::invalid();
        $q=[];$where=[];$params=[];
        foreach($filter as $name=>$v){
            if($v==='')continue;
            if(in_array($name,['resource','agencyId','agency_id','format','columns','sortBy','sortDir','page','limit','summaryVersion'],true))continue;
            if(!in_array($name,$d['filters'],true)||!is_scalar($v)||mb_strlen((string)$v)>200)self::invalid();
            $q[$name]=(string)$v;
        }
        foreach(['studentId','schoolId','serviceId','driverId'] as $name)if(isset($q[$name])&&(!preg_match('/^[1-9][0-9]{0,17}$/D',$q[$name])))self::invalid();
        foreach(['asOf','dateFrom','dateTo'] as $name)if(isset($q[$name])&&!OperationsService::validDate($q[$name]))self::invalid();
        if(isset($q['dateFrom'],$q['dateTo'])&&$q['dateFrom']>$q['dateTo'])self::invalid();
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if($key==='student-effective-roster'&&($q['asOf']??$today)>$today)self::invalid();
        if($key==='student-dossier'&&!isset($q['studentId']))self::invalid();
        if($key==='student-dossier'&&isset($q['section'])&&!in_array($q['section'],!empty($d['financeAllowed'])?['identity','service','contract','finance','discount','correction','balance','audit']:['identity','service','audit'],true))self::invalid();
        if($key==='student-monthly-movement'&&(!isset($q['dateFrom'],$q['dateTo'])))self::invalid();
        $sql=match($key){
            'student-effective-roster'=>self::roster($aid,$q['asOf']??$today),
            'student-service-events'=>self::events($aid),'student-monthly-movement'=>self::monthly($aid,$q['dateFrom'],$q['dateTo']),
            'student-data-quality'=>self::quality($aid),'student-year-comparison'=>self::years($aid),
            'student-contract-status'=>self::contracts($aid),'student-distance-history'=>self::distances($aid),'student-dossier'=>self::dossier($aid,(int)$q['studentId'],!empty($d['financeAllowed'])),
            default=>throw new \LogicException('Unregistered student report')};
        foreach(['studentId'=>'student_id','schoolId'=>'school_id','serviceId'=>'service_id','driverId'=>'driver_id','academicYear'=>'academic_year','eventType'=>'event_type','contractState'=>'contract_status','validity'=>'validity','serviceState'=>'service_state','section'=>'section'] as $name=>$col)
            if(isset($q[$name])){$where[]="r.$col=:$name";$params[$name]=$q[$name];}
        foreach(['distanceMin'=>'>=','distanceMax'=>'<='] as $name=>$op)if(isset($q[$name])){
            if(!preg_match('/^[0-9]{1,4}(?:[.][0-9]{1,3})?$/D',$q[$name])||(float)$q[$name]>1000)self::invalid();
            $where[]="r.new_distance $op :$name";$params[$name]=$q[$name];
        }
        if(isset($q['distanceMin'],$q['distanceMax'])&&(float)$q['distanceMin']>(float)$q['distanceMax'])self::invalid();
        if($key!=='student-monthly-movement'){
            $date=$key==='student-contract-status'?'start_date':'effective_from';
            if(isset($q['dateFrom'])){$where[]="r.$date>=:dateFrom";$params['dateFrom']=$q['dateFrom'];}
            if(isset($q['dateTo'])){$where[]="r.$date<=:dateTo";$params['dateTo']=$q['dateTo'];}
        }
        $from=" FROM ($sql) r".($where?' WHERE '.implode(' AND ',$where):'');$labels=[];$money=[];$select=[];
        foreach($cols as $col){$labels[$col]=$d['columns'][$col]['label'];if($d['columns'][$col]['money'])$money[]=$col;$select[]='r.'.$col;}
        return ['sql'=>'SELECT r.id __report_id,'.implode(',',$select).$from.' ORDER BY r.'.$sort.' '.strtoupper($dir).',r.id DESC',
            'summarySql'=>'SELECT COUNT(*) total'.$from,'params'=>$params,'columns'=>$labels,'money'=>$money,'key'=>$key,'title'=>$d['title'],'note'=>$d['note']];
    }
}
