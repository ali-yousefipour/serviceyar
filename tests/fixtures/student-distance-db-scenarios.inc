<?php
// Included by transport-integration.php inside its disposable fixture transaction.
use ServiceYar\Domain\StudentDistanceChange as DistanceChange;
use ServiceYar\Domain\DomainService as D;

$dv=D::save($uid,$a,'vehicles',['plate'=>'DIST-'.$tag,'capacity'=>4,'tariffVehicleClass'=>1]);
$dd=D::save($uid,$a,'drivers',['firstName'=>'راننده','lastName'=>'مسافت','status'=>'active','vehicleId'=>$dv['id']]);
$distanceSchool=D::save($uid,$a,'schools',['name'=>'مدرسه اصلاح مسافت','region'=>'1','schoolType'=>'متوسطه اول']);
$ds=D::save($uid,$a,'students',['schoolId'=>$distanceSchool['id'],'firstName'=>'آزمون','lastName'=>'اصلاح مسافت','mobile'=>'09000000000',
    'academicYear'=>'1405-1406','tariffDistanceKm'=>5,'tariffVehicleClass'=>1,'feeSource'=>'taxi']);
$sv=D::save($uid,$a,'services',['title'=>'سرویس اصلاح مسافت','schoolId'=>$distanceSchool['id'],'capacity'=>4,'driverId'=>$dd['id'],'status'=>'active','feeSource'=>'taxi']);
D::assignStudent($uid,$a,(int)$sv['id'],(int)$ds['id'],null,null,'2026-09-23','آزمون اصلاح مسافت');
$originalStudent=D::get($uid,$a,'students',(int)$ds['id']);
$dc=D::save($uid,$a,'contracts',['title'=>'قرارداد مسافت','partyType'=>'student','partyId'=>$ds['id'],
    'startDate'=>'2026-09-23','endDate'=>'2027-06-22','amount'=>90000000,'status'=>'active']);
$di=insertFixture('invoices',['agency_id'=>$a,'party_type'=>'student','party_id'=>$ds['id'],'title'=>'فاکتور مسافت','amount'=>90000000,'status'=>'partial','issue_date'=>'2026-09-23','due_date'=>'2027-06-22']);
insertFixture('student_contract_invoices',['agency_id'=>$a,'student_id'=>$ds['id'],'academic_year'=>'1405-1406','contract_id'=>$dc['id'],'invoice_id'=>$di]);
$payment=insertFixture('payments',['agency_id'=>$a,'invoice_id'=>$di,'amount'=>1000000,'payment_date'=>'2026-10-01']);
$readDocuments=function()use($p,$a,$dc,$di,$payment){return [
    $p->query('SELECT amount,rendered_html,snapshot_json FROM contracts WHERE id='.(int)$dc['id'])->fetch(PDO::FETCH_ASSOC),
    $p->query('SELECT amount,status FROM invoices WHERE id='.$di)->fetch(PDO::FETCH_ASSOC),
    $p->query('SELECT amount,payment_date FROM payments WHERE id='.$payment)->fetch(PDO::FETCH_ASSOC)];};
$before=$readDocuments();
$input=['distanceKm'=>3,'effectiveDate'=>'2026-11-25','reason'=>'اصلاح مسافت با مدرک آزمایشی'];
// Reproduce a legacy assignment whose recorded start is later than the
// requested correction, then use the existing audited actual-start workflow.
\ServiceYar\Domain\OperationsService::transaction(fn(PDO $pdo)=>\ServiceYar\Domain\PayrollAssignmentDates::record(
    $pdo,$uid,$a,(int)$sv['id'],(int)$ds['id'],'2026-11-01','تاریخ نمونه برای بررسی خطای شروع خدمت'));
$early=$input;$early['effectiveDate']='2026-10-23';
try{DistanceChange::preview($uid,$a,(int)$ds['id'],$early);throw new RuntimeException('Out-of-period distance accepted');}
catch(\ServiceYar\Auth\AuthException $e){
    check($e->codeName==='DISTANCE_OUTSIDE_ASSIGNMENT'&&$e->context['assignmentPeriods'][0]['from']==='2026-11-01',
        'Date rejection explains the recorded service start');
}
\ServiceYar\Domain\OperationsService::transaction(fn(PDO $pdo)=>\ServiceYar\Domain\PayrollAssignmentDates::record(
    $pdo,$uid,$a,(int)$sv['id'],(int)$ds['id'],'2026-09-23','اصلاح تاریخ واقعی بر اساس مستند آزمایشی مدرسه'));
