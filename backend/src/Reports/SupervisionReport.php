<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\OperationsService;
use ServiceYar\Monitoring\AuditTriggerPolicy;

final class SupervisionReport
{
    /** No dynamic table or column names from request parameters. */
    private const MODULES=[
        'students'=>['students'],'drivers'=>['drivers','vehicles','portal_vehicle_change_requests'],
        'schools'=>['schools'],'services'=>['services','service_students','service_assignment_effective_dates','school_service_identity_periods','school_service_change_events','driver_changes'],
        'finance'=>['contracts','invoices','payments','ledger_entries','ledger','driver_payments','driver-payments','driver_work','driver-work','payroll_documents','payroll_document_lines','payroll-documents','student_discounts','student-discounts','installment_plans','financial_reconstruction_runs','financial_reconstruction_lines','financial_reconstruction_finalized_payroll_deltas','accounting_documents','accounting_document_lines','financial_reconstruction_invoice_adjustments','financial_reconstruction_student_debt_adjustments','financial_reconstruction_payroll_adjustments','financial_reconstruction_contract_amendments','financial_postings','accounting_accounts','cheque_receipts','cheque_events','cheques','finalized_payroll_adjustment_settlements'],
        'messages'=>['messages','parent_reports','parent-reports'],'users'=>['users','agency_users','user_roles','role_permissions','user_sessions','auth_event','user'],
    ];
    private const ROW_COLUMNS=['agency_id'=>'شرکت','actor_id'=>'شناسه کاربر','impersonator_id'=>'مدیر دارای نشست نیابتی','recorded_at'=>'زمان ثبت UTC','module'=>'ماژول','entity_type'=>'موجودیت','entity_id'=>'شناسه رکورد','operation'=>'عملیات','effective_date'=>'تاریخ اثر مستند','document_id'=>'شناسه سند مرتبط','before_json'=>'قبل (فیلدهای مجاز)','after_json'=>'بعد (فیلدهای مجاز)','restricted_change'=>'تغییر فیلد غیرقابل نمایش','correlation_id'=>'شناسه درخواست','origin'=>'منشأ','history_state'=>'اعتبار تاریخچه','source_log_id'=>'شناسه ثبت فعالیت مرتبط'];
    private const REQUEST_COLUMNS=['agency_id'=>'شرکت','actor_id'=>'شناسه کاربر','impersonator_id'=>'مدیر نیابتی','recorded_at'=>'زمان ثبت UTC','module'=>'ماژول مسیر','operation'=>'نوع درخواست','entity_id'=>'شناسه در مسیر','origin'=>'منشأ','http_status'=>'کد HTTP','result_code'=>'کد نتیجه','duration_ms'=>'مدت پاسخ (میلی‌ثانیه)','correlation_id'=>'شناسه درخواست'];
    private static function d(string $title,array $columns,array $filters,string $note,bool $global=false):array
    {
        $c=[];foreach(['id'=>'شناسه رویداد']+$columns as $k=>$label)$c[$k]=['label'=>$label,'sql'=>'r.'.$k,'money'=>false];
        return ['title'=>$title,'module'=>'monitoring','supervisionSource'=>true,'globalOnly'=>$global,'columns'=>$c,'default'=>array_keys($c),'filters'=>$filters,'note'=>$note];
    }
    public static function definitions():array
    {
        $row=['actorId','auditModule','entityType','entityId','auditOperation','correlationId','dateFrom','dateTo'];
        $request=['actorId','auditModule','auditOperation','correlationId','httpStatus','dateFrom','dateTo'];
        $note='ردیف‌های جدید در تراکنش خود داده ثبت می‌شوند؛ حذف یا بازگشت تراکنش رویداد موفق تولید نمی‌کند. فقط فیلدهای مجاز ذخیره می‌شوند. تاریخ اثر فقط از رکورد دارای تاریخ اثر خوانده می‌شود. برای دلیل و مستند اصلی به رکورد مربوط مراجعه کنید. سوابق قبلی فاقد قبل/بعد «تاریخچه ناقص» هستند. تغییر مستقیم بانک داده بدون هویت معتبر، کاربر نامشخص دارد.';
        $reqNote='پاسخ HTTP و زمان درخواست، نه اثبات ثبت مالی یا تحویل پیام. فقط مسیر دسته‌بندی‌شده و کد نتیجه ثبت می‌شود؛ محتوا، پارامتر، توکن و نشانی خام ذخیره نمی‌شود.';
        return [
            'supervision-history'=>self::d('تاریخچه تغییرات و سوابق قدیمی',self::ROW_COLUMNS,$row,$note),
            'supervision-sensitive'=>self::d('عملیات حساس و تغییرات مالی',self::ROW_COLUMNS,$row,$note.' عملیات مالی، تغییر دسترسی، حذف، بازیابی، تغییرات نیابتی و دسته‌ای به تفکیک شواهد.'),
            'supervision-requests'=>self::d('فعالیت API، خطاها و عملیات گروهی',self::REQUEST_COLUMNS,$request,$reqNote),
            'supervision-errors'=>self::d('خطاهای ثبت‌شده API',self::REQUEST_COLUMNS,$request,$reqNote.' فقط وضعیت HTTP چهارصد یا پانصد.'),
            'supervision-auth'=>self::d('ورود، تغییر دسترسی و نشست‌های سراسری',self::ROW_COLUMNS,$row,$note.' رویداد سراسری فقط مدیر کل؛ عضویت فعلی مبنای انتساب تاریخی به شرکت نیست.',true),
            'supervision-auth-requests'=>self::d('درخواست‌های احراز هویت و خطاهای سراسری',self::REQUEST_COLUMNS,$request,$reqNote.' داده سراسری فقط برای مدیر کل.',true),
            'supervision-sessions'=>self::d('وضعیت فعلی نشست کاربران (سراسری)',['actor_id'=>'کاربر','recorded_at'=>'زمان ایجاد UTC','expires_at'=>'انقضا UTC','revoked_at'=>'زمان لغو UTC','last_seen_at'=>'آخرین فعالیت UTC','session_state'=>'وضعیت نشست'],['actorId','dateFrom','dateTo'],'نشست‌های موجود در جدول نشست؛ حذف‌های قدیمی قابل بازیابی نیست. توکن، IP، عامل کاربر و اطلاعات ورود نمایش داده نمی‌شود.',true),
            'supervision-message-status'=>self::d('وضعیت فعلی ارسال پیام‌ها',['agency_id'=>'شرکت','recorded_at'=>'زمان ثبت','channel'=>'کانال','status'=>'وضعیت ارسال','provider_status'=>'وضعیت گزارش‌شده درگاه','attempts'=>'تعداد تلاش','sent_at'=>'زمان ثبت ارسال','elapsed_seconds'=>'فاصله ثبت تا ارسال (ثانیه)'],['dateFrom','dateTo','status'],'ارسال ثبت‌شده به معنی تحویل قطعی نیست. محتوا، شماره تماس، شناسه بیرونی درگاه و خطای خام حذف شده‌اند.'),
            'supervision-parent-response'=>self::d('پیگیری گزارش والدین و زمان رسیدگی',['agency_id'=>'شرکت','student_id'=>'شناسه دانش‌آموز','recorded_at'=>'زمان ثبت','status'=>'وضعیت فعلی','first_response_at'=>'اولین پاسخ مستند پس از آغاز ممیزی','elapsed_seconds'=>'فاصله ثبت تا پاسخ مستند (ثانیه)','history_state'=>'اعتبار زمان رسیدگی'],['dateFrom','dateTo','status','activeOnly'],'زمان اولین ثبت پاسخ فقط برای رویداد دارای گذار مستند از بدون پاسخ به دارای پاسخ؛ سوابق قبلی دارای پاسخ بدون شاهد زمانی، نامشخص هستند. محتوا نمایش داده نمی‌شود.'),
        ];
    }
    /** Uncached structural inspection for deployment and DBA diagnostics. */
    public static function inspect(PDO $p,?string $reviewedSql=null):array
    {
        $issues=[];
        $migration=dirname(__DIR__,3).'/database/migrations/0205_supervision_audit_trail.sql';
        $sql=$reviewedSql??(is_file($migration)?file_get_contents($migration):false);
        if($sql===false)return ['ready'=>false,'expectedTriggers'=>0,'installedTriggers'=>0,'issues'=>['migration_unavailable']];
        preg_match_all('/^CREATE TRIGGER IF NOT EXISTS (sy_[a-z0-9_]+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE) ON ([a-z0-9_]+) FOR EACH ROW\s+([\s\S]*?);\s*$/m',$sql,$matches,PREG_SET_ORDER);
        $expected=[];$required=[];
        foreach($matches as $m){
            $expected[$m[1]]=[$m[4],$m[2],$m[3],AuditTriggerPolicy::canonicalBody($m[5])];
            preg_match_all('/\b(?:NEW|OLD)\.([a-z0-9_]+)/i',$m[5],$columns);
            $required[$m[4]]??=[];
            foreach($columns[1] as $column)$required[$m[4]][$column]=true;
        }
        if(count($expected)!==132)$issues[]='migration_trigger_inventory_incomplete';
        foreach([
            'supervision_change_events'=>['id','agency_id','actor_id','impersonator_id','correlation_id','origin','module','entity_type','entity_id','operation','effective_date','document_id','source_log_id','before_json','after_json','restricted_change','recorded_at'],
            'supervision_request_events'=>['id','agency_id','actor_id','impersonator_id','correlation_id','module','operation','origin','entity_id','http_status','result_code','duration_ms','recorded_at'],
            'messages'=>['created_at'],'parent_reports'=>['created_at'],'user_sessions'=>['created_at','last_seen_at'],
            'activity_logs'=>['created_at'],'audit_logs'=>['created_at']
        ] as $table=>$columns)foreach($columns as $column)$required[$table][$column]=true;
        $engines=[];
        foreach($p->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_ASSOC) as $r)$engines[$r['TABLE_NAME']]=$r['ENGINE'];
        $columns=[];
        foreach($p->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()")->fetchAll(PDO::FETCH_ASSOC) as $r)$columns[$r['TABLE_NAME']][$r['COLUMN_NAME']]=true;
        foreach($required as $table=>$fields){
            if(!isset($engines[$table])){$issues[]='missing_table:'.$table;continue;}
            if(strtoupper((string)$engines[$table])!=='INNODB')$issues[]='nontransactional_table:'.$table;
            foreach($fields as $column=>$_)if(!isset($columns[$table][$column]))$issues[]='missing_column:'.$table.'.'.$column;
        }
        $installed=[];
        foreach($p->query("SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()")->fetchAll(PDO::FETCH_ASSOC) as $r){
            $name=$r['TRIGGER_NAME'];$table=$r['EVENT_OBJECT_TABLE'];
            if(isset($expected[$name]))$installed[$name]=[$table,$r['ACTION_TIMING'],$r['EVENT_MANIPULATION'],AuditTriggerPolicy::canonicalBody((string)$r['ACTION_STATEMENT'])];
            elseif(in_array($table,['supervision_change_events','supervision_request_events'],true))$issues[]='unexpected_sink_trigger:'.$name;
        }
        $differences=[];
        foreach($expected as $name=>$definition){
            if(!isset($installed[$name]))$issues[]='missing_trigger:'.$name;
            elseif($installed[$name]!==$definition){
                $issues[]='changed_trigger:'.$name;
                $differences[$name]=['expectedBodyHash'=>hash('sha256',$definition[3]),'installedBodyHash'=>hash('sha256',$installed[$name][3]),
                    'expectedBodyBytes'=>strlen($definition[3]),'installedBodyBytes'=>strlen($installed[$name][3]),
                    'identityMatches'=>array_slice($definition,0,3)===array_slice($installed[$name],0,3)];
            }
        }
        return ['ready'=>!$issues,'expectedTriggers'=>count($expected),'installedTriggers'=>count($installed),'issues'=>$issues,'triggerDifferences'=>$differences];
    }
    public static function ready(PDO $p):bool
    {
        static $cache=null;
        $cache??=new \WeakMap();
        if(!isset($cache[$p]))$cache[$p]=self::inspect($p)['ready'];
        return $cache[$p];
    }
    public static function authorize(int $uid,string $key):void
    {
        if(!empty(self::definitions()[$key]['globalOnly'])&&!Authorization::isSuperAdmin($uid))throw new AuthException(403,'دسترسی به ممیزی سراسری فقط برای مدیر کل مجاز است.','FORBIDDEN');
        if(in_array($key,['supervision-message-status','supervision-parent-response'],true))Authorization::requirePermission($uid,'messages.view');
        if(!self::ready(Connection::get()))throw new AuthException(503,'میگریشن ۰۲۰۵ ثبت نظارتی هنوز نصب نشده است.','SUPERVISION_SCHEMA_REQUIRED');
    }
    private static function invalid():never{throw new AuthException(422,'فیلتر یا ستون گزارش نظارتی معتبر نیست.','INVALID_REPORT_QUERY');}
    private static function quote(array $a):string{return implode(',',array_map(static fn($v)=>"'".$v."'",$a))?: "''";}
    private static function allowedModules(int $uid):array
    {
        $perms=Authorization::permissions($uid);$out=[];
        foreach(array_keys(self::MODULES) as $m)if(in_array($m.'.view',$perms,true))$out[]=$m;
        return $out;
    }
    /** Legacy text is not copied. Only server-defined entity and operation codes
     * are exposed; unrecognized codes become 'other'. */
    private static function legacy(int $a,array $modules,bool $deduplicate=true):string
    {
        $cases=[];$allowed=[];
        foreach($modules as $m){$entities=self::MODULES[$m];$cases[]="WHEN entity_type IN (".self::quote($entities).") THEN '$m'";array_push($allowed,...$entities);}
        $case=$cases?'CASE '.implode(' ',$cases)." ELSE 'other' END":"'other'";
        $ops=self::quote(['create','update','delete','deactivate','restore','permanent_delete','release_student','assign_student','remove_student','bulk_fees','bulk_status_active','bulk_status_inactive','bulk_status_draft','set_service_schools','save_document','record_capacity_evidence','record_vehicle_condition','record_parent_feedback_attribution','approve','cancel','refund','reverse','import','export']);
        return "SELECT CONCAT('legacy:',id) id,agency_id,user_id actor_id,NULL impersonator_id,created_at recorded_at,$case module,
            entity_type,entity_id,CASE WHEN BINARY action IN ($ops) THEN action ELSE 'other' END operation,NULL effective_date,NULL document_id,
            NULL before_json,NULL after_json,NULL restricted_change,NULL correlation_id,'legacy' origin,'incomplete' history_state,id source_log_id
            FROM activity_logs l WHERE agency_id=$a AND entity_type IN (".self::quote($allowed).")".($deduplicate?" AND NOT EXISTS(SELECT 1 FROM supervision_change_events e WHERE e.agency_id=l.agency_id AND e.entity_type=l.entity_type AND e.source_log_id=l.id)":"");
    }
    public static function legacyActivity(int $uid,int $a):array
    {
        Authorization::requireAgencyAccess($uid,$a);Authorization::requirePermission($uid,'monitoring.view');
        $sql=self::legacy($a,self::allowedModules($uid),false);
        return Connection::get()->query("SELECT source_log_id id,actor_id user_id,operation action,entity_type,entity_id,NULL metadata,recorded_at created_at FROM ($sql) l ORDER BY recorded_at DESC,source_log_id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    }
    private static function rowSource(int $uid,int $a,bool $global):string
    {
        $modules=self::allowedModules($uid);$allowed=self::quote($modules);
        $finance=in_array('finance',$modules,true);
        $snapshot=static fn(string $column)=>$finance?$column:"CASE WHEN entity_type IN ('students','services') THEN JSON_REMOVE($column,'$.monthly_fee','$.driver_base_monthly','$.agreed_amount') ELSE $column END";
        $before=$snapshot('before_json');$after=$snapshot('after_json');
        $scope=$global?'agency_id IS NULL':"agency_id=$a AND module IN ($allowed)";
        $sql="SELECT CONCAT('row:',id) id,agency_id,actor_id,impersonator_id,recorded_at,module,entity_type,entity_id,operation,effective_date,document_id,
            $before before_json,$after after_json,restricted_change,correlation_id,origin,CASE WHEN source_log_id IS NOT NULL THEN 'activity' ELSE 'recorded' END history_state,source_log_id FROM supervision_change_events WHERE $scope";
        if($global){
            // Auth records existed before this migration. Do not copy metadata,
            // address, usernames, user-agent or infer tenant ownership.
            $sql.=" UNION ALL SELECT CONCAT('auth-legacy:',id),NULL,user_id,NULL,created_at,'users','auth_event',COALESCE(user_id,0),
                CASE WHEN action IN ('auth.login','auth.login_failed','auth.logout','auth.bale_login','user.password_changed','admin.impersonation.started','admin.impersonation.stopped') THEN action ELSE 'other' END,
                NULL,NULL,NULL,NULL,NULL,NULL,'legacy','incomplete',l.id FROM audit_logs l WHERE
                (action LIKE 'auth.%' OR action LIKE 'admin.impersonation.%' OR action='user.password_changed')
                AND NOT EXISTS(SELECT 1 FROM supervision_change_events e WHERE e.entity_type='auth_event' AND e.agency_id IS NULL AND e.source_log_id=l.id)";
        }else $sql.=' UNION ALL '.self::legacy($a,$modules);
        return $sql;
    }
    public static function requestModules(array $permissions):array
    {
        $modules=[];
        foreach(array_keys(self::MODULES) as $m)if(in_array($m.'.view',$permissions,true))$modules[]=$m;
        if(!array_diff(['finance','services','students','drivers'],$modules))$modules[]='operations';
        return [...$modules,'reports','monitoring'];
    }
    private static function requestSource(int $uid,int $a,bool $global):string
    {
        $allowed=self::quote(self::requestModules(Authorization::permissions($uid)));
        $scope=$global?'agency_id IS NULL':"agency_id=$a AND module IN ($allowed)";
        return "SELECT id,agency_id,actor_id,impersonator_id,recorded_at,module,operation,entity_id,origin,http_status,result_code,duration_ms,correlation_id FROM supervision_request_events WHERE $scope";
    }
    private static function messageSource(int $a):string
    {
        $safe=static fn($f,$codes)=>"CASE WHEN BINARY $f IN (".self::quote($codes).") THEN $f WHEN $f IS NULL THEN NULL ELSE 'other' END";
        $status=$safe('status',['queued','sending','sent','failed','uncertain','delivered','pending','processing','cancelled','received','read']);
        $provider=$safe('provider_status',['queued','sending','sent','failed','uncertain','needs_review','delivered','pending','processing','cancelled','accepted','rejected']);
        return "SELECT id,agency_id,created_at recorded_at,".$safe('channel',['sms','internal','bale'])." channel,$status status,$provider provider_status,attempts,sent_at,
            CASE WHEN sent_at>=created_at THEN TIMESTAMPDIFF(SECOND,created_at,sent_at) END elapsed_seconds FROM messages WHERE agency_id=$a";
    }
    private static function parentSource(int $a,bool $activeOnly=false):string
    {
        return "SELECT p.id,p.agency_id,p.student_id,p.created_at recorded_at,CASE WHEN BINARY p.status IN ('open','pending','closed','resolved','approved','rejected','answered','cancelled') THEN p.status ELSE 'other' END status,
            f.first_response_at,CASE WHEN f.first_response_at>=p.created_at THEN TIMESTAMPDIFF(SECOND,p.created_at,f.first_response_at) END elapsed_seconds,
            CASE WHEN f.first_response_at IS NOT NULL THEN 'recorded' WHEN NULLIF(TRIM(p.response),'') IS NOT NULL THEN 'incomplete' ELSE 'unverified' END history_state
            FROM parent_reports p LEFT JOIN (SELECT entity_id,MIN(recorded_at) first_response_at FROM supervision_change_events
                WHERE agency_id=$a AND entity_type='parent_reports' AND JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.response_present'))='1'
                AND ((operation='insert' AND before_json IS NULL) OR JSON_UNQUOTE(JSON_EXTRACT(before_json,'$.response_present'))='0') GROUP BY entity_id) f ON f.entity_id=p.id
            WHERE p.agency_id=$a".($activeOnly?' AND p.is_active=1':'');
    }
    public static function plan(int $uid,int $a,string $key,array $d,array $filter):array
    {
        $raw=$filter['columns']??implode(',',$d['default']);if(!is_string($raw))self::invalid();$cols=explode(',',$raw);
        if(count(array_unique($cols))!==count($cols)||array_diff($cols,array_keys($d['columns'])))self::invalid();
        $sort=$filter['sortBy']??'id';$dir=$filter['sortDir']??'desc';
        if(!is_string($sort)||!isset($d['columns'][$sort])||!is_string($dir)||!in_array(strtolower($dir),['asc','desc'],true))self::invalid();
        $q=[];$params=[];$where=[];
        foreach($filter as $name=>$v){if($v===''||in_array($name,['resource','agencyId','agency_id','format','columns','sortBy','sortDir','page','limit','summaryVersion'],true))continue;
            if(!in_array($name,$d['filters'],true)||!is_scalar($v)||mb_strlen((string)$v)>80)self::invalid();$q[$name]=(string)$v;}
        foreach(['dateFrom','dateTo'] as $name)if(isset($q[$name])&&!OperationsService::validDate($q[$name]))self::invalid();
        if(isset($q['dateFrom'],$q['dateTo'])&&$q['dateFrom']>$q['dateTo'])self::invalid();
        foreach(['actorId','entityId'] as $name)if(isset($q[$name])&&!preg_match('/^[1-9][0-9]{0,17}$/D',$q[$name]))self::invalid();
        if(isset($q['correlationId'])&&!preg_match('/^[a-f0-9]{16}$/D',$q['correlationId']))self::invalid();
        if(isset($q['httpStatus'])&&!preg_match('/^[1-5][0-9]{2}$/D',$q['httpStatus']))self::invalid();
        if(isset($q['activeOnly'])&&!in_array($q['activeOnly'],['0','1'],true))self::invalid();
        $sql=match($key){
            'supervision-history','supervision-sensitive'=>self::rowSource($uid,$a,false),
            'supervision-auth'=>self::rowSource($uid,$a,true),
            'supervision-requests','supervision-errors'=>self::requestSource($uid,$a,false),
            'supervision-auth-requests'=>self::requestSource($uid,$a,true),
            'supervision-sessions'=>"SELECT id,user_id actor_id,created_at recorded_at,expires_at,revoked_at,last_seen_at,CASE WHEN revoked_at IS NOT NULL THEN 'revoked' WHEN expires_at<=UTC_TIMESTAMP() THEN 'expired' ELSE 'active' END session_state FROM user_sessions",
            'supervision-message-status'=>self::messageSource($a),'supervision-parent-response'=>self::parentSource($a,($q['activeOnly']??'0')==='1'),
            default=>throw new \LogicException('Unregistered supervision report')};
        if($key==='supervision-errors')$where[]='r.http_status>=400';
        if($key==='supervision-sensitive')$where[]="(r.module IN ('finance','users') OR r.operation IN ('delete','permanent_delete','restore','deactivate') OR r.restricted_change=1 OR r.impersonator_id IS NOT NULL OR r.origin IN ('bulk','import'))";
        foreach(['actorId'=>'actor_id','auditModule'=>'module','entityType'=>'entity_type','entityId'=>'entity_id','auditOperation'=>'operation','correlationId'=>'correlation_id','httpStatus'=>'http_status','status'=>'status'] as $name=>$col)
            if(isset($q[$name])){$where[]="r.$col=:$name";$params[$name]=$q[$name];}
        if(isset($q['dateFrom'])){$where[]='r.recorded_at>=:dateFrom';$params['dateFrom']=$q['dateFrom'];}
        if(isset($q['dateTo'])){$where[]='r.recorded_at<DATE_ADD(:dateTo,INTERVAL 1 DAY)';$params['dateTo']=$q['dateTo'];}
        $from=" FROM ($sql) r".($where?' WHERE '.implode(' AND ',$where):'');$labels=[];$select=[];
        foreach($cols as $col){$labels[$col]=$d['columns'][$col]['label'];$select[]='r.'.$col;}
        // id is a stable string identity for unioned history, and chronology is
        // the intended ordering when the default id sort is selected.
        $order=$sort==='id'&&in_array($key,['supervision-history','supervision-sensitive','supervision-auth'],true)?'r.recorded_at':'r.'.$sort;
        return ['sql'=>'SELECT r.id __report_id,'.implode(',',$select).$from.' ORDER BY '.$order.' '.strtoupper($dir).',r.id DESC',
            'summarySql'=>'SELECT COUNT(*) total'.$from,'params'=>$params,'columns'=>$labels,'money'=>[],'key'=>$key,'title'=>$d['title'],'note'=>$d['note']];
    }
}
