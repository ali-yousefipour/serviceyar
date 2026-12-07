<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Domain\DomainService as D;
use ServiceYar\Domain\SchoolServiceChangeCenter as Changes;
use ServiceYar\Domain\StudentBalance;
if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'||(string)config('DB_DATABASE')!=='serviceyar_test')
    throw new RuntimeException('Explicit disposable database required');
$p=Connection::get();
function rows(PDO $p,string $sql,array $args):array{$q=$p->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);}
function ins(PDO $p,string $table,array $values):int{
    $q=$p->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')');
    $q->execute(array_values($values));return (int)$p->lastInsertId();
}
function snapshot(PDO $p,array $s):array{
    return [
        'student'=>rows($p,'SELECT monthly_fee,driver_base_monthly,tariff_distance_km,fee_source FROM students WHERE agency_id=? AND id=?',[$s['agency'],$s['student']]),
        'destination'=>rows($p,'SELECT monthly_fee,driver_id FROM services WHERE agency_id=? AND id=?',[$s['agency'],$s['target']]),
        'contract'=>rows($p,'SELECT amount,rendered_html,snapshot_json FROM contracts WHERE agency_id=? AND id=?',[$s['agency'],$s['contract']]),
        'invoice'=>rows($p,'SELECT amount,status FROM invoices WHERE agency_id=? AND id=?',[$s['agency'],$s['invoice']]),
        'payment'=>rows($p,'SELECT amount,payment_date FROM payments WHERE agency_id=? AND id=?',[$s['agency'],$s['payment']]),
        'payroll'=>rows($p,'SELECT * FROM payroll_documents WHERE agency_id=? AND id=?',[$s['agency'],$s['payroll']]),
        'payrollLines'=>rows($p,'SELECT * FROM payroll_document_lines WHERE document_id=? ORDER BY id',[$s['payroll']]),
        'payrollSnapshot'=>rows($p,'SELECT * FROM payroll_report_detail_snapshots WHERE document_id=? ORDER BY driver_id',[$s['payroll']])
    ];
}
function eq(mixed $actual,mixed $expected,string $message):void{
    if($actual!==$expected)throw new RuntimeException($message.': '.json_encode([$actual,$expected],JSON_UNESCAPED_UNICODE));
}
if(($argv[1]??'')==='verify'){
    $s=json_decode(file_get_contents($argv[2]),true,512,JSON_THROW_ON_ERROR);
    if(isset($s['browserUser'])){
        $run=rows($p,"SELECT options_json FROM financial_reconstruction_runs WHERE agency_id=? AND source_type='student_distance' AND status='applied'",[$s['agency']]);
        eq(count($run),1,'Single browser-created reconstruction');
        $s['key']=json_decode($run[0]['options_json'],true,512,JSON_THROW_ON_ERROR)['requestKey'];
    }
    if($s['feeSource']==='agency'&&$s['grossDelta']>0&&!isset($s['browserUser'])){
        $batch=rows($p,'SELECT result_json FROM historical_distance_batches WHERE agency_id=? AND request_key=?',[$s['agency'],$s['key']]);
        eq(count($batch),1,'One atomic batch receipt');
        $saved=json_decode($batch[0]['result_json'],true,512,JSON_THROW_ON_ERROR);
        eq($saved['applied'],1,'Exactly one ready correction applied');
        $s['key']='batch-'.hash('sha256',$s['agency'].'|'.$s['key'].'|'.$s['student']);
    }
    eq(snapshot($p,$s),$s['before'],'Current destination and original financial records immutable');
    $parentDelta=$s['parentDelta'];$deductionDelta=$s['deductionDelta'];$netDelta=$s['grossDelta']-$deductionDelta;
    $runs=rows($p,"SELECT id FROM financial_reconstruction_runs WHERE agency_id=? AND source_type='student_distance'
        AND JSON_UNQUOTE(JSON_EXTRACT(options_json,'$.requestKey'))=?",[$s['agency'],$s['key']]);
    eq(count($runs),1,'Exactly one applied reconstruction');
    $id=(int)$runs[0]['id'];
    foreach(['financial_reconstruction_student_debt_adjustments','financial_reconstruction_invoice_adjustments'] as $table){
        $r=rows($p,"SELECT amount_irr FROM $table WHERE agency_id=? AND run_id=?",[$s['agency'],$id]);
        eq(count($r),1,'One posting in '.$table);eq((int)$r[0]['amount_irr'],$parentDelta,'Independent signed delta in '.$table);
    }
    if($s['feeSource']==='agency'){
        $archives=rows($p,'SELECT id,evidence_hash FROM historical_assignment_tariff_archives WHERE agency_id=? AND student_id=?',[$s['agency'],$s['student']]);
        eq(count($archives),1,'Immutable tariff archive, no duplicate record');
        $audit=rows($p,'SELECT options_json FROM financial_reconstruction_runs WHERE agency_id=? AND id=?',[$s['agency'],$id]);
        $decision=json_decode($audit[0]['options_json'],true,512,JSON_THROW_ON_ERROR);
        eq($decision['tariffArchive']['archiveId'],(int)$archives[0]['id'],'Posted reconstruction linked to exact archive');
        eq($decision['tariffArchive']['hash'],$archives[0]['evidence_hash'],'Archive digest preserved');
        eq(isset($decision['input']['historicalEvidence']),false,'Original request has no client supplied rate');
    }
    $lines=rows($p,'SELECT service_id,driver_id,effective_from,effective_to,distance_km,parent_delta_irr FROM financial_reconstruction_lines WHERE agency_id=? AND run_id=?',[$s['agency'],$id]);
    eq(count($lines),1,'Bounded reconstruction line');
    eq((int)$lines[0]['service_id'],$s['source'],'Historical source service');
    eq((int)$lines[0]['driver_id'],$s['oldDriver'],'Actual historical driver');
    eq($lines[0]['effective_from'],'2026-10-23','First corrected day');eq($lines[0]['effective_to'],'2026-11-07','Exclusive end');
    eq((int)$lines[0]['distance_km'],$s['newDistance'],'Corrected historic distance');
    eq((int)$lines[0]['parent_delta_irr'],$parentDelta,'Line delta');
    $adjustments=rows($p,'SELECT document_id,driver_id,old_member_gross_irr,new_member_gross_irr,gross_delta_irr,deductions_delta_irr,net_delta_irr
        FROM financial_reconstruction_finalized_payroll_deltas WHERE agency_id=? AND run_id=?',[$s['agency'],$id]);
    eq(count($adjustments),1,'Single finalized payroll adjustment');
    eq(array_map('intval',$adjustments[0]),['document_id'=>$s['payroll'],'driver_id'=>$s['oldDriver'],'old_member_gross_irr'=>3000000,
        'new_member_gross_irr'=>3000000+$s['grossDelta'],'gross_delta_irr'=>$s['grossDelta'],'deductions_delta_irr'=>$deductionDelta,'net_delta_irr'=>$netDelta],
        'Independent finalized adjustment under original approved deduction policy');
    {
        $settlements=rows($p,'SELECT s.amount_irr,s.source_id,s.accounting_document_id FROM finalized_payroll_adjustment_settlements s
            JOIN financial_reconstruction_finalized_payroll_deltas a ON a.id=s.adjustment_id AND a.agency_id=s.agency_id
            WHERE s.agency_id=? AND a.run_id=? ORDER BY s.id',[$s['agency'],$id]);
        eq(count($settlements),2,'Two dedicated payments settle one historical adjustment');
        eq(array_sum(array_map(static fn($r)=>(int)$r['amount_irr'],$settlements)),$netDelta,'Settlement conservation');
        foreach($settlements as $r){
            if($s['grossDelta']<0){
                $posted=rows($p,"SELECT le.amount,le.direction FROM ledger_entries le JOIN financial_postings fp ON fp.agency_id=le.agency_id AND fp.source_id=le.id
                    AND fp.resource='ledger' JOIN accounting_documents d ON d.id=fp.document_id AND d.agency_id=fp.agency_id AND d.status='approved'
                    WHERE le.agency_id=? AND le.id=? AND d.id=?",[$s['agency'],$r['source_id'],$r['accounting_document_id']]);
                eq($posted[0]['direction'],'receipt','Negative adjustment backed by real receipt');
                eq((int)$posted[0]['amount'],-(int)$r['amount_irr'],'Recovery conservation');
                continue;
            }
            $posted=rows($p,"SELECT dp.amount FROM driver_payments dp JOIN financial_postings fp ON fp.agency_id=dp.agency_id AND fp.source_id=dp.id
                AND fp.resource='driver-payments' JOIN accounting_documents d ON d.id=fp.document_id AND d.agency_id=fp.agency_id AND d.status='approved'
                WHERE dp.agency_id=? AND dp.id=? AND d.id=?",[$s['agency'],$r['source_id'],$r['accounting_document_id']]);
            eq((int)$posted[0]['amount'],(int)$r['amount_irr'],'Existing approved cash allocation, not new cash');
        }
    }
    $zip=new ZipArchive();
    $file=dirname($argv[2]).'/serviceyar-historical-payroll.xlsx';
    if($zip->open($file)!==true)throw new RuntimeException('Workbook cannot be reopened');
    $workbook=simplexml_load_string($zip->getFromName('xl/workbook.xml'));
    $workbook->registerXPathNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    eq(count($workbook->xpath('//x:sheet')),2,'Separate immutable document and adjustment worksheets');
    $sheet=simplexml_load_string($zip->getFromName('xl/worksheets/sheet2.xml'));
    $sheet->registerXPathNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    foreach(['G2'=>3000000,'H2'=>3000000+$s['grossDelta'],'I2'=>$s['grossDelta'],'J2'=>$deductionDelta,'K2'=>$netDelta,'K3'=>$netDelta,'L2'=>$netDelta,'M2'=>0] as $cell=>$expected){
        $value=$sheet->xpath('//x:c[@r="'.$cell.'"]/x:v');
        eq(count($value),1,'Numeric workbook cell '.$cell);
        eq((int)(string)$value[0],$expected,'Workbook parity '.$cell);
    }
    $zip->close();
    echo "Historical HTTP fixture database verification and finalized payroll XLSX round trip passed\n";exit;
}
if(($argv[1]??'')!=='seed')throw new RuntimeException('Expected seed or verify');
$u=rows($p,"SELECT id FROM users WHERE username='preview'",[]);$uid=(int)$u[0]['id'];
$p->beginTransaction();
try{
    $tag=bin2hex(random_bytes(5));
    $feeSource=getenv('SERVICEYAR_HISTORICAL_SOURCE')==='agency'?'agency':'taxi';
    $agencyFee=$feeSource==='agency';$parentDelta=$agencyFee?1000000:1500000;$deductionDelta=$agencyFee?188000:0;
    $negative=$agencyFee&&getenv('SERVICEYAR_HISTORICAL_NEGATIVE')==='1';
    $newDistance=$negative?5:7;$grossDelta=$negative?-1000000:1000000;
    if($negative){$parentDelta=-1000000;$deductionDelta=-188000;}
    $salary=$agencyFee?2436000:3000000;
    $aid=ins($p,'agencies',['uuid'=>\ServiceYar\Support\Uuid::v4(),'name'=>'شرکت مستقل آزمون مسافت '.$tag]);
    ins($p,'agency_users',['agency_id'=>$aid,'user_id'=>$uid]);
    $school=D::save($uid,$aid,'schools',['name'=>'مدرسه آزمون مسافت تاریخی '.$tag,'region'=>'1','schoolType'=>'متوسطه اول']);
    if($agencyFee){
        foreach([5=>4000000,6=>6000000,7=>8000000] as $km=>$fee)ins($p,'agency_school_tariffs',['agency_id'=>$aid,'academic_year'=>'1405-1406','region'=>'','vehicle_class'=>1,'distance_km'=>$km,'amount_irr'=>$fee]);
    }
    $drivers=[];
    foreach(['Old','New'] as $name){
        $vehicle=D::save($uid,$aid,'vehicles',['plate'=>$name.'-'.$tag,'model'=>'سواری','capacity'=>4,'tariffVehicleClass'=>1]);
        $drivers[]=(int)D::save($uid,$aid,'drivers',['firstName'=>$name,'lastName'=>'Historical','status'=>'active','vehicleId'=>$vehicle['id']])['id'];
    }
    $student=(int)D::save($uid,$aid,'students',['schoolId'=>$school['id'],'firstName'=>'آزمون','lastName'=>'مسافت تاریخ‌دار HTTP',
        'mobile'=>'09000000002','academicYear'=>'1405-1406','tariffDistanceKm'=>6,'tariffVehicleClass'=>1,'feeSource'=>$feeSource])['id'];
    $services=[];
    foreach($drivers as $i=>$driver)$services[]=(int)D::save($uid,$aid,'services',['title'=>'سرویس تاریخی '.$tag.' '.$i,'schoolId'=>$school['id'],
        'driverId'=>$driver,'capacity'=>4,'status'=>'active','feeSource'=>$feeSource])['id'];
    [$source,$target]=$services;
    D::assignStudent($uid,$aid,$source,$student,null,null,'2026-09-23','شروع واقعی مهر آزمایشی');
    $contract=(int)D::save($uid,$aid,'contracts',['title'=>'قرارداد تاریخ‌دار HTTP','partyType'=>'student','partyId'=>$student,
        'startDate'=>'2026-09-23','endDate'=>'2027-06-22','amount'=>90000000,'status'=>'active'])['id'];
    $invoice=ins($p,'invoices',['agency_id'=>$aid,'party_type'=>'student','party_id'=>$student,'title'=>'فاکتور تاریخی HTTP',
        'amount'=>90000000,'status'=>'partial','issue_date'=>'2026-09-23','due_date'=>'2027-06-22']);
    ins($p,'student_contract_invoices',['agency_id'=>$aid,'student_id'=>$student,'academic_year'=>'1405-1406','contract_id'=>$contract,'invoice_id'=>$invoice]);
    $payment=ins($p,'payments',['agency_id'=>$aid,'invoice_id'=>$invoice,'amount'=>1000000,'payment_date'=>'2026-10-01']);
    $transfer=['type'=>'transfer','serviceId'=>$source,'studentId'=>$student,'targetServiceId'=>$target,
        'from'=>'2026-11-06','targetStart'=>'2026-11-07','cause'=>'parent_request','reason'=>'انتقال مستند آزمایشی HTTP'];
    $preview=Changes::preview($uid,$aid,$transfer);
    Changes::apply($uid,$aid,$transfer+['confirmed'=>true,'previewFingerprint'=>$preview['previewFingerprint'],'requestKey'=>hash('sha256',$tag)]);
    $p->prepare('UPDATE services SET is_active=0 WHERE agency_id=? AND id=?')->execute([$aid,$source]);
    // Synthetic approved November document: 15/30 service days at
    // 6,000,000 monthly taxi share = 3,000,000 posted, no deductions.
    $payroll=ins($p,'payroll_documents',['agency_id'=>$aid,'document_no'=>'EST-HIST-'.$tag,'date_from'=>'2026-10-23',
        'date_to'=>'2026-11-21','status'=>'approved','total_amount'=>$salary,'created_by'=>$uid]);
    ins($p,'payroll_document_lines',['document_id'=>$payroll,'driver_id'=>$drivers[0],'earned'=>3000000,'agreed'=>0,
        'paid'=>0,'salary'=>$salary,'supervision_deduction'=>$agencyFee?90000:0,'coordination_deduction'=>$agencyFee?30000:0,'overhead_deduction'=>$agencyFee?210000:0,
        'insurance_deduction'=>$agencyFee?234000:0,'total_deductions'=>$agencyFee?564000:0,'net_earned'=>$salary,'deductible_gross'=>$agencyFee?3000000:0,
        'exempt_gross'=>$agencyFee?0:3000000,'policy_version'=>'source_aware_rational_v3']);
    $member=['id'=>$student,'name'=>'آزمون مسافت تاریخی','distanceKm'=>6,'feeSource'=>$feeSource,'activeDays'=>15,
        'periodGross'=>3000000,'periodDiscount'=>0,'earnedGross'=>3000000,'deductibleGross'=>$agencyFee?3000000:0,'serviceDays'=>30];
    $detail=['serviceId'=>$source,'title'=>'مبدأ تاریخی','code'=>'HIST','studentCount'=>1,'feeSource'=>$feeSource,
        'monthlyGross'=>3000000,'days'=>30,'earnedGross'=>3000000,'deductibleGross'=>$agencyFee?3000000:0,'historicalAssignment'=>true,'members'=>[$member]];
    ins($p,'payroll_report_detail_snapshots',['document_id'=>$payroll,'driver_id'=>$drivers[0],'source_mode'=>'assignment_estimate',
        'details_json'=>json_encode([$detail],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    if($agencyFee){
        \ServiceYar\Domain\ApprovedPayrollDeductionPolicy::capture($p,$aid,$payroll,$uid);
        // Current company settings deliberately differ from the approved vector.
        ins($p,'agency_settings',['agency_id'=>$aid,'setting_key'=>'driver_deduction_rates','setting_value'=>'{"supervision":1,"coordination":1,"overhead":1,"insurance":1}']);
    }
    $s=['newDistance'=>$newDistance,'grossDelta'=>$grossDelta,'feeSource'=>$feeSource,'parentDelta'=>$parentDelta,'deductionDelta'=>$deductionDelta,'salary'=>$salary,'agency'=>$aid,'student'=>$student,'source'=>$source,'target'=>$target,'oldDriver'=>$drivers[0],'payroll'=>$payroll,'newDriver'=>$drivers[1],
        'contract'=>$contract,'invoice'=>$invoice,'payment'=>$payment,'key'=>'historical-http-'.$tag];
    if(getenv('SERVICEYAR_HISTORICAL_BROWSER')==='1'){
        $browserUser='browser_hist_'.$tag;
        $browserPassword='Browser-Only-2026-'.$tag.'!';
        $browserUid=ins($p,'users',['uuid'=>\ServiceYar\Support\Uuid::v4(),'username'=>$browserUser,
            'password_hash'=>password_hash($browserPassword,PASSWORD_DEFAULT),'first_name'=>'کاربر','last_name'=>'آزمون مرورگر','is_active'=>1]);
        $role=(int)$p->query("SELECT id FROM roles WHERE name='school_company_manager'")->fetchColumn();
        ins($p,'user_roles',['user_id'=>$browserUid,'role_id'=>$role]);ins($p,'agency_users',['agency_id'=>$aid,'user_id'=>$browserUid]);
        $s['browserUser']=$browserUser;$s['browserPassword']=$browserPassword;
    }
    $s['before']=snapshot($p,$s);
    $p->commit();echo json_encode($s,JSON_THROW_ON_ERROR);
}catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
