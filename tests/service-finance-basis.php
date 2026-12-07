<?php
declare(strict_types=1);
require __DIR__.'/../backend/src/Auth/AuthException.php';
require __DIR__.'/../backend/src/Domain/ServiceFinancialBasis.php';
foreach (['Math/FractionOverflowGuard','Math/Fraction','MoneyRoundingPolicy','PayrollEngine','EffectiveDatedFinancialTimeline'] as $dependency)
    require_once __DIR__.'/../backend/src/Domain/'.$dependency.'.php';
require __DIR__.'/../backend/src/Domain/DriverDeductionPolicy.php';
require __DIR__.'/../backend/src/Domain/FinancialRules.php';
require __DIR__.'/../backend/src/Domain/VehicleClassEffectiveDates.php';
require __DIR__.'/../backend/src/Domain/StudentDiscountMath.php';

use ServiceYar\Domain\ServiceFinancialBasis as Finance;
use ServiceYar\Domain\DriverDeductionPolicy as Deductions;
use ServiceYar\Auth\AuthException;

function same(mixed $want,mixed $got,string $message): void {
    if($want!==$got)throw new RuntimeException($message.': '.json_encode([$want,$got]));
}
same(30000000,Finance::prorate(30000000,30),'Full month');
same(15000000,Finance::prorate(30000000,15),'Half month');
same(0,Finance::prorate(30000000,0),'No service');
same(9999999,Finance::prorate(29999997,10),'Precise thirty-day pro rata');
foreach([-1,31] as $invalid) {
    try{Finance::prorate(1000000,$invalid);throw new RuntimeException('Expected rejection');}
    catch(AuthException $e){same('INVALID_SERVICE_DAYS',$e->codeName,'Days boundaries');}
}
$policy=Deductions::calculate(100000000,Deductions::DEFAULTS);
same(3000000,(int)$policy['supervision_deduction'],'Supervision 3%');
same(1000000,(int)$policy['coordination_deduction'],'Coordination 1%');
same(7000000,(int)$policy['overhead_deduction'],'Overhead 7%');
same(7800000,(int)$policy['insurance_deduction'],'Insurance 7.8%');
same(18800000,(int)$policy['total_deductions'],'Combined 18.8%');
same(81200000,(int)$policy['net_earned'],'Net from driver gross');
$quote=\ServiceYar\Domain\FinancialRules::calculate(['mode'=>'fixed','baseAmount'=>100000000,'deductionPercent'=>18.8],['days'=>22]);
same(100000000,$quote['driverGross'],'Calculator gross must be the recorded work amount');
same(81200000,$quote['driverNet'],'Calculator legacy net fixture');
$payroll=Deductions::calculate((float)$quote['driverGross'],Deductions::DEFAULTS);
same(81200000,(int)$payroll['net_earned'],'Payroll deducts exactly once from recorded gross');
$half=Deductions::calculate((float)Finance::prorate($quote['driverGross'],15),Deductions::DEFAULTS);
same(40600000,(int)$half['net_earned'],'Half-month deduction applied once');
$custom=Deductions::calculate((float)$quote['driverGross'],['supervision'=>2.0,'coordination'=>0.0,'overhead'=>5.0,'insurance'=>3.0]);
same(90000000,(int)$custom['net_earned'],'Agency-specific rates override defaults');
same(0.0,Deductions::deductibleBasis(10000000,'taxi'),'Taxi share must not be deducted again');
same(10000000.0,Deductions::deductibleBasis(10000000,'agency'),'Company fee basis retains existing settlement');
same(10000000.0,Deductions::deductibleBasis(10000000,'agreed'),'Agreed gross retains existing settlement');
$taxi=Deductions::settlement(10000000,Deductions::deductibleBasis(10000000,'taxi'),Deductions::DEFAULTS);
same(10000000,(int)$taxi['net_earned'],'Taxi share is the payable amount');
same(0,(int)$taxi['total_deductions'],'No duplicate taxi deduction');
$mixed=Deductions::settlement(30000000,20000000,Deductions::DEFAULTS);
same(26240000,(int)$mixed['net_earned'],'Mixed sources exempt taxi share only');
same(3760000,(int)$mixed['total_deductions'],'Mixed deductions reconcile');
$reported=Deductions::settlement(56250000,Deductions::deductibleBasis(56250000,'taxi'),Deductions::DEFAULTS);
same(56250000,(int)$reported['net_earned'],'Reported 56.25m taxi service must match payroll');
$example=Deductions::settlement(62500000,62500000,Deductions::DEFAULTS);
same(50750000,(int)$example['net_earned'],'Reported payroll example');
same(11750000,(int)$example['total_deductions'],'Reported deduction example');
$parent=Deductions::parentAllocation(10000000,Deductions::DEFAULTS);
same(1880000,$parent['totalSharesRials'],'Parent allocation is 18.8% of billed tuition');
same(8120000,$parent['remainingRials'],'Parent allocation reconciles exactly');
$edge=Deductions::calculate(2,['supervision'=>25.0,'coordination'=>25.0,'overhead'=>25.0,'insurance'=>25.0]);
same(2,(int)$edge['total_deductions'],'Rounded deductions must not exceed gross');
same(0,(int)$edge['net_earned'],'Net and deduction ledger reconcile');
$history=[['id'=>1,'effective_date'=>'2026-12-07','old_monthly_irr'=>1000000,'new_monthly_irr'=>2000000]];
same(100000,\ServiceYar\Domain\StudentDiscountMath::driverPeriodDiscount('2026-11-22','2026-12-06',30,2000000,$history,20000),'Discount in old-rate half uses old rate');
same(200000,\ServiceYar\Domain\StudentDiscountMath::driverPeriodDiscount('2026-12-07','2026-12-21',30,2000000,$history,20000),'Discount in new-rate half uses new rate');
same(300000,\ServiceYar\Domain\StudentDiscountMath::driverPeriodDiscount('2026-11-22','2026-12-21',30,2000000,$history,20000),'Full period uses both rates');
same(8.5,Finance::monthsOfStudent(['school_type'=>'دبستان','grade'=>'اول']),'Primary duration');
same(9.0,Finance::monthsOfStudent(['school_type'=>'متوسطه اول','grade'=>'1']),'Secondary precedence');
same(8.5,Finance::monthsOfStudent(['school_type'=>'غیردولتی','education_levels'=>'دبستان','grade'=>'اول']),'Private primary');
same(9.0,Finance::monthsOfStudent(['school_type'=>'غیردولتی','education_levels'=>'متوسطه دوره اول','grade'=>'اول']),'Private secondary');
same(9.0,Finance::monthsOfStudent(['education_levels'=>'ابتدایی، متوسطه','grade'=>'پایه ۷']),'Mixed school');
same(8.5,Finance::monthsOfStudent(['education_levels'=>'ابتدایی، متوسطه','grade'=>'۶']),'Mixed primary');
try{Finance::monthsOfStudent(['school_type'=>'غیردولتی']);throw new RuntimeException('Expected ambiguous grade rejection');}
catch(AuthException $e){same('EDUCATION_LEVEL_REQUIRED',$e->codeName,'Unknown stage');}
same(179051812,(int)round(21064919*Finance::monthsOfStudent(['education_levels'=>'دبستان'])),'Marina annual tariff');
same(203045796,(int)round(22560644*Finance::monthsOfStudent(['education_levels'=>'متوسطه'])),'Secondary annual tariff');
echo "Service financial basis and 30-day payroll contract passed\n";
