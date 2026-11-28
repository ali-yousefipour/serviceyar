<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use ServiceYar\Domain\PayrollDataHealth;

$vehicle=['driver_id'=>2,'driver_active'=>1,'driver_status'=>'active','fee_source'=>'taxi',
    'vehicle_id'=>9,'vehicle_active'=>1,'vehicle_class'=>2];
$cases=[
 [['driver_id'=>null],'INVALID_DRIVER_ASSIGNMENT'],
 [['driver_status'=>'inactive'],'INVALID_DRIVER_ASSIGNMENT'],
 [['vehicle_id'=>null],'DRIVER_VEHICLE_MISSING'],
 [['vehicle_active'=>0],'DRIVER_VEHICLE_INACTIVE'],
 [['vehicle_class'=>null],'VEHICLE_CLASS_MISSING'],
 [['vehicle_class'=>4],'VEHICLE_CLASS_INVALID']
];
foreach($cases as [$edit,$code]){
    $issue=PayrollDataHealth::vehicleIssue(array_replace($vehicle,$edit));
    if($issue===null||$issue['code']!==$code||$issue['blocking']!==true||
        $issue['attribution']!=='undetermined'||!$issue['suggestedAction'])
        throw new RuntimeException('Vehicle classification failed: '.$code);
}
if(PayrollDataHealth::vehicleIssue($vehicle)!==null||
    PayrollDataHealth::vehicleIssue(array_replace($vehicle,['fee_source'=>'agreement','vehicle_id'=>null]))!==null)
    throw new RuntimeException('Valid or non-taxi vehicle was blocked');
$rows=[
 ['reasonCode'=>'DRIVER_VEHICLE_MISSING','serviceId'=>4,'driverId'=>9,'studentId'=>1,'studentName'=>'الف'],
 ['reasonCode'=>'DRIVER_VEHICLE_MISSING','serviceId'=>4,'driverId'=>9,'studentId'=>2,'studentName'=>'ب'],
 ['reasonCode'=>'DRIVER_VEHICLE_MISSING','serviceId'=>5,'driverId'=>9,'studentId'=>3,'studentName'=>'ج'],
 ['reasonCode'=>'VEHICLE_CLASS_INVALID','serviceId'=>4,'driverId'=>9,'studentId'=>1,'studentName'=>'الف'],
];
$groups=PayrollDataHealth::groups($rows);
if(count($groups)!==3||$groups[0]['affectedStudents']!==2||
    $groups[1]['affectedStudents']!==1||$groups[2]['reasonCode']!=='VEHICLE_CLASS_INVALID')
    throw new RuntimeException('Payroll data health grouping is not stable');
echo "Payroll data-health classification and grouping passed\n";

$affected=PayrollDataHealth::affectedDriverIds(['driverId'=>9],[
    ['old_driver_id'=>8,'new_driver_id'=>9],['old_driver_id'=>7,'new_driver_id'=>8]]);
if($affected!==[7,8,9]||!PayrollDataHealth::affectsDriver(['driverId'=>9,'affectedDriverIds'=>$affected],7)||
    PayrollDataHealth::affectsDriver(['driverId'=>9,'affectedDriverIds'=>$affected],6))
    throw new RuntimeException('Historical driver conflict propagation failed');
echo "Historical affected-driver conflict propagation passed\n";
