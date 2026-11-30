<?php
declare(strict_types=1);
require_once __DIR__.'/../backend/src/Domain/MoneyRoundingPolicy.php';
require_once __DIR__.'/../backend/src/Domain/PayrollEngine.php';
use ServiceYar\Domain\PayrollEngine;
$gross=[1=>67681932,2=>84882769,3=>75285324,4=>153437333,5=>74412693,6=>0];
$exact=PayrollEngine::exact($gross[1]);
if($exact['insurance_deduction']!==67681932*78||$exact['total_deductions']!==67681932*188)
    throw new RuntimeException('Intermediate rounding detected');
$rows=PayrollEngine::finalize($gross);
foreach($rows as $id=>$row){
    $parts=$row['supervision_deduction']+$row['coordination_deduction']+$row['overhead_deduction']+$row['insurance_deduction'];
    if($parts!==$row['total_deductions']||$row['net_earned']+$parts!==$gross[$id])
        throw new RuntimeException('Unbalanced payroll row');
    if(abs($row['net_earned']-$gross[$id]*0.812)>=1)throw new RuntimeException('Rounding drift');
}
if(array_sum(array_column($rows,'total_deductions'))!==(int)round(array_sum($gross)*0.188))
    throw new RuntimeException('Unbalanced batch');
echo "Exact payroll policy and final allocation: OK\n";
