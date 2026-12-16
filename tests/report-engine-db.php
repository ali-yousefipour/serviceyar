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
require __DIR__.'/report-acceptance-assertions.php';

if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'||!str_starts_with((string)config('DB_DATABASE'),'serviceyar_test'))
    throw new RuntimeException('Run report scale regression only on an opted-in test database.');
function reportCheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function reportReject(callable $fn,string $code):void{
    try{$fn();}catch(AuthException $e){reportCheck($e->codeName===$code,'Unexpected report rejection '.$e->codeName);return;}
    throw new RuntimeException('Missing report rejection '.$code);
}
// Observations are kept only for disposable test data. No personal values are exported.
$reportEvidence=[];
function observedReportPreview(int $uid,int $aid,string $key,array $filter):array
{
    global $reportEvidence;
    if(isset($filter['customGroup']))return ReportEngine::preview($uid,$aid,$key,$filter);
    try{$r=ReportEngine::preview($uid,$aid,$key,$filter);}
    catch(AuthException $e){if($e->status===403)$reportEvidence[$key]['denied']=true;throw $e;}
    $ev=&$reportEvidence[$key];$ev['preview']=true;$ev['max_rows']=max($ev['max_rows']??0,$r['pagination']['total']);
    if(array_diff(array_keys($filter),['limit','page','columns','sortBy','sortDir','summaryVersion']))$ev['filtered']=true;
    // Verify the actual HTTP export staging path once per report; prefer a
    // nonempty fixture over a prior empty case. Large raw report coverage is
    // already measured separately below and must not distort its query count.
    $n=$r['pagination']['total'];
    if($n<=10000&&(!isset($ev['export_rows'])||($ev['export_rows']===0&&$n>0))){
        $q=$filter;unset($q['page'],$q['limit']);$q['format']='csv';$q['summaryVersion']=$r['summaryVersion'];
        $staged=ReportEngine::stageExport($uid,$aid,$key,$q);
        $plan=ReportEngine::plan($uid,$aid,$key,$q);
        acceptanceCsv($staged['file'],$r['columns'],$plan['money'],acceptanceRows(ReportEngine::rows(Connection::get(),$plan),$r,$key),$n,$key);
        $ev['export_rows']=$n;$ev['csv_content']=true;$ev['page_content']=true;
        reportReject(fn()=>ReportEngine::plan($uid,$aid,$key,array_replace($filter,['unknownAcceptanceFilter'=>'x'])),'INVALID_REPORT_QUERY');
        $ev['invalid_filter_denied']=true;
    }
    return $r;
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
    $preview=observedReportPreview($user,$agency,'students',$filters);
    $queries=(int)$p->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1]-$before;
    reportCheck($preview['pagination']['total']===50000&&count($preview['items'])===200,'50k preview count');
    reportCheck($preview['totals']['monthly_fee']==='499999999999500.00','Exact large DECIMAL aggregation');
    reportCheck($preview['items'][0]['school_name']==='Scale school','Named school resolution');
    reportCheck($queries<=50,'Preview must not issue per-row or per-page queries: '.$queries);
    $group=observedReportPreview($user,$agency,'students',['customGroup'=>'academic_year','customMeasure'=>'count','schoolId'=>(string)$school]);
    reportCheck($group['pagination']['total']===1&&$group['totals']['record_count']==='50000'&&(int)$group['items'][0]['record_count']===50000,'Custom grouped 50k exact scoped count');
    reportReject(fn()=>observedReportPreview($user,$agency,'students',['customGroup'=>'national_code']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>observedReportPreview($user,$agency,'students',['customGroup'=>'academic_year','customMeasure'=>'monthly_fee']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>observedReportPreview($user,$agency,'students',['customGroup'=>'academic_year; DROP TABLE students']),'INVALID_REPORT_QUERY');
    try{observedReportPreview($user,$foreign,'students',['customGroup'=>'academic_year']);throw new RuntimeException('Grouped tenant bypass');}catch(AuthException $e){reportCheck($e->status===403,'Grouped tenant denial');}
    $groupPlan=ReportEngine::plan($user,$agency,'students',['customGroup'=>'academic_year','customMeasure'=>'count','schoolId'=>(string)$school]);
    $groupFile=ReportOutput::build('csv',$groupPlan['columns'],ReportEngine::rows($p,$groupPlan),1,[],['record_count'=>'50000']);reportCheck(is_file($groupFile),'Grouped CSV');unlink($groupFile);
    echo "Custom report: 50k grouping, source allowlist, sensitive field denial, tenant isolation and export PASS\n";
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
    $reportEvidence['students']['volume']=true;
    $largeStage=ReportEngine::stageExport($user,$agency,'students',$filters+['format'=>'csv','summaryVersion'=>$preview['summaryVersion']]);
    $largePlan=ReportEngine::plan($user,$agency,'students',$filters);
    acceptanceCsv($largeStage['file'],$preview['columns'],$largePlan['money'],acceptanceRows(ReportEngine::rows($p,$largePlan),$preview,'students'),50000,'students');
    $reportEvidence['students']['export_rows']=50000;$reportEvidence['students']['csv_content']=true;$reportEvidence['students']['page_content']=true;
    reportReject(fn()=>ReportEngine::plan($user,$agency,'students',$filters+['unknownAcceptanceFilter'=>'x']),'INVALID_REPORT_QUERY');
    $reportEvidence['students']['invalid_filter_denied']=true;
    echo 'Report 50k preview queries='.$queries.'; preview/export seconds='.round(microtime(true)-$start,3).'; export seconds='.round(microtime(true)-$exportStart,3).'; peak bytes='.memory_get_peak_usage(true)."\n";
    // Row values can change without altering count or aggregate. Even an
    // off-page mutation must invalidate the confirmed snapshot.
    $same=observedReportPreview($user,$agency,'students',$filters+['page'=>'2','summaryVersion'=>$preview['summaryVersion']]);
    reportCheck($same['summaryVersion']===$preview['summaryVersion'],'Stable fingerprint across pages');
    reportCheck(!array_key_exists('__report_id',$same['items'][0]),'Internal identity must not leak');
    $p->prepare("UPDATE students SET last_name='Changed off page' WHERE agency_id=? AND last_name='Pupil 49999'")->execute([$agency]);
    reportReject(fn()=>observedReportPreview($user,$agency,'students',$filters+['summaryVersion'=>$preview['summaryVersion']]),'REPORT_PREVIEW_STALE');
    reportReject(fn()=>ReportEngine::export($user,$agency,'students',$filters+['format'=>'csv','summaryVersion'=>$preview['summaryVersion']]),'REPORT_PREVIEW_STALE');
    $p->prepare("UPDATE students SET last_name='Pupil 49999' WHERE agency_id=? AND last_name='Changed off page'")->execute([$agency]);
    $restored=observedReportPreview($user,$agency,'students',$filters+['summaryVersion'=>$preview['summaryVersion']]);
    reportCheck($restored['summaryVersion']===$preview['summaryVersion'],'Exact restored snapshot');
    echo "Report full-row fingerprint, stable paging and stale export: OK\n";
    $driverPreview=observedReportPreview($user,$agency,'drivers',['columns'=>'id,first_name,last_name','limit'=>'200']);
    reportCheck($driverPreview['pagination']['total']===5000,'5k drivers');
    reportReject(fn()=>observedReportPreview($user,$foreign,'students',[]),'SCOPE_FORBIDDEN');
    reportReject(fn()=>observedReportPreview($user,$agency,'students',['columns'=>'id,agency_id']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>observedReportPreview($user,$agency,'students',['sortBy'=>'id; DROP TABLE students']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>observedReportPreview($user,$agency,'drivers',['schoolId'=>(string)$school]),'INVALID_REPORT_QUERY');
    // Real ledger beyond the historical 5,000-row cap and DECIMAL totals.
    $q=$p->prepare("INSERT INTO ledger_entries(agency_id,party_type,party_id,direction,amount,entry_date,created_by,is_active)
        SELECT ?,'school',?,IF(n<4000,'receipt','payment'),1000.25,'2026-11-01',?,1 FROM $sequence WHERE n<6001");
    $q->execute([$agency,$school,$user]);
    $ledger=observedReportPreview($user,$agency,'ledger',['columns'=>'id,direction,amount','limit'=>'200']);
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
    // Real financial documents in the disposable company; no production data.
    $accounts=[];
    foreach(['cash_asset','asset','liability','equity','income','expense','unknown'] as $i=>$type){
        $p->prepare('INSERT INTO accounting_accounts(agency_id,code,title) VALUES(?,?,?)')->execute([$agency,'T'.$i,$type]);
        $accounts[$type]=(int)$p->lastInsertId();
    }
    $classes=[];foreach($accounts as $type=>$id)if($type!=='unknown')$classes[$id]=$type;
    \ServiceYar\Domain\ReportAccountClasses::save($user,$agency,['classes'=>$classes]);
    $journal=static function(string $no,string $date,string $debit,string $credit,string $amount,bool $approve=true)use($user,$agency,$accounts):array{
        $doc=\ServiceYar\Domain\AccountingJournal::save($user,$agency,['documentNo'=>$no,'documentDate'=>$date,'lines'=>[
            ['accountId'=>$accounts[$debit],'debit'=>$amount,'credit'=>'0'],['accountId'=>$accounts[$credit],'debit'=>'0','credit'=>$amount]]]);
        return $approve?\ServiceYar\Domain\AccountingJournal::approve($user,$agency,(int)$doc['id']):$doc;
    };
    $journal('OPEN','2026-10-22','cash_asset','equity','1000.00');
    $journal('INCOME','2026-10-23','asset','income','500.50');
    $journal('COLLECT','2026-11-01','cash_asset','asset','200.25');
    $journal('COST','2026-11-11','expense','liability','100.10');
    $journal('PAY','2026-11-21','liability','cash_asset','50.05');
    $journal('DRAFT','2026-11-21','asset','income','999.99',false);
    $period=['dateFrom'=>'2026-10-23','dateTo'=>'2026-11-21'];
    $trial=observedReportPreview($user,$agency,'trial-balance',$period);
    reportCheck($trial['totals']['debit']==='850.90'&&$trial['totals']['credit']==='850.90','Trial balance turnover and draft exclusion');
    reportCheck($trial['totals']['opening']==='0.00'&&$trial['totals']['closing']==='0.00','Trial balance opening and closing');
    $pl=observedReportPreview($user,$agency,'profit-loss',$period);
    reportCheck($pl['totals']['income']==='500.50'&&$pl['totals']['expense']==='100.10'&&$pl['totals']['profit']==='400.40','Accrual result must not double count collection');
    $balance=observedReportPreview($user,$agency,'balance-sheet',['dateTo'=>'2026-11-21']);
    reportCheck($balance['totals']['assets']==='1450.45'&&$balance['totals']['liabilities']==='50.05'&&$balance['totals']['equation_difference']==='0.00','Balance sheet equation');
    $cash=observedReportPreview($user,$agency,'cash-flow',$period);
    reportCheck($cash['totals']['opening']==='1000.00'&&$cash['totals']['closing']==='1150.20'&&$cash['totals']['debit']==='200.25'&&$cash['totals']['credit']==='50.05','Cash movement opening and closing');
    $monthly=observedReportPreview($user,$agency,'monthly-results',$period);
    reportCheck($monthly['pagination']['total']===1&&$monthly['items'][0]['period']==='1405/08','Persian period comparison');
    $yearly=observedReportPreview($user,$agency,'yearly-results',$period);
    reportCheck($yearly['items'][0]['period']==='1405','Persian annual comparison');
    $lines=observedReportPreview($user,$agency,'accounting-journal',$period+['accountId'=>(string)$accounts['cash_asset']]);
    reportCheck($lines['pagination']['total']===2,'Account-level journal drilldown');
    $journal('UNCLASS','2026-11-21','unknown','cash_asset','1.00');
    $partial=observedReportPreview($user,$agency,'profit-loss',$period);
    reportCheck($partial['totals']['profit']===null&&$partial['totals']['unclassified']==='1.00','Unclassified accounts must invalidate complete profit');
    $plan=ReportEngine::plan($user,$agency,'profit-loss',$period);
    $summary=ReportEngine::summary($p,$plan);
    $file=ReportOutput::build('xlsx',$plan['columns'],ReportEngine::rows($p,$plan),$summary['total'],$plan['money'],$summary['totals']);
    @unlink($file);
    $studentId=(int)$p->query('SELECT MIN(id) FROM students WHERE agency_id='.(int)$agency)->fetchColumn();
    $inv=$p->prepare("INSERT INTO invoices(agency_id,title,party_type,party_id,amount,status,issue_date,due_date) VALUES(?,'Financial report fixture','student',?,?,?,'2026-10-23','2026-11-21')");
    $pay=$p->prepare("INSERT INTO payments(agency_id,invoice_id,amount,payment_date,reference_no) VALUES(?,?,?,'2026-11-01',?)");
    foreach([['100','open','40'],['200','paid','200'],['50','open','75'],['900','cancelled','10']] as $i=>[$amount,$status,$received]){
        $inv->execute([$agency,$studentId,$amount,$status]);$id=(int)$p->lastInsertId();
        $pay->execute([$agency,$id,$received,'test-reference-'.$i]);
    }
    $groupedPayments=observedReportPreview($user,$agency,'payments',['customGroup'=>'method','customMeasure'=>'amount']);
    reportCheck($groupedPayments['totals']['measure_sum']==='325.00'&&(int)$groupedPayments['totals']['record_count']===4,'Custom exact original payment amount sum');
    $groupedInvoices=observedReportPreview($user,$agency,'invoices',['customGroup'=>'status','customMeasure'=>'amount']);
    reportCheck($groupedInvoices['totals']['measure_sum']==='1250.00'&&(int)$groupedInvoices['totals']['record_count']===4,'Custom original invoice sum includes explicit cancelled status group, not net income');
    $aging=observedReportPreview($user,$agency,'invoice-aging',['schoolId'=>(string)$school]);
    reportCheck($aging['totals']['billed']==='350.00'&&$aging['totals']['received']==='325.00'&&$aging['totals']['receivable']==='60.00'&&$aging['totals']['credit_balance']==='35.00','Partial, full, excess and cancelled invoice balances');
    $unposted=observedReportPreview($user,$agency,'unposted-finance',$period);
    reportCheck($unposted['pagination']['total']===6005,'Unposted records remain separate and read-only');
    $audit=observedReportPreview($user,$agency,'journal-audit',$period);
    reportCheck($audit['pagination']['total']===6&&$audit['totals']['difference']==='0.00','Journal audit includes draft, approved and source balance');
    reportReject(fn()=>observedReportPreview($user,$foreign,'trial-balance',[]),'SCOPE_FORBIDDEN');
    reportCheck(count(\ServiceYar\Reports\FinancialReportSource::definitions())>=16,'Financial catalog');
    echo "Financial reports: exact trial balance, cash, accrual profit, balance equation, Jalali periods, payment cases, incomplete classification and scope: OK\n";
    // Statement evidence must reconcile exactly. A duplicate reference/amount
    // is ambiguous and must not be automatically marked as matched.
    $bankDoc=$journal('BANK','2026-12-01','cash_asset','income','99.99');
    $p->prepare("UPDATE accounting_document_lines SET tracking_no='B001' WHERE document_id=? AND account_id=?")->execute([$bankDoc['id'],$accounts['cash_asset']]);
    $bankInput=['accountId'=>$accounts['cash_asset'],'from'=>'2026-12-01','to'=>'2026-12-31','evidenceReference'=>'Fixture statement 1','opening'=>'1149.20','closing'=>'1249.19','entries'=>[
        ['date'=>'2026-12-01','reference'=>'B001','inflow'=>'99.99','outflow'=>'0']]];
    $bank=\ServiceYar\Reports\BankReconciliationReport::compare($user,$agency,$bankInput);
    reportCheck($bank['matched']===1&&$bank['unmatched']===0&&$bank['totals']['closing_difference']==='0.00','Bank reconciliation exact match');
    $duplicate=$bankInput;$duplicate['entries'][]=$duplicate['entries'][0];$duplicate['closing']='1349.18';
    $ambiguous=\ServiceYar\Reports\BankReconciliationReport::compare($user,$agency,$duplicate);
    reportCheck($ambiguous['matched']===0&&$ambiguous['unmatched']===3,'Ambiguous duplicate must not auto-match');
    reportReject(fn()=>\ServiceYar\Reports\BankReconciliationReport::compare($user,$agency,array_replace($bankInput,['closing'=>'0'])),'INVALID_BANK_STATEMENT');
    reportCheck(observedReportPreview($user,$agency,'posting-audit',[])['pagination']['total']===0,'Empty posting discrepancy report');
    reportCheck(observedReportPreview($user,$agency,'installment-due',[])['pagination']['total']===0,'No inferred installment lineage');
    $pay->execute([$agency,$id,'10','test-reference-3']);
    $duplicates=observedReportPreview($user,$agency,'duplicate-transactions',$period);
    reportCheck($duplicates['pagination']['total']===2&&$duplicates['totals']===[],'Duplicate candidate rows are not aggregated as valid cash');
    $p->prepare("INSERT INTO ledger_entries(agency_id,party_type,party_id,direction,amount,entry_date,created_by,is_active) VALUES(?,'student',?,'payment',15.25,'2026-11-02',?,1)")->execute([$agency,$studentId,$user]);
    $balanceReport=observedReportPreview($user,$agency,'student-balances',['balanceState'=>'debt']);
    // 350 valid invoice amount - (335 registered payments - 15.25 outgoing).
    reportCheck($balanceReport['totals']['receivable']==='30.25','Student balance includes recorded outflow without treating cancelled charge as debt');
    $balanceSql=\ServiceYar\Domain\StudentBalance::groupedSql($agency);
    $billedSql=\ServiceYar\Domain\StudentBalance::invoicesSql();
    $receivedSql=\ServiceYar\Domain\StudentBalance::receiptsSql();
    $balanceCompare=$p->prepare("SELECT $billedSql billed,$receivedSql received,COALESCE(g.billed,0) grouped_billed,COALESCE(g.received,0) grouped_received
        FROM students LEFT JOIN ($balanceSql) g ON g.student_id=students.id WHERE students.id=? AND students.agency_id=?");
    $balanceCompare->execute([$studentId,$agency]);$compared=$balanceCompare->fetch(PDO::FETCH_ASSOC);
    reportCheck($compared['billed']===$compared['grouped_billed']&&$compared['received']===$compared['grouped_received'],'Grouped and directory financial sources agree exactly');
    $allBalances=observedReportPreview($user,$agency,'student-balances',['limit'=>'10']);
    reportCheck($allBalances['pagination']['total']===50000&&$allBalances['totals']['billed']==='350.00'&&$allBalances['totals']['received']==='319.75','Grouped full tenant student balance at 50k scale');

    $outflow=observedReportPreview($user,$agency,'student-ledger-outflows',$period);
    reportCheck($outflow['totals']['amount']==='15.25','Recorded refund candidate outflow');
    $installStudent=(int)$p->query('SELECT MAX(id) FROM students WHERE agency_id='.(int)$agency)->fetchColumn();
    $planBody=['studentId'=>$installStudent,'issueDate'=>'2026-10-23','total'=>'101','advance'=>'20','count'=>2,'dates'=>['2026-11-21','2026-12-21'],'requestKey'=>'report-installment-'.$tag];
    $planBody['approvalDigest']=\ServiceYar\Domain\InstallmentPlan::preview($planBody)['approvalDigest'];
    $installment=\ServiceYar\Domain\InstallmentPlan::create($user,$agency,$planBody);
    $installmentReport=observedReportPreview($user,$agency,'installment-due',[]);
    reportCheck($installmentReport['pagination']['total']===3&&$installmentReport['totals']['billed']==='101.00','Installment reports follow actual generated invoice identifiers and conserve total');
    reportCheck(\ServiceYar\Domain\InstallmentPlan::create($user,$agency,$planBody)===$installment,'Repeated request does not duplicate installments');
    echo "Refund candidate, duplicate payment review and installment report conservation: OK\n";
    // Reporting evidence is independent from real financial documents.
    $evidence=\ServiceYar\Domain\ReportingEvidence::class;
    reportCheck($evidence::ready($p),'0201 schema ready');
    $q=$p->prepare("SELECT l.id FROM accounting_document_lines l JOIN accounting_documents d ON d.id=l.document_id WHERE d.agency_id=? AND d.document_no='INCOME' AND l.account_id=?");
    $q->execute([$agency,$accounts['income']]);$incomeLine=(int)$q->fetchColumn();
    $state=$evidence::allocation($user,$agency,$incomeLine);
    $alloc=['dimension'=>'school','dimensionId'=>$school,'expectedVersion'=>0,'fingerprint'=>$state['fingerprint'],'evidenceReference'=>'Fixture documented school income','confirmed'=>true];
    $allocated=$evidence::saveAllocation($user,$agency,$incomeLine,$alloc);
    reportCheck((int)$allocated['allocations']['school']['dimension_id']===$school,'Explicit cost center');
    reportReject(fn()=>$evidence::saveAllocation($user,$agency,$incomeLine,$alloc),'REPORT_ALLOCATION_STALE');
    $cross=array_replace($alloc,['dimensionId'=>$foreignSchool,'expectedVersion'=>(int)$allocated['allocations']['school']['id'],'fingerprint'=>$allocated['fingerprint']]);
    reportReject(fn()=>$evidence::saveAllocation($user,$agency,$incomeLine,$cross),'INVALID_REPORT_EVIDENCE');
    $bySchool=observedReportPreview($user,$agency,'profit-by-school',$period);
    reportCheck($bySchool['totals']['income']==='500.50'&&$bySchool['totals']['expense']==='100.10'
        &&$bySchool['totals']['unallocated_income']==='0.00'&&$bySchool['totals']['unallocated_expense']==='100.10'
        &&$bySchool['totals']['profit']===null,'Cost allocation and unclassified amounts conserve journal values');
    $allocatedRow=array_values(array_filter($bySchool['items'],static fn($r)=>(int)$r['id']===$school))[0];
    reportCheck($allocatedRow['income']==='500.50'&&$allocatedRow['dimension_name']==='Scale school','Named documented cost center');
    $otherDimension=observedReportPreview($user,$agency,'profit-by-service',$period);
    reportCheck($otherDimension['totals']['unallocated_income']==='500.50','Allocation does not propagate by current assignment');
    $cleared=$evidence::saveAllocation($user,$agency,$incomeLine,array_replace($alloc,['dimensionId'=>0,'expectedVersion'=>(int)$allocated['allocations']['school']['id'],'fingerprint'=>$allocated['fingerprint']]));
    reportCheck($cleared['allocations']['school']['dimension_id']===null,'Append-only clearing version');
    reportCheck(observedReportPreview($user,$agency,'profit-by-school',$period)['totals']['unallocated_income']==='500.50','Cleared allocation remains unallocated');
    // A new revision may split an exact source amount across multiple
    // cost centers without replacing the underlying journal line.
    reportCheck($evidence::splitReady($p),'0202 allocation parts ready');
    $p->prepare('INSERT INTO schools(uuid,agency_id,name) VALUES(?,?,?)')->execute([Uuid::v4(),$agency,'Second cost center']);
    $secondSchool=(int)$p->lastInsertId();
    $splitBody=['dimension'=>'school','expectedVersion'=>(int)$cleared['allocations']['school']['id'],'fingerprint'=>$cleared['fingerprint'],
        'evidenceReference'=>'Fixture documented shared income allocation','confirmed'=>true,'parts'=>[
            ['dimensionId'=>$school,'debit'=>'0','credit'=>'200.20'],['dimensionId'=>$secondSchool,'debit'=>'0','credit'=>'300.30']]];
    $bad=$splitBody;$bad['parts'][1]['credit']='300.29';
    reportReject(fn()=>$evidence::saveAllocation($user,$agency,$incomeLine,$bad),'INVALID_REPORT_EVIDENCE');
    $bad=$splitBody;$bad['parts'][1]['dimensionId']=$foreignSchool;
    reportReject(fn()=>$evidence::saveAllocation($user,$agency,$incomeLine,$bad),'INVALID_REPORT_EVIDENCE');
    $bad=$splitBody;$bad['parts'][1]['dimensionId']=$school;
    reportReject(fn()=>$evidence::saveAllocation($user,$agency,$incomeLine,$bad),'INVALID_REPORT_EVIDENCE');
    $split=$evidence::saveAllocation($user,$agency,$incomeLine,$splitBody);
    reportCheck(count($split['allocations']['school']['parts'])===2,'Exact split parts persisted');
    $report=observedReportPreview($user,$agency,'profit-by-school',$period);
    $named=array_column($report['items'],'income','id');
    reportCheck($named[$school]==='200.20'&&$named[$secondSchool]==='300.30'&&$report['totals']['income']==='500.50'&&$report['totals']['unallocated_income']==='0.00','Split conserves income and identities');
    reportReject(fn()=>$evidence::saveAllocation($user,$agency,$incomeLine,$splitBody),'REPORT_ALLOCATION_STALE');
    // Simulate incomplete evidence only inside this rolled-back fixture.
    $p->prepare('DELETE FROM report_line_allocation_parts WHERE version_id=? AND dimension_id=?')->execute([$split['allocations']['school']['id'],$secondSchool]);
    $invalidSplit=observedReportPreview($user,$agency,'profit-by-school',$period);
    reportCheck($invalidSplit['totals']['income']==='500.50'&&$invalidSplit['totals']['unallocated_income']==='500.50','Incomplete split falls back to original amount once');
    $fresh=$evidence::allocation($user,$agency,$incomeLine);
    $repair=$evidence::saveAllocation($user,$agency,$incomeLine,array_replace($splitBody,['expectedVersion'=>(int)$fresh['allocations']['school']['id'],'fingerprint'=>$fresh['fingerprint']]));
    reportCheck(count($repair['allocations']['school']['parts'])===2,'New version supersedes incomplete evidence');
    echo "Reporting split allocations: exact conservation, stale/foreign/duplicate rejection and incomplete evidence fallback: OK\n";
    $forecastBody=['title'=>'Fixture forecast','evidenceReference'=>'Fixture documented forecast assumptions','requestKey'=>'forecast-'.$tag,'confirmed'=>true,'items'=>[
        ['date'=>'2027-01-01','kind'=>'income','amount'=>'999999999999999999','description'=>'Income assumption'],
        ['date'=>'2027-01-01','kind'=>'expense','amount'=>'1','description'=>'Expense assumption'],
        ['date'=>'2027-01-02','kind'=>'cash_in','amount'=>'30','description'=>'Cash assumption'],
        ['date'=>'2027-01-02','kind'=>'commitment','amount'=>'70','description'=>'Commitment assumption']]];
    $forecast=$evidence::saveScenario($user,$agency,$forecastBody);
    reportCheck($evidence::saveScenario($user,$agency,$forecastBody)['alreadySaved'],'Forecast request retry');
    $scenario=$forecast['id'];
    $projected=observedReportPreview($user,$agency,'forecast-scenario',['scenarioId'=>(string)$scenario]);
    reportCheck($projected['totals']['projected_profit']==='999999999999999998'&&$projected['totals']['cash_in']==='30'&&$projected['totals']['commitment']==='70','Forecast exact and separate');
    reportReject(fn()=>observedReportPreview($user,$agency,'forecast-scenario',[]),'INVALID_REPORT_QUERY');
    $wallet=\ServiceYar\Domain\DomainService::save($user,$agency,'wallets',['ownerType'=>'student','ownerId'=>$studentId,'balance'=>'100.25']);
    \ServiceYar\Domain\DomainService::save($user,$agency,'wallets',['balance'=>'130.50'],(int)$wallet['id']);
    $observed=observedReportPreview($user,$agency,'wallet-observations',['walletId'=>(string)$wallet['id'],'sortDir'=>'asc']);
    reportCheck($observed['pagination']['total']===2&&$observed['items'][0]['before_balance']===null&&$observed['items'][0]['balance_change']===null
        &&$observed['items'][1]['balance_change']==='30.25'&&$observed['totals']===[],'Wallet initial observation and exact change, not fabricated cash');
    $classHistory=observedReportPreview($user,$agency,'account-class-history',[]);
    reportCheck($classHistory['pagination']['total']===1,'Versioned account class evidence');
    $baseReport=observedReportPreview($user,$agency,'trial-balance',$period);
    $archiveBody=['resource'=>'trial-balance','filter'=>$period,'summaryVersion'=>$baseReport['summaryVersion'],'title'=>'Fixture approved report archive',
        'evidenceReference'=>'Fixture observed accounting report','requestKey'=>'archive-'.$tag,'confirmed'=>true];
    $archive=$evidence::archive($user,$agency,$archiveBody);
    reportCheck($evidence::archive($user,$agency,$archiveBody)['alreadySaved'],'Archive request retry');
    $frozen=$evidence::snapshot($user,$agency,$archive['id']);
    reportCheck($frozen['totals']===$baseReport['totals']&&$frozen['items']===$baseReport['items'],'Archived exact report rows and totals');
    $journal('ARCHIVE-LATER','2026-11-21','asset','income','3.25');
    reportCheck($evidence::snapshot($user,$agency,$archive['id'])['totals']===$frozen['totals'],'Later journal does not change archive');
    reportReject(fn()=>$evidence::archive($user,$agency,array_replace($archiveBody,['requestKey'=>'stale-archive-'.$tag])),'REPORT_PREVIEW_STALE');
    reportReject(fn()=>$evidence::snapshot($user,$foreign,$archive['id']),'SCOPE_FORBIDDEN');
    // Reconcile stored salary and original cash channels; outside-period cash
    // and duplicate evidence never become automatic settlement.
    $driver=(int)$driverIds[0];
    $p->prepare("INSERT INTO payroll_documents(agency_id,document_no,date_from,date_to,status,total_amount,created_by) VALUES(?,'REPORT-APPROVED','2026-10-23','2026-11-21','approved',500,?)")->execute([$agency,$user]);
    $payroll=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO payroll_document_lines(document_id,driver_id,earned,agreed,paid,salary) VALUES(?,?,500,0,100,500)')->execute([$payroll,$driver]);
    $p->prepare("INSERT INTO driver_payments(agency_id,driver_id,amount,payment_date,reference_no) VALUES(?,?,100,'2026-11-01','REPORT-CASH')")->execute([$agency,$driver]);
    $review=observedReportPreview($user,$agency,'driver-payable-review',['driverId'=>(string)$driver]);
    reportCheck($review['pagination']['total']===1&&$review['items'][0]['documented_balance']==='400.00','Exact approved payroll less ordinary cash');
    $p->prepare("INSERT INTO driver_payments(agency_id,driver_id,amount,payment_type,payment_date,reference_no) VALUES(?,?,50,'advance','2026-11-02','REPORT-ADVANCE')")->execute([$agency,$driver]);
    $p->prepare('UPDATE payroll_document_lines SET paid=150 WHERE document_id=? AND driver_id=?')->execute([$payroll,$driver]);
    $review=observedReportPreview($user,$agency,'driver-payable-review',['driverId'=>(string)$driver]);
    reportCheck($review['items'][0]['ordinary_paid']==='150.00'&&$review['items'][0]['documented_balance']==='350.00',
        'A classified advance reduces documented driver balance exactly once');
    $p->prepare("INSERT INTO ledger_entries(agency_id,party_type,party_id,direction,amount,entry_date,reference_no,created_by,is_active) VALUES(?,'driver',?,'payment',100,'2026-11-01','REPORT-CASH',?,1)")->execute([$agency,$driver,$user]);
    $review=observedReportPreview($user,$agency,'driver-payable-review',['driverId'=>(string)$driver]);
    reportCheck($review['items'][0]['documented_balance']===null&&(int)$review['items'][0]['duplicate_cash_count']===2,'Cross-channel duplicate blocks balance');
    echo "Reporting evidence: allocation versions, exact forecast, wallet observation, immutable archive and driver cash reconciliation: OK\n";
    // Audit rows are documentary fixtures, isolated in this rollback transaction.
    $auditClass=\ServiceYar\Reports\FinancialAuditReport::class;
    $auditScope=['payrollId'=>(string)$payroll];
    $missing=observedReportPreview($user,$agency,'fm-06',$auditScope);
    reportCheck($missing['pagination']['total']===1&&$missing['items'][0]['audit_state']==='UNVERIFIED','Missing payroll evidence not inferred');
    $p->prepare('INSERT INTO services(uuid,agency_id,title,driver_id) VALUES(?,?,?,?)')->execute([Uuid::v4(),$agency,'FM test service',$driver]);
    $auditService=(int)$p->lastInsertId();
    $snapshot=[['serviceId'=>$auditService,'title'=>'FM test service','members'=>[
        ['id'=>$studentId,'name'=>'Recorded pupil','activeDays'=>30,'serviceDays'=>30,'distanceKm'=>6,'feeSource'=>'taxi','earnedGross'=>500,'deductibleGross'=>0,'periodDiscount'=>0,'tariffEvidence'=>['driver'=>500,'parent'=>620]]]]];
    $p->prepare("INSERT INTO payroll_report_detail_snapshots(document_id,driver_id,source_mode,details_json) VALUES(?,?,'assignment_estimate',?)")
        ->execute([$payroll,$driver,json_encode($snapshot,JSON_THROW_ON_ERROR)]);
    $p->prepare("UPDATE payroll_document_lines SET total_deductions=0,net_earned=500,deductible_gross=0,exempt_gross=500,supervision_deduction=0,coordination_deduction=0,overhead_deduction=0,insurance_deduction=0,policy_version='source_aware_rational_v3' WHERE document_id=?")->execute([$payroll]);
    $detail=observedReportPreview($user,$agency,'fm-03',$auditScope);
    reportCheck($detail['pagination']['total']===1&&$detail['items'][0]['gross']==='500.00'&&(int)$detail['items'][0]['active_days']===30,'Stored member provenance');
    reportCheck(observedReportPreview($user,$agency,'fm-06',$auditScope)['pagination']['total']===0,'Documented member evidence is not flagged');
    $incomplete=$snapshot;
    unset($incomplete[0]['members'][0]['tariffEvidence']);
    $updateSnapshot=$p->prepare('UPDATE payroll_report_detail_snapshots SET details_json=? WHERE document_id=? AND driver_id=?');
    $updateSnapshot->execute([json_encode($incomplete,JSON_THROW_ON_ERROR),$payroll,$driver]);
    $finding=observedReportPreview($user,$agency,'fm-06',$auditScope);
    reportCheck($finding['pagination']['total']===1&&$finding['items'][0]['reason']==='INCOMPLETE_MEMBER_EVIDENCE'&&$finding['items'][0]['audit_state']==='UNVERIFIED','Missing member tariff evidence is flagged even in a nonempty snapshot');
    $incomplete=$snapshot;$incomplete[0]['members']=[];
    $updateSnapshot->execute([json_encode($incomplete,JSON_THROW_ON_ERROR),$payroll,$driver]);
    $finding=observedReportPreview($user,$agency,'fm-06',$auditScope);
    reportCheck($finding['pagination']['total']===1&&$finding['items'][0]['reason']==='MISSING_MEMBER_ROWS','Nonempty service array with no members is not proof');
    $updateSnapshot->execute([json_encode($snapshot,JSON_THROW_ON_ERROR),$payroll,$driver]);
    reportCheck(observedReportPreview($user,$agency,'fm-06',$auditScope)['pagination']['total']===0,'Restored evidence clears finding');
    $check=observedReportPreview($user,$agency,'fm-04',$auditScope);
    reportCheck($check['items'][0]['audit_state']==='MATCHED'&&$check['items'][0]['difference']==='0.00','Exact snapshot to document conservation');
    $p->prepare('UPDATE payroll_document_lines SET net_earned=499 WHERE document_id=?')->execute([$payroll]);
    reportCheck(observedReportPreview($user,$agency,'fm-04',$auditScope)['items'][0]['audit_state']==='ERROR','Certain net conservation failure');
    $p->prepare('UPDATE payroll_document_lines SET net_earned=500 WHERE document_id=?')->execute([$payroll]);
    $hash=str_repeat('a',64);
    $p->prepare("INSERT INTO financial_reconstruction_runs(agency_id,source_type,source_id,version,request_key,status,evidence_hash,options_json,preview_json,created_by) VALUES(?,'student_distance',?,1,?,'applied',?,'{}','{}',?)")->execute([$agency,$auditService,hash('sha256','audit-'.$tag),$hash,$user]);
    $auditRun=(int)$p->lastInsertId();
    $proof=['source'=>'approved_assignment_taxi_driver_share','policyVersion'=>'source_aware_rational_v3','evidence'=>['beforeExact'=>'1001/2','afterExact'=>'1401/2','days'=>30]];
    $p->prepare('INSERT INTO financial_reconstruction_finalized_payroll_deltas(agency_id,run_id,document_id,service_id,student_id,driver_id,effective_from,effective_to,old_member_gross_irr,new_member_gross_irr,gross_delta_irr,deductions_delta_irr,net_delta_irr,evidence_json,recorded_by) VALUES(?,?,?,?,?,?,?, ?,501,701,200,0,200,?,?)')
        ->execute([$agency,$auditRun,$payroll,$auditService,$studentId,$driver,'2026-10-23','2026-11-22',json_encode($proof,JSON_THROW_ON_ERROR),$user]);
    $auditDelta=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO financial_reconstruction_lines(run_id,agency_id,service_id,student_id,driver_id,effective_from,effective_to,vehicle_class,distance_km,rate_source,parent_monthly_irr,driver_monthly_irr,parent_delta_irr,payroll_gross_irr,evidence_json) VALUES(?,?,?,?,?,'2026-10-23','2026-11-22',2,7,'documented_taxi',800,701,200,701,?)")
        ->execute([$auditRun,$agency,$auditService,$studentId,$driver,json_encode(['grossExact'=>'1401/2','feeSource'=>'taxi'],JSON_THROW_ON_ERROR)]);
    $scope=['runId'=>(string)$auditRun];
    $comparison=observedReportPreview($user,$agency,'fm-01',$scope+['effectKind'=>'payroll_adjustment']);
    reportCheck($comparison['pagination']['total']===1&&(string)$comparison['items'][0]['gross_delta']==='200'&&$comparison['items'][0]['school_snapshot']===null,'Posted before-after delta, no invented school');
    $unknownParent=observedReportPreview($user,$agency,'fm-01',$scope+['effectKind'=>'parent_receivable']);
    reportCheck($unknownParent['pagination']['total']===1&&$unknownParent['items'][0]['audit_state']==='UNVERIFIED'&&$unknownParent['items'][0]['parent_posted']===null,'Missing amendment is not a zero parent effect');
    // Independent historical contract evidence; deliberately differs from live school.
    $p->prepare("INSERT INTO contracts(agency_id,title,contract_no,party_type,party_id,start_date,end_date,amount,status,snapshot_json) VALUES(?,'FM contract',?,'student',?,'2026-09-23','2027-06-21',1000,'active',?)")
        ->execute([$agency,'FM-'.$tag,$studentId,json_encode(['values'=>['schoolName'=>'Recorded historical school']],JSON_THROW_ON_ERROR)]);
    $contract=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO invoices(agency_id,title,party_type,party_id,amount,status,issue_date) VALUES(?,'FM invoice','student',?,1000,'open','2026-09-23')")->execute([$agency,$studentId]);
    $invoice=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO student_contract_invoices(agency_id,student_id,academic_year,contract_id,invoice_id) VALUES(?,?,'1405-1406',?,?)")->execute([$agency,$studentId,$contract,$invoice]);
    $amend=['studentId'=>$studentId,'serviceId'=>$auditService,'effectiveToInclusive'=>'2026-11-21','oldParentMonthlyIrr'=>600,'newParentMonthlyIrr'=>800,'oldDriverMonthlyIrr'=>501,'newDriverMonthlyIrr'=>701,'residualDeltaIrr'=>200];
    $p->prepare("INSERT INTO financial_reconstruction_contract_amendments(run_id,agency_id,contract_id,student_id,effective_from,change_snapshot) VALUES(?,?,?,?,'2026-10-23',?)")->execute([$auditRun,$agency,$contract,$studentId,json_encode($amend,JSON_THROW_ON_ERROR)]);
    $p->prepare("INSERT INTO financial_reconstruction_student_debt_adjustments(run_id,agency_id,student_id,academic_year,effective_from,amount_irr,evidence_json) VALUES(?,?,?,'1405-1406','2026-10-23',200,?)")->execute([$auditRun,$agency,$studentId,json_encode($amend,JSON_THROW_ON_ERROR)]);
    $p->prepare("INSERT INTO financial_reconstruction_invoice_adjustments(run_id,agency_id,invoice_id,student_id,effective_from,amount_irr) VALUES(?,?,?,?,'2026-10-23',200)")->execute([$auditRun,$agency,$invoice,$studentId]);
    $effects=observedReportPreview($user,$agency,'fm-01',$scope+['schoolName'=>'Recorded historical school','contractId'=>(string)$contract]);
    reportCheck($effects['pagination']['total']===2&&count($effects['items'])===2,'Separate linked payroll and parent effects by snapshot school');
    reportCheck((int)$effects['totals']['gross_delta']===200&&(int)$effects['totals']['parent_posted']===200,'Scoped sums remain independent');
    reportCheck(observedReportPreview($user,$agency,'fm-01',$scope+['schoolName'=>'Scale school'])['pagination']['total']===0,'Never substitute live school in history');
    foreach(['student','driver','service','school','contract','invoice','payroll'] as $dimension){
        $groups=observedReportPreview($user,$agency,'fm-01',$scope+['groupDimension'=>$dimension,'effectKind'=>'payroll_adjustment']);
        reportCheck($groups['pagination']['total']===1&&(int)$groups['items'][0]['gross_delta']===200&&(int)$groups['items'][0]['effect_count']===1,'Exact grouped payroll '.$dimension);
    }
    $parentGroup=observedReportPreview($user,$agency,'fm-01',$scope+['groupDimension'=>'school','effectKind'=>'parent_receivable']);
    reportCheck($parentGroup['pagination']['total']===1&&(int)$parentGroup['items'][0]['parent_posted']===200&&$parentGroup['items'][0]['gross_delta']===null,'Parent groups never net payroll');
    reportReject(fn()=>observedReportPreview($user,$agency,'fm-01',['groupDimension'=>'school']),'INVALID_REPORT_QUERY');
    // Multiple amendments for the same student/run cannot allocate a
    // student-level debt to either contract without distinct evidence.
    $p->prepare("INSERT INTO contracts(agency_id,title,contract_no,party_type,party_id,amount,status) VALUES(?,'Ambiguous contract',?,'student',?,1000,'active')")->execute([$agency,'FM-AMB-'.$tag,$studentId]);
    $ambiguousContract=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO financial_reconstruction_contract_amendments(run_id,agency_id,contract_id,student_id,effective_from,change_snapshot) VALUES(?,?,?,?,'2026-10-23',?)")->execute([$auditRun,$agency,$ambiguousContract,$studentId,json_encode($amend,JSON_THROW_ON_ERROR)]);
    $ambiguous=observedReportPreview($user,$agency,'fm-01',$scope+['effectKind'=>'parent_receivable']);
    reportCheck($ambiguous['pagination']['total']===2&&$ambiguous['totals']['parent_posted']===null,'Ambiguous contracts cannot multiply scoped debt');
    foreach($ambiguous['items'] as $row)reportCheck($row['audit_state']==='UNVERIFIED'&&$row['parent_posted']===null,'Unallocated debt fails closed');
    $p->prepare('DELETE FROM financial_reconstruction_contract_amendments WHERE agency_id=? AND run_id=? AND contract_id=?')->execute([$agency,$auditRun,$ambiguousContract]);
    $p->prepare('DELETE FROM contracts WHERE agency_id=? AND id=?')->execute([$agency,$ambiguousContract]);
    $tariffs=observedReportPreview($user,$agency,'fm-11',$scope+['effectKind'=>'parent_receivable']);
    reportCheck($tariffs['pagination']['total']===1&&(int)$tariffs['items'][0]['parent_posted']===200&&$tariffs['items'][0]['gross_delta']===null,'Posted receivable separate from nominal tariff');
    $chain=observedReportPreview($user,$agency,'fm-14',$scope);
    reportCheck($chain['pagination']['total']===1&&$chain['items'][0]['audit_state']==='MATCHED','Linked documented chain without payment');
    $p->prepare("INSERT INTO payments(agency_id,invoice_id,amount,payment_date,reference_no) VALUES(?,?,60,'2026-11-10','FM-PARENT')")->execute([$agency,$invoice]);
    $receiptId=(int)$p->lastInsertId();
    $chain=observedReportPreview($user,$agency,'fm-14',$scope);
    reportCheck($chain['items'][0]['verified_cash']===null&&$chain['items'][0]['audit_state']==='UNVERIFIED'&&(int)$chain['items'][0]['unverified_cash_count']===1,'Missing journal never proves cash reconciliation');
    $receiptJournal=$journal('FM-PARENT-JOURNAL','2026-11-10','cash_asset','asset','60.00');
    $p->prepare("INSERT INTO financial_postings(agency_id,resource,source_id,document_id) VALUES(?,'payments',?,?)")->execute([$agency,$receiptId,$receiptJournal['id']]);
    $chain=observedReportPreview($user,$agency,'fm-14',$scope);
    reportCheck((int)$chain['items'][0]['verified_cash']===60&&$chain['items'][0]['audit_state']==='MATCHED','Exact linked payment and balanced journal');
    $p->prepare('UPDATE payments SET amount=61 WHERE id=?')->execute([$receiptId]);
    $chain=observedReportPreview($user,$agency,'fm-14',$scope);
    reportCheck($chain['items'][0]['verified_cash']===null&&$chain['items'][0]['audit_state']==='ERROR'&&(int)$chain['items'][0]['cash_error_count']===1,'Journal and cash amount mismatch');
    $health=observedReportPreview($user,$agency,'fm-15',['limit'=>'50']);
    $healthByCheck=array_column($health['items'],null,'check_name');
    reportCheck(count($healthByCheck)===15&&$healthByCheck['CASH_JOURNAL_CHAIN']['audit_state']==='ERROR'&&$healthByCheck['EXACT_ROUNDING_POLICY']['audit_state']==='NO_FINDINGS','Health preserves highest severity across all check families');
    $p->prepare('UPDATE payments SET amount=60 WHERE id=?')->execute([$receiptId]);

    $rounding=observedReportPreview($user,$agency,'fm-10',$scope);
    reportCheck($rounding['items'][0]['audit_state']==='ALLOWED_ROUNDING'&&$rounding['items'][0]['rounding_note']==='EXACT_POLICY_MATCH','Use existing exact rounding policy');
    $roundingPlan=ReportEngine::plan($user,$agency,'fm-10',$scope);
    $roundingRows=iterator_to_array(ReportEngine::rows($p,$roundingPlan));
    reportCheck($roundingRows[0]['audit_state']==='ALLOWED_ROUNDING'&&!isset($roundingRows[0]['__audit_before_exact']),'Export and preview same verified row');
    $beforeRoundingHealth=observedReportPreview($user,$agency,'fm-15',[]);
    $p->prepare('UPDATE financial_reconstruction_finalized_payroll_deltas SET evidence_json=? WHERE id=?')->execute([json_encode(['evidence'=>['beforeExact'=>'1000/1','afterExact'=>'701/1']],JSON_THROW_ON_ERROR),$auditDelta]);
    $badRound=observedReportPreview($user,$agency,'fm-10',$scope);
    reportCheck($badRound['items'][0]['audit_state']==='ERROR','Wrong stored rounding detected');
    $badHealth=observedReportPreview($user,$agency,'fm-15',['sortBy'=>'error_count','sortDir'=>'desc']);
    $badHealthRows=array_column($badHealth['items'],null,'check_name');
    reportCheck($badHealthRows['EXACT_ROUNDING_POLICY']['audit_state']==='ERROR'&&(int)$badHealthRows['EXACT_ROUNDING_POLICY']['error_count']===1,'Health uses exact rounding engine, including sorting');
    reportReject(fn()=>observedReportPreview($user,$agency,'fm-15',['summaryVersion'=>$beforeRoundingHealth['summaryVersion']]),'REPORT_PREVIEW_STALE');
    reportReject(fn()=>observedReportPreview($user,$agency,'fm-10',$scope+['summaryVersion'=>$rounding['summaryVersion']]),'REPORT_PREVIEW_STALE');
    $p->prepare('UPDATE financial_reconstruction_finalized_payroll_deltas SET evidence_json=? WHERE id=?')->execute(['{}',$auditDelta]);
    reportCheck(observedReportPreview($user,$agency,'fm-10',$scope)['items'][0]['audit_state']==='UNVERIFIED','Missing exact fraction fails closed');
    $p->prepare('UPDATE financial_reconstruction_finalized_payroll_deltas SET evidence_json=? WHERE id=?')->execute([json_encode($proof,JSON_THROW_ON_ERROR),$auditDelta]);
    $unpaid=observedReportPreview($user,$agency,'fm-07',$scope);
    reportCheck((string)$unpaid['items'][0]['remaining']==='200'&&$unpaid['items'][0]['audit_state']==='REVIEW','Unsettled documented entitlement');
    // A linked cash row with a blank reference is invalid evidence, not
    // proof that the full entitlement is still unpaid.
    $cashDate=(string)$p->query('SELECT DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE)')->fetchColumn();
    $p->prepare("INSERT INTO driver_payments(agency_id,driver_id,amount,payment_date,reference_no) VALUES(?,?,50,?,'FM-CASH-REF')")->execute([$agency,$driver,$cashDate]);
    $cashId=(int)$p->lastInsertId();
    $cashJournal=$journal('FM-SETTLEMENT',$cashDate,'expense','cash_asset','50.00');
    $p->prepare("INSERT INTO financial_postings(agency_id,resource,source_id,document_id) VALUES(?,'driver-payments',?,?)")->execute([$agency,$cashId,$cashJournal['id']]);
    $p->prepare("INSERT INTO finalized_payroll_adjustment_settlements(agency_id,adjustment_id,driver_id,source_resource,source_id,accounting_document_id,payment_date,amount_irr,request_key,evidence_json,recorded_by) VALUES(?,?,?,'driver-payments',?,?,?,50,?,'{}',?)")
        ->execute([$agency,$auditDelta,$driver,$cashId,$cashJournal['id'],$cashDate,'fm-settlement-'.$tag,$user]);
    $partial=observedReportPreview($user,$agency,'fm-07',$scope);
    reportCheck((string)$partial['items'][0]['remaining']==='150'&&(int)$partial['items'][0]['invalid_settlements']===0,'Valid partial settlement retains exact remainder');
    $settledReport=observedReportPreview($user,$agency,'payroll-adjustments',['driverId'=>(string)$driver]);
    reportCheck((int)$settledReport['items'][0]['settled_delta']===50&&(int)$settledReport['items'][0]['remaining_delta']===150,'Shared payroll adjustment report verifies partial cash');
    $p->prepare("UPDATE driver_payments SET reference_no='' WHERE id=?")->execute([$cashId]);
    $invalidCash=observedReportPreview($user,$agency,'fm-07',$scope);
    reportCheck($invalidCash['items'][0]['remaining']===null&&(int)$invalidCash['items'][0]['invalid_settlements']===1&&$invalidCash['items'][0]['audit_state']==='UNVERIFIED','Missing reference invalidates amount and remaining balance');
    $settledReport=observedReportPreview($user,$agency,'payroll-adjustments',['driverId'=>(string)$driver]);
    reportCheck($settledReport['items'][0]['settled_delta']===null&&$settledReport['items'][0]['remaining_delta']===null&&$settledReport['totals']['remaining_delta']===null,'Shared payroll report fails closed for invalid evidence');
    $p->prepare("UPDATE driver_payments SET reference_no='FM-CASH-REF' WHERE id=?")->execute([$cashId]);
    reportCheck(observedReportPreview($user,$agency,'fm-02',$scope)['pagination']['total']===1,'Historical segment projection');
    $counts=static function()use($p,$agency){$out=[];foreach(['financial_reconstruction_runs','financial_reconstruction_lines','financial_reconstruction_finalized_payroll_deltas','financial_reconstruction_audit','accounting_documents','invoices','payroll_documents'] as $table)$out[$table]=(int)$p->query("SELECT COUNT(*) FROM $table WHERE agency_id=".(int)$agency)->fetchColumn();return $out;};
    $beforeAudit=$counts();
    foreach($auditClass::definitions() as $key=>$definition){
        $filter=array_intersect_key($period,array_flip($definition['filters']));
        $data=observedReportPreview($user,$agency,$key,$filter+['limit'=>'10']);
        reportCheck(is_array($data['items'])&&is_array($data['totals']),'Execute audit report '.$key);
    }
    reportCheck($beforeAudit===$counts(),'Financial engine audit is read only');
    reportReject(fn()=>observedReportPreview($user,$foreign,'fm-04',$auditScope),'SCOPE_FORBIDDEN');
    echo "Financial engine audit FM-01..15: documentary rows, conservation, exact rounding, missing evidence and scope: OK\n";
    // All definitions must actually compile and execute, including reports
    // whose test dataset is empty. No report can silently write journal data.
    $countJournal=static function()use($p,$agency){return (int)$p->query('SELECT COUNT(*) FROM accounting_documents WHERE agency_id='.(int)$agency)->fetchColumn();};
    $before=$countJournal();
    foreach(\ServiceYar\Reports\FinancialReportSource::definitions() as $key=>$definition){
        $filter=array_intersect_key($period,array_flip($definition['filters']));
        if($key==='forecast-scenario')$filter['scenarioId']=(string)$scenario;
        $reportStart=microtime(true);
        $data=observedReportPreview($user,$agency,$key,$filter+['limit'=>'10']);
        echo 'Financial report timing '.$key.' seconds='.round(microtime(true)-$reportStart,3)."\n";
        reportCheck(is_array($data['items'])&&is_array($data['totals']),'Execute report '.$key);
    }
    reportCheck($before===$countJournal(),'Read-only financial report invariant');
    $foreignAccount=$p->prepare('INSERT INTO accounting_accounts(agency_id,code,title) VALUES(?,?,?)');
    $foreignAccount->execute([$foreign,'F1','FOREIGN ACCOUNT']);$foreignAccountId=(int)$p->lastInsertId();
    reportReject(fn()=>\ServiceYar\Domain\ReportAccountClasses::save($user,$agency,['classes'=>[$foreignAccountId=>'income']]),'INVALID_ACCOUNT_CLASS');
    echo "All financial report SQL definitions, read-only invariants and account class isolation: OK\n";
    echo "Bank exact reconciliation and duplicate detection: OK\n";
    // Documentary pupil reporting: independent synthetic school transfer,
    // a suspended pupil, current inactive service, missing and cancelled documents.
    $p->prepare('INSERT INTO schools(uuid,agency_id,name) VALUES(?,?,?)')->execute([Uuid::v4(),$agency,'Historical destination']);$school2=(int)$p->lastInsertId();
    $pupils=[];
    foreach(['Transfer','Suspended','Missing'] as $name){
        $p->prepare("INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,academic_year,shift,tariff_distance_km,created_at) VALUES(?,?,?,'Report pupil',?,'1405-1406','morning',7,'2026-10-25 12:00:00')")->execute([Uuid::v4(),$agency,$school2,$name]);$pupils[$name]=(int)$p->lastInsertId();
    }
    $moved=$pupils['Transfer'];$suspended=$pupils['Suspended'];$missing=$pupils['Missing'];
    $svc=[];
    foreach([[$school,$driverIds[0],0],[$school2,$driverIds[1],1]] as [$sid,$did,$active]){
        $p->prepare("INSERT INTO services(uuid,agency_id,title,school_id,driver_id,status,is_active) VALUES(?,?, 'Student report service',?,?,'active',?)")->execute([Uuid::v4(),$agency,$sid,$did,$active]);$svc[]=(int)$p->lastInsertId();
    }
    [$oldSvc,$newSvc]=$svc;
    $p->prepare('INSERT INTO service_students(service_id,student_id) VALUES(?,?),(?,?)')->execute([$newSvc,$moved,$oldSvc,$suspended]);
    $assignment=$p->prepare("INSERT INTO service_assignment_effective_dates(agency_id,service_id,student_id,effective_from,effective_to,recorded_by,reason) VALUES(?,?,?,?,?,?,'documented fixture')");
    $identity=$p->prepare("INSERT INTO school_service_identity_periods(agency_id,service_id,student_id,driver_id,effective_from,effective_to,service_state,recorded_by) VALUES(?,?,?,?,?,?,'active',?)");
    foreach([[$oldSvc,$moved,$driverIds[0],'2026-09-23','2026-10-30'],[$newSvc,$moved,$driverIds[1],'2026-10-31',null],[$oldSvc,$suspended,$driverIds[0],'2026-09-23','2026-11-02']] as [$service,$sid,$did,$from,$to]){
        $assignment->execute([$agency,$service,$sid,$from,$to,$user]);$identity->execute([$agency,$service,$sid,$did,$from,$to,$user]);
    }
    $event=$p->prepare("INSERT INTO school_service_change_events(agency_id,service_id,student_id,event_type,effective_from,status,reason,payload_json,impact_json,request_key,recorded_by) VALUES(?,?,?,?,?,'applied','documented fixture',?,'{}',?,?)");
    $event->execute([$agency,$oldSvc,$moved,'school_transfer','2026-10-30',json_encode(['targetServiceId'=>$newSvc]),hash('sha256','pupil-transfer-'.$tag),$user]);$transferEvent=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO school_service_school_transfers(agency_id,student_id,source_service_id,target_service_id,old_school_id,new_school_id,last_old_service_date,first_new_service_date,event_id,recorded_by) VALUES(?,?,?,?,?,?,'2026-10-30','2026-10-31',?,?)")->execute([$agency,$moved,$oldSvc,$newSvc,$school,$school2,$transferEvent,$user]);
    $event->execute([$agency,$oldSvc,$suspended,'suspend','2026-11-02','{}',hash('sha256','pupil-suspend-'.$tag),$user]);
    $roster=static fn(int $id,string $date)=>observedReportPreview($user,$agency,'student-effective-roster',['studentId'=>(string)$id,'asOf'=>$date])['items'][0];
    $old=$roster($moved,'2026-10-29');$new=$roster($moved,'2026-11-01');
    reportCheck((int)$old['service_id']===$oldSvc&&(int)$old['driver_id']===(int)$driverIds[0]&&(int)$old['school_id']===$school,'Historical transfer keeps source school and driver');
    reportCheck((int)$new['service_id']===$newSvc&&(int)$new['driver_id']===(int)$driverIds[1]&&(int)$new['school_id']===$school2&&(int)$new['assignment_count']===1,'Transferred pupil counted once');
    reportCheck($roster($suspended,'2026-11-04')['service_state']==='suspended','Documented suspension remains distinguishable from missing history');
    $unknown=$roster($missing,'2026-11-04');reportCheck($unknown['audit_state']==='UNVERIFIED'&&$unknown['driver_id']===null,'No invented historical driver');
    $assignment->execute([$agency,$oldSvc,$moved,'2026-11-01','2026-11-03',$user]);
    $overlap=$roster($moved,'2026-11-02');
    reportCheck((int)$overlap['assignment_count']===2&&$overlap['service_id']===null&&$overlap['audit_state']==='ERROR','Overlapping assignments do not choose a service');
    $p->prepare("DELETE FROM service_assignment_effective_dates WHERE agency_id=? AND student_id=? AND service_id=? AND effective_from='2026-11-01'")->execute([$agency,$moved,$oldSvc]);
    $directory=observedReportPreview($user,$agency,'students',['columns'=>'id,assignment_state','serviceAssignmentState'=>'inactive_service','serviceId'=>(string)$oldSvc,'shift'=>'morning']);
    reportCheck($directory['pagination']['total']===1&&(int)$directory['items'][0]['id']===$suspended,'Directory filters inactive service and shift');
    $directory=observedReportPreview($user,$agency,'students',['columns'=>'id,assignment_state','serviceId'=>(string)$newSvc,'driverId'=>(string)$driverIds[1]]);
    reportCheck($directory['pagination']['total']===1&&(int)$directory['items'][0]['id']===$moved,'Directory driver and service filters share the same membership');
    $p->prepare("INSERT INTO contracts(agency_id,title,party_type,party_id,start_date,end_date,amount,status) VALUES(?,'Cancelled fixture','student',?,'2026-09-23','2027-06-22',999,'cancelled')")->execute([$agency,$moved]);$cancelContract=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO invoices(agency_id,title,party_type,party_id,amount,status,issue_date) VALUES(?,'Cancelled fixture','student',?,999,'cancelled','2026-10-23')")->execute([$agency,$moved]);$cancelInvoice=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO student_contract_invoices(agency_id,student_id,academic_year,contract_id,invoice_id) VALUES(?,?,'1404-1405',?,?)")->execute([$agency,$moved,$cancelContract,$cancelInvoice]);
    $contracts=observedReportPreview($user,$agency,'student-contract-status',['studentId'=>(string)$moved]);
    reportCheck($contracts['pagination']['total']===1&&$contracts['items'][0]['validity']==='cancelled'&&$contracts['items'][0]['invoice_status']==='cancelled','Cancelled contracts and invoices remain historical only');
    reportCheck(observedReportPreview($user,$agency,'student-contract-status',['studentId'=>(string)$missing])['items'][0]['validity']==='missing','Missing contract explicit');
    $monthly=observedReportPreview($user,$agency,'student-monthly-movement',['dateFrom'=>'2026-10-23','dateTo'=>'2026-11-21']);
    reportCheck($monthly['pagination']['total']===1&&$monthly['items'][0]['period']==='1405/08'&&(int)$monthly['items'][0]['registered_count']===3&&(int)$monthly['items'][0]['transfer_count']===1&&(int)$monthly['items'][0]['suspended_count']===1,'Jalali monthly distinct pupil movements');
    $years=observedReportPreview($user,$agency,'student-year-comparison',['academicYear'=>'1404-1405']);
    reportCheck((int)$years['items'][0]['documented_students']===1&&(int)$years['items'][0]['current_records']===0,'Previous year evidence is not current enrollment');
    $quality=observedReportPreview($user,$agency,'student-data-quality',['studentId'=>(string)$missing]);
    reportCheck($quality['pagination']['total']===1&&(int)$quality['items'][0]['missing_identity']===1,'Missing identity flag without disclosing identity');
    $dossier=observedReportPreview($user,$agency,'student-dossier',['studentId'=>(string)$moved,'limit'=>'200']);
    reportCheck($dossier['pagination']['total']>=9&&!array_key_exists('national_code',$dossier['items'][0]),'Complete dossier without sensitive defaults');
    $balanceRows=array_values(array_filter($dossier['items'],static fn($r)=>$r['section']==='balance'));
    reportCheck(count($balanceRows)===1&&(int)$balanceRows[0]['amount']===0&&(int)$balanceRows[0]['secondary_amount']===0&&$dossier['totals']===[],'Cancelled invoice excluded from balance; unrelated sources not summed');
    $plan=ReportEngine::plan($user,$agency,'student-dossier',['studentId'=>(string)$moved]);
    $file=ReportOutput::build('xlsx',$plan['columns'],ReportEngine::rows($p,$plan),$dossier['pagination']['total'],$plan['money'],[]);
    reportCheck(is_file($file)&&filesize($file)>0,'Detailed dossier XLSX');@unlink($file);
    $historyDossier=observedReportPreview($user,$agency,'student-dossier',['studentId'=>(string)$studentId,'section'=>'correction']);
    reportCheck($historyDossier['pagination']['total']>=1,'Applied historical financial reconstruction appears in dossier');
    reportReject(fn()=>observedReportPreview($user,$agency,'student-dossier',[]),'INVALID_REPORT_QUERY');
    reportReject(fn()=>observedReportPreview($user,$foreign,'student-dossier',['studentId'=>(string)$moved]),'SCOPE_FORBIDDEN');
    echo "Student reporting: historical identity, transfer, overlap, suspension, cancelled and missing documents, monthly and yearly evidence, dossier export: OK\n";

    // Fleet reports: same vehicle, two disjoint school shifts, then overlap.
    // The test uses today's Tehran date, not fixture-dependent wall-clock dates.
    $fleetDate=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
    $fleetStart=(new \DateTimeImmutable($fleetDate))->modify('-10 days')->format('Y-m-d');
    $p->prepare("INSERT INTO vehicles(agency_id,plate,model,capacity,is_active,make_year,insurance_number) VALUES(?,?,'Fleet test',3,1,1400,'TEST-INS')")->execute([$agency,'fleet-'.$tag]);$fleetVehicle=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO vehicles(agency_id,plate,model,capacity,is_active) VALUES(?,?,'Temporary fleet',3,1)")->execute([$agency,'fleet-temp-'.$tag]);$tempVehicle=(int)$p->lastInsertId();
    $fleetDrivers=[];
    foreach([[$fleetVehicle,'A'],[$fleetVehicle,'B'],[$tempVehicle,'C']] as [$vid,$name]){
        $p->prepare("INSERT INTO drivers(uuid,agency_id,first_name,last_name,status,is_active,vehicle_id) VALUES(?,?,'Fleet fixture',?,'active',1,?)")->execute([Uuid::v4(),$agency,$name,$vid]);$fleetDrivers[]=(int)$p->lastInsertId();
    }
    [$fd1,$fd2,$fd3]=$fleetDrivers;
    $p->prepare('INSERT INTO schools(uuid,agency_id,name) VALUES(?,?,?)')->execute([Uuid::v4(),$agency,'Fleet school']);$fleetSchool=(int)$p->lastInsertId();
    $plans=[['name'=>'morning','pattern'=>'all','start'=>'07:00','end'=>'12:00','holidays'=>[]],['name'=>'afternoon','pattern'=>'all','start'=>'12:00','end'=>'17:00','holidays'=>[]]];
    $p->prepare('INSERT INTO school_shift_plans(school_id,plan_json) VALUES(?,?)')->execute([$fleetSchool,json_encode($plans,JSON_THROW_ON_ERROR)]);
    $fleetServices=[];$fleetPupils=[];
    foreach([[$fd1,'morning'],[$fd2,'afternoon']] as [$did,$shift]){
        $p->prepare("INSERT INTO services(uuid,agency_id,title,school_id,driver_id,shift,status,is_active) VALUES(?,?,'Fleet shift',?,?,?,'active',1)")->execute([Uuid::v4(),$agency,$fleetSchool,$did,$shift]);$sid=(int)$p->lastInsertId();$fleetServices[]=$sid;
        for($i=0;$i<2;$i++){
            $p->prepare("INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,academic_year,is_active) VALUES(?,?,?,'Fleet pupil',?,'1405-1406',1)")->execute([Uuid::v4(),$agency,$fleetSchool,$shift.$i]);$pid=(int)$p->lastInsertId();$fleetPupils[]=$pid;
            $p->prepare('INSERT INTO service_students(service_id,student_id) VALUES(?,?)')->execute([$sid,$pid]);
            $assignment->execute([$agency,$sid,$pid,$fleetStart,null,$user]);
            $p->prepare("INSERT INTO school_service_identity_periods(agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,service_state,recorded_by) VALUES(?,?,?,?,?,?,'active',?)")->execute([$agency,$sid,$pid,$did,$fleetVehicle,$fleetStart,$user]);
        }
    }
    [$fs1,$fs2]=$fleetServices;
    $fleetFilter=['vehicleId'=>(string)$fleetVehicle,'asOf'=>$fleetDate];
    $fleetRow=static fn(array $extra=[])=>observedReportPreview($user,$agency,'fleet-capacity',$fleetFilter+$extra)['items'][0];
    $row=$fleetRow();reportCheck((int)$row['peak_used']===2&&(int)$row['free_capacity']===1&&(int)$row['overlap_peak']===1&&$row['capacity_state']==='free','Disjoint adjacent shifts do not double count seats');
    $row=$fleetRow(['schoolId'=>(string)$fleetSchool,'shift'=>'morning']);reportCheck((int)$row['peak_used']===2,'Scope filters preserve vehicle-wide peak');
    $plans[1]['start']='11:00';$p->prepare('UPDATE school_shift_plans SET plan_json=? WHERE school_id=?')->execute([json_encode($plans),$fleetSchool]);
    $row=$fleetRow();reportCheck((int)$row['peak_used']===4&&$row['capacity_state']==='over_capacity'&&(int)$row['overlap_peak']===2,'Simultaneous shifts exceed nominal capacity');
    $pid=$fleetPupils[0];
    $event->execute([$agency,$fs1,$pid,'temporary_driver',$fleetDate,'{}',hash('sha256','fleet-temp-'.$tag),$user]);$tempEvent=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO service_student_temporary_drivers(agency_id,service_id,student_id,original_driver_id,temporary_driver_id,temporary_vehicle_id,effective_from,effective_to,temporary_monthly_irr,change_event_id,recorded_by) VALUES(?,?,?,?,?,?,?,?,100,?,?)')->execute([$agency,$fs1,$pid,$fd1,$fd3,$tempVehicle,$fleetDate,$fleetDate,$tempEvent,$user]);
    $row=$fleetRow();reportCheck((int)$row['peak_used']===3&&$row['capacity_state']==='overlap','Temporary member moves to other vehicle, no double count');
    $temp=observedReportPreview($user,$agency,'fleet-capacity',['vehicleId'=>(string)$tempVehicle,'asOf'=>$fleetDate])['items'][0];
    reportCheck((int)$temp['peak_used']===1&&(int)$temp['free_capacity']===2,'Temporary vehicle carries exactly one assigned member');
    $temp=observedReportPreview($user,$agency,'driver-temporary-activity',['driverId'=>(string)$fd3])['items'][0];reportCheck((int)$temp['days_count']===1,'Temporary duration inclusive');
    $plans[1]['pattern']='odd_weeks';$p->prepare('UPDATE school_shift_plans SET plan_json=? WHERE school_id=?')->execute([json_encode($plans),$fleetSchool]);
    $row=$fleetRow();reportCheck($row['free_capacity']===null&&$row['capacity_state']==='unverified','Missing rotating-week anchor suppresses free capacity');
    $plans[1]['pattern']='all';$p->prepare('UPDATE school_shift_plans SET plan_json=? WHERE school_id=?')->execute([json_encode($plans),$fleetSchool]);
    $p->prepare("INSERT INTO driver_documents(driver_id,document_type,document_no,expires_at,status) VALUES(?, 'license','L1',DATE_SUB(?,INTERVAL 1 DAY),'valid'),(?, 'medical','M1',DATE_ADD(?,INTERVAL 10 DAY),'valid'),(?, 'identity','I1',NULL,'valid')")->execute([$fd1,$fleetDate,$fd1,$fleetDate,$fd1]);
    foreach(['expired','expiring','unverified'] as $state){
        $docs=observedReportPreview($user,$agency,'driver-document-status',['driverId'=>(string)$fd1,'asOf'=>$fleetDate,'documentState'=>$state]);reportCheck($docs['pagination']['total']===1,'Driver document state '.$state);
    }
    $missingDoc=observedReportPreview($user,$agency,'driver-document-status',['driverId'=>(string)$fd1,'documentType'=>'insurance','documentState'=>'missing']);
    reportCheck($missingDoc['pagination']['total']===1&&$missingDoc['items'][0]['document_type']==='insurance','Explicit missing document type');
    $vd=observedReportPreview($user,$agency,'vehicle-document-status',['vehicleId'=>(string)$fleetVehicle]);
    reportCheck($vd['pagination']['total']===2&&count(array_filter($vd['items'],static fn($r)=>$r['document_state']==='unverified'))===2,'Insurance number cannot certify vehicle document expiry');
    $documentClass=\ServiceYar\Domain\VehicleDocumentEvidence::class;
    $beforeDate=(new \DateTimeImmutable($fleetDate))->modify('-1 day')->format('Y-m-d');
    $renewalEnd=(new \DateTimeImmutable($fleetDate))->modify('+90 days')->format('Y-m-d');
    $nearEnd=(new \DateTimeImmutable($fleetDate))->modify('+10 days')->format('Y-m-d');
    $oldEvidence=['documentType'=>'insurance','documentNo'=>'V-OLD','effectiveFrom'=>$fleetStart,'expiresAt'=>$beforeDate,'status'=>'valid','evidenceReference'=>'Synthetic prior insurance','confirmed'=>true];
    $oldDoc=$documentClass::record($user,$agency,$fleetVehicle,$oldEvidence);
    $dup=$documentClass::record($user,$agency,$fleetVehicle,$oldEvidence);
    reportCheck($dup['alreadyRecorded']&&$dup['id']===$oldDoc['id'],'Vehicle evidence retry is idempotent');
    $expired=observedReportPreview($user,$agency,'vehicle-document-status',$fleetFilter+['documentType'=>'insurance'])['items'][0];
    reportCheck($expired['document_state']==='expired','Recorded insurance expiration');
    $renewal=array_replace($oldEvidence,['documentNo'=>'V-NEW','effectiveFrom'=>$fleetDate,'expiresAt'=>$renewalEnd,'evidenceReference'=>'Synthetic renewal']);
    $documentClass::record($user,$agency,$fleetVehicle,$renewal);
    $documentClass::record($user,$agency,$fleetVehicle,array_replace($renewal,['documentType'=>'inspection','documentNo'=>'INSPECT','expiresAt'=>$nearEnd]));
    $currentDoc=observedReportPreview($user,$agency,'vehicle-document-status',$fleetFilter+['documentType'=>'insurance'])['items'][0];
    reportCheck($currentDoc['document_state']==='valid'&&count($documentClass::list($user,$agency,$fleetVehicle))===3,'Renewal retains old evidence');
    $pastDoc=observedReportPreview($user,$agency,'vehicle-document-status',['vehicleId'=>(string)$fleetVehicle,'documentType'=>'insurance','asOf'=>$beforeDate])['items'][0];
    reportCheck($pastDoc['expires_at']===$beforeDate&&$pastDoc['document_state']==='expiring','Historical expiry does not adopt renewal');
    $inspection=observedReportPreview($user,$agency,'vehicle-document-status',$fleetFilter+['documentType'=>'inspection'])['items'][0];
    reportCheck($inspection['document_state']==='expiring'&&(int)$inspection['days_remaining']===10,'Inspection expiry warning');
    reportReject(fn()=>$documentClass::record($user,$agency,$fleetVehicle,array_replace($renewal,['confirmed'=>false])),'INVALID_VEHICLE_DOCUMENT');
    reportReject(fn()=>$documentClass::record($user,$foreign,$fleetVehicle,$renewal),'SCOPE_FORBIDDEN');
    $p->prepare("INSERT INTO driver_ratings(agency_id,driver_id,score,is_active) VALUES(?,?,4.5,1),(?,?,0,0)")->execute([$agency,$fd1,$agency,$fd1]);
    $rating=observedReportPreview($user,$agency,'driver-performance',['driverId'=>(string)$fd1])['items'][0];
    reportCheck((int)$rating['rating_count']===1&&(float)$rating['average_score']===4.5,'Inactive rating excluded');
    $rating=observedReportPreview($user,$agency,'driver-performance',['driverId'=>(string)$fd2])['items'][0];
    reportCheck($rating['average_score']===null&&$rating['audit_state']==='UNVERIFIED','No rating is not zero performance');
    $p->prepare("INSERT INTO driver_work(agency_id,driver_id,service_id,work_date,amount,amount_basis,status) VALUES(?,?,?,'2026-10-23',123,'gross_before_deductions','approved'),(?,?,?,'2026-10-24',45,'driver_share','approved')")->execute([$agency,$fd1,$fs1,$agency,$fd1,$fs1]);
    $work=observedReportPreview($user,$agency,'driver-work-summary',['driverId'=>(string)$fd1,'periodKind'=>'monthly','dateFrom'=>'2026-10-23','dateTo'=>'2026-11-21']);
    reportCheck($work['pagination']['total']===2&&$work['items'][0]['period']==='1405/08'&&$work['totals']===[],'Recorded work bases stay independent in Persian month');
    $history=observedReportPreview($user,$agency,'vehicle-history',['vehicleId'=>(string)$fleetVehicle]);reportCheck($history['pagination']['total']===4,'Historical vehicle identity visible');
    foreach(['driver-dossier'=>['driverId'=>(string)$fd1],'vehicle-dossier'=>['vehicleId'=>(string)$fleetVehicle]] as $key=>$f){
        $dossier=observedReportPreview($user,$agency,$key,$f);reportCheck($dossier['pagination']['total']>2&&$dossier['totals']===[],'Complete independent dossier '.$key);
        $plan=ReportEngine::plan($user,$agency,$key,$f);$file=ReportOutput::build('xlsx',$plan['columns'],ReportEngine::rows($p,$plan),$dossier['pagination']['total'],$plan['money'],[]);reportCheck(filesize($file)>0,'Fleet dossier XLSX');@unlink($file);
    }
    $monthFilter=['driverId'=>(string)$driver,'dateFrom'=>'2026-10-23','dateTo'=>'2026-11-21'];
    $monthlyPayroll=observedReportPreview($user,$agency,'driver-payroll-monthly',$monthFilter)['items'][0];
    reportCheck($monthlyPayroll['period']==='1405/08'&&(int)$monthlyPayroll['covered_days']===30&&(int)$monthlyPayroll['salary']===500&&(int)$monthlyPayroll['paid']===100&&(int)$monthlyPayroll['adjustment_net']===200,'Approved monthly payroll and independent adjustments');
    $p->prepare('UPDATE payroll_document_lines SET supervision_deduction=NULL,total_deductions=NULL WHERE document_id=?')->execute([$payroll]);
    $monthUnknown=observedReportPreview($user,$agency,'driver-payroll-monthly',$monthFilter)['items'][0];
    reportCheck($monthUnknown['supervision_deduction']===null&&$monthUnknown['total_deductions']===null&&$monthUnknown['audit_state']==='UNVERIFIED','Unknown deductions never become zero');
    $p->prepare('UPDATE payroll_document_lines SET supervision_deduction=0,total_deductions=0 WHERE document_id=?')->execute([$payroll]);
    $p->prepare("INSERT INTO payroll_documents(agency_id,document_no,date_from,date_to,status,total_amount,created_by) VALUES(?,'FLEET-OVERLAP','2026-11-01','2026-11-10','approved',1,?)")->execute([$agency,$user]);$overlapDoc=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO payroll_document_lines(document_id,driver_id,earned,agreed,paid,salary) VALUES(?,?,1,0,0,1)')->execute([$overlapDoc,$driver]);
    $overlapMonth=observedReportPreview($user,$agency,'driver-payroll-monthly',$monthFilter)['items'][0];
    reportCheck($overlapMonth['audit_state']==='ERROR'&&$overlapMonth['salary']===null&&$overlapMonth['covered_days']===null,'Overlapping approved payroll is not summed');
    $snap=observedReportPreview($user,$agency,'payroll-snapshots',$monthFilter);
    reportCheck($snap['totals']['salary']===null&&count($snap['items'])===2,'Overlapping snapshot totals suppressed');
    $p->prepare('DELETE FROM payroll_documents WHERE id=?')->execute([$overlapDoc]);
    // Explicit old/new handover; approval time is not a historical date.
    $p->prepare("INSERT INTO driver_changes(agency_id,service_id,old_driver_id,new_driver_id,status,reason,reviewed_by) VALUES(?,?,?,?,'approved','Fleet history fixture',?)")->execute([$agency,$fs1,$fd1,$fd3,$user]);$driverChange=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO service_driver_transitions(agency_id,service_id,driver_change_id,old_driver_id,new_driver_id,old_last_service_date,new_first_service_date,reason,recorded_by) VALUES(?,?,?,?,?,'2026-11-01','2026-11-03','Documented handover',?)")->execute([$agency,$fs1,$driverChange,$fd1,$fd3,$user]);
    $handover=observedReportPreview($user,$agency,'driver-transitions',['driverId'=>(string)$fd1])['items'][0];
    reportCheck($handover['effective_from']==='2026-11-01'&&$handover['effective_to']==='2026-11-03'&&(int)$handover['new_driver_id']===$fd3,'Historical handover can be filtered by original driver');
    $p->prepare("INSERT INTO vehicle_class_changes(agency_id,driver_id,vehicle_id,old_vehicle_model,new_vehicle_model,old_vehicle_class,new_vehicle_class,contract_effective_date,old_vehicle_snapshot,new_vehicle_snapshot,decision_snapshot,created_by) VALUES(?,?,?,'Original model','Replacement model',1,2,'2026-11-01','{}','{}','{}',?)")->execute([$agency,$fd1,$fleetVehicle,$user]);
    $classHistory=observedReportPreview($user,$agency,'vehicle-history',['vehicleId'=>(string)$fleetVehicle])['items'];
    $classRows=array_values(array_filter($classHistory,static fn($r)=>$r['event_type']==='vehicle_class_change'));
    reportCheck(count($classRows)===1&&(int)$classRows[0]['old_class']===1&&(int)$classRows[0]['new_class']===2,'Recorded class change not derived from current model');
    // Documentary historical fleet: no inference from the live capacity or
    // mutable school shift plan, and no fabricated parent ratings.
    $fleetEvidence=\ServiceYar\Domain\FleetHistoricalEvidence::class;
    $pastFilter=['vehicleId'=>(string)$fleetVehicle,'asOf'=>$beforeDate];
    $historical=observedReportPreview($user,$agency,'fleet-historical-capacity',$pastFilter)['items'][0];
    reportCheck($historical['capacity_state']==='unverified'&&$historical['free_capacity']===null,'Missing archive must not claim historical seats');
    $preview=$fleetEvidence::capacityPreview($user,$agency,$fleetVehicle,$beforeDate);
    reportCheck(count($preview['groups'])===2&&$preview['unknownMembers']===0&&$preview['expectedVersion']===0,'Historical roster uses dated identities');
    $slots=array_map(static fn($g)=>['serviceId'=>$g['serviceId'],'driverId'=>$g['driverId'],'off'=>false,'start'=>$g['serviceId']===$fs1?'07:00':'12:00','end'=>$g['serviceId']===$fs1?'12:00':'17:00'],$preview['groups']);
    $capacityBody=['date'=>$beforeDate,'nominalCapacity'=>4,'rosterComplete'=>true,'expectedMemberCount'=>4,'rosterHash'=>$preview['rosterHash'],'expectedVersion'=>0,'slots'=>$slots,'evidenceReference'=>'Independent historic roster and shift sheet fixture','confirmed'=>true];
    reportReject(fn()=>$fleetEvidence::recordCapacity($user,$agency,$fleetVehicle,array_replace($capacityBody,['expectedMemberCount'=>5])),'INVALID_FLEET_EVIDENCE');
    reportReject(fn()=>$fleetEvidence::recordCapacity($user,$agency,$fleetVehicle,array_replace($capacityBody,['rosterHash'=>str_repeat('0',64)])),'FLEET_EVIDENCE_STALE');
    $saved=$fleetEvidence::recordCapacity($user,$agency,$fleetVehicle,$capacityBody);
    reportCheck($saved['peakUsed']===2&&$saved['freeCapacity']===2,'Exact historical half-open intervals');
    $retry=$fleetEvidence::recordCapacity($user,$agency,$fleetVehicle,$capacityBody);
    reportCheck($retry['alreadyRecorded']&&$retry['id']===$saved['id'],'Capacity archive retry idempotent');
    $historical=observedReportPreview($user,$agency,'fleet-historical-capacity',$pastFilter)['items'][0];
    reportCheck((int)$historical['nominal_capacity']===4&&(int)$historical['free_capacity']===2,'Historical capacity independent of current three seats');
    $revisionSlots=$slots;foreach($revisionSlots as &$slot)if($slot['serviceId']===$fs2)$slot['start']='11:00';unset($slot);
    $revisionBody=array_replace($capacityBody,['slots'=>$revisionSlots,'nominalCapacity'=>3,'evidenceReference'=>'Independent corrected historical shift sheet']);
    reportReject(fn()=>$fleetEvidence::recordCapacity($user,$agency,$fleetVehicle,$revisionBody),'FLEET_EVIDENCE_STALE');
    $revised=$fleetEvidence::recordCapacity($user,$agency,$fleetVehicle,array_replace($revisionBody,['expectedVersion'=>$saved['id']]));
    $historical=observedReportPreview($user,$agency,'fleet-historical-capacity',$pastFilter)['items'][0];
    reportCheck((int)$historical['peak_used']===4&&(int)$historical['overlap_peak']===2&&$historical['capacity_state']==='over_capacity','Overlapping documentary shifts detected');
    $archived=$fleetEvidence::capacityPreview($user,$agency,$fleetVehicle,$beforeDate);
    reportCheck((int)$archived['latest']['id']===$revised['id']&&count($archived['latest']['slots'])===2,'Archived slot proof can be read without student identities');
    $p->prepare('UPDATE vehicles SET capacity=9 WHERE id=?')->execute([$fleetVehicle]);
    $historical=observedReportPreview($user,$agency,'fleet-historical-capacity',$pastFilter)['items'][0];
    reportCheck((int)$historical['nominal_capacity']===3&&$historical['capacity_state']==='over_capacity','Live vehicle capacity cannot overwrite archive');
    $p->prepare('UPDATE vehicles SET capacity=3 WHERE id=?')->execute([$fleetVehicle]);
    $incomplete=$fleetEvidence::recordCapacity($user,$agency,$fleetVehicle,array_replace($capacityBody,['rosterComplete'=>false,'expectedVersion'=>$revised['id'],'evidenceReference'=>'Partial historical source only']));
    $historical=observedReportPreview($user,$agency,'fleet-historical-capacity',$pastFilter)['items'][0];
    reportCheck($historical['free_capacity']===null&&$historical['capacity_state']==='unverified','Incomplete evidence cannot imply free capacity');
    // Conflict across vehicles: keep candidate member unknown, never assign twice.
    $p->prepare("INSERT INTO school_service_identity_periods(agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,service_state,recorded_by) VALUES(?,?,?,?,?,?,?,'active',?)")->execute([$agency,$fs2,$fleetPupils[0],$fd3,$tempVehicle,$beforeDate,$beforeDate,$user]);
    $conflictIdentity=(int)$p->lastInsertId();
    $ambiguous=$fleetEvidence::capacityPreview($user,$agency,$fleetVehicle,$beforeDate);
    reportCheck($ambiguous['unknownMembers']===1&&array_sum(array_column($ambiguous['groups'],'memberCount'))===3,'Historical ambiguous identity excluded globally');
    $p->prepare('DELETE FROM school_service_identity_periods WHERE id=?')->execute([$conflictIdentity]);
    // The test fixture now records the actual temporary identity period.
    $p->prepare('UPDATE school_service_identity_periods SET effective_to=? WHERE agency_id=? AND student_id=? AND service_id=?')->execute([$beforeDate,$agency,$fleetPupils[0],$fs1]);
    $p->prepare("INSERT INTO school_service_identity_periods(agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,service_state,recorded_by) VALUES(?,?,?,?,?,?,?,'active',?)")->execute([$agency,$fs1,$fleetPupils[0],$fd3,$tempVehicle,$fleetDate,$fleetDate,$user]);
    $replacementIdentity=(int)$p->lastInsertId();
    $temporaryRoster=$fleetEvidence::capacityPreview($user,$agency,$tempVehicle,$fleetDate);
    reportCheck(count($temporaryRoster['groups'])===1&&$temporaryRoster['groups'][0]['driverId']===$fd3&&$temporaryRoster['groups'][0]['memberCount']===1,'Temporary replacement historical roster uses dated vehicle identity');
    $conditionBody=['effectiveFrom'=>$beforeDate,'operationalState'=>'maintenance','regulatoryState'=>'restricted','evidenceReference'=>'Independent inspection fixture','confirmed'=>true,'expectedVersion'=>0];
    $condition=$fleetEvidence::recordCondition($user,$agency,$fleetVehicle,$conditionBody);
    reportCheck($fleetEvidence::recordCondition($user,$agency,$fleetVehicle,$conditionBody)['alreadyRecorded'],'Condition retry idempotent');
    $fleetEvidence::recordCondition($user,$agency,$fleetVehicle,array_replace($conditionBody,['effectiveFrom'=>$fleetDate,'operationalState'=>'operational','regulatoryState'=>'eligible','evidenceReference'=>'Later certified inspection fixture']));
    $pastCondition=observedReportPreview($user,$agency,'fleet-condition',$pastFilter)['items'][0];
    $currentCondition=observedReportPreview($user,$agency,'fleet-condition',$fleetFilter)['items'][0];
    reportCheck($pastCondition['operational_state']==='maintenance'&&$pastCondition['regulatory_state']==='restricted'&&$currentCondition['operational_state']==='operational','Effective condition independent of live state');
    reportCheck((int)$p->query('SELECT is_active FROM vehicles WHERE id='.$fleetVehicle)->fetchColumn()===1,'Documentary condition never changes operational active flag');
    $feedbackIds=[];
    foreach(['Explicit score','Message without score','Temporary driver feedback'] as $subject){
        $p->prepare("INSERT INTO parent_reports(agency_id,student_id,subject,body,is_active,created_at) VALUES(?,?,?,'Synthetic source message',1,CONCAT(?,' 12:00:00'))")->execute([$agency,$fleetPupils[0],$subject,$fleetDate]);$feedbackIds[]=(int)$p->lastInsertId();
    }
    [$feedbackId,$unscoredId,$temporaryFeedbackId]=$feedbackIds;
    $parentPreview=$fleetEvidence::feedbackPreview($user,$agency,$feedbackId,$beforeDate);
    reportCheck((int)$parentPreview['identity']['driver_id']===$fd1,'Parent feedback uses original historical driver');
    $feedbackBody=['date'=>$beforeDate,'state'=>'attributed','identityId'=>(int)$parentPreview['identity']['identity_id'],'score'=>'3.5','expectedVersion'=>0,'evidenceReference'=>'Parent explicitly reported 3.5 out of 5','confirmed'=>true];
    $feedback=$fleetEvidence::recordFeedback($user,$agency,$feedbackId,$feedbackBody);
    reportCheck($fleetEvidence::recordFeedback($user,$agency,$feedbackId,$feedbackBody)['alreadyRecorded'],'Parent feedback retry idempotent');
    $fleetEvidence::recordFeedback($user,$agency,$unscoredId,array_replace($feedbackBody,['score'=>null,'evidenceReference'=>'No numeric score in source message']));
    $temporaryPreview=$fleetEvidence::feedbackPreview($user,$agency,$temporaryFeedbackId,$fleetDate);
    reportCheck((int)$temporaryPreview['identity']['driver_id']===$fd3,'Temporary driver is attributed on actual service date');
    $temporaryFeedback=$fleetEvidence::recordFeedback($user,$agency,$temporaryFeedbackId,array_replace($feedbackBody,['date'=>$fleetDate,'identityId'=>(int)$temporaryPreview['identity']['identity_id'],'score'=>'4.0','evidenceReference'=>'Parent explicitly rated replacement driver']));
    $performance=observedReportPreview($user,$agency,'driver-performance',['driverId'=>(string)$fd1])['items'][0];
    reportCheck((int)$performance['rating_count']===1&&(float)$performance['average_score']===4.5&&(int)$performance['parent_feedback_count']===2&&(int)$performance['parent_score_count']===1&&(float)$performance['parent_average_score']===3.5,'Independent scores, unscored messages not zero');
    $p->prepare("UPDATE school_service_identity_periods SET service_state='suspended' WHERE id=?")->execute([$replacementIdentity]);
    $badAttribution=observedReportPreview($user,$agency,'driver-performance',['driverId'=>(string)$fd3])['items'][0];
    reportCheck($badAttribution['parent_average_score']===null&&(int)$badAttribution['parent_unverified_count']===1,'Later historical conflict invalidates score rather than rewriting evidence');
    $p->prepare("UPDATE school_service_identity_periods SET service_state='active' WHERE id=?")->execute([$replacementIdentity]);
    $fleetEvidence::recordFeedback($user,$agency,$feedbackId,array_replace($feedbackBody,['state'=>'withdrawn','score'=>null,'expectedVersion'=>$feedback['id'],'evidenceReference'=>'Explicit withdrawal of prior attribution']));
    $performance=observedReportPreview($user,$agency,'driver-performance',['driverId'=>(string)$fd1])['items'][0];
    reportCheck((int)$performance['parent_feedback_count']===1&&(int)$performance['parent_score_count']===0&&$performance['parent_average_score']===null,'Withdrawn score not counted and unscored message still recorded');
    reportReject(fn()=>$fleetEvidence::recordCapacity($user,$foreign,$fleetVehicle,$capacityBody),'SCOPE_FORBIDDEN');
    reportReject(fn()=>$fleetEvidence::recordFeedback($user,$foreign,$feedbackId,$feedbackBody),'SCOPE_FORBIDDEN');
    echo "Historical fleet evidence: archival revisions, exact capacity, conflicts, dated conditions, historical parent attribution, separate scores and withdrawal: OK\n";

    // Overlapping per-pupil temporary records contribute only one driver day.
    $event->execute([$agency,$fs1,$fleetPupils[1],'temporary_driver',$fleetDate,'{}',hash('sha256','fleet-temp-second-'.$tag),$user]);$secondTempEvent=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO service_student_temporary_drivers(agency_id,service_id,student_id,original_driver_id,temporary_driver_id,temporary_vehicle_id,effective_from,effective_to,temporary_monthly_irr,change_event_id,recorded_by) VALUES(?,?,?,?,?,?,?,?,100,?,?)')->execute([$agency,$fs1,$fleetPupils[1],$fd1,$fd3,$tempVehicle,$fleetDate,$fleetDate,$secondTempEvent,$user]);
    $p->prepare("INSERT INTO driver_work(agency_id,driver_id,service_id,work_date,amount,amount_basis,status) VALUES(?,?,?,?,100,'driver_share','approved')")->execute([$agency,$fd3,$fs1,$fleetDate]);
    $tempSummary=observedReportPreview($user,$agency,'driver-temporary-summary',['driverId'=>(string)$fd3,'dateFrom'=>$beforeDate,'dateTo'=>$fleetDate])['items'][0];
    reportCheck((int)$tempSummary['documented_days']===1&&(int)$tempSummary['student_count']===2&&(int)$tempSummary['recorded_work_days']===1,'Overlapping temporary pupil periods and work days deduplicated');

    // Every SQL definition must execute without changing a source record.
    // The main-engine estimate is tested against its dedicated valid payroll fixture.
    $fleetEvidenceBefore=(int)$p->query('SELECT COUNT(*) FROM vehicle_document_evidence WHERE agency_id='.(int)$agency)->fetchColumn();
    $fleetFinancialBefore=$counts();
    foreach(\ServiceYar\Reports\FleetReportSource::definitions() as $key=>$definition){
        if($key==='driver-payroll-estimate')continue;
        $f=array_intersect_key(['driverId'=>(string)$fd1,'vehicleId'=>(string)$fleetVehicle,'dateFrom'=>'2026-10-23','dateTo'=>'2026-11-21'],array_flip($definition['filters']));
        $result=observedReportPreview($user,$agency,$key,$f);reportCheck(is_array($result['items']),'Execute fleet report '.$key);
    }
    reportCheck($fleetEvidenceBefore===(int)$p->query('SELECT COUNT(*) FROM vehicle_document_evidence WHERE agency_id='.(int)$agency)->fetchColumn()&&$fleetFinancialBefore===$counts(),'Fleet reports do not mutate source records');
    reportReject(fn()=>observedReportPreview($user,$foreign,'fleet-capacity',[]),'SCOPE_FORBIDDEN');
    reportReject(fn()=>observedReportPreview($user,$agency,'driver-dossier',[]),'INVALID_REPORT_QUERY');
    echo "Fleet reporting: disjoint/overlapping shifts, temporary replacement, unknown schedules, documents, performance, work and dossiers: OK\n";

    // School operations use current scoped applicant records, not all pupils
    // or a mutable service_status label alone.
    $p->prepare("UPDATE students SET service_status='assigned',shift='morning' WHERE id IN (?,?)")->execute([$fleetPupils[0],$fleetPupils[1]]);
    $p->prepare("UPDATE students SET service_status='assigned',shift='afternoon' WHERE id IN (?,?)")->execute([$fleetPupils[2],$fleetPupils[3]]);
    $p->prepare("INSERT INTO schools(uuid,agency_id,name,region) VALUES(?,?,?,'1')")->execute([Uuid::v4(),$agency,'Second fleet school']);$sharedSchool=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO schools(uuid,agency_id,name,region) VALUES(?,?,?,'1')")->execute([Uuid::v4(),$agency,'No service school']);$emptySchool=(int)$p->lastInsertId();
    $p->prepare("UPDATE schools SET region='1' WHERE id=?")->execute([$fleetSchool]);
    $p->prepare("INSERT INTO service_schools(service_id,school_id) VALUES(?,?),(?,?)")->execute([$fs1,$fleetSchool,$fs1,$sharedSchool]);
    $p->prepare("UPDATE students SET school_id=? WHERE id=?")->execute([$sharedSchool,$fleetPupils[1]]);
    $p->prepare("INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,service_status,shift,is_active) VALUES(?,?,?,'Waiting','Fixture','waiting','morning',1),(?,?,?,'Not requested','Fixture','no_request','morning',1)")->execute([Uuid::v4(),$agency,$sharedSchool,Uuid::v4(),$agency,$sharedSchool]);
    $schoolReport=static fn(int $id)=>observedReportPreview($user,$agency,'school-coverage',['schoolId'=>(string)$id])['items'][0];
    $shared=$schoolReport($sharedSchool);
    reportCheck((int)$shared['registered_count']===3&&(int)$shared['applicant_count']===2&&(int)$shared['assigned_count']===1&&(float)$shared['coverage_percent']===50.0&&(int)$shared['active_services']===1&&(int)$shared['shared_services']===1,'Multi-school coverage denominator and distinct service');
    $empty=$schoolReport($emptySchool);
    reportCheck($empty['coverage_percent']===null&&(int)$empty['active_services']===0,'No applicant must not be 100 percent');
    $regional=observedReportPreview($user,$agency,'school-region-comparison',['region'=>'1'])['items'][0];
    reportCheck((int)$regional['active_services']===2&&(int)$regional['vehicle_count']===1&&(int)$regional['applicant_count']===5,'Region deduplicates shared services and vehicles');
    $gradeShift=observedReportPreview($user,$agency,'school-grade-shift',['schoolId'=>(string)$sharedSchool,'shift'=>'morning']);
    reportCheck($gradeShift['pagination']['total']>=1,'Grade and shift report uses actual pupil school');
    $tempScope=observedReportPreview($user,$agency,'service-operations',['serviceId'=>(string)$fs1,'driverId'=>(string)$fd3,'vehicleId'=>(string)$tempVehicle,'asOf'=>$fleetDate]);
    reportCheck($tempScope['pagination']['total']===1,'Temporary replacement participates in service report filters');
    // Use a clean day before the synthetic temporary assignment, or remove
    // only the two disposable fixture replacement rows for current-plan checks.
    $p->prepare("DELETE FROM service_student_temporary_drivers WHERE agency_id=? AND service_id=?")->execute([$agency,$fs1]);
    $plans[0]['start']='07:00';$plans[0]['end']='12:00';$plans[1]['start']='12:00';$plans[1]['end']='17:00';
    $p->prepare('UPDATE school_shift_plans SET plan_json=? WHERE school_id=?')->execute([json_encode($plans),$fleetSchool]);
    $p->prepare('INSERT INTO school_shift_plans(school_id,plan_json) VALUES(?,?)')->execute([$sharedSchool,json_encode($plans)]);
    // The full driver transition fixture can describe a future handover
    // relative to the test date. Remove it before current-plan assertions.
    $p->prepare('DELETE FROM service_driver_transitions WHERE agency_id=? AND service_id=?')->execute([$agency,$fs1]);
    $op=static fn(int $id,array $extra=[])=>observedReportPreview($user,$agency,'service-operations',['serviceId'=>(string)$id,'asOf'=>$fleetDate]+$extra)['items'][0];
    $row=$op($fs1,['schoolId'=>(string)$sharedSchool]);
    reportCheck((int)$row['school_count']===2&&(int)$row['student_count']===2&&(int)$row['peak_used']===2&&(int)$row['conflict_count']===0,'Multi-school service retains vehicle-wide and service-wide load');
    $schoolCapacity=observedReportPreview($user,$agency,'school-capacity-status',['schoolId'=>(string)$sharedSchool,'asOf'=>$fleetDate])['items'][0];
    reportCheck((int)$schoolCapacity['free_services']===1&&(int)$schoolCapacity['shared_services']===1&&(int)$schoolCapacity['exclusive_free_capacity']===0,'Shared free service count without counting shared seats as exclusive');
    $conflicts=observedReportPreview($user,$agency,'service-shift-conflicts',['serviceId'=>(string)$fs1,'asOf'=>$fleetDate]);
    reportCheck($conflicts['pagination']['total']===0,'Adjacent school shifts do not conflict');
    $plans[1]['start']='11:00';$p->prepare('UPDATE school_shift_plans SET plan_json=? WHERE school_id=?')->execute([json_encode($plans),$fleetSchool]);
    $row=$op($fs1);
    reportCheck((int)$row['conflict_count']===1&&(int)$row['vehicle_overload']===1&&$row['capacity_state']==='over_capacity','Shared vehicle simultaneous capacity and distinct conflicting service');
    $conflicts=observedReportPreview($user,$agency,'service-shift-conflicts',['serviceId'=>(string)$fs2,'asOf'=>$fleetDate]);
    reportCheck($conflicts['pagination']['total']===1,'Conflict filter resolves either service and deduplicates same intervals');
    $p->prepare('UPDATE services SET is_active=0 WHERE id=?')->execute([$fs2]);
    $row=$op($fs2);reportCheck($row['operation_state']==='inactive'&&$row['free_capacity']===null,'Inactive service not usable capacity');
    $p->prepare('UPDATE services SET is_active=1 WHERE id=?')->execute([$fs2]);
    $p->prepare('INSERT INTO school_catalog(education_code,name,region) VALUES(?,?,?)')->execute(['fixture-'.$tag,'Shared catalog fixture','1']);$catalogSchool=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO agency_school_catalog(agency_id,catalog_school_id,linked_school_id) VALUES(?,?,?),(?,?,?)')->execute([$agency,$catalogSchool,$fleetSchool,$foreign,$catalogSchool,$foreignSchool]);
    $companies=observedReportPreview($user,$agency,'school-company-comparison',['catalogSchoolId'=>(string)$catalogSchool]);
    reportCheck($companies['pagination']['total']===1&&(int)$companies['items'][0]['company_id']===$agency,'Shared school comparison never leaks unauthorized company');
    $quote=\ServiceYar\Domain\TaxiOrganizationTariffs::quoteStudent($p,$agency,$fleetSchool,1,6);
    $p->prepare("UPDATE students SET fee_source='taxi',tariff_vehicle_class=1,tariff_distance_km=6,monthly_fee=?,driver_base_monthly=? WHERE id=?")->execute([$quote['parentMonthly']+123,$quote['driverMonthly'],$fleetPupils[0]]);
    $tariffs=observedReportPreview($user,$agency,'service-tariff-review',['serviceId'=>(string)$fs1,'academicYear'=>'1405-1406'])['items'];
    $tariffRow=array_values(array_filter($tariffs,static fn($x)=>(int)$x['student_id']===$fleetPupils[0]))[0];
    reportCheck((int)$tariffRow['reference_parent']===$quote['parentMonthly']&&(int)$tariffRow['parent_difference']===123&&(int)$tariffRow['driver_difference']===0&&$tariffRow['audit_state']==='REVIEW','Current reference rate exactly matches canonical quote');
    $dossier=observedReportPreview($user,$agency,'school-dossier',['schoolId'=>(string)$sharedSchool]);
    reportCheck(count(array_filter($dossier['items'],static fn($x)=>$x['section']==='identity'))===1&&count(array_filter($dossier['items'],static fn($x)=>$x['section']==='finance'))>=1,'Combined school dossier uses scoped current balances and operational evidence');
    $dossier=observedReportPreview($user,$agency,'service-dossier',['serviceId'=>(string)$fs1,'section'=>'history']);
    reportCheck(count(array_filter($dossier['items'],static fn($x)=>$x['section']!=='history'))===0&&$dossier['pagination']['total']>0,'Service dossier historical identity');
    reportReject(fn()=>observedReportPreview($user,$agency,'school-dossier',['schoolId'=>(string)$foreignSchool]),'NOT_FOUND');
    foreach(\ServiceYar\Reports\SchoolOperationsReport::definitions() as $key=>$definition){
        $filter=array_intersect_key(['schoolId'=>(string)$fleetSchool,'serviceId'=>(string)$fs1,'dateFrom'=>$beforeDate,'dateTo'=>$fleetDate],array_flip($definition['filters']));
        $result=observedReportPreview($user,$agency,$key,$filter);reportCheck(is_array($result['items']),'Execute school report '.$key);
    }
    $serviceFilter=['serviceId'=>(string)$fs1,'asOf'=>$fleetDate];
    $serviceReport=ReportEngine::capture($user,$agency,'service-operations',$serviceFilter,observedReportPreview($user,$agency,'service-operations',$serviceFilter)['summaryVersion']);
    $export=ReportOutput::build('xlsx',$serviceReport['columns'],$serviceReport['items'],1,$serviceReport['money'],[]);
    reportCheck(filesize($export)>0,'School service full XLSX');@unlink($export);
    reportReject(fn()=>observedReportPreview($user,$foreign,'school-coverage',[]),'SCOPE_FORBIDDEN');
    echo "School operations: applicant denominator, shared schools, distinct region assets, half-open shift conflicts, inactive services, company isolation and full XLSX: OK\n";

    // Audit row evidence is part of the actual source transaction and
    // survives neither a nested rollback nor a failed source mutation.
    $auditCount=static function(string $type,int $id)use($p,$agency):int{
        $q=$p->prepare('SELECT COUNT(*) FROM supervision_change_events WHERE agency_id=? AND entity_type=? AND entity_id=? AND source_log_id IS NULL');
        $q->execute([$agency,$type,$id]);return (int)$q->fetchColumn();
    };
    $p->prepare("SET @sy_audit_actor=?,@sy_audit_request='1234567890abcdef',@sy_audit_origin='bulk',@sy_audit_agency=?")->execute([$user,$agency]);
    $p->prepare("INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,monthly_fee,mobile,is_active) VALUES(?,?,?,?,?,1000.25,'09129999999',1)")->execute([Uuid::v4(),$agency,$school,'Audit','Fixture']);
    $auditStudent=(int)$p->lastInsertId();
    reportCheck($auditCount('students',$auditStudent)===1,'Atomic student creation');
    $p->prepare("UPDATE students SET monthly_fee=1100.75,mobile='09128888888' WHERE id=?")->execute([$auditStudent]);
    $p->prepare('UPDATE students SET is_active=0 WHERE id=?')->execute([$auditStudent]);
    $p->prepare('UPDATE students SET is_active=1 WHERE id=?')->execute([$auditStudent]);
    $q=$p->prepare("SELECT * FROM supervision_change_events WHERE agency_id=? AND entity_type='students' AND entity_id=? ORDER BY id");$q->execute([$agency,$auditStudent]);$auditRows=$q->fetchAll(PDO::FETCH_ASSOC);
    reportCheck(array_column($auditRows,'operation')===['insert','update','deactivate','restore'],'Create edit deactivate restore audit');
    $old=json_decode($auditRows[1]['before_json'],true,512,JSON_THROW_ON_ERROR);$new=json_decode($auditRows[1]['after_json'],true,512,JSON_THROW_ON_ERROR);
    reportCheck($old['monthly_fee']==='1000.25'&&$new['monthly_fee']==='1100.75'&&(int)$auditRows[1]['restricted_change']===1,'Exact decimal before/after and restricted-field flag');
    $encoded=json_encode($auditRows,JSON_THROW_ON_ERROR);
    reportCheck(!str_contains($encoded,'09129999999')&&!str_contains($encoded,'09128888888')&&!str_contains($encoded,'password_hash')&&!str_contains($encoded,'first_name'),'No PII or secrets in row audit');
    reportCheck((int)$auditRows[1]['actor_id']===$user&&$auditRows[1]['correlation_id']==='1234567890abcdef'&&$auditRows[1]['origin']==='bulk','Verified context and bulk correlation');
    try{
        \ServiceYar\Domain\OperationsService::transaction(function(PDO $p)use($auditStudent){
            $p->prepare('UPDATE students SET monthly_fee=9999 WHERE id=?')->execute([$auditStudent]);
            throw new \RuntimeException('rollback fixture');
        });
        throw new \LogicException('Expected rollback');
    }catch(\RuntimeException $e){reportCheck($e->getMessage()==='rollback fixture','Expected synthetic rollback');}
    reportCheck($auditCount('students',$auditStudent)===4,'Rollback must erase audit row as well as mutation');
    $p->prepare('DELETE FROM students WHERE id=?')->execute([$auditStudent]);
    reportCheck($auditCount('students',$auditStudent)===5,'Permanent deletion has independent retained history');
    $history=observedReportPreview($user,$agency,'supervision-history',['entityType'=>'students','entityId'=>(string)$auditStudent]);
    reportCheck($history['pagination']['total']===5&&in_array('delete',array_column($history['items'],'operation'),true),'Deleted record history remains readable');
    reportReject(fn()=>observedReportPreview($user,$foreign,'supervision-history',[]),'SCOPE_FORBIDDEN');
    try{$p->prepare('UPDATE supervision_change_events SET operation=? WHERE id=?')->execute(['forged',$auditRows[0]['id']]);throw new \LogicException('Audit update was allowed');}
    catch(\PDOException $e){reportCheck((string)$e->getCode()==='45000','Audit update denied');}
    try{$p->prepare('DELETE FROM supervision_change_events WHERE id=?')->execute([$auditRows[0]['id']]);throw new \LogicException('Audit deletion was allowed');}
    catch(\PDOException $e){reportCheck((string)$e->getCode()==='45000','Audit deletion denied');}
    // A regular API edit of a restricted field is sensitive even without a bulk operation.
    $p->exec("SET @sy_audit_origin='api'");
    $p->prepare("INSERT INTO students(uuid,agency_id,school_id,first_name,last_name,mobile,is_active) VALUES(?,?,?,?,?,'09121111111',1)")->execute([Uuid::v4(),$agency,$school,'Sensitive','Fixture']);
    $privateStudent=(int)$p->lastInsertId();
    $p->prepare("UPDATE students SET mobile='09122222222' WHERE id=?")->execute([$privateStudent]);
    $sensitive=observedReportPreview($user,$agency,'supervision-sensitive',['entityType'=>'students','entityId'=>(string)$privateStudent]);
    reportCheck($sensitive['pagination']['total']===1&&$sensitive['items'][0]['operation']==='update','Restricted-field change must appear in sensitive report regardless of origin');
    // A cross-tenant move hides the previous image. It is not evidence of
    // a new response: only an actual documented absent-to-present transition is.
    $foreignQuery=$p->prepare('SELECT id FROM students WHERE agency_id=? ORDER BY id LIMIT 1');
    $foreignQuery->execute([$foreign]);$otherStudent=(int)$foreignQuery->fetchColumn();
    $p->prepare("INSERT INTO parent_reports(agency_id,student_id,subject,body,response,status,is_active) VALUES(?,?,'Foreign fixture','Synthetic','Prior response','closed',1)")->execute([$foreign,$otherStudent]);
    $transferredReport=(int)$p->lastInsertId();
    $p->prepare('UPDATE parent_reports SET agency_id=?,student_id=? WHERE id=?')->execute([$agency,$fleetPupils[0],$transferredReport]);
    $transferredResponse=observedReportPreview($user,$agency,'supervision-parent-response',['status'=>'closed']);
    $transferredRows=array_values(array_filter($transferredResponse['items'],static fn($r)=>(int)$r['id']===$transferredReport));
    reportCheck(count($transferredRows)===1&&$transferredRows[0]['history_state']==='incomplete'&&$transferredRows[0]['first_response_at']===null,'Suppressed cross-tenant before image is not a documented response transition');
    $p->prepare("UPDATE parent_reports SET response='private fixture response',status='closed' WHERE id=?")->execute([$unscoredId]);
    $responseReport=observedReportPreview($user,$agency,'supervision-parent-response',['status'=>'closed']);
    $responseRows=array_values(array_filter($responseReport['items'],static fn($r)=>(int)$r['id']===$unscoredId));
    reportCheck(count($responseRows)===1&&$responseRows[0]['history_state']==='recorded'&&$responseRows[0]['first_response_at']!==null,'First response date from documentary transition, not mutable current status');
    $p->prepare("INSERT INTO supervision_request_events(agency_id,actor_id,correlation_id,module,operation,origin,http_status,result_code,duration_ms) VALUES(?,?,?,'students','update','api',409,'TEST_CONFLICT',12)")->execute([$agency,$user,'abcdef1234567890']);
    $errors=observedReportPreview($user,$agency,'supervision-errors',['correlationId'=>'abcdef1234567890']);
    reportCheck($errors['pagination']['total']===1&&(int)$errors['items'][0]['http_status']===409,'HTTP failure kept separate from row history');
    $p->prepare("SET @sy_audit_actor=NULL,@sy_audit_request=NULL,@sy_audit_origin=NULL,@sy_audit_agency=NULL")->execute();
    foreach(\ServiceYar\Reports\SupervisionReport::definitions() as $key=>$definition){
        if(!empty($definition['globalOnly'])){reportReject(fn()=>observedReportPreview($user,$agency,$key,[]),'FORBIDDEN');continue;}
        $filter=$key==='supervision-history'||$key==='supervision-sensitive'?['entityType'=>'students','entityId'=>(string)$auditStudent]:[];
        $result=observedReportPreview($user,$agency,$key,$filter);reportCheck(is_array($result['items']),'Execute supervision '.$key);
    }
    // Exercise global audit and session query paths with a disposable super admin.
    $superRole=(int)$p->query("SELECT id FROM roles WHERE name='super_admin' LIMIT 1")->fetchColumn();
    reportCheck($superRole>0,'Super admin role exists');
    $p->prepare('INSERT INTO users(uuid,username,password_hash,is_active) VALUES(?,?,?,1)')->execute([Uuid::v4(),'report_audit_admin_'.$tag,password_hash('test-only',PASSWORD_DEFAULT)]);
    $superUser=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$superUser,$superRole]);
    $global=observedReportPreview($superUser,$agency,'supervision-auth',['entityType'=>'user_roles','entityId'=>(string)$superUser]);
    reportCheck($global['pagination']['total']>=1,'Global role change available to authorized super admin');
    $sessionReport=observedReportPreview($superUser,$agency,'supervision-sessions',[]);
    reportCheck(!array_key_exists('token_hash',$sessionReport['columns'])&&!array_key_exists('csrf_token',$sessionReport['columns'])&&!array_key_exists('ip_address',$sessionReport['columns']),'Global session report excludes secrets and addresses');
    $globalRequests=observedReportPreview($superUser,$agency,'supervision-auth-requests',[]);
    reportCheck(is_array($globalRequests['items']),'Authorized global request report');
    echo "Global supervision: authorized role changes, session metadata, request report, and restricted columns: OK\n";
    $capture=ReportEngine::capture($user,$agency,'supervision-history',['entityType'=>'students','entityId'=>(string)$auditStudent],$history['summaryVersion']);
    $auditExport=ReportOutput::build('xlsx',$capture['columns'],$capture['items'],5,$capture['money'],[]);
    reportCheck(is_file($auditExport)&&filesize($auditExport)>0,'Complete historical audit Excel');@unlink($auditExport);
    echo "Supervision audit: insert/edit/deactivate/restore/delete, atomic rollback, protected evidence, exact decimal, secret exclusion, correlated HTTP failure and parent response: OK\n";

    // Finance/report permissions must be independent of tenant membership.
    $p->prepare('INSERT INTO roles(name,title) VALUES(?,?)')->execute(['report_limited_'.$tag,'Limited report']);$limitedRole=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO role_permissions(role_id,permission_id) SELECT ?,id FROM permissions WHERE name IN ('reports.view','students.view')")->execute([$limitedRole]);
    $p->prepare('INSERT INTO users(uuid,username,password_hash,is_active) VALUES(?,?,?,1)')->execute([Uuid::v4(),'report_limited_'.$tag,password_hash('test-only',PASSWORD_DEFAULT)]);$limited=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$limited,$limitedRole]);
    $p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')->execute([$agency,$limited]);
    $catalog=ReportRegistry::catalog($limited,$agency);
    reportCheck(array_column($catalog,'key')===['students','student-effective-roster','student-service-events','student-monthly-movement','student-data-quality','student-dossier'],'Limited catalog leaks modules');
    reportCheck(!in_array('monthly_fee',array_column($catalog[0]['columns'],'key'),true),'Finance column leaked');
    reportReject(fn()=>observedReportPreview($limited,$agency,'students',['columns'=>'id,monthly_fee']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>observedReportPreview($limited,$agency,'students',['columns'=>'id,national_code']),'INVALID_REPORT_QUERY');
    reportReject(fn()=>observedReportPreview($limited,$agency,'student-contract-status',[]),'FORBIDDEN');
    reportReject(fn()=>observedReportPreview($limited,$agency,'student-dossier',['studentId'=>(string)$moved,'section'=>'finance']),'INVALID_REPORT_QUERY');
    $restricted=observedReportPreview($limited,$agency,'student-dossier',['studentId'=>(string)$moved]);
    foreach($restricted['items'] as $row)reportCheck(in_array($row['section'],['identity','service','audit'],true)&&!array_key_exists('amount',$row)&&!array_key_exists('national_code',$row),'Restricted dossier cannot leak financial or sensitive rows');
    reportReject(fn()=>observedReportPreview($limited,$agency,'ledger',[]),'FORBIDDEN');
    reportReject(fn()=>observedReportPreview($limited,$agency,'fm-04',[]),'FORBIDDEN');
    reportReject(fn()=>observedReportPreview($limited,$agency,'fleet-capacity',[]),'FORBIDDEN');
    reportReject(fn()=>observedReportPreview($limited,$agency,'school-coverage',[]),'FORBIDDEN');
    $p->prepare("INSERT INTO role_permissions(role_id,permission_id) SELECT ?,id FROM permissions WHERE name='drivers.view'")->execute([$limitedRole]);
    $restrictedFleet=observedReportPreview($limited,$agency,'driver-dossier',['driverId'=>(string)$fd1]);
    foreach($restrictedFleet['items'] as $row)reportCheck($row['section']!=='finance'&&!array_key_exists('amount',$row),'Restricted fleet dossier cannot expose financial amounts');
    reportReject(fn()=>$documentClass::record($limited,$agency,$fleetVehicle,$renewal),'FORBIDDEN');
    reportReject(fn()=>$fleetEvidence::recordCapacity($limited,$agency,$fleetVehicle,$capacityBody),'FORBIDDEN');
    reportReject(fn()=>$fleetEvidence::feedbackPreview($limited,$agency,$feedbackId,$beforeDate),'FORBIDDEN');
    $privatePerformance=observedReportPreview($limited,$agency,'driver-performance',['driverId'=>(string)$fd1]);
    reportCheck(!array_key_exists('parent_score_count',$privatePerformance['columns']),'Parent score columns require messages.view');
    $privateDossier=observedReportPreview($limited,$agency,'driver-dossier',['driverId'=>(string)$fd1]);
    foreach($privateDossier['items'] as $row)reportCheck($row['event_type']!=='parent_feedback','Restricted driver dossier cannot leak parent score evidence');
    $p->prepare("INSERT INTO role_permissions(role_id,permission_id) SELECT ?,id FROM permissions WHERE name IN ('schools.view','services.view')")->execute([$limitedRole]);
    $privateSchool=observedReportPreview($limited,$agency,'school-dossier',['schoolId'=>(string)$sharedSchool]);
    foreach($privateSchool['items'] as $row)reportCheck(!in_array($row['section'],['finance','performance'],true)&&!array_key_exists('amount',$row),'Restricted school dossier excludes financial and parent feedback');
    reportReject(fn()=>observedReportPreview($limited,$agency,'school-parent-feedback',[]),'FORBIDDEN');
    reportReject(fn()=>observedReportPreview($limited,$agency,'service-tariff-review',[]),'FORBIDDEN');
    reportReject(fn()=>observedReportPreview($limited,$agency,'supervision-history',[]),'FORBIDDEN');
    $p->prepare("INSERT INTO role_permissions(role_id,permission_id) SELECT ?,id FROM permissions WHERE name='monitoring.view'")->execute([$limitedRole]);
    $privateAudit=observedReportPreview($limited,$agency,'supervision-history',['entityType'=>'students','entityId'=>(string)$auditStudent]);
    reportCheck($privateAudit['pagination']['total']===5,'Operational record audit available with supervision permission');
    foreach($privateAudit['items'] as $row){
        foreach(['before_json','after_json'] as $field){
            $image=$row[$field]===null?[]:json_decode($row[$field],true,512,JSON_THROW_ON_ERROR);
            reportCheck(!array_key_exists('monthly_fee',$image)&&!array_key_exists('driver_base_monthly',$image),'Finance fields hidden from monitoring role without finance');
        }
    }
    $privateFinance=observedReportPreview($limited,$agency,'supervision-history',['auditModule'=>'finance']);
    reportCheck($privateFinance['pagination']['total']===0,'Finance audit row permission isolation');
    reportReject(fn()=>observedReportPreview($limited,$agency,'supervision-auth',[]),'FORBIDDEN');
    reportReject(fn()=>observedReportPreview($limited,$agency,'supervision-message-status',[]),'FORBIDDEN');
    // Exercise every remaining registry source using the actual fixture IDs.
    foreach(ReportRegistry::keys() as $key){
        if(!empty($reportEvidence[$key]['preview'])||$key==='driver-payroll-estimate')continue;
        $d=ReportRegistry::definition($key);
        $f=array_intersect_key(['studentId'=>(string)$moved,'schoolId'=>(string)$fleetSchool,'serviceId'=>(string)$fs1,'driverId'=>(string)$fd1,'vehicleId'=>(string)$fleetVehicle,'dateFrom'=>'2026-10-23','dateTo'=>'2026-11-21'],array_flip($d['filters']));
        observedReportPreview(!empty($d['globalOnly'])?$superUser:$user,$agency,$key,$f);
    }
    $p->prepare('INSERT INTO users(uuid,username,password_hash,is_active) VALUES(?,?,?,1)')->execute([Uuid::v4(),'report_no_role_'.$tag,password_hash('test-only',PASSWORD_DEFAULT)]);$noRole=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')->execute([$agency,$noRole]);
    foreach(ReportRegistry::keys() as $key){
        reportReject(fn()=>ReportEngine::preview($noRole,$agency,$key,[]),'FORBIDDEN');
        reportReject(fn()=>ReportEngine::stageExport($noRole,$agency,$key,['format'=>'csv']),'FORBIDDEN');
        $reportEvidence[$key]['role_denied']=true;
        reportReject(fn()=>ReportEngine::stageExport($user,$foreign,$key,['format'=>'csv']),'SCOPE_FORBIDDEN');
        $reportEvidence[$key]['tenant_export_denied']=true;
        // All registered reports must reject another tenant for a scoped
        // manager even if the supplied filters are otherwise incomplete.
        reportReject(fn()=>observedReportPreview($user,$foreign,$key,[]),'SCOPE_FORBIDDEN');
        $reportEvidence[$key]['tenant_preview_denied']=true;
    }
    // Nonempty cases for the 19 sources that previously only compiled on
    // empty or out-of-period fixtures. All writes remain rollback-only.
    $case=static function(string $key,array $filters,callable $check,?int $actor=null,array $proved=[])use($user,$agency,&$reportEvidence):array{
        $r=observedReportPreview($actor??$user,$agency,$key,$filters);
        reportCheck($r['pagination']['total']>0&&$check($r),'Nonempty semantic fixture: '.$key);
        foreach($proved as $flag)$reportEvidence[$key][$flag]=true;
        $reportEvidence[$key]['nonempty_semantic']=true;
        return $r;
    };
    foreach(['schools'=>$fleetSchool,'vehicles'=>$fleetVehicle,'services'=>$fs1] as $key=>$id)
        $case($key,['columns'=>'id','limit'=>'200'],static fn($r)=>in_array($id,array_map('intval',array_column($r['items'],'id')),true));
    $case('driver-payments',['driverId'=>(string)$driver,'columns'=>'id,amount','dateFrom'=>'2026-11-01','dateTo'=>'2026-11-01'],static fn($r)=>in_array('100.00',array_column($r['items'],'amount'),true),null,['semantic_filter']);
    $p->prepare("INSERT INTO cheque_receipts(agency_id,bank_name,serial_no,received_from,account_id,amount,received_date,due_date,created_by) VALUES(?,'Fixture bank',?,'Fixture',?,125.25,'2026-11-01','2026-11-10',?)")->execute([$agency,'AUDIT-'.$tag,$accounts['cash_asset'],$user]);
    $ch=(int)$p->lastInsertId();
    $case('cheques',['dateFrom'=>'2026-11-10','dateTo'=>'2026-11-10','columns'=>'id,amount'],static fn($r)=>$r['pagination']['total']===1&&(int)$r['items'][0]['id']===$ch&&$r['totals']['amount']==='125.25',null,['semantic_filter','semantic_totals']);
    $p->prepare("INSERT INTO cheque_events(cheque_id,actor_id,event_type,event_date) VALUES(?,?,'received','2026-11-01'),(?,?,'collected','2026-11-10')")->execute([$ch,$user,$ch,$user]);
    $case('cheque-history',['dateFrom'=>'2026-11-01','dateTo'=>'2026-11-10'],static fn($r)=>$r['pagination']['total']===2&&$r['totals']===[]&&count(array_unique(array_column($r['items'],'cheque_id')))===1,null,['semantic_filter','semantic_dedup','semantic_totals']);
    $p->prepare("INSERT INTO supervision_request_events(agency_id,actor_id,correlation_id,module,operation,origin,http_status,result_code,duration_ms) VALUES(NULL,?,?,'auth','login','api',401,'TEST_DENIED',5)")->execute([$superUser,substr(hash('sha256','global-'.$tag),0,16)]);
    $case('supervision-auth-requests',['correlationId'=>substr(hash('sha256','global-'.$tag),0,16)],static fn($r)=>$r['pagination']['total']===1&&(int)$r['items'][0]['http_status']===401&&$r['items'][0]['agency_id']===null,$superUser,['semantic_filter']);
    $p->prepare("INSERT INTO messages(agency_id,channel,body,status,provider_status,attempts) VALUES(?,'sms','PRIVATE_MESSAGE_FIXTURE','sent','accepted',1)")->execute([$agency]);
    $case('supervision-message-status',['status'=>'sent'],static fn($r)=>$r['pagination']['total']===1&&$r['items'][0]['provider_status']==='accepted'&&!str_contains(json_encode($r,JSON_THROW_ON_ERROR),'PRIVATE_MESSAGE_FIXTURE'),null,['semantic_filter']);
    $case('student-service-events',['studentId'=>(string)$moved,'eventType'=>'school_transfer','dateFrom'=>'2026-10-30','dateTo'=>'2026-10-30'],static fn($r)=>$r['pagination']['total']===1&&(int)$r['items'][0]['target_service_id']===$newSvc,null,['semantic_filter','semantic_dates','semantic_dedup']);
    $case('school-service-movements',['schoolId'=>(string)$school2,'eventType'=>'school_transfer','dateFrom'=>'2026-10-30','dateTo'=>'2026-10-30'],static fn($r)=>$r['pagination']['total']===1&&(int)$r['items'][0]['target_school_id']===$school2,null,['semantic_filter','semantic_dates','semantic_dedup']);
    $p->prepare("INSERT INTO vehicle_class_changes(agency_id,driver_id,vehicle_id,old_vehicle_model,new_vehicle_model,old_vehicle_class,new_vehicle_class,contract_effective_date,old_vehicle_snapshot,new_vehicle_snapshot,decision_snapshot,created_by) VALUES(?,?,?,'Fixture','Fixture',1,1,'2026-11-01','{}','{}',?,?)")->execute([$agency,$fd1,$fleetVehicle,json_encode(['source'=>'student_distance','studentId'=>$moved,'oldDistanceKm'=>6,'input'=>['distanceKm'=>7]],JSON_THROW_ON_ERROR),$user]);
    $distanceChange=(int)$p->lastInsertId();
    $case('student-distance-history',['studentId'=>(string)$moved,'dateFrom'=>'2026-11-01','dateTo'=>'2026-11-01'],static fn($r)=>$r['pagination']['total']===1&&(int)$r['items'][0]['change_id']===$distanceChange&&(float)$r['items'][0]['old_distance']===6.0&&(float)$r['items'][0]['new_distance']===7.0&&$r['items'][0]['parent_delta']===null&&$r['items'][0]['audit_state']==='UNVERIFIED',null,['semantic_filter','semantic_dates','semantic_dedup']);
    $p->prepare("INSERT INTO activity_logs(agency_id,user_id,action,entity_type,entity_id,created_at) VALUES(?,?,'bulk_status_inactive','services',?,'2026-11-02 12:00:00')")->execute([$agency,$user,$fs1]);
    $case('service-activity-history',['serviceId'=>(string)$fs1,'eventType'=>'bulk_status_inactive','dateFrom'=>'2026-11-02','dateTo'=>'2026-11-02'],static fn($r)=>$r['pagination']['total']===1&&$r['items'][0]['status']==='inactive',null,['semantic_filter','semantic_dates']);
    $case('service-financial-evidence',['serviceId'=>(string)$auditService,'dateFrom'=>'2026-11-21','dateTo'=>'2026-11-21'],static fn($r)=>$r['pagination']['total']===1&&(int)$r['items'][0]['run_id']===$auditRun&&(int)$r['items'][0]['parent_delta_irr']===200&&$r['totals']===[],null,['semantic_filter','semantic_dates','semantic_dedup','semantic_totals']);
    reportCheck(observedReportPreview($user,$agency,'service-financial-evidence',['serviceId'=>(string)$auditService,'dateFrom'=>'2026-11-22','dateTo'=>'2026-11-22'])['pagination']['total']===0,'Exclusive reconstruction end is not a service day');
    $case('financial-snapshot-list',[],static fn($r)=>in_array((int)$archive['id'],array_map('intval',array_column($r['items'],'id')),true));
    $p->prepare('UPDATE payments SET amount=61 WHERE id=?')->execute([$receiptId]);
    $case('posting-audit',['dateFrom'=>'2026-11-10','dateTo'=>'2026-11-10'],static fn($r)=>count(array_filter($r['items'],static fn($x)=>$x['resource']==='payments'&&(int)$x['source_id']===$receiptId&&$x['difference']==='1.00'))===1,null,['semantic_filter','semantic_totals','semantic_dedup']);
    $p->prepare('UPDATE payments SET amount=60 WHERE id=?')->execute([$receiptId]);
    $p->prepare("INSERT INTO student_discounts(agency_id,student_id,contract_id,rate_milli_percent,reason,effective_from,apply_to_student,apply_to_driver,request_key,created_by) VALUES(?,?,?,10000,'Fixture','2026-11-01',1,1,?,?)")->execute([$agency,$studentId,$contract,Uuid::v4(),$user]);
    $discount=(int)$p->lastInsertId();
    $discountInsert=$p->prepare("INSERT INTO student_discount_financial_effects(agency_id,discount_id,student_id,driver_id,service_id,contract_id,invoice_id,academic_year,effective_date,event_type,student_discount_irr,driver_discount_irr,journal_document_id,request_key,calculation_snapshot) VALUES(?,?,?,?,?,?,?,'1405-1406',?,?,40,20,?,?,'{}')");
    foreach([['2026-11-01','create'],['2026-11-02','revoke']] as [$date,$kind])$discountInsert->execute([$agency,$discount,$studentId,$driver,$auditService,$contract,$invoice,$date,$kind,$receiptJournal['id'],Uuid::v4()]);
    $case('discount-effects',['serviceId'=>(string)$auditService,'dateFrom'=>'2026-11-01','dateTo'=>'2026-11-02'],static fn($r)=>$r['pagination']['total']===2&&(int)$r['totals']['student_discount']===0&&(int)$r['totals']['driver_discount']===0,null,['semantic_filter','semantic_dates','semantic_totals']);
    $p->prepare("INSERT INTO financial_reconstruction_runs(agency_id,source_type,source_id,version,request_key,status,evidence_hash,options_json,preview_json,created_by) VALUES(?,'student_distance',?,1,?,'preview',?,'{}','{}',?)")->execute([$agency,$distanceChange,hash('sha256','audit-pending-'.$tag),$hash,$user]);
    $pendingRun=(int)$p->lastInsertId();
    $case('fm-05',['runId'=>(string)$pendingRun],static fn($r)=>$r['pagination']['total']===1&&$r['items'][0]['reason']==='RECONSTRUCTION_NOT_APPLIED',null,['semantic_filter','semantic_dedup']);
    $assignment->execute([$agency,$oldSvc,$moved,'2026-11-01','2026-11-03',$user]);
    $case('fm-12',['studentId'=>(string)$moved],static fn($r)=>$r['pagination']['total']===1&&$r['items'][0]['reason']==='OVERLAPPING_ASSIGNMENTS',null,['semantic_filter','semantic_dates','semantic_dedup']);
    $p->prepare("INSERT INTO financial_reconstruction_audit(run_id,agency_id,source_type,source_id,action,user_id,evidence_hash,detail_json) VALUES(?,?,'student_distance',?,'preview',?,?,'{}')")->execute([$pendingRun,$agency,$distanceChange,$user,$hash]);
    $case('fm-13',['runId'=>(string)$pendingRun],static fn($r)=>$r['pagination']['total']===1&&$r['items'][0]['action']==='preview'&&$r['items'][0]['evidence_hash']===$hash,null,['semantic_filter','semantic_dedup']);
    foreach(ReportRegistry::keys() as $key)if($key!=='driver-payroll-estimate')
        reportCheck(($reportEvidence[$key]['export_rows']??0)>0,'Nonempty version-bound export missing: '.$key);
    echo "Nonempty report acceptance: all 19 previously empty sources, explicit filter/date/amount assertions PASS\n";
    // Explicit failure on a short source, never a successful truncated file.
    reportReject(fn()=>ReportOutput::build('csv',['id'=>'ID'],[['id'=>1]],2),'REPORT_EXPORT_FAILED');
    $p->rollBack();
    file_put_contents('/tmp/serviceyar-report-engine-evidence.json',json_encode($reportEvidence,JSON_THROW_ON_ERROR));
    echo 'Report engine evidence sources: '.count(array_filter($reportEvidence,static fn($e)=>!empty($e['preview'])))."\n";
    echo 'Report engine scale, exact totals, XLSX/CSV counts, tenant/field permissions and row-count guard: OK ('.round(microtime(true)-$started,3)."s)\n";
}catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
