<?php
declare(strict_types=1);
require __DIR__.'/../backend/src/Auth/AuthException.php';
require __DIR__.'/../backend/src/Domain/PayrollHistoricalAssignments.php';

use ServiceYar\Domain\PayrollHistoricalAssignments as Assignments;

$handover=[[
    'old_driver_id'=>50,'new_driver_id'=>51,
    'old_last_service_date'=>'2026-11-10','new_first_service_date'=>'2026-11-13'
]];
if(Assignments::currentDriverCoversPeriod($handover,51,'2026-11-01'))
    throw new RuntimeException('Current driver basis leaked into a period before the handover');
if(Assignments::currentDriverCoversPeriod($handover,51,'2026-11-13')!==true)
    throw new RuntimeException('Current driver basis was hidden after the documented handover');
if(Assignments::currentDriverCoversPeriod($handover,50,'2026-11-13'))
    throw new RuntimeException('Former driver was accepted as current after the handover');
if(Assignments::currentDriverCoversPeriod([],51,'2026-11-01')!==true)
    throw new RuntimeException('A service with no handover history lost its current-driver basis');

echo "Historical payroll suggestions stay inside the driver's effective period: OK\n";
