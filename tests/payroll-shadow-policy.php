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
$fractional=PayrollEngine::finalize([
    11=>new \ServiceYar\Domain\Math\Fraction(100,3),
    12=>new \ServiceYar\Domain\Math\Fraction(100,3),
    13=>new \ServiceYar\Domain\Math\Fraction(100,3)
]);
$fractionalRecords=[];
foreach($fractional as $id=>$values){
    $fractionalRecords[]=[
        'driver_id'=>$id,'source'=>'agency','gross'=>$values['gross_earned'],
        'expected_deductions'=>$values['total_deductions'],'expected_net'=>$values['net_earned'],
        'components'=>[['monthly'=>100,'days'=>1,'period'=>3]]
    ];
}
$fractionReport=PayrollShadowMode::compare($fractionalRecords);
if($fractionReport['summary']['gross']!==100||$fractionReport['summary']['unexplained']!==0)
    throw new RuntimeException('Fractional gross was rounded before final batch allocation');

$observations=[];
foreach($rows as $record){
    $observations[]=[
        'id'=>$record['driver_id'],
        'estimate_requires_confirmation'=>true,
        'gross_earned'=>$record['gross'],
        'net_earned'=>$record['expected_net'],
        'total_deductions'=>$record['expected_deductions'],
        'service_details'=>[['feeSource'=>$record['source'],
            'monthlyGross'=>$record['gross'],'earnedGross'=>$record['gross'],
            'deductibleGross'=>$record['source']==='taxi'?0:$record['gross'],'days'=>30]]
    ];
}
$operational=PayrollShadowMode::probeOperational($observations);
if($operational['can_promote']!==false
    ||$operational['provenance']!=='operational_aggregates_not_verified_source_fixture'
    ||$operational['summary']['drivers']!==count($observations)-1
    ||$operational['summary']['skipped']!==1)
    throw new RuntimeException('Operational-only observations were incorrectly promoted');
$observations[0]['service_details'][0]['days']=15;
$skip=PayrollShadowMode::probeOperational($observations);
if($skip['summary']['skipped']!==1)
    throw new RuntimeException('Ambiguous partial-day aggregates must not enter exact shadow comparison');
// An agency-labelled service may contain taxi students.
$mixed=$observations[1];
$mixed['service_details'][0]['deductibleGross']=0;
if(PayrollShadowMode::probeOperational([$mixed])['summary']['skipped']!==1)
    throw new RuntimeException('Mixed-source service was accepted as fully deductible');
unset($mixed['service_details'][0]['deductibleGross']);
if(PayrollShadowMode::probeOperational([$mixed])['summary']['skipped']!==1)
    throw new RuntimeException('Missing deductible provenance was accepted');
$evidencePath=__DIR__.'/fixtures/payroll-129-rows-anonymized.json';
$evidence=json_decode(file_get_contents($evidencePath),true,512,JSON_THROW_ON_ERROR);
if(($evidence['metadata']['independently_verified_identity']??null)!==false
    ||($evidence['metadata']['fee_source_verified']??null)!==false)
    throw new RuntimeException('Uploaded anonymized rows must be marked as source-unverified');
$verified=PayrollShadowMode::compare($evidence['items']);
if($verified['summary']['drivers']!==129
   ||$verified['summary']['gross']!==13390714045
   ||$verified['summary']['deductions']!==2517454240
   ||$verified['summary']['net']!==10873259805
   ||$verified['summary']['unexplained']!==0
   ||$verified['can_promote']!==false)
    throw new RuntimeException('Real 129-row Excel arithmetic must reconcile while promotion remains blocked');
$uncheckedWithPositiveGross=0;
foreach($evidence['items'] as $row){
    if($row['gross']>0&&$row['legacy_deductions']===0){
        $uncheckedWithPositiveGross++;
        if($row['expected_deductions']<=0)
            throw new RuntimeException('Positive earnings were left exempt in 18.8 percent comparison');
    }
}
if($uncheckedWithPositiveGross<1)
    throw new RuntimeException('Audit fixture lost the zero-deduction salary anomaly');
// Row 21 was entirely exempt in both original exports, despite 205625000 IRR
// being displayed as gross. Its proposed 18.8% withholding is 38657500.
if($evidence['items'][20]['gross']!==205625000
   ||$evidence['items'][20]['legacy_deductions']!==0
   ||$evidence['items'][20]['expected_deductions']!==38657500)
    throw new RuntimeException('Known zero-deduction export regression');
$legacyTotal=array_sum(array_column($evidence['items'],'legacy_deductions'));
if($legacyTotal!==2211964045)
    throw new RuntimeException('Legacy 129-row deduction evidence was modified');
foreach($evidence['items'] as $row){
    if($row['legacy_net']+$row['legacy_deductions']!==$row['gross']
       ||$row['expected_net']+$row['expected_deductions']!==$row['gross'])
        throw new RuntimeException('One driver has an inconsistent gross/net/deduction identity');
}
echo "Read-only payroll shadow mode classifications: OK\n";
