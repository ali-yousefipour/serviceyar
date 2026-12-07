<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\Math\FractionOverflowGuard;

/** Approval-time provenance, not a reconstruction from today's settings. */
final class ApprovedPayrollDeductionPolicy
{
    private const VERSION='source_aware_rational_v3';
    private const FIELDS=['earned','deductible_gross','exempt_gross','net_earned',
        'total_deductions','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction'];

    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM payroll_approved_deduction_policies LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }

    private static function amount(mixed $v):?int
    {
        if(!is_int($v)&&!is_string($v))return null;
        if(!preg_match('/^(0|[1-9][0-9]{0,15})(?:\.0{1,2})?$/D',(string)$v,$m))return null;
        return (int)$m[1];
    }

    private static function basis(array $line):?array
    {
        if(($line['policy_version']??null)!==self::VERSION)return null;
        $out=[];
        foreach(self::FIELDS as $field){
            $out[$field]=self::amount($line[$field]??null);
            if($out[$field]===null)return null;
        }
        if($out['earned']!==$out['deductible_gross']+$out['exempt_gross'])return null;
        return $out;
    }

    private static function fingerprint(array $basis):string
    {
        return hash('sha256',json_encode([self::VERSION,$basis],JSON_THROW_ON_ERROR));
    }

    /** The vector is valid only when it reproduces all posted components. */
    public static function verify(array $line,array $rates):bool
    {
        $basis=self::basis($line);
        if($basis===null)return false;
        try{$settled=PayrollEngine::settlePosted($basis['earned'],$basis['deductible_gross'],$rates);}
        catch(\InvalidArgumentException|\OverflowException $e){return false;}
        foreach($basis as $k=>$v)if($k!=='earned'&&($settled[$k]??null)!==$v)return false;
        return true;
    }

    public static function capture(PDO $pdo,int $agency,int $document,int $user):void
    {
        if(!$pdo->inTransaction())throw new \LogicException('Approval transaction required');
        // Older deployments can continue approving ordinary documents. The
        // new historical adjustment path refuses undocumented agency rates.
        if(!self::schemaReady($pdo))return;
        $rates=[];
        foreach(DriverDeductionPolicy::rates($agency,$pdo) as $k=>$v)$rates[$k]=(int)round($v*1000);
        $q=$pdo->prepare("SELECT l.* FROM payroll_document_lines l JOIN payroll_documents d ON d.id=l.document_id
            WHERE d.id=? AND d.agency_id=? AND d.status='approved' ORDER BY l.driver_id FOR UPDATE");
        $q->execute([$document,$agency]);$lines=$q->fetchAll(PDO::FETCH_ASSOC);
        $insert=$pdo->prepare('INSERT INTO payroll_approved_deduction_policies
            (agency_id,document_id,driver_id,line_fingerprint,rates_json,approved_by) VALUES(?,?,?,?,?,?)');
        foreach($lines as $line){
            if(($line['policy_version']??null)!==self::VERSION)continue;
            if(!self::verify($line,$rates))
                throw new AuthException(409,'بردار نرخ کسورات با مبالغ تأییدشده سند تطبیق ندارد.','PAYROLL_POLICY_SNAPSHOT_MISMATCH');
            $insert->execute([$agency,$document,$line['driver_id'],self::fingerprint(self::basis($line)),
                json_encode($rates,JSON_THROW_ON_ERROR),$user]);
        }
    }

    /** Latest approval is authoritative, but must still match the original line. */
    public static function load(PDO $pdo,int $agency,int $document,int $driver,array $line):?array
    {
        $basis=self::basis($line);
        if($basis===null||!self::schemaReady($pdo))return null;
        $q=$pdo->prepare('SELECT id,line_fingerprint,rates_json FROM payroll_approved_deduction_policies
            WHERE agency_id=? AND document_id=? AND driver_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $q->execute([$agency,$document,$driver]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||!hash_equals($row['line_fingerprint'],self::fingerprint($basis)))return null;
        $rates=json_decode($row['rates_json'],true,512,JSON_THROW_ON_ERROR);
        if(!is_array($rates)||!self::verify($line,$rates))return null;
        return ['id'=>(int)$row['id'],'rates'=>$rates,'fingerprint'=>$row['line_fingerprint']];
    }

    /** Re-settle the aggregate entitlement after earlier independently posted
     * deltas. The difference of rounded settlements telescopes exactly. */
    public static function difference(array $line,array $rates,array $previous,int $grossDelta,int $deductibleDelta):array
    {
        if(!self::verify($line,$rates))throw new \InvalidArgumentException('Invalid original policy');
        $basis=self::basis($line);
        $gross=$basis['earned'];$deductible=$basis['deductible_gross'];$deductions=$basis['total_deductions'];
        foreach($previous as $r){
            $gross=FractionOverflowGuard::add($gross,$r['gross']);
            $deductible=FractionOverflowGuard::add($deductible,$r['deductible']);
            $deductions=FractionOverflowGuard::add($deductions,$r['deductions']);
        }
        $before=PayrollEngine::settlePosted($gross,$deductible,$rates);
        if($before['total_deductions']!==$deductions)throw new \InvalidArgumentException('Prior adjustments do not reconcile');
        $after=PayrollEngine::settlePosted(FractionOverflowGuard::add($gross,$grossDelta),
            FractionOverflowGuard::add($deductible,$deductibleDelta),$rates);
        $delta=$after['total_deductions']-$before['total_deductions'];
        return ['deductionsDeltaIrr'=>$delta,'netDeltaIrr'=>$grossDelta-$delta,'before'=>$before,'after'=>$after];
    }
}
