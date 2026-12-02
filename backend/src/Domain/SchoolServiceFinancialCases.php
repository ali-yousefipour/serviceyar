<?php
declare(strict_types=1);

namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/**
 * An append-only financial review package tied to the exact dated change.
 * Monetary illustrations are NOT an automatic refund, invoice rewrite or
 * payable salary. The independently approved adjustment is the only amount
 * participating in the student's debt balance.
 */
final class SchoolServiceFinancialCases
{
    private const REVIEW_TYPES=['terminate','detach','suspend','transfer','school_transfer','schedule_end'];
    private const ITEMS=[
        'contract_appendix'=>'اصلاحیه قرارداد (بدون بازنویسی سند قطعی)',
        'invoice_correction'=>'اصلاحیه فاکتور (بدون تغییر فاکتور صادرشده)',
        'student_debt'=>'اصلاح بدهی دانش‌آموز',
        'student_credit_or_refund'=>'بررسی اعتبار یا تعهد استرداد، بدون پرداخت نقدی خودکار',
        'settled_payroll'=>'اصلاحیه دوره حقوق تسویه‌شده بدون تغییر سند قبلی',
    ];

    public static function schemaReady(PDO $pdo):bool
    {
        try {$pdo->query('SELECT id FROM school_service_financial_review_cases LIMIT 0');return true;}
        catch (\PDOException $e) {
            if((int)($e->errorInfo[1]??0)===1146)return false;
            throw $e;
        }
    }

    private static function requireSchema(PDO $pdo):void
    {
        if(!self::schemaReady($pdo))
            throw new AuthException(503,
                'ابتدا میگریشن ۰۱۹۴ زنجیره اسناد اصلاحی سرویس را اجرا کنید.',
                'SERVICE_FINANCIAL_REVIEW_SCHEMA_REQUIRED');
    }

