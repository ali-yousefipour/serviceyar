<?php
declare(strict_types=1);
require __DIR__.'/../backend/src/bootstrap.php';
use ServiceYar\Domain\StudentDistanceChange as Distance;
use ServiceYar\Domain\VehicleClassEffectiveDates as Dates;
use ServiceYar\Auth\AuthException;

function verify(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
foreach([0,-1,1000,3.5,true,[],null,'03','3.0'] as $bad){
    try{Distance::input(['distanceKm'=>$bad,'effectiveDate'=>'2026-11-20','reason'=>'اصلاح مسافت']);throw new RuntimeException('Invalid distance accepted');}
    catch(AuthException $e){verify($e->codeName==='INVALID_STUDENT_DISTANCE','Wrong distance validation');}
}
foreach(['2026-02-30','1405/09/14','2026-1-01'] as $bad){
    try{Distance::input(['distanceKm'=>3,'effectiveDate'=>$bad,'reason'=>'اصلاح مسافت']);throw new RuntimeException('Invalid date accepted');}
    catch(AuthException $e){verify($e->codeName==='INVALID_EFFECTIVE_DATE','Wrong date validation');}
}
verify(Distance::difference(21064919,16577744,195)===-29166638,'Signed adjustment rounds once, half away from zero');
verify(Distance::difference(1,2,15)===1&&Distance::difference(2,1,15)===-1,'Half rial symmetry');
verify(Distance::difference(999999999999,999999999998,255)===-9,'Large money stays exact');
$periods=[['effective_from'=>'2026-11-01','effective_to'=>'2026-11-10'],['effective_from'=>'2026-11-15','effective_to'=>null]];
foreach(['2026-11-01','2026-11-10','2026-11-15','2026-12-01'] as $date)Distance::assertAssignmentDate($periods,$date,7);
foreach(['2026-10-23','2026-11-11','2026-11-14'] as $date){
    try{Distance::assertAssignmentDate($periods,$date,7);throw new RuntimeException('Unserved date accepted');}
    catch(AuthException $e){verify($e->codeName==='DISTANCE_OUTSIDE_ASSIGNMENT'&&$e->context['serviceId']===7&&count($e->context['assignmentPeriods'])===2,'Range diagnostics must retain actual periods');}
}
// A duplicate inclusive service day must fail even when both rows are documented.
$overlap=[['effective_from'=>'2026-09-23','effective_to'=>'2026-10-23'],
    ['effective_from'=>'2026-10-23','effective_to'=>null]];
try{Distance::assertAssignmentDate($overlap,'2026-10-23',7);throw new RuntimeException('Overlapping service day accepted');}
catch(AuthException $e){verify($e->codeName==='DISTANCE_ASSIGNMENT_OVERLAP','Overlap requires independent reconciliation');}
$overlap[0]['effective_to']='2026-10-22';
Distance::assertAssignmentDate($overlap,'2026-10-22',7);
Distance::assertAssignmentDate($overlap,'2026-10-23',7);
try{Distance::assertAssignmentDate([],'2026-10-23',7);throw new RuntimeException('Missing history accepted');}
catch(AuthException $e){verify($e->codeName==='DISTANCE_ASSIGNMENT_HISTORY_REQUIRED'&&$e->context['assignmentPeriods']===[],'Missing history must be distinct from invalid date');}
$periods=[['id'=>1,'old_class'=>1,'new_class'=>1,'effective_date'=>'2026-11-16',
    'decision_snapshot'=>json_encode(['source'=>'student_distance','oldDistanceKm'=>5,'input'=>['distanceKm'=>3]])]];
$weights=Dates::tariffWeights('2026-11-01','2026-11-30',$periods,1,3);
verify(count($weights)===2&&$weights[0]['distance']===5&&abs($weights[0]['share']-.5)<1e-10,'Original distance retained before boundary');
verify($weights[1]['distance']===3&&abs($weights[1]['share']-.5)<1e-10,'New distance starts inclusively');
$prior=Dates::tariffWeights('2026-10-01','2026-10-31',$periods,1,3);
verify(count($prior)===1&&$prior[0]['distance']===5,'Historical report never borrows current distance');
echo "Student distance validation, exact signed adjustment and dated tariff history passed.\n";


$timeline=\ServiceYar\Domain\EffectiveDatedFinancialTimeline::class;
$assignments=[
 ['service_id'=>11,'effective_from'=>'2026-09-23','effective_to'=>'2026-10-22'],
 ['service_id'=>12,'effective_from'=>'2026-10-23','effective_to'=>null]
];
verify($timeline::assignmentOn($assignments,'2026-10-22')['service_id']===11,'Historical service selected by date');
verify($timeline::assignmentOn($assignments,'2026-10-23')['service_id']===12,'Successor service selected by date');
verify($timeline::assignmentOn($assignments,'2026-09-22')===null,'No fabricated assignment before actual start');
$rows=[
 ['from'=>'2026-09-23','to'=>'2026-10-23','serviceId'=>11,'driverId'=>5,'parentMonthly'=>9000000,'driverMonthly'=>6000000,'denominator'=>30,'evidence'=>'synthetic six-km rate'],
 ['from'=>'2026-10-23','to'=>'2026-11-07','serviceId'=>12,'driverId'=>5,'parentMonthly'=>12000000,'driverMonthly'=>8000000,'denominator'=>30,'evidence'=>'synthetic seven-km rate'],
 ['from'=>'2026-11-07','to'=>'2026-11-22','serviceId'=>12,'driverId'=>6,'parentMonthly'=>15000000,'driverMonthly'=>10000000,'denominator'=>30,'evidence'=>'synthetic replacement rate']
];
$result=$timeline::pricePartition('2026-09-23','2026-11-22',$rows);
verify($result['servedDays']===60&&$result['parentIrr']===22500000,'Independent parent rate across service boundaries');
verify($result['driverGrossIrr']===[5=>10000000,6=>5000000],'Exact driver totals across transfer and replacement');
$rows[2]['from']='2026-11-06';
try{$timeline::pricePartition('2026-09-23','2026-11-22',$rows);throw new RuntimeException('Duplicate service day accepted');}
catch(AuthException $e){verify($e->codeName==='INCOMPLETE_FINANCIAL_PARTITION','Duplicate day rejected');}
$rows[2]['from']='2026-11-08';
try{$timeline::pricePartition('2026-09-23','2026-11-22',$rows);throw new RuntimeException('Undocumented gap accepted');}
catch(AuthException $e){verify($e->codeName==='INCOMPLETE_FINANCIAL_PARTITION','Undocumented gap rejected');}
$small=[
 ['from'=>'2026-10-23','to'=>'2026-10-24','serviceId'=>11,'driverId'=>5,'parentMonthly'=>1,'driverMonthly'=>1,'denominator'=>3,'evidence'=>'synthetic'],
 ['from'=>'2026-10-24','to'=>'2026-10-25','serviceId'=>12,'driverId'=>5,'parentMonthly'=>1,'driverMonthly'=>1,'denominator'=>3,'evidence'=>'synthetic']
];
$result=$timeline::pricePartition('2026-10-23','2026-10-25',$small);
verify($result['parentExact']==='2/3'&&$result['parentIrr']===1&&$result['driverGrossIrr'][5]===1,'Round once after exact accumulation');
