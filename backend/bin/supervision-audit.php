<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
require dirname(__DIR__).'/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Reports\SupervisionReport;
use ServiceYar\Monitoring\SupervisionInstallRecovery;
$args=array_slice($argv,1);
if($args===[])$state=SupervisionReport::inspect(Connection::get());
elseif($args===['--plan'])$state=SupervisionInstallRecovery::run(Connection::get());
elseif($args===['--apply-missing','--confirm-maintenance'])$state=SupervisionInstallRecovery::run(Connection::get(),true);
else{fwrite(STDERR,"Usage: php backend/bin/supervision-audit.php [--plan | --apply-missing --confirm-maintenance]\n");exit(64);}
echo json_encode($state,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
exit($state['ready']?0:2);
