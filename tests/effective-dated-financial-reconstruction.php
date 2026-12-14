<?php
declare(strict_types=1);
require __DIR__.'/../backend/src/bootstrap.php';
use ServiceYar\Domain\EffectiveDatedFinancialTimeline as T;
use ServiceYar\Domain\PayrollEngine;
use ServiceYar\Auth\AuthException;

function check(bool $value,string $message):void{
    if(!$value)throw new RuntimeException($message);
}
$start='2026-11-01';$end='2026-12-01';
$timeline=T::handover($start,$end,'2026-11-06','2026-11-10',10,20,1,2);
check(count($timeline)===3,'Three exact half-open intervals required');
check($timeline[0]['to']==='2026-11-07','Old driver inclusive last day');
check($timeline[1]['from']==='2026-11-07'&&$timeline[1]['to']==='2026-11-10','Gap must have no driver');
check($timeline[2]['from']==='2026-11-10','New driver inclusive first day');
check(array_sum(array_map(static fn(array $r):int=>T::days($r['from'],$r['to']),$timeline))===30,'30-day coverage');
check(T::days($timeline[1]['from'],$timeline[1]['to'])===3,'Exactly three no-driver days');

$students=[
    ['old'=>1200000,'new'=>1500000],['old'=>1700000,'new'=>2100000],
    ['old'=>950000,'new'=>1150000],['old'=>2300000,'new'=>2600000],
    ['old'=>1800000,'new'=>2200000]
];
$gross=[10=>0,20=>0];$parents=[10=>0,20=>0];
foreach($students as $student){
    foreach($timeline as $period){
        $driver=$period['driverId'];$days=T::days($period['from'],$period['to']);
        if($driver===0)continue;
        $old=$driver===10;
        $gross[$driver]+=T::prorate($old?$student['old']:$student['new'],$days,30);
        $parents[$driver]+=T::prorate($old?$student['old']:$student['new'],$days,30);
    }
}
check($gross[10]>0&&$gross[20]>0,'Both actual drivers should earn');
check($gross[10]===T::prorate(array_sum(array_column($students,'old')),6,30),'Old driver six actual days');
check($gross[20]===T::prorate(array_sum(array_column($students,'new')),21,30),'New driver 21 actual days');
$deductions=PayrollEngine::finalize($gross);
foreach($deductions as $id=>$row){
    check($row['gross_earned']===$gross[$id],'Reported payroll must use gross');
    check($row['net_earned']+$row['total_deductions']===$gross[$id],'18.8% deducted only once');
}
$next=T::handover('2026-12-01','2027-01-01','2026-11-06','2026-11-10',10,20,1,2);
check(count($next)===1&&$next[0]['driverId']===20,'Later months use new driver');
$noGap=T::handover('2026-11-01','2026-12-01','2026-11-06','2026-11-07',10,20,1,2);
check(count($noGap)===2,'Contiguous handover must not manufacture a gap');
check(T::prorate(999999999999,31,31)===999999999999,'Large-principal arithmetic');
check(T::prorate(100,1,30)===3,'Whole-rial half-up once');
check(T::prorate(100,15,30)===50,'Exact mid-month share');
$invalid=0;
foreach([
  static fn()=>T::date('2026-02-31'),
  static fn()=>T::handover($start,$end,'2026-11-10','2026-11-06',10,20,1,2),
  static fn()=>T::handover($start,$end,'2026-11-06','2026-11-10',10,20,0,2),
  static fn()=>T::prorate(200,40,30)
] as $f){
    try{$f();}catch(AuthException $e){$invalid++;}
}
check($invalid===4,'Invalid documents must fail closed');
// Inclusive assignment ends: only the signed driver handover may introduce a gap.
T::assertHandoverMembership([
 ['effective_from'=>'2026-11-01','effective_to'=>'2026-11-06'],
 ['effective_from'=>'2026-11-10','effective_to'=>null]
],$start,'2026-11-30','2026-11-06','2026-11-10');
$membershipFailures=0;
foreach([
 [['effective_from'=>'2026-11-01','effective_to'=>'2026-11-05'],['effective_from'=>'2026-11-10','effective_to'=>null]],
 [['effective_from'=>'2026-11-01','effective_to'=>'2026-11-06'],['effective_from'=>'2026-11-11','effective_to'=>null]],
 [['effective_from'=>'2026-11-01','effective_to'=>'2026-11-25']],
 [['effective_from'=>'2026-11-01','effective_to'=>'2026-11-10'],['effective_from'=>'2026-11-10','effective_to'=>null]]
] as $periods){
 try{T::assertHandoverMembership($periods,$start,'2026-11-30','2026-11-06','2026-11-10');}
 catch(AuthException $e){$membershipFailures++;}
}
check($membershipFailures===4,'Early termination, unrelated gaps and overlap must fail closed');
$taxi=\ServiceYar\Domain\PayrollHistoricalAssignments::serviceFeeProposal('17500000','taxi');
check($taxi['monthlyIrr']===14210000&&$taxi['deductionsMonthlyIrr']===3290000,'Taxi fallback uses already-net share');
$agreed=\ServiceYar\Domain\PayrollHistoricalAssignments::serviceFeeProposal(17500000,'agreed');
check($agreed['monthlyIrr']===17500000&&$agreed['netMonthlyIrr']===14210000,'Agreed fallback remains gross for one withholding');
check(\ServiceYar\Domain\PayrollHistoricalAssignments::serviceFeeProposal(null,'taxi')===null,'Missing fee cannot generate a rate');
check(\ServiceYar\Domain\PayrollHistoricalAssignments::serviceFeeProposal(-1,'taxi')===null,'Invalid fee cannot generate a rate');
// Historical service is independent of its current active flag. Inclusive
// assignment ends become half-open boundaries; preserve later assignments.
$historical=[
 ['service_id'=>52,'effective_from'=>'2026-11-10','effective_to'=>null],
 ['service_id'=>41,'effective_from'=>'2026-09-23','effective_to'=>'2026-11-06']
];
$partition=T::assignmentPartition($historical,'2026-10-23','2026-12-01');
check($partition===[
 ['from'=>'2026-10-23','to'=>'2026-11-07','serviceId'=>41,'kind'=>'assignment'],
 ['from'=>'2026-11-07','to'=>'2026-11-10','serviceId'=>0,'kind'=>'unassigned'],
 ['from'=>'2026-11-10','to'=>'2026-12-01','serviceId'=>52,'kind'=>'assignment']
],'Historical transfer preserves both service IDs and the explicit gap');
check(T::assignmentPartition([],'2026-10-23','2026-10-24')===[
 ['from'=>'2026-10-23','to'=>'2026-10-24','serviceId'=>0,'kind'=>'unassigned']
],'Missing membership is not silently assigned');
$adjacentResume=[
 ['service_id'=>41,'effective_from'=>'2026-09-23','effective_to'=>'2026-10-25'],
 ['service_id'=>41,'effective_from'=>'2026-10-26','effective_to'=>null]
];
check(T::assignmentsCoverPeriod($adjacentResume,'2026-10-23','2026-11-21'),
 'Inclusive end on 3 Aban and restart on 4 Aban continuously cover the month');
