<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Domain\MonthlyStatementDriverAllocation as Allocation;

function checkAllocation(bool $ok,string $description):void
{
    if(!$ok)throw new RuntimeException($description);
}
$money=['driver_fee'=>9000000,'oversight_3pct'=>270000,'municipality_2_75pct'=>247500,
    'municipality_vat_10pct'=>24750,'road_police_0_25pct'=>22500,
    'education_1pct'=>90000,'company_7pct'=>630000,'certificate_fee'=>360000,
    'insurance_fee'=>824850,'parent_total'=>11169750,
    'statement_excluding_certificate_insurance'=>9990000,'service_days'=>30];
foreach([
    [[1,10],[2,20]],
    [[1,7],[2,11],[3,12]],
    [[1,7],[2,9],[1,5],[3,9]]
] as $case){
    $members=array_map(static fn($v)=>['driver_id'=>$v[0],'activeDays'=>$v[1]],$case);
    $alloc=Allocation::split($money,$members);
    checkAllocation(count($alloc)===count(array_unique(array_column($members,'driver_id'))),
        'One source workbook row per unique former/current driver');
    foreach([...Allocation::COMPONENTS,'service_days'] as $component){
        $sum=array_sum(array_map(static fn($r)=>(float)$r['reference'][$component],$alloc));
        checkAllocation(abs($sum-$money[$component])<0.00001,'No cents or days duplicated/lost for '.$component);
    }
    checkAllocation(array_sum(array_column($alloc,'activeDays'))===array_sum(array_column($members,'activeDays')),
        'Member days preserved');
}
$empty=Allocation::split($money,[['driver_id'=>0,'activeDays'=>30]]);
checkAllocation($empty===[],'Unassigned driver cannot receive salary');
echo "Monthly statement allocation passed for 2, 3 and returning-driver periods.\n";
