<?php
declare(strict_types=1);
/**
 * Read-only validation of an independently sourced 129-driver fixture:
 *   php tools/payroll-shadow-compare.php tests/fixtures/payroll-129-drivers.json
 *
 * Each row: driver_id, source, gross, expected_net, expected_deductions,
 * components: [{monthly,days,period,discount?}].
 * Fractional discounts are encoded as {num,den} to avoid JSON floats.
 * No database connection, mutations or auto-approval are performed.
 */
require __DIR__.'/../backend/src/bootstrap.php';

use ServiceYar\Domain\PayrollShadowMode;
use ServiceYar\Domain\Math\Fraction;

if(PHP_SAPI!=='cli')exit(2);
$source=$argv[1]??null;
if(!is_string($source)||!is_file($source)){
    fwrite(STDERR,"An authenticated, source-derived 129-driver payroll fixture is required.\n");
    exit(2);
}
$raw=file_get_contents($source);
if($raw===false||strlen($raw)>5_000_000)throw new RuntimeException('Invalid fixture size');
$decoded=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
$metadata=is_array($decoded['metadata']??null)?$decoded['metadata']:[];
$records=$decoded['items']??$decoded;
if(!is_array($records)||!array_is_list($records)||count($records)!==129)
    throw new RuntimeException('Fixture must contain exactly 129 audited driver entries');
foreach($records as &$record){
    if(!is_array($record)||!isset($record['components'])||!is_array($record['components']))
        throw new RuntimeException('Invalid fixture components');
    foreach($record['components'] as &$component){
        if(!is_array($component))throw new RuntimeException('Invalid component');
        if(isset($component['discount'])){
            $value=$component['discount'];
            if(!is_array($value)||!is_int($value['num']??null)||!is_int($value['den']??null))
                throw new RuntimeException('Discount must be an exact numerator/denominator');
            $component['discount']=new Fraction($value['num'],$value['den']);
        }
    }
    unset($component);
}
unset($record);
$report=PayrollShadowMode::compare($records);
if(($metadata['identity_type']??'')==='spreadsheet_row_number_only'
    ||($metadata['fee_source_verified']??true)===false
    ||($metadata['independently_verified_identity']??true)===false){
    $report['can_promote']=false;
    $report['promotion_blocker']='Driver identities / contractual rate sources are not verified';
}
$json=json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
echo $json."\n";
if(!$report['can_promote']){
    fwrite(STDERR,"Shadow promotion blocked: source totals, driver coverage or per-driver comparison failed.\n");
    exit(3);
}
