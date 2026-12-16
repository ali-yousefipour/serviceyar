<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\DomainService;

/** Trusted report definitions. Expressions and identifiers are never supplied by a client.
 * Financial columns represent recorded amounts or existing domain balance expressions,
 * not a parallel salary/tariff calculator. */
final class ReportRegistry
{
    private static function fields(array $labels,string $table,array $money=[]):array
    {
        $out=[];
        foreach($labels as $key=>$label)$out[$key]=[
            'label'=>$label,'sql'=>$table.'.'.$key,'money'=>in_array($key,$money,true)];
        return $out;
    }

    private static function related(string $table,string $foreign,string $value,string $base):string
    {
        return "(SELECT $value FROM $table ref WHERE ref.id=$base.$foreign AND ref.agency_id=$base.agency_id)";
    }

    public static function definition(string $key):array
    {
        $supervision=SupervisionReport::definitions();
        if(isset($supervision[$key]))return $supervision[$key];
        $schools=SchoolOperationsReport::definitions();
        if(isset($schools[$key]))return $schools[$key];
        $fleet=FleetReportSource::definitions();
        if(isset($fleet[$key]))return $fleet[$key];
        $student=StudentReportSource::definitions();
        if(isset($student[$key]))return $student[$key];
        $audit=FinancialAuditReport::definitions();
        if(isset($audit[$key]))return $audit[$key];
        $financial=FinancialReportSource::definitions();
        if(isset($financial[$key]))return $financial[$key];
        $definitions=[
            'schools'=>['title'=>'مدارس','module'=>'schools','table'=>'schools','date'=>'created_at',
                'filters'=>['search','schoolType','active'],
                'fields'=>['id'=>'شناسه','name'=>'نام مدرسه','code'=>'کد مدرسه','school_type'=>'نوع مدرسه','manager_name'=>'نام مدیر','phone'=>'تلفن','region'=>'ناحیه','is_active'=>'وضعیت','created_at'=>'تاریخ ثبت']],
            'students'=>['title'=>'دانش‌آموزان','module'=>'students','table'=>'students','date'=>'created_at',
                'filters'=>['search','schoolId','serviceStatus','academicYear','active','grade','vehicleClass','region','distanceMin','distanceMax','studentContractState','studentPaymentState','studentName','nationalCode','mobile','shift','driverId','serviceId','serviceAssignmentState','studentValidity','studentInvoiceState'],
                'fields'=>['id'=>'شناسه','first_name'=>'نام','last_name'=>'نام خانوادگی','grade'=>'پایه','academic_year'=>'سال تحصیلی','service_status'=>'وضعیت سرویس','is_active'=>'وضعیت','created_at'=>'تاریخ ثبت','tariff_distance_km'=>'مسافت','tariff_vehicle_class'=>'کلاس خودرو','monthly_fee'=>'ماهیانه (ریال)','national_code'=>'کد ملی','mobile'=>'شماره همراه','school_id'=>'شناسه مدرسه','father_name'=>'نام پدر','guardian_first_name'=>'نام ولی','guardian_last_name'=>'نام خانوادگی ولی','guardian_national_code'=>'کد ملی ولی','guardian_relation'=>'نسبت ولی','emergency_phone'=>'شماره اضطراری','address'=>'نشانی','return_address'=>'نشانی برگشت','gender'=>'جنسیت','nationality'=>'ملیت','shift'=>'شیفت'],
                'money'=>['monthly_fee']],
            'drivers'=>['title'=>'رانندگان','module'=>'drivers','table'=>'drivers','date'=>'created_at',
                'filters'=>['search','status','active','mobile'],
                'fields'=>['id'=>'شناسه','first_name'=>'نام','last_name'=>'نام خانوادگی','status'=>'وضعیت راننده','rating'=>'امتیاز','is_active'=>'وضعیت فعال','created_at'=>'تاریخ ثبت','national_code'=>'کد ملی','mobile'=>'شماره همراه','vehicle_id'=>'شناسه خودرو']],
            'vehicles'=>['title'=>'خودروها','module'=>'drivers','table'=>'vehicles','date'=>'created_at',
                'filters'=>['search','active','driverSearch','plateFirst','plateLetter','plateMiddle','plateRegion'],
                'fields'=>['id'=>'شناسه','plate'=>'پلاک','model'=>'مدل خودرو','tariff_vehicle_class'=>'کلاس تعرفه','capacity'=>'ظرفیت','is_active'=>'وضعیت']],
            'services'=>['title'=>'سرویس‌ها','module'=>'services','table'=>'services','date'=>'created_at',
                'filters'=>['search','schoolId','driverId','packId','status','active','shift','studentSearch'],
                'fields'=>['id'=>'شناسه','title'=>'عنوان سرویس','code'=>'کد سرویس','capacity'=>'ظرفیت','shift'=>'شیفت','status'=>'وضعیت سرویس','is_active'=>'فعال','created_at'=>'تاریخ ثبت','school_id'=>'شناسه مدرسه','driver_id'=>'شناسه راننده']],
            'invoices'=>['title'=>'فاکتورهای صادرشده (مبلغ اولیه)','module'=>'finance','table'=>'invoices','date'=>'issue_date',
                'filters'=>['search','partyType','paymentState','status','amountMin','amountMax','contractOnly','remainingOnly'],
                'fields'=>['id'=>'شناسه','title'=>'عنوان','party_type'=>'نوع طرف حساب','amount'=>'مبلغ اولیه (ریال)','status'=>'وضعیت سند','issue_date'=>'تاریخ صدور','due_date'=>'سررسید','created_at'=>'تاریخ ثبت','party_id'=>'شناسه طرف حساب'],
                'money'=>['amount']],
            'payments'=>['title'=>'دریافتی‌های ثبت‌شده','module'=>'finance','table'=>'payments','date'=>'payment_date',
                'filters'=>['search','method','invoiceId','amountMin','amountMax'],
                'fields'=>['id'=>'شناسه','invoice_id'=>'شناسه فاکتور','amount'=>'مبلغ (ریال)','payment_date'=>'تاریخ پرداخت','method'=>'روش پرداخت','reference_no'=>'پیگیری','created_at'=>'تاریخ ثبت'],
                'money'=>['amount']],
            'ledger'=>['title'=>'دفتر دریافت و پرداخت','module'=>'finance','table'=>'ledger_entries','date'=>'entry_date',
                'filters'=>['search','partySearch','partyType','direction','method','active','amountMin','amountMax'],
                'fields'=>['id'=>'شناسه','entry_date'=>'تاریخ','direction'=>'نوع عملیات','party_type'=>'طرف حساب','amount'=>'مبلغ (ریال)','method'=>'روش','reference_no'=>'پیگیری','note'=>'توضیحات','is_active'=>'وضعیت','party_id'=>'شناسه طرف حساب'],
                'money'=>['amount']],
            'driver-payments'=>['title'=>'پرداخت‌های رانندگان','module'=>'finance','table'=>'driver_payments','date'=>'payment_date',
                'filters'=>['search','driverId','amountMin','amountMax'],
                'fields'=>['id'=>'شناسه','driver_id'=>'شناسه راننده','payment_date'=>'تاریخ پرداخت','amount'=>'مبلغ (ریال)','payment_type'=>'نوع پرداخت','reference_no'=>'پیگیری','note'=>'توضیحات'],'money'=>['amount']],
            'driver-work'=>['title'=>'کارکرد ثبت‌شده (نه حقوق محاسبه‌شده)','module'=>'finance','table'=>'driver_work','date'=>'work_date',
                'filters'=>['search','driverId','serviceId','status','amountMin','amountMax'],
                'fields'=>['id'=>'شناسه','driver_id'=>'شناسه راننده','service_id'=>'شناسه سرویس','work_date'=>'تاریخ کارکرد','amount'=>'مبلغ ثبت‌شده (ریال)','amount_basis'=>'نوع مبنای مبلغ','status'=>'وضعیت','note'=>'توضیحات','created_at'=>'تاریخ ثبت'],'money'=>['amount']],
            'cheques'=>['title'=>'چک‌های دریافتی','module'=>'finance','table'=>'cheque_receipts','date'=>'due_date',
                'filters'=>['search','status','amountMin','amountMax'],
                'fields'=>['id'=>'شناسه','serial_no'=>'شماره چک','bank_name'=>'بانک','branch_name'=>'شعبه','bank_account'=>'شماره حساب','received_from'=>'دریافت از','received_date'=>'تاریخ دریافت','due_date'=>'سررسید','amount'=>'مبلغ (ریال)','status'=>'وضعیت','description'=>'بابت'],'money'=>['amount']]
        ];
        if(!isset($definitions[$key]))throw new AuthException(404,'گزارش یافت نشد.','REPORT_NOT_FOUND');
        $d=$definitions[$key];$table=$d['table'];
        $c=self::fields($d['fields'],$table,$d['money']??[]);
        $add=static function(string $name,string $label,string $sql,bool $money=false,?string $permission=null)use(&$c):void{
            $c[$name]=['label'=>$label,'sql'=>$sql,'money'=>$money,'permission'=>$permission];
        };
        $person="CONCAT_WS(' ',ref.first_name,ref.last_name)";
        if(in_array($key,['students','services'],true))
            $add('school_name','نام مدرسه',self::related('schools','school_id','ref.name',$table));
        if($key==='students'){
            $add('region','ناحیه',self::related('schools','school_id','ref.region',$table));
            $add('driver_name','راننده',"(SELECT CONCAT_WS(' ',d.first_name,d.last_name) FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=students.agency_id JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id WHERE ss.student_id=students.id AND sv.is_active=1 ORDER BY sv.id LIMIT 1)");
            $add('assigned_service_id','شناسه سرویس',"(SELECT sv.id FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=students.agency_id WHERE ss.student_id=students.id AND sv.is_active=1 AND sv.status<>'cancelled' ORDER BY sv.id LIMIT 1)");
            $add('service_name','سرویس',"(SELECT sv.title FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=students.agency_id WHERE ss.student_id=students.id AND sv.is_active=1 AND sv.status<>'cancelled' ORDER BY sv.id LIMIT 1)");
            $add('has_contract','وجود قرارداد فعال (بدون کنترل تاریخ)',DomainService::studentHasContractSql(),false,'finance.view');
            $add('assignment_state','وضعیت تخصیص فعلی',StudentReportSource::currentAssignmentSql());
            $add('valid_contract_state','اعتبار فعلی قرارداد',StudentReportSource::currentContractSql(),false,'finance.view');
            $add('valid_invoice_state','اعتبار فاکتور سال ثبت‌شده',StudentReportSource::currentInvoiceSql(),false,'finance.view');
            // Lazy domain SQL: constructing the catalog does not query any
            // financial schema or expose financial columns to non-finance roles.
            foreach(['annual_fee'=>'مبلغ سالانه','contract_amount'=>'مبلغ قرارداد','invoice_total'=>'جمع فاکتورها','paid_total'=>'جمع دریافتی','outstanding_fee'=>'مانده بدهی','student_credit'=>'بستانکاری'] as $name=>$label)
                $add($name,$label.' (ریال)','',true,'finance.view');
            $c['monthly_fee']['permission']='finance.view';
            foreach(['national_code','mobile','guardian_national_code','emergency_phone','address','return_address','guardian_first_name','guardian_last_name','father_name'] as $sensitive)
                $c[$sensitive]['permission']='students.manage';
        }
        if(in_array($key,['services','driver-payments','driver-work'],true))
            $add('driver_name','نام راننده',self::related('drivers','driver_id',$person,$table));
        if($key==='drivers')$add('vehicle_name','خودرو',self::related('vehicles','vehicle_id',"CONCAT_WS(' · ',ref.model,ref.plate)",$table));
        if($key==='driver-work')$add('service_name','نام سرویس',self::related('services','service_id','ref.title',$table));
        if($key==='payments')$add('invoice_title','فاکتور',self::related('invoices','invoice_id','ref.title',$table));
        if(in_array($key,['invoices','ledger'],true)){
            $party="CASE $table.party_type WHEN 'student' THEN ".self::related('students','party_id',$person,$table).
                " WHEN 'driver' THEN ".self::related('drivers','party_id',$person,$table).
                " WHEN 'school' THEN ".self::related('schools','party_id','ref.name',$table).
                " WHEN 'agency' THEN (SELECT name FROM agencies WHERE id=$table.party_id AND id=$table.agency_id) END";
            $add('party_name','نام طرف حساب',$party);
        }
        if($key==='ledger')$add('company_account_name','حساب شرکت',self::related('accounting_accounts','company_account_id',"CONCAT_WS(' · ',ref.code,ref.title)",$table));
        // Explicit sensitive columns remain selectable only within their
        // owning module. They are never selected in default previews.
        $sensitive=['national_code','mobile','guardian_national_code','emergency_phone','address','return_address','bank_account','reference_no','phone','guardian_first_name','guardian_last_name','father_name'];
        $default=array_values(array_filter(array_keys($c),static fn($k)=>!in_array($k,$sensitive,true)&&!str_ends_with($k,'_id')&&!in_array($k,['note','description','annual_fee','contract_amount','invoice_total','paid_total','outstanding_fee','student_credit','has_contract'],true)));
        $d['columns']=$c;$d['default']=$default;
        $d['filters']=array_values(array_unique([...$d['filters'],'dateFrom','dateTo']));
        return $d;
    }

