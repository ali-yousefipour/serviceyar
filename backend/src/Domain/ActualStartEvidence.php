<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/** Private, bounded documentary evidence. The preview binds its digest; bytes
 * are only written in the transaction that creates the financial audit row. */
final class ActualStartEvidence
{
    private const LIMIT=2097152;

    public static function ready(PDO $pdo):bool
    {
        try{$pdo->query('SELECT audit_id FROM actual_start_evidence LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }

    private static function invalid():never
    {
        throw new AuthException(422,'مستند باید فایل PDF، JPG یا PNG معتبر حداکثر دو مگابایت باشد.','INVALID_START_CORRECTION_ATTACHMENT');
    }

    public static function normalize(mixed $raw):?array
    {
        if($raw===null)return null;
        if(!is_array($raw)||!is_string($raw['name']??null)||!is_string($raw['base64']??null))self::invalid();
        $name=trim($raw['name']);$encoded=$raw['base64'];
        if($name===''||mb_strlen($name)>180||preg_match('~[\x00-\x1f\x7f/\\\\]~u',$name)!==0||
            strlen($encoded)>4*(int)ceil(self::LIMIT/3)||$encoded==='')self::invalid();
        $bytes=base64_decode($encoded,true);
        if($bytes===false||strlen($bytes)<1||strlen($bytes)>self::LIMIT||base64_encode($bytes)!==$encoded)self::invalid();
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if($mime==='application/pdf'){
            if($ext!=='pdf'||!str_starts_with($bytes,'%PDF-')||!str_contains(substr($bytes,-2048),'%%EOF'))self::invalid();
        }elseif(in_array($mime,['image/png','image/jpeg'],true)){
            $info=@getimagesizefromstring($bytes);
            if(!$info||($info['mime']??null)!==$mime||$info[0]<1||$info[1]<1||
                $info[0]>12000||$info[1]>12000||$info[0]*$info[1]>40000000||
                ($mime==='image/png'&&$ext!=='png')||($mime==='image/jpeg'&&!in_array($ext,['jpg','jpeg'],true)))self::invalid();
        }else self::invalid();
        return ['name'=>$name,'mediaType'=>$mime,'sizeBytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'base64'=>$encoded];
    }

    public static function metadata(?array $attachment):?array
    {
        if($attachment===null)return null;
        unset($attachment['base64']);return $attachment;
    }

    public static function store(PDO $pdo,int $agency,int $student,int $user,int $audit,?array $attachment):void
    {
        if($attachment===null)return;
        if(!$pdo->inTransaction())throw new \LogicException('Evidence requires correction transaction');
        $q=$pdo->prepare('INSERT INTO actual_start_evidence(audit_id,agency_id,student_id,recorded_by,file_name,media_type,size_bytes,content_sha256,content)
            VALUES(?,?,?,?,?,?,?,?,?)');
        $q->execute([$audit,$agency,$student,$user,$attachment['name'],$attachment['mediaType'],$attachment['sizeBytes'],
            $attachment['sha256'],base64_decode($attachment['base64'],true)]);
    }

    public static function read(PDO $pdo,int $agency,int $student,int $audit):array
    {
        if(!self::ready($pdo))throw new AuthException(404,'مستند یافت نشد.','NOT_FOUND');
        $q=$pdo->prepare("SELECT e.file_name,e.media_type,e.size_bytes,e.content_sha256,e.content
            FROM actual_start_evidence e JOIN financial_dependency_change_audit a ON a.id=e.audit_id AND a.agency_id=e.agency_id
            AND a.entity_type='students' AND a.entity_id=e.student_id
            WHERE e.agency_id=? AND e.student_id=? AND e.audit_id=?");
        $q->execute([$agency,$student,$audit]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new AuthException(404,'مستند یافت نشد.','NOT_FOUND');
        if(!is_string($row['content'])||strlen($row['content'])!==(int)$row['size_bytes']||
            !hash_equals($row['content_sha256'],hash('sha256',$row['content'])))
            throw new AuthException(409,'صحت مستند قابل تأیید نیست.','START_EVIDENCE_INTEGRITY_FAILED');
        return ['name'=>$row['file_name'],'sizeBytes'=>(int)$row['size_bytes'],'content'=>$row['content']];
    }
}
