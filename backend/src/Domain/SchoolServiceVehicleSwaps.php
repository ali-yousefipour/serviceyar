<?php
declare(strict_types=1);

namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/**
 * An actual vehicle change never rewrites the current service driver,
 * historical identity periods, or finalized financial documents. If the
 * tariff class changes, the audited class-rate workflow is mandatory.
 */
final class SchoolServiceVehicleSwaps
{
    private static function authorize(int $actor,int $agency):PDO
    {
        Authorization::requireAgencyAccess($actor,$agency);
        Authorization::requirePermission($actor,'drivers.manage');
        Authorization::requirePermission($actor,'services.manage');
        return Connection::get();
    }

    private static function input(array $body):array
    {
        $driver=filter_var($body['driverId']??null,FILTER_VALIDATE_INT);
        $vehicle=filter_var($body['newVehicleId']??null,FILTER_VALIDATE_INT);
        $from=$body['effectiveFrom']??null;
        $reason=$body['reason']??null;
        $policy=$body['financialPolicy']??'unchanged';
        if(!$driver||!$vehicle||!is_string($from)||
            !OperationsService::validDate($from)||$from<'2020-01-01'||
            !is_string($reason)||mb_strlen(trim($reason))<10||
            mb_strlen(trim($reason))>500||
            !in_array($policy,['unchanged','reprice','preserve'],true))
            throw new AuthException(422,'راننده، خودروی جایگزین، تاریخ مؤثر، سیاست تعرفه و دلیل مستند معتبر لازم است.','SERVICE_VEHICLE_SWAP_INVALID');
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if($from>$today)
            throw new AuthException(422,'برای تاریخ آینده خودرو را نمی‌توان زودتر از موعد جابه‌جا کرد.','SERVICE_VEHICLE_SWAP_FUTURE');
        $request=$body['requestKey']??null;
        if($request!==null&&(!is_string($request)||!preg_match('/^[0-9a-f]{64}$/D',$request)))
            throw new AuthException(422,'شناسه یکتای درخواست معتبر نیست.','INVALID_REQUEST_KEY');
        return ['driverId'=>$driver,'newVehicleId'=>$vehicle,'effectiveFrom'=>$from,
            'reason'=>trim($reason),'financialPolicy'=>$policy,'requestKey'=>$request];
    }

    private static function schema(PDO $pdo):void
    {
        try {
            $pdo->query('SELECT id FROM school_service_vehicle_swaps LIMIT 0');
            $pdo->query('SELECT vehicle_change_id FROM school_service_identity_periods LIMIT 0');
        } catch(\PDOException $e) {
            if(in_array((int)($e->errorInfo[1]??0),[1146,1054],true))
                throw new AuthException(503,'میگریشن ۰۱۹۵ تاریخچه تغییر خودرو لازم است.','SERVICE_VEHICLE_SWAP_SCHEMA_REQUIRED');
            throw $e;
        }
    }