check(DistanceChange::preview($uid,$a,(int)$ds['id'],$early)['readOnly'],'Documented start repair unblocks a valid distance preview');
check($readDocuments()===$before,'Actual-start repair never rewrites contract invoice or payments');
$preview=DistanceChange::preview($uid,$a,(int)$ds['id'],$input);
check($preview['readOnly']&&$preview['adjustmentIrr']<0,'Distance preview produces signed credit');
check($readDocuments()===$before&&D::get($uid,$a,'students',(int)$ds['id'])['tariff_distance_km']===$originalStudent['tariff_distance_km'],'Preview never mutates distance or documents');
rejected(fn()=>DistanceChange::preview($uid,$b,(int)$ds['id'],$input),'STUDENT_NOT_FOUND');
$apply=$input+['confirmed'=>true,'requestKey'=>'distance-request-'.$tag,'previewFingerprint'=>$preview['previewFingerprint']];
$stale=$apply;$stale['previewFingerprint']=str_repeat('0',64);
rejected(fn()=>DistanceChange::apply($uid,$a,(int)$ds['id'],$stale),'DISTANCE_PREVIEW_STALE');
$p->prepare('UPDATE payments SET amount=amount+1 WHERE id=?')->execute([$payment]);
rejected(fn()=>DistanceChange::apply($uid,$a,(int)$ds['id'],$apply),'DISTANCE_PREVIEW_STALE');
$p->prepare('UPDATE payments SET amount=amount-1 WHERE id=?')->execute([$payment]);
$saved=DistanceChange::apply($uid,$a,(int)$ds['id'],$apply);
check($saved['changeId']>0&&!$saved['alreadyApplied'],'Approved distance correction persisted');
check($readDocuments()===$before,'Distance correction preserves original contract invoice and payment exactly');
$updated=D::get($uid,$a,'students',(int)$ds['id']);
check((int)$updated['tariff_distance_km']===3&&(int)$updated['monthly_fee']===$preview['rates']['newParent'],'Due distance and parent rate applied atomically');
check((int)$updated['driver_base_monthly']===$preview['rates']['newDriver'],'Due driver basis applied independently of tuition');
$repeat=DistanceChange::apply($uid,$a,(int)$ds['id'],$apply);
check($repeat['alreadyApplied']&&$repeat['changeId']===$saved['changeId'],'Duplicate retry returns original correction');
$conflict=$apply;$conflict['distanceKm']=4;
rejected(fn()=>DistanceChange::apply($uid,$a,(int)$ds['id'],$conflict),'DISTANCE_REQUEST_CONFLICT');
rejected(fn()=>DistanceChange::preview($uid,$a,(int)$ds['id'],['distanceKm'=>4,'effectiveDate'=>'2026-11-24','reason'=>'تاریخ متداخل آزمایشی']),'DISTANCE_RATE_OVERLAP');
$history=DistanceChange::history($uid,$a,(int)$ds['id']);
check(count($history)===1&&$history[0]['decision']['input']['reason']===$input['reason'],'Distance history retains reason and decision');
$printed=\ServiceYar\Domain\ContractDocuments::printable($uid,$a,(int)$dc['id']);
check(str_contains($printed['html'],'اصلاح مسافت دانش‌آموز'),'Printable contract includes distance appendix');
rejected(fn()=>DistanceChange::preview($tariffTestUser,$feeAgency,(int)$ds['id'],$input),'FORBIDDEN');
$futureDate='2027-01-15';
if((new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')<$futureDate){
    $future=['distanceKm'=>4,'effectiveDate'=>$futureDate,'reason'=>'اصلاح مسافت آینده آزمایشی'];
    $fp=DistanceChange::preview($uid,$a,(int)$ds['id'],$future);
    $fr=DistanceChange::apply($uid,$a,(int)$ds['id'],$future+['confirmed'=>true,'requestKey'=>'distance-future-'.$tag,'previewFingerprint'=>$fp['previewFingerprint']]);
    check($fr['changeId']>$saved['changeId'],'Future correction records its own boundary');
    $current=D::get($uid,$a,'students',(int)$ds['id']);
    check((int)$current['tariff_distance_km']===3&&(int)$current['monthly_fee']===$preview['rates']['newParent'],'Future correction cannot change current distance or rates');
    $futureHistory=DistanceChange::history($uid,$a,(int)$ds['id']);
    check((int)$futureHistory[0]['pending_rates']===2,'Future parent and driver rates stay pending');
    // Chained future corrections use the preceding approved distance and rate.
    $chain=DistanceChange::preview($uid,$a,(int)$ds['id'],['distanceKm'=>5,'effectiveDate'=>'2027-01-20','reason'=>'دومین تغییر آینده آزمایشی']);
    check($chain['oldDistanceKm']===4&&$chain['rates']['oldParent']===$fp['rates']['newParent'],'Future chain uses approved predecessor');
    check($readDocuments()===$before,'Future corrections keep all source financial documents unchanged');
}

 // Independent savepoint: an unapplied correction from a closed membership
 // must not be activated merely because the same student returned to the
 // same service/driver and the cached rate happens to match its old value.
 $now=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
 if($now>='2026-11-27'){
     $p->exec('SAVEPOINT historical_distance_reactivation');
     try{
         $p->prepare('UPDATE service_assignment_effective_dates SET effective_to=? WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL')
             ->execute(['2026-11-26',$a,$sv['id'],$ds['id']]);
         insertFixture('service_assignment_effective_dates',['agency_id'=>$a,'service_id'=>$sv['id'],'student_id'=>$ds['id'],
             'effective_from'=>'2026-11-27','effective_to'=>null,'recorded_by'=>$uid,'reason'=>'عضویت مجدد مستقل آزمایشی']);
         $p->prepare('UPDATE vehicle_class_rate_periods SET applied_at=NULL WHERE agency_id=? AND change_id=?')
             ->execute([$a,$saved['changeId']]);
         $p->prepare('UPDATE students SET monthly_fee=?,driver_base_monthly=?,tariff_distance_km=? WHERE agency_id=? AND id=?')
             ->execute([$preview['rates']['oldParent'],$preview['rates']['oldDriver'],5,$a,$ds['id']]);
         \ServiceYar\Domain\VehicleClassRateApplication::applyDue($a);
         $q=$p->prepare('SELECT COUNT(*) FROM vehicle_class_rate_periods WHERE agency_id=? AND change_id=? AND applied_at IS NULL');
         $q->execute([$a,$saved['changeId']]);
         check((int)$q->fetchColumn()===2,'Closed membership rates cannot activate against an independent rejoining');
         $q=$p->prepare('SELECT monthly_fee,driver_base_monthly,tariff_distance_km FROM students WHERE agency_id=? AND id=?');
         $q->execute([$a,$ds['id']]);$rejoined=$q->fetch(PDO::FETCH_ASSOC);
         check((int)$rejoined['monthly_fee']===$preview['rates']['oldParent']&&
             (int)$rejoined['driver_base_monthly']===$preview['rates']['oldDriver']&&
             (int)$rejoined['tariff_distance_km']===5,'Rejoining cache is preserved despite an old pending rate');
         check($readDocuments()===$before,'Historical activation guard preserves the original documents');
     }finally{
         $p->exec('ROLLBACK TO SAVEPOINT historical_distance_reactivation');
         $p->exec('RELEASE SAVEPOINT historical_distance_reactivation');
     }
 }


// Closed-source historical distance 6 -> 7, with separate destination service.
// Explicit synthetic documentary rates; expected adjustment is independently
// 3,000,000 * 15/30 = 1,500,000 IRR, not the remaining contract term.
$historicStudent=D::save($uid,$a,'students',['schoolId'=>$distanceSchool['id'],'firstName'=>'آزمون','lastName'=>'مسافت تاریخی',
    'mobile'=>'09000000001','academicYear'=>'1405-1406','tariffDistanceKm'=>6,'tariffVehicleClass'=>1,'feeSource'=>'taxi']);
$hsid=(int)$historicStudent['id'];
$hs=D::save($uid,$a,'services',['title'=>'مبدأ مسافت تاریخی','schoolId'=>$distanceSchool['id'],'capacity'=>4,'driverId'=>$dd['id'],'status'=>'active','feeSource'=>'taxi']);
$ht=D::save($uid,$a,'services',['title'=>'مقصد مسافت تاریخی','schoolId'=>$distanceSchool['id'],'capacity'=>4,'driverId'=>$dd['id'],'status'=>'active','feeSource'=>'taxi']);
D::assignStudent($uid,$a,(int)$hs['id'],$hsid,null,null,'2026-09-23','شروع واقعی خدمت در مهر');
$hc=D::save($uid,$a,'contracts',['title'=>'قرارداد تاریخی','partyType'=>'student','partyId'=>$hsid,
    'startDate'=>'2026-09-23','endDate'=>'2027-06-22','amount'=>90000000,'status'=>'active']);
$hi=insertFixture('invoices',['agency_id'=>$a,'party_type'=>'student','party_id'=>$hsid,'title'=>'فاکتور تاریخی','amount'=>90000000,'status'=>'partial','issue_date'=>'2026-09-23','due_date'=>'2027-06-22']);
insertFixture('student_contract_invoices',['agency_id'=>$a,'student_id'=>$hsid,'academic_year'=>'1405-1406','contract_id'=>$hc['id'],'invoice_id'=>$hi]);
$hp=insertFixture('payments',['agency_id'=>$a,'invoice_id'=>$hi,'amount'=>1000000,'payment_date'=>'2026-10-01']);
$transfer=['type'=>'transfer','serviceId'=>(int)$hs['id'],'studentId'=>$hsid,'targetServiceId'=>(int)$ht['id'],
    'from'=>'2026-11-06','targetStart'=>'2026-11-07','cause'=>'parent_request','reason'=>'انتقال مستند آزمایشی'];
$tp=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$transfer);
\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$transfer+['confirmed'=>true,'previewFingerprint'=>$tp['previewFingerprint'],'requestKey'=>hash('sha256','distance-transfer-'.$tag)]);

 // A closed transfer cannot reuse the destination cache. Only independently
 // documented, scoped and complete archived rates are eligible for payroll.
 $archiveClass=\ServiceYar\Domain\HistoricalAssignmentTariffArchive::class;
 $sourceId=(int)$hs['id'];$sourceDriver=(int)$dd['id'];
 check($archiveClass::payrollBasis($p,$a,$hsid,$sourceId,$sourceDriver,'2026-09-23','2026-10-23','2026-11-06')===null,
     'Observed transfer cache is not approved historical payroll rate evidence');
 $p->exec('SAVEPOINT transfer_payroll_archive_fixture');
 try{
     $archive=$archiveClass::record($uid,$a,$hsid,[
         'effectiveFrom'=>'2026-10-23','effectiveTo'=>'2026-11-06',
         'oldDistanceKm'=>6,'vehicleClass'=>1,'feeSource'=>'taxi',
         'reference'=>'Independent synthetic transfer payroll rate document',
         'rates'=>[['distanceKm'=>6,'parentMonthly'=>9000000,'driverMonthly'=>6000000],
             ['distanceKm'=>7,'parentMonthly'=>12000000,'driverMonthly'=>8000000]],
         'confirmed'=>true
     ]);
     $archived=$archiveClass::payrollBasis($p,$a,$hsid,$sourceId,$sourceDriver,'2026-09-23','2026-10-23','2026-11-06');
     check($archived===['driverMonthly'=>6000000,'feeSource'=>'taxi','distanceKm'=>6,'vehicleClass'=>1,'archiveId'=>$archive['archiveId']],
         'Historical payroll reads independent original source tariff and withholding basis');
     check(\ServiceYar\Domain\EffectiveDatedFinancialTimeline::prorate($archived['driverMonthly'],15,30)===3000000,
         'Former service earns only fifteen documented days at original tariff');
     rejected(fn()=>$archiveClass::payrollBasis($p,$a,$hsid,$sourceId,$sourceDriver,'2026-09-23','2026-10-22','2026-11-06'),
         'HISTORICAL_TARIFF_ARCHIVE_CONFLICT');
     rejected(fn()=>$archiveClass::payrollBasis($p,$a,$hsid,$sourceId,$sourceDriver+1,'2026-09-23','2026-10-23','2026-11-06'),
         'HISTORICAL_TARIFF_ARCHIVE_CONFLICT');
     check($archiveClass::payrollBasis($p,$b,$hsid,$sourceId,$sourceDriver,'2026-09-23','2026-10-23','2026-11-06')===null,
         'Former service payroll archive is tenant scoped');
 }finally{
     $p->exec('ROLLBACK TO SAVEPOINT transfer_payroll_archive_fixture');
     $p->exec('RELEASE SAVEPOINT transfer_payroll_archive_fixture');
 }

