<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\ReportAccountClasses;
use ServiceYar\Domain\OperationsService;
use ServiceYar\Domain\StudentBalance;
use ServiceYar\Domain\StudentInvoiceAdjustments;
use ServiceYar\Domain\VehicleClassSchema;
use ServiceYar\Database\Connection;

/**
 * Accounting reports use approved journal lines; operational reports are
 * separately labelled. No report posts documents, reprices contracts, or
 * estimates income from current service assignments.
 */
final class FinancialReportSource
{
    private const ACCOUNT=['id'=>'شناسه حساب','code'=>'کد حساب','account_name'=>'عنوان حساب','account_type'=>'طبقه حساب'];
    private const PERIOD=['dateFrom','dateTo'];
    private const JOURNAL=['id'=>'شناسه ردیف','document_id'=>'شناسه سند حسابداری','document_no'=>'شماره سند','document_date'=>'تاریخ سند','status'=>'وضعیت سند','code'=>'کد حساب','account_name'=>'عنوان حساب','description'=>'شرح','tracking_no'=>'پیگیری','debit'=>'بدهکار','credit'=>'بستانکار'];
    private const CURRENT='وضعیت فعلی؛ وضعیت تاریخی ابطال یا تغییرات از این گزارش استنباط نمی‌شود.';
    private static function d(string $title,array $fields,array $money,array $filters,string $note,array $extra=[]):array
    {
        $columns=[];
        foreach($fields as $key=>$label)$columns[$key]=['label'=>$label,'sql'=>'r.'.$key,'money'=>in_array($key,$money,true)];
        return ['title'=>$title,'module'=>'finance','columns'=>$columns,'default'=>array_keys($columns),'filters'=>$filters,
            'note'=>$note,'financialSource'=>true]+$extra;
    }
    public static function definitions():array
    {
        $accountFilters=[...self::PERIOD,'accountId','accountType'];
        return [
            'profit-by-school'=>self::dimension('school','سودآوری مستند به تفکیک مدرسه'),
            'profit-by-service'=>self::dimension('service','سودآوری مستند به تفکیک سرویس'),
            'profit-by-driver'=>self::dimension('driver','سودآوری مستند به تفکیک راننده'),
            'forecast-scenario'=>self::d('پیش‌بینی مالی بر مبنای سناریوی مستند',['id'=>'شناسه ردیف','scenario_id'=>'شناسه سناریو','scenario_title'=>'سناریو','expected_date'=>'تاریخ برآورد','description'=>'شرح فرض','evidence_reference'=>'مستند فرض','kind'=>'نوع مبلغ','income'=>'درآمد برآوردی','expense'=>'هزینه برآوردی','cash_in'=>'دریافت برآوردی','cash_out'=>'پرداخت برآوردی','commitment'=>'تعهد برآوردی','projected_profit'=>'نتیجه برآوردی'],['income','expense','cash_in','cash_out','commitment','projected_profit'],[...self::PERIOD,'scenarioId'],'فقط فرضیات صریح سناریوی انتخابی؛ هیچ مبلغی قطعی نیست. سود برآوردی برابر درآمد منهای هزینه فرضی است؛ دریافت و پرداخت و تعهدات جدا هستند.', ['evidenceRequired'=>true]),
            'wallet-observations'=>self::d('تاریخچه مشاهده و تغییر مانده کیف پول',['id'=>'شناسه رویداد','wallet_id'=>'کیف پول','party_type'=>'نوع مالک','party_name'=>'مالک فعلی در رویداد','prior_owner_type'=>'نوع مالک قبلی','prior_owner_id'=>'شناسه مالک قبلی','event_type'=>'نوع رویداد','recorded_at'=>'زمان ثبت','recorded_by'=>'کاربر ثبت‌کننده','before_balance'=>'مانده قبل','after_balance'=>'مانده بعد','balance_change'=>'تغییر مشاهده‌شده'],['before_balance','after_balance','balance_change'],[...self::PERIOD,'partyType','walletId'],'از زمان فعال شدن ثبت شواهد، فقط تغییرات واقعی مسیر ویرایش کیف پول ثبت می‌شود. مانده اولیه نامعلوم یا تغییر مالک، تراکنش نقدی محسوب نمی‌شود. مانده‌ها قابل جمع نیستند.', ['evidenceRequired'=>true]),
            'financial-snapshot-list'=>self::d('بایگانی تصاویر تأییدشده گزارش‌های مالی',['id'=>'شناسه بایگانی','resource'=>'نوع گزارش','title'=>'عنوان بایگانی','evidence_reference'=>'مرجع','recorded_at'=>'زمان مشاهده','recorded_by'=>'کاربر ثبت‌کننده','row_count'=>'تعداد ردیف','payload_hash'=>'اثر انگشت SHA-256'],[],self::PERIOD,'تصویر تغییرناپذیر گزارش در زمان ثبت؛ تاریخ سند با زمان مشاهده یکسان نیست. بایگانی گذشته‌ای که ثبت نشده بازسازی نمی‌شود.', ['evidenceRequired'=>true]),
            'account-class-history'=>self::d('تاریخچه ثبت طبقه‌بندی حساب‌ها',['id'=>'شناسه نسخه','recorded_at'=>'زمان ثبت نسخه','recorded_by'=>'کاربر ثبت‌کننده','classifications'=>'طبقه‌بندی‌های ثبت‌شده'],[],self::PERIOD,'تصویر طبقه‌بندی در زمان ثبت؛ وضعیت پیش از اولین ثبت قابل استنتاج نیست.', ['evidenceRequired'=>true]),
            'trial-balance'=>self::d('تراز آزمایشی',self::ACCOUNT+['opening'=>'مانده اول (بدهکار منهای بستانکار)','debit'=>'گردش بدهکار','credit'=>'گردش بستانکار','closing'=>'مانده پایان','closing_debit'=>'مانده بدهکار','closing_credit'=>'مانده بستانکار'],['opening','debit','credit','closing','closing_debit','closing_credit'],$accountFilters,'مبنای ثبت حسابداری (نه تأیید تکمیل همه ثبت‌های تعهدی): اسناد دارای وضعیت تأییدشده فعلی؛ مانده‌های تاریخی بر اساس تاریخ سند، نه تاریخ ثبت یا تأیید آن.'),
            'general-ledger'=>self::d('دفتر کل و گردش حساب‌ها',self::ACCOUNT+['opening'=>'مانده اول','debit'=>'گردش بدهکار','credit'=>'گردش بستانکار','closing'=>'مانده پایان'],['opening','debit','credit','closing'],$accountFilters,'مانده با علامت بدهکار مثبت؛ برای دفتر معین، حساب را در گزارش دفتر روزنامه انتخاب کنید.'),
            'accounting-journal'=>self::d('دفتر روزنامه و معین',self::JOURNAL,['debit','credit'],[...$accountFilters,'status'],'مبالغ فقط جمع ردیف‌های انتخاب‌شده‌اند. پیش‌فرض: اسناد تأییدشده.'),
            'profit-loss'=>self::d('سود و زیان ثبت‌شده',self::ACCOUNT+['income'=>'درآمد ثبت‌شده','expense'=>'هزینه ثبت‌شده','profit'=>'اثر در سود','unclassified'=>'گردش طبقه‌بندی‌نشده'],['income','expense','profit','unclassified'],self::PERIOD,'فقط ثبت‌های تأییدشده؛ سود فقط نتیجه دفتر حسابداری است، نه تأیید کامل بودن ثبت عملیات. در صورت گردش طبقه‌بندی‌نشده، نتیجه خالی است. طبقه‌بندی حساب‌ها مربوط به تنظیم فعلی است.'),
            'unallocated-profit'=>self::d('ریز درآمد و هزینه برای بررسی تخصیص',self::JOURNAL+['account_type'=>'طبقه حساب','income'=>'درآمد ثبت‌شده','expense'=>'هزینه ثبت‌شده'],['debit','credit','income','expense'],self::PERIOD,'ریز تمام ردیف‌های درآمد و هزینه ثبت‌شده برای بررسی و تخصیص مستند؛ این فهرست به‌تنهایی نشان نمی‌دهد که ردیف فاقد تخصیص است. سودآوری تفکیکی از گزارش اختصاصی آن بُعد تهیه شود.'),
            'balance-sheet'=>self::d('ترازنامه و معادله حسابداری',self::ACCOUNT+['assets'=>'دارایی','liabilities'=>'بدهی','equity'=>'سرمایه ثبت‌شده','retained_result'=>'نتیجه انباشته ثبت‌شده','unclassified'=>'مانده طبقه‌بندی‌نشده'],['assets','liabilities','equity','retained_result','unclassified'],['dateTo'],'مانده تجمعی تا تاریخ پایان؛ در صورت مانده طبقه‌بندی‌نشده، ترازنامه کامل نیست. نتیجه انباشته شامل حساب‌های درآمد و هزینه بسته‌نشده است.'),
            'cash-flow'=>self::d('گردش و مانده نقد و بانک',self::ACCOUNT+['opening'=>'مانده اول','debit'=>'ورود به حساب نقد','credit'=>'خروج از حساب نقد','closing'=>'مانده پایان'],['opening','debit','credit','closing'],self::PERIOD,'گردش حساب‌های صریحاً طبقه‌بندی‌شده نقد و بانک؛ انتقال داخلی در گردش ورودی و خروجی دیده می‌شود، نه درآمد یا هزینه. این گزارش طبقه‌بندی استاندارد عملیاتی/سرمایه‌گذاری/تأمین مالی نیست.'),
            'unposted-finance'=>self::d('سوابق عملیاتی فاقد ثبت تأییدشده',['id'=>'شناسه سابقه','resource'=>'نوع منشأ','source_date'=>'تاریخ منشأ','amount'=>'مبلغ منشأ','reference_no'=>'پیگیری','document_id'=>'شناسه سند مرتبط','posting_status'=>'وضعیت ثبت'],['amount'],self::PERIOD,'فهرست کنترل، نه جمع بدهی یا درآمد؛ منابع مستقل ممکن است یک رخداد واحد را نمایش دهند. نگاشت‌های موجود financial_postings و وضعیت سند بررسی می‌شوند.'),
            'posting-audit'=>self::d('مغایرت ثبت عملیاتی و سند حسابداری',['id'=>'شناسه نگاشت','resource'=>'نوع منشأ','source_id'=>'شناسه منشأ','document_id'=>'شناسه سند حسابداری','source_date'=>'تاریخ منشأ','document_date'=>'تاریخ سند','posting_status'=>'وضعیت','amount'=>'مبلغ منشأ','debit'=>'بدهکار سند','credit'=>'بستانکار سند','difference'=>'اختلاف مبلغ و بدهکار','linked_sources'=>'تعداد منابع متصل'],['amount','debit','credit','difference'],self::PERIOD,'مقایسه نگاشت صریح با سند حسابداری. چند منشأ مرتبط با یک سند یا اختلاف تاریخ/مبلغ، نیازمند بررسی است؛ جمع این ردیف‌ها درآمد یا هزینه نیست.'),
            'duplicate-transactions'=>self::d('تراکنش‌های مشکوک به ثبت تکراری',['id'=>'شناسه سابقه','resource'=>'منبع','source_date'=>'تاریخ','reference_no'=>'مرجع','party_id'=>'شناسه طرف حساب یا فاکتور','amount'=>'مبلغ','duplicate_count'=>'تعداد موارد همسان'],['amount'],self::PERIOD,'صرفاً نامزد بررسی: مرجع غیرخالی، تاریخ، مبلغ، جهت و طرف حساب یا فاکتور یکسان در همان منبع. تکراری بودن قطعی نیست و هیچ حذف یا اصلاحی انجام نمی‌شود.'),
            'journal-audit'=>self::d('کنترل اسناد حسابداری',['id'=>'شناسه سند','document_id'=>'شناسه سند حسابداری','document_no'=>'شماره سند','document_date'=>'تاریخ سند','status'=>'وضعیت','amount'=>'مبلغ ثبت‌شده سند','debit'=>'جمع بدهکار','credit'=>'جمع بستانکار','difference'=>'اختلاف بدهکار و بستانکار','line_count'=>'تعداد ردیف','invalid_accounts'=>'ردیف حساب نامعتبر','reference_no'=>'شماره مرجع','subsidiary_no'=>'شماره فرعی','same_reference_count'=>'تعداد اسناد هم‌مرجع','linked_sources'=>'تعداد منابع مرتبط'],['amount','debit','credit','difference'],[...self::PERIOD,'status'],'کنترل مبالغ و مالکیت حساب؛ اسناد پیش‌نویس و سایر وضعیت‌ها در این فهرست قابل بررسی‌اند. شماره مرجع مشترک به‌تنهایی دلیل تکرار نیست.'),
            'student-balances'=>self::d('مانده دانش‌آموزان (بدهکار و بستانکار)',['id'=>'شناسه دانش‌آموز','student'=>'دانش‌آموز','school_name'=>'مدرسه','billed'=>'بدهی مستند','received'=>'خالص دریافت ثبت‌شده','receivable'=>'بدهکار','credit_balance'=>'بستانکار'],['billed','received','receivable','credit_balance'],['schoolId','balanceState'],self::CURRENT.' از StudentBalance؛ پرداخت فاکتور و دریافت/استرداد دفتر مالی طبق قرارداد فعلی موتور.'),
            'invoice-aging'=>self::d('سن مانده فاکتورها و سررسیدها',['id'=>'شناسه فاکتور','title'=>'عنوان فاکتور','party_type'=>'نوع طرف حساب','party_name'=>'طرف حساب','issue_date'=>'تاریخ صدور','due_date'=>'سررسید','status'=>'وضعیت فعلی','billed'=>'مبلغ مؤثر فاکتور','received'=>'پرداخت منتسب به فاکتور','receivable'=>'مانده فاکتور','credit_balance'=>'مازاد پرداخت فاکتور','age_bucket'=>'گروه سررسید'],['billed','received','receivable','credit_balance'],['partyType','ageBucket','schoolId'],self::CURRENT.' فقط پرداخت منتسب به فاکتور؛ دریافت یا استرداد تخصیص‌نیافته در مانده شخص بررسی شود. این گزارش جایگزین مانده شخص نیست.'),
            'installment-due'=>self::d('سررسید اقساط ثبت‌شده',['id'=>'شناسه فاکتور','plan_id'=>'شناسه برنامه اقساط','title'=>'عنوان فاکتور','party_type'=>'نوع طرف حساب','party_name'=>'طرف حساب','issue_date'=>'تاریخ صدور','due_date'=>'سررسید','status'=>'وضعیت فعلی','billed'=>'مبلغ مؤثر فاکتور','received'=>'پرداخت منتسب به فاکتور','receivable'=>'مانده فاکتور','credit_balance'=>'مازاد پرداخت فاکتور','age_bucket'=>'گروه سررسید'],['billed','received','receivable','credit_balance'],['partyType','ageBucket','schoolId'],self::CURRENT.' فقط اقساط دارای شناسه فاکتور در نتیجه برنامه اقساط و پرداخت منتسب به همان فاکتور؛ دریافت یا استرداد تخصیص‌نیافته در مانده شخص بررسی شود. این گزارش جایگزین مانده شخص نیست.'),
            'discount-effects'=>self::d('آثار مالی تخفیف‌های مستند',['id'=>'شناسه رویداد','effective_date'=>'تاریخ اثر','event_type'=>'نوع رویداد','student'=>'دانش‌آموز','driver_name'=>'راننده','service_name'=>'سرویس','document_id'=>'شناسه سند حسابداری','invoice_id'=>'شناسه فاکتور','student_discount'=>'اثر تخفیف دانش‌آموز','driver_discount'=>'اثر تخفیف راننده'],['student_discount','driver_discount'],[...self::PERIOD,'schoolId','driverId','serviceId'],'رویدادهای دارای سند حسابداری تأییدشده؛ ابطال/برگشت با علامت معکوس.'),
            'driver-payable-review'=>self::d('تطبیق مانده مستند رانندگان',['id'=>'شناسه راننده','driver_name'=>'راننده','approved_periods'=>'تعداد دوره قطعی','approved_salary'=>'حقوق قطعی','snapshot_paid'=>'پرداخت در اسناد','ordinary_paid'=>'پرداخت عادی ثبت‌شده در دوره‌ها','adjustment_net'=>'خالص تعدیلات','adjustment_settled'=>'تسویه معتبر تعدیلات','unallocated_cash'=>'وجه فاقد دوره قطعی','unallocated_count'=>'تعداد وجوه فاقد دوره','overlap_count'=>'همپوشانی دوره‌ها','overlapping_cash_count'=>'وجوه در دوره همپوشان','duplicate_cash_count'=>'نامزد تکرار وجه','invalid_settlements'=>'تسویه ناسازگار','changed_periods'=>'دوره با پرداخت تغییریافته','review_state'=>'وضعیت تطبیق','documented_balance'=>'مانده محدوده اسناد معتبر'],['approved_salary','snapshot_paid','ordinary_paid','adjustment_net','adjustment_settled','unallocated_cash','documented_balance'],['driverId'],'فقط مانده محدوده اسناد حقوق قطعی و تسویه‌های معتبر موجود، نه مانده افتتاحیه یا کل حساب جاری. پرداخت‌های فاقد دوره و نامزدهای تکراری خودکار تهاتر نمی‌شوند؛ در صورت مغایرت، مانده نهایی خالی است. مقادیر موجود بازسازی حقوق نیستند.'),
            'payroll-snapshots'=>self::d('حقوق قطعی و پرداخت ثبت‌شده در سند',['id'=>'شناسه ردیف','payroll_id'=>'شناسه سند حقوق','document_no'=>'شماره سند','date_from'=>'ابتدای دوره','date_to'=>'پایان دوره','driver_name'=>'راننده','earned'=>'مبنای ثبت‌شده حقوق','supervision_deduction'=>'کسور نظارت','coordination_deduction'=>'کسور هماهنگی','overhead_deduction'=>'کسور سربار','insurance_deduction'=>'کسور بیمه','total_deductions'=>'کسورات مستند','net_earned'=>'خالص محاسبه‌شده سند','salary'=>'حقوق مصوب','paid'=>'پرداخت ثبت‌شده در زمان سند','snapshot_balance'=>'اختلاف حقوق و پرداخت در سند','policy_version'=>'سیاست محاسبه ثبت‌شده','overlap_flag'=>'تداخل با سند قطعی دیگر'],['earned','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions','net_earned','salary','paid','snapshot_balance'],[...self::PERIOD,'driverId'],'تصویر ثبت‌شده سند قطعی؛ مانده جاری راننده یا تعدیلات بعدی نیست. کسورات فاقد Snapshot خالی‌اند و دوباره محاسبه نمی‌شوند. تجمیع اسناد متداخل یا مبالغ نامستند خالی است.'),
            'payroll-adjustments'=>self::d('تعدیل حقوق قطعی و تسویه مستند',['id'=>'شناسه تعدیل','payroll_id'=>'شناسه سند حقوق','driver_name'=>'راننده','service_name'=>'سرویس','effective_date'=>'تاریخ اثر','gross_delta'=>'اختلاف مبنا','deduction_delta'=>'اختلاف کسورات','net_delta'=>'اختلاف خالص حق‌السهم','settled_delta'=>'تسویه مستند','remaining_delta'=>'مانده تعدیل','invalid_settlements'=>'تسویه فاقد مستند معتبر','audit_state'=>'اعتبار تسویه'],['gross_delta','deduction_delta','net_delta','settled_delta','remaining_delta'],[...self::PERIOD,'driverId','serviceId'],'فقط تعدیلات ثبت‌شده در دفتر بازسازی و تسویه مستند آن‌ها؛ مانده کل حساب راننده نیست؛ تسویه‌ها تا زمان اجرای گزارش لحاظ شده‌اند. اصل سند حقوق و پرداخت‌ها بدون تغییر می‌مانند.'),
            'student-ledger-outflows'=>self::d('پرداخت‌های خروجی به دانش‌آموزان (بررسی استرداد)',['id'=>'شناسه دفتر مالی','source_date'=>'تاریخ','student'=>'دانش‌آموز','amount'=>'مبلغ خروجی','reference_no'=>'پیگیری','note'=>'شرح'],['amount'],[...self::PERIOD,'schoolId'],'خروج وجه معتبر ثبت‌شده به دانش‌آموز؛ بدون نوع صریح استرداد، همه خروج‌ها به‌عنوان استرداد قطعی طبقه‌بندی نمی‌شوند.'),
            'wallet-balances'=>self::d('مانده فعلی کیف پول',['id'=>'شناسه کیف پول','party_type'=>'نوع مالک','party_name'=>'نام مالک','balance'=>'مانده ثبت‌شده'],['balance'],['partyType'],'مانده فعلی جدول کیف پول؛ گردش تاریخی یا درآمد نیست.'),
            'cheque-history'=>self::d('رویدادهای وصول و برگشت چک',['id'=>'شناسه رویداد','cheque_id'=>'شناسه چک','serial_no'=>'شماره چک','event_date'=>'تاریخ رویداد','event_type'=>'نوع رویداد','due_date'=>'سررسید','status'=>'وضعیت فعلی چک','amount'=>'مبلغ اسمی چک','note'=>'شرح'],['amount'],[...self::PERIOD,'status'],'رویدادهای ثبت‌شده چک؛ مبلغ اسمی چک در چند رویداد تکرار می‌شود و قابل جمع نیست.'),
            'future-invoice-commitments'=>self::d('سررسیدهای آتی مستند (نه پیش‌بینی درآمد)',['id'=>'شناسه فاکتور','title'=>'عنوان','party_type'=>'نوع طرف حساب','party_name'=>'طرف حساب','due_date'=>'سررسید','billed'=>'مبلغ مؤثر','received'=>'پرداخت منتسب','receivable'=>'مانده سررسید آتی'],['billed','received','receivable'],['partyType','schoolId'],'تعهدات وصول آتی فاکتورهای موجود؛ نه درآمد تحقق‌یافته، نه تضمین وصول و نه پیش‌بینی سود. '.self::CURRENT),
            'monthly-results'=>self::d('مقایسه ماهانه درآمد و هزینه ثبت‌شده',['id'=>'شناسه دوره','period'=>'ماه شمسی','income'=>'درآمد','expense'=>'هزینه','profit'=>'سود ثبت‌شده','unclassified'=>'گردش طبقه‌بندی‌نشده'],['income','expense','profit','unclassified'],self::PERIOD,'گروه‌بندی ماه شمسی؛ مبنای اسناد تأییدشده و طبقه‌بندی فعلی. بازه گزارش قابل انتخاب است. نتیجه در ماه ناقص طبقه‌بندی‌شده خالی می‌ماند.'),
            'yearly-results'=>self::d('مقایسه سالانه درآمد و هزینه ثبت‌شده',['id'=>'شناسه دوره','period'=>'سال شمسی','income'=>'درآمد','expense'=>'هزینه','profit'=>'سود ثبت‌شده','unclassified'=>'گردش طبقه‌بندی‌نشده'],['income','expense','profit','unclassified'],self::PERIOD,'گروه‌بندی ماه شمسی؛ مبنای اسناد تأییدشده و طبقه‌بندی فعلی. بازه گزارش قابل انتخاب است. نتیجه در سال ناقص طبقه‌بندی‌شده خالی می‌ماند.'),
        ];
    }

