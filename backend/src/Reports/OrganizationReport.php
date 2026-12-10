<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\OperationsService;

/** Organization reads use a server-validated set of tenant IDs, never HTTP fan-out.
 * Current-record metrics are not reconstructed historical populations. */
final class OrganizationReport
{
    private static function invalid():never{throw new AuthException(422,'فیلتر گزارش سازمانی نامعتبر است.','INVALID_ORGANIZATION_FILTER');}
    private static function denied():never{throw new AuthException(403,'دسترسی به محدوده سازمانی مجاز نیست.','SCOPE_FORBIDDEN');}
    private const CORE=['reports.view','students.view','schools.view','drivers.view','services.view'];
    private static function id(mixed $v):int
    {
        if(!is_scalar($v)||!preg_match('/^[1-9][0-9]{0,17}$/D',(string)$v))self::invalid();
        return (int)$v;
    }
    private static function query(PDO $p,string $sql,array $args=[]):array
    {
        $q=$p->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private static function guard(array $s):array
    {
        if(!empty($s['impersonation']))self::denied();
        $uid=(int)$s['id'];$permissions=Authorization::permissions($uid);
        if(array_diff(self::CORE,$permissions))self::denied();
        return [$uid,$permissions,Authorization::isSuperAdmin($uid)];
    }
    public static function options(array $s):array
    {
        [$uid,$permissions,$admin]=self::guard($s);$p=Connection::get();
        $companies=$admin?self::query($p,'SELECT id,name,is_active FROM agencies ORDER BY name,id'):
            self::query($p,'SELECT a.id,a.name,a.is_active FROM agencies a JOIN agency_users u ON u.agency_id=a.id WHERE u.user_id=? ORDER BY a.name,a.id',[$uid]);
        $ids=array_map(static fn($r)=>(int)$r['id'],$companies);
        $scope=$ids?implode(',',$ids):'0';
        return ['companies'=>$companies,'multiCompany'=>$admin,
            'regions'=>array_column(self::query($p,"SELECT DISTINCT region FROM schools WHERE agency_id IN ($scope) AND NULLIF(TRIM(region),'') IS NOT NULL ORDER BY region"),'region'),
            'academicYears'=>array_column(self::query($p,"SELECT DISTINCT academic_year FROM students WHERE agency_id IN ($scope) AND NULLIF(TRIM(academic_year),'') IS NOT NULL ORDER BY academic_year DESC"),'academic_year'),
            'financeAllowed'=>in_array('finance.view',$permissions,true),'activityAllowed'=>in_array('monitoring.view',$permissions,true)&&in_array('users.view',$permissions,true),
            'supervisionReady'=>SupervisionReport::ready($p),
            'supervisionDiagnostics'=>$admin&&in_array('monitoring.view',$permissions,true)?SupervisionReport::inspect($p):null];
    }
    private static function scope(array $s,array $f):array
    {
        [$uid,$permissions,$admin]=self::guard($s);
        $scope=$f['scope']??($admin?'all':'current');
        if(!in_array($scope,['current','selected','all'],true))self::invalid();
        if(!$admin&&$scope!=='current')self::denied();
        $p=Connection::get();
        if($scope==='all'){
            if(isset($f['agencyIds'])||isset($f['agencyId']))self::invalid();
            $ids=array_map('intval',array_column(self::query($p,'SELECT id FROM agencies ORDER BY id'),'id'));
        }elseif($scope==='selected'){
            $raw=$f['agencyIds']??null;
            if(isset($f['agencyId'])||!is_string($raw)||strlen($raw)>12000||!preg_match('/^[1-9][0-9]{0,17}(,[1-9][0-9]{0,17})*$/D',$raw))self::invalid();
            $ids=array_values(array_unique(array_map([self::class,'id'],explode(',',$raw))));
        }else{
            if(isset($f['agencyIds']))self::invalid();
            $ids=[self::id($f['agencyId']??null)];
        }
        if(count($ids)>1000)self::invalid();
        if($ids){
            $list=implode(',',$ids);
            if((int)$p->query("SELECT COUNT(*) FROM agencies WHERE id IN ($list)")->fetchColumn()!==count($ids))self::denied();
        }
        if(!$admin)Authorization::requireAgencyAccess($uid,$ids[0]);
        sort($ids,SORT_NUMERIC);
        return [$uid,$permissions,$ids];
    }
    private static function filters(array $f):array
    {
        foreach($f as $k=>$v)if(!in_array($k,['scope','agencyId','agencyIds','region','academicYear','dateFrom','dateTo','page','limit','section','format','summaryVersion','companyId','schoolId','serviceId','level','detailKey','actorId','auditModule'],true)||!is_scalar($v))self::invalid();
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $from=$f['dateFrom']??substr($today,0,7).'-01';$to=$f['dateTo']??$today;
        if(!is_string($from)||!is_string($to)||!OperationsService::validDate($from)||!OperationsService::validDate($to)||$from>$to||$to>$today||(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>731)self::invalid();
        $region=(string)($f['region']??'');$year=(string)($f['academicYear']??'');
        if(mb_strlen($region)>100||mb_strlen($year)>20)self::invalid();
        $section=$f['section']??'operations';if(!in_array($section,['operations','finance','activity'],true))self::invalid();
        $page=filter_var($f['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
        $limit=filter_var($f['limit']??50,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>200]]);
        if(!$page||!$limit)self::invalid();
        return compact('today','from','to','region','year','section','page','limit');
    }
    private static function fields(string $section):array
    {
        return ['agency_id'=>'شناسه شرکت','company_name'=>'شرکت','company_active'=>'فعال بودن شرکت']+match($section){
            'finance'=>['income'=>'درآمد ثبت‌شده (ریال)','expense'=>'هزینه ثبت‌شده (ریال)','student_receivable'=>'مطالبات فعلی دانش‌آموز (ریال)','student_credit'=>'بستانکاری فعلی دانش‌آموز (ریال)','driver_payable'=>'مانده مستند رانندگان (ریال)','approved_salary'=>'حقوق مصوب دوره (ریال)','journal_documents'=>'اسناد مصوب دوره','unclassified'=>'گردش طبقه‌بندی‌نشده (ریال)','unposted_sources'=>'منابع فاقد ثبت مصوب','posting_issues'=>'مغایرت پیوند مالی','source_count'=>'تعداد منابع مالی دوره','posting_issue_rate'=>'مغایرت به ازای ۱۰۰ منبع (رویداد/پیوند)','evidence_state'=>'وضعیت شواهد'],
            'activity'=>['registered_users'=>'کاربران فعال عضو فعلی','registered_managers'=>'مدیران فعال عضو فعلی','active_users'=>'کاربران دارای درخواست ثبت‌شده','active_managers'=>'مدیران فعلی دارای فعالیت ثبت‌شده','active_user_rate'=>'نسبت کاربران فعال در گزارش (٪)','request_count'=>'درخواست‌های ثبت‌شده','error_count'=>'خطاهای HTTP ثبت‌شده','error_rate'=>'نرخ خطا (٪)','used_modules'=>'تعداد ماژول‌های ثبت‌شده','parent_reports'=>'گزارش والدین (نه شکایت تأییدشده)','parent_rate'=>'گزارش به ازای ۱۰۰ پرونده فعلی','unanswered'=>'فاقد پاسخ فعلی','documented_responses'=>'پاسخ با زمان مستند','response_seconds'=>'میانگین ثانیه تا پاسخ مستند','active_students'=>'مخرج: پرونده فعال فعلی','evidence_state'=>'وضعیت شواهد'],
            default=>['active_students'=>'پرونده فعال','applicants'=>'متقاضیان فعال','covered'=>'تخصیص یکتای معتبر','coverage_rate'=>'پوشش متقاضیان (٪)','student_share'=>'سهم پرونده از محدوده انتخابی (٪)','active_schools'=>'مدارس فعال شرکتی','covered_catalog_schools'=>'مدارس مرجع دارای متقاضی تخصیص‌یافته','catalog_denominator'=>'مدارس مرجع در محدوده ناحیه','catalog_coverage'=>'پوشش مدارس مرجع (٪)','regions'=>'ناحیه دارای پرونده فعال','active_drivers'=>'رانندگان فعال','active_vehicles'=>'خودروهای فعال','active_services'=>'سرویس‌های فعال','nominal_seats'=>'ظرفیت اسمی خودروهای فعال','verified_vehicles'=>'خودرو با ظرفیت مستند امروز','verified_free_seats'=>'ظرفیت آزاد مستند در اوج','free_seats'=>'ظرفیت آزاد کل (فقط شواهد کامل)','assignment_conflicts'=>'تعارض تخصیص متقاضی','conflict_rate'=>'تعارض تخصیص (٪ متقاضیان)','incomplete_students'=>'پرونده دارای حداقل یک نقص','missing_identity'=>'پرونده دارای نقص هویتی پایه','invalid_school'=>'پرونده بدون مدرسه معتبر فعال','missing_history'=>'پرونده با عضویت فعال فاقد سابقه تاریخ‌دار','duplicate_identity'=>'نامزد کد ملی تکراری داخل شرکت','quality_issue_rate'=>'نقص داده (٪ پرونده‌ها)','registrations'=>'ایجاد پرونده باقی‌مانده در دوره','terminations'=>'افراد دارای خاتمه مستند','transfers'=>'افراد دارای انتقال مستند','registration_rate'=>'ایجاد پرونده به ازای ۱۰۰ پرونده فعلی','termination_rate'=>'خاتمه به ازای ۱۰۰ پرونده فعلی','transfer_rate'=>'انتقال به ازای ۱۰۰ پرونده فعلی','driver_docs'=>'مدارک رانندگان ثبت‌شده','driver_doc_issues'=>'مدارک راننده نیازمند بررسی','drivers_with_documents'=>'راننده دارای مدرک ثبت‌شده','driver_document_coverage'=>'پوشش ثبت مدرک راننده (٪)','vehicle_docs'=>'مدارک خودرو ثبت‌شده','vehicle_doc_issues'=>'مدارک خودرو نیازمند بررسی','vehicles_with_documents'=>'خودرو دارای مدرک ثبت‌شده','vehicle_document_coverage'=>'پوشش ثبت مدرک خودرو (٪)','evidence_state'=>'وضعیت شواهد']
        };
    }
    private static function note(string $section):string
    {
        return match($section){
            'finance'=>'مبالغ دقیق ریالی از گزارش‌های مالی موجود: درآمد/هزینه بر اساس سند تأییدشده و طبقه‌بندی فعلی؛ مطالبات و بستانکاری دانش‌آموز و بدهی مستند راننده مانده فعلی‌اند. حقوق بر مبنای پایان دوره سند مصوب؛ تداخل یا نبود سند نامشخص است. نرخ مغایرت، تعداد پیوندهای نامعتبر نسبت به تعداد منابع دوره است و ممکن است بیش از ۱۰۰ باشد. فیلتر سال تحصیلی/ناحیه برای مالی قابل اعمال نیست.',
            'activity'=>'آمار فعالیت از درخواست‌های ثبت‌شده ۰۲۰۵، نه همه بازدیدها یا ورودها. مدیران از نقش و عضویت فعلی؛ فعالیت نسبت به اعضای فعال فعلی، نه جمعیت تاریخی. گزارش والدین معادل شکایت تأییدشده نیست؛ زمان پاسخ فقط گذار مستند. نرخ گزارش والدین بر مبنای پرونده فعال فعلی است. فیلتر سال تحصیلی/ناحیه برای فعالیت قابل اعمال نیست.',
            default=>'پرونده فعال بر اساس وضعیت فعلی؛ هر شناسه پرونده فقط یک‌بار، نه شخص یکتا بین شرکت‌ها. پوشش = متقاضی فعال با دقیقاً یک عضویت فعال سازگار با مدرسه / همه متقاضیان فعال. سهم = پرونده شرکت / کل پرونده‌های محدوده انتخاب‌شده. مدرسه مرجع با پیوند صریح و بدون تعارض کاتالوگ شمارش می‌شود؛ تعداد مدارس شرکتی قابل جمع به عنوان مدارس فیزیکی نیست. راننده و خودرو در ناحیه بر اساس سرویس اصلی فعال یا جایگزین مستند امروز؛ سال فقط پرونده‌های دانش‌آموز را محدود می‌کند. ظرفیت آزاد فقط شواهد معتبر امروز (۰۲۰۴)؛ نبود شواهد صفر نیست. ثبت‌نام = ایجاد پرونده باقی‌مانده؛ انتقال و خاتمه فقط رویداد مستند و نرخ‌ها نسبت به پرونده فعال فعلی‌اند، نه نرخ ریزش تاریخی. مدارک شمارش رکورد مستند، نه احراز صلاحیت قانونی؛ پوشش ثبت مدرک با تعداد راننده/خودرو دارای مدرک تقسیم بر تعداد دارایی فعال محاسبه می‌شود. وضعیت تاریخی از داده فعلی بازسازی نمی‌شود.'
        };
    }
    private static function merge(array &$rows,array $data,array $keys,bool $zero=true):void
    {
        foreach($rows as &$r)foreach($keys as $key)$r[$key]=$zero?0:null;unset($r);
        foreach($data as $v){$id=(int)$v['agency_id'];if(!isset($rows[$id]))throw new \LogicException('Unexpected organization scope');foreach($keys as $key)$rows[$id][$key]=$v[$key]===null?null:($zero?(int)$v[$key]:$v[$key]);}
    }
    private static function ratio(mixed $n,mixed $d):?string
    {return $n===null||$d===null||(int)$d===0?null:number_format(100*(int)$n/(int)$d,2,'.','');}
    private static function cohort(string $scope,array $v,array &$args,bool $active=true):string
    {
        $args=[];$w="st.agency_id IN ($scope)";
        if($active)$w.=" AND st.is_active=1 AND st.deleted_at IS NULL";
        if($v['year']!==''){$w.=" AND st.academic_year=?";$args[]=$v['year'];}
        if($v['region']!==''){$w.=" AND sc.region=?";$args[]=$v['region'];}
        return "SELECT st.id,st.agency_id,st.school_id,st.service_status,st.created_at,sc.region,sc.id resolved_school_id,
            CASE WHEN sc.id IS NULL OR sc.is_active<>1 THEN 1 ELSE 0 END invalid_school,
            CASE WHEN NULLIF(TRIM(st.first_name),'') IS NULL OR NULLIF(TRIM(st.last_name),'') IS NULL OR NULLIF(TRIM(st.mobile),'') IS NULL OR NULLIF(TRIM(st.national_code),'') IS NULL OR NULLIF(TRIM(st.academic_year),'') IS NULL THEN 1 ELSE 0 END missing_identity,
            CASE WHEN sc.id IS NULL OR sc.is_active<>1 OR NULLIF(TRIM(st.first_name),'') IS NULL OR NULLIF(TRIM(st.last_name),'') IS NULL OR NULLIF(TRIM(st.mobile),'') IS NULL OR NULLIF(TRIM(st.national_code),'') IS NULL OR NULLIF(TRIM(st.academic_year),'') IS NULL THEN 1 ELSE 0 END incomplete
            FROM students st LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id WHERE $w";
    }
    private static function periodCounts(array $daily,array $metrics):array
    {
        $periods=[];
        foreach($daily as $r){
            $date=strtr(ExcelLocalization::jalali($r['day']),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
            foreach(['month'=>substr($date,0,7),'year'=>substr($date,0,4)] as $kind=>$period){
                $key=$kind.':'.$period.':'.$r['agency_id'];
                $periods[$key]??=['agency_id'=>$r['agency_id'],'kind'=>$kind,'period'=>$period]+array_fill_keys($metrics,0);
                foreach($metrics as $m)$periods[$key][$m]+=(int)($r[$m]??0);
            }
        }
        ksort($periods,SORT_STRING);return array_values($periods);
    }
    /** Only unambiguous, explicit catalog associations qualify for coverage. */
    private static function catalogLinks(string $scope):string
    {
        return "SELECT agency_id,linked_school_id,MIN(catalog_school_id) catalog_school_id FROM agency_school_catalog WHERE agency_id IN ($scope) AND linked_school_id IS NOT NULL GROUP BY agency_id,linked_school_id HAVING COUNT(DISTINCT catalog_school_id)=1";
    }
    private static function operational(PDO $p,array &$rows,string $scope,array $v):array
    {
        $args=[];$cohort=self::cohort($scope,$v,$args);$today=$v['today'];$from=$v['from'];$to=$v['to'];
        $relations="SELECT s.agency_id,s.id service_id,sc.id school_id FROM services s JOIN schools sc ON sc.id=s.school_id AND sc.agency_id=s.agency_id WHERE s.agency_id IN ($scope)
            UNION SELECT s.agency_id,s.id,sc.id FROM services s JOIN service_schools ss ON ss.service_id=s.id JOIN schools sc ON sc.id=ss.school_id AND sc.agency_id=s.agency_id WHERE s.agency_id IN ($scope)";
        $base="WITH pupils AS ($cohort), relations AS ($relations), membership AS (
            SELECT p.id,COUNT(DISTINCT s.id) n,COUNT(DISTINCT CASE WHEN rel.school_id IS NOT NULL AND p.invalid_school=0 THEN s.id END) valid_n
            FROM pupils p JOIN service_students ss ON ss.student_id=p.id JOIN services s ON s.id=ss.service_id AND s.agency_id=p.agency_id AND s.is_active=1 AND s.status='active'
            LEFT JOIN relations rel ON rel.agency_id=s.agency_id AND rel.service_id=s.id AND rel.school_id=p.school_id GROUP BY p.id
        ), duplicates AS (SELECT agency_id,TRIM(national_code) code FROM students WHERE agency_id IN ($scope) AND is_active=1 AND deleted_at IS NULL AND NULLIF(TRIM(national_code),'') IS NOT NULL GROUP BY agency_id,TRIM(national_code) HAVING COUNT(*)>1),
        scored AS (SELECT p.*,CASE WHEN p.service_status IN ('pending','prepayment','waiting','assigned') THEN 1 ELSE 0 END applicant,COALESCE(m.n,0) n,COALESCE(m.valid_n,0) valid_n,
            EXISTS(SELECT 1 FROM duplicates du JOIN students st ON st.id=p.id AND st.agency_id=du.agency_id WHERE du.code=TRIM(st.national_code)) duplicate_identity,
            EXISTS(SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=p.agency_id AND sv.is_active=1 AND sv.status='active' WHERE ss.student_id=p.id
               AND NOT EXISTS(SELECT 1 FROM service_assignment_effective_dates h WHERE h.agency_id=p.agency_id AND h.student_id=p.id AND h.service_id=ss.service_id AND h.effective_from<='$today' AND (h.effective_to IS NULL OR h.effective_to>='$today'))) missing_history
            FROM pupils p LEFT JOIN membership m ON m.id=p.id)";
        self::merge($rows,self::query($p,$base." SELECT agency_id,COUNT(*) active_students,SUM(applicant) applicants,SUM(applicant=1 AND n=1 AND valid_n=1) covered,
            SUM(applicant=1 AND (n>1 OR (n=1 AND valid_n<>1))) assignment_conflicts,SUM(incomplete=1 OR duplicate_identity=1 OR missing_history=1) incomplete_students,SUM(missing_identity) missing_identity,SUM(invalid_school) invalid_school,SUM(missing_history) missing_history,SUM(duplicate_identity) duplicate_identity,COUNT(DISTINCT NULLIF(TRIM(region),'')) regions FROM scored GROUP BY agency_id",$args),
            ['active_students','applicants','covered','assignment_conflicts','incomplete_students','missing_identity','invalid_school','missing_history','duplicate_identity','regions']);
        $catalogFilter=$v['region']!==''?' WHERE region=?':'';$catalogArgs=$v['region']!==''?[$v['region']]:[];
        $catalog=(int)self::query($p,"SELECT COUNT(*) n FROM school_catalog".$catalogFilter,$catalogArgs)[0]['n'];
        $catalogRows=self::query($p,$base." SELECT DISTINCT x.agency_id,c.id catalog_id FROM scored x JOIN (".self::catalogLinks($scope).") l ON l.agency_id=x.agency_id AND l.linked_school_id=x.school_id JOIN school_catalog c ON c.id=l.catalog_school_id WHERE x.applicant=1 AND x.n=1 AND x.valid_n=1".($v['region']!==''?' AND c.region=?':''),array_merge($args,$catalogArgs));
        $unique=[];foreach($rows as &$r){$r['covered_catalog_schools']=0;$r['catalog_denominator']=$catalog;}unset($r);
        foreach($catalogRows as $r){$rows[(int)$r['agency_id']]['covered_catalog_schools']++;$unique[(int)$r['catalog_id']]=true;}
        $regionCondition=$v['region']!==''?' AND region=?':'';
        self::merge($rows,self::query($p,"SELECT agency_id,COUNT(*) active_schools FROM schools WHERE agency_id IN ($scope) AND is_active=1 $regionCondition GROUP BY agency_id",$catalogArgs),['active_schools']);
        $serviceScope="SELECT s.id,s.agency_id,s.driver_id FROM services s WHERE s.agency_id IN ($scope) AND s.is_active=1 AND s.status='active'".($v['region']!==''?" AND EXISTS(SELECT 1 FROM ($relations) x JOIN schools sc ON sc.id=x.school_id AND sc.agency_id=x.agency_id WHERE x.service_id=s.id AND x.agency_id=s.agency_id AND sc.region=?)":'');
        self::merge($rows,self::query($p,"SELECT agency_id,COUNT(*) active_services FROM ($serviceScope) t GROUP BY agency_id",$catalogArgs),['active_services']);
        $driverScope="SELECT d.id,d.agency_id,d.vehicle_id FROM drivers d WHERE d.agency_id IN ($scope) AND d.is_active=1 AND d.status='active'";
        $vehicleScope="SELECT v.id,v.agency_id,v.capacity FROM vehicles v WHERE v.agency_id IN ($scope) AND v.is_active=1";
        if($v['region']!==''){
            $asset="WITH regional_services AS ($serviceScope), related_drivers AS (SELECT agency_id,driver_id id FROM regional_services UNION SELECT t.agency_id,t.temporary_driver_id FROM service_student_temporary_drivers t JOIN regional_services s ON s.id=t.service_id AND s.agency_id=t.agency_id WHERE t.effective_from<='$today' AND t.effective_to>='$today'), related_vehicles AS (SELECT d.agency_id,d.vehicle_id id FROM related_drivers x JOIN drivers d ON d.id=x.id AND d.agency_id=x.agency_id UNION SELECT t.agency_id,t.temporary_vehicle_id FROM service_student_temporary_drivers t JOIN regional_services s ON s.id=t.service_id AND s.agency_id=t.agency_id WHERE t.effective_from<='$today' AND t.effective_to>='$today')";
            $driverScope.=" AND EXISTS(SELECT 1 FROM related_drivers x WHERE x.id=d.id AND x.agency_id=d.agency_id)";
            $vehicleScope.=" AND EXISTS(SELECT 1 FROM related_vehicles x WHERE x.id=v.id AND x.agency_id=v.agency_id)";
        }else $asset='';
        self::merge($rows,self::query($p,$asset." SELECT agency_id,COUNT(*) active_drivers FROM ($driverScope) d GROUP BY agency_id",$catalogArgs),['active_drivers']);
        self::merge($rows,self::query($p,$asset." SELECT agency_id,COUNT(*) active_vehicles,SUM(capacity) nominal_seats FROM ($vehicleScope) v GROUP BY agency_id",$catalogArgs),['active_vehicles','nominal_seats']);
        $fleetReady=(bool)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fleet_capacity_evidence'")->fetchColumn();
        foreach($rows as &$r){$r['verified_vehicles']=null;$r['verified_free_seats']=null;$r['free_seats']=null;}unset($r);
        if($fleetReady){
            $data=self::query($p,$asset." SELECT v.agency_id,COUNT(e.id) verified_vehicles,SUM(GREATEST(0,CAST(e.nominal_capacity AS SIGNED)-CAST(e.peak_used AS SIGNED))) verified_free_seats
              FROM ($vehicleScope) v LEFT JOIN fleet_capacity_evidence e ON e.id=(SELECT MAX(z.id) FROM fleet_capacity_evidence z WHERE z.agency_id=v.agency_id AND z.vehicle_id=v.id AND z.service_date='$today')
              AND e.roster_complete=1 AND e.unknown_members=0 AND SHA2(e.slots_json,256)=e.payload_hash AND e.overlap_peak<=1 AND e.peak_used<=e.nominal_capacity AND e.nominal_capacity=v.capacity GROUP BY v.agency_id",$catalogArgs);
            self::merge($rows,$data,['verified_vehicles','verified_free_seats'],false);
            foreach($rows as &$r){$r['verified_vehicles']=(int)($r['verified_vehicles']??0);if($r['active_vehicles']>0&&$r['verified_vehicles']===$r['active_vehicles'])$r['free_seats']=$r['verified_free_seats'];}unset($r);
        }
        $allArgs=[];$all=self::cohort($scope,$v,$allArgs,false);
        self::merge($rows,self::query($p,"SELECT agency_id,COUNT(*) registrations FROM ($all) x WHERE created_at>='$from' AND created_at<DATE_ADD('$to',INTERVAL 1 DAY) GROUP BY agency_id",$allArgs),['registrations']);
        // Historical region/year are not inferred from a student's current school/year.
        if($v['region']===''&&$v['year']===''){
            self::merge($rows,self::query($p,"SELECT agency_id,COUNT(DISTINCT CASE WHEN event_type IN ('terminate','detach') THEN student_id END) terminations,COUNT(DISTINCT CASE WHEN event_type IN ('transfer','school_transfer') THEN student_id END) transfers FROM school_service_change_events WHERE agency_id IN ($scope) AND status='applied' AND effective_from BETWEEN '$from' AND '$to' GROUP BY agency_id"),['terminations','transfers']);
        }else foreach($rows as &$r){$r['terminations']=null;$r['transfers']=null;}unset($r);
        self::merge($rows,self::query($p,$asset." SELECT d.agency_id,COUNT(*) driver_docs,COUNT(DISTINCT d.id) drivers_with_documents,SUM(x.expires_at IS NULL OR x.expires_at<'$today' OR x.status<>'valid' OR NULLIF(TRIM(x.document_no),'') IS NULL) driver_doc_issues FROM ($driverScope) d JOIN driver_documents x ON x.driver_id=d.id GROUP BY d.agency_id",$catalogArgs),['driver_docs','driver_doc_issues','drivers_with_documents']);
        $docReady=(bool)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='vehicle_document_evidence'")->fetchColumn();
        if($docReady)self::merge($rows,self::query($p,$asset." SELECT v.agency_id,COUNT(*) vehicle_docs,COUNT(DISTINCT v.id) vehicles_with_documents,SUM(e.expires_at IS NULL OR e.expires_at<'$today' OR e.status<>'valid' OR NULLIF(TRIM(e.document_no),'') IS NULL) vehicle_doc_issues FROM ($vehicleScope) v JOIN vehicle_document_evidence e ON e.vehicle_id=v.id AND e.agency_id=v.agency_id AND e.effective_from<='$today' AND e.id=(SELECT MAX(z.id) FROM vehicle_document_evidence z WHERE z.agency_id=v.agency_id AND z.vehicle_id=v.id AND z.document_type=e.document_type AND z.effective_from<='$today') GROUP BY v.agency_id",$catalogArgs),['vehicle_docs','vehicle_doc_issues','vehicles_with_documents']);
        else foreach($rows as &$r){$r['vehicle_docs']=null;$r['vehicle_doc_issues']=null;$r['vehicles_with_documents']=null;}unset($r);
        $total=array_sum(array_column($rows,'active_students'));
        foreach($rows as &$r){
            foreach(['coverage_rate'=>['covered','applicants'],'student_share'=>['active_students',null],'catalog_coverage'=>['covered_catalog_schools','catalog_denominator'],'conflict_rate'=>['assignment_conflicts','applicants'],'quality_issue_rate'=>['incomplete_students','active_students'],'registration_rate'=>['registrations','active_students'],'termination_rate'=>['terminations','active_students'],'transfer_rate'=>['transfers','active_students'],'driver_document_coverage'=>['drivers_with_documents','active_drivers'],'vehicle_document_coverage'=>['vehicles_with_documents','active_vehicles']] as $key=>[$n,$d])$r[$key]=self::ratio($r[$n],$d===null?$total:$r[$d]);
            $r['evidence_state']=($r['free_seats']===null||$r['terminations']===null||$r['driver_docs']===0||!$r['vehicle_docs'])?'partial':'observed';
        }unset($r);
        $daily=self::query($p,"SELECT agency_id,DATE(created_at) day,COUNT(*) registrations FROM ($all) x WHERE created_at>='$from' AND created_at<DATE_ADD('$to',INTERVAL 1 DAY) GROUP BY agency_id,day ORDER BY day,agency_id",$allArgs);
        $series=self::periodCounts($daily,['registrations']);
        if($v['region']===''&&$v['year']===''){
            $movement=self::periodCounts(self::query($p,"SELECT agency_id,effective_from day,SUM(event_type IN ('terminate','detach')) termination_events,SUM(event_type IN ('transfer','school_transfer')) transfer_events FROM school_service_change_events WHERE agency_id IN ($scope) AND status='applied' AND student_id IS NOT NULL AND effective_from BETWEEN '$from' AND '$to' AND event_type IN ('terminate','detach','transfer','school_transfer') GROUP BY agency_id,day"),['termination_events','transfer_events']);
            $combined=[];foreach($series as $r)$combined[$r['kind'].':'.$r['period'].':'.$r['agency_id']]=$r+['termination_events'=>0,'transfer_events'=>0];
            foreach($movement as $r){$k=$r['kind'].':'.$r['period'].':'.$r['agency_id'];$combined[$k]=array_replace($combined[$k]??['registrations'=>0],$r);}ksort($combined,SORT_STRING);$series=array_values($combined);
        }
        return ['active_students'=>$total,'unique_catalog_schools'=>count($unique),'catalog_denominator'=>$catalog,'catalog_coverage'=>self::ratio(count($unique),$catalog),'series'=>$series,'series_basis'=>'ماه و سال شمسی ایجاد پرونده‌های باقی‌مانده و تعداد رویداد مستند خاتمه/انتقال؛ رویدادها در فیلتر ناحیه/سال تحصیلی نامشخص‌اند؛ شمارش افراد تاریخی نیست'];
    }
    private static function finance(PDO $p,int $uid,array &$rows,string $scope,array $v):array
    {
        $range=['dateFrom'=>$v['from'],'dateTo'=>$v['to']];$from=$v['from'];$to=$v['to'];
        $sources="SELECT agency_id,id,'ledger' resource FROM ledger_entries WHERE agency_id IN ($scope) AND is_active=1 AND entry_date BETWEEN '$from' AND '$to'
          UNION ALL SELECT agency_id,id,'payments' FROM payments WHERE agency_id IN ($scope) AND payment_date BETWEEN '$from' AND '$to'
          UNION ALL SELECT agency_id,id,'driver-payments' FROM driver_payments WHERE agency_id IN ($scope) AND payment_date BETWEEN '$from' AND '$to'";
        self::merge($rows,self::query($p,"SELECT agency_id,COUNT(*) source_count FROM ($sources) x GROUP BY agency_id"),['source_count']);
        self::merge($rows,self::query($p,"SELECT agency_id,COUNT(*) journal_documents FROM accounting_documents WHERE agency_id IN ($scope) AND status='approved' AND document_date BETWEEN '$from' AND '$to' GROUP BY agency_id"),['journal_documents']);
        $series=[];
        foreach($rows as $id=>&$r){
            foreach(['income','expense','student_receivable','student_credit','driver_payable','approved_salary','unclassified','unposted_sources','posting_issues','posting_issue_rate'] as $k)$r[$k]=null;
            $r['evidence_state']='partial';
            try{
                $sum=static fn(string $key,array $filter=[])=>ReportEngine::summary($p,ReportEngine::plan($uid,$id,$key,$filter));
                $profit=$sum('profit-loss',$range)['totals'];$r['unclassified']=$profit['unclassified']??null;
                if($r['journal_documents']>0&&$r['unclassified']!==null&&preg_match('/^0+(?:\.0+)?$/D',(string)$r['unclassified'])){$r['income']=$profit['income'];$r['expense']=$profit['expense'];}
                $balance=$sum('student-balances');if($balance['total']>0){$r['student_receivable']=$balance['totals']['receivable'];$r['student_credit']=$balance['totals']['credit_balance'];}
                $driver=$sum('driver-payable-review');if($driver['total']>0)$r['driver_payable']=$driver['totals']['documented_balance'];
                $payroll=$sum('payroll-snapshots',$range);if($payroll['total']>0)$r['approved_salary']=$payroll['totals']['salary'];
                $r['unposted_sources']=$sum('unposted-finance',$range)['total'];$r['posting_issues']=$sum('posting-audit',$range)['total'];
                $r['posting_issue_rate']=self::ratio($r['posting_issues'],$r['source_count']);
                foreach(['month'=>'monthly-results','year'=>'yearly-results'] as $kind=>$key)foreach(ReportEngine::rows($p,ReportEngine::plan($uid,$id,$key,$range)) as $x)$series[]=['agency_id'=>$id,'kind'=>$kind,'period'=>$x['period'],'income'=>$x['income'],'expense'=>$x['expense'],'profit'=>$x['profit'],'unclassified'=>$x['unclassified']];
                if($r['income']!==null&&$r['driver_payable']!==null&&$r['approved_salary']!==null)$r['evidence_state']='observed';
            }catch(AuthException $e){if($e->status!==503)throw $e;}
        }unset($r);
        return ['series'=>$series,'series_basis'=>'ماه و سال شمسی؛ دفتر حسابداری تأییدشده؛ نبود دوره، صفر قطعی نیست'];
    }
    private static function activity(PDO $p,array &$rows,string $scope,array $v,array $permissions):array
    {
        $from=$v['from'];$to=$v['to'];$date="recorded_at>='$from' AND recorded_at<DATE_ADD('$to',INTERVAL 1 DAY)";
        $users="SELECT DISTINCT au.agency_id,u.id,EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.name IN ('agency_admin','school_company_manager')) manager FROM agency_users au JOIN users u ON u.id=au.user_id AND u.is_active=1 WHERE au.agency_id IN ($scope)";
        self::merge($rows,self::query($p,"SELECT agency_id,COUNT(*) registered_users,SUM(manager) registered_managers FROM ($users) x GROUP BY agency_id"),['registered_users','registered_managers']);
        self::merge($rows,self::query($p,"SELECT agency_id,COUNT(*) active_students FROM students WHERE agency_id IN ($scope) AND is_active=1 AND deleted_at IS NULL GROUP BY agency_id"),['active_students']);
        $ready=SupervisionReport::ready($p);$parent=in_array('messages.view',$permissions,true);
        $modules=implode(',',array_map(static fn($m)=>"'".$m."'",SupervisionReport::requestModules($permissions)));
        $requestScope="agency_id IN ($scope) AND module IN ($modules)";
        foreach($rows as &$r)foreach(['active_users','active_managers','request_count','error_count','used_modules','parent_reports','unanswered','documented_responses','response_seconds'] as $k)$r[$k]=null;unset($r);
        if($ready){
            self::merge($rows,self::query($p,"SELECT e.agency_id,COUNT(*) request_count,SUM(e.http_status>=400) error_count,COUNT(DISTINCT e.module) used_modules,COUNT(DISTINCT u.id) active_users,COUNT(DISTINCT CASE WHEN u.manager=1 THEN u.id END) active_managers FROM supervision_request_events e LEFT JOIN ($users) u ON u.agency_id=e.agency_id AND u.id=e.actor_id WHERE e.agency_id IN ($scope) AND e.module IN ($modules) AND e.$date GROUP BY e.agency_id"),['request_count','error_count','used_modules','active_users','active_managers'],false);
        }
        if($parent){
            $response=$ready?" LEFT JOIN (SELECT agency_id,entity_id,MIN(recorded_at) first_response FROM supervision_change_events WHERE agency_id IN ($scope) AND entity_type='parent_reports' AND JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.response_present'))='1' AND ((operation='insert' AND before_json IS NULL) OR JSON_UNQUOTE(JSON_EXTRACT(before_json,'$.response_present'))='0') GROUP BY agency_id,entity_id) e ON e.agency_id=p.agency_id AND e.entity_id=p.id":'';
            $cols=$ready?",COUNT(CASE WHEN e.first_response>=p.created_at THEN 1 END) documented_responses,ROUND(AVG(CASE WHEN e.first_response>=p.created_at THEN TIMESTAMPDIFF(SECOND,p.created_at,e.first_response) END)) response_seconds":",NULL documented_responses,NULL response_seconds";
            self::merge($rows,self::query($p,"SELECT p.agency_id,COUNT(*) parent_reports,SUM(NULLIF(TRIM(p.response),'') IS NULL) unanswered $cols FROM parent_reports p $response WHERE p.agency_id IN ($scope) AND p.is_active=1 AND p.created_at>='$from' AND p.created_at<DATE_ADD('$to',INTERVAL 1 DAY) GROUP BY p.agency_id"),['parent_reports','unanswered','documented_responses','response_seconds'],false);
        }
        foreach($rows as &$r){$r['active_user_rate']=self::ratio($r['active_users'],$r['registered_users']);$r['error_rate']=self::ratio($r['error_count'],$r['request_count']);$r['parent_rate']=self::ratio($r['parent_reports'],$r['active_students']);$r['evidence_state']='partial';}unset($r);
        $daily=$ready?self::query($p,"SELECT agency_id,DATE(recorded_at) day,COUNT(*) requests,SUM(http_status>=400) errors FROM supervision_request_events WHERE $requestScope AND $date GROUP BY agency_id,day ORDER BY day,agency_id"):[];
        $series=self::periodCounts($daily,['requests','errors']);
        $modules=$ready?self::query($p,"SELECT agency_id,module,COUNT(*) request_count,SUM(http_status>=400) error_count,COUNT(DISTINCT actor_id) recorded_actors FROM supervision_request_events WHERE $requestScope AND $date GROUP BY agency_id,module ORDER BY agency_id,module"):[];
        return ['series'=>$series,'module_usage'=>$modules,'series_basis'=>'ماه و سال شمسی ثبت UTC درخواست؛ فقط شواهد ثبت‌شده در ماژول‌های مجاز'];
    }
    private static function definitions(string $section):array
    {
        $sources=[
            'agency_id'=>'agencies.id','company_name'=>'agencies.name','company_active'=>'agencies.is_active',
            'active_students'=>'students: active, not deleted','applicants'=>'students.service_status: pending/prepayment/waiting/assigned','covered'=>'service_students + services + service_schools: exactly one valid active assignment','active_schools'=>'schools.is_active=1','covered_catalog_schools'=>'agency_school_catalog: unambiguous linked school with covered applicant','catalog_denominator'=>'school_catalog: distinct IDs in selected region','regions'=>'students joined to current schools.region','active_drivers'=>'drivers: active flag and active status','active_vehicles'=>'vehicles.is_active=1','active_services'=>'services: active flag and active status','nominal_seats'=>'SUM vehicles.capacity; distinct vehicle','verified_vehicles'=>'fleet_capacity_evidence: latest today, complete roster, SHA256, no overlap or overload, nominal capacity matches','verified_free_seats'=>'SUM documented nominal minus peak, only verified vehicles','free_seats'=>'verified_free_seats only when verified_vehicles=active_vehicles>0','assignment_conflicts'=>'active applicant with multiple or incompatible active memberships','incomplete_students'=>'union of missing identity, invalid school, missing history, duplicate identity','missing_identity'=>'students: missing name, mobile, national code or academic year','invalid_school'=>'schools: invalid tenant relation or inactive school','missing_history'=>'service_assignment_effective_dates: missing covering period for active membership','duplicate_identity'=>'students: same nonblank national code among active records within company','registrations'=>'students.created_at; retained rows including inactive','terminations'=>'school_service_change_events: applied terminate/detach; distinct student','transfers'=>'school_service_change_events: applied transfer/school_transfer; distinct student','driver_docs'=>'driver_documents: registered records for scoped active drivers','driver_doc_issues'=>'driver_documents: invalid, expired or undated/missing reference','drivers_with_documents'=>'distinct active driver IDs with any document','vehicle_docs'=>'vehicle_document_evidence: latest effective record per vehicle/type','vehicle_doc_issues'=>'vehicle_document_evidence: invalid, expired or undated/missing reference','vehicles_with_documents'=>'distinct active vehicle IDs with any documented type',
            'income'=>'profit-loss: approved journal and current account classification','expense'=>'profit-loss: approved journal and current account classification','student_receivable'=>'student-balances: exact current receivable','student_credit'=>'student-balances: exact current credit','driver_payable'=>'driver-payable-review: exact documented balance','approved_salary'=>'payroll-snapshots: approved salary, no overlapping periods','journal_documents'=>'accounting_documents: approved, date range','unclassified'=>'profit-loss: unclassified journal movement','unposted_sources'=>'unposted-finance: missing approved posting links','posting_issues'=>'posting-audit: invalid posting links','source_count'=>'active ledger entries + payments + driver payments in range',
            'registered_users'=>'agency_users + users.is_active','registered_managers'=>'current membership and agency_admin/school_company_manager roles','active_users'=>'supervision_request_events.actor_id among current active members','active_managers'=>'captured actor among current managers','request_count'=>'supervision_request_events: captured requests','error_count'=>'supervision_request_events.http_status>=400','used_modules'=>'distinct captured module codes','parent_reports'=>'active parent_reports created within date range','unanswered'=>'parent_reports.response currently blank','documented_responses'=>'supervision_change_events: first proven response transition','response_seconds'=>'mean elapsed seconds among documented responses only','evidence_state'=>'partial where required evidence is absent; observed is not certification'
        ];
        $ratios=['coverage_rate'=>['covered','applicants'],'student_share'=>['active_students','selected_scope_active_students'],'catalog_coverage'=>['covered_catalog_schools','catalog_denominator'],'conflict_rate'=>['assignment_conflicts','applicants'],'quality_issue_rate'=>['incomplete_students','active_students'],'registration_rate'=>['registrations','active_students'],'termination_rate'=>['terminations','active_students'],'transfer_rate'=>['transfers','active_students'],'driver_document_coverage'=>['drivers_with_documents','active_drivers'],'vehicle_document_coverage'=>['vehicles_with_documents','active_vehicles'],'posting_issue_rate'=>['posting_issues','source_count'],'active_user_rate'=>['active_users','registered_users'],'error_rate'=>['error_count','request_count'],'parent_rate'=>['parent_reports','active_students'],'response_seconds'=>['sum documented response elapsed seconds','documented_responses']];
        $out=[];
        foreach(self::fields($section) as $key=>$label){
            $ratio=$ratios[$key]??[null,null];$out[]=['metric'=>$key,'label'=>$label,'source'=>$sources[$key]??'derived from stated numerator and denominator','numerator'=>$ratio[0],'denominator'=>$ratio[1],'missing'=>'NULL = unavailable or undefined; zero = observed source count only, not evidence of historical completeness'];
        }
        return $out;
    }
    public static function build(array $s,array $f,bool $export=false):array
    {
        $v=self::filters($f);[$uid,$permissions,$ids]=self::scope($s,$f);
        if($v['section']==='finance'&&!in_array('finance.view',$permissions,true))self::denied();
        if($v['section']==='activity'&&array_diff(['monitoring.view','users.view'],$permissions))self::denied();
        if($v['section']!=='operations'&&($v['region']!==''||$v['year']!==''))self::invalid();
        $scope=$ids?implode(',',$ids):'0';
        return ReportEngine::snapshot(static function(PDO $p)use($v,$scope,$uid,$permissions,$f,$export){
            $rows=[];
            foreach(self::query($p,"SELECT id agency_id,name company_name,is_active company_active FROM agencies WHERE id IN ($scope) ORDER BY id") as $r)$rows[(int)$r['agency_id']]=$r;
            $summary=match($v['section']){'finance'=>self::finance($p,$uid,$rows,$scope,$v),'activity'=>self::activity($p,$rows,$scope,$v,$permissions),default=>self::operational($p,$rows,$scope,$v)};
            $series=$summary['series'];$moduleUsage=$summary['module_usage']??[];unset($summary['series'],$summary['module_usage']);
            $columns=self::fields($v['section']);$note=self::note($v['section']);
            $version=hash('sha256',json_encode([$scope,$v['region'],$v['year'],$v['from'],$v['to'],$v['section'],$rows,$summary,$series,$moduleUsage],JSON_THROW_ON_ERROR));
            if(isset($f['summaryVersion'])&&!hash_equals($version,(string)$f['summaryVersion']))throw new AuthException(409,'اطلاعات گزارش تغییر کرده است؛ پیش‌نمایش را دوباره بگیرید.','REPORT_PREVIEW_STALE');
            $total=count($rows);$summary['companies']=$total;
            $metric=match($v['section']){'finance'=>'posting_issue_rate','activity'=>'error_rate',default=>'conflict_rate'};
            $ranked=array_values(array_filter($rows,static fn($r)=>isset($r[$metric])));
            usort($ranked,static fn($a,$b)=>(float)$b[$metric]<=>(float)$a[$metric]?:((int)$a['agency_id']<=>(int)$b['agency_id']));
            [$num,$den]=match($v['section']){'finance'=>['posting_issues','source_count'],'activity'=>['error_count','request_count'],default=>['assignment_conflicts','applicants']};
            $ranking=array_map(static fn($r)=>['agency_id'=>$r['agency_id'],'company_name'=>$r['company_name'],$metric=>$r[$metric],'numerator'=>$r[$num],'denominator'=>$r[$den]],array_slice($ranked,0,10));
            $alerts=[];foreach($rows as $r)foreach(['assignment_conflicts','incomplete_students','unposted_sources','posting_issues','unanswered','driver_doc_issues','vehicle_doc_issues','error_count'] as $k)if(isset($r[$k])&&(int)$r[$k]>0)$alerts[]=['agency_id'=>$r['agency_id'],'company_name'=>$r['company_name'],'metric'=>$k,'count'=>$r[$k]];
            return ['items'=>$export?array_values($rows):array_slice(array_values($rows),($v['page']-1)*$v['limit'],$v['limit']),'columns'=>$columns,'definitions'=>self::definitions($v['section']),'summary'=>$summary,'series'=>$series,'moduleUsage'=>$moduleUsage,'ranking'=>$ranking,'alerts'=>$alerts,'note'=>$note,'asOf'=>$v['today'],'updatedAt'=>gmdate('c'),'dateFrom'=>$v['from'],'dateTo'=>$v['to'],'summaryVersion'=>$version,'pagination'=>['total'=>$total,'page'=>$v['page'],'limit'=>$v['limit'],'pages'=>(int)ceil($total/$v['limit'])]];
        });
    }
    public static function drill(array $s,array $f):array
    {
        $v=self::filters($f);[$uid,$permissions,$ids]=self::scope($s,$f);$id=self::id($f['companyId']??null);
        if(!in_array($id,$ids,true))self::denied();
        if($v['section']!=='operations')return self::evidenceDrill($uid,$id,$permissions,$v,$f);
        $level=$f['level']??'schools';$args=[];$cohort=self::cohort((string)$id,$v,$args);
        if($level==='schools'){
            $sql="WITH pupils AS ($cohort) SELECT sc.id,sc.name,sc.region,sc.is_active,COUNT(x.id) students FROM schools sc LEFT JOIN pupils x ON x.resolved_school_id=sc.id WHERE sc.agency_id=$id".($v['region']!==''?' AND sc.region=?':'')." GROUP BY sc.id,sc.name,sc.region,sc.is_active HAVING sc.is_active=1 OR COUNT(x.id)>0";
            if($v['region']!=='')$args[]=$v['region'];
            else $sql.=" UNION ALL SELECT NULL,'مدرسه فاقد انتساب معتبر',NULL,0,COUNT(*) FROM pupils WHERE resolved_school_id IS NULL HAVING COUNT(*)>0";
        }elseif(in_array($level,['services','students'],true)){
            $school=self::id($f['schoolId']??null);$schoolArgs=[$school,$id];$check='SELECT id FROM schools WHERE id=? AND agency_id=?';
            if($v['region']!==''){$check.=' AND region=?';$schoolArgs[]=$v['region'];}
            if(!self::query(Connection::get(),$check,$schoolArgs))self::denied();
            if($level==='services'){
                $sql="SELECT s.id,s.title name,COUNT(DISTINCT x.id) students FROM services s LEFT JOIN service_students ss ON ss.service_id=s.id LEFT JOIN ($cohort) x ON x.id=ss.student_id AND x.school_id=$school WHERE s.agency_id=$id AND s.is_active=1 AND s.status='active' AND (s.school_id=$school OR EXISTS(SELECT 1 FROM service_schools z WHERE z.service_id=s.id AND z.school_id=$school)) GROUP BY s.id,s.title";
            }else{
                $service=self::id($f['serviceId']??null);
                if(!self::query(Connection::get(),"SELECT id FROM services s WHERE s.id=? AND s.agency_id=? AND s.is_active=1 AND s.status='active' AND (s.school_id=$school OR EXISTS(SELECT 1 FROM service_schools z WHERE z.service_id=s.id AND z.school_id=$school))",[$service,$id]))self::denied();
                $sql="SELECT x.id,x.service_status,x.incomplete FROM ($cohort) x JOIN service_students ss ON ss.student_id=x.id AND ss.service_id=$service WHERE x.school_id=$school";
            }
        }else self::invalid();
        return ReportEngine::snapshot(static function(PDO $p)use($sql,$args,$v,$level){
            $total=(int)self::query($p,"SELECT COUNT(*) n FROM ($sql) r",$args)[0]['n'];
            $items=self::query($p,$sql.' ORDER BY id LIMIT '.$v['limit'].' OFFSET '.(($v['page']-1)*$v['limit']),$args);
            return ['level'=>$level,'items'=>$items,'pagination'=>['total'=>$total,'page'=>$v['page'],'pages'=>(int)ceil($total/$v['limit'])]];
        });
    }
    /** Each drill uses the very same authorized report source and period as the KPI.
     * Never accept arbitrary report keys or filters from the organization client. */
    private static function evidenceDrill(int $uid,int $id,array $permissions,array $v,array $f):array
    {
        if($v['region']!==''||$v['year']!==''||isset($f['schoolId'])||isset($f['serviceId']))self::invalid();
        $finance=$v['section']==='finance';
        if($finance&&!in_array('finance.view',$permissions,true))self::denied();
        if(!$finance&&array_diff(['monitoring.view','users.view'],$permissions))self::denied();
        $catalog=$finance?[
            'profit-loss'=>'درآمد و هزینه ثبت‌شده به تفکیک حساب',
            'accounting-journal'=>'ریز سند و ردیف حسابداری مصوب',
            'student-balances'=>'مطالبات و بستانکاری فعلی دانش‌آموزان',
            'driver-payable-review'=>'مانده مستند رانندگان',
            'payroll-snapshots'=>'حقوق مصوب دوره',
            'unposted-finance'=>'منشأ مالی فاقد ثبت مصوب',
            'posting-audit'=>'مغایرت سند و منشأ'
        ]:[
            'members'=>'عضویت و فعالیت ثبت‌شده کاربران',
            'supervision-requests'=>'درخواست‌های ثبت‌شده',
            'supervision-errors'=>'خطاهای ثبت‌شده',
            'supervision-parent-response'=>'گزارش فعال والدین و زمان پاسخ'
        ];
        if(!$finance&&!in_array('messages.view',$permissions,true))unset($catalog['supervision-parent-response']);
        $key=$f['detailKey']??array_key_first($catalog);
        if(!isset($catalog[$key]))self::denied();
        $range=['dateFrom'=>$v['from'],'dateTo'=>$v['to']];
        if($key==='members'){
            $allow=implode(',',array_map(static fn($m)=>"'".$m."'",SupervisionReport::requestModules($permissions)));
            return ReportEngine::snapshot(static function(PDO $p)use($id,$v,$catalog,$key,$allow,$range){
                $ready=SupervisionReport::ready($p);$args=[];
                $join=$ready?" LEFT JOIN (SELECT actor_id,COUNT(*) request_count,SUM(http_status>=400) error_count FROM supervision_request_events WHERE agency_id=$id AND module IN ($allow) AND recorded_at>=? AND recorded_at<DATE_ADD(?,INTERVAL 1 DAY) GROUP BY actor_id) e ON e.actor_id=u.id":'';
                if($ready)$args=[$range['dateFrom'],$range['dateTo']];
                $sql="SELECT u.id actor_id,EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.name IN ('agency_admin','school_company_manager')) manager,".($ready?'e.request_count,e.error_count':'NULL request_count,NULL error_count')." FROM users u JOIN agency_users au ON au.user_id=u.id AND au.agency_id=$id $join WHERE u.is_active=1";
                $total=(int)self::query($p,"SELECT COUNT(*) n FROM ($sql) x",$args)[0]['n'];
                $items=self::query($p,$sql.' ORDER BY u.id LIMIT '.$v['limit'].' OFFSET '.(($v['page']-1)*$v['limit']),$args);
                return ['detailKey'=>$key,'catalog'=>$catalog,'columns'=>['actor_id'=>'شناسه کاربر','manager'=>'نقش مدیریتی فعلی','request_count'=>'درخواست مستند','error_count'=>'خطاهای ثبت‌شده'],'items'=>$items,'note'=>'عضویت و نقش فعلی؛ نبود شاهد فعالیت معادل عدم فعالیت نیست.','pagination'=>['total'=>$total,'page'=>$v['page'],'pages'=>(int)ceil($total/$v['limit'])]];
            });
        }
        $filter=in_array($key,['student-balances','driver-payable-review'],true)?[]:$range;
        if($key==='accounting-journal')$filter['status']='approved';
        if($key==='supervision-parent-response')$filter['activeOnly']='1';
        if(isset($f['actorId'])||isset($f['auditModule'])){
            if(!in_array($key,['supervision-requests','supervision-errors'],true))self::invalid();
            if(isset($f['actorId']))$filter['actorId']=(string)self::id($f['actorId']);
            if(isset($f['auditModule'])){
                if(!in_array($f['auditModule'],SupervisionReport::requestModules($permissions),true))self::denied();
                $filter['auditModule']=$f['auditModule'];
            }
        }
        $filter['page']=$v['page'];$filter['limit']=$v['limit'];
        $result=ReportEngine::preview($uid,$id,$key,$filter);
        return ['detailKey'=>$key,'catalog'=>$catalog]+$result;
    }
    public static function stageExport(array $s,array $f):array
    {
        $format=$f['format']??'xlsx';if(!in_array($format,['xlsx','csv','html'],true))self::invalid();
        $r=self::build($s,$f,true);$money=array_values(array_intersect(array_keys($r['columns']),['income','expense','student_receivable','student_credit','driver_payable','approved_salary','unclassified']));
        $note=$r['note'].' | '.$r['dateFrom'].' تا '.$r['dateTo'].' | تاریخ مشاهده: '.$r['updatedAt'];
        $columns=$r['columns'];
        if($format==='html'){
            $brief=match($f['section']??'operations'){
                'finance'=>['company_name','income','expense','student_receivable','driver_payable','approved_salary','posting_issue_rate','evidence_state'],
                'activity'=>['company_name','registered_users','active_user_rate','request_count','error_rate','parent_reports','parent_rate','response_seconds','evidence_state'],
                default=>['company_name','active_students','coverage_rate','student_share','active_schools','active_drivers','active_vehicles','active_services','free_seats','quality_issue_rate','conflict_rate','evidence_state']
            };
            $columns=array_intersect_key($columns,array_flip($brief));$note='خلاصه مدیریتی؛ جزئیات همه شاخص‌ها در فایل Excel موجود است. '.$note;
        }
        $file=ReportOutput::build($format,$columns,$r['items'],count($r['items']),$money,[],$note);
        if($format==='xlsx'){
            $periodCols=['agency_id'=>'شناسه شرکت','kind'=>'نوع دوره','period'=>'دوره شمسی']+match($f['section']??'operations'){
                'finance'=>['income'=>'درآمد','expense'=>'هزینه','profit'=>'نتیجه','unclassified'=>'طبقه‌بندی‌نشده'],
                'activity'=>['requests'=>'درخواست','errors'=>'خطا'],default=>['registrations'=>'ایجاد پرونده','termination_events'=>'رویداد خاتمه','transfer_events'=>'رویداد انتقال']};
            try{ReportOutput::appendSheets($file,[
                ['name'=>'تعاریف شاخص‌ها','columns'=>['metric'=>'شناسه شاخص','label'=>'عنوان','source'=>'مبنای محاسبه','numerator'=>'صورت','denominator'=>'مخرج','missing'=>'اعتبار داده'],'rows'=>$r['definitions']],
                ['name'=>'مقایسه دوره‌ای','columns'=>$periodCols,'rows'=>$r['series'],'money'=>['income','expense','profit','unclassified']],
                ['name'=>'هشدارها','columns'=>['agency_id'=>'شرکت','company_name'=>'نام شرکت','metric'=>'شاخص','count'=>'تعداد'],'rows'=>$r['alerts']],
                ...(($f['section']??'operations')==='activity'?[['name'=>'کاربرد ماژول‌ها','columns'=>['agency_id'=>'شرکت','module'=>'ماژول','request_count'=>'درخواست','error_count'=>'خطا','recorded_actors'=>'کاربران ثبت‌شده'],'rows'=>$r['moduleUsage']]]:[])
            ]);}catch(\Throwable $e){@unlink($file);throw $e;}
        }
        return ['file'=>$file,'format'=>$format];
    }

    public static function export(array $s,array $f):never
    {
        $staged=self::stageExport($s,$f);
        ReportOutput::download($staged['file'],'organization-report.'.$staged['format'],$staged['format']);
    }
}
