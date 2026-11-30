<?php
declare(strict_types=1);
foreach (['Math/FractionOverflowGuard','Math/Fraction','MoneyRoundingPolicy',
          'GrossResolver','PayrollEngine','PayrollShadowMode'] as $name)
    require_once dirname(__DIR__).'/backend/src/Domain/'.$name.'.php';

use ServiceYar\Domain\PayrollEngine;
use ServiceYar\Domain\PayrollShadowMode;

$gross=[1=>67681932,2=>84882769,3=>75285324,4=>153437333,5=>74412693,6=>0];
$reference=PayrollEngine::finalize($gross);
$rows=[];
foreach($gross as $id=>$amount){
    $taxi=$id===1;
    $rows[]=['driver_id'=>$id,'gross'=>$amount,
        'source'=>$taxi?'taxi':'agency',
        'components'=>[['monthly'=>$amount,'days'=>30,'period'=>30]],
        'expected_deductions'=>$taxi?0:$reference[$id]['total_deductions'],
        'expected_net'=>$taxi?$amount:$reference[$id]['net_earned']];
}
$result=PayrollShadowMode::compare($rows);
if($result['summary']['drivers']!==6||$result['summary']['unexplained']!==0
    ||$result['summary']['intentional_policy_changes']!==1||$result['can_promote'])
    throw new RuntimeException('Shadow must classify the known taxi exemption and reject incomplete coverage');
if($result['rows'][0]['new_deductions']!==$reference[1]['total_deductions'])
    throw new RuntimeException('Wrong single-deduction comparison');

$rows[1]['expected_net']++;
$rows[1]['expected_deductions']--;
$result=PayrollShadowMode::compare($rows);
if($result['summary']['unexplained']===0)
    throw new RuntimeException('Unexpected differences must not be accepted');
foreach([['driver_id'=>1],['driver_id'=>0,'gross'=>0]] as $invalid){
    try{PayrollShadowMode::compare([$invalid]);}
    catch(InvalidArgumentException $exception){continue;}
    throw new RuntimeException('Incomplete shadow evidence was accepted');
}
echo "Read-only payroll shadow mode classifications: OK\n";
