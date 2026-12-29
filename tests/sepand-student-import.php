<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';

use ServiceYar\Domain\SepandRegistryImport;
use ServiceYar\Domain\SepandStudentImport;

$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$invoke=static function(string $method,array $args=[]):mixed{
 $reflection=new ReflectionMethod(SepandStudentImport::class,$method);$reflection->setAccessible(true);
 return $reflection->invokeArgs(null,$args);
};
$assert($invoke('mobile',['۰۹۱۲۳۴۵۶۷۸۹'])==='09123456789','Persian mobile digits normalize to canonical digits');
$assert($invoke('mobile',['989123456789'])==='09123456789','International mobile prefix normalizes safely');
$assert($invoke('mobile',['0912-123-45'])===null,'Invalid mobile remains rejected');
$assert($invoke('gender',['خانم'])==='female'&&$invoke('gender',['آقا'])==='male','Known Persian genders map to stored values');
$assert($invoke('gender',['نامشخص'])===null,'Unknown gender never silently maps');
$assert($invoke('validCode',['1234567891'])===true&&$invoke('validCode',['1234567890'])===false&&$invoke('validCode',['1111111111'])===false,'Student codes require a valid ten-digit national-code checksum');
$school=['id'=>9,'agencyId'=>4,'code'=>'S-9','name'=>'مدرسه نمونه','active'=>true];
$resolved=$invoke('resolveSchool', [[$school],'S-9','مدرسه نمونه']);
$assert(($resolved['status']??'')==='existing'&&(int)$resolved['school']['id']===9,'An exact school code and name resolve to the existing school');
$assert(($invoke('resolveSchool',[[],'S-10','مدرسه تازه'])['status']??'')==='create','A school absent by both exact keys is eligible for creation');
$assert(($invoke('resolveSchool',[[['id'=>9,'agencyId'=>4,'code'=>'S-9','name'=>'مدرسه نمونه','active'=>true]],'S-9','نام متعارض'])['status']??'')==='conflict','Conflicting school identity is not silently duplicated');
$assert(($invoke('resolveSchool',[[['id'=>9,'agencyId'=>4,'code'=>'S-9','name'=>'مدرسه نمونه','active'=>false]],'S-9','مدرسه نمونه'])['school']['active']??true)===false,'Inactive school matches remain distinguishable for safe rejection');

$registryMethod=new ReflectionMethod(\ServiceYar\Domain\SepandRegistryImport::class,'mapCompanies');$registryMethod->setAccessible(true);
$companyPlan=$registryMethod->invoke(null,['10300000000'=>['شرکت سپند'=>true]],[],[],[],[]);
$assert(count($companyPlan['companiesToCreate']??[])===1&&empty($companyPlan['unmatched']),'A named company with a valid source identity is proposed for creation');
$companyPlan=$registryMethod->invoke(null,['10300000000'=>[''=>true]],[],[],[],[]);
$assert(empty($companyPlan['companiesToCreate'])&&count($companyPlan['unmatched']??[])===1,'A company without source name is reported instead of guessed');
$companyPlan=$registryMethod->invoke(null,['10300000000'=>['شرکت سپند'=>true]],['شرکت سپند'=>[12]],[],[12=>['name'=>'شرکت سپند','nationalId'=>'10400000000']],[['id'=>12,'name'=>'شرکت سپند','nationalId'=>'10400000000']]);
$assert(empty($companyPlan['mapped'])&&empty($companyPlan['companiesToCreate'])&&count($companyPlan['unmatched']??[])===1,'Company name cannot override a conflicting registered Sepand identity');

$path=tempnam(sys_get_temp_dir(),'sy_sepand_students_');
if($path===false)throw new RuntimeException('Temporary test file unavailable');
$headers=['student_national_code','parent_mobile_number','address','gender','grade','service_request_status','watchful','service_type','close_service','exceptional_student','tavan_yab','car_type','school_code','school_name','co_national_id','driver_national_code'];
$cells='';foreach($headers as $i=>$header){$n=$i+1;$col='';$v=$n;while($v>0){$v--; $col=chr(65+($v%26)).$col;$v=intdiv($v,26);}$cells.='<c r="'.$col.'1" t="inlineStr"><is><t>'.$header.'</t></is></c>';}
$row2='<c r="A2" t="inlineStr"><is><t>1234567891</t></is></c><c r="B2" t="inlineStr"><is><t>۰۹۱۲۳۴۵۶۷۸۹</t></is></c><c r="D2" t="inlineStr"><is><t>خانم</t></is></c><c r="M2" t="inlineStr"><is><t>QA-SCHOOL</t></is></c><c r="N2" t="inlineStr"><is><t>مدرسه آزمایشی</t></is></c>';
$zip=new ZipArchive();
if($zip->open($path,ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Cannot construct XLSX fixture');
$zip->addFromString('xl/worksheets/sheet1.xml','<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1">'.$cells.'</row><row r="2">'.$row2.'</row></sheetData></worksheet>');
$zip->close();
try{
 $rows=SepandRegistryImport::rows($path,array_combine(range('A','P'),$headers),40000);
 $assert(count($rows)===1&&$rows[0]['line']===2,'Student workbook parser returns source line numbers');
 $assert($rows[0]['fields']['A']==='1234567891'&&$rows[0]['fields']['M']==='QA-SCHOOL','Student workbook parser preserves identity and school keys');
}finally{@unlink($path);}
echo "Sepand student import parsing and normalization: OK\n";
