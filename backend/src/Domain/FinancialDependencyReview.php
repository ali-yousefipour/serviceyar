<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/**
 * Canonical, tenant-scoped pre-save dependency review.
 * Financial history is never rewritten implicitly by an ordinary record edit.
 */
final class FinancialDependencyReview
{
    private const TABLES=[
        'students'=>'students','services'=>'services','contracts'=>'contracts',
        'invoices'=>'invoices','payments'=>'payments',
        'driver-work'=>'driver_work','driver-payments'=>'driver_payments',
        'service-charges'=>'service_charges','school-charges'=>'school_charges'
    ];
    private const FIELDS=[
        'students'=>['school_id','academic_year','monthly_fee','driver_base_monthly',
            'tariff_distance_km','tariff_vehicle_class','fee_source'],
        'services'=>['monthly_fee','agreed_amount','fee_source'],
        'contracts'=>['start_date','end_date','amount'],
        'invoices'=>['issue_date','due_date','amount'],
        'payments'=>['payment_date','amount'],
        'driver-work'=>['work_date','amount'],
        'driver-payments'=>['payment_date','amount'],
        'service-charges'=>['due_date','amount'],
        'school-charges'=>['due_date','amount']
    ];
    private const MONEY=['monthly_fee','driver_base_monthly','agreed_amount','amount'];
    private const PERMISSIONS=[
        'students'=>'students','services'=>'services','contracts'=>'services',
        'invoices'=>'finance','payments'=>'finance','driver-work'=>'finance',
        'driver-payments'=>'finance','service-charges'=>'finance','school-charges'=>'finance'
    ];
    private static function fields(string $resource,array $input): array
    {
        $out=[];
        foreach(self::FIELDS[$resource]??[] as $column) {
            $camel=preg_replace_callback('/_([a-z])/',static fn($m)=>strtoupper($m[1]),$column);
            if(array_key_exists($camel,$input))$out[$column]=$input[$camel];
            elseif(array_key_exists($column,$input))$out[$column]=$input[$column];
        }
        return $out;
    }
    private static function value(mixed $value,string $field): string
    {
        if($value===null||$value==='')return '';
        $raw=trim(strtr((string)$value,[
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
        ]));
        if(in_array($field,self::MONEY,true) && preg_match('/^[0-9]+(?:\.0{1,2})?$/D',$raw))
            return preg_replace('/^0+(?=\d)/','',strtok($raw,'.'));
        // DECIMAL values from PDO and HTML number inputs may differ only in scale.
        // Normalize exact decimal text without float rounding or conflating NULL with zero.
        if($field==='tariff_distance_km' && preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$raw)){
            $parts=explode('.',$raw,2);
            $whole=ltrim($parts[0],'0');
            $fraction=rtrim($parts[1]??'','0');
            return ($whole===''?'0':$whole).($fraction===''?'':'.'.$fraction);
        }
        return $raw;
    }
    private static function rows(PDO $pdo,string $sql,array $params):array
    {
        $query=$pdo->prepare($sql);$query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
    private static function aggregate(PDO $pdo,string $sql,array $params):array
    {
        $rows=self::rows($pdo,$sql,$params);
        return ['count'=>count($rows),'items'=>array_slice($rows,0,25)];
    }

    public static function preview(int $uid,int $agency,string $resource,int $id,array $input,
        ?PDO $pdo=null,bool $lock=false):array
    {
        if(!isset(self::TABLES[$resource]))
            throw new AuthException(422,'این نوع سند از مسیر اصلاح وابستگی پشتیبانی نمی‌شود.','UNSUPPORTED_FINANCIAL_DEPENDENCY');
        Authorization::requireAgencyAccess($uid,$agency);
        Authorization::requirePermission($uid,self::PERMISSIONS[$resource].'.manage');
        $pdo??=Connection::get();
        $table=self::TABLES[$resource];
        $q=$pdo->prepare('SELECT * FROM '.$table.' WHERE agency_id=? AND id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$agency,$id]);$original=$q->fetch(PDO::FETCH_ASSOC);
        if(!$original)throw new AuthException(404,'سند یا رکورد پیدا نشد.','NOT_FOUND');
        $proposed=self::fields($resource,$input);
        // Mirror the authoritative student tariff selection, including
        // edits to school, academic year, vehicle class and distance.
        if($resource==='students'){
            $merged=array_merge($original,$proposed);
            $assignedClass=ServicePricing::assignedVehicleClass($pdo,$agency,$id);
            if($assignedClass!==null){
                $merged['tariff_vehicle_class']=(int)$assignedClass;
                $proposed['tariff_vehicle_class']=(int)$assignedClass;
            }
            $source=ServicePricing::source($merged['fee_source']??'taxi');
            $explicitSource=array_key_exists('feeSource',$input)||
                array_key_exists('fee_source',$input);
            $rateChange=false;
            foreach(['school_id','academic_year','tariff_distance_km',
                'tariff_vehicle_class','fee_source'] as $key){
                if(array_key_exists($key,$proposed)&&
                    self::value($original[$key]??null,$key)!==self::value($proposed[$key],$key)){
                    $rateChange=true;
                }
            }
            if($source==='agreed'||$explicitSource){
                $quote=ServicePricing::quote($pdo,$agency,$merged,$source);
                $proposed['monthly_fee']=$quote['monthlyFee'];
                $proposed['driver_base_monthly']=$quote['driverBaseMonthly'];
            }elseif($rateChange&&!empty($merged['tariff_vehicle_class'])&&!empty($merged['tariff_distance_km'])){
                $legacy=AgencySchoolTariffs::quote($pdo,$agency,
                    (int)($merged['school_id']??0),
                    (string)(($merged['academic_year']??null)?:AgencySchoolTariffs::YEAR),
                    $merged['tariff_distance_km'],$merged['tariff_vehicle_class']);
                if($legacy!==null){
                    $proposed['monthly_fee']=$legacy;
                    $proposed['driver_base_monthly']=$legacy;
                    $proposed['fee_source']='agency';
                }
            }
        }
        // Server-derived tariff fields must not change the confirmation hash
        // merely because they were appended in a different input order.
        ksort($proposed);
        $changes=[];
        foreach($proposed as $field=>$value){
            $before=self::value($original[$field]??null,$field);
            $after=self::value($value,$field);
            if($before!==$after)$changes[]=['field'=>$field,'before'=>$before,'after'=>$after,
                'isMonetary'=>in_array($field,self::MONEY,true)];
        }
        $related=[];$sealed=false;
        if($changes){
            if($resource==='students'){
                $related['services']=self::aggregate($pdo,
                    'SELECT sv.id,sv.title,sv.driver_id FROM services sv JOIN service_students ss ON ss.service_id=sv.id
                    WHERE sv.agency_id=? AND ss.student_id=? ORDER BY sv.id',[$agency,$id]);
                $related['contracts']=self::aggregate($pdo,
                    "SELECT id,contract_no,status,amount FROM contracts WHERE agency_id=? AND party_type='student' AND party_id=? ORDER BY id",[$agency,$id]);
                $related['invoices']=self::aggregate($pdo,
                    "SELECT id,amount,status FROM invoices WHERE agency_id=? AND party_type='student' AND party_id=? ORDER BY id",[$agency,$id]);
                $sealed=(int)$related['contracts']['count']>0||(int)$related['invoices']['count']>0;
            }elseif($resource==='services'){
                $related['students']=self::aggregate($pdo,
                    'SELECT st.id,st.first_name,st.last_name,st.driver_base_monthly FROM students st
                    JOIN service_students ss ON ss.student_id=st.id WHERE ss.service_id=? AND st.agency_id=? ORDER BY st.id',[$id,$agency]);
                $related['driver_work']=self::aggregate($pdo,
                    'SELECT id,work_date,amount,status FROM driver_work WHERE agency_id=? AND service_id=? ORDER BY id DESC',[$agency,$id]);
                $related['charges']=self::aggregate($pdo,
                    'SELECT id,amount,status FROM service_charges WHERE agency_id=? AND service_id=? ORDER BY id',[$agency,$id]);
                $sealed=$related['driver_work']['count']>0||$related['charges']['count']>0;
            }elseif($resource==='contracts'){
                $related['invoices']=self::aggregate($pdo,
                    'SELECT m.invoice_id AS id,i.status,i.amount FROM student_contract_invoices m
                    JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=m.agency_id
                    WHERE m.agency_id=? AND m.contract_id=? ORDER BY m.invoice_id',[$agency,$id]);
                $sealed=($original['status']??'')==='active'||!empty($original['rendered_html'])
                    ||$related['invoices']['count']>0;
            }elseif($resource==='invoices'){
                $related['payments']=self::aggregate($pdo,
                    'SELECT id,payment_date,amount FROM payments WHERE agency_id=? AND invoice_id=? ORDER BY id',[$agency,$id]);
                $related['contract_links']=self::aggregate($pdo,
                    'SELECT contract_id FROM student_contract_invoices WHERE agency_id=? AND invoice_id=?',[$agency,$id]);
                $sealed=$related['payments']['count']>0||$related['contract_links']['count']>0;
            }elseif($resource==='payments'){
                $related['invoice']=self::aggregate($pdo,
                    'SELECT id,status,amount FROM invoices WHERE id=? AND agency_id=?',[(int)($original['invoice_id']??0),$agency]);
                $sealed=true; // Payments are financial evidence; never silently cascade.
            }elseif($resource==='driver-work'){
                $related['driver']=self::aggregate($pdo,'SELECT id,first_name,last_name FROM drivers WHERE id=? AND agency_id=?',
                    [(int)($original['driver_id']??0),$agency]);
                $sealed=($original['status']??'')==='approved';
            }elseif($resource==='driver-payments'){
                $related['driver']=self::aggregate($pdo,'SELECT id,first_name,last_name FROM drivers WHERE id=? AND agency_id=?',
                    [(int)($original['driver_id']??0),$agency]);$sealed=true;
            }else{
                $sealed=($original['status']??'')==='paid';
            }
        }
        $needsFinance=(bool)array_filter($changes,static fn($c)=>$c['isMonetary']);
        $affected=array_sum(array_map(static fn($group)=>(int)$group['count'],$related));
        // Any money or date change must be explicitly confirmed even without
        // dependents; a linked issued document requires its specialized workflow.
        $blocked=$sealed; // Do not mutate any priced/date-linked source while issued dependencies exist.
        $impacts=[];
        foreach($related as $kind=>$list){
            $impacts[]=['name'=>$kind,'count'=>$list['count'],'items'=>$list['items'],
                'mode'=>$blocked?'specialized_adjustment':'recompute_on_next_report'];
        }
        $snapshot=[
            'agency'=>$agency,'resource'=>$resource,'id'=>$id,
            'original'=>array_intersect_key($original,array_flip(self::FIELDS[$resource])),
            'changes'=>$changes,'dependencies'=>$impacts,'blocked'=>$blocked
        ];
        $fingerprint=hash('sha256',json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        return ['resource'=>$resource,'id'=>$id,'changed'=>count($changes)>0,
            'changes'=>$changes,'dependencies'=>$impacts,'affectedRecords'=>$affected,
            'requiresConfirmation'=>count($changes)>0,'requiresSpecializedWorkflow'=>$blocked,
            'previewFingerprint'=>$fingerprint,'readOnly'=>true,
            'message'=>$blocked?'این تغییر روی سوابق مالی/قراردادی صادرشده اثر دارد و فقط از گردش اصلاحی رسمی با سند تعدیل مجاز است.':
                ($changes?'رکورد اصلی پس از تأیید به‌روزرسانی می‌شود؛ گزارش‌های محاسباتی بر اساس داده جدید بازخوانی می‌شوند.':'مبلغ یا تاریخ مؤثری تغییر نکرده است.')];
    }
    public static function recordApproval(PDO $pdo,int $uid,int $agency,string $resource,int $id,array $authorized): void
    {
        $query=$pdo->prepare('INSERT INTO financial_dependency_change_audit
            (agency_id,entity_type,entity_id,actor_id,reason,changes_snapshot,affected_count)
            VALUES(?,?,?,?,?,?,?)');
        $query->execute([$agency,$resource,$id,$uid,$authorized['reason'],
            json_encode($authorized['changes'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            $authorized['affectedRecords']]);
    }
    public static function authorizeSave(int $uid,int $agency,string $resource,int $id,array $input,
        PDO $pdo): ?array
    {
        if(!isset(self::TABLES[$resource]))return null;
        $proposed=self::fields($resource,$input);
        if(!$proposed)return null;
        $review=self::preview($uid,$agency,$resource,$id,$input,$pdo,true);
        if(!$review['changed'])return null;
        if($review['requiresSpecializedWorkflow'])
            throw new AuthException(409,'برای اصلاح مبلغ یا تاریخ این رکورد، از گردش تخصصی سند اصلاحی یا الحاقیه استفاده کنید.',
                'FINANCIAL_DEPENDENCY_WORKFLOW_REQUIRED',['review'=>$review]);
        if(($input['confirmDependencyImpact']??false)!==true||
            !isset($input['dependencyFingerprint'])||
            !is_string($input['dependencyFingerprint'])||
            !hash_equals($review['previewFingerprint'],$input['dependencyFingerprint']))
            throw new AuthException(409,'ابتدا اثر تغییر بر اطلاعات وابسته را بررسی و تأیید کنید.',
                'FINANCIAL_DEPENDENCY_CONFIRMATION_REQUIRED',['review'=>$review]);
        $reason=trim((string)($input['dependencyReason']??''));
        if($reason===''||mb_strlen($reason)>500)
            throw new AuthException(422,'برای اصلاح تاریخ یا مبلغ، علت تغییر را درج کنید.',
                'FINANCIAL_DEPENDENCY_REASON_REQUIRED');
        try{$pdo->query('SELECT id FROM financial_dependency_change_audit LIMIT 0');}
        catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)===1146)
                throw new AuthException(503,'پیش از ثبت تغییرات وابسته، میگریشن ۰۱۷۴ را اجرا کنید.','FINANCIAL_DEPENDENCY_MIGRATION_REQUIRED');
            throw $e;
        }
        return ['changes'=>$review['changes'],'reason'=>$reason,
            'affectedRecords'=>$review['affectedRecords']];
    }
}
