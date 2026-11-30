<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/**
 * No-service day treatments are explicit company settings. Nothing is posted
 * to a signed invoice or driver-payroll ledger without a separate approval.
 */
final class SchoolServiceCalendarPolicy
{
    private const TYPES=['absence','school_closure','direction_cancel'];
    private const CAUSES=['student_absence','official_school_closure','emergency_closure',
        'driver_resignation','vehicle_failure','parent_request','other'];

    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM school_service_calendar_policies LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }
    private static function fields(array $b):array
    {
        $type=$b['eventType']??null;$cause=$b['cause']??null;$direction=$b['direction']??'both';
        if(!in_array($type,self::TYPES,true)||!in_array($cause,self::CAUSES,true)||
           !in_array($direction,['both','outbound','inbound'],true)||
           ($type==='direction_cancel'&&$direction==='both')||
           ($type!=='direction_cancel'&&$direction!=='both'))
            throw new AuthException(422,'نوع، علت و مسیر سیاست خدمات معتبر نیست.','SERVICE_CALENDAR_POLICY_INVALID');
        return [$type,$cause,$direction];
    }
    public static function configured(PDO $pdo,int $agency,string $type,string $cause,?string $direction=null):array
    {
        $direction=$type==='direction_cancel'?($direction??'both'):'both';
        if(!self::schemaReady($pdo))
            return ['configured'=>false,'parentCreditBps'=>0,'driverReductionBps'=>0,
                'eventType'=>$type,'cause'=>$cause,'direction'=>$direction,'policyId'=>null];
        $q=$pdo->prepare('SELECT id,parent_credit_bps,driver_reduction_bps FROM school_service_calendar_policies
            WHERE agency_id=? AND event_type=? AND cause=? AND direction=?');
        $q->execute([$agency,$type,$cause,$direction]);$p=$q->fetch(PDO::FETCH_ASSOC);
        return ['configured'=>(bool)$p,'parentCreditBps'=>(int)($p['parent_credit_bps']??0),
            'driverReductionBps'=>(int)($p['driver_reduction_bps']??0),
            'eventType'=>$type,'cause'=>$cause,'direction'=>$direction,
            'policyId'=>$p?(int)$p['id']:null];
    }
    public static function read(int $user,int $agency,array $body):array
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'finance.view');
        [$type,$cause,$direction]=self::fields($body);
        return self::configured(Connection::get(),$agency,$type,$cause,$direction);
    }
    public static function save(int $user,int $agency,array $body):array
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'finance.manage');
        [$type,$cause,$direction]=self::fields($body);
        $parent=$body['parentCreditBps']??null;$driver=$body['driverReductionBps']??null;
        $reason=$body['reason']??null;
        if(!is_int($parent)||!is_int($driver)||$parent<0||$parent>10000||
           $driver<0||$driver>10000||!is_string($reason)||
           mb_strlen(trim($reason))<10||mb_strlen(trim($reason))>500)
            throw new AuthException(422,'درصدهای ۰ تا ۱۰۰ و علت مستند حداقل ۱۰ نویسه لازم است.','SERVICE_CALENDAR_POLICY_VALUES_INVALID');
        $pdo=Connection::get();
        if(!self::schemaReady($pdo))throw new AuthException(503,'میگریشن ۰۱۸۷ اجرا نشده است.','SERVICE_CALENDAR_POLICY_SCHEMA_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$type,$cause,$direction,$parent,$driver,$reason):array{
            $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $q->execute([$agency]);$q->fetchColumn();
            $existing=self::configured($pdo,$agency,$type,$cause,$direction);
            if($existing['configured']&&$existing['parentCreditBps']===$parent&&
               $existing['driverReductionBps']===$driver)return $existing+['unchanged'=>true];
            $q=$pdo->prepare('INSERT INTO school_service_calendar_policies
                (agency_id,event_type,cause,direction,parent_credit_bps,driver_reduction_bps,change_reason,updated_by)
                VALUES(?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE parent_credit_bps=VALUES(parent_credit_bps),
                 driver_reduction_bps=VALUES(driver_reduction_bps),change_reason=VALUES(change_reason),
                 updated_by=VALUES(updated_by),updated_at=NOW()');
            $q->execute([$agency,$type,$cause,$direction,$parent,$driver,trim($reason),$user]);
            $current=self::configured($pdo,$agency,$type,$cause,$direction);
            $pdo->prepare('INSERT INTO school_service_calendar_policy_audit
                (agency_id,policy_id,previous_parent_credit_bps,previous_driver_reduction_bps,
                new_parent_credit_bps,new_driver_reduction_bps,reason,actor_id)
                VALUES(?,?,?,?,?,?,?,?)')->execute([$agency,$current['policyId'],
                    $existing['configured']?$existing['parentCreditBps']:null,
                    $existing['configured']?$existing['driverReductionBps']:null,
                    $parent,$driver,trim($reason),$user]);
            OperationsService::audit($user,$agency,'school_service_calendar_policy_change',
                'school_service_calendar_policies',(int)$current['policyId']);
            return $current+['unchanged'=>false];
        });
    }
    public static function estimate(array $b,array $student,array $policy,array $contractEvidence):array
    {
        $result=['policy'=>$policy,'status'=>'no_financial_change','parentCreditIrr'=>0,
            'driverReductionIrr'=>0,'periodDays'=>null,'requiresApproval'=>false];
        $parentBps=(int)$policy['parentCreditBps'];$driverBps=(int)$policy['driverReductionBps'];
        if($parentBps===0&&$driverBps===0)return $result;
        $monthlyParent=$student['monthly_fee']??null;
        $monthlyDriver=$student['driver_base_monthly']??null;
        if($monthlyParent===null||$monthlyDriver===null||
           !is_numeric($monthlyParent)||!is_numeric($monthlyDriver)||
           (float)$monthlyParent<0||(float)$monthlyDriver<0)
            return array_replace($result,['status'=>'missing_monthly_bases','parentCreditIrr'=>null,
                'driverReductionIrr'=>null]);
        $verified=SchoolServiceContractImpact::estimate($contractEvidence,(int)$monthlyParent,$b['from']);
        if(!$verified['verified']||empty($contractEvidence['contract'])||
           $b['to']>(string)$contractEvidence['contract']['end_date'])
            return array_replace($result,['status'=>'contract_not_reconciled',
                'parentCreditIrr'=>null,'driverReductionIrr'=>null]);
        $year=(string)$contractEvidence['contract']['academic_year'];
        try{
            $parent=ContractBilling::quote($year,$b['from'],$b['to'],(int)$monthlyParent);
            $driver=ContractBilling::quote($year,$b['from'],$b['to'],(int)$monthlyDriver);
        }catch(AuthException $e){
            return array_replace($result,['status'=>'invalid_academic_period',
                'parentCreditIrr'=>null,'driverReductionIrr'=>null]);
        }
        // Round exactly once per calendar event and person; never per day.
        $credit=-intdiv($parent['amount']*$parentBps+5000,10000);
        $reduction=-intdiv($driver['amount']*$driverBps+5000,10000);
        return ['policy'=>$policy,'status'=>'financial_proposal_ready','parentCreditIrr'=>$credit,
            'driverReductionIrr'=>$reduction,'periodDays'=>$parent['days'],
            'requiresApproval'=>($credit!==0||$reduction!==0)];
    }
    public static function createPending(PDO $pdo,int $agency,int $event,int $student,array $estimated):void
    {
        if(($estimated['status']??null)!=='financial_proposal_ready')return;
        foreach(['student_credit'=>$estimated['parentCreditIrr'],'payroll_correction'=>$estimated['driverReductionIrr']] as $type=>$amount){
            if($amount===0)continue;
            $evidence='پیشنهاد سامانه بر اساس سیاست مستند شماره '.
                ($estimated['policy']['policyId']??'نامشخص').
                ' و پیش‌نمایش رخداد؛ نیازمند تأیید مالی مستقل';
            $pdo->prepare('INSERT INTO school_service_change_adjustments
                (agency_id,change_event_id,student_id,adjustment_kind,amount_irr,status,evidence)
                VALUES(?,?,?,?,?,\'pending\',?)')
                ->execute([$agency,$event,$student,$type,$amount,$evidence]);
        }
    }
}
