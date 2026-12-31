<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
use ServiceYar\Auth\AuthException; use ServiceYar\Auth\AuthService; use ServiceYar\Auth\Authorization; use ServiceYar\Http\Request; use ServiceYar\Http\Response; use ServiceYar\Agency\AgencyService; use ServiceYar\Settings\SettingsService; use ServiceYar\Holiday\HolidayService; use ServiceYar\Users\UserService; use ServiceYar\Domain\DomainService; use ServiceYar\Database\Connection;
use ServiceYar\Domain\OperationsService;
use ServiceYar\Domain\StudentImport;
use ServiceYar\Domain\PayrollDocuments;
use ServiceYar\Domain\AccountingJournal;
use ServiceYar\Domain\FinancialRules;
use ServiceYar\Reports\ExportService;
use ServiceYar\Reports\ReportService;
use ServiceYar\Monitoring\MonitoringService;
use ServiceYar\AI\AiService;
use ServiceYar\Integrations\BalePaymentService;
use ServiceYar\Integrations\MapService;

$method=$_SERVER['REQUEST_METHOD']??'GET';$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';$requestId=bin2hex(random_bytes(8));header('X-Request-ID: '.$requestId);
\ServiceYar\Monitoring\AuditContext::begin($requestId,$method,$path);
function agencyId(array $session): int {
 // Reject malformed, array-valued or overflowing identifiers instead of silently
 // coercing values such as "12other" into a valid tenant ID.
 $raw=$_GET['agencyId']??null;
 $contextAgency=(int)($session['impersonation']['agencyId']??0);
 if($raw!==null){
  if(!is_string($raw)||!preg_match('/^[1-9][0-9]*$/D',$raw))
   throw new AuthException(422,'شناسه شرکت نامعتبر است.','VALIDATION_ERROR');
  $valid=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if($valid===false)throw new AuthException(422,'شناسه شرکت نامعتبر است.','VALIDATION_ERROR');
  $id=$valid;
 }else{
  $id=$contextAgency>0?$contextAgency:AgencyService::currentId($session['id']);
 }
 if($id<1)throw new AuthException(422,'شناسه شرکت نامعتبر است.','VALIDATION_ERROR');
 Authorization::requireAgencyAccess($session['id'],$id);
 \ServiceYar\Monitoring\AuditContext::agency($id);
 return $id;
}
try {
 if($method==='OPTIONS'){http_response_code(204);exit;}
 if($method==='POST'&&preg_match('#^/api/v1/integrations/bale/webhook/([a-zA-Z0-9_-]+)$#',$path,$m)){
  $secret=(string)config('BALE_WEBHOOK_SECRET','');if(strlen($secret)<32||!hash_equals($secret,$m[1]))throw new AuthException(403,'وب‌هوک مجاز نیست.','FORBIDDEN');
  Response::json(['ok'=>true,'data'=>BalePaymentService::webhook(Request::json())]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/bale/bot/webhook/([a-f0-9]{64})$#D',$path,$m)){
  Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::handleWebhook($m[1],Request::json())]);
 }
 if($method==='GET'&&($path==='/api/health'||$path==='/api/v1/health'))Response::json(['ok'=>true,'service'=>config('APP_NAME','ServiceYar'),'environment'=>config('APP_ENV','local'),'version'=>'0.3.0','time'=>gmdate('c')]);
 if($method==='GET'&&$path==='/api/v1/health/ready'){
  header('Cache-Control: no-store');
  try{
   $pdo=Connection::get();$pdo->query('SELECT 1');
   // Public readiness reports an aggregate flag only; no internal schema details.
   $payrollReady=false;
   try{
    $q=$pdo->query("SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES
      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (
       'vehicle_class_changes','vehicle_class_rate_periods','vehicle_class_contract_appendices','vehicle_class_debt_adjustments',
       'service_assignment_effective_dates','service_assignment_date_audit','financial_dependency_change_audit',
       'payroll_remediation_previews','payroll_historical_rate_corrections','payroll_historical_assignment_evidence')");
    $payrollReady=(int)$q->fetchColumn()===10;
   }catch(\Throwable $e){$payrollReady=false;}
   $financialSchema=false;$financialEnabled=false;
   try{
    $financial=\ServiceYar\Domain\FinancialProductionReadiness::inspect($pdo);
    $financialSchema=$financial['schemaReady'];$financialEnabled=$financial['enabled'];
   }catch(\Throwable $e){/* Do not expose internal schema details or interrupt ordinary health. */}
   $supervisionReady=false;
   try{$supervisionReady=\ServiceYar\Reports\SupervisionReport::inspect($pdo)['ready'];}catch(\Throwable $e){/* Aggregate only. */}
   Response::json(['ok'=>true,'data'=>['api'=>true,'database'=>true,'payrollRemediation'=>$payrollReady,'supervisionReady'=>$supervisionReady,
    'financialReconstructionSchema'=>$financialSchema,'financialReconstructionEnabled'=>$financialEnabled,
    'financialReconstructionReady'=>$financialSchema&&$financialEnabled,'time'=>gmdate('c')]]);
  }catch(\Throwable $e){Response::json(['ok'=>false,'error'=>['code'=>'NOT_READY','message'=>'پایگاه داده آماده نیست.']],503);}
 }
 if($method==='GET'&&$path==='/api/v1/public/overview'){
  // Only aggregate, non-personal counts; no agency/user identifiers exposed.
  try{
   $pdo=Connection::get();$counts=[];
   foreach(['agencies','students','drivers','services'] as $table){
    $counts[$table]=(int)$pdo->query('SELECT COUNT(*) FROM '.$table.' WHERE is_active=1')->fetchColumn();
   }
   // Public school directory consists of both registered and central-catalog schools.
   // Include inactive registered schools and avoid double-counting shared identities.
   $counts['schools']=\ServiceYar\Domain\PublicExplorer::countSchools();
   header('Cache-Control: no-store, max-age=0');
   Response::json(['ok'=>true,'data'=>['counts'=>$counts]]);
  }catch(\Throwable $e){
   error_log('[ServiceYar][public-overview] aggregate query failed: '.$e->getMessage());
   Response::json(['ok'=>false,'error'=>['code'=>'PUBLIC_STATS_UNAVAILABLE','message'=>'آمار عمومی موقتاً در دسترس نیست.']],503);
  }
 }
 // Public school directory. No student, driver, contact or private tenant data exposed.

 // A web SDK key is public by design: restrict it to the site's domain in Neshan.
 // Never expose the private service API key through this route.
 if($method==='GET'&&$path==='/api/v1/public/map-config'){
  try{
   $key=\ServiceYar\Integrations\Neshan::webKey([]);
   header('Cache-Control: public, max-age=300');
   Response::json(['ok'=>true,'data'=>['provider'=>$key!==''?'neshan':'osm','webKey'=>$key]]);
  }catch(\Throwable $e){
   error_log('[ServiceYar][public-map-config] '.$e->getMessage());
   Response::json(['ok'=>true,'data'=>['provider'=>'osm','webKey'=>'']]);
  }
 }

 // Initial map: active transport companies with configured coordinates only.
 if($method==='GET'&&$path==='/api/v1/public/companies'){
  try{
   header('Cache-Control: public, max-age=90');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PublicExplorer::companies()]);
  }catch(\Throwable $e){
   error_log('[ServiceYar][public-companies] '.$e->getMessage());
   Response::json(['ok'=>false,'error'=>['code'=>'COMPANIES_UNAVAILABLE','message'=>'موقعیت شرکت‌ها موقتاً در دسترس نیست.']],503);
  }
 }
 if($method==='GET'&&$path==='/api/v1/public/company'){
  try{
   $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
   $company=$id?\ServiceYar\Domain\PublicExplorer::company((int)$id):null;
   if(!$company)Response::json(['ok'=>false,'error'=>['code'=>'NOT_FOUND','message'=>'شرکت یافت نشد.']],404);
   header('Cache-Control: public, max-age=90');
   Response::json(['ok'=>true,'data'=>$company]);
  }catch(\Throwable $e){
   error_log('[ServiceYar][public-company] '.$e->getMessage());
   Response::json(['ok'=>false,'error'=>['code'=>'COMPANY_UNAVAILABLE','message'=>'اطلاعات شرکت در دسترس نیست.']],503);
  }
 }
 // Query-only school search; retain rate limits and no bulk school feed.
 if($method==='GET'&&$path==='/api/v1/public/schools'){
  try{
   $term=trim(str_replace(['ي','ك','‌'],['ی','ک',' '],(string)($_GET['q']??'')));
   if($term===''){header('Cache-Control: no-store');Response::json(['ok'=>true,'data'=>['schools'=>[],'minimumSearchLength'=>3]]);}
   $len=mb_strlen($term,'UTF-8');
   if($len<3||$len>80)Response::json(['ok'=>false,'error'=>['code'=>'INVALID_QUERY','message'=>'حداقل سه حرف وارد کنید.']],422);
   $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
   $rateDir=dirname(__DIR__,2).'/storage/cache/public-school-rate';
   if(!is_dir($rateDir))@mkdir($rateDir,0750,true);
   if(is_dir($rateDir)){
    $handle=@fopen($rateDir.'/'.hash('sha256',$ip),'c+');
    if($handle&&flock($handle,LOCK_EX)){
     $record=json_decode(stream_get_contents($handle)?:'{}',true);
     $now=time();$window=(int)($record['window']??0);$count=(int)($record['count']??0);
     if($now-$window>=60){$window=$now;$count=0;}
     $count++;ftruncate($handle,0);rewind($handle);fwrite($handle,json_encode(['window'=>$window,'count'=>$count]));fflush($handle);flock($handle,LOCK_UN);fclose($handle);
     if($count>35){header('Retry-After: 60');Response::json(['ok'=>false,'error'=>['code'=>'RATE_LIMIT','message'=>'تعداد جستجوها بیش از حد مجاز است.']],429);}
    }elseif($handle)fclose($handle);
   }
   header('Cache-Control: private, no-store');header('X-Robots-Tag: noindex, nofollow, noarchive');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PublicExplorer::schools($term)]);
  }catch(\Throwable $e){
   error_log('[ServiceYar][public-schools] '.$e->getMessage());
   Response::json(['ok'=>false,'error'=>['code'=>'PUBLIC_SCHOOLS_UNAVAILABLE','message'=>'جستجوی مدارس موقتاً در دسترس نیست.']],503);
  }
 }
 // Server-side publication setting: never expose internal user mobiles by default.
 if($method==='GET'&&$path==='/api/v1/public/company-logo'){
  $companyId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
  if(!$companyId||!\ServiceYar\Domain\PublicExplorer::company((int)$companyId))
   Response::json(['ok'=>false,'error'=>['code'=>'NOT_FOUND']],404);
  \ServiceYar\Agency\AgencyLogo::publicOutput((int)$companyId);
 }
 // Expiring signed photo endpoint: recompress, watermark and strip metadata.
 if($method==='GET'&&$path==='/api/v1/public/school-photo'){
  $school=(string)($_GET['school']??'');$expiry=(int)($_GET['expires']??0);$signature=(string)($_GET['sig']??'');
  $secret=(string)config('APP_KEY','').(string)config('DB_PASSWORD','');
  if(!preg_match('/^[cs][1-9][0-9]{0,9}$/D',$school)||$expiry<time()||$expiry>time()+660
    ||$secret===''||!hash_equals(hash_hmac('sha256',$school.'|'.$expiry,$secret),$signature)){
   Response::json(['ok'=>false,'error'=>['code'=>'INVALID_PHOTO_LINK','message'=>'پیوند تصویر معتبر نیست یا منقضی شده است.']],403);
  }
  $catalog=$school[0]==='c';$id=(int)substr($school,1);$pdo=Connection::get();
  $sql=$catalog?'SELECT photo_path FROM school_catalog WHERE id=? LIMIT 1':
   'SELECT s.photo_path FROM schools s JOIN agencies a ON a.id=s.agency_id AND a.is_active=1 WHERE s.id=? AND s.is_active=1 LIMIT 1';
  $q=$pdo->prepare($sql);$q->execute([$id]);$path=(string)($q->fetchColumn()?:'');
  // Strict allowlist: never allow arbitrary paths, URLs, or directory traversal.
  $root=dirname(__DIR__,2);$source=null;
  if(preg_match('~^private-schools/([0-9]+)/([0-9]+)/([a-f0-9]{32})\.(jpg|png|webp)$~D',$path,$m))
   $source=$root.'/storage/uploads/school-images/'.$m[1].'/'.$m[2].'/'.$m[3].'.'.$m[4];
  elseif(preg_match('~^(?:uploads/)?schools/((?:[0-9]{4}/[0-9]{2}/)?[a-zA-Z0-9_.-]+\.(?:jpg|jpeg|png|webp))$~iD',$path,$m))
   $source=$root.'/schools/'.$m[1];
  if(!$source||!is_file($source)||!is_readable($source)||!function_exists('imagecreatefromstring'))
   Response::json(['ok'=>false,'error'=>['code'=>'PHOTO_NOT_FOUND','message'=>'تصویر در دسترس نیست.']],404);
  $bytes=@file_get_contents($source,false,null,0,5*1024*1024+1);
  $original=$bytes!==false&&strlen($bytes)<=5*1024*1024?@imagecreatefromstring($bytes):false;
  if(!$original)Response::json(['ok'=>false,'error'=>['code'=>'PHOTO_NOT_FOUND','message'=>'تصویر معتبر نیست.']],404);
  $w=imagesx($original);$h=imagesy($original);
  // Keep the natural portrait / landscape aspect ratio (including panoramic photos).
  $scale=min(1,480/max(1,$w,$h));
  $tw=max(1,(int)round($w*$scale));$th=max(1,(int)round($h*$scale));
  $canvas=imagecreatetruecolor($tw,$th);
  imagecopyresampled($canvas,$original,0,0,0,0,$tw,$th,$w,$h);
  // Subtle semi-transparent watermark overlays the photo rather than adding a footer.
  // The preview image has no original EXIF metadata after recompression.
  $watermark='service-yar.ir';
  $font=5;
  $textWidth=imagefontwidth($font)*strlen($watermark);
  $textHeight=imagefontheight($font);
  $overlay=imagecreatetruecolor($textWidth+30,$textHeight+24);
  imagealphablending($overlay,false);
  imagesavealpha($overlay,true);
  $transparent=imagecolorallocatealpha($overlay,0,0,0,127);
  imagefill($overlay,0,0,$transparent);
  // White with a faint dark edge remains visible on both bright and dark facades.
  // Alpha is 0=opaque, 127=invisible. The former 108 was almost imperceptible.
  $outline=imagecolorallocatealpha($overlay,12,50,43,106);
  $ink=imagecolorallocatealpha($overlay,255,255,255,75);
  imagestring($overlay,$font,16,13,$watermark,$outline);
  imagestring($overlay,$font,15,12,$watermark,$ink);
  $rotated=imagerotate($overlay,18,$transparent);
  imagedestroy($overlay);
  if($rotated!==false){
   imagesavealpha($rotated,true);
   imagealphablending($canvas,true);
   $rx=(int)floor(($tw-imagesx($rotated))/2);
   $ry=(int)floor(($th-imagesy($rotated))/2);
   imagecopy($canvas,$rotated,$rx,$ry,0,0,imagesx($rotated),imagesy($rotated));
   imagedestroy($rotated);
  }
  imagedestroy($original);
  header('Content-Type: image/jpeg');header('Content-Disposition: inline; filename="serviceyar-preview.jpg"');
  header('Cache-Control: private, no-store, max-age=0');header('X-Robots-Tag: noindex, noimageindex, noarchive');
  header('X-Content-Type-Options: nosniff');imagejpeg($canvas,null,62);imagedestroy($canvas);exit;
 }
 // Public reference valuation: exactly the same 1405-1406 grid and traffic coefficients as Madares.
 // No tenant/school required; do not confuse this with agency-specific contracted tariffs.
 if($method==='GET'&&$path==='/api/v1/public/service-quote'){
  $district=filter_var($_GET['district']??null,FILTER_VALIDATE_INT);
  $distanceRaw=(string)($_GET['distanceKm']??'');
  $class=(string)($_GET['vehicleClass']??'');
  $allowed=['economy','standard','van'];
  if(!$district||$district<1||$district>8||!in_array($class,$allowed,true)
    ||!preg_match('/^(?:[0-9]{1,3})(?:\\.[0-9]{1,2})?$/D',$distanceRaw)
    ||(float)$distanceRaw<=0||(float)$distanceRaw>200){
   Response::json(['ok'=>false,'error'=>['code'=>'INVALID_QUOTE_INPUT','message'=>'ناحیه، کلاس خودرو و مسافت معتبر (تا ۲۰۰ کیلومتر) را وارد کنید.']],422);
  }
  $reference=json_decode(file_get_contents(__DIR__.'/../src/Domain/public-service-valuation-1405.json'),true,512,JSON_THROW_ON_ERROR);
  $vehicle=null;foreach($reference['classes'] as $item){if($item['key']===$class){$vehicle=$item;break;}}
  $km=max(3,(int)ceil((float)$distanceRaw));
  $entry=null;foreach($vehicle['brackets'] as $item){if((int)$item['distance_km']===min(20,$km)){$entry=$item;break;}}
  if(!$entry)Response::json(['ok'=>false,'error'=>['code'=>'RATE_UNAVAILABLE','message'=>'تعرفه این مسافت موجود نیست.']],422);
  $extra=max(0,$km-20)*(float)$vehicle['extra_driver_riyal_per_km'];
  $driver=(float)$entry['driver_1405_riyal']+$extra;
  $parentBase=(float)$entry['parent_monthly_riyal']+($extra*1.19658);
  $factor=(float)($reference['traffic_by_district'][(string)$district]??0);
  // The anonymous calculator uses the same globally editable tariff source as registered services.
  // Bundled spreadsheet defaults remain available before migration 0037 is applied.
  $rate=\ServiceYar\Domain\TaxiOrganizationTariffs::quote(Connection::get(),$district,$class,$distanceRaw);
  $total=(int)$rate['parentMonthly'];
  header('Cache-Control: public, max-age=3600');
  Response::json(['ok'=>true,'data'=>[
   'monthlyFee'=>$total,'baseMonthlyFee'=>(int)round($parentBase),'trafficPercent'=>(int)round($factor*100),
   'driverBase'=>(int)$rate['driverMonthly'],'distanceAppliedKm'=>$rate['distanceKm'],
   'currency'=>'IRR','academicYear'=>$reference['year'],'reference'=>'Madares 1405-1406'
  ]]);
 }
 $auth=new AuthService();
 // Anonymous-safe session check. Avoid expected HTTP 401 errors on the public landing page.
 if($method==='GET'&&$path==='/api/v1/auth/status'){
  $authenticated=false;
  try{$auth->current();$authenticated=true;}
  catch(AuthException $e){if($e->status!==401)throw $e;}
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>['authenticated'=>$authenticated]]);
 }

 if($method==='GET'&&$path==='/api/v1/auth/methods'){
  header('Cache-Control: no-store, max-age=0');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\LoginMethods::publicStatus()+['recoveryMethods'=>\ServiceYar\Auth\PasswordRecovery::methods()]]);
 }
 if($method==='POST'&&$path==='/api/v1/mobile/auth/login'){
  header('Cache-Control: no-store, max-age=0');
  \ServiceYar\Auth\LoginMethods::requireEnabled('password');
  $b=Request::json();
  $data=$auth->login((string)($b['username']??''),(string)($b['password']??''),true);
  $roles=Connection::get()->prepare("SELECT r.name FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.name IN ('parent_portal','driver_portal') ORDER BY r.name");
  $roles->execute([(int)$data['user']['id']]);
  $data['portalRoles']=$roles->fetchAll(\PDO::FETCH_COLUMN);
  if(!$data['portalRoles']){
   $auth->logout();
   throw new AuthException(403,'ورود اپلیکیشن فقط برای حساب ولی یا راننده مجاز است.','MOBILE_PORTAL_REQUIRED');
  }
  Response::json(['ok'=>true,'data'=>$data]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/sms/request'){
  header('Cache-Control: no-store, max-age=0');
  $b=Request::json();
  Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\SmsLogin::request((string)($b['username']??''))]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/sms/verify'){
  header('Cache-Control: no-store, max-age=0');
  $b=Request::json();
  $uid=\ServiceYar\Auth\SmsLogin::verify((string)($b['username']??''),(string)($b['code']??''));
  Response::json(['ok'=>true,'data'=>$auth->loginTrustedUser($uid)]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/mobile/request'){
  header('Cache-Control: no-store, max-age=0');
  $b=Request::json();
  Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\SmsLogin::requestMobile((string)($b['mobile']??''))]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/mobile/verify'){
  header('Cache-Control: no-store, max-age=0');
  $b=Request::json();
  $uid=\ServiceYar\Auth\SmsLogin::verifyMobile((string)($b['mobile']??''),(string)($b['code']??''));
  Response::json(['ok'=>true,'data'=>$auth->loginTrustedUser($uid)]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/password-reset/request'){
  header('Cache-Control: no-store, max-age=0');
  $b=Request::json();
  Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\PasswordRecovery::request((string)($b['username']??''),(string)($b['channel']??''))]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/password-reset/confirm'){
  header('Cache-Control: no-store, max-age=0');
  $b=Request::json();
  Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\PasswordRecovery::confirm((string)($b['username']??''),(string)($b['channel']??''),(string)($b['code']??''),(string)($b['newPassword']??''),(string)($b['passwordConfirmation']??''))]);
 }
 if($method==='GET'&&$path==='/api/v1/auth/bale/status'){
  Response::json(['ok'=>true,'data'=>['enabled'=>\ServiceYar\Integrations\BaleBotService::ready()]]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/bale/request'){
  header('Cache-Control: no-store, max-age=0');header('X-ServiceYar-Auth-Flow: bale-otp-request');
  $b=Request::json();Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::requestLogin((string)($b['username']??''))]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/bale/verify'){
  $b=Request::json();$uid=\ServiceYar\Integrations\BaleBotService::verifyLogin((string)($b['username']??''),(string)($b['code']??''));
  Response::json(['ok'=>true,'data'=>$auth->loginTrustedUser($uid)]);
 }
 if($method==='POST'&&$path==='/api/v1/portal/auth/password'){
   header('Cache-Control: no-store, max-age=0');
   $b=Request::json();$mobile=strtr(trim((string)($b['username']??'')),
     ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
   if(!preg_match('/^09[0-9]{9}$/D',$mobile))
     throw new AuthException(401,'شماره همراه یا رمز عبور نامعتبر است.','INVALID_PORTAL_CREDENTIALS');
   $q=Connection::get()->prepare("SELECT u.id FROM users u
       JOIN portal_credentials c ON c.user_id=u.id AND c.password_set_at IS NOT NULL
       JOIN portal_memberships m ON m.user_id=u.id
       WHERE u.username=? AND u.mobile=? AND u.is_active=1 LIMIT 1");
   $q->execute([$mobile,$mobile]);
   if(!$q->fetchColumn())throw new AuthException(401,'شماره همراه یا رمز عبور نامعتبر است.','INVALID_PORTAL_CREDENTIALS');
   Response::json(['ok'=>true,'data'=>$auth->login($mobile,(string)($b['password']??''))]);
 }
 if($method==='POST'&&$path==='/api/v1/auth/login'){ \ServiceYar\Auth\LoginMethods::requireEnabled('password');$b=Request::json();Response::json(['ok'=>true,'data'=>$auth->login((string)($b['username']??''),(string)($b['password']??''))]); }
 if($method==='POST'&&$path==='/api/v1/auth/logout'){ $s=$auth->current();$auth->requireCsrf($s);if(!empty($s['impersonation']))Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\AdminImpersonation::stop($s)]);$auth->logout();Response::json(['ok'=>true,'data'=>['loggedOut'=>true]]); }
 if($method==='GET'&&$path==='/api/v1/auth/me'){ header('Cache-Control: private, no-store, max-age=0'); $s=$auth->current();$rs=Connection::get()->prepare('SELECT r.name FROM roles r JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=:u ORDER BY r.id');$rs->execute(['u'=>$s['id']]);Response::json(['ok'=>true,'data'=>['user'=>['id'=>$s['id'],'uuid'=>$s['uuid'],'username'=>$s['username'],'firstName'=>$s['firstName'],'lastName'=>$s['lastName']],'roles'=>$rs->fetchAll(\PDO::FETCH_COLUMN),'permissions'=>Authorization::permissions($s['id']),'agencies'=>AgencyService::sessionList($s['id']),'csrfToken'=>$s['csrfToken'],'impersonation'=>$s['impersonation']??null]]); }
 if($method==='GET'&&$path==='/api/v1/auth/csrf'){ $s=$auth->current();Response::json(['ok'=>true,'data'=>['csrfToken'=>$s['csrfToken']]]); }
 $s=$auth->current(); $aid=null;
 if($method==='GET'&&$path==='/api/v1/mobile/driver/services'){
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::driverServices((int)$s['id'])]);
 }
 if(preg_match('#^/api/v1/mobile/driver/services/(\d+)/(start|stop|location)$#D',$path,$mobileService)){
  $serviceId=(int)$mobileService[1];$action=$mobileService[2];
  if($action==='start'&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::start((int)$s['id'],$serviceId)]);}
  if($action==='stop'&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::stop((int)$s['id'],$serviceId)]);}
  if($action==='location'&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::recordLocation((int)$s['id'],$serviceId,Request::json())]);}
 }
 if(preg_match('#^/api/v1/mobile/driver/services/(\d+)/students/(\d+)/pickup-location$#D',$path,$mobileDriverStudent)&&$method==='GET'){
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::driverPickupLocation((int)$s['id'],(int)$mobileDriverStudent[1],(int)$mobileDriverStudent[2])]);
 }
 if(preg_match('#^/api/v1/mobile/parent/([0-9]+)/students/([0-9]+)/pickup-location$#D',$path,$mobileParent)){
  $agencyId=(int)$mobileParent[1];$studentId=(int)$mobileParent[2];
  if($method==='GET'){header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::parentLocation((int)$s['id'],$agencyId,$studentId)]);}
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::savePickupLocation((int)$s['id'],$agencyId,$studentId,Request::json())]);}
  if($method==='DELETE'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::revokePickupLocation((int)$s['id'],$agencyId,$studentId)]);}
 }
 if(preg_match('#^/api/v1/mobile/parent/([0-9]+)/students/([0-9]+)/device-token$#D',$path,$mobileDevice)){
  $agencyId=(int)$mobileDevice[1];$studentId=(int)$mobileDevice[2];
  if($method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::registerParentDevice((int)$s['id'],$agencyId,$studentId,Request::json())]);}
  if($method==='DELETE'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MobileTrackingService::revokeParentDevice((int)$s['id'],$agencyId,$studentId,Request::json())]);}
 }
 // Portal impersonation is observation-only across the *entire* API, including
 // generic /auth/profile, photo, payment, password and accounting endpoints.
 // Existing staff impersonation continues to use its normal authorized scope.
 if(!empty($s['impersonation'])&&!in_array($method,['GET','HEAD','OPTIONS'],true)
    &&$path!=='/api/v1/admin/impersonation/stop'){
   $rq=Connection::get()->prepare('SELECT r.name FROM roles r
      JOIN user_roles ur ON ur.role_id=r.id WHERE ur.user_id=?');
   $rq->execute([(int)$s['id']]);$roles=$rq->fetchAll(\PDO::FETCH_COLUMN);
   if($roles&&!array_diff($roles,['parent_portal','driver_portal']))
     throw new AuthException(403,'ورود نیابتی والدین و رانندگان فقط برای مشاهده است؛ هیچ تغییری در اطلاعات، حساب یا امور مالی مجاز نیست.','IMPERSONATION_READ_ONLY');
 }

 // Separate, capability-scoped parent/driver portal. Party IDs are always
 // authorized against the authenticated Bale-verified membership server-side.
 if($path==='/api/v1/portal/memberships'&&$method==='GET'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::memberships((int)$s['id'])]);
 }
 if($path==='/api/v1/portal/password'&&$method==='POST'){
   $auth->requireCsrf($s);
   if(!empty($s['impersonation']))throw new AuthException(403,'تعیین یا تغییر رمز در حالت ورود نیابتی مجاز نیست.','IMPERSONATION_READ_ONLY');
   $b=Request::json();
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::setPassword(
     (int)$s['id'],(string)($b['password']??''),(string)($b['confirm']??''),(string)($b['currentPassword']??''))]);
 }
 if(preg_match('#^/api/v1/portal/(parent|driver)/([0-9]+)/([0-9]+)$#D',$path,$portal)){
   $type=(string)$portal[1];$company=(int)$portal[2];$person=(int)$portal[3];
   header('Cache-Control: private, no-store');
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::dashboard(
     (int)$s['id'],$type,$company,$person)]);
   if($method==='PATCH'){
     $auth->requireCsrf($s);
     if(!empty($s['impersonation']))throw new AuthException(403,'ویرایش اطلاعات شخصی در حالت ورود نیابتی مجاز نیست.','IMPERSONATION_READ_ONLY');
     Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::updateProfile(
       (int)$s['id'],$type,$company,$person,Request::json())]);
   }
 }
 if(preg_match('#^/api/v1/portal/driver/([0-9]+)/([0-9]+)/vehicle-request$#D',$path,$portal)
     &&$method==='POST'){
   $auth->requireCsrf($s);
   if(!empty($s['impersonation']))throw new AuthException(403,'ثبت درخواست خودرو در حالت ورود نیابتی مجاز نیست.','IMPERSONATION_READ_ONLY');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::requestVehicleChange(
      (int)$s['id'],(int)$portal[1],(int)$portal[2],Request::json())]);
 }

 if(preg_match('#^/api/v1/portal/driver/([0-9]+)/([0-9]+)/representative-schools$#D',$path,$rep)&&$method==='GET'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolRepresentatives::portalSchools((int)$s['id'],(int)$rep[1],(int)$rep[2])]);
 }
 if(preg_match('#^/api/v1/portal/driver/([0-9]+)/([0-9]+)/debtors$#D',$path,$rep)&&$method==='GET'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolRepresentatives::report((int)$s['id'],(int)$rep[1],(int)$rep[2],$_GET)]);
 }

 if(preg_match('#^/api/v1/portal/representative/([0-9]+)/([0-9]+)$#D',$path,$rep)&&$method==='GET'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StandaloneRepresentatives::dashboard((int)$s['id'],(int)$rep[1],(int)$rep[2])]);
 }
 if(preg_match('#^/api/v1/portal/representative/([0-9]+)/([0-9]+)/schools$#D',$path,$rep)&&$method==='GET'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StandaloneRepresentatives::schools((int)$s['id'],(int)$rep[1],(int)$rep[2])]);
 }
 if(preg_match('#^/api/v1/portal/representative/([0-9]+)/([0-9]+)/debtors$#D',$path,$rep)&&$method==='GET'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StandaloneRepresentatives::report((int)$s['id'],(int)$rep[1],(int)$rep[2],$_GET)]);
 }
 if($path==='/api/v1/admin/impersonation/representative-schools'&&$method==='GET'){
   header('Cache-Control: private, no-store');
   $aid=filter_var($_GET['agencyId']??null,FILTER_VALIDATE_INT);
   $did=filter_var($_GET['driverId']??null,FILTER_VALIDATE_INT);
   if(!$aid||!$did)throw new AuthException(422,'راننده یا شرکت معتبر نیست.','VALIDATION_ERROR');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolRepresentatives::adminSchools((int)$s['id'],(int)$aid,(int)$did)]);
 }
 if($path==='/api/v1/admin/impersonation/representative-debtors'&&$method==='GET'){
   header('Cache-Control: private, no-store');
   $aid=filter_var($_GET['agencyId']??null,FILTER_VALIDATE_INT);
   $did=filter_var($_GET['driverId']??null,FILTER_VALIDATE_INT);
   if(!$aid||!$did)throw new AuthException(422,'راننده یا شرکت معتبر نیست.','VALIDATION_ERROR');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolRepresentatives::adminReport((int)$s['id'],(int)$aid,(int)$did,$_GET)]);
 }
 if($path==='/api/v1/admin/impersonation/driver-profile'&&$method==='PATCH'){
   $auth->requireCsrf($s);
   $aid=filter_var($_GET['agencyId']??null,FILTER_VALIDATE_INT);
   $did=filter_var($_GET['driverId']??null,FILTER_VALIDATE_INT);
   if(!$aid||!$did)throw new AuthException(422,'شرکت یا راننده نامعتبر است.','VALIDATION_ERROR');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::adminUpdateDriverProfile(
     (int)$s['id'],(int)$aid,(int)$did,Request::json())]);
 }
 if($path==='/api/v1/admin/impersonation/driver-vehicle'&&$method==='PATCH'){
   $auth->requireCsrf($s);
   $aid=filter_var($_GET['agencyId']??null,FILTER_VALIDATE_INT);
   $did=filter_var($_GET['driverId']??null,FILTER_VALIDATE_INT);
   if(!$aid||!$did)throw new AuthException(422,'شرکت یا راننده نامعتبر است.','VALIDATION_ERROR');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::adminUpdateDriverVehicle(
     (int)$s['id'],(int)$aid,(int)$did,Request::json())]);
 }
 if($path==='/api/v1/admin/impersonation/driver-portrait'||
    preg_match('#^/api/v1/portal/driver/([0-9]+)/([0-9]+)/portrait$#D',$path,$dp)){
   $admin=$path==='/api/v1/admin/impersonation/driver-portrait';
   $aid=$admin?filter_var($_GET['agencyId']??null,FILTER_VALIDATE_INT):(int)$dp[1];
   $did=$admin?filter_var($_GET['driverId']??null,FILTER_VALIDATE_INT):(int)$dp[2];
   if(!$aid||!$did)throw new AuthException(422,'شرکت یا راننده نامعتبر است.','VALIDATION_ERROR');
   if($method==='GET'&&isset($_GET['info'])){
     header('Cache-Control: private, no-store');
     Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\DriverPortraits::info((int)$s['id'],(int)$aid,(int)$did,$admin)]);
   }
   if($method==='GET')\ServiceYar\Domain\DriverPortraits::stream((int)$s['id'],(int)$aid,(int)$did,$admin);
   if($method==='POST'){
     $auth->requireCsrf($s);
     Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\DriverPortraits::upload(
       (int)$s['id'],(int)$aid,(int)$did,$admin,$_FILES['photo']??[])]);
   }
 }
 if($path==='/api/v1/admin/impersonation/parent-preview'&&$method==='GET'){
   header('Cache-Control: private, no-store');
   $agencyId=filter_var($_GET['agencyId']??null,FILTER_VALIDATE_INT);
   $studentId=filter_var($_GET['studentId']??null,FILTER_VALIDATE_INT);
   $guardianId=filter_var($_GET['guardianId']??null,FILTER_VALIDATE_INT);
   if(!$agencyId||!$studentId||!$guardianId)throw new AuthException(422,'شرکت، ولی یا دانش‌آموز معتبر نیست.','VALIDATION_ERROR');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::adminParentPreview((int)$s['id'],(int)$agencyId,(int)$studentId,(int)$guardianId)]);
 }
 if($path==='/api/v1/admin/impersonation/driver-preview'&&$method==='GET'){
   header('Cache-Control: private, no-store');
   $agencyId=filter_var($_GET['agencyId']??null,FILTER_VALIDATE_INT);
   $driverId=filter_var($_GET['driverId']??null,FILTER_VALIDATE_INT);
   if(!$agencyId||!$driverId)throw new AuthException(422,'شرکت یا راننده معتبر نیست.','VALIDATION_ERROR');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalService::adminDriverPreview((int)$s['id'],(int)$agencyId,(int)$driverId)]);
 }
 if($path==='/api/v1/admin/impersonation/users'&&$method==='GET'){
  $agencyId=filter_var($_GET['agencyId']??null,FILTER_VALIDATE_INT);
  if(!$agencyId)throw new AuthException(422,'شرکت انتخاب‌شده معتبر نیست.','INVALID_AGENCY');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\AdminImpersonation::users((int)$s['id'],(int)$agencyId,(string)($_GET['panelType']??'all'))]);
 }
 if($path==='/api/v1/admin/impersonation/start'&&$method==='POST'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\AdminImpersonation::start($s,Request::json())]);
 }
 if($path==='/api/v1/admin/impersonation/stop'&&$method==='POST'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\AdminImpersonation::stop($s)]);
 }

 if($path==='/api/v1/bale/link'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::status((int)$s['id'])]);
  if($method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::startLink((int)$s['id'])]);}
  if($method==='DELETE'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::unlink((int)$s['id'])]);}
 }
 if($method==='POST'&&$path==='/api/v1/bale/message'){
  $auth->requireCsrf($s);$b=Request::json();
  Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::sendToUser((int)$s['id'],(int)($b['recipientId']??0),(string)($b['text']??''))]);
 }
 // Private profile portraits; self-service and scoped manager access share the same storage.
 if(preg_match('#^/api/v1/(?:auth/profile/photo|users/([0-9]+)/photo|admin/users/([0-9]+)/photo)$#',$path,$photo)){
  $target=isset($photo[2])&&$photo[2]!==''?(int)$photo[2]:(isset($photo[1])&&$photo[1]!==''?(int)$photo[1]:(int)$s['id']);
  $agency=$target===(int)$s['id']||Authorization::isSuperAdmin((int)$s['id'])?0:agencyId($s);
  if($method==='GET')\ServiceYar\Users\UserPhotos::stream((int)$s['id'],$agency,$target);
  if($method==='POST'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Users\UserPhotos::upload((int)$s['id'],$agency,$target,$_FILES['photo']??[])]);
  }
  if($method==='DELETE'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Users\UserPhotos::remove((int)$s['id'],$agency,$target)]);
  }
 }
 if($method==='GET'&&$path==='/api/v1/auth/profile'){
  Response::json(['ok'=>true,'data'=>UserService::profile((int)$s['id'])]);
 }
 // Agency-scoped school photo endpoint: no public listing or direct object-store URL.
 if(preg_match('#^/api/v1/schools/(\\d+)/photo$#',$path,$photoMatch)){
  $s=$auth->current();$photoAgency=agencyId($s);$schoolId=(int)$photoMatch[1];
  if($method==='GET')\ServiceYar\Domain\SchoolPhotos::stream($s['id'],$photoAgency,$schoolId);
  if($method==='POST'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolPhotos::upload($s['id'],$photoAgency,$schoolId,$_FILES)]);
  }
 }


 if($method==='GET'&&$path==='/api/v1/agencies')Response::json(['ok'=>true,'data'=>AgencyService::list($s['id'])]);
 if($method==='POST'&&$path==='/api/v1/agencies'){ $auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>AgencyService::create($s['id'],Request::json())],201); }
 if(preg_match('#^/api/v1/agencies/(\d+)$#',$path,$m)){ $id=(int)$m[1];if($method==='PUT'||$method==='PATCH'){ $auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>AgencyService::update($s['id'],$id,Request::json())]);} }
 if(preg_match('#^/api/v1/agencies/(\d+)/users$#',$path,$m)){ $id=(int)$m[1];if($method==='GET')Response::json(['ok'=>true,'data'=>AgencyService::users($s['id'],$id)]);if($method==='PUT'){ $auth->requireCsrf($s);$b=Request::json();Response::json(['ok'=>true,'data'=>AgencyService::assignUsers($s['id'],$id,is_array($b['userIds']??null)?$b['userIds']:[])]);} }
 if(preg_match('#^/api/v1/agencies/(\d+)$#',$path,$m)&&$method==='DELETE'){ $auth->requireCsrf($s);AgencyService::deactivate($s['id'],(int)$m[1]);Response::json(['ok'=>true,'data'=>['deactivated'=>true]]);}

 if($method==='POST'&&preg_match('#^/api/v1/admin/agencies/(\\d+)/activate$#',$path,$m)){
  $auth->requireCsrf($s);
  AgencyService::activate($s['id'],(int)$m[1]);
  Response::json(['ok'=>true,'data'=>['activated'=>true]]);
 }
 if($method==='GET'&&$path==='/api/v1/admin/agencies/export.xlsx'){
  ExportService::companies($s['id'],$_GET);
 }
 if($method==='GET'&&$path==='/api/v1/admin/overview'){
  if(!Authorization::isSuperAdmin($s['id'])) throw new AuthException(403,'این بخش فقط برای مدیر کل سامانه است.','SUPER_ADMIN_REQUIRED');
  $pdo=Connection::get();$counts=[];
  foreach(['agencies','users','schools','students','drivers','vehicles','services'] as $table){$counts[$table]=(int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}
  $roles=$pdo->query('SELECT r.id,r.name,r.title,COUNT(DISTINCT ur.user_id) user_count,COUNT(DISTINCT rp.permission_id) permission_count FROM roles r LEFT JOIN user_roles ur ON ur.role_id=r.id LEFT JOIN role_permissions rp ON rp.role_id=r.id GROUP BY r.id,r.name,r.title ORDER BY r.id')->fetchAll();
  $permissions=$pdo->query('SELECT id,name,title FROM permissions ORDER BY name')->fetchAll();
  $users=$pdo->query('SELECT u.id,u.username,u.first_name,u.last_name,u.is_active,u.last_login_at,GROUP_CONCAT(DISTINCT r.title ORDER BY r.id SEPARATOR ", ") roles,GROUP_CONCAT(DISTINCT a.name ORDER BY a.name SEPARATOR ", ") agencies FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id LEFT JOIN agency_users au ON au.user_id=u.id LEFT JOIN agencies a ON a.id=au.agency_id GROUP BY u.id ORDER BY u.id DESC LIMIT 100')->fetchAll();
  Response::json(['ok'=>true,'data'=>['counts'=>$counts,'roles'=>$roles,'permissions'=>$permissions,'agencies'=>AgencyService::list($s['id']),'users'=>$users]]);
 }
 if($method==='PUT'&&$path==='/api/v1/auth/profile'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>UserService::updateOwnProfile($s['id'],Request::json())]);}
 if($method==='POST'&&$path==='/api/v1/auth/password'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>UserService::changePassword($s['id'],0,$s['id'],Request::json())]);}
 if(preg_match('#^/api/v1/admin/users(?:/(\d+)(?:/(password))?)?$#',$path,$m)){
  if(!Authorization::isSuperAdmin($s['id']))throw new AuthException(403,'فقط مدیر کل مجاز است.','FORBIDDEN');
  if($method==='GET')Response::json(['ok'=>true,'data'=>empty($m[1])?UserService::list($s['id'],0):UserService::find($s['id'],0,(int)$m[1])]);
  $auth->requireCsrf($s);if(($m[2]??'')==='password'&&$method==='POST')Response::json(['ok'=>true,'data'=>UserService::changePassword($s['id'],0,(int)$m[1],Request::json())]);
  if($method==='PUT'&&!empty($m[1]))Response::json(['ok'=>true,'data'=>UserService::save($s['id'],0,Request::json(),(int)$m[1])]);
  if($method==='DELETE'&&!empty($m[1])&&empty($m[2]))Response::json(['ok'=>true,'data'=>UserService::delete($s['id'],(int)$m[1])]);
 }
 // Global reprice must not require a selected company: super-admin has no agency context.
 if($path==='/api/v1/admin/taxi-tariffs/reprice-all'){
  if(!Authorization::isSuperAdmin($s['id']))throw new AuthException(403,'فقط مدیر کل مجاز است.','SUPER_ADMIN_REQUIRED');
  if($method==='GET'||$method==='POST'){
   if($method==='POST'){
    $auth->requireCsrf($s);$body=Request::json();
    if(($body['confirm']??null)!=='REPRICE_ALL_AGENCIES')throw new AuthException(422,'تأیید اصلاح گروهی کل سامانه الزامی است.','CONFIRMATION_REQUIRED');
   }
   $companies=Connection::get()->query('SELECT id,name FROM agencies ORDER BY name,id')->fetchAll(\PDO::FETCH_ASSOC);
   $reports=[];$summary=['agencies'=>count($companies),'services'=>0,'missingCodes'=>0,'codesFilled'=>0,'recalculated'=>0,'servicesToChange'=>0,'servicesAmountToChange'=>0,'servicesSourceOnlyToChange'=>0,'servicesAlreadyCurrent'=>0,'servicesVerified'=>0,'serviceAmountsChanged'=>0,'serviceSourcesOnly'=>0,'studentsToChange'=>0,'studentsUpdated'=>0,'studentAmountsChanged'=>0,'studentSourcesOnly'=>0,'studentsUnchanged'=>0,'invoicesSynced'=>0,'skipped'=>0,'blocked'=>0];
   foreach($companies as $company){
    $companyId=(int)$company['id'];$companyName=trim((string)$company['name']);
    if($companyName==='')$companyName='شرکت بدون نام';
    try{
     $report=\ServiceYar\Domain\LegacyServiceTariffMigration::run($s['id'],$companyId,$method==='POST');
     $report['agencyName']=$companyName;
     $reports[]=$report;$summary['services']+=(int)($report['servicesChecked']??0);
     $summary['missingCodes']+=(int)($report['servicesWithoutCode']??0);
     $summary['codesFilled']+=(int)($report['codesFilled']??0);
     $summary['recalculated']+=(int)($report['servicesUpdated']??0);
     $summary['servicesToChange']+=(int)($report['servicesToChange']??0);
     $summary['servicesAmountToChange']+=(int)($report['servicesAmountToChange']??0);
     $summary['servicesSourceOnlyToChange']+=(int)($report['servicesSourceOnlyToChange']??0);
     $summary['serviceAmountsChanged']+=(int)($report['serviceAmountsChanged']??0);
     $summary['serviceSourcesOnly']+=(int)($report['serviceSourcesOnly']??0);
     $summary['studentAmountsChanged']+=(int)($report['studentAmountsChanged']??0);
     $summary['studentSourcesOnly']+=(int)($report['studentSourcesOnly']??0);
     $summary['servicesAlreadyCurrent']+=(int)($report['servicesAlreadyCurrent']??0);
     $summary['servicesVerified']+=(int)($report['servicesVerified']??0);
     $summary['studentsToChange']+=(int)($report['studentsToChange']??0);
     $summary['studentsUnchanged']+=(int)($report['studentsUnchanged']??0);
     $summary['studentsUpdated']+=(int)($report['studentsUpdated']??0);
     $summary['invoicesSynced']+=(int)($report['invoicesSynced']??0);
     $summary['skipped']+=(int)($report['servicesSkipped']??0);
     if(!empty($report['errors']))$summary['blocked']++;
    }catch(\Throwable $error){
     $reports[]=['agencyId'=>$companyId,'agencyName'=>$companyName,'error'=>$error->getMessage()];
     $summary['blocked']++;
    }
   }
   Response::json(['ok'=>true,'data'=>['summary'=>$summary,'agencies'=>$reports]]);
  }
 }
 // Organization-wide taxi tariff editor does not depend on an agency selection.
 if($path==='/api/v1/admin/taxi-tariffs'){
  if($method==='GET'){
   $district=(int)($_GET['district']??1);$class=(string)($_GET['vehicleClass']??'economy');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\TaxiOrganizationTariffs::editor($s['id'],$district,$class)]);
  }
  if($method==='PUT'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\TaxiOrganizationTariffs::save($s['id'],Request::json())]);
  }
 }
 // Global contract templates must be handled before company scope resolution.
 if(preg_match('#^/api/v1/contract-templates/(parent|driver)$#',$path,$match)){
  $kind=$match[1];
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::templateEditor($s['id'],$kind)]);
  if($method==='POST'&&isset($_GET['preview'])){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::previewTemplate($s['id'],$kind,Request::json())]);
  }
  if($method==='POST'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::publishTemplate($s['id'],$kind,Request::json())],201);
  }
 }
 if($method==='GET'&&in_array($path,['/api/v1/reports/organization/options','/api/v1/reports/organization','/api/v1/reports/organization/drill','/api/v1/reports/organization/export'],true)){
  header('Cache-Control: private, no-store');
  if($path==='/api/v1/reports/organization/export')\ServiceYar\Reports\OrganizationReport::export($s,$_GET);
  $data=match($path){
   '/api/v1/reports/organization/options'=>\ServiceYar\Reports\OrganizationReport::options($s),
   '/api/v1/reports/organization/drill'=>\ServiceYar\Reports\OrganizationReport::drill($s,$_GET),
   default=>\ServiceYar\Reports\OrganizationReport::build($s,$_GET)
  };
  Response::json(['ok'=>true,'data'=>$data]);
 }
 $aid=agencyId($s);
 // Activate consented, future-dated vehicle rates on the first authorized
 // company request after their effective date; never alter posted invoices.
 \ServiceYar\Domain\VehicleClassRateApplication::applyDue($aid);
 if(preg_match('#^/api/v1/users/(\d+)/(password)$#',$path,$m)&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>UserService::changePassword($s['id'],$aid,(int)$m[1],Request::json())]);}
 if($method==='POST'&&$path==='/api/v1/operations/financial-preview'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>FinancialRules::preview($s['id'],$aid,Request::json())]);}
 if($method==='GET'&&$path==='/api/v1/reports/school-workbook.xlsx')ExportService::schoolWorkbook($s['id'],$aid,(string)($_GET['period']??'Mehr'));
 if($method==='GET'&&$path==='/api/v1/operations/service-changes/calendar-policy'){
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceCalendarPolicy::read(
   (int)$s['id'],$aid,$_GET)]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/service-changes/calendar-policy'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceCalendarPolicy::save(
   (int)$s['id'],$aid,Request::json())]);
 }
 if($method==='GET'&&$path==='/api/v1/operations/service-changes/types'){
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceChangeCenter::types()]);
 }
 if($method==='GET'&&$path==='/api/v1/operations/service-changes/history'){
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceChangeCenter::history(
   (int)$s['id'],$aid,(int)($_GET['serviceId']??0))]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/service-changes/process-due'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceChangeCenter::processDue((int)$s['id'],$aid)]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/service-changes/preview'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/service-changes/apply'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceChangeCenter::apply((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/service-changes/batch-transfer/preview'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceBatchTransfer::preview(
   (int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/service-changes/batch-transfer/apply'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceBatchTransfer::apply(
   (int)$s['id'],$aid,Request::json())]);
 }
 if($method==='GET'&&$path==='/api/v1/operations/service-changes/adjustments'){
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceChangeCenter::adjustmentHistory(
   (int)$s['id'],$aid,(int)($_GET['studentId']??0))]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/service-changes/adjustments/propose'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceChangeCenter::proposeAdjustment(
   (int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/operations/service-changes/adjustments/(\d+)/(approve|reject)$#D',$path,$m)){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceChangeCenter::decideAdjustment(
   (int)$s['id'],$aid,(int)$m[1],$m[2]==='approve'?'approved':'rejected')]);
 }
 if($method==='GET'&&$path==='/api/v1/operations/service-finance')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ServiceFinanceReport::report($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/reports/service-finance.xlsx')ExportService::serviceFinance($s['id'],$aid,$_GET);
 if($path==='/api/v1/representatives/standalone'&&$method==='POST'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StandaloneRepresentatives::create((int)$s['id'],$aid,Request::json())],201);
 }
 if($path==='/api/v1/representatives/standalone'&&$method==='PUT'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StandaloneRepresentatives::save((int)$s['id'],$aid,Request::json())]);
 }
 if($path==='/api/v1/representatives'){
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolRepresentatives::manageList((int)$s['id'],$aid)]);
   if($method==='POST'){
     $auth->requireCsrf($s);
     Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolRepresentatives::save((int)$s['id'],$aid,Request::json())]);
   }
 }
 if($method==='POST'&&$path==='/api/v1/operations/financial-reconciliation/link'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FinancialReconciliation::linkBatch($s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/ledger-academic-year-allocation/preview'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\LedgerAcademicYearAttribution::preview($s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/ledger-academic-year-allocation/apply'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\LedgerAcademicYearAttribution::applySchoolReceipts($s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/ledger-academic-year-allocation/preview-all'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\LedgerAcademicYearAttribution::previewAll($s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/ledger-academic-year-allocation/apply-all'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\LedgerAcademicYearAttribution::applyAll($s['id'],$aid,Request::json())]);
 }
 if($method==='GET'&&$path==='/api/v1/operations/financial-reconciliation')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FinancialReconciliation::report($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/operations/debtors')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentDebtors::report($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/operations/school-debtors/options'){header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolDebtorsReport::options($s['id'],$aid,$_GET)]);}
 if($method==='GET'&&$path==='/api/v1/operations/school-debtors'){header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolDebtorsReport::report($s['id'],$aid,$_GET)]);}
 if($method==='GET'&&$path==='/api/v1/operations/school-debtors/summary/options'){header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolDebtorsReport::summaryOptions($s['id'],$aid)]);}
 if($method==='GET'&&$path==='/api/v1/operations/school-debtors/summary'){header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolDebtorsReport::summary($s['id'],$aid,$_GET)]);}
 if($method==='GET'&&$path==='/api/v1/operations/dashboard/details')Response::json(['ok'=>true,'data'=>OperationsService::dashboardDetails($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/reports/financial-reconciliation.xlsx'){
  Authorization::requirePermission($s['id'],'reports.view');
  $report=\ServiceYar\Domain\FinancialReconciliation::report($s['id'],$aid,$_GET);
  require_once __DIR__.'/../src/Vendor/SimpleXLSXGen.php';
  $rows=[['شناسه دانش‌آموز','نام دانش‌آموز','مدرسه','تعرفه ماهانه (ریال)','مدت استاندارد','برآورد سالانه (ریال)','فاکتورهای نیازمند تطبیق (ریال)','اختلاف (ریال)','علت مغایرت','شناسه قراردادها','شناسه فاکتورها']];
  foreach($report['items'] as $row){
   $safe=static fn($v)=>'<raw>'.htmlspecialchars((string)$v,ENT_XML1|ENT_QUOTES,'UTF-8').'</raw>';
   $rows[]=[(int)$row['student_id'],$safe($row['student']),$safe($row['school']),$row['monthly_fee'],$row['annual_months'],$row['expected'],$row['invoice_total'],$row['difference'],$safe(implode('؛ ',$row['issues'])),$safe(implode('، ',array_column($row['contracts'],'id'))),$safe(implode('، ',array_column($row['invoices'],'id')))];
  }
  header('Cache-Control: private, no-store');
  (new \Shuchkin\SimpleXLSXGen())->setDefaultFont('Vazirmatn')->rightToLeft()->addSheet($rows,'مغایرت‌های مالی')->freezePanes('A2')->downloadAs('financial-reconciliation.xlsx');exit;
 }
 if($method==='GET'&&$path==='/api/v1/reports/debtors.xlsx')\ServiceYar\Reports\StudentDebtorsWorkbook::download($s['id'],$aid,$_GET,($_GET['scope']??'')==='all');
 if($method==='GET'&&$path==='/api/v1/reports/school-debtors.json'){
  Authorization::requirePermission($s['id'],'reports.view');
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolDebtorsReport::report($s['id'],$aid,$_GET,true)]);
 }
 if($method==='GET'&&$path==='/api/v1/reports/school-debtors.xlsx')\ServiceYar\Reports\SchoolDebtorsWorkbook::download($s['id'],$aid,$_GET);
 if($method==='GET'&&$path==='/api/v1/reports/school-debtors-summary.json'){
  Authorization::requirePermission($s['id'],'reports.view');
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolDebtorsReport::summary($s['id'],$aid,$_GET,true)]);
 }
 if($method==='GET'&&$path==='/api/v1/reports/school-debtors-summary.xlsx')\ServiceYar\Reports\SchoolDebtorsSummaryWorkbook::download($s['id'],$aid,$_GET);
 if($method==='GET'&&preg_match('#^/api/v1/students/(\d+)/service-finance$#',$path,$m))Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ServiceFinanceReport::report($s['id'],$aid,$_GET,(int)$m[1])]);
 if($method==='GET'&&$path==='/api/v1/operations/school-statement/rules'){Authorization::requirePermission($s['id'],'finance.view');Response::json(['ok'=>true,'data'=>json_decode(file_get_contents(__DIR__.'/../src/Domain/school-statement-template-1405.json'),true,512,JSON_THROW_ON_ERROR)]);}
 if($method==='GET'&&$path==='/api/v1/reports/school-statements/progress'){Authorization::requirePermission($s['id'],'finance.view');header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>\ServiceYar\Reports\StatementExportProgress::read($s['id'],$aid,(string)($_GET['token']??''))]);}
 if($method==='GET'&&preg_match('#^/api/v1/reports/school-statements/(\\d+)\\.xlsx$#',$path,$statementExport))\ServiceYar\Reports\MonthlyStatementWorkbook::download($s['id'],$aid,(int)$statementExport[1]);
 if($method==='GET'&&$path==='/api/v1/operations/school-statements')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MonthlyStatements::list($s['id'],$aid,($_GET['includeDeleted']??'')==='1')]);
 if($method==='POST'&&$path==='/api/v1/operations/school-statements/preview'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MonthlyStatements::preview($s['id'],$aid,Request::json())]);}
 if($method==='POST'&&$path==='/api/v1/reports/school-statements/preview.xlsx'){$auth->requireCsrf($s);\ServiceYar\Reports\MonthlyStatementWorkbook::downloadPreview($s['id'],$aid,Request::json());}
 if($method==='POST'&&$path==='/api/v1/operations/school-statements'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MonthlyStatements::finalize($s['id'],$aid,Request::json())],201);}
 if(preg_match('#^/api/v1/operations/school-statements/(\\d+)(?:/(delete|restore))?$#',$path,$sm)){
  if($method==='GET'&&empty($sm[2]))Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MonthlyStatements::get($s['id'],$aid,(int)$sm[1])]);
  if($method==='POST'&&in_array($sm[2]??'',['delete','restore'],true)){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MonthlyStatements::changeStatus($s['id'],$aid,(int)$sm[1],$sm[2]==='restore')]);}
 }
 if($method==='GET'&&$path==='/api/v1/operations/imported-school-statement')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceStatement::importedReport($s['id'],$aid,(string)($_GET['period']??'Mehr'),isset($_GET['from'])?(string)$_GET['from']:null,isset($_GET['to'])?(string)$_GET['to']:null)]);
 if($method==='POST'&&$path==='/api/v1/operations/school-statement/preview'){$auth->requireCsrf($s);Authorization::requirePermission($s['id'],'finance.view');$b=Request::json();$days=filter_var($b['serviceDays']??null,FILTER_VALIDATE_INT);if($days===false||!is_bool($b['certificate']??true)||!is_bool($b['insured']??true))throw new AuthException(422,'پارامترهای صورت‌وضعیت معتبر نیست.','VALIDATION_ERROR');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolServiceStatement::fromWorkbookRate((string)($b['baseFee']??''),$days,$b['certificate']??true,$b['insured']??true)]);}
 if(preg_match('#^/api/v1/accounting/journal/(\d+)(?:/(approve))?$#',$path,$m)){
  if($method==='GET'&&empty($m[2]))Response::json(['ok'=>true,'data'=>AccountingJournal::get($s['id'],$aid,(int)$m[1])]);
  if($method==='PUT'&&empty($m[2])){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>AccountingJournal::save($s['id'],$aid,Request::json(),(int)$m[1])]);}
  if($method==='POST'&&($m[2]??'')==='approve'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>AccountingJournal::approve($s['id'],$aid,(int)$m[1])]);}
 }
 if($method==='GET'&&$path==='/api/v1/accounting/statement')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\AccountStatement::report($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/accounting/statement/export')ExportService::accountStatement($s['id'],$aid,$_GET);
 if($path==='/api/v1/accounting/cheques'&&$method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ChequeReceipts::list($s['id'],$aid,$_GET)]);
 if($path==='/api/v1/accounting/cheques'&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ChequeReceipts::save($s['id'],$aid,Request::json())],201);}
 if(preg_match('#^/api/v1/accounting/cheques/(\d+)(?:/(transition))?$#',$path,$m)){
  if($method==='GET'&&empty($m[2]))Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ChequeReceipts::get($s['id'],$aid,(int)$m[1])]);
  if($method==='PUT'&&empty($m[2])){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ChequeReceipts::save($s['id'],$aid,Request::json(),(int)$m[1])]);}
  if($method==='POST'&&($m[2]??'')==='transition'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ChequeReceipts::transition($s['id'],$aid,(int)$m[1],Request::json())]);}
 }
 if($method==='GET'&&$path==='/api/v1/accounting/defaults')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FinancialAccounts::get($s['id'],$aid)]);
 if($method==='PUT'&&$path==='/api/v1/accounting/defaults'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FinancialAccounts::save($s['id'],$aid,Request::json())]);}
 if($method==='POST'&&$path==='/api/v1/accounting/quick'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>AccountingJournal::quick($s['id'],$aid,Request::json())],201);}
 if($method==='POST'&&$path==='/api/v1/accounting/journal'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>AccountingJournal::save($s['id'],$aid,Request::json())],201);}
 if($method==='POST'&&preg_match('#^/api/v1/accounting/post/(ledger|payments|driver-payments)/(\d+)$#',$path,$m)){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FinancialPosting::post($s['id'],$aid,$m[1],(int)$m[2],Request::json())]);}
 if($method==='POST'&&$path==='/api/v1/operations/school-statement/preview'){$auth->requireCsrf($s);Authorization::requireAgencyAccess($s['id'],$aid);Authorization::requirePermission($s['id'],'finance.view');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolStatement::calculate(Request::json())]);}
 if($method==='GET'&&$path==='/api/v1/operations/taxi-tariffs'){
  Authorization::requireAgencyAccess($s['id'],$aid);
  Authorization::requirePermission($s['id'],'settings.view');
  $district=filter_var($_GET['district']??null,FILTER_VALIDATE_INT);
  $class=(string)($_GET['vehicleClass']??'');
  if(!$district||$district<1||$district>8||!in_array($class,['1','2','3'],true))throw new AuthException(422,'ناحیه یا کلاس خودرو نامعتبر است.','INVALID_TAXI_TARIFF');
  $rates=\ServiceYar\Domain\TaxiOrganizationTariffs::rates(Connection::get(),$district,\ServiceYar\Domain\TaxiOrganizationTariffs::CLASSES[$class]);
  ksort($rates);
  $rows=[];foreach($rates as $km=>$rate){
   // The public rate table must show the same district-adjusted driver
   // remuneration that the quote API returns; manual overrides are final.
   $base=(int)$rate['driverMonthly'];
   $traffic=\ServiceYar\Domain\TaxiOrganizationTariffs::TRAFFIC[$district];
   $driver=!empty($rate['overridden'])?$base:(int)round($base*(1+$traffic));
   $rows[]=['distanceKm'=>(int)$km,'driverMonthly'=>$driver,
     'driverBeforeTraffic'=>$base,
     'parentMonthly'=>(int)$rate['parentMonthly'],
     'overridden'=>(bool)($rate['overridden']??false)];
  }
  Response::json(['ok'=>true,'data'=>['district'=>$district,'vehicleClass'=>$class,'rows'=>$rows]]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/tariffs/quote'){
  $auth->requireCsrf($s);
  Authorization::requirePermission($s['id'],'students.view');
  Authorization::requireAgencyAccess($s['id'],$aid);
  $b=Request::json();$pdo=Connection::get();
  if(isset($b['studentId'])){
   $student=DomainService::get($s['id'],$aid,'students',(int)$b['studentId']);
   if(isset($b['driverId'])){
    $driverId=filter_var($b['driverId'],FILTER_VALIDATE_INT);
    if(!$driverId||$driverId<1)throw new AuthException(422,'راننده انتخاب‌شده نامعتبر است.','INVALID_DRIVER');
    $v=$pdo->prepare("SELECT v.tariff_vehicle_class FROM drivers d JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id AND v.is_active=1 WHERE d.id=? AND d.agency_id=? AND d.is_active=1");
    $v->execute([$driverId,$aid]);$class=$v->fetchColumn();
    if(in_array((string)$class,['1','2','3'],true))$student['tariff_vehicle_class']=$class;
    elseif(!in_array((string)($b['vehicleClass']??''),['1','2','3'],true))
     throw new AuthException(422,'ابتدا کلاس تعرفه خودرو را در قسمت خودروها یا فرم سرویس تعیین کنید.','VEHICLE_TARIFF_CLASS_REQUIRED');
   }
   // Preview the explicitly selected vehicle class (which the operator
   // may override) without writing changes to vehicle/student records.
   if(isset($b['vehicleClass'])&&$b['vehicleClass']!==''){
    if(!in_array((string)$b['vehicleClass'],['1','2','3'],true))
     throw new AuthException(422,'کلاس خودرو باید ۱، ۲ یا ۳ باشد.','INVALID_VEHICLE_TARIFF_CLASS');
    $student['tariff_vehicle_class']=(int)$b['vehicleClass'];
   }
   $source=\ServiceYar\Domain\ServicePricing::source($b['feeSource']??$student['fee_source']??'taxi');
   $quote=\ServiceYar\Domain\ServicePricing::quote($pdo,$aid,$student,$source);
   $quote['annualMonths']=$student['annual_months']===null?null:(float)$student['annual_months'];
   $quote['saved']=(int)$student['monthly_fee']===(int)$quote['monthlyFee']&&$source===($student['fee_source']??'taxi');
   Response::json(['ok'=>true,'data'=>$quote]);
  }
  $source=\ServiceYar\Domain\ServicePricing::source($b['feeSource']??'taxi');
  $student=['school_id'=>$b['schoolId']??0,'academic_year'=>$b['academicYear']??\ServiceYar\Domain\AgencySchoolTariffs::YEAR,
   'tariff_distance_km'=>$b['distanceKm']??null,'tariff_vehicle_class'=>$b['vehicleClass']??null,
   'monthly_fee'=>$b['monthlyFee']??null];
  $assignedClass=null;
  if(!empty($b['linkedStudentId'])){
   DomainService::get($s['id'],$aid,'students',(int)$b['linkedStudentId']);
   $assignedClass=\ServiceYar\Domain\ServicePricing::assignedVehicleClass($pdo,$aid,(int)$b['linkedStudentId']);
   if($assignedClass!==null)$student['tariff_vehicle_class']=$assignedClass;
  }
  $quote=\ServiceYar\Domain\ServicePricing::quote($pdo,$aid,$student,$source);
  $quote['assignedVehicleClass']=$assignedClass;
  Response::json(['ok'=>true,'data'=>$quote]);
 }
 // Explicit application of the Taxi Organization rate never runs merely by
 // opening an edit form. Preview is read-only; apply requires a confirmation,
 // scoped company permissions, CSRF, and an atomic billing recalculation.
 if(preg_match('#^/api/v1/operations/tariffs/apply-(service|driver)/([0-9]+)$#D',$path,$tariffTarget)){
   $type=(string)$tariffTarget[1];$id=(int)$tariffTarget[2];
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\TaxiTariffApplication::run(
       (int)$s['id'],$aid,$type,$id,false)]);
   if($method==='POST'){
     $auth->requireCsrf($s);$body=Request::json();
     if(($body['confirm']??'')!=='APPLY_OFFICIAL_TAXI_TARIFF')
        throw new AuthException(422,'برای اعمال تعرفه سازمانی ابتدا پیش‌نمایش و تأیید نهایی لازم است.','CONFIRMATION_REQUIRED');
     Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\TaxiTariffApplication::run(
         (int)$s['id'],$aid,$type,$id,true)]);
   }
 }
 if($path==='/api/v1/admin/taxi-tariffs/reprice-legacy'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\LegacyServiceTariffMigration::run($s['id'],$aid,false)]);
  if($method==='POST'){
   $auth->requireCsrf($s);
   $body=Request::json();
   if(($body['confirm']??null)!=='REPRICE_LEGACY_TAXI')throw new AuthException(422,'تأیید عملیات اصلاح گروهی لازم است.','CONFIRMATION_REQUIRED');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\LegacyServiceTariffMigration::run($s['id'],$aid,true)]);
  }
 }
 if($method==='POST'&&$path==='/api/v1/operations/tariffs/seed-arta'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\AgencySchoolTariffs::seedArta($s['id'],$aid)]);}
 if($method==='POST'&&$path==='/api/v1/operations/tariffs/recalculate'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\AgencySchoolTariffs::recalculate($s['id'],$aid)]);}
 if($method==='GET'&&$path==='/api/v1/operations/daily-schedule')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\DailySchedule::report($s['id'],$aid,$_GET)]);
 if($path==='/api/v1/operations/driver-assignment'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\DriverAssignment::preview($s['id'],$aid)]);
  if($method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\DriverAssignment::apply($s['id'],$aid,Request::json())]);}
 }
 if($method==='GET'&&preg_match('#^/api/v1/schools/(\d+)/shifts/calendar$#',$path,$m))Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolShifts::onDate($s['id'],$aid,(int)$m[1],$_GET)]);
 if(preg_match('#^/api/v1/schools/(\d+)/shifts$#',$path,$m)){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolShifts::get($s['id'],$aid,(int)$m[1])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolShifts::save($s['id'],$aid,(int)$m[1],Request::json())]);}
 }
 if(preg_match('#^/api/v1/services/(\d+)/schools$#',$path,$m)){
  if($method==='GET')Response::json(['ok'=>true,'data'=>OperationsService::serviceSchools($s['id'],$aid,(int)$m[1])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>OperationsService::setServiceSchools($s['id'],$aid,(int)$m[1],Request::json())]);}
 }
 if($method==='GET'&&$path==='/api/v1/operations/payroll-documents')Response::json(['ok'=>true,'data'=>PayrollDocuments::list($s['id'],$aid,$_GET)]);
 if($method==='POST'&&$path==='/api/v1/operations/payroll-documents'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>PayrollDocuments::create($s['id'],$aid,Request::json())],201);}
 if($method==='GET'&&preg_match('#^/api/v1/operations/payroll-adjustments/(\d+)/settlement-candidates$#',$path,$m)){
  header('Cache-Control: no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FinalizedPayrollSettlement::candidates((int)$s['id'],$aid,(int)$m[1])]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/operations/payroll-adjustments/(\d+)/settlement/(preview|apply)$#',$path,$m)){
  $auth->requireCsrf($s);header('Cache-Control: no-store');$body=Request::json();
  $data=$m[2]==='preview'?\ServiceYar\Domain\FinalizedPayrollSettlement::preview((int)$s['id'],$aid,(int)$m[1],$body):
   \ServiceYar\Domain\FinalizedPayrollSettlement::apply((int)$s['id'],$aid,(int)$m[1],$body);
  Response::json(['ok'=>true,'data'=>$data]);
 }
 if(preg_match('#^/api/v1/operations/payroll-documents/(\d+)(?:/(approve|reopen|bank|xlsx))?$#',$path,$m)){
  if($method==='GET'&&($m[2]??'')==='bank')PayrollDocuments::bankCsv($s['id'],$aid,(int)$m[1]);
  if($method==='GET'&&($m[2]??'')==='xlsx')\ServiceYar\Reports\PayrollWorkbook::download($s['id'],$aid,(int)$m[1]);
  if($method==='GET')Response::json(['ok'=>true,'data'=>PayrollDocuments::get($s['id'],$aid,(int)$m[1])]);
  if($method==='PUT'&&empty($m[2])){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>PayrollDocuments::update($s['id'],$aid,(int)$m[1],Request::json())]);}
  if($method==='DELETE'&&empty($m[2])){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>PayrollDocuments::revise($s['id'],$aid,(int)$m[1],true)]);}
  if($method==='POST'&&($m[2]??'')==='reopen'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>PayrollDocuments::revise($s['id'],$aid,(int)$m[1],false)]);}
  if($method==='POST'&&($m[2]??'')==='approve'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>PayrollDocuments::approve($s['id'],$aid,(int)$m[1],Request::json())]);}
 }
 if($method==='POST'&&$path==='/api/v1/operations/installments'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\InstallmentPlan::create($s['id'],$aid,Request::json())],201);}
 if($method==='POST'&&$path==='/api/v1/operations/installments/preview'){$auth->requireCsrf($s);Authorization::requireAgencyAccess($s['id'],$aid);Authorization::requirePermission($s['id'],'finance.view');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\InstallmentPlan::preview(Request::json())]);}
 if($method==='GET'&&$path==='/api/v1/maps/config'){Authorization::requireAgencyAccess($s['id'],$aid);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\Neshan::config($aid)]);}
 if($method==='GET'&&$path==='/api/v1/integrations/status'){Authorization::requirePermission($s['id'],'settings.view');Response::json(['ok'=>true,'data'=>['sms'=>\ServiceYar\Integrations\SmsProvider::configured(),'bale'=>\ServiceYar\Integrations\BaleClient::configured(),'google'=>config('GOOGLE_MAPS_SERVER_KEY','')!=='','osm'=>true]]);}
 if($path==='/api/v1/sms-center/settings'){
  $agencyId=(int)($_GET['agencyId']??$aid);
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\NeginSms::agencyOverview((int)$s['id'],$agencyId)]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\NeginSms::configureAgency((int)$s['id'],$agencyId,Request::json())]);}
 }
 if($path==='/api/v1/sms-center/debtors'&&$method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsCenter::debtors((int)$s['id'],$aid,$_GET)]);
 if($path==='/api/v1/sms-center/debtors/queue'&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsCenter::queueDebtors((int)$s['id'],$aid,Request::json())],202);}
 if($path==='/api/v1/sms-center/overview'&&$method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsCampaignCenter::overview((int)$s['id'],$aid)]);
 if($path==='/api/v1/sms-center/campaigns'&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsCampaignCenter::queue((int)$s['id'],$aid,Request::json())],202);}
 if($path==='/api/v1/sms-center/messages'&&$method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsCampaignCenter::list((int)$s['id'],$aid,$_GET)]);
 if($path==='/api/v1/sms-center/messages/retry'&&$method==='POST'){$auth->requireCsrf($s);$body=Request::json();Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsCampaignCenter::retry((int)$s['id'],$aid,$body['ids']??[])]);}
 if($path==='/api/v1/sms-center/phones/preview'&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsCampaignCenter::previewFile((int)$s['id'],$aid,$_FILES['file']??[])]);}
 if($method==='POST'&&in_array($path,['/api/v1/maps/search','/api/v1/maps/reverse'],true)){$auth->requireCsrf($s);Authorization::requireAgencyAccess($s['id'],$aid);if(!array_intersect(['students.manage','schools.manage'],Authorization::permissions($s['id'])))throw new AuthException(403,'برای انتخاب موقعیت دسترسی ندارید.','FORBIDDEN');$body=Request::json();$result=$path==='/api/v1/maps/search'?\ServiceYar\Integrations\Neshan::search($aid,$body):\ServiceYar\Integrations\Neshan::reverse($aid,$body);Response::json(['ok'=>true,'data'=>$result]);}
 if($method==='POST'&&$path==='/api/v1/maps/route'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>MapService::route($s['id'],$aid,Request::json())]);}
 if($method==='GET'&&preg_match('#^/api/v1/services/(\d+)/map$#',$path,$m))Response::json(['ok'=>true,'data'=>MapService::points($s['id'],$aid,(int)$m[1])]);
 if($method==='POST'&&$path==='/api/v1/integrations/bale/invoices'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>BalePaymentService::create($s['id'],$aid,Request::json())],201);}
 if($method==='GET'&&$path==='/api/v1/integrations/bale/invoices')Response::json(['ok'=>true,'data'=>BalePaymentService::status($s['id'],$aid)]);
 if(preg_match('#^/api/v1/vehicles/(\d+)/(capacity-evidence|condition-evidence)$#D',$path,$m)){
  if($method==='GET'){
   $data=$m[2]==='capacity-evidence'?\ServiceYar\Domain\FleetHistoricalEvidence::capacityPreview($s['id'],$aid,(int)$m[1],$_GET['date']??null):\ServiceYar\Domain\FleetHistoricalEvidence::conditionHistory($s['id'],$aid,(int)$m[1]);
   Response::json(['ok'=>true,'data'=>$data]);
  }
  if($method==='POST'){$auth->requireCsrf($s);$body=Request::json();
   $data=$m[2]==='capacity-evidence'?\ServiceYar\Domain\FleetHistoricalEvidence::recordCapacity($s['id'],$aid,(int)$m[1],$body):\ServiceYar\Domain\FleetHistoricalEvidence::recordCondition($s['id'],$aid,(int)$m[1],$body);
   Response::json(['ok'=>true,'data'=>$data],201);
  }
 }
 if(preg_match('#^/api/v1/parent-reports/(\d+)/driver-evidence$#D',$path,$m)){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FleetHistoricalEvidence::feedbackPreview($s['id'],$aid,(int)$m[1],$_GET['date']??null)]);
  if($method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FleetHistoricalEvidence::recordFeedback($s['id'],$aid,(int)$m[1],Request::json())],201);}
 }
 if(preg_match('#^/api/v1/vehicles/(\d+)/documents$#D',$path,$m)){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleDocumentEvidence::list($s['id'],$aid,(int)$m[1])]);
  if($method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleDocumentEvidence::record($s['id'],$aid,(int)$m[1],Request::json())],201);}
 }
 if(preg_match('#^/api/v1/drivers/(\d+)/documents(?:/(\d+))?$#',$path,$m)){
  if($method==='GET')Response::json(['ok'=>true,'data'=>OperationsService::documents($s['id'],$aid,(int)$m[1])]);
  if($method==='POST'||$method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>OperationsService::saveDocument($s['id'],$aid,(int)$m[1],Request::json(),isset($m[2])?(int)$m[2]:null)]);}
 }
 if($method==='GET'&&$path==='/api/v1/monitoring/users')Response::json(['ok'=>true,'data'=>MonitoringService::users($s['id'],$aid)]);
 if($method==='GET'&&$path==='/api/v1/operations/portal-vehicle-requests')
    Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalVehicleRequests::list((int)$s['id'],$aid)]);
 if($method==='POST'&&preg_match('#^/api/v1/operations/portal-vehicle-requests/([0-9]+)/(approve|reject)$#D',$path,$portalVehicle)){
    $auth->requireCsrf($s);
    Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PortalVehicleRequests::decide(
        (int)$s['id'],$aid,(int)$portalVehicle[1],$portalVehicle[2])]);
 }
 if($method==='GET'&&$path==='/api/v1/operations/dashboard')Response::json(['ok'=>true,'data'=>OperationsService::summary($s['id'],$aid)]);
 if($method==='GET'&&$path==='/api/v1/operations/schools')Response::json(['ok'=>true,'data'=>OperationsService::schoolReport($s['id'],$aid)]);
 if($method==='GET'&&$path==='/api/v1/operations/payroll/conflicts.xlsx')\ServiceYar\Reports\PayrollConflictsWorkbook::download($s['id'],$aid,$_GET);
 if($method==='POST'&&preg_match('#^/api/v1/services/([0-9]+)/actual-end$#D',$path,$serviceEndMatch)){
  $auth->requireCsrf($s);
  $payload=Request::json();
  $date=$payload['actualServiceEnd']??null;
  $reason=$payload['endReason']??null;
  if(!is_string($date)||!is_string($reason))
   throw new AuthException(422,'تاریخ واقعی پایان و علت خاتمه خدمت الزامی است.','ACTUAL_SERVICE_END_REQUIRED');
  $ended=\ServiceYar\Domain\OperationsService::transaction(static function(\PDO $pdo)use($s,$aid,$serviceEndMatch,$date,$reason):int{
   $serviceId=(int)$serviceEndMatch[1];
   $q=$pdo->prepare('SELECT id FROM services WHERE id=? AND agency_id=? FOR UPDATE');
   $q->execute([$serviceId,$aid]);
   if(!$q->fetchColumn())throw new AuthException(404,'سرویس یافت نشد.','NOT_FOUND');
   $q=$pdo->prepare('SELECT student_id FROM service_students WHERE service_id=? ORDER BY student_id FOR UPDATE');
   $q->execute([$serviceId]);
   $students=$q->fetchAll(\PDO::FETCH_COLUMN);
   if(!$students)throw new AuthException(409,'سرویس دانش‌آموز تخصیص‌یافته ندارد.','EMPTY_SERVICE');
   foreach($students as $studentId)
    \ServiceYar\Domain\PayrollAssignmentDates::endAt($pdo,(int)$s['id'],$aid,$serviceId,(int)$studentId,$date,$reason);
   return count($students);
  });
  Response::json(['ok'=>true,'data'=>['updated'=>true,'endedStudents'=>$ended,'actualServiceEnd'=>$date]]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/services/([0-9]+)/students/([0-9]+)/actual-end$#D',$path,$actualEndMatch)){
  $auth->requireCsrf($s);
  $payload=Request::json();
  $date=$payload['actualServiceEnd']??null;
  $reason=$payload['endReason']??null;
  if(!is_string($date)||!is_string($reason))
   throw new AuthException(422,'تاریخ واقعی پایان و علت خاتمه خدمت الزامی است.','ACTUAL_SERVICE_END_REQUIRED');
  \ServiceYar\Domain\OperationsService::transaction(static function(\PDO $pdo)use($s,$aid,$actualEndMatch,$date,$reason):void{
   \ServiceYar\Domain\PayrollAssignmentDates::endAt($pdo,(int)$s['id'],$aid,(int)$actualEndMatch[1],(int)$actualEndMatch[2],$date,$reason);
  });
  Response::json(['ok'=>true,'data'=>['updated'=>true,'actualServiceEnd'=>$date]]);
 }
 if($method==='GET'&&preg_match('#^/api/v1/students/([0-9]+)/actual-start/evidence/([0-9]+)$#D',$path,$actualStartEvidenceMatch)){
  $evidence=\ServiceYar\Domain\ActualServiceStartCorrection::evidence((int)$s['id'],$aid,(int)$actualStartEvidenceMatch[1],(int)$actualStartEvidenceMatch[2]);
  header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
  header('Content-Type: application/octet-stream');
  header("Content-Disposition: attachment; filename=\"service-start-evidence\"; filename*=UTF-8''".rawurlencode($evidence['name']));
  header('Content-Length: '.(string)$evidence['sizeBytes']);
  echo $evidence['content'];exit;
 }
 if($method==='GET'&&preg_match('#^/api/v1/students/([0-9]+)/actual-start$#D',$path,$actualStartContextMatch)){
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ActualServiceStartCorrection::context(
   (int)$s['id'],$aid,(int)$actualStartContextMatch[1])]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/services/([0-9]+)/students/([0-9]+)/actual-start$#D',$path,$actualStartMatch)){
  $auth->requireCsrf($s);
  $payload=Request::json();
  if(($payload['mode']??null)==='preview'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ActualServiceStartCorrection::preview(
    (int)$s['id'],$aid,(int)$actualStartMatch[1],(int)$actualStartMatch[2],$payload)]);
  }
  if(($payload['mode']??null)==='apply'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ActualServiceStartCorrection::apply(
    (int)$s['id'],$aid,(int)$actualStartMatch[1],(int)$actualStartMatch[2],$payload)]);
  }
  if(array_key_exists('mode',$payload))
   throw new AuthException(422,'روش اصلاح تاریخ شروع نامعتبر است.','INVALID_ACTUAL_START_MODE');
  $date=$payload['actualServiceStart']??null;
  $reason=$payload['startReason']??null;
  if(!is_string($date)||!is_string($reason))
   throw new AuthException(422,'تاریخ واقعی و علت تغییر الزامی است.','ACTUAL_SERVICE_START_REQUIRED');
  \ServiceYar\Domain\OperationsService::transaction(static function(\PDO $pdo)use($s,$aid,$actualStartMatch,$date,$reason):void{
   \ServiceYar\Domain\PayrollAssignmentDates::record($pdo,(int)$s['id'],$aid,(int)$actualStartMatch[1],(int)$actualStartMatch[2],$date,$reason);
  });
  Response::json(['ok'=>true,'data'=>['updated'=>true]]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/apply-batch'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollDiscrepancyWizard::applyBatch(
   (int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/apply'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollDiscrepancyWizard::apply(
   (int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/mixed-preview'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollMixedRemediation::preview((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/mixed-apply'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollMixedRemediation::apply((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/dated-tariff-preview'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollDatedTariffPolicy::preview((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/dated-tariff-apply'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollDatedTariffPolicy::apply((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/authorization-diagnose'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollAuthorizationReview::diagnose((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/authorization-preview'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollAuthorizationReview::preview((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/authorization-apply'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollAuthorizationReview::apply((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/basis-preview'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollDriverBasisCorrection::preview((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/basis-apply'){
  $auth->requireCsrf($s);header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollDriverBasisCorrection::apply((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/historical-assignment-preview'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollHistoricalAssignments::preview((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/historical-assignment-apply'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollHistoricalAssignments::apply((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/historical-rate-preview'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollHistoricalRates::preview((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/historical-rate-apply'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollHistoricalRates::apply((int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/preview-batch'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollDiscrepancyWizard::planBatch(
   (int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/operations/payroll/remediation/preview'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollDiscrepancyWizard::plan(
   (int)$s['id'],$aid,Request::json())]);
 }
 if($method==='POST'&&$path==='/api/v1/finance/dependency-preview'){
  $auth->requireCsrf($s);
  $body=Request::json();
  $resource=$body['resource']??'';
  $entityId=filter_var($body['entityId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $proposed=$body['proposed']??null;
  if(!is_string($resource)||!$entityId||!is_array($proposed))
   throw new AuthException(422,'پارامترهای بررسی اثر مالی نامعتبر هستند.','INVALID_FINANCIAL_DEPENDENCY_REQUEST');
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FinancialDependencyReview::preview(
   (int)$s['id'],$aid,$resource,(int)$entityId,$proposed)]);
 }
 if($method==='GET'&&$path==='/api/v1/operations/payroll/health'){header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\PayrollHealthCheck::report($s['id'],$aid,$_GET)]);}
 if($method==='GET'&&$path==='/api/v1/operations/payroll')Response::json(['ok'=>true,'data'=>OperationsService::payroll($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/operations/ledger.xlsx')\ServiceYar\Reports\ReceiptPaymentWorkbook::download($s['id'],$aid,$_GET);
 if($method==='GET'&&$path==='/api/v1/operations/ledger')Response::json(['ok'=>true,'data'=>OperationsService::ledgerReport($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/operations/grouping')Response::json(['ok'=>true,'data'=>OperationsService::grouping($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/operations/distances')Response::json(['ok'=>true,'data'=>OperationsService::distances($s['id'],$aid,$_GET)]);
 if($method==='POST'&&$path==='/api/v1/operations/fees'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>OperationsService::bulkFees($s['id'],$aid,Request::json())]);}
 if($method==='POST'&&$path==='/api/v1/operations/groups'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>OperationsService::createGroup($s['id'],$aid,Request::json())],201);}
 if($method==='POST'&&$path==='/api/v1/operations/messages'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>OperationsService::queueMessages($s['id'],$aid,Request::json())],201);}
 if($method==='POST'&&$path==='/api/v1/operations/import/preview'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>StudentImport::preview($s['id'],$aid,$_FILES['file']??[])]);}
 if($method==='POST'&&$path==='/api/v1/operations/import'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>StudentImport::commit($s['id'],$aid,Request::json())],201);}
 // Explicit preview -> approve -> apply lifecycle; never mutate issued originals.
 if(preg_match('#^/api/v1/operations/driver-changes/(\d+)/reconstruction/(preview|approve|apply|status)$#D',$path,$reconstruction)){
   $changeId=(int)$reconstruction[1];$action=$reconstruction[2];
   header('Cache-Control: private, no-store');
   if($method==='GET'&&$action==='status')
     Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\FinancialReconstructionService::status((int)$s['id'],$aid,$changeId)]);
   if($method==='POST'&&$action!=='status'){
     $auth->requireCsrf($s);
     $body=Request::json();$body['changeRequestId']=$changeId;
     $data=match($action){
       'preview'=>\ServiceYar\Domain\FinancialReconstructionService::preview((int)$s['id'],$aid,$body),
       'approve'=>\ServiceYar\Domain\FinancialReconstructionService::approve((int)$s['id'],$aid,$body),
       'apply'=>\ServiceYar\Domain\FinancialReconstructionService::apply((int)$s['id'],$aid,$body)
     };
     Response::json(['ok'=>true,'data'=>$data]);
   }
 }
 if($method==='POST'&&preg_match('#^/api/v1/operations/driver-changes/(\d+)/review$#',$path,$m)){$auth->requireCsrf($s);$b=Request::json();Response::json(['ok'=>true,'data'=>OperationsService::changeDriver($s['id'],$aid,(int)$m[1],(string)($b['status']??''),isset($b['effectiveStart'])&&is_string($b['effectiveStart'])?$b['effectiveStart']:null,isset($b['reason'])&&is_string($b['reason'])?$b['reason']:null,isset($b['previousEnd'])&&is_string($b['previousEnd'])?$b['previousEnd']:null,
   array_key_exists('selectedStudentIds',$b)?(is_array($b['selectedStudentIds'])?$b['selectedStudentIds']:[]):null,
   isset($b['targetServiceId'])?(int)$b['targetServiceId']:null)]);}
 if($method==='GET'&&preg_match('#^/api/v1/students/(\d+)/account$#',$path,$m))
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentServiceBilling::account($s['id'],$aid,(int)$m[1])]);
 if($method==='GET'&&preg_match('#^/api/v1/drivers/(\d+)/account$#',$path,$m))
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentServiceBilling::driverAccount($s['id'],$aid,(int)$m[1])]);
 if($method==='GET'&&$path==='/api/v1/operations/driver-deduction-rates'){Authorization::requirePermission($s['id'],'services.view');Authorization::requireAgencyAccess($s['id'],$aid);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\DriverDeductionPolicy::rates($aid)]);}
 if($method==='GET'&&$path==='/api/v1/finance/banks'){Authorization::requirePermission($s['id'],'finance.view');Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\IranBankDetails::banks()]);}
 if($method==='GET'&&$path==='/api/v1/finance/payment-methods')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\AgencyPaymentMethods::get($s['id'],$aid)]);
 if($method==='POST'&&$path==='/api/v1/admin/vehicle-class-catalog/prepare'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassCatalog::prepare(
    $s['id'],(string)(Request::json()['confirm']??''))]);
 }
 if($method==='GET'&&$path==='/api/v1/vehicle-model-options')
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassCatalog::options($s['id'],$aid)]);
 if($path==='/api/v1/admin/vehicle-class-catalog'){
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassCatalog::list($s['id'])]);
   if($method==='POST'){
    $auth->requireCsrf($s);
    Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassCatalog::add($s['id'],Request::json())]);
   }
 }
 if($method==='DELETE'&&preg_match('#^/api/v1/admin/vehicle-class-catalog/(\d+)$#',$path,$m)){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassCatalog::remove($s['id'],(int)$m[1])]);
 }
 if($path==='/api/v1/admin/vehicle-class-detection'){
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassCatalog::detect($s['id'])]);
   if($method==='POST'){
    $auth->requireCsrf($s);
    Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassCatalog::detect($s['id'],true,(string)(Request::json()['confirm']??''))]);
   }
 }
 if($path==='/api/v1/admin/sepand-registry/vehicle-classes'){
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleTariffClassRecovery::run($s['id'])]);
   if($method==='POST'){
    $auth->requireCsrf($s);
    Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleTariffClassRecovery::run(
      $s['id'],true,(string)(Request::json()['confirm']??''))]);
   }
 }
 if($path==='/api/v1/admin/contracts/schema'){
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractSchemaMaintenance::status($s['id'])]);
   if($method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractSchemaMaintenance::repair($s['id'],(string)(Request::json()['confirm']??''))]);}
 }
 if($path==='/api/v1/admin/sepand-registry/schema'){
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SepandSchemaMaintenance::status($s['id'])]);
   if($method==='POST'){
    $auth->requireCsrf($s);
    Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SepandSchemaMaintenance::repair($s['id'],(string)(Request::json()['confirm']??''))]);
   }
 }
 if($method==='GET'&&$path==='/api/v1/admin/sepand-registry/import/progress'){
  if(!Authorization::isSuperAdmin((int)$s['id']))throw new AuthException(403,'فقط ادمین کل می‌تواند وضعیت ایمپورت سپند را ببیند.','SUPER_ADMIN_REQUIRED');
  header('Cache-Control: private, no-store, max-age=0');
  $progressId=(string)($_GET['id']??'');$progress=\ServiceYar\Domain\SepandImportProgress::read((int)$s['id'],$progressId);
  if($progress===null)Response::json(['ok'=>false,'error'=>['code'=>'IMPORT_PROGRESS_NOT_FOUND','message'=>'وضعیت این ایمپورت در دسترس نیست.']],404);
  Response::json(['ok'=>true,'data'=>$progress]);
 }
 if($method==='POST'&&$path==='/api/v1/admin/sepand-registry/import'){
   $auth->requireCsrf($s);
   $apply=($_POST['mode']??'preview')==='apply';
  $progressId=(string)($_POST['progressId']??'');if($progressId!==''&&!preg_match('/^[a-f0-9-]{36}$/D',$progressId))throw new AuthException(422,'شناسه پیگیری ایمپورت معتبر نیست.','IMPORT_PROGRESS_INVALID');
  if($progressId!=='')\ServiceYar\Domain\SepandImportProgress::write((int)$s['id'],$progressId,['phase'=>'شروع ایمپورت','percent'=>1,'total'=>0,'processed'=>0,'imported'=>0,'remaining'=>0]);
   $binding=json_decode((string)($_POST['companyMapping']??'{}'),true);
   if(!is_array($binding))throw new AuthException(422,'تطبیق شرکت‌ها معتبر نیست.','SEPAND_MAPPING_INVALID');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SepandRegistryImport::run(
    $s['id'],['drivers'=>$_FILES['drivers']??[],'vehicles'=>$_FILES['vehicles']??[]],
    $apply,$binding,(string)($_POST['digest']??''),$progressId)]);
 }
 if($method==='POST'&&$path==='/api/v1/admin/sepand-registry/students/import'){
  $auth->requireCsrf($s);
  $apply=($_POST['mode']??'preview')==='apply';
  $progressId=(string)($_POST['progressId']??'');if($progressId!==''&&!preg_match('/^[a-f0-9-]{36}$/D',$progressId))throw new AuthException(422,'شناسه پیگیری ایمپورت معتبر نیست.','IMPORT_PROGRESS_INVALID');
  if($progressId!=='')\ServiceYar\Domain\SepandImportProgress::write((int)$s['id'],$progressId,['phase'=>'شروع ایمپورت','percent'=>1,'total'=>0,'processed'=>0,'imported'=>0,'remaining'=>0]);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SepandStudentImport::run(
    $s['id'],$_FILES['students']??[],$apply,(string)($_POST['digest']??''),$progressId)]);
 }
 if($path==='/api/v1/admin/kavenegar-sms'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\KavenegarSms::overview((int)$s['id'])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\KavenegarSms::configure((int)$s['id'],Request::json())]);}
 }
 if($path==='/api/v1/admin/sms-provider-selection'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsProvider::overview((int)$s['id'])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\SmsProvider::configure((int)$s['id'],Request::json())]);}
 }
 if($path==='/api/v1/admin/sms-provider'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\NeginSms::overview((int)$s['id'])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\NeginSms::configure((int)$s['id'],Request::json())]);}
 }
 if($path==='/api/v1/admin/login-methods'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\LoginMethods::overview((int)$s['id'])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Auth\LoginMethods::save((int)$s['id'],Request::json())]);}
 }
 if($method==='GET'&&$path==='/api/v1/admin/bale-bot/user-link') {
  header('Cache-Control: no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::inspectUserLink((int)$s['id'],(string)($_GET['username']??''))]);
 }
 if($path==='/api/v1/admin/bale-bot/notifications'){
   if($method==='GET'){header('Cache-Control: private, no-store, max-age=0');Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::notificationSettings((int)$s['id'])]);}
   if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::saveNotificationSettings((int)$s['id'],Request::json())]);}
  }
 if($method==='GET'&&$path==='/api/v1/admin/bale-bot/check')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::health((int)$s['id'])]);
 if($path==='/api/v1/admin/bale-bot'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::overview((int)$s['id'])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Integrations\BaleBotService::configure((int)$s['id'],Request::json())]);}
 }
 if($path==='/api/v1/admin/platform-settings'){
   if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Settings\PlatformSettings::overview($s['id'])]);
   if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Settings\PlatformSettings::save($s['id'],Request::json())]);}
 }
 if($path==='/api/v1/agency/public-profile'){
  Authorization::requireAgencyAccess($s['id'],$aid);
  if($method==='GET'){
   Authorization::requirePermission($s['id'],'settings.view');
   $q=Connection::get()->prepare("SELECT setting_key,setting_value FROM agency_settings
    WHERE agency_id=? AND setting_key IN (
     'public_contact_type','public_office_address','public_manager_name','public_manager_mobile',
     'company_ceo_mobile','company_phone','company_office_phone','company_address','company_manager_name')");
   $q->execute([$aid]);$data=$q->fetchAll(\PDO::FETCH_KEY_PAIR);
   $data['public_contact_type']=($data['public_contact_type']??'mobile')==='landline'?'landline':'mobile';
   $data['effective_mobile']=($data['public_manager_mobile']??'')?:($data['company_ceo_mobile']??'');
   $data['effective_office_phone']=($data['company_office_phone']??'')?:($data['company_phone']??'');
   Response::json(['ok'=>true,'data'=>$data]);
  }
  if($method==='PUT'){
   $auth->requireCsrf($s);Authorization::requirePermission($s['id'],'settings.manage');
   $body=Request::json();
   $keys=['public_contact_type','public_office_address','public_manager_name','public_manager_mobile'];
   if(array_diff(array_keys($body),$keys))throw new AuthException(422,'فیلد ناشناخته مجاز نیست.','VALIDATION_ERROR');
   $type=$body['public_contact_type']??'mobile';
   if(!in_array($type,['mobile','landline'],true))
    throw new AuthException(422,'نوع شماره تماس نامعتبر است.','VALIDATION_ERROR');
   foreach($body as $key=>$raw){
    if(!is_string($raw))throw new AuthException(422,'مشخصات تماس نامعتبر است.','VALIDATION_ERROR');
    $value=trim($raw);
    if(mb_strlen($value,'UTF-8')>($key==='public_office_address'?450:120))
     throw new AuthException(422,'طول اطلاعات تماس بیش از حد مجاز است.','VALIDATION_ERROR');
    if($key==='public_manager_mobile'&&$value!==''&&!preg_match('/^[0-9+۰-۹ -]{7,25}$/uD',$value))
     throw new AuthException(422,'شماره همراه معتبر نیست.','VALIDATION_ERROR');
   }
   $body['public_contact_type']=$type;
   $pdo=Connection::get();
   if($type==='landline'){
    $phone=$pdo->prepare("SELECT setting_value FROM agency_settings WHERE agency_id=? AND setting_key IN ('company_office_phone','company_phone') AND TRIM(COALESCE(setting_value,''))<>'' ORDER BY (setting_key='company_office_phone') DESC LIMIT 1");
    $phone->execute([$aid]);
    if(!$phone->fetchColumn())throw new AuthException(422,'برای نمایش تلفن ثابت ابتدا شماره دفتر شرکت را در تنظیمات ثبت کنید.','OFFICE_PHONE_REQUIRED');
   }
   $q=$pdo->prepare('INSERT INTO agency_settings(agency_id,setting_key,setting_value) VALUES(?,?,?)
     ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
   foreach($body as $key=>$raw)$q->execute([$aid,$key,trim($raw)]);
   Response::json(['ok'=>true,'data'=>['updated'=>true,'contactType'=>$type]]);
  }
 }
 if($path==='/api/v1/agency/logo'){
  if($method==='GET')\ServiceYar\Agency\AgencyLogo::output($s['id'],$aid);
  if($method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Agency\AgencyLogo::upload($s['id'],$aid,$_FILES['file']??[])]);}
  if($method==='DELETE'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Agency\AgencyLogo::delete($s['id'],$aid)]);}
 }
 if($method==='GET'&&$path==='/api/v1/settings')Response::json(['ok'=>true,'data'=>SettingsService::get($s['id'],$aid)]);
 if(($method==='PUT'||$method==='PATCH')&&$path==='/api/v1/settings'){ $auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>SettingsService::put($s['id'],$aid,Request::json())]); }
 if($method==='GET'&&$path==='/api/v1/holidays')Response::json(['ok'=>true,'data'=>HolidayService::list($s['id'],$aid)]);
 if($method==='POST'&&$path==='/api/v1/holidays'){ $auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>HolidayService::save($s['id'],$aid,Request::json())],201); }
 if(preg_match('#^/api/v1/holidays/(\d+)$#',$path,$m)){ $id=(int)$m[1];if($method==='PUT'||$method==='PATCH'){ $auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>HolidayService::save($s['id'],$aid,Request::json(),$id)]);}if($method==='DELETE'){ $auth->requireCsrf($s);HolidayService::delete($s['id'],$aid,$id);Response::json(['ok'=>true,'data'=>['deleted'=>true]]);} }

 if($method==='GET'&&$path==='/api/v1/users')Response::json(['ok'=>true,'data'=>UserService::list($s['id'],$aid)]);
 if($method==='POST'&&$path==='/api/v1/users'){ $auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>UserService::save($s['id'],$aid,Request::json())],201); }
 if(preg_match('#^/api/v1/users/(\d+)$#',$path,$m)&&($method==='PUT'||$method==='PATCH')){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>UserService::save($s['id'],$aid,Request::json(),(int)$m[1])]);}

 if($method==='POST'&&$path==='/api/v1/reports/bank-reconciliation'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Reports\BankReconciliationReport::compare($s['id'],$aid,Request::json())]);}
 if($method==='POST'&&$path==='/api/v1/reports/bank-reconciliation.xlsx'){$auth->requireCsrf($s);\ServiceYar\Reports\BankReconciliationReport::download($s['id'],$aid,Request::json());}
 if(preg_match('#^/api/v1/reports/allocations/(\d+)$#D',$path,$m)){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ReportingEvidence::allocation($s['id'],$aid,(int)$m[1])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ReportingEvidence::saveAllocation($s['id'],$aid,(int)$m[1],Request::json())]);}
 }
 if($path==='/api/v1/reports/forecast-scenarios'){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ReportingEvidence::scenarios($s['id'],$aid)]);
  if($method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ReportingEvidence::saveScenario($s['id'],$aid,Request::json())]);}
 }
 if($method==='POST'&&$path==='/api/v1/reports/archive'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ReportingEvidence::archive($s['id'],$aid,Request::json())]);}
 if($method==='GET'&&preg_match('#^/api/v1/reports/archive/(\d+)$#D',$path,$m))\ServiceYar\Domain\ReportingEvidence::download($s['id'],$aid,(int)$m[1],(string)($_GET['format']??'xlsx'));
 if($method==='GET'&&$path==='/api/v1/reports/account-classes')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ReportAccountClasses::get($s['id'],$aid)]);
 if($method==='PUT'&&$path==='/api/v1/reports/account-classes'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ReportAccountClasses::save($s['id'],$aid,Request::json())]);}
 if($method==='GET'&&preg_match('#^/api/v1/reports/financial-audit/runs/(\d+)$#D',$path,$m)){
  header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>\ServiceYar\Reports\FinancialAuditReport::runProof($s['id'],$aid,(int)$m[1])]);
 }
 if($method==='GET'&&preg_match('#^/api/v1/reports/financial-audit/payroll/(\d+)$#D',$path,$m)){
  header('Cache-Control: private, no-store');
  if(isset($_GET['format']))\ServiceYar\Reports\FinancialAuditReport::downloadComparison($s['id'],$aid,(int)$m[1],(string)$_GET['format'],(string)($_GET['summaryVersion']??''));
  Response::json(['ok'=>true,'data'=>\ServiceYar\Reports\FinancialAuditReport::comparePayroll($s['id'],$aid,(int)$m[1])]);
 }
 if($method==='GET'&&in_array($path,['/api/v1/reports/catalog','/api/v1/reports/preview','/api/v1/reports/download'],true))header('Cache-Control: private, no-store');
 if($method==='GET'&&$path==='/api/v1/reports/catalog')Response::json(['ok'=>true,'data'=>\ServiceYar\Reports\ReportRegistry::catalog($s['id'],$aid,($_GET['includeStatus']??'0')==='1')]);
 if($method==='GET'&&$path==='/api/v1/reports/preview')Response::json(['ok'=>true,'data'=>\ServiceYar\Reports\ReportEngine::preview($s['id'],$aid,(string)($_GET['resource']??''),$_GET)]);
 if($method==='GET'&&$path==='/api/v1/reports/download')\ServiceYar\Reports\ReportEngine::export($s['id'],$aid,(string)($_GET['resource']??''),$_GET);
 if($method==='GET'&&$path==='/api/v1/ledger/school-options'){header('Cache-Control: private, no-store');Response::json(['ok'=>true,'data'=>DomainService::ledgerSchoolOptions($s['id'],$aid)]);}
 if($method==='GET'&&$path==='/api/v1/reports/ledger')Response::json(['ok'=>true,'data'=>ReportService::ledger($s['id'],$aid,$_GET)]);
 if($method==='GET'&&$path==='/api/v1/reports/ledger/export')ExportService::ledgerReport($s['id'],$aid,$_GET);
 if($method==='GET'&&$path==='/api/v1/reports/export'){ExportService::xlsx($s['id'],$aid,(string)($_GET['resource']??'schools'));}
 if($method==='GET'&&$path==='/api/v1/reports/summary')Response::json(['ok'=>true,'data'=>ReportService::summary($s['id'],$aid)]);
 if($method==='GET'&&$path==='/api/v1/monitoring/activity')Response::json(['ok'=>true,'data'=>MonitoringService::activity($s['id'],$aid)]);
 if($method==='GET'&&preg_match('#^/api/v1/monitoring/services/(\\d+)/locations$#',$path,$mm))Response::json(['ok'=>true,'data'=>MonitoringService::locations($s['id'],$aid,(int)$mm[1])]);
 if($method==='GET'&&$path==='/api/v1/ai/history')Response::json(['ok'=>true,'data'=>AiService::history($s['id'],$aid)]);
 if($method==='POST'&&$path==='/api/v1/ai/conversations'){ $auth->requireCsrf($s);$b=Request::json();Response::json(['ok'=>true,'data'=>AiService::create($s['id'],$aid,(string)($b['title']??'گفتگو'))],201); }
 if($method==='GET'&&$path==='/api/v1/dashboard/summary'){
  Authorization::requirePermission($s['id'],'dashboard.view');$pdo=Connection::get();$counts=[];
  foreach(['schools','students','drivers','services'] as $t){try{$q=$pdo->prepare("SELECT COUNT(*) FROM $t WHERE agency_id=:a AND is_active=1");$q->execute(['a'=>$aid]);$counts[$t]=(int)$q->fetchColumn();}catch(\Throwable){$counts[$t]=0;}}
  Response::json(['ok'=>true,'data'=>['agencyId'=>$aid,'counts'=>$counts]]);
 }

 if(preg_match('#^/api/v1/services/(\\d+)/students$#',$path,$mm)){ $serviceId=(int)$mm[1]; if($method==='GET')Response::json(['ok'=>true,'data'=>DomainService::serviceStudents($s['id'],$aid,$serviceId)]); if($method==='POST'){ $auth->requireCsrf($s);$b=Request::json();if(empty($b['actualServiceStart'])||!is_string($b['actualServiceStart'])||empty(trim((string)($b['startReason']??''))))throw new AuthException(422,'تاریخ شروع واقعی و علت ثبت آن الزامی است.','ACTUAL_SERVICE_START_REQUIRED');if(isset($b['restorePeriodId'])&&(($b['restoreConfirmed']??false)!==true||!is_int($b['restorePeriodId'])||$b['restorePeriodId']<1||!is_string($b['restoreExpectedEnd']??null)))throw new AuthException(422,'تأیید صریح بازیابی الزامی است.','RESTORE_CONFIRMATION_REQUIRED');$assignment=DomainService::assignStudent($s['id'],$aid,$serviceId,(int)($b['studentId']??0),isset($b['pickupAddress'])?(string)$b['pickupAddress']:null,isset($b['pickupOrder'])?(int)$b['pickupOrder']:null,isset($b['actualServiceStart'])?(string)$b['actualServiceStart']:null,isset($b['startReason'])?(string)$b['startReason']:null,$b['restorePeriodId']??null,$b['restoreExpectedEnd']??null);Response::json(['ok'=>true,'data'=>['assigned'=>true]+$assignment],201);} if($method==='DELETE'){ $auth->requireCsrf($s);$studentId=(int)($_GET['studentId']??0);DomainService::removeStudent($s['id'],$aid,$serviceId,$studentId);Response::json(['ok'=>true,'data'=>['removed'=>true]]);} }
 if($method==='POST'&&$path==='/api/v1/services/bulk-status'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ServiceBulkStatus::apply($s['id'],$aid,Request::json())]);}
 if($method==='POST'&&$path==='/api/v1/drivers/bulk-status'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\DriverBulkStatus::apply($s['id'],$aid,Request::json())]);}
 if($method==='GET'&&$path==='/api/v1/operations/mehr-assignments/preview')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MehrWorkbookAssignments::run($s['id'],$aid,false)]);
 if($method==='POST'&&$path==='/api/v1/operations/mehr-assignments/drafts'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\MehrWorkbookAssignments::run($s['id'],$aid,true)]);}
 if($path==='/api/v1/school-catalog'&&$method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolCatalog::search($s['id'],$aid,$_GET)]);
 if($path==='/api/v1/school-catalog/select'&&$method==='POST'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\SchoolCatalog::select($s['id'],$aid,Request::json())]);}
 if($method==='GET'&&preg_match('#^/api/v1/students/(\\d+)/distance-change/history$#',$path,$distanceMatch)){
  header('Cache-Control: no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentDistanceChange::history((int)$s['id'],$aid,(int)$distanceMatch[1])]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/students/(\\d+)/distance-change/archive-evidence$#',$path,$distanceMatch)){
  $auth->requireCsrf($s);header('Cache-Control: no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\HistoricalAssignmentTariffArchive::record((int)$s['id'],$aid,(int)$distanceMatch[1],Request::json())]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/students/distance-change-batch/(preview|apply)$#',$path,$m)){
  $auth->requireCsrf($s);header('Cache-Control: no-store');
  $data=$m[1]==='preview'?\ServiceYar\Domain\StudentDistanceChange::batchPreview((int)$s['id'],$aid,Request::json()):
    \ServiceYar\Domain\StudentDistanceChange::batchApply((int)$s['id'],$aid,Request::json());
  Response::json(['ok'=>true,'data'=>$data]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/students/(\\d+)/distance-change/(preview|apply)$#',$path,$distanceMatch)){
  $auth->requireCsrf($s);header('Cache-Control: no-store');$body=Request::json();
  $data=$distanceMatch[2]==='preview'
   ?\ServiceYar\Domain\StudentDistanceChange::preview((int)$s['id'],$aid,(int)$distanceMatch[1],$body)
   :\ServiceYar\Domain\StudentDistanceChange::apply((int)$s['id'],$aid,(int)$distanceMatch[1],$body);
  Response::json(['ok'=>true,'data'=>$data]);
 }
 if($method==='PUT'&&preg_match('#^/api/v1/vehicles/(\\d+)/class-change$#',$path,$vehicleClassMatch)){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassChangeWorkflow::apply((int)$s['id'],$aid,(int)$vehicleClassMatch[1],Request::json())]);
 }
 if($path==='/api/v1/vehicles/class-change-history'&&$method==='GET'){
  $vehicleId=isset($_GET['vehicleId'])?filter_var($_GET['vehicleId'],FILTER_VALIDATE_INT):null;
  if($vehicleId===false)throw new AuthException(422,'شناسه خودرو نامعتبر است.','INVALID_VEHICLE');
  header('Cache-Control: no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassHistory::list((int)$s['id'],$aid,$vehicleId===null?null:(int)$vehicleId,$_GET)]);
 }
 if($method==='GET'&&preg_match('#^/api/v1/vehicles/class-change-history/(\\d+)$#',$path,$classHistoryMatch)){
  header('Cache-Control: no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\VehicleClassHistory::detail((int)$s['id'],$aid,(int)$classHistoryMatch[1])]);
 }
 if($path==='/api/v1/vehicles/owner-driver-exists'&&$method==='GET'){
  $code=$_GET['nationalCode']??'';
  if(!is_string($code))throw new AuthException(422,'کد ملی نامعتبر است.','INVALID_OWNER_NATIONAL_CODE');
  header('Cache-Control: no-store, max-age=0');
  Response::json(['ok'=>true,'data'=>DomainService::ownerDriverExists($s['id'],$aid,$code)]);
 }
 if($path==='/api/v1/vehicles/owner-driver-preview'&&$method==='GET'){
  $code=$_GET['nationalCode']??'';
  if(!is_string($code))throw new AuthException(422,'کد ملی نامعتبر است.','INVALID_OWNER_NATIONAL_CODE');
  header('Cache-Control: no-store, max-age=0');
  Response::json(['ok'=>true,'data'=>DomainService::ownerDriverPreview($s['id'],$aid,$code)]);
 }
 if($path==='/api/v1/vehicles/create-with-owner'&&$method==='POST'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>DomainService::createVehicleWithOwnerDriver($s['id'],$aid,Request::json())],201);
 }
 if($path==='/api/v1/vehicles/registry-search'&&$method==='GET'){
  $term=$_GET['search']??'';
  if(!is_string($term))throw new AuthException(422,'عبارت جستجوی پلاک نامعتبر است.','INVALID_PLATE_QUERY');
  header('Cache-Control: no-store, max-age=0');
  Response::json(['ok'=>true,'data'=>DomainService::searchVehicleRegistry($s['id'],$aid,$term,$_GET)]);
 }
 if($path==='/api/v1/vehicles/lookup-by-plate'&&$method==='GET'){
  $value=$_GET['plate']??'';
  if(!is_string($value))throw new AuthException(422,'شماره پلاک نامعتبر است.','INVALID_PLATE');
  header('Cache-Control: no-store, max-age=0');
  Response::json(['ok'=>true,'data'=>DomainService::lookupVehicleByPlate($s['id'],$aid,$value)]);
 }

 if($path==='/api/v1/student-discounts'){
  if($method==='GET'){
   header('Cache-Control: private, no-store');
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentDiscountService::listing($s['id'],$aid,$_GET)]);
  }
  if($method==='POST'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentDiscountService::create($s['id'],$aid,Request::json())],201);
  }
 }
 if($method==='POST'&&preg_match('#^/api/v1/student-discounts/([0-9]+)/(terminate|cancel)$#D',$path,$discountMatch)){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentDiscountLifecycle::apply(
    $s['id'],$aid,(int)$discountMatch[1],$discountMatch[2],Request::json())]);
 }
 if($method==='GET'&&preg_match('#^/api/v1/student-discounts/([0-9]+)$#D',$path,$discountMatch)){
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentDiscountService::details($s['id'],$aid,(int)$discountMatch[1])]);
 }
 // A read-only financial preflight: this route never writes discounts or documents.
 if($method==='POST'&&$path==='/api/v1/student-discounts/preview'){
  $auth->requireCsrf($s);
  header('Cache-Control: private, no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\StudentDiscountService::preview($s['id'],$aid,Request::json())]);
 }
 if($method==='GET'&&preg_match('#^/api/v1/contract-documents/(parent|driver)/draft$#',$path,$match)){
  $partyId=filter_var($_GET['partyId']??null,FILTER_VALIDATE_INT);
  if($partyId===false||$partyId<1)throw new AuthException(422,'طرف قرارداد نامعتبر است.','INVALID_CONTRACT_PARTY');
  header('Cache-Control: no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::draftData($s['id'],$aid,$match[1],$partyId,isset($_GET['startDate'])?(string)$_GET['startDate']:null,isset($_GET['endDate'])?(string)$_GET['endDate']:null)]);
 }
 if(preg_match('#^/api/v1/contract-documents/(parent|driver)$#',$path,$match)){
  $kind=$match[1];
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::listing($s['id'],$aid,$kind)]);
  if($method==='POST'){
   $auth->requireCsrf($s);
   Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::issue($s['id'],$aid,$kind,Request::json())],201);
  }
 }
 if(preg_match('#^/api/v1/contract-documents/([0-9]+)/edit$#',$path,$match)){
  if($method==='GET')Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::editData($s['id'],$aid,(int)$match[1])]);
  if($method==='PUT'){$auth->requireCsrf($s);Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::edit($s['id'],$aid,(int)$match[1],Request::json())]);}
 }
 if($method==='DELETE'&&preg_match('#^/api/v1/contract-documents/([0-9]+)$#',$path,$match)){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::cancel($s['id'],$aid,(int)$match[1],(Request::json()['contractOnly']??false)===true)]);
 }
 if($method==='POST'&&$path==='/api/v1/contract-documents/archive-imported'){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::archiveImportedBatch($s['id'],$aid,(int)(Request::json()['after']??0))]);
 }
 if($method==='GET'&&preg_match('#^/api/v1/contract-documents/([0-9]+)/print$#',$path,$match)){
  header('Cache-Control: no-store');
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\ContractDocuments::printable($s['id'],$aid,(int)$match[1])]);
 }
 if($method==='DELETE'&&preg_match('#^/api/v1/students/(\\d+)/permanent$#',$path,$studentDeleteMatch)){
  $auth->requireCsrf($s);
  $body=Request::json();
  if(($body['confirmation']??'')!=='DELETE_STUDENT_PERMANENTLY')throw new AuthException(422,'تأیید حذف دائمی الزامی است.','CONFIRMATION_REQUIRED');
  DomainService::permanentlyDeleteStudent($s['id'],$aid,(int)$studentDeleteMatch[1]);
  Response::json(['ok'=>true,'data'=>['deletedPermanently'=>true]]);
 }
 if($method==='POST'&&preg_match('#^/api/v1/ledger/(\\d+)/academic-year$#D',$path,$ledgerYearMatch)){
  $auth->requireCsrf($s);
  Response::json(['ok'=>true,'data'=>\ServiceYar\Domain\LedgerAcademicYearAttribution::classify($s['id'],$aid,(int)$ledgerYearMatch[1],Request::json())]);
 }
 $domainMap=['schools','students','drivers','vehicles','services','packs','contracts','driver-work','driver-payments','school-charges','service-charges','invoices','payments','accounts','accounting-documents','wallets','messages','driver-changes','ledger','driver-ratings','parent-reports'];
 foreach($domainMap as $resource){
  $base='/api/v1/'.$resource;
  if($path===$base&&$method==='GET')Response::json(['ok'=>true,'data'=>DomainService::list($s['id'],$aid,$resource,$_GET)]);
  if($path===$base&&$method==='POST'){ $auth->requireCsrf($s);if($resource==='contracts')throw new AuthException(409,'صدور قرارداد جدید تنها از فرآیند نسخه‌دار قراردادها امکان‌پذیر است.','CONTRACT_ISSUANCE_REQUIRED');$body=Request::json();$data=$resource==='vehicles'?DomainService::createVehicleFromForm($s['id'],$aid,$body):DomainService::save($s['id'],$aid,$resource,$body);\ServiceYar\Integrations\BaleBotService::notifyCreated($aid,$resource,(int)($data['id']??0));Response::json(['ok'=>true,'data'=>$data],201); }
  if(preg_match('#^'.preg_quote($base,'#').'/(\d+)$#',$path,$m)){
   $id=(int)$m[1];if($method==='PUT'||$method==='PATCH'){
    $auth->requireCsrf($s);
    $body=Request::json();
    if($resource==='services'&&($body['applyOfficialTariff']??false)===true){
     if(($body['feeSource']??'')!=='taxi')throw new AuthException(422,'برای اعمال تعرفه، مبنای تاکسیرانی را انتخاب کنید.','INVALID_FEE_SOURCE');
     $data=OperationsService::transaction(function()use($s,$aid,$resource,$body,$id){
      DomainService::save($s['id'],$aid,$resource,$body,$id);
      \ServiceYar\Domain\TaxiTariffApplication::run((int)$s['id'],$aid,'service',$id,true);
      return DomainService::get($s['id'],$aid,$resource,$id);
     });
     Response::json(['ok'=>true,'data'=>$data]);
    }
    Response::json(['ok'=>true,'data'=>DomainService::save($s['id'],$aid,$resource,$body,$id)]);
   }
   if($method==='GET')Response::json(['ok'=>true,'data'=>DomainService::get($s['id'],$aid,$resource,$id)]);
   if($method==='DELETE'){ $auth->requireCsrf($s);DomainService::delete($s['id'],$aid,$resource,$id);Response::json(['ok'=>true,'data'=>['deleted'=>true]]);}
  }
 }
 Response::json(['ok'=>false,'error'=>['code'=>'NOT_FOUND','message'=>'مسیر مورد نظر پیدا نشد.']],404);
 } catch(AuthException $e){
  if($method==='GET'&&$path==='/api/v1/operations/payroll'&&$e->status===409){
   // Structured operational trace without exposing pupils, drivers or amounts.
   error_log('[ServiceYar][payroll]['.$requestId.'] code='.$e->codeName.
    ' agency='.(int)($aid??0).' conflicts='.count($e->context['conflicts']??[]));
  }
  Response::json(['ok'=>false,'error'=>array_merge(['code'=>$e->codeName,'message'=>$e->getMessage(),'requestId'=>$requestId],$e->context)],$e->status);
 }
