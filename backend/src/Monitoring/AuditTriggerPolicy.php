<?php
declare(strict_types=1);
namespace ServiceYar\Monitoring;

use PDO;

final class AuditTriggerPolicy
{
    /** Accept transport line endings outside quoted SQL only. Preserve every
     * literal, quoted identifier and comment byte; never collapse whitespace.
     * MySQL may also retain one terminal delimiter that MariaDB omits. */
    public static function canonicalBody(string $body):string
    {
        $body=trim($body);
        $body=str_ends_with($body,';')?rtrim(substr($body,0,-1)):$body;
        $out='';$quote=null;$comment=null;$length=strlen($body);
        for($i=0;$i<$length;$i++){
            $c=$body[$i];$next=$body[$i+1]??'';
            if($comment!==null){
                $out.=$c;
                if($comment==='block'&&$c==='*'&&$next==='/'){$out.=$next;$i++;$comment=null;}
                elseif($comment==='line'&&$c==="\n")$comment=null;
                continue;
            }
            if($quote!==null){
                $out.=$c;
                if($c==='\\'&&$next!==''){$out.=$next;$i++;}
                elseif($c===$quote){if($next===$quote){$out.=$next;$i++;}else $quote=null;}
                continue;
            }
            if($c==='/'&&$next==='*'){$out.='/*';$i++;$comment='block';continue;}
            if($c==='#'||($c==='-'&&$next==='-'&&isset($body[$i+2])&&ctype_space($body[$i+2])))$comment='line';
            if(in_array($c,["'",'"','`'],true))$quote=$c;
            if($c==="\r"&&$next==="\n"){$out.="\n";$i++;}else $out.=$c;
        }
        return $out;
    }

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
        // A custom INSERT trigger on the audit sink could introduce external
        // or nontransactional effects even if the source trigger matches.
        if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='supervision_change_events' AND EVENT_MANIPULATION='INSERT'")->fetchColumn()!==0)return false;
        // The published migration is the versioned source of truth.
        $file=dirname(__DIR__,3).'/database/migrations/0205_supervision_audit_trail.sql';
        if(!is_file($file))return false;
        $sql=file_get_contents($file);if($sql===false)return false;
        preg_match_all('/^CREATE TRIGGER IF NOT EXISTS (sy_at_[a-z0-9_]+) AFTER (INSERT|UPDATE|DELETE) ON ([a-z0-9_]+) FOR EACH ROW\s*\n\s*(INSERT INTO supervision_change_events\([\s\S]*?);\s*$/m',$sql,$matches,PREG_SET_ORDER);
        $expected=[];foreach($matches as $m)$expected[$m[1]]=[$m[3],'AFTER',$m[2],self::canonicalBody($m[4])];
        foreach($installed as $row){
            $entry=$expected[$row['TRIGGER_NAME']]??null;
            if($entry===null||$entry!==[$row['EVENT_OBJECT_TABLE'],$row['ACTION_TIMING'],$row['EVENT_MANIPULATION'],self::canonicalBody((string)$row['ACTION_STATEMENT'])])return false;
        }
        return true;
    }
}
