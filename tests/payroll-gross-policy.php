<?php
declare(strict_types=1);
foreach (['Math/FractionOverflowGuard','Math/Fraction','MoneyRoundingPolicy','GrossResolver','PayrollEngine','OperationsService','PayrollDriverContractPeriod'] as $class)
    require_once __DIR__.'/../backend/src/Domain/'.$class.'.php';
use ServiceYar\Domain\Math\Fraction as F;
use ServiceYar\Domain\PayrollEngine as E;
use ServiceYar\Domain\MoneyRoundingPolicy as R;
function eq($actual,$expected):void {
    if($actual!==$expected)throw new RuntimeException(var_export([$actual,$expected],true));
}
// 128-bit limb fallback must preserve exact results without any float.
$guard=\ServiceYar\Domain\Math\FractionOverflowGuard::class;
eq($guard::chunkedToInt($guard::mulChunked(13390714045,39)),522237847755);
eq((string)(new F(PHP_INT_MAX,2))->add(new F(PHP_INT_MAX,2)),(string)PHP_INT_MAX.'/1');
$cancelled=$guard::addChunked($guard::mulChunked(PHP_INT_MAX,2),
    $guard::mulChunked(-PHP_INT_MAX,2));
eq($guard::chunkedToInt($cancelled),0);
$halved=$guard::divideChunked($guard::mulChunked(PHP_INT_MAX,2),2);
eq($halved['remainder'],0);
eq($guard::chunkedToInt($halved['quotient']),PHP_INT_MAX);
$maxSquared=$guard::mulChunked(PHP_INT_MAX,PHP_INT_MAX);
$maxRecovered=$guard::divideChunked($maxSquared,PHP_INT_MAX);
eq($maxRecovered['remainder'],0);
eq($guard::chunkedToInt($maxRecovered['quotient']),PHP_INT_MAX);
foreach(range(1,250) as $seed){
    $a=($seed*15791)%1000000;$b=($seed*8191)%1000000;
    $wide=$guard::mulChunked($a,$b);
    eq($guard::chunkedToInt($wide),$a*$b);
    $divisor=$seed%97+1;
    $division=$guard::divideChunked($wide,$divisor);
    eq($guard::chunkedToInt($division['quotient']),intdiv($a*$b,$divisor));
    eq($division['remainder'],($a*$b)%$divisor);
}
try{$guard::chunkedToInt($guard::mulChunked(PHP_INT_MAX,PHP_INT_MAX));}
catch(OverflowException $exception){$tooWide=true;}
if(empty($tooWide))throw new RuntimeException('Unrepresentable 128-bit fraction did not fail closed');
eq((string)(new F(13390714045))->mul(new F(39,500)),'104447569551/100');
eq((string)(new F(67681932))->div(new F(30)),'11280322/5');
eq((string)(new F(1))->div(new F(31)),'1/31');
eq((string)E::exact(new F(676819325,10))['insurance_deduction'],'1055838147/200');
eq((string)(new F(PHP_INT_MAX,7))->mul(new F(7,PHP_INT_MAX)),'1/1');
eq((new F(PHP_INT_MAX,PHP_INT_MAX-1))->compare(new F(PHP_INT_MAX-1,PHP_INT_MAX-2)),-1);
eq(R::roundFinal(new F(-5,2)),-3);
eq(R::roundFinal(new F(5,2)),3);
eq(R::roundFinal(new F(1,3)),0);
foreach ([fn()=>new F(1,0),fn()=>(new F(1))->div(new F(0))] as $invalid) {
    try {$invalid();} catch(InvalidArgumentException $e){continue;}
    throw new RuntimeException('Invalid fraction accepted');
}
foreach ([fn()=>(new F(PHP_INT_MAX))->add(new F(1)),fn()=>(new F(PHP_INT_MAX))->mul(new F(2)),fn()=>new F(PHP_INT_MIN)] as $overflow) {
    try {$overflow();} catch(OverflowException $e){continue;}
    throw new RuntimeException('Overflow accepted');
}
$gross=[1=>67681932,2=>84882769,3=>75285324,4=>153437333,5=>74412693,6=>0];
$rows=E::finalize($gross);
foreach($rows as $id=>$row){
    $parts=$row['supervision_deduction']+$row['coordination_deduction']+$row['overhead_deduction']+$row['insurance_deduction'];
    eq($parts,$row['total_deductions']);eq($row['net_earned']+$parts,$gross[$id]);
}
eq(array_sum(array_column($rows,'total_deductions')),R::roundFinal((new F(array_sum($gross)))->mul(new F(188,1000))));
// Synthetic load test ONLY: this is not the 129-driver audited shadow
// fixture, and must never be used as evidence to promote payroll policy.
$synthetic=[1=>67681932,2=>84882769,3=>75285324,4=>153437333,5=>74412693];
foreach(range(6,15) as $id)$synthetic[$id]=0;
$remaining=13390714045-array_sum($synthetic);
$activeCount=129-count($synthetic);
$unit=intdiv($remaining,$activeCount);$extra=$remaining%$activeCount;
for($i=0;$i<$activeCount;$i++)$synthetic[$i+16]=$unit+($i<$extra?1:0);
$stress=E::finalize($synthetic);
eq(count($stress),129);
eq(array_sum(array_column($stress,'gross_earned')),13390714045);
eq(array_sum(array_column($stress,'total_deductions')),2517454240);
eq(array_sum(array_column($stress,'net_earned')),10873259805);
foreach($stress as $id=>$row){
    eq($row['gross_earned'],$row['net_earned']+$row['total_deductions']);
    eq($row['total_deductions'],$row['supervision_deduction']+
        $row['coordination_deduction']+$row['overhead_deduction']+$row['insurance_deduction']);
}
$whole=E::finalize([1=>13390714045])[1];
eq($whole['total_deductions'],2517454240);eq($whole['net_earned'],10873259805);
$control=E::finalize([1=>67681932])[1];
eq($control['total_deductions'],12724203);eq($control['net_earned'],54957729);
$components=E::calculateFromComponents([['monthly'=>100,'days'=>1,'period'=>31],['monthly'=>100,'days'=>2,'period'=>30,'discount'=>new F(1,3)]]);
eq((string)$components['gross'],'889/93');
$batch=E::finalize(array_fill(0,45,new F(100,31)));
eq(array_sum(array_column($batch,'total_deductions')),R::roundFinal(new F(846,31)));
foreach($batch as $row)eq(array_sum(array_intersect_key($row,array_flip(['supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction']))),$row['total_deductions']);