catch(\PDOException $e){error_log('[ServiceYar]['.$requestId.'] DATABASE_ERROR sqlstate='.preg_replace('/[^A-Z0-9]/','?',(string)$e->getCode()));$message='خطای پایگاه داده. شناسه پیگیری: '.$requestId;$code='DATABASE_ERROR';$status=500;if($e->getCode()==='23000' && str_contains($e->getMessage(),"Duplicate entry") && str_contains($e->getMessage(),"users.username")){$message='این نام کاربری قبلاً ثبت شده است. نام کاربری دیگری انتخاب کنید.';$code='USERNAME_ALREADY_EXISTS';$status=409;}elseif(str_contains($e->getMessage(),'auth_login_attempts')||str_contains($e->getMessage(),'user_sessions')){$message='ساختار ورود در دیتابیس کامل نیست؛ مهاجرت‌های 0006 و 0007 باید با پشتیبان‌گیری و به‌صورت کنترل‌شده اجرا شوند. شناسه پیگیری: '.$requestId;$code='AUTH_SCHEMA_MISSING';}Response::json(['ok'=>false,'error'=>['code'=>$code,'message'=>$message,'requestId'=>$requestId]],$status);}
catch(\Throwable $e){$previous=$e->getPrevious();$dbConnectionFailure=$e instanceof \RuntimeException && $previous instanceof \PDOException;error_log('[ServiceYar]['.$requestId.'] INTERNAL_ERROR');if($dbConnectionFailure){Response::json(['ok'=>false,'error'=>['code'=>'DATABASE_CONNECTION_FAILED','message'=>'اتصال به پایگاه داده برقرار نشد؛ نام دیتابیس و نام کاربری و رمز عبور تنظیمات DB را بررسی کنید. شناسه پیگیری: '.$requestId,'requestId'=>$requestId]],500);}Response::json(['ok'=>false,'error'=>['code'=>'INTERNAL_ERROR','message'=>'خطای داخلی سامانه. شناسه پیگیری: '.$requestId,'requestId'=>$requestId]],500);}
