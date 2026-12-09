<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\OperationsService;
use ServiceYar\Domain\FinancialProductionReadiness;
use ServiceYar\Domain\Math\Fraction;
use ServiceYar\Domain\MoneyRoundingPolicy;
use ServiceYar\Domain\Math\DecimalSum;
use ServiceYar\Domain\DriverPaymentEvidence;

/** Read-only documentary audit. Never call a preview/apply writer or reprice
 * from the current student, driver, tariff or deduction settings. */
final class FinancialAuditReport
{
    private const TABLES=['financial_reconstruction_runs','financial_reconstruction_lines','financial_reconstruction_contract_amendments',
        'financial_reconstruction_student_debt_adjustments','financial_reconstruction_invoice_adjustments','financial_reconstruction_audit',
        'financial_reconstruction_finalized_payroll_deltas','finalized_payroll_adjustment_settlements','payroll_report_detail_snapshots',
        'payroll_approved_deduction_policies','service_assignment_effective_dates','school_service_change_events',
        'school_service_change_adjustments','vehicle_class_rate_periods','vehicle_class_changes','historical_assignment_tariff_archives',
        'student_contract_invoices','financial_postings'];
    public static function requireSchema(PDO $p):void
    {
        $q=$p->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('.implode(',',array_fill(0,count(self::TABLES),'?')).')');
        $q->execute(self::TABLES);
        if((int)$q->fetchColumn()!==count(self::TABLES))
            throw new AuthException(503,'ساختار سوابق موتور مالی کامل نیست.','FINANCIAL_AUDIT_SCHEMA_REQUIRED');
    }

    private static function d(string $title,array $fields,array $money,array $filters,string $note):array
    {
        $columns=[];
        foreach(['id'=>'شناسه ردیف','audit_state'=>'نتیجه ممیزی']+$fields as $key=>$label)
            $columns[$key]=['label'=>$label,'sql'=>'r.'.$key,'money'=>in_array($key,$money,true)];
        return ['title'=>$title,'module'=>'finance','financialSource'=>true,'financialAudit'=>true,'columns'=>$columns,
            'default'=>array_keys($columns),'filters'=>str_starts_with($title,'FM-15')?[]:['dateFrom','dateTo',...$filters],'note'=>$note];
    }
    private const PARTY=['student_id'=>'شناسه دانش‌آموز','student_name'=>'دانش‌آموز (نام فعلی)','service_id'=>'شناسه سرویس','service_name'=>'سرویس (نام فعلی)','driver_id'=>'شناسه راننده','driver_name'=>'راننده (نام فعلی)'];
    private const RUN=['run_id'=>'شناسه بازسازی','source_type'=>'نوع منشأ','source_id'=>'شناسه منشأ','run_status'=>'وضعیت بازسازی','version'=>'نسخه بازسازی'];
    private const DATES=['effective_from'=>'از تاریخ','effective_to'=>'تا تاریخ (غیرشامل)'];
    private const DELTA=['old_amount'=>'مبنای قبل','new_amount'=>'مبنای بعد','gross_delta'=>'اختلاف مبنا','deduction_delta'=>'اختلاف کسورات','net_delta'=>'اختلاف خالص'];
    private const PAY=['payroll_id'=>'شناسه سند حقوق','document_no'=>'شماره سند','document_status'=>'وضعیت سند','policy_version'=>'نسخه سیاست','source_mode'=>'نوع Snapshot'];
    private const DOC=['contract_id'=>'شناسه قرارداد','invoice_id'=>'شناسه فاکتور','effective_from'=>'تاریخ اثر'];
    private const EFFECT=['effect_kind'=>'نوع اثر (مستقل)','contract_id'=>'شناسه قرارداد','invoice_id'=>'شناسه فاکتور',
        'school_snapshot'=>'نام مدرسه در سند قرارداد','school_evidence'=>'نوع مستند مدرسه',
        'parent_delta'=>'اصلاح مستند بدهی والدین','parent_posted'=>'اصلاح ثبت‌شده بدهی','old_parent_monthly'=>'نرخ ماهانه قبل والدین','new_parent_monthly'=>'نرخ ماهانه بعد والدین',
        'old_driver_monthly'=>'نرخ ماهانه قبل راننده','new_driver_monthly'=>'نرخ ماهانه بعد راننده','reason'=>'علت',
        'group_dimension'=>'سطح نمایش','effect_count'=>'تعداد ردیف‌های منشأ'];
    public static function definitions():array
    {
        $line=self::PARTY+self::RUN+self::DATES+['calendar_days'=>'روز تقویمی (نه الزاماً روز قابل پرداخت)','vehicle_class'=>'کلاس مستند خودرو','distance_km'=>'مسافت ثبت‌شده','rate_source'=>'منشأ نرخ','fee_source'=>'نوع نرخ','parent_monthly'=>'نرخ ماهانه والدین','driver_monthly'=>'نرخ ماهانه راننده','parent_delta'=>'اختلاف ثبت‌شده والدین','gross'=>'مبنای ثبت‌شده راننده','gross_exact'=>'کسر دقیق ثبت‌شده'];
        $delta=self::PARTY+self::RUN+self::PAY+self::DATES+self::DELTA+['before_exact'=>'کسر دقیق قبل','after_exact'=>'کسر دقیق بعد'];
        $pay=self::PAY+['driver_id'=>'شناسه راننده','driver_name'=>'راننده','effective_from'=>'ابتدای دوره','effective_to'=>'پایان دوره (غیرشامل)'];
        $scope=['studentId','serviceId','driverId','runId'];
        return [
            'fm-01'=>self::d('FM-01 · مقایسه قبل و بعد اصلاحات مالی',$delta+self::EFFECT,['old_amount','new_amount','gross_delta','deduction_delta','net_delta','parent_delta','parent_posted','old_parent_monthly','new_parent_monthly','old_driver_monthly','new_driver_monthly'],[...$scope,'payrollId','contractId','invoiceId','schoolName','effectKind','groupDimension'],'حقوق قطعی و اصلاح بدهی والدین دو نوع اثر مستقل هستند؛ جمع آنها به عنوان درآمد یا حقوق ممنوع است. نام مدرسه از سند قرارداد است، نه الزاماً مدرسه در تاریخ خدمت. گروه‌بندی و جمع تغییرات فقط برای یک بازسازی است؛ مبالغ مطلق قبل/بعد در گروه چندردیفی جمع نمی‌شوند.'),
            'fm-02'=>self::d('FM-02 · ریز محاسبات تاریخی دانش‌آموز',$line,['parent_monthly','driver_monthly','parent_delta','gross'],$scope,'بازه نیمه‌باز مستند بازسازی؛ نسخه‌های بازسازی ممکن است هم‌پوشان باشند و مقادیر مبنا قابل جمع بین نسخه‌ها نیستند. نام‌ها فقط برای شناسایی فعلی‌اند.'),
            'fm-03'=>self::d('FM-03 · ریز حقوق تاریخی رانندگان',$pay+self::PARTY+['active_days'=>'روز خدمت ذخیره‌شده','service_days'=>'مبنای روز سرویس','distance_km'=>'مسافت ذخیره‌شده','fee_source'=>'منشأ نرخ','gross'=>'مبلغ عضو','deductible'=>'مبنای مشمول','discount'=>'تخفیف دوره','reference_gross'=>'مبنای مرجع قبل از مجوز','gross_evidence'=>'مرجع مبنای مصوب','tariff_evidence'=>'نرخ مستند ذخیره‌شده','deduction_evidence'=>'کسورات تخصیص‌یافته ذخیره‌شده'],['gross','deductible','discount','reference_gross'],['studentId','driverId','serviceId','payrollId'],'فقط Snapshot ثبت‌شده، بدون بازیابی از تعرفه امروز. نبود سند نرخ یا سیاست به معنای UNVERIFIED است؛ مبلغ ذخیره‌شده به‌تنهایی اثبات صحت تاریخی نیست.'),
            'fm-04'=>self::d('FM-04 · تطبیق ریز حقوق و سند',$pay+['gross'=>'مبنای سند','detail_gross'=>'جمع اعضای ذخیره‌شده','difference'=>'اختلاف سند و اعضا','deductions'=>'کسورات سند','net'=>'خالص سند','salary'=>'حقوق مصوب','document_difference'=>'اختلاف کل حقوق با جمع ردیف‌ها'],['gross','detail_gross','difference','deductions','net','salary','document_difference'],['driverId','payrollId'],'تطبیق داخلی Snapshot و سند، نه محاسبه مجدد حقوق. اختلاف حقوق توافقی یا مبنای ثبت دستی نیازمند بررسی است.'),
            'fm-05'=>self::d('FM-05 · تغییرات مالی نیازمند پیگیری',['run_id'=>'شناسه بازسازی','source_type'=>'نوع منشأ','source_id'=>'شناسه منشأ','student_id'=>'دانش‌آموز','service_id'=>'سرویس','effective_from'=>'تاریخ پیگیری','run_status'=>'وضعیت','reason'=>'علت'],[],['studentId','serviceId','runId'],'پیش‌نمایش/تأیید اعمال‌نشده و رویدادهای خدمت دارای پرچم پیگیری؛ نبود پیوند قطعی به اصلاحیه به معنای خطای مالی اثبات‌شده نیست.'),
            'fm-06'=>self::d('FM-06 · فقدان مبنای مستند حقوق',$pay+['gross'=>'مبلغ ذخیره‌شده','reason'=>'علت نقص'],['gross'],['driverId','payrollId'],'کسورات یا نسخه سیاست یا ریز عضویت مفقود است. ثبت دستی بدون ریز عضویت را با فقدان سند نرخ اشتباه نگیرید.'),
            'fm-07'=>self::d('FM-07 · تعدیلات حقوق تسویه‌نشده',$delta+['settled'=>'تسویه مستند','remaining'=>'مانده مستند','invalid_settlements'=>'تعداد تسویه ناسازگار'],['old_amount','new_amount','gross_delta','deduction_delta','net_delta','settled','remaining'],[...$scope,'payrollId'],'مبلغ تسویه فقط در صورت تطبیق وجه، طرف حساب، تاریخ و سند تأییدشده؛ ناسازگاری، مانده را UNVERIFIED می‌کند.'),
            'fm-08'=>self::d('FM-08 · کنترل مستند الحاقیه قرارداد',self::DOC+['run_id'=>'بازسازی','student_id'=>'دانش‌آموز','contract_status'=>'وضعیت قرارداد','expected_delta'=>'اختلاف در مستند','posted_delta'=>'اصلاح ثبت‌شده بدهی','reason'=>'علت'],['expected_delta','posted_delta'],['studentId','runId'],'الحاقیه و بدهی ثبت‌شده همان بازسازی کنترل می‌شوند؛ قرارداد خارج از زنجیره مستند قابل قضاوت نیست.'),
            'fm-09'=>self::d('FM-09 · کنترل اصلاحیه فاکتور',self::DOC+['run_id'=>'بازسازی','student_id'=>'دانش‌آموز','invoice_status'=>'وضعیت فاکتور','expected_delta'=>'اختلاف بدهی ثبت‌شده','posted_delta'=>'اصلاحیه ثبت‌شده فاکتور','difference'=>'اختلاف دو دفتر'],['expected_delta','posted_delta','difference'],['studentId','runId'],'بدهی و یادداشت اصلاحیه فاکتور دو نمایش یک اثر مالی‌اند؛ نباید با هم جمع شوند.'),
            'fm-10'=>self::d('FM-10 · کنترل دقیق گردکردن تعدیل حقوق',$delta+['rounding_note'=>'نتیجه کنترل Fraction'],['old_amount','new_amount','gross_delta','deduction_delta','net_delta'],[...$scope,'payrollId'],'کنترل گردکردن نهایی کسرهای ذخیره‌شده قبل/بعد طبق MoneyRoundingPolicy؛ این کنترل، اعتبار مستقل نرخ یا بردار کسورات را اثبات نمی‌کند.'),
            'fm-11'=>self::d('FM-11 · اثر تغییر نرخ تاریخی',self::PARTY+['effective_from'=>'تاریخ اثر','effective_to'=>'پایان اثر (غیرشامل)','subject_type'=>'نوع نرخ','old_class'=>'کلاس قبل','new_class'=>'کلاس بعد','old_amount'=>'ماهیانه قبل','new_amount'=>'ماهیانه بعد','gross_delta'=>'اختلاف ماهیانه','fee_source'=>'منشأ نرخ','source_id'=>'شناسه تغییر','run_id'=>'بازسازی','payroll_id'=>'سند حقوق','contract_id'=>'قرارداد','invoice_id'=>'فاکتور','effect_kind'=>'نوع اثر','parent_posted'=>'اصلاح ثبت‌شده بدهی','posted_payroll_gross'=>'تعدیل ثبت‌شده مبنای حقوق','net_delta'=>'تعدیل ثبت‌شده خالص حقوق','reason'=>'علت'],['old_amount','new_amount','gross_delta','parent_posted','posted_payroll_gross','net_delta'],['studentId','serviceId','driverId','runId','effectKind'],'تغییر نرخ ماهانه از اثر ثبت‌شده قرارداد و حقوق جداست؛ اصلاح بدهی درآمد تحقق‌یافته یا دریافت نیست. هیچ مبلغ تحقق‌یافته از نرخ جاری تخمین زده نمی‌شود.'),
            'fm-12'=>self::d('FM-12 · تداخل و گسست بازه خدمت',['student_id'=>'دانش‌آموز','service_id'=>'سرویس','related_id'=>'شناسه بازه پیشین','effective_from'=>'شروع بازه','effective_to'=>'پایان بازه (غیرشامل)','reason'=>'علت'],[],['studentId','serviceId'],'هم‌پوشانی تاریخ‌های مستند خطای قطعی ساختاری است؛ گسست ممکن است مجاز باشد و نیازمند بررسی است. هیچ مبلغ صفر برای روزهای بدون خدمت فرض نمی‌شود.'),
            'fm-13'=>self::d('FM-13 · تاریخچه بازسازی اسناد',self::RUN+['effective_from'=>'تاریخ ثبت','action'=>'عملیات','user_id'=>'کاربر','evidence_hash'=>'اثر انگشت مستند'],[],['runId'],'رخدادهای Audit ثبت‌شده؛ حذف یا تغییر اسناد از مسیر این گزارش ممکن نیست.'),
            'fm-14'=>self::d('FM-14 · تطبیق زنجیره مالی مستند',self::DOC+['run_id'=>'بازسازی','student_id'=>'دانش‌آموز','invoice_status'=>'وضعیت فاکتور','expected_delta'=>'اثر ثبت‌شده بدهی','posted_delta'=>'اثر ثبت‌شده فاکتور','received'=>'پرداخت منتسب به فاکتور','payroll_count'=>'تعداد تعدیل حقوق قطعی','journal_count'=>'تعداد اسناد حسابداری مرتبط با پرداخت فاکتور','payment_count'=>'تعداد پرداخت‌ها','verified_cash'=>'وجه دارای سند تراز و یکتا','unverified_cash_count'=>'پرداخت فاقد مستند معتبر','cash_error_count'=>'پرداخت با سند ناسازگار','payroll_issue_count'=>'تعدیل حقوق ناسازگار یا نامستند','reason'=>'علت'],['expected_delta','posted_delta','received','verified_cash'],['studentId','runId','contractId','invoiceId'],'پیوند ثبت‌شده قرارداد، فاکتور، وجه، حقوق و سند حسابداری؛ پرداخت‌ها در نسخه‌های مختلف تکرار می‌شوند و قابل جمع نیستند. سند تراز اثبات طبقه حساب درآمد نیست.'),
            'fm-15'=>self::d('FM-15 · سلامت موتور مالی',['check_name'=>'کنترل','issue_count'=>'تعداد موارد','error_count'=>'خطای قطعی','unverified_count'=>'فاقد شواهد','review_count'=>'نیازمند بررسی','reason'=>'تفسیر'],[],[],'شمارش کنترل‌های مستقل مستند در کل شرکت؛ نبود مغایرت در این کنترل‌ها به معنی اثبات کامل صحت مالی نیست. فیلتر تاریخ در این خلاصه اعمال نمی‌شود.'),
        ];
    }

