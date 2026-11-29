<?php
declare(strict_types=1);
require_once __DIR__.'/../backend/src/Vendor/SimpleXLSXGen.php';
if (!extension_loaded('mbstring') || !extension_loaded('zlib') || !extension_loaded('zip')) {
    fwrite(STDERR, "Missing mbstring, zlib or zip required for XLSX smoke test\n"); exit(1);
}
$book=\Shuchkin\SimpleXLSXGen::fromArray([
    ['نام راننده','شماره شبا','مبلغ (ریال)'],
    [chr(0).'آزمون فارسی',chr(0).'IR001234567890123456789012',1250000],
], 'گزارش')->setDefaultFont('Vazirmatn')->rightToLeft()->freezePanes('A2')->autoFilter('A1:C2');
$book->setColWidth('A',24)->setColWidth('B',32)->setColWidth('C',20);
$tmp=tempnam(sys_get_temp_dir(),'sy-xlsx-test-');
if(!$tmp || !$book->saveAs($tmp))throw new RuntimeException('Could not generate XLSX');
$zip=new ZipArchive();
try {
    if($zip->open($tmp)!==true)throw new RuntimeException('Generated XLSX not a ZIP');
    $sheet=$zip->getFromName('xl/worksheets/sheet1.xml');
    if(!is_string($sheet)||!str_contains($sheet,'rightToLeft="1"')||!str_contains($sheet,'autoFilter')||!str_contains($sheet,'pane'))throw new RuntimeException('Missing sheet properties');
    if(!str_contains($sheet,'1250000'))throw new RuntimeException('Numeric amount not found');
    $shared=$zip->getFromName('xl/sharedStrings.xml');
    $allXml='';
    for($n=0;$n<$zip->numFiles;$n++){$entry=$zip->getNameIndex($n);if(str_ends_with($entry,'.xml'))$allXml.=(string)$zip->getFromName($entry);}
    if(!str_contains($allXml,'IR001234567890123456789012'))throw new RuntimeException('IBAN text not preserved in XLSX XML parts; sheet=' . substr($sheet,0,1600) . ' shared=' . substr((string)$shared,0,700));
    echo "XLSX writer smoke OK\n";
} finally { $zip->close(); @unlink($tmp); }

require_once __DIR__.'/../backend/src/Reports/PayrollWorkbook.php';
$fixture=['status'=>'draft','agency_name'=>'شرکت آزمایشی','document_no'=>'EST-20261023-test','date_from'=>'2026-10-23','date_to'=>'2026-11-21','has_estimated_lines'=>true,'lines'=>[
 ['first_name'=>'<f>1+1</f>','last_name'=>'آزمون','national_code'=>'0012345678','bank_account'=>'0000123456','iban'=>'IR001234567890123456789012','earned'=>1000000,'supervision_deduction'=>20000,'coordination_deduction'=>10000,'overhead_deduction'=>40000,'insurance_deduction'=>30000,'total_deductions'=>100000,'net_earned'=>900000,'agreed'=>50000,'paid'=>1000,'salary'=>899000,'deductions_historical'=>true],
 ['first_name'=>'راننده','last_name'=>'دوم','earned'=>2000000,'total_deductions'=>200000,'net_earned'=>1800000,'salary'=>1800000,'deductions_historical'=>false],
]];
foreach(['draft','approved'] as $status){
    $fixture['status']=$status;
    $book=\ServiceYar\Reports\PayrollWorkbook::standardWorkbook($fixture);
    $tmp=tempnam(sys_get_temp_dir(),'sy-payroll-report-test-');$zip=new ZipArchive();
    try{
        if(!$book->saveAs($tmp)||$zip->open($tmp)!==true)throw new RuntimeException('Cannot open payroll report');
        $sheet=$zip->getFromName('xl/worksheets/sheet1.xml');
        $shared=$zip->getFromName('xl/sharedStrings.xml');
        $styles=$zip->getFromName('xl/styles.xml');
        $xml=new DOMDocument();if(!$xml->loadXML($sheet,LIBXML_NONET))throw new RuntimeException('Bad payroll sheet XML');
        $xpath=new DOMXPath($xml);$xpath->registerNamespace('s',$xml->documentElement->namespaceURI);
        foreach(['G5'=>'1000000','L5'=>'100000','M5'=>'900000','P5'=>'899000','G7'=>'3000000','P7'=>'2699000'] as $cell=>$value){
            $actual=$xpath->evaluate("string(//s:c[@r='$cell']/s:v)");
            if(!is_numeric($actual)||(float)$actual!==(float)$value)throw new RuntimeException('Wrong stored amount: '.$cell.' '.$actual);
        }
        foreach(['A4:Q6','A1:Q1','rightToLeft="1"','orientation="landscape"','topLeftCell="D5"'] as $expected)
            if(!str_contains($sheet,$expected))throw new RuntimeException('Missing report layout: '.$expected);
        foreach(['0012345678','0000123456','IR001234567890123456789012','۱۴۰۵/۰۸/۰۱','برآورد نرخ فعلی',$status==='draft'?'پیش‌نویس':'سند قطعی'] as $expected)
            if(!str_contains($shared,$expected))throw new RuntimeException('Missing report metadata: '.$expected);
        if($xpath->query('//s:f')->length!==0)throw new RuntimeException('Unexpected formula in read-only report');
        if(!str_contains($styles,'FF124B3B')||!str_contains($styles,'#,##0.##'))throw new RuntimeException('Missing styled amount format');
    }finally{$zip->close();@unlink($tmp);}
}
echo "Styled payroll draft and approved XLSX report: OK\n";