// The resolver keeps unrounded per-member earnings, including fractional days.
$resolved=\ServiceYar\Domain\GrossResolver::resolve([
    ['monthly'=>67681932,'days'=>1,'period'=>30],
    ['monthly'=>84882769,'days'=>0,'period'=>30],
    ['monthly'=>100,'days'=>2,'period'=>31,'discount'=>new F(1,31)]
]);
eq((string)$resolved['components'][0]['gross'],'11280322/5');
eq((string)$resolved['components'][1]['gross'],'0/1');
eq((string)$resolved['gross'],(string)((new F(67681932,30))->add((new F(200,31))->sub(new F(1,31)))));
foreach(range(1,10) as $index){
    eq((string)\ServiceYar\Domain\GrossResolver::resolve([['monthly'=>0,'days'=>30,'period'=>30]])['gross'],'0/1');
}
eq((string)\ServiceYar\Domain\GrossResolver::resolve([['monthly'=>153437333,'days'=>31,'period'=>31]])['gross'],'153437333/1');
foreach([['monthly'=>100,'days'=>32,'period'=>31],['monthly'=>100,'days'=>1,'period'=>30,'discount'=>new F(101)]] as $invalid){
    try{\ServiceYar\Domain\GrossResolver::resolve([$invalid]);}
    catch(InvalidArgumentException $e){continue;}
    throw new RuntimeException('Invalid driver gross component accepted');
}
$rates=['supervision'=>3000,'coordination'=>1000,'overhead'=>7000,'insurance'=>7800];
$posted=E::settlePosted(67681932,67681932,$rates);
eq($posted['total_deductions'],12724203);
eq($posted['net_earned'],54957729);
$mixed=E::settlePosted(3000,1000,$rates);
eq($mixed['net_earned'],2812);
eq($mixed['exempt_gross'],2000);
eq(E::settlePosted(100,0,$rates)['net_earned'],100);
eq(E::settlePosted(3,3,$rates)['total_deductions'],1);
$custom=E::settlePosted(10000,10000,['supervision'=>1234,'coordination'=>0,'overhead'=>0,'insurance'=>0]);
eq($custom['total_deductions'],123);

$contracts=\ServiceYar\Domain\PayrollDriverContractPeriod::class;
$periodFrom='2026-11-22';$periodTo='2026-12-21';
$sameCopies=[
    ['id'=>30,'start_date'=>'2026-09-23','end_date'=>'2027-06-21','amount'=>'785610000.00'],
    ['id'=>10,'start_date'=>'2026-09-23','end_date'=>'2027-06-21','amount'=>'0785610000'],
    ['id'=>20,'start_date'=>'2026-09-23','end_date'=>'2027-06-21','amount'=>'785610000']
];
$sameResolution=$contracts::resolve($sameCopies,$periodFrom,$periodTo);
eq($sameResolution['status'],'resolved');
eq($sameResolution['equivalentCount'],3);
eq((int)$sameResolution['contract']['id'],10);
$sameCurrentCoverage=[
    ['id'=>2,'start_date'=>'2026-09-23','end_date'=>'2027-06-05','amount'=>'844480000'],
    ['id'=>1,'start_date'=>'2026-09-23','end_date'=>'2027-06-20','amount'=>'844480000']
];
eq($contracts::resolve($sameCurrentCoverage,$periodFrom,$periodTo)['status'],'resolved');
eq($contracts::resolve([
    $sameCopies[0],['id'=>31,'start_date'=>'2026-09-23','end_date'=>'2027-06-22','amount'=>'785610000.01']
],$periodFrom,$periodTo)['status'],'ambiguous');
eq($contracts::resolve([
    $sameCopies[0],['id'=>31,'start_date'=>'2026-12-01','end_date'=>'2027-06-22','amount'=>'785610000']
],$periodFrom,$periodTo)['status'],'ambiguous');
eq($contracts::resolve([
    ['id'=>1,'start_date'=>'2026-09-23','end_date'=>'2026-10-22','amount'=>'1']
],$periodFrom,$periodTo)['status'],'none');
eq($contracts::resolve([
    ['id'=>1,'start_date'=>'not-a-date','end_date'=>'2027-06-22','amount'=>'1']
],$periodFrom,$periodTo)['status'],'ambiguous');
eq($contracts::resolve([
    ['id'=>1,'start_date'=>'2026-12-10','end_date'=>'2026-12-01','amount'=>'1']
],$periodFrom,$periodTo)['status'],'ambiguous');
eq($contracts::resolve([
    ['id'=>1,'start_date'=>'2027-01-10','end_date'=>'2027-01-01','amount'=>'1']
],$periodFrom,$periodTo)['status'],'none');
echo "Exact rational payroll tests passed\n";
