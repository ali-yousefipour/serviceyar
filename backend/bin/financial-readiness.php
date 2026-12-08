<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Domain\FinancialProductionReadiness;
try{
    $result=FinancialProductionReadiness::inspect(Connection::get());
    echo json_encode($result+['readOnly'=>true,'dataReconciliationVerified'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    exit($result['ready']?0:2);
}catch(Throwable $e){
    fwrite(STDERR,"Financial readiness inspection failed; inspect host configuration and permissions.\n");
    exit(1);
}
