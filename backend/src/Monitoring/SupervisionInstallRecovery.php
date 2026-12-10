<?php
declare(strict_types=1);
namespace ServiceYar\Monitoring;

use PDO;
use ServiceYar\Reports\SupervisionReport;

/**
 * Deliberately restricted DBA recovery for partial/manual 0205 installation.
 * Never replays historical data migrations or mutates existing business rows.
 */
final class SupervisionInstallRecovery
{
    private const REPAIR_TABLES=[
        'financial_postings'=>'0019_financial_postings.sql',
        'installment_plans'=>'0022_installment_plans.sql',
        'supervision_change_events'=>'0205_supervision_audit_trail.sql',
        'supervision_request_events'=>'0205_supervision_audit_trail.sql',
    ];
    private static function source(string $file):string
    {
        $sql=file_get_contents(dirname(__DIR__,3).'/database/migrations/'.$file);
        if($sql===false)throw new \RuntimeException('Reviewed source unavailable: '.$file);
        return $sql;
    }
    private static function tableSql(string $table):string
    {
        $sql=self::source(self::REPAIR_TABLES[$table]);
        $pattern='/^CREATE TABLE (?:IF NOT EXISTS )?'.preg_quote($table,'/').' \([\s\S]*?;\s*$/m';
        if(!preg_match($pattern,$sql,$m))throw new \RuntimeException('Reviewed table definition unavailable: '.$table);
        return preg_replace('/^CREATE TABLE (?:IF NOT EXISTS )?/','CREATE TABLE IF NOT EXISTS ',trim($m[0]));
    }
    private static function inventory():array
    {
        $sql=self::source('0205_supervision_audit_trail.sql');
        preg_match_all('/^CREATE TRIGGER IF NOT EXISTS (sy_[a-z0-9_]+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE) ON ([a-z0-9_]+) FOR EACH ROW\s+([\s\S]*?);\s*$/m',$sql,$matches,PREG_SET_ORDER);
        if(count($matches)!==132)throw new \RuntimeException('Reviewed trigger inventory incomplete');
        return [$sql,$matches];
    }
    private static function plan(PDO $p):array
    {
        [$sql,$matches]=self::inventory();
        $state=SupervisionReport::inspect($p,$sql);
        $missingTables=[];$missingTriggers=[];$blockers=[];
        foreach($state['issues'] as $issue){
            if(str_starts_with($issue,'missing_table:')&&isset(self::REPAIR_TABLES[substr($issue,14)]))$missingTables[substr($issue,14)]=true;
            elseif(str_starts_with($issue,'missing_trigger:'))$missingTriggers[substr($issue,16)]=true;
            else $blockers[]=$issue;
        }
        // A trigger can also read a different table. The complete reviewed
        // source inventory must be valid before any trigger is installed.
        $tables=[];$triggers=[];
        foreach(self::REPAIR_TABLES as $table=>$file)if(isset($missingTables[$table]))$tables[$table]=self::tableSql($table);
        foreach($matches as $m)if(isset($missingTriggers[$m[1]]))$triggers[$m[1]]=trim($m[0]);
        return ['state'=>$state,'blockers'=>$blockers,'tables'=>$tables,'triggers'=>$triggers];
    }
    public static function run(PDO $p,bool $apply=false):array
    {
        if(PHP_SAPI!=='cli')throw new \RuntimeException('CLI only');
        if($p->inTransaction())throw new \RuntimeException('Recovery cannot run inside a transaction');
        $lock=false;$appliedTables=[];$appliedTriggers=[];
        try{
            if($apply){
                // Serialize recovery operators. Maintenance window required:
                // this advisory lock does not block normal application DML.
                $db=(string)$p->query('SELECT DATABASE()')->fetchColumn();
                if($db==='')throw new \RuntimeException('No database selected');
                $key='sy.audit.install.'.substr(hash('sha256',$db),0,40);
                $q=$p->prepare('SELECT GET_LOCK(?,5)');$q->execute([$key]);
                if((int)$q->fetchColumn()!==1)throw new \RuntimeException('Another recovery is active');
                $lock=true;
            }
            $plan=self::plan($p);
            if(!$apply||$plan['blockers'])return ['mode'=>$apply?'apply':'plan','ready'=>$plan['state']['ready'],'expectedTriggers'=>$plan['state']['expectedTriggers'],'installedTriggers'=>$plan['state']['installedTriggers'],'issues'=>$plan['state']['issues'],'blockers'=>$plan['blockers'],'missingTables'=>array_keys($plan['tables']),'missingTriggers'=>array_keys($plan['triggers']),'createdTables'=>[],'createdTriggers'=>[]];
            foreach($plan['tables'] as $name=>$sql){$p->exec($sql);$appliedTables[]=$name;}
            // Reinspect after table creation; no trigger changes on an
            // incompatible schema or an unexpected existing definition.
            $plan=self::plan($p);
            if(!$plan['blockers']&&!$plan['tables']){
                foreach($plan['triggers'] as $name=>$sql){$p->exec($sql);$appliedTriggers[]=$name;}
            }
            $after=self::plan($p);
            return ['mode'=>'apply','ready'=>$after['state']['ready'],'expectedTriggers'=>$after['state']['expectedTriggers'],'installedTriggers'=>$after['state']['installedTriggers'],'issues'=>$after['state']['issues'],'blockers'=>$after['blockers'],'missingTables'=>array_keys($after['tables']),'missingTriggers'=>array_keys($after['triggers']),'createdTables'=>$appliedTables,'createdTriggers'=>$appliedTriggers];
        }finally{
            if($lock){$q=$p->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$key]);}
        }
    }
}