    private static function dimension(string $dimension,string $title):array
    {
        return self::d($title,['id'=>'شناسه مرکز','dimension_name'=>'مرکز هزینه','income'=>'درآمد تخصیص‌یافته','expense'=>'هزینه تخصیص‌یافته','profit'=>'نتیجه ثبت‌شده','unclassified'=>'گردش فاقد طبقه','line_count'=>'تعداد ردیف','allocation_state'=>'وضعیت تخصیص'],['income','expense','profit','unclassified'],[...self::PERIOD,$dimension.'Id'],
            'مبالغ هر ردیف معتبر در هر بُعد فقط یک‌بار، با آخرین مستند صریح تخصیص کامل یا تسهیم دقیق ثبت می‌شوند. جمع اجزا باید با بدهکار و بستانکار اصلی برابر باشد؛ ردیف بدون مستند معتبر در سرفصل تخصیص‌نیافته باقی می‌ماند. نتایج سه بُعد قابل جمع با هم نیستند. نتیجه صرفاً بر مبنای ثبت حسابداری است.',
            ['evidenceRequired'=>true,'dimension'=>$dimension]);
    }

    private static function invalid(string $message='فیلتر گزارش مالی معتبر نیست.'):never
    {throw new AuthException(422,$message,'INVALID_REPORT_QUERY');}