    /**
     * Only original documents can be linked; a missing/ambiguous contract is
     * reported as unverified, never guessed from the current tuition.
     */
    public static function preview(PDO $pdo,int $agency,int $service,int $student,
        string $type,string $lastDay,array $impact):array
    {
        if(!in_array($type,self::REVIEW_TYPES,true))return ['required'=>false];
        self::requireSchema($pdo);
        $contract=$impact['contractImpact']??[];
        $verified=($contract['verified']??false)===true;
        $candidate=$verified ? (int)($contract['illustrativeUnservedValueIrr']??0) : null;
        $originalContract=isset($contract['contractId'])?(int)$contract['contractId']:null;
        $originalInvoice=isset($contract['invoiceId'])?(int)$contract['invoiceId']:null;
        // Never translate school absence or early exit automatically into a
        // full remaining-term refund. Only the approved policy establishes it.
        $sources=self::settledSources($pdo,$agency,$service,$lastDay);
        $q=$pdo->prepare("SELECT
           (SELECT COALESCE(SUM(i.amount),0) FROM invoices i
             WHERE i.agency_id=st.agency_id AND i.party_type='student'
               AND i.party_id=st.id AND i.status<>'cancelled') AS issuedChargesIrr,
           (SELECT COALESCE(SUM(p.amount),0) FROM payments p
             JOIN invoices i ON i.id=p.invoice_id AND i.agency_id=p.agency_id
             WHERE i.agency_id=st.agency_id AND i.party_type='student'
               AND i.party_id=st.id) AS paidOnInvoicesIrr
           FROM students st WHERE st.id=? AND st.agency_id=?");
        $q->execute([$student,$agency]);$ledger=$q->fetch(PDO::FETCH_ASSOC)?:[];
        $original=['contractId'=>$originalContract,'invoiceId'=>$originalInvoice,
            'contractStatus'=>$contract['status']??'no_verified_contract',
            'rateAndDocumentVerified'=>$verified,
            'illustrativeUnservedIrr'=>$candidate,
            'refundIrr'=>null,
            'issuedChargesIrr'=>(int)($ledger['issuedChargesIrr']??0),
            'paidOnInvoicesIrr'=>(int)($ledger['paidOnInvoicesIrr']??0),
            'settledPayrollDocuments'=>$sources['payroll'],
            'finalStatementDocuments'=>$sources['statements'],
            'changeEffectiveDate'=>$lastDay,'changeType'=>$type];
        return [
            'required'=>true,'status'=>'pending_review',
            'original'=>$original,'links'=>array_keys(self::ITEMS),
            'requiresIndependentFinancialApproval'=>true,
            'postingMode'=>'append_only_supplemental_documents',
            'immutableOriginalDocuments'=>true,
            'noAutomaticCashRefund'=>true,
            'message'=>$verified?
                'مبلغ روزهای باقیمانده فقط برآورد است؛ میزان اعتبار/استرداد مطابق قرارداد و تأیید مالی تعیین می‌شود.':
                'قرارداد یا فاکتور معتبر برای محاسبه خودکار وجود ندارد؛ مبلغ اصلاحیه باید با مستندات بررسی شود.'
        ];
    }

    private static function settledSources(PDO $pdo,int $agency,int $service,string $lastDay):array
    {
        $payroll=[];$statements=[];
        try {
            $q=$pdo->prepare("SELECT DISTINCT p.id,p.document_no,p.status,p.date_from,p.date_to
                FROM payroll_documents p JOIN payroll_service_day_snapshots d
                  ON d.document_id=p.id
                WHERE p.agency_id=? AND d.service_id=?
                  AND p.date_to>=? AND p.status NOT IN ('draft','cancelled')
                ORDER BY p.id DESC LIMIT 20");
            $q->execute([$agency,$service,$lastDay]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)
                $payroll[]=['id'=>(int)$row['id'],'number'=>$row['document_no'],
                    'status'=>$row['status'],'from'=>$row['date_from'],'to'=>$row['date_to']];
        } catch(\PDOException $e) {
            if(!in_array((int)($e->errorInfo[1]??0),[1146,1054],true))throw $e;
        }
        try {
            $q=$pdo->prepare("SELECT id,jalali_year,jalali_month,period_start,period_end
                FROM school_monthly_statements WHERE agency_id=? AND status='final'
                  AND period_end>=? ORDER BY id DESC LIMIT 20");
            $q->execute([$agency,$lastDay]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)
                $statements[]=['id'=>(int)$row['id'],
                    'year'=>(int)$row['jalali_year'],'month'=>(int)$row['jalali_month'],
                    'from'=>$row['period_start'],'to'=>$row['period_end'],
                    'scope'=>'agency_period_requires_student_reconciliation'];
        } catch(\PDOException $e) {
            if(!in_array((int)($e->errorInfo[1]??0),[1146,1054],true))throw $e;
        }
        return ['payroll'=>$payroll,'statements'=>$statements];
    }

    /** Must be called after the service change event INSERT in the same tx. */
    public static function record(PDO $pdo,int $actor,int $agency,int $service,
        int $student,int $event,string $type,string $lastDay,array $impact):void
    {
        if(!in_array($type,self::REVIEW_TYPES,true))return;
        if(!$pdo->inTransaction())throw new \LogicException('Service finance chain requires transaction');
        $plan=self::preview($pdo,$agency,$service,$student,$type,$lastDay,$impact);
        $original=$plan['original'];
        $q=$pdo->prepare('INSERT INTO school_service_financial_review_cases
            (agency_id,event_id,service_id,student_id,contract_id,invoice_id,
             evidence_json,recorded_by) VALUES(?,?,?,?,?,?,?,?)');
        try {
            $q->execute([$agency,$event,$service,$student,
                $original['contractId'],$original['invoiceId'],
                json_encode($plan,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$actor]);
        }catch(\PDOException $e) {
            if((int)($e->errorInfo[1]??0)!==1062)throw $e;
            $existing=$pdo->prepare('SELECT agency_id,event_id FROM school_service_financial_review_cases
                WHERE event_id=? FOR UPDATE');
            $existing->execute([$event]);$record=$existing->fetch(PDO::FETCH_ASSOC);
            if(!$record||(int)$record['agency_id']!==$agency)
                throw new AuthException(409,'شناسه رخداد زنجیره اصلاحیه قبلاً استفاده شده است.','SERVICE_FINANCIAL_CASE_CONFLICT');
            return;
        }
        $case=(int)$pdo->lastInsertId();
        $illustrative=$original['illustrativeUnservedIrr']===null?null:-(int)$original['illustrativeUnservedIrr'];
        $insert=$pdo->prepare('INSERT INTO school_service_financial_case_items
          (agency_id,review_case_id,item_kind,source_document_id,
           illustrative_amount_irr,explanation) VALUES(?,?,?,?,?,?)');
        foreach(self::ITEMS as $kind=>$label) {
            $source=$kind==='contract_appendix'?$original['contractId']:
                ($kind==='invoice_correction'?$original['invoiceId']:null);
            $proposal=in_array($kind,['contract_appendix','invoice_correction','student_debt'],true)
                ?$illustrative:null;
            $insert->execute([$agency,$case,$kind,$source,$proposal,$label]);
        }
        OperationsService::audit($actor,$agency,'school_service_financial_case_created',
            'school_service_financial_review_cases',$case);
    }

    public static function list(int $actor,int $agency,int $student=0,int $service=0):array
    {
        Authorization::requireAgencyAccess($actor,$agency);
        Authorization::requirePermission($actor,'finance.view');
        $pdo=Connection::get();self::requireSchema($pdo);
        $where='WHERE c.agency_id=?';$args=[$agency];
        if($student>0){$where.=' AND c.student_id=?';$args[]=$student;}
        if($service>0){$where.=' AND c.service_id=?';$args[]=$service;}
        $q=$pdo->prepare("SELECT c.id,c.event_id,c.service_id,c.student_id,
                c.contract_id,c.invoice_id,c.status,c.evidence_json,c.created_at,
                c.reviewed_by,c.reviewed_at
              FROM school_service_financial_review_cases c $where ORDER BY c.id DESC LIMIT 200");
        $q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(!$rows)return [];
        $items=$pdo->prepare('SELECT item_kind,source_document_id,illustrative_amount_irr,
            approved_adjustment_id,status,explanation FROM school_service_financial_case_items
            WHERE review_case_id=? AND agency_id=? ORDER BY id');
        $documents=$pdo->prepare('SELECT document_kind,original_document_id,adjustment_id,
            signed_amount_irr,issued_at FROM school_service_financial_supplemental_docs
            WHERE review_case_id=? AND agency_id=? ORDER BY id');
        foreach($rows as &$row){
            $row['evidence']=json_decode((string)$row['evidence_json'],true,512,JSON_THROW_ON_ERROR);
            unset($row['evidence_json']);
            $items->execute([(int)$row['id'],$agency]);$row['items']=$items->fetchAll(PDO::FETCH_ASSOC);
            $documents->execute([(int)$row['id'],$agency]);$row['documents']=$documents->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($row);return $rows;
    }

    /** Caller holds the same agency lock as the service-change adjustment. */
    public static function approvedAdjustment(PDO $pdo,int $actor,int $agency,
        int $event,int $adjustmentId,string $kind,int $amount):void
    {
        self::requireSchema($pdo);
        $q=$pdo->prepare('SELECT id,contract_id,invoice_id,evidence_json
            FROM school_service_financial_review_cases WHERE agency_id=? AND event_id=? FOR UPDATE');
        $q->execute([$agency,$event]);$case=$q->fetch(PDO::FETCH_ASSOC);
        if(!$case)return; // A calendar event has no lifecycle correction case.
        $id=(int)$case['id'];
        $evidence=json_decode((string)$case['evidence_json'],true,512,JSON_THROW_ON_ERROR);
        $verified=($evidence['original']['rateAndDocumentVerified']??false)===true;
        $docKinds=$kind==='payroll_correction'?['settled_payroll']:
           ['student_debt','student_credit_or_refund'];
        if($kind!=='payroll_correction'&&$verified){
            if($case['contract_id']!==null)$docKinds[]='contract_appendix';
            if($case['invoice_id']!==null)$docKinds[]='invoice_correction';
        }
        $insert=$pdo->prepare('INSERT INTO school_service_financial_supplemental_docs
            (agency_id,review_case_id,document_kind,original_document_id,
             adjustment_id,signed_amount_irr,issued_by) VALUES(?,?,?,?,?,?,?)');
        $update=$pdo->prepare("UPDATE school_service_financial_case_items
            SET approved_adjustment_id=?,status='approved_adjustment'
            WHERE agency_id=? AND review_case_id=? AND item_kind=?");
        foreach($docKinds as $docKind){
            $source=$docKind==='contract_appendix'?$case['contract_id']:
                ($docKind==='invoice_correction'?$case['invoice_id']:null);
            $insert->execute([$agency,$id,$docKind,$source,$adjustmentId,$amount,$actor]);
            $update->execute([$adjustmentId,$agency,$id,$docKind]);
        }
        OperationsService::audit($actor,$agency,'school_service_financial_appendix_issued',
            'school_service_financial_review_cases',$id);
    }

    /** Financial officer signs completion, not an automatic refund. */
    public static function review(int $actor,int $agency,int $caseId,string $reason):array
    {
        Authorization::requireAgencyAccess($actor,$agency);
        Authorization::requirePermission($actor,'finance.manage');
        $reason=trim($reason);
        if(mb_strlen($reason)<10||mb_strlen($reason)>500)
            throw new AuthException(422,'مستند تکمیل رسیدگی مالی باید ۱۰ تا ۵۰۰ نویسه باشد.','SERVICE_CASE_REVIEW_REASON_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($actor,$agency,$caseId,$reason):array{
            self::requireSchema($pdo);
            $lock=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $lock->execute([$agency]);$lock->fetchColumn();
            $q=$pdo->prepare('SELECT id,status,evidence_json FROM school_service_financial_review_cases
                WHERE id=? AND agency_id=? FOR UPDATE');
            $q->execute([$caseId,$agency]);$case=$q->fetch(PDO::FETCH_ASSOC);
            if(!$case)throw new AuthException(404,'پرونده مالی تغییر خدمت یافت نشد.','NOT_FOUND');
            if($case['status']==='reviewed')
                throw new AuthException(409,'این پرونده مالی قبلاً بسته شده است.','SERVICE_CASE_ALREADY_REVIEWED');
            $q=$pdo->prepare("SELECT COUNT(*) FROM school_service_change_adjustments a
                JOIN school_service_financial_review_cases c ON c.event_id=a.change_event_id
                 AND c.agency_id=a.agency_id WHERE c.id=? AND c.agency_id=?
                 AND a.status='pending'");
            $q->execute([$caseId,$agency]);
            if((int)$q->fetchColumn()>0)
                throw new AuthException(409,'اصلاحیه مالی ثبت‌شده هنوز تعیین تکلیف نشده است.','SERVICE_CASE_ADJUSTMENT_PENDING');
            $data=json_decode((string)$case['evidence_json'],true,512,JSON_THROW_ON_ERROR);
            $data['reviewEvidence']=$reason;
            $data['reviewedAt']=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format(DATE_ATOM);
            $pdo->prepare("UPDATE school_service_financial_review_cases
                SET status='reviewed',reviewed_at=NOW(),reviewed_by=?,
                  evidence_json=? WHERE agency_id=? AND id=? AND status='pending_review'")
                ->execute([$actor,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                    $agency,$caseId]);
            OperationsService::audit($actor,$agency,'school_service_financial_case_reviewed',
                'school_service_financial_review_cases',$caseId);
            return ['id'=>$caseId,'status'=>'reviewed','reviewEvidence'=>$reason];
        });
    }
}
