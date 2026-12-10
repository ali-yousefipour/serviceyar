<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Reports\OrganizationReport as R;
use ServiceYar\Auth\AuthException;
$p=Connection::get();
if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'||$p->query('SELECT DATABASE()')->fetchColumn()!=='serviceyar_test')throw new RuntimeException('Disposable database required');
function okOrg(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function deniedOrg(callable $fn):void{try{$fn();}catch(AuthException $e){okOrg($e->status===403,'Expected 403');return;}throw new RuntimeException('Scope bypass');}
$start=microtime(true);$p->beginTransaction();
try{
    $p->exec("INSERT INTO users(uuid,username,password_hash,is_active) VALUES(UUID(),'org-test-admin','test-only',1)");
    $admin=(int)$p->lastInsertId();$p->exec("INSERT INTO user_roles(user_id,role_id) SELECT $admin,id FROM roles WHERE name='super_admin'");
    $p->exec("INSERT INTO users(uuid,username,password_hash,is_active) VALUES(UUID(),'org-test-manager','test-only',1)");
    $manager=(int)$p->lastInsertId();$p->exec("INSERT INTO user_roles(user_id,role_id) SELECT $manager,id FROM roles WHERE name='agency_admin'");
    $ids=[];$schoolIds=[];$serviceIds=[];
    $p->exec("INSERT INTO school_catalog(education_code,name,region) VALUES('ORG-TEST-REF','Shared reference','org-test-region')");
    $catalog=(int)$p->lastInsertId();
    // Bounded fixture batches, no external providers and no changes outside rollback.
    for($i=0;$i<65;$i++){
        $p->exec("INSERT INTO agencies(uuid,name,is_active) VALUES(UUID(),'Org fixture $i',1)");$a=(int)$p->lastInsertId();$ids[]=$a;
        $p->exec("INSERT INTO schools(uuid,agency_id,name,region,is_active) VALUES(UUID(),$a,'School $i','org-test-region',1)");$school=(int)$p->lastInsertId();$schoolIds[]=$school;
        $p->exec("INSERT INTO agency_school_catalog(agency_id,catalog_school_id,linked_school_id) VALUES($a,$catalog,$school)");
        $values=[];for($j=0;$j<80;$j++)$values[]="(UUID(),$a,'Driver','Fixture','active',1)";
        $p->exec('INSERT INTO drivers(uuid,agency_id,first_name,last_name,status,is_active) VALUES'.implode(',',$values));$driver=(int)$p->lastInsertId();
        $p->exec("INSERT INTO vehicles(agency_id,plate,capacity,is_active) VALUES($a,'ORG-$i',4,1)");$vehicle=(int)$p->lastInsertId();
        $p->exec("UPDATE drivers SET vehicle_id=$vehicle WHERE id=$driver AND agency_id=$a");
        $p->exec("INSERT INTO services(uuid,agency_id,title,school_id,driver_id,status,is_active) VALUES(UUID(),$a,'Service $i',$school,$driver,'active',1)");$service=(int)$p->lastInsertId();$serviceIds[]=$service;
        for($batch=0;$batch<4;$batch++){
            $values=[];for($j=0;$j<200;$j++)$values[]="(UUID(),$a,$school,'Student','Fixture','1405-1406','assigned',1)";
            $p->exec('INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,academic_year,service_status,is_active) VALUES'.implode(',',$values));
        }
        $p->exec("INSERT INTO service_students(service_id,student_id) SELECT $service,id FROM students WHERE agency_id=$a");
    }
    $p->exec("INSERT INTO agency_users(agency_id,user_id) VALUES({$ids[0]},$manager)");
    $s=['id'=>$admin];$m=['id'=>$manager];$f=['scope'=>'selected','agencyIds'=>implode(',',$ids),'region'=>'org-test-region','academicYear'=>'1405-1406','limit'=>20];
    $queryStart=microtime(true);$r=R::build($s,$f,true);printf("Organization operational aggregation: %.3fs\n",microtime(true)-$queryStart);okOrg($r['pagination']['total']===65,'65 companies');
    okOrg($r['summary']['active_students']===52000,'52k active students');
    okOrg(array_sum(array_column($r['items'],'active_drivers'))===65,'Region limits drivers to linked service assets');
    okOrg(array_sum(array_column($r['items'],'covered'))===52000,'Unique assignments reconcile');
    okOrg($r['summary']['unique_catalog_schools']===1,'Shared school counted only once in organization');
    okOrg($r['items'][0]['free_seats']===null,'Unknown free capacity not zero');
    okOrg($r['items'][0]['missing_history']===800&&$r['items'][0]['incomplete_students']===800,'Quality flags deduplicate affected students');
    okOrg(count($r['definitions'])===count($r['columns']),'Every metric has provenance');
    okOrg(count(array_filter($r['series'],static fn($x)=>$x['kind']==='year'))===65,'Annual civil-date comparison');
    $unfiltered=$f;unset($unfiltered['region']);$all=R::build($s,$unfiltered,true);
    okOrg(array_sum(array_column($all['items'],'active_drivers'))===5200,'5200 active driver records');
    $page=R::build($s,$f+['page'=>2,'summaryVersion'=>$r['summaryVersion']]);okOrg(count($page['items'])===20,'Pagination');
    $detail=R::drill($s,$f+['companyId'=>$ids[0],'level'=>'schools']);okOrg((int)$detail['items'][0]['students']===800,'School reconciliation');
    $detail=R::drill($s,$f+['companyId'=>$ids[0],'schoolId'=>$schoolIds[0],'level'=>'services']);okOrg((int)$detail['items'][0]['students']===800,'Service reconciliation');
    $detail=R::drill($s,$f+['companyId'=>$ids[0],'schoolId'=>$schoolIds[0],'serviceId'=>$serviceIds[0],'level'=>'students']);okOrg($detail['pagination']['total']===800,'Record drill');
    deniedOrg(fn()=>R::build($m,$f));deniedOrg(fn()=>R::build($m,['scope'=>'all']));
    deniedOrg(fn()=>R::build($m,['scope'=>'current','agencyId'=>$ids[1]]));
    deniedOrg(fn()=>R::drill($s,['scope'=>'current','agencyId'=>$ids[0],'companyId'=>$ids[1]]));
    deniedOrg(fn()=>R::drill($s,$f+['companyId'=>$ids[0],'schoolId'=>$schoolIds[1],'level'=>'services']));
    deniedOrg(fn()=>R::build(['id'=>$admin,'impersonation'=>['agencyId'=>$ids[0]]],$f));
    $current=R::build($m,['scope'=>'current','agencyId'=>$ids[0]],true);okOrg($current['summary']['active_students']===800,'Manager current scope');
    $financial=R::build($s,['scope'=>'current','agencyId'=>$ids[0],'section'=>'finance'],true);okOrg($financial['items'][0]['income']===null&&$financial['items'][0]['approved_salary']===null,'No accounting/payroll evidence remains unknown');
    $activity=R::build($s,['scope'=>'current','agencyId'=>$ids[0],'section'=>'activity'],true);okOrg($activity['items'][0]['request_count']===null,'No request evidence remains unknown');
    $a=$ids[0];$today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
    $p->exec("INSERT INTO accounting_accounts(agency_id,code,title) VALUES($a,'ORG-REV','Revenue fixture')");$revenue=(int)$p->lastInsertId();
    $p->exec("INSERT INTO accounting_accounts(agency_id,code,title) VALUES($a,'ORG-CASH','Cash fixture')");$cash=(int)$p->lastInsertId();
    \ServiceYar\Domain\ReportAccountClasses::save($admin,$a,['classes'=>[$revenue=>'income',$cash=>'cash_asset']]);
    $p->exec("INSERT INTO accounting_documents(agency_id,document_no,document_date,status,total_amount) VALUES($a,'ORG-DOC','$today','approved',123456789.25)");$doc=(int)$p->lastInsertId();
    $p->exec("INSERT INTO accounting_document_lines(document_id,account_id,debit,credit) VALUES($doc,$revenue,0,123456789.25),($doc,$cash,123456789.25,0)");
    $p->exec("INSERT INTO supervision_request_events(agency_id,actor_id,correlation_id,module,operation,origin,http_status,duration_ms,recorded_at) VALUES($a,$manager,'abababababababab','students','update','api',409,10,'$today 12:00:00')");
    $financial=R::build($s,['scope'=>'current','agencyId'=>$a,'section'=>'finance','dateFrom'=>$today,'dateTo'=>$today],true);
    okOrg($financial['items'][0]['income']==='123456789.25','Exact classified income from approved journal');
    $activity=R::build($s,['scope'=>'current','agencyId'=>$a,'section'=>'activity','dateFrom'=>$today,'dateTo'=>$today],true);
    okOrg((int)$activity['items'][0]['request_count']===1&&(int)$activity['items'][0]['active_users']===1&&$activity['items'][0]['error_rate']==='100.00','Observed scoped request metrics');
    okOrg(count($activity['moduleUsage'])===1&&$activity['moduleUsage'][0]['module']==='students','Module evidence');
    $financeScope=['scope'=>'current','agencyId'=>$a,'companyId'=>$a,'section'=>'finance','dateFrom'=>$today,'dateTo'=>$today];
    $detail=R::drill($s,$financeScope+['detailKey'=>'profit-loss']);
    okOrg($detail['totals']['income']==='123456789.25','Organization financial detail reconciles exactly');
    $detail=R::drill($s,$financeScope+['detailKey'=>'accounting-journal']);
    okOrg($detail['pagination']['total']===2,'Approved journal source lines');
    $activityScope=['scope'=>'current','agencyId'=>$a,'companyId'=>$a,'section'=>'activity','dateFrom'=>$today,'dateTo'=>$today];
    $detail=R::drill($s,$activityScope+['detailKey'=>'supervision-errors','auditModule'=>'students','actorId'=>$manager]);
    okOrg($detail['pagination']['total']===1&&(int)$detail['items'][0]['http_status']===409,'Organization activity source reconciles');
    $detail=R::drill($s,$activityScope+['detailKey'=>'members']);
    okOrg($detail['pagination']['total']===1&&(int)$detail['items'][0]['request_count']===1,'Member activity source');
    deniedOrg(fn()=>R::drill($m,array_replace($financeScope,['agencyId'=>$ids[1],'companyId'=>$ids[1]])));
    deniedOrg(fn()=>R::drill($s,$activityScope+['detailKey'=>'supervision-auth']));
    deniedOrg(fn()=>R::drill($s,$financeScope+['detailKey'=>'supervision-requests']));
    okOrg(R::options($s)['supervisionDiagnostics']['ready']===true&&R::options($m)['supervisionDiagnostics']===null,'Admin-only structural diagnostics');
    echo "Organization financial/activity drill, module scoping and readiness diagnostics PASS\n";
    $f2=['scope'=>'selected','agencyIds'=>implode(',',$ids),'section'=>'finance','dateFrom'=>$today,'dateTo'=>$today];
    $queryStart=microtime(true);$financialAll=R::build($s,$f2,true);printf("Organization 65-company finance aggregation: %.3fs\n",microtime(true)-$queryStart);
    okOrg($financialAll['pagination']['total']===65&&$financialAll['items'][0]['income']==='123456789.25'&&$financialAll['items'][1]['income']===null,'Exact organization finance, no invented values');
    deniedOrg(fn()=>R::build($m,['scope'=>'current','agencyId'=>$ids[1],'section'=>'finance'],true));
    $file=\ServiceYar\Reports\ReportOutput::build('xlsx',$r['columns'],$r['items'],65,[],[],$r['note']);\ServiceYar\Reports\ReportOutput::appendSheets($file,[['name'=>'تعاریف','columns'=>['metric'=>'شاخص'],'rows'=>$r['definitions']]]);$zip=new ZipArchive();okOrg($zip->open($file)===true,'XLSX opens');okOrg($zip->locateName('xl/worksheets/sheet2.xml')!==false&&$zip->locateName('xl/worksheets/sheet3.xml')!==false,'Summary and definitions sheets');$zip->close();unlink($file);
    $csv=R::stageExport($s,$f+['format'=>'csv','summaryVersion'=>$r['summaryVersion']]);require_once __DIR__.'/report-acceptance-assertions.php';acceptanceCsv($csv['file'],$r['columns'],[],$r['items'],65,'organization');
    deniedOrg(fn()=>R::stageExport($m,$f+['format'=>'csv']));
    file_put_contents('/tmp/serviceyar-report-organization-evidence.json',json_encode(['organization'=>['preview'=>true,'export_rows'=>65,'max_rows'=>65,'filtered'=>true,'denied'=>true,'volume'=>true,'csv_content'=>true,'page_content'=>true,'tenant_export_denied'=>true,'tenant_preview_denied'=>true]],JSON_THROW_ON_ERROR));
    printf("Organization scale: 65 companies, 52000 students, 5200 drivers, distinct catalog and scope/drill/export checks PASS (%.2fs)\n",microtime(true)-$start);
}finally{if($p->inTransaction())$p->rollBack();}
