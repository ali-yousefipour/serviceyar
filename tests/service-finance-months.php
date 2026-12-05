<?php
declare(strict_types=1);
require __DIR__.'/../backend/src/Auth/AuthException.php';
require __DIR__.'/../backend/src/Domain/ServiceFinanceReport.php';
use ServiceYar\Domain\ServiceFinanceReport;
use ServiceYar\Auth\AuthException;
foreach([1=>1.0,8=>8.0,'8.5'=>8.5,9=>9.0,12=>12.0] as $input=>$expected){
 if(ServiceFinanceReport::months($input)!==$expected)throw new RuntimeException('Wrong month count');
}
foreach([null,true,[],0,-1,'8.25','12.5','NaN',INF,'x'] as $input){
 try{ServiceFinanceReport::months($input);}catch(AuthException $e){continue;}
 throw new RuntimeException('Invalid month count accepted');
}
echo "Service finance accepts half months and rejects invalid periods: OK\n";
