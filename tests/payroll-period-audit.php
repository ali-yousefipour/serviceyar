<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Domain\PayrollPeriodAudit as A;
$posted=[['driver_id'=>1,'earned'=>'1000.00','supervision_deduction'=>30,'coordination_deduction'=>10,'overhead_deduction'=>70,'insurance_deduction'=>78,'total_deductions'=>188,'net_earned'=>812]];
$reference=[array_combine(A::COLUMNS,[1,1000,30,10,70,78,188,812])];
function check(bool $ok):void{if(!$ok)throw new RuntimeException('Audit assertion failed');}
check(A::compare($posted,$reference)['pass']);
$reference[0]['driver_id']=2;
$r=A::compare($posted,$reference);check(!$r['pass']&&$r['mismatchCount']===2&&$r['totals']['gross_irr']['delta']===0);
$reference[0]['driver_id']=1;$reference[0]['insurance_irr']=77;$reference[0]['deductions_irr']=187;$reference[0]['net_irr']=813;
$r=A::compare($posted,$reference);check(!$r['pass']&&$r['differences'][0]['delta']['net_irr']===-1);
foreach([[],[$reference[0],$reference[0]],[array_replace($reference[0],['gross_irr'=>'1000.5'])],[array_replace($reference[0],['net_irr'=>999])]] as $bad){
    $rejected=false;try{A::compare($posted,$bad);}catch(InvalidArgumentException $e){$rejected=true;}check($rejected);
}
echo "Independent payroll period audit PASS\n";