$resumeGap=$adjacentResume;$resumeGap[0]['effective_to']='2026-10-24';
check(!T::assignmentsCoverPeriod($resumeGap,'2026-10-23','2026-11-21'),
 'A missing day between an end and restart must not be estimated as service');
$lateStart=[['service_id'=>41,'effective_from'=>'2026-10-26','effective_to'=>null]];
check(!T::assignmentsCoverPeriod($lateStart,'2026-10-23','2026-11-21'),
 'A late first start must not be estimated as a full month');
$crossServiceResume=$adjacentResume;$crossServiceResume[1]['service_id']=42;
check(!T::assignmentsCoverPeriod($crossServiceResume,'2026-10-23','2026-11-21'),
 'A service transfer must not be priced as continuous service on the source service');
$adjacent=$historical;$adjacent[0]['effective_from']='2026-11-07';
check(count(T::assignmentPartition($adjacent,'2026-10-23','2026-12-01'))===2,'Adjacent inclusive records do not overlap');
$overlap=$historical;$overlap[0]['effective_from']='2026-11-06';
try{
 T::assignmentPartition($overlap,'2026-10-23','2026-12-01');
 throw new RuntimeException('Later overlap was accepted');
}catch(AuthException $e){
 check($e->codeName==='DISTANCE_ASSIGNMENT_OVERLAP'&&$e->context['overlapFrom']==='2026-11-06','Later real overlap is detected');
}
$duplicate=$historical;$duplicate[]=$historical[1];
try{
 T::assignmentPartition($duplicate,'2026-10-23','2026-12-01');
 throw new RuntimeException('Same-service duplicate was accepted');
}catch(AuthException $e){check($e->codeName==='DISTANCE_ASSIGNMENT_OVERLAP','Same-service overlap is rejected');}
echo "Effective-dated five-student handover and payroll policy tests passed\n";

 // Half a rial of gross and one quarter rial of discount. Rounding the
 // monthly discount first would incorrectly remove the entire posted gross.
 $small=\ServiceYar\Domain\PayrollHistoricalAssignments::amounts([
  ['from'=>'2026-11-01','to'=>'2026-11-15','driverId'=>10,'monthlyIrr'=>1]
 ],30,[10=>[['effective_from'=>'2026-11-01','effective_to'=>'2026-11-16','rate_milli_percent'=>50000]]]);
 check($small===[10=>['amount'=>1,'discount'=>0,'days'=>15]],'Historical discounts are exact before final posting');
 check(\ServiceYar\Domain\StudentDiscountMath::driverPeriodDiscount('2026-11-01','2026-11-15',30,1,[],50000)===0,'No monthly intermediate discount rounding');
 $large=\ServiceYar\Domain\PayrollHistoricalAssignments::amounts([
  ['from'=>'2026-11-01','to'=>'2026-11-30','driverId'=>10,'monthlyIrr'=>999999999999]
 ],30,[10=>[['effective_from'=>'2026-11-01','effective_to'=>'2026-12-01','rate_milli_percent'=>20000]]]);
 check($large[10]['amount']===799999999999&&$large[10]['discount']===200000000000,'Large exact discount preserves gross');