    private static function party(string $type,string $id,string $agency):string
    {
        return "CASE $type WHEN 'student' THEN (SELECT CONCAT_WS(' ',s.first_name,s.last_name) FROM students s WHERE s.id=$id AND s.agency_id=$agency)
          WHEN 'driver' THEN (SELECT CONCAT_WS(' ',s.first_name,s.last_name) FROM drivers s WHERE s.id=$id AND s.agency_id=$agency)
          WHEN 'school' THEN (SELECT s.name FROM schools s WHERE s.id=$id AND s.agency_id=$agency)
          WHEN 'agency' THEN (SELECT s.name FROM agencies s WHERE s.id=$id AND s.id=$agency) END";
    }

    private static function range(string $column,array $q,array &$p,string $prefix='range'):string
    {
        $sql='';
        foreach(['dateFrom'=>'>=','dateTo'=>'<='] as $field=>$op)if(isset($q[$field])){
            $k=$prefix.$field;$sql.=" AND $column $op :$k";$p[$k]=$q[$field];
        }
        return $sql;
    }

    private static function classSql(int $uid,int $aid):string
    {
        $parts=[];
        foreach(ReportAccountClasses::get($uid,$aid) as $a)if($a['classification']!==null)
            $parts[]='WHEN '.(int)$a['id']." THEN '".$a['classification']."'";
        return $parts?'CASE a.id '.implode(' ',$parts)." ELSE 'unclassified' END":"'unclassified'";
    }

