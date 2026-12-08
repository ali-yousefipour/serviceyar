<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Domain\FinancialProductionReadiness as R;
use ServiceYar\Auth\AuthException;

if(config('SERVICEYAR_TEST_DATABASE','0')!=='1'||config('DB_DATABASE')!=='serviceyar_test')
    throw new RuntimeException('Disposable test database required');
function check(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function rejects(PDO $pdo,string $code):void{
    try{R::requireReady($pdo);}
    catch(AuthException $e){check($e->codeName===$code,'Wrong readiness rejection '.$e->codeName);return;}
    throw new RuntimeException('Unsafe readiness bypass '.$code);
}
$pdo=Connection::get();
$key='SERVICEYAR_FINANCIAL_RECONSTRUCTION';
$env=$_ENV;$original=getenv($key);
try{
    unset($_ENV[$key]);putenv($key);
    $_ENV['APP_ENV']='local';
    check(!R::configuredEnabled(),'Local absent flag defaults to off');
    rejects($pdo,'FINANCIAL_RECONSTRUCTION_DISABLED');
    $_ENV['APP_ENV']='production';
    $ready=R::inspect($pdo);
    check($ready['schemaReady']&&$ready['enabled']&&$ready['ready']&&$ready['missing']===[],'Production default with all required structures');
    R::requireReady($pdo);
    foreach(['0','false','','invalid'] as $off){
        $_ENV[$key]=$off;
        check(!R::inspect($pdo)['ready'],'Explicit disable or invalid value must win');
        rejects($pdo,'FINANCIAL_RECONSTRUCTION_DISABLED');
    }
    unset($_ENV[$key]);putenv($key.'=0');
    check(!R::configuredEnabled(),'Process-level explicit off overrides production default');
    putenv($key.'=1');$_ENV['APP_ENV']='local';
    check(R::inspect($pdo)['ready'],'Explicit local enable');
    R::requireReady($pdo);
    // Exercise a real missing dependency in disposable MariaDB only.
    $pdo->exec('RENAME TABLE historical_distance_batches TO historical_distance_batches_preflight_test');
    try{
        $state=R::inspect($pdo);
        check(!$state['schemaReady']&&$state['enabled']&&!$state['ready'],'Missing table blocks all privileged writes');
        check(isset($state['missing']['historical_distance_batches']),'Specific CLI diagnosis');
        rejects($pdo,'FINANCIAL_RECONSTRUCTION_SCHEMA_REQUIRED');
    }finally{
        $pdo->exec('RENAME TABLE historical_distance_batches_preflight_test TO historical_distance_batches');
    }
    R::requireReady($pdo);
    echo "Production historical finance readiness: default, explicit disable, missing dependency and restored schema PASS\n";
}finally{
    $_ENV=$env;
    if($original===false)putenv($key);else putenv($key.'='.$original);
}
