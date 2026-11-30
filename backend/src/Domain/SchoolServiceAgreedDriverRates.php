<?php
declare(strict_types=1);

namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/**
 * Effective-dated agreed driver remuneration. It changes only per-student
 * DRIVER gross (not parent tuition) and never updates a finalized payroll.
 * Older rates stay immutable. Settlement corrections are separate, reviewable
 * supplementary records linked to the paid document.
 */
final class SchoolServiceAgreedDriverRates
{
    public static function schemaReady(PDO $pdo):bool
    {
        try {$pdo->query('SELECT id FROM school_service_agreed_driver_rate_periods LIMIT 0');return true;}
        catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)===1146)return false;
            throw $e;
        }
    }

    private static function authorize(int $actor,int $agency,bool $manage):PDO
    {
        Authorization::requireAgencyAccess($actor,$agency);
        Authorization::requirePermission($actor,$manage?'finance.manage':'finance.view');
        if($manage)Authorization::requirePermission($actor,'services.manage');
        return Connection::get();
    }

    private static function requireSchema(PDO $pdo):void
    {
        if(!self::schemaReady($pdo))
            throw new AuthException(503,'میگریشن ۰۱۹۶ نرخ توافقی تاریخ‌دار راننده لازم است.','SERVICE_AGREED_RATE_SCHEMA_REQUIRED');
    }

    private static function input(array $data):array
    {
        $service=filter_var($data['serviceId']??null,FILTER_VALIDATE_INT);
        $from=$data['effectiveFrom']??null;
        $reason=$data['reason']??null;
        $raw=$data['rates']??null;
        if(!$service||!is_string($from)||!OperationsService::validDate($from)||$from<'2020-01-01'||
           !is_string($reason)||mb_strlen(trim($reason))<10||mb_strlen(trim($reason))>500||
           !is_array($raw)||!array_is_list($raw)||count($raw)<1||count($raw)>1000)
            throw new AuthException(422,'سرویس، تاریخ مؤثر، مستند و نرخ توافقی هر دانش‌آموز الزامی است.','SERVICE_AGREED_RATE_INVALID');
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if($from>$today)
            throw new AuthException(422,'نرخ توافقی آینده نباید زودتر از موعد به کارکرد جاری اعمال شود.','SERVICE_AGREED_RATE_FUTURE');
        $rates=[];$seen=[];
        foreach($raw as $item){
            if(!is_array($item))
                throw new AuthException(422,'ردیف توافق راننده نامعتبر است.','SERVICE_AGREED_RATE_INVALID');
            $sid=filter_var($item['studentId']??null,FILTER_VALIDATE_INT);
            $number=$item['newMonthlyIrr']??null;
            $value=(is_int($number)||is_string($number)&&preg_match('/^[0-9]+$/D',$number))
                ?filter_var($number,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000000000]])
                :false;
            if(!$sid||$value===false||isset($seen[$sid]))
                throw new AuthException(422,'شناسه یا مبلغ ناخالص جدید تکراری یا نامعتبر است.','SERVICE_AGREED_RATE_INVALID');
            $seen[$sid]=true;$rates[]=['studentId'=>(int)$sid,'newMonthlyIrr'=>(int)$value];
        }
        usort($rates,static fn($a,$b)=>$a['studentId']<=>$b['studentId']);
        $request=$data['requestKey']??null;
        if($request!==null&&(!is_string($request)||!preg_match('/^[a-f0-9]{64}$/D',$request)))
            throw new AuthException(422,'شناسه یکتای درخواست معتبر نیست.','INVALID_REQUEST_KEY');
        return ['serviceId'=>(int)$service,'effectiveFrom'=>$from,
            'reason'=>trim($reason),'rates'=>$rates,'requestKey'=>$request];
    }

    private static function snapshot(PDO $pdo,int $agency,array $b,bool $lock):array
    {
        self::requireSchema($pdo);
        $suffix=$lock?' FOR UPDATE':'';
        $query=$pdo->prepare("SELECT s.id,s.driver_id,s.fee_source,s.is_active,s.status
             FROM services s WHERE s.agency_id=? AND s.id=?".$suffix);
        $query->execute([$agency,$b['serviceId']]);$service=$query->fetch(PDO::FETCH_ASSOC);
        if(!$service||(int)$service['is_active']!==1||$service['status']!=='active'||
            !(int)$service['driver_id'])
            throw new AuthException(409,'سرویس و راننده فعلی باید فعال باشند.','SERVICE_AGREED_RATE_SERVICE_NOT_ACTIVE');
        $driver=(int)$service['driver_id'];
        $query=$pdo->prepare('SELECT id,is_active,status FROM drivers
             WHERE agency_id=? AND id=?'.$suffix);
        $query->execute([$agency,$driver]);$person=$query->fetch(PDO::FETCH_ASSOC);
        if(!$person||(int)$person['is_active']!==1||$person['status']!=='active')
            throw new AuthException(409,'راننده سرویس فعال نیست.','SERVICE_AGREED_RATE_DRIVER_NOT_ACTIVE');
        $member=$pdo->prepare('SELECT st.id,st.driver_base_monthly,st.monthly_fee,
            st.fee_source,st.academic_year,st.grade,st.is_active
            FROM service_students ss JOIN students st ON st.id=ss.student_id
            WHERE ss.service_id=? AND st.agency_id=? AND st.id=?'.$suffix);
        $dates=$pdo->prepare('SELECT effective_from
            FROM service_assignment_effective_dates
            WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL
            ORDER BY effective_from DESC,id DESC LIMIT 1'.$suffix);
        $prior=$pdo->prepare('SELECT id,effective_from,new_monthly_irr
            FROM school_service_agreed_driver_rate_periods
            WHERE agency_id=? AND service_id=? AND student_id=?
            ORDER BY effective_from DESC,id DESC LIMIT 1'.$suffix);
        $vehicleRates=$pdo->prepare("SELECT rp.effective_date,rp.new_monthly_irr
            FROM vehicle_class_rate_periods rp
            JOIN vehicle_class_changes ch ON ch.id=rp.change_id AND ch.agency_id=rp.agency_id
            WHERE rp.agency_id=? AND rp.subject_type='driver_pay' AND rp.service_id=?
              AND rp.subject_id=? AND ch.update_driver_pay=1
            ORDER BY rp.effective_date DESC,rp.id DESC LIMIT 1".$suffix);
        $rows=[];foreach($b['rates'] as $entry){
            $sid=$entry['studentId'];$member->execute([$b['serviceId'],$agency,$sid]);
            $student=$member->fetch(PDO::FETCH_ASSOC);
            if(!$student||(int)$student['is_active']!==1)
                throw new AuthException(409,'دانش‌آموز منتخب دیگر عضو فعال سرویس نیست.','SERVICE_AGREED_RATE_STUDENT_NOT_ACTIVE');
            if($student['driver_base_monthly']===null||
                !is_numeric($student['driver_base_monthly'])||
                (int)$student['driver_base_monthly']<=0)
                throw new AuthException(409,'مبنای قبلی حقوق راننده باید پیش از تغییر به صورت مستند ثبت شده باشد.','SERVICE_AGREED_RATE_OLD_RATE_REQUIRED');
            $old=(int)$student['driver_base_monthly'];$new=$entry['newMonthlyIrr'];
            if($old===$new)
                throw new AuthException(409,'نرخ جدید باید با نرخ جاری تفاوت داشته باشد.','SERVICE_AGREED_RATE_UNCHANGED');
            $dates->execute([$agency,$b['serviceId'],$sid]);$actual=$dates->fetchColumn();
            if($actual===false||(string)$actual>$b['effectiveFrom'])
                throw new AuthException(409,'تاریخ واقعی خدمت این دانش‌آموز قابل اثبات نیست.','SERVICE_AGREED_RATE_DATE_UNVERIFIED');
            $prior->execute([$agency,$b['serviceId'],$sid]);$earlier=$prior->fetch(PDO::FETCH_ASSOC);
            if($earlier&&(
                $earlier['effective_from']>=$b['effectiveFrom']||
                (int)$earlier['new_monthly_irr']!==$old))
                throw new AuthException(409,'نرخ توافقی جدید با سابقه مصوب قبلی هم‌پوشانی دارد.','SERVICE_AGREED_RATE_PERIOD_OVERLAP');
            $vehicleRates->execute([$agency,$b['serviceId'],$sid]);
            $vehiclePeriod=$vehicleRates->fetch(PDO::FETCH_ASSOC);
            if($vehiclePeriod&&(
                $vehiclePeriod['effective_date']>=$b['effectiveFrom']||
                (!$earlier&&(int)$vehiclePeriod['new_monthly_irr']!==$old)||
                ($earlier&&$vehiclePeriod['effective_date']>$earlier['effective_from']&&
                  (int)$vehiclePeriod['new_monthly_irr']!==$old)))
                throw new AuthException(409,'نرخ خودرو و نرخ توافقی قبلی باید قبل از اصلاح تاریخ با هم تطبیق داده شوند.','SERVICE_AGREED_RATE_VEHICLE_RATE_CONFLICT');
            $rows[]=['studentId'=>$sid,'oldMonthlyIrr'=>$old,'newMonthlyIrr'=>$new,
                'currentServiceStart'=>(string)$actual,'parentMonthlyIrr'=>(int)$student['monthly_fee'],
                'feeSource'=>(string)$student['fee_source'],
                'monthlyGrossDeltaIrr'=>$new-$old];
        }
        $contracts=$pdo->prepare("SELECT id,party_type,party_id,start_date,end_date,status
           FROM contracts WHERE agency_id=? AND party_type='driver' AND party_id=?
             AND status<>'cancelled' AND start_date<=?
             AND (end_date IS NULL OR end_date>=?) ORDER BY id".$suffix);
        $contracts->execute([$agency,$driver,$b['effectiveFrom'],$b['effectiveFrom']]);
        $driverContracts=$contracts->fetchAll(PDO::FETCH_ASSOC);
        if(count($driverContracts)>1)
            throw new AuthException(409,'چند قرارداد معتبر راننده در تاریخ انتخابی وجود دارد؛ ابتدا تطبیق مالی لازم است.','SERVICE_AGREED_RATE_AMBIGUOUS_CONTRACT');
        $settled=$pdo->prepare("SELECT DISTINCT p.id,p.document_no,p.date_from,p.date_to,p.status
             FROM payroll_documents p
             JOIN payroll_service_day_snapshots ds ON ds.document_id=p.id
             JOIN payroll_document_lines l ON l.document_id=p.id AND l.driver_id=?
             WHERE p.agency_id=? AND ds.service_id=? AND p.date_to>=?
               AND p.status NOT IN('draft','cancelled')
             ORDER BY p.id".$suffix);
        $settled->execute([$driver,$agency,$b['serviceId'],$b['effectiveFrom']]);
        $documents=$settled->fetchAll(PDO::FETCH_ASSOC);
        $projectedCorrections=[];
        foreach($documents as $doc){
            $start=max($b['effectiveFrom'],(string)$doc['date_from']);
            $last=(string)$doc['date_to'];
            if($start>$last)continue;
            $calendarDays=(new \DateTimeImmutable((string)$doc['date_from']))->
                diff(new \DateTimeImmutable($last))->days+1;
            $affectedDays=(new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($last))->days+1;
            foreach($rows as $item){
                $delta=(int)round($item['monthlyGrossDeltaIrr']*$affectedDays/$calendarDays);
                $projectedCorrections[]=['payrollDocumentId'=>(int)$doc['id'],
                    'payrollNumber'=>$doc['document_no'],
                    'studentId'=>$item['studentId'],'estimatedGrossCorrectionIrr'=>$delta,
                    'status'=>'pending_independent_financial_approval'];
            }
        }
        return ['service'=>$service,'driverId'=>$driver,'rows'=>$rows,
            'driverContract'=>$driverContracts[0]??null,
            'settledDocuments'=>$documents,'settledCorrections'=>$projectedCorrections,
            'studentCount'=>count($rows),
            'monthlyGrossDeltaIrr'=>array_sum(array_column($rows,'monthlyGrossDeltaIrr'))];
    }

    private static function fingerprint(int $agency,array $request,array $snapshot):string
    {
        unset($request['requestKey']);
        return hash('sha256',json_encode([$agency,$request,$snapshot],
            JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    public static function preview(int $actor,int $agency,array $input):array
    {
        $pdo=self::authorize($actor,$agency,true);
        $b=self::input($input);$snapshot=self::snapshot($pdo,$agency,$b,false);
        return ['serviceId'=>$b['serviceId'],'driverId'=>$snapshot['driverId'],
            'effectiveFrom'=>$b['effectiveFrom'],'studentChanges'=>$snapshot['rows'],
            'totalMonthlyDriverGrossDeltaIrr'=>$snapshot['monthlyGrossDeltaIrr'],
            'driverContractId'=>$snapshot['driverContract']['id']??null,
            'settledDocumentCorrections'=>$snapshot['settledCorrections'],
            'parentFeesChanged'=>false,'originalPayrollDocumentsModified'=>false,
            'financialReviewRequired'=>count($snapshot['settledCorrections'])>0,
            'previewFingerprint'=>self::fingerprint($agency,$b,$snapshot)];
    }

    public static function apply(int $actor,int $agency,array $input):array
    {
        self::authorize($actor,$agency,true);$b=self::input($input);
        if(!$b['requestKey']||($input['confirmed']??false)!==true||
           !is_string($input['previewFingerprint']??null)||
           !preg_match('/^[a-f0-9]{64}$/D',$input['previewFingerprint']))
            throw new AuthException(422,'تأیید آگاهانه، کلید یکتا و پیش‌نمایش معتبر لازم است.','SERVICE_AGREED_RATE_CONFIRMATION_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($actor,$agency,$b,$input):array{
            self::requireSchema($pdo);
            $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $q->execute([$agency]);$q->fetchColumn();
            $existing=$pdo->prepare('SELECT id,service_id,effective_from,evidence,snapshot_json
                FROM school_service_agreed_driver_rate_changes WHERE agency_id=? AND request_key=? FOR UPDATE');
            $existing->execute([$agency,$b['requestKey']]);$previous=$existing->fetch(PDO::FETCH_ASSOC);
            if($previous){
                $frozen=json_decode((string)$previous['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
                $original=$frozen['request']??[];
                if((int)$previous['service_id']!==$b['serviceId']||
                  $previous['effective_from']!==$b['effectiveFrom']||
                  $previous['evidence']!==$b['reason']||
                  ($original['rates']??[])!==$b['rates'])
                    throw new AuthException(409,'کلید یکتا متعلق به توافق نرخ دیگری است.','SERVICE_AGREED_RATE_IDEMPOTENCY_CONFLICT');
                return ['id'=>(int)$previous['id'],'status'=>'applied','alreadyApplied'=>true];
            }
            $snapshot=self::snapshot($pdo,$agency,$b,true);
            if(!hash_equals(self::fingerprint($agency,$b,$snapshot),$input['previewFingerprint']))
                throw new AuthException(409,'مبنای توافق حقوق یا دانش‌آموزان پس از پیش‌نمایش تغییر کرده است.','SERVICE_AGREED_RATE_STALE_PREVIEW');
            $q=$pdo->prepare('INSERT INTO school_service_agreed_driver_rate_changes
                (agency_id,service_id,driver_id,effective_from,evidence,snapshot_json,
                 request_key,recorded_by) VALUES(?,?,?,?,?,?,?,?)');
            $q->execute([$agency,$b['serviceId'],$snapshot['driverId'],$b['effectiveFrom'],
                $b['reason'],json_encode(['request'=>$b,'snapshot'=>$snapshot],
                    JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$b['requestKey'],$actor]);
            $event=(int)$pdo->lastInsertId();
            $insert=$pdo->prepare('INSERT INTO school_service_agreed_driver_rate_periods
                (agency_id,change_id,service_id,student_id,driver_id,effective_from,
                 old_monthly_irr,new_monthly_irr) VALUES(?,?,?,?,?,?,?,?)');
            $changeCache=$pdo->prepare('UPDATE students SET driver_base_monthly=?
                WHERE agency_id=? AND id=? AND driver_base_monthly=?');
            foreach($snapshot['rows'] as $item){
                $insert->execute([$agency,$event,$b['serviceId'],$item['studentId'],
                    $snapshot['driverId'],$b['effectiveFrom'],
                    $item['oldMonthlyIrr'],$item['newMonthlyIrr']]);
                $changeCache->execute([$item['newMonthlyIrr'],$agency,
                    $item['studentId'],$item['oldMonthlyIrr']]);
                if($changeCache->rowCount()!==1)
                    throw new AuthException(409,'نرخ جاری راننده هم‌زمان تغییر کرده است.','SERVICE_AGREED_RATE_CONCURRENT_CHANGE');
            }
            if($snapshot['driverContract']){
                $q=$pdo->prepare('INSERT INTO school_service_agreed_driver_contract_addenda
                    (agency_id,change_id,contract_id,effective_from,
                     original_contract_snapshot,issued_by) VALUES(?,?,?,?,?,?)');
                $q->execute([$agency,$event,(int)$snapshot['driverContract']['id'],
                    $b['effectiveFrom'],
                    json_encode($snapshot['driverContract'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                    $actor]);
            }
            $insertCorrection=$pdo->prepare('INSERT INTO school_service_agreed_payroll_corrections
                (agency_id,change_id,student_id,payroll_document_id,effective_from,estimated_delta_irr)
                 VALUES(?,?,?,?,?,?)');
            foreach($snapshot['settledCorrections'] as $candidate)
                $insertCorrection->execute([$agency,$event,$candidate['studentId'],
                    $candidate['payrollDocumentId'],$b['effectiveFrom'],
                    $candidate['estimatedGrossCorrectionIrr']]);
            $net=ServiceFinancialBasis::payableOfService($pdo,$agency,$b['serviceId'])['net_earned'];
            $pdo->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')
                ->execute([$net,$b['serviceId'],$agency]);
            OperationsService::audit($actor,$agency,'school_service_agreed_driver_rate_change',
                'school_service_agreed_driver_rate_changes',$event);
            return ['id'=>$event,'status'=>'applied','alreadyApplied'=>false,
                'affectedStudents'=>$snapshot['studentCount'],
                'monthlyGrossDeltaIrr'=>$snapshot['monthlyGrossDeltaIrr'],
                'settledCorrectionsPending'=>count($snapshot['settledCorrections']),
                'driverContractAddendum'=>(bool)$snapshot['driverContract']];
        });
    }

    /** Format historical rates exactly like signed vehicle class rates. */
    public static function rateHistory(PDO $pdo,int $agency):array
    {
        if(!self::schemaReady($pdo))return [];
        $q=$pdo->prepare('SELECT rp.student_id AS subject_id,rp.service_id,
             (-CAST(rp.id AS SIGNED)) AS id,rp.effective_from AS effective_date,
             rp.old_monthly_irr,rp.new_monthly_irr,rp.driver_id AS rate_driver_id
             FROM school_service_agreed_driver_rate_periods rp
             WHERE rp.agency_id=? ORDER BY rp.student_id,rp.service_id,rp.effective_from,rp.id');
        $q->execute([$agency]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function history(int $actor,int $agency,int $service=0):array
    {
        $pdo=self::authorize($actor,$agency,false);self::requireSchema($pdo);
        $sql='SELECT id,service_id,driver_id,effective_from,evidence,snapshot_json,recorded_at
              FROM school_service_agreed_driver_rate_changes WHERE agency_id=?';
        $args=[$agency];if($service>0){$sql.=' AND service_id=?';$args[]=$service;}
        $q=$pdo->prepare($sql.' ORDER BY effective_from DESC,id DESC LIMIT 200');
        $q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$row){
            $detail=json_decode((string)$row['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
            $row['studentChanges']=$detail['snapshot']['rows']??[];
            unset($row['snapshot_json']);
        }unset($row);return $rows;
    }

    public static function corrections(int $actor,int $agency,int $service=0):array
    {
        $pdo=self::authorize($actor,$agency,false);self::requireSchema($pdo);
        $sql='SELECT c.id,c.change_id,e.service_id,c.student_id,c.payroll_document_id,
            c.estimated_delta_irr,c.approved_delta_irr,c.status,c.reason,c.created_at,c.reviewed_at
            FROM school_service_agreed_payroll_corrections c
            JOIN school_service_agreed_driver_rate_changes e ON e.id=c.change_id
              AND e.agency_id=c.agency_id WHERE c.agency_id=?';
        $args=[$agency];
        if($service>0){$sql.=' AND e.service_id=?';$args[]=$service;}
        $q=$pdo->prepare($sql.' ORDER BY c.id DESC LIMIT 200');
        $q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function reviewCorrection(int $actor,int $agency,int $correctionId,array $body):array
    {
        self::authorize($actor,$agency,true);
        $decision=$body['decision']??null;
        $reason=$body['reason']??null;$signed=$body['approvedDeltaIrr']??null;
        if(!in_array($decision,['approved','rejected'],true)||
            !is_string($reason)||mb_strlen(trim($reason))<10||mb_strlen(trim($reason))>500)
            throw new AuthException(422,'تصمیم و مستند اصلاحیه حقوق معتبر نیستند.','SERVICE_AGREED_RATE_REVIEW_INVALID');
        if($decision==='approved'&&
            !(is_int($signed)&&abs($signed)<=1000000000000))
            throw new AuthException(422,'مبلغ خالص اصلاحیه تأییدشده باید ریالی و دقیق باشد.','SERVICE_AGREED_RATE_APPROVED_AMOUNT_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($actor,$agency,$correctionId,$decision,$reason,$signed):array{
            self::requireSchema($pdo);
            $lock=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $lock->execute([$agency]);$lock->fetchColumn();
            $q=$pdo->prepare('SELECT * FROM school_service_agreed_payroll_corrections
                WHERE agency_id=? AND id=? FOR UPDATE');
            $q->execute([$agency,$correctionId]);$case=$q->fetch(PDO::FETCH_ASSOC);
            if(!$case)throw new AuthException(404,'اصلاحیه حقوق یافت نشد.','NOT_FOUND');
            if($case['status']!=='pending_review')
                throw new AuthException(409,'اصلاحیه حقوق قبلاً تعیین تکلیف شده است.','SERVICE_AGREED_RATE_CORRECTION_REVIEWED');
            $q=$pdo->prepare('UPDATE school_service_agreed_payroll_corrections SET
                status=?,reason=?,approved_delta_irr=?,reviewed_by=?,reviewed_at=NOW()
                WHERE agency_id=? AND id=? AND status=\'pending_review\'');
            $q->execute([$decision,trim($reason),
                $decision==='approved'?$signed:null,$actor,$agency,$correctionId]);
            if($decision==='approved'){
                $pdo->prepare('INSERT INTO school_service_agreed_payroll_supplemental_docs
                   (agency_id,correction_id,original_document_id,signed_delta_irr,issued_by)
                   VALUES(?,?,?,?,?)')
                   ->execute([$agency,$correctionId,(int)$case['payroll_document_id'],$signed,$actor]);
            }
            OperationsService::audit($actor,$agency,'school_service_agreed_payroll_correction_review',
                'school_service_agreed_payroll_corrections',$correctionId);
            return ['id'=>$correctionId,'status'=>$decision,
                'originalPayrollDocumentId'=>(int)$case['payroll_document_id'],
                'approvedDeltaIrr'=>$decision==='approved'?$signed:null];
        });
    }
}
