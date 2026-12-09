<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Reports\ReportEngine;
use ServiceYar\Reports\ReportRegistry;
use ServiceYar\Reports\ReportOutput;
use ServiceYar\Reports\ReportService;
use ServiceYar\Support\Uuid;

if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'||!str_starts_with((string)config('DB_DATABASE'),'serviceyar_test'))
    throw new RuntimeException('Run report scale regression only on an opted-in test database.');
function reportCheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function reportReject(callable $fn,string $code):void{
    try{$fn();}catch(AuthException $e){reportCheck($e->codeName===$code,'Unexpected report rejection '.$e->codeName);return;}
    throw new RuntimeException('Missing report rejection '.$code);
}
$p=Connection::get();$p->beginTransaction();$started=microtime(true);
try{
    $tag=bin2hex(random_bytes(5));
    $p->prepare('INSERT INTO agencies(uuid,name) VALUES(?,?)')->execute([Uuid::v4(),'Report volume '.$tag]);$agency=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO agencies(uuid,name) VALUES(?,?)')->execute([Uuid::v4(),'Foreign '.$tag]);$foreign=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO users(uuid,username,password_hash,is_active) VALUES(?,?,?,1)')->execute([Uuid::v4(),'report_scale_'.$tag,password_hash('test-only',PASSWORD_DEFAULT)]);$user=(int)$p->lastInsertId();
    $role=(int)$p->query("SELECT id FROM roles WHERE name='school_company_manager'")->fetchColumn();
    $p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$user,$role]);
    $p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')->execute([$agency,$user]);
    $p->prepare('INSERT INTO schools(uuid,agency_id,name) VALUES(?,?,?)')->execute([Uuid::v4(),$agency,'Scale school']);$school=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO schools(uuid,agency_id,name) VALUES(?,?,?)')->execute([Uuid::v4(),$foreign,'FOREIGN SECRET']);$foreignSchool=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,monthly_fee) VALUES(?,?,?,?,?,?)')->execute([Uuid::v4(),$foreign,$foreignSchool,'Foreign','Secret',1]);
    // Generate the real 50k pupil and 5k driver data in bounded SQL statements.
    $digit='(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
    $sequence="(SELECT a.n+10*b.n+100*c.n+1000*d.n+10000*e.n AS n FROM $digit a CROSS JOIN $digit b CROSS JOIN $digit c CROSS JOIN $digit d CROSS JOIN $digit e) seq";
    $q=$p->prepare("INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,academic_year,monthly_fee,is_active)
        SELECT UUID(),?,?,'Fixture',CONCAT('Pupil ',n),'1405-1406',9999999999.99,1 FROM $sequence WHERE n<50000");
    $q->execute([$agency,$school]);reportCheck($q->rowCount()===50000,'Student volume fixture failed');
    $q=$p->prepare("INSERT INTO drivers(uuid,agency_id,first_name,last_name,status,is_active)
        SELECT UUID(),?,'Fixture',CONCAT('Driver ',n),'active',1 FROM $sequence WHERE n<5000");
    $q->execute([$agency]);reportCheck($q->rowCount()===5000,'Driver volume fixture failed');
    $filters=['columns'=>'id,first_name,last_name,school_name,monthly_fee','schoolId'=>(string)$school,'sortBy'=>'id','sortDir'=>'asc','limit'=>'200'];
    $start=microtime(true);
    $before=(int)$p->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
    $preview=ReportEngine::preview($user,$agency,'students',$filters);
    $queries=(int)$p->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1]-$before;
    reportCheck($preview['pagination']['total']===50000&&count($preview['items'])===200,'50k preview count');
    reportCheck($preview['totals']['monthly_fee']==='499999999999500.00','Exact large DECIMAL aggregation');
    reportCheck($preview['items'][0]['school_name']==='Scale school','Named school resolution');
    reportCheck($queries<=50,'Preview must not issue per-row or per-page queries: '.$queries);
    $plan=ReportEngine::plan($user,$agency,'students',$filters);
    $summary=ReportEngine::summary($p,$plan);
    $memory=memory_get_usage(true);$exportStart=microtime(true);
    $xlsx=ReportOutput::build('xlsx',$plan['columns'],ReportEngine::rows($p,$plan),$summary['total'],$plan['money'],$summary['totals']);
    $csv=ReportOutput::build('csv',$plan['columns'],ReportEngine::rows($p,$plan),$summary['total'],$plan['money'],$summary['totals']);
    try{
        $zip=new ZipArchive();reportCheck($zip->open($xlsx)===true,'Open large XLSX');
        $stream=$zip->getStream('xl/worksheets/sheet1.xml');reportCheck(is_resource($stream),'Large XLSX sheet');
        $rows=0;$tail='';
        while(!feof($stream)){
            $chunk=$tail.fread($stream,65536);
            $last=strrpos($chunk,'<');
            if($last===false){$tail=$chunk;continue;}
            $rows+=substr_count(substr($chunk,0,$last),'<row r="');$tail=substr($chunk,$last);
        }
        $rows+=substr_count($tail,'<row r="');fclose($stream);
        reportCheck($rows===50001,'XLSX must contain all 50k students plus header');
        reportCheck(str_contains((string)$zip->getFromName('xl/worksheets/sheet2.xml'),'499999999999500.00'),'Exact XLSX summary');
        $zip->close();
        $f=fopen($csv,'rb');$count=0;
        while(fgetcsv($f,0,',','"','')!==false)$count++;
        fclose($f);reportCheck($count===50001,'CSV must contain all 50k students plus header');
    }finally{@unlink($xlsx);@unlink($csv);}
    reportCheck(memory_get_peak_usage(true)-$memory<64*1024*1024,'Large export exceeded 64 MiB additional peak memory');
    echo 'Report 50k preview queries='.$queries.'; preview/export seconds='.round(microtime(true)-$start,3).'; export seconds='.round(microtime(true)-$exportStart,3).'; peak bytes='.memory_get_peak_usage(true)."\n";
    // Row values can change without altering count or aggregate. Even an
    // off-page mutation must invalidate the confirmed snapshot.
    $same=ReportEngine::preview($user,$agency,'students',$filters+['page'=>'2','summaryVersion'=>$preview['summaryVersion']]);
    reportCheck($same['summaryVersion']===$preview['summaryVersion'],'Stable fingerprint across pages');
    reportCheck(!array_key_exists('__report_id',$same['items'][0]),'Internal identity must not leak');
    $p->prepare("UPDATE students SET last_name='Changed off page' WHERE agency_id=? AND last_name='Pupil 49999'")->execute([$agency]);
    reportReject(fn()=>ReportEngine::preview($user,$agency,'students',$filters+['summaryVersion'=>$preview['summaryVersion']]),'REPORT_PREVIEW_STALE');
    reportReject(fn()=>ReportEngine::export($user,$agency,'students',$filters+['format'=>'csv','summaryVersion'=>$preview['summaryVersion']]),'REPORT_PREVIEW_STALE');
    $p->prepare("UPDATE students SET last_name='Pupil 49999' WHERE agency_id=? AND last_name='Changed off page'")->execute([$agency]);
    $restored=ReportEngine::preview($user,$agency,'students',$filters+['summaryVersion'=>$preview['summaryVersion']]);
    reportCheck($restored['summaryVersion']===$preview['summaryVersion'],'Exact restored snapshot');
    echo "Report full-row fingerprint, stable paging and stale export: OK\n";
    $driverPreview=ReportEngine::preview($user,$agency,'drivers',['columns'=>'id,first_name,last_name','limit'=>'200']);
    reportCheck($driverPreview['pagination']['total']===5000,'5k drivers');
    reportReject(fn()=>ReportEngine::preview($user,$foreign,'students',[]),'SCOPE_FORBIDDEN');
    reportReject(fn()=>ReportEngine::preview($user,$agency,'students',['columns'=>'id,agency_id']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>ReportEngine::preview($user,$agency,'students',['sortBy'=>'id; DROP TABLE students']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>ReportEngine::preview($user,$agency,'drivers',['schoolId'=>(string)$school]),'INVALID_REPORT_QUERY');
    // Real ledger beyond the historical 5,000-row cap and DECIMAL totals.
    $q=$p->prepare("INSERT INTO ledger_entries(agency_id,party_type,party_id,direction,amount,entry_date,created_by,is_active)
        SELECT ?,'school',?,IF(n<4000,'receipt','payment'),1000.25,'2026-11-01',?,1 FROM $sequence WHERE n<6001");
    $q->execute([$agency,$school,$user]);
    $ledger=ReportEngine::preview($user,$agency,'ledger',['columns'=>'id,direction,amount','limit'=>'200']);
    reportCheck($ledger['pagination']['total']===6001,'Ledger must count beyond 5,000');
    reportCheck($ledger['totals']['receipts']==='4001000.00'&&$ledger['totals']['payments']==='2001500.25'&&$ledger['totals']['balance']==='1999499.75','Exact ledger totals');
    $overflow=ReportEngine::summary($p,['summarySql'=>"SELECT 1 AS total,CAST('9223372036854775808.01' AS DECIMAL(30,2)) AS amount",'params'=>[]]);
    reportCheck($overflow['totals']['amount']==='9223372036854775808.01','Decimal larger than PHP_INT_MAX must remain exact');
    echo "Ledger 6,001 rows and integer overflow regression: OK\n";
    // Preserve the source DECIMAL(20,4) amounts and distinct driver IDs.
    $ids=$p->prepare('SELECT id FROM drivers WHERE agency_id=? ORDER BY id LIMIT 2');$ids->execute([$agency]);$driverIds=$ids->fetchAll(PDO::FETCH_COLUMN);
    $import=$p->prepare("INSERT INTO school_service_import_fees(agency_id,academic_year,period,student_national_code,student_name,driver_name,driver_id,school_name,distance_km,service_days,driver_fee,oversight_fee,education_fee,company_fee,parent_total,statement_total)
        VALUES(?,'1405-1406','Mehr',?,'Source student','Same Name',?,'Scale school',6,30,?,0,0,0,?,?)");
    foreach([['0000000001',$driverIds[0],'99999999999999.1234'],['0000000002',$driverIds[1],'0.0001']] as [$code,$driver,$amount])
        $import->execute([$agency,$code,$driver,$amount,$amount,$amount]);
    $imported=\ServiceYar\Domain\SchoolServiceStatement::importedReport($user,$agency,'Mehr');
    reportCheck(count($imported['items'])===2&&count($imported['drivers'])===2,'Distinct imported driver identities');
    reportCheck($imported['totals']['driver_fee']==='99999999999999.1235','Exact imported source sum');
    reportCheck($imported['totals']['received']===null,'No invented receipts');
    reportCheck(\ServiceYar\Domain\Math\DecimalSum::add('9223372036854775808.01','0.99')==='9223372036854775809.00','Exact decimal overflow');
    reportCheck(\ServiceYar\Domain\Math\DecimalSum::subtract('0.01','100.10')==='-100.09','Exact signed subtraction');
    reportCheck(\ServiceYar\Domain\Math\DecimalSum::add('-0.01','0.01')==='0.00','Exact cancellation');
    echo "Imported report exact amounts, identity and decimal overflow: OK\n";
    // Finance/report permissions must be independent of tenant membership.
    $p->prepare('INSERT INTO roles(name,title) VALUES(?,?)')->execute(['report_limited_'.$tag,'Limited report']);$limitedRole=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO role_permissions(role_id,permission_id) SELECT ?,id FROM permissions WHERE name IN ('reports.view','students.view')")->execute([$limitedRole]);
    $p->prepare('INSERT INTO users(uuid,username,password_hash,is_active) VALUES(?,?,?,1)')->execute([Uuid::v4(),'report_limited_'.$tag,password_hash('test-only',PASSWORD_DEFAULT)]);$limited=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$limited,$limitedRole]);
    $p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')->execute([$agency,$limited]);
    $catalog=ReportRegistry::catalog($limited,$agency);
    reportCheck(array_column($catalog,'key')===['students'],'Limited catalog leaks modules');
    reportCheck(!in_array('monthly_fee',array_column($catalog[0]['columns'],'key'),true),'Finance column leaked');
    reportReject(fn()=>ReportEngine::preview($limited,$agency,'students',['columns'=>'id,monthly_fee']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>ReportEngine::preview($limited,$agency,'ledger',[]),'FORBIDDEN');
    // Explicit failure on a short source, never a successful truncated file.
    reportReject(fn()=>ReportOutput::build('csv',['id'=>'ID'],[['id'=>1]],2),'REPORT_EXPORT_FAILED');
    $p->rollBack();
    echo 'Report engine scale, exact totals, XLSX/CSV counts, tenant/field permissions and row-count guard: OK ('.round(microtime(true)-$started,3)."s)\n";
}catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
