<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;

/** Shared tuition and driver-base resolver. All money amounts are monthly IRR. */
final class ServicePricing {
    public const SOURCES=['taxi','agency','agreed'];
    public const DEFAULT_SOURCE='taxi';

    public static function source(mixed $raw): string {
        $mode=(string)($raw??self::DEFAULT_SOURCE);
        if(!in_array($mode,self::SOURCES,true))throw new AuthException(422,'روش محاسبه هزینه باید تاکسیرانی، تعرفه شرکت یا توافقی باشد.','INVALID_FEE_SOURCE');
        return $mode;
    }

    /** A new membership follows the target service's selected tariff source.
     * Older student prices must not silently override that service choice. */
    public static function assignmentSource(array $service): string {
        return self::source($service['fee_source']??self::DEFAULT_SOURCE);
    }
    /**
     * An approved physical vehicle swap does not authorize changing tuition.
     * Until the independent student-debt effective date arrives (or when
     * student-debt repricing was explicitly declined), retain the stored
     * contractual tariff class instead of copying the actual vehicle class.
     */
    private static function preserveStudentTariffClass(PDO $pdo,int $aid,int $driverId,int $actualClass): bool {
        if($driverId<1||!VehicleClassSchema::exists($pdo))return false;
        $q=$pdo->prepare("SELECT new_vehicle_class,update_student_debt,student_debt_effective_date
            FROM vehicle_class_changes
            WHERE agency_id=? AND driver_id=?
              AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(decision_snapshot,'$.source')),'')<>'student_distance'
            ORDER BY id DESC LIMIT 1");
        $q->execute([$aid,$driverId]);$change=$q->fetch(PDO::FETCH_ASSOC);
        return $change!==false&&(int)$change['new_vehicle_class']===$actualClass
            &&(!(int)$change['update_student_debt']
                ||(string)($change['student_debt_effective_date']??'9999-12-31')>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d'));
    }
    public static function assignedVehicleClass(PDO $pdo,int $aid,int $studentId): ?int {
        $stmt=$pdo->prepare("SELECT v.tariff_vehicle_class AS actual_class,
                 sv.driver_id,st.tariff_vehicle_class AS billed_class FROM service_students ss
          JOIN students st ON st.id=ss.student_id AND st.agency_id=?
          JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=? AND sv.is_active=1 AND sv.status<>'cancelled'
          JOIN drivers dr ON dr.id=sv.driver_id AND dr.agency_id=sv.agency_id
          JOIN vehicles v ON v.id=dr.vehicle_id AND v.agency_id=sv.agency_id AND v.is_active=1
          WHERE ss.student_id=? AND v.tariff_vehicle_class IN (1,2,3) ORDER BY sv.id LIMIT 1");
        $stmt->execute([$aid,$aid,$studentId]);
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!$row)return null;
        $actual=(int)$row['actual_class'];
        $billed=(int)($row['billed_class']??0);
        if(in_array($billed,[1,2,3],true)
          &&self::preserveStudentTariffClass($pdo,$aid,(int)$row['driver_id'],$actual))
            return $billed;
        return $actual;
    }
    public static function quote(PDO $pdo,int $aid,array $student,string $source,array $options=[]): array {
        $source=self::source($source);
        $school=(int)($student['school_id']??0);
        $class=$student['tariff_vehicle_class']??null;
        $distance=$student['tariff_distance_km']??null;
        $year=(string)(($student['academic_year']??null)?:AgencySchoolTariffs::YEAR);
        if($source==='agreed'){
            $amount=$student['monthly_fee']??null;
            if(!is_numeric($amount)||!is_finite((float)$amount)||(float)$amount<0||(float)$amount>999999999999)
                throw new AuthException(422,'برای مبلغ توافقی، هزینه ماهانه معتبر را وارد کنید.','AGREED_FEE_REQUIRED');
            $fee=(int)round((float)$amount);
            $allocation=DriverDeductionPolicy::parentAllocation($fee,DriverDeductionPolicy::rates($aid,$pdo));
            $allocation['driverNetRials']=$allocation['remainingRials'];
            $allocation['reconciliationDifferenceRials']=0;
            $allocation['requiresReview']=false;
            return ['monthlyFee'=>$fee,'driverBaseMonthly'=>$fee,'feeSource'=>$source,'currency'=>'IRR','parentShareAllocation'=>$allocation];
        }
        if($school<1||$class===null||$class===''||$distance===null||$distance==='')
            throw new AuthException(422,'برای محاسبه تعرفه، مدرسه، کلاس خودرو و مسافت الزامی هستند.','TARIFF_INPUT_REQUIRED');
        if($source==='taxi'){
            $quote=TaxiOrganizationTariffs::quoteStudent($pdo,$aid,$school,$class,$distance,$options);
            return ['monthlyFee'=>$quote['parentPayableMonthly']??$quote['parentMonthly'],'driverBaseMonthly'=>$quote['driverMonthly'],
                'fullParentSideFare'=>$quote['parentMonthly'],
                'requiresConfirmedSpecialAgreement'=>($options['specialService']??'normal')==='exceptional_school',
                // Parent-side fare components are informational, not driver deductions.
                'parentFareComponents'=>$quote['parentComponents']??null,
                'parentShareAllocation'=>TaxiFareComponents::allocation($quote['parentComponents'],(int)($quote['parentPayableMonthly']??$quote['parentMonthly'])),
                'parentCommonBasisComparison'=>self::parentAllocation($pdo,$aid,(int)($quote['parentPayableMonthly']??$quote['parentMonthly']),(int)$quote['driverMonthly']),
                'feeSource'=>$source,'distanceAppliedKm'=>$quote['distanceKm'],'currency'=>'IRR'];
        }
        $fee=AgencySchoolTariffs::quote($pdo,$aid,$school,$year,$distance,$class);
        if($fee===null)throw new AuthException(422,'برای کلاس خودرو، ناحیه و مسافت انتخاب‌شده، تعرفه شرکت ثبت نشده است.','AGENCY_RATE_NOT_FOUND');
        // Until an agency driver-only schedule exists, its agreed student amount
        // is the payout calculation base; do not pretend it came from the taxi schedule.
        $allocation=DriverDeductionPolicy::parentAllocation($fee,DriverDeductionPolicy::rates($aid,$pdo));
            $allocation['driverNetRials']=$allocation['remainingRials'];
            $allocation['reconciliationDifferenceRials']=0;
            $allocation['requiresReview']=false;
            return ['monthlyFee'=>$fee,'driverBaseMonthly'=>$fee,'feeSource'=>$source,'currency'=>'IRR','parentShareAllocation'=>$allocation];
    }
    private static function parentAllocation(PDO $pdo,int $aid,int $tuition,int $driverShare):array
    {
        $allocation=DriverDeductionPolicy::parentAllocation($tuition,DriverDeductionPolicy::rates($aid,$pdo));
        $allocation['basis']='company_common_basis_comparison_only';
        $allocation['officialDriverShareRials']=$driverShare;
        $allocation['reconciliationDifferenceRials']=$allocation['remainingRials']-$driverShare;
        $allocation['requiresReview']=$allocation['reconciliationDifferenceRials']!==0;
        return $allocation;
    }
    /** Apply an explicitly selected, approved vehicle family/class from a
     * service editor to the driver's actual registered vehicle. This is part
     * of the same database transaction as the service assignment.
     */
    public static function setDriverVehicleType(PDO $pdo,int $agencyId,int $driverId,array $body): void {
        if(!array_key_exists('vehicleModel',$body)&&!array_key_exists('vehicleClass',$body))return;
        $model=trim((string)($body['vehicleModel']??''));
        $class=(string)($body['vehicleClass']??'');
        if($model===''||!in_array($class,['1','2','3'],true))
            throw new AuthException(422,'نوع خودرو و کلاس تعرفه را از فهرست انتخاب و بررسی کنید.','VEHICLE_SELECTION_REQUIRED');
        $q=$pdo->prepare("SELECT v.id,v.tariff_vehicle_class,v.model,v.vehicle_trim,v.vehicle_system FROM drivers d
          JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id AND v.is_active=1
          WHERE d.id=? AND d.agency_id=? AND d.is_active=1 FOR UPDATE");
        $q->execute([$driverId,$agencyId]);$vehicle=$q->fetch(PDO::FETCH_ASSOC);
        if(!$vehicle)throw new AuthException(422,'برای راننده انتخاب‌شده خودروی فعال و معتبر ثبت نشده است.','DRIVER_VEHICLE_REQUIRED');
        $registered=trim((string)($vehicle['vehicle_trim']?:($vehicle['model']?:$vehicle['vehicle_system'])));
        if(!VehicleClassCatalog::validSelection($pdo,$model)){
            if($registered!==$model || (string)$vehicle['tariff_vehicle_class']!==$class)
                throw new AuthException(422,'مدل یا کلاس جدید خودرو باید از فهرست تأییدشده انتخاب شود.','VEHICLE_MODEL_NOT_APPROVED');
            // An unchanged legacy vehicle with an explicit valid class is
            // already registered; no catalog edit or vehicle rewrite is needed.
            return;
        }
        $previous=(string)($vehicle['tariff_vehicle_class']??'');
        if($previous!==$class)
            throw new AuthException(409,'تغییر کلاس تعرفه تنها از فرایند تاریخ‌دار بخش خودروها مجاز است تا قرارداد، بدهی دانش‌آموز و حقوق راننده بدون اجازه تغییر نکند.','VEHICLE_CLASS_WORKFLOW_REQUIRED');
        $pdo->prepare('UPDATE vehicles SET model=?,vehicle_trim=?,tariff_vehicle_class=? WHERE id=? AND agency_id=?')
            ->execute([$model,$model,(int)$class,(int)$vehicle['id'],$agencyId]);
        if($previous!==$class){
            $linked=$pdo->prepare("SELECT id,fee_source FROM services WHERE agency_id=? AND driver_id=? AND is_active=1");
            $linked->execute([$agencyId,$driverId]);
            foreach($linked->fetchAll(PDO::FETCH_ASSOC) as $service)
                self::synchronizeServiceVehicle($pdo,$agencyId,(int)$service['id'],(string)$service['fee_source']);
        }
    }

    /**
     * Vehicle data, not student input, determines the tariff class.
     * Called inside an existing transaction when a service is saved or its
     * driver changes. Missing class fails with an actionable validation error.
     */
    public static function synchronizeServiceVehicle(PDO $pdo,int $agencyId,int $serviceId,string $source,bool $requireClass=true,bool $reprice=true): array {
        $source=self::source($source);
        $q=$pdo->prepare("SELECT sv.driver_id,sv.code,d.vehicle_id,v.model,
            v.tariff_vehicle_class
            FROM services sv
            LEFT JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
            LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=sv.agency_id AND v.is_active=1
            WHERE sv.id=? AND sv.agency_id=? FOR UPDATE");
        $q->execute([$serviceId,$agencyId]);$service=$q->fetch(PDO::FETCH_ASSOC);
        if(!$service)throw new AuthException(404,'سرویس پیدا نشد.','NOT_FOUND');
        $members=$pdo->prepare("SELECT st.id FROM service_students ss
            JOIN students st ON st.id=ss.student_id AND st.agency_id=? AND st.is_active=1
            WHERE ss.service_id=? ORDER BY st.id FOR UPDATE");
        $members->execute([$agencyId,$serviceId]);
        $ids=array_map('intval',$members->fetchAll(PDO::FETCH_COLUMN));
        if(!$ids)return ['updatedStudents'=>0,'vehicleClass'=>$service['tariff_vehicle_class']??null];
        $class=(string)($service['tariff_vehicle_class']??'');
        if(!in_array($class,['1','2','3'],true)) {
            // Unrelated edits of old services must stay possible until their
            // vehicle is classified. Explicit driver/source changes and new
            // services always require an authoritative vehicle class.
            if(!$requireClass)return ['updatedStudents'=>0,'vehicleClass'=>null,'requiresVehicleClass'=>true];
            throw new AuthException(422,
             'کلاس تعرفه خودروی راننده برای این سرویس مشخص نیست. ابتدا در قسمت خودروها، کلاس تعرفه خودرو را ۱، ۲ یا ۳ تعیین کنید.',
             'VEHICLE_TARIFF_CLASS_REQUIRED');
        }
        $preserveTariff=self::preserveStudentTariffClass($pdo,$agencyId,
            (int)($service['driver_id']??0),(int)$class);
        $set=$pdo->prepare('UPDATE students SET tariff_vehicle_class=? WHERE id=? AND agency_id=?');
        $updated=0;
        foreach($ids as $studentId){
            if(!$preserveTariff)$set->execute([(int)$class,$studentId,$agencyId]);
            if($reprice && $source!=='agreed')self::updateStudent($pdo,$agencyId,$studentId,$source);
            if($reprice)StudentServiceBilling::sync($pdo,$agencyId,$studentId);
            $updated++;
        }
        $gross=ServiceFinancialBasis::grossOfService($pdo,$agencyId,$serviceId);
        $net=ServiceFinancialBasis::payableOfService($pdo,$agencyId,$serviceId)['net_earned'];
        if($reprice)$pdo->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')
            ->execute([$net,$serviceId,$agencyId]);
        return ['updatedStudents'=>$updated,'vehicleClass'=>(int)$class];
    }

    public static function updateStudent(PDO $pdo,int $aid,int $studentId,string $source): array {
        $q=$pdo->prepare('SELECT id,school_id,academic_year,tariff_distance_km,tariff_vehicle_class,monthly_fee FROM students WHERE id=? AND agency_id=? AND is_active=1 FOR UPDATE');
        $q->execute([$studentId,$aid]);$student=$q->fetch();
        if(!$student)throw new AuthException(404,'دانش‌آموز یافت نشد.','NOT_FOUND');
        $quote=self::quote($pdo,$aid,$student,$source);
        $up=$pdo->prepare('UPDATE students SET fee_source=?,monthly_fee=?,driver_base_monthly=?,tariff_calculated_at=NOW() WHERE id=? AND agency_id=?');
        $up->execute([$source,$quote['monthlyFee'],$quote['driverBaseMonthly'],$studentId,$aid]);
        return $quote;
    }
}
