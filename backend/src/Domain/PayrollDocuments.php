<?php
declare(strict_types=1);
namespace ServiceYar\Domain;
use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

final class PayrollDocuments
{
    private static function requirePolicySnapshotSchema(PDO $p):void
    {
        try{
            $p->query('SELECT net_earned,deductible_gross,exempt_gross,policy_version FROM payroll_document_lines LIMIT 0');
        }catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)===1054)
                throw new AuthException(503,'ابتدا میگریشن ۰۱۸۲ ذخیره مبنای محاسبه حقوق را اجرا کنید.','PAYROLL_POLICY_SNAPSHOT_SCHEMA_REQUIRED');
            throw $e;
        }
    }

    private static function requireAdvanceSnapshotSchema(PDO $p):void
    {
        try{$p->query('SELECT advance_paid FROM payroll_document_lines LIMIT 0');}
        catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)===1054)
                throw new AuthException(503,'ابتدا میگریشن ۰۲۰۷ ثبت نوع پرداخت راننده را اجرا کنید.','DRIVER_ADVANCE_SCHEMA_REQUIRED');
            throw $e;
        }
    }

    private static function reportSchemaReady(PDO $p):bool
    {
        try{$p->query('SELECT document_id FROM payroll_report_detail_snapshots LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }

    /** Old documents retain their saved amounts. Current names/distances are
     * only a labelled reference if the original service rows still reconcile. */
    private static function loadReportDetails(int $uid,int $aid,PDO $p,array &$doc):void
    {
        $doc['report_details']=[];
        if(self::reportSchemaReady($p)){
            $q=$p->prepare('SELECT r.driver_id,r.source_mode,r.details_json FROM payroll_report_detail_snapshots r JOIN payroll_documents d ON d.id=r.document_id AND d.agency_id=? WHERE r.document_id=?');
            $q->execute([$aid,$doc['id']]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
                $details=json_decode($r['details_json'],true,512,JSON_THROW_ON_ERROR);
                $doc['report_details'][(int)$r['driver_id']]=['source'=>$r['source_mode']==='assignment_estimate'?'snapshot':'recorded_reference','services'=>$details];
            }
        }
        $missing=[];
        foreach($doc['lines'] as $line){
            $did=(int)$line['driver_id'];
            if(!isset($doc['report_details'][$did]))$missing[$did]=true;
        }
        if(!$missing)return;
        $stored=$doc['service_details'];
        $days=[];
        foreach($stored as $services)foreach($services as $s)$days[(int)$s['serviceId']]=(int)$s['days'];
        $current=[];
        if($stored){
            try{
                $report=OperationsService::payroll($uid,$aid,['from'=>$doc['date_from'],'to'=>$doc['date_to'],'calculationMode'=>'assignment_estimate','serviceDays'=>$days],true);
                foreach($report['items'] as $row)$current[(int)$row['id']]=$row['service_details'];
            }catch(AuthException $e){if(!in_array($e->status,[409,422],true))throw $e;}
        }
        foreach($missing as $did=>$_){
            $services=$stored[$did]??null;
            if($services===null){$doc['report_details'][$did]=['source'=>'unavailable','services'=>[]];continue;}
            $now=array_column($current[$did]??[],null,'serviceId');
            $matched=count($services)===count($now);
            foreach($services as $s){
                $n=$now[$s['serviceId']]??null;
                if(!$n){$matched=false;break;}
                foreach(['studentCount','monthlyGross','days','earnedGross'] as $key)
                    if((float)$s[$key] !== (float)$n[$key]){$matched=false;break 2;}
            }
            if($matched)foreach($services as &$s)$s['members']=$now[$s['serviceId']]['members']??[];
            unset($s);
            $doc['report_details'][$did]=['source'=>$matched?'legacy_reference':'legacy_totals','services'=>$services];
        }
    }

    /** A bank-payable salary must be a whole, nonnegative number of rials. */
    private static function salaryRials(mixed $raw): int
    {
        if (!is_int($raw) && !is_float($raw) && !is_string($raw)) {
            throw new AuthException(422,'مبلغ حقوق باید عدد صحیح ریالی باشد.','INVALID_PAYROLL_SALARY');
        }
        if (!is_numeric($raw) || !is_finite((float)$raw) ||
            (float)$raw < 0 || (float)$raw > 1000000000000 ||
            floor((float)$raw) !== (float)$raw) {
            throw new AuthException(422,'مبلغ حقوق باید عدد صحیح ریالی باشد.','INVALID_PAYROLL_SALARY');
        }
        return (int)$raw;
    }
    public static function list(int $uid,int $aid,array $filter): array
    {
        Authorization::requirePermission($uid,'finance.view');Authorization::requireAgencyAccess($uid,$aid);
        $params=['a'=>$aid];
        if(($filter['scope']??'')==='archive'){
            $scope="status='approved'";
        }else{
            [$params['f'],$params['t']]=OperationsService::range($filter);
            $scope='date_from=:f AND date_to=:t';
        }
        $q=Connection::get()->prepare("SELECT id,document_no,date_from,date_to,status,total_amount,created_at,(SELECT COUNT(*) FROM payroll_document_lines l WHERE l.document_id=payroll_documents.id) AS driver_count FROM payroll_documents WHERE agency_id=:a AND $scope ORDER BY date_from DESC,id DESC");
        $q->execute($params);return $q->fetchAll();
    }

    public static function revise(int $uid,int $aid,int $id,bool $delete): array
    {
        Authorization::requirePermission($uid,'finance.manage');
        Authorization::requireAgencyAccess($uid,$aid);
        return OperationsService::transaction(function(PDO $pdo)use($uid,$aid,$id,$delete){
            $params=['id'=>$id,'agency'=>$aid];
            $stmt=$pdo->prepare('SELECT status FROM payroll_documents WHERE id=:id AND agency_id=:agency FOR UPDATE');
            $stmt->execute($params);
            $status=$stmt->fetchColumn();
            if($status===false)throw new AuthException(404,'سند حقوق پیدا نشد.','NOT_FOUND');
            if($status!==($delete?'draft':'approved'))
                throw new AuthException(409,$delete?'سند ابتدا باید به پیش‌نویس برگردد.':'فقط سند تأییدشده قابل بازگشایی است.','PAYROLL_LOCKED');
            if(FinalizedPayrollDistanceAdjustment::forDocument($pdo,$aid,$id))
                throw new AuthException(409,'این سند دارای تعدیل قطعی مستقل است و بازگشایی یا حذف آن مجاز نیست.','PAYROLL_HAS_FINALIZED_ADJUSTMENTS');
            if($delete){
                $q=$pdo->prepare('SELECT date_from,date_to FROM payroll_documents WHERE id=? AND agency_id=?');
                $q->execute([$id,$aid]);$period=$q->fetch(PDO::FETCH_ASSOC);
                if(PayrollAuthorizedBasis::load($pdo,$aid,$period['date_from'],$period['date_to'],true))
                    throw new AuthException(409,'سند دارای مبنای ناخالص مصوب است؛ به جای حذف از بازسازی پیش‌نویس استفاده کنید.','PAYROLL_AUTHORIZED_BASIS_DELETE_FORBIDDEN');
            }
            OperationsService::audit($uid,$aid,$delete?'delete_payroll':'reopen_payroll','payroll_documents',$id);
            $sql=$delete?'DELETE FROM payroll_documents':"UPDATE payroll_documents SET status='draft'";
            $pdo->prepare($sql.' WHERE id=:id AND agency_id=:agency')->execute($params);
            return ['status'=>$delete?'deleted':'draft'];
        });
    }

    public static function get(int $uid,int $aid,int $id, bool $forWorkbook = false): array
    {
        Authorization::requirePermission($uid,'finance.view');Authorization::requireAgencyAccess($uid,$aid);$p=Connection::get();
        $q=$p->prepare('SELECT p.*,a.name AS agency_name FROM payroll_documents p JOIN agencies a ON a.id=p.agency_id WHERE p.id=:id AND p.agency_id=:a');$q->execute(['id'=>$id,'a'=>$aid]);$doc=$q->fetch();if(!$doc)throw new AuthException(404,'سند حقوق پیدا نشد.','NOT_FOUND');
        $nationalCode=$forWorkbook?',d.national_code':'';
        $q=$p->prepare('SELECT l.*,d.first_name,d.last_name,d.iban,d.bank_account,d.bank_name'.$nationalCode.' FROM payroll_document_lines l JOIN drivers d ON d.id=l.driver_id AND d.agency_id=:a WHERE l.document_id=:id ORDER BY d.last_name,d.first_name');$q->execute(['a'=>$aid,'id'=>$id]);$doc['lines']=$q->fetchAll();
        foreach($doc['lines'] as &$line){
            $deductions=OperationsService::driverDeductions((float)$line['earned'],$aid);
            $snapshotFields=['supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions'];
            $hasSnapshot=$line['total_deductions']!==null;
            if($hasSnapshot){
                foreach($snapshotFields as $field)$deductions[$field]=(float)$line[$field];
                $deductions['net_earned']=($line['net_earned']??null)!==null
                    ?(float)$line['net_earned']
                    :(float)$line['earned']-(float)$line['total_deductions'];
                $deductions['deduction_origin']='stored_document_snapshot';
                $deductions['deduction_rate']=(float)$line['earned']>0?100*(float)$line['total_deductions']/(float)$line['earned']:0.0;
            }
            $line=array_merge($line,$deductions);
            $line['deductions_historical']=$hasSnapshot;
            $line['gross_earned']=(float)$line['earned'];
            $line['expected_net_salary']=$deductions['net_earned'];
            $line['salary_differs_from_calculated_net']=abs((float)$line['salary']-$deductions['net_earned'])>=1;
        }unset($line);
        $doc['has_estimated_lines']=str_starts_with((string)$doc['document_no'],'EST-');
        $doc['service_details']=[];
        $snapshotExists=$p->query("SHOW TABLES LIKE 'payroll_service_day_snapshots'")->fetchColumn();
        if($snapshotExists){
            $details=$p->prepare("SELECT driver_id,service_id AS serviceId,service_title AS title,
              fee_source AS feeSource,student_count AS studentCount,monthly_gross AS monthlyGross,
              service_days AS days,earned_gross AS earnedGross
              FROM payroll_service_day_snapshots WHERE document_id=? ORDER BY driver_id,service_id");
            $details->execute([$id]);
            foreach($details->fetchAll(PDO::FETCH_ASSOC) as $detail)
                $doc['service_details'][(int)$detail['driver_id']][]=$detail;
        }
        self::loadReportDetails($uid,$aid,$p,$doc);
        // For an existing draft, enrich missing disclosures only if the exact
        // saved student identities, service amounts and days still reconcile.
        // Never mutate historical or approved financial snapshots.
        if($doc['status']==='draft'&&$doc['has_estimated_lines']){
            $days=[];$needs=false;
            foreach($doc['service_details'] as $services)foreach($services as $s)$days[(int)$s['serviceId']]=(int)$s['days'];
            foreach($doc['report_details'] as $detail)foreach($detail['services'] as $s)foreach($s['members']??[] as $m)
                if(($m['feeSource']??null)==='taxi'&&empty($m['tariffEvidence']))$needs=true;
            if($needs&&$days){
                try{
                    $current=OperationsService::payroll($uid,$aid,['from'=>$doc['date_from'],'to'=>$doc['date_to'],'calculationMode'=>'assignment_estimate','serviceDays'=>$days],true);
                    $byDriver=array_column($current['items'],null,'id');
                    foreach($doc['report_details'] as $did=>&$detail){
                        if($detail['source']!=='snapshot')continue;
                        $now=array_column($byDriver[$did]['service_details']??[],null,'serviceId');
                        if(count($now)!==count($detail['services']))continue;
                        $copy=$detail['services'];$valid=true;$added=false;
                        foreach($copy as &$s){
                            $n=$now[$s['serviceId']]??null;
                            if(!$n){$valid=false;break;}
                            foreach(['studentCount','monthlyGross','days','earnedGross'] as $field)
                                if((float)$s[$field]!== (float)$n[$field]){$valid=false;break 2;}
                            $members=array_column($n['members']??[],null,'id');
                            if(count($members)!==count($s['members']??[])){$valid=false;break;}
                            foreach($s['members'] as &$m){
                                $v=$members[$m['id']]??null;
                                if(!$v||($m['feeSource']??null)!==($v['feeSource']??null)||
                                    !isset($m['earnedGross'],$v['earnedGross'])||(int)$m['earnedGross']!==(int)$v['earnedGross']){$valid=false;break 2;}
                                if(empty($m['tariffEvidence'])&&!empty($v['tariffEvidence'])){
                                    $m['tariffEvidence']=$v['tariffEvidence'];$added=true;
                                }
                            }unset($m);
                        }unset($s,$m);
                        if($valid&&$added){$detail['services']=$copy;$detail['source']='draft_reconciled_reference';}
                    }unset($detail);
                }catch(AuthException $e){if(!in_array($e->status,[409,422],true))throw $e;}
            }
        }
        $doc['finalized_adjustments']=FinalizedPayrollSettlement::enrich($p,$aid,FinalizedPayrollDistanceAdjustment::forDocument($p,$aid,$id));
        $doc['finalized_adjustments_net_irr']=array_sum(array_map(static fn($r)=>(int)$r['net_delta_irr'],$doc['finalized_adjustments']));
        $doc['deduction_policy']='کسورات اسناد جدید هنگام ثبت ثابت می‌شوند. کسورات اسناد قدیمی که نسخه تاریخی ندارند صرفاً برآورد با نرخ فعلی هستند.';
        return $doc;
    }

    public static function create(int $uid,int $aid,array $body): array
    {
        Authorization::requirePermission($uid,'finance.manage');Authorization::requireAgencyAccess($uid,$aid);[$from,$to]=OperationsService::range($body);$lines=$body['lines']??null;
        if(!is_array($lines)||!count($lines)||count($lines)>200)throw new AuthException(422,'بین ۱ تا ۲۰۰ راننده انتخاب کنید.','VALIDATION_ERROR');
        return OperationsService::transaction(function(PDO $p)use($uid,$aid,$from,$to,$lines,$body){
            $q=$p->prepare('SELECT id FROM agencies WHERE id=:a FOR UPDATE');$q->execute(['a'=>$aid]);
            $q=$p->prepare('SELECT id FROM payroll_documents WHERE agency_id=:a AND date_from=:f AND date_to=:t');$q->execute(['a'=>$aid,'f'=>$from,'t'=>$to]);if($q->fetchColumn())throw new AuthException(409,'برای این بازه سند حقوق ثبت شده است.','PAYROLL_EXISTS');
            $mode=$body['calculationMode']??'recorded';
            if(!in_array($mode,['recorded','assignment_estimate'],true))throw new AuthException(422,'روش محاسبه نامعتبر است.','VALIDATION_ERROR');
            if($mode==='assignment_estimate' && ($body['confirmEstimate']??false)!==true)throw new AuthException(422,'پیش از ثبت سند برآوردی باید محدودیت تاریخچه تخصیص و کارکرد را تأیید کنید.','ESTIMATE_CONFIRMATION_REQUIRED');
            self::requirePolicySnapshotSchema($p);
            self::requireAdvanceSnapshotSchema($p);
            $payroll=OperationsService::payroll($uid,$aid,['from'=>$from,'to'=>$to,'calculationMode'=>$mode,'serviceDays'=>$body['serviceDays']??[]],true);$actual=[];foreach($payroll['items'] as $row)$actual[(int)$row['id']]=$row;
            $chosen=[];$total=0;$estimatedRows=0;
            foreach($lines as $line){if(!is_array($line))throw new AuthException(422,'ردیف حقوق نامعتبر است.','VALIDATION_ERROR');$id=(int)($line['driverId']??0);$amount=$line['amount']??null;if(!isset($actual[$id])||isset($chosen[$id]))throw new AuthException(422,'راننده تکراری یا خارج از شرکت است.','CROSS_SCOPE_REFERENCE');if(!empty($actual[$id]['recorded_basis_review_required']))throw new AuthException(409,'مبنای کارکرد قدیمی راننده نامشخص است؛ ابتدا ناخالص یا سهم نهایی بودن مبلغ را تعیین کنید.','DRIVER_WORK_BASIS_REQUIRED');$salary=self::salaryRials($amount);if(($actual[$id]['gross_basis_type']??null)==='authorized_period_gross'&&$salary!==(int)$actual[$id]['net_earned'])throw new AuthException(409,'مبلغ حقوق با مبنای مصوب یکسان نیست؛ پیش‌نمایش را تازه کنید.','AUTHORIZED_PAYROLL_SALARY_MISMATCH');$chosen[$id]=['row'=>$actual[$id],'salary'=>$salary];if(!empty($actual[$id]['estimate_requires_confirmation']))$estimatedRows++;$total+=$salary;}
            $no=($estimatedRows>0?'EST-':'PAY-').str_replace('-','',$from).'-'.bin2hex(random_bytes(3));$p->prepare('INSERT INTO payroll_documents(agency_id,document_no,date_from,date_to,total_amount,created_by) VALUES(:a,:n,:f,:t,:v,:u)')->execute(['a'=>$aid,'n'=>$no,'f'=>$from,'t'=>$to,'v'=>$total,'u'=>$uid]);$doc=(int)$p->lastInsertId();
            $q=$p->prepare('INSERT INTO payroll_document_lines(document_id,driver_id,earned,agreed,paid,advance_paid,salary,supervision_deduction,coordination_deduction,overhead_deduction,insurance_deduction,total_deductions,net_earned,deductible_gross,exempt_gross,policy_version) VALUES(:doc,:driver,:earned,:agreed,:paid,:advance,:salary,:supervision,:coordination,:overhead,:insurance,:total,:net,:deductible,:exempt,:version)');foreach($chosen as $driver=>$item){$r=$item['row'];$q->execute(['doc'=>$doc,'driver'=>$driver,'earned'=>$r['earned'],'agreed'=>$r['agreed'],'paid'=>$r['paid'],'advance'=>$r['advance_paid']??0,'salary'=>$item['salary'],'supervision'=>$r['supervision_deduction'],'coordination'=>$r['coordination_deduction'],'overhead'=>$r['overhead_deduction'],'insurance'=>$r['insurance_deduction'],'total'=>$r['total_deductions'],'net'=>$r['net_earned'],'deductible'=>$r['deductible_gross'],'exempt'=>$r['exempt_gross'],'version'=>$r['deduction_origin']??'source_aware_driver_settlement']);}
            // Persist the exact monthly service/day inputs as a financial snapshot.
            // Reassigning students or editing rates later must not rewrite this history.
            if($mode==='assignment_estimate'){
                $exists=$p->query("SHOW TABLES LIKE 'payroll_service_day_snapshots'")->fetchColumn();
                if(!$exists)throw new AuthException(503,'مهاجرت روزهای سرویس حقوق هنوز اجرا نشده است.','PAYROLL_DAYS_MIGRATION_REQUIRED');
                $saveService=$p->prepare("INSERT INTO payroll_service_day_snapshots
                  (document_id,driver_id,service_id,service_title,fee_source,student_count,
                   monthly_gross,service_days,earned_gross) VALUES(?,?,?,?,?,?,?,?,?)");
                foreach($chosen as $driver=>$item){
                    foreach($item['row']['service_details']??[] as $service){
                        $saveService->execute([$doc,(int)$driver,(int)$service['serviceId'],
                            (string)$service['title'],(string)$service['feeSource'],
                            (int)$service['studentCount'],(int)$service['monthlyGross'],
                            (int)$service['days'],(int)$service['earnedGross']]);
                    }
                }
            }
            // Save the names and tariff distances alongside the exact service rows.
            // Recorded mode has only an informational current-assignment reference.
            if(!self::reportSchemaReady($p))
                throw new AuthException(503,'ابتدا میگریشن ۰۱۸۰ جزئیات گزارش حقوق را اجرا کنید.','PAYROLL_REPORT_SCHEMA_REQUIRED');
            $report=$p->prepare('INSERT INTO payroll_report_detail_snapshots(document_id,driver_id,source_mode,details_json) VALUES(?,?,?,?)');
            foreach($chosen as $driver=>$item)$report->execute([$doc,$driver,$mode,json_encode($item['row']['service_details']??[],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            OperationsService::audit($uid,$aid,'create_payroll','payroll_documents',$doc);return ['id'=>$doc,'documentNo'=>$no,'total'=>$total,'status'=>'draft'];
        });
    }

    /**
     * An EST draft is non-final. Before approval, verify that every service,
     * driver, rate, day count, deduction and prior payment still matches its
     * immutable draft snapshot. A changed basis requires a new draft.
     */
    /** Explicit document-bound approval uses the original historical work.
     * Live payments must still reconcile; ordinary estimates remain unchanged. */
    /** Read-only audit candidate: use the same documented authorization
     * path and stored service-day overrides as draft verification. No approval,
     * correction, document refresh or posting is performed. */
    public static function auditComparisonBasis(PDO $p,int $uid,int $aid,int $id):array
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,'reports.view');
        Authorization::requirePermission($uid,'finance.view');
        $q=$p->prepare('SELECT id,document_no,date_from,date_to,status,total_amount FROM payroll_documents WHERE agency_id=? AND id=?');
        $q->execute([$aid,$id]);$doc=$q->fetch(PDO::FETCH_ASSOC);
        if(!$doc)throw new AuthException(404,'سند حقوق یافت نشد.','NOT_FOUND');
        $q=$p->prepare('SELECT l.driver_id,l.earned,l.total_deductions,l.net_earned,l.salary,l.paid,l.policy_version,r.source_mode,CONCAT_WS(\' \',d.first_name,d.last_name) driver_name
            FROM payroll_document_lines l LEFT JOIN drivers d ON d.id=l.driver_id AND d.agency_id=?
            LEFT JOIN payroll_report_detail_snapshots r ON r.document_id=l.document_id AND r.driver_id=l.driver_id
            WHERE l.document_id=? ORDER BY l.driver_id,l.id');
        $q->execute([$aid,$id]);$posted=$q->fetchAll(PDO::FETCH_ASSOC);
        $result=['document'=>$doc,'posted'=>$posted,'candidate'=>[],'basis'=>'unverified','blocking'=>[]];
        if(!$posted){$result['blocking'][]=['code'=>'EMPTY_PAYROLL_DOCUMENT'];return $result;}
        try{
            $estimate=str_starts_with($doc['document_no'],'EST-');
            $rows=null;$days=[];
            if($estimate){
                $rows=self::historicalAuthorizedRows($p,$aid,$id,$doc['date_from'],$doc['date_to']);
                if($rows!==null)$result['basis']='document_authorized_basis';
                else{
                    $q=$p->prepare('SELECT service_id,service_days FROM payroll_service_day_snapshots WHERE document_id=? ORDER BY driver_id,service_id');
                    $q->execute([$id]);
                    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
                        $service=(int)$row['service_id'];$value=(int)$row['service_days'];
                        if(isset($days[$service])&&$days[$service]!==$value)
                            throw new AuthException(409,'روزهای ذخیره‌شده سرویس ناسازگار است.','PAYROLL_ESTIMATE_STALE');
                        $days[$service]=$value;
                    }
                    if(!$days)throw new AuthException(409,'روزهای مستند سند موجود نیست.','PAYROLL_ESTIMATE_SNAPSHOT_MISSING');
                }
            }
            if($rows===null){
                $candidate=OperationsService::payroll($uid,$aid,['from'=>$doc['date_from'],'to'=>$doc['date_to'],
                    'calculationMode'=>$estimate?'assignment_estimate':'recorded','serviceDays'=>$days],false);
                $rows=$candidate['items'];$result['basis']=$estimate?'current_engine_estimate':'current_recorded_work';
            }
            $result['candidate']=$rows;
        }catch(AuthException $e){
            if(!in_array($e->status,[409,422],true))throw $e;
            $result['basis']='unverified';$result['blocking'][]=['code'=>$e->codeName];
            foreach($e->context['conflicts']??[] as $c)$result['blocking'][]=array_intersect_key($c,array_flip(['reasonCode','driverId','studentId','serviceId','affectedDriverIds']));
        }
        return $result;
    }

    private static function historicalAuthorizedRows(PDO $p,int $aid,int $id,string $from,string $to):?array
    {
        $approved=PayrollAuthorizedBasis::load($p,$aid,$from,$to);
        $refs=['document'.$id.':historical_excel_gross:operator_approved','document'.$id.':incomplete_tariff:operator_approved_driver_share_fallback'];
        $bound=array_filter($approved,static fn($a)=>in_array($a['evidence_reference'],$refs,true));
        if(!$bound)return null;
        $reject=static function():never{
            throw new AuthException(409,'مستندات تاریخی مصوب سند ناقص یا تغییریافته است.','AUTHORIZED_PAYROLL_BASIS_STALE');
        };
        if(count($bound)!==count($approved))$reject();
        $q=$p->prepare("SELECT l.driver_id,l.earned,l.paid,l.policy_version,d.first_name,d.last_name,r.source_mode,r.details_json,
          ".DriverPaymentEvidence::direct('d.id','d.agency_id','?','?').'+'.DriverPaymentEvidence::ledger('d.id','d.agency_id','?','?')." AS live_paid
          FROM payroll_document_lines l
          JOIN payroll_documents pd ON pd.id=l.document_id AND pd.agency_id=?
          JOIN drivers d ON d.id=l.driver_id AND d.agency_id=pd.agency_id
          LEFT JOIN payroll_report_detail_snapshots r ON r.document_id=l.document_id AND r.driver_id=l.driver_id
          WHERE l.document_id=? ORDER BY l.driver_id");
        $q->execute([$from,$to,$from,$to,$aid,$id]);
        $adjustmentCash=FinalizedPayrollSettlement::period($p,$aid,$from,$to);
        $rows=[];$corrected=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $line){
            $driver=(int)$line['driver_id'];
            $line['live_paid']=(float)$line['live_paid']-($adjustmentCash[$driver]??0);
            if(!isset($bound[$driver])||$line['source_mode']!=='assignment_estimate'||$line['details_json']===null)$reject();
            if(abs((float)$line['paid']-(float)$line['live_paid'])>0.01)
                throw new AuthException(409,'پرداخت ثبت‌شده پس از ایجاد سند تغییر کرده است؛ پیش از اصلاح آن را تطبیق دهید.','PAYROLL_ESTIMATE_STALE');
            $services=json_decode($line['details_json'],true,512,JSON_THROW_ON_ERROR);
            if(!is_array($services)||!array_is_list($services))$reject();
            $isCorrected=$line['policy_version']===PayrollAuthorizedBasis::VERSION;
            if($isCorrected){
                $corrected[$driver]=$services;
                foreach($services as &$service){
                    if(!isset($service['referenceEarnedGross'],$service['referenceMonthlyGross'],$service['members']))$reject();
                    $service['earnedGross']=$service['referenceEarnedGross'];
                    $service['monthlyGross']=$service['referenceMonthlyGross'];
                    foreach($service['members'] as &$member){
                        if(!isset($member['referenceEarnedGross']))$reject();
                        $member['earnedGross']=$member['referenceEarnedGross'];
                    }unset($member);
                }unset($service);
            }
            $rows[]=['id'=>$driver,'first_name'=>$line['first_name'],'last_name'=>$line['last_name'],
                'earned'=>$isCorrected?$bound[$driver]['reference_share']:$line['earned'],
                'paid'=>(float)$line['live_paid'],'estimate_requires_confirmation'=>true,'service_details'=>$services];
        }
        if(count($rows)!==count($bound))$reject();
        $result=PayrollAuthorizedBasis::apply($rows,$bound);
        foreach($result as $row){
            $driver=(int)$row['id'];
            if(isset($corrected[$driver])&&$row['service_details']!=$corrected[$driver])$reject();
        }
        return $result;
    }

    /** A newly authorized driver can change the batch's largest-remainder
     * allocation by one rial for an already authorized driver. Permit only
     * mathematically valid rounding reallocations, never a salary override. */
    private static function authorizedRoundingOnly(array $line,array $calculated,array $fields):bool
    {
        if(($line['policy_version']??null)!==PayrollAuthorizedBasis::VERSION
            ||($calculated['deduction_origin']??null)!==PayrollAuthorizedBasis::VERSION
            ||(float)$line['earned']!==(float)$calculated['earned']
            ||(float)$line['deductible_gross']!==(float)$line['earned']
            ||(float)$line['exempt_gross']!==0.0
            ||(float)$line['salary']!==(float)$line['net_earned']
            ||(float)$line['net_earned']!==(float)$line['earned']-(float)$line['total_deductions'])return false;
        $exact=PayrollEngine::exact((int)$line['earned']);$sum=0;
        foreach($fields as $field){
            $v=$line[$field];$fraction=$exact[$field];
            $floor=intdiv($fraction->num,$fraction->den);$ceil=$floor+($fraction->num%$fraction->den===0?0:1);
            if($v===null||!is_numeric($v)||floor((float)$v)!==(float)$v
                ||(int)$v<$floor||(int)$v>$ceil||abs((int)$v-(int)$calculated[$field])>1)return false;
            if($field!=='total_deductions')$sum+=(int)$v;
        }
        return $sum===(int)$line['total_deductions'];
    }

    private static function verifyEstimatedDraft(PDO $p,int $uid,int $aid,int $id,string $from,string $to,bool $correctDeductions=false): array
    {
        $snap=$p->prepare("SELECT s.driver_id,s.service_id,s.monthly_gross,s.service_days,s.earned_gross,s.fee_source,s.student_count
            FROM payroll_service_day_snapshots s
            JOIN payroll_documents d ON d.id=s.document_id AND d.agency_id=?
            WHERE s.document_id=? ORDER BY s.driver_id,s.service_id");
        $snap->execute([$aid,$id]);
        $snapshots=$snap->fetchAll(PDO::FETCH_ASSOC);
        if(!$snapshots)
            throw new AuthException(409,'سند برآوردی فاقد ریز محاسبات قابل تأیید است.','PAYROLL_ESTIMATE_SNAPSHOT_MISSING');
        $days=[];
        $storedServices=[];
        foreach($snapshots as $item){
            $service=(int)$item['service_id'];
            $driver=(int)$item['driver_id'];
            if(isset($days[$service])&&(int)$days[$service] !== (int)$item['service_days'])
                throw new AuthException(409,'روزهای سرویس در سند برآوردی ناسازگار است.','PAYROLL_ESTIMATE_STALE');
            $days[$service]=(int)$item['service_days'];
            $storedServices[$driver.':'.$service]=$item;
        }
        $historical=self::historicalAuthorizedRows($p,$aid,$id,$from,$to);
        $currentDrivers=[];
        if($historical!==null){
            foreach($historical as $driver)$currentDrivers[(int)$driver['id']]=$driver;
        }else{
            $current=OperationsService::payroll($uid,$aid,[
                'from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate','serviceDays'=>$days
            ],$correctDeductions);
            foreach($current['items'] as $driver)$currentDrivers[(int)$driver['id']]=$driver;
        }
        $lines=$p->prepare("SELECT l.driver_id,l.earned,l.paid,l.salary,l.supervision_deduction,
            l.coordination_deduction,l.overhead_deduction,l.insurance_deduction,l.total_deductions,
            l.net_earned,l.deductible_gross,l.exempt_gross,l.policy_version
            FROM payroll_document_lines l JOIN payroll_documents d ON d.id=l.document_id
            WHERE d.agency_id=? AND d.id=? ORDER BY l.driver_id");
        $lines->execute([$aid,$id]);
        $checked=[];$corrections=[];
        $fields=['supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions'];
        foreach($lines->fetchAll(PDO::FETCH_ASSOC) as $line){
            $driverId=(int)$line['driver_id'];
            $calculated=$currentDrivers[$driverId]??null;
            if($calculated===null)
                throw new AuthException(409,'راننده سند برآوردی دیگر در محاسبات معتبر نیست.','PAYROLL_ESTIMATE_STALE');
            $authorized=($calculated['gross_basis_type']??null)==='authorized_period_gross';
            $basisCorrection=$correctDeductions&&$authorized&&($line['policy_version']??null)!==PayrollAuthorizedBasis::VERSION;
            $roundingCorrection=$correctDeductions&&$authorized&&!$basisCorrection&&self::authorizedRoundingOnly($line,$calculated,$fields);
            if($authorized&&!$basisCorrection&&!$roundingCorrection&&abs((float)$line['salary']-(float)$calculated['net_earned'])>0.01)
                throw new AuthException(409,'حقوق سند با مبنای مصوب مطابقت ندارد.','AUTHORIZED_PAYROLL_SALARY_MISMATCH');
            if(!$basisCorrection&&($line['policy_version']??null)!==null
                &&(string)$line['policy_version']!==(string)($calculated['deduction_origin']??''))
                throw new AuthException(409,'نسخه سیاست محاسبه حقوق نسبت به پیش‌نویس تغییر کرده است.','PAYROLL_POLICY_VERSION_STALE');
            foreach(['earned','paid'] as $field){
                if(abs((float)$line[$field]-(float)($basisCorrection&&$field==='earned'?$calculated['reference_driver_share']:$calculated[$field]))>0.01)
                    throw new AuthException(409,'مبنای حقوق یا پرداخت سند پس از پیش‌نویس تغییر کرده است.','PAYROLL_ESTIMATE_STALE');
            }
            $changed=$basisCorrection;
            foreach($fields as $field)if($line[$field]===null||abs((float)$line[$field]-(float)$calculated[$field])>0.01)$changed=true;
            if($changed){
                if(!$correctDeductions)throw new AuthException(409,'مبنای کسورات تغییر کرده است؛ پیش‌نویس را بازبینی و اصلاح کنید.','PAYROLL_ESTIMATE_STALE');
                $full=DriverDeductionPolicy::calculate((float)$line['earned'],DriverDeductionPolicy::rates($aid,$p));
                $zero=true;$legacyFull=true;
                foreach($fields as $field){
                    $zero=$zero&&$line[$field]!==null&&abs((float)$line[$field])<=0.01;
                    $legacyFull=$legacyFull&&$line[$field]!==null&&abs((float)$line[$field]-(float)$full[$field])<=0.01;
                }
                if(!$roundingCorrection&&(($basisCorrection&&!$zero)||(!$zero&&!$legacyFull)))throw new AuthException(409,'کسورات قبلی با الگوی معتبر صفر یا کسر کامل مطابقت ندارد؛ بررسی دستی لازم است.','PAYROLL_CORRECTION_REVIEW_REQUIRED');
                if(abs((float)$line['salary']-((float)$line['earned']-(float)$line['total_deductions']))>0.01)
                    throw new AuthException(409,'مبلغ حقوق این سند دستی تغییر کرده است؛ اصلاح گروهی مجاز نیست.','PAYROLL_CORRECTION_REVIEW_REQUIRED');
                $after=[
                    'earned'=>(int)$calculated['earned'],
                    'salary'=>(int)$calculated['net_earned'],
                    'net_earned'=>(int)$calculated['net_earned'],
                    'deductible_gross'=>(int)$calculated['deductible_gross'],
                    'exempt_gross'=>(int)$calculated['exempt_gross'],
                    'policy_version'=>(string)($calculated['deduction_origin']??'source_aware_driver_settlement')
                ];
                foreach($fields as $field)$after[$field]=(int)$calculated[$field];
                $before=['salary'=>(int)$line['salary'],'earned'=>(int)$line['earned'],
                    'net_earned'=>$line['net_earned']===null?null:(int)$line['net_earned'],
                    'deductible_gross'=>$line['deductible_gross']===null?null:(int)$line['deductible_gross'],
                    'exempt_gross'=>$line['exempt_gross']===null?null:(int)$line['exempt_gross'],
                    'policy_version'=>$line['policy_version']];
                foreach($fields as $field)$before[$field]=(int)$line[$field];
                $change=['driverId'=>$driverId,'driverName'=>trim($calculated['first_name'].' '.$calculated['last_name']),
                    'earned'=>(int)$line['earned'],'before'=>$before,'after'=>$after];
                if($basisCorrection){
                    $report=$p->prepare('SELECT source_mode,details_json FROM payroll_report_detail_snapshots WHERE document_id=? AND driver_id=?');
                    $report->execute([$id,$driverId]);$saved=$report->fetch(PDO::FETCH_ASSOC);
                    if(!$saved||$saved['source_mode']!=='assignment_estimate')
                        throw new AuthException(409,'ریز مستندات پیش‌نویس موجود نیست.','PAYROLL_ESTIMATE_SNAPSHOT_MISSING');
                    $oldDetails=json_decode($saved['details_json'],true,512,JSON_THROW_ON_ERROR);
                    $oldMembers=[];$newMembers=[];
                    foreach($oldDetails as $service)foreach($service['members']??[] as $member){
                        $key=$service['serviceId'].':'.$member['id'];
                        if(isset($oldMembers[$key]))throw new AuthException(409,'ریز مستندات تکراری است.','PAYROLL_ESTIMATE_STALE');
                        $oldMembers[$key]=[(int)$member['earnedGross'],(int)$member['activeDays'],(int)$member['serviceDays'],(int)$member['periodDiscount'],$member['feeSource']];
                    }
                    foreach($calculated['service_details'] as $service)foreach($service['members']??[] as $member){
                        $key=$service['serviceId'].':'.$member['id'];
                        $newMembers[$key]=[(int)$member['referenceEarnedGross'],(int)$member['activeDays'],(int)$member['serviceDays'],(int)$member['periodDiscount'],$member['feeSource']];
                    }
                    ksort($oldMembers);ksort($newMembers);
                    if($oldMembers!==$newMembers)throw new AuthException(409,'ریز تخصیص سند با مبنای مصوب سازگار نیست.','PAYROLL_ESTIMATE_STALE');
                    $change['basisCorrection']=true;
                    $change['beforeDetails']=$oldDetails;
                    $change['afterDetails']=$calculated['service_details'];
                    $change['evidenceReference']=$calculated['gross_evidence_reference'];
                }elseif($roundingCorrection){
                    // The old gross and membership were previously approved;
                    // only the batch allocation of its deductions can change.
                    $report=$p->prepare('SELECT source_mode,details_json FROM payroll_report_detail_snapshots WHERE document_id=? AND driver_id=?');
                    $report->execute([$id,$driverId]);$saved=$report->fetch(PDO::FETCH_ASSOC);
                    if(!$saved||$saved['source_mode']!=='assignment_estimate')
                        throw new AuthException(409,'ریز مستندات پیش‌نویس موجود نیست.','PAYROLL_ESTIMATE_SNAPSHOT_MISSING');
                    $oldDetails=json_decode($saved['details_json'],true,512,JSON_THROW_ON_ERROR);
                    $compare=static function(array $services):array{
                        $result=[];
                        foreach($services as $service)foreach($service['members']??[] as $member){
                            $key=$service['serviceId'].':'.$member['id'];
                            if(isset($result[$key]))throw new AuthException(409,'ریز مستندات تکراری است.','PAYROLL_ESTIMATE_STALE');
                            $result[$key]=[(int)$member['earnedGross'],(int)($member['referenceEarnedGross']??-1),
                                (int)$member['activeDays'],(int)$member['serviceDays'],(int)$member['periodDiscount'],$member['feeSource']];
                        }
                        ksort($result);return $result;
                    };
                    if($compare($oldDetails)!==$compare($calculated['service_details']))
                        throw new AuthException(409,'تخصیص مصوب تغییر کرده است.','PAYROLL_ESTIMATE_STALE');
                    $change['roundingCorrection']=true;$change['beforeDetails']=$oldDetails;
                    $change['afterDetails']=$calculated['service_details'];
                }
                $corrections[]=$change;
            }
            $currentServices=[];
            foreach($calculated['service_details']??[] as $service){
                $serviceKey=$driverId.':'.(int)$service['serviceId'];
                $currentServices[$serviceKey]=true;
                $snapshot=$storedServices[$serviceKey]??null;
                if($snapshot===null)
                    throw new AuthException(409,'سرویس جدید یا تخصیص تغییریافته در برآورد مشاهده شد.','PAYROLL_ESTIMATE_STALE');
                if((string)$snapshot['fee_source']!==(string)$service['feeSource']||(int)$snapshot['student_count']!==(int)$service['studentCount'])
                    throw new AuthException(409,'منبع تعرفه یا تعداد دانش‌آموزان تغییر کرده است؛ بازبینی دستی لازم است.','PAYROLL_ESTIMATE_STALE');
                foreach(['monthly_gross'=>'monthlyGross','service_days'=>'days','earned_gross'=>'earnedGross'] as $stored=>$now){
                    $value=$basisCorrection&&$now==='earnedGross'?$service['referenceEarnedGross']:$service[$now];
                    if(abs((float)$snapshot[$stored]-(float)$value)>0.01)
                        throw new AuthException(409,'نرخ یا روزهای خدمت با پیش‌نویس تأییدنشده مغایرت دارد.','PAYROLL_ESTIMATE_STALE');
                }
            }
            $checked+=$currentServices;
        }
        if(count($checked)!==count($storedServices))
            throw new AuthException(409,'تخصیص سرویس در سند برآوردی تغییر کرده است.','PAYROLL_ESTIMATE_STALE');
        return $corrections;
    }

    /** Read-only preview and explicit, stale-safe application. Only the erroneous zero
     * deduction snapshot is replaced, not work, rates, payments or contracts. */
    private static function correctDraftDeductions(PDO $p,int $uid,int $aid,int $id,array $body):array
    {
        $q=$p->prepare('SELECT document_no,date_from,date_to,status,total_amount FROM payroll_documents WHERE agency_id=? AND id=? FOR UPDATE');
        $q->execute([$aid,$id]);$doc=$q->fetch(PDO::FETCH_ASSOC);
        if(!$doc||$doc['status']!=='draft'||!str_starts_with($doc['document_no'],'EST-'))
            throw new AuthException(409,'فقط پیش‌نویس برآوردی قابل اصلاح خودکار است.','PAYROLL_CORRECTION_REVIEW_REQUIRED');
        $changes=self::verifyEstimatedDraft($p,$uid,$aid,$id,$doc['date_from'],$doc['date_to'],true);
        $version=hash('sha256',json_encode([$aid,$id,$doc,$changes],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $delta=0;foreach($changes as $change)$delta+=$change['after']['salary']-$change['before']['salary'];
        $result=['changes'=>$changes,'version'=>$version,'oldTotal'=>(int)$doc['total_amount'],'newTotal'=>(int)$doc['total_amount']+$delta];
        if(($body['deductionCorrection']??null)==='preview')return $result;
        if(($body['deductionCorrection']??null)!=='apply'||($body['confirmed']??false)!==true||
            !is_string($body['version']??null)||!hash_equals($version,$body['version']))
            throw new AuthException(409,'پیش‌نمایش اصلاح حقوق معتبر نیست؛ مجدداً بررسی کنید.','PAYROLL_CORRECTION_STALE');
        if(!$changes)return $result+['updated'=>0];
        self::requirePolicySnapshotSchema($p);
        $update=$p->prepare('UPDATE payroll_document_lines SET earned=?,salary=?,supervision_deduction=?,coordination_deduction=?,overhead_deduction=?,insurance_deduction=?,total_deductions=?,net_earned=?,deductible_gross=?,exempt_gross=?,policy_version=? WHERE document_id=? AND driver_id=?');
        $updateService=$p->prepare('UPDATE payroll_service_day_snapshots SET earned_gross=? WHERE document_id=? AND driver_id=? AND service_id=?');
        $updateReport=$p->prepare('UPDATE payroll_report_detail_snapshots SET details_json=? WHERE document_id=? AND driver_id=?');
        foreach($changes as $change){
            $a=$change['after'];
            $update->execute([$a['earned'],$a['salary'],$a['supervision_deduction'],$a['coordination_deduction'],
                $a['overhead_deduction'],$a['insurance_deduction'],$a['total_deductions'],
                $a['net_earned'],$a['deductible_gross'],$a['exempt_gross'],$a['policy_version'],$id,$change['driverId']]);
            if(!empty($change['basisCorrection'])||!empty($change['roundingCorrection'])){
                foreach($change['afterDetails'] as $service)
                    $updateService->execute([$service['earnedGross'],$id,$change['driverId'],$service['serviceId']]);
                $updateReport->execute([json_encode($change['afterDetails'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$id,$change['driverId']]);
            }
        }
        $p->prepare('UPDATE payroll_documents SET total_amount=(SELECT COALESCE(SUM(l.salary),0) FROM payroll_document_lines l WHERE l.document_id=?) WHERE id=? AND agency_id=? AND status=\'draft\'')->execute([$id,$id,$aid]);
        $p->prepare('INSERT INTO financial_dependency_change_audit(agency_id,entity_type,entity_id,actor_id,reason,changes_snapshot,affected_count) VALUES(?,?,?,?,?,?,?)')
            ->execute([$aid,'payroll_documents',$id,$uid,'اصلاح کسورات پیش‌نویس بر اساس مبنای تعرفه و تنظیمات شرکت',json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),count($changes)]);
        OperationsService::audit($uid,$aid,'correct_payroll_deductions','payroll_documents',$id);
        return $result+['updated'=>count($changes)];
    }

    /**
     * Authorize an independently documented period gross for selected drivers
     * and correct the draft in the SAME transaction. A taxi share, a parent
     * fare, and an approved gross are different amounts. Never reverse a net
     * share or assume a parent's tariff is an approved driver gross.
     *
     * Preview rehearses the actual engine under a savepoint and leaves no
     * authorized rows behind. Apply repeats the rehearsal under the agency
     * lock; its receipt binds the exact decisions and the correction output.
     */
    private static function authorizeDraftGross(PDO $p,int $uid,int $aid,int $id,array $body):array
    {
        $mode=$body['grossAuthorization']??null;
        $decisions=$body['decisions']??null;
        if(!in_array($mode,['preview','apply'],true)||!is_array($decisions)||!array_is_list($decisions)
            ||count($decisions)<1||count($decisions)>200)
            throw new AuthException(422,'مبنای ناخالص مستند رانندگان را وارد کنید.','INVALID_GROSS_AUTHORIZATION');
        $q=$p->prepare('SELECT document_no,date_from,date_to,status FROM payroll_documents WHERE agency_id=? AND id=? FOR UPDATE');
        $q->execute([$aid,$id]);$doc=$q->fetch(PDO::FETCH_ASSOC);
        if(!$doc||$doc['status']!=='draft'||!str_starts_with($doc['document_no'],'EST-'))
            throw new AuthException(409,'فقط پیش‌نویس برآوردی قابل اصلاح است.','PAYROLL_CORRECTION_REVIEW_REQUIRED');
        self::requirePolicySnapshotSchema($p);
        $existing=PayrollAuthorizedBasis::load($p,$aid,$doc['date_from'],$doc['date_to']);
        $q=$p->prepare("SELECT l.earned,l.policy_version,r.source_mode,r.details_json
            FROM payroll_document_lines l JOIN payroll_report_detail_snapshots r
            ON r.document_id=l.document_id AND r.driver_id=l.driver_id
            WHERE l.document_id=? AND l.driver_id=? FOR UPDATE");
        $normalized=[];
        foreach($decisions as $decision){
            if(!is_array($decision)||!is_int($decision['driverId']??null)||$decision['driverId']<1
                ||!is_string($decision['evidenceReference']??null)
                ||mb_strlen(trim($decision['evidenceReference']))<10||mb_strlen(trim($decision['evidenceReference']))>160
                ||!is_array($decision['members']??null)||!array_is_list($decision['members']))
                throw new AuthException(422,'شناسه راننده و مرجع مستقل ناخالص الزامی است.','INVALID_GROSS_AUTHORIZATION');
            $driver=$decision['driverId'];
            if(isset($normalized[$driver])||isset($existing[$driver]))
                throw new AuthException(409,'مبنای مصوب قبلی قابل بازنویسی نیست.','GROSS_AUTHORIZATION_ALREADY_EXISTS');
            $q->execute([$id,$driver]);$line=$q->fetch(PDO::FETCH_ASSOC);
            if(!$line||$line['source_mode']!=='assignment_estimate'||$line['policy_version']===PayrollAuthorizedBasis::VERSION)
                throw new AuthException(409,'ریز پیش‌نویس راننده قابل استناد نیست.','PAYROLL_ESTIMATE_SNAPSHOT_MISSING');
            $provided=[];
            foreach($decision['members'] as $m){
                if(!is_array($m)||!is_int($m['serviceId']??null)||$m['serviceId']<1
                    ||!is_int($m['studentId']??null)||$m['studentId']<1
                    ||!is_int($m['gross']??null)||$m['gross']<0||$m['gross']>999999999999)
                    throw new AuthException(422,'ناخالص ریالی هر دانش‌آموز و سرویس الزامی است.','INVALID_GROSS_AUTHORIZATION');
                $key=$m['serviceId'].':'.$m['studentId'];
                if(isset($provided[$key]))throw new AuthException(422,'عضو تکراری است.','INVALID_GROSS_AUTHORIZATION');
                $provided[$key]=$m['gross'];
            }
            $members=[];$reference=0;
            $services=json_decode($line['details_json'],true,512,JSON_THROW_ON_ERROR);
            foreach($services as $service){
                if(count($service['members']??[])!==(int)$service['studentCount'])
                    throw new AuthException(409,'ریز اعضای سند کامل نیست.','PAYROLL_ESTIMATE_SNAPSHOT_MISSING');
                foreach($service['members']??[] as $m){
                    $serviceId=(int)$service['serviceId'];$studentId=(int)$m['id'];$key=$serviceId.':'.$studentId;
                    if(!isset($provided[$key]))
                        throw new AuthException(422,'مبنای ناخالص تمام اعضای راننده لازم است.','INVALID_GROSS_AUTHORIZATION');
                    foreach(['earnedGross','activeDays','serviceDays','periodDiscount'] as $k)
                        if(!is_int($m[$k]??null)||$m[$k]<0)
                            throw new AuthException(409,'ریز مالی پیش‌نویس نامعتبر است.','PAYROLL_ESTIMATE_SNAPSHOT_MISSING');
                    $members[]=['serviceId'=>$serviceId,'studentId'=>$studentId,'referenceEarned'=>$m['earnedGross'],
                        'activeDays'=>$m['activeDays'],'serviceDays'=>$m['serviceDays'],'periodDiscount'=>$m['periodDiscount'],
                        'feeSource'=>ServicePricing::source($m['feeSource']??''),'gross'=>$provided[$key]];
                    $reference+=$m['earnedGross'];unset($provided[$key]);
                }
            }
            if(!$members||$provided||$reference!==(int)$line['earned'])
                throw new AuthException(409,'اعضای مستند با مبلغ و ریز سند مطابقت ندارند.','PAYROLL_ESTIMATE_STALE');
            usort($members,static fn($a,$b)=>[$a['serviceId'],$a['studentId']]<=>[$b['serviceId'],$b['studentId']]);
            $normalized[$driver]=['driverId'=>$driver,'referenceShare'=>$reference,'members'=>$members,
                'reference'=>trim($decision['evidenceReference'])];
        }
        ksort($normalized,SORT_NUMERIC);
        $p->exec('SAVEPOINT payroll_gross_authorization');
        try{
            $insert=$p->prepare('INSERT INTO payroll_authorized_gross
                (agency_id,period_from,period_to,driver_id,reference_share,members_json,evidence_reference)
                VALUES(?,?,?,?,?,?,?)');
            foreach($normalized as $row){
                $insert->execute([$aid,$doc['date_from'],$doc['date_to'],$row['driverId'],$row['referenceShare'],
                    json_encode($row['members'],JSON_THROW_ON_ERROR),
                    'draft'.$id.':verified_gross:'.$row['reference']]);
            }
            $preview=self::correctDraftDeductions($p,$uid,$aid,$id,['deductionCorrection'=>'preview']);
            $changed=array_column($preview['changes'],null,'driverId');
            foreach($normalized as $driver=>$row)
                if(empty($changed[$driver]['basisCorrection']))
                    throw new AuthException(409,'مبنای مصوب در موتور حقوق اعمال نشد.','PAYROLL_ESTIMATE_STALE');
            $version=hash('sha256',json_encode([$aid,$id,$uid,$doc,$normalized,$preview],JSON_THROW_ON_ERROR));
            $result=['decisions'=>array_values($normalized),'correction'=>$preview,'version'=>$version];
            if($mode==='preview'){
                $p->exec('ROLLBACK TO SAVEPOINT payroll_gross_authorization');
                $p->exec('RELEASE SAVEPOINT payroll_gross_authorization');
                return $result;
            }
            if(($body['confirmed']??false)!==true||!is_string($body['version']??null)||!hash_equals($version,$body['version']))
                throw new AuthException(409,'پیش‌نمایش مبنای ناخالص تغییر کرده است.','PAYROLL_CORRECTION_STALE');
            $applied=self::correctDraftDeductions($p,$uid,$aid,$id,[
                'deductionCorrection'=>'apply','confirmed'=>true,'version'=>$preview['version']]);
            OperationsService::audit($uid,$aid,'authorize_documented_payroll_gross','payroll_documents',$id);
            $p->exec('RELEASE SAVEPOINT payroll_gross_authorization');
            return $result+['updated'=>$applied['updated']];
        }catch(\Throwable $e){
            $p->exec('ROLLBACK TO SAVEPOINT payroll_gross_authorization');
            $p->exec('RELEASE SAVEPOINT payroll_gross_authorization');
            throw $e;
        }
    }

    /** Recalculate an estimate in place. Keep document identity, prior
     * evidence and payment history; no delete/recreate or approval side effect. */
    /** Read-only internal simulation using the same rebuild workflow and
     * the reviewed proposed start, without mutating assignment or document. */
    public static function previewActualStartDraft(int $uid,int $aid,int $id,int $service,int $student,int $driver,string $start,?int $closedPeriodId=null):array
    {
        Authorization::requirePermission($uid,'finance.manage');Authorization::requireAgencyAccess($uid,$aid);
        return OperationsService::transaction(static function(PDO $p)use($uid,$aid,$id,$service,$student,$driver,$start,$closedPeriodId){
            $p->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);
            return self::rebuildDraft($p,$uid,$aid,$id,['rebuild'=>'preview'],[$service,$student,$driver,$start,$closedPeriodId]);
        });
    }

    private static function rebuildDraft(PDO $p,int $uid,int $aid,int $id,array $body,?array $actualStart=null):array
    {
        $mode=$body['rebuild']??null;
        if(!in_array($mode,['preview','apply'],true))
            throw new AuthException(422,'عملیات بازسازی نامعتبر است.','INVALID_PAYROLL_REBUILD');
        $q=$p->prepare('SELECT * FROM payroll_documents WHERE id=? AND agency_id=? FOR UPDATE');
        $q->execute([$id,$aid]);$doc=$q->fetch(PDO::FETCH_ASSOC);
        if(!$doc||$doc['status']!=='draft'||!str_starts_with($doc['document_no'],'EST-')
            ||FinalizedPayrollDistanceAdjustment::forDocument($p,$aid,$id))
            throw new AuthException(409,'فقط پیش‌نویس برآوردی بدون تعدیل قطعی بازسازی می‌شود.','PAYROLL_CORRECTION_REVIEW_REQUIRED');
        self::requirePolicySnapshotSchema($p);
        if(!self::reportSchemaReady($p))
            throw new AuthException(503,'ساختار ریز گزارش حقوق لازم است.','PAYROLL_REPORT_SCHEMA_REQUIRED');
        $read=static function(string $table,string $order)use($p,$id):array{
            $q=$p->prepare("SELECT * FROM $table WHERE document_id=? ORDER BY $order FOR UPDATE");
            $q->execute([$id]);return $q->fetchAll(PDO::FETCH_ASSOC);
        };
        $old=$read('payroll_document_lines','driver_id');
        $services=$read('payroll_service_day_snapshots','driver_id,service_id');
        $reports=$read('payroll_report_detail_snapshots','driver_id');
        if(!$old||count($reports)!==count($old)||!$services)
            throw new AuthException(409,'ریز سند قبلی برای بازسازی کافی نیست.','PAYROLL_ESTIMATE_SNAPSHOT_MISSING');
        $days=[];$drivers=[];
        foreach($services as $s){
            $key=(int)$s['service_id'];$n=(int)$s['service_days'];
            if(isset($days[$key])&&$days[$key]!==$n)
                throw new AuthException(409,'روزهای دستی سرویس ناسازگار است.','PAYROLL_ESTIMATE_STALE');
            $days[$key]=$n;
        }
        foreach($old as $line){
            if($line['net_earned']===null||(float)$line['salary']!==(float)$line['net_earned'])
                throw new AuthException(409,'حقوق دستی سند باید قبل از بازسازی تعیین تکلیف شود.','PAYROLL_CORRECTION_REVIEW_REQUIRED');
            $drivers[(int)$line['driver_id']]=$line;
        }
        foreach($reports as $report)if($report['source_mode']!=='assignment_estimate')
            throw new AuthException(409,'بازسازی سند مختلط به بررسی دستی نیاز دارد.','PAYROLL_CORRECTION_REVIEW_REQUIRED');
        $filter=['from'=>$doc['date_from'],'to'=>$doc['date_to'],
            'calculationMode'=>'assignment_estimate','serviceDays'=>$days];
        if($actualStart!==null&&$mode!=='preview')throw new \LogicException('Draft override is preview-only');
        $current=$actualStart===null?OperationsService::payroll($uid,$aid,$filter,true):
            OperationsService::previewPayrollForActualStart($uid,$aid,$filter,...$actualStart);
        $rows=array_column($current['items'],null,'id');
        // Keep the selected drivers and include newly entitled drivers only
        // by explicit request; zero-entitlement absent rows are not invented.
        $newDrivers=[];
        foreach($rows as $did=>$row)if(!isset($drivers[$did])&&
            ((int)$row['earned']!==0||(int)$row['paid']!==0)){
            $newDrivers[]=['driverId'=>(int)$did,'driverName'=>trim($row['first_name'].' '.$row['last_name']),
                'earned'=>(int)$row['earned'],'net'=>(int)$row['net_earned'],'paid'=>(int)$row['paid']];
        }
        $includeNew=($body['includeNewDrivers']??false)===true;
        $ids=array_keys($drivers);
        if($includeNew)foreach($newDrivers as $n)$ids[]=$n['driverId'];
        sort($ids,SORT_NUMERIC);
        if(count($ids)>200)throw new AuthException(422,'حداکثر ۲۰۰ راننده در سند مجاز است.','VALIDATION_ERROR');
        $changes=[];$chosen=[];$newTotal=0;
        $keys=['earned','agreed','paid','advance_paid','net_earned','supervision_deduction','coordination_deduction',
            'overhead_deduction','insurance_deduction','total_deductions','deductible_gross','exempt_gross'];
        foreach($ids as $did){
            $row=$rows[$did]??null;$before=$drivers[$did]??null;
            if(!$row||!empty($row['recorded_basis_review_required'])
                ||($before!==null&&((float)$before['paid']!==(float)$row['paid']||
                    (float)($before['advance_paid']??0)!==(float)($row['advance_paid']??0))))
                throw new AuthException(409,'راننده یا پرداخت قبلی با محاسبه جدید سازگار نیست؛ ابتدا تطبیق کنید.','PAYROLL_ESTIMATE_STALE');
            $after=[];foreach($keys as $key)$after[$key]=self::salaryRials($row[$key]);
            $after['salary']=$after['net_earned'];$after['policy_version']=$row['deduction_origin'];
            $chosen[$did]=['amounts'=>$after,'services'=>$row['service_details']??[]];
            $newTotal+=$after['salary'];
            $changes[]=['driverId'=>$did,'driverName'=>trim($row['first_name'].' '.$row['last_name']),
                'beforeGross'=>$before===null?0:(int)$before['earned'],'afterGross'=>$after['earned'],
                'beforeDeductions'=>$before===null?0:(int)$before['total_deductions'],'afterDeductions'=>$after['total_deductions'],
                'beforeSalary'=>$before===null?0:(int)$before['salary'],'afterSalary'=>$after['salary'],
                'paid'=>$after['paid'],'beforeAdvance'=>$before===null?0:(int)($before['advance_paid']??0),
                'afterAdvance'=>$after['advance_paid'],'newDriver'=>$before===null];
        }
        $version=hash('sha256',json_encode([$aid,$uid,$doc,$old,$services,$reports,$chosen,$newDrivers,$includeNew],JSON_THROW_ON_ERROR));
        $result=['version'=>$version,'oldTotal'=>(int)$doc['total_amount'],'newTotal'=>$newTotal,
            'changes'=>$changes,'newDrivers'=>$newDrivers,'includeNewDrivers'=>$includeNew];
        if($mode==='preview')return $result;
        if(($body['confirmed']??false)!==true||!is_string($body['version']??null)||!hash_equals($version,$body['version']))
            throw new AuthException(409,'پیش‌نمایش بازسازی تغییر کرده است.','PAYROLL_CORRECTION_STALE');
        if($newDrivers&&!$includeNew)
            throw new AuthException(409,'رانندگان جدید دارای حقوق یا پرداخت را در پیش‌نمایش تعیین تکلیف کنید.','PAYROLL_REBUILD_NEW_DRIVERS_REQUIRED');
        // Preserve the complete prior snapshot in immutable audit before replacement.
        $p->prepare('INSERT INTO financial_dependency_change_audit(agency_id,entity_type,entity_id,actor_id,reason,changes_snapshot,affected_count) VALUES(?,?,?,?,?,?,?)')
            ->execute([$aid,'payroll_documents',$id,$uid,'بازسازی پیش‌نویس حقوق با موتور جاری',
                json_encode(['before'=>['document'=>$doc,'lines'=>$old,'services'=>$services,'reports'=>$reports],
                    'after'=>$result],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),count($chosen)]);
        foreach(['payroll_report_detail_snapshots','payroll_service_day_snapshots','payroll_document_lines'] as $table)
            $p->prepare("DELETE FROM $table WHERE document_id=?")->execute([$id]);
        self::requireAdvanceSnapshotSchema($p);
        $line=$p->prepare('INSERT INTO payroll_document_lines(document_id,driver_id,earned,agreed,paid,advance_paid,salary,
            supervision_deduction,coordination_deduction,overhead_deduction,insurance_deduction,total_deductions,
            net_earned,deductible_gross,exempt_gross,policy_version) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $saveService=$p->prepare('INSERT INTO payroll_service_day_snapshots(document_id,driver_id,service_id,
            service_title,fee_source,student_count,monthly_gross,service_days,earned_gross) VALUES(?,?,?,?,?,?,?,?,?)');
        $saveReport=$p->prepare('INSERT INTO payroll_report_detail_snapshots(document_id,driver_id,source_mode,details_json) VALUES(?,?,?,?)');
        foreach($chosen as $did=>$item){
            $a=$item['amounts'];
            $line->execute([$id,$did,$a['earned'],$a['agreed'],$a['paid'],$a['advance_paid'],$a['salary'],$a['supervision_deduction'],
                $a['coordination_deduction'],$a['overhead_deduction'],$a['insurance_deduction'],$a['total_deductions'],
                $a['net_earned'],$a['deductible_gross'],$a['exempt_gross'],$a['policy_version']]);
            foreach($item['services'] as $s)$saveService->execute([$id,$did,$s['serviceId'],$s['title'],
                $s['feeSource'],$s['studentCount'],$s['monthlyGross'],$s['days'],$s['earnedGross']]);
            $saveReport->execute([$id,$did,'assignment_estimate',json_encode($item['services'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        }
        $p->prepare('UPDATE payroll_documents SET total_amount=? WHERE id=? AND agency_id=? AND status=\'draft\'')
            ->execute([$newTotal,$id,$aid]);
        OperationsService::audit($uid,$aid,'rebuild_payroll_draft','payroll_documents',$id);
        return $result+['updated'=>count($chosen),'documentId'=>$id];
    }

    public static function approve(int $uid,int $aid,int $id,array $body=[]): array
    {
        Authorization::requirePermission($uid,'finance.manage');Authorization::requireAgencyAccess($uid,$aid);
        return OperationsService::transaction(function(PDO $p)use($uid,$aid,$id,$body){
            $agency=$p->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $agency->execute([$aid]);
            $q=$p->prepare('SELECT status,document_no,date_from,date_to FROM payroll_documents WHERE id=:id AND agency_id=:a FOR UPDATE');
            $q->execute(['id'=>$id,'a'=>$aid]);
            $doc=$q->fetch(PDO::FETCH_ASSOC);
            if(!$doc)throw new AuthException(404,'سند حقوق پیدا نشد.','NOT_FOUND');
            if($doc['status']!=='draft')throw new AuthException(409,'سند قبلاً تأیید شده است.','ALREADY_REVIEWED');
            if(str_starts_with((string)$doc['document_no'],'EST-')){
                if(($body['confirmEstimate']??false)!==true)
                    throw new AuthException(422,'تأیید حقوق برآوردی نیازمند تأیید بررسی دستی است.','ESTIMATE_APPROVAL_CONFIRMATION_REQUIRED');
                self::verifyEstimatedDraft($p,$uid,$aid,$id,(string)$doc['date_from'],(string)$doc['date_to']);
            }else{
                $current=OperationsService::payroll($uid,$aid,['from'=>$doc['date_from'],'to'=>$doc['date_to'],'calculationMode'=>'recorded']);
                $rows=array_column($current['items'],null,'id');
                $q=$p->prepare('SELECT l.* FROM payroll_document_lines l JOIN payroll_documents d ON d.id=l.document_id AND d.agency_id=? WHERE l.document_id=?');
                $q->execute([$aid,$id]);
                foreach($q->fetchAll(PDO::FETCH_ASSOC) as $line){
                    $row=$rows[(int)$line['driver_id']]??null;
                    if(!$row||!empty($row['recorded_basis_review_required']))
                      throw new AuthException(409,'کارکرد ثبت‌شده نیازمند تعیین مبنای مبلغ است.','DRIVER_WORK_BASIS_REQUIRED');
                    if(($line['policy_version']??null)!==null
                        &&(string)$line['policy_version']!==(string)($row['deduction_origin']??''))
                        throw new AuthException(409,'نسخه سیاست محاسبه حقوق در سند تغییر کرده است.','PAYROLL_POLICY_VERSION_STALE');
                    foreach(['earned','paid','supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','total_deductions'] as $field)
                      if($line[$field]===null||abs((float)$line[$field]-(float)$row[$field])>0.01)
                        throw new AuthException(409,'محاسبات سند کارکرد تغییر کرده است؛ پیش‌نویس را بازبینی و مجدداً ایجاد کنید.','PAYROLL_ESTIMATE_STALE');
                }
            }
            $p->prepare("UPDATE payroll_documents SET status='approved' WHERE id=:id AND agency_id=:a")
              ->execute(['id'=>$id,'a'=>$aid]);
            ApprovedPayrollDeductionPolicy::capture($p,$aid,$id,$uid);
            OperationsService::audit($uid,$aid,'approve_payroll','payroll_documents',$id);
            return ['status'=>'approved'];
        });
    }

    public static function update(int $uid,int $aid,int $id,array $body): array
    {
        Authorization::requirePermission($uid,'finance.manage');Authorization::requireAgencyAccess($uid,$aid);
        return OperationsService::transaction(function(PDO $p)use($uid,$aid,$id,$body){
            $agency=$p->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');$agency->execute([$aid]);$agency->fetchColumn();
            $q=$p->prepare('SELECT status FROM payroll_documents WHERE id=:id AND agency_id=:a FOR UPDATE');$q->execute(['id'=>$id,'a'=>$aid]);$status=$q->fetchColumn();if($status===false)throw new AuthException(404,'سند پیدا نشد.','NOT_FOUND');if($status!=='draft')throw new AuthException(409,'سند تأییدشده قابل تغییر نیست.','PAYROLL_LOCKED');
            if(isset($body['rebuild']))return self::rebuildDraft($p,$uid,$aid,$id,$body);
            if(isset($body['grossAuthorization']))return self::authorizeDraftGross($p,$uid,$aid,$id,$body);
            if(isset($body['deductionCorrection']))return self::correctDraftDeductions($p,$uid,$aid,$id,$body);
            $q=$p->prepare('SELECT driver_id FROM payroll_document_lines WHERE document_id=?');$q->execute([$id]);$drivers=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));$lines=$body['lines']??null;if(!is_array($lines)||count($lines)!==count($drivers))throw new AuthException(422,'همه ردیف‌های سند را ارسال کنید.','VALIDATION_ERROR');
            $seen=[];$total=0;$q=$p->prepare('UPDATE payroll_document_lines SET salary=:v WHERE document_id=:doc AND driver_id=:driver');
            foreach($lines as $line){if(!is_array($line))throw new AuthException(422,'ردیف حقوق نامعتبر است.','VALIDATION_ERROR');$driver=(int)($line['driverId']??0);$value=$line['amount']??null;if(!in_array($driver,$drivers,true)||isset($seen[$driver]))throw new AuthException(422,'ردیف حقوق نامعتبر است.','VALIDATION_ERROR');$seen[$driver]=true;$value=self::salaryRials($value);$basis=$p->prepare('SELECT policy_version,net_earned FROM payroll_document_lines WHERE document_id=? AND driver_id=?');$basis->execute([$id,$driver]);$stored=$basis->fetch(PDO::FETCH_ASSOC);if(($stored['policy_version']??null)===PayrollAuthorizedBasis::VERSION&&$value!==(int)$stored['net_earned'])throw new AuthException(409,'حقوق مبتنی بر مبنای مصوب قابل تغییر دستی نیست.','AUTHORIZED_PAYROLL_SALARY_MISMATCH');$total+=$value;$q->execute(['v'=>$value,'doc'=>$id,'driver'=>$driver]);}
            $p->prepare('UPDATE payroll_documents SET total_amount=:v WHERE id=:id AND agency_id=:a')->execute(['v'=>$total,'id'=>$id,'a'=>$aid]);OperationsService::audit($uid,$aid,'update_payroll','payroll_documents',$id);return ['total'=>$total];
        });
    }

    public static function validIban(string $iban): bool
    {
        $iban=strtoupper(str_replace(' ','',$iban));if(!preg_match('/^IR\d{24}$/',$iban))return false;$digits=substr($iban,4).'1827'.substr($iban,2,2);$mod=0;foreach(str_split($digits) as $digit)$mod=($mod*10+(int)$digit)%97;return $mod===1;
    }

    public static function bankCsv(int $uid,int $aid,int $id): never
    {
        $doc=self::get($uid,$aid,$id);if($doc['status']!=='approved')throw new AuthException(422,'ابتدا سند حقوق را تأیید کنید.','PAYROLL_NOT_APPROVED');
        foreach($doc['lines'] as $line)if((float)$line['salary']>0&&(!self::validIban((string)$line['iban'])||floor((float)$line['salary'])!==(float)$line['salary']))throw new AuthException(422,'تمام ردیف‌های دارای مبلغ باید شبای معتبر و حقوق صحیح ریالی داشته باشند.','INVALID_BANK_DETAILS');
        header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="payroll-'.$id.'.csv"');header('Cache-Control: no-store');$f=fopen('php://output','wb');fwrite($f,"\xEF\xBB\xBF");fputcsv($f,['نام','نام خانوادگی','شماره شبا','مبلغ ریال'],',','"','');foreach($doc['lines'] as $line)if((float)$line['salary']>0){$safe=fn($s)=>preg_match('/^[=+@-]/',(string)$s)?"'".$s:$s;fputcsv($f,[$safe($line['first_name']),$safe($line['last_name']),strtoupper(str_replace(' ','',(string)$line['iban'])),$line['salary']],',','"','');}fclose($f);exit;
    }
}
