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
  foreach($pdo->query('SELECT id,agency_id,code,name FROM schools WHERE is_active=1')->fetchAll(PDO::FETCH_ASSOC) as $row){
   $item=['id'=>(int)$row['id'],'agencyId'=>(int)$row['agency_id'],'code'=>self::key($row['code']??''),'name'=>self::key($row['name']??'')];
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
 private static function matchingSchools(array $schools,string $code,string $name): array {
  return array_values(array_filter($schools,static function(array $school)use($code,$name):bool{
   return ($code===''||$school['code']===$code)&&($name===''||$school['name']===$name);
  }));
 }
 private static function plan(PDO $pdo,array $rows): array {
  [$agencies,$schoolsByAgency,$schoolsGlobal,$students]=self::maps($pdo,$rows);
  $frequency=[];
  foreach($rows as $record){$code=self::identity($record['fields']['A']??'');if(self::validCode($code))$frequency[$code]=($frequency[$code]??0)+1;}
  $counts=['sourceRows'=>count($rows),'existingMatched'=>0,'existingWouldUpdate'=>0,'newCreated'=>0,'unchanged'=>0,'skipped'=>0,
   'invalidCode'=>0,'duplicateSource'=>0,'ambiguousExisting'=>0,'unmatched'=>0,'contextMismatch'=>0,'invalidFields'=>0];
  $issues=[];$actions=[];
  foreach($rows as $record){
   $line=(int)$record['line'];$c=$record['fields'];$code=self::identity($c['A']??'');
   if(!self::validCode($code)){$counts['skipped']++;$counts['invalidCode']++;self::issue($issues,'invalid',$line,'کد ملی دانش‌آموز معتبر نیست.');continue;}
   if(($frequency[$code]??0)>1){$counts['skipped']++;$counts['duplicateSource']++;self::issue($issues,'duplicate',$line,'کد ملی در فایل چند بار آمده است؛ همهٔ ردیف‌های تکراری کنار گذاشته شدند.');continue;}
   $matches=$students[$code]??[];
   if(count($matches)>1){$counts['skipped']++;$counts['ambiguousExisting']++;self::issue($issues,'ambiguous',$line,'چند پرونده با این کد ملی پیدا شد؛ تطبیق دستی لازم است.');continue;}
   $companyCode=self::identity($c['O']??'');$schoolCode=self::key($c['M']??'');$schoolName=self::key($c['N']??'');
   $agencyId=0;
   if($companyCode!==''){
    $companyMatches=$agencies[$companyCode]??[];
    if(count($companyMatches)!==1){$counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'context',$line,'شناسه شرکت در سامانه پیدا نشد یا یکتا نیست.');continue;}
    $agencyId=$companyMatches[0];
   }elseif(count($matches)===1){$agencyId=(int)$matches[0]['agency_id'];}
   $school=null;
   if($schoolCode!==''||$schoolName!==''){
    $pool=$agencyId>0?($schoolsByAgency[$agencyId]??[]):$schoolsGlobal;
    $schoolMatches=self::matchingSchools($pool,$schoolCode,$schoolName);
    if(count($schoolMatches)!==1){$counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'school',$line,'مدرسه با کد و نام فایل به‌صورت یکتا تطبیق داده نشد.');continue;}
    $school=$schoolMatches[0];
    if($agencyId===0)$agencyId=(int)$school['agencyId'];
    if((int)$school['agencyId']!==$agencyId){$counts['skipped']++;$counts['contextMismatch']++;self::issue($issues,'context',$line,'مدرسه و شرکت فایل با هم سازگار نیستند.');continue;}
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
  return ['counts'=>$counts,'issues'=>$issues,'actions'=>$actions];
 }
 public static function run(int $user,array $file,bool $apply,string $expectedDigest=''): array {
  if(!Authorization::isSuperAdmin($user))throw new AuthException(403,'فقط ادمین کل می‌تواند فایل دانش‌آموزان سپند را وارد کند.','SUPER_ADMIN_REQUIRED');
  $path=SepandRegistryImport::upload($file,'دانش‌آموزان');
  $digest=hash_file('sha256',$path);
  if($apply&&($expectedDigest===''||!hash_equals($digest,$expectedDigest)))
   throw new AuthException(409,'فایل از زمان پیش‌نمایش تغییر کرده است؛ پیش‌نمایش جدید بگیرید.','SEPAND_PREVIEW_STALE');
  $required=array_combine(range('A','P'),self::HEADERS);
  $rows=SepandRegistryImport::rows($path,$required,self::MAX_ROWS);
  $pdo=Connection::get();SepandSchemaMaintenance::requireReady($pdo);
  $plan=self::plan($pdo,$rows);$counts=$plan['counts'];
  if(!$apply)return ['digest'=>$digest,'applied'=>false,'counts'=>$counts,'issues'=>$plan['issues'],'issueLimit'=>250,
   'policy'=>'existing-by-national-code-or-create-with-unique-company-school','displayNamePolicy'=>'Students without source names are labeled دانش‌آموز سپند.'];
  set_time_limit(180);$pdo->beginTransaction();
  try{
   $old=$pdo->prepare('SELECT id,source_rows,created_rows,updated_rows,skipped_rows FROM sepand_student_import_runs WHERE file_hash=? LIMIT 1');
   $old->execute([$digest]);$previous=$old->fetch(PDO::FETCH_ASSOC);
   if($previous){$pdo->commit();return ['alreadyImported'=>true,'digest'=>$digest,'counts'=>[
    'sourceRows'=>(int)$previous['source_rows'],'existingMatched'=>0,'existingWouldUpdate'=>0,'newCreated'=>(int)$previous['created_rows'],
    'updated'=>(int)$previous['updated_rows'],'unchanged'=>0,'skipped'=>(int)$previous['skipped_rows']],'issues'=>[]];}
   $create=$pdo->prepare('INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,national_code,grade,mobile,address,gender,is_active) VALUES(?,?,?,?,?,?,?,?,?,?,1)');
   $update=$pdo->prepare('UPDATE students SET mobile=COALESCE(?,mobile),address=COALESCE(?,address),grade=COALESCE(?,grade),gender=COALESCE(?,gender) WHERE id=? AND agency_id=? AND national_code=? AND deleted_at IS NULL AND ((? IS NOT NULL AND NOT (mobile <=> ?)) OR (? IS NOT NULL AND NOT (address <=> ?)) OR (? IS NOT NULL AND NOT (grade <=> ?)) OR (? IS NOT NULL AND NOT (gender <=> ?)))');
   $appliedUpdates=0;$created=0;$skipped=$counts['skipped'];
   $existingCode=$pdo->prepare('SELECT id,agency_id FROM students WHERE national_code=? AND deleted_at IS NULL FOR UPDATE');
   foreach($plan['actions'] as $action){
    $v=$action['values'];
    if($action['kind']==='update'){
     $set=[];$conditions=[];foreach(['mobile','address','grade','gender'] as $field){$value=$v[$field]??null;$set[]=$value;$conditions[]=$value;$conditions[]=$value;}
     $update->execute([...$set,$action['id'],$action['agencyId'],$action['code'],...$conditions]);
     $appliedUpdates+=(int)$update->rowCount();continue;
    }
    // Recheck identity under lock so two concurrent imports cannot create a duplicate silently.
    $existingCode->execute([$action['code']]);$now=$existingCode->fetchAll(PDO::FETCH_ASSOC);
    if($now){$skipped++;continue;}
    $first='دانش‌آموز';$last='سپند';
    $create->execute([Uuid::v4(),$action['agencyId'],$action['schoolId'],$first,$last,$action['code'],$v['grade'],$v['mobile'],$v['address'],$v['gender']]);
    $created++;
   }
   $report=['issues'=>$plan['issues'],'policy'=>'existing-by-national-code-or-create-with-unique-company-school','displayNamePolicy'=>'Students without source names are labeled دانش‌آموز سپند.'];
   $audit=$pdo->prepare('INSERT INTO sepand_student_import_runs(file_hash,performed_by,source_rows,created_rows,updated_rows,skipped_rows,report_json) VALUES(?,?,?,?,?,?,?)');
   $audit->execute([$digest,$user,$counts['sourceRows'],$created,$appliedUpdates,$skipped,json_encode($report,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
   $pdo->commit();
   return ['digest'=>$digest,'applied'=>true,'counts'=>$counts+['created'=>$created,'updated'=>$appliedUpdates,'skippedAfterRecheck'=>$skipped],
    'issues'=>$plan['issues'],'issueLimit'=>250,'displayNamePolicy'=>'Students without source names are labeled دانش‌آموز سپند.'];
  }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
 }
}
