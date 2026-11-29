<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\PayrollDocuments;
use ZipArchive;

final class PayrollWorkbook
{
    private const SHEET = 'xl/worksheets/sheet1.xml';

    public static function download(int $uid, int $aid, int $id): never
    {
        Authorization::requirePermission($uid, 'drivers.view');
        $payroll = PayrollDocuments::get($uid, $aid, $id, true);
        // A reporting workbook is read-only and explicitly labelled. The
        // legacy reference and bank-transfer formats remain approval-gated.
        if (($_GET['workbookFormat']??'')==='standard') {
            self::downloadStandardWithLibrary($payroll,$id);
        }
        if ($payroll['status'] !== 'approved') {
            throw new AuthException(422, 'ابتدا سند حقوق را تأیید کنید.', 'PAYROLL_NOT_APPROVED');
        }
        // Preserve the reference template by default. The locally bundled
        // XLSX writer supplies a standards-compliant fallback when the template
        // is missing, or when an explicit standard export is requested.
        if ((!is_file(__DIR__.'/payroll-mehr-layout.xlsx') || (($_GET['workbookFormat']??'')==='standard'))
            && extension_loaded('mbstring') && extension_loaded('zlib')) {
            self::downloadStandardWithLibrary($payroll,$id);
        }
        if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
            throw new AuthException(500, 'امکان ساخت فایل اکسل روی سرور فعال نیست.', 'EXPORT_DEPENDENCY_MISSING');
        }
        $path = tempnam(sys_get_temp_dir(), 'serviceyar-payroll-');
        if ($path === false) {
            throw new \RuntimeException('Cannot allocate payroll workbook');
        }
        try {
            if (!copy(__DIR__.'/payroll-mehr-layout.xlsx', $path)) {
                throw new \RuntimeException('Cannot copy payroll workbook layout');
            }
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                throw new \RuntimeException('Cannot open payroll workbook');
            }
            $last = max(109, count($payroll['lines']) + 4);
            $book = $zip->getFromName('xl/workbook.xml');
            $book = str_replace('$AQ$109', '$AQ$'.$last, $book);
            $sheet = self::worksheet($zip->getFromName(self::SHEET), $payroll);
            if (!$zip->addFromString(self::SHEET, $sheet) ||
                !$zip->addFromString('xl/workbook.xml', $book) || !$zip->close()) {
                throw new \RuntimeException('Cannot write payroll workbook');
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="payroll-'.$id.'.xlsx"');
            header('Cache-Control: no-store');
            header('Content-Length: '.filesize($path));
            readfile($path);
        } finally {
            unlink($path);
        }
        exit;
    }

    /** Styled, read-only reporting workbook for the stored document snapshot. */
    public static function standardWorkbook(array $payroll): \Shuchkin\SimpleXLSXGen
    {
        require_once __DIR__.'/../Vendor/SimpleXLSXGen.php';
        require_once __DIR__.'/ExcelLocalization.php';
        if(!in_array($payroll['status']??null,['draft','approved'],true))
            throw new AuthException(422,'وضعیت سند برای گزارش اکسل معتبر نیست.','INVALID_PAYROLL_STATUS');
        $draft=$payroll['status']==='draft';
        $status=$draft?'پیش‌نویس ـ غیرقطعی':'سند قطعی (تأییدشده)';
        $color=$draft?'#92400E':'#166534';
        $period=ExcelLocalization::jalali((string)$payroll['date_from']).' تا '.ExcelLocalization::jalali((string)$payroll['date_to']);
        $headers=['ردیف','نام','نام خانوادگی','کد ملی','شماره حساب','شبا','کارکرد ناخالص','نظارت و بازرسی','اطلاع‌رسانی و هماهنگی','بالاسری شرکت','بیمه راننده','جمع کسورات','خالص محاسباتی','مبلغ توافقی','پرداخت قبلی','حقوق ثبت‌شده سند','منبع کسورات'];
        $legacy=false;
        foreach($payroll['lines'] as $line)if(empty($line['deductions_historical']))$legacy=true;
        $note=($draft?'پیش‌نویس برای بررسی؛ مجوز پرداخت یا سند تأییدشده نیست.':'سند تأییدشده؛ به‌تنهایی گواه انجام پرداخت نیست.')
            .(!empty($payroll['has_estimated_lines'])?' | مبنای سند: برآورد تخصیص سرویس.':' | مبنای سند: کارکرد ثبت‌شده.')
            .($legacy?' | کسورات فاقد نسخه تاریخی، برآورد با نرخ فعلی هستند.':'');
        // All text, including account IDs and names, is forced to string.
        // Escape before the vendor tag parser to prevent formula/tag injection.
        $label=static function(string $value,string $bg,string $fg='#183E32',bool $bold=false,int $height=24,int $size=11):string{
            $value=preg_replace('/[\x00-\x1F\x7F]/u',' ',$value)??'';
            return ($bold?'<b>':'').'<style bgcolor="'.$bg.'" color="'.$fg.'" height="'.$height.'" font-size="'.$size.'"><center><middle><wraptext><raw>'.htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</raw></wraptext></middle></center></style>'.($bold?'</b>':'');
        };
        $money=static fn(float $v,string $bg,string $fg='#183E32',bool $bold=false):string=>
            ($bold?'<b>':'').'<style bgcolor="'.$bg.'" color="'.$fg.'" nf="#,##0.##" height="24"><center><middle>'.number_format($v,2,'.','').'</middle></center></style>'.($bold?'</b>':'');
        $band=static function(string $value,string $bg,string $fg,int $height,int $size=11)use($label):array{
            return array_merge([$label($value,$bg,$fg,true,$height,$size)],array_fill(0,16,$label(' ',$bg,$fg,true,$height,$size)));
        };
        $rows=[
            $band('لیست حقوق رانندگان | '.(string)$payroll['agency_name'],'#124B3B','#FFFFFF',35,16),
            $band($status.' | شماره سند: '.(string)$payroll['document_no'].' | دوره: '.$period.' | تعداد رانندگان: '.ExcelLocalization::digits((string)count($payroll['lines'])).' | مبالغ به ریال',$color,'#FFFFFF',31,12),
            $band($note,$draft?'#FFF1D6':'#E5F3EA',$draft?'#78350F':'#14532D',32),
            array_map(static fn($h)=>$label($h,'#176B53','#FFFFFF',true,38),$headers),
        ];
        $fields=['earned','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions','net_earned','agreed','paid','salary'];
        $totals=array_fill(0,count($fields),0.0);
        foreach($payroll['lines'] as $i=>$line){
            $bg=$i%2===0?'#FFFFFF':'#EEF5F1';
            $row=[$money($i+1,$bg)];
            foreach(['first_name','last_name','national_code','bank_account','iban'] as $field)
                $row[]=$label((string)($line[$field]??''),$bg);
            foreach($fields as $j=>$field){
                $value=(float)($line[$field]??0);
                $totals[$j]+=$value;
                $row[]=$money($value,$field==='salary'?'#DCEDE2':$bg,$field==='total_deductions'?'#9A3412':'#183E32',in_array($field,['net_earned','salary'],true));
            }
            $historical=!empty($line['deductions_historical']);
            $row[]=$label($historical?'ثبت‌شده در سند':'برآورد نرخ فعلی',$historical?$bg:'#FFF1D6',$historical?'#183E32':'#92400E');
            $rows[]=$row;
        }
        $lastData=count($rows);
        $summary=array_merge([$label('جمع کل','#124B3B','#FFFFFF',true)],array_fill(0,5,$label(' ','#124B3B','#FFFFFF',true)));
        foreach($totals as $value)$summary[]=$money($value,'#124B3B','#FFFFFF',true);
        $summary[]=$label('جمع مبالغ ردیف‌ها','#124B3B','#FFFFFF',true);
        $rows[]=$summary;
        $writer=\Shuchkin\SimpleXLSXGen::fromArray($rows,$draft?'حقوق - پیش‌نویس':'حقوق - قطعی')
            ->setDefaultFont('Vazirmatn')->setDefaultFontSize(11)->rightToLeft()
            ->freezePanes('D5')->autoFilter('A4:Q'.max(4,$lastData))->a4Landscape(false)->setAuthor('ServiceYar');
        foreach([1,2,3] as $r)$writer->mergeCells('A'.$r.':Q'.$r);
        $writer->mergeCells('A'.($lastData+1).':F'.($lastData+1));
        foreach([8,21,24,17,24,34,22,20,22,20,20,22,22,22,22,23,24] as $i=>$width)$writer->setColWidth($i+1,$width);
        return $writer;
    }

    private static function downloadStandardWithLibrary(array $payroll,int $id): never
    {
        if(!extension_loaded('mbstring')||!extension_loaded('zlib'))
            throw new AuthException(500,'امکان ساخت فایل اکسل روی سرور فعال نیست.','EXPORT_DEPENDENCY_MISSING');
        $writer=self::standardWorkbook($payroll);
        $tmp=tempnam(sys_get_temp_dir(),'serviceyar-payroll-xlsx-');
        if($tmp===false)throw new \RuntimeException('Cannot allocate payroll XLSX');
        try{
            if(!$writer->saveAs($tmp))throw new \RuntimeException('Cannot create payroll XLSX');
            while(ob_get_level()>0)ob_end_clean();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $status=$payroll['status']==='draft'?'draft':'approved';
            header('Content-Disposition: attachment; filename="payroll-'.$status.'-'.$id.'.xlsx"');
            header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
            header('Content-Length: '.filesize($tmp));
            readfile($tmp);
        }finally{@unlink($tmp);}
        exit;
    }

    public static function worksheet(string $template, array $payroll): string
    {
        $sheet = new DOMDocument();
        $sheet->loadXML($template, LIBXML_NONET);
        $xpath = new DOMXPath($sheet);
        $xpath->registerNamespace('s', $sheet->documentElement->namespaceURI);
        $rows = $xpath->query('//s:sheetData/s:row');
        $byNumber = [];
        foreach ($rows as $row) {
            $byNumber[(int)$row->getAttribute('r')] = $row;
        }
        $last = max(108, count($payroll['lines']) + 3);
        $offset = $last - 108;
        $totalRow = $byNumber[109];
        if ($offset > 0) {
            for ($number = 114; $number >= 109; --$number) {
                if (isset($byNumber[$number])) {
                    self::numberRow($byNumber[$number], $number + $offset);
                }
            }
            for ($number = 109; $number <= $last; ++$number) {
                $row = $byNumber[108]->cloneNode(true);
                self::numberRow($row, $number);
                $totalRow->parentNode->insertBefore($row, $totalRow);
                $byNumber[$number] = $row;
            }
            foreach ($xpath->query('//s:mergeCell[@ref="A109:G109"]') as $merge) {
                $total = $last + 1;
                $merge->setAttribute('ref', "A$total:G$total");
            }
            $xpath->query('/s:worksheet/s:dimension')->item(0)->setAttribute('ref', 'A1:AZ'.(114 + $offset));
        }
        // Keep the original Mehr layout intact; append an auditable deduction ledger after column AS.
        $headers=['AT'=>'کارکرد ناخالص (ریال)','AU'=>'مدیریت، نظارت و بازرسی ۳٪','AV'=>'اطلاع‌رسانی و هماهنگی ۱٪','AW'=>'بالاسری شرکت ۷٪','AX'=>'بیمه راننده ۷٫۸٪','AY'=>'جمع کسورات ۱۸٫۸٪','AZ'=>'خالص محاسباتی (ریال)'];
        foreach($headers as $column=>$label)self::put($byNumber[3],$column,$label);
        $xpath->query('/s:worksheet/s:dimension')->item(0)->setAttribute('ref','A1:AZ'.(114+$offset));
        self::put($byNumber[1], 'A', 'لیست حقوق '.$payroll['agency_name'].' | '.$payroll['date_from'].' تا '.$payroll['date_to']);
        $work = 0.0;
        $salary = 0.0;
        foreach ($payroll['lines'] as $index => $line) {
            $number = $index + 4;
            $row = $byNumber[$number];
            foreach ([
                'A' => $index + 1, 'B' => $line['first_name'], 'C' => $line['last_name'],
                'E' => $line['national_code'], 'F' => $line['bank_account'], 'G' => 'راننده سرویس مدارس',
                'P' => (float)$line['earned'], 'AM' => (float)$line['salary'],
            ] as $column => $value) {
                if ($value !== null && $value !== '') {
                    self::put($row, $column, $value);
                }
            }
            foreach(['AT'=>(float)$line['earned'],'AU'=>(float)$line['supervision_deduction'],'AV'=>(float)$line['coordination_deduction'],'AW'=>(float)$line['overhead_deduction'],'AX'=>(float)$line['insurance_deduction'],'AY'=>(float)$line['total_deductions'],'AZ'=>(float)$line['net_earned']] as $column=>$amount){
                self::put($row,$column,$amount);
            }
            $work += (float)$line['earned'];
            $salary += (float)$line['salary'];
        }
        self::put($totalRow, 'P', $work, "SUM(P4:P$last)");
        self::put($totalRow, 'AM', $salary, "SUM(AM4:AM$last)");
        foreach(array_keys($headers) as $column)self::put($totalRow,$column,0,"SUM({$column}4:{$column}$last)");
        return $sheet->saveXML();
    }

    private static function numberRow(DOMElement $row, int $number): void
    {
        $row->setAttribute('r', (string)$number);
        foreach ($row->getElementsByTagName('c') as $cell) {
            $cell->setAttribute('r', rtrim($cell->getAttribute('r'), '0123456789').$number);
        }
    }

    private static function put(DOMElement $row, string $column, string|int|float $value, ?string $formula = null): void
    {
        require_once __DIR__.'/ExcelLocalization.php';
        if($formula===null)$value=ExcelLocalization::value($value,$column);
        $sheet = $row->ownerDocument;
        $ref = $column.$row->getAttribute('r');
        foreach ($row->getElementsByTagName('c') as $cell) {
            if ($cell->getAttribute('r') !== $ref) {
                continue;
            }
            if (is_string($value)) {
                $cell->setAttribute('t', 'inlineStr');
                $inline = $cell->appendChild($sheet->createElementNS($cell->namespaceURI, 'is'));
                $text = $inline->appendChild($sheet->createElementNS($cell->namespaceURI, 't'));
                $text->appendChild($sheet->createTextNode($value));
            } else {
                if ($formula !== null) {
                    $cell->appendChild($sheet->createElementNS($cell->namespaceURI, 'f', $formula));
                }
                $cell->appendChild($sheet->createElementNS($cell->namespaceURI, 'v', (string)$value));
            }
            return;
        }
        // New deduction columns do not exist in the original template; append cells without modifying its formulas.
        $cell=$sheet->createElementNS($row->namespaceURI,'c');
        $cell->setAttribute('r',$ref);
        if(is_string($value)){
            $cell->setAttribute('t','inlineStr');
            $is=$cell->appendChild($sheet->createElementNS($row->namespaceURI,'is'));
            $is->appendChild($sheet->createElementNS($row->namespaceURI,'t'))->appendChild($sheet->createTextNode($value));
        }else{
            if($formula!==null)$cell->appendChild($sheet->createElementNS($row->namespaceURI,'f',$formula));
            $cell->appendChild($sheet->createElementNS($row->namespaceURI,'v',(string)$value));
        }
        $row->appendChild($cell);
        return;
    }
}