    private static function json(string $column,string $path):string
    {return "NULLIF(JSON_UNQUOTE(JSON_EXTRACT($column,'$path')),'null')";}
    private static function num(string $column,string $path):string
    {
        $v=self::json($column,$path);
        return "CASE WHEN $v REGEXP '^-?[0-9]{1,18}([.][0-9]{1,2})?$' THEN CAST($v AS DECIMAL(30,2)) ELSE NULL END";
    }
    private static function names(string $row):string
    {
        return "CONCAT_WS(' ',st.first_name,st.last_name) student_name,sv.title service_name,CONCAT_WS(' ',dr.first_name,dr.last_name) driver_name";
    }
    private static function joins(string $row):string
    {
        return " LEFT JOIN students st ON st.id=$row.student_id AND st.agency_id=$row.agency_id
            LEFT JOIN services sv ON sv.id=$row.service_id AND sv.agency_id=$row.agency_id
            LEFT JOIN drivers dr ON dr.id=$row.driver_id AND dr.agency_id=$row.agency_id";
    }
    private static function run(string $row):string
    {return "$row.run_id,r.source_type,r.source_id,r.status run_status,r.version";}
    private static function runJoin(string $row):string
    {return " JOIN financial_reconstruction_runs r ON r.id=$row.run_id AND r.agency_id=$row.agency_id AND r.status='applied'";}
    private static function payrollBase(int $a):string
    {
        return "SELECT l.*,p.id payroll_id,p.document_no,p.status document_status,p.date_from effective_from,DATE_ADD(p.date_to,INTERVAL 1 DAY) effective_to,
            p.agency_id,p.total_amount,rs.source_mode,rs.details_json,CONCAT_WS(' ',d.first_name,d.last_name) driver_name
            FROM payroll_document_lines l JOIN payroll_documents p ON p.id=l.document_id AND p.agency_id=$a
            LEFT JOIN payroll_report_detail_snapshots rs ON rs.document_id=p.id AND rs.driver_id=l.driver_id
            LEFT JOIN drivers d ON d.id=l.driver_id AND d.agency_id=p.agency_id";
    }
    /** JSON_TABLE projects recorded members, never the live assignment table.
     * Ordinality is used for unique row identity even with corrupt duplicates. */
    private static function members(int $a):string
    {
        return "SELECT p.id payroll_line_id,p.payroll_id,p.document_no,p.document_status,p.policy_version,p.source_mode,p.driver_id,p.driver_name,
            p.effective_from,p.effective_to,p.agency_id,j.service_ord,j.member_ord,j.service_id,j.service_name,j.student_id,j.student_name,
            j.active_days,j.service_days,j.distance_km,j.fee_source,j.gross,j.deductible,j.discount,j.reference_gross,j.gross_evidence,
            JSON_EXTRACT(p.details_json,CONCAT('$[',j.service_ord-1,'].members[',j.member_ord-1,'].tariffEvidence')) tariff_evidence,
            JSON_EXTRACT(p.details_json,CONCAT('$[',j.service_ord-1,'].members[',j.member_ord-1,'].authorizedDeductions')) deduction_evidence
            FROM (".self::payrollBase($a).") p
            JOIN JSON_TABLE(CASE WHEN JSON_VALID(p.details_json) THEN p.details_json ELSE '[]' END,'$[*]' COLUMNS(
                service_ord FOR ORDINALITY,service_id BIGINT PATH '$.serviceId' NULL ON EMPTY NULL ON ERROR,
                service_name VARCHAR(255) PATH '$.title' NULL ON EMPTY NULL ON ERROR,
                NESTED PATH '$.members[*]' COLUMNS(member_ord FOR ORDINALITY,student_id BIGINT PATH '$.id' NULL ON EMPTY NULL ON ERROR,
                student_name VARCHAR(255) PATH '$.name' NULL ON EMPTY NULL ON ERROR,
                active_days INT PATH '$.activeDays' NULL ON EMPTY NULL ON ERROR,service_days INT PATH '$.serviceDays' NULL ON EMPTY NULL ON ERROR,
                distance_km DECIMAL(10,3) PATH '$.distanceKm' NULL ON EMPTY NULL ON ERROR,fee_source VARCHAR(40) PATH '$.feeSource' NULL ON EMPTY NULL ON ERROR,
                gross DECIMAL(30,2) PATH '$.earnedGross' NULL ON EMPTY NULL ON ERROR,deductible DECIMAL(30,2) PATH '$.deductibleGross' NULL ON EMPTY NULL ON ERROR,
                discount DECIMAL(30,2) PATH '$.periodDiscount' NULL ON EMPTY NULL ON ERROR,reference_gross DECIMAL(30,2) PATH '$.referenceEarnedGross' NULL ON EMPTY NULL ON ERROR,
                gross_evidence VARCHAR(250) PATH '$.grossEvidenceReference' NULL ON EMPTY NULL ON ERROR))) j
            WHERE j.member_ord IS NOT NULL";
    }
    private static function delta(int $a):string
    {
        $before=self::json('x.evidence_json','$.evidence.beforeExact');$after=self::json('x.evidence_json','$.evidence.afterExact');
        return "SELECT x.id,x.student_id,x.service_id,x.driver_id,".self::names('x').",".self::run('x').",
            x.document_id payroll_id,p.document_no,p.status document_status,".self::json('x.evidence_json','$.policyVersion')." policy_version,
            ".self::json('x.evidence_json','$.source')." source_mode,x.effective_from,x.effective_to,
            x.old_member_gross_irr old_amount,x.new_member_gross_irr new_amount,x.gross_delta_irr gross_delta,x.deductions_delta_irr deduction_delta,x.net_delta_irr net_delta,
            $before before_exact,$after after_exact,
            CASE WHEN CAST(x.new_member_gross_irr AS DECIMAL(30,0))-CAST(x.old_member_gross_irr AS DECIMAL(30,0))<>x.gross_delta_irr
                OR x.gross_delta_irr-x.deductions_delta_irr<>x.net_delta_irr THEN 'ERROR'
                WHEN p.id IS NULL OR p.status<>'approved' OR $before IS NULL OR $after IS NULL THEN 'UNVERIFIED' ELSE 'RECORDED' END audit_state
            FROM financial_reconstruction_finalized_payroll_deltas x".self::runJoin('x')."
            LEFT JOIN payroll_documents p ON p.id=x.document_id AND p.agency_id=x.agency_id".self::joins('x')." WHERE x.agency_id=$a";
    }
    private static function payrollCheck(int $a):string
    {
        $m=self::members($a);
        return "SELECT p.id,p.payroll_id,p.document_no,p.document_status,p.policy_version,p.source_mode,p.driver_id,p.driver_name,p.effective_from,p.effective_to,
            p.earned gross,CASE WHEN COALESCE(m.n,0)=0 OR m.n<>m.valid_amounts THEN NULL ELSE m.gross END detail_gross,
            CASE WHEN p.source_mode='assignment_estimate' AND m.n=m.valid_amounts THEN p.earned-m.gross ELSE NULL END difference,
            p.total_deductions deductions,p.net_earned net,p.salary,p.total_amount-d.total_salary document_difference,
            CASE WHEN p.total_amount<>d.total_salary OR (p.total_deductions IS NOT NULL AND p.net_earned IS NOT NULL AND p.earned-p.total_deductions<>p.net_earned)
                OR (p.total_deductions IS NOT NULL AND p.supervision_deduction IS NOT NULL AND p.coordination_deduction IS NOT NULL AND p.overhead_deduction IS NOT NULL AND p.insurance_deduction IS NOT NULL AND p.supervision_deduction+p.coordination_deduction+p.overhead_deduction+p.insurance_deduction<>p.total_deductions)
                OR (p.deductible_gross IS NOT NULL AND p.exempt_gross IS NOT NULL AND p.deductible_gross+p.exempt_gross<>p.earned) THEN 'ERROR'
                WHEN p.policy_version IS NULL OR p.total_deductions IS NULL OR p.net_earned IS NULL OR p.deductible_gross IS NULL OR p.exempt_gross IS NULL THEN 'UNVERIFIED'
                WHEN p.source_mode IS NULL OR p.source_mode<>'assignment_estimate' OR COALESCE(m.n,0)=0 OR m.n<>m.valid_amounts THEN 'UNVERIFIED'
                WHEN p.earned<>m.gross OR p.salary<>p.net_earned THEN 'REVIEW' ELSE 'MATCHED' END audit_state
            FROM (".self::payrollBase($a).") p
            JOIN (SELECT l.document_id,SUM(l.salary) total_salary FROM payroll_document_lines l JOIN payroll_documents d ON d.id=l.document_id AND d.agency_id=$a GROUP BY l.document_id) d ON d.document_id=p.payroll_id
            LEFT JOIN (SELECT payroll_line_id,COUNT(*) n,COUNT(gross) valid_amounts,SUM(gross) gross FROM ($m) mm GROUP BY payroll_line_id) m ON m.payroll_line_id=p.id";
    }
    private static function invoices(int $a):string
    {
        // Debt and invoice adjustment rows are independently aggregated
        // before joining; multiple payments must not multiply either amount.
        $expected=self::num('c.change_snapshot','$.residualDeltaIrr');
        return "SELECT CONCAT('amendment:',c.id) id,c.run_id,c.student_id,c.contract_id,i.id invoice_id,c.effective_from,ct.status contract_status,i.status invoice_status,
            $expected expected_contract_delta,
            CASE WHEN ac.n=1 AND ct.id IS NOT NULL THEN COALESCE(debt.amount,0) END expected_delta,
            CASE WHEN ac.n=1 AND i.id IS NOT NULL THEN COALESCE(adj.amount,0) END posted_delta,
            CASE WHEN ac.n=1 AND ct.id IS NOT NULL AND i.id IS NOT NULL THEN COALESCE(debt.amount,0)-COALESCE(adj.amount,0) END difference,
            CASE WHEN i.id IS NOT NULL THEN (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.agency_id=c.agency_id AND p.invoice_id=i.id) END received,
            (SELECT COUNT(*) FROM financial_reconstruction_finalized_payroll_deltas d WHERE d.agency_id=c.agency_id AND d.run_id=c.run_id AND d.student_id=c.student_id) payroll_count,
            (SELECT COUNT(DISTINCT j.id) FROM payments p JOIN financial_postings f ON f.agency_id=p.agency_id AND f.resource='payments' AND f.source_id=p.id
             JOIN accounting_documents j ON j.id=f.document_id AND j.agency_id=p.agency_id AND j.status='approved' WHERE p.agency_id=c.agency_id AND p.invoice_id=i.id) journal_count,
            CASE WHEN ac.n<>1 OR ct.id IS NULL OR i.id IS NULL THEN 'UNVERIFIED' WHEN ct.status='cancelled' OR i.status='cancelled' THEN 'REVIEW'
             WHEN COALESCE(debt.amount,0)<>COALESCE(adj.amount,0) OR ($expected IS NOT NULL AND $expected<>COALESCE(debt.amount,0)) THEN 'ERROR'
             WHEN $expected IS NULL THEN 'UNVERIFIED' ELSE 'MATCHED' END audit_state,
            CASE WHEN ac.n<>1 THEN 'AMBIGUOUS_CONTRACT_SCOPE' WHEN ct.id IS NULL OR i.id IS NULL THEN 'MISSING_DOCUMENT_LINK' WHEN ct.status='cancelled' OR i.status='cancelled' THEN 'CANCELLED_SOURCE'
             WHEN COALESCE(debt.amount,0)<>COALESCE(adj.amount,0) THEN 'DEBT_INVOICE_DELTA_MISMATCH'
             WHEN $expected IS NULL THEN 'MISSING_PREVIEW_DELTA' WHEN $expected<>COALESCE(debt.amount,0) THEN 'PREVIEW_DEBT_MISMATCH'
             ELSE 'POSTED_DELTA_MATCH_ONLY' END reason
            FROM financial_reconstruction_contract_amendments c".self::runJoin('c')."
            JOIN (SELECT run_id,student_id,COUNT(*) n FROM financial_reconstruction_contract_amendments WHERE agency_id=$a GROUP BY run_id,student_id) ac ON ac.run_id=c.run_id AND ac.student_id=c.student_id
            LEFT JOIN contracts ct ON ct.id=c.contract_id AND ct.agency_id=c.agency_id AND ct.party_type='student' AND ct.party_id=c.student_id
            LEFT JOIN (SELECT agency_id,contract_id,student_id,MIN(invoice_id) invoice_id,COUNT(*) links FROM student_contract_invoices WHERE agency_id=$a GROUP BY agency_id,contract_id,student_id) m ON m.agency_id=c.agency_id AND m.contract_id=c.contract_id AND m.student_id=c.student_id AND m.links=1
            LEFT JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=c.agency_id AND i.party_type='student' AND i.party_id=c.student_id
            LEFT JOIN (SELECT run_id,student_id,SUM(amount_irr) amount FROM financial_reconstruction_student_debt_adjustments WHERE agency_id=$a GROUP BY run_id,student_id) debt ON debt.run_id=c.run_id AND debt.student_id=c.student_id
            LEFT JOIN (SELECT run_id,student_id,invoice_id,SUM(amount_irr) amount FROM financial_reconstruction_invoice_adjustments WHERE agency_id=$a GROUP BY run_id,student_id,invoice_id) adj ON adj.run_id=c.run_id AND adj.student_id=c.student_id AND adj.invoice_id=i.id
            WHERE c.agency_id=$a
            UNION ALL
            SELECT CONCAT('missing:',l.run_id,':',l.student_id),l.run_id,l.student_id,NULL,NULL,MIN(l.effective_from),NULL,NULL,
                NULL,NULL,NULL,NULL,NULL,NULL,NULL,'UNVERIFIED','MISSING_CONTRACT_AMENDMENT'
            FROM financial_reconstruction_lines l".self::runJoin('l')."
            WHERE l.agency_id=$a AND NOT EXISTS (SELECT 1 FROM financial_reconstruction_contract_amendments c
                WHERE c.agency_id=l.agency_id AND c.run_id=l.run_id AND c.student_id=l.student_id)
            GROUP BY l.run_id,l.student_id";
    }
    /** Independent persisted receivable and payroll effects. */
    private static function effects(int $a):string
    {
        $base=self::delta($a);$links=self::invoices($a);
        $school=self::json("CASE WHEN JSON_VALID(ct.snapshot_json) THEN ct.snapshot_json ELSE '{}' END",'$.values.schoolName');
        $kind=self::json("CASE WHEN JSON_VALID(ct.snapshot_json) THEN ct.snapshot_json ELSE '{}' END",'$.source');
        $schoolType="CASE WHEN NULLIF(TRIM($school),'') IS NULL THEN 'UNVERIFIED' WHEN $kind='sql_import_reconstruction' THEN 'RECONSTRUCTED_CONTRACT' ELSE 'CONTRACT_SNAPSHOT' END";
        $link="SELECT run_id,student_id,MIN(contract_id) contract_id,MIN(invoice_id) invoice_id FROM ($links) i WHERE contract_id IS NOT NULL GROUP BY run_id,student_id HAVING COUNT(*)=1";
        $service="SELECT run_id,student_id,CASE WHEN COUNT(DISTINCT service_id)=1 THEN MIN(service_id) END service_id,
            CASE WHEN COUNT(driver_id)=COUNT(*) AND COUNT(DISTINCT driver_id)=1 THEN MIN(driver_id) END driver_id
            FROM financial_reconstruction_lines WHERE agency_id=$a GROUP BY run_id,student_id";
        $oldP=self::num('c.change_snapshot','$.oldParentMonthlyIrr');$newP=self::num('c.change_snapshot','$.newParentMonthlyIrr');
        $oldD=self::num('c.change_snapshot','$.oldDriverMonthlyIrr');$newD=self::num('c.change_snapshot','$.newDriverMonthlyIrr');
        $end=self::json('c.change_snapshot','$.effectiveToInclusive');
        $multi="COALESCE(JSON_LENGTH(JSON_EXTRACT(c.change_snapshot,'$.historicalSegments')),0)>1";
        return "SELECT CONCAT('payroll:',b.id) id,b.student_id,b.service_id,b.driver_id,b.student_name,b.service_name,b.driver_name,
            b.run_id,b.source_type,b.source_id,b.run_status,b.version,b.payroll_id,b.document_no,b.document_status,b.policy_version,b.source_mode,
            b.effective_from,b.effective_to,b.old_amount,b.new_amount,b.gross_delta,b.deduction_delta,b.net_delta,b.before_exact,b.after_exact,b.audit_state,
            'payroll_adjustment' effect_kind,k.contract_id,k.invoice_id,$school school_snapshot,$schoolType school_evidence,
            NULL parent_delta,NULL parent_posted,NULL old_parent_monthly,NULL new_parent_monthly,NULL old_driver_monthly,NULL new_driver_monthly,
            'FINALIZED_PAYROLL_DELTA' reason
            FROM ($base) b LEFT JOIN ($link) k ON k.run_id=b.run_id AND k.student_id=b.student_id
            LEFT JOIN contracts ct ON ct.agency_id=$a AND ct.id=k.contract_id AND ct.party_type='student' AND ct.party_id=b.student_id
            UNION ALL
            SELECT CONCAT('parent:',i.id),i.student_id,l.service_id,l.driver_id,
            CONCAT_WS(' ',st.first_name,st.last_name),sv.title,CONCAT_WS(' ',dr.first_name,dr.last_name),
            i.run_id,r.source_type,r.source_id,r.status,r.version,NULL,NULL,NULL,NULL,NULL,i.effective_from,
            CASE WHEN $end REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN DATE_ADD($end,INTERVAL 1 DAY) END,
            NULL,NULL,NULL,NULL,NULL,NULL,NULL,i.audit_state,'parent_receivable',i.contract_id,i.invoice_id,$school,$schoolType,
            i.expected_contract_delta,CASE WHEN i.contract_id IS NOT NULL THEN i.expected_delta END,
            CASE WHEN NOT ($multi) THEN $oldP END,CASE WHEN NOT ($multi) THEN $newP END,
            CASE WHEN NOT ($multi) THEN $oldD END,CASE WHEN NOT ($multi) THEN $newD END,i.reason
            FROM ($links) i JOIN financial_reconstruction_runs r ON r.id=i.run_id AND r.agency_id=$a
            LEFT JOIN financial_reconstruction_contract_amendments c ON c.run_id=i.run_id AND c.agency_id=$a AND c.contract_id=i.contract_id AND c.student_id=i.student_id
            LEFT JOIN contracts ct ON ct.id=i.contract_id AND ct.agency_id=$a AND ct.party_type='student' AND ct.party_id=i.student_id
            LEFT JOIN ($service) l ON l.run_id=i.run_id AND l.student_id=i.student_id
            LEFT JOIN students st ON st.id=i.student_id AND st.agency_id=$a
            LEFT JOIN services sv ON sv.id=l.service_id AND sv.agency_id=$a
            LEFT JOIN drivers dr ON dr.id=l.driver_id AND dr.agency_id=$a";
    }

