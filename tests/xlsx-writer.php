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
require_once __DIR__.'/../backend/src/Domain/Math/DecimalSum.php';
$fixture=['status'=>'draft','agency_name'=>'شرکت آزمایشی','document_no'=>'EST-20261023-test','date_from'=>'2026-10-23','date_to'=>'2026-11-21','has_estimated_lines'=>true,'lines'=>[
 ['first_name'=>'<f>1+1</f>','last_name'=>'آزمون','national_code'=>'0012345678','bank_account'=>'0000123456','iban'=>'IR001234567890123456789012','earned'=>1000000,'supervision_deduction'=>20000,'coordination_deduction'=>10000,'overhead_deduction'=>40000,'insurance_deduction'=>30000,'total_deductions'=>100000,'net_earned'=>900000,'agreed'=>50000,'paid'=>1000,'advance_paid'=>300,'salary'=>899000,'deductions_historical'=>true],
 ['first_name'=>'راننده','last_name'=>'دوم','earned'=>2000000,'total_deductions'=>200000,'net_earned'=>1800000,'salary'=>1800000,'deductions_historical'=>false],
]];
$fixture['lines'][0]['driver_id']=1;$fixture['lines'][1]['driver_id']=2;
$fixture['report_details']=[1=>['source'=>'snapshot','services'=>[['title'=>'سرویس الف','studentCount'=>2,'earnedGross'=>1000000,'days'=>30,'members'=>[['id'=>1,'name'=>'دانش آموز الف','distanceKm'=>2.5],['id'=>2,'name'=>'دانش آموز ب','distanceKm'=>3.75]]]]]];
$fixture['report_details'][1]['services'][0]['members'][0]+=['feeSource'=>'taxi','tariffEvidence'=>['parent'=>1200000,'driver'=>1000000,'supervision'=>30000,'coordination'=>10000,'overhead'=>70000,'insurance'=>80000,'certificate'=>10000,'difference'=>0]];
$fixture['report_details'][1]['services'][0]['members'][1]['feeSource']='agreed';
$disclosure=\ServiceYar\Reports\PayrollWorkbook::tariffBreakdownRows($fixture);
if($disclosure[1][2]!==1200000||$disclosure[1][4]!==30000||$disclosure[1][10]!==100000.0||$disclosure[1][11]!==899000.0)
    throw new RuntimeException('Official tariff disclosure must not modify payroll withholding or salary');
