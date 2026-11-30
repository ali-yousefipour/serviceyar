<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Domain\ContractBilling;
use ServiceYar\Domain\SchoolServiceContractImpact as Impact;
function verifyImpact(bool $pass,string $label):void{if(!$pass)throw new RuntimeException($label);}
$year='1405-1406';
$dates=ContractBilling::defaults($year,false);$monthly=2000000;
$full=ContractBilling::quote($year,$dates['startDate'],$dates['endDate'],$monthly);
$last=(new DateTimeImmutable($dates['startDate']))->modify('+40 days')->format('Y-m-d');
$verified=['status'=>'single_contract','canEstimate'=>true,'contract'=>[
 'contract_id'=>71,'invoice_id'=>91,'academic_year'=>$year,
 'start_date'=>$dates['startDate'],'end_date'=>$dates['endDate'],
 'contract_amount'=>$full['amount'],'original_invoice_amount'=>$full['amount']
]];
$impact=Impact::estimate($verified,$monthly,$last);
$next=(new DateTimeImmutable($last))->modify('+1 day')->format('Y-m-d');
$expected=ContractBilling::quote($year,$next,$dates['endDate'],$monthly);
verifyImpact($impact['verified']===true,'Verified existing contract basis');
verifyImpact($impact['unservedDays']===$expected['days'],'Remaining service day count preserves Jalali contract rules');
verifyImpact($impact['illustrativeUnservedValueIrr']===$expected['amount'],'Unused service basis derived from signed matching monthly rate');
verifyImpact($impact['refundPolicy']==='manual_review_required','No automatic refund authorization');
$mismatch=$verified;$mismatch['contract']['original_invoice_amount']+=1000;
$fail=Impact::estimate($mismatch,$monthly,$last);
verifyImpact($fail['verified']===false&&$fail['illustrativeUnservedValueIrr']===null,'Rate/document mismatch cannot generate a credit estimate');
$missing=Impact::estimate(['status'=>'no_verified_contract','canEstimate'=>false,'contract'=>null],$monthly,$last);
verifyImpact($missing['verified']===false&&$missing['illustrativeUnservedValueIrr']===null,'Missing contract cannot invent a refund');
echo "School service contract evidence preview passed.\n";
