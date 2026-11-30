<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/**
 * Contractual driver PAYROLL deductions (historical defaults preserved).
 * Official 3%/1%/7% parent-side tariff shares are NOT payroll withholdings
 * merely because their labels overlap. No coordination distribution occurs here.
 */
final class DriverDeductionPolicy
{
    public const KEY='driver_deduction_rates';
    public const DEFAULTS=[
        'supervision'=>3.0,
        'coordination'=>1.0,
        'overhead'=>7.0,
        'insurance'=>7.8,
    ];

    public static function validate(mixed $value): string
    {
        if (is_string($value)) $value=json_decode($value,true);
        if (!is_array($value)||count($value)!==count(self::DEFAULTS)||array_diff(array_keys(self::DEFAULTS),array_keys($value))) {
            throw new AuthException(422,'چهار درصد کسورات باید به‌صورت کامل مشخص شوند.','INVALID_DEDUCTION_RATES');
        }
        $out=[];
        foreach (self::DEFAULTS as $key=>$default) {
            $v=$value[$key];
            if (!is_numeric($v)||!is_finite((float)$v)||(float)$v<0||(float)$v>100) {
                throw new AuthException(422,'درصد کسورات نامعتبر است.','INVALID_DEDUCTION_RATES');
            }
            $out[$key]=round((float)$v,3);
        }
        if (array_sum($out)>100) {
            throw new AuthException(422,'مجموع کسورات نباید بیشتر از ۱۰۰ درصد باشد.','INVALID_DEDUCTION_RATES');
        }
        return json_encode($out,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }

    public static function rates(int $agencyId,?\PDO $pdo=null): array
    {
        if ($agencyId<=0) return self::DEFAULTS;
        $stmt=($pdo??Connection::get())->prepare('SELECT setting_value FROM agency_settings WHERE agency_id=:a AND setting_key=:k LIMIT 1');
        $stmt->execute(['a'=>$agencyId,'k'=>self::KEY]);
        $stored=$stmt->fetchColumn();
        if ($stored===false||$stored===null||$stored==='') return self::DEFAULTS;
        $decoded=json_decode((string)$stored,true);
        if (!is_array($decoded)) return self::DEFAULTS;
        try {return json_decode(self::validate($decoded),true,512,JSON_THROW_ON_ERROR);}
        catch (\Throwable) {return self::DEFAULTS;}
    }

    public static function workBasisSchemaReady(\PDO $pdo):bool
    {
        try{$pdo->query('SELECT amount_basis FROM driver_work LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1054)return false;throw $e;}
    }

    /** The taxi tariff stores an independent driver share, not a deductible gross.
     * Official parent-side tariff components remain independent.
     * Recorded work with unknown provenance is handled separately by callers.
     */
    public static function deductibleBasis(float $amount,string $source):float
    {
        if(!in_array($source,['taxi','agency','agreed'],true))
            throw new AuthException(422,'منبع مبنای مالی نامعتبر است.','INVALID_FEE_SOURCE');
        return $source==='taxi'?0.0:$amount;
    }

    public static function settlement(float $gross,float $deductible,array $rates):array
    {
        if(!is_finite($gross)||!is_finite($deductible)||$gross<0||$deductible<0||$deductible>$gross)
            throw new AuthException(422,'مبنای کسورات با مبلغ حقوق سازگار نیست.','INVALID_DRIVER_BASE');
        // Whole-rial operational payroll uses the exact engine. Historical
        // fractional-rial records retain the existing decimal compatibility path.
        $exact=$gross<=9007199254740991 && floor($gross)===$gross && floor($deductible)===$deductible;
        if($exact){
            $milli=[];
            foreach(self::DEFAULTS as $key=>$default)$milli[$key]=(int)round((float)$rates[$key]*1000);
            $parts=array_map('floatval',PayrollEngine::settlePosted((int)$gross,(int)$deductible,$milli));
            foreach(self::DEFAULTS as $key=>$default)$parts[$key.'_rate']=(float)$rates[$key];
            $parts['independent_of_parent_fare_shares']=true;
            $parts['coordination_beneficiary_allocation']='not_performed';
        }else{
            $parts=self::calculate($deductible,$rates);
            $parts['net_earned']=max(0,round($gross)-$parts['total_deductions']);
        }
        $parts['deductible_gross']=$deductible;
        $parts['exempt_gross']=$gross-$deductible;
        $parts['deduction_rate']=$gross>0?100*$parts['total_deductions']/$gross:0.0;
        $parts['deduction_origin']=$exact?'source_aware_rational_v3':'source_aware_driver_settlement';
        return $parts;
    }

    /** Informational allocation of billed parent tuition, not a driver
     * deduction or a cash receipt. The published tariff itself is unchanged. */
    public static function parentAllocation(int $tuition,array $rates):array
    {
        $parts=self::calculate((float)$tuition,$rates);
        return ['tuitionRials'=>$tuition,'supervisionRials'=>(int)$parts['supervision_deduction'],
            'coordinationRials'=>(int)$parts['coordination_deduction'],'overheadRials'=>(int)$parts['overhead_deduction'],'insuranceRials'=>(int)$parts['insurance_deduction'],
            'totalSharesRials'=>(int)$parts['total_deductions'],'remainingRials'=>(int)$parts['net_earned'],
            'basis'=>'billed_parent_tuition','posted'=>false];
    }

    public static function calculate(float $gross,array $rates): array
    {
        $gross=max(0,$gross);
        $amounts=[];
        foreach (self::DEFAULTS as $key=>$default) {
            $amounts[$key.'_deduction']=round($gross*(float)$rates[$key]/100);
            $amounts[$key.'_rate']=(float)$rates[$key];
        }
        $total=array_sum(array_filter($amounts,fn($k)=>str_ends_with($k,'_deduction'),ARRAY_FILTER_USE_KEY));
        // Independent rounding of components can exceed gross by a rial or
        // two at near-100% rates. Reduce the largest rounded components only
        // in this edge case so the ledger and net amount always reconcile.
        $excess=max(0,$total-round($gross));
        if($excess>0){
            $keys=array_map(static fn($k)=>$k.'_deduction',array_keys(self::DEFAULTS));
            usort($keys,static fn($a,$b)=>$amounts[$b]<=>$amounts[$a]);
            foreach($keys as $key){
                $reduce=min($excess,$amounts[$key]);$amounts[$key]-=$reduce;$excess-=$reduce;$total-=$reduce;
                if($excess<=0)break;
            }
        }
        return $amounts+[
            'deduction_origin'=>'agency_driver_payroll_policy',
            'independent_of_parent_fare_shares'=>true,
            'coordination_beneficiary_allocation'=>'not_performed',
            'deduction_rate'=>array_sum($rates),
            'total_deductions'=>$total,
            'net_earned'=>max(0,round($gross)-$total)
        ];
    }
}
