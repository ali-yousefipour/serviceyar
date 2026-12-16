<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use ServiceYar\Domain\Math\DecimalSum;
use ServiceYar\Domain\OperationsService;
use Shuchkin\SimpleXLSXGen;

/** Excel output for the operational receipt/payment report. */
final class ReceiptPaymentWorkbook
{
    private static function text(string $value):string
    {
        $value=preg_replace('/[\x00-\x1F\x7F]/u',' ',$value)??'';
        if(preg_match('/^[=+\-@]/u',$value))$value="'".$value;
        return chr(0).$value;
    }

    private static function money(string|int $value,string $background='#FFFFFF',bool $bold=false):string
    {
        $raw=(string)$value;
        if(!DecimalSum::excelNumericSafe($raw))return self::text($raw);
        $number=(float)$raw;
        $format=floor($number)===$number?'#,##0':'#,##0.00';
        $style='<style bgcolor="'.$background.'" color="#173B2C" nf="'.$format.'" border="none none thin#D4E6D9 none">';
        return ($bold?'<b>':'').$style.'<center><middle>'.number_format($number,2,'.','').'</middle></center></style>'.($bold?'</b>':'');
    }

    public static function download(int $uid,int $aid,array $filter):never
    {
        require_once __DIR__.'/../Vendor/SimpleXLSXGen.php';
        $report=OperationsService::ledgerReport($uid,$aid,$filter);
        $partyType=(string)$report['partyType'];
        $partyLabel=match($partyType){'student'=>'دانش‌آموزان','driver'=>'رانندگان',default=>'همه طرف‌حساب‌ها'};
        $range=ExcelLocalization::jalali((string)$report['from']).' تا '.ExcelLocalization::jalali((string)$report['to']);
        $agency=\ServiceYar\Database\Connection::get()->prepare('SELECT name FROM agencies WHERE id=?');
        $agency->execute([$aid]);$agencyName=(string)($agency->fetchColumn()?:'شرکت');
        $label=static fn(string $value,string $background,string $color='#173B2C',int $size=11):string=>
            '<style bgcolor="'.$background.'" color="'.$color.'" font-size="'.$size.'" height="28"><center><middle><wraptext><raw>'.
            htmlspecialchars(preg_replace('/[\x00-\x1F\x7F]/u',' ',$value)??'',ENT_XML1|ENT_QUOTES,'UTF-8').'</raw></wraptext></middle></center></style>';
        $rows=[
            [$label('سرویس‌یار | گزارش دریافت و پرداخت', '#005B35','#FFFFFF',16)],
            [$label($agencyName.' | '.$partyLabel.' | '.$range.' | همه مبالغ به ریال', '#EDF5EE')],
            array_map(static fn(string $heading):string=>$label($heading,'#005B35','#FFFFFF'),
                ['نوع طرف حساب','نام طرف حساب','دریافت (ریال)','پرداخت (ریال)','حقوق پرداختی (ریال)','مساعده (ریال)','پرداخت رانندهٔ نامشخص (ریال)','خالص دریافت (ریال)'])
        ];
        foreach($report['items'] as $index=>$item){
            $background=$index%2===0?'#FFFFFF':'#F3F8F4';
            $receipt=(string)$item['receipts'];$payment=(string)$item['payments'];
            $net=DecimalSum::subtract($receipt,$payment);
            $type=match((string)$item['party_type']){'student'=>'دانش‌آموز','driver'=>'راننده','school'=>'مدرسه','agency'=>'شرکت','invoice'=>'فاکتور',default=>(string)$item['party_type']};
            $rows[]=[self::text($type),self::text((string)($item['party_name']??'')?:'شماره '.$item['party_id']),
                self::money($receipt,$background),self::money($payment,$background),
                self::money((string)($item['driver_salary_paid']??'0'),$background),
                self::money((string)($item['driver_advance_paid']??'0'),$background),
                self::money((string)($item['driver_unclassified_paid']??'0'),$background),self::money($net,$background)];
        }
        $rows[]=[self::text('جمع کل'),self::text(''),self::money((string)$report['totals']['receipts'],'#E8F5ED',true),
            self::money((string)$report['totals']['payments'],'#E8F5ED',true),
            self::money((string)$report['totals']['driverSalaryPaid'],'#E8F5ED',true),
            self::money((string)$report['totals']['driverAdvancePaid'],'#E8F5ED',true),
            self::money((string)$report['totals']['driverUnclassifiedPaid'],'#E8F5ED',true),
            self::money((string)$report['totals']['net'],'#E8F5ED',true)];
        $last=count($rows);
        $book=(new SimpleXLSXGen())->setDefaultFont('Vazirmatn')->setDefaultFontSize(11)->rightToLeft()
            ->addSheet($rows,'دریافت و پرداخت')->freezePanes('A4')->autoFilter('A3:H'.max(3,$last-1))
            ->a4Landscape(true)->setAuthor('ServiceYar');
        foreach([21,30,18,18,20,17,25,20] as $i=>$width)$book->setColWidth($i+1,$width);
        if($partyType==='driver'){
            $balances=$report['driverBalances']??[];$balanceRows=[
                [$label('سرویس‌یار | تطبیق مانده رانندگان','#005B35','#FFFFFF',16)],
                [$label('محدوده: حقوق قطعی و تسویه‌های معتبر مستند؛ این مانده، مانده افتتاحیه یا کل حساب جاری نیست.','#EDF5EE')],
                array_map(static fn(string $heading):string=>$label($heading,'#005B35','#FFFFFF'),
                    ['راننده','دوره‌های قطعی','حقوق قطعی (ریال)','پرداخت ثبت‌شده در سند (ریال)','پرداخت عادی شامل مساعده (ریال)','خالص تعدیلات (ریال)','بستانکاری راننده / بدهی شرکت (ریال)','بدهکاری راننده / بستانکاری شرکت (ریال)','وضعیت تطبیق'])
            ];
            foreach($balances as $index=>$balance){
                $background=$index%2===0?'#FFFFFF':'#F3F8F4';
                $state=match((string)$balance['review_state']){'documented_scope_only'=>'مستند در محدوده حقوق قطعی','no_approved_period'=>'بدون دوره حقوق قطعی',default=>'نیازمند تطبیق'};
                $balanceRows[]=[self::text((string)$balance['driver_name']),self::money((string)$balance['approved_periods'],$background),
                    self::money((string)$balance['approved_salary'],$background),self::money((string)$balance['snapshot_paid'],$background),
                    self::money((string)$balance['ordinary_paid'],$background),self::money((string)$balance['adjustment_net'],$background),
                    $balance['driver_credit']===null?self::text('نیازمند تطبیق'):self::money((string)$balance['driver_credit'],$background),
                    $balance['driver_debit']===null?self::text('نیازمند تطبیق'):self::money((string)$balance['driver_debit'],$background),self::text($state)];
            }
            $balanceTotals=$report['driverBalanceTotals']??[];$credit=$balanceTotals['fullyDocumented']??false;
            $balanceRows[]=[self::text('جمع رانندگان'),self::text(''),self::text(''),self::text(''),self::text(''),self::text(''),
                $credit?self::money((string)$balanceTotals['driverCredit'],'#E8F5ED',true):self::text('نیازمند تطبیق'),
                $credit?self::money((string)$balanceTotals['driverDebit'],'#E8F5ED',true):self::text('نیازمند تطبیق'),
                self::text($credit?'همه ردیف‌ها مستندند':'یک یا چند ردیف نیازمند تطبیق')];
            $lastBalance=count($balanceRows);
            $book->addSheet($balanceRows,'مانده رانندگان')->freezePanes('A4')->autoFilter('A3:I'.max(3,$lastBalance-1))->a4Landscape(true);
            foreach([28,15,20,24,27,19,29,30,24] as $i=>$width)$book->setColWidth($i+1,$width);
        }
        header('Cache-Control: private, no-store');
        $book->downloadAs('serviceyar-receipt-payment.xlsx');
        exit;
    }
}
