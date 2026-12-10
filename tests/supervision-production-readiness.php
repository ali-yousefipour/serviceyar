<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Reports\SupervisionReport as R;
use ServiceYar\Monitoring\AuditTriggerPolicy;
$p=Connection::get();
if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'||$p->query('SELECT DATABASE()')->fetchColumn()!=='serviceyar_test')throw new RuntimeException('Disposable test database required');
function checkAuditReady(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
$s=R::inspect($p);
checkAuditReady($s['ready']&&$s['expectedTriggers']===132&&$s['installedTriggers']===132,json_encode($s));
checkAuditReady(AuditTriggerPolicy::safeForRehearsal($p,['installment_plans','students','payments']),'Reviewed triggers are compatible with rollback-only rehearsal');
checkAuditReady(AuditTriggerPolicy::canonicalBody("SELECT 'a; b';\n")==="SELECT 'a; b'",'Only trailing SQL delimiter may be removed');
checkAuditReady(AuditTriggerPolicy::canonicalBody("SELECT 'a  b'")!==AuditTriggerPolicy::canonicalBody("SELECT 'a b'"),'Literal whitespace remains significant');
$sql=file_get_contents(dirname(__DIR__).'/database/migrations/0205_supervision_audit_trail.sql');
preg_match('/^CREATE TRIGGER IF NOT EXISTS sy_at_15_i [\s\S]*?;$/m',$sql,$m);
checkAuditReady(isset($m[0]),'Reviewed installment trigger missing');
$p->exec('DROP TRIGGER sy_at_15_i');
try{
    $s=R::inspect($p);
    checkAuditReady(!$s['ready']&&in_array('missing_trigger:sy_at_15_i',$s['issues'],true),'Partial import must not be ready');
    $p->exec('CREATE TRIGGER sy_at_15_i AFTER INSERT ON installment_plans FOR EACH ROW SET @sy_test_noop=1');
    $s=R::inspect($p);
    checkAuditReady(!$s['ready']&&in_array('changed_trigger:sy_at_15_i',$s['issues'],true),'Name-only spoof must not pass');
    checkAuditReady(!AuditTriggerPolicy::safeForRehearsal($p,['installment_plans']),'Wrong trigger must block financial rehearsal');
}finally{
    $p->exec('DROP TRIGGER IF EXISTS sy_at_15_i');
    $p->exec($m[0]);
}
checkAuditReady(R::inspect($p)['ready'],'Restored reviewed definition must pass');
echo "Supervision readiness: full migration, partial import, wrong trigger body and restore PASS\n";