$finalized=\ServiceYar\Domain\FinalizedPayrollDistanceAdjustment::class;
$amount=$finalized::memberAmounts('2026-10-23','2026-11-21','2026-09-23','2026-11-06','2026-10-23',6000000,8000000,[]);
check($amount['before']===3000000&&$amount['after']===4000000&&$amount['days']===15,'Approved payroll fixture has one million signed positive delta');
$amount=$finalized::memberAmounts('2026-10-23','2026-11-21','2026-09-23','2026-11-06','2026-10-23',8000000,6000000,[]);
check($amount['after']-$amount['before']===-1000000,'Negative finalized adjustment is preserved');
$amount=$finalized::memberAmounts('2026-10-23','2026-11-21','2026-09-23','2026-11-06','2026-10-23',1,2,[]);
check($amount['before']===1&&$amount['after']===1,'Difference of final posted rounded amounts, not separately rounded delta');


// Aggregate rounding across independent entitlement adjustments telescopes.
$policyLine=['policy_version'=>'source_aware_rational_v3','earned'=>3,'deductible_gross'=>3,
    'exempt_gross'=>0,'net_earned'=>2,'total_deductions'=>1,
    'supervision_deduction'=>0,'coordination_deduction'=>0,'overhead_deduction'=>0,'insurance_deduction'=>1];
$policyRates=['supervision'=>3000,'coordination'=>1000,'overhead'=>7000,'insurance'=>7800];
$policy=\ServiceYar\Domain\ApprovedPayrollDeductionPolicy::class;
check($policy::verify($policyLine,$policyRates),'Approved rate vector reproduces posted component rounding');
$first=$policy::difference($policyLine,$policyRates,[],1,1);
$second=$policy::difference($policyLine,$policyRates,[['gross'=>1,'deductible'=>1,'deductions'=>$first['deductionsDeltaIrr']]],4,4);
$direct=$policy::difference($policyLine,$policyRates,[],5,5);
check($first['deductionsDeltaIrr']+$second['deductionsDeltaIrr']===$direct['deductionsDeltaIrr'],'Independent deltas conserve aggregate deductions');
check($first['netDeltaIrr']+$second['netDeltaIrr']===$direct['netDeltaIrr'],'Independent deltas conserve aggregate net');


$weights=\ServiceYar\Domain\ContractBilling::partitionWeights('1405-1406','2026-09-23','2026-10-22',[
 ['from'=>'2026-09-23','to'=>'2026-10-01'],['from'=>'2026-10-01','to'=>'2026-10-23']
]);
check((string)$weights[0]['parent']->add($weights[1]['parent'])==='1/1','Full contract month weights conserve 30 rated days');
$overlay=\ServiceYar\Domain\HistoricalDistanceTimeline::overlayDriverRates(
 [['effective_date'=>'2026-10-30','old_monthly_irr'=>6,'new_monthly_irr'=>9,'fee_source'=>'agency']],
 [['from'=>'2026-10-23','to'=>'2026-10-30','oldDriver'=>6,'newDriver'=>8,'feeSource'=>'agency'],
  ['from'=>'2026-10-30','to'=>'2026-11-07','oldDriver'=>9,'newDriver'=>12,'feeSource'=>'agency']]);
check(array_column($overlay,'new_monthly_irr')===[8,12,9],'Later original signed rate resumes after bounded overlay');


$bounded=\ServiceYar\Domain\FinalizedPayrollDistanceAdjustment::memberAmounts(
 '2026-10-23','2026-11-21','2026-10-23','2026-11-21','2026-10-23',6000000,8000000,[],[],'2026-11-06');
check($bounded['before']===6000000&&$bounded['after']===7000000&&$bounded['days']===30,'Finalized correction must not extend past its bounded end');
