<?php
declare(strict_types=1);
require __DIR__.'/payroll-authorized-basis.php';
require __DIR__.'/../backend/src/Domain/PayrollAuthorizationReview.php';
require __DIR__.'/../backend/src/Domain/PayrollDatedTariffPolicy.php';
use ServiceYar\Domain\PayrollDatedTariffPolicy as Policy;
use ServiceYar\Domain\PayrollAuthorizedBasis as Basis;

$row=$rows[0];$row['service_details'][0]['members'][0]['activeDays']=3;
$row['service_details'][0]['members'][0]['earnedGross']=3000000;
$row['earned']=29250000;$row['gross_earned']=29250000;$row['total_deductions']=0;
$row['net_earned']=29250000;$row['balance']=29249900;
$saved=$approved;
$plans=Policy::proposals([$row],[7=>$approved[7]]);
check(count($plans)===1);
check($plans[0]['beforeGrossRials']===67681932);
check($plans[0]['grossRials']===29250000&&$plans[0]['netRials']===29250000);
check($plans[0]['paidRials']===100&&$plans[0]['balanceRials']===29249900);
check($plans[0]['grossRials']===$plans[0]['deductionsRials']+$plans[0]['netRials']);
check($approved===$saved); // No rescaling, deleting or editing original decisions.
$row['service_details'][0]['members'][0]['id']=999;
check(count(Policy::proposals([$row],[7=>$approved[7]]))===1); // Added/removed membership is computed by the engine.
check(Policy::proposals($rows,$approved)===[]);
$unchanged=$rows[0];$unchanged['gross_earned']=56250000;$unchanged['total_deductions']=0;
$unchanged['net_earned']=56250000;$unchanged['balance']=56249900;
$included=Policy::proposals([$unchanged],[7=>$approved[7]],[7]);
check(count($included)===1&&$included[0]['previouslyReconfirmed']===true);
check($included[0]['beforeGrossRials']===67681932&&$included[0]['grossRials']===56250000);
check(Policy::proposals([$unchanged],[7=>$approved[7]],[99])===[]);
try{Policy::proposals([], [7=>$approved[7]]);throw new RuntimeException('Missing ownership accepted');}
catch(\ServiceYar\Auth\AuthException $e){check($e->codeName==='DATED_PAYROLL_DRIVER_MISSING');}

class ArchiveStatement extends PDOStatement {
    public function __construct(private array $rows){}
    public function execute(?array $params=null):bool{return true;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{return $this->rows;}
}
class ArchivePDO extends PDO {
    public function __construct(private array $rows){}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new ArchiveStatement($this->rows);}
}
$old=$approved[7]+['driver_id'=>'7'];
$db=new ArchivePDO([['driver_id'=>'7','reference_share'=>'56250000','members_json'=>json_encode([
    'mode'=>'dated_tariff_v1','archivedDecision'=>$old,'transitionReason'=>'approved dated tariff policy']),
    'evidence_reference'=>'original approval']]);
check(Basis::load($db,1,'2026-10-23','2026-11-21')[7]['retired_to_dated_tariff']===true);
check(Basis::load($db,1,'2026-10-23','2026-11-21',true)[7]===$old);
check(Basis::staleConflicts([],Basis::load($db,1,'2026-10-23','2026-11-21'))===[]);
// Anchor a retired driver while retaining exactly the other driver's original
// largest-remainder deduction, even though its former neighbour is now raw.
$rr=$rows;$aa=$approved;
$rr[1]=$rr[0];$rr[1]['id']=8;$aa[8]=$aa[7];
$rr[1]['service_details'][0]['members'][0]['earnedGross']=30000001;
$rr[1]['earned']=56250001;$rr[1]['service_details'][0]['earnedGross']=56250001;
$aa[8]['reference_share']=56250001;$aa[8]['members'][0]['referenceEarned']=30000001;$aa[8]['members'][0]['gross']=36000001;
$both=Basis::apply($rr,$aa);$aa[7]['retired_to_dated_tariff']=true;
$rr[0]['earned']=1; // No longer needs to match the retired estimate.
$one=Basis::apply($rr,$aa);
foreach(['net_earned','total_deductions','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction'] as $key)
    check($one[1][$key]===$both[1][$key]);
echo "Dated tariff transition preserves archived decisions, exact engine results, payments and membership evidence: OK\n";
