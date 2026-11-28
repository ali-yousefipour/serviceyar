<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Domain\PayrollAssignmentDates;
$pdo=Connection::get();
if(!PayrollAssignmentDates::schemaReady($pdo))
    throw new RuntimeException('Missing service_assignment_effective_dates after migrations');
foreach(['service_assignment_effective_dates','service_assignment_date_audit'] as $table){
    $q=$pdo->query('SHOW COLUMNS FROM '.$table);
    if(count($q->fetchAll(PDO::FETCH_ASSOC))<6)
        throw new RuntimeException('Invalid payroll assignment history schema');
}
echo "Payroll assignment effective-date schema passed\n";
