<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/src/bootstrap.php';
use ServiceYar\Reports\ReportRegistry;
$evidence=[];
foreach(['/tmp/serviceyar-report-engine-evidence.json','/tmp/serviceyar-report-estimate-evidence.json','/tmp/serviceyar-report-organization-evidence.json'] as $path){
    if(is_file($path)&&getenv('SERVICEYAR_TEST_DATABASE')==='1'){
        foreach(json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR) as $key=>$data)$evidence[$key]=array_replace($evidence[$key]??[],$data);
    }
}
$out=fopen('php://stdout','wb');
fputcsv($out,['report','title','category','registry','api_dispatch','shared_ui','filters','data_totals','effective_dates','deduplication','export_preview','complete_rows','tenant_role','volume','automated_report_specific','production','observed_max_rows','verified_csv_rows','csv_content','page_content','invalid_filter_rejection','tenant_preview_export_rejection','missing_role_preview_export_rejection','nonempty_fixture','semantic_filter_fixture','semantic_totals_fixture','semantic_dates_fixture','semantic_dedup_fixture'],';', '"','');
foreach(ReportRegistry::keys() as $key){
    $d=ReportRegistry::definition($key);$e=$evidence[$key]??[];
    $ran=!empty($e['preview']);$export=array_key_exists('export_rows',$e);
    fputcsv($out,[$key,$d['title'],ReportRegistry::category($key,$d),'PASS','PARTIAL','PARTIAL',!empty($e['filtered'])?'PARTIAL':'UNVERIFIED','UNVERIFIED','UNVERIFIED','UNVERIFIED',!empty($e['csv_content'])?'PASS':'UNVERIFIED',$export?'PASS':'UNVERIFIED',!empty($e['denied'])?'PARTIAL':'UNVERIFIED',!empty($e['volume'])?'PASS':'UNVERIFIED',$ran?'PASS':'UNVERIFIED','UNVERIFIED',$e['max_rows']??'',$e['export_rows']??'',!empty($e['csv_content'])?'PASS':'UNVERIFIED',!empty($e['page_content'])?'PASS':'UNVERIFIED',!empty($e['invalid_filter_denied'])?'PASS':'UNVERIFIED',(!empty($e['tenant_preview_denied'])&&!empty($e['tenant_export_denied']))?'PASS':'UNVERIFIED',!empty($e['role_denied'])?'PASS':'UNVERIFIED',($e['export_rows']??0)>0?'PASS':'UNVERIFIED',!empty($e['semantic_filter'])?'PASS':'UNVERIFIED',!empty($e['semantic_totals'])?'PASS':'UNVERIFIED',!empty($e['semantic_dates'])?'PASS':'UNVERIFIED',!empty($e['semantic_dedup'])?'PASS':'UNVERIFIED'],';','"','');
}
$e=$evidence['organization']??[];$ran=!empty($e['preview']);$export=array_key_exists('export_rows',$e);
fputcsv($out,['organization','مدیریت سازمانی','organization','PASS','PARTIAL','PARTIAL',$ran?'PARTIAL':'UNVERIFIED',$ran?'PARTIAL':'UNVERIFIED','UNVERIFIED',$ran?'PARTIAL':'UNVERIFIED',!empty($e['csv_content'])?'PASS':'UNVERIFIED',$export?'PASS':'UNVERIFIED',!empty($e['denied'])?'PARTIAL':'UNVERIFIED',!empty($e['volume'])?'PASS':'UNVERIFIED',$ran?'PASS':'UNVERIFIED','UNVERIFIED',$e['max_rows']??'',$e['export_rows']??'',!empty($e['csv_content'])?'PASS':'UNVERIFIED',!empty($e['page_content'])?'PASS':'UNVERIFIED',!empty($e['invalid_filter_denied'])?'PASS':'UNVERIFIED',(!empty($e['tenant_preview_denied'])&&!empty($e['tenant_export_denied']))?'PASS':'UNVERIFIED',!empty($e['role_denied'])?'PASS':'UNVERIFIED',($e['export_rows']??0)>0?'PASS':'UNVERIFIED',!empty($e['semantic_filter'])?'PASS':'UNVERIFIED',!empty($e['semantic_totals'])?'PASS':'UNVERIFIED',!empty($e['semantic_dates'])?'PASS':'UNVERIFIED',!empty($e['semantic_dedup'])?'PASS':'UNVERIFIED'],';','"','');
