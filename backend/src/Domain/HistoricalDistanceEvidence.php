<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/** Discover existing immutable evidence; never promote mutable cache or a
 * posted part-month total to an undocumented historical monthly rate. */
final class HistoricalDistanceEvidence
{
    private static function amount(mixed $v):?int
    {
        if((!is_int($v)&&!is_string($v))||!preg_match('/^(0|[1-9][0-9]{0,11})(?:\.0{1,2})?$/D',(string)$v,$m))return null;
        return (int)$m[1];
    }

    /** The signed stream supplies old rates only. A non-agreed alternate
     * distance still requires a dated tariff sheet. */
    public static function signedBasis(array $periods,int $driver,int $vehicle,string $from,string $to):?array
    {
        if(!$periods)return null;
        try{$segments=HistoricalDistanceTimeline::original($periods,$driver,$vehicle,$from,$to);}
        catch(AuthException $e){return null;}
        if(count($segments)!==1)return null;
        $km=null;$ids=[];
        foreach($periods as $p){
            if($p['effective_date']>=$to)continue;
            $decision=json_decode((string)($p['decision_snapshot']??'{}'),true,512,JSON_THROW_ON_ERROR);
            $snapshot=json_decode((string)($p['calculation_snapshot']??'{}'),true,512,JSON_THROW_ON_ERROR);
            $candidate=($decision['source']??'')==='student_distance'?($decision['input']['distanceKm']??null):($snapshot['student']['tariff_distance_km']??null);
            if($candidate!==null&&is_numeric($candidate)&&(float)$candidate===(float)(int)$candidate&&(int)$candidate>=1&&(int)$candidate<=999)
                $km=(int)$candidate;
            $ids[]=(int)$p['id'];
        }
        // The next signed class change may prove the same distance before its
        // class boundary; a later distance change never proves the old km.
        if($km===null){
            foreach($periods as $p){
                if($p['effective_date']<$from)continue;
                $decision=json_decode((string)($p['decision_snapshot']??'{}'),true,512,JSON_THROW_ON_ERROR);
                if(($decision['source']??'')==='student_distance')break;
                $snapshot=json_decode((string)($p['calculation_snapshot']??'{}'),true,512,JSON_THROW_ON_ERROR);
                $candidate=$snapshot['student']['tariff_distance_km']??null;
                if($candidate!==null&&is_numeric($candidate)&&(float)$candidate===(float)(int)$candidate&&(int)$candidate>=1&&(int)$candidate<=999){
                    $km=(int)$candidate;$ids[]=(int)$p['id'];break;
                }
            }
        }
        if($km===null)return null;
        $s=$segments[0];
        return ['oldDistanceKm'=>$km,'vehicleClass'=>$s['vehicleClass'],'feeSource'=>$s['feeSource'],
            'oldParent'=>$s['oldParent'],'oldDriver'=>$s['oldDriver'],'signedRateIds'=>array_values(array_unique($ids))];
    }

    public static function collect(PDO $pdo,int $agency,int $student,int $service,int $driver,int $vehicle,
        array $contract,array $periods,string $from,string $to):array
    {
        $snapshot=json_decode((string)($contract['snapshot_json']??'{}'),true);
        $values=is_array($snapshot)?($snapshot['values']??[]):[];
        $contractEvidence=['contractId'=>(int)$contract['id'],'from'=>$contract['start_date'],'to'=>$contract['end_date'],
            'monthlyFee'=>self::amount($values['monthlyFee']??null),'distanceKm'=>self::amount($values['distanceKm']??null),
            'kind'=>'original_contract_snapshot_not_full_rate_timeline'];
        $q=$pdo->prepare("SELECT d.id,d.document_no,d.date_from,d.date_to,r.source_mode,r.details_json
            FROM payroll_documents d JOIN payroll_report_detail_snapshots r ON r.document_id=d.id AND r.driver_id=?
            WHERE d.agency_id=? AND d.status='approved' AND d.date_from<? AND d.date_to>=?
            ORDER BY d.date_from,d.id");
        $q->execute([$driver,$agency,$to,$from]);$payroll=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $doc){
            $details=json_decode((string)$doc['details_json'],true,512,JSON_THROW_ON_ERROR);
            foreach($details as $s){
                if((int)($s['serviceId']??0)!==$service)continue;
                foreach($s['members']??[] as $m){
                    if((int)($m['id']??0)!==$student)continue;
                    $payroll[]=['documentId'=>(int)$doc['id'],'documentNo'=>$doc['document_no'],
                        'from'=>$doc['date_from'],'to'=>$doc['date_to'],'sourceMode'=>$doc['source_mode'],
                        'distanceKm'=>self::amount($m['distanceKm']??null),'feeSource'=>$m['feeSource']??null,
                        'periodGrossIrr'=>self::amount($m['periodGross']??null),'earnedGrossIrr'=>self::amount($m['earnedGross']??null),
                        'activeDays'=>self::amount($m['activeDays']??null),'serviceDays'=>self::amount($m['serviceDays']??null),
                        'kind'=>'approved_member_period_snapshot_not_monthly_tariff'];
                }
            }
        }
        return ['signedOldBasis'=>self::signedBasis($periods,$driver,$vehicle,$from,$to),
            'originalContract'=>$contractEvidence,'approvedPayroll'=>$payroll,
            'alternateRateRequired'=>true,'currentCacheUsed'=>false];
    }
}
