<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Reports\SupervisionReport;
$state=SupervisionReport::inspect(Connection::get());
echo json_encode($state,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
exit($state['ready']?0:2);
