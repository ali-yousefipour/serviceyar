<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';

$path=tempnam(sys_get_temp_dir(),'sy_sms_');
if($path===false)throw new RuntimeException('Temporary XLSX fixture unavailable');
$zip=new ZipArchive();
if($zip->open($path,ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Cannot build XLSX fixture');
$zip->addFromString('xl/sharedStrings.xml','<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>نام</t></si><si><t>شماره همراه</t></si><si><t>دانش‌آموز نمونه</t></si><si><t>۰۹۱۲۳۴۵۶۷۸۹</t></si><si><t>۰۹۳۵۵۵۵۵۵۵۵</t></si></sst>');
$zip->addFromString('xl/worksheets/sheet1.xml','<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row><row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2" t="s"><v>3</v></c></row><row r="3"><c r="A3" t="inlineStr"><is><t>راننده نمونه</t></is></c><c r="B3" t="s"><v>4</v></c></row></sheetData></worksheet>');
$zip->close();
try{
 $method=new ReflectionMethod(\ServiceYar\Integrations\SmsCampaignCenter::class,'readXlsxPhones');
 $phones=$method->invoke(null,$path);
 if($phones!==['09123456789','09355555555'])throw new RuntimeException('SMS XLSX phone column, Persian digits, or inline text parsing failed');
 $preview=(new ReflectionMethod(\ServiceYar\Integrations\SmsCampaignCenter::class,'summarizePhonePreview'))->invoke(null,['09123456789','', '09123456789','09355555555']);
 if($preview['valid']!==2||$preview['invalid']!==1||$preview['duplicates']!==1||$preview['total']!==4||count($preview['preview'])!==4||$preview['preview'][1]['status']!=='invalid'||$preview['preview'][2]['status']!=='duplicate')throw new RuntimeException('SMS phone preview must distinguish valid, invalid and duplicate rows');
 if($preview['phones']!==['09123456789','09355555555'])throw new RuntimeException('SMS phone preview unique send list mismatch');
 echo "SMS XLSX phone column and Persian digits: OK\n";
}finally{@unlink($path);}
