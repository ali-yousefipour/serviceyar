<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Domain\ServiceTemporaryDrivers;
use ServiceYar\Domain\PayrollHistoricalAssignments;
use ServiceYar\Auth\AuthException;
function assertTmp(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
$history=[['effective_from'=>'2026-11-01','effective_to'=>'2026-11-19'],['effective_from'=>'2026-11-23','effective_to'=>null]];
$sub=[['effective_from'=>'2026-11-10','effective_to'=>'2026-11-14','original_driver_id'=>10,'temporary_driver_id'=>20,'temporary_monthly_irr'=>1200000]];
$segments=ServiceTemporaryDrivers::segments('2026-11-01','2026-11-30',$history,$sub,10,1000000);
assertTmp(count($segments)===6,'Expected driver change / no-service / return segments');
assertTmp($segments[1]===['from'=>'2026-11-10','to'=>'2026-11-14','driverId'=>20,'monthlyIrr'=>1200000],'Temporary driver window');
$amounts=PayrollHistoricalAssignments::amounts($segments,30,[]);
assertTmp($amounts[10]['days']===22&&$amounts[10]['amount']===733333,'Original driver served days');
assertTmp($amounts[20]['days']===5&&$amounts[20]['amount']===200000,'Temporary driver independent gross');
$none=array_values(array_filter($segments,static fn($x)=>$x['driverId']===0));
assertTmp(count($none)===1&&$none[0]['from']==='2026-11-20'&&$none[0]['to']==='2026-11-22','Zero-pay gap');
try{ServiceTemporaryDrivers::segments('2026-11-01','2026-11-30',$history,[array_replace($sub[0],['effective_from'=>'2026-11-20','effective_to'=>'2026-11-21'])],10,1000000);throw new RuntimeException('Out-of-service accepted');}catch(AuthException $e){assertTmp($e->codeName==='TEMPORARY_DRIVER_OUTSIDE_SERVICE','Rejected out-of-service');}
try{ServiceTemporaryDrivers::segments('2026-11-01','2026-11-30',$history,[array_replace($sub[0],['original_driver_id'=>30])],10,1000000);throw new RuntimeException('Stale owner accepted');}catch(AuthException $e){assertTmp($e->codeName==='TEMPORARY_DRIVER_OWNER_CHANGED','Rejected changed original');}
echo "Temporary-driver segment allocation passed.\n";