    private const EFFECT_GROUPS=['student'=>'student_id','driver'=>'driver_id','service'=>'service_id','school'=>'school_snapshot','contract'=>'contract_id','invoice'=>'invoice_id','payroll'=>'payroll_id'];

    /** Group only within one selected run, keeping receivables and salary
     * independent. A missing group identity is an unverified allocation. */
    private static function effectGroups(string $filtered,string $dimension):string
    {
        $key=self::EFFECT_GROUPS[$dimension];
        $school=$dimension==='school';
        $group="run_id,effect_kind,$key".($school?',school_evidence':'');
        $id="CONCAT('group:',run_id,':',effect_kind,':','$dimension',':',COALESCE(CAST($key AS CHAR),'unknown')".($school?",':',school_evidence":'').")";
        $fields=["$id id",'run_id','effect_kind',"'$dimension' group_dimension",'COUNT(*) effect_count'];
        foreach(['student_id','service_id','driver_id','student_name','service_name','driver_name','source_type','source_id','run_status','version','payroll_id','document_no','document_status','policy_version','source_mode','contract_id','invoice_id','school_snapshot','school_evidence'] as $field)
            $fields[]="CASE WHEN COUNT($field)=COUNT(*) AND COUNT(DISTINCT $field)=1 THEN MIN($field) END $field";
        foreach(['effective_from','effective_to','old_amount','new_amount','before_exact','after_exact','old_parent_monthly','new_parent_monthly','old_driver_monthly','new_driver_monthly'] as $field)
            $fields[]="CASE WHEN COUNT(*)=1 THEN MIN($field) END $field";
        foreach(['gross_delta','deduction_delta','net_delta','parent_delta','parent_posted'] as $field)
            $fields[]="CASE WHEN SUM(audit_state IN ('ERROR','UNVERIFIED'))>0 OR COUNT($field)<>COUNT(*) OR $key IS NULL THEN NULL ELSE SUM($field) END $field";
        $fields[]="CASE WHEN SUM(audit_state='ERROR')>0 THEN 'ERROR' WHEN SUM(audit_state='UNVERIFIED')>0 OR $key IS NULL THEN 'UNVERIFIED'
            WHEN SUM(audit_state='REVIEW')>0 THEN 'REVIEW' ELSE 'RECORDED' END audit_state";
        $fields[]="CASE WHEN $key IS NULL THEN 'GROUP_IDENTITY_UNVERIFIED' WHEN SUM(audit_state IN ('ERROR','UNVERIFIED','REVIEW'))>0 THEN 'GROUP_CONTAINS_FINDINGS' ELSE 'SCOPED_EFFECT_SUM' END reason";
        return 'SELECT '.implode(',',$fields)." FROM ($filtered) e GROUP BY $group";
    }

