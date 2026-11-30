<?php
declare(strict_types=1);
require __DIR__.'/../backend/src/Auth/AuthException.php';
foreach(['Math/FractionOverflowGuard','Math/Fraction','MoneyRoundingPolicy','PayrollEngine','PayrollAuthorizedBasis'] as $class)
    require __DIR__.'/../backend/src/Domain/'.$class.'.php';
use ServiceYar\Domain\PayrollAuthorizedBasis as B;
use ServiceYar\Auth\AuthException;
function check($x){if(!$x)throw new RuntimeException('Authorized payroll regression');}
$rows=[['id'=>7,'earned'=>56250000,'paid'=>100,'estimate_requires_confirmation'=>true,'service_details'=>[
 ['serviceId'=>4,'studentCount'=>2,'monthlyGross'=>56250000,'earnedGross'=>56250000,'members'=>[
  ['id'=>8,'earnedGross'=>30000000,'activeDays'=>30,'serviceDays'=>30,'periodDiscount'=>0,'feeSource'=>'taxi'],
  ['id'=>9,'earnedGross'=>26250000,'activeDays'=>30,'serviceDays'=>30,'periodDiscount'=>0,'feeSource'=>'taxi']
 ]]
]],['id'=>8,'earned'=>0,'paid'=>0,'service_details'=>[]]];
$approved=[7=>['reference_share'=>56250000,'evidence_reference'=>'test approval','members'=>[
 ['serviceId'=>4,'studentId'=>8,'referenceEarned'=>30000000,'activeDays'=>30,'serviceDays'=>30,'periodDiscount'=>0,'feeSource'=>'taxi','gross'=>36000000],
 ['serviceId'=>4,'studentId'=>9,'referenceEarned'=>26250000,'activeDays'=>30,'serviceDays'=>30,'periodDiscount'=>0,'feeSource'=>'taxi','gross'=>31681932]
]],8=>['reference_share'=>0,'evidence_reference'=>'test approval','members'=>[]]];
$out=B::apply($rows,$approved);
check($out[0]['gross_earned']===67681932&&$out[0]['total_deductions']===12724203&&$out[0]['net_earned']===54957729);
check($out[0]['paid']===100&&$out[0]['balance']===54957629&&$out[1]['net_earned']===0);
$members=$out[0]['service_details'][0]['members'];$sum=0;
foreach($members as $m){$d=array_sum($m['authorizedDeductions']);check($d<=$m['earnedGross']);$sum+=$d;}
check($sum===12724203&&array_sum(array_column($members,'earnedGross'))===67681932);
check(B::apply($rows,[])===$rows);
$rows[0]['service_details'][0]['members'][0]['activeDays']=29;
try{B::apply($rows,$approved);throw new RuntimeException('Changed assignment accepted');}
catch(AuthException $e){check($e->codeName==='AUTHORIZED_PAYROLL_BASIS_STALE');}
$issues=B::staleConflicts($rows,$approved);
check(count($issues)===2);
foreach($issues as $issue){
    check($issue['reasonCode']==='AUTHORIZED_PAYROLL_BASIS_STALE');
    check($issue['affectedDriverIds']===[7]);
}
$rows[0]['service_details'][0]['members'][0]['activeDays']=30;
check(B::staleConflicts($rows,$approved)===[]);
$missing=B::staleConflicts([], $approved);
check(count($missing)===3);
check($missing[0]['driverId']===7);
echo "Authorized payroll gross and allocation: OK\n";
