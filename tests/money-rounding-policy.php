<?php
declare(strict_types=1);
foreach (['Math/FractionOverflowGuard','Math/Fraction','MoneyRoundingPolicy'] as $class)
    require_once __DIR__.'/../backend/src/Domain/'.$class.'.php';
use ServiceYar\Domain\Math\Fraction as F;
use ServiceYar\Domain\MoneyRoundingPolicy as R;
function eq(mixed $actual,mixed $expected,string $name):void {
    if($actual!==$expected)throw new RuntimeException($name.': '.var_export($actual,true).' != '.var_export($expected,true));
}
foreach([[1,2,1],[-1,2,-1],[0,1,0],[1,3,0],[-1,3,0],[5,2,3],[-5,2,-3],[PHP_INT_MAX,1,PHP_INT_MAX],[-PHP_INT_MAX,1,-PHP_INT_MAX]] as [$n,$d,$expected])
    eq(R::roundFinal(new F($n,$d)),$expected,'final rounding');
$cases=[
    [[2,2,2],3,[1,1,0]],
    [[-2,-2,-2],3,[0,-1,-1]],
    [[-2,0,2],3,[-1,0,1]],
    [[1,2,0],3,[0,1,0]],
    [[0,0,0],3,[0,0,0]],
    [[-1,-1,0],2,[0,-1,0]],
    [[1,0,0],2,[1,0,0]],
];
foreach($cases as [$numerators,$den,$expected]){
    $parts=array_map(static fn($n)=>new F($n,$den),$numerators);
    $total=new F(array_sum($numerators),$den);
    eq(R::allocateRemainder($parts,$total),$expected,'signed largest remainder');
    $actual=R::allocateRemainder(array_reverse($parts,true),$total);
    ksort($actual);
    eq($actual,$expected,'insertion-order independence');
    eq(array_sum($actual),R::roundFinal($total),'conservation');
}
eq(R::allocateRemainder(['z'=>new F(1,2),'a'=>new F(1,2)],new F(1)),['z'=>0,'a'=>1],'stable string key tie');
eq(R::allocateRemainder([new F(PHP_INT_MAX)],new F(PHP_INT_MAX)),[PHP_INT_MAX],'large exact value');
eq(R::allocateRemainder([new F(-PHP_INT_MAX)],new F(-PHP_INT_MAX)),[-PHP_INT_MAX],'large negative value');
foreach([static fn()=>R::allocateToTarget([new F(1)],0),static fn()=>R::allocateToTarget([new F(1)],2)] as $invalid){
    try{$invalid();}catch(LogicException $e){continue;}
    throw new RuntimeException('Invalid target accepted');
}
try{R::allocateToTarget([new F(PHP_INT_MAX),new F(1)],PHP_INT_MAX);throw new RuntimeException('Overflow accepted');}
catch(OverflowException $e){}
echo "FIN-01/02 rounding unit vectors passed\n";
