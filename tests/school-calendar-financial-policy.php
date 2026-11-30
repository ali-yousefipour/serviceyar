<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Domain\ContractBilling;
use ServiceYar\Domain\SchoolServiceCalendarPolicy as Policy;
function verifyCal(bool $pass,string $msg):void{if(!$pass)throw new RuntimeException($msg);}
$year='1405-1406';$defaults=ContractBilling::defaults($year,false);
$monthlyParent=2000000;$monthlyDriver=1000000;
$total=ContractBilling::quote($year,$defaults['startDate'],$defaults['endDate'],$monthlyParent);
$first=(new DateTimeImmutable($defaults['startDate']))->modify('+40 days')->format('Y-m-d');
$last=(new DateTimeImmutable($first))->modify('+3 days')->format('Y-m-d');
$b=['from'=>$first,'to'=>$last,'type'=>'school_closure'];
$student=['monthly_fee'=>$monthlyParent,'driver_base_monthly'=>$monthlyDriver];
$contract=['status'=>'single_contract','canEstimate'=>true,'contract'=>[
 'academic_year'=>$year,'contract_id'=>1,'invoice_id'=>2,
 'start_date'=>$defaults['startDate'],'end_date'=>$defaults['endDate'],
 'contract_amount'=>$total['amount'],'original_invoice_amount'=>$total['amount']
]];
$policy=['configured'=>true,'policyId'=>8,'parentCreditBps'=>5000,'driverReductionBps'=>10000];
$preview=Policy::estimate($b,$student,$policy,$contract);
$p=ContractBilling::quote($year,$first,$last,$monthlyParent)['amount'];
$d=ContractBilling::quote($year,$first,$last,$monthlyDriver)['amount'];
verifyCal($preview['status']==='financial_proposal_ready'&&$preview['requiresApproval'],'Policy prepares pending-only correction');
verifyCal($preview['parentCreditIrr']===-intdiv($p*5000+5000,10000),'Parent credit basis is prorated once');
verifyCal($preview['driverReductionIrr']===-$d,'Driver full reduction honors independent wage base');
$zero=Policy::estimate($b,$student,['parentCreditBps'=>0,'driverReductionBps'=>0],['status'=>'no_verified_contract','canEstimate'=>false]);
verifyCal($zero['status']==='no_financial_change'&&$zero['parentCreditIrr']===0,'No financial auto-change by default');
$mismatch=$contract;$mismatch['contract']['original_invoice_amount']+=10000;
$rejected=Policy::estimate($b,$student,$policy,$mismatch);
verifyCal($rejected['status']==='contract_not_reconciled'&&$rejected['parentCreditIrr']===null,'Incomplete signed evidence cannot create amendment');
echo "Calendar financial policy arithmetic and fail-closed preview passed.\n";