    public static function authorize(int $uid,int $aid,string $key):array
    {
        Authorization::requireAgencyAccess($uid,$aid);
        $d=self::definition($key);
        $permissions=Authorization::permissions($uid);
        if(!in_array('reports.view',$permissions,true)||!in_array($d['module'].'.view',$permissions,true))
            throw new AuthException(403,'مجوز مشاهده این گزارش وجود ندارد.','FORBIDDEN');
        if(!empty($d['requiresFinance'])&&!in_array('finance.view',$permissions,true))
            throw new AuthException(403,'مجوز مشاهده اطلاعات مالی این گزارش وجود ندارد.','FORBIDDEN');
        foreach($d['additionalPermissions']??[] as $permission)if(!in_array($permission,$permissions,true))throw new AuthException(403,'مجوز مشاهده اطلاعات مرتبط گزارش وجود ندارد.','FORBIDDEN');
        if(!empty($d['supervisionSource']))SupervisionReport::authorize($uid,$key);
        if(!empty($d['schoolOperations'])){
            SchoolOperationsReport::requireSchema(\ServiceYar\Database\Connection::get());
            if(in_array($key,['school-dossier','service-dossier'],true)&&!in_array('finance.view',$permissions,true))
                foreach(['amount','secondary_amount'] as $field)unset($d['columns'][$field]);
        }
        if($key==='student-dossier'){
            $d['financeAllowed']=in_array('finance.view',$permissions,true);
            if(!$d['financeAllowed']){
                $d['title']='پرونده عملیاتی دانش‌آموز';
                $d['note']='شناسه دانش‌آموز الزامی است؛ به علت سطح دسترسی، اطلاعات مالی و هویتی حساس نمایش داده نمی‌شود.';
            }
        }
        if(!empty($d['fleetSource'])){
            FleetReportSource::requireSchema(\ServiceYar\Database\Connection::get());
            if(!empty($d['fleetEvidenceRequired'])&&!\ServiceYar\Domain\FleetHistoricalEvidence::ready(\ServiceYar\Database\Connection::get()))
                throw new AuthException(503,'میگریشن ۰۲۰۴ سوابق مستند ناوگان را وارد کنید.','FLEET_EVIDENCE_SCHEMA_REQUIRED');
            $d['financeAllowed']=in_array('finance.view',$permissions,true);
            $d['parentAllowed']=in_array('messages.view',$permissions,true);
            if($key==='driver-temporary-summary'&&!$d['financeAllowed'])unset($d['columns']['recorded_work_days']);
            if($key==='driver-performance'&&!$d['parentAllowed'])
                foreach(['parent_feedback_count','parent_score_count','parent_average_score','parent_unverified_count'] as $field)unset($d['columns'][$field]);
            if(in_array($key,['driver-dossier','vehicle-dossier'],true)){
                $d['financeAllowed']=in_array('finance.view',$permissions,true);
                if(!$d['financeAllowed'])foreach(['amount','secondary_amount'] as $field)unset($d['columns'][$field]);
            }
        }
        if(!empty($d['studentSource']))StudentReportSource::requireSchema(\ServiceYar\Database\Connection::get());
        if(!empty($d['financialAudit']))FinancialAuditReport::requireSchema(\ServiceYar\Database\Connection::get());
        if(!empty($d['evidenceRequired']))\ServiceYar\Domain\ReportingEvidence::scope($uid,$aid);
        foreach($d['columns'] as $name=>$col)
            if(!empty($col['permission'])&&!in_array($col['permission'],$permissions,true))unset($d['columns'][$name]);
        $d['default']=array_values(array_intersect($d['default'],array_keys($d['columns'])));
        if($key==='students'&&!in_array('finance.view',$permissions,true))
            $d['filters']=array_values(array_diff($d['filters'],['studentContractState','studentPaymentState','studentValidity','studentInvoiceState']));
        if($key==='students'&&!in_array('students.manage',$permissions,true))
            $d['filters']=array_values(array_diff($d['filters'],['nationalCode','mobile','search']));
        return $d;
    }