    private static function accountBalances(int $uid,int $aid,array $q,array &$p):string
    {
        $class=self::classSql($uid,$aid);
        $opening='0';
        if(isset($q['dateFrom'])){
            $p['opening_before']=$q['dateFrom'];
            $opening="COALESCE(SUM(CASE WHEN d.document_date<:opening_before THEN l.debit-l.credit ELSE 0 END),0)";
        }
        $condition='1=1';
        if(isset($q['dateFrom'])){$condition='d.document_date>=:movement_from';$p['movement_from']=$q['dateFrom'];}
        $end='';
        if(isset($q['dateTo'])){$end=' AND d.document_date<=:closing_to';$p['closing_to']=$q['dateTo'];}
        $p['account_agency']=$aid;$p['doc_agency']=$aid;
        return "SELECT a.id,a.code,a.title account_name,$class account_type,$opening opening,
            COALESCE(SUM(CASE WHEN d.id IS NOT NULL AND $condition THEN l.debit ELSE 0 END),0) debit,
            COALESCE(SUM(CASE WHEN d.id IS NOT NULL AND ".(isset($q['dateFrom'])?str_replace(':movement_from',':credit_from',$condition):$condition)." THEN l.credit ELSE 0 END),0) credit,
            COALESCE(SUM(CASE WHEN d.id IS NOT NULL THEN l.debit-l.credit ELSE 0 END),0) closing
            FROM accounting_accounts a LEFT JOIN accounting_document_lines l ON l.account_id=a.id
            LEFT JOIN accounting_documents d ON d.id=l.document_id AND d.agency_id=:doc_agency AND d.status='approved'$end
            WHERE a.agency_id=:account_agency GROUP BY a.id,a.code,a.title";
    }

