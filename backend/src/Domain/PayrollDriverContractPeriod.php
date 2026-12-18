<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

/** Resolve active driver contracts for a payroll period without changing documents. */
final class PayrollDriverContractPeriod
{
    /** @return array{status:string,contract:?array,equivalentCount:int} */
    public static function resolve(array $contracts,string $from,string $to):array
    {
        if(!OperationsService::validDate($from)||!OperationsService::validDate($to)||$from>$to)
            return self::ambiguous();

        $overlapping=[];
        foreach($contracts as $contract){
            if(!is_array($contract))return self::ambiguous();
            $start=$contract['start_date']??null;
            $end=$contract['end_date']??null;
            if(!is_string($start)||!OperationsService::validDate($start)||
                ($end!==null&&(!is_string($end)||!OperationsService::validDate($end))))
                return self::ambiguous();
            if($end!==null&&$end<$start){
                if($start<=$to&&$end>=$from)return self::ambiguous();
                continue;
            }
            if($start>$to||($end!==null&&$end<$from))continue;
            $overlapping[]=[
                'contract'=>$contract,
                'from'=>max($from,$start),
                'to'=>min($to,$end??$to),
                'amount'=>self::amountKey($contract['amount']??null)
            ];
        }
        if(!$overlapping)return ['status'=>'none','contract'=>null,'equivalentCount'=>0];
        if(count($overlapping)===1)return [
            'status'=>'resolved','contract'=>$overlapping[0]['contract'],'equivalentCount'=>1
        ];

        // Legacy copies may coexist from before issuance was serialized. They
        // are safe for this estimate only when every payroll-relevant value is
        // identical after clipping to the selected period.
        $reference=$overlapping[0];
        if($reference['amount']===null)return self::ambiguous();
        foreach(array_slice($overlapping,1) as $candidate){
            if($candidate['from']!==$reference['from']||$candidate['to']!==$reference['to']||
                $candidate['amount']===null||$candidate['amount']!==$reference['amount'])
                return self::ambiguous();
        }
        usort($overlapping,static fn(array $a,array $b):int=>
            (int)($a['contract']['id']??0)<=>(int)($b['contract']['id']??0));
        return ['status'=>'resolved','contract'=>$overlapping[0]['contract'],
            'equivalentCount'=>count($overlapping)];
    }

    private static function amountKey(mixed $amount):?string
    {
        if(!is_int($amount)&&!is_string($amount))return null;
        $digits=(string)$amount;
        if(!preg_match('/\A(\d+)(?:\.(\d+))?\z/',$digits,$parts))return null;
        $whole=ltrim($parts[1],'0');
        $whole=$whole===''?'0':$whole;
        $fraction=rtrim($parts[2]??'','0');
        return $fraction===''?$whole:$whole.'.'.$fraction;
    }

    /** @return array{status:string,contract:null,equivalentCount:int} */
    private static function ambiguous():array
    {
        return ['status'=>'ambiguous','contract'=>null,'equivalentCount'=>0];
    }
}