    public static function keys():array
    {
        return array_values(array_unique(['schools','students','drivers','vehicles','services','invoices','payments','ledger','driver-payments','driver-work','cheques',...array_keys(SupervisionReport::definitions()),...array_keys(StudentReportSource::definitions()),...array_keys(SchoolOperationsReport::definitions()),...array_keys(FleetReportSource::definitions()),...array_keys(FinancialReportSource::definitions()),...array_keys(FinancialAuditReport::definitions())]));
    }
    public static function category(string $key,array $d):string
    {
        if(!empty($d['supervisionSource']))return 'supervision';
        if(!empty($d['financialAudit'])||in_array($key,['posting-audit','unposted-finance','duplicate-transactions','journal-audit'],true))return 'audit';
        if(!empty($d['studentSource'])||in_array($key,['students','student-balances','discount-effects','student-ledger-outflows'],true))return 'students';
        if(in_array($key,['driver-payments','driver-work','driver-payable-review','payroll-snapshots','payroll-adjustments'],true)||str_starts_with($key,'driver'))return 'drivers';
        if(!empty($d['fleetSource'])||$key==='vehicles')return 'fleet';
        if(!empty($d['schoolOperations'])||in_array($key,['schools','services'],true))return 'schools';
        return 'finance';
    }
    public static function customFields(string $key,array $d):array
    {
        $groups=match($key){
            'students'=>['academic_year','grade','service_status','shift','school_id','is_active'],
            'schools'=>['region','school_type','is_active'],
            'drivers'=>['status','is_active'],
            'vehicles'=>['tariff_vehicle_class','is_active'],
            'services'=>['shift','status','school_id','is_active'],
            'payments'=>['method'],
            'invoices'=>['party_type','status'],
            default=>[]
        };
        $groups=array_values(array_intersect($groups,array_keys($d['columns'])));
        $sum=in_array($key,['payments','invoices'],true)&&isset($d['columns']['amount'])?['amount']:[];
        return ['groups'=>$groups,'sums'=>$sum];
    }