    /** Aggregate only after checking each explicitly linked cash and journal. */
    private static function chain(int $a):string
    {
        $base=self::invoices($a);$delta=self::delta($a);
        $cash="SELECT p.invoice_id,p.amount,j.id journal_id,
            CASE WHEN j.id IS NULL OR j.status<>'approved' OR COALESCE(jl.n,0)<2 OR COALESCE(posted.n,0)<>1 OR NULLIF(TRIM(p.reference_no),'') IS NULL THEN 'UNVERIFIED'
                WHEN j.total_amount<>p.amount OR j.document_date<>p.payment_date OR jl.debits<>j.total_amount OR jl.credits<>j.total_amount OR jl.foreign_accounts>0 THEN 'ERROR'
                ELSE 'MATCHED' END cash_state
            FROM payments p
            LEFT JOIN financial_postings f ON f.agency_id=p.agency_id AND f.resource='payments' AND f.source_id=p.id
            LEFT JOIN accounting_documents j ON j.id=f.document_id AND j.agency_id=p.agency_id
            LEFT JOIN (SELECT l.document_id,COUNT(*) n,SUM(l.debit) debits,SUM(l.credit) credits,SUM(CASE WHEN ac.id IS NULL THEN 1 ELSE 0 END) foreign_accounts
                FROM accounting_document_lines l JOIN accounting_documents d ON d.id=l.document_id AND d.agency_id=$a
                LEFT JOIN accounting_accounts ac ON ac.id=l.account_id AND ac.agency_id=d.agency_id GROUP BY l.document_id) jl ON jl.document_id=j.id
            LEFT JOIN (SELECT document_id,COUNT(*) n FROM financial_postings WHERE agency_id=$a GROUP BY document_id) posted ON posted.document_id=j.id
            WHERE p.agency_id=$a AND p.invoice_id IS NOT NULL";
        $summary="SELECT invoice_id,COUNT(*) payment_count,SUM(CASE WHEN cash_state='MATCHED' THEN amount ELSE 0 END) verified_cash,
            SUM(cash_state='UNVERIFIED') unverified_cash_count,SUM(cash_state='ERROR') cash_error_count FROM ($cash) pp GROUP BY invoice_id";
        return "SELECT b.id,b.run_id,b.student_id,b.contract_id,b.invoice_id,b.effective_from,b.invoice_status,b.expected_delta,b.posted_delta,b.received,b.payroll_count,b.journal_count,
            CASE WHEN b.invoice_id IS NULL THEN NULL ELSE COALESCE(c.payment_count,0) END payment_count,
            CASE WHEN b.invoice_id IS NULL OR COALESCE(c.unverified_cash_count,0)+COALESCE(c.cash_error_count,0)>0 THEN NULL ELSE COALESCE(c.verified_cash,0) END verified_cash,
            CASE WHEN b.invoice_id IS NULL THEN NULL ELSE COALESCE(c.unverified_cash_count,0) END unverified_cash_count,
            CASE WHEN b.invoice_id IS NULL THEN NULL ELSE COALESCE(c.cash_error_count,0) END cash_error_count,
            COALESCE(d.issues,0) payroll_issue_count,
            CASE WHEN b.audit_state='ERROR' OR COALESCE(c.cash_error_count,0)>0 OR COALESCE(d.errors,0)>0 THEN 'ERROR'
                WHEN b.audit_state='UNVERIFIED' OR COALESCE(c.unverified_cash_count,0)>0 OR COALESCE(d.issues,0)>0 OR COALESCE(b.payroll_count,0)=0 THEN 'UNVERIFIED'
                WHEN b.audit_state='REVIEW' THEN 'REVIEW' ELSE 'MATCHED' END audit_state,
            CASE WHEN b.audit_state<>'MATCHED' THEN b.reason WHEN COALESCE(c.cash_error_count,0)>0 THEN 'CASH_JOURNAL_MISMATCH'
                WHEN COALESCE(c.unverified_cash_count,0)>0 THEN 'CASH_JOURNAL_UNVERIFIED' WHEN COALESCE(d.issues,0)>0 THEN 'PAYROLL_DELTA_UNVERIFIED'
                WHEN COALESCE(b.payroll_count,0)=0 THEN 'NO_FINALIZED_PAYROLL_LINK' ELSE 'EXPLICIT_LINKS_ONLY' END reason
            FROM ($base) b LEFT JOIN ($summary) c ON c.invoice_id=b.invoice_id
            LEFT JOIN (SELECT run_id,student_id,SUM(audit_state IN ('ERROR','UNVERIFIED')) issues,SUM(audit_state='ERROR') errors FROM ($delta) dd GROUP BY run_id,student_id) d ON d.run_id=b.run_id AND d.student_id=b.student_id";
    }

