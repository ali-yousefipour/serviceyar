<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Reports\ReportEngine;
use ServiceYar\Reports\ReportOutput;

/** Explicitly recorded reporting evidence. Never changes financial documents. */
final class ReportingEvidence
{
    private const TABLES=['report_line_allocation_versions','report_forecast_scenarios','report_forecast_items',
        'report_wallet_observations','report_account_class_versions','report_saved_snapshots'];
    private const ARCHIVABLE=['trial-balance','general-ledger','profit-loss','balance-sheet','cash-flow','monthly-results','yearly-results',
        'profit-by-school','profit-by-service','profit-by-driver'];
    public static function ready(PDO $p):bool
    {
        $marks=implode(',',array_fill(0,count(self::TABLES),'?'));
        $q=$p->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ($marks)");
        $q->execute(self::TABLES);return (int)$q->fetchColumn()===count(self::TABLES);
    }
    public static function splitReady(PDO $p):bool
    {
        $q=$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='report_line_allocation_parts'");
        return (int)$q->fetchColumn()===1;
    }
    public static function scope(int $uid,int $aid,bool $write=false):PDO
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,'reports.view');
        Authorization::requirePermission($uid,'finance.view');
        if($write)Authorization::requirePermission($uid,'finance.manage');
        $p=Connection::get();
        if(!self::ready($p))throw new AuthException(503,'ابتدا میگریشن ۰۲۰۱ مستندات گزارش را اجرا کنید.','REPORT_EVIDENCE_SCHEMA_REQUIRED');
        return $p;
    }
    private static function invalid(string $message='مستند گزارش معتبر نیست.'):never
    {throw new AuthException(422,$message,'INVALID_REPORT_EVIDENCE');}
    private static function id(mixed $value,bool $zero=false):int
    {
        if((!is_string($value)&&!is_int($value))||!ctype_digit((string)$value)||strlen((string)$value)>18
            ||(!$zero&&(int)$value<1))self::invalid();
        return (int)$value;
    }
    private static function string(mixed $value,int $min,int $max):string
    {
        if(!is_string($value)||mb_strlen(trim($value))<$min||mb_strlen(trim($value))>$max)self::invalid();
        return trim($value);
    }
    private static function requestKey(array $body):string
    {
        $key=$body['requestKey']??null;
        if(!is_string($key)||!preg_match('/^[a-zA-Z0-9-]{16,80}$/D',$key)||($body['confirmed']??null)!==true)self::invalid('تأیید صریح و شناسه یکتای درخواست لازم است.');
        return $key;
    }
    private static function lock(PDO $p,int $aid):void
    {$p->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);}
    private static function row(PDO $p,string $sql,array $args):?array
    {$q=$p->prepare($sql);$q->execute($args);return $q->fetch(PDO::FETCH_ASSOC)?:null;}

    public static function allocation(int $uid,int $aid,int $line):array
    {
        $p=self::scope($uid,$aid);
        return self::allocationState($p,$aid,$line);
    }
    private static function allocationState(PDO $p,int $aid,int $line,bool $lock=false):array
    {
        $source=self::row($p,"SELECT l.id,l.document_id,l.account_id,l.debit,l.credit,l.description,d.document_no,d.document_date,a.title account_name
            FROM accounting_document_lines l JOIN accounting_documents d ON d.id=l.document_id AND d.agency_id=? AND d.status='approved'
            JOIN accounting_accounts a ON a.id=l.account_id AND a.agency_id=d.agency_id WHERE l.id=?".($lock?' FOR UPDATE':''),[$aid,$line]);
        if(!$source)throw new AuthException(404,'ردیف سند تأییدشده یافت نشد.','NOT_FOUND');
        $q=$p->prepare('SELECT v.* FROM report_line_allocation_versions v JOIN (SELECT MAX(id) id FROM report_line_allocation_versions WHERE agency_id=? AND line_id=? GROUP BY dimension) latest ON latest.id=v.id ORDER BY v.id DESC');
        $q->execute([$aid,$line]);$latest=[];
        while($v=$q->fetch(PDO::FETCH_ASSOC))if(!isset($latest[$v['dimension']]))$latest[$v['dimension']]=$v;
        $splitReady=self::splitReady($p);
        if($splitReady){
            $parts=$p->prepare('SELECT dimension_id,dimension_label,debit,credit FROM report_line_allocation_parts WHERE version_id=? ORDER BY dimension_id');
            foreach($latest as &$v){$parts->execute([$v['id']]);$v['parts']=$parts->fetchAll(PDO::FETCH_ASSOC);}
            unset($v);
        }
        return ['source'=>$source,'allocations'=>$latest,'splitReady'=>$splitReady,'fingerprint'=>hash('sha256',json_encode([$source,$latest],JSON_THROW_ON_ERROR))];
    }
    public static function saveAllocation(int $uid,int $aid,int $line,array $body):array
    {
        self::scope($uid,$aid,true);
        $dimension=$body['dimension']??null;
        $targets=['school'=>['schools','name'],'service'=>['services','title'],'driver'=>['drivers',"CONCAT_WS(' ',first_name,last_name)"]];
        if(!is_string($dimension)||!isset($targets[$dimension])||($body['confirmed']??null)!==true)self::invalid();
        $split=array_key_exists('parts',$body);
        if($split&&array_key_exists('dimensionId',$body))self::invalid('تخصیص کامل و تفکیکی هم‌زمان مجاز نیست.');
        $target=self::id($body['dimensionId']??0,true);
        $parts=$body['parts']??null;
        if($split&&(!is_array($parts)||!array_is_list($parts)||count($parts)<2||count($parts)>200))self::invalid('حداقل دو و حداکثر دویست مرکز هزینه لازم است.');
        $expected=self::id($body['expectedVersion']??null,true);
        $reference=self::string($body['evidenceReference']??null,10,500);
        $fingerprint=$body['fingerprint']??null;
        if(!is_string($fingerprint)||!preg_match('/^[a-f0-9]{64}$/D',$fingerprint))self::invalid();
        return OperationsService::transaction(static function(PDO $p)use($uid,$aid,$line,$dimension,$targets,$target,$expected,$reference,$fingerprint,$split,$parts){
            self::lock($p,$aid);$state=self::allocationState($p,$aid,$line,true);$source=$state['source'];
            if(!hash_equals($state['fingerprint'],$fingerprint)||(int)($state['allocations'][$dimension]['id']??0)!==$expected)
                throw new AuthException(409,'نسخه تخصیص تغییر کرده است. دوباره ردیف را دریافت کنید.','REPORT_ALLOCATION_STALE');
            $label=null;
            if($target){
                [$table,$expr]=$targets[$dimension];$q=$p->prepare("SELECT $expr FROM $table WHERE agency_id=? AND id=?");$q->execute([$aid,$target]);$label=$q->fetchColumn();
                if($label===false)self::invalid('مرکز هزینه متعلق به شرکت نیست.');
            }
            $normalized=[];
            if($split){
                if(!$state['splitReady'])throw new AuthException(503,'ابتدا میگریشن ۰۲۰۲ تسهیم را اجرا کنید.','REPORT_SPLIT_SCHEMA_REQUIRED');
                [$table,$expr]=$targets[$dimension];
                $q=$p->prepare("SELECT $expr FROM $table WHERE agency_id=? AND id=?");
                $sumDebit='0.00';$sumCredit='0.00';
                foreach($parts as $part){
                    if(!is_array($part))self::invalid();
                    $id=self::id($part['dimensionId']??null);
                    if(isset($normalized[$id]))self::invalid('مرکز هزینه تکراری است.');
                    $debit=self::allocationAmount($part['debit']??null);$credit=self::allocationAmount($part['credit']??null);
                    if($debit==='0.00'&&$credit==='0.00')self::invalid('مبلغ هر جزء باید مثبت باشد.');
                    $q->execute([$aid,$id]);$name=$q->fetchColumn();
                    if($name===false)self::invalid('مرکز هزینه متعلق به شرکت نیست.');
                    $normalized[$id]=[$id,$name,$debit,$credit];
                    $sumDebit=Math\DecimalSum::add($sumDebit,$debit);
                    $sumCredit=Math\DecimalSum::add($sumCredit,$credit);
                }
                if(Math\DecimalSum::subtract($sumDebit,(string)$source['debit'])!=='0.00'||Math\DecimalSum::subtract($sumCredit,(string)$source['credit'])!=='0.00')
                    self::invalid('جمع بدهکار و بستانکار اجزا باید جداگانه با ردیف اصلی برابر باشد.');
                ksort($normalized);
            }
            $p->prepare('INSERT INTO report_line_allocation_versions(agency_id,line_id,document_id,account_id,document_date,debit,credit,dimension,dimension_id,dimension_label,evidence_reference,recorded_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$aid,$line,$source['document_id'],$source['account_id'],$source['document_date'],$source['debit'],$source['credit'],$dimension,$target?:null,$label,$reference,$uid]);
            $version=(int)$p->lastInsertId();
            if($split){
                $insert=$p->prepare('INSERT INTO report_line_allocation_parts(version_id,dimension_id,dimension_label,debit,credit) VALUES(?,?,?,?,?)');
                foreach($normalized as $part)$insert->execute([$version,...$part]);
            }
            OperationsService::audit($uid,$aid,'record_report_allocation','accounting_document_lines',$line);
            return self::allocationState($p,$aid,$line);
        });
    }
    private static function allocationAmount(mixed $value):string
    {
        if((!is_string($value)&&!is_int($value))||!preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D',(string)$value))
            self::invalid('مبلغ تسهیم باید ریال دقیق و غیرمنفی باشد.');
        return Math\DecimalSum::add((string)$value,'0.00');
    }

    public static function scenarios(int $uid,int $aid):array
    {
        $p=self::scope($uid,$aid);$q=$p->prepare('SELECT id,title,evidence_reference,recorded_at,recorded_by FROM report_forecast_scenarios WHERE agency_id=? ORDER BY id DESC');
        $q->execute([$aid]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function saveScenario(int $uid,int $aid,array $body):array
    {
        self::scope($uid,$aid,true);$key=self::requestKey($body);
        $title=self::string($body['title']??null,3,200);$reference=self::string($body['evidenceReference']??null,10,500);
        $items=$body['items']??null;
        if(!is_array($items)||!array_is_list($items)||count($items)<1||count($items)>1000)self::invalid();
        $normalized=[];
        foreach($items as $item){
            if(!is_array($item)||!is_string($item['date']??null)||!OperationsService::validDate($item['date'])
                ||!in_array($item['kind']??null,['income','expense','cash_in','cash_out','commitment'],true))self::invalid();
            $amount=$item['amount']??null;
            if((!is_string($amount)&&!is_int($amount))||!preg_match('/^\d{1,18}$/D',(string)$amount))self::invalid('مبلغ سناریو باید ریال صحیح غیرمنفی باشد.');
            $normalized[]=['date'=>$item['date'],'kind'=>$item['kind'],'amount'=>ltrim((string)$amount,'0')?:'0',
                'description'=>self::string($item['description']??null,3,500)];
        }
        $hash=hash('sha256',json_encode([$title,$reference,$normalized],JSON_THROW_ON_ERROR));
        return OperationsService::transaction(static function(PDO $p)use($uid,$aid,$title,$reference,$key,$hash,$normalized){
            self::lock($p,$aid);$old=self::row($p,'SELECT id,evidence_hash FROM report_forecast_scenarios WHERE agency_id=? AND request_key=? FOR UPDATE',[$aid,$key]);
            if($old){
                if(!hash_equals($old['evidence_hash'],$hash))throw new AuthException(409,'شناسه درخواست قبلاً مصرف شده است.','REPORT_REQUEST_CONFLICT');
                return ['id'=>(int)$old['id'],'alreadySaved'=>true];
            }
            $p->prepare('INSERT INTO report_forecast_scenarios(agency_id,title,evidence_reference,request_key,evidence_hash,recorded_by) VALUES(?,?,?,?,?,?)')
                ->execute([$aid,$title,$reference,$key,$hash,$uid]);$id=(int)$p->lastInsertId();
            $q=$p->prepare('INSERT INTO report_forecast_items(scenario_id,expected_date,description,kind,amount_irr) VALUES(?,?,?,?,?)');
            foreach($normalized as $item)$q->execute([$id,$item['date'],$item['description'],$item['kind'],$item['amount']]);
            OperationsService::audit($uid,$aid,'save_report_forecast','report_forecast_scenarios',$id);
            return ['id'=>$id,'alreadySaved'=>false];
        });
    }
    /** Called only by the wallet writer in the same transaction. An observed
     * balance edit is NOT classified as a receipt, payment, or bank movement. */
    public static function observeWallet(PDO $p,int $uid,int $aid,int $wallet,?array $before,array $after):void
    {
        if(!self::ready($p))return;
        if($before!==null&&$before['balance']===$after['balance']&&$before['owner_type']===$after['owner_type']
            &&(string)$before['owner_id']===(string)$after['owner_id'])return;
        $p->prepare('INSERT INTO report_wallet_observations(agency_id,wallet_id,owner_type,owner_id,prior_owner_type,prior_owner_id,before_balance,after_balance,event_type,recorded_by) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$aid,$wallet,$after['owner_type'],$after['owner_id'],$before['owner_type']??null,$before['owner_id']??null,
                $before['balance']??null,$after['balance'],$before===null?'opening_observation':'balance_edit',$uid]);
    }
    public static function recordClasses(PDO $p,int $uid,int $aid,array $classes):void
    {
        if(!self::ready($p))return;
        $p->prepare('INSERT INTO report_account_class_versions(agency_id,classes_json,recorded_by) VALUES(?,?,?)')
            ->execute([$aid,json_encode((object)$classes,JSON_THROW_ON_ERROR),$uid]);
    }
    public static function archive(int $uid,int $aid,array $body):array
    {
        self::scope($uid,$aid,true);$key=self::requestKey($body);
        $resource=$body['resource']??null;$filter=$body['filter']??null;$version=$body['summaryVersion']??null;
        if(!in_array($resource,self::ARCHIVABLE,true)||!is_array($filter)||!is_string($version)||!preg_match('/^[a-f0-9]{64}$/D',$version))self::invalid();
        $title=self::string($body['title']??null,3,200);$reference=self::string($body['evidenceReference']??null,10,500);
        return OperationsService::transaction(static function(PDO $p)use($uid,$aid,$key,$resource,$filter,$version,$title,$reference){
            self::lock($p,$aid);
            $old=self::row($p,'SELECT id,resource,title,evidence_reference,summary_version FROM report_saved_snapshots WHERE agency_id=? AND request_key=? FOR UPDATE',[$aid,$key]);
            if($old){
                if($old['resource']!==$resource||$old['title']!==$title||$old['evidence_reference']!==$reference||$old['summary_version']!==$version)
                    throw new AuthException(409,'شناسه درخواست قبلاً مصرف شده است.','REPORT_REQUEST_CONFLICT');
                return ['id'=>(int)$old['id'],'alreadySaved'=>true];
            }
            $payload=ReportEngine::capture($uid,$aid,$resource,$filter,$version);
            $json=json_encode($payload,JSON_THROW_ON_ERROR);
            if(strlen($json)>8000000)self::invalid('حجم تصویر گزارش برای بایگانی بیش از حد مجاز است.');
            $p->prepare('INSERT INTO report_saved_snapshots(agency_id,resource,title,evidence_reference,payload_json,payload_hash,summary_version,row_count,request_key,recorded_by) VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$aid,$resource,$title,$reference,$json,hash('sha256',$json),$version,count($payload['items']),$key,$uid]);
            $id=(int)$p->lastInsertId();OperationsService::audit($uid,$aid,'archive_financial_report','report_saved_snapshots',$id);
            return ['id'=>$id,'alreadySaved'=>false];
        });
    }
    public static function snapshot(int $uid,int $aid,int $id):array
    {
        $p=self::scope($uid,$aid);$row=self::row($p,'SELECT * FROM report_saved_snapshots WHERE agency_id=? AND id=?',[$aid,$id]);
        if(!$row)throw new AuthException(404,'تصویر گزارش یافت نشد.','NOT_FOUND');
        if(!hash_equals($row['payload_hash'],hash('sha256',$row['payload_json'])))throw new AuthException(409,'تمامیت تصویر گزارش تأیید نشد.','REPORT_ARCHIVE_CORRUPT');
        $data=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);
        if(count($data['items'])!==(int)$row['row_count'])throw new AuthException(409,'تعداد ردیف تصویر گزارش ناسازگار است.','REPORT_ARCHIVE_CORRUPT');
        return $data+['snapshotId'=>$id,'recordedAt'=>$row['recorded_at'],'title'=>$row['title'],'reference'=>$row['evidence_reference']];
    }
    public static function download(int $uid,int $aid,int $id,string $format):never
    {
        if(!in_array($format,['xlsx','csv','html'],true))self::invalid();
        $data=self::snapshot($uid,$aid,$id);
        $note='تصویر بایگانی شده در '.$data['recordedAt'].'؛ مرجع: '.$data['reference'].' | '.$data['note'];
        $file=ReportOutput::build($format,$data['columns'],$data['items'],count($data['items']),$data['money'],$data['totals'],$note);
        ReportOutput::download($file,'financial-snapshot-'.$id.'.'.$format,$format);
    }
}
