<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/**
 * Evidence-only prorated value remaining after an actual last service day.
 * This is not a contractual refund determination and never posts a ledger row.
 */
final class SchoolServiceContractImpact
{
    public static function fetch(PDO $pdo,int $agency,int $student,string $lastDay):array
    {
        $q=$pdo->prepare("SELECT c.id AS contract_id,c.contract_no,c.start_date,c.end_date,
            c.amount AS contract_amount,c.status AS contract_status,m.academic_year,
            i.id AS invoice_id,i.amount AS original_invoice_amount,i.status AS invoice_status
            FROM student_contract_invoices m
            JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id
            JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=m.agency_id
            WHERE m.agency_id=? AND m.student_id=?
              AND c.start_date<=? AND c.end_date>=? AND c.status<>'cancelled'
            ORDER BY c.id DESC LIMIT 2");
        $q->execute([$agency,$student,$lastDay,$lastDay]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1)return ['status'=>count($rows)>1?'multiple_contracts':'no_verified_contract',
            'canEstimate'=>false,'contract'=>null];
        $row=$rows[0];
        return ['status'=>'single_contract','canEstimate'=>true,'contract'=>$row];
    }
    public static function estimate(array $evidence,int $monthly,string $lastDay):array
    {
        if(empty($evidence['canEstimate'])||empty($evidence['contract'])){
            return ['status'=>$evidence['status']??'no_verified_contract','verified'=>false,
                'unservedDays'=>null,'illustrativeUnservedValueIrr'=>null,
                'contractId'=>null,'invoiceId'=>null];
        }
        $c=$evidence['contract'];$year=(string)$c['academic_year'];
        $start=(string)$c['start_date'];$end=(string)$c['end_date'];
        $id=(int)$c['contract_id'];$invoiceId=(int)$c['invoice_id'];
        if($monthly<0||!OperationsService::validDate($lastDay)||!OperationsService::validDate($start)
            ||!OperationsService::validDate($end)||$start>$lastDay||$end<$lastDay)
            return ['status'=>'invalid_contract_evidence','verified'=>false,'contractId'=>$id,
                'invoiceId'=>$invoiceId,'unservedDays'=>null,'illustrativeUnservedValueIrr'=>null];
        try{
            $full=ContractBilling::quote($year,$start,$end,$monthly);
            $remainingStart=(new \DateTimeImmutable($lastDay))->modify('+1 day')->format('Y-m-d');
            $unserved=$remainingStart<=$end?ContractBilling::quote($year,$remainingStart,$end,$monthly)
                :['amount'=>0,'days'=>0];
        }catch(AuthException $e){
            return ['status'=>'invalid_contract_evidence','verified'=>false,'contractId'=>$id,
                'invoiceId'=>$invoiceId,'unservedDays'=>null,'illustrativeUnservedValueIrr'=>null];
        }
        // If a discount or tariff changed since contract signing, guessing
        // a credit from today's student monthly rate is unsafe. Fail closed.
        $matches=abs($full['amount']-(int)$c['contract_amount'])<=1
            &&abs($full['amount']-(int)$c['original_invoice_amount'])<=1;
        return ['status'=>$matches?'verified_monthly_rate':'rate_or_document_mismatch',
            'verified'=>$matches,'contractId'=>$id,'invoiceId'=>$invoiceId,
            'contractStart'=>$start,'contractEnd'=>$end,'originalContractIrr'=>(int)$c['contract_amount'],
            'originalInvoiceIrr'=>(int)$c['original_invoice_amount'],
            'unservedDays'=>$matches?$unserved['days']:null,
            'illustrativeUnservedValueIrr'=>$matches?$unserved['amount']:null,
            'refundPolicy'=>'manual_review_required'];
    }
}
