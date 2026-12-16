<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Allocation of real posted cash only. Negative entitlement requires an actual
 * posted driver receipt; it is never fabricated as a negative payment. */
final class FinalizedPayrollSettlement
{
    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM finalized_payroll_adjustment_settlements LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }
    private static function scope(int $user,int $agency,bool $write):PDO
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,$write?'finance.manage':'finance.view');
        $pdo=Connection::get();
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۹۹ تسویه تعدیلات حقوق لازم است.','PAYROLL_SETTLEMENT_SCHEMA_REQUIRED');
        return $pdo;
    }
    private static function rows(PDO $pdo,string $sql,array $args):array
    {
        $q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private static function positive(mixed $v):int
    {
        if((!is_string($v)&&!is_int($v))||!preg_match('/^[1-9][0-9]{0,11}(?:\.0{1,2})?$/D',(string)$v))
            throw new AuthException(422,'مبلغ تسویه باید ریال صحیح مثبت باشد.','INVALID_SETTLEMENT_AMOUNT');
        return (int)$v;
    }
    private static function adjustment(PDO $pdo,int $agency,int $id):array
    {
        $rows=self::rows($pdo,"SELECT a.*,DATE(a.created_at+INTERVAL 210 MINUTE) AS recorded_date
            FROM financial_reconstruction_finalized_payroll_deltas a
            JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id AND r.status='applied'
            JOIN payroll_documents d ON d.id=a.document_id AND d.agency_id=a.agency_id AND d.status='approved'
            WHERE a.agency_id=? AND a.id=? FOR UPDATE",[$agency,$id]);
        if(count($rows)!==1)throw new AuthException(404,'تعدیل قطعی حقوق یافت نشد.','PAYROLL_ADJUSTMENT_NOT_FOUND');
        $a=$rows[0];$prior=self::rows($pdo,'SELECT id,amount_irr,source_resource,source_id FROM finalized_payroll_adjustment_settlements
            WHERE agency_id=? AND adjustment_id=? ORDER BY id FOR UPDATE',[$agency,$id]);
        $net=(int)$a['net_delta_irr'];$paid=array_sum(array_map(static fn($r)=>(int)$r['amount_irr'],$prior));
        $remain=$net-$paid;
        if(($net>0&&($paid<0||$remain<0))||($net<0&&($paid>0||$remain>0))||($net===0&&$paid!==0))
            throw new AuthException(409,'سوابق تسویه تعدیل ناسازگار است.','PAYROLL_SETTLEMENT_CONFLICT');
        return ['adjustment'=>$a,'prior'=>$prior,'remainingIrr'=>$remain];
    }
    private static function input(array $body):array
    {
        $resource=$body['sourceResource']??null;$id=$body['sourceId']??null;
        $reference=$body['reference']??null;
        if(!in_array($resource,['driver-payments','ledger'],true)||!is_int($id)||$id<1
            ||!is_string($reference)||mb_strlen(trim($reference))<10||mb_strlen(trim($reference))>500)
            throw new AuthException(422,'سابقه مالی و شرح اختصاص آن به تعدیل لازم است.','INVALID_SETTLEMENT_EVIDENCE');
        return ['sourceResource'=>$resource,'sourceId'=>$id,'reference'=>trim($reference)];
    }
    private static function plan(PDO $pdo,int $agency,int $id,array $input):array
    {
        $state=self::adjustment($pdo,$agency,$id);$a=$state['adjustment'];$remaining=$state['remainingIrr'];
        if($remaining===0)throw new AuthException(409,'تعدیل تسویه شده یا مبلغ خالص آن صفر است.','PAYROLL_ADJUSTMENT_SETTLED');
        $resource=$input['sourceResource'];$source=$input['sourceId'];$driver=(int)$a['driver_id'];
        if($resource==='driver-payments'){
            $rows=self::rows($pdo,"SELECT id,amount,payment_date AS paid_date,reference_no,'payment' AS direction
                FROM driver_payments WHERE agency_id=? AND driver_id=? AND id=? FOR UPDATE",[$agency,$driver,$source]);
        }else{
            $rows=self::rows($pdo,"SELECT id,amount,entry_date AS paid_date,reference_no,direction
                FROM ledger_entries WHERE agency_id=? AND party_type='driver' AND party_id=? AND is_active=1 AND id=? FOR UPDATE",
                [$agency,$driver,$source]);
        }
        if(count($rows)!==1)throw new AuthException(404,'سابقه دریافت یا پرداخت متعلق به این راننده یافت نشد.','SETTLEMENT_SOURCE_NOT_FOUND');
        $cash=$rows[0];$amount=self::positive($cash['amount']);$sign=$cash['direction']==='payment'?1:($cash['direction']==='receipt'?-1:0);
        if($sign===0||$remaining*$sign<=0||$amount>abs($remaining))
            throw new AuthException(422,'جهت دریافت/پرداخت یا مبلغ با مانده تعدیل سازگار نیست.','SETTLEMENT_AMOUNT_MISMATCH');
        $date=VehicleClassEffectiveDates::requireDate($cash['paid_date'],'تاریخ وجه');
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if($date<$a['recorded_date']||$date>$today||trim((string)$cash['reference_no'])==='')
            throw new AuthException(422,'وجه باید از زمان ثبت تعدیل، با تاریخ واقعی و شماره مرجع مستند ثبت شده باشد.','SETTLEMENT_CASH_REFERENCE_REQUIRED');
        $posted=self::rows($pdo,"SELECT d.id,d.document_no,d.total_amount,d.status FROM financial_postings fp
            JOIN accounting_documents d ON d.id=fp.document_id AND d.agency_id=fp.agency_id
            WHERE fp.agency_id=? AND fp.resource=? AND fp.source_id=? AND d.status='approved' FOR UPDATE",[$agency,$resource,$source]);
        if(count($posted)!==1||self::positive($posted[0]['total_amount'])!==$amount)
            throw new AuthException(409,'سابقه مالی باید سند حسابداری تأییدشده با مبلغ برابر داشته باشد.','SETTLEMENT_POSTED_JOURNAL_REQUIRED');
        if(self::rows($pdo,'SELECT id FROM finalized_payroll_adjustment_settlements WHERE agency_id=? AND
            ((source_resource=? AND source_id=?) OR accounting_document_id=?) FOR UPDATE',
            [$agency,$resource,$source,$posted[0]['id']]))
            throw new AuthException(409,'این سابقه مالی قبلاً برای تسویه تعدیل مصرف شده است.','SETTLEMENT_SOURCE_ALREADY_USED');
        // A payment already included in any ordinary payroll document cannot
        // be reallocated without a separate, documented payroll amendment.
        if(self::rows($pdo,"SELECT d.id FROM payroll_documents d JOIN payroll_document_lines l ON l.document_id=d.id
            WHERE d.agency_id=? AND l.driver_id=? AND d.date_from<=? AND d.date_to>=? FOR UPDATE",[$agency,$driver,$date,$date]))
            throw new AuthException(409,'برای تاریخ وجه سند حقوق دیگری وجود دارد؛ تخصیص مجدد بدون اصلاح مستند آن مجاز نیست.','SETTLEMENT_PAYROLL_PERIOD_LOCKED');
        $signed=$sign*$amount;
        $plan=['adjustmentId'=>$id,'driverId'=>$driver,'documentId'=>(int)$a['document_id'],'input'=>$input,'source'=>$cash,
            'journal'=>$posted[0],'beforeIrr'=>$remaining,'amountIrr'=>$signed,'afterIrr'=>$remaining-$signed,'prior'=>$state['prior']];
        $plan['previewFingerprint']=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));return $plan;
    }
    public static function candidates(int $user,int $agency,int $id):array
    {
        self::scope($user,$agency,true);
        return OperationsService::transaction(static function(PDO $pdo)use($agency,$id){
            $state=self::adjustment($pdo,$agency,$id);$a=$state['adjustment'];$remaining=$state['remainingIrr'];
            if(!$remaining)return [];
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
            $out=[];
            foreach(['driver-payments','ledger'] as $resource){
                if($remaining<0&&$resource==='driver-payments')continue;
                $ledger=$resource==='ledger';$table=$ledger?'ledger_entries':'driver_payments';
                $date=$ledger?'entry_date':'payment_date';$driver=$ledger?'party_id':'driver_id';
                $party=$ledger?" AND p.party_type='driver' AND p.is_active=1 AND p.direction=?":'';
                $paymentKind=$ledger?'':" AND p.payment_type='salary_payment'";
                $args=[$resource,$agency,(int)$a['driver_id']];
                if($ledger)$args[]=$remaining>0?'payment':'receipt';
                array_push($args,$a['recorded_date'],$today,abs($remaining));
                $matches=self::rows($pdo,"SELECT p.id AS sourceId,p.amount,p.$date AS paymentDate,p.reference_no AS referenceNo,d.document_no AS journalNo
                    FROM $table p JOIN financial_postings fp ON fp.agency_id=p.agency_id AND fp.resource=? AND fp.source_id=p.id
                    JOIN accounting_documents d ON d.id=fp.document_id AND d.agency_id=p.agency_id AND d.status='approved'
                    WHERE p.agency_id=? AND p.$driver=? $party $paymentKind AND p.$date BETWEEN ? AND ? AND p.amount>0 AND p.amount<=?
                    AND p.amount=d.total_amount AND TRIM(p.reference_no)<>'' AND NOT EXISTS(
                        SELECT 1 FROM finalized_payroll_adjustment_settlements s WHERE s.agency_id=p.agency_id
                        AND s.accounting_document_id=d.id)
                    AND NOT EXISTS(SELECT 1 FROM payroll_documents pd JOIN payroll_document_lines l ON l.document_id=pd.id
                        WHERE pd.agency_id=p.agency_id AND l.driver_id=p.$driver AND pd.date_from<=p.$date AND pd.date_to>=p.$date)
                    ORDER BY p.$date DESC,p.id DESC LIMIT 100",$args);
                foreach($matches as $r){
                    try{$amount=self::positive($r['amount']);}catch(AuthException $e){continue;}
                    $out[]=['sourceResource'=>$resource,'sourceId'=>(int)$r['sourceId'],'amountIrr'=>$remaining>0?$amount:-$amount,
                        'paymentDate'=>$r['paymentDate'],'referenceNo'=>$r['referenceNo'],'journalNo'=>$r['journalNo']];
                }
            }
            return $out;
        });
    }

    public static function preview(int $user,int $agency,int $id,array $body):array
    {
        self::scope($user,$agency,true);$input=self::input($body);
        return OperationsService::transaction(fn(PDO $pdo)=>self::plan($pdo,$agency,$id,$input));
    }
    public static function apply(int $user,int $agency,int $id,array $body):array
    {
        self::scope($user,$agency,true);$input=self::input($body);$key=$body['requestKey']??null;$hash=$body['previewFingerprint']??null;
        if(($body['confirmed']??null)!==true||!is_string($key)||!preg_match('/^[a-zA-Z0-9-]{16,80}$/D',$key)
            ||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))
            throw new AuthException(422,'پیش‌نمایش، تأیید و شناسه یکتا الزامی است.','SETTLEMENT_CONFIRMATION_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$id,$input,$key,$hash){
            $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$agency]);
            $old=self::rows($pdo,'SELECT id,adjustment_id,evidence_json FROM finalized_payroll_adjustment_settlements
                WHERE agency_id=? AND request_key=? FOR UPDATE',[$agency,$key]);
            if($old){
                $e=json_decode($old[0]['evidence_json'],true,512,JSON_THROW_ON_ERROR);
                if((int)$old[0]['adjustment_id']!==$id||$e['input']!==$input)
                    throw new AuthException(409,'شناسه درخواست تسویه قبلاً مصرف شده است.','SETTLEMENT_REQUEST_CONFLICT');
                return ['settlementId'=>(int)$old[0]['id'],'alreadyApplied'=>true];
            }
            $p=self::plan($pdo,$agency,$id,$input);
            if(!hash_equals($hash,$p['previewFingerprint']))
                throw new AuthException(409,'وضعیت تسویه تغییر کرده است؛ پیش‌نمایش تازه بگیرید.','SETTLEMENT_PREVIEW_STALE');
            $pdo->prepare('INSERT INTO finalized_payroll_adjustment_settlements(agency_id,adjustment_id,driver_id,source_resource,source_id,
                accounting_document_id,payment_date,amount_irr,request_key,evidence_json,recorded_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$agency,$id,$p['driverId'],$input['sourceResource'],$input['sourceId'],$p['journal']['id'],
                    $p['source']['paid_date'],$p['amountIrr'],$key,json_encode($p,JSON_THROW_ON_ERROR),$user]);
            $settlement=(int)$pdo->lastInsertId();
            OperationsService::audit($user,$agency,'settle_historical_payroll_adjustment','payroll_documents',$p['documentId']);
            return ['settlementId'=>$settlement,'alreadyApplied'=>false,'remainingIrr'=>$p['afterIrr']];
        });
    }

    /** Signed dedicated adjustment cash is excluded from ordinary payroll only;
     * cash/ledger reports still show the original posted transactions. */
    public static function period(PDO $pdo,int $agency,string $from,string $to):array
    {
        if(!self::schemaReady($pdo))return [];
        $out=[];
        foreach(self::rows($pdo,'SELECT driver_id,SUM(amount_irr) AS total FROM finalized_payroll_adjustment_settlements
            WHERE agency_id=? AND payment_date BETWEEN ? AND ? GROUP BY driver_id',[$agency,$from,$to]) as $r)
            $out[(int)$r['driver_id']]=(int)$r['total'];
        return $out;
    }

    public static function enrich(PDO $pdo,int $agency,array $adjustments):array
    {
        if(!$adjustments)return [];
        $ids=array_map(static fn($r)=>(int)$r['id'],$adjustments);$byId=[];
        if(self::schemaReady($pdo)){
            $marks=implode(',',array_fill(0,count($ids),'?'));
            foreach(self::rows($pdo,"SELECT id,adjustment_id,source_resource,source_id,accounting_document_id,payment_date,amount_irr,recorded_by,created_at
                FROM finalized_payroll_adjustment_settlements WHERE agency_id=? AND adjustment_id IN ($marks) ORDER BY id",[$agency,...$ids]) as $row)
                $byId[(int)$row['adjustment_id']][]=$row;
        }
        foreach($adjustments as &$a){
            $a['settlements']=$byId[(int)$a['id']]??[];
            $a['settled_irr']=array_sum(array_map(static fn($r)=>(int)$r['amount_irr'],$a['settlements']));
            $a['remaining_irr']=(int)$a['net_delta_irr']-$a['settled_irr'];
        }unset($a);
        return $adjustments;
    }
}
