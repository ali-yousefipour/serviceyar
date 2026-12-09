<?php
declare(strict_types=1);
namespace ServiceYar\Monitoring;

use PDO;

final class AuditTriggerPolicy
{
    /** No wildcard or name-only allowlist: each installed trigger must exactly
     * match the reviewed migration's table, timing, event and statement.
     * The sole side effect is an InnoDB audit insert in the same transaction. */
    public static function safeForRehearsal(PDO $pdo,array $tables):bool
    {
        if(!$tables)return true;
        $marks=implode(',',array_fill(0,count($tables),'?'));
        $q=$pdo->prepare("SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT
            FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ($marks)");
        $q->execute($tables);$installed=$q->fetchAll(PDO::FETCH_ASSOC);
        if(!$installed)return true;
        $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='supervision_change_events'")->fetchColumn();
        if(strtoupper((string)$engine)!=='INNODB')return false;
        // The published migration is the versioned source of truth.
        $file=dirname(__DIR__,3).'/database/migrations/0205_supervision_audit_trail.sql';
        if(!is_file($file))return false;
        $sql=file_get_contents($file);if($sql===false)return false;
        preg_match_all('/^CREATE TRIGGER IF NOT EXISTS (sy_at_[a-z0-9_]+) AFTER (INSERT|UPDATE|DELETE) ON ([a-z0-9_]+) FOR EACH ROW\s*\n\s*(INSERT INTO supervision_change_events\([\s\S]*?);\s*$/m',$sql,$matches,PREG_SET_ORDER);
        $expected=[];foreach($matches as $m)$expected[$m[1]]=[$m[3],'AFTER',$m[2],trim($m[4])];
        foreach($installed as $row){
            $entry=$expected[$row['TRIGGER_NAME']]??null;
            if($entry===null||$entry!==[$row['EVENT_OBJECT_TABLE'],$row['ACTION_TIMING'],$row['EVENT_MANIPULATION'],trim($row['ACTION_STATEMENT'])])return false;
        }
        return true;
    }
}
