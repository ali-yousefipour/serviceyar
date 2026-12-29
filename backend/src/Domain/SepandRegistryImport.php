<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;
use ServiceYar\Support\Uuid;

/**
 * Explicit admin-controlled import of Sepand's TWO independent XLSX reports.
 * Company binding is by national ID, never array position or an internal ID
 * from the files. A preview + digest is mandatory before any mutation.
 */
final class SepandRegistryImport {
 private const DRIVER_HEADERS=['شناسه درخواست','نام','نام خانوادگی','کد ملی','جنسیت','شماره موبایل','شماره VIN','پلاک (دو رقم)','پلاک (حرف)','پلاک (سه رقم)','پلاک (ایران)','نام شرکت','شناسه ملی شرکت','وضعیت'];
 private const CAR_HEADERS=['p1','p2_letter','p3','p4_iran','driver_national_code','vin','type','system','tip','make_year','capacity','fuel_type','color','engine_number','chassis_number','insurance_number','student_national_code','co_national_id'];

 public static function clean(mixed $value): string {
  $s=trim(strtr((string)$value,['ي'=>'ی','ك'=>'ک','‌'=>' ','۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']));
  return preg_replace('/\s+/u',' ',$s)??$s;
 }
 public static function identity(mixed $value): string {return preg_replace('/\D/','',self::clean($value))??'';}
 private static function status(mixed $raw): string {
  return match(self::clean($raw)){
   'تأیید شده','تایید شده'=>'approved','رد شده'=>'rejected','در حال بررسی'=>'pending',
   default=>'unknown'
  };
 }
 public static function upload(array $file,string $label): string {
  if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($file['tmp_name']??'')))
   throw new AuthException(422,'فایل '.$label.' بارگذاری نشده است.','SEPAND_FILE_REQUIRED');
  $size=(int)($file['size']??0);
  if($size<100||$size>8*1024*1024||strtolower(pathinfo((string)($file['name']??''),PATHINFO_EXTENSION))!=='xlsx')
   throw new AuthException(422,'فایل '.$label.' باید XLSX و کمتر از ۸ مگابایت باشد.','SEPAND_FILE_INVALID');
  $path=(string)$file['tmp_name'];
  $zip=new \ZipArchive();
  if($zip->open($path)!==true)throw new AuthException(422,'فایل '.$label.' اکسل معتبر نیست.','SEPAND_XLSX_INVALID');
  $stat=$zip->statName('xl/worksheets/sheet1.xml');$zip->close();
  if(!$stat||($stat['size']??0)>45*1024*1024)throw new AuthException(422,'ساختار اکسل '.$label.' معتبر یا قابل پردازش نیست.','SEPAND_XLSX_INVALID');
  return $path;
 }
 /** XLSX row reader: first sheet, inline/shared strings, bounded streaming. */
 public static function rows(string $path,array $required,int $maxRows=12000): array {
  $zip=new \ZipArchive();$zip->open($path);
  $shared=[];
  if(($xml=$zip->getFromName('xl/sharedStrings.xml'))!==false){
   $reader=new \XMLReader();$reader->XML($xml,null,LIBXML_NONET);
   while($reader->read())if($reader->nodeType===\XMLReader::ELEMENT&&$reader->localName==='si'){
    $node=simplexml_load_string($reader->readOuterXml(),'SimpleXMLElement',LIBXML_NONET);
    $text='';if($node)foreach($node->xpath('.//*[local-name()="t"]')?:[] as $item)$text.=(string)$item;
    // readOuterXml does not advance the reader. Let read() traverse to
    // the following <si>; calling next('si') here skips every other entry.
    $shared[]=$text;
   }$reader->close();unset($xml);
  }
  $zip->close();
  $uri='zip://'.$path.'#xl/worksheets/sheet1.xml';
  $reader=new \XMLReader();
  if(!$reader->open($uri,null,LIBXML_NONET))throw new AuthException(422,'خواندن شیت اکسل ممکن نیست.','SEPAND_XLSX_INVALID');
  $headers=null;$results=[];$rowNumber=0;
  while($reader->read())if($reader->nodeType===\XMLReader::ELEMENT&&$reader->localName==='row'){
   $rowNumber=(int)$reader->getAttribute('r');
   $element=simplexml_load_string($reader->readOuterXml(),'SimpleXMLElement',LIBXML_NONET);
   $cells=[];if($element)foreach($element->xpath('./*[local-name()="c"]')?:[] as $cell){
    $pos=(string)$cell['r'];preg_match('/^[A-Z]+/',$pos,$m);$col=$m[0]??'';
    $type=(string)$cell['t'];$raw='';
    if($type==='inlineStr'){
     foreach($cell->xpath('./*[local-name()="is"]//*[local-name()="t"]')?:[] as $t)$raw.=(string)$t;
    }else{
     $value=$cell->xpath('./*[local-name()="v"]')?:[];$raw=(string)($value[0]??'');
     if($type==='s')$raw=$shared[(int)$raw]??'';
    }
    $cells[$col]=self::clean($raw);
   }
   if(!$headers){$headers=$cells;foreach($required as $col=>$expected)if(($headers[$col]??null)!==$expected)throw new AuthException(422,'ستون '.$expected.' در فایل اکسل موجود نیست.','SEPAND_HEADERS_INVALID');continue;}
   if(!array_filter($cells,static fn($v)=>$v!==''))continue;
   if(count($results)>=$maxRows)throw new AuthException(422,'تعداد ردیف‌های فایل بیش از حد مجاز است.','SEPAND_FILE_TOO_LARGE');
   $results[]=['line'=>$rowNumber,'fields'=>$cells];
  }$reader->close();
  return $results;
 }
 private static function agency(PDO $pdo): array {
  $all=$pdo->query('SELECT id,name,sepand_national_id FROM agencies')->fetchAll(PDO::FETCH_ASSOC);
  $names=[];$codes=[];$byId=[];$options=[];
  foreach($all as $company){
   $id=(int)$company['id'];$key=self::clean($company['name']);
   $names[$key][]=$id;
   $national=self::identity($company['sepand_national_id']??'');
   if($national!=='')$codes[$national][]=$id;
   $byId[$id]=['name'=>$key,'nationalId'=>$national];
   $options[]=['id'=>$id,'name'=>$company['name'],'nationalId'=>$company['sepand_national_id']];
  }
  return [$names,$codes,$byId,$options];
 }
 private static function mapCompanies(array $companyNames,array $names,array $codes,array $byId,array $options,array $binding=[]): array {
  $mapped=[];$unmatched=[];$companiesToCreate=[];$used=[];
  foreach($companyNames as $national=>$sourceNames){
   $sourceNames=array_map('strval',array_values(array_filter(array_keys($sourceNames),static fn($name):bool=>(string)$name!=='')));
   $name=count($sourceNames)===1?$sourceNames[0]:'';
   if(preg_match('/^[0-9]{11}$/D',(string)$national)!==1){$unmatched[]=['nationalId'=>(string)$national,'name'=>$name,'canMap'=>false,'reason'=>'شناسه ملی شرکت باید ۱۱ رقم باشد؛ فایل را اصلاح کنید.'];continue;}
   $id=null;$codeMatches=$codes[$national]??[];
   if(count($codeMatches)===1)$id=$codeMatches[0];
   elseif(count($codeMatches)>1)$id=null;
   elseif($name!==''){
    $candidates=$names[$name]??[];
    if(count($candidates)===1){$candidate=(int)$candidates[0];$existingNational=$byId[$candidate]['nationalId']??'';
     if($existingNational===''||$existingNational===$national)$id=$candidate;
    }
    elseif(count($candidates)===0&&mb_strlen($name,'UTF-8')<=255)$companiesToCreate[$national]=['nationalId'=>(string)$national,'name'=>$name];
   }
   if(isset($binding[$national])){
    $chosen=(int)$binding[$national];
    if(!in_array($chosen,array_column($options,'id'),true))throw new AuthException(422,'شناسه شرکت انتخاب‌شده معتبر نیست.','SEPAND_AGENCY_INVALID');
    $chosenCodes=array_map('strval',array_filter(array_keys($codes),static fn($code):bool=>in_array($chosen,$codes[$code],true)));
    if($chosenCodes&&!in_array((string)$national,$chosenCodes,true))throw new AuthException(409,'این شرکت قبلاً با شناسه ملی دیگری در سپند مرتبط شده است.','SEPAND_AGENCY_IDENTITY_CONFLICT');
    $id=$chosen;unset($companiesToCreate[$national]);
   }
   if($id&&isset($used[$id])&&$used[$id]!==$national)throw new AuthException(409,'دو شناسه ملی مختلف به یک شرکت متصل شده‌اند.','SEPAND_AGENCY_CONFLICT');
   if($id){$mapped[$national]=$id;$used[$id]=$national;}
   elseif(!isset($companiesToCreate[$national]))$unmatched[]=['nationalId'=>(string)$national,'name'=>$name,'canMap'=>true,'reason'=>count($sourceNames)>1?'نام شرکت در فایل متعارض است.':'نام شرکت در فایل موجود نیست یا تطبیق نام مبهم است.'];
  }
  return ['mapped'=>$mapped,'unmatched'=>$unmatched,'companiesToCreate'=>$companiesToCreate];
 }
 private static function createAgency(PDO $pdo,string $name,string $national): array {
  $name=self::clean($name);$national=self::identity($national);
  if($name===''||mb_strlen($name,'UTF-8')>255||preg_match('/^[0-9]{11}$/D',$national)!==1)
   throw new AuthException(422,'نام و شناسه ملی ۱۱ رقمی برای ساخت شرکت الزامی است.','SEPAND_AGENCY_SOURCE_INVALID');
  $find=$pdo->prepare('SELECT id FROM agencies WHERE sepand_national_id=? LIMIT 2 FOR UPDATE');$find->execute([$national]);$matches=$find->fetchAll(PDO::FETCH_COLUMN);
  if(count($matches)>1)throw new AuthException(409,'شناسه ملی شرکت در دیتابیس یکتا نیست؛ واردسازی متوقف شد.','SEPAND_AGENCY_IDENTITY_CONFLICT');
  if($matches)return ['id'=>(int)$matches[0],'created'=>false];
  $create=$pdo->prepare('INSERT INTO agencies(uuid,name,sepand_national_id) VALUES(?,?,?)');$create->execute([Uuid::v4(),$name,$national]);
  return ['id'=>(int)$pdo->lastInsertId(),'created'=>true];
 }
 public static function run(int $user,array $files,bool $apply,array $binding=[],string $expectedDigest='',string $progressId=''): array {
  if(!Authorization::isSuperAdmin($user))throw new AuthException(403,'فقط ادمین کل می‌تواند اطلاعات سپند را وارد کند.','SUPER_ADMIN_REQUIRED');
  $driversPath=self::upload($files['drivers']??[],'رانندگان');
  $carsPath=self::upload($files['vehicles']??[],'خودروها');
  $digest=hash('sha256',hash_file('sha256',$driversPath).':'.hash_file('sha256',$carsPath));
  if($apply&&!hash_equals($digest,$expectedDigest))throw new AuthException(409,'فایل‌ها از زمان پیش‌نمایش تغییر کرده‌اند؛ پیش‌نمایش جدید بگیرید.','SEPAND_PREVIEW_STALE');
  $drivers=self::rows($driversPath,array_combine(range('A','N'),self::DRIVER_HEADERS));
  $cars=self::rows($carsPath,array_combine(range('A','R'),self::CAR_HEADERS));
  $pdo=Connection::get();SepandSchemaMaintenance::requireReady($pdo);[$names,$codes,$byId,$options]=self::agency($pdo);
  $companyNames=[];
  foreach($drivers as $record){
   $c=$record['fields'];$national=self::identity($c['M']??'');
   if($national!=='')$companyNames[$national][self::clean($c['L']??'')]=true;
  }
  $companyPlan=self::mapCompanies($companyNames,$names,$codes,$byId,$options,$binding);
  $mapped=$companyPlan['mapped'];$unmatched=$companyPlan['unmatched'];$companiesToCreate=$companyPlan['companiesToCreate'];
  foreach(array_keys($companiesToCreate) as $index=>$national)$mapped[$national]=-(int)$index-1;
  $counts=['driversSource'=>count($drivers),'vehiclesSource'=>count($cars),'companiesCreated'=>0,'driversCreated'=>0,'driversUpdated'=>0,
    'vehiclesCreated'=>0,'vehiclesUpdated'=>0,'driversSkipped'=>0,'vehiclesSkipped'=>0];
  $progressTotal=count($drivers)+count($cars);$progressDone=0;
  $pushProgress=static function(string $phase,int $percent)use($user,$progressId,&$progressDone,&$progressTotal,&$counts):void{
   if($progressId==='')return;
   $written=(int)$counts['companiesCreated']+(int)$counts['driversCreated']+(int)$counts['driversUpdated']+(int)$counts['vehiclesCreated']+(int)$counts['vehiclesUpdated'];
   SepandImportProgress::write($user,$progressId,['phase'=>$phase,'percent'=>$percent,'total'=>$progressTotal,'processed'=>$progressDone,'imported'=>$written,'remaining'=>max(0,$progressTotal-$progressDone)]);
  };
  $pushProgress('خواندن و تطبیق شرکت‌ها',3);
  $issues=[];$addIssue=static function($kind,$line,$message)use(&$issues){
   if(count($issues)<250)$issues[]=['type'=>$kind,'line'=>$line,'message'=>$message];
  };
  $driverIndex=[];$carIndex=[];
  foreach($drivers as $r){
   $c=$r['fields'];$key=self::identity($c['M']??'').':'.self::identity($c['D']??'');
   if(array_key_exists($key,$driverIndex)){$driverIndex[$key]=null;$counts['driversSkipped']++;$addIssue('drivers',$r['line'],'کد ملی راننده در شرکت تکراری است؛ بررسی دستی لازم است.');}
   elseif(!str_ends_with($key,':'))$driverIndex[$key]=$r;
  }
  foreach($cars as $r){
   $c=$r['fields'];$key=self::identity($c['R']??'').':'.self::clean($c['F']??'');
   if(array_key_exists($key,$carIndex)){$carIndex[$key]=null;$counts['vehiclesSkipped']++;$addIssue('vehicles',$r['line'],'VIN در گزارش خودروهای شرکت تکراری است؛ بررسی دستی لازم است.');}
   elseif(!str_ends_with($key,':'))$carIndex[$key]=$r;
  }
  $progressTotal=count($driverIndex)+count($carIndex);
  if($apply&&$unmatched)throw new AuthException(422,'برای شرکت‌های بدون نام یا دارای تطبیق مبهم، ابتدا شرکت متناظر را در پیش‌نمایش انتخاب کنید.','SEPAND_AGENCIES_UNMATCHED');
  if($apply){
   $existing=$pdo->prepare('SELECT id FROM sepand_import_runs WHERE file_hash=?');$existing->execute([$digest]);
   if($existing->fetchColumn())return ['alreadyImported'=>true,'digest'=>$digest,'counts'=>$counts,'companies'=>$options,'unmatched'=>$unmatched,'issues'=>[]];
   set_time_limit(180);$pdo->beginTransaction();
  }
  try{
   if($apply){
    foreach($companiesToCreate as $national=>$company){
     $created=self::createAgency($pdo,$company['name'],$company['nationalId']);$mapped[$national]=$created['id'];$counts['companiesCreated']+=(int)$created['created'];
    }
   }
   // Match vehicles with VIN first, then plate if the VIN has not been stored yet.
   $findVin=$pdo->prepare('SELECT id FROM vehicles WHERE agency_id=? AND vin=? LIMIT 2');
   $findPlate=$pdo->prepare('SELECT id FROM vehicles WHERE agency_id=? AND plate=? LIMIT 2');
   // Old vehicle plates often use spacing, Persian digits or a different
   // separator. Keep a scoped canonical index so importing Sepand cannot
   // create a blank-class duplicate and reassign the existing driver.
   $registered=$pdo->query('SELECT id,agency_id,plate,vin FROM vehicles')->fetchAll(PDO::FETCH_ASSOC);
   $normalizedPlates=[];$registeredVins=[];
   foreach($registered as $registeredVehicle){
    $key=(int)$registeredVehicle['agency_id'].':'.VehicleTariffClassRecovery::plateKey($registeredVehicle['plate']);
    $normalizedPlates[$key][]=(int)$registeredVehicle['id'];
    $registeredVins[(int)$registeredVehicle['id']]=strtoupper(trim((string)($registeredVehicle['vin']??'')));
   }
   $vehicleProgressDone=0;
   $insertVehicle=$pdo->prepare('INSERT INTO vehicles(agency_id,plate,capacity,model,vin,plate_part_1,plate_letter,plate_part_3,plate_iran,vehicle_type,vehicle_system,vehicle_trim,make_year,fuel_type,color,engine_number,chassis_number,insurance_number) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
   $updateVehicle=$pdo->prepare('UPDATE vehicles SET vin=?,plate_part_1=?,plate_letter=?,plate_part_3=?,plate_iran=?,vehicle_type=?,vehicle_system=?,vehicle_trim=?,make_year=?,fuel_type=?,color=?,engine_number=?,chassis_number=?,insurance_number=? WHERE id=? AND agency_id=?');
   $vehicleIds=[];
   foreach($carIndex as $key=>$r){
    $progressDone++;$vehicleProgressDone++;if($vehicleProgressDone%25===0||$vehicleProgressDone===count($carIndex))$pushProgress('بررسی و ثبت خودروها',5+(int)floor(40*$vehicleProgressDone/max(1,count($carIndex))));
    if(!$r)continue;$c=$r['fields'];$company=self::identity($c['R']??'');
    if(!isset($mapped[$company])){$counts['vehiclesSkipped']++;continue;}
    $aid=$mapped[$company];$vin=self::clean($c['F']??'');
    $p1=self::identity($c['A']??'');$letter=self::clean($c['B']??'');$p3=self::identity($c['C']??'');$p4=self::identity($c['D']??'');
    if(!preg_match('/^[0-9]{2}$/',$p1)||!preg_match('/^[0-9]{3}$/',$p3)||!preg_match('/^[0-9]{2}$/',$p4)||!$letter||!$vin){$counts['vehiclesSkipped']++;$addIssue('vehicles',$r['line'],'VIN یا اجزای پلاک ناقص است.');continue;}
    $plate=$p1.$letter.$p3.'-'.$p4;
    $findVin->execute([$aid,$vin]);$matches=$findVin->fetchAll(PDO::FETCH_COLUMN);
    if(!$matches){$findPlate->execute([$aid,$plate]);$matches=$findPlate->fetchAll(PDO::FETCH_COLUMN);}
    if(!$matches)$matches=$normalizedPlates[$aid.':'.VehicleTariffClassRecovery::plateKey($plate)]??[];
    if(count($matches)>1){$counts['vehiclesSkipped']++;$addIssue('vehicles',$r['line'],'چند خودروی همسان در شرکت ثبت شده‌اند.');continue;}
    if($matches){
     $oldVin=$registeredVins[(int)$matches[0]]??'';
     if($oldVin!==''&&$oldVin!==strtoupper($vin)){
      $counts['vehiclesSkipped']++;
      $addIssue('vehicles',$r['line'],'VIN خودرو با پلاک یکسان در دیتابیس مغایرت دارد؛ برای جلوگیری از انتساب اشتباه، خودرو بروزرسانی نشد.');
      continue;
     }
    }
    $capacity=(int)($c['K']??4);if($capacity<1||$capacity>200)$capacity=4;
    $year=(int)($c['J']??0);if($year<1300||$year>1600)$year=null;
    $common=[$vin,$p1,$letter,$p3,$p4,$c['G']??null,$c['H']??null,$c['I']??null,$year,$c['L']??null,$c['M']??null,$c['N']??null,$c['O']??null,$c['P']??null];
    if($matches){
     $vid=(int)$matches[0];$counts['vehiclesUpdated']++;
     if($apply)$updateVehicle->execute([...$common,$vid,$aid]);
    }else{
     $counts['vehiclesCreated']++;$vid=0;
     if($apply){$insertVehicle->execute([$aid,$plate,$capacity,trim(($c['H']??'').' '.($c['I']??'')),...$common]);$vid=(int)$pdo->lastInsertId();
      $normalizedPlates[$aid.':'.VehicleTariffClassRecovery::plateKey($plate)][]=$vid;
     }
    }
    $vehicleIds[$company.':'.$vin]=$vid;
   }
   if(count($carIndex)>0)$pushProgress('بررسی و ثبت خودروها',45);
   $findDriver=$pdo->prepare('SELECT id FROM drivers WHERE agency_id=? AND national_code=? LIMIT 2');
   $createDriver=$pdo->prepare('INSERT INTO drivers(uuid,agency_id,first_name,last_name,national_code,mobile,status,vehicle_id,gender,sepand_request_id,sepand_status,sepand_status_updated_at) VALUES(?,?,?,?,?,?,"pending",?,?,?, ?,NOW())');
   $updateDriver=$pdo->prepare('UPDATE drivers SET mobile=COALESCE(NULLIF(?, ""),mobile),gender=?,sepand_request_id=?,sepand_status=?,sepand_status_updated_at=NOW(),vehicle_id=CASE WHEN ? > 0 THEN ? ELSE vehicle_id END WHERE id=? AND agency_id=?');
   $setCarStatus=$pdo->prepare('UPDATE vehicles SET sepand_status=?,sepand_status_updated_at=NOW() WHERE id=? AND agency_id=?');
   $driverProgressDone=0;
   foreach($driverIndex as $key=>$r){
    $progressDone++;$driverProgressDone++;if($driverProgressDone%25===0||$driverProgressDone===count($driverIndex))$pushProgress('بررسی و ثبت رانندگان',45+(int)floor(45*$driverProgressDone/max(1,count($driverIndex))));
    if(!$r)continue;$c=$r['fields'];$company=self::identity($c['M']??'');
    if(!isset($mapped[$company])){$counts['driversSkipped']++;continue;}
    $aid=$mapped[$company];$identity=self::identity($c['D']??'');$status=self::status($c['N']??'');
    if(strlen($identity)!==10||$status==='unknown'){$counts['driversSkipped']++;$addIssue('drivers',$r['line'],'کد ملی یا وضعیت سپند نامعتبر است.');continue;}
    $vin=self::clean($c['G']??'');$vid=(int)($vehicleIds[$company.':'.$vin]??0);
    $findDriver->execute([$aid,$identity]);$matches=$findDriver->fetchAll(PDO::FETCH_COLUMN);
    if(count($matches)>1){$counts['driversSkipped']++;$addIssue('drivers',$r['line'],'چند راننده با یک کد ملی در شرکت ثبت شده‌اند.');continue;}
    $gender=self::clean($c['E']??'')==='خانم'?'female':(self::clean($c['E']??'')==='آقا'?'male':null);
    if($matches){
     $counts['driversUpdated']++;
     if($apply)$updateDriver->execute([$c['F']??'', $gender,$c['A']??null,$status,$vid,$vid,(int)$matches[0],$aid]);
    }else{
     $counts['driversCreated']++;
     if($apply)$createDriver->execute([Uuid::v4(),$aid,$c['B'],$c['C'],$identity,$c['F']??null,$vid?:null,$gender,$c['A']??null,$status]);
    }
    if($apply&&$vid)$setCarStatus->execute([$status,$vid,$aid]);
   }
   if($apply){
    $pushProgress('نهایی‌سازی تراکنش',96);
    // Never replace a known class from the Sepand report (no class exists
    // there). Restore only blank classes with unanimous historical evidence.
    $counts['vehicleClassesRecovered']=VehicleTariffClassRecovery::recoverKnownClasses($pdo);
    foreach($mapped as $national=>$id){
     $pdo->prepare('UPDATE agencies SET sepand_national_id=? WHERE id=? AND (sepand_national_id IS NULL OR sepand_national_id=?)')
      ->execute([$national,$id,$national]);
    }
    $pdo->prepare('INSERT INTO sepand_import_runs(file_hash,performed_by,source_driver_rows,source_vehicle_rows,driver_created,driver_updated,vehicle_created,vehicle_updated,skipped_rows,report_json) VALUES(?,?,?,?,?,?,?,?,?,?)')
     ->execute([$digest,$user,count($drivers),count($cars),$counts['driversCreated'],$counts['driversUpdated'],$counts['vehiclesCreated'],$counts['vehiclesUpdated'],$counts['driversSkipped']+$counts['vehiclesSkipped'],json_encode(['issues'=>$issues,'companiesCreated'=>$counts['companiesCreated']],JSON_UNESCAPED_UNICODE)]);
    $pdo->commit();
    $pushProgress('ثبت نهایی شد',99);
   }
  }catch(\Throwable $e){if($apply&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
  return ['digest'=>$digest,'applied'=>$apply,'counts'=>$counts,'companies'=>$options,'unmatched'=>$unmatched,
   'companiesToCreate'=>$apply?[]:array_values($companiesToCreate),'issues'=>$issues,'issueLimit'=>250];
 }
}