    private static function intervals(int $a):string
    {
        // A running maximum, rather than LAG(end), detects nested overlaps.
        return "SELECT t.id,t.student_id,t.service_id,t.related_id,t.effective_from,DATE_ADD(t.effective_to,INTERVAL 1 DAY) effective_to,
            CASE WHEN t.previous_end>=t.effective_from THEN 'ERROR' ELSE 'REVIEW' END audit_state,
            CASE WHEN t.previous_end>=t.effective_from THEN 'OVERLAPPING_ASSIGNMENTS' ELSE 'UNVERIFIED_SERVICE_GAP' END reason
            FROM (SELECT x.*,
              MAX(COALESCE(x.effective_to,'9999-12-31')) OVER(PARTITION BY x.student_id ORDER BY x.effective_from,x.id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) previous_end,
              LAG(x.id) OVER(PARTITION BY x.student_id ORDER BY x.effective_from,x.id) related_id
              FROM service_assignment_effective_dates x WHERE x.agency_id=$a) t
            WHERE t.previous_end>=t.effective_from OR DATEDIFF(t.effective_from,t.previous_end)>1";
    }
    private static function source(int $a,string $key):string
    {
        switch($key){
        case 'fm-01': return "SELECT e.*,1 effect_count,'detail' group_dimension FROM (".self::effects($a).") e";
        case 'fm-10': return self::delta($a);
        case 'fm-02':
            return "SELECT x.id,x.student_id,x.service_id,x.driver_id,".self::names('x').",".self::run('x').",
                x.effective_from,x.effective_to,DATEDIFF(x.effective_to,x.effective_from) calendar_days,x.vehicle_class,x.distance_km,x.rate_source,
                ".self::json('x.evidence_json','$.feeSource')." fee_source,x.parent_monthly_irr parent_monthly,x.driver_monthly_irr driver_monthly,x.parent_delta_irr parent_delta,x.payroll_gross_irr gross,
                ".self::json('x.evidence_json','$.grossExact')." gross_exact,
                CASE WHEN x.effective_from>=x.effective_to THEN 'ERROR' WHEN (x.driver_id IS NOT NULL AND (x.vehicle_class IS NULL OR x.vehicle_class NOT IN (1,2,3))) OR ".self::json('x.evidence_json','$.grossExact')." IS NULL THEN 'UNVERIFIED' ELSE 'RECORDED' END audit_state
                FROM financial_reconstruction_lines x".self::runJoin('x').self::joins('x')." WHERE x.agency_id=$a";
        case 'fm-03':
            return "SELECT CONCAT(m.payroll_line_id,':',m.service_ord,':',m.member_ord) id,m.*,
                CASE WHEN m.student_id IS NULL OR m.service_id IS NULL OR m.gross IS NULL OR m.active_days IS NULL OR m.service_days IS NULL OR m.policy_version IS NULL OR (m.gross_evidence IS NULL AND (m.tariff_evidence IS NULL OR m.tariff_evidence='null')) THEN 'UNVERIFIED'
                WHEN m.active_days<0 OR m.service_days<0 THEN 'ERROR' ELSE 'RECORDED' END audit_state FROM (".self::members($a).") m";
        case 'fm-04': return self::payrollCheck($a);
        case 'fm-05':
            return "SELECT CONCAT('run:',r.id) id,r.id run_id,r.source_type,r.source_id,NULL student_id,NULL service_id,DATE(r.created_at) effective_from,r.status run_status,'REVIEW' audit_state,'RECONSTRUCTION_NOT_APPLIED' reason FROM financial_reconstruction_runs r WHERE r.agency_id=$a AND r.status<>'applied'
                UNION ALL SELECT CONCAT('event:',e.id),NULL,'service_event',e.id,e.student_id,e.service_id,e.effective_from,e.status,'REVIEW','EVENT_REQUIRES_FINANCIAL_REVIEW'
                FROM school_service_change_events e WHERE e.agency_id=$a AND e.status='applied' AND JSON_UNQUOTE(JSON_EXTRACT(e.impact_json,'$.requiresFinancialReconciliation'))='true'
                UNION ALL SELECT CONCAT('adjustment:',s.id),NULL,'service_adjustment',s.change_event_id,s.student_id,e.service_id,e.effective_from,s.status,'REVIEW','PENDING_SERVICE_ADJUSTMENT'
                FROM school_service_change_adjustments s JOIN school_service_change_events e ON e.id=s.change_event_id AND e.agency_id=s.agency_id WHERE s.agency_id=$a AND s.status='pending'";
        case 'fm-06':
            // A nonempty service array is not evidence that any valid member
            // was stored. Count the same documentary rows used by FM-03.
            $members=self::members($a);
            $missingPolicy="(NULLIF(TRIM(p.policy_version),'') IS NULL OR p.total_deductions IS NULL OR p.net_earned IS NULL OR p.deductible_gross IS NULL OR p.exempt_gross IS NULL)";
            return "SELECT p.id,p.payroll_id,p.document_no,p.document_status,p.policy_version,p.source_mode,p.driver_id,p.driver_name,p.effective_from,p.effective_to,p.earned gross,'UNVERIFIED' audit_state,
                CASE WHEN $missingPolicy THEN 'MISSING_POLICY_SNAPSHOT'
                    WHEN p.source_mode IS NULL OR p.details_json IS NULL OR NOT JSON_VALID(p.details_json) THEN 'MISSING_MEMBER_SNAPSHOT'
                    WHEN COALESCE(m.n,0)=0 THEN 'MISSING_MEMBER_ROWS' ELSE 'INCOMPLETE_MEMBER_EVIDENCE' END reason
                FROM (".self::payrollBase($a).") p
                LEFT JOIN (SELECT payroll_line_id,COUNT(*) n,SUM(CASE WHEN student_id IS NULL OR service_id IS NULL OR gross IS NULL OR active_days IS NULL OR service_days IS NULL OR active_days<0 OR service_days<0
                    OR (NULLIF(TRIM(gross_evidence),'') IS NULL AND (tariff_evidence IS NULL OR JSON_TYPE(tariff_evidence)='NULL' OR JSON_LENGTH(tariff_evidence)=0)) THEN 1 ELSE 0 END) incomplete
                    FROM ($members) mm GROUP BY payroll_line_id) m ON m.payroll_line_id=p.id
                WHERE $missingPolicy OR p.source_mode IS NULL OR p.details_json IS NULL OR NOT JSON_VALID(p.details_json)
                    OR (p.source_mode='assignment_estimate' AND ((COALESCE(m.n,0)=0 AND p.earned<>0) OR COALESCE(m.incomplete,0)>0))";
        case 'fm-07':
            $cash=DriverPaymentEvidence::union($a);$base=self::delta($a);
            // Use one evidence predicate for both the amount and the invalid
            // count; a missing reference must never look like unpaid cash.
            $valid="j.id IS NOT NULL AND f.document_id=j.id AND c.source_id IS NOT NULL AND c.driver_id=s.driver_id AND c.signed_amount=s.amount_irr AND c.cash_date=s.payment_date AND j.total_amount=ABS(s.amount_irr) AND NULLIF(TRIM(c.reference_no),'') IS NOT NULL AND d.driver_id=s.driver_id AND ((d.net_delta_irr>0 AND s.amount_irr>0) OR (d.net_delta_irr<0 AND s.amount_irr<0))";
            $settle="SELECT s.adjustment_id,SUM(CASE WHEN $valid THEN s.amount_irr ELSE 0 END) settled,
                SUM(CASE WHEN $valid THEN 0 ELSE 1 END) invalid_settlements
                FROM finalized_payroll_adjustment_settlements s JOIN financial_reconstruction_finalized_payroll_deltas d ON d.id=s.adjustment_id AND d.agency_id=s.agency_id
                LEFT JOIN ($cash) c ON BINARY c.resource=BINARY s.source_resource AND c.source_id=s.source_id
                LEFT JOIN accounting_documents j ON j.id=s.accounting_document_id AND j.agency_id=s.agency_id AND j.status='approved'
                LEFT JOIN financial_postings f ON f.agency_id=s.agency_id AND BINARY f.resource=BINARY s.source_resource AND f.source_id=s.source_id WHERE s.agency_id=$a GROUP BY s.adjustment_id";
            return "SELECT b.*,COALESCE(s.settled,0) settled,COALESCE(s.invalid_settlements,0) invalid_settlements,
                CASE WHEN b.audit_state IN ('ERROR','UNVERIFIED') OR COALESCE(s.invalid_settlements,0)>0 OR ABS(COALESCE(s.settled,0))>ABS(b.net_delta) THEN NULL ELSE b.net_delta-COALESCE(s.settled,0) END remaining,
                CASE WHEN b.audit_state='ERROR' THEN 'ERROR' WHEN b.audit_state='UNVERIFIED' OR COALESCE(s.invalid_settlements,0)>0 OR ABS(COALESCE(s.settled,0))>ABS(b.net_delta) THEN 'UNVERIFIED' WHEN b.net_delta=COALESCE(s.settled,0) THEN 'MATCHED' ELSE 'REVIEW' END settlement_state
                FROM ($base) b LEFT JOIN ($settle) s ON s.adjustment_id=b.id WHERE b.net_delta<>COALESCE(s.settled,0) OR COALESCE(s.invalid_settlements,0)>0 OR b.audit_state IN ('ERROR','UNVERIFIED')";
        case 'fm-08': case 'fm-09': return self::invoices($a);
        case 'fm-14': return self::chain($a);
        case 'fm-11':
            $effects=self::effects($a);
            $oldParent=self::num('l.evidence_json','$.oldParentMonthlyIrr');$newParent=self::num('l.evidence_json','$.newParentMonthlyIrr');
            $oldDriver=self::num('l.evidence_json','$.oldDriverMonthlyIrr');$newDriver=self::num('l.evidence_json','$.newDriverMonthlyIrr');
            return "SELECT CONCAT('rate:',p.id) id,p.subject_id student_id,p.service_id,c.driver_id,p.effective_date effective_from,NULL effective_to,p.subject_type,p.old_class,p.new_class,p.old_monthly_irr old_amount,p.new_monthly_irr new_amount,
                CAST(p.new_monthly_irr AS DECIMAL(30,0))-CAST(p.old_monthly_irr AS DECIMAL(30,0)) gross_delta,p.fee_source,c.id source_id,".self::names('p').",
                CASE WHEN p.applied_at IS NULL THEN 'REVIEW' ELSE 'RECORDED' END audit_state,r.id run_id,NULL payroll_id,NULL contract_id,NULL invoice_id,
                'monthly_rate' effect_kind,NULL parent_posted,NULL posted_payroll_gross,NULL net_delta,'NOMINAL_RATE_ONLY' reason
                FROM vehicle_class_rate_periods p JOIN vehicle_class_changes c ON c.id=p.change_id AND c.agency_id=p.agency_id
                LEFT JOIN financial_reconstruction_runs r ON r.agency_id=p.agency_id AND r.source_type='student_distance' AND r.source_id=c.id AND r.status='applied'
                LEFT JOIN students st ON st.id=p.subject_id AND st.agency_id=p.agency_id LEFT JOIN services sv ON sv.id=p.service_id AND sv.agency_id=p.agency_id
                LEFT JOIN drivers dr ON dr.id=c.driver_id AND dr.agency_id=p.agency_id WHERE p.agency_id=$a AND p.subject_type IN ('student_debt','driver_pay')
                UNION ALL
                SELECT CONCAT('segment:',l.id,':',k.subject_type),l.student_id,l.service_id,l.driver_id,l.effective_from,l.effective_to,k.subject_type,l.vehicle_class,l.vehicle_class,
                CASE WHEN k.subject_type='student_debt' THEN $oldParent ELSE $oldDriver END,
                CASE WHEN k.subject_type='student_debt' THEN $newParent ELSE $newDriver END,
                CASE WHEN k.subject_type='student_debt' THEN $newParent-$oldParent ELSE $newDriver-$oldDriver END,l.rate_source,r.source_id,".self::names('l').",
                CASE WHEN (k.subject_type='student_debt' AND ($oldParent IS NULL OR $newParent IS NULL)) OR (k.subject_type='driver_pay' AND ($oldDriver IS NULL OR $newDriver IS NULL)) THEN 'UNVERIFIED' ELSE 'RECORDED' END,
                l.run_id,NULL,NULL,NULL,'monthly_rate',NULL,NULL,NULL,'HISTORICAL_RATE_SEGMENT'
                FROM financial_reconstruction_lines l".self::runJoin('l').self::joins('l')."
                CROSS JOIN (SELECT 'student_debt' subject_type UNION ALL SELECT 'driver_pay') k
                WHERE l.agency_id=$a AND r.source_type='student_distance' AND JSON_UNQUOTE(JSON_EXTRACT(l.evidence_json,'$.multiSegment'))='true'
                UNION ALL
                SELECT b.id,b.student_id,b.service_id,b.driver_id,b.effective_from,b.effective_to,b.effect_kind,NULL,NULL,NULL,NULL,NULL,NULL,b.source_id,b.student_name,b.service_name,b.driver_name,
                b.audit_state,b.run_id,b.payroll_id,b.contract_id,b.invoice_id,b.effect_kind,b.parent_posted,b.gross_delta,b.net_delta,b.reason
                FROM ($effects) b";
        case 'fm-12': return self::intervals($a);
        case 'fm-13':
            return "SELECT x.id,x.run_id,x.source_type,x.source_id,r.status run_status,r.version,DATE(x.created_at) effective_from,x.action,x.user_id,x.evidence_hash,
                CASE WHEN x.evidence_hash IS NULL OR r.id IS NULL THEN 'UNVERIFIED' ELSE 'RECORDED' END audit_state FROM financial_reconstruction_audit x
                LEFT JOIN financial_reconstruction_runs r ON r.id=x.run_id AND r.agency_id=x.agency_id WHERE x.agency_id=$a";
        default: throw new \LogicException('Unregistered audit source');
        }
    }

