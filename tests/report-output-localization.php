<?php
declare(strict_types=1);
require __DIR__.'/../backend/src/bootstrap.php';

use ServiceYar\Reports\ReportOutput;

function reportOutputCheck(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$columns=['plate'=>'پلاک','amount'=>'مبلغ (ریال)'];
$rows=[['plate'=>'42-647ط59','amount'=>'1200.50']];
$html=ReportOutput::build('html',$columns,$rows,1,['amount'],['amount'=>'1200.50'],'گزارش شماره 2');
try{
    $text=file_get_contents($html);
    reportOutputCheck(is_string($text)&&str_contains($text,'۴۲ ط ۶۴۷ ـ ایران ۵۹'),'Printable plate uses the standard Iranian order');
    reportOutputCheck(str_contains($text,'۱۲۰۰.۵۰')&&str_contains($text,'گزارش شماره ۲'),'Printable report localizes data, totals, and notes');
    reportOutputCheck(!str_contains($text,'1200.50'),'Printable report does not leak ASCII amount digits');
}finally{@unlink($html);}

$csv=ReportOutput::build('csv',$columns,$rows,1,['amount'],['amount'=>'1200.50']);
try{
    $text=file_get_contents($csv);
    reportOutputCheck(is_string($text)&&str_contains($text,'1200.50'),'CSV keeps exact ASCII numeric values');
    reportOutputCheck(!str_contains($text,'۱۲۰۰.۵۰'),'CSV amounts are not presentation-localized');
}finally{@unlink($csv);}

echo "Printable report digits and Iranian plates are localized; CSV numeric values remain exact.\n";
