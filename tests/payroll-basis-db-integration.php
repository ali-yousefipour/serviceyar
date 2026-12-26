<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';

use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\OperationsService;
use ServiceYar\Support\Uuid;

// Read/write only a disposable CI test database; roll back all fixtures.
if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'
    ||!str_starts_with((string)config('DB_DATABASE'),'serviceyar_test')){
    throw new RuntimeException('Payroll integration requires explicit disposable test database');
}
$p=Connection::get();
$user=(int)$p->query("SELECT id FROM users WHERE username='preview'")->fetchColumn();
$agencyStmt=$p->prepare('SELECT agency_id FROM agency_users WHERE user_id=? LIMIT 1');
$agencyStmt->execute([$user]);$agency=(int)$agencyStmt->fetchColumn();
if(!$user||!$agency)throw new RuntimeException('Missing CI preview user/agency seed');
$q=$p->prepare("SELECT id,driver_id,school_id FROM services WHERE agency_id=? AND driver_id IS NOT NULL AND status='active' ORDER BY id LIMIT 1");
$q->execute([$agency]);$service=$q->fetch(PDO::FETCH_ASSOC);
$q=$p->prepare('SELECT st.id FROM students st WHERE st.agency_id=? AND st.is_active=1
    AND NOT EXISTS(SELECT 1 FROM service_students ss WHERE ss.student_id=st.id)
    ORDER BY st.id LIMIT 1');
$q->execute([$agency]);$student=(int)$q->fetchColumn();
if(!$service||!$student)throw new RuntimeException('Missing CI service/student seed');

$from='2026-11-22';$to='2026-12-21';$driver=(int)$service['driver_id'];
$filter=['from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'];
function requireInvariant(bool $ok,string $message): void {
    if(!$ok)throw new RuntimeException($message);
}
function expectPayrollConflict(int $user,int $agency,array $filter,string $reason,int $student): array {
    try{
        OperationsService::payroll($user,$agency,$filter);
    }catch(AuthException $e){
        requireInvariant($e->status===409&&$e->codeName==='DRIVER_BASE_MONTHLY_REQUIRED','Expected financial basis HTTP 409');
        $items=$e->context['conflicts']??[];
        requireInvariant(is_array($items)&&count($items)>0,'Missing structured conflicts');
        foreach($items as $item){
            if(($item['reasonCode']??'')===$reason&&(int)($item['studentId']??0)===$student)
                return $e->context;
        }
        throw new RuntimeException('Missing expected conflict '.$reason.' for student '.$student);
    }
    throw new RuntimeException('Invalid payroll estimate was silently allowed');
}

$p->beginTransaction();
try{
    // New vehicle-class preflight requires an explicit valid class before the
    // separate test for a missing driver remuneration basis.
    $vehicleStmt=$p->prepare('SELECT vehicle_id FROM drivers WHERE id=? AND agency_id=?');
    $vehicleStmt->execute([$driver,$agency]);$fixtureVehicle=(int)$vehicleStmt->fetchColumn();
    if($fixtureVehicle>0){
        $p->prepare('UPDATE vehicles SET tariff_vehicle_class=1,is_active=1 WHERE id=? AND agency_id=?')
            ->execute([$fixtureVehicle,$agency]);
    }
    $p->prepare('UPDATE services SET created_at=? WHERE id=? AND agency_id=?')->execute(['2026-10-01 08:00:00',$service['id'],$agency]);
    $p->prepare('UPDATE students SET created_at=?,driver_base_monthly=NULL WHERE id=? AND agency_id=?')->execute(['2026-10-01 08:00:00',$student,$agency]);
    $p->prepare('INSERT IGNORE INTO service_students(service_id,student_id) VALUES(?,?)')->execute([$service['id'],$student]);
    $sourceLookup=$p->prepare('SELECT fee_source FROM services WHERE id=? AND agency_id=?');
    $sourceLookup->execute([$service['id'],$agency]);
    $expectedRateConflict=$sourceLookup->fetchColumn()==='taxi'?'VEHICLE_RATE_MISSING':'DRIVER_BASE_MONTHLY_REQUIRED';
    $context=expectPayrollConflict($user,$agency,$filter,$expectedRateConflict,$student);
    requireInvariant((int)$context['summary']['blocking']>=1,'Blocking conflict count missing');
    // The correction wizard must resolve current authoritative payroll
    // conflicts without changing financial records or guessing a tariff.
    $plan=\ServiceYar\Domain\PayrollDiscrepancyWizard::plan($user,$agency,[
        'serviceId'=>(int)$service['id'],'driverId'=>$driver,'reasonCode'=>$expectedRateConflict,
        'from'=>$from,'to'=>$to]);
    requireInvariant(($plan['resolved']??true)===false &&
        ($plan['group']['reasonCode']??null)===$expectedRateConflict &&
        ($plan['action']??null)==='review_rate','Rate conflict wizard did not resolve group');

    $p->exec('SAVEPOINT driver_basis_fixture');
    $p->prepare("UPDATE services SET fee_source='agreed' WHERE id=? AND agency_id=?")->execute([$service['id'],$agency]);
    $p->prepare("UPDATE students SET fee_source='agreed',monthly_fee=1200000 WHERE id=? AND agency_id=?")->execute([$student,$agency]);
    // Cross-category rehearsal and commit use the same specialized writers,
    // with a missing basis for one student and late-start evidence for another.
    $p->exec('SAVEPOINT mixed_fixture');
    $q=$p->prepare('SELECT st.id FROM students st WHERE st.agency_id=? AND st.id<>? AND st.is_active=1
        AND NOT EXISTS(SELECT 1 FROM service_students ss WHERE ss.student_id=st.id) ORDER BY st.id LIMIT 1');
    $q->execute([$agency,$student]);$mixedStudent=(int)$q->fetchColumn();
    requireInvariant($mixedStudent>0,'Missing mixed remediation student fixture');
    $p->prepare('UPDATE students SET created_at=?,driver_base_monthly=? WHERE id=? AND agency_id=?')
        ->execute(['2026-11-25 08:00:00',1000000,$mixedStudent,$agency]);
    $p->prepare('INSERT INTO service_students(service_id,student_id) VALUES(?,?)')->execute([$service['id'],$mixedStudent]);
    $mixedBase=['serviceId'=>(int)$service['id'],'driverId'=>$driver,'from'=>$from,'to'=>$to];
    $mixedItems=[
        $mixedBase+['studentId'=>$student,'reasonCode'=>'DRIVER_BASE_MONTHLY_REQUIRED','monthlyIrr'=>1000000,'startReason'=>'Independent agreement'],
        $mixedBase+['studentId'=>$mixedStudent,'reasonCode'=>'HISTORICAL_SERVICE_DAYS_UNVERIFIED','actualServiceStart'=>'2026-11-25','startReason'=>'School attendance evidence']
    ];
    // A conflict for another driver must not suppress a complete estimate
    // for the selected driver; the global payroll still remains blocked.
    $p->exec('SAVEPOINT mixed_independent');
    $p->prepare("INSERT INTO drivers(uuid,agency_id,first_name,last_name,status,is_active)
        VALUES(?,?,?,?,'active',1)")->execute([Uuid::v4(),$agency,'Independent','Fixture']);
    $independentDriver=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO services(uuid,agency_id,title,school_id,driver_id,capacity,status,is_active,created_at)
        VALUES(?,?,?,?,?,1,'active',1,'2026-10-01 08:00:00')")
        ->execute([Uuid::v4(),$agency,'Independent fixture',$service['school_id'],$independentDriver]);
    $independentService=(int)$p->lastInsertId();
    $p->prepare('DELETE FROM service_students WHERE service_id=? AND student_id=?')->execute([$service['id'],$mixedStudent]);
    $p->prepare('INSERT INTO service_students(service_id,student_id) VALUES(?,?)')->execute([$independentService,$mixedStudent]);
    $independent=\ServiceYar\Domain\PayrollMixedRemediation::preview($user,$agency,['items'=>[$mixedItems[0]]]);
    requireInvariant(!$independent['health']['ready']&&$independent['financialImpactVerified']&&
        $independent['driverEstimates'][0]['verified']&&
        (int)$independent['driverEstimates'][0]['grossRials']===1000000&&
        !$independent['driverEstimates'][0]['before']['verified']&&
        !isset($independent['driverEstimates'][0]['before']['netRials']),
        'Unrelated conflict must not suppress independent verified totals or invent before amounts');
    $p->exec('ROLLBACK TO SAVEPOINT mixed_independent');$p->exec('RELEASE SAVEPOINT mixed_independent');

    $blocked=\ServiceYar\Domain\PayrollMixedRemediation::preview($user,$agency,['items'=>[$mixedItems[0]]]);
    requireInvariant(!$blocked['financialImpactVerified']&&!$blocked['driverEstimates'][0]['verified']&&
        !isset($blocked['driverEstimates'][0]['grossRials']),
        'Same-driver remaining conflict must hide partial totals');
    $mixed=\ServiceYar\Domain\PayrollMixedRemediation::preview($user,$agency,['items'=>$mixedItems]);
    requireInvariant($mixed['financialImpactVerified']&&count($mixed['items'])===2&&
        (int)$mixed['driverEstimates'][0]['grossRials']===1900000,'Combined preview must equal the engine result');
    expectPayrollConflict($user,$agency,$filter,'DRIVER_BASE_MONTHLY_REQUIRED',$student);
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$mixedStudent);
    $mixedApply=['items'=>$mixedItems,'confirmed'=>true,'batchPreviewVersion'=>$mixed['batchPreviewVersion']];
    $changed=$mixedApply;$changed['items'][1]['startReason']='Altered documentary evidence';
    try{\ServiceYar\Domain\PayrollMixedRemediation::apply($user,$agency,$changed);throw new RuntimeException('Mixed tampering accepted');}
    catch(AuthException $e){requireInvariant($e->codeName==='STALE_PAYROLL_REMEDIATION','Mixed tampering must be rejected');}
    expectPayrollConflict($user,$agency,$filter,'DRIVER_BASE_MONTHLY_REQUIRED',$student);
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$mixedStudent);
    $mixedResult=\ServiceYar\Domain\PayrollMixedRemediation::apply($user,$agency,$mixedApply);
    requireInvariant($mixedResult['updated']&&$mixedResult['health']['ready'],'Mixed apply failed');
    $mixedRows=OperationsService::payroll($user,$agency,$filter);
    $mixedGross=array_column($mixedRows['items'],'gross_earned','id');
    requireInvariant((int)$mixedGross[$driver]===1900000,'Mixed actual payroll differs from preview');
    try{\ServiceYar\Domain\PayrollMixedRemediation::apply($user,$agency,$mixedApply);throw new RuntimeException('Mixed replay accepted');}
    catch(AuthException $e){requireInvariant($e->codeName==='EXPIRED_PAYROLL_REMEDIATION','Mixed replay must be rejected');}
    $p->exec('ROLLBACK TO SAVEPOINT mixed_fixture');$p->exec('RELEASE SAVEPOINT mixed_fixture');

    $basisRequest=['serviceId'=>(int)$service['id'],'studentId'=>$student,'driverId'=>$driver,
        'reasonCode'=>'DRIVER_BASE_MONTHLY_REQUIRED','from'=>$from,'to'=>$to,
        'monthlyIrr'=>1000000,'startReason'=>'Documented independent driver remuneration'];
    $basisPreview=\ServiceYar\Domain\PayrollDriverBasisCorrection::preview($user,$agency,$basisRequest);
    requireInvariant($basisPreview['financialImpactVerified']&&(int)$basisPreview['driverPeriodEstimate']['grossRials']===1000000,
        'Independent driver basis preview must use payroll engine');
    expectPayrollConflict($user,$agency,$filter,'DRIVER_BASE_MONTHLY_REQUIRED',$student);
    $basisApply=$basisRequest+['confirmed'=>true,'previewVersion'=>$basisPreview['previewVersion']];
    $rejectBasis=static function(array $request,string $code)use($user,$agency):void{
        try{\ServiceYar\Domain\PayrollDriverBasisCorrection::apply($user,$agency,$request);throw new RuntimeException('Unexpected driver basis application');}
        catch(AuthException $e){requireInvariant($e->status===409&&$e->codeName===$code,'Wrong basis receipt rejection: '.$e->codeName);}
    };
    $rejectBasis(array_replace($basisApply,['monthlyIrr'=>1100000]),'STALE_PAYROLL_REMEDIATION');
    $basisResult=\ServiceYar\Domain\PayrollDriverBasisCorrection::apply($user,$agency,$basisApply);
    requireInvariant($basisResult['updated']&&$basisResult['serviceCacheRefreshed'],'Basis correction and service cache update failed');
    $basisCheck=$p->prepare('SELECT monthly_fee,driver_base_monthly FROM students WHERE id=? AND agency_id=?');
    $basisCheck->execute([$student,$agency]);$basisRow=$basisCheck->fetch(PDO::FETCH_ASSOC);
    requireInvariant((int)$basisRow['monthly_fee']===1200000&&(int)$basisRow['driver_base_monthly']===1000000,'Driver basis correction changed parent tuition');
    $rejectBasis($basisApply,'EXPIRED_PAYROLL_REMEDIATION');
    $p->exec('ROLLBACK TO SAVEPOINT driver_basis_fixture');
    $p->exec('RELEASE SAVEPOINT driver_basis_fixture');

    $p->prepare('UPDATE students SET driver_base_monthly=? WHERE id=? AND agency_id=?')->execute([1000000,$student,$agency]);
    // Same independent driver base, two explicit fee sources: the official
    // tariff and agreed service bases both use company policy.
    $p->exec('SAVEPOINT source_deduction_fixture');
    $p->prepare("UPDATE students SET fee_source='taxi' WHERE id=? AND agency_id=?")->execute([$student,$agency]);
    $taxiPayroll=OperationsService::payroll($user,$agency,$filter);
    $taxiRow=array_column($taxiPayroll['items'],null,'id')[$driver];
    $expectedTaxi=['net_earned'=>1000000,'total_deductions'=>0];
    requireInvariant((int)$taxiRow['gross_earned']===1000000&&(int)$taxiRow['net_earned']===(int)$expectedTaxi['net_earned']
        &&(int)$taxiRow['total_deductions']===(int)$expectedTaxi['total_deductions'],'Taxi service entitlement is not deducted again');
    $p->prepare("UPDATE students SET fee_source='agreed' WHERE id=? AND agency_id=?")->execute([$student,$agency]);
    $agreedPayroll=OperationsService::payroll($user,$agency,$filter);
    $agreedRow=array_column($agreedPayroll['items'],null,'id')[$driver];
    $expected=OperationsService::driverDeductions(1000000,$agency);
    requireInvariant((int)$agreedRow['net_earned']===(int)$expected['net_earned'],'Agreed gross applies current policy once');
    $estimateFilter=['dateFrom'=>$from,'dateTo'=>$to,'driverId'=>(string)$driver];
    $estimateReport=\ServiceYar\Reports\ReportEngine::preview($user,$agency,'driver-payroll-estimate',$estimateFilter);
    $estimateLine=$estimateReport['items'][0]??null;
    requireInvariant($estimateLine!==null&&$estimateReport['pagination']['total']===1&&(int)$estimateLine['gross']===(int)$agreedRow['gross_earned']
        &&(int)$estimateLine['net_earned']===(int)$agreedRow['net_earned']&&(int)$estimateLine['total_deductions']===(int)$agreedRow['total_deductions']
        &&$estimateLine['calculation_state']==='estimate'&&$estimateReport['totals']===[],'Live estimate report must use the exact same main engine result');
    $estimateCapture=\ServiceYar\Reports\ReportEngine::capture($user,$agency,'driver-payroll-estimate',$estimateFilter,$estimateReport['summaryVersion']);
    $estimateStaged=\ServiceYar\Reports\ReportEngine::stageExport($user,$agency,'driver-payroll-estimate',$estimateFilter+['format'=>'csv','summaryVersion'=>$estimateReport['summaryVersion']]);
    require_once __DIR__.'/report-acceptance-assertions.php';
    $estimatePlan=\ServiceYar\Reports\ReportEngine::plan($user,$agency,'driver-payroll-estimate',$estimateFilter);
    acceptanceCsv($estimateStaged['file'],$estimateReport['columns'],$estimatePlan['money'],acceptanceRows(\ServiceYar\Reports\ReportEngine::rows(\ServiceYar\Database\Connection::get(),$estimatePlan),$estimateReport,'driver-payroll-estimate'),$estimateReport['pagination']['total'],'driver-payroll-estimate');
    file_put_contents('/tmp/serviceyar-report-estimate-evidence.json',json_encode(['driver-payroll-estimate'=>['preview'=>true,'max_rows'=>$estimateReport['pagination']['total'],'filtered'=>true,'csv_content'=>true,'page_content'=>true,'export_rows'=>$estimateReport['pagination']['total']]],JSON_THROW_ON_ERROR));
    requireInvariant($estimateCapture['items']===$estimateReport['items'],'Estimate report preview and export capture must agree');
    $estimateFile=\ServiceYar\Reports\ReportOutput::build('xlsx',$estimateCapture['columns'],$estimateCapture['items'],1,$estimateCapture['money'],[]);
    requireInvariant(is_file($estimateFile)&&filesize($estimateFile)>0,'Main engine estimate XLSX');@unlink($estimateFile);
    echo "Main engine estimate report and exact XLSX capture: OK\n";
    $p->exec('ROLLBACK TO SAVEPOINT source_deduction_fixture');$p->exec('RELEASE SAVEPOINT source_deduction_fixture');
    $good=OperationsService::payroll($user,$agency,$filter);
    $row=array_values(array_filter($good['items'],static fn($r)=>(int)$r['id']===$driver))[0]??null;
    requireInvariant($row!==null&&(int)$row['gross_earned']>=1000000,'Valid driver remuneration not calculated');

    // A documented early service end is distinct from the contract end,
    // preserves all completed days and must not earn the remaining month.
    $p->exec('SAVEPOINT actual_service_end_fixture');
    $baselineGross=(int)$row['gross_earned'];
    $p->prepare('DELETE FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=?')
      ->execute([$agency,$service['id'],$student]);
    $p->prepare('INSERT INTO service_assignment_effective_dates
      (agency_id,service_id,student_id,effective_from,effective_to,recorded_by,reason)
      VALUES(?,?,?,?,?,?,?)')->execute([$agency,$service['id'],$student,'2026-11-22','2026-12-01',$user,'CI documented early end']);
    $ended=OperationsService::payroll($user,$agency,$filter);
    $endedRow=array_column($ended['items'],null,'id')[$driver]??null;
    $endedGross=(int)($endedRow['gross_earned']??-1);
    requireInvariant($endedGross===$baselineGross-1000000+333333,
      'Documented ten service days must replace full-month entitlement, once');
    $members=\ServiceYar\Domain\DomainService::serviceStudents($user,$agency,(int)$service['id']);
    $member=array_values(array_filter($members,static fn($r)=>(int)$r['id']===$student))[0]??null;
    requireInvariant(($member['actual_service_end']??null)==='2026-12-01',
      'Actual end date must be visible separately from any contract end');
    $p->exec('ROLLBACK TO SAVEPOINT actual_service_end_fixture');
    $p->exec('RELEASE SAVEPOINT actual_service_end_fixture');

    // Historical estimates must retain a student's dated service even after
    // the student record is deactivated. Current roster visibility is not the
    // source of truth for a completed payroll period.
    $p->exec('SAVEPOINT inactive_historical_student_fixture');
    try{
        $p->prepare('INSERT IGNORE INTO service_students(service_id,student_id,pickup_address,pickup_order) VALUES(?,?,?,?)')
          ->execute([(int)$service['id'],$student,'CI historical payroll fixture',1]);
        $p->prepare('DELETE FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=?')
          ->execute([$agency,$service['id'],$student]);
        $p->prepare('INSERT INTO service_assignment_effective_dates
          (agency_id,service_id,student_id,effective_from,effective_to,recorded_by,reason)
          VALUES(?,?,?,?,?,?,?)')->execute([$agency,$service['id'],$student,$from,$to,$user,'CI historical service before student deactivation']);
        $activePayroll=OperationsService::authorizedBasisReviewRows($user,$agency,$from,$to);
        $activeDriver=array_column($activePayroll['items'],null,'id')[$driver]??null;
        $p->prepare('UPDATE students SET is_active=0 WHERE id=? AND agency_id=?')->execute([$student,$agency]);
        $inactivePayroll=OperationsService::authorizedBasisReviewRows($user,$agency,$from,$to);
        $inactiveDriver=array_column($inactivePayroll['items'],null,'id')[$driver]??null;
        $inactiveMember=null;
        foreach($inactiveDriver['service_details']??[] as $detail)
            if((int)$detail['serviceId']===(int)$service['id'])
                foreach($detail['members']??[] as $memberRow)
                    if((int)$memberRow['id']===$student)$inactiveMember=$memberRow;
        requireInvariant($activeDriver!==null,'Active historical payroll fixture must produce its driver row');
        requireInvariant($inactiveDriver!==null,'Inactive historical payroll fixture must keep its driver row');
        $inactiveStudentConflicts=array_values(array_filter($inactivePayroll['conflicts']??[],
            static fn(array $conflict):bool=>(int)($conflict['studentId']??0)===$student));
        requireInvariant($inactiveMember!==null,'Deactivated student must remain in a dated historical payroll estimate; blocking causes: '
            .implode(',',array_column($inactiveStudentConflicts,'reasonCode')));
        requireInvariant((int)$inactiveMember['activeDays']===30,
            'Deactivated student must keep the documented 30 service days');
        requireInvariant((int)$inactiveDriver['gross_earned']===(int)$activeDriver['gross_earned'],
            'Deactivating a student later must not erase completed service pay');
    }finally{
        $p->exec('ROLLBACK TO SAVEPOINT inactive_historical_student_fixture');
        $p->exec('RELEASE SAVEPOINT inactive_historical_student_fixture');
    }

    // Aban 1-3 followed by a documented restart on Aban 4 is continuous
    // membership. Payroll must not block the new service period as ambiguous.
    $p->exec('SAVEPOINT adjacent_service_resume_fixture');
    $p->prepare('DELETE FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=?')
      ->execute([$agency,$service['id'],$student]);
    $assignmentInsert=$p->prepare('INSERT INTO service_assignment_effective_dates
      (agency_id,service_id,student_id,effective_from,effective_to,recorded_by,reason) VALUES(?,?,?,?,?,?,?)');
    $assignmentInsert->execute([$agency,$service['id'],$student,'2026-09-23','2026-10-25',$user,'CI service through Aban 3']);
    // Exercise the same registration entry point used by the app so the
    // assignment and its in-transaction payroll reconciliation stay covered.
    OperationsService::assign($user,$agency,(int)$service['id'],$student,null,null,
        '2026-10-26','CI service resumes Aban 4');
    $resumedRows=OperationsService::authorizedBasisReviewRows($user,$agency,'2026-10-23','2026-11-21');
    $resumedDriver=array_column($resumedRows['items'],null,'id')[$driver]??null;
    $resumedServiceRow=null;
    foreach($resumedDriver['service_details']??[] as $serviceRow)
        if((int)$serviceRow['serviceId']===(int)$service['id'])$resumedServiceRow=$serviceRow;
    $resumedMember=null;
    foreach($resumedServiceRow['members']??[] as $memberRow)
        if((int)$memberRow['id']===$student)$resumedMember=$memberRow;
    requireInvariant($resumedMember!==null&&(int)$resumedMember['activeDays']===30&&
        (int)$resumedMember['periodGross']===1000000,
        'Aban 4 restart after an inclusive Aban 3 end must retain the full-month entitlement');
    $abanFilter=['from'=>'2026-10-23','to'=>'2026-11-21','calculationMode'=>'assignment_estimate'];
    $p->prepare('UPDATE service_assignment_effective_dates SET effective_to=? WHERE agency_id=? AND service_id=? AND student_id=? AND effective_from=?')
      ->execute(['2026-10-24',$agency,$service['id'],$student,'2026-09-23']);
    expectPayrollConflict($user,$agency,$abanFilter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$student);
    $p->exec('ROLLBACK TO SAVEPOINT adjacent_service_resume_fixture');
    $p->exec('RELEASE SAVEPOINT adjacent_service_resume_fixture');

    // Reviewed transfer: preserve the old driver's last working day and
    // create a distinct, documented start for the replacement driver.
    $p->exec('SAVEPOINT dated_driver_change_fixture');
    $p->prepare('INSERT INTO drivers(uuid,agency_id,first_name,last_name,status,is_active)
        VALUES(?,?,?,?,?,1)')->execute([Uuid::v4(),$agency,'Dated','Replacement','active']);
    $replacement=(int)$p->lastInsertId();
    $replacementVehicle=\ServiceYar\Domain\DomainService::save($user,$agency,'vehicles',[
        'plate'=>'CI-HANDOVER-'.substr(Uuid::v4(),0,8),'capacity'=>5,'tariffVehicleClass'=>1]);
    $p->prepare('UPDATE drivers SET vehicle_id=? WHERE id=? AND agency_id=?')
        ->execute([$replacementVehicle['id'],$replacement,$agency]);
    $p->prepare('INSERT INTO driver_changes(agency_id,service_id,old_driver_id,new_driver_id,status,reason)
        VALUES(?,?,?,?,?,?)')->execute([$agency,$service['id'],$driver,$replacement,'pending','CI operator request']);
    $transfer=(int)$p->lastInsertId();
    \ServiceYar\Domain\PayrollAssignmentDates::record($p,$user,$agency,(int)$service['id'],$student,
        '2026-10-01','Documented old driver start');
    $decision=OperationsService::changeDriver($user,$agency,$transfer,'approved','2026-11-28','Documented gap and replacement','2026-11-24');
    requireInvariant($decision['status']==='approved'&&$decision['actualServiceStart']==='2026-11-28' && $decision['previousServiceEnd']==='2026-11-24',
        'Driver transfer must retain documentary effective date');
    $q=$p->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
        WHERE agency_id=? AND service_id=? AND student_id=? ORDER BY effective_from');
    $q->execute([$agency,$service['id'],$student]);$periods=$q->fetchAll(PDO::FETCH_ASSOC);
    requireInvariant(count($periods)===2 &&
        $periods[0]['effective_to']==='2026-11-24'&&
        $periods[1]['effective_from']==='2026-11-28'&&$periods[1]['effective_to']===null,
        'Driver replacement must split the two service periods without overlapping days');
    $history=\ServiceYar\Domain\ServiceDriverTransitions::history($p,$agency,(int)$service['id']);
    requireInvariant(count($history)===1 &&
        $history[0]['old_last_service_date']==='2026-11-24' &&
        $history[0]['new_first_service_date']==='2026-11-28',
        'Handover evidence must preserve three no-service days');
    $gapSegments=[
        ['from'=>'2026-11-22','to'=>'2026-11-24','driverId'=>$driver,'monthlyIrr'=>1000000],
        ['from'=>'2026-11-25','to'=>'2026-11-27','driverId'=>0,'monthlyIrr'=>0],
        ['from'=>'2026-11-28','to'=>'2026-12-21','driverId'=>$replacement,'monthlyIrr'=>1000000]
    ];
    $verified=\ServiceYar\Domain\PayrollHistoricalAssignments::normalize(
        $from,$to,'2026-11-28',[$driver,$replacement],$gapSegments,$replacement,$history);
    $signedRates=[['id'=>1,'rate_driver_id'=>$replacement,'effective_date'=>'2026-11-28',
        'old_monthly_irr'=>1000000,'new_monthly_irr'=>2000000]];
    $automatic=\ServiceYar\Domain\PayrollHistoricalAssignments::fromDatedRates(
        $from,$to,$replacement,[['id'=>$transfer,'old_driver_id'=>$driver,'new_driver_id'=>$replacement]],
        $history,$periods,$signedRates);
    requireInvariant($automatic!==null&&count($automatic)===3&&
        $automatic[0]['driverId']===$driver&&$automatic[0]['monthlyIrr']===1000000&&
        $automatic[1]['driverId']===0&&$automatic[2]['driverId']===$replacement&&
        $automatic[2]['monthlyIrr']===2000000,'Automatic dated handover must preserve old rate, gap and new rate');
    $amounts=\ServiceYar\Domain\PayrollHistoricalAssignments::amounts($automatic,30,[]);
    requireInvariant($amounts[$driver]['amount']===100000&&$amounts[$replacement]['amount']===1600000,
        'Automatic driver allocation must prorate each driver exactly once');
    // Explicit salary on a documented no-service day must be rejected.
    try{
        \ServiceYar\Domain\PayrollHistoricalAssignments::normalize(
            $from,$to,'2026-11-28',[$driver,$replacement],
            array_replace($gapSegments,[1=>['from'=>'2026-11-25','to'=>'2026-11-27','driverId'=>$driver,'monthlyIrr'=>1000000]]),
            $replacement,$history);
        throw new RuntimeException('Gap days attributed to former driver');
    }catch(AuthException $e){
        requireInvariant($e->codeName==='HISTORICAL_DRIVER_TIMELINE_MISMATCH',
            'Documented zero-service gap should reject driver remuneration');
    }
    $alloc=\ServiceYar\Domain\PayrollHistoricalAssignments::amounts($verified,30,[]);
    requireInvariant((int)$alloc[$driver]['amount']===100000 &&
        (int)$alloc[$replacement]['amount']===800000 &&
        count($alloc)===2,
        'Only actual driver days should be paid, with zero remuneration for gap days');
    try{
        \ServiceYar\Domain\PayrollHistoricalAssignments::normalize(
            $from,$to,'2026-11-28',[$driver,$replacement],
            array_replace($gapSegments,[1=>['from'=>'2026-11-25','to'=>'2026-11-27','driverId'=>$replacement,'monthlyIrr'=>1000000]]),
            $replacement);
        throw new RuntimeException('Replacement received salary before start date');
    }catch(AuthException $e){
        requireInvariant($e->codeName==='INVALID_HISTORICAL_ASSIGNMENT',
            'Replacement early service must be rejected');
    }
    $q=$p->prepare('SELECT driver_id FROM services WHERE id=? AND agency_id=?');
    $q->execute([$service['id'],$agency]);
    requireInvariant((int)$q->fetchColumn()===$replacement,'Replacement driver was not activated');
    $p->exec('ROLLBACK TO SAVEPOINT dated_driver_change_fixture');
    $p->exec('RELEASE SAVEPOINT dated_driver_change_fixture');

    $p->prepare('UPDATE drivers SET is_active=0 WHERE id=? AND agency_id=?')->execute([$driver,$agency]);
    expectPayrollConflict($user,$agency,$filter,'INVALID_DRIVER_ASSIGNMENT',$student);
    $p->prepare('UPDATE drivers SET is_active=1 WHERE id=? AND agency_id=?')->execute([$driver,$agency]);

    $sourceQuery=$p->prepare('SELECT fee_source FROM services WHERE id=? AND agency_id=?');
    $sourceQuery->execute([$service['id'],$agency]);
    if($sourceQuery->fetchColumn()==='taxi'){
        $vehicleQuery=$p->prepare('SELECT vehicle_id FROM drivers WHERE id=? AND agency_id=?');
        $vehicleQuery->execute([$driver,$agency]);$linkedVehicle=(int)$vehicleQuery->fetchColumn();
        $p->prepare('UPDATE vehicles SET is_active=0 WHERE id=? AND agency_id=?')->execute([$linkedVehicle,$agency]);
        expectPayrollConflict($user,$agency,$filter,'DRIVER_VEHICLE_INACTIVE',$student);
        $p->prepare('UPDATE vehicles SET is_active=1 WHERE id=? AND agency_id=?')->execute([$linkedVehicle,$agency]);
    }

    $p->prepare("INSERT INTO drivers(uuid,agency_id,first_name,last_name,status,is_active)
        VALUES(?,?,?,?,'active',1)")
      ->execute([Uuid::v4(),$agency,'راننده','جایگزین آزمایشی']);
    $alternate=(int)$p->lastInsertId();
    try{
        \ServiceYar\Domain\DomainService::save($user,$agency,'services',
            ['driverId'=>$alternate],(int)$service['id']);
        throw new RuntimeException('Direct service driver edit bypassed review workflow');
    }catch(AuthException $e){
        requireInvariant($e->codeName==='DRIVER_CHANGE_APPROVAL_REQUIRED',
            'Direct driver edit did not require historical approval');
    }

    $draft=\ServiceYar\Domain\PayrollDocuments::create($user,$agency,[
        'from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate',
        'confirmEstimate'=>true,'lines'=>[['driverId'=>$driver,'amount'=>800000]]
    ]);
    $docId=(int)$draft['id'];
    // Rehearse legacy zero deductions without mutating the real fixture.
    $p->exec('SAVEPOINT deduction_repair_fixture');
    $p->prepare("UPDATE students SET fee_source='taxi' WHERE id=? AND agency_id=?")->execute([$student,$agency]);
    $old=OperationsService::driverDeductions(1000000,$agency);
    $p->prepare('UPDATE payroll_document_lines SET salary=?,supervision_deduction=?,coordination_deduction=?,overhead_deduction=?,insurance_deduction=?,total_deductions=? WHERE document_id=? AND driver_id=?')
        ->execute([$old['net_earned'],$old['supervision_deduction'],$old['coordination_deduction'],$old['overhead_deduction'],$old['insurance_deduction'],$old['total_deductions'],$docId,$driver]);
    $p->prepare('UPDATE payroll_documents SET total_amount=? WHERE id=?')->execute([$old['net_earned'],$docId]);
    $preview=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,['deductionCorrection'=>'preview']);
    requireInvariant(count($preview['changes'])===1&&$preview['newTotal']===1000000,'Legacy draft correction preview');
    try{\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,['deductionCorrection'=>'apply','confirmed'=>true,'version'=>'bad']);throw new RuntimeException('Stale correction accepted');}
    catch(AuthException $e){requireInvariant($e->codeName==='PAYROLL_CORRECTION_STALE','Stale correction rejected');}
    $applied=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,['deductionCorrection'=>'apply','confirmed'=>true,'version'=>$preview['version']]);
    requireInvariant($applied['updated']===1,'Draft correction applied');
    $repaired=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId);
    requireInvariant((int)$repaired['lines'][0]['salary']===1000000&&(int)$repaired['lines'][0]['total_deductions']===0,'Draft and snapshot reconcile');
    $p->exec('ROLLBACK TO SAVEPOINT deduction_repair_fixture');$p->exec('RELEASE SAVEPOINT deduction_repair_fixture');
    $savedReport=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true)['report_details'][$driver];
    requireInvariant($savedReport['source']==='snapshot'&&count($savedReport['services'])===1
        &&(int)$savedReport['services'][0]['members'][0]['id']===$student,
        'Saved report must capture the exact member identity and service totals');
    // New authenticated workflow accepts explicit independent gross evidence,
    // rehearses real correction without persisting it, and applies atomically.
    $p->exec('SAVEPOINT documented_gross_authorization_fixture');
    try{
        $p->prepare('UPDATE payroll_document_lines SET salary=earned,supervision_deduction=0,coordination_deduction=0,overhead_deduction=0,insurance_deduction=0,total_deductions=0,net_earned=earned,deductible_gross=0,exempt_gross=earned WHERE document_id=? AND driver_id=?')
            ->execute([$docId,$driver]);
        $p->prepare('UPDATE payroll_documents SET total_amount=1000000 WHERE id=?')->execute([$docId]);
        $decision=['driverId'=>$driver,'evidenceReference'=>'Independent signed gross fixture 1200000',
            'members'=>[['serviceId'=>(int)$service['id'],'studentId'=>$student,'gross'=>1200000]]];
        $request=['grossAuthorization'=>'preview','decisions'=>[$decision]];
        $before=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true);
        $receipt=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,$request);
        requireInvariant($receipt['correction']['newTotal']===974400,'Gross authorization preview settles documented 18.8 percent');
        $q=$p->prepare('SELECT COUNT(*) FROM payroll_authorized_gross WHERE agency_id=? AND period_from=? AND period_to=? AND driver_id=?');
        $q->execute([$agency,$from,$to,$driver]);requireInvariant((int)$q->fetchColumn()===0,'Preview leaves no approved gross');
        requireInvariant(\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true)===$before,'Preview preserves draft');
        $apply=array_replace($request,['grossAuthorization'=>'apply','confirmed'=>true,'version'=>$receipt['version']]);
        $wrong=$apply;$wrong['decisions'][0]['members'][0]['gross']=1300000;
        try{\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,$wrong);throw new RuntimeException('Tampered gross accepted');}
        catch(AuthException $e){requireInvariant($e->codeName==='PAYROLL_CORRECTION_STALE','Tampered gross must reject stale receipt');}
        $q->execute([$agency,$from,$to,$driver]);requireInvariant((int)$q->fetchColumn()===0,'Rejected apply rolls back approval');
        $done=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,$apply);
        requireInvariant($done['updated']===1,'Documented gross authorization applies');
        $q->execute([$agency,$from,$to,$driver]);requireInvariant((int)$q->fetchColumn()===1,'Approval persists atomically');
        $after=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true);
        requireInvariant((int)$after['lines'][0]['earned']===1200000&&(int)$after['lines'][0]['salary']===974400,'Draft updates gross and salary');
        try{\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,$apply);throw new RuntimeException('Duplicate approval accepted');}
        catch(AuthException $e){requireInvariant($e->codeName==='GROSS_AUTHORIZATION_ALREADY_EXISTS','Duplicate approval cannot overwrite evidence');}
    }finally{
        $p->exec('ROLLBACK TO SAVEPOINT documented_gross_authorization_fixture');
        $p->exec('RELEASE SAVEPOINT documented_gross_authorization_fixture');
    }
    // A second independently approved driver can shift a one-rial largest
    // remainder to the first. Exercise mixed existing/new approval atomically.
    $p->exec('SAVEPOINT documented_gross_rounding_fixture');
    try{
        $p->prepare('DELETE FROM payroll_report_detail_snapshots WHERE document_id=?')->execute([$docId]);
        $p->prepare('DELETE FROM payroll_service_day_snapshots WHERE document_id=?')->execute([$docId]);
        $p->prepare('DELETE FROM payroll_document_lines WHERE document_id=?')->execute([$docId]);
        $p->prepare('DELETE FROM payroll_documents WHERE id=?')->execute([$docId]);
        $p->prepare("UPDATE students SET fee_source='taxi' WHERE agency_id=? AND id=?")->execute([$agency,$student]);
        $second=\ServiceYar\Domain\DomainService::save($user,$agency,'students',[
            'schoolId'=>(int)$service['school_id'],'firstName'=>'Second','lastName'=>'Gross fixture',
            'mobile'=>'09000000128','monthlyFee'=>1000000,'feeSource'=>'agreed']);
        $secondId=(int)$second['id'];
        $p->prepare("UPDATE students SET fee_source='agreed',driver_base_monthly=1000000,monthly_fee=1000000 WHERE agency_id=? AND id=?")
            ->execute([$agency,$secondId]);
        $p->prepare("INSERT INTO services(uuid,agency_id,title,school_id,driver_id,capacity,status,is_active,created_at,fee_source)
            VALUES(?,?,?,?,?,2,'active',1,'2026-10-01 08:00:00','agreed')")
            ->execute([Uuid::v4(),$agency,'Second documented gross service',$service['school_id'],$alternate]);
        $secondService=(int)$p->lastInsertId();
        OperationsService::assign($user,$agency,$secondService,$secondId,null,null,$from,'Documented second start');
        $p->prepare("UPDATE students SET fee_source='taxi' WHERE agency_id=? AND id=?")->execute([$agency,$secondId]);
        $draft2=\ServiceYar\Domain\PayrollDocuments::create($user,$agency,[
            'from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate','confirmEstimate'=>true,
            'lines'=>[['driverId'=>$driver,'amount'=>1000000],['driverId'=>$alternate,'amount'=>1000000]]]);
        $doc2=(int)$draft2['id'];
        $first=['driverId'=>$driver,'evidenceReference'=>'Documented independent first rounding basis',
            'members'=>[['serviceId'=>(int)$service['id'],'studentId'=>$student,'gross'=>1000002]]];
        $second=['driverId'=>$alternate,'evidenceReference'=>'Documented independent second rounding basis',
            'members'=>[['serviceId'=>$secondService,'studentId'=>$secondId,'gross'=>1000001]]];
        $authorize=static function(array $decision)use($user,$agency,$doc2):array{
            $body=['grossAuthorization'=>'preview','decisions'=>[$decision]];
            $receipt=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$doc2,$body);
            return \ServiceYar\Domain\PayrollDocuments::update($user,$agency,$doc2,array_replace($body,[
                'grossAuthorization'=>'apply','confirmed'=>true,'version'=>$receipt['version']]));
        };
        requireInvariant($authorize($first)['updated']===1,'First independent authorization');
        $updated=$authorize($second);
        requireInvariant($updated['updated']===2,'Second authorization reallocates exact batch rounding');
        $lines=array_column(\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$doc2,true)['lines'],null,'driver_id');
        requireInvariant((int)$lines[$driver]['total_deductions']===188001&&(int)$lines[$alternate]['total_deductions']===188000,
            'Exact largest remainder across existing and newly approved drivers');
        requireInvariant((int)$lines[$driver]['earned']===1000002&&(int)$lines[$alternate]['earned']===1000001,
            'Rounding redistribution must never alter authorized gross');
        requireInvariant(\ServiceYar\Domain\PayrollDocuments::approve($user,$agency,$doc2,['confirmEstimate'=>true])['status']==='approved',
            'Mixed authorized draft approves after rounding and member snapshots are reconciled');
    }finally{
        $p->exec('ROLLBACK TO SAVEPOINT documented_gross_rounding_fixture');
        $p->exec('RELEASE SAVEPOINT documented_gross_rounding_fixture');
    }
    // Refresh a draft without discarding its identifier or manually approved history.
    $p->exec('SAVEPOINT payroll_rebuild_fixture');
    try{
        $p->prepare('UPDATE payroll_document_lines SET salary=net_earned WHERE document_id=?')->execute([$docId]);
        $p->prepare('UPDATE payroll_documents SET total_amount=(SELECT SUM(salary) FROM payroll_document_lines WHERE document_id=?) WHERE id=?')->execute([$docId,$docId]);
        $before=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true);
        $p->prepare('UPDATE students SET driver_base_monthly=1100000 WHERE id=? AND agency_id=?')->execute([$student,$agency]);
        $request=['rebuild'=>'preview','includeNewDrivers'=>true];
        $preview=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,$request);
        requireInvariant($preview['changes'][0]['afterGross']===1100000,'Rebuild calculates updated live rate');
        requireInvariant(\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true)['lines']===$before['lines'],'Rebuild preview preserves saved lines');
        $apply=array_replace($request,['rebuild'=>'apply','confirmed'=>true,'version'=>$preview['version']]);
        $p->prepare('UPDATE students SET driver_base_monthly=1200000 WHERE id=? AND agency_id=?')->execute([$student,$agency]);
        try{\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,$apply);throw new RuntimeException('Stale rebuild accepted');}
        catch(AuthException $e){requireInvariant($e->codeName==='PAYROLL_CORRECTION_STALE','Rebuild rejects stale preview');}
        $preview=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,$request);
        $done=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,array_replace($apply,['version'=>$preview['version']]));
        $after=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true);
        requireInvariant($done['documentId']===$docId&&(int)$after['lines'][0]['earned']===1200000,'Rebuild preserves document identity');
        requireInvariant((int)$after['lines'][0]['paid']===(int)$before['lines'][0]['paid'],'Rebuild preserves prior payments');
        requireInvariant((int)$after['report_details'][$driver]['services'][0]['earnedGross']===1200000,'Rebuild updates report snapshot');
        requireInvariant(\ServiceYar\Domain\PayrollDocuments::approve($user,$agency,$docId,['confirmEstimate'=>true])['status']==='approved','Rebuilt draft passes approval verification');
    }finally{
        $p->exec('ROLLBACK TO SAVEPOINT payroll_rebuild_fixture');
        $p->exec('RELEASE SAVEPOINT payroll_rebuild_fixture');
    }
    // Approved period basis: actual API, draft preview/apply, snapshots and approval.
    $p->exec('SAVEPOINT authorized_basis_fixture');
    $member=$savedReport['services'][0]['members'][0];
    $approvedMembers=[[
        'serviceId'=>(int)$savedReport['services'][0]['serviceId'],'studentId'=>(int)$member['id'],
        'referenceEarned'=>(int)$member['earnedGross'],'activeDays'=>(int)$member['activeDays'],
        'serviceDays'=>(int)$member['serviceDays'],'periodDiscount'=>(int)$member['periodDiscount'],
        'feeSource'=>$member['feeSource'],'gross'=>1200000
    ]];
    $p->prepare('INSERT INTO payroll_authorized_gross(agency_id,period_from,period_to,driver_id,reference_share,members_json,evidence_reference) VALUES(?,?,?,?,?,?,?)')
        ->execute([$agency,$from,$to,$driver,1000000,json_encode($approvedMembers,JSON_THROW_ON_ERROR),'CI approved gross']);
    $p->prepare('UPDATE payroll_document_lines SET salary=earned,supervision_deduction=0,coordination_deduction=0,overhead_deduction=0,insurance_deduction=0,total_deductions=0 WHERE document_id=? AND driver_id=?')
        ->execute([$docId,$driver]);
    $p->prepare('UPDATE payroll_documents SET total_amount=1000000 WHERE id=?')->execute([$docId]);
    $live=OperationsService::payroll($user,$agency,$filter,true);
    $authorizedRow=array_column($live['items'],null,'id')[$driver];
    requireInvariant((int)$authorizedRow['earned']===1200000&&(int)$authorizedRow['net_earned']===974400,'Authorized API gross');
    requireInvariant($authorizedRow['deduction_origin']===\ServiceYar\Domain\PayrollAuthorizedBasis::VERSION,'Versioned basis');
    // Bind explicitly to the original document, then alter live assignment data.
    $p->prepare('UPDATE payroll_authorized_gross SET evidence_reference=? WHERE agency_id=? AND period_from=? AND period_to=? AND driver_id=?')
        ->execute(['document'.$docId.':historical_excel_gross:operator_approved',$agency,$from,$to,$driver]);
    $p->prepare('UPDATE students SET driver_base_monthly=? WHERE id=? AND agency_id=?')
        ->execute([2000000,$student,$agency]);
    $repair=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,['deductionCorrection'=>'preview']);
    requireInvariant(count($repair['changes'])===1&&$repair['newTotal']===974400,'Authorized draft preview');
    $applied=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,['deductionCorrection'=>'apply','confirmed'=>true,'version'=>$repair['version']]);
    requireInvariant($applied['updated']===1,'Authorized draft apply');
    $again=\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,['deductionCorrection'=>'preview']);
    requireInvariant(count($again['changes'])===0&&$again['newTotal']===974400,'Historical repair is idempotent');

    $repaired=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true);
    requireInvariant((int)$repaired['lines'][0]['earned']===1200000&&(int)$repaired['lines'][0]['total_deductions']===225600&&(int)$repaired['lines'][0]['salary']===974400,'Authorized document snapshot');
    requireInvariant((int)$repaired['report_details'][$driver]['services'][0]['earnedGross']===1200000,'Authorized report snapshot');

    // Parse the generated XLSX itself, not the writer's input array.
    $tmp=tempnam(sys_get_temp_dir(),'sy-payroll-test-');
    try{
        requireInvariant(\ServiceYar\Reports\PayrollWorkbook::standardWorkbook($repaired)->saveAs($tmp),'Workbook generation failed');
        $zip=new ZipArchive();
        requireInvariant($zip->open($tmp)===true,'Invalid workbook zip');
        try{$xml=$zip->getFromName('xl/worksheets/sheet1.xml');}finally{$zip->close();}
        requireInvariant(is_string($xml),'Workbook sheet missing');
        $dom=new DOMDocument();requireInvariant($dom->loadXML($xml,LIBXML_NONET),'Workbook XML invalid');
        $xp=new DOMXPath($dom);$xp->registerNamespace('s','http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        foreach(['G5'=>1200000,'L5'=>225600,'M5'=>974400,'Q5'=>974400,'R5'=>974400] as $cell=>$expected){
            $v=$xp->query('//s:c[@r="'.$cell.'"]/s:v');
            requireInvariant($v->length===1 && is_numeric($v->item(0)->textContent) && (float)$v->item(0)->textContent===$expected*1.0,'Workbook amount mismatch '.$cell);
        }
    }finally{if(is_file($tmp))unlink($tmp);}

    try{\ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,['lines'=>[['driverId'=>$driver,'amount'=>1]]]);throw new RuntimeException('Manual salary override accepted');}
    catch(AuthException $e){requireInvariant($e->codeName==='AUTHORIZED_PAYROLL_SALARY_MISMATCH','Manual authorized salary change rejected');}
    $p->exec('SAVEPOINT dated_tariff_transition_fixture');
    try{
        $staleMembers=$approvedMembers;$staleMembers[0]['activeDays']=29;
        $p->prepare('UPDATE payroll_authorized_gross SET members_json=? WHERE agency_id=? AND period_from=? AND period_to=? AND driver_id=?')
            ->execute([json_encode($staleMembers),$agency,$from,$to,$driver]);
        $request=['from'=>$from,'to'=>$to,'reason'=>'CI approved transition to dated tariff and company deduction settings'];
        $raw=OperationsService::authorizedBasisReviewRows($user,$agency,$from,$to);
        $rawRow=array_column($raw['items'],null,'id')[$driver];
        // A prior gross-preserving reconfirmation can remove the stale warning
        // without switching to tariff settlement. Its exact-period audit must
        // still bring it into the documented policy preview.
        foreach($rawRow['service_details'] as $s)foreach($s['members']??[] as $m)
            if((int)$s['serviceId']===$staleMembers[0]['serviceId']&&(int)$m['id']===$staleMembers[0]['studentId']){
                foreach(['earnedGross'=>'referenceEarned','activeDays'=>'activeDays','serviceDays'=>'serviceDays','periodDiscount'=>'periodDiscount','feeSource'=>'feeSource'] as $actual=>$saved)
                    $staleMembers[0][$saved]=$m[$actual];
            }
        $p->prepare('UPDATE payroll_authorized_gross SET members_json=?,reference_share=? WHERE agency_id=? AND period_from=? AND period_to=? AND driver_id=?')
            ->execute([json_encode($staleMembers),$rawRow['earned'],$agency,$from,$to,$driver]);
        \ServiceYar\Domain\FinancialDependencyReview::recordApproval($p,$user,$agency,'payroll_authorized_gross',$driver,[
            'reason'=>'CI prior reconfirmation','affectedRecords'=>1,'changes'=>['periodFrom'=>$from,'periodTo'=>$to,'differences'=>[['field'=>'activeDays','before'=>29,'after'=>30]]]]);
        $dated=\ServiceYar\Domain\PayrollDatedTariffPolicy::preview($user,$agency,$request);
        requireInvariant(count($dated['drivers'])===1,'Only stale approval should transition');
        requireInvariant($dated['drivers'][0]['previouslyReconfirmed']===true,'Reconfirmed fixed gross must remain eligible for tariff transition');
        requireInvariant((int)$dated['drivers'][0]['grossRials']===(int)$rawRow['gross_earned'],'Preview uses dated engine, not old gross scaling');
        $apply=$request+['confirmed'=>true,'previewVersion'=>$dated['previewVersion']];
        try{\ServiceYar\Domain\PayrollDatedTariffPolicy::apply($user,$agency,array_replace($apply,['reason'=>'Changed decision']));throw new RuntimeException('Changed dated preview accepted');}
        catch(AuthException $e){requireInvariant($e->codeName==='STALE_DATED_PAYROLL_PREVIEW','Dated preview stale reason');}
        $result=\ServiceYar\Domain\PayrollDatedTariffPolicy::apply($user,$agency,$apply);
        requireInvariant($result['updated']&&$result['transitionedDrivers']===1,'Dated policy transaction failed');
        $after=array_column(OperationsService::payroll($user,$agency,$filter,true)['items'],null,'id')[$driver];
        foreach(['gross_earned','net_earned','total_deductions','paid','balance'] as $key)
            requireInvariant($after[$key]===$rawRow[$key],'Dated settlement/payment mismatch: '.$key);
        $history=\ServiceYar\Domain\PayrollAuthorizedBasis::load($p,$agency,$from,$to,true);
        requireInvariant($history[$driver]['members']===$staleMembers,'Original member evidence was rewritten');
        requireInvariant(\ServiceYar\Domain\PayrollDatedTariffPolicy::reconcile($p,$user,$agency)===[],'Reconciliation must be idempotent');
        try{\ServiceYar\Domain\PayrollDatedTariffPolicy::apply($user,$agency,$apply);throw new RuntimeException('Consumed dated receipt reused');}
        catch(AuthException $e){requireInvariant($e->codeName==='STALE_DATED_PAYROLL_PREVIEW','Consumed receipt rejection');}
        $unchanged=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true);
        requireInvariant($unchanged['lines']===$repaired['lines'],'Policy activation must not silently rewrite an issued draft');
    }finally{$p->exec('ROLLBACK TO SAVEPOINT dated_tariff_transition_fixture');$p->exec('RELEASE SAVEPOINT dated_tariff_transition_fixture');}
    $approved=\ServiceYar\Domain\PayrollDocuments::approve($user,$agency,$docId,['confirmEstimate'=>true]);
    requireInvariant($approved['status']==='approved','Authorized corrected draft approves');
    $staleMembers=$approvedMembers;$staleMembers[0]['activeDays']=29;
    $p->prepare('UPDATE payroll_authorized_gross SET members_json=? WHERE agency_id=? AND period_from=? AND period_to=? AND driver_id=?')
        ->execute([json_encode($staleMembers),$agency,$from,$to,$driver]);
    try{\ServiceYar\Domain\PayrollDatedTariffPolicy::preview($user,$agency,['from'=>$from,'to'=>$to,'reason'=>'CI posted guard']);throw new RuntimeException('Posted payroll replaced');}
    catch(AuthException $e){requireInvariant($e->codeName==='DATED_PAYROLL_POSTED_ADJUSTMENT_REQUIRED','Posted payroll requires independent adjustment');}
    $p->exec('ROLLBACK TO SAVEPOINT authorized_basis_fixture');$p->exec('RELEASE SAVEPOINT authorized_basis_fixture');
    $p->exec('SAVEPOINT report_snapshot_fixture');
    $p->prepare("UPDATE students SET first_name='Changed later',tariff_distance_km=99 WHERE agency_id=? AND id=?")->execute([$agency,$student]);
    $afterReport=\ServiceYar\Domain\PayrollDocuments::get($user,$agency,$docId,true)['report_details'][$driver];
    requireInvariant($savedReport===$afterReport,'Saved report must remain immutable after name/distance changes');
    $p->exec('ROLLBACK TO SAVEPOINT report_snapshot_fixture');$p->exec('RELEASE SAVEPOINT report_snapshot_fixture');
    requireInvariant(str_starts_with((string)$draft['documentNo'],'EST-'),'Estimated payroll draft label missing');
    $p->prepare('UPDATE students SET driver_base_monthly=? WHERE id=? AND agency_id=?')
        ->execute([2000000,$student,$agency]);
    try{
        \ServiceYar\Domain\PayrollDocuments::approve($user,$agency,$docId,['confirmEstimate'=>true]);
        throw new RuntimeException('Stale salary estimate was approved');
    }catch(AuthException $e){
        requireInvariant($e->codeName==='PAYROLL_ESTIMATE_STALE','Unexpected approval rejection: '.$e->codeName);
    }
    $p->prepare('UPDATE students SET driver_base_monthly=? WHERE id=? AND agency_id=?')
        ->execute([1000000,$student,$agency]);
    $approved=\ServiceYar\Domain\PayrollDocuments::approve($user,$agency,$docId,['confirmEstimate'=>true]);
    requireInvariant(($approved['status']??'')==='approved','Unchanged estimate was not approved');
    try{
        \ServiceYar\Domain\PayrollDocuments::update($user,$agency,$docId,[
            'lines'=>[['driverId'=>$driver,'amount'=>1]]
        ]);
        throw new RuntimeException('Approved payroll could be altered');
    }catch(AuthException $e){
        requireInvariant($e->codeName==='PAYROLL_LOCKED','Approved document did not remain immutable');
    }

    $q=$p->prepare('SELECT vehicle_id FROM drivers WHERE id=? AND agency_id=?');
    $q->execute([$driver,$agency]);$vehicle=(int)$q->fetchColumn();
    requireInvariant($vehicle>0,'Missing CI driver vehicle');
    $p->prepare("INSERT INTO vehicle_class_changes
        (agency_id,driver_id,vehicle_id,old_vehicle_model,new_vehicle_model,old_vehicle_class,new_vehicle_class,
         contract_effective_date,update_student_debt,update_driver_pay,driver_pay_effective_date,
         old_vehicle_snapshot,new_vehicle_snapshot,decision_snapshot,created_by)
        VALUES(?,?,?,'قدیم','جدید',1,2,NULL,0,1,'2026-12-07','{}','{}','{}',?)")
       ->execute([$agency,$driver,$vehicle,$user]);
    $change=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO vehicle_class_rate_periods
        (agency_id,change_id,subject_type,subject_id,service_id,effective_date,old_class,new_class,
         old_monthly_irr,new_monthly_irr,fee_source,calculation_snapshot)
        VALUES(?,?,'driver_pay',?,?,'2026-12-07',1,2,1000000,2000000,'agreed','{}')")
       ->execute([$agency,$change,$student,$service['id']]);
    $dated=OperationsService::payroll($user,$agency,$filter);
    $rateRow=array_values(array_filter($dated['items'],static fn($r)=>(int)$r['id']===$driver))[0]??null;
    requireInvariant((int)($rateRow['gross_earned']??0)===1500000,
        'Signed mid-month rate must be blended over the thirty-day statement');

    // Historical-rate correction is an append-only overlay, not a rewrite.
    $p->exec('SAVEPOINT historical_rate_fixture');
    $rateIdQuery=$p->prepare("SELECT id FROM vehicle_class_rate_periods WHERE change_id=? AND subject_type='driver_pay'");
    $rateIdQuery->execute([$change]);$rateId=(int)$rateIdQuery->fetchColumn();
    $p->prepare('UPDATE vehicle_class_rate_periods SET new_monthly_irr=-1 WHERE id=?')->execute([$rateId]);
    expectPayrollConflict($user,$agency,$filter,'INVALID_HISTORIC_DRIVER_RATE',$student);
    $rateRequest=['serviceId'=>(int)$service['id'],'driverId'=>$driver,'studentId'=>$student,
        'reasonCode'=>'INVALID_HISTORIC_DRIVER_RATE','from'=>$from,'to'=>$to,
        'startReason'=>'Approved source rate test','rates'=>[['id'=>$rateId,'oldMonthlyIrr'=>1000000,'newMonthlyIrr'=>2000000]]];
    $ratePreview=\ServiceYar\Domain\PayrollHistoricalRates::preview($user,$agency,$rateRequest);
    requireInvariant($ratePreview['financialImpactVerified']&&(int)$ratePreview['driverPeriodEstimate']['grossRials']===1500000,
        'Historical rate correction preview must use the real engine');
    expectPayrollConflict($user,$agency,$filter,'INVALID_HISTORIC_DRIVER_RATE',$student);
    $rateApply=$rateRequest+['confirmed'=>true,'previewVersion'=>$ratePreview['previewVersion']];
    $rejectRate=static function(array $request,string $code)use($user,$agency):void{
        try{
            \ServiceYar\Domain\PayrollHistoricalRates::apply($user,$agency,$request);
            throw new RuntimeException('Unexpected historical rate application');
        }catch(AuthException $e){requireInvariant($e->status===409&&$e->codeName===$code,'Wrong rate receipt rejection: '.$e->codeName);}
    };
    $rejectRate(array_replace($rateApply,['startReason'=>'Changed evidence']),'STALE_PAYROLL_REMEDIATION');
    $appliedRate=\ServiceYar\Domain\PayrollHistoricalRates::apply($user,$agency,$rateApply);
    requireInvariant($appliedRate['updated'],'Rate correction did not apply');
    $originalRate=$p->prepare('SELECT new_monthly_irr FROM vehicle_class_rate_periods WHERE id=?');
    $originalRate->execute([$rateId]);
    requireInvariant((int)$originalRate->fetchColumn()===-1,'Original signed rate was overwritten');
    $corrected=OperationsService::payroll($user,$agency,$filter);
    $correctedRow=array_values(array_filter($corrected['items'],static fn($r)=>(int)$r['id']===$driver))[0];
    requireInvariant((int)$correctedRow['gross_earned']===1500000,'Correction must match preview');
    $rejectRate($rateApply,'EXPIRED_PAYROLL_REMEDIATION');
    $p->exec('ROLLBACK TO SAVEPOINT historical_rate_fixture');
    $p->exec('RELEASE SAVEPOINT historical_rate_fixture');

    // The signed period must never be incorrectly applied to another driver.
    $p->prepare('UPDATE vehicle_class_changes SET driver_id=? WHERE id=?')->execute([$driver+100000,$change]);
    $unrelated=OperationsService::payroll($user,$agency,$filter);
    $unrelatedRow=array_values(array_filter($unrelated['items'],static fn($r)=>(int)$r['id']===$driver))[0]??null;
    requireInvariant((int)($unrelatedRow['gross_earned']??0)===1000000,
        'Old driver rate period leaked into another driver');

    $p->prepare('UPDATE students SET created_at=? WHERE id=? AND agency_id=?')->execute(['2026-11-25 08:00:00',$student,$agency]);
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$student);
    // The entry timestamp is deliberately late. An independent Mehr 1
    // start must produce the entire selected period, not a false conflict.
    $p->exec('SAVEPOINT payroll_actual_start_regression');
    \ServiceYar\Domain\PayrollAssignmentDates::record($p,$user,$agency,(int)$service['id'],$student,
        '2026-09-23','Verified start independent of late data entry');
    $fullPeriod=OperationsService::payroll($user,$agency,$filter);
    $fullPeriodRow=array_values(array_filter($fullPeriod['items'],static fn($r)=>(int)$r['id']===$driver))[0]??null;
    requireInvariant($fullPeriodRow!==null&&(int)$fullPeriodRow['gross_earned']===1000000,
        'Actual Mehr start must yield full monthly driver gross despite late entry');
    // A confirmed first assignment after the period must not generate a
    // missing-rate conflict or a service entitlement in the older period.
    \ServiceYar\Domain\PayrollAssignmentDates::record($p,$user,$agency,(int)$service['id'],$student,
        '2026-12-22','Documented start after selected period');
    $p->prepare('UPDATE students SET driver_base_monthly=NULL WHERE agency_id=? AND id=?')->execute([$agency,$student]);
    $futurePeriod=OperationsService::payroll($user,$agency,$filter);
    $futureRow=array_values(array_filter($futurePeriod['items'],static fn($r)=>(int)$r['id']===$driver))[0]??null;
    requireInvariant($futureRow!==null&&!in_array((int)$service['id'],
        array_map('intval',array_column($futureRow['service_details'],'serviceId')),true),
        'Future first assignment must not appear in prior payroll');
    $p->exec('ROLLBACK TO SAVEPOINT payroll_actual_start_regression');
    $p->exec('RELEASE SAVEPOINT payroll_actual_start_regression');
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$student);
    $datePreview=\ServiceYar\Domain\PayrollDiscrepancyWizard::plan($user,$agency,[
        'serviceId'=>(int)$service['id'],'driverId'=>$driver,
        'reasonCode'=>'HISTORICAL_SERVICE_DAYS_UNVERIFIED',
        'from'=>$from,'to'=>$to,
        'studentId'=>$student,'actualServiceStart'=>'2026-11-25',
        'startReason'=>'تأییدیه شروع خدمت از مدرسه در تست'
    ]);
    requireInvariant(($datePreview['resolved']??true)===false &&
        ($datePreview['action']??'')==='document_actual_start' &&
        (int)($datePreview['preview']['estimatedActiveDays']??0)===27 &&
        ($datePreview['preview']['financialImpactVerified']??false)===true &&
        (int)($datePreview['preview']['driverPeriodEstimate']['grossRials']??0)===900000,
        'Wizard preview must use the actual engine for the proposed start date');
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$student);
    // Test the real wizard write, not a direct call to the assignment writer.
    $applyRequest=['serviceId'=>(int)$service['id'],'driverId'=>$driver,
        'reasonCode'=>'HISTORICAL_SERVICE_DAYS_UNVERIFIED','from'=>$from,'to'=>$to,
        'studentId'=>$student,'actualServiceStart'=>'2026-11-25',
        'startReason'=>'تأییدیه شروع خدمت از مدرسه در تست','confirmed'=>true,
        'previewVersion'=>$datePreview['previewVersion']];
    $expectRejected=static function(array $request,string $code)use($user,$agency):void{
        try{
            \ServiceYar\Domain\PayrollDiscrepancyWizard::apply($user,$agency,$request);
            throw new RuntimeException('Unexpected successful remediation: '.$code);
        }catch(AuthException $e){
            requireInvariant($e->status===409&&$e->codeName===$code,'Wrong remediation rejection: '.$e->codeName);
        }
    };
    // Verify a simultaneous two-student estimate and all-or-nothing group receipt.
    // Roll back the extra fixture afterwards so the existing single receipt remains valid.
    $p->exec('SAVEPOINT payroll_batch_fixture');
    $secondQuery=$p->prepare('SELECT st.id FROM students st WHERE st.agency_id=? AND st.id<>? AND st.is_active=1
        AND NOT EXISTS(SELECT 1 FROM service_students ss WHERE ss.student_id=st.id) ORDER BY st.id LIMIT 1');
    $secondQuery->execute([$agency,$student]);$second=(int)$secondQuery->fetchColumn();
    requireInvariant($second>0,'Missing second independent payroll fixture');
    $p->prepare('UPDATE students SET created_at=?,driver_base_monthly=? WHERE id=? AND agency_id=?')
        ->execute(['2026-11-26 08:00:00',1000000,$second,$agency]);
    $p->prepare('INSERT INTO service_students(service_id,student_id) VALUES(?,?)')->execute([$service['id'],$second]);
    $secondRequest=array_replace($applyRequest,['studentId'=>$second,'actualServiceStart'=>'2026-11-26']);
    $batchItems=[$applyRequest,$secondRequest];
    $groupPlan=\ServiceYar\Domain\PayrollDiscrepancyWizard::planBatch($user,$agency,['items'=>$batchItems]);
    requireInvariant($groupPlan['financialImpactVerified']&&
        (int)$groupPlan['driverPeriodEstimate']['grossRials']===1766667,'Group preview must simulate both start dates together');
    $batchBody=['items'=>$batchItems,'batchPreviewVersion'=>$groupPlan['batchPreviewVersion']];
    $rejectBatch=static function(array $body,string $code)use($user,$agency):void{
        try{
            \ServiceYar\Domain\PayrollDiscrepancyWizard::applyBatch($user,$agency,$body);
            throw new RuntimeException('Unexpected successful group remediation');
        }catch(AuthException $e){
            requireInvariant($e->status===409&&$e->codeName===$code,'Wrong group receipt rejection: '.$e->codeName);
        }
    };
    $changed=$batchBody;$changed['items'][1]['startReason']='Changed after review';
    $rejectBatch($changed,'STALE_PAYROLL_REMEDIATION');
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$student);
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$second);
    $groupApplied=\ServiceYar\Domain\PayrollDiscrepancyWizard::applyBatch($user,$agency,$batchBody);
    requireInvariant(count($groupApplied['items'])===2&&$groupApplied['items'][0]['studentResolved']&&
        $groupApplied['items'][1]['studentResolved'],'Group apply must resolve both selected students');
    $groupPayroll=OperationsService::payroll($user,$agency,$filter);
    $groupDriver=array_values(array_filter($groupPayroll['items'],static fn($row)=>(int)$row['id']===$driver))[0]??null;
    requireInvariant($groupDriver!==null&&(int)$groupDriver['gross_earned']===1766667,
        'Group financial preview must equal actual post-write payroll');
    $rejectBatch($batchBody,'EXPIRED_PAYROLL_REMEDIATION');
    $p->exec('ROLLBACK TO SAVEPOINT payroll_batch_fixture');
    $p->exec('RELEASE SAVEPOINT payroll_batch_fixture');
    $expectRejected(array_replace($applyRequest,['actualServiceStart'=>'2026-11-26']),'STALE_PAYROLL_REMEDIATION');
    $expectRejected(array_replace($applyRequest,['startReason'=>'Changed evidence after review']),'STALE_PAYROLL_REMEDIATION');
    $tokenHash=hash('sha256',$datePreview['previewVersion']);
    $tokenQuery=$p->prepare('SELECT consumed_at FROM payroll_remediation_previews WHERE token_hash=?');
    $tokenQuery->execute([$tokenHash]);
    requireInvariant($tokenQuery->fetchColumn()===null,'Stale preview must not consume its receipt');
    $p->prepare('UPDATE payroll_remediation_previews SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE token_hash=?')->execute([$tokenHash]);
    $expectRejected($applyRequest,'EXPIRED_PAYROLL_REMEDIATION');
    $p->prepare('UPDATE payroll_remediation_previews SET expires_at=UTC_TIMESTAMP()+INTERVAL 10 MINUTE WHERE token_hash=?')->execute([$tokenHash]);
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_DAYS_UNVERIFIED',$student);
    $applied=\ServiceYar\Domain\PayrollDiscrepancyWizard::apply($user,$agency,$applyRequest);
    requireInvariant($applied['updated']&&$applied['resolved']&&$applied['studentResolved'],'Confirmed remediation did not resolve conflict');
    $tokenQuery->execute([$tokenHash]);
    requireInvariant(is_string($tokenQuery->fetchColumn()),'Successful remediation must consume receipt');
    $expectRejected($applyRequest,'EXPIRED_PAYROLL_REMEDIATION');
    $datePlan=\ServiceYar\Domain\PayrollDiscrepancyWizard::plan($user,$agency,[
        'serviceId'=>(int)$service['id'],'driverId'=>$driver,
        'reasonCode'=>'HISTORICAL_SERVICE_DAYS_UNVERIFIED',
        'from'=>$from,'to'=>$to,
        'studentId'=>$student,'actualServiceStart'=>'2026-11-25',
        'startReason'=>'تأییدیه شروع خدمت از مدرسه در تست'
    ]);
    // After saving the date, the historical conflict is no longer active.
    requireInvariant(($datePlan['resolved']??false)===true,
        'Wizard must detect and reject stale historical conflicts after correction');
    $withActualStart=OperationsService::payroll($user,$agency,$filter);
    $actualRow=array_values(array_filter($withActualStart['items'],
        static fn($r)=>(int)$r['id']===$driver))[0]??null;
    requireInvariant($actualRow!==null&&(int)$actualRow['gross_earned']===900000,
        'Verified actual start must prorate 27 of 30 calendar days without rewriting rates');
    foreach(['grossRials'=>'gross_earned','deductionsRials'=>'total_deductions',
        'netRials'=>'net_earned','paidRials'=>'paid','balanceRials'=>'balance'] as $previewKey=>$rowKey){
        requireInvariant((float)$datePreview['preview']['driverPeriodEstimate'][$previewKey]===(float)$actualRow[$rowKey],
            'Read-only payroll simulation must equal actual engine result: '.$previewKey);
    }
    $p->prepare('UPDATE students SET created_at=? WHERE id=? AND agency_id=?')->execute(['2026-10-01 08:00:00',$student,$agency]);

    $p->prepare("INSERT INTO services(uuid,agency_id,title,school_id,driver_id,capacity,status,is_active,created_at)
        VALUES(?,?,?, ?,?,1,'active',1,'2026-10-01 08:00:00')")
      ->execute([Uuid::v4(),$agency,'سرویس موازی آزمون',$service['school_id'],$driver]);
    $parallelService=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO service_students(service_id,student_id) VALUES(?,?)')
      ->execute([$parallelService,$student]);
    expectPayrollConflict($user,$agency,$filter,'DUPLICATE_ACTIVE_SERVICE_ASSIGNMENT',$student);
    $p->prepare('DELETE FROM service_students WHERE service_id=? AND student_id=?')
      ->execute([$parallelService,$student]);
    $p->prepare('DELETE FROM services WHERE id=? AND agency_id=?')
      ->execute([$parallelService,$agency]);

    // Exercise the real payroll reader, not just the archive lookup. A pupil
    // transfers between distinct services with a different agreed rate.
    $p->exec('SAVEPOINT transfer_payroll_end_to_end');
    try{
        requireInvariant($fixtureVehicle>0,'Historical source identity requires fixture vehicle');
        // A fresh service/student pair has no signed rate stream inherited
        // from the earlier fixture. The archive validator must stay strict.
        $transferStudent=\ServiceYar\Domain\DomainService::save($user,$agency,'students',[
            'schoolId'=>(int)$service['school_id'],'firstName'=>'Transfer','lastName'=>'Payroll fixture',
            'mobile'=>'09000000127','monthlyFee'=>1200000,'feeSource'=>'agreed']);
        $pupil=(int)$transferStudent['id'];
        $p->prepare("UPDATE students SET fee_source='agreed',driver_base_monthly=1000000,monthly_fee=1200000,created_at='2026-10-01 08:00:00' WHERE id=? AND agency_id=?")
            ->execute([$pupil,$agency]);
        $insertService=$p->prepare("INSERT INTO services(uuid,agency_id,title,school_id,driver_id,capacity,status,is_active,created_at,fee_source)
            VALUES(?,?,?,?,?,2,'active',1,'2026-10-01 08:00:00','agreed')");
        $insertService->execute([Uuid::v4(),$agency,'Transfer payroll source',$service['school_id'],$driver]);
        $source=(int)$p->lastInsertId();
        $insertService->execute([Uuid::v4(),$agency,'Transfer payroll destination',$service['school_id'],$alternate]);
        $target=(int)$p->lastInsertId();
        OperationsService::assign($user,$agency,$source,$pupil,null,null,'2026-11-25','Documented source start');
        $transfer=['type'=>'transfer','serviceId'=>$source,'studentId'=>$pupil,
            'targetServiceId'=>$target,'from'=>'2026-12-06','targetStart'=>'2026-12-07',
            'cause'=>'parent_request','reason'=>'Documented payroll transfer test'];
        $preview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($user,$agency,$transfer);
        \ServiceYar\Domain\SchoolServiceChangeCenter::apply($user,$agency,$transfer+[
            'confirmed'=>true,'previewFingerprint'=>$preview['previewFingerprint'],
            'requestKey'=>hash('sha256','transfer-payroll-integration-'.$pupil)]);
        $p->prepare('UPDATE students SET driver_base_monthly=2000000,monthly_fee=2400000 WHERE id=? AND agency_id=?')
            ->execute([$pupil,$agency]);
        expectPayrollConflict($user,$agency,$filter,'HISTORICAL_SERVICE_RATE_UNVERIFIED',$pupil);
        \ServiceYar\Domain\HistoricalAssignmentTariffArchive::record($user,$agency,$pupil,[
            'effectiveFrom'=>'2026-11-25','effectiveTo'=>'2026-12-06',
            'oldDistanceKm'=>6,'vehicleClass'=>1,'feeSource'=>'agreed',
            'reference'=>'Independent signed original agreed monthly tariff fixture',
            'rates'=>[['distanceKm'=>6,'parentMonthly'=>1200000,'driverMonthly'=>1000000],
                ['distanceKm'=>7,'parentMonthly'=>1200000,'driverMonthly'=>1000000]],
            'confirmed'=>true]);
        foreach([1,0] as $active){
            $p->prepare('UPDATE services SET is_active=? WHERE id=? AND agency_id=?')
                ->execute([$active,$source,$agency]);
            $result=OperationsService::payroll($user,$agency,$filter,true);
            $byDriver=array_column($result['items'],null,'id');
            $oldService=array_column($byDriver[$driver]['service_details'],null,'serviceId')[$source];
            $newService=array_column($byDriver[$alternate]['service_details'],null,'serviceId')[$target];
            requireInvariant((int)$oldService['earnedGross']===400000,
                'Former service: 12 of 30 days at original 1,000,000 rate');
            requireInvariant((int)$newService['earnedGross']===1000000,
                'New service: 15 of 30 days at new 2,000,000 rate');
            requireInvariant((int)$oldService['deductibleGross']===400000&&
                (int)$newService['deductibleGross']===1000000,
                'Both agreed transfer segments are deductible without using current source rate for former service');
            $oldMember=$oldService['members'][0];$newMember=$newService['members'][0];
            requireInvariant($oldMember['activeDays']===12&&$newMember['activeDays']===15,
                'Transfer member service days remain non-overlapping in actual payroll detail');
        }
    }finally{
        $p->exec('ROLLBACK TO SAVEPOINT transfer_payroll_end_to_end');
        $p->exec('RELEASE SAVEPOINT transfer_payroll_end_to_end');
    }


    $p->prepare("INSERT INTO driver_changes
        (agency_id,service_id,old_driver_id,new_driver_id,status,reviewed_by,reviewed_at,created_at)
        VALUES(?,?,?,?,'approved',?,'2026-12-05 12:00:00','2026-12-04 12:00:00')")
        ->execute([$agency,$service['id'],$alternate,$driver,$user]);
    $handoverId=(int)$p->lastInsertId();
    \ServiceYar\Domain\ServiceDriverTransitions::record($p,$user,$agency,[
        'id'=>$handoverId,'service_id'=>(int)$service['id'],
        'old_driver_id'=>$alternate,'new_driver_id'=>$driver
    ],'2026-12-06','2026-12-07','Documented driver service boundary');
    $p->prepare('UPDATE students SET driver_base_monthly=1000000 WHERE id=? AND agency_id=?')
        ->execute([$student,$agency]);
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED',$student);
    $periodPlan=\ServiceYar\Domain\PayrollDiscrepancyWizard::plan($user,$agency,[
        'serviceId'=>(int)$service['id'],'driverId'=>$driver,'reasonCode'=>'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED',
        'from'=>$from,'to'=>$to]);
    $suggestions=$periodPlan['assignmentHistory']['rateSuggestions'][$student]??[];
    requireInvariant(!isset($suggestions[$driver]),
        'Current driver basis must not be suggested for a payroll period that begins before the handover');
    $affectedTotals=array_column(OperationsService::previewDriverTotals($user,$agency,$from,$to,[$driver,$alternate]),null,'driverId');
    foreach([$driver,$alternate] as $affected){
        requireInvariant(!$affectedTotals[$affected]['verified']&&
            in_array('HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED',$affectedTotals[$affected]['blockingReasonCodes'],true)&&
            !isset($affectedTotals[$affected]['grossRials']),'Undocumented history must block both former and current drivers');
    }
    $historyRequest=['serviceId'=>(int)$service['id'],'driverId'=>$driver,'studentId'=>$student,
        'reasonCode'=>'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED','from'=>$from,'to'=>$to,
        'startReason'=>'Documented actual driver periods','segments'=>[
            ['from'=>'2026-11-22','to'=>'2026-11-24','driverId'=>0,'monthlyIrr'=>0],
            ['from'=>'2026-11-25','to'=>'2026-12-06','driverId'=>$alternate,'monthlyIrr'=>1000000],
            ['from'=>'2026-12-07','to'=>'2026-12-21','driverId'=>$driver,'monthlyIrr'=>2000000]]];
    $historyPreview=\ServiceYar\Domain\PayrollHistoricalAssignments::preview($user,$agency,$historyRequest);
    requireInvariant($historyPreview['financialImpactVerified'],'Historical split preview must use actual engine');
    $estimated=array_column($historyPreview['driverEstimates'],'grossRials','driverId');
    requireInvariant((int)($estimated[$alternate]??0)===400000&&(int)($estimated[$driver]??0)===1000000,
        'Historical allocation must apportion each driver by exact documented days');
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED',$student);
    $historyApply=$historyRequest+['confirmed'=>true,'previewVersion'=>$historyPreview['previewVersion']];
    $rejectHistory=static function(array $request,string $code)use($user,$agency):void{
        try{\ServiceYar\Domain\PayrollHistoricalAssignments::apply($user,$agency,$request);throw new RuntimeException('Unexpected history application');}
        catch(AuthException $e){requireInvariant($e->status===409&&$e->codeName===$code,'Wrong historical assignment receipt rejection: '.$e->codeName);}
    };
    $rejectHistory(array_replace($historyApply,['startReason'=>'Changed evidence']),'STALE_PAYROLL_REMEDIATION');
    $historyResult=\ServiceYar\Domain\PayrollHistoricalAssignments::apply($user,$agency,$historyApply);
    requireInvariant($historyResult['updated'],'Historical assignment correction did not apply');
    $split=OperationsService::payroll($user,$agency,$filter);
    $gross=array_column($split['items'],'gross_earned','id');
    requireInvariant((int)$gross[$alternate]===400000&&(int)$gross[$driver]===1000000,'Historical split must match the preview');
    $rejectHistory($historyApply,'EXPIRED_PAYROLL_REMEDIATION');
    // A new approved change invalidates the source snapshot rather than silently
    // applying previously documented allocation to different driver history.
    $p->prepare("INSERT INTO driver_changes(agency_id,service_id,old_driver_id,new_driver_id,status,reviewed_by,reviewed_at,created_at)
        VALUES(?,?,?,?,'approved',?,'2026-12-20 12:00:00','2026-12-19 12:00:00')")
        ->execute([$agency,$service['id'],$driver,$alternate,$user]);
    expectPayrollConflict($user,$agency,$filter,'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED',$student);
    // Recorded-work figures are independent of optional estimate history.
    $recorded=OperationsService::payroll($user,$agency,['from'=>$from,'to'=>$to,'calculationMode'=>'recorded']);
    requireInvariant(isset($recorded['items'])&&is_array($recorded['items']),'Recorded-payroll path blocked by estimate conflicts');

    $p->rollBack();
    echo "Payroll financial-basis, dated rates, driver ownership and history DB integration: OK\n";
}catch(Throwable $e){
    if($p->inTransaction())$p->rollBack();
    throw $e;
}