    public static function catalog(int $uid,int $aid,bool $includeStatus=false):array
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,'reports.view');
        $out=[];$unavailable=0;
        foreach(self::keys() as $key){
            try{$d=self::authorize($uid,$aid,$key);}catch(AuthException $e){if($e->status===403)continue;if(in_array($e->codeName,['REPORT_EVIDENCE_SCHEMA_REQUIRED','FINANCIAL_AUDIT_SCHEMA_REQUIRED','STUDENT_REPORT_SCHEMA_REQUIRED','FLEET_REPORT_SCHEMA_REQUIRED','FLEET_EVIDENCE_SCHEMA_REQUIRED','SCHOOL_OPERATIONS_SCHEMA_REQUIRED','SUPERVISION_SCHEMA_REQUIRED'],true)){$unavailable++;continue;}throw $e;}
            $columns=[];
            foreach($d['columns'] as $name=>$c)$columns[]=['key'=>$name,'label'=>$c['label'],'money'=>$c['money']];
            $out[]=['key'=>$key,'title'=>$d['title'],'category'=>self::category($key,$d),'customFields'=>self::customFields($key,$d),'columns'=>$columns,'defaultColumns'=>$d['default'],'filters'=>$d['filters'],'note'=>$d['note']??null,'financialSource'=>$d['financialSource']??false,'financialAudit'=>$d['financialAudit']??false,'studentSource'=>$d['studentSource']??false,'fleetSource'=>$d['fleetSource']??false,'schoolOperations'=>$d['schoolOperations']??false,'supervisionSource'=>$d['supervisionSource']??false];
        }
        return $includeStatus?['items'=>$out,'schemaUnavailableCount'=>$unavailable]:$out;
    }
}