if($disclosure[2][2]!=='نامشخص')throw new RuntimeException('Missing evidence must not appear as zero');
foreach(['draft','approved'] as $status){
    $fixture['status']=$status;
    $book=\ServiceYar\Reports\PayrollWorkbook::standardWorkbook($fixture);
    $tmp=tempnam(sys_get_temp_dir(),'sy-payroll-report-test-');$zip=new ZipArchive();
    try{
        if(!$book->saveAs($tmp)||$zip->open($tmp)!==true)throw new RuntimeException('Cannot open payroll report');
        $sheet=$zip->getFromName('xl/worksheets/sheet1.xml');
        if($zip->getFromName('xl/worksheets/sheet2.xml')!==false)throw new RuntimeException('Payroll report must have exactly one worksheet');
        $shared=$zip->getFromName('xl/sharedStrings.xml');
        $styles=$zip->getFromName('xl/styles.xml');
        $xml=new DOMDocument();if(!$xml->loadXML($sheet,LIBXML_NONET))throw new RuntimeException('Bad payroll sheet XML');
        $xpath=new DOMXPath($xml);$xpath->registerNamespace('s',$xml->documentElement->namespaceURI);
        foreach(['G5'=>'1000000','H5'=>'20000','I5'=>'10000','J5'=>'40000','K5'=>'30000','L5'=>'100000','M5'=>'900000','P5'=>'300','Q5'=>'899000','R5'=>'898000','G7'=>'3000000','P7'=>'300','Q7'=>'2699000','R7'=>'2698000','T5'=>'1','U5'=>'2','V5'=>'1000000','W5'=>'6.25'] as $cell=>$value){
            $actual=$xpath->evaluate("string(//s:c[@r='$cell']/s:v)");
            if(!is_numeric($actual)||(float)$actual!==(float)$value)throw new RuntimeException('Wrong stored amount: '.$cell.' '.$actual);
        }
        foreach(['A4:W6','A1:W1','rightToLeft="1"','orientation="landscape"','topLeftCell="D5"'] as $expected)
            if(!str_contains($sheet,$expected))throw new RuntimeException('Missing report layout: '.$expected);
        foreach(['0012345678','0000123456','IR001234567890123456789012','۱۴۰۵/۰۸/۰۱','برآورد نرخ فعلی',$status==='draft'?'پیش‌نویس':'سند قطعی'] as $expected)
            if(!str_contains($shared,$expected))throw new RuntimeException('Missing report metadata: '.$expected);
        $comments=$zip->getFromName('xl/comments1.xml');$vml=$zip->getFromName('xl/drawings/vmlDrawing1.vml');
        foreach(['K5','L5','T5','U5','V5','W5','گواهی صلاحیت','سرویس الف','دانش آموز الف'] as $expected)if(!str_contains($comments,$expected))throw new RuntimeException('Missing note '.$expected);
        // Excel requires zero-based authorId values that index the authors list.
        $commentDoc=new DOMDocument();if(!$commentDoc->loadXML($comments,LIBXML_NONET))throw new RuntimeException('Bad comments XML');
        $cx=new DOMXPath($commentDoc);$cx->registerNamespace('s',$commentDoc->documentElement->namespaceURI);
        $authorCount=$cx->query('/s:comments/s:authors/s:author')->length;
        if($authorCount!==1)throw new RuntimeException('Repeated note author must be deduplicated');
        foreach($cx->query('//s:comment') as $note){
            $authorId=$note->getAttribute('authorId');
            if(!ctype_digit($authorId)||(int)$authorId>=$authorCount)throw new RuntimeException('Invalid note authorId: '.$authorId);
        }
        $workbook=new DOMDocument();if(!$workbook->loadXML($zip->getFromName('xl/workbook.xml'),LIBXML_NONET))throw new RuntimeException('Bad workbook XML');
        $wx=new DOMXPath($workbook);$wx->registerNamespace('s',$workbook->documentElement->namespaceURI);
        if($wx->query('/s:workbook/s:bookViews/s:workbookView')->length!==1)throw new RuntimeException('Missing workbook view');
        if($xpath->evaluate('string(//s:selection/@pane)')!==$xpath->evaluate('string(//s:pane/@activePane)'))throw new RuntimeException('Frozen pane selection mismatch');
        if(!str_contains($vml,'width:')||!str_contains($vml,'height:'))throw new RuntimeException('Missing adaptive note dimensions');
        if($xpath->query('//s:f')->length!==0)throw new RuntimeException('Unexpected formula in read-only report');
        foreach(['FF005B35','FFFFBD00','FFEDF5EE','FF003B25','#,##0'] as $expected)
            if(!str_contains($styles,$expected))throw new RuntimeException('Missing brand or number style: '.$expected);
        $styleDoc=new DOMDocument();if(!$styleDoc->loadXML($styles,LIBXML_NONET))throw new RuntimeException('Bad payroll style XML');
        $sx=new DOMXPath($styleDoc);$sx->registerNamespace('s',$styleDoc->documentElement->namespaceURI);
        foreach(['A1'=>18,'A2'=>12,'A4'=>12,'B5'=>11,'G5'=>12,'P5'=>12,'Q5'=>13,'Q7'=>13,'R5'=>13] as $cell=>$size){
            $styleIndex=(int)$xpath->evaluate("string(//s:c[@r='$cell']/@s)");
            $fontId=(int)$sx->evaluate('string(/s:styleSheet/s:cellXfs/s:xf['.($styleIndex+1).']/@fontId)');
            $actual=(int)$sx->evaluate('string(/s:styleSheet/s:fonts/s:font['.($fontId+1).']/s:sz/@val)');
            if($actual!==$size)throw new RuntimeException('Unexpected font size: '.$cell.' '.$actual);
        }
        foreach(['Q4','Q7'] as $cell){
            $styleIndex=(int)$xpath->evaluate("string(//s:c[@r='$cell']/@s)");
            $fillId=(int)$sx->evaluate('string(/s:styleSheet/s:cellXfs/s:xf['.($styleIndex+1).']/@fillId)');
            $fill=$sx->evaluate('string(/s:styleSheet/s:fills/s:fill['.($fillId+1).']/s:patternFill/s:fgColor/@rgb)');
            if($fill!=='FFFFBD00')throw new RuntimeException('Missing gold emphasis: '.$cell);
        }
        foreach([1=>40,2=>34,3=>34,4=>40,5=>28,7=>34] as $row=>$height){
            $actual=(float)$xpath->evaluate("string(//s:row[@r='$row']/@ht)");
            if($actual!== (float)$height)throw new RuntimeException('Unexpected row height: '.$row.' '.$actual);
        }
    }finally{$zip->close();@unlink($tmp);}
}
echo "Styled payroll draft and approved XLSX report: OK\n";
