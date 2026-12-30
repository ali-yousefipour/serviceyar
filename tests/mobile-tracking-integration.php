<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';

use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\MobileTrackingService;

if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'||!str_starts_with((string)config('DB_DATABASE'),'serviceyar_test')){
    echo "SKIP: mobile tracking integration requires the dedicated disposable serviceyar_test database.\n";
    exit(0);
}
$pdo=Connection::get();$checks=0;$agency=0;$user=0;
function mobileCheck(bool $ok,string $label): void { global $checks;if(!$ok)throw new RuntimeException($label);$checks++; }
function mobileInsert(string $table,array $values): int { global $pdo;$cols=array_keys($values);$q=$pdo->prepare('INSERT INTO '.$table.'('.implode(',',$cols).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')');$q->execute(array_values($values));return (int)$pdo->lastInsertId(); }
function mobileUuid(): string { $b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4)); }
try {
    putenv('FCM_SERVICE_ACCOUNT_FILE=');
    $agency=mobileInsert('agencies',['uuid'=>mobileUuid(),'name'=>'Mobile Test '.bin2hex(random_bytes(3))]);
    $mobile='0912'.str_pad((string)random_int(1,9999999),7,'0',STR_PAD_LEFT);
    $user=mobileInsert('users',['uuid'=>mobileUuid(),'username'=>$mobile,'password_hash'=>password_hash('fake',PASSWORD_DEFAULT),'mobile'=>$mobile,'is_active'=>1]);
    $driver=mobileInsert('drivers',['uuid'=>mobileUuid(),'agency_id'=>$agency,'first_name'=>'راننده','last_name'=>'آزمایشی','mobile'=>$mobile,'is_active'=>1]);
    $service=mobileInsert('services',['uuid'=>mobileUuid(),'agency_id'=>$agency,'title'=>'سرویس آزمایش ردیابی','driver_id'=>$driver,'status'=>'active','is_active'=>1]);
    $role=$pdo->prepare("SELECT id FROM roles WHERE name='driver_portal'");$role->execute();$roleId=(int)$role->fetchColumn();
    mobileCheck($roleId>0,'Driver portal role is installed');
    $pdo->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$user,$roleId]);
    $pdo->prepare("INSERT INTO portal_memberships(user_id,agency_id,party_type,party_id,verified_mobile) VALUES(?,?,'driver',?,?)")
        ->execute([$user,$agency,$driver,$mobile]);

    $first=MobileTrackingService::start($user,$service);
    $again=MobileTrackingService::start($user,$service);
    mobileCheck(($first['id']??0)>0&&($again['id']??0)===$first['id']&&($again['alreadyActive']??false),'Starting the same service is idempotent');
    $position=MobileTrackingService::recordLocation($user,$service,['latitude'=>35.7,'longitude'=>51.4,'accuracy'=>12]);
    mobileCheck(($position['recorded']??false)===true&&($position['pushConfigured']??true)===false,'Location stores while active and reports sample FCM disabled honestly');
    mobileCheck((int)$pdo->query('SELECT COUNT(*) FROM service_locations WHERE agency_id='.$agency.' AND service_id='.$service)->fetchColumn()===1,'Location row remains scoped to the service');
    mobileCheck(MobileTrackingService::stop($user,$service)['stopped']===true,'Driver can stop their own service');
    $restarted=MobileTrackingService::start($user,$service);
    mobileCheck(($restarted['id']??0)>0&&$restarted['id']!==$first['id'],'Service can start a new tracking session after stopping');
    try { MobileTrackingService::start($user,$service+999999); throw new RuntimeException('Unknown service should be denied'); }
    catch(AuthException $e) { mobileCheck($e->codeName==='PORTAL_FORBIDDEN','Unknown service is denied'); }
    echo "Mobile tracking integration: {$checks} checks passed.\n";
} finally {
    if($agency>0){
        $pdo->prepare('DELETE FROM mobile_tracking_sessions WHERE agency_id=?')->execute([$agency]);
        $pdo->prepare('DELETE FROM agencies WHERE id=?')->execute([$agency]);
    }
    if($user>0)$pdo->prepare('DELETE FROM users WHERE id=?')->execute([$user]);
}
