<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\Math\Fraction;

/** An explicit, period-specific finance decision, never inferred from fee_source. */
final class PayrollAuthorizedBasis
{
    public const VERSION='authorized-gross-188-v1';

    public static function load(PDO $p,int $aid,string $from,string $to,bool $includeRetired=false):array
    {
        try{
            $q=$p->prepare('SELECT driver_id,reference_share,members_json,evidence_reference FROM payroll_authorized_gross WHERE agency_id=? AND period_from=? AND period_to=? ORDER BY driver_id');
            $q->execute([$aid,$from,$to]);$out=[];
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
                $decoded=json_decode($row['members_json'],true,512,JSON_THROW_ON_ERROR);
                if(($decoded['mode']??null)==='dated_tariff_v1'){
                    $row=$decoded['archivedDecision'];
                    if(!$includeRetired)$row['retired_to_dated_tariff']=true;
                    $out[(int)$row['driver_id']]=$row;continue;
                }
                $row['members']=$decoded;
                unset($row['members_json']);$out[(int)$row['driver_id']]=$row;
            }
            return $out;
        }catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return [];throw $e;}
    }

    private static function reject():never
    {
        throw new AuthException(409,'مبنای مصوب حقوق با کارکرد یا تخصیص فعلی مطابقت ندارد؛ مستندات همان دوره را بازبینی کنید.','AUTHORIZED_PAYROLL_BASIS_STALE');
    }

    private static function integer(mixed $v):int
    {
        if(is_int($v)&&$v>=0)return $v;
        if(is_float($v)&&$v>=0&&$v<=9007199254740991&&floor($v)===$v)return (int)$v;
        if(is_string($v)&&preg_match('/^[0-9]+(?:\.0+)?$/D',$v)){
            $digits=ltrim(explode('.',$v)[0],'0');if($digits==='')return 0;
            if(strlen($digits)<strlen((string)PHP_INT_MAX)||(strlen($digits)===strlen((string)PHP_INT_MAX)&&strcmp($digits,(string)PHP_INT_MAX)<=0))return (int)$digits;
        }
        self::reject();
    }

    /** Allocate a fixed posted deduction across member capacities exactly. */
    private static function allocate(int $target,array $capacities):array
    {
        $sum=array_sum($capacities);
        if($target<0||$target>$sum)self::reject();
        $parts=[];
        foreach($capacities as $k=>$v)$parts[$k]=$sum?(new Fraction($v))->mul(new Fraction($target,$sum)):new Fraction(0);
        return MoneyRoundingPolicy::allocateToTarget($parts,$target);
    }

    /** Diagnose stale decisions individually without weakening the strict
     * batch settlement. Include disappeared members/drivers from the original
     * decision so health checks never report the period as ready by mistake. */
    public static function staleConflicts(array $rows,array $approved):array
    {
        $byId=[];foreach($rows as $row)$byId[(int)$row['id']]=$row;
        $out=[];
        foreach($approved as $id=>$decision){
            if(!empty($decision['retired_to_dated_tariff']))continue;
            $id=(int)$id;$row=$byId[$id]??null;
            try{self::apply($row===null?[]:[$row],[$id=>$decision]);continue;}
            catch(AuthException $e){if($e->codeName!=='AUTHORIZED_PAYROLL_BASIS_STALE')throw $e;}
            $members=[];
            foreach(($decision['members']??[]) as $m){
                $service=(int)($m['serviceId']??0);$student=(int)($m['studentId']??0);
                $members[$service.':'.$student]=['serviceId'=>$service,'studentId'=>$student];
            }
            foreach($row['service_details']??[] as $service){
                foreach($service['members']??[] as $m){
                    $sid=(int)$service['serviceId'];$student=(int)$m['id'];
                    $members[$sid.':'.$student]=['serviceId'=>$sid,'studentId'=>$student,
                        'serviceName'=>$service['title']??'','studentName'=>$m['name']??''];
                }
            }
            if(!$members)$members[]=['serviceId'=>0,'studentId'=>0];
            foreach($members as $member)$out[]=$member+[
                'driverId'=>$id,'driverName'=>trim(($row['first_name']??'').' '.($row['last_name']??'')),
                'reasonCode'=>'AUTHORIZED_PAYROLL_BASIS_STALE','field'=>'authorized_gross',
                'reason'=>'مبنای مصوب حقوق با تخصیص یا کارکرد فعلی دوره مطابقت ندارد.',
                'suggestedAction'=>'مبنای مصوب همین دوره باید با مستندات جدید دوباره تأیید شود؛ سند حقوق قطعی صادر نکنید.',
                'severity'=>'blocking','affectedDriverIds'=>[$id]];
        }
        return $out;
    }

    public static function apply(array $rows,array $approved):array
    {
        if(!$approved)return $rows;
        // Keep original rounding anchors for untouched approvals. Retiring one
        // driver must not redistribute a rial of another approved deduction.
        $anchors=[];
        foreach($approved as $id=>$decision)if(!empty($decision['retired_to_dated_tariff'])){
            $sum=0;foreach($decision['members'] as $member)$sum=\ServiceYar\Domain\Math\FractionOverflowGuard::add($sum,self::integer($member['gross']));
            $anchors[$id]=$sum;unset($approved[$id]);
        }
        if(!$approved)return $rows;
        $grosses=[];$located=[];$memberGross=[];
        foreach($rows as $i=>&$row){
            $id=(int)$row['id'];if(!isset($approved[$id]))continue;
            $decision=$approved[$id];$located[$id]=$i;
            if(self::integer($row['earned'])!==self::integer($decision['reference_share'])
                ||trim((string)$decision['evidence_reference'])===''||!is_array($decision['members']))self::reject();
            $expected=[];
            foreach($decision['members'] as $m){
                $key=self::integer($m['serviceId']).':'.self::integer($m['studentId']);
                if(isset($expected[$key]))self::reject();
                $expected[$key]=$m;
            }
            $gross=0;$reference=0;$row['reference_driver_share']=self::integer($row['earned']);
            foreach($row['service_details'] as &$service){
                $service['referenceEarnedGross']=self::integer($service['earnedGross']);
                $service['referenceMonthlyGross']=self::integer($service['monthlyGross']);
                $serviceGross=0;$serviceReference=0;
                if(count($service['members']??[])!==(int)$service['studentCount'])self::reject();
                foreach($service['members'] as &$member){
                    $key=(int)$service['serviceId'].':'.(int)$member['id'];
                    $m=$expected[$key]??null;if(!$m)self::reject();
                    foreach(['earnedGross'=>'referenceEarned','activeDays'=>'activeDays','serviceDays'=>'serviceDays','periodDiscount'=>'periodDiscount'] as $actual=>$saved){
                        if(self::integer($member[$actual]??null)!==self::integer($m[$saved]??null))self::reject();
                    }
                    if(($member['feeSource']??null)!==($m['feeSource']??null))self::reject();
                    $base=self::integer($m['gross']);$old=self::integer($member['earnedGross']);
                    $member['referenceEarnedGross']=$old;
                    $member['earnedGross']=$base;$member['deductibleGross']=$base;
                    $member['grossBasisType']='authorized_period_gross';
                    $member['grossEvidenceReference']=$decision['evidence_reference'];
                    $memberGross[$id][$key]=$base;
                    $serviceGross+=$base;$serviceReference+=$old;
                    unset($expected[$key]);
                }unset($member);
                if($serviceReference!==$service['referenceEarnedGross'])self::reject();
                $service['earnedGross']=$serviceGross;$service['deductibleGross']=$serviceGross;
                // monthlyGross remains the original monthly reference; the
                // authorized amount is a period total, not a guessed monthly rate.
                $service['grossBasisType']='authorized_period_gross';
                $gross+=$serviceGross;$reference+=$serviceReference;
            }unset($service);
            if($expected||$reference!==self::integer($decision['reference_share']))self::reject();
            if($gross>0&&empty($row['estimate_requires_confirmation']))self::reject();
            $grosses[$id]=$gross;
        }unset($row);
        if(count($located)!==count($approved))self::reject();
        $final=PayrollEngine::finalize($grosses+$anchors);
        foreach($final as $id=>$result){
            if(isset($anchors[$id]))continue;
            $i=$located[$id];$row=&$rows[$i];
            $capacities=self::allocate($result['total_deductions'],$memberGross[$id]??[]);
            $parts=[];
            foreach(array_keys(PayrollEngine::RATES) as $field){
                $allocation=self::allocate($result[$field.'_deduction'],$capacities);
                foreach($allocation as $key=>$amount){$parts[$key][$field]=$amount;$capacities[$key]-=$amount;}
            }
            foreach($row['service_details'] as &$service){
                if(!isset($service['members']))continue;
                foreach($service['members'] as &$member){
                    $key=(int)$service['serviceId'].':'.(int)$member['id'];
                    $member['authorizedDeductions']=$parts[$key]??[];
                }unset($member);
            }unset($service);
            $row=array_merge($row,$result);
            $row['deduction_origin']=self::VERSION;$row['policy_version']=self::VERSION;
            $row['gross_basis_type']='authorized_period_gross';
            $row['gross_evidence_reference']=$approved[$id]['evidence_reference'];
            $row['balance']=$row['net_earned']-$row['paid'];
            unset($row);
        }
        return $rows;
    }
}
