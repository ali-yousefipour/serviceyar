<?php
declare(strict_types=1);
require __DIR__.'/payroll-authorized-basis.php';
require __DIR__.'/../backend/src/Domain/PayrollAuthorizationReview.php';
use ServiceYar\Domain\PayrollAuthorizationReview as Review;
// Reapproval preserves independent approved gross, never scales it from today's tariff.
$rows[0]['earned']=56250001;
$rows[0]['service_details'][0]['earnedGross']=56250001;
$rows[0]['service_details'][0]['members'][0]['earnedGross']=30000001;
$rows[0]['service_details'][0]['members'][0]['activeDays']=30;
$proposal=Review::proposal($rows[0],$approved[7]);
$differences=Review::differences($rows[0],$approved[7]);
check(count($differences)===2);
check($differences[0]['field']==='referenceShare');
check(Review::differences(null,$approved[7])[0]['field']==='driverMissing');
$diagnosticRows=$rows[0];$diagnosticRows['service_details'][0]['members'][0]['id']=999;
$diagnosticFields=array_column(Review::differences($diagnosticRows,$approved[7]),'field');
check(in_array('memberAdded',$diagnosticFields,true)&&in_array('memberRemoved',$diagnosticFields,true));
check($proposal['grossRials']===$out[0]['gross_earned']);
check($proposal['netRials']===$out[0]['net_earned']);
check($proposal['deductionsRials']===$out[0]['total_deductions']);
check($proposal['grossRials']===$proposal['netRials']+$proposal['deductionsRials']);
check($proposal['decision']['members'][0]['gross']===36000000);
check(count($proposal['changes'])===2);
check($approved[7]['members'][0]['activeDays']===30);
check($proposal['paidRials']===100);
// Even when driver totals are unchanged, changing service entitlement or
// deduction source must never be dismissed through gross reconfirmation.
foreach(['activeDays'=>29,'serviceDays'=>29,'periodDiscount'=>1,'feeSource'=>'agreement'] as $field=>$value){
    $r=$rows[0];$r['service_details'][0]['members'][0][$field]=$value;
    try{Review::proposal($r,$approved[7]);throw new RuntimeException('Entitlement change accepted: '.$field);}
    catch(\ServiceYar\Auth\AuthException $e){check($e->codeName==='AUTHORIZATION_ENTITLEMENT_CHANGED');}
}
foreach(['added','removed','incomplete','duplicate'] as $case){
    $r=$rows[0];$a=$approved[7];
    if($case==='added')$r['service_details'][0]['members'][0]['id']=999;
    if($case==='removed'){$r['service_details'][0]['members']=[];$r['service_details'][0]['studentCount']=0;}
    if($case==='incomplete')unset($r['service_details'][0]['members'][0]['activeDays']);
    if($case==='duplicate')$a['members'][]=$a['members'][0];
    try{Review::proposal($r,$a);throw new RuntimeException('Unsafe review accepted: '.$case);}
    catch(\ServiceYar\Auth\AuthException $e){check($e->status===409);}
}
echo "Documented authorization review preserves approved amounts and rejects missing evidence: OK\n";