    public static function plan(int $uid,int $aid,string $key,array $d,array $filter):array
    {
        $q=[];$p=[];$outer=[];$raw=$filter['columns']??implode(',',$d['default']);
        if(!is_string($raw))self::invalid();
        $columns=explode(',',$raw);
        if(!$columns||count(array_unique($columns))!==count($columns)||array_diff($columns,array_keys($d['columns'])))self::invalid();
        $sort=$filter['sortBy']??'id';$direction=$filter['sortDir']??'desc';
        if(!is_string($sort)||!isset($d['columns'][$sort])||!is_string($direction)||!in_array(strtolower($direction),['asc','desc'],true))self::invalid();
        foreach($filter as $name=>$value){
            if(in_array($name,['resource','agencyId','agency_id','format','columns','sortBy','sortDir','page','limit','summaryVersion'],true)||$value==='')continue;
            if(!in_array($name,$d['filters'],true)||!is_scalar($value)||strlen((string)$value)>100)self::invalid();
            $q[$name]=(string)$value;
        }
        foreach(['dateFrom','dateTo'] as $name)if(isset($q[$name])&&!OperationsService::validDate($q[$name]))self::invalid();
        if(isset($q['dateFrom'],$q['dateTo'])&&$q['dateFrom']>$q['dateTo'])self::invalid();
        foreach(['accountId','schoolId','driverId','serviceId','scenarioId','walletId'] as $name)
            if(isset($q[$name])&&(!ctype_digit($q[$name])||(int)$q[$name]<1))self::invalid();
        foreach(['accountType'=>[...ReportAccountClasses::TYPES,'unclassified'],'partyType'=>['student','driver','school','agency'],
            'ageBucket'=>['not_due','1_30','31_60','61_90','over_90','unknown_due','settled'],
            'balanceState'=>['debt','credit','settled']] as $name=>$allowed)
            if(isset($q[$name])&&!in_array($q[$name],$allowed,true))self::invalid();
        if(in_array($key,['profit-loss','monthly-results','yearly-results','cash-flow'],true)&&(!isset($q['dateFrom'])||!isset($q['dateTo'])))
            self::invalid('ابتدا و پایان دوره را انتخاب کنید.');
        if($key==='balance-sheet'&&!isset($q['dateTo']))self::invalid('تاریخ پایان ترازنامه را انتخاب کنید.');
        $totals=null;$noSum=in_array($key,['unposted-finance','posting-audit','cheque-history','duplicate-transactions','wallet-observations'],true);
        if(isset($d['dimension'])){
            if(!isset($q['dateFrom'],$q['dateTo']))self::invalid('ابتدا و پایان دوره را انتخاب کنید.');
            $dim=$d['dimension'];$class=self::classSql($uid,$aid);$p=['agency'=>$aid,'alloc_agency'=>$aid];
            // Choose the latest explicit version before joining. A stale
            // allocation cannot silently be reused if any anchored source changed.
            $anchor="v.document_id=d.id AND v.account_id=a.id AND v.document_date=d.document_date AND v.debit=l.debit AND v.credit=l.credit";
            $debit='l.debit';$credit='l.credit';$dimension='v.dimension_id';$label='v.dimension_label';$joins='';
            // Old installations retain full-line allocation until 0202 is
            // present. An invalid or incomplete split falls back to one full
            // unallocated source row, never to a partially allocated total.
            if(\ServiceYar\Domain\ReportingEvidence::splitReady(Connection::get())){
                $p['parts_agency']=$aid;
                $joins=" LEFT JOIN (SELECT part.version_id,SUM(part.debit) debit,SUM(part.credit) credit
                    FROM report_line_allocation_parts part JOIN report_line_allocation_versions parent ON parent.id=part.version_id
                    WHERE parent.agency_id=:parts_agency AND parent.dimension='$dim'
                    GROUP BY part.version_id HAVING COUNT(*)>=2 AND MIN(CASE WHEN part.debit>=0 AND part.credit>=0 AND (part.debit>0 OR part.credit>0) THEN 1 ELSE 0 END)=1) totals
                    ON totals.version_id=v.id AND v.dimension_id IS NULL AND totals.debit=l.debit AND totals.credit=l.credit
                    LEFT JOIN report_line_allocation_parts part ON part.version_id=totals.version_id";
                $debit='COALESCE(part.debit,l.debit)';$credit='COALESCE(part.credit,l.credit)';
                $dimension='COALESCE(part.dimension_id,v.dimension_id)';$label='COALESCE(part.dimension_label,v.dimension_label)';
            }
            $base="SELECT l.id line_id,$class account_type,$debit debit,$credit credit,$dimension dimension_id,$label dimension_label
                FROM accounting_document_lines l
                JOIN accounting_documents d ON d.id=l.document_id AND d.agency_id=:agency AND d.status='approved'
                JOIN accounting_accounts a ON a.id=l.account_id AND a.agency_id=d.agency_id
                LEFT JOIN (SELECT line_id,MAX(id) latest FROM report_line_allocation_versions WHERE agency_id=:alloc_agency AND dimension='$dim' GROUP BY line_id) versions ON versions.line_id=l.id
                LEFT JOIN report_line_allocation_versions v ON v.id=versions.latest AND $anchor".$joins."
                WHERE 1=1".self::range('d.document_date',$q,$p);
            $sql="SELECT COALESCE(dimension_id,0) id,COALESCE(MAX(dimension_label),'تخصیص‌نیافته') dimension_name,
                CASE WHEN dimension_id IS NULL THEN 'unallocated' ELSE 'documented' END allocation_state,
                COUNT(*) line_count,
                SUM(CASE WHEN account_type='income' THEN credit-debit ELSE 0 END) income,
                SUM(CASE WHEN account_type='expense' THEN debit-credit ELSE 0 END) expense,
                CASE WHEN SUM(CASE WHEN account_type='unclassified' THEN debit+credit ELSE 0 END)=0 THEN SUM(CASE WHEN account_type IN ('income','expense') THEN credit-debit ELSE 0 END) ELSE NULL END profit,
                SUM(CASE WHEN account_type='unclassified' THEN debit+credit ELSE 0 END) unclassified
                FROM ($base) x WHERE account_type IN ('income','expense','unclassified') GROUP BY dimension_id";
            $totals="COALESCE(SUM(income),0) income,COALESCE(SUM(expense),0) expense,
                CASE WHEN COALESCE(SUM(unclassified),0)=0 THEN COALESCE(SUM(profit),0) ELSE NULL END profit,
                COALESCE(SUM(unclassified),0) unclassified,
                COALESCE(SUM(CASE WHEN allocation_state='unallocated' THEN income ELSE 0 END),0) unallocated_income,
                COALESCE(SUM(CASE WHEN allocation_state='unallocated' THEN expense ELSE 0 END),0) unallocated_expense";
        }elseif($key==='forecast-scenario'){
            if(!isset($q['scenarioId']))self::invalid('شناسه سناریوی مستند را انتخاب کنید.');
            $p=['agency'=>$aid,'scenario'=>$q['scenarioId']];
            $sql="SELECT i.id,s.id scenario_id,s.title scenario_title,s.evidence_reference,i.expected_date,i.description,i.kind,
                CASE WHEN i.kind='income' THEN i.amount_irr ELSE 0 END income,
                CASE WHEN i.kind='expense' THEN i.amount_irr ELSE 0 END expense,
                CASE WHEN i.kind='cash_in' THEN i.amount_irr ELSE 0 END cash_in,
                CASE WHEN i.kind='cash_out' THEN i.amount_irr ELSE 0 END cash_out,
                CASE WHEN i.kind='commitment' THEN i.amount_irr ELSE 0 END commitment,
                CASE WHEN i.kind='income' THEN i.amount_irr WHEN i.kind='expense' THEN -i.amount_irr ELSE 0 END projected_profit
                FROM report_forecast_items i JOIN report_forecast_scenarios s ON s.id=i.scenario_id AND s.agency_id=:agency
                WHERE s.id=:scenario".self::range('i.expected_date',$q,$p);
            $totals="COALESCE(SUM(income),0) income,COALESCE(SUM(expense),0) expense,COALESCE(SUM(cash_in),0) cash_in,
                COALESCE(SUM(cash_out),0) cash_out,COALESCE(SUM(commitment),0) commitment,COALESCE(SUM(projected_profit),0) projected_profit";
        }elseif($key==='wallet-observations'){
            $p=['agency'=>$aid];$party=self::party('w.owner_type','w.owner_id','w.agency_id');
            $sql="SELECT w.id,w.wallet_id,w.owner_type party_type,$party party_name,w.prior_owner_type,w.prior_owner_id,w.event_type,
                w.recorded_at,w.recorded_by,w.before_balance,w.after_balance,
                CASE WHEN w.prior_owner_type=w.owner_type AND (w.prior_owner_id<=>w.owner_id) THEN w.after_balance-w.before_balance ELSE NULL END balance_change
                FROM report_wallet_observations w WHERE w.agency_id=:agency".self::range('DATE(w.recorded_at)',$q,$p);
            if(isset($q['walletId'])){$outer[]='r.wallet_id=:wallet';$p['wallet']=$q['walletId'];}
        }elseif($key==='financial-snapshot-list'){
            $p=['agency'=>$aid];$sql="SELECT id,resource,title,evidence_reference,recorded_at,recorded_by,row_count,payload_hash FROM report_saved_snapshots WHERE agency_id=:agency".self::range('DATE(recorded_at)',$q,$p);
        }elseif($key==='account-class-history'){
            $p=['agency'=>$aid];$sql="SELECT id,recorded_at,recorded_by,classes_json classifications FROM report_account_class_versions WHERE agency_id=:agency".self::range('DATE(recorded_at)',$q,$p);
        }elseif(in_array($key,['trial-balance','general-ledger','profit-loss','balance-sheet','cash-flow'],true)){
            $sql=self::accountBalances($uid,$aid,$q,$p);
            if(isset($q['dateFrom']))$p['credit_from']=$q['dateFrom'];
            if($key==='trial-balance')$sql="SELECT b.*,GREATEST(0,closing) closing_debit,GREATEST(0,-closing) closing_credit FROM ($sql) b";
            if($key==='cash-flow'){
                if(!array_filter(ReportAccountClasses::get($uid,$aid),static fn($a)=>$a['classification']==='cash_asset'))
                    throw new AuthException(422,'ابتدا حساب‌های نقد و بانک را طبقه‌بندی کنید.','REPORT_CASH_ACCOUNTS_REQUIRED');
                $outer[]="r.account_type='cash_asset'";
            }
            if($key==='profit-loss'){
                $sql="SELECT b.id,b.code,b.account_name,b.account_type,
                 CASE WHEN account_type='income' THEN credit-debit ELSE 0 END income,
                 CASE WHEN account_type='expense' THEN debit-credit ELSE 0 END expense,
                 CASE WHEN account_type='income' THEN credit-debit WHEN account_type='expense' THEN credit-debit ELSE 0 END profit,
                 CASE WHEN account_type='unclassified' THEN debit+credit ELSE 0 END unclassified FROM ($sql) b";
                $totals="COALESCE(SUM(income),0) income,COALESCE(SUM(expense),0) expense,
                    CASE WHEN COALESCE(SUM(unclassified),0)=0 THEN COALESCE(SUM(profit),0) ELSE NULL END profit,
                    COALESCE(SUM(unclassified),0) unclassified";
            }
            if($key==='balance-sheet'){
                $sql="SELECT b.id,b.code,b.account_name,b.account_type,
                    CASE WHEN account_type IN ('asset','cash_asset') THEN closing ELSE 0 END assets,
                    CASE WHEN account_type='liability' THEN -closing ELSE 0 END liabilities,
                    CASE WHEN account_type='equity' THEN -closing ELSE 0 END equity,
                    CASE WHEN account_type IN ('income','expense') THEN -closing ELSE 0 END retained_result,
                    CASE WHEN account_type='unclassified' THEN ABS(closing) ELSE 0 END unclassified FROM ($sql) b";
                $totals="COALESCE(SUM(assets),0) assets,COALESCE(SUM(liabilities),0) liabilities,COALESCE(SUM(equity),0) equity,
                    COALESCE(SUM(retained_result),0) retained_result,COALESCE(SUM(unclassified),0) unclassified,
                    CASE WHEN COALESCE(SUM(unclassified),0)=0 THEN COALESCE(SUM(assets-liabilities-equity-retained_result),0) ELSE NULL END equation_difference";
            }
        }elseif(in_array($key,['accounting-journal','unallocated-profit'],true)){
            $p=['agency'=>$aid,'status'=>$q['status']??'approved'];
            $class=self::classSql($uid,$aid);
            $sql="SELECT l.id,d.id document_id,d.document_no,d.document_date,d.status,a.id account_id,a.code,a.title account_name,$class account_type,
                l.description,l.tracking_no,l.debit,l.credit FROM accounting_document_lines l
                JOIN accounting_documents d ON d.id=l.document_id
                JOIN accounting_accounts a ON a.id=l.account_id AND a.agency_id=d.agency_id
                WHERE d.agency_id=:agency AND d.status=:status".self::range('d.document_date',$q,$p);
            if($key==='unallocated-profit'){
                $sql="SELECT b.*,CASE WHEN account_type='income' THEN credit-debit ELSE 0 END income,
                    CASE WHEN account_type='expense' THEN debit-credit ELSE 0 END expense FROM ($sql) b";
                $outer[]="r.account_type IN ('income','expense')";
            }
        }elseif($key==='journal-audit'){
            $p=['agency'=>$aid];$sql="SELECT d.id,d.id document_id,d.document_no,d.document_date,d.status,d.total_amount amount,d.reference_no,d.subsidiary_no,
                CASE WHEN NULLIF(TRIM(d.reference_no),'') IS NULL THEN 0 ELSE (SELECT COUNT(*) FROM accounting_documents r WHERE r.agency_id=d.agency_id AND r.reference_no=d.reference_no) END same_reference_count,
                (SELECT COUNT(*) FROM financial_postings fp WHERE fp.agency_id=d.agency_id AND fp.document_id=d.id) linked_sources,
                COALESCE(SUM(l.debit),0) debit,COALESCE(SUM(l.credit),0) credit,COALESCE(SUM(l.debit-l.credit),0) difference,COUNT(l.id) line_count,
                SUM(CASE WHEN l.id IS NOT NULL AND a.id IS NULL THEN 1 ELSE 0 END) invalid_accounts
                FROM accounting_documents d LEFT JOIN accounting_document_lines l ON l.document_id=d.id
                LEFT JOIN accounting_accounts a ON a.id=l.account_id AND a.agency_id=d.agency_id
                WHERE d.agency_id=:agency".self::range('d.document_date',$q,$p);
            if(isset($q['status'])){$sql.=' AND d.status=:status';$p['status']=$q['status'];}
            $sql.=' GROUP BY d.id,d.agency_id,d.document_no,d.document_date,d.status,d.total_amount,d.reference_no,d.subsidiary_no';
        }elseif($key==='unposted-finance'){
            $parts=[];
            foreach(['ledger'=>['ledger_entries','entry_date',' AND t.is_active=1'],'payments'=>['payments','payment_date',''],'driver-payments'=>['driver_payments','payment_date','']] as $resource=>[$table,$date,$valid]){
                $prefix=str_replace('-','_',$resource);$p[$prefix.'_agency']=$aid;
                $parts[]="SELECT t.id,'$resource' resource,t.$date source_date,t.amount,t.reference_no,
                    d.id document_id,CASE WHEN f.id IS NULL THEN 'missing_link' WHEN d.id IS NULL THEN 'invalid_link' ELSE d.status END posting_status
                    FROM $table t LEFT JOIN financial_postings f ON f.agency_id=t.agency_id AND f.source_id=t.id AND f.resource='$resource'
                    LEFT JOIN accounting_documents d ON d.id=f.document_id AND d.agency_id=t.agency_id
                    WHERE t.agency_id=:{$prefix}_agency$valid AND (d.id IS NULL OR d.status<>'approved')".self::range("t.$date",$q,$p,$prefix);
            }
            $sql=implode(' UNION ALL ',$parts);
        }elseif($key==='posting-audit'){
            $p=['agency'=>$aid];$parts=[];
            foreach(['ledger'=>['ledger_entries','entry_date','t.is_active=1'],'payments'=>['payments','payment_date','1=1'],'driver-payments'=>['driver_payments','payment_date','1=1']] as $resource=>[$table,$date,$active]){
                $prefix=str_replace('-','_',$resource);$p[$prefix.'_agency']=$aid;
                $parts[]="SELECT f.id,f.resource,f.source_id,d.id document_id,t.$date source_date,d.document_date,
                    CASE WHEN t.id IS NULL THEN 'missing_source' WHEN NOT ($active) THEN 'inactive_source' WHEN d.id IS NULL THEN 'missing_document'
                    WHEN d.status<>'approved' THEN d.status ELSE 'approved' END posting_status,
                    t.amount,COALESCE(j.debit,0) debit,COALESCE(j.credit,0) credit,
                    CASE WHEN t.id IS NULL THEN NULL ELSE t.amount-COALESCE(j.debit,0) END difference,
                    (SELECT COUNT(*) FROM financial_postings p2 WHERE p2.agency_id=f.agency_id AND p2.document_id=f.document_id) linked_sources
                    FROM financial_postings f LEFT JOIN $table t ON t.id=f.source_id AND t.agency_id=f.agency_id
                    LEFT JOIN accounting_documents d ON d.id=f.document_id AND d.agency_id=f.agency_id
                    LEFT JOIN (SELECT document_id,SUM(debit) debit,SUM(credit) credit FROM accounting_document_lines GROUP BY document_id) j ON j.document_id=d.id
                    WHERE f.agency_id=:{$prefix}_agency AND f.resource='$resource'".self::range("COALESCE(t.$date,d.document_date)",$q,$p,$prefix);
            }
            unset($p['agency']);$sql=implode(' UNION ALL ',$parts);
            $outer[]="(r.posting_status<>'approved' OR r.difference<>0 OR r.debit<>r.credit OR r.source_date<>r.document_date OR r.linked_sources>1)";
        }elseif($key==='duplicate-transactions'){
            $parts=[];
            foreach(['ledger'=>['ledger_entries','entry_date','party_id',"CONCAT(t.party_type,':',t.direction)",' AND t.is_active=1'],
                'payments'=>['payments','payment_date','invoice_id',"t.method",''],
                'driver-payments'=>['driver_payments','payment_date','driver_id','t.driver_id','']] as $resource=>[$table,$date,$party,$kind,$active]){
                $prefix=str_replace('-','_',$resource);$p[$prefix.'_agency']=$aid;
                $parts[]="SELECT t.id,'$resource' resource,t.$date source_date,t.reference_no,t.$party party_id,t.amount,
                    COUNT(*) OVER (PARTITION BY t.$date,t.reference_no,t.$party,t.amount,$kind) duplicate_count
                    FROM $table t WHERE t.agency_id=:{$prefix}_agency$active AND NULLIF(TRIM(t.reference_no),'') IS NOT NULL".self::range("t.$date",$q,$p,$prefix);
            }
            $sql=implode(' UNION ALL ',$parts);$outer[]='r.duplicate_count>1';
        }elseif($key==='student-balances'){
            $p=['agency'=>$aid];$balance=StudentBalance::groupedSql($aid);
            $sql="SELECT x.*,GREATEST(0,billed-received) receivable,GREATEST(0,received-billed) credit_balance FROM
                (SELECT students.id,students.school_id,CONCAT_WS(' ',students.first_name,students.last_name) student,s.name school_name,
                 COALESCE(b.billed,0) billed,COALESCE(b.received,0) received
                 FROM students LEFT JOIN schools s ON s.id=students.school_id AND s.agency_id=students.agency_id
                 LEFT JOIN ($balance) b ON b.student_id=students.id WHERE students.agency_id=:agency) x";
            if(isset($q['balanceState']))$outer[]=match($q['balanceState']){'debt'=>'r.receivable>0','credit'=>'r.credit_balance>0','settled'=>'r.receivable=0 AND r.credit_balance=0'};
        }elseif(in_array($key,['invoice-aging','installment-due','future-invoice-commitments'],true)){
            $p=['agency'=>$aid];$pdo=Connection::get();
            $class=VehicleClassSchema::exists($pdo)?"(SELECT COALESCE(SUM(a.amount_irr),0) FROM student_contract_invoices m JOIN vehicle_class_debt_adjustments a
                ON a.agency_id=m.agency_id AND a.student_id=m.student_id AND ".StudentBalance::yearSql('a.academic_year')."=".StudentBalance::yearSql('m.academic_year')."
                WHERE m.invoice_id=i.id AND m.agency_id=i.agency_id AND a.effective_date<=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE))":'0';
            $discount=StudentInvoiceAdjustments::discountSql('i',$pdo);$recon=StudentInvoiceAdjustments::reconstructionSql('i',$pdo);
            $party=self::party('i.party_type','i.party_id','i.agency_id');$today='DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE)';
            $sql="SELECT x.*,GREATEST(0,billed-received) receivable,GREATEST(0,received-billed) credit_balance,
                CASE WHEN billed<=received THEN 'settled' WHEN due_date IS NULL THEN 'unknown_due'
                WHEN due_date>=$today THEN 'not_due' WHEN DATEDIFF($today,due_date)<=30 THEN '1_30'
                WHEN DATEDIFF($today,due_date)<=60 THEN '31_60' WHEN DATEDIFF($today,due_date)<=90 THEN '61_90' ELSE 'over_90' END age_bucket
                FROM (SELECT i.id,i.title,i.party_type,$party party_name,i.issue_date,i.due_date,i.status,s.school_id,
                CASE WHEN i.status='cancelled' THEN 0 ELSE i.amount+CASE WHEN i.party_type='student' THEN $class+$recon-$discount ELSE 0 END END billed,
                COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id=i.id AND p.agency_id=i.agency_id),0) received
                FROM invoices i LEFT JOIN students s ON i.party_type='student' AND s.id=i.party_id AND s.agency_id=i.agency_id
                WHERE i.agency_id=:agency AND (i.status<>'cancelled' OR EXISTS(SELECT 1 FROM payments p WHERE p.invoice_id=i.id AND p.agency_id=i.agency_id))) x";
            if($key==='future-invoice-commitments')$outer[]="r.age_bucket='not_due' AND r.receivable>0";
            if($key==='installment-due'){
                $p['installment_agency']=$aid;
                $sql="SELECT b.*,(SELECT MIN(ip.id) FROM installment_plans ip
                    WHERE ip.agency_id=:installment_agency AND JSON_VALID(ip.result_json)
                    AND (JSON_CONTAINS(ip.result_json,CAST(b.id AS CHAR),'$.invoiceIds') OR JSON_CONTAINS(ip.result_json,JSON_QUOTE(CAST(b.id AS CHAR)),'$.invoiceIds'))) plan_id FROM ($sql) b";
                $outer[]='r.plan_id IS NOT NULL';
            }
            if(isset($q['ageBucket'])){$outer[]='r.age_bucket=:age';$p['age']=$q['ageBucket'];}
        }elseif($key==='discount-effects'){
            $p=['agency'=>$aid];$sql="SELECT e.id,e.effective_date,e.event_type,s.school_id,e.driver_id,e.service_id,
                CONCAT_WS(' ',s.first_name,s.last_name) student,CONCAT_WS(' ',d.first_name,d.last_name) driver_name,v.title service_name,
                e.journal_document_id document_id,e.invoice_id,CASE WHEN e.event_type='create' THEN e.student_discount_irr ELSE -e.student_discount_irr END student_discount,
                CASE WHEN e.event_type='create' THEN e.driver_discount_irr ELSE -e.driver_discount_irr END driver_discount
                FROM student_discount_financial_effects e JOIN accounting_documents j ON j.id=e.journal_document_id AND j.agency_id=e.agency_id AND j.status='approved'
                LEFT JOIN students s ON s.id=e.student_id AND s.agency_id=e.agency_id LEFT JOIN drivers d ON d.id=e.driver_id AND d.agency_id=e.agency_id
                LEFT JOIN services v ON v.id=e.service_id AND v.agency_id=e.agency_id WHERE e.agency_id=:agency".self::range('e.effective_date',$q,$p);
        }elseif($key==='driver-payable-review'){
            $sql=\ServiceYar\Domain\DriverPaymentEvidence::reviewSql($aid);
            $totals="COALESCE(SUM(approved_salary),0) approved_salary,COALESCE(SUM(snapshot_paid),0) snapshot_paid,
                COALESCE(SUM(ordinary_paid),0) ordinary_paid,COALESCE(SUM(adjustment_net),0) adjustment_net,
                COALESCE(SUM(adjustment_settled),0) adjustment_settled,COALESCE(SUM(unallocated_cash),0) unallocated_cash,
                CASE WHEN COUNT(*)=COUNT(documented_balance) THEN COALESCE(SUM(documented_balance),0) ELSE NULL END documented_balance";
        }elseif($key==='payroll-snapshots'){
            $p=['agency'=>$aid];$sql="SELECT l.id,d.id payroll_id,d.document_no,d.date_from,d.date_to,l.driver_id,CONCAT_WS(' ',v.first_name,v.last_name) driver_name,
                l.earned,l.supervision_deduction,l.coordination_deduction,l.overhead_deduction,l.insurance_deduction,l.total_deductions,l.net_earned,l.salary,l.paid,l.salary-l.paid snapshot_balance,l.policy_version,
                CASE WHEN EXISTS(SELECT 1 FROM payroll_document_lines x JOIN payroll_documents p ON p.id=x.document_id AND p.agency_id=d.agency_id AND p.status='approved'
                  WHERE x.driver_id=l.driver_id AND p.id<>d.id AND p.date_from<=d.date_to AND p.date_to>=d.date_from) THEN 1 ELSE 0 END overlap_flag
                FROM payroll_document_lines l JOIN payroll_documents d ON d.id=l.document_id AND d.status='approved'
                JOIN drivers v ON v.id=l.driver_id AND v.agency_id=d.agency_id WHERE d.agency_id=:agency".self::range('d.date_to',$q,$p);
            $totals=implode(',',array_map(static fn(string $m)=>"CASE WHEN COUNT(*)=COUNT(r.$m) AND COALESCE(SUM(r.overlap_flag),0)=0 THEN COALESCE(SUM(r.$m),0) ELSE NULL END $m",['earned','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions','net_earned','salary','paid','snapshot_balance']));
        }elseif($key==='payroll-adjustments'){
            $p=['agency'=>$aid];$settlements=\ServiceYar\Domain\DriverPaymentEvidence::adjustmentSettlementSql($aid);
            $sql="SELECT a.id,a.document_id payroll_id,a.driver_id,a.service_id,a.effective_from effective_date,
                CONCAT_WS(' ',d.first_name,d.last_name) driver_name,v.title service_name,
                a.gross_delta_irr gross_delta,a.deductions_delta_irr deduction_delta,a.net_delta_irr net_delta,
                CASE WHEN COALESCE(s.invalid_settlements,0)>0 OR ABS(COALESCE(s.settled,0))>ABS(a.net_delta_irr) THEN NULL ELSE COALESCE(s.settled,0) END settled_delta,
                CASE WHEN COALESCE(s.invalid_settlements,0)>0 OR ABS(COALESCE(s.settled,0))>ABS(a.net_delta_irr) THEN NULL ELSE a.net_delta_irr-COALESCE(s.settled,0) END remaining_delta,
                COALESCE(s.invalid_settlements,0) invalid_settlements,
                CASE WHEN COALESCE(s.invalid_settlements,0)>0 OR ABS(COALESCE(s.settled,0))>ABS(a.net_delta_irr) THEN 'UNVERIFIED'
                    WHEN a.net_delta_irr=COALESCE(s.settled,0) THEN 'MATCHED' ELSE 'REVIEW' END audit_state
                FROM financial_reconstruction_finalized_payroll_deltas a
                JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id AND r.status='applied'
                JOIN payroll_documents p ON p.id=a.document_id AND p.agency_id=a.agency_id AND p.status='approved'
                LEFT JOIN drivers d ON d.id=a.driver_id AND d.agency_id=a.agency_id
                LEFT JOIN services v ON v.id=a.service_id AND v.agency_id=a.agency_id
                LEFT JOIN ($settlements) s ON s.adjustment_id=a.id
                WHERE a.agency_id=:agency".self::range('a.effective_from',$q,$p);
            $totals=implode(',',array_map(static fn(string $m)=>"CASE WHEN COUNT(*)=COUNT(r.$m) THEN COALESCE(SUM(r.$m),0) ELSE NULL END $m",['gross_delta','deduction_delta','net_delta','settled_delta','remaining_delta']));
        }elseif($key==='student-ledger-outflows'){
            $p=['agency'=>$aid];$sql="SELECT e.id,e.entry_date source_date,s.school_id,CONCAT_WS(' ',s.first_name,s.last_name) student,e.amount,e.reference_no,e.note
                FROM ledger_entries e JOIN students s ON s.id=e.party_id AND s.agency_id=e.agency_id
                WHERE e.agency_id=:agency AND e.party_type='student' AND e.direction='payment' AND e.is_active=1".self::range('e.entry_date',$q,$p);
        }elseif($key==='wallet-balances'){
            $p=['agency'=>$aid];$party=self::party('w.owner_type','w.owner_id','w.agency_id');
            $sql="SELECT w.id,w.owner_type party_type,$party party_name,w.balance FROM wallets w WHERE w.agency_id=:agency";
        }elseif($key==='cheque-history'){
            $p=['agency'=>$aid];$sql="SELECT e.id,c.id cheque_id,c.serial_no,e.event_date,e.event_type,c.due_date,c.status,c.amount,e.note
                FROM cheque_events e JOIN cheque_receipts c ON c.id=e.cheque_id WHERE c.agency_id=:agency".self::range('e.event_date',$q,$p);
            if(isset($q['status'])){$sql.=' AND c.status=:status';$p['status']=$q['status'];}
        }elseif(in_array($key,['monthly-results','yearly-results'],true)){
            $class=self::classSql($uid,$aid);$p=['agency'=>$aid];
            $start=new \DateTimeImmutable($q['dateFrom']);$end=new \DateTimeImmutable($q['dateTo']);
            if($start->diff($end)->days>3660)self::invalid('برای مقایسه زمانی حداکثر بازه ده‌ساله انتخاب کنید.');
            // Reuse the project's calendar conversion. Generate trusted,
            // non-overlapping Gregorian boundaries for Persian periods.
            $periods=[];$last=null;
            for($day=$start;$day<=$end;$day=$day->modify('+1 day')){
                $jalali=strtr(ExcelLocalization::jalali($day->format('Y-m-d')),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
                $period=substr($jalali,0,$key==='yearly-results'?4:7);
                if($period!==$last){$periods[]=['start'=>$day->format('Y-m-d'),'period'=>$period];$last=$period;}
            }
            $case='CASE';
            foreach($periods as $i=>$period){
                $next=$periods[$i+1]['start']??$end->modify('+1 day')->format('Y-m-d');
                $case.=" WHEN d.document_date<'$next' THEN '{$period['period']}'";
            }
            $case.=' END';
            $source="SELECT $case period,$class account_type,l.debit,l.credit FROM accounting_document_lines l
                JOIN accounting_documents d ON d.id=l.document_id AND d.status='approved' JOIN accounting_accounts a ON a.id=l.account_id AND a.agency_id=d.agency_id
                WHERE d.agency_id=:agency".self::range('d.document_date',$q,$p);
            $sql="SELECT CAST(REPLACE(period,'/','') AS UNSIGNED) id,period,
                SUM(CASE WHEN account_type='income' THEN credit-debit ELSE 0 END) income,
                SUM(CASE WHEN account_type='expense' THEN debit-credit ELSE 0 END) expense,
                CASE WHEN SUM(CASE WHEN account_type='unclassified' THEN debit+credit ELSE 0 END)=0
                    THEN SUM(CASE WHEN account_type IN ('income','expense') THEN credit-debit ELSE 0 END) ELSE NULL END profit,
                SUM(CASE WHEN account_type='unclassified' THEN debit+credit ELSE 0 END) unclassified FROM ($source) m GROUP BY id,period";
            $totals="COALESCE(SUM(income),0) income,COALESCE(SUM(expense),0) expense,CASE WHEN COALESCE(SUM(unclassified),0)=0 THEN COALESCE(SUM(profit),0) ELSE NULL END profit,COALESCE(SUM(unclassified),0) unclassified";
        }else self::invalid();
        foreach(['accountId'=>$key==='accounting-journal'?'account_id':'id','accountType'=>'account_type','schoolId'=>'school_id','driverId'=>'driver_id','serviceId'=>'service_id','partyType'=>'party_type'] as $field=>$col)
            if(isset($q[$field])){$target=isset($d['dimension'])&&$field===$d['dimension'].'Id'?'id':$col;$outer[]="r.$target=:filter_$field";$p['filter_'.$field]=$q[$field];}
        $from=" FROM ($sql) r".($outer?' WHERE '.implode(' AND ',$outer):'');
        $labels=[];$money=[];$select=[];
        foreach($columns as $col){$labels[$col]=$d['columns'][$col]['label'];$select[]='r.'.$col;if($d['columns'][$col]['money'])$money[]=$col;}
        if($totals===null&&!$noSum){
            $aggregates=[];foreach($money as $m)$aggregates[]="COALESCE(SUM(r.$m),0) $m";
            $totals=implode(',',$aggregates);
        }
        $identity=in_array($key,['unposted-finance','duplicate-transactions'],true)?"CONCAT(r.resource,':',r.id)":'r.id';
        return ['sql'=>"SELECT $identity AS __report_id,".implode(',',$select).$from.' ORDER BY r.'.$sort.' '.strtoupper($direction).', '.$identity.' DESC',
            'summarySql'=>'SELECT COUNT(*) total'.($totals?','.$totals:'').$from,'params'=>$p,'columns'=>$labels,'money'=>$money,'key'=>$key,'title'=>$d['title'],'note'=>$d['note']];
    }
}
