<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\Math\DecimalSum;
use ServiceYar\Domain\PayrollDocuments;
use ZipArchive;

final class PayrollWorkbook
{
    private const SHEET = 'xl/worksheets/sheet1.xml';
    // Keep aligned with frontend/assets/operations.css :root brand tokens.
    private const BRAND_GREEN = '#005B35';
    private const BRAND_GOLD = '#FFBD00';
    private const BRAND_SOFT = '#EDF5EE';
    private const BRAND_INK = '#003B25';
    private const BRAND_LINE = '#D4E6D9';

    public static function download(int $uid, int $aid, int $id): never
    {
        Authorization::requirePermission($uid, 'drivers.view');
        $payroll = PayrollDocuments::get($uid, $aid, $id, true);
        // A reporting workbook is read-only and explicitly labelled. The
        // legacy reference and bank-transfer formats remain approval-gated.
        // An amended document defaults to the standard report containing a
        // separate adjustment worksheet. The explicitly selected legacy
        // reference template remains an export of the original document only.
        if (($_GET['workbookFormat']??'')==='standard'
            ||(!empty($payroll['finalized_adjustments'])&&($_GET['workbookFormat']??'')!=='legacy')) {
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
        $color=$draft?'#FFF4E5':self::BRAND_SOFT;
        $statusInk=$draft?'#956017':self::BRAND_GREEN;
        $period=ExcelLocalization::jalali((string)$payroll['date_from']).' تا '.ExcelLocalization::jalali((string)$payroll['date_to']);
        $headers=['ردیف','نام','نام خانوادگی','کد ملی','شماره حساب','شبا','کارکرد ناخالص','نظارت و بازرسی','اطلاع‌رسانی و هماهنگی','بالاسری شرکت','بیمه راننده','جمع کسورات','خالص محاسباتی','مبلغ توافقی','پرداخت قبلی (از جمله مساعده)','مساعده پرداخت‌شده (جزء پرداخت قبلی)','حقوق ثبت‌شده سند','مانده پس از پرداخت‌های ثبت‌شده (ریال)','منبع کسورات','تعداد سرویس‌ها','تعداد دانش‌آموزان','مجموع ناخالص سرویس‌ها (ریال)','مجموع مسافت تعرفه (کیلومتر)'];
        $legacy=false;
        foreach($payroll['lines'] as $line)if(empty($line['deductions_historical']))$legacy=true;
        $note=($draft?'پیش‌نویس برای بررسی؛ مجوز پرداخت یا سند تأییدشده نیست.':'سند تأییدشده؛ به‌تنهایی گواه انجام پرداخت نیست.')
            .(!empty($payroll['has_estimated_lines'])?' | مبنای سند: برآورد تخصیص سرویس.':' | مبنای سند: کارکرد ثبت‌شده.')
            .($legacy?' | کسورات فاقد نسخه تاریخی، برآورد با نرخ فعلی هستند.':'')
            .' | مانده = حقوق ثبت‌شده سند منهای پرداخت قبلی؛ مساعده زیرمجموعه پرداخت قبلی است و دوباره کسر نمی‌شود. | کسورات فقط از مبالغ حقوق ثبت‌شده در سند خوانده می‌شوند؛ سهم‌های نرخ‌نامه اولیا، گواهی صلاحیت و اختلاف گردکردن تعرفه جزو کسورات حقوق نیستند و صرفاً برای اطلاع گزارش می‌شوند. | مجموع مسافت: جمع مسافت تعرفه دانش‌آموزان، نه کیلومتر پیمایش خودرو؛ منبع جزئیات در یادداشت سلول‌ها.';
        // All text, including account IDs and names, is forced to string.
        // Escape before the vendor tag parser to prevent formula/tag injection.
        $label=static function(string $value,string $bg,string $fg=self::BRAND_INK,bool $bold=false,int $height=28,int $size=11,string $align='center'):string{
            $value=preg_replace('/[\x00-\x1F\x7F]/u',' ',$value)??'';
            return ($bold?'<b>':'').'<style bgcolor="'.$bg.'" color="'.$fg.'" height="'.$height.'" font-size="'.$size.'" border="none none thin'.self::BRAND_LINE.' none"><'.$align.'><middle><wraptext><raw>'.htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</raw></wraptext></middle></'.$align.'></style>'.($bold?'</b>':'');
        };
        $money=static function(float|int|string $v,string $bg,string $fg=self::BRAND_INK,bool $bold=false,int $size=12,int $height=28):string{
            // String values stay exact through the decimal subtraction used for the balance column.
            $value=is_float($v)?number_format($v,2,'.',''):(string)$v;
            if(!preg_match('/^-?\d+(?:\.\d{1,2})?$/D',$value))throw new \InvalidArgumentException('Exact workbook amount required');
            $fraction=str_contains($value,'.')?substr($value,strpos($value,'.')+1):'';
            $format=trim($fraction,'0')===''?'#,##0':'#,##0.00';
            return ($bold?'<b>':'').'<style bgcolor="'.$bg.'" color="'.$fg.'" nf="'.$format.'" font-size="'.$size.'" height="'.$height.'" border="none none thin'.self::BRAND_LINE.' none"><center><middle>'.$value.'</middle></center></style>'.($bold?'</b>':'');
        };
        $band=static function(string $value,string $bg,string $fg,int $height,int $size=11)use($label):array{
            return array_merge([$label($value,$bg,$fg,true,$height,$size)],array_fill(0,22,$label(' ',$bg,$fg,true,$height,$size)));
        };
        $rows=[
            $band('سرویس‌یار | لیست حقوق رانندگان | '.(string)$payroll['agency_name'],self::BRAND_GREEN,'#FFFFFF',40,18),
            $band($status.' | شماره سند: '.(string)$payroll['document_no'].' | دوره: '.$period.' | تعداد رانندگان: '.ExcelLocalization::digits((string)count($payroll['lines'])).' | مبالغ به ریال',$color,$statusInk,34,12),
            $band($note,self::BRAND_SOFT,self::BRAND_INK,34,11),
            array_map(static fn($h,$i)=>$label($h,$i===16?self::BRAND_GOLD:self::BRAND_GREEN,$i===16?self::BRAND_INK:'#FFFFFF',true,40,12),$headers,array_keys($headers)),
        ];
        $fields=['earned','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions','net_earned','agreed','paid','advance_paid','salary','balance'];
        $totals=array_fill(0,count($fields),0.0);
        $balanceTotal='0.00';
        $tariffRows=self::tariffBreakdownRows($payroll);
        $notes=[];$detailTotals=[0,0,0,0];$detailComplete=[true,true,true,true];
        foreach($payroll['lines'] as $i=>$line){
            $bg=$i%2===0?'#FFFFFF':self::BRAND_SOFT;
            $row=[$money($i+1,$bg,self::BRAND_INK,false,11)];
            foreach(['first_name','last_name','national_code','bank_account','iban'] as $field)
                $row[]=$label((string)($line[$field]??''),$bg,self::BRAND_INK,false,28,11,in_array($field,['first_name','last_name'],true)?'right':'center');
            $tariff=$tariffRows[$i+1];
            // Financial worksheet columns must exactly match the saved
            // document snapshot. Parent-tariff components are disclosure only.
            $display=$line;
            $display['balance']=DecimalSum::subtract((string)($line['salary']??0),(string)($line['paid']??0));
            if(is_numeric($tariff[2])&&is_numeric($tariff[3])){
                $notes['K'.($i+5)]='بیمه سهم شهریه اولیا: '.(string)$tariff[7].' ریال | بیمه کسرشده از حقوق: '.(string)($line['insurance_deduction']??0).' ریال. این دو مبنا مستقل هستند.';
                $notes['L'.($i+5)]='سهم‌های نرخ‌نامه اولیا و گواهی صلاحیت فقط اطلاع‌رسانی هستند؛ گواهی صلاحیت: '.(string)$tariff[8].' | کسورات واقعی سند حقوق: '.(string)$line['total_deductions'].' ریال.';
            }else{
                $notes['L'.($i+5)]='سهم‌های نرخ‌نامه نامشخص؛ ستون‌های مالی صرفاً از سند حقوق ثبت‌شده خوانده می‌شوند.';
            }
            foreach($fields as $j=>$field){
                if($field==='balance'){
                    $value=(string)$display[$field];$balanceTotal=DecimalSum::add($balanceTotal,$value);$totals[$j]=$balanceTotal;
                }else{$value=(float)($display[$field]??0);$totals[$j]+=$value;}
                $row[]=$money($value,$field==='salary'?'#FFF5D6':($field==='balance'?'#DCEDE2':($field==='net_earned'?'#DCEDE2':$bg)),$field==='total_deductions'?'#956017':self::BRAND_INK,in_array($field,['net_earned','salary','balance'],true),$field==='salary'||$field==='balance'?13:12);
            }
            $historical=!empty($line['deductions_historical']);
            $row[]=$label($historical?'ثبت‌شده در سند':'برآورد نرخ فعلی',$historical?$bg:'#FFF4E5',$historical?self::BRAND_INK:'#956017');
            $detail=$payroll['report_details'][(int)($line['driver_id']??0)]??['source'=>'unavailable','services'=>[]];
            $source=$detail['source'];
            // Zero-day historical placeholders are retained in the financial
            // evidence but are not real service/student counts in this report.
            $services=array_values(array_filter($detail['services'],static fn($s)=>(int)$s['studentCount']>0));
            $provenance=match($source){
                'snapshot'=>'جزئیات ثبت‌شده هنگام ایجاد سند؛ مسافت تعرفه در زمان ثبت سند.',
                'draft_reconciled_reference'=>'مبالغ سند ثابت؛ اجزای تعرفه از نرخ فعلی منطبق با مبنای ثبت‌شده بازیابی شده‌اند.',
                'recorded_reference'=>'تخصیص جاری هنگام ایجاد سند؛ مبنای کارکرد ثبت‌شده نیست.',
                'legacy_reference'=>'مبالغ و تعداد از سند؛ نام‌ها و مسافت‌ها مرجع فعلی منطبق با جمع سند هستند، نه تاریخچه قطعی.',
                'legacy_totals'=>'مبالغ و تعداد از سند؛ فهرست نام‌ها و مسافت تاریخی در دسترس نیست.',
                default=>'جزئیات تاریخی برای این سند ثبت نشده است.'
            };
            $names=[];$members=[];$amounts=[];$distances=[];$count=0;$gross=0;$distance=0;$distanceKnown=true;$memberKnown=true;
            $clean=static fn($s)=>preg_replace('/[\x00-\x1F\x7F]/u',' ',(string)$s)??'';
            $fmt=static fn($n)=>ExcelLocalization::digits(number_format((float)$n,floor((float)$n)===(float)$n?0:2,'.',','));
            foreach($services as $s){
                $title=$clean($s['title']);$names[]=$title;
                $count+=(int)$s['studentCount'];$gross+=(float)$s['earnedGross'];
                $amounts[]=$title.' — '.$fmt($s['earnedGross']).' ریال ('.ExcelLocalization::digits((string)$s['days']).' روز)';
                if(!isset($s['members'])||count($s['members'])!==(int)$s['studentCount']){$memberKnown=false;$distanceKnown=false;continue;}
                foreach($s['members'] as $m){
                    $name=$clean($m['name']);$members[]=$title.' — '.$name;
                    if($m['distanceKm']===null){$distanceKnown=false;$distances[]=$name.' — نامشخص';}
                    else{$distance+=(float)$m['distanceKm'];$distances[]=$title.' — '.$name.' — '.$fmt($m['distanceKm']).' کیلومتر';}
                }
            }
            $available=$source!=='unavailable';
            $values=[$available?count($services):null,$available?$count:null,$available?$gross:null,$available&&$distanceKnown?$distance:null];
            $texts=[$names,$memberKnown?$members:['فهرست تاریخی قابل تأیید نیست.'],$amounts,$distances];
            foreach($values as $j=>$value){
                if($value===null){$row[]=$label('نامشخص','#FFF4E5','#956017');$detailComplete[$j]=false;}
                else{$row[]=$money((float)$value,$bg);$detailTotals[$j]+=$value;}
                $notes[chr(84+$j).($i+5)]=$provenance."\n".implode("\n",$texts[$j]?:['موردی ثبت نشده است.']);
            }
            $rows[]=$row;
        }
        $lastData=count($rows);
        $summary=array_merge([$label('جمع کل',self::BRAND_GREEN,'#FFFFFF',true,34,13)],array_fill(0,5,$label(' ',self::BRAND_GREEN,'#FFFFFF',true,34,13)));
        foreach($totals as $j=>$value)$summary[]=$money($value,$fields[$j]==='salary'?self::BRAND_GOLD:self::BRAND_GREEN,$fields[$j]==='salary'?self::BRAND_INK:'#FFFFFF',true,13,34);
        $summary[]=$label('جمع مبالغ ردیف‌ها',self::BRAND_GREEN,'#FFFFFF',true,34,11);
        foreach($detailTotals as $j=>$value)$summary[]=$detailComplete[$j]?$money($value,self::BRAND_GREEN,'#FFFFFF',true,13,34):$label('ناقص',self::BRAND_GREEN,'#FFFFFF',true,34,11);
        $rows[]=$summary;
        $writer=\Shuchkin\SimpleXLSXGen::fromArray($rows,$draft?'حقوق - پیش‌نویس':'حقوق - قطعی')
            ->setDefaultFont('Vazirmatn')->setDefaultFontSize(11)->rightToLeft()
            ->freezePanes('D5')->autoFilter('A4:W'.max(4,$lastData))->a4Landscape(false)->setAuthor('ServiceYar');
        foreach([1,2,3] as $r)$writer->mergeCells('A'.$r.':W'.$r);
        $writer->mergeCells('A'.($lastData+1).':F'.($lastData+1));
        // Widths fit numeric cells (including large document totals) and
        // preserve account identifiers; wrapped headings avoid wasted space.
        foreach([7,18,23,16,25,35,21,19,19,19,19,21,21,21,21,23,22,23,16,19,25,24,24] as $i=>$width)$writer->setColWidth($i+1,$width);
        foreach($notes as $cell=>$note)$writer->addCellNote($cell,$note);
        if(!empty($payroll['finalized_adjustments'])){
            $head=['شماره تعدیل','شناسه راننده','شناسه دانش‌آموز','شناسه سرویس','از تاریخ','تا تاریخ (شامل)','ناخالص قبلی','ناخالص جدید','اختلاف ناخالص','اختلاف کسورات','اختلاف خالص','تسویه‌شده','مانده تعدیل'];
            $adjustmentRows=[array_map(static fn($v)=>$label($v,self::BRAND_GREEN,'#FFFFFF',true,34),$head)];
            $sum=[0,0,0,0,0];
            foreach($payroll['finalized_adjustments'] as $i=>$a){
                $bg=$i%2===0?'#FFFFFF':self::BRAND_SOFT;
                $row=[];
                foreach(['id','driver_id','student_id','service_id'] as $k)$row[]=$money((float)$a[$k],$bg);
                $row[]=$label(ExcelLocalization::jalali((string)$a['effective_from']),$bg);
                $row[]=$label(ExcelLocalization::jalali((new \DateTimeImmutable((string)$a['effective_to']))->modify('-1 day')->format('Y-m-d')),$bg);
                foreach(['old_member_gross_irr','new_member_gross_irr','gross_delta_irr','deductions_delta_irr','net_delta_irr'] as $k)
                    $row[]=$money((float)$a[$k],$bg);
                $row[]=$money((float)($a['settled_irr']??0),$bg);
                $row[]=$money((float)($a['remaining_irr']??$a['net_delta_irr']),$bg);
                foreach(['gross_delta_irr','deductions_delta_irr','net_delta_irr','settled_irr','remaining_irr'] as $j=>$k)$sum[$j]+=(int)($a[$k]??($k==='remaining_irr'?$a['net_delta_irr']:0));
                $adjustmentRows[]=$row;
            }
            $adjustmentRows[]=array_merge([$label('جمع تعدیلات مستقل',self::BRAND_GREEN,'#FFFFFF',true)],array_fill(0,7,''),
                array_map(static fn($v)=>$money((float)$v,self::BRAND_GREEN,'#FFFFFF',true),$sum));
            $adjustmentRows[]=[$label('اصل سند و مبلغ فایل بانکی تغییر نکرده است؛ این مبالغ تعدیل استحقاق هستند، نه تأیید پرداخت.',self::BRAND_SOFT,self::BRAND_INK,true)];
            $writer->addSheet($adjustmentRows,'تعدیلات حقوق تاریخی')->freezePanes('A2')->autoFilter('A1:M'.(count($adjustmentRows)-2));
            foreach([19,18,19,19,21,21,23,23,23,23,23,23,23] as $i=>$width)$writer->setColWidth($i+1,$width);
            $last=count($adjustmentRows);$writer->mergeCells('A'.$last.':M'.$last);
        }
        return $writer;
    }

    /** Official parent-side components are disclosure only, never a new withholding. */
    public static function tariffBreakdownRows(array $payroll):array
    {
        $rows=[['راننده','وضعیت مستندات','شهریه رسمی','سهم راننده تاکسی','نظارت تعرفه','هماهنگی تعرفه','بالاسری تعرفه','بیمه تعرفه','صلاحیت','اختلاف نرخ یا گردکردن','کسورات واقعی حقوق','حقوق سند']];
        foreach($payroll['lines'] as $line){
            $detail=$payroll['report_details'][(int)($line['driver_id']??0)]??[];
            $tot=array_fill_keys(['parent','driver','supervision','coordination','overhead','insurance','certificate','difference'],0);$known=true;$taxi=false;
            if(!in_array($detail['source']??'',['snapshot','draft_reconciled_reference'],true)||empty($detail['services']))$known=false;
            foreach($detail['services']??[] as $s){
                if(count($s['members']??[])!==(int)$s['studentCount'])$known=false;
                foreach($s['members']??[] as $m){
                    if(!isset($m['feeSource'])){$known=false;continue;}
                    if($m['feeSource']!=='taxi')continue;
                    $taxi=true;$e=$m['tariffEvidence']??null;
                    if(!$e||(int)$s['days']!==30){$known=false;continue;}
                    foreach($tot as $k=>$_)$tot[$k]+=(int)$e[$k];
                }
            }
            $label=$known?($taxi?(($detail['source']??'')==='draft_reconciled_reference'?'مرجع فعلی منطبق ـ پیش‌نویس':'منطبق با نرخ ثبت‌شده'):'بدون سهم تاکسی'):'ناقص ـ نیازمند مستندات';
            $name=chr(0).trim((string)($line['first_name']??'').' '.(string)($line['last_name']??''));
            $rows[]=array_merge([$name,$label],$known?array_values($tot):array_fill(0,8,'نامشخص'),[(float)($line['total_deductions']??0),(float)($line['salary']??0)]);
        }
        return $rows;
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
        // Keep the original Mehr layout intact; append an auditable financial ledger after column AS.
        $headers=['AT'=>'کارکرد ناخالص (ریال)','AU'=>'مدیریت، نظارت و بازرسی','AV'=>'اطلاع‌رسانی و هماهنگی','AW'=>'بالاسری شرکت','AX'=>'بیمه راننده','AY'=>'جمع کسورات','AZ'=>'خالص محاسباتی (ریال)','BA'=>'مساعده پرداخت‌شده (ریال)'];
        foreach($headers as $column=>$label)self::put($byNumber[3],$column,$label);
        $xpath->query('/s:worksheet/s:dimension')->item(0)->setAttribute('ref','A1:BA'.(114+$offset));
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
            foreach(['AT'=>(float)$line['earned'],'AU'=>(float)$line['supervision_deduction'],'AV'=>(float)$line['coordination_deduction'],'AW'=>(float)$line['overhead_deduction'],'AX'=>(float)$line['insurance_deduction'],'AY'=>(float)$line['total_deductions'],'AZ'=>(float)$line['net_earned'],'BA'=>(float)($line['advance_paid']??0)] as $column=>$amount){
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
