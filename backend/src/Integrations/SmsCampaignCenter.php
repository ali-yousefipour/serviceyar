<?php
declare(strict_types=1);
namespace ServiceYar\Integrations;

use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\StudentDebtors;
use PDO;

/** Company-scoped SMS campaigns and delivery reporting. */
final class SmsCampaignCenter
{
    private const WSDL=__DIR__.'/negin.wsdl';
    private static function scope(int $uid,int $aid,string $permission='messages.manage'): PDO
    { Authorization::requireAgencyAccess($uid,$aid);Authorization::requirePermission($uid,$permission);return Connection::get(); }
    private static function credentials(int $aid): array
    { $c=NeginSms::agencyCredentials($aid);if($c===null)throw new AuthException(409,'درگاه پیامک نگین برای شرکت جاری فعال و تنظیم نشده است.','SMS_NOT_CONFIGURED');return [(string)$c['username'],(string)$c['password']]; }
    public static function overview(int $uid,int $aid): array
    {
        $p=self::scope($uid,$aid);$configured=NeginSms::agencyCredentials($aid)!==null;$credit=null;$creditError=null;
        if($configured&&class_exists(\SoapClient::class))try{[$u,$pw]=self::credentials($aid);$client=new \SoapClient(self::WSDL,['location'=>'https://sms.3300.ir/almassms.asmx','exceptions'=>true,'trace'=>false,'connection_timeout'=>8,'stream_context'=>stream_context_create(['http'=>['timeout'=>15],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]])]);$answer=$client->GetCredit(['pUsername'=>$u,'pPassword'=>$pw]);if(is_numeric($answer->pCredit??null))$credit=(int)$answer->pCredit;else throw new \RuntimeException('credit unavailable');}catch(\Throwable){$creditError='دریافت اعتبار پنل ممکن نشد.';}
        $q=$p->prepare("SELECT status,COUNT(*) n FROM messages WHERE agency_id=? AND channel='sms' AND created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY) GROUP BY status");$q->execute([$aid]);$counts=['queued'=>0,'sending'=>0,'sent'=>0,'failed'=>0,'uncertain'=>0];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)if(isset($counts[$r['status']]))$counts[$r['status']]=(int)$r['n'];
        return ['ready'=>$configured&&class_exists(\SoapClient::class),'configured'=>$configured,'credit'=>$credit,'creditError'=>$creditError,'counts'=>$counts];
    }
    public static function sendForAgency(int $aid,string $mobile,string $text): array
    {
        if(!preg_match('/^09\d{9}$/',$mobile)||trim($text)==='')throw new AuthException(422,'شماره یا متن پیامک نامعتبر است.','VALIDATION_ERROR');
        if(!class_exists(\SoapClient::class))throw new AuthException(503,'افزونه SOAP برای پیامک فعال نیست.','PROVIDER_UNAVAILABLE');
        [$u,$p]=self::credentials($aid);
        try{$client=new \SoapClient(self::WSDL,['location'=>'https://sms.3300.ir/almassms.asmx','exceptions'=>true,'trace'=>false,'connection_timeout'=>8,'cache_wsdl'=>WSDL_CACHE_MEMORY,'stream_context'=>stream_context_create(['http'=>['timeout'=>25],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]])]);
            return NeginSms::result($client->SendSms(['pUsername'=>$u,'pPassword'=>$p,'messages'=>[$text],'mobiles'=>[$mobile]]));
        }catch(\SoapFault){throw new AuthException(502,'نتیجه ارسال روشن نیست؛ برای جلوگیری از پیام تکراری، وضعیت پنل بررسی شود.','SMS_UNCERTAIN');}
    }

    public static function queue(int $uid,int $aid,array $input): array
    {
        $p=self::scope($uid,$aid);self::credentials($aid);
        $mode=(string)($input['mode']??'');$body=trim((string)($input['body']??''));$title=trim((string)($input['title']??''));
        if($body===''||strlen($body)>6000||strlen($title)>180)throw new AuthException(422,'عنوان یا متن پیام معتبر نیست.','VALIDATION_ERROR');
        $targets=[];
        if($mode==='phones'){
            $phones=$input['phones']??[];if(!is_array($phones)||count($phones)>5000)throw new AuthException(422,'فهرست شماره‌ها معتبر یا بیش از حد مجاز است.','VALIDATION_ERROR');
            $phones=array_values(array_unique(array_filter(array_map(static fn($value)=>self::normalizePhone((string)$value),$phones))));
            foreach($phones as $phone)$targets[]=['type'=>'phone','id'=>null,'mobile'=>$phone];
        }elseif($mode==='students'||$mode==='drivers'){
            $type=$mode==='students'?'student':'driver';Authorization::requirePermission($uid,$mode.'.view');
            $ids=$input['ids']??[];if(!is_array($ids)||count($ids)>5000)throw new AuthException(422,'فهرست گیرندگان معتبر نیست.','VALIDATION_ERROR');
            $ids=array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
            $table=$mode==='students'?'students':'drivers';$mobileCol=$mode==='students'?'mobile':'mobile';
            if($ids){$marks=implode(',',array_fill(0,count($ids),'?'));$q=$p->prepare("SELECT id,first_name,last_name,$mobileCol mobile FROM $table WHERE agency_id=? AND is_active=1 AND id IN ($marks)");$q->execute(array_merge([$aid],$ids));foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$mobile=self::normalizePhone((string)$r['mobile']);$name=trim((string)($r['first_name']??'').' '.(string)($r['last_name']??''));if($mobile)$targets[]=['type'=>$type,'id'=>(int)$r['id'],'mobile'=>$mobile,'name'=>$name];}}
        }elseif($mode==='debtors'){
            Authorization::requirePermission($uid,'finance.view');Authorization::requirePermission($uid,'students.view');
            $report=StudentDebtors::report($uid,$aid,['academicYear'=>(string)($input['academicYear']??''),'schoolId'=>(string)($input['schoolId']??''),'minDebt'=>(string)($input['minDebt']??''),'maxDebt'=>(string)($input['maxDebt']??'')]);
            foreach($report['items'] as $r){$mobile=self::normalizePhone((string)($r['guardian_mobile']??''));if($mobile)$targets[]=['type'=>'student','id'=>(int)$r['id'],'mobile'=>$mobile,'debt'=>$r['debt']??0,'name'=>$r['student']??''];}
        }else throw new AuthException(422,'نوع فهرست پیامک معتبر نیست.','VALIDATION_ERROR');
        if(!$targets)throw new AuthException(422,'شماره معتبر برای ارسال پیدا نشد.','SMS_NO_RECIPIENTS');
        $targets=array_slice($targets,0,5000);$p->beginTransaction();
        try{$q=$p->prepare('INSERT INTO sms_campaigns(agency_id,title,mode,body,recipient_count,created_by) VALUES(?,?,?,?,?,?)');$q->execute([$aid,$title?:'ارسال پیامک',$mode,$body,count($targets),$uid]);$campaign=(int)$p->lastInsertId();
            $insert=$p->prepare("INSERT INTO messages(agency_id,channel,recipient_type,recipient_id,recipient_mobile,subject,body,status,campaign_id) VALUES(?,'sms',?,?,?,?,?,'queued',?)");
            foreach($targets as $r){$text=strtr($body,['{نام}'=>$r['name']??'','{مبلغ_بدهی}'=>isset($r['debt'])?(string)$r['debt']:'']);$insert->execute([$aid,$r['type'],$r['id'],$r['mobile'],$title?:null,$text,$campaign]);}
            $p->commit();
        }catch(\Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
        return ['campaignId'=>$campaign,'queued'=>count($targets),'delivery'=>'pending_provider'];
    }

    public static function list(int $uid,int $aid,array $filter): array
    {
        $p=self::scope($uid,$aid);$status=(string)($filter['status']??'');$allowed=['queued','sending','sent','failed','uncertain'];
        $where="agency_id=? AND channel='sms'";$params=[$aid];$campaign=filter_var($filter['campaignId']??null,FILTER_VALIDATE_INT);if($campaign!==false&&$campaign!==null&&$campaign>0){$where.=' AND campaign_id=?';$params[]=$campaign;}if($status==='active')$where.=" AND status IN ('queued','sending')";elseif(in_array($status,$allowed,true)){$where.=' AND status=?';$params[]=$status;}
        $limit=max(1,min(100,(int)($filter['limit']??50)));$offset=max(0,(int)($filter['offset']??0));
        $q=$p->prepare("SELECT id,campaign_id,recipient_type,recipient_id,recipient_mobile,subject,body,status,provider_status,attempts,last_error,sent_at,created_at FROM messages WHERE $where ORDER BY id DESC LIMIT $limit OFFSET $offset");$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $c=$p->prepare("SELECT COUNT(*) FROM messages WHERE $where");$c->execute($params);
        $total=(int)$c->fetchColumn();$stats=null;
        if($campaign!==false&&$campaign!==null&&$campaign>0){$g=$p->prepare("SELECT status,COUNT(*) n FROM messages WHERE agency_id=? AND channel='sms' AND campaign_id=? GROUP BY status");$g->execute([$aid,$campaign]);$stats=['total'=>0,'queued'=>0,'sending'=>0,'sent'=>0,'failed'=>0,'uncertain'=>0];foreach($g->fetchAll(PDO::FETCH_ASSOC) as $r){$stats['total']+=(int)$r['n'];if(array_key_exists($r['status'],$stats))$stats[$r['status']]=(int)$r['n'];}}
        return ['items'=>$rows,'total'=>$total,'limit'=>$limit,'offset'=>$offset,'stats'=>$stats];
    }

    public static function retry(int $uid,int $aid,array $ids): array
    {
        $p=self::scope($uid,$aid);self::credentials($aid);if(!is_array($ids)||count($ids)>500)throw new AuthException(422,'فهرست تلاش مجدد معتبر نیست.','VALIDATION_ERROR');
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));if(!$ids)return ['queued'=>0];
        $p->beginTransaction();try{$marks=implode(',',array_fill(0,count($ids),'?'));$q=$p->prepare("UPDATE messages SET status='queued',last_error=NULL,provider_status=NULL WHERE agency_id=? AND channel='sms' AND status='failed' AND id IN ($marks)");$q->execute(array_merge([$aid],$ids));$n=$q->rowCount();$p->commit();return ['queued'=>$n];}catch(\Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
    }

    public static function previewFile(int $uid,int $aid,array $file): array
    {
        self::scope($uid,$aid);if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||($file['size']??0)>5*1024*1024||!is_uploaded_file($file['tmp_name']??''))throw new AuthException(422,'فایل CSV یا XLSX معتبر تا ۵ مگابایت انتخاب کنید.','SMS_FILE_INVALID');
        $name=strtolower((string)($file['name']??''));$phones=[];
        if(str_ends_with($name,'.csv')){$h=fopen($file['tmp_name'],'rb');if(!$h)throw new AuthException(422,'فایل خوانده نشد.','SMS_FILE_INVALID');while(($row=fgetcsv($h))!==false&&count($phones)<5000){$phones[]=self::normalizePhone((string)($row[0]??''));}fclose($h);}
        elseif(str_ends_with($name,'.xlsx'))$phones=self::readXlsxPhones((string)$file['tmp_name']);
        else throw new AuthException(422,'فقط فایل CSV یا XLSX قابل استفاده است.','SMS_FILE_INVALID');
        return self::summarizePhonePreview($phones);
    }

    private static function summarizePhonePreview(array $phones): array
    {
        $valid=[];$seen=[];$invalid=0;$duplicates=0;$preview=[];
        foreach($phones as $phone){$phone=(string)$phone;if($phone===''){$invalid++;$state='invalid';}elseif(isset($seen[$phone])){$duplicates++;$state='duplicate';}else{$seen[$phone]=true;$valid[]=$phone;$state='valid';}if(count($preview)<100)$preview[]=['phone'=>$phone,'status'=>$state];}
        return ['phones'=>$valid,'valid'=>count($valid),'invalid'=>$invalid,'duplicates'=>$duplicates,'skipped'=>$invalid+$duplicates,'total'=>count($phones),'preview'=>$preview,'previewLimit'=>100];
    }

    private static function readXlsxPhones(string $path): array
    {
        if(!class_exists(\ZipArchive::class)||!class_exists(\DOMDocument::class))throw new AuthException(503,'افزونه‌های خواندن فایل Excel روی سرور فعال نیستند.','SMS_FILE_DEPENDENCY');
        $z=new \ZipArchive();if($z->open($path)!==true)throw new AuthException(422,'فایل Excel معتبر نیست.','SMS_FILE_INVALID');
        try{$strings=[];$shared=$z->statName('xl/sharedStrings.xml');if($shared&&($shared['size']??0)>8*1024*1024)throw new AuthException(422,'فهرست متن فایل Excel بیش از حد بزرگ است.','SMS_FILE_INVALID');$xml=$z->getFromName('xl/sharedStrings.xml');if(is_string($xml)){$d=new \DOMDocument();if(!$d->loadXML($xml,LIBXML_NONET))throw new AuthException(422,'ساختار فایل Excel معتبر نیست.','SMS_FILE_INVALID');foreach($d->getElementsByTagName('si') as $si){$t='';foreach($si->getElementsByTagName('t') as $node)$t.=$node->textContent;$strings[]=$t;}}
            $meta=$z->statName('xl/worksheets/sheet1.xml');if(!$meta||($meta['size']??0)>8*1024*1024)throw new AuthException(422,'برگه اول فایل Excel پیدا نشد یا از اندازه مجاز بزرگ‌تر است.','SMS_FILE_INVALID');$sheet=$z->getFromName('xl/worksheets/sheet1.xml');if(!is_string($sheet))throw new AuthException(422,'برگه اول فایل Excel پیدا نشد.','SMS_FILE_INVALID');$d=new \DOMDocument();if(!$d->loadXML($sheet,LIBXML_NONET))throw new AuthException(422,'ساختار فایل Excel معتبر نیست.','SMS_FILE_INVALID');$out=[];
            $rowNo=0;$phoneColumn=null;
            foreach($d->getElementsByTagName('row') as $row){$rowNo++;$cells=[];foreach($row->getElementsByTagName('c') as $cell){$ref=(string)$cell->getAttribute('r');if(!preg_match('/\A([A-Z]+)\d+\z/i',$ref,$m))continue;$column=0;foreach(str_split(strtoupper($m[1])) as $letter)$column=$column*26+(ord($letter)-64);$type=$cell->getAttribute('t');if($type==='inlineStr'){$v='';foreach($cell->getElementsByTagName('t') as $node)$v.=$node->textContent;}else{$v=$cell->getElementsByTagName('v')->item(0)?->textContent??'';if($type==='s')$v=$strings[(int)$v]??'';}$cells[$column]=(string)$v;}
                if($rowNo===1){foreach($cells as $column=>$value)if(preg_match('/(شماره|همراه|موبایل|mobile|phone)/iu',$value)){$phoneColumn=$column;break;}if($phoneColumn!==null)continue;}
                $value=$phoneColumn!==null?($cells[$phoneColumn]??''):($cells[1]??reset($cells)?:'');if($value!=='')$out[]=self::normalizePhone($value);if(count($out)>=5000)break;
            }return $out;
        }finally{$z->close();}
    }

    private static function normalizePhone(string $value): string
    {
        $value=strtr(trim($value),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
        $value=preg_replace('/[\s\-()]/','',$value)??'';if(str_starts_with($value,'+98'))$value='0'.substr($value,3);elseif(str_starts_with($value,'0098'))$value='0'.substr($value,4);
        if(preg_match('/\A9\d{9}\z/',$value))$value='0'.$value;
        return preg_match('/\A09\d{9}\z/',$value)?$value:'';
    }
}
