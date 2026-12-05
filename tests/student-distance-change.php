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
$periods=[['id'=>1,'old_class'=>1,'new_class'=>1,'effective_date'=>'2026-11-16',
    'decision_snapshot'=>json_encode(['source'=>'student_distance','oldDistanceKm'=>5,'input'=>['distanceKm'=>3]])]];
$weights=Dates::tariffWeights('2026-11-01','2026-11-30',$periods,1,3);
verify(count($weights)===2&&$weights[0]['distance']===5&&abs($weights[0]['share']-.5)<1e-10,'Original distance retained before boundary');
verify($weights[1]['distance']===3&&abs($weights[1]['share']-.5)<1e-10,'New distance starts inclusively');
$prior=Dates::tariffWeights('2026-10-01','2026-10-31',$periods,1,3);
verify(count($prior)===1&&$prior[0]['distance']===5,'Historical report never borrows current distance');
echo "Student distance validation, exact signed adjustment and dated tariff history passed.\n";
