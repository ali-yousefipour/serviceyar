<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/** Audited service-driver handovers, without amending the parent contract. */
final class ServiceDriverTransitions
{
    public static function schemaReady(PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT old_last_service_date FROM service_driver_transitions LIMIT 0');
            return true;
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1]??0)===1146) return false;
            throw $e;
        }
    }

    /** Must be called under the caller's locked transaction. */
    public static function record(PDO $pdo,int $user,int $agency,array $change,
        string $oldEnd,string $newStart,string $reason): void
    {
        if (!$pdo->inTransaction()) throw new \LogicException('Driver transition requires transaction');
        if (!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۸۴ اجرا نشده است.','SERVICE_DRIVER_TRANSITION_SCHEMA_REQUIRED');
        if (!OperationsService::validDate($oldEnd) || !OperationsService::validDate($newStart)
            || $oldEnd >= $newStart || $reason === '' || mb_strlen($reason)>350)
            throw new AuthException(422,'بازه تغییر راننده نامعتبر است.','INVALID_DRIVER_TRANSITION');
        $q=$pdo->prepare('INSERT INTO service_driver_transitions
          (agency_id,service_id,driver_change_id,old_driver_id,new_driver_id,
           old_last_service_date,new_first_service_date,reason,recorded_by)
           VALUES(?,?,?,?,?,?,?,?,?)');
        $q->execute([$agency,(int)$change['service_id'],(int)$change['id'],
          (int)$change['old_driver_id'],(int)$change['new_driver_id'],
          $oldEnd,$newStart,$reason,$user]);
        // The handover is not just a services.driver_id mutation. Freeze each
        // student's real driver/vehicle identity under the same transaction.
        $q=$pdo->prepare('SELECT id,vehicle_id FROM drivers WHERE agency_id=?
            AND id IN (?,?) FOR UPDATE');
        $q->execute([$agency,(int)$change['old_driver_id'],(int)$change['new_driver_id']]);
        $vehicles=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $identity)
            $vehicles[(int)$identity['id']]=$identity['vehicle_id']===null?null:(int)$identity['vehicle_id'];
        if(count($vehicles)!==2)
            throw new AuthException(409,'هر دو راننده باید در شرکت موجود باشند.','DRIVER_TRANSITION_IDENTITY_REQUIRED');
        $q=$pdo->prepare('SELECT student_id FROM service_students
            WHERE service_id=? ORDER BY student_id FOR UPDATE');
        $q->execute([(int)$change['service_id']]);
        $students=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        ServiceIdentityLedger::recordHandover($pdo,$user,$agency,(int)$change['service_id'],
            (int)$change['id'],$students,(int)$change['old_driver_id'],
            (int)$change['new_driver_id'],$vehicles[(int)$change['old_driver_id']],
            $vehicles[(int)$change['new_driver_id']],$oldEnd,$newStart);
    }

    /** Read evidence only; older approved changes remain undated and require manual review. */
    public static function history(PDO $pdo,int $agency,int $service):array
    {
        if (!self::schemaReady($pdo)) return [];
        $q=$pdo->prepare('SELECT driver_change_id,old_driver_id,new_driver_id,
            old_last_service_date,new_first_service_date,reason
            FROM service_driver_transitions
            WHERE agency_id=? AND service_id=? ORDER BY new_first_service_date,id');
        $q->execute([$agency,$service]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
