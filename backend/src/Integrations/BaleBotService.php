<?php
declare(strict_types=1);
namespace ServiceYar\Integrations;

use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;
use PDO;

/** Independent Bale messaging/auth bot; wallet payments remain separately configured. */
final class BaleBotService {
 private static bool $schemaChecked=false;
 private const NOTIFICATION_DEFINITIONS=[
  'schools'=>['title'=>'مدارس','template'=>'ثبت جدید در بخش مدارس شرکت {agency} انجام شد.'],
  'students'=>['title'=>'دانش‌آموزان','template'=>'ثبت جدید در بخش دانش‌آموزان شرکت {agency} انجام شد.'],
  'drivers'=>['title'=>'رانندگان','template'=>'ثبت جدید در بخش رانندگان شرکت {agency} انجام شد.'],
  'vehicles'=>['title'=>'خودروها','template'=>'ثبت جدید در بخش خودروهای شرکت {agency} انجام شد.'],
  'services'=>['title'=>'سرویس‌ها','template'=>'ثبت جدید در بخش سرویس‌های شرکت {agency} انجام شد.'],
  'invoices'=>['title'=>'فاکتورها','template'=>'فاکتور جدیدی در شرکت {agency} ثبت شد.'],
  'payments'=>['title'=>'دریافت‌ها','template'=>'دریافت جدیدی در شرکت {agency} ثبت شد.'],
 ];
 private static function ensureSchema(): void {
  if(self::$schemaChecked)return;
  $pdo=Connection::get();
  try {
   $existing=$pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('platform_settings','bale_user_links','bale_auth_challenges','bale_webhook_updates','bale_otp_requests')")->fetchAll(PDO::FETCH_COLUMN);
   $existing=array_fill_keys($existing,true);
   if(!isset($existing['platform_settings']))$pdo->exec("CREATE TABLE IF NOT EXISTS platform_settings (setting_key VARCHAR(150) NOT NULL PRIMARY KEY,setting_value TEXT NOT NULL,updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
   if(!isset($existing['bale_user_links']))$pdo->exec("CREATE TABLE IF NOT EXISTS bale_user_links (user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,chat_id VARCHAR(80) NOT NULL UNIQUE,linked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
   if(!isset($existing['bale_auth_challenges']))$pdo->exec("CREATE TABLE IF NOT EXISTS bale_auth_challenges (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,purpose ENUM('link','login') NOT NULL,code_hash CHAR(64) NOT NULL UNIQUE,expires_at DATETIME NOT NULL,consumed_at DATETIME NULL,attempt_count INT NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,INDEX idx_bale_auth_user (user_id,purpose,expires_at),FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
   if(!isset($existing['bale_webhook_updates']))$pdo->exec("CREATE TABLE IF NOT EXISTS bale_webhook_updates (update_id VARCHAR(80) NOT NULL PRIMARY KEY,received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
   if(!isset($existing['bale_otp_requests']))$pdo->exec("CREATE TABLE IF NOT EXISTS bale_otp_requests (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,ip_address VARCHAR(45) NOT NULL,requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,INDEX idx_bale_otp_ip (ip_address,requested_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
   self::$schemaChecked=true;
  }catch(\PDOException $e) {
   error_log('[ServiceYar][Bale] Schema setup failed SQLSTATE '.$e->getCode().': '.$e->getMessage());
   throw new AuthException(503,'جدول‌های ربات بله آماده نیستند؛ مهاجرت 0110_bale_bot_auth.sql یا مجوز CREATE دیتابیس را بررسی کنید.','BALE_SCHEMA_REQUIRED');
  }
 }
 private static function setting(string $key): string {
  try{
   $q=Connection::get()->prepare('SELECT setting_value FROM platform_settings WHERE setting_key=?');
   $q->execute([$key]);return (string)($q->fetchColumn()?:'');
  }catch(\PDOException $e){
   if($e->getCode()==='42S02'||(int)($e->errorInfo[1]??0)===1146)return '';
   throw $e;
  }
 }
 private static function put(string $key,string $value): void {
  Connection::get()->prepare('INSERT INTO platform_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key,$value]);
 }
 private static function cipherKey(): string {
  $configured=trim((string)config('BALE_SETTINGS_KEY',''));
  if(strlen($configured)>=12)return hash('sha256','serviceyar-bale-v1|'.$configured,true);
  // Generate a durable server-only key when the hosting .env has no BALE_SETTINGS_KEY.
  // The storage directory is denied by the deployment's web-server access rules.
  $directory=dirname(__DIR__,3).'/storage/private';
  $path=$directory.'/bale-settings.key';
  if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))
   throw new AuthException(503,'پوشه امن storage/private قابل ایجاد نیست؛ دسترسی نوشتن هاست یا BALE_SETTINGS_KEY را تنظیم کنید.','BALE_KEY_STORAGE_UNAVAILABLE');
  if(!is_file($path)){
   $generated=bin2hex(random_bytes(32));
   $handle=@fopen($path,'x');
   if($handle!==false){
    @chmod($path,0600);
    try{if(fwrite($handle,$generated)!==strlen($generated))throw new \RuntimeException('Secret key could not be persisted');}
    finally{fclose($handle);}
   }
  }
  $key=@file_get_contents($path);
  if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',trim($key)))
   throw new AuthException(503,'کلید رمزگذاری امن بله قابل خواندن نیست؛ مجوز پوشه storage/private یا BALE_SETTINGS_KEY را بررسی کنید.','BALE_KEY_STORAGE_UNAVAILABLE');
  return hash('sha256','serviceyar-bale-v1|'.trim($key),true);
 }
 private static function encrypt(string $plaintext): string {
  $iv=random_bytes(12);$tag='';
  $cipher=openssl_encrypt($plaintext,'aes-256-gcm',self::cipherKey(),OPENSSL_RAW_DATA,$iv,$tag);
  if($cipher===false)throw new AuthException(503,'رمزگذاری توکن بله ممکن نیست.','BALE_ENCRYPTION_ERROR');
  return base64_encode($iv.$tag.$cipher);
 }
 private static function decrypt(string $encoded): string {
  $raw=base64_decode($encoded,true);
  if($raw===false||strlen($raw)<29)throw new AuthException(503,'تنظیمات محرمانه بله قابل خواندن نیست.','BALE_ENCRYPTION_ERROR');
  $token=openssl_decrypt(substr($raw,28),'aes-256-gcm',self::cipherKey(),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
  // Preserve credentials saved by earlier releases which derived the key from DB_PASSWORD.
  if($token===false){
   $legacy=(string)config('DB_PASSWORD','');
   if(strlen($legacy)>=12)$token=openssl_decrypt(substr($raw,28),'aes-256-gcm',hash('sha256','serviceyar-bale-v1|'.$legacy,true),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
  }
  if($token===false)throw new AuthException(503,'رمزگشایی توکن بله ناموفق است؛ کلید قبلی را بازگردانید یا توکن جدید ثبت کنید.','BALE_ENCRYPTION_ERROR');
  return $token;
 }
 private static function token(): string {
  $value=self::setting('bale_auth_token');
  return $value!==''?self::decrypt($value):'';
 }
 /** Payments and account messaging may use the same bot/webhook. */
 public static function botToken(): string {
  $saved=self::token();
  return $saved!==''?$saved:(string)config('BALE_BOT_TOKEN','');
 }
 public static function walletProviderToken(): string {
  $saved=self::setting('bale_wallet_provider_token');
  return $saved!==''?self::decrypt($saved):(string)config('BALE_WALLET_PROVIDER_TOKEN','');
 }
 public static function walletEnabled(): bool {
  $flag=self::setting('bale_wallet_enabled');
  return $flag!==''?$flag==='1':config('BALE_PAYMENTS_ENABLED','0')==='1';
 }
 public static function ready(): bool {
  try{return self::setting('bale_auth_enabled')==='1'&&self::token()!=='';}catch(\Throwable){return false;}
 }
 private static function call(string $method,array $body=[],?string $override=null): array {
  $token=$override??self::botToken();
  if(!preg_match('/^[A-Za-z0-9:_-]{25,200}$/D',$token))throw new AuthException(503,'توکن ربات بله معتبر نیست.','BALE_TOKEN_INVALID');
  if(!in_array($method,['getMe','setWebhook','deleteWebhook','getWebhookInfo','sendMessage'],true))throw new \InvalidArgumentException('Unsupported Bale API method');
  $data=JsonHttp::post('https://tapi.bale.ai/bot'.$token.'/'.$method,$body,[],12);
  if(($data['ok']??false)!==true)throw new AuthException(502,'بله درخواست را تأیید نکرد.','BALE_API_ERROR');
  return $data;
 }
 public static function overview(int $uid): array {
  if(!Authorization::isSuperAdmin($uid))throw new AuthException(403,'فقط ادمین کل به تنظیمات ربات دسترسی دارد.','FORBIDDEN');
  $configured=self::ready();
  return ['configured'=>$configured,'tokenStored'=>self::setting('bale_auth_token')!==''||config('BALE_BOT_TOKEN','')!=='','botUsername'=>self::setting('bale_auth_username'),'webhookRegistered'=>self::setting('bale_auth_webhook_registered')==='1',
   'walletEnabled'=>self::walletEnabled(),'walletTokenStored'=>self::setting('bale_wallet_provider_token')!==''||config('BALE_WALLET_PROVIDER_TOKEN','')!=='',
   'walletConfigured'=>BaleClient::configured(),'notifications'=>self::notificationEvents()];
 }
 private static function notificationEvents(): array {
  $saved=json_decode(self::setting('bale_notification_events'),true);
  $saved=is_array($saved)?$saved:[];$events=[];
  foreach(self::NOTIFICATION_DEFINITIONS as $key=>$definition){
   $value=is_array($saved[$key]??null)?$saved[$key]:[];
   $template=is_string($value['template']??null)?$value['template']:$definition['template'];
   $events[]=['key'=>$key,'title'=>$definition['title'],'enabled'=>($value['enabled']??false)===true,'template'=>$template];
  }
  return $events;
 }
 public static function notificationSettings(int $uid): array {
  if(!Authorization::isSuperAdmin($uid))throw new AuthException(403,'فقط ادمین کل به تنظیمات اعلان‌های بله دسترسی دارد.','FORBIDDEN');
  self::ensureSchema();return ['events'=>self::notificationEvents(),'placeholders'=>['{agency}','{section}','{action}','{record_id}']];
 }
 public static function saveNotificationSettings(int $uid,array $data): array {
  if(!Authorization::isSuperAdmin($uid))throw new AuthException(403,'فقط ادمین کل مجاز است.','FORBIDDEN');
  if(array_diff(array_keys($data),['events'])||!is_array($data['events']??null))throw new AuthException(422,'ساختار تنظیمات اعلان بله معتبر نیست.','VALIDATION_ERROR');
  $submitted=$data['events'];
  if(array_diff(array_keys($submitted),array_keys(self::NOTIFICATION_DEFINITIONS)))throw new AuthException(422,'بخش اعلان ناشناخته است.','VALIDATION_ERROR');
  $current=[];foreach(self::notificationEvents() as $event)$current[$event['key']]=$event;
  $allowed=['agency','section','action','record_id'];$events=[];
  foreach(self::NOTIFICATION_DEFINITIONS as $key=>$definition){
   $value=$submitted[$key]??['enabled'=>$current[$key]['enabled'],'template'=>$current[$key]['template']];
   if(!is_array($value)||array_diff(array_keys($value),['enabled','template'])||!is_bool($value['enabled']??null)||!is_string($value['template']??null))
    throw new AuthException(422,'قالب یا وضعیت اعلان بخش «'.$definition['title'].'» معتبر نیست.','VALIDATION_ERROR');
   $template=trim($value['template']);
   if($template===''||mb_strlen($template)>1000)throw new AuthException(422,'قالب پیام باید بین ۱ تا ۱۰۰۰ نویسه باشد.','VALIDATION_ERROR');
   preg_match_all('/\{([^{}]+)\}/u',$template,$matches);
   foreach($matches[1] as $placeholder)if(!in_array($placeholder,$allowed,true))throw new AuthException(422,'متغیر نامعتبر در قالب پیام بخش «'.$definition['title'].'».','VALIDATION_ERROR');
   $events[$key]=['enabled'=>$value['enabled'],'template'=>$template];
  }
  self::ensureSchema();self::put('bale_notification_events',json_encode($events,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
  return ['events'=>self::notificationEvents(),'placeholders'=>['{agency}','{section}','{action}','{record_id}']];
 }
 /** Send low-detail record-creation notices to linked managers in the same tenant; delivery never blocks the saved operation. */
 public static function notifyCreated(int $agencyId,string $resource,int $recordId): void {
  $definitions=[
   'schools'=>['key'=>'schools','title'=>'مدارس'],'students'=>['key'=>'students','title'=>'دانش‌آموزان'],
   'drivers'=>['key'=>'drivers','title'=>'رانندگان'],'vehicles'=>['key'=>'vehicles','title'=>'خودروها'],
   'services'=>['key'=>'services','title'=>'سرویس‌ها'],'invoices'=>['key'=>'invoices','title'=>'فاکتورها'],
   'payments'=>['key'=>'payments','title'=>'دریافت‌ها'],
  ];
  if($agencyId<1||$recordId<1||!isset($definitions[$resource]))return;
  try{
   if(!self::ready())return;
   $category=$definitions[$resource];$event=null;
   foreach(self::notificationEvents() as $candidate)if($candidate['key']===$category['key']){$event=$candidate;break;}
   if(!$event||!$event['enabled'])return;
   $pdo=Connection::get();
   $agency=$pdo->prepare('SELECT name FROM agencies WHERE id=? AND is_active=1 LIMIT 1');$agency->execute([$agencyId]);$agencyName=(string)($agency->fetchColumn()?:'');
   if($agencyName==='')return;
   $recipients=$pdo->prepare("SELECT DISTINCT l.chat_id FROM agency_users au JOIN users u ON u.id=au.user_id AND u.is_active=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.name IN ('agency_admin','school_company_manager') JOIN bale_user_links l ON l.user_id=u.id WHERE au.agency_id=? ORDER BY l.chat_id LIMIT 5");
   $recipients->execute([$agencyId]);
   $text=strtr($event['template'],['{agency}'=>$agencyName,'{section}'=>$category['title'],'{action}'=>'ثبت شد','{record_id}'=>(string)$recordId]);
   foreach($recipients->fetchAll(PDO::FETCH_COLUMN) as $chat)try{self::send((string)$chat,$text);}catch(\Throwable){error_log('[ServiceYar][Bale] Activity notification delivery failed.');}
  }catch(\Throwable){error_log('[ServiceYar][Bale] Activity notification preparation failed.');}
 }
 private static function webhookUrl(): string {
  $base=rtrim((string)config('APP_URL','https://service-yar.ir'),'/');
  $canonicalHosts=['service-yar.ir','www.service-yar.ir'];
  if(!in_array(strtolower($base),['https://service-yar.ir','https://www.service-yar.ir'],true)){
   // Ignore stale APP_URL values during the domain cutover, but never derive
   // public webhook URLs from localhost or an unrelated Host header.
   $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
   if(!in_array($host,$canonicalHosts,true))
    throw new AuthException(503,'APP_URL باید روی نشانی https://service-yar.ir تنظیم شود.','BALE_APP_URL_REQUIRED');
   $base='https://service-yar.ir';
  }else{
   $base='https://service-yar.ir';
  }
  return $base.'/api/v1/bale/bot/webhook/'.self::setting('bale_auth_webhook_secret');
 }
 public static function configure(int $uid,array $data): array {
  if(!Authorization::isSuperAdmin($uid))throw new AuthException(403,'فقط ادمین کل مجاز است.','FORBIDDEN');
  if(array_diff(array_keys($data),['token','enabled','walletToken','walletEnabled']))throw new AuthException(422,'ورودی تنظیمات بله معتبر نیست.','VALIDATION_ERROR');
  self::ensureSchema();
  $token=trim((string)($data['token']??''));
  $wallet=trim((string)($data['walletToken']??''));
  if($token!==''&&!preg_match('/^[A-Za-z0-9:_-]{25,200}$/D',$token))throw new AuthException(422,'قالب توکن ربات بله نامعتبر است.','VALIDATION_ERROR');
  if($wallet!==''&&(!preg_match('/^WALLET-[A-Za-z0-9_-]{8,200}$/D',$wallet)||str_starts_with($wallet,'WALLET-TEST')))
   throw new AuthException(422,'قالب توکن درگاه پرداخت بله معتبر نیست.','VALIDATION_ERROR');
  // Validate a new bot token before replacing the working credential.
  if($token!==''){
   $me=self::call('getMe',[],$token);
   self::put('bale_auth_token',self::encrypt($token));
   self::put('bale_auth_username',(string)($me['result']['username']??''));
  }
  if($wallet!=='')self::put('bale_wallet_provider_token',self::encrypt($wallet));
  if(array_key_exists('enabled',$data))self::put('bale_auth_enabled',$data['enabled']===true||$data['enabled']==='1'?'1':'0');
  if(array_key_exists('walletEnabled',$data))self::put('bale_wallet_enabled',$data['walletEnabled']===true||$data['walletEnabled']==='1'?'1':'0');
  if(self::ready()||BaleClient::configured()){
   if(self::setting('bale_auth_webhook_secret')==='')self::put('bale_auth_webhook_secret',bin2hex(random_bytes(32)));
   self::put('bale_auth_webhook_registered','0');
   self::call('setWebhook',['url'=>self::webhookUrl()]);
   self::put('bale_auth_webhook_registered','1');
  }else{
   if(self::botToken()!=='')self::call('deleteWebhook');
   self::put('bale_auth_webhook_registered','0');
  }
  return self::overview($uid);
 }
 public static function health(int $uid): array {
  if(!Authorization::isSuperAdmin($uid))throw new AuthException(403,'فقط ادمین کل مجاز است.','FORBIDDEN');
  if(!self::ready()&&!BaleClient::configured())return ['connected'=>false,'webhookCorrect'=>false,'message'=>'ربات و درگاه پرداخت فعال نیستند.'];
  $me=self::call('getMe');
  $hook=self::call('getWebhookInfo');
  $info=is_array($hook['result']??null)?$hook['result']:[];
  return ['connected'=>true,'botUsername'=>(string)($me['result']['username']??''),
   'webhookCorrect'=>hash_equals(self::webhookUrl(),(string)($info['url']??'')),
   'pendingUpdates'=>(int)($info['pending_update_count']??0),
   'lastError'=>(string)($info['last_error_message']??'')];
 }
 public static function status(int $user): array {
  if(!self::ready())return ['enabled'=>false,'linked'=>false,'requiresCode'=>Authorization::isSuperAdmin($user),'botUsername'=>self::setting('bale_auth_username')];
  $q=Connection::get()->prepare('SELECT chat_id FROM bale_user_links WHERE user_id=?');
  $q->execute([$user]);return ['enabled'=>self::ready(),'linked'=>(bool)$q->fetchColumn(),'requiresCode'=>Authorization::isSuperAdmin($user),'botUsername'=>self::setting('bale_auth_username')];
 }
 public static function startLink(int $user): array {
  if(!self::ready())throw new AuthException(503,'ربات بله هنوز فعال نشده است.','BALE_DISABLED');
  $pdo=Connection::get();
  $pdo->prepare("DELETE FROM bale_auth_challenges WHERE user_id=? AND purpose='link'")->execute([$user]);
  $code=bin2hex(random_bytes(16));$hash=hash('sha256',$code);
  $pdo->prepare("INSERT INTO bale_auth_challenges(user_id,purpose,code_hash,expires_at) VALUES(?,'link',?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))")->execute([$user,$hash]);
  $name=self::setting('bale_auth_username');
  return ['code'=>$code,'botUsername'=>$name,'expiresIn'=>600,'instruction'=>'دستور /start را همراه کد به ربات بله ارسال کنید.'];
 }
 public static function unlink(int $user): array {
  Connection::get()->prepare('DELETE FROM bale_user_links WHERE user_id=?')->execute([$user]);
  Connection::get()->prepare('DELETE FROM bale_auth_challenges WHERE user_id=?')->execute([$user]);
  return ['linked'=>false];
 }

 private static function normalizedMobile(string $value): string {
  $phone=strtr(trim($value),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
  $phone=preg_replace('/[\s\-()]/u','',$phone);
  if(str_starts_with($phone,'0098'))$phone=substr($phone,4);
  elseif(str_starts_with($phone,'+98'))$phone=substr($phone,3);
  elseif(str_starts_with($phone,'98')&&strlen($phone)===12)$phone=substr($phone,2);
  if(preg_match('/^9[0-9]{9}$/D',$phone))$phone='0'.$phone;
  return preg_match('/^09[0-9]{9}$/D',$phone)?$phone:'';
 }
 private static function contactKeyboard(): array {
  return ['keyboard'=>[[['text'=>'اشتراک شماره همراه من','request_contact'=>true]]],
    'resize_keyboard'=>true,'one_time_keyboard'=>true];
 }
 private static function autoLinkContact(string $chat,array $message): void {
  $sender=(string)($message['from']['id']??'');
  $contact=$message['contact']??null;
  if(!is_array($contact)||!preg_match('/^[0-9]{1,30}$/D',$sender)||$sender!==$chat||
     !isset($contact['user_id'])||(string)$contact['user_id']!==$sender) {
   self::send($chat,'برای اتصال امن، از دکمه «اشتراک شماره همراه من» در همین گفتگو استفاده کنید. شماره مخاطب دیگر یا شماره متنی پذیرفته نمی‌شود.',self::contactKeyboard());
   return;
  }
  $mobile=self::normalizedMobile((string)($contact['phone_number']??''));
  if($mobile===''){self::send($chat,'شماره همراه معتبر ایرانی شناسایی نشد.',self::contactKeyboard());return;}
  $pdo=Connection::get();
  $exists=$pdo->query("SHOW COLUMNS FROM users LIKE 'mobile'");
  if(!$exists->fetch(PDO::FETCH_ASSOC)){self::send($chat,'ساختار شماره همراه پروفایل روی سرور آماده نیست.');return;}
  // A Bale contact is accepted only when its sender ID was verified above.
  // Provision parent/driver credentials from exact active records, never from
  // an untrusted form submission or arbitrary typed telephone number.
  \ServiceYar\Domain\PortalService::provisionVerifiedMobile($mobile);
  // Compare all active accounts to prevent ambiguous shared phone numbers.
  $query=$pdo->query("SELECT id,mobile FROM users WHERE is_active=1 AND mobile IS NOT NULL AND mobile<>''");
  $matches=[];
  foreach($query->fetchAll(PDO::FETCH_ASSOC) as $account)
   if(self::normalizedMobile((string)$account['mobile'])===$mobile)$matches[]=(int)$account['id'];
  if(count($matches)!==1){
   self::send($chat,'برای شماره همراه شما حساب فعال یکتایی پیدا نشد. شماره پروفایل را بررسی کنید یا با پشتیبانی تماس بگیرید.');
   return;
  }
  $userId=$matches[0];
  if(Authorization::isSuperAdmin($userId)){
   self::send($chat,'حساب ادمین کل فقط با کد اتصال اختصاصی از پروفایل سامانه قابل اتصال است.');
   return;
  }
  $existing=$pdo->prepare('SELECT user_id,chat_id FROM bale_user_links WHERE chat_id=? OR user_id=? LIMIT 2');
  $existing->execute([$chat,$userId]);
  $links=$existing->fetchAll(PDO::FETCH_ASSOC);
  if(count($links)>0){
   if(count($links)===1&&(int)$links[0]['user_id']===$userId&&(string)$links[0]['chat_id']===$chat){
    self::send($chat,'حساب شما قبلاً به سرویس‌یار متصل شده است.');return;
   }
   self::send($chat,'این حساب یا گفتگوی بله قبلاً متصل است. ابتدا از پروفایل سامانه اتصال قبلی را قطع کنید.');
   return;
  }
  try{$pdo->prepare('INSERT INTO bale_user_links(user_id,chat_id) VALUES(?,?)')->execute([$userId,$chat]);}
  catch(\PDOException $e){
   if($e->getCode()==='23000'){self::send($chat,'اتصال دیگری قبلاً ثبت شده است؛ وضعیت اتصال را در پروفایل بررسی کنید.');return;}
   throw $e;
  }
  self::send($chat,'شماره همراه شما تأیید و حساب سرویس‌یار متصل شد. اکنون از صفحه ورود کد یک‌بارمصرف بله دریافت کنید.');
 }
 public static function handleWebhook(string $secret,array $update): array {
  $saved=self::setting('bale_auth_webhook_secret');
  if((!self::ready()&&!BaleClient::configured())||strlen($saved)<32||!hash_equals($saved,$secret))throw new AuthException(403,'وب‌هوک غیرمجاز است.','FORBIDDEN');
  // A bot has one webhook: payment events must be handled before text commands.
  if(isset($update['pre_checkout_query'])||isset($update['message']['successful_payment']))
   return BalePaymentService::webhook($update);
  if(!self::ready())return ['accepted'=>true,'ignored'=>true];
  $chat=$update['message']['chat']??null;
  $text=trim((string)($update['message']['text']??''));
  if(!is_array($chat)||($chat['type']??'')!=='private'||!preg_match('/^[0-9]{1,30}$/D',(string)($chat['id']??'')))return ['accepted'=>true];
  $id=(string)$chat['id'];
  $updateId=(string)($update['update_id']??'');
  if($updateId===''||!preg_match('/^[0-9]{1,30}$/D',$updateId))return ['accepted'=>true];
  try{Connection::get()->prepare('INSERT INTO bale_webhook_updates(update_id) VALUES(?)')->execute([$updateId]);}
  catch(\PDOException $e){if($e->getCode()==='23000')return ['accepted'=>true,'duplicate'=>true];throw $e;}
  if(isset($update['message']['contact'])&&is_array($update['message']['contact'])){
   self::autoLinkContact($id,$update['message']);
  }elseif(preg_match('/^\/start\s+([a-f0-9]{32})$/i',$text,$match)){
   $pdo=Connection::get();$hash=hash('sha256',strtolower($match[1]));
   $pdo->beginTransaction();
   try{
    $q=$pdo->prepare("SELECT c.id,c.user_id FROM bale_auth_challenges c JOIN users u ON u.id=c.user_id AND u.is_active=1 WHERE c.code_hash=? AND c.purpose='link' AND c.consumed_at IS NULL AND c.expires_at>UTC_TIMESTAMP() FOR UPDATE");
    $q->execute([$hash]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row){$pdo->rollBack();self::send($id,'کد اتصال نامعتبر یا منقضی شده است. کد جدید را از پروفایل سامانه دریافت کنید.');return ['accepted'=>true];}
    $pdo->prepare('DELETE FROM bale_user_links WHERE chat_id=? OR user_id=?')->execute([$id,(int)$row['user_id']]);
    $pdo->prepare('INSERT INTO bale_user_links(user_id,chat_id) VALUES(?,?)')->execute([(int)$row['user_id'],$id]);
    $pdo->prepare('UPDATE bale_auth_challenges SET consumed_at=UTC_TIMESTAMP() WHERE id=?')->execute([(int)$row['id']]);
    $pdo->commit();
    self::send($id,'حساب بله شما به سرویس‌یار متصل شد. اکنون می‌توانید کد ورود را در همین گفتگو دریافت کنید.');
   }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
  }elseif(in_array($text,['/start','/help','/status'],true)){
   $linked=Connection::get()->prepare('SELECT u.id FROM bale_user_links l JOIN users u ON u.id=l.user_id AND u.is_active=1 WHERE l.chat_id=? LIMIT 1');
   $linked->execute([$id]);
   if($linked->fetchColumn())self::send($id,'حساب شما به سرویس‌یار متصل است. اکنون می‌توانید از صفحه ورود سامانه، کد یک‌بارمصرف بله دریافت کنید.');
   else self::send($id,'برای کاربران عادی، دکمه اشتراک شماره همراه من را بزنید؛ شماره باید در پروفایل سرویس‌یار ثبت شده باشد. ادمین کل فقط با کد اختصاصی پروفایل متصل می‌شود.',self::contactKeyboard());
  }else{
   self::send($id,'برای اتصال حساب، کد یک‌بارمصرف را از پروفایل سرویس‌یار دریافت کنید و با دستور /start ارسال کنید.');
  }
  return ['accepted'=>true];
 }
 private static function send(string $chat,string $message,?array $replyMarkup=null): void {
  $body=['chat_id'=>$chat,'text'=>$message];
  if($replyMarkup!==null)$body['reply_markup']=$replyMarkup;
  self::call('sendMessage',$body);
 }
 /** Send an authentication/recovery code only to an already-linked active account. */
 public static function sendAuthCodeToUser(int $userId,string $message): void {
  if(!self::ready())throw new AuthException(503,'ربات بله برای ارسال کد فعال نیست.','BALE_DISABLED');
  $q=Connection::get()->prepare('SELECT l.chat_id FROM bale_user_links l JOIN users u ON u.id=l.user_id WHERE u.id=? AND u.is_active=1 LIMIT 1');
  $q->execute([$userId]);$chat=$q->fetchColumn();
  if(!$chat)throw new AuthException(409,'حساب بله به کاربر متصل نیست.','BALE_NOT_LINKED');
  self::send((string)$chat,$message);
 }
 public static function sendToUser(int $actor,int $recipient,string $text): array {
  if(!self::ready())throw new AuthException(503,'ربات فعال نیست.','BALE_DISABLED');
  if(!Authorization::isSuperAdmin($actor)){
   Authorization::requirePermission($actor,'users.manage');
   $q=Connection::get()->prepare('SELECT 1 FROM agency_users a JOIN agency_users b ON b.agency_id=a.agency_id WHERE a.user_id=? AND b.user_id=? LIMIT 1');
   $q->execute([$actor,$recipient]);if(!$q->fetchColumn())throw new AuthException(403,'گیرنده متعلق به شرکت شما نیست.','FORBIDDEN');
  }
  $text=trim($text);
  if($text===''||mb_strlen($text)>3000)throw new AuthException(422,'پیام باید بین ۱ تا ۳۰۰۰ کاراکتر باشد.','VALIDATION_ERROR');
  $q=Connection::get()->prepare('SELECT l.chat_id FROM bale_user_links l JOIN users u ON u.id=l.user_id WHERE u.id=? AND u.is_active=1');
  $q->execute([$recipient]);$chat=$q->fetchColumn();
  if(!$chat)throw new AuthException(409,'حساب بله این کاربر متصل نیست.','BALE_NOT_LINKED');
  self::send((string)$chat,$text);
  return ['sent'=>true,'recipientId'=>$recipient];
 }
 public static function inspectUserLink(int $actor,string $username): array {
  if(!Authorization::isSuperAdmin($actor))throw new AuthException(403,'بررسی اتصال بله فقط برای ادمین کل مجاز است.','FORBIDDEN');
  $username=strtr(trim($username),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
  if($username===''||strlen($username)>100)throw new AuthException(422,'نام کاربری معتبر نیست.','VALIDATION_ERROR');
  $q=Connection::get()->prepare('SELECT u.id,u.is_active,l.chat_id FROM users u LEFT JOIN bale_user_links l ON l.user_id=u.id WHERE u.username=? LIMIT 1');
  $q->execute([$username]);$row=$q->fetch(PDO::FETCH_ASSOC);
  return ['userFound'=>(bool)$row,'userActive'=>$row?(bool)$row['is_active']:false,
   'baleLinked'=>$row&&!empty($row['chat_id']),
   'botEnabled'=>self::ready()];
 }
 public static function requestLogin(string $username): array {
  \ServiceYar\Auth\LoginMethods::requireEnabled('bale');
  if(!self::ready())throw new AuthException(503,'ورود با بله فعال نیست.','BALE_DISABLED');
  $username=strtr(trim($username),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
  if($username===''||strlen($username)>100)throw new AuthException(422,'نام کاربری معتبر نیست.','VALIDATION_ERROR');
  $pdo=Connection::get();
  $ip=substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);
  $limit=$pdo->prepare('SELECT COUNT(*) FROM bale_otp_requests WHERE ip_address=? AND requested_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)');
  $limit->execute([$ip]);if((int)$limit->fetchColumn()>=10)throw new AuthException(429,'تعداد درخواست‌های کد ورود بیش از حد مجاز است.','BALE_RATE_LIMITED');
  $pdo->prepare('INSERT INTO bale_otp_requests(ip_address) VALUES(?)')->execute([$ip]);
  if(random_int(1,100)===1)$pdo->exec('DELETE FROM bale_otp_requests WHERE requested_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY)');
  $q=$pdo->prepare('SELECT u.id,l.chat_id FROM users u JOIN bale_user_links l ON l.user_id=u.id WHERE u.username=? AND u.is_active=1 LIMIT 1');
  $q->execute([$username]);$row=$q->fetch(PDO::FETCH_ASSOC);
  // Do not disclose whether a username is linked.
  if(!$row)return ['requested'=>true,'expiresIn'=>300];
  $uid=(int)$row['id'];
  $rate=$pdo->prepare("SELECT COUNT(*) FROM bale_auth_challenges WHERE user_id=? AND purpose='login' AND created_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)");
  $rate->execute([$uid]);if((int)$rate->fetchColumn()>=5)throw new AuthException(429,'تعداد درخواست‌های ورود بیش از حد مجاز است.','BALE_RATE_LIMITED');
  do{
   $code=(string)random_int(100000,999999);
   $hash=hash_hmac('sha256',$uid.':'.$code,self::cipherKey());
   $exists=$pdo->prepare('SELECT 1 FROM bale_auth_challenges WHERE code_hash=? LIMIT 1');
   $exists->execute([$hash]);
  }while($exists->fetchColumn());
  $pdo->prepare("UPDATE bale_auth_challenges SET consumed_at=UTC_TIMESTAMP() WHERE user_id=? AND purpose='login' AND consumed_at IS NULL")->execute([$uid]);
  $pdo->prepare("INSERT INTO bale_auth_challenges(user_id,purpose,code_hash,expires_at) VALUES(?,'login',?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE))")->execute([$uid,$hash]);
  self::send((string)$row['chat_id'],'کد ورود یک‌بارمصرف سرویس‌یار: '.$code."\nاعتبار: ۵ دقیقه. این کد را به هیچ‌کس ندهید.");
  return ['requested'=>true,'expiresIn'=>300];
 }
 public static function verifyLogin(string $username,string $code): int {
  \ServiceYar\Auth\LoginMethods::requireEnabled('bale');
  if(!self::ready())throw new AuthException(503,'ورود با بله فعال نیست.','BALE_DISABLED');
  if(!preg_match('/^[0-9]{6}$/D',$code))throw new AuthException(401,'کد ورود معتبر نیست.','BALE_OTP_INVALID');
  $pdo=Connection::get();$pdo->beginTransaction();
  try {
   $u=$pdo->prepare('SELECT u.id FROM users u JOIN bale_user_links l ON l.user_id=u.id WHERE u.username=? AND u.is_active=1 LIMIT 1');
   $username=strtr(trim($username),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
   $u->execute([$username]);$uid=(int)$u->fetchColumn();
   if(!$uid)throw new AuthException(401,'کد ورود معتبر نیست.','BALE_OTP_INVALID');
   $q=$pdo->prepare("SELECT id,code_hash,attempt_count FROM bale_auth_challenges WHERE user_id=? AND purpose='login' AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1 FOR UPDATE");
   $q->execute([$uid]);$challenge=$q->fetch(PDO::FETCH_ASSOC);
   if(!$challenge||$challenge['attempt_count']>=5)throw new AuthException(401,'کد ورود نامعتبر یا منقضی شده است.','BALE_OTP_INVALID');
   $pdo->prepare('UPDATE bale_auth_challenges SET attempt_count=attempt_count+1 WHERE id=?')->execute([$challenge['id']]);
   if(!hash_equals($challenge['code_hash'],hash_hmac('sha256',$uid.':'.$code,self::cipherKey()))) {$pdo->commit();throw new AuthException(401,'کد ورود معتبر نیست.','BALE_OTP_INVALID');}
   $pdo->prepare('UPDATE bale_auth_challenges SET consumed_at=UTC_TIMESTAMP() WHERE id=?')->execute([$challenge['id']]);
   $pdo->commit();return $uid;
  }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
 }
}
