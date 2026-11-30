<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Immutable school moves retain original contract, invoice and old school. */
final class SchoolStudentTransferHistory
{
    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM school_student_transfer_history LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }
    public static function record(PDO $pdo,int $agency,int $student,int $oldSchool,
        int $newSchool,int $oldService,int $newService,string $lastDay,string $firstDay,
        int $event,int $user):void
    {
        if(!$pdo->inTransaction())throw new \LogicException('School transfer requires transaction');
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۸۸ تاریخ انتقال مدرسه را اجرا کنید.','STUDENT_SCHOOL_HISTORY_SCHEMA_REQUIRED');
        if($oldSchool===$newSchool||$oldService===$newService||
           !OperationsService::validDate($lastDay)||!OperationsService::validDate($firstDay)||
           $firstDay<=$lastDay)
            throw new AuthException(422,'مدرسه، سرویس و تاریخ انتقال معتبر نیستند.','STUDENT_SCHOOL_TRANSFER_INVALID');
        $pdo->prepare('INSERT INTO school_student_transfer_history
           (agency_id,student_id,old_school_id,new_school_id,old_service_id,new_service_id,
            old_last_service_date,new_first_service_date,change_event_id,recorded_by)
           VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$agency,$student,$oldSchool,$newSchool,
             $oldService,$newService,$lastDay,$firstDay,$event,$user]);
    }
    public static function list(int $user,int $agency,int $student):array
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.view');
        $pdo=Connection::get();
        if(!self::schemaReady($pdo))return [];
        $q=$pdo->prepare('SELECT h.*,o.name AS old_school_name,n.name AS new_school_name
            FROM school_student_transfer_history h
            JOIN schools o ON o.id=h.old_school_id AND o.agency_id=h.agency_id
            JOIN schools n ON n.id=h.new_school_id AND n.agency_id=h.agency_id
            WHERE h.agency_id=? AND h.student_id=? ORDER BY h.old_last_service_date,h.id');
        $q->execute([$agency,$student]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    /** SQL expression for historical school when students st and services sv are selected. */
    public static function historicSchoolIdSql(string $statementFromParameter=':school_asof'):string
    {
        if(!preg_match('/^:[a-z_]+$/D',$statementFromParameter))
            throw new \InvalidArgumentException('Invalid SQL parameter');
        return "COALESCE((SELECT hist.old_school_id FROM school_student_transfer_history hist
           WHERE hist.agency_id=st.agency_id AND hist.student_id=st.id
             AND hist.old_service_id=sv.id AND hist.old_last_service_date>=".$statementFromParameter."
           ORDER BY hist.old_last_service_date ASC,hist.id ASC LIMIT 1),st.school_id)";
    }
}
