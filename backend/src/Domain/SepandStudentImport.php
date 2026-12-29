<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;
use ServiceYar\Support\Uuid;

/** Safe import of Sepand student rosters whose source does not include names. */
final class SepandStudentImport {
 private const HEADERS=[
  'student_national_code','parent_mobile_number','address','gender','grade',
  'service_request_status','watchful','service_type','close_service','exceptional_student',
  'tavan_yab','car_type','school_code','school_name','co_national_id','driver_national_code'
 ];
 private const MAX_ROWS=40000;

 private static function clean(mixed $value): string {return SepandRegistryImport::clean($value);}
 private static function identity(mixed $value): string {return SepandRegistryImport::identity($value);}
 private static function key(mixed $value): string {
  $value=mb_strtolower(self::clean($value),'UTF-8');
  return preg_replace('/[\s\x{200c}\x{200f}\x{202a}-\x{202e}]+/u','',$value)??$value;
 }
 private static function mobile(string $value): ?string {
  $value=self::identity($value);
  if(str_starts_with($value,'98')&&strlen($value)===12)$value='0'.substr($value,2);
  if(strlen($value)===10&&str_starts_with($value,'9'))$value='0'.$value;
  return preg_match('/^09[0-9]{9}$/D',$value)?$value:null;
 }
 private static function gender(string $value): ?string {
  return match(self::clean($value)){'خانم','زن','female'=>'female','آقا','مرد','male'=>'male',default=>null};
 }
 private static function validCode(string $value): bool {
  if(preg_match('/^[0-9]{10}$/D',$value)!==1||preg_match('/^([0-9])\1{9}$/D',$value))return false;
  $sum=0;for($i=0;$i<9;$i++)$sum+=(int)$value[$i]*(10-$i);
  $remainder=$sum%11;$check=$remainder<2?$remainder:11-$remainder;
  return (int)$value[9]===$check;
 }
 private static function issue(array &$issues,string $type,int $line,string $message): void {
  if(count($issues)<250)$issues[]=['type'=>$type,'line'=>$line,'message'=>$message];
 }
 private static function maps(PDO $pdo,array $rows): array {
  $agencies=[];
  foreach($pdo->query('SELECT id,sepand_national_id FROM agencies')->fetchAll(PDO::FETCH_ASSOC) as $row){
   $code=self::identity($row['sepand_national_id']??'');if($code!=='')$agencies[$code][]=(int)$row['id'];
  }
  $schoolsByAgency=[];$schoolsGlobal=[];
  foreach($pdo->query('SELECT id,agency_id,code,name,is_active FROM schools')->fetchAll(PDO::FETCH_ASSOC) as $row){
   $item=['id'=>(int)$row['id'],'agencyId'=>(int)$row['agency_id'],'code'=>self::key($row['code']??''),'name'=>self::key($row['name']??''),'active'=>(int)$row['is_active']===1];
   $schoolsByAgency[$item['agencyId']][]=$item;$schoolsGlobal[]=$item;
  }
  $students=[];
  $codes=[];foreach($rows as $record){$code=self::identity($record['fields']['A']??'');if(self::validCode($code))$codes[$code]=true;}
  foreach(array_chunk(array_keys($codes),500) as $batch){
   $marks=implode(',',array_fill(0,count($batch),'?'));
   $query=$pdo->prepare('SELECT id,agency_id,school_id,national_code,first_name,last_name,mobile,address,grade,gender FROM students WHERE deleted_at IS NULL AND national_code IN ('.$marks.')');
   $query->execute($batch);
   foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){$code=self::identity($row['national_code']);if($code!=='')$students[$code][]=$row;}
  }
  return [$agencies,$schoolsByAgency,$schoolsGlobal,$students];
 }
 private static function resolveSchool(array $schools,string $code,string $name): array {
  $code=self::key($code);$name=self::key($name);
  $byCode=$code===''?[]:array_values(array_filter($schools,static fn(array $school):bool=>self::key($school['code']??'')===$code));
  $byName=$name===''?[]:array_values(array_filter($schools,static fn(array $school):bool=>self::key($school['name']??'')===$name));
  if($code!==''&&$name!==''){
   // A school name may legitimately be shared by multiple schools. Resolve
   // the exact code+name pair inside the already-scoped agency before treating
   // either individual field's non-uniqueness as a conflict.
   $exact=array_values(array_filter($byCode,static fn(array $school):bool=>self::key($school['name']??'')===$name));
   if(count($exact)===1)return ['status'=>'existing','school'=>$exact[0]];
   if(!$byCode&&!$byName)return ['status'=>'create'];
   return ['status'=>'conflict'];
  }
  if($code!=='')return count($byCode)===1?['status'=>'existing','school'=>$byCode[0]]:['status'=>count($byCode)>1?'conflict':'missing'];
  if($name!==''){
   if(count($byName)===1)return ['status'=>'existing','school'=>$byName[0]];
   return ['status'=>count($byName)>1?'conflict':'create'];
  }
  return ['status'=>'missing'];
 }
 private static function persistSchools(PDO $pdo,array $schoolsToCreate): array {
  $lockAgency=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
  $createSchool=$pdo->prepare('INSERT INTO schools(uuid,agency_id,name,code,is_active) VALUES(?,?,?,?,1)');
  $schoolIdByRef=[];$created=0;
  foreach($schoolsToCreate as $virtualId=>$schoolSpec){
   $lockAgency->execute([$schoolSpec['agencyId']]);
   if(!$lockAgency->fetchColumn())throw new AuthException(409,'شرکت مدرسهٔ جدید دیگر در دسترس نیست؛ پیش‌نمایش تازه بگیرید.','SEPAND_PREVIEW_STALE');
   $current=$pdo->prepare('SELECT id,agency_id,code,name,is_active FROM schools WHERE agency_id=? FOR UPDATE');$current->execute([$schoolSpec['agencyId']]);
   $rows=array_map(static fn(array $row):array=>['id'=>(int)$row['id'],'agencyId'=>(int)$row['agency_id'],'code'=>self::key($row['code']??''),'name'=>self::key($row['name']??''),'active'=>(int)$row['is_active']===1],$current->fetchAll(PDO::FETCH_ASSOC));
   $resolved=self::resolveSchool($rows,$schoolSpec['code'],$schoolSpec['name']);
   if($resolved['status']==='existing'){
    if(empty($resolved['school']['active']))throw new AuthException(409,'مدرسهٔ مقصد در فاصلهٔ پیش‌نمایش غیرفعال شده است.','SEPAND_PREVIEW_STALE');
    $schoolIdByRef[$virtualId]=(int)$resolved['school']['id'];continue;
   }
   if($resolved['status']!=='create')throw new AuthException(409,'اطلاعات مدرسه از زمان پیش‌نمایش تغییر کرده است؛ پیش‌نمایش تازه بگیرید.','SEPAND_PREVIEW_STALE');
   $createSchool->execute([Uuid::v4(),$schoolSpec['agencyId'],$schoolSpec['name'],$schoolSpec['code']!==''?$schoolSpec['code']:null]);
   $schoolIdByRef[$virtualId]=(int)$pdo->lastInsertId();$created++;
  }
  return ['ids'=>$schoolIdByRef,'created'=>$created];
 }
 private static function plan(PDO $pdo,array $rows,?callable $onProgress=null): array {
  [$agencies,$schoolsByAgency,$schoolsGlobal,$students]=self::maps($pdo,$rows);
  $frequency=[];
  foreach($rows as $record){$code=self::identity($record['fields']['A']??'');if(self::validCode($code))$frequency[$code]=($frequency[$code]??0)+1;}
  $counts=['sourceRows'=>count($rows),'existingMatched'=>0,'existingWouldUpdate'=>0,'newCreated'=>0,'schoolsToCreate'=>0,'unchanged'=>0,'skipped'=>0,
   'invalidCode'=>0,'duplicateSource'=>0,'ambiguousExisting'=>0,'unmatched'=>0,'contextMismatch'=>0,'invalidFields'=>0];
  $issues=[];$actions=[];$schoolsToCreate=[];
  $rowIndex=0;$rowTotal=count($rows);
  foreach($rows as $record){
   $rowIndex++;
   if($onProgress!==null&&($rowIndex%25===0||$rowIndex===$rowTotal))$onProgress($rowIndex-1,$rowTotal,$counts);
   $line=(int)$record['line'];$c=$record['fields'];$code=self::identity($c['A']??'');
   if(!self::validCode($code)){$counts['skipped']++;$counts['invalidCode']++;self::issue($issues,'invalid',$line,'کد ملی دانش‌آموز معتبر نیست.');continue;}
   if(($frequency[$code]??0)>1){$counts['skipped']++;$counts['duplicateSource']++;self::issue($issues,'duplicate',$line,'کد ملی در فایل چند بار آمده است؛ همهٔ ردیف‌های تکراری کنار گذاشته شدند.');continue;}
   $matches=$students[$code]??[];
   if(count($matches)>1){$counts['skipped']++;$counts['ambiguousExisting']++;self::issue($issues,'ambiguous',$line,'چند پرونده با این کد ملی پیدا شد؛ تطبیق دستی لازم است.');continue;}
   $companyCode=self::identity($c['O']??'');$schoolCodeSource=self::clean($c['M']??'');$schoolNameSource=self::clean($c['N']??'');
   $schoolCode=self::key($schoolCodeSource);$schoolName=self::key($schoolNameSource);
   if($companyCode!==''&&preg_match('/^[0-9]{11}$/D',$companyCode)!==1){$counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'context',$line,'شناسه ملی شرکت معتبر نیست.');continue;}
   $agencyId=0;
   if($companyCode!==''){
    $companyMatches=$agencies[$companyCode]??[];
    if(count($companyMatches)!==1){$counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'context',$line,'شناسه شرکت در سامانه پیدا نشد یا یکتا نیست؛ فایل دانش‌آموزان نام شرکت ندارد و امکان ساخت امن شرکت نیست. ابتدا گزارش رانندگان سپند را وارد کنید.');continue;}
    $agencyId=$companyMatches[0];
   }elseif(count($matches)===1){
    // The source often omits company identity for students already known to
    // ServiceYar. Scope school lookup from the unique national-code match;
    // a global lookup can reject a valid school duplicated across companies.
    $agencyId=(int)$matches[0]['agency_id'];
   }
   $school=null;
   if($schoolCode!==''||$schoolName!==''){
    if(mb_strlen($schoolCode,'UTF-8')>80||mb_strlen($schoolName,'UTF-8')>255){$counts['skipped']++;$counts['invalidFields']++;self::issue($issues,'school',$line,'کد یا نام مدرسه از حد مجاز طولانی‌تر است.');continue;}
    $pool=$agencyId>0?($schoolsByAgency[$agencyId]??[]):$schoolsGlobal;
    $resolved=self::resolveSchool($pool,$schoolCode,$schoolName);
    if($resolved['status']==='existing')$school=$resolved['school'];
    elseif($resolved['status']==='create'){
     if($agencyId<1||$schoolName===''){$counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'school',$line,'برای ساخت مدرسه، شرکت و نام مدرسه باید مشخص باشند.');continue;}
     $virtualId=-(count($schoolsToCreate)+1);
     $school=['id'=>$virtualId,'agencyId'=>$agencyId,'code'=>$schoolCode,'name'=>$schoolName,'active'=>true];
     $schoolsToCreate[$virtualId]=['agencyId'=>$agencyId,'code'=>$schoolCodeSource,'name'=>$schoolNameSource];
     $schoolsByAgency[$agencyId][]=$school;$schoolsGlobal[]=$school;
    }else{
     $counts['skipped']++;$counts['contextMismatch']++;
     self::issue($issues,'school',$line,$resolved['status']==='conflict'?'کد یا نام مدرسه با یک پروندهٔ دیگر تعارض دارد؛ مدرسهٔ تکراری ساخته نشد.':'اطلاعات مدرسه برای تطبیق یا ساخت کامل نیست.');continue;
    }
    if((int)$school['agencyId']!==$agencyId&&$agencyId!==0){$counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'context',$line,'مدرسه و شرکت فایل با هم سازگار نیستند.');continue;}
    if($agencyId===0)$agencyId=(int)$school['agencyId'];
    if(empty($school['active'])){$counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'school',$line,'مدرسهٔ متناظر غیرفعال است؛ برای آن مدرسهٔ تکراری ساخته نشد.');continue;}
   }
   $sourceMobile=self::clean($c['B']??'');$mobile=$sourceMobile===''?null:self::mobile($sourceMobile);
   if($sourceMobile!==''&&$mobile===null){$counts['skipped']++;$counts['invalidFields']++;self::issue($issues,'field',$line,'شماره همراه والد معتبر نیست.');continue;}
   $sourceGender=self::clean($c['D']??'');$gender=$sourceGender===''?null:self::gender($sourceGender);
   if($sourceGender!==''&&$gender===null){$counts['skipped']++;$counts['invalidFields']++;self::issue($issues,'field',$line,'مقدار جنسیت شناخته‌شده نیست.');continue;}
   $address=self::clean($c['C']??'');$grade=self::clean($c['E']??'');
   if(mb_strlen($address,'UTF-8')>2000||mb_strlen($grade,'UTF-8')>50){$counts['skipped']++;$counts['invalidFields']++;self::issue($issues,'field',$line,'طول نشانی یا پایه از حد مجاز بیشتر است.');continue;}
   $address=$address===''?null:$address;$grade=$grade===''?null:$grade;
   if($matches){
    $student=$matches[0];
    if($agencyId===0)$agencyId=(int)$student['agency_id'];
    if((int)$student['agency_id']!==$agencyId||($school!==null&&(int)$student['school_id']!==(int)$school['id'])){
     $counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'context',$line,'شرکت یا مدرسه فایل با پروندهٔ فعلی هم‌خوان نیست؛ پرونده جابه‌جا نشد.');continue;
    }
    $changes=[];
    foreach(['mobile'=>$mobile,'address'=>$address,'grade'=>$grade,'gender'=>$gender] as $field=>$value)
     if($value!==null&&(string)($student[$field]??'')!==$value)$changes[$field]=$value;
    $counts['existingMatched']++;
    if($changes){$counts['existingWouldUpdate']++;$actions[]=['kind'=>'update','line'=>$line,'id'=>(int)$student['id'],'agencyId'=>$agencyId,'code'=>$code,'values'=>$changes];}
    else{$counts['unchanged']++;}
    continue;
   }
   if($agencyId<1||$school===null){$counts['skipped']++;$counts['unmatched']++;self::issue($issues,'unmatched',$line,'پرونده موجود نیست و برای ساخت آن شرکت و مدرسه باید یکتا مشخص شوند.');continue;}
   $counts['newCreated']++;
   $actions[]=['kind'=>'create','line'=>$line,'agencyId'=>$agencyId,'schoolId'=>(int)$school['id'],'code'=>$code,
    'values'=>['mobile'=>$mobile,'address'=>$address,'grade'=>$grade,'gender'=>$gender]];
  }
  $counts['schoolsToCreate']=count($schoolsToCreate);
  if($onProgress!==null)$onProgress($rowTotal,$rowTotal,$counts);
  return ['counts'=>$counts,'issues'=>$issues,'actions'=>$actions,'schoolsToCreate'=>$schoolsToCreate];
 }
 public static function run(int $user,array $file,bool $apply,string $expectedDigest='',string $progressId=''): array {
  if(!Authorization::isSuperAdmin($user))throw new AuthException(403,'فقط ادمین کل می‌تواند فایل دانش‌آموزان سپند را وارد کند.','SUPER_ADMIN_REQUIRED');
  $path=SepandRegistryImport::upload($file,'دانش‌آموزان');
  $digest=hash_file('sha256',$path);
  if($apply&&($expectedDigest===''||!hash_equals($digest,$expectedDigest)))
   throw new AuthException(409,'فایل از زمان پیش‌نمایش تغییر کرده است؛ پیش‌نمایش جدید بگیرید.','SEPAND_PREVIEW_STALE');
  $required=array_combine(range('A','P'),self::HEADERS);
  $rows=SepandRegistryImport::rows($path,$required,self::MAX_ROWS);
  $pdo=Connection::get();SepandSchemaMaintenance::requireReady($pdo);
  $plan=self::plan($pdo,$rows,$progressId===''?null:static function(int $done,int $total,array $counts)use($user,$progressId,$apply):void{
   $eligible=(int)$counts['existingWouldUpdate']+(int)$counts['newCreated']+(int)$counts['schoolsToCreate'];
   SepandImportProgress::write($user,$progressId,['phase'=>'بررسی ردیف‌های دانش‌آموز','percent'=>$total>0?5+(int)floor(85*$done/$total):90,'total'=>$total,'processed'=>$done,'imported'=>$apply?0:$eligible,'remaining'=>max(0,$total-$done)]);
  });$counts=$plan['counts'];
  if(!$apply){if($progressId!=='')SepandImportProgress::write($user,$progressId,['phase'=>'پیش‌نمایش آماده شد','percent'=>98,'total'=>count($rows),'processed'=>count($rows),'imported'=>(int)$counts['newCreated']+(int)$counts['existingWouldUpdate']+(int)$counts['schoolsToCreate'],'remaining'=>(int)$counts['skipped']]);return ['digest'=>$digest,'applied'=>false,'counts'=>$counts,'issues'=>$plan['issues'],'issueLimit'=>250,
   'policy'=>'existing-by-national-code-or-create-with-unique-company-school','displayNamePolicy'=>'Students without source names are labeled دانش‌آموز سپند.'];}
  set_time_limit(180);$pdo->beginTransaction();
  try{
   $old=$pdo->prepare('SELECT id FROM sepand_student_import_runs WHERE file_hash=? LIMIT 1');
   $old->execute([$digest]);$previous=$old->fetch(PDO::FETCH_ASSOC);
   // A previous attempt may have skipped rows because their company or school
   // was not yet resolvable. The fresh plan only includes rows that are
   // currently safe to apply; identity and school checks below prevent copies.
   $persistedSchools=self::persistSchools($pdo,$plan['schoolsToCreate']);
   $schoolIdByRef=$persistedSchools['ids'];$schoolsCreated=$persistedSchools['created'];
   $writeTotal=count($plan['actions']);$writeDone=0;$writeImported=$schoolsCreated;
   if($progressId!=='')SepandImportProgress::write($user,$progressId,['phase'=>'ثبت مدرسه‌ها و پرونده‌های دانش‌آموز','percent'=>91,'total'=>$writeTotal,'processed'=>0,'imported'=>$writeImported,'remaining'=>$writeTotal]);
   $create=$pdo->prepare('INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,national_code,grade,mobile,address,gender,is_active) VALUES(?,?,?,?,?,?,?,?,?,?,1)');
   $update=$pdo->prepare('UPDATE students SET mobile=COALESCE(?,mobile),address=COALESCE(?,address),grade=COALESCE(?,grade),gender=COALESCE(?,gender) WHERE id=? AND agency_id=? AND national_code=? AND deleted_at IS NULL AND ((? IS NOT NULL AND NOT (mobile <=> ?)) OR (? IS NOT NULL AND NOT (address <=> ?)) OR (? IS NOT NULL AND NOT (grade <=> ?)) OR (? IS NOT NULL AND NOT (gender <=> ?)))');
   $appliedUpdates=0;$created=0;$skipped=$counts['skipped'];
   $existingCode=$pdo->prepare('SELECT id,agency_id FROM students WHERE national_code=? AND deleted_at IS NULL FOR UPDATE');
   $progressStep=static function()use($user,$progressId,$writeTotal,&$writeDone,&$writeImported):void{
    if($progressId===''||($writeDone%10!==0&&$writeDone!==$writeTotal))return;
    SepandImportProgress::write($user,$progressId,['phase'=>'ثبت مدرسه‌ها و پرونده‌های دانش‌آموز','percent'=>min(98,92+(int)floor(6*$writeDone/max(1,$writeTotal))),'total'=>$writeTotal,'processed'=>$writeDone,'imported'=>$writeImported,'remaining'=>max(0,$writeTotal-$writeDone)]);
   };
   foreach($plan['actions'] as $action){
    $v=$action['values'];
    if($action['kind']==='update'){
     $set=[];$conditions=[];foreach(['mobile','address','grade','gender'] as $field){$value=$v[$field]??null;$set[]=$value;$conditions[]=$value;$conditions[]=$value;}
     $update->execute([...$set,$action['id'],$action['agencyId'],$action['code'],...$conditions]);
     $changed=(int)$update->rowCount();$appliedUpdates+=$changed;$writeImported+=$changed;$writeDone++;$progressStep();continue;
    }
    // Recheck identity under lock so two concurrent imports cannot create a duplicate silently.
    $existingCode->execute([$action['code']]);$now=$existingCode->fetchAll(PDO::FETCH_ASSOC);
    if($now){$skipped++;$writeDone++;$progressStep();continue;}
    $first='دانش‌آموز';$last='سپند';
    $schoolId=$action['schoolId']<0?($schoolIdByRef[$action['schoolId']]??0):$action['schoolId'];
    if($schoolId<1)throw new AuthException(409,'مدرسهٔ پرونده از زمان پیش‌نمایش تغییر کرده است؛ پیش‌نمایش تازه بگیرید.','SEPAND_PREVIEW_STALE');
    $create->execute([Uuid::v4(),$action['agencyId'],$schoolId,$first,$last,$action['code'],$v['grade'],$v['mobile'],$v['address'],$v['gender']]);
    $created++;$writeImported++;$writeDone++;$progressStep();
   }
   $report=['issues'=>$plan['issues'],'schoolsCreated'=>$schoolsCreated,'policy'=>'existing-by-national-code-or-create-with-unique-company-school','displayNamePolicy'=>'Students without source names are labeled دانش‌آموز سپند.'];
   $audit=$pdo->prepare('INSERT INTO sepand_student_import_runs(file_hash,performed_by,source_rows,created_rows,updated_rows,skipped_rows,report_json) VALUES(?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE performed_by=VALUES(performed_by),source_rows=VALUES(source_rows),created_rows=created_rows+VALUES(created_rows),updated_rows=updated_rows+VALUES(updated_rows),skipped_rows=VALUES(skipped_rows),report_json=VALUES(report_json)');
   $audit->execute([$digest,$user,$counts['sourceRows'],$created,$appliedUpdates,$skipped,json_encode($report,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
   $pdo->commit();
    if($progressId!=='')SepandImportProgress::write($user,$progressId,['phase'=>'ثبت نهایی شد','percent'=>99,'total'=>$writeTotal,'processed'=>$writeTotal,'imported'=>$created+$appliedUpdates+$schoolsCreated,'remaining'=>$skipped]);
   $alreadyImported=$previous!==false&&$created===0&&$appliedUpdates===0&&$schoolsCreated===0;
   return ['digest'=>$digest,'applied'=>true,'alreadyImported'=>$alreadyImported,'counts'=>$counts+['schoolsCreated'=>$schoolsCreated,'created'=>$created,'updated'=>$appliedUpdates,'skippedAfterRecheck'=>$skipped],
    'issues'=>$plan['issues'],'issueLimit'=>250,'displayNamePolicy'=>'Students without source names are labeled دانش‌آموز سپند.'];
  }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
 }
}