    /** Parse only exact stored integer fractions; fail closed on overflow. */
    private static function fraction(mixed $v):Fraction
    {
        if(!is_string($v)||!preg_match('/^(-?[0-9]{1,19})\/([1-9][0-9]{0,18})$/D',$v,$m))throw new \InvalidArgumentException('Missing fraction');
        $n=filter_var($m[1],FILTER_VALIDATE_INT);$d=filter_var($m[2],FILTER_VALIDATE_INT);
        if($n===false||$d===false)throw new \OverflowException('Fraction overflow');
        return new Fraction($n,$d);
    }
    public static function rounding(array $r):array
    {
        if($r['audit_state']==='ERROR')return ['ERROR','DELTA_CONSERVATION_FAILED'];
        try{
            $old=self::fraction($r['before_exact']??null);$new=self::fraction($r['after_exact']??null);
            $oldRounded=MoneyRoundingPolicy::roundFinal($old);$newRounded=MoneyRoundingPolicy::roundFinal($new);
            if(DecimalSum::subtract((string)$oldRounded,(string)$r['old_amount'])!=='0'||DecimalSum::subtract((string)$newRounded,(string)$r['new_amount'])!=='0'){
                // DB BIGINT is integer text; tolerate only zero decimal scale, not a financial difference.
                if(!preg_match('/^0(?:\.0+)?$/D',DecimalSum::subtract((string)$oldRounded,(string)$r['old_amount']))||
                   !preg_match('/^0(?:\.0+)?$/D',DecimalSum::subtract((string)$newRounded,(string)$r['new_amount'])))return ['ERROR','FINAL_ROUNDING_MISMATCH'];
            }
            if($r['audit_state']==='UNVERIFIED')return ['UNVERIFIED','SOURCE_NOT_VERIFIED'];
            return [$old->den===1&&$new->den===1?'MATCHED':'ALLOWED_ROUNDING','EXACT_POLICY_MATCH'];
        }catch(\InvalidArgumentException|\OverflowException|\TypeError $e){return ['UNVERIFIED','EXACT_FRACTION_MISSING_OR_OVERFLOW'];}
    }