$p->prepare('UPDATE services SET is_active=0 WHERE id=? AND agency_id=?')->execute([$hs['id'],$a]);
$q=$p->prepare('SELECT monthly_fee,driver_base_monthly,tariff_distance_km FROM students WHERE agency_id=? AND id=?');
$q->execute([$a,$hsid]);$targetCache=$q->fetch(PDO::FETCH_ASSOC);
$docSnapshot=function()use($p,$hc,$hi,$hp,$ht){return [
    $p->query('SELECT amount,rendered_html,snapshot_json FROM contracts WHERE id='.(int)$hc['id'])->fetch(PDO::FETCH_ASSOC),
    $p->query('SELECT amount,status FROM invoices WHERE id='.$hi)->fetch(PDO::FETCH_ASSOC),
    $p->query('SELECT amount,payment_date FROM payments WHERE id='.$hp)->fetch(PDO::FETCH_ASSOC),
    $p->query('SELECT monthly_fee,driver_id FROM services WHERE id='.(int)$ht['id'])->fetch(PDO::FETCH_ASSOC)];};
$sourceDocs=$docSnapshot();
$hInput=['distanceKm'=>7,'effectiveDate'=>'2026-10-23','reason'=>'اصلاح مسافت تاریخی از روی نرخ‌نامه آزمایشی'];
$oldFlag=$_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']??null;
try{
    $_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']='0';
    rejected(fn()=>DistanceChange::preview($uid,$a,$hsid,$hInput),'FINANCIAL_RECONSTRUCTION_DISABLED');
    $_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']='1';
    rejected(fn()=>DistanceChange::preview($uid,$a,$hsid,$hInput),'DISTANCE_HISTORICAL_RATE_EVIDENCE_REQUIRED');
    $hInput['historicalEvidence']=['oldDistanceKm'=>6,'vehicleClass'=>1,'oldParent'=>9000000,'newParent'=>12000000,
        'oldDriver'=>6000000,'newDriver'=>8000000,'feeSource'=>'taxi','reference'=>'نرخ‌نامه مصنوعی مستقل شماره ۱'];
    $hPreview=DistanceChange::preview($uid,$a,$hsid,$hInput);
    check($hPreview['historical']===true&&$hPreview['historicalEnd']==='2026-11-06'
        &&$hPreview['remainingDays']===15&&$hPreview['adjustmentIrr']===1500000,'Historical six-to-seven correction is bounded to former service');
    $hApply=$hInput+['confirmed'=>true,'previewFingerprint'=>$hPreview['previewFingerprint'],'requestKey'=>'history-distance-'.$tag];
    rejected(fn()=>DistanceChange::apply($uid,$a,$hsid,array_replace($hApply,['previewFingerprint'=>str_repeat('0',64)])),'DISTANCE_PREVIEW_STALE');
    check($docSnapshot()===$sourceDocs,'Historical preview and stale apply preserve documents');
    $hSaved=DistanceChange::apply($uid,$a,$hsid,$hApply);
    check($hSaved['historical']&&$hSaved['runId']>0&&$hSaved['payrollReconciliationRequired'],'Historical correction posts reconstruction, not settled payroll');
    check(DistanceChange::apply($uid,$a,$hsid,$hApply)['alreadyApplied'],'Historical request retry returns existing correction');
    $q->execute([$a,$hsid]);check($q->fetch(PDO::FETCH_ASSOC)===$targetCache,'Destination student cache unchanged');
    check($docSnapshot()===$sourceDocs,'Original contract invoice payment and destination service immutable');
    $rq=$p->prepare('SELECT SUM(amount_irr) FROM financial_reconstruction_student_debt_adjustments WHERE agency_id=? AND run_id=?');
    $rq->execute([$a,$hSaved['runId']]);check((int)$rq->fetchColumn()===1500000,'Exactly one historical debt adjustment');
    $rq=$p->prepare('SELECT SUM(amount_irr) FROM financial_reconstruction_invoice_adjustments WHERE agency_id=? AND run_id=?');
    $rq->execute([$a,$hSaved['runId']]);check((int)$rq->fetchColumn()===1500000,'Matching invoice adjustment, not an additional debt');
    $rq=$p->prepare('SELECT COUNT(*) FROM vehicle_class_debt_adjustments WHERE agency_id=? AND change_id=?');
    $rq->execute([$a,$hSaved['changeId']]);check((int)$rq->fetchColumn()===0,'No duplicate legacy debt posting');
    $historicalRows=DistanceChange::history($uid,$a,$hsid);
    check(count($historicalRows)===1&&(int)$historicalRows[0]['adjustment_irr']===1500000,'History shows reconstruction adjustment');
    $printed=\ServiceYar\Domain\ContractDocuments::printable($uid,$a,(int)$hc['id']);
    check(str_contains($printed['html'],'اصلاح مسافت تاریخی'),'Printed contract includes bounded correction');
    rejected(fn()=>DistanceChange::preview($uid,$b,$hsid,$hInput),'STUDENT_NOT_FOUND');
}finally{
    if($oldFlag===null)unset($_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']);else $_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']=$oldFlag;
}
