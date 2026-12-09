<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

final class VehicleDocumentEvidence
{
    public static function ready(PDO $p):bool
    {
        $q=$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='vehicle_document_evidence'");
        return (int)$q->fetchColumn()===1;
    }
    private static function invalid():never
    {throw new AuthException(422,'نوع، شماره، تاریخ، وضعیت یا مستند مدرک معتبر نیست.','INVALID_VEHICLE_DOCUMENT');}
    private static function scope(int $uid,int $aid,int $id,bool $write):PDO
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,$write?'drivers.manage':'drivers.view');
        $p=Connection::get();
        $q=$p->prepare('SELECT id FROM vehicles WHERE agency_id=? AND id=?');$q->execute([$aid,$id]);
        if(!$q->fetchColumn())throw new AuthException(404,'خودرو یافت نشد.','NOT_FOUND');
        if(!self::ready($p))throw new AuthException(503,'ابتدا میگریشن ۰۲۰۳ مدارک خودرو را وارد کنید.','VEHICLE_DOCUMENT_SCHEMA_REQUIRED');
        return $p;
    }
    public static function list(int $uid,int $aid,int $id):array
    {
        $p=self::scope($uid,$aid,$id,false);
        $q=$p->prepare('SELECT id,document_type,document_no,effective_from,expires_at,status,evidence_reference,recorded_by,created_at FROM vehicle_document_evidence WHERE agency_id=? AND vehicle_id=? ORDER BY effective_from DESC,id DESC');
        $q->execute([$aid,$id]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function record(int $uid,int $aid,int $id,array $body):array
    {
        self::scope($uid,$aid,$id,true);
        $type=$body['documentType']??null;$no=$body['documentNo']??null;$from=$body['effectiveFrom']??null;
        $expires=$body['expiresAt']??null;$status=$body['status']??null;$reference=$body['evidenceReference']??null;
        if(!is_string($type)||!in_array($type,['insurance','inspection','registration','other'],true)||
            !is_string($no)||trim($no)===''||mb_strlen($no)>120||
            !is_string($from)||!OperationsService::validDate($from)||
            !is_string($status)||!in_array($status,['valid','revoked','expired'],true)||
            !is_string($reference)||trim($reference)===''||mb_strlen($reference)>255||
            ($expires!==null&&$expires!==''&&(!is_string($expires)||!OperationsService::validDate($expires)||$expires<$from)))self::invalid();
        if($status==='valid'&&($expires===null||$expires==='')&&in_array($type,['insurance','inspection'],true))self::invalid();
        if(($body['confirmed']??false)!==true)self::invalid();
        return OperationsService::transaction(static function(PDO $p)use($uid,$aid,$id,$type,$no,$from,$expires,$status,$reference){
            $q=$p->prepare('SELECT id FROM vehicles WHERE agency_id=? AND id=? FOR UPDATE');$q->execute([$aid,$id]);
            if(!$q->fetchColumn())throw new AuthException(404,'خودرو یافت نشد.','NOT_FOUND');
            // Identical retry is idempotent under the vehicle lock. No update
            // of an old record, even when a correction is back-dated.
            $q=$p->prepare('SELECT id FROM vehicle_document_evidence WHERE agency_id=? AND vehicle_id=? AND document_type=? AND document_no=? AND effective_from=? AND expires_at<=>? AND status=? AND evidence_reference=? ORDER BY id DESC LIMIT 1');
            $values=[$aid,$id,$type,trim($no),$from,$expires?:null,$status,trim($reference)];$q->execute($values);
            if($previous=$q->fetchColumn())return ['id'=>(int)$previous,'alreadyRecorded'=>true];
            $p->prepare('INSERT INTO vehicle_document_evidence(agency_id,vehicle_id,document_type,document_no,effective_from,expires_at,status,evidence_reference,recorded_by) VALUES(?,?,?,?,?,?,?,?,?)')->execute([...$values,$uid]);
            $record=(int)$p->lastInsertId();
            OperationsService::audit($uid,$aid,'record_vehicle_document','vehicles',$id);
            return ['id'=>$record,'alreadyRecorded'=>false];
        });
    }
}