    /** Complete-run rounding proof, not a row-local rounding guess. Use
     * insertion/preview order because the canonical allocation tie-break
     * uses the original zero-based plan indices, not database primary keys. */
    public static function runProof(int $uid,int $aid,int $run):array
    {
        ReportRegistry::authorize($uid,$aid,'fm-10');
        return ReportEngine::snapshot(static function(PDO $p)use($aid,$run){
            $q=$p->prepare('SELECT id,source_type,source_id,version,status,evidence_hash,preview_json FROM financial_reconstruction_runs WHERE agency_id=? AND id=?');
            $q->execute([$aid,$run]);$meta=$q->fetch(PDO::FETCH_ASSOC);
            if(!$meta)throw new AuthException(404,'بازسازی یافت نشد.','NOT_FOUND');
            $preview=json_decode($meta['preview_json'],true,512,JSON_THROW_ON_ERROR);
            unset($meta['preview_json']);
            $q=$p->prepare('SELECT id,student_id,service_id,driver_id,effective_from,effective_to,parent_delta_irr,payroll_gross_irr,evidence_json FROM financial_reconstruction_lines WHERE agency_id=? AND run_id=? ORDER BY id LIMIT 20001');
            $q->execute([$aid,$run]);$lines=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($lines)>20000)throw new AuthException(422,'بازسازی بیش از ظرفیت کنترل یکپارچه است؛ گزارش ردیفی را دریافت کنید.','AUDIT_RUN_LIMIT');
            $result=['run'=>$meta,'audit_state'=>'UNVERIFIED','reason'=>'MISSING_COMPLETE_PLAN','rows'=>[],'scope'=>'stored_plan_rounding_only'];
            if($meta['status']!=='applied'||!$lines||!is_array($preview))return $result;
            $kind=$meta['source_type'];$multi=$kind==='student_distance'&&!empty($preview['multiSegment']);
            if($kind==='driver_change')$plan=$preview['lines']??null;
            elseif($multi)$plan=$preview['historicalSegments']??null;
            elseif($kind==='student_distance'&&count($lines)===1&&isset($preview['days'],$preview['historicalEvidence']['newDriver']))$plan=[[
                'from'=>$preview['input']['effectiveDate']??null,'to'=>isset($preview['historicalEnd'])?\ServiceYar\Domain\EffectiveDatedFinancialTimeline::next($preview['historicalEnd']):null,
                'grossExact'=>(string)(new Fraction((int)$preview['historicalEvidence']['newDriver']))->mul(new Fraction((int)$preview['days'],30)),
                'grossIrr'=>null,'parentDeltaIrr'=>$preview['delta']??null,
            ]];
            else return $result;
            if(!is_array($plan)||!array_is_list($plan)||count($plan)!==count($lines))return $result;
            $groups=[];$parents=[];$expected=[];$actual=[];$errors=0;$fractional=false;
            try{
                foreach($lines as $i=>$line){
                    $stored=json_decode($line['evidence_json'],true,512,JSON_THROW_ON_ERROR);$original=$plan[$i];
                    if(!is_array($original)||!is_array($stored)||($original['from']??null)!==$line['effective_from']||($original['to']??null)!==$line['effective_to']
                        ||($kind==='driver_change'&&((int)($original['studentId']??0)!==(int)$line['student_id']||(int)($original['serviceId']??0)!==(int)$line['service_id']||(int)($original['driverId']??0)!==(int)$line['driver_id']))
                        ||($kind==='student_distance'&&((int)($preview['student']['id']??0)!==(int)$line['student_id']||(int)($preview['service']['id']??0)!==(int)$line['service_id']||(int)($preview['driver']??0)!==(int)$line['driver_id'])))
                        return $result+['detail'=>'PLAN_IDENTITY_NOT_VERIFIED'];
                    $exact=self::fraction($original['grossExact']??null);
                    if((string)$exact!==(string)self::fraction($stored['grossExact']??null))return $result+['detail'=>'PLAN_FRACTION_NOT_VERIFIED'];
                    $fractional=$fractional||$exact->den!==1;
                    $driver=(int)$line['driver_id'];
                    if($driver===0){
                        if($exact->num!==0)return $result+['detail'=>'NO_DRIVER_NONZERO_EXACT'];
                        $expected[$i]=0;
                    }else $groups[$driver][$i]=$exact;
                    if($multi){
                        $parent=self::fraction($original['parentExact']??null);
                        if((string)$parent!==(string)self::fraction($stored['parentExact']??null))return $result+['detail'=>'PARENT_FRACTION_NOT_VERIFIED'];
                        $parents[$i]=$parent;$fractional=$fractional||$parent->den!==1;
                    }
                    $actual[$i]=['id'=>$line['id'],'student_id'=>$line['student_id'],'service_id'=>$line['service_id'],'driver_id'=>$line['driver_id'],
                        'effective_from'=>$line['effective_from'],'effective_to'=>$line['effective_to'],'gross_exact'=>(string)$exact,
                        'posted_gross'=>(string)$line['payroll_gross_irr'],'posted_parent'=>(string)$line['parent_delta_irr']];
                }
                $allocation=static function(array $parts):array{
                    $total=new Fraction(0);foreach($parts as $part)$total=$total->add($part);
                    return MoneyRoundingPolicy::allocateRemainder($parts,$total);
                };
                foreach($groups as $parts)foreach($allocation($parts) as $i=>$value)$expected[$i]=$value;
                $expectedParent=$parents?$allocation($parents):[];
                foreach($actual as $i=>&$row){
                    $row['expected_gross']=(string)$expected[$i];$row['expected_parent']=isset($expectedParent[$i])?(string)$expectedParent[$i]:null;
                    $row['gross_difference']=DecimalSum::subtract($row['posted_gross'],$row['expected_gross']);
                    $row['parent_difference']=$row['expected_parent']===null?null:DecimalSum::subtract($row['posted_parent'],$row['expected_parent']);
                    $bad=$row['gross_difference']!=='0'||($row['parent_difference']!==null&&$row['parent_difference']!=='0');
                    $row['audit_state']=$bad?'ERROR':'MATCHED';if($bad)$errors++;
                }unset($row);
                return array_replace($result,['rows'=>array_values($actual),'audit_state'=>$errors?'ERROR':($fractional?'ALLOWED_ROUNDING':'MATCHED'),
                    'reason'=>$errors?'ALLOCATED_RIAL_MISMATCH':'EXACT_ALLOCATION_MATCH','error_count'=>$errors]);
            }catch(\InvalidArgumentException|\OverflowException|\TypeError|\LogicException $e){return $result+['detail'=>'INVALID_OR_OVERFLOWING_EXACT_EVIDENCE'];}
        });
    }

    /** Existing operational payroll API exposes some whole-rial amounts as
     * floats. Accept only exactly representable integral values; never round
     * an imprecise candidate into an apparently exact audit result. */
    private static function wholeCandidate(mixed $v):?string
    {
        if(is_float($v)){
            if(!is_finite($v)||abs($v)>9007199254740991||floor($v)!==$v)return null;
            return (string)(int)$v;
        }
        if((is_int($v)||is_string($v))&&preg_match('/^(-?[0-9]{1,18})(?:\.0{1,2})?$/D',(string)$v,$m))return $m[1];
        return null;
    }
    private const COMPARE_COLUMNS=['driver_id'=>'شناسه راننده','driver_name'=>'راننده','audit_state'=>'نتیجه','reason'=>'علت',
        'stored_policy'=>'سیاست سند','candidate_policy'=>'سیاست موتور فعلی','stored_gross'=>'مبنای سند','candidate_gross'=>'مبنای موتور','gross_difference'=>'اختلاف مبنا',
        'stored_deductions'=>'کسورات سند','candidate_deductions'=>'کسورات موتور','deduction_difference'=>'اختلاف کسورات',
        'stored_net'=>'خالص سند','candidate_net'=>'خالص موتور','net_difference'=>'اختلاف خالص','stored_salary'=>'حقوق سند',
        'stored_paid'=>'پرداخت در سند','candidate_paid'=>'پرداخت موتور','paid_difference'=>'اختلاف پرداخت'];
    private const COMPARE_MONEY=['stored_gross','candidate_gross','gross_difference','stored_deductions','candidate_deductions','deduction_difference',
        'stored_net','candidate_net','net_difference','stored_salary','stored_paid','candidate_paid','paid_difference'];

    public static function comparePayroll(int $uid,int $aid,int $id):array
    {
        ReportRegistry::authorize($uid,$aid,'fm-04');
        return ReportEngine::snapshot(static function(PDO $p)use($uid,$aid,$id){
            $data=\ServiceYar\Domain\PayrollDocuments::auditComparisonBasis($p,$uid,$aid,$id);
            $posted=[];$candidate=[];$items=[];$counts=['MATCHED'=>0,'REVIEW'=>0,'UNVERIFIED'=>0];
            foreach($data['posted'] as $row){
                $did=(int)$row['driver_id'];if(isset($posted[$did]))throw new AuthException(409,'شناسه راننده در سند تکراری است.','AUDIT_DUPLICATE_DRIVER');
                $posted[$did]=$row;
            }
            foreach($data['candidate'] as $row){
                $did=(int)$row['id'];if(isset($candidate[$did]))throw new AuthException(409,'شناسه راننده در برآورد تکراری است.','AUDIT_DUPLICATE_DRIVER');
                // Drivers outside an intentionally selected document are not
                // automatically missing liabilities. Show meaningful candidates.
                if(isset($posted[$did])||!empty($row['service_details'])||!empty($row['earned'])||!empty($row['paid']))$candidate[$did]=$row;
            }
            $ids=array_unique([...array_keys($posted),...array_keys($candidate)]);sort($ids,SORT_NUMERIC);
            foreach($ids as $did){
                $old=$posted[$did]??null;$now=$candidate[$did]??null;
                $policy=$now['policy_version']??$now['deduction_origin']??null;
                $row=['driver_id'=>$did,'driver_name'=>$old['driver_name']??trim(($now['first_name']??'').' '.($now['last_name']??'')),
                    'stored_policy'=>$old['policy_version']??null,'candidate_policy'=>$policy,
                    'stored_salary'=>$old['salary']??null,'audit_state'=>'REVIEW','reason'=>'CURRENT_ENGINE_CANDIDATE'];
                $safe=$old!==null&&$now!==null&&!$data['blocking']&&!empty($old['policy_version'])&&is_string($policy)
                    &&empty($now['recorded_basis_review_required']);
                if($data['basis']==='current_engine_estimate'&&empty($now['estimate_requires_confirmation']))$safe=false;
                $different=false;
                foreach(['gross'=>'earned','deductions'=>'total_deductions','net'=>'net_earned','paid'=>'paid'] as $label=>$field){
                    $stored=$old[$field]??null;$computed=self::wholeCandidate($now[$field]??null);
                    $row['stored_'.$label]=$stored;
                    $row['candidate_'.$label]=$computed;
                    $valid=$stored!==null&&preg_match('/^-?[0-9]+(?:\.[0-9]{1,2})?$/D',(string)$stored)&&$computed!==null;
                    $safe=$safe&&$valid;
                    $difference=$valid?DecimalSum::subtract($computed,(string)$stored):null;
                    $row[match($label){'deductions'=>'deduction_difference',default=>$label.'_difference'}]=$difference;
                    if($difference!==null&&!preg_match('/^0(?:\.0+)?$/D',$difference))$different=true;
                }
                if(!$safe){
                    $row['audit_state']='UNVERIFIED';$row['reason']=$data['blocking']?'ENGINE_BLOCKED':($old===null?'NOT_IN_DOCUMENT':($now===null?'NO_ENGINE_CANDIDATE':'MISSING_EXACT_OR_POLICY_EVIDENCE'));
                    // An unsafe comparison may show source values, never a
                    // definitive difference or an inferred zero.
                    foreach(['gross_difference','deduction_difference','net_difference','paid_difference'] as $field)$row[$field]=null;
                }elseif($old['policy_version']!==$policy){
                    $row['reason']='POLICY_VERSION_DIFFERS';
                }elseif($different)$row['reason']='CURRENT_VALUES_DIFFER';
                else{$row['audit_state']='MATCHED';$row['reason']='VALUES_MATCH_ONLY';}
                $counts[$row['audit_state']]++;$items[]=$row;
            }
            $note='مقایسه مستقل با مسیر محاسبات فعلی یا مجوز مستند همان سند؛ تطابق عددی اثبات نرخ تاریخی یا کارکرد واقعی نیست. اختلاف، مجوز تغییر سند نیست. تعدیلات قطعی مستقل در FM-01 و FM-07 گزارش می‌شوند.';
            $result=['document'=>$data['document'],'basis'=>$data['basis'],'blocking'=>$data['blocking'],'items'=>$items,'counts'=>$counts,'columns'=>self::COMPARE_COLUMNS,'note'=>$note];
            $result['summaryVersion']=hash('sha256',json_encode([$aid,$result],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
            return $result;
        });
    }
    public static function downloadComparison(int $uid,int $aid,int $id,string $format,string $expected):never
    {
        if(!in_array($format,['xlsx','csv','html'],true))throw new AuthException(422,'فرمت گزارش معتبر نیست.','INVALID_REPORT_QUERY');
        $data=self::comparePayroll($uid,$aid,$id);
        if(!hash_equals($data['summaryVersion'],$expected))throw new AuthException(409,'اطلاعات ممیزی تغییر کرده است. پیش‌نمایش را تازه کنید.','REPORT_PREVIEW_STALE');
        $file=ReportOutput::build($format,self::COMPARE_COLUMNS,$data['items'],count($data['items']),self::COMPARE_MONEY,[],
            $data['note'].' | سند '.$id.' | '.$data['basis'].' | موارد مسدود: '.count($data['blocking']));
        ReportOutput::download($file,'payroll-engine-audit-'.$id.'.'.$format,$format);
    }

    /** Reuse the exact policy for the whole tenant without retaining all rows. */
    private static function roundingHealth(PDO $pdo,int $aid):array
    {
        $base=self::delta($aid);$counts=['ERROR'=>0,'UNVERIFIED'=>0,'REVIEW'=>0];
        foreach(ReportEngine::rows($pdo,['sql'=>"SELECT audit_state,old_amount,new_amount,before_exact,after_exact FROM ($base) q",'params'=>[]]) as $row){
            [$state]=self::rounding($row);
            if(isset($counts[$state]))$counts[$state]++;
        }
        return $counts;
    }

    public static function plan(int $uid,int $aid,string $key,array $d,array $filter):array
    {
        $invalid=static function():never{throw new AuthException(422,'فیلتر یا ستون ممیزی معتبر نیست.','INVALID_REPORT_QUERY');};
        $a=$aid;$raw=$filter['columns']??implode(',',$d['default']);
        if(!is_string($raw))$invalid();
        $cols=explode(',',$raw);
        if(count(array_unique($cols))!==count($cols)||array_diff($cols,array_keys($d['columns'])))$invalid();
        $sort=$filter['sortBy']??'id';$dir=$filter['sortDir']??'desc';
        if(!is_string($sort)||!isset($d['columns'][$sort])||!is_string($dir)||!in_array(strtolower($dir),['asc','desc'],true))$invalid();
        if($key==='fm-10'&&in_array($sort,['audit_state','rounding_note'],true))$invalid();
        $order=$key==='fm-07'&&$sort==='audit_state'?'settlement_state':($key==='fm-08'&&$sort==='expected_delta'?'expected_contract_delta':($key==='fm-08'&&$sort==='posted_delta'?'expected_delta':$sort));
        $params=[];$where=[];$q=[];$rowSql=null;
        foreach($filter as $name=>$value){
            if(in_array($name,['resource','agencyId','agency_id','format','columns','sortBy','sortDir','page','limit','summaryVersion'],true)||$value==='')continue;
            if(!in_array($name,$d['filters'],true)||!is_scalar($value))$invalid();
            $q[$name]=(string)$value;
        }
        foreach(['dateFrom','dateTo'] as $name)if(isset($q[$name])&&!OperationsService::validDate($q[$name]))$invalid();
        if(isset($q['dateFrom'],$q['dateTo'])&&$q['dateFrom']>$q['dateTo'])$invalid();
        foreach(['studentId'=>'student_id','serviceId'=>'service_id','driverId'=>'driver_id','runId'=>'run_id','payrollId'=>'payroll_id','contractId'=>'contract_id','invoiceId'=>'invoice_id'] as $name=>$col)
            if(isset($q[$name])){if(!preg_match('/^[1-9][0-9]{0,17}$/D',$q[$name]))$invalid();$where[]="r.$col=:$name";$params[$name]=$q[$name];}
        if(isset($q['schoolName'])){if(mb_strlen($q['schoolName'])>255)$invalid();$where[]='r.school_snapshot=:schoolName';$params['schoolName']=$q['schoolName'];}
        if(isset($q['effectKind'])){if(!in_array($q['effectKind'],$key==='fm-01'?['payroll_adjustment','parent_receivable']:['payroll_adjustment','parent_receivable','monthly_rate'],true))$invalid();$where[]='r.effect_kind=:effectKind';$params['effectKind']=$q['effectKind'];}
        if(isset($q['groupDimension'])&&($key!=='fm-01'||!isset($q['runId'])||!isset(self::EFFECT_GROUPS[$q['groupDimension']])))$invalid();
        if($key!=='fm-15'){
            $interval=in_array($key,['fm-01','fm-02','fm-03','fm-04','fm-06','fm-07','fm-10','fm-12'],true);
            if(isset($q['dateFrom'])){$where[]=in_array($key,['fm-01','fm-11'],true)?'COALESCE(r.effective_to,DATE_ADD(r.effective_from,INTERVAL 1 DAY))>:dateFrom':($interval?'(r.effective_to IS NULL OR r.effective_to>:dateFrom)':'r.effective_from>=:dateFrom');$params['dateFrom']=$q['dateFrom'];}
            if(isset($q['dateTo'])){$where[]='r.effective_from<=:dateTo';$params['dateTo']=$q['dateTo'];}
            $sql=self::source($a,$key);
        }else{
            // Independent counts, not a single misleading pass/fail score.
            $parts=[];$i=0;
            foreach(['fm-01'=>'POSTED_EFFECTS','fm-02'=>'RECONSTRUCTION_SEGMENTS','fm-03'=>'MEMBER_EVIDENCE','fm-04'=>'PAYROLL_INTERNAL_CONSERVATION','fm-05'=>'PENDING_FINANCIAL_REVIEW','fm-06'=>'MISSING_PAYROLL_EVIDENCE','fm-07'=>'ADJUSTMENT_SETTLEMENTS','fm-08'=>'CONTRACT_AMENDMENTS','fm-09'=>'DEBT_INVOICE_CHAIN','fm-10'=>'STORED_DELTA_CONSERVATION','fm-11'=>'TARIFF_TRANSITIONS','fm-12'=>'ASSIGNMENT_TIMELINE','fm-13'=>'RECONSTRUCTION_HISTORY','fm-14'=>'CASH_JOURNAL_CHAIN'] as $source=>$label){
                $i++;$s=self::source($a,$source);$state=$source==='fm-07'?'z.settlement_state':'z.audit_state';
                $parts[]="SELECT $i id,'$label' check_name,COUNT(*) issue_count,COALESCE(SUM($state='ERROR'),0) error_count,COALESCE(SUM($state='UNVERIFIED'),0) unverified_count,COALESCE(SUM($state='REVIEW'),0) review_count,
                    CASE WHEN SUM($state='ERROR')>0 THEN 'ERROR' WHEN SUM($state='UNVERIFIED')>0 THEN 'UNVERIFIED' WHEN COUNT(*)=0 THEN 'NO_FINDINGS' ELSE 'REVIEW' END audit_state,'INDEPENDENT_DOCUMENTARY_CHECK' reason
                    FROM ($s) z WHERE $state NOT IN ('MATCHED','RECORDED')";
            }
            $i++;
            // Fixed placeholder is replaced only with server-computed counts
            // inside the same read snapshot as the report rows.
            $parts[]="SELECT $i id,'EXACT_ROUNDING_POLICY' check_name,0 issue_count,0 error_count,0 unverified_count,0 review_count,'NO_FINDINGS' audit_state,'EXACT_ROUNDING_PLACEHOLDER' reason";
            $sql=implode(' UNION ALL ',$parts);
            $rowSql=static function(PDO $pdo,string $sql)use($a,$i):string{
                $c=self::roundingHealth($pdo,$a);$total=array_sum($c);
                $state=$c['ERROR']?'ERROR':($c['UNVERIFIED']?'UNVERIFIED':($total?'REVIEW':'NO_FINDINGS'));
                $original="SELECT $i id,'EXACT_ROUNDING_POLICY' check_name,0 issue_count,0 error_count,0 unverified_count,0 review_count,'NO_FINDINGS' audit_state,'EXACT_ROUNDING_PLACEHOLDER' reason";
                $resolved="SELECT $i id,'EXACT_ROUNDING_POLICY' check_name,$total issue_count,{$c['ERROR']} error_count,{$c['UNVERIFIED']} unverified_count,{$c['REVIEW']} review_count,'$state' audit_state,'EXISTING_ROUNDING_POLICY_CHECK' reason";
                return str_replace($original,$resolved,$sql);
            };
        }
        if(isset($q['groupDimension'])){
            $sql=self::effectGroups("SELECT r.* FROM ($sql) r".($where?' WHERE '.implode(' AND ',$where):''),$q['groupDimension']);
            $where=[];
        }
        $from=" FROM ($sql) r".($where?' WHERE '.implode(' AND ',$where):'');
        $labels=[];$money=[];$select=[];
        foreach($cols as $col){$labels[$col]=$d['columns'][$col]['label'];if($d['columns'][$col]['money'])$money[]=$col;
            $select[]=$key==='fm-10'&&$col==='rounding_note'?"NULL rounding_note":($key==='fm-07'&&$col==='audit_state'?'r.settlement_state audit_state':($key==='fm-08'&&$col==='expected_delta'?'r.expected_contract_delta expected_delta':($key==='fm-08'&&$col==='posted_delta'?'r.expected_delta posted_delta':'r.'.$col)));}
        $transform=null;
        if($key==='fm-10'){
            foreach(['audit_state','old_amount','new_amount','before_exact','after_exact'] as $field)$select[]="r.$field __audit_$field";
            $transform=static function(array $row)use($cols):array{
                $proof=[];foreach(['audit_state','old_amount','new_amount','before_exact','after_exact'] as $field){$proof[$field]=$row['__audit_'.$field];unset($row['__audit_'.$field]);}
                [$state,$note]=self::rounding($proof);
                if(in_array('audit_state',$cols,true))$row['audit_state']=$state;
                if(in_array('rounding_note',$cols,true))$row['rounding_note']=$note;
                return $row;
            };
        }
        // Amounts across runs and original documents are not additive by
        // default. Only independent row counts are summarized.
        $summary='SELECT COUNT(*) total';
        // Never net parent receivables against payroll or assume missing records equal zero.
        if($key==='fm-01'&&isset($q['runId'])){
            foreach(['parent_posted','gross_delta','deduction_delta','net_delta'] as $field){
                $kind=$field==='parent_posted'?'parent_receivable':'payroll_adjustment';
                $summary.=",CASE WHEN SUM(r.effect_kind='$kind' AND (r.audit_state IN ('ERROR','UNVERIFIED') OR r.$field IS NULL))>0 THEN NULL ELSE SUM(r.$field) END $field";
            }
        }
        return ['sql'=>'SELECT r.id __report_id,'.implode(',',$select).$from.' ORDER BY r.'.$order.' '.strtoupper($dir).',r.id DESC',
            'summarySql'=>$key==='fm-15'?'SELECT '.$i.' total':$summary.$from,'params'=>$params,'columns'=>$labels,'money'=>$money,'key'=>$key,'title'=>$d['title'],'note'=>$d['note'],'rowTransform'=>$transform,'rowSql'=>$rowSql];
    }
}
