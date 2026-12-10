<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/src/bootstrap.php';
use ServiceYar\Reports\ReportRegistry;
$out=fopen('php://stdout','wb');
fputcsv($out,['report','title','category','registry','api_dispatch','shared_ui','filters','data_totals','effective_dates','deduplication','export_preview','complete_rows','tenant_role','volume','automated_report_specific','production'],';', '"','');
foreach(ReportRegistry::keys() as $key){
    $d=ReportRegistry::definition($key);
    fputcsv($out,[$key,$d['title'],ReportRegistry::category($key,$d),'PASS','PARTIAL','PARTIAL',...array_fill(0,10,'UNVERIFIED')],';','"','');
}
fputcsv($out,['organization','مدیریت سازمانی','organization','PASS','PARTIAL','PARTIAL',...array_fill(0,10,'UNVERIFIED')],';','"','');
