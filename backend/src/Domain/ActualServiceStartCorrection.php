<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/**
 * Independent correction of a single open agreed-rate assignment across
 * documented accounting months, with strictly reconciled dependent documents.
 * All other cases remain review-only.
 * Existing assignment writer, payroll engine, preview receipt and audit
 * ledger are reused. Never reinterpret an issued document or a past tariff.
 */
final class ActualServiceStartCorrection
{
    private const VERSION='actual-start-current-month-v1';
    public static function enabled():bool
    {
        return filter_var($_ENV['SERVICEYAR_ACTUAL_START_WRITE']??getenv('SERVICEYAR_ACTUAL_START_WRITE'),FILTER_VALIDATE_BOOLEAN);
    }

    private static function access(int $user,int $agency):PDO
    {
        Authorization::requireAgencyAccess($user,$agency);
        foreach(['services.manage','students.view','finance.view','finance.manage'] as $permission)
            Authorization::requirePermission($user,$permission);
        return Connection::get();
    }

    private static function rows(PDO $pdo,string $sql,array $args):array
    {
        $q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function hash(array $value):string
    {
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function input(array $body):array
    {
        $id=filter_var($body['periodId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if($id===false)throw new AuthException(422,'دوره خدمت را انتخاب کنید.','INVALID_SERVICE_PERIOD');
        foreach(['startReason','basisReference','billingReference','notes'] as $field){
            $value=$body[$field]??'';
            if(!is_string($value)||mb_strlen(trim($value))>500)
                throw new AuthException(422,'متن علت یا مستند معتبر نیست.','INVALID_START_CORRECTION_EVIDENCE');
        }
        return ['periodId'=>$id,'actualServiceStart'=>$body['actualServiceStart']??null,
            'startReason'=>trim($body['startReason']??''),'months'=>$body['months']??null,
            'basisConfirmed'=>($body['basisConfirmed']??false)===true,
            'basisReference'=>trim($body['basisReference']??''),
            'billingConfirmed'=>($body['billingConfirmed']??false)===true,'billingReference'=>trim($body['billingReference']??''),
            'finalizedConfirmed'=>($body['finalizedConfirmed']??false)===true,'creditConfirmed'=>($body['creditConfirmed']??false)===true,
            'historicalBasis'=>$body['historicalBasis']??null,
            'attachment'=>ActualStartEvidence::normalize($body['attachment']??null),
            'notes'=>trim($body['notes']??'')];
    }

    private static function fingerprintInput(array $input):array
    {
        $input['attachment']=ActualStartEvidence::metadata($input['attachment']);
        return $input;
    }

    private static function lock(PDO $pdo,int $agency,int $service,int $student):void
    {
        foreach(['agencies'=>[$agency],'services'=>[$agency,$service],'students'=>[$agency,$student]] as $table=>$args){
            $where=$table==='agencies'?'id=?':'agency_id=? AND id=?';
            if(!self::rows($pdo,"SELECT id FROM $table WHERE $where FOR UPDATE",$args))
                throw new AuthException(404,'رکورد اصلاح در شرکت یافت نشد.','NOT_FOUND');
        }
        self::rows($pdo,'SELECT id FROM service_assignment_effective_dates WHERE agency_id=? AND student_id=? ORDER BY id FOR UPDATE',[$agency,$student]);
        self::rows($pdo,'SELECT student_id FROM service_students WHERE student_id=? ORDER BY service_id FOR UPDATE',[$student]);
    }

    /** Historical rate/identity changes and complex dependent documents are
     * not yet supported; never silently bypass them. */
    private static function dependencies(PDO $pdo,int $agency,int $service,int $student,int $driver,array $month):array
    {
        $from=$month['from'];$to=$month['to'];$blocked=[];
        $queries=[
            'STUDENT_LEDGER_EXISTS'=>["SELECT 1 FROM ledger_entries WHERE agency_id=? AND party_type='student' AND party_id=?",[$agency,$student]],
            'STUDENT_INSTALLMENT_EXISTS'=>['SELECT 1 FROM installment_plans WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'STUDENT_DISCOUNT_EXISTS'=>['SELECT 1 FROM student_discounts WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'STUDENT_DEBT_ADJUSTMENT_EXISTS'=>['SELECT 1 FROM vehicle_class_debt_adjustments WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'STUDENT_DISCOUNT_EFFECT_EXISTS'=>['SELECT 1 FROM student_discount_financial_effects WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'SERVICE_CHARGE_EXISTS'=>['SELECT 1 FROM service_charges WHERE agency_id=? AND service_id=?',[$agency,$service]],
            'HISTORICAL_CHANGE_EXISTS'=>['SELECT 1 FROM school_service_change_events WHERE agency_id=? AND (student_id=? OR (service_id=? AND student_id IS NULL))',[$agency,$student,$service]],
            'HISTORICAL_IDENTITY_EXISTS'=>['SELECT 1 FROM school_service_identity_periods WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'SERVICE_ADJUSTMENT_EXISTS'=>['SELECT 1 FROM school_service_change_adjustments WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'DRIVER_CHANGE_EXISTS'=>['SELECT 1 FROM driver_changes WHERE agency_id=? AND service_id=?',[$agency,$service]],
            'TEMPORARY_DRIVER_EXISTS'=>['SELECT 1 FROM service_student_temporary_drivers WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'HISTORICAL_RATE_EXISTS'=>['SELECT 1 FROM vehicle_class_rate_periods WHERE agency_id=? AND subject_id=? AND service_id=?',[$agency,$student,$service]],
            'HISTORICAL_TARIFF_EXISTS'=>['SELECT 1 FROM historical_assignment_tariff_archives WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'RECONSTRUCTION_EXISTS'=>['SELECT 1 FROM financial_reconstruction_lines WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'RECONSTRUCTION_DEBT_EXISTS'=>['SELECT 1 FROM financial_reconstruction_student_debt_adjustments WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'HISTORICAL_PAYROLL_EVIDENCE_EXISTS'=>['SELECT 1 FROM payroll_historical_assignment_evidence WHERE agency_id=? AND student_id=?',[$agency,$student]],
            'AUTHORIZED_PAYROLL_EXISTS'=>['SELECT 1 FROM payroll_authorized_gross WHERE agency_id=? AND driver_id=? AND period_from<=? AND period_to>=?',[$agency,$driver,$to,$from]],
            'DRIVER_WORK_EXISTS'=>['SELECT 1 FROM driver_work WHERE agency_id=? AND driver_id=? AND work_date BETWEEN ? AND ?',[$agency,$driver,$from,$to]],
        ];
        try{
            foreach($queries as $code=>[$sql,$args]){
                if(self::rows($pdo,$sql.' LIMIT 1 FOR UPDATE',$args))$blocked[]=$code;
            }
        }catch(\PDOException $e){
            if(in_array((int)($e->errorInfo[1]??0),[1054,1146],true))
                throw new AuthException(503,'ساختار اسناد وابسته کامل نیست؛ ثبت اصلاح مجاز نیست.','START_CORRECTION_SCHEMA_REQUIRED',['dependency'=>$code??null]);
            throw $e;
        }
        return $blocked;
    }

    /** Existing signed parent contract is the billing authority. A start
     * correction is not a change to the original contract's date or amount.
     * Only a one-to-one, unadjusted, signed contract/invoice is eligible. */
    private static function contractPlan(PDO $pdo,int $agency,int $student,array $ctx,string $old,string $date,array $input):array
    {
        if(!$ctx['contracts']&&!$ctx['invoices'])return ['contract'=>null,'block'=>[]];
        $reject=static fn(string $code):array=>['contract'=>null,'block'=>[$code]];
        if(count($ctx['contracts'])!==1||count($ctx['invoices'])!==1)
            return $reject('START_CONTRACT_LINK_REVIEW_REQUIRED');
        $rows=self::rows($pdo,"SELECT c.id,c.contract_no,c.status,c.start_date,c.end_date,c.amount,c.snapshot_json,
            c.issued_at,m.academic_year,i.id AS invoice_id,i.status AS invoice_status,i.amount AS invoice_amount
            FROM contracts c JOIN student_contract_invoices m ON m.agency_id=c.agency_id AND m.contract_id=c.id AND m.student_id=c.party_id
            JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=m.agency_id AND i.party_type='student' AND i.party_id=m.student_id
            WHERE c.agency_id=? AND c.party_type='student' AND c.party_id=? ORDER BY c.id FOR UPDATE",[$agency,$student]);
        if(count($rows)!==1)return $reject('START_CONTRACT_LINK_REVIEW_REQUIRED');
        $c=$rows[0];
        if((int)$c['id']!==(int)$ctx['contracts'][0]['id']||(int)$c['invoice_id']!==(int)$ctx['invoices'][0]['id']||
            $c['status']!=='active'||$c['invoice_status']==='cancelled'||empty($c['issued_at'])||
            $c['start_date']!==$old||$date>$c['end_date'])
            return $reject('START_CONTRACT_BASELINE_REQUIRED');
        $snapshot=json_decode((string)$c['snapshot_json'],true);
        $raw=$snapshot['values']['monthlyFee']??null;
        $amount=static function(mixed $v):?int{
            if(!is_int($v)&&!is_string($v))return null;
            return preg_match('/^(0|[1-9][0-9]{0,11})(?:\.0{1,2})?$/D',(string)$v,$m)?(int)$m[1]:null;
        };
        $rate=$amount($raw);$original=$amount($c['amount']);$invoice=$amount($c['invoice_amount']);
        if(($snapshot['kind']??null)!=='parent'||$rate===null||$rate===0||$original===null||$invoice===null||
            $rate!==$amount($ctx['student']['monthly_fee']))
            return $reject('START_CONTRACT_SIGNED_RATE_REQUIRED');
        try{
            $year=ContractBilling::year((string)$c['academic_year']);
            if(ContractBilling::year((string)($snapshot['values']['academicYear']??''))!==$year)
                return $reject('START_CONTRACT_SIGNED_RATE_REQUIRED');
            $before=ContractBilling::quote($year,$old,$c['end_date'],$rate);
            $after=ContractBilling::quote($year,$date,$c['end_date'],$rate);
        }catch(AuthException $e){return $reject('START_CONTRACT_BASELINE_REQUIRED');}
        if($original!==$before['amount']||$invoice!==$before['amount'])
            return $reject('START_CONTRACT_BASELINE_REQUIRED');
        $paidRows=self::rows($pdo,'SELECT id,amount,payment_date FROM payments WHERE agency_id=? AND invoice_id=? ORDER BY id FOR UPDATE',[$agency,$c['invoice_id']]);
        $paid=0;
        foreach($paidRows as $r){
            $value=$amount($r['amount']);
            if($value===null||$paid>PHP_INT_MAX-$value)return $reject('START_CONTRACT_RECEIPT_REVIEW_REQUIRED');
            $paid+=$value;
        }
        $account=self::rows($pdo,'SELECT '.StudentBalance::invoicesSql().' AS charged,'.StudentBalance::receiptsSql().
            ' AS received FROM students WHERE agency_id=? AND id=?',[$agency,$student])[0]??null;
        if(!$account||(float)$account['charged']!==(float)$original||(float)$account['received']!==(float)$paid)
            return $reject('START_CONTRACT_RECEIPT_REVIEW_REQUIRED');
        $contract=['contractId'=>(int)$c['id'],'contractNo'=>$c['contract_no'],'invoiceId'=>(int)$c['invoice_id'],
            'academicYear'=>$year,'oldStart'=>$old,'newStart'=>$date,'contractEnd'=>$c['end_date'],'signedMonthlyRials'=>$rate,
            'beforeDays'=>$before['days'],'afterDays'=>$after['days'],'beforeAmountRials'=>$before['amount'],
            'afterAmountRials'=>$after['amount'],'deltaRials'=>$after['amount']-$before['amount'],
            'paidRials'=>$paid,'beforeBalanceRials'=>$before['amount']-$paid,'afterBalanceRials'=>$after['amount']-$paid,
            'reference'=>$input['billingReference'],'receiptEvidence'=>$paidRows,
            'originalSnapshotHash'=>hash('sha256',(string)$c['snapshot_json'])];
        $block=[];
        if(!$input['billingConfirmed']||mb_strlen($input['billingReference'])<10)
            $block[]='START_CONTRACT_AMENDMENT_CONFIRMATION_REQUIRED';
        $ready=FinancialProductionReadiness::inspect($pdo);
        if(!$ready['ready'])$block[]='FINANCIAL_RECONSTRUCTION_NOT_READY';
        return ['contract'=>$contract,'block'=>$block];
    }

    /** No finalized document is rewritten. An estimate draft may be rebuilt
     * only if its current snapshot already reconciles, all other driver rows
     * stay unchanged, and the proposed engine snapshot matches the estimate. */
    private static function draftPlan(PDO $pdo,int $user,int $agency,int $service,int $student,int $driver,
        array $month,string $start,array $estimate,?int $closedPeriodId=null):array
    {
        $docs=self::rows($pdo,"SELECT d.id,d.document_no,d.date_from,d.date_to,d.status
            FROM payroll_documents d JOIN payroll_document_lines l ON l.document_id=d.id
            WHERE d.agency_id=? AND l.driver_id=? AND d.date_from<=? AND d.date_to>=?
            ORDER BY d.id FOR UPDATE",[$agency,$driver,$month['to'],$month['from']]);
        if(!$docs)return ['draft'=>null,'block'=>[]];
        if(count($docs)!==1||$docs[0]['status']!=='draft'||
            $docs[0]['date_from']!==$month['from']||$docs[0]['date_to']!==$month['to'])
            return ['draft'=>null,'block'=>['PAYROLL_DOCUMENT_EXISTS']];
        $doc=$docs[0];$id=(int)$doc['id'];
        try{
            $current=PayrollDocuments::update($user,$agency,$id,['rebuild'=>'preview']);
            $after=PayrollDocuments::previewActualStartDraft($user,$agency,$id,$service,$student,$driver,$start,$closedPeriodId);
        }catch(AuthException $e){
            if(!in_array($e->status,[409,422],true))throw $e;
            return ['draft'=>null,'block'=>['START_CORRECTION_DRAFT_REVIEW_REQUIRED',$e->codeName]];
        }
        if($current['newDrivers']||$after['newDrivers']||$current['oldTotal']!==$current['newTotal'])
            return ['draft'=>null,'block'=>['START_CORRECTION_DRAFT_REVIEW_REQUIRED']];
        $same=static fn(array $r):bool=>$r['beforeGross']===$r['afterGross']&&
            $r['beforeDeductions']===$r['afterDeductions']&&$r['beforeSalary']===$r['afterSalary'];
        foreach($current['changes'] as $r)if(!$same($r))
            return ['draft'=>null,'block'=>['START_CORRECTION_DRAFT_REVIEW_REQUIRED']];
        $matched=false;
        foreach($after['changes'] as $r){
            if((int)$r['driverId']!==$driver){
                if(!$same($r))return ['draft'=>null,'block'=>['START_CORRECTION_UNRELATED_DRAFT_CHANGE']];
                continue;
            }
            $matched=true;
            foreach(['Gross'=>'grossRials','Deductions'=>'deductionsRials','Salary'=>'netRials'] as $label=>$key){
                if((float)$r['before'.$label]!== (float)$estimate['before'][$key]||
                   (float)$r['after'.$label]!== (float)$estimate['after'][$key])
                    return ['draft'=>null,'block'=>['START_CORRECTION_DRAFT_REVIEW_REQUIRED']];
            }
        }
        if(!$matched)return ['draft'=>null,'block'=>['START_CORRECTION_DRAFT_REVIEW_REQUIRED']];
        return ['draft'=>['documentId'=>$id,'documentNo'=>$doc['document_no'],'beforeTotal'=>$after['oldTotal'],
            'afterTotal'=>$after['newTotal'],'version'=>$after['version'],'changes'=>$after['changes']],'block'=>[]];
    }

    /** Finalized payroll is corrected by a signed independent delta based on
     * the approved line's immutable student snapshot and deduction policy. */
    private static function finalizedPlan(PDO $pdo,int $agency,int $service,int $student,int $driver,
        array $month,string $old,string $date,int $rate,array $estimate,array $input,?string $assignmentEnd=null):array
    {
        $from=$month['from'];$to=$month['to'];
        $docs=self::rows($pdo,"SELECT d.id,d.document_no,d.date_from,d.date_to,d.status,l.earned,l.salary,l.net_earned,
            l.total_deductions,l.policy_version,l.supervision_deduction,l.coordination_deduction,l.overhead_deduction,l.insurance_deduction
            FROM payroll_documents d JOIN payroll_document_lines l ON l.document_id=d.id
            WHERE d.agency_id=? AND l.driver_id=? AND d.date_from<=? AND d.date_to>=?
            ORDER BY d.id FOR UPDATE",[$agency,$driver,$to,$from]);
        $approved=array_values(array_filter($docs,static fn($d)=>$d['status']==='approved'));
        if(!$approved)return ['finalized'=>null,'block'=>[]];
        $reject=static fn(array $codes):array=>['finalized'=>null,'block'=>$codes];
        if(count($docs)!==1||count($approved)!==1||$approved[0]['date_from']!==$from||$approved[0]['date_to']!==$to)
            return $reject(['PAYROLL_DOCUMENT_EXISTS']);
        $doc=$approved[0];$id=(int)$doc['id'];
        if((float)$doc['salary']!==(float)$doc['net_earned']||
            self::rows($pdo,'SELECT id FROM financial_reconstruction_finalized_payroll_deltas WHERE agency_id=? AND document_id=? AND driver_id=? LIMIT 1 FOR UPDATE',[$agency,$id,$driver]))
            return $reject(['PAYROLL_DOCUMENT_EXISTS','START_FINALIZED_BASELINE_REQUIRED']);
        foreach(['earned'=>'grossRials','net_earned'=>'netRials','total_deductions'=>'deductionsRials',
            'supervision_deduction'=>'supervisionRials','coordination_deduction'=>'coordinationRials',
            'overhead_deduction'=>'overheadRials','insurance_deduction'=>'insuranceRials'] as $field=>$key){
            if($doc[$field]===null||(float)$doc[$field]!==(float)$estimate['before'][$key])
                return $reject(['PAYROLL_DOCUMENT_EXISTS','START_FINALIZED_BASELINE_REQUIRED']);
        }
        if($doc['policy_version']!==$estimate['before']['policyVersion'])
            return $reject(['PAYROLL_DOCUMENT_EXISTS','START_FINALIZED_BASELINE_REQUIRED']);
        try{
            $deltas=FinalizedPayrollDistanceAdjustment::planActualStart($pdo,$agency,$student,$service,$driver,$old,$date,$month,$rate,'agreed',$assignmentEnd);
        }catch(AuthException $e){
            if(!in_array($e->status,[409,422],true))throw $e;
            return $reject(['PAYROLL_DOCUMENT_EXISTS',$e->codeName]);
        }
        if(count($deltas)!==1||(int)$deltas[0]['documentId']!==$id)
            return $reject(['PAYROLL_DOCUMENT_EXISTS','START_FINALIZED_BASELINE_REQUIRED']);
        $delta=$deltas[0];
        foreach(['grossDeltaIrr'=>'grossRials','deductionsDeltaIrr'=>'deductionsRials','netDeltaIrr'=>'netRials'] as $field=>$key){
            if((float)$delta[$field]!==((float)$estimate['after'][$key]-(float)$estimate['before'][$key]))
                return $reject(['PAYROLL_DOCUMENT_EXISTS','START_FINALIZED_BASELINE_REQUIRED']);
        }
        $payments=self::rows($pdo,'SELECT id,amount,payment_date FROM driver_payments WHERE agency_id=? AND driver_id=? AND payment_date BETWEEN ? AND ? ORDER BY id FOR UPDATE',[$agency,$driver,$from,$to]);
        $ledger=self::rows($pdo,"SELECT id,amount,direction,entry_date,is_active FROM ledger_entries WHERE agency_id=? AND party_type='driver' AND party_id=? AND entry_date BETWEEN ? AND ? ORDER BY id FOR UPDATE",[$agency,$driver,$from,$to]);
        $block=[];
        if(!$input['finalizedConfirmed'])$block[]='START_FINALIZED_CONFIRMATION_REQUIRED';
        if((float)$estimate['after']['balanceRials']<0&&!$input['creditConfirmed'])$block[]='START_DRIVER_CREDIT_CONFIRMATION_REQUIRED';
        if(!FinancialProductionReadiness::inspect($pdo)['ready'])$block[]='FINANCIAL_RECONSTRUCTION_NOT_READY';
        return ['finalized'=>['documentId'=>$id,'documentNo'=>$doc['document_no'],'beforeNetRials'=>$estimate['before']['netRials'],
            'afterNetRials'=>$estimate['after']['netRials'],'paidRials'=>$estimate['before']['paidRials'],
            'beforeBalanceRials'=>$estimate['before']['balanceRials'],'afterBalanceRials'=>$estimate['after']['balanceRials'],
            'deltas'=>$deltas,'paymentEvidence'=>$payments,'ledgerEvidence'=>$ledger],'block'=>$block];
    }

    /** Guarantee transactional writers and reviewed audit-trigger side effects
     * before a write receipt is issued. Do not silently assume host engines. */
    private static function transactionalStorage(PDO $pdo,bool $draft,bool $reconstruction,bool $finalized,bool $attachment=false):bool
    {
        $tables=['service_assignment_effective_dates','service_assignment_date_audit','activity_logs',
            'financial_dependency_change_audit','payroll_remediation_previews'];
        if($draft)$tables=array_merge($tables,['payroll_documents','payroll_document_lines',
            'payroll_service_day_snapshots','payroll_report_detail_snapshots']);
        if($reconstruction)$tables=array_merge($tables,['financial_reconstruction_runs','financial_reconstruction_lines',
            'financial_reconstruction_contract_amendments','financial_reconstruction_student_debt_adjustments',
            'financial_reconstruction_invoice_adjustments','financial_reconstruction_audit']);
        if($finalized)$tables[]='financial_reconstruction_finalized_payroll_deltas';
        if($attachment)$tables[]='actual_start_evidence';
        $marks=implode(',',array_fill(0,count($tables),'?'));
        $rows=self::rows($pdo,"SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ($marks)",$tables);
        return count($rows)===count($tables)&&\ServiceYar\Monitoring\AuditTriggerPolicy::safeForRehearsal($pdo,$tables);
    }

    /** Operator attestation is an explicit, independently entered documentary
     * basis, not an inference from today's rates. This initial historical
     * writer only accepts an unchanged agreed-rate/identity/policy interval.
     * Different historical rates and multi-member driver totals remain blocked. */
    private static function historicalBasis(PDO $pdo,int $agency,int $student,array $period,array $st,array $months,mixed $raw):array
    {
        $deny=static fn(string $code):array=>['evidence'=>null,'block'=>[$code]];
        if(!is_array($raw)||($raw['confirmed']??false)!==true||!is_string($raw['reference']??null)||
            mb_strlen(trim($raw['reference']))<10||mb_strlen(trim($raw['reference']))>500)
            return $deny('START_HISTORICAL_BASIS_REQUIRED');
        $from=$months[0]['from'];$to=$months[count($months)-1]['to'];
        if(($raw['from']??null)!==$from||($raw['to']??null)!==$to)
            return $deny('START_HISTORICAL_BASIS_COVERAGE_REQUIRED');
        foreach(['parentMonthlyRials'=>$st['monthly_fee'],'driverMonthlyRials'=>$st['driver_base_monthly']] as $key=>$expected){
            $value=$raw[$key]??null;
            if((!is_int($value)&&!is_string($value))||!preg_match('/^(0|[1-9][0-9]{0,11})$/D',(string)$value)||
                (float)$value!==(float)$expected)return $deny('START_HISTORICAL_RATE_MISMATCH');
        }
        foreach(['driverId'=>$period['driver_id'],'vehicleId'=>$period['vehicle_id']] as $key=>$expected){
            if(!is_int($raw[$key]??null)||$raw[$key]<1||$raw[$key] !==(int)$expected)
                return $deny('START_HISTORICAL_IDENTITY_MISMATCH');
        }
        try{$rates=json_decode(DriverDeductionPolicy::validate($raw['deductionRates']??null),true,512,JSON_THROW_ON_ERROR);}
        catch(AuthException $e){return $deny('START_HISTORICAL_POLICY_MISMATCH');}
        if($rates!==json_decode(DriverDeductionPolicy::validate(DriverDeductionPolicy::rates($agency,$pdo)),true,512,JSON_THROW_ON_ERROR))return $deny('START_HISTORICAL_POLICY_MISMATCH');
        $driver=(int)$period['driver_id'];
        // Current active assignments of other pupils can pollute a historic
        // aggregate, even when their historical start is unknown.
        if(self::rows($pdo,"SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id
                WHERE sv.agency_id=? AND sv.driver_id=? AND ss.student_id<>? LIMIT 1 FOR UPDATE",[$agency,$driver,$student])||
            self::rows($pdo,"SELECT 1 FROM service_assignment_effective_dates ad JOIN services sv ON sv.id=ad.service_id AND sv.agency_id=ad.agency_id
                WHERE ad.agency_id=? AND sv.driver_id=? AND ad.student_id<>? AND ad.effective_from<=?
                AND (ad.effective_to IS NULL OR ad.effective_to>=?) LIMIT 1 FOR UPDATE",[$agency,$driver,$student,$to,$from])||
            self::rows($pdo,"SELECT 1 FROM driver_changes WHERE agency_id=? AND (old_driver_id=? OR new_driver_id=?) LIMIT 1 FOR UPDATE",[$agency,$driver,$driver])||
            self::rows($pdo,"SELECT 1 FROM service_student_temporary_drivers WHERE agency_id=? AND temporary_driver_id=?
                AND effective_from<=? AND effective_to>=? LIMIT 1 FOR UPDATE",[$agency,$driver,$to,$from]))
            return $deny('START_HISTORICAL_DRIVER_AGGREGATE_REQUIRED');
        return ['evidence'=>['kind'=>'operator_documented_unchanged_agreement','reference'=>trim($raw['reference']),
            'from'=>$from,'to'=>$to,'parentMonthlyRials'=>(int)$raw['parentMonthlyRials'],
            'driverMonthlyRials'=>(int)$raw['driverMonthlyRials'],'driverId'=>$driver,'vehicleId'=>(int)$raw['vehicleId'],
            'deductionRates'=>$rates],'block'=>[]];
    }

    private static function plan(PDO $pdo,int $user,int $agency,int $service,int $student,array $input):array
    {
        $review=ActualServiceStartReview::preview($user,$agency,$service,$student,$input);
        $ctx=ActualServiceStartReview::context($user,$agency,$student);
        $p=$review['period'];$st=$ctx['student'];$driver=(int)$p['driver_id'];
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $currentMonth=ContractBilling::accountingMonth($today);$old=$p['effective_from'];$date=$review['proposedStart'];
        $months=array_map(static fn($r)=>['from'=>$r['from'],'to'=>$r['to']],$review['months']);$month=$months[0];
        $closed=$p['effective_to']!==null;$historical=$closed||$months!==[$currentMonth];$historicalEvidence=null;
        $block=[];
        if($review['conflicts'])$block[]='OVERLAPPING_SERVICE_ASSIGNMENT_DATES';
        if(!$review['isolatedAffectedMonths']||(!$closed&&!(int)$p['membership'])||
            !(int)$p['service_active']||$p['service_status']!=='active'||!(int)$st['is_active']||$driver<1)
            $block[]='HISTORICAL_ASSIGNMENT_RECONSTRUCTION_REQUIRED';
        if($old===null)$block[]='UNDOCUMENTED_PREVIOUS_START';
        if($old===$date)$block[]='START_DATE_UNCHANGED';
        if($old!==null&&($month!==ContractBilling::accountingMonth(min($old,$date))||
            $months[count($months)-1]!==ContractBilling::accountingMonth(max($old,$date))))
            $block[]='INCOMPLETE_START_REVIEW_PERIODS';
        if($p['service_fee_source']!=='agreed'||$st['fee_source']!=='agreed'||
            !is_numeric($st['monthly_fee'])||!is_numeric($st['driver_base_monthly'])||
            (float)$st['monthly_fee']<0||(float)$st['driver_base_monthly']<0||
            floor((float)$st['monthly_fee'])!==(float)$st['monthly_fee']||
            floor((float)$st['driver_base_monthly'])!==(float)$st['driver_base_monthly'])
            $block[]='DOCUMENTED_AGREED_RATE_REQUIRED';
        if(!$input['basisConfirmed']||mb_strlen($input['basisReference'])<10)
            $block[]='CURRENT_MONTH_BASIS_CONFIRMATION_REQUIRED';
        if(!$block){
            // Lock current driver and policy before binding the reviewed basis.
            self::rows($pdo,'SELECT id FROM drivers WHERE agency_id=? AND id=? FOR UPDATE',[$agency,$driver]);
            self::rows($pdo,'SELECT setting_value FROM agency_settings WHERE agency_id=? AND setting_key=? FOR UPDATE',[$agency,DriverDeductionPolicy::KEY]);
            foreach($months as $window)$block=array_merge($block,self::dependencies($pdo,$agency,$service,$student,$driver,$window));
            if($historical){
                $proof=self::historicalBasis($pdo,$agency,$student,$p,$st,$months,$input['historicalBasis']);
                $historicalEvidence=$proof['evidence'];$block=array_merge($block,$proof['block']);
            }
        }
        $contract=null;$draft=null;$finalized=null;$drafts=[];$finalizedRows=[];
        foreach($review['months'] as $estimate){
            if(empty($estimate['before']['verified'])||empty($estimate['after']['verified'])){
                $block[]='PAYROLL_ESTIMATE_UNVERIFIED';continue;
            }
            if((float)$estimate['before']['paidRials']!==(float)$estimate['after']['paidRials'])
                $block[]='DRIVER_SETTLEMENT_REVIEW_REQUIRED';
            if($historical&&$historicalEvidence!==null){
                $exact=FinalizedPayrollDistanceAdjustment::startAmounts($estimate['from'],$estimate['to'],$old,$date,(int)$st['driver_base_monthly'],$p['effective_to']);
                foreach(['before','after'] as $side){
                    $settled=DriverDeductionPolicy::settlement((float)$exact[$side],(float)$exact[$side],$historicalEvidence['deductionRates']);
                    if((float)$estimate[$side]['grossRials']!==(float)$exact[$side]||
                        (float)$estimate[$side]['netRials']!==(float)$settled['net_earned'])
                        $block[]='START_HISTORICAL_DRIVER_AGGREGATE_REQUIRED';
                }
            }
        }
        if(!$block){
            $contractReview=self::contractPlan($pdo,$agency,$student,$ctx,$old,$date,$input);
            $contract=$contractReview['contract'];$block=array_merge($block,$contractReview['block']);
            if($closed&&$contract!==null&&$contract['contractEnd']!==$p['effective_to'])$block[]='START_CLOSED_CONTRACT_END_REVIEW_REQUIRED';
        }
        if(!$block)foreach($review['months'] as $estimate){
            $window=['from'=>$estimate['from'],'to'=>$estimate['to']];
            if($estimate['beforeDays']===$estimate['afterDays'])continue;
            // Do not silently add an omitted driver to an existing document.
            if($estimate['beforeDays']===0&&self::rows($pdo,"SELECT d.id FROM payroll_documents d LEFT JOIN payroll_document_lines l
                ON l.document_id=d.id AND l.driver_id=? WHERE d.agency_id=? AND d.date_from<=? AND d.date_to>=?
                AND l.driver_id IS NULL LIMIT 1 FOR UPDATE",[$driver,$agency,$window['to'],$window['from']])){
                $block[]='START_PAYROLL_DRIVER_NOT_IN_DOCUMENT';continue;
            }
            $finalReview=self::finalizedPlan($pdo,$agency,$service,$student,$driver,$window,$old,$date,(int)$st['driver_base_monthly'],$estimate,$input,$p['effective_to']);
            $block=array_merge($block,$finalReview['block']);
            if($finalReview['finalized']!==null){$finalizedRows[]=$finalReview['finalized'];continue;}
            if($finalReview['block'])continue;
            if((float)$estimate['before']['paidRials']!==0.0||(float)$estimate['after']['balanceRials']<0){
                $block[]='DRIVER_SETTLEMENT_REVIEW_REQUIRED';continue;
            }
            $draftReview=self::draftPlan($pdo,$user,$agency,$service,$student,$driver,$window,$date,$estimate,$closed?(int)$p['id']:null);
            $block=array_merge($block,$draftReview['block']);
            if($draftReview['draft']!==null)$drafts[]=$draftReview['draft'];
        }
        // Keep legacy single-document presentation while exposing all months.
        $draft=$drafts[0]??null;$finalized=$finalizedRows[0]??null;
        if($input['attachment']!==null&&!ActualStartEvidence::ready($pdo))$block[]='START_CORRECTION_ATTACHMENT_SCHEMA_REQUIRED';
        if(!self::enabled())$block[]='START_CORRECTION_WRITE_DISABLED';
        if(!$block&&!self::transactionalStorage($pdo,$draft!==null,$contract!==null||$finalized!==null,$finalized!==null,$input['attachment']!==null))
            $block[]='START_CORRECTION_TRANSACTIONAL_STORAGE_REQUIRED';
        $block=array_values(array_unique($block));
        $basis=['feeSource'=>$st['fee_source'],'parentMonthlyRials'=>$st['monthly_fee'],
            'driverMonthlyRials'=>$st['driver_base_monthly'],'deductionRates'=>DriverDeductionPolicy::rates($agency,$pdo),
            'vehicleId'=>$p['vehicle_id'],'vehicleClass'=>$st['tariff_vehicle_class'],'distanceKm'=>$st['tariff_distance_km'],
            'reference'=>$input['basisReference'],'accountingMonth'=>$month,'accountingMonths'=>$months,'historicalEvidence'=>$historicalEvidence];
        $review['basis']=$basis;
        $review['draftPayroll']=$draft;
        $review['contractAdjustment']=$contract;
        $review['finalizedPayroll']=$finalized;
        $review['draftPayrolls']=$drafts;$review['finalizedPayrolls']=$finalizedRows;
        $review['attachment']=ActualStartEvidence::metadata($input['attachment']);
        $review['blockingReasonCodes']=$block;
        $review['financialImpactVerified']=!$block;
        $review['canApply']=!$block;
        $review['note']=$block?
            'ثبت نهایی این پرونده هنوز مجاز نیست. بررسی تخصصی مبانی یا اسناد وابسته لازم است. مبالغ برآوردی در موارد مسدود قطعی نیستند.':
            'اصلاح در ماه‌های مالی مشخص‌شده و بر پایه توافق مستند بررسی شد. اصل قرارداد و فاکتور و دریافت‌های قبلی محفوظ می‌مانند؛ اصلاحیه تعهد و پیش‌نویس حقوق قابل بازسازی و تعدیل مستقل سند قطعی، در صورت وجود، همراه اصلاح ثبت می‌شوند.';
        // Financial amounts are estimates of unposted entitlement, not newly
        // issued debt or payroll. Explicitly label the absence of documents.
        $review['postedDocumentsChanged']=false;
        $review['postedStudentDebtDeltaRials']=!$block?($contract['deltaRials']??0):null;
        return ['review'=>$review,'fingerprint'=>self::hash([self::VERSION,$agency,$user,$service,$student,self::fingerprintInput($input),$ctx,$review])];
    }

    /** Existing financial audit ledger, scoped to this student. Receipt hashes
     * and internal evidence hashes are not included in the UI projection. */
    public static function context(int $user,int $agency,int $student):array
    {
        $pdo=self::access($user,$agency);$ctx=ActualServiceStartReview::context($user,$agency,$student);
        $ctx['writeEnabled']=self::enabled();
        try{
            $rows=self::rows($pdo,"SELECT a.id,a.actor_id,a.reason,a.changes_snapshot,a.created_at
                FROM financial_dependency_change_audit a
                WHERE a.agency_id=? AND a.entity_type='students' AND a.entity_id=?
                AND JSON_UNQUOTE(JSON_EXTRACT(a.changes_snapshot,'$.operation'))=?
                ORDER BY a.id DESC LIMIT 100",[$agency,$student,self::VERSION]);
        }catch(\PDOException $e){
            if(in_array((int)($e->errorInfo[1]??0),[1054,1146],true))
                return $ctx+['correctionHistory'=>[],'auditSchemaReady'=>false];
            throw $e;
        }
        $history=[];
        foreach($rows as $row){
            $snapshot=json_decode($row['changes_snapshot'],true,512,JSON_THROW_ON_ERROR);
            $history[]=['trackingId'=>(int)$row['id'],'actorId'=>(int)$row['actor_id'],'reason'=>$row['reason'],
                'createdAt'=>$row['created_at'],'serviceId'=>$snapshot['serviceId'],'periodId'=>$snapshot['periodId'],
                'driverId'=>$snapshot['driverId'],'oldStart'=>$snapshot['oldStart'],'newStart'=>$snapshot['newStart'],'preservedEnd'=>$snapshot['preservedEnd']??null,
                'basis'=>$snapshot['basis'],'before'=>$snapshot['before'],'after'=>$snapshot['after'],
                'notes'=>$snapshot['notes'],'result'=>$snapshot['result'],'rebuiltDraftId'=>$snapshot['draftPayroll']['documentId']??null,
                'contractAdjustment'=>$snapshot['contractAdjustment']??null,'reconstructionRunId'=>$snapshot['reconstructionRunId']??null,
                'finalizedPayroll'=>$snapshot['finalizedPayroll']??null,'months'=>$snapshot['months']??null,
                'draftPayrolls'=>$snapshot['draftPayrolls']??[],'finalizedPayrolls'=>$snapshot['finalizedPayrolls']??[],
                'attachment'=>$snapshot['attachment']??null];
        }
        return $ctx+['correctionHistory'=>$history,'auditSchemaReady'=>true];
    }

    public static function evidence(int $user,int $agency,int $student,int $audit):array
    {
        $pdo=self::access($user,$agency);
        return ActualStartEvidence::read($pdo,$agency,$student,$audit);
    }

    public static function preview(int $user,int $agency,int $service,int $student,array $body):array
    {
        self::access($user,$agency);$input=self::input($body);
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$service,$student,$input):array{
            self::lock($pdo,$agency,$service,$student);
            $plan=self::plan($pdo,$user,$agency,$service,$student,$input);$review=$plan['review'];
            $review['previewVersion']=null;
            if($review['canApply']){
                $token=bin2hex(random_bytes(32));
                $pdo->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
                    ->execute([hash('sha256',$token),$agency,$user,$plan['fingerprint']]);
                $review['previewVersion']=$token;$review['previewTtlSeconds']=600;
            }
            return $review;
        });
    }

    public static function apply(int $user,int $agency,int $service,int $student,array $body):array
    {
        self::access($user,$agency);
        if(!self::enabled())throw new AuthException(503,'ثبت نهایی اصلاح تاریخ فعال نشده است.','START_CORRECTION_WRITE_DISABLED');
        $input=self::input($body);$token=$body['previewVersion']??null;
        if(($body['confirmed']??false)!==true||!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))
            throw new AuthException(422,'تأیید پیش‌نمایش معتبر الزامی است.','INVALID_START_CORRECTION_CONFIRMATION');
        $tokenHash=hash('sha256',$token);$requestHash=self::hash([self::VERSION,$user,$agency,$service,$student,self::fingerprintInput($input)]);
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$service,$student,$input,$tokenHash,$requestHash):array{
            self::lock($pdo,$agency,$service,$student);
            $receipts=self::rows($pdo,'SELECT evidence_hash,consumed_at,expires_at>UTC_TIMESTAMP() AS live FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? FOR UPDATE',[$tokenHash,$agency,$user]);
            $receipt=$receipts[0]??null;
            if(!$receipt)throw new AuthException(409,'پیش‌نمایش نامعتبر است.','EXPIRED_START_CORRECTION');
            if($receipt['consumed_at']!==null){
                $rows=self::rows($pdo,"SELECT id,changes_snapshot FROM financial_dependency_change_audit
                    WHERE agency_id=? AND actor_id=? AND entity_type='students' AND entity_id=?
                    AND JSON_UNQUOTE(JSON_EXTRACT(changes_snapshot,'$.receiptHash'))=? ORDER BY id DESC LIMIT 1",[$agency,$user,$student,$tokenHash]);
                $audit=$rows[0]??null;$snapshot=$audit?json_decode($audit['changes_snapshot'],true,512,JSON_THROW_ON_ERROR):[];
                if(!$audit||($snapshot['operation']??null)!==self::VERSION||
                    !hash_equals((string)($snapshot['requestHash']??''),$requestHash))
                    throw new AuthException(409,'این پیش‌نمایش قبلاً مصرف شده یا متعلق به اصلاح دیگری است.','EXPIRED_START_CORRECTION');
                return ['updated'=>true,'alreadyApplied'=>true,'trackingId'=>(int)$audit['id'],'actualServiceStart'=>$snapshot['newStart'],'rebuiltDraftId'=>$snapshot['draftPayroll']['documentId']??null,'reconstructionRunId'=>$snapshot['reconstructionRunId']??null,'rebuiltDraftIds'=>array_column($snapshot['draftPayrolls']??[],'documentId')];
            }
            if(!(int)$receipt['live'])throw new AuthException(409,'پیش‌نمایش منقضی شده است.','EXPIRED_START_CORRECTION');
            $plan=self::plan($pdo,$user,$agency,$service,$student,$input);
            $review=$plan['review'];
            if(!$review['canApply']||!hash_equals($receipt['evidence_hash'],$plan['fingerprint']))
                throw new AuthException(409,'اطلاعات یا مبانی مالی تغییر کرده است؛ پیش‌نمایش جدید لازم است.','STALE_START_CORRECTION',['blockingReasonCodes'=>$review['blockingReasonCodes']]);
            $p=$review['period'];$month=$review['basis']['accountingMonth'];$driver=(int)$p['driver_id'];
            if($p['effective_to']===null)
                PayrollAssignmentDates::record($pdo,$user,$agency,$service,$student,$review['proposedStart'],$input['startReason']);
            else
                PayrollAssignmentDates::correctClosedStart($pdo,$user,$agency,$service,$student,(int)$p['id'],
                    $p['effective_from'],$p['effective_to'],$review['proposedStart'],$input['startReason']);
            // Recompute from persisted assignment, never just trust simulated output.
            $reconciled=[];$keys=['grossRials','deductionsRials','netRials','paidRials','balanceRials','supervisionRials','coordinationRials','overheadRials','insuranceRials','policyVersion'];
            foreach($review['months'] as $period){
                $after=OperationsService::previewDriverTotals($user,$agency,$period['from'],$period['to'],[$driver],$period['afterDays']===0)[0]??[];
                foreach($keys as $key){
                    if(empty($after['verified'])||!array_key_exists($key,$after)||!array_key_exists($key,$period['after'])||$after[$key]!==$period['after'][$key])
                        throw new AuthException(409,'محاسبه پس از ثبت با پیش‌نمایش تطبیق ندارد؛ اصلاح بازگشت داده شد.','START_CORRECTION_RECONCILIATION_FAILED');
                }
                $reconciled[]=['from'=>$period['from'],'to'=>$period['to'],'before'=>$period['before'],'after'=>$after,
                    'beforeDays'=>$period['beforeDays'],'afterDays'=>$period['afterDays']];
            }
            $after=$reconciled[0]['after'];$draftResults=[];
            foreach($review['draftPayrolls'] as $draft){
                $live=PayrollDocuments::update($user,$agency,$draft['documentId'],['rebuild'=>'preview']);
                if(!hash_equals($draft['version'],$live['version']))
                    throw new AuthException(409,'پیش‌نویس پس از ثبت تاریخ با پیش‌نمایش تطبیق ندارد.','START_CORRECTION_DRAFT_STALE');
                $draftResults[]=PayrollDocuments::update($user,$agency,$draft['documentId'],[
                    'rebuild'=>'apply','confirmed'=>true,'version'=>$draft['version']]);
            }
            $draftResult=$draftResults[0]??null;
            $runId=null;
            if($review['contractAdjustment']!==null||$review['finalizedPayroll']!==null){
                $auditSource=self::rows($pdo,'SELECT id FROM service_assignment_date_audit
                    WHERE agency_id=? AND service_id=? AND student_id=? AND changed_by=? AND new_effective_from=?
                    ORDER BY id DESC LIMIT 1 FOR UPDATE',[$agency,$service,$student,$user,$review['proposedStart']])[0]??null;
                if(!$auditSource)throw new \LogicException('Assignment audit source is missing');
                $runId=FinancialReconstructionService::postActualStart($pdo,$user,$agency,(int)$auditSource['id'],
                    $service,$student,$driver,$review,$plan['fingerprint'],$tokenHash);
            }
            $snapshot=['operation'=>self::VERSION,'receiptHash'=>$tokenHash,'requestHash'=>$requestHash,
                'evidenceHash'=>$plan['fingerprint'],'serviceId'=>$service,'studentId'=>$student,'driverId'=>$driver,
                'periodId'=>(int)$p['id'],'oldStart'=>$p['effective_from'],'newStart'=>$review['proposedStart'],'preservedEnd'=>$p['effective_to'],'membershipPreserved'=>(bool)$p['membership'],
                'basis'=>$review['basis'],'before'=>$review['months'][0]['before'],'after'=>$after,'months'=>$reconciled,'draftPayrolls'=>$draftResults,'finalizedPayrolls'=>$review['finalizedPayrolls'],
                'notes'=>$input['notes'],'attachment'=>ActualStartEvidence::metadata($input['attachment']),'result'=>'applied','draftPayroll'=>$draftResult,'contractAdjustment'=>$review['contractAdjustment'],
                'reconstructionRunId'=>$runId,'finalizedPayroll'=>$review['finalizedPayroll'],'postedDocumentsChanged'=>false];
            $pdo->prepare('INSERT INTO financial_dependency_change_audit(agency_id,entity_type,entity_id,actor_id,reason,changes_snapshot,affected_count) VALUES(?,?,?,?,?,?,?)')
                ->execute([$agency,'students',$student,$user,$input['startReason'],json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),1]);
            $tracking=(int)$pdo->lastInsertId();
            ActualStartEvidence::store($pdo,$agency,$student,$user,$tracking,$input['attachment']);
            $pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=? AND consumed_at IS NULL')->execute([$tokenHash]);
            return ['updated'=>true,'alreadyApplied'=>false,'trackingId'=>$tracking,'actualServiceStart'=>$review['proposedStart'],'rebuiltDraftId'=>$draftResult['documentId']??null,'reconstructionRunId'=>$runId,'rebuiltDraftIds'=>array_column($draftResults,'documentId')];
        });
    }
}
