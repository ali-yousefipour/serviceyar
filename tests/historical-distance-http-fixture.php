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
        'payment'=>rows($p,'SELECT amount,payment_date FROM payments WHERE agency_id=? AND id=?',[$s['agency'],$s['payment']])
    ];
}
function eq(mixed $actual,mixed $expected,string $message):void{
    if($actual!==$expected)throw new RuntimeException($message.': '.json_encode([$actual,$expected],JSON_UNESCAPED_UNICODE));
}
if(($argv[1]??'')==='verify'){
    $s=json_decode(file_get_contents($argv[2]),true,512,JSON_THROW_ON_ERROR);
    eq(snapshot($p,$s),$s['before'],'Current destination and original financial records immutable');
    $runs=rows($p,"SELECT id FROM financial_reconstruction_runs WHERE agency_id=? AND source_type='student_distance'
        AND JSON_UNQUOTE(JSON_EXTRACT(options_json,'$.requestKey'))=?",[$s['agency'],$s['key']]);
    eq(count($runs),1,'Exactly one applied reconstruction');
    $id=(int)$runs[0]['id'];
    foreach(['financial_reconstruction_student_debt_adjustments','financial_reconstruction_invoice_adjustments'] as $table){
        $r=rows($p,"SELECT amount_irr FROM $table WHERE agency_id=? AND run_id=?",[$s['agency'],$id]);
        eq(count($r),1,'One posting in '.$table);eq((int)$r[0]['amount_irr'],1500000,'Independent signed delta in '.$table);
    }
    $lines=rows($p,'SELECT service_id,driver_id,effective_from,effective_to,distance_km,parent_delta_irr FROM financial_reconstruction_lines WHERE agency_id=? AND run_id=?',[$s['agency'],$id]);
    eq(count($lines),1,'Bounded reconstruction line');
    eq((int)$lines[0]['service_id'],$s['source'],'Historical source service');
    eq((int)$lines[0]['driver_id'],$s['oldDriver'],'Actual historical driver');
    eq($lines[0]['effective_from'],'2026-10-23','First corrected day');eq($lines[0]['effective_to'],'2026-11-07','Exclusive end');
    eq((int)$lines[0]['distance_km'],7,'Corrected historic distance');
    eq((int)$lines[0]['parent_delta_irr'],1500000,'Line delta');
    echo "Historical HTTP fixture database verification passed\n";exit;
}
if(($argv[1]??'')!=='seed')throw new RuntimeException('Expected seed or verify');
$u=rows($p,"SELECT id FROM users WHERE username='preview'",[]);$uid=(int)$u[0]['id'];
$a=rows($p,'SELECT agency_id FROM agency_users WHERE user_id=? ORDER BY agency_id LIMIT 1',[$uid]);$aid=(int)$a[0]['agency_id'];
$p->beginTransaction();
try{
    $tag=bin2hex(random_bytes(5));
    $school=D::save($uid,$aid,'schools',['name'=>'مدرسه آزمون مسافت تاریخی '.$tag,'region'=>'1','schoolType'=>'متوسطه اول']);
    $drivers=[];
    foreach(['Old','New'] as $name){
        $vehicle=D::save($uid,$aid,'vehicles',['plate'=>$name.'-'.$tag,'model'=>'سواری','capacity'=>4,'tariffVehicleClass'=>1]);
        $drivers[]=(int)D::save($uid,$aid,'drivers',['firstName'=>$name,'lastName'=>'Historical','status'=>'active','vehicleId'=>$vehicle['id']])['id'];
    }
    $student=(int)D::save($uid,$aid,'students',['schoolId'=>$school['id'],'firstName'=>'آزمون','lastName'=>'مسافت تاریخ‌دار HTTP',
        'mobile'=>'09000000002','academicYear'=>'1405-1406','tariffDistanceKm'=>6,'tariffVehicleClass'=>1,'feeSource'=>'taxi'])['id'];
    $services=[];
    foreach($drivers as $i=>$driver)$services[]=(int)D::save($uid,$aid,'services',['title'=>'سرویس تاریخی '.$tag.' '.$i,'schoolId'=>$school['id'],
        'driverId'=>$driver,'capacity'=>4,'status'=>'active','feeSource'=>'taxi'])['id'];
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
    $s=['agency'=>$aid,'student'=>$student,'source'=>$source,'target'=>$target,'oldDriver'=>$drivers[0],
        'contract'=>$contract,'invoice'=>$invoice,'payment'=>$payment,'key'=>'historical-http-'.$tag];
    $s['before']=snapshot($p,$s);
    $p->commit();echo json_encode($s,JSON_THROW_ON_ERROR);
}catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