    private static function snapshot(PDO $pdo,int $agency,array $b,bool $lock):array
    {
        self::schema($pdo);
        $suffix=$lock?' FOR UPDATE':'';
        $query=$pdo->prepare('SELECT d.id,d.first_name,d.last_name,d.vehicle_id,
            d.status,d.is_active FROM drivers d WHERE d.agency_id=? AND d.id=?'.$suffix);
        $query->execute([$agency,$b['driverId']]);$driver=$query->fetch(PDO::FETCH_ASSOC);
        if(!$driver||(int)$driver['is_active']!==1||$driver['status']!=='active')
            throw new AuthException(409,'راننده فعال و قابل تخصیص پیدا نشد.','SERVICE_VEHICLE_DRIVER_NOT_ACTIVE');
        $oldVehicle=(int)($driver['vehicle_id']??0);
        if($oldVehicle<1||$oldVehicle===$b['newVehicleId'])
            throw new AuthException(409,'خودروی جدید باید متفاوت از خودروی فعلی راننده باشد.','SERVICE_VEHICLE_NOT_CHANGED');
        $query=$pdo->prepare('SELECT id,plate,model,capacity,tariff_vehicle_class,is_active
            FROM vehicles WHERE agency_id=? AND id=?'.$suffix);
        $query->execute([$agency,$oldVehicle]);$old=$query->fetch(PDO::FETCH_ASSOC);
        $query->execute([$agency,$b['newVehicleId']]);$new=$query->fetch(PDO::FETCH_ASSOC);
        if(!$old||!$new||(int)$new['is_active']!==1)
            throw new AuthException(409,'خودروی قبلی یا خودروی جایگزین فعال یافت نشد.','SERVICE_VEHICLE_INVALID_CAR');
        $oldClass=(int)$old['tariff_vehicle_class'];$newClass=(int)$new['tariff_vehicle_class'];
        if(!in_array($oldClass,[1,2,3],true)||!in_array($newClass,[1,2,3],true))
            throw new AuthException(409,'کلاس تعرفه هر دو خودرو باید پیش از تغییر تعیین شود.','SERVICE_VEHICLE_CLASS_REQUIRED');
        $owners=$pdo->prepare('SELECT id FROM drivers
          WHERE agency_id=? AND id<>? AND vehicle_id=? AND is_active=1 LIMIT 1'.$suffix);
        $owners->execute([$agency,$b['driverId'],$b['newVehicleId']]);
        if($owners->fetchColumn())
            throw new AuthException(409,'خودروی جایگزین به راننده فعال دیگری تعلق دارد.','SERVICE_VEHICLE_ALREADY_OWNED');
        $services=$pdo->prepare("SELECT sv.id,sv.title,sv.capacity,sv.fee_source,
            (SELECT COUNT(*) FROM service_students ss WHERE ss.service_id=sv.id) AS reserved
            FROM services sv WHERE sv.agency_id=? AND sv.driver_id=?
              AND sv.is_active=1 AND sv.status='active' ORDER BY sv.id".$suffix);
        $services->execute([$agency,$b['driverId']]);$linked=$services->fetchAll(PDO::FETCH_ASSOC);
        foreach($linked as $service){
            if((int)$service['reserved']>(int)$new['capacity'])
                throw new AuthException(409,'ظرفیت خودروی جدید برای تمام دانش‌آموزان سرویس کافی نیست.','SERVICE_VEHICLE_CAPACITY_EXCEEDED');
        }
        $getStudents=$pdo->prepare('SELECT st.id,st.school_id,st.academic_year,st.grade,
            st.fee_source,st.tariff_distance_km,st.tariff_vehicle_class,
            st.monthly_fee,st.driver_base_monthly,st.is_active,sv.fee_source AS service_fee_source
            FROM service_students ss JOIN students st ON st.id=ss.student_id
              JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=st.agency_id
            WHERE ss.service_id=? AND st.agency_id=? ORDER BY st.id'.$suffix);
        $period=$pdo->prepare('SELECT effective_from FROM service_assignment_effective_dates
             WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL
             ORDER BY effective_from DESC,id DESC LIMIT 1'.$suffix);
        $identity=$pdo->prepare('SELECT id,driver_id,vehicle_id,effective_from,service_state
             FROM school_service_identity_periods WHERE agency_id=? AND service_id=?
               AND student_id=? AND effective_to IS NULL ORDER BY id'.$suffix);
        $members=[];$priceImpact=[];
        foreach($linked as $service){
            $getStudents->execute([$service['id'],$agency]);
            foreach($getStudents->fetchAll(PDO::FETCH_ASSOC) as $student){
                $period->execute([$agency,$service['id'],$student['id']]);
                $actualStart=$period->fetchColumn();
                if($actualStart===false)continue; // suspended/closed, no currently served day
                $identity->execute([$agency,$service['id'],$student['id']]);
                $identityRows=$identity->fetchAll(PDO::FETCH_ASSOC);
                if(count($identityRows)!==1 ||
                   (int)$identityRows[0]['driver_id']!==$b['driverId'] ||
                   (int)$identityRows[0]['vehicle_id']!==$oldVehicle ||
                   $identityRows[0]['service_state']!=='active')
                    throw new AuthException(409,'هویت فعلی راننده و خودرو برای یک دانش‌آموز معتبر نیست.','SERVICE_VEHICLE_IDENTITY_RECONCILIATION_REQUIRED');
                $open=$identityRows[0];
                if($b['effectiveFrom']<=(string)$open['effective_from']||
                   $b['effectiveFrom']<=(string)$actualStart)
                    throw new AuthException(409,'تاریخ تعویض خودرو باید پس از شروع دوره فعلی خدمت باشد.','SERVICE_VEHICLE_EARLY_EFFECTIVE_DATE');
                if($newClass!==$oldClass && !is_numeric($student['monthly_fee']))
                    throw new AuthException(409,'نرخ فعلی والدین برای اصلاح کلاس خودرو معتبر نیست.','SERVICE_VEHICLE_RATE_REQUIRED');
                $source=ServicePricing::source($service['fee_source']??'taxi');
                if($newClass!==$oldClass&&$source==='taxi'&&$b['financialPolicy']!=='reprice')
                    throw new AuthException(409,'تغییر کلاس تاکسی بدون اصلاح تاریخ‌دار تعرفه مجاز نیست.','SERVICE_VEHICLE_REPRICE_REQUIRED');
                $oldParent=(int)$student['monthly_fee'];
                $oldDriver=(int)($student['driver_base_monthly']??0);
                $newParent=$oldParent;$newDriver=$oldDriver;
                if($oldClass!==$newClass&&$b['financialPolicy']==='reprice'&&$source==='taxi'){
                    $candidate=$student;
                    $candidate['tariff_vehicle_class']=$newClass;
                    $newRate=ServicePricing::quote($pdo,$agency,$candidate,$source);
                    $newParent=(int)$newRate['monthlyFee'];
                    $newDriver=(int)$newRate['driverBaseMonthly'];
                }
                $members[]=['serviceId'=>(int)$service['id'],'studentId'=>(int)$student['id'],
                    'oldIdentityId'=>(int)$open['id'],'oldIdentityStart'=>(string)$open['effective_from'],
                    'actualServiceStart'=>(string)$actualStart,'pricingSource'=>$source,
                    'oldMonthlyParentIrr'=>$oldParent,'newMonthlyParentIrr'=>$newParent,
                    'oldMonthlyDriverIrr'=>$oldDriver,'newMonthlyDriverIrr'=>$newDriver];
                $priceImpact[]=['serviceId'=>(int)$service['id'],'studentId'=>(int)$student['id'],
                    'parentMonthlyDeltaIrr'=>$newParent-$oldParent,
                    'driverMonthlyDeltaIrr'=>$newDriver-$oldDriver,
                    'effectiveFrom'=>$b['effectiveFrom']];
            }
        }
        if($oldClass===$newClass&&$b['financialPolicy']!=='unchanged')
            throw new AuthException(422,'وقتی کلاس دو خودرو یکسان است، سیاست تعرفه باید بدون تغییر باشد.','SERVICE_VEHICLE_POLICY_UNCHANGED_REQUIRED');
        if($oldClass!==$newClass&&$b['financialPolicy']==='unchanged')
            throw new AuthException(422,'تغییر کلاس خودرو نیاز به تصمیم صریح درباره تعرفه دارد.','SERVICE_VEHICLE_POLICY_REQUIRED');
        if($oldClass!==$newClass&&$b['financialPolicy']==='preserve'){
            foreach($members as $member)
                if($member['pricingSource']==='taxi')
                    throw new AuthException(409,'تعرفه تاکسی را نمی‌توان بدون اصلاح رسمی کلاس تغییر داد.','SERVICE_VEHICLE_REPRICE_REQUIRED');
        }
        return ['driver'=>$driver,'oldVehicle'=>$old,'newVehicle'=>$new,
            'oldClass'=>$oldClass,'newClass'=>$newClass,
            'services'=>$linked,'members'=>$members,
            'feeImpact'=>$priceImpact,'memberCount'=>count($members),
            'affectedServiceCount'=>count($linked),'mustReprice'=>$oldClass!==$newClass];
    }

    private static function digest(int $agency,array $b,array $snapshot):string
    {
        unset($b['requestKey']);
        return hash('sha256',json_encode([$agency,$b,$snapshot],
            JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));
    }

    public static function preview(int $actor,int $agency,array $input):array
    {
        $pdo=self::authorize($actor,$agency);
        $b=self::input($input);
        if($b['financialPolicy']!=='unchanged')
            Authorization::requirePermission($actor,'finance.manage');
        $snapshot=self::snapshot($pdo,$agency,$b,false);
        $before=(new \DateTimeImmutable($b['effectiveFrom']))->modify('-1 day')->format('Y-m-d');
        return ['operation'=>'vehicle_swap','driverId'=>$b['driverId'],
            'oldVehicleId'=>(int)$snapshot['oldVehicle']['id'],
            'newVehicleId'=>(int)$snapshot['newVehicle']['id'],
            'oldVehicleClass'=>$snapshot['oldClass'],
            'newVehicleClass'=>$snapshot['newClass'],'lastOldServiceDate'=>$before,
            'firstNewServiceDate'=>$b['effectiveFrom'],
            'financialPolicy'=>$b['financialPolicy'],'affectedServices'=>$snapshot['affectedServiceCount'],
            'affectedStudents'=>$snapshot['memberCount'],
            'studentFinancialImpacts'=>$snapshot['feeImpact'],
            'noSignedDocumentMutation'=>true,'noDuplicatedDriverServiceDays'=>true,
            'previewFingerprint'=>self::digest($agency,$b,$snapshot)];
    }

    public static function apply(int $actor,int $agency,array $input):array
    {
        $pdo=self::authorize($actor,$agency);
        $b=self::input($input);
        if($b['financialPolicy']!=='unchanged')
            Authorization::requirePermission($actor,'finance.manage');
        if(!$b['requestKey']||($input['confirmed']??false)!==true||
           !is_string($input['previewFingerprint']??null)||
           !preg_match('/^[a-f0-9]{64}$/D',$input['previewFingerprint']))
            throw new AuthException(422,'پیش‌نمایش، تأیید آگاهانه و کلید یکتا الزامی هستند.','SERVICE_VEHICLE_CONFIRMATION_REQUIRED');
        return OperationsService::transaction(static function(PDO $pdo)use($actor,$agency,$b,$input):array{
            $lock=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $lock->execute([$agency]);$lock->fetchColumn();
            self::schema($pdo);
            $previous=$pdo->prepare('SELECT id,driver_id,old_vehicle_id,new_vehicle_id,
                first_new_service_date,financial_policy,evidence
                FROM school_service_vehicle_swaps WHERE agency_id=? AND request_key=? FOR UPDATE');
            $previous->execute([$agency,$b['requestKey']]);$past=$previous->fetch(PDO::FETCH_ASSOC);
            if($past){
                if((int)$past['driver_id']!==$b['driverId']||
                  (int)$past['new_vehicle_id']!==$b['newVehicleId']||
                  $past['first_new_service_date']!==$b['effectiveFrom']||
                  $past['financial_policy']!==$b['financialPolicy']||
                  $past['evidence']!==$b['reason'])
                    throw new AuthException(409,'کلید یکتا قبلاً برای تغییر خودروی متفاوت استفاده شده است.','SERVICE_VEHICLE_IDEMPOTENCY_CONFLICT');
                return ['id'=>(int)$past['id'],'alreadyApplied'=>true,'status'=>'applied'];
            }
            $snapshot=self::snapshot($pdo,$agency,$b,true);
            $digest=self::digest($agency,$b,$snapshot);
            if(!hash_equals($digest,(string)$input['previewFingerprint']))
                throw new AuthException(409,'راننده، خودرو یا مبنای مالی پس از پیش‌نمایش تغییر کرده است.','SERVICE_VEHICLE_STALE_PREVIEW');
            $first=$b['effectiveFrom'];
            $last=(new \DateTimeImmutable($first))->modify('-1 day')->format('Y-m-d');
            $classChange=null;$oldVehicle=(int)$snapshot['oldVehicle']['id'];
            $newVehicle=$b['newVehicleId'];
            if($snapshot['oldClass']!==$snapshot['newClass']){
                $shouldReprice=$b['financialPolicy']==='reprice';
                $classChange=VehicleClassChangeWorkflow::apply($actor,$agency,$newVehicle,[
                    'driverId'=>$b['driverId'],
                    'tariffVehicleClass'=>(string)$snapshot['newClass'],
                    'updateContract'=>$shouldReprice,
                    'contractEffectiveDate'=>$first,
                    'updateStudentDebt'=>$shouldReprice,
                    'studentDebtEffectiveDate'=>$first,
                    'updateDriverPay'=>$shouldReprice,
                    'driverPayEffectiveDate'=>$first,
                ]);
                if(!$shouldReprice){
                    // Agreed fares remain agreed. Still freeze the new class
                    // in historical rate records without creating a charge.
                    $insert=$pdo->prepare('INSERT INTO vehicle_class_rate_periods
                      (agency_id,change_id,subject_type,subject_id,service_id,effective_date,
                       old_class,new_class,old_monthly_irr,new_monthly_irr,
                       fee_source,calculation_snapshot,applied_at)
                      VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NOW())');
                    foreach($snapshot['members'] as $member){
                        foreach(['student_debt','driver_pay'] as $subject){
                            $base=$subject==='student_debt'?(int)$member['oldMonthlyParentIrr']:
                                (int)$member['oldMonthlyDriverIrr'];
                            $insert->execute([$agency,(int)$classChange['changeId'],$subject,
                                $member['studentId'],$member['serviceId'],$first,
                                $snapshot['oldClass'],$snapshot['newClass'],$base,$base,'agreed',
                                json_encode(['reason'=>$b['reason'],'changeType'=>'vehicle_swap_agreed_no_rate_change'],
                                    JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
                        }
                        $pdo->prepare('UPDATE students SET tariff_vehicle_class=? WHERE id=? AND agency_id=?')
                            ->execute([$snapshot['newClass'],$member['studentId'],$agency]);
                    }
                }
            }else{
                $pdo->prepare('UPDATE drivers SET vehicle_id=? WHERE id=? AND agency_id=? AND vehicle_id=?')
                    ->execute([$newVehicle,$b['driverId'],$agency,$oldVehicle]);
                $pdo->prepare("UPDATE services SET capacity=? WHERE agency_id=? AND driver_id=?
                     AND is_active=1 AND status='active'")
                    ->execute([(int)$snapshot['newVehicle']['capacity'],$agency,$b['driverId']]);
            }
            $q=$pdo->prepare('INSERT INTO school_service_vehicle_swaps
                 (agency_id,driver_id,old_vehicle_id,new_vehicle_id,last_old_service_date,
                  first_new_service_date,old_vehicle_class,new_vehicle_class,financial_policy,
                  external_class_change_id,evidence,impact_json,request_key,recorded_by)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$agency,$b['driverId'],$oldVehicle,$newVehicle,$last,$first,
                $snapshot['oldClass'],$snapshot['newClass'],$b['financialPolicy'],
                $classChange['changeId']??null,$b['reason'],
                json_encode(['request'=>$b,'snapshot'=>$snapshot],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                $b['requestKey'],$actor]);
            $changeId=(int)$pdo->lastInsertId();
            $close=$pdo->prepare("UPDATE school_service_identity_periods
                 SET effective_to=? WHERE id=? AND agency_id=? AND driver_id=?
                   AND vehicle_id=? AND effective_to IS NULL");
            $start=$pdo->prepare('INSERT INTO school_service_identity_periods
                (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,
                 service_state,change_event_id,driver_change_id,vehicle_change_id,recorded_by)
                VALUES(?,?,?,?,?,?,NULL,\'active\',NULL,NULL,?,?)');
            foreach($snapshot['members'] as $member){
                $close->execute([$last,$member['oldIdentityId'],$agency,$b['driverId'],$oldVehicle]);
                if($close->rowCount()!==1)
                    throw new AuthException(409,'دوره هویت راننده/خودرو هم‌زمان تغییر کرده است.','SERVICE_VEHICLE_IDENTITY_STALE');
                $start->execute([$agency,$member['serviceId'],$member['studentId'],
                    $b['driverId'],$newVehicle,$first,$changeId,$actor]);
            }
            OperationsService::audit($actor,$agency,'school_service_vehicle_swap',
                'school_service_vehicle_swaps',$changeId);
            return ['id'=>$changeId,'status'=>'applied','alreadyApplied'=>false,
                'driverId'=>$b['driverId'],'oldVehicleId'=>$oldVehicle,
                'newVehicleId'=>$newVehicle,'affectedStudents'=>$snapshot['memberCount'],
                'classChangeId'=>$classChange['changeId']??null];
        });
    }

    public static function history(int $actor,int $agency,int $driverId=0):array
    {
        $pdo=self::authorize($actor,$agency);self::schema($pdo);
        $sql='SELECT id,driver_id,old_vehicle_id,new_vehicle_id,
          last_old_service_date,first_new_service_date,old_vehicle_class,new_vehicle_class,
          financial_policy,external_class_change_id,evidence,created_at
          FROM school_service_vehicle_swaps WHERE agency_id=?';
        $params=[$agency];
        if($driverId>0){$sql.=' AND driver_id=?';$params[]=$driverId;}
        $q=$pdo->prepare($sql.' ORDER BY first_new_service_date DESC,id DESC LIMIT 200');
        $q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
