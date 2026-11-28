<?php
declare(strict_types=1);

// Isolate request validation from database access; production date parsing is used.
namespace ServiceYar\Auth {
    final class Authorization {
        public static function requireAgencyAccess(int $user, int $agency): void {}
        public static function requirePermission(int $user, string $permission): void {}
    }
}
namespace ServiceYar\Domain {
    final class PayrollHealthCheck {
        public static int $calls=0;
        public static function report(int $user,int $agency,array $query): array {
            self::$calls++;
            return ['groups'=>[]];
        }
    }
}
namespace {
    require __DIR__.'/../src/Auth/AuthException.php';
    require __DIR__.'/../src/Domain/OperationsService.php';
    require __DIR__.'/../src/Domain/PayrollDiscrepancyWizard.php';

    use ServiceYar\Auth\AuthException;
    use ServiceYar\Domain\PayrollDiscrepancyWizard;
    use ServiceYar\Domain\PayrollHealthCheck;

    $scope=['serviceId'=>1,'driverId'=>0,'reasonCode'=>'HISTORICAL_SERVICE_DAYS_UNVERIFIED',
        'from'=>'2024-02-01','to'=>'2024-02-29'];
    $invalid=["2024-02-01\0","2024-02-01\n",'2024-02-30','2024-2-01',[],123,null];
    $checks=0;
    foreach (['from','to','actualServiceStart'] as $field) {
        foreach ($invalid as $value) {
            $request=$scope;
            if($field==='actualServiceStart')$request['studentId']=1;
            $request[$field]=$value;
            $expected=$field==='actualServiceStart'?'INVALID_PAYROLL_REMEDIATION_DATE':'INVALID_PAYROLL_REMEDIATION_SCOPE';
            try {
                PayrollDiscrepancyWizard::plan(1,1,$request);
                throw new \RuntimeException('Malformed date accepted: '.$field);
            } catch (AuthException $e) {
                if($e->status!==422 || $e->codeName!==$expected)
                    throw new \RuntimeException('Wrong validation response: '.$field,0,$e);
            }
            $checks++;
        }
    }
    $apply=$scope+['studentId'=>1,'actualServiceStart'=>'2024-02-29',
        'confirmed'=>true,'startReason'=>'Documented test date','previewVersion'=>str_repeat('a',64)];
    $badApply=[
        ['from','2024-03-01','INVALID_PAYROLL_REMEDIATION_SCOPE'],
        ['to',null,'INVALID_PAYROLL_REMEDIATION_SCOPE'],
        ['actualServiceStart',null,'INVALID_PAYROLL_REMEDIATION_DATE'],
        ['actualServiceStart',"2024-02-01\0",'INVALID_PAYROLL_REMEDIATION_DATE'],
        ['actualServiceStart','2024-02-30','INVALID_PAYROLL_REMEDIATION_DATE'],
    ];
    foreach($badApply as [$field,$value,$expected]){
        try{
            PayrollDiscrepancyWizard::apply(1,1,array_replace($apply,[$field=>$value]));
            throw new \RuntimeException('Invalid apply accepted: '.$field);
        }catch(AuthException $e){
            if($e->status!==422||$e->codeName!==$expected)
                throw new \RuntimeException('Wrong apply validation response',0,$e);
        }
        $checks++;
    }
    foreach([null,'', '   ',[],str_repeat('a',501)] as $invalidReason){
        try{
            PayrollDiscrepancyWizard::plan(1,1,$scope+['studentId'=>1,'actualServiceStart'=>'2024-02-29','startReason'=>$invalidReason]);
            throw new \RuntimeException('Invalid reason accepted');
        }catch(AuthException $e){
            if($e->status!==422||$e->codeName!=='SERVICE_START_REASON_REQUIRED')throw $e;
        }
        $checks++;
    }
    if(PayrollHealthCheck::$calls!==0)
        throw new \RuntimeException('Invalid requests reached payroll health check');
    foreach ([$scope,$scope+['studentId'=>1,'actualServiceStart'=>'2024-02-29','startReason'=>'Documented test date']] as $valid) {
        if(PayrollDiscrepancyWizard::plan(1,1,$valid)['resolved']!==true)
            throw new \RuntimeException('Valid request did not reach payroll health check');
        $checks++;
    }
    if(PayrollHealthCheck::$calls!==2)
        throw new \RuntimeException('Valid requests did not reach payroll health check');
    echo "Payroll wizard date validation: $checks checks passed\n";
}
