<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Reports\SupervisionReport as R;
use ServiceYar\Monitoring\AuditTriggerPolicy;
use ServiceYar\Monitoring\SupervisionInstallRecovery as Recovery;
$p=Connection::get();
if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'||$p->query('SELECT DATABASE()')->fetchColumn()!=='serviceyar_test')throw new RuntimeException('Disposable test database required');
function checkAuditReady(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
$s=R::inspect($p);
checkAuditReady($s['ready']&&$s['expectedTriggers']===132&&$s['installedTriggers']===132,json_encode($s));
checkAuditReady(AuditTriggerPolicy::safeForRehearsal($p,['installment_plans','students','payments']),'Reviewed triggers are compatible with rollback-only rehearsal');
checkAuditReady(AuditTriggerPolicy::canonicalBody("SELECT 'a; b';\n")==="SELECT 'a; b'",'Only trailing SQL delimiter may be removed');
checkAuditReady(AuditTriggerPolicy::canonicalBody("SELECT 'a  b'")!==AuditTriggerPolicy::canonicalBody("SELECT 'a b'"),'Literal whitespace remains significant');
$sql=file_get_contents(dirname(__DIR__).'/database/migrations/0205_supervision_audit_trail.sql');
preg_match('/^CREATE TRIGGER IF NOT EXISTS sy_at_15_i [\s\S]*?;\r?$/m',$sql,$m);
checkAuditReady(isset($m[0]),'Reviewed installment trigger missing');
$p->exec('DROP TRIGGER sy_at_15_i');
try{
    $p->exec(str_replace("\n","\r\n",str_replace("\r\n","\n",$m[0])));
    checkAuditReady(R::inspect($p)['ready'],'CRLF SQL transport outside literals must retain readiness');
    checkAuditReady(AuditTriggerPolicy::safeForRehearsal($p,['installment_plans']),'CRLF transport retains exact reviewed trigger policy');
}finally{$p->exec('DROP TRIGGER IF EXISTS sy_at_15_i');$p->exec($m[0]);}
$p->exec('DROP TRIGGER sy_at_15_i');
try{
    $s=R::inspect($p);
    checkAuditReady(!$s['ready']&&in_array('missing_trigger:sy_at_15_i',$s['issues'],true),'Partial import must not be ready');
    $plan=Recovery::run($p);
    checkAuditReady(!$plan['ready']&&$plan['missingTriggers']===['sy_at_15_i']&&!$plan['blockers'],'Read-only recovery identifies the missing trigger');
    checkAuditReady(Recovery::run($p,true)['ready'],'Recovery restores the reviewed missing trigger');
    checkAuditReady(Recovery::run($p,true)['createdTriggers']===[],'Recovery is idempotent');
    $p->exec('DROP TRIGGER sy_at_15_i');
    $p->exec('CREATE TRIGGER sy_at_15_i AFTER INSERT ON installment_plans FOR EACH ROW SET @sy_test_noop=1');
    $s=R::inspect($p);
    checkAuditReady(!$s['ready']&&in_array('changed_trigger:sy_at_15_i',$s['issues'],true),'Name-only spoof must not pass');
    checkAuditReady(!AuditTriggerPolicy::safeForRehearsal($p,['installment_plans']),'Wrong trigger must block financial rehearsal');
    $blocked=Recovery::run($p,true);checkAuditReady(!$blocked['ready']&&in_array('changed_trigger:sy_at_15_i',$blocked['blockers'],true)&&!$blocked['createdTriggers'],'Recovery never overwrites existing trigger');
}finally{
    $p->exec('DROP TRIGGER IF EXISTS sy_at_15_i');
    $p->exec($m[0]);
}
checkAuditReady(R::inspect($p)['ready'],'Restored reviewed definition must pass');
// Both previously reported missing tables are independent leaves in the
// reviewed schema. Test the exact definitions against real disposable MySQL.
foreach(['financial_postings','installment_plans'] as $table){
    checkAuditReady((int)$p->query("SELECT COUNT(*) FROM $table")->fetchColumn()===0,'Test table must be empty');
    $p->exec("DROP TABLE $table");
    $plan=Recovery::run($p);
    checkAuditReady($plan['missingTables']===[$table]&&!$plan['blockers'],'Missing reviewed table is recoverable');
    $restored=Recovery::run($p,true);
    checkAuditReady($restored['ready']&&$restored['createdTables']===[$table]&&count($restored['createdTriggers'])===3,'Exact prerequisite and three triggers restored');
}
echo "Supervision readiness: full migration, partial import, wrong trigger body, exact missing-table repair and idempotent restore PASS\n";
