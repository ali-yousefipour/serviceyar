<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\Math\DecimalSum;

final class OperationsService
{
    public static function validDate(string $date): bool
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        return $d!==false && $d->format('Y-m-d')===$date;
    }

    private static function scope(int $uid,int $aid,string $permission): PDO
    {
        Authorization::requirePermission($uid,$permission);
        Authorization::requireAgencyAccess($uid,$aid);
        return Connection::get();
    }

    public static function transaction(callable $callback): mixed
    {
        $pdo=Connection::get();$owns=!$pdo->inTransaction();
        $savepoint='sy_'.bin2hex(random_bytes(5));
        if($owns)$pdo->beginTransaction();else $pdo->exec('SAVEPOINT '.$savepoint);
        try{$result=$callback($pdo);if($owns)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT '.$savepoint);return $result;}
        catch(\Throwable $e){if($pdo->inTransaction()){if($owns)$pdo->rollBack();else $pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);}throw $e;}
    }

    public static function summary(int $uid,int $aid): array
    {
        $p=self::scope($uid,$aid,'dashboard.view');$counts=[];
        foreach(['schools','students','drivers','services'] as $t){$extra=$t==='drivers'?" AND status='active'":'';$q=$p->prepare("SELECT COUNT(*) FROM $t WHERE agency_id=:a AND is_active=1$extra");$q->execute(['a'=>$aid]);$counts[$t]=(int)$q->fetchColumn();}
        $q=$p->prepare('SELECT service_status,COUNT(*) total FROM students WHERE agency_id=:a AND is_active=1 GROUP BY service_status');$q->execute(['a'=>$aid]);$statuses=$q->fetchAll();
        // Operational assignment means a real, non-cancelled active service,
        // not merely the potentially stale students.service_status label.
        $q=$p->prepare("SELECT COUNT(DISTINCT st.id) FROM students st
            INNER JOIN service_students ss ON ss.student_id=st.id
            INNER JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=st.agency_id
               AND sv.is_active=1 AND sv.status<>'cancelled'
            WHERE st.agency_id=:a AND st.is_active=1");
        $q->execute(['a'=>$aid]);$assigned=(int)$q->fetchColumn();
        $q=$p->prepare("SELECT COUNT(*) FROM services sv
            INNER JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
            WHERE sv.agency_id=:a AND sv.is_active=1 AND sv.status<>'cancelled'
              AND d.is_active=1 AND d.status='active'");
        $q->execute(['a'=>$aid]);$staffedServices=(int)$q->fetchColumn();
        $q=$p->prepare("SELECT COUNT(DISTINCT d.id) FROM drivers d
            INNER JOIN services sv ON sv.driver_id=d.id AND sv.agency_id=d.agency_id
               AND sv.is_active=1 AND sv.status<>'cancelled'
            WHERE d.agency_id=:a AND d.is_active=1 AND d.status='active'");
        $q->execute(['a'=>$aid]);$servingDrivers=(int)$q->fetchColumn();
        $q=$p->prepare("SELECT COALESCE(SUM(sv.capacity),0) FROM services sv
            WHERE sv.agency_id=:a AND sv.is_active=1 AND sv.status<>'cancelled'");
        $q->execute(['a'=>$aid]);$totalCapacity=(int)$q->fetchColumn();
        $q=$p->prepare("SELECT COUNT(*) FROM services sv WHERE sv.agency_id=:a
            AND sv.is_active=1 AND sv.status<>'cancelled'");
        $q->execute(['a'=>$aid]);$activeServices=(int)$q->fetchColumn();
        $q=$p->prepare("SELECT sc.id,sc.name,sc.latitude,sc.longitude,sc.photo_path,
              COUNT(DISTINCT st.id) students,
              COUNT(DISTINCT CASE WHEN sv.id IS NOT NULL THEN st.id END) assigned,
              COUNT(DISTINCT st.id)-COUNT(DISTINCT CASE WHEN sv.id IS NOT NULL THEN st.id END) unassigned
            FROM schools sc
            LEFT JOIN students st ON st.school_id=sc.id AND st.agency_id=sc.agency_id AND st.is_active=1
            LEFT JOIN service_students ss ON ss.student_id=st.id
            LEFT JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=sc.agency_id
                 AND sv.is_active=1 AND sv.status<>'cancelled'
            WHERE sc.agency_id=:a AND sc.is_active=1
            GROUP BY sc.id,sc.name,sc.latitude,sc.longitude,sc.photo_path
            ORDER BY unassigned DESC,students DESC,sc.name");
        $q->execute(['a'=>$aid]);$schools=$q->fetchAll();
        $unassigned=max(0,$counts['students']-$assigned);
        // Count mismatching student records, not the absolute difference of
        // two totals (which can cancel opposite discrepancies out).
        $q=$p->prepare("SELECT COUNT(*) FROM students st
            WHERE st.agency_id=:a AND st.is_active=1 AND
              (COALESCE(st.service_status,'')='assigned') <>
              EXISTS(SELECT 1 FROM service_students ss
                JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=st.agency_id
                  AND sv.is_active=1 AND sv.status<>'cancelled'
                WHERE ss.student_id=st.id)");
        $q->execute(['a'=>$aid]);$statusMismatch=(int)$q->fetchColumn();
        return [
          'counts'=>$counts,'statuses'=>$statuses,'schools'=>$schools,
          'metrics'=>[
            'assignedStudents'=>$assigned,'unassignedStudents'=>$unassigned,
            'assignmentRate'=>$counts['students']>0?round(100*$assigned/$counts['students'],1):0,
            'activeServices'=>$activeServices,'staffedServices'=>$staffedServices,
            'servicesWithoutActiveDriver'=>max(0,$activeServices-$staffedServices),
            'servingDrivers'=>$servingDrivers,'serviceCapacity'=>$totalCapacity,
            'capacityUtilization'=>$totalCapacity>0?round(100*$assigned/$totalCapacity,1):0,
            'statusMismatch'=>$statusMismatch,
          ],
          'generatedAt'=>gmdate('c'),'dataScope'=>'agency','financialDataIncluded'=>false
        ];
    }

    public static function dashboardDetails(int $uid,int $aid,array $filter): array
    {
        $p=self::scope($uid,$aid,'dashboard.view');
        $metric=$filter['metric']??'';
        $activeService="sv.is_active=1 AND sv.status<>'cancelled'";
        $assignment="EXISTS(SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=st.agency_id AND $activeService WHERE ss.student_id=st.id)";
        $activeDriver="EXISTS(SELECT 1 FROM drivers d WHERE d.id=sv.driver_id AND d.agency_id=sv.agency_id AND d.is_active=1 AND d.status='active')";
        $params=['agency'=>$aid];
        if(in_array($metric,['students','assigned','unassigned','mismatch','student-status'],true)){
            Authorization::requirePermission($uid,'students.view');
            $condition=match($metric){
                'assigned'=>$assignment,
                'unassigned'=>"NOT $assignment",
                'mismatch'=>"(COALESCE(st.service_status,'')='assigned') <> $assignment",
                'student-status'=>"COALESCE(st.service_status,'')=:status",
                default=>'1=1',
            };
            if($metric==='student-status')$params['status']=(string)($filter['status']??'');
            if(isset($filter['schoolId'])){
                $params['school']=filter_var($filter['schoolId'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if(!$params['school'])throw new AuthException(422,'مدرسه معتبر نیست.','INVALID_SCHOOL');
                $condition.=' AND st.school_id=:school';
            }
            $sql="SELECT st.id, CONCAT_WS(' ',st.first_name,st.last_name) name, sc.name detail, st.service_status state
                  FROM students st LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
                  WHERE st.agency_id=:agency AND st.is_active=1 AND $condition";
        }elseif(in_array($metric,['services','staffed','unstaffed'],true)){
            Authorization::requirePermission($uid,'services.view');
            $condition=match($metric){'staffed'=>$activeDriver,'unstaffed'=>"NOT $activeDriver",default=>'1=1'};
            $sql="SELECT sv.id,sv.title name,CONCAT_WS(' ',d.first_name,d.last_name) detail,sv.capacity state
                  FROM services sv LEFT JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
                  WHERE sv.agency_id=:agency AND $activeService AND $condition";
        }elseif($metric==='drivers'){
            Authorization::requirePermission($uid,'drivers.view');
            $sql="SELECT d.id,CONCAT_WS(' ',d.first_name,d.last_name) name,COUNT(*) detail,NULL state
                  FROM drivers d JOIN services sv ON sv.driver_id=d.id AND sv.agency_id=d.agency_id AND $activeService
                  WHERE d.agency_id=:agency AND d.is_active=1 AND d.status='active' GROUP BY d.id,d.first_name,d.last_name";
        }else{
            throw new AuthException(422,'شاخص داشبورد معتبر نیست.','INVALID_DASHBOARD_METRIC');
        }
        $page=max(1,min(100000,(int)($filter['page']??1)));
        $offset=($page-1)*25;
        $stmt=$p->prepare("SELECT details.*,COUNT(*) OVER() total FROM ($sql) details ORDER BY name,id LIMIT 25 OFFSET $offset");
        $stmt->execute($params);
        $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items'=>$rows,'total'=>(int)($rows[0]['total']??0)];
    }

    public static function assign(int $uid,int $aid,int $serviceId,int $studentId,?string $address=null,?int $order=null,?string $effectiveFrom=null,?string $startReason=null,?int $restorePeriodId=null,?string $restoreExpectedEnd=null,bool $preserveFinancialBasis=false): void
    {
        self::scope($uid,$aid,'services.manage');
        if($order!==null&&$order<1)throw new AuthException(422,'ترتیب توقف نامعتبر است.','VALIDATION_ERROR');
        $canSetTariff=Authorization::isSuperAdmin($uid)||in_array('students.manage',Authorization::permissions($uid),true);
        self::transaction(function(PDO $p)use($uid,$aid,$serviceId,$studentId,$address,$order,$canSetTariff,$effectiveFrom,$startReason,$restorePeriodId,$restoreExpectedEnd,$preserveFinancialBasis){
            $p->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);
            $q=$p->prepare('SELECT * FROM services WHERE id=:id AND agency_id=:a AND is_active=1 FOR UPDATE');$q->execute(['id'=>$serviceId,'a'=>$aid]);$service=$q->fetch();
            if(!$service)throw new AuthException(404,'سرویس پیدا نشد.','NOT_FOUND');
            // A fully ended service cannot quietly accept new students while
            // keeping its former driver's historical entitlement.
            if(PayrollAssignmentDates::schemaReady($p)){
                $ended=$p->prepare('SELECT COUNT(DISTINCT ss.student_id) AS members,
                    COUNT(DISTINCT IF(ad.effective_to IS NULL,ad.student_id,NULL)) AS open_members,
                    COUNT(DISTINCT IF(ad.effective_to IS NOT NULL,ad.student_id,NULL)) AS ended_members,
                    MAX(ad.effective_to) AS latest_end
                    FROM service_students ss
                    LEFT JOIN service_assignment_effective_dates ad
                      ON ad.service_id=ss.service_id AND ad.student_id=ss.student_id AND ad.agency_id=?
                    WHERE ss.service_id=?');
                $ended->execute([$aid,$serviceId]);$state=$ended->fetch(PDO::FETCH_ASSOC);
                if((int)$state['members']>0 && (int)$state['open_members']===0 &&
                   (int)$state['ended_members']===(int)$state['members'] &&
                   ($effectiveFrom===null || $state['latest_end']===null || $effectiveFrom<=(string)$state['latest_end']))
                    throw new AuthException(409,'برای شروع مجدد این سرویس، تاریخ واقعی شروع باید پس از آخرین روز خدمت قبلی باشد.','SERVICE_ACTUALLY_ENDED');
            }
            $q=$p->prepare('SELECT * FROM students WHERE id=:id AND agency_id=:a AND is_active=1 FOR UPDATE');$q->execute(['id'=>$studentId,'a'=>$aid]);$student=$q->fetch();
            if(!$student)throw new AuthException(404,'دانش‌آموز پیدا نشد.','NOT_FOUND');
            $q=$p->prepare('SELECT school_id FROM service_schools WHERE service_id=:s');$q->execute(['s'=>$serviceId]);$allowed=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));if($service['school_id'])$allowed[]=(int)$service['school_id'];
            if(!$allowed||!in_array((int)$student['school_id'],$allowed,true))throw new AuthException(422,'مدرسه دانش‌آموز در مدارس سرویس نیست.','SCHOOL_MISMATCH');
            // An explicitly ended membership is not a current assignment.
            // Missing dates remain blocking: never infer an end from status.
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
            $assignmentDate=$effectiveFrom??$today;
            if(PayrollAssignmentDates::schemaReady($p)){
                $q=$p->prepare("SELECT ss.service_id FROM service_students ss JOIN services s ON s.id=ss.service_id
                    WHERE ss.student_id=? AND s.agency_id=? AND s.is_active=1 AND s.status<>'cancelled'
                    AND (ss.service_id=? OR NOT EXISTS (
                        SELECT 1 FROM service_assignment_effective_dates ad
                        WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=ss.student_id
                    ) OR EXISTS (
                        SELECT 1 FROM service_assignment_effective_dates ad
                        WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=ss.student_id
                          AND (ad.effective_to IS NULL OR ad.effective_to>=?)
                    )) FOR UPDATE");
                $q->execute([$studentId,$aid,$serviceId,$assignmentDate]);
            }else{
                $q=$p->prepare("SELECT ss.service_id FROM service_students ss JOIN services s ON s.id=ss.service_id WHERE ss.student_id=? AND s.agency_id=? AND s.is_active=1 AND s.status<>'cancelled' FOR UPDATE");
                $q->execute([$studentId,$aid]);
            }
            $assigned=$q->fetchAll(PDO::FETCH_COLUMN);
            foreach($assigned as $id)if((int)$id!==$serviceId)throw new AuthException(409,'دانش‌آموز سرویس فعال دیگری دارد. ابتدا تخصیص قبلی را حذف کنید.','ALREADY_ASSIGNED');
            if(!$assigned){
                $capacitySql='SELECT COUNT(*) FROM service_students ss WHERE ss.service_id=?';
                $capacityArgs=[$serviceId];
                if(PayrollAssignmentDates::schemaReady($p)){
                    $capacitySql.=" AND (NOT EXISTS (
                        SELECT 1 FROM service_assignment_effective_dates ad
                        WHERE ad.agency_id=? AND ad.service_id=ss.service_id AND ad.student_id=ss.student_id
                    ) OR EXISTS (
                        SELECT 1 FROM service_assignment_effective_dates ad
                        WHERE ad.agency_id=? AND ad.service_id=ss.service_id AND ad.student_id=ss.student_id
                          AND (ad.effective_to IS NULL OR ad.effective_to>=?)
                    ))";
                    $capacityArgs=[$serviceId,$aid,$aid,$assignmentDate];
                }
                $q=$p->prepare($capacitySql);$q->execute($capacityArgs);
                if((int)$q->fetchColumn()>=(int)$service['capacity'])throw new AuthException(409,'ظرفیت سرویس تکمیل است.','CAPACITY_EXCEEDED');
            }
            if($restorePeriodId!==null){
                if($assigned || $service['status']!=='active' || $effectiveFrom===null || $restoreExpectedEnd===null)
                    throw new AuthException(409,'بازیابی فقط برای عضویت حذف‌شده در سرویس فعال مجاز است.','RESTORE_ASSIGNMENT_NOT_ELIGIBLE');
                PayrollAssignmentDates::restoreDetached($p,$uid,$aid,$serviceId,$studentId,$effectiveFrom,(string)$startReason,$restorePeriodId,$restoreExpectedEnd);
            }
            $p->prepare('INSERT INTO service_students(service_id,student_id,pickup_address,pickup_order) VALUES(:s,:st,:p,:o) ON DUPLICATE KEY UPDATE pickup_address=VALUES(pickup_address),pickup_order=VALUES(pickup_order)')->execute(['s'=>$serviceId,'st'=>$studentId,'p'=>$address,'o'=>$order]);
            if($effectiveFrom!==null && $restorePeriodId===null){
                PayrollAssignmentDates::record($p,$uid,$aid,$serviceId,$studentId,$effectiveFrom,(string)$startReason);
            }
            if($restorePeriodId!==null){
                // Restoration is not a new tariff decision or invoice issuance.
                $p->prepare("UPDATE students SET service_status='assigned' WHERE id=? AND agency_id=?")->execute([$studentId,$aid]);
                $net=ServiceFinancialBasis::payableOfService($p,$aid,$serviceId)['net_earned'];
                $p->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')->execute([$net,$serviceId,$aid]);
                PayrollDatedTariffPolicy::reconcile($p,$uid,$aid,$effectiveFrom);
                return;
            }
            if($preserveFinancialBasis){
                // A dated transfer changes membership only. Tariff, student
                // billing and posted amounts require their own reviewed flow.
                $p->prepare("UPDATE students SET service_status='assigned' WHERE id=? AND agency_id=?")
                    ->execute([$studentId,$aid]);
                return;
            }
            // A new assignment establishes the authoritative vehicle class.
            // Official tariff is default; explicitly agreed/agency student fees
            // are preserved as opt-outs and never silently converted to taxi.
            $vehicle=ServiceFinancialBasis::service($p,$aid,$serviceId);
            $class=(int)($vehicle['tariff_vehicle_class']??0);
            // Legacy services sometimes have no driver/vehicle assigned yet.
            // A missing driver cannot supply an authoritative vehicle class;
            // retain a pre-existing fee, or quote provisionally from the
            // student's saved class until a classified vehicle is assigned.
            $vehicleClassKnown=in_array($class,[1,2,3],true);
            if(!$vehicleClassKnown)$class=(int)($student['tariff_vehicle_class']??0);
            if(!in_array($class,[1,2,3],true)&&
                (float)($student['monthly_fee']??0)<=0&&
                (float)($student['tariff_distance_km']??0)>0)
                throw new AuthException(422,'کلاس خودروی راننده یا دانش‌آموز مشخص نیست.','VEHICLE_TARIFF_CLASS_REQUIRED');
            $source=(string)($student['fee_source']??'taxi');
            if($source==='taxi' && in_array($service['fee_source'],['agency','agreed'],true))
                $source=(string)$service['fee_source'];
            if($source!=='agreed'&&in_array($class,[1,2,3],true)
               && (float)($student['tariff_distance_km']??0)>0){
                try{
                    $quote=ServiceFinancialBasis::quoteStudent($p,$aid,$student,$source,$class);
                }catch(AuthException $e){
                    // Legacy schools without a valid district may retain their
                    // pre-existing agency rate ONLY until a district is fixed.
                    if($e->codeName!=='TAXI_DISTRICT_REQUIRED'||$vehicleClassKnown)throw $e;
                    $legacyFee=AgencySchoolTariffs::quote($p,$aid,(int)$student['school_id'],
                        (string)(($student['academic_year']??null)?:AgencySchoolTariffs::YEAR),
                        $student['tariff_distance_km'],$class);
                    if($legacyFee===null)throw $e;
                    $source='agency';
                    $quote=['monthlyFee'=>$legacyFee,'driverBaseMonthly'=>$legacyFee];
                }
                $p->prepare("UPDATE students SET tariff_vehicle_class=?,fee_source=?,monthly_fee=?,
                  driver_base_monthly=?,tariff_calculated_at=NOW() WHERE id=? AND agency_id=?")
                  ->execute([$class,$source,(int)$quote['monthlyFee'],(int)$quote['driverBaseMonthly'],$studentId,$aid]);
            }elseif($vehicleClassKnown){
                $p->prepare('UPDATE students SET tariff_vehicle_class=? WHERE id=? AND agency_id=?')
                    ->execute([$class,$studentId,$aid]);
            }
            $p->prepare("UPDATE students SET service_status='assigned' WHERE id=:id AND agency_id=:a")->execute(['id'=>$studentId,'a'=>$aid]);
            // A new-service wizard recalculates zero/legacy rates later in the same
            // transaction; it will synchronize the invoice after repricing.
            $feeCheck=$p->prepare('SELECT monthly_fee FROM students WHERE id=? AND agency_id=?');
            $feeCheck->execute([$studentId,$aid]);
            if((float)$feeCheck->fetchColumn()>0)StudentServiceBilling::sync($p,$aid,$studentId);
            // Keep the saved driver net consistent for direct assignments as well
            // as the new-service wizard; avoid leaving a zero legacy monthly total.
            $driverGross=ServiceFinancialBasis::grossOfService($p,$aid,$serviceId);
            $net=ServiceFinancialBasis::payableOfService($p,$aid,$serviceId)['net_earned'];
            $p->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')->execute([$net,$serviceId,$aid]);
            PayrollDatedTariffPolicy::reconcile($p,$uid,$aid,$effectiveFrom);
        });
        self::audit($uid,$aid,'assign_student','services',$serviceId);
    }

    public static function bulkFees(int $uid,int $aid,array $body): array
    {
        self::scope($uid,$aid,'services.manage');Authorization::requirePermission($uid,'students.manage');
        $ids=self::ids($body['ids']??[]);$mode=$body['mode']??'set';$value=$body['value']??null;
        if(!in_array($mode,['set','increase','decrease','percent'],true)||!is_numeric($value)||!is_finite((float)$value)||abs((float)$value)>1000000000000||($mode!=='percent'&&(float)$value<0)||($mode==='percent'&&(float)$value< -100))throw new AuthException(422,'نوع تغییر یا مبلغ نامعتبر است.','VALIDATION_ERROR');
        self::transaction(function(PDO $p)use($ids,$aid,$mode,$value){
            $q=$p->prepare('SELECT id,monthly_fee FROM students WHERE agency_id=? AND is_active=1 AND id IN ('.implode(',',array_fill(0,count($ids),'?')).') FOR UPDATE');$q->execute(array_merge([$aid],$ids));$rows=$q->fetchAll();
            if(count($rows)!==count($ids))throw new AuthException(422,'انتخاب‌ها نامعتبر یا خارج از شرکت هستند.','CROSS_SCOPE_REFERENCE');
            $u=$p->prepare("UPDATE students SET monthly_fee=:v,driver_base_monthly=:base,fee_source='agreed' WHERE id=:id AND agency_id=:a");
            foreach($rows as $r){$old=(float)$r['monthly_fee'];$new=match($mode){'set'=>(float)$value,'increase'=>$old+(float)$value,'decrease'=>$old-(float)$value,'percent'=>$old*(1+(float)$value/100)};
                if($new<0||$new>999999999999999)throw new AuthException(422,'نتیجه تغییر هزینه خارج از محدوده است.','VALIDATION_ERROR');
                $amount=round($new,2);$u->execute(['v'=>$amount,'base'=>round($amount),'id'=>$r['id'],'a'=>$aid]);StudentServiceBilling::sync($p,$aid,(int)$r['id']);}
            $serviceIds=$p->prepare('SELECT DISTINCT ss.service_id FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=? AND sv.is_active=1 WHERE ss.student_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
            $serviceIds->execute(array_merge([$aid],$ids));
            foreach($serviceIds->fetchAll(PDO::FETCH_COLUMN) as $serviceId){
                $gross=ServiceFinancialBasis::grossOfService($p,$aid,(int)$serviceId);
                $net=ServiceFinancialBasis::payableOfService($p,$aid,(int)$serviceId)['net_earned'];
                $p->prepare('UPDATE services SET monthly_fee=? WHERE agency_id=? AND id=?')->execute([$net,$aid,$serviceId]);
            }
        });self::audit($uid,$aid,'bulk_fees','students',null);return ['updated'=>count($ids)];
    }

    public static function ids(mixed $raw): array
    {
        if(!is_array($raw)||!count($raw)||count($raw)>200)throw new AuthException(422,'بین ۱ تا ۲۰۰ مورد انتخاب کنید.','VALIDATION_ERROR');
        $ids=[];foreach($raw as $id){if(!ctype_digit((string)$id)||(int)$id<1)throw new AuthException(422,'شناسه نامعتبر است.','VALIDATION_ERROR');$ids[]=(int)$id;}return array_values(array_unique($ids));
    }

    public static function payroll(int $uid,int $aid,array $filter,bool $includeMembers=false): array
    {
        return self::calculatePayroll($uid,$aid,$filter,null,$includeMembers);
    }

    /** Run the actual estimate engine with a single in-memory start date.
     * Never expose overrides through the HTTP payroll filter or write records.
     * Other unresolved conflicts for the same driver prevent a reliable total.
     */
    public static function previewAssignmentStart(int $uid,int $aid,string $from,string $to,
        int $serviceId,int $studentId,int $driverId,string $start,bool $allowEmpty=false,?int $closedPeriodId=null): array
    {
        return self::previewAssignmentStarts($uid,$aid,$from,$to,$driverId,[
            ['serviceId'=>$serviceId,'studentId'=>$studentId,'start'=>$start]
        ],$allowEmpty,$closedPeriodId);
    }

    /** Internal-only simultaneous simulation; never sum independent driver totals. */
    public static function previewAssignmentStarts(int $uid,int $aid,string $from,string $to,
        int $driverId,array $proposals,bool $allowEmpty=false,?int $closedPeriodId=null): array
    {
        if(!array_is_list($proposals)||count($proposals)<1||count($proposals)>50)
            throw new AuthException(422,'تعداد اصلاحات پیشنهادی معتبر نیست.','INVALID_REMEDIATION_BATCH');
        $starts=[];
        foreach($proposals as $proposal){
            $service=(int)($proposal['serviceId']??0);$student=(int)($proposal['studentId']??0);
            $start=$proposal['start']??null;$key=$service.':'.$student;
            if($service<1||$student<1||isset($starts[$key])||!is_string($start)||
                !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',$start)||!self::validDate($start))
                throw new AuthException(422,'تاریخ یا تخصیص پیشنهادی معتبر نیست.','INVALID_SERVICE_START_DATE');
            $starts[$key]=$start;
        }
        if($closedPeriodId!==null&&($closedPeriodId<1||count($starts)!==1))
            throw new AuthException(422,'دوره خاتمه‌یافته نامعتبر است.','INVALID_SERVICE_PERIOD');
        $estimate=self::calculatePayroll($uid,$aid,[
            'from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'
        ],['driverId'=>$driverId,'starts'=>$starts,'closedPeriodId'=>$closedPeriodId]);
        $blocking=[];
        foreach($estimate['conflicts'] as $conflict){
            if(PayrollDataHealth::affectsDriver($conflict,$driverId) ||
                isset($starts[(int)$conflict['serviceId'].':'.(int)$conflict['studentId']]))
                $blocking[]=$conflict['reasonCode'];
        }
        if(count($estimate['previewMatched'])!==count($starts))$blocking[]='STALE_PAYROLL_REMEDIATION';
        if($blocking)return ['verified'=>false,'blockingReasonCodes'=>array_values(array_unique($blocking))];
        foreach($estimate['items'] as $row){
            if((int)$row['id']!==$driverId)continue;
            if(!$row['estimate_requires_confirmation']&&!($allowEmpty&&self::emptyActualStartEstimate($row)))break;
            return ['verified'=>true,'grossRials'=>$row['gross_earned'],
                'deductionsRials'=>$row['total_deductions'],'netRials'=>$row['net_earned'],
                'supervisionRials'=>$row['supervision_deduction'],'coordinationRials'=>$row['coordination_deduction'],
                'overheadRials'=>$row['overhead_deduction'],'insuranceRials'=>$row['insurance_deduction'],
                'policyVersion'=>$row['deduction_origin'],
                'paidRials'=>$row['paid'],'balanceRials'=>$row['balance'],'blockingReasonCodes'=>[]];
        }
        return ['verified'=>false,'blockingReasonCodes'=>['PAYROLL_ESTIMATE_UNAVAILABLE']];
    }

    /** Internal-only draft reconstruction simulation; never accepts a public
     * payroll filter override. The normal engine supplies the full snapshot. */
    public static function previewPayrollForActualStart(int $uid,int $aid,array $filter,
        int $service,int $student,int $driver,string $start,?int $closedPeriodId=null):array
    {
        if(!self::validDate($start)||min($service,$student,$driver)<1)
            throw new AuthException(422,'پیشنهاد اصلاح تاریخ معتبر نیست.','INVALID_SERVICE_START_DATE');
        $key=$service.':'.$student;
        $result=self::calculatePayroll($uid,$aid,$filter,['driverId'=>$driver,'starts'=>[$key=>$start],'closedPeriodId'=>$closedPeriodId],true);
        if($result['conflicts']||!isset($result['previewMatched'][$key]))
            throw new AuthException(409,'پیش‌نویس با تاریخ پیشنهادی قابل بازسازی نیست.','START_CORRECTION_DRAFT_REVIEW_REQUIRED');
        return ['items'=>$result['items']];
    }

    public static function previewHistoricalRateCorrection(int $uid,int $aid,string $from,string $to,
        int $serviceId,int $studentId,int $driverId,array $rates):array
    {
        $overrides=[];
        foreach($rates as $rate)$overrides[(int)$rate['id']]=$rate;
        $estimate=self::calculatePayroll($uid,$aid,['from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'],
            ['driverId'=>$driverId,'starts'=>[],'rates'=>$overrides,'rateServiceId'=>$serviceId,'rateStudentId'=>$studentId]);
        $blocking=[];$target=[];
        foreach($estimate['conflicts'] as $c){
            if(PayrollDataHealth::affectsDriver($c,$driverId))$blocking[]=$c['reasonCode'];
            if((int)$c['serviceId']===$serviceId&&(int)$c['studentId']===$studentId)$target[]=$c['reasonCode'];
        }
        if(count($estimate['previewMatched'])!==count($overrides))$target[]='STALE_PAYROLL_REMEDIATION';
        $blocking=array_values(array_unique(array_merge($blocking,$target)));
        if($blocking)return ['verified'=>false,'blockingReasonCodes'=>$blocking,'targetBlockingReasonCodes'=>array_values(array_unique($target))];
        foreach($estimate['items'] as $row){
            if((int)$row['id']!==$driverId||!$row['estimate_requires_confirmation'])continue;
            return ['verified'=>true,'grossRials'=>$row['gross_earned'],'deductionsRials'=>$row['total_deductions'],
                'netRials'=>$row['net_earned'],'paidRials'=>$row['paid'],'balanceRials'=>$row['balance'],
                'blockingReasonCodes'=>[],'targetBlockingReasonCodes'=>[]];
        }
        return ['verified'=>false,'blockingReasonCodes'=>['PAYROLL_ESTIMATE_UNAVAILABLE'],'targetBlockingReasonCodes'=>[]];
    }

    public static function previewHistoricalAssignment(int $uid,int $aid,string $from,string $to,array $evidence):array
    {
        $key=(int)$evidence['service_id'].':'.(int)$evidence['student_id'];
        $estimate=self::calculatePayroll($uid,$aid,['from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'],
            ['driverId'=>(int)$evidence['current_driver_id'],'starts'=>[],'assignments'=>[$key=>$evidence]]);
        $matched=isset($estimate['previewMatched']['assignment:'.$key]);
        $driverIds=array_values(array_unique(array_merge([(int)$evidence['current_driver_id']],
            array_filter(array_map('intval',array_column($evidence['segments'],'driverId'))))));
        $blocking=[];
        foreach($estimate['conflicts'] as $c)
            if((int)$c['serviceId']===(int)$evidence['service_id']||
                array_filter($driverIds,static fn($id)=>PayrollDataHealth::affectsDriver($c,$id)))
                $blocking[]=$c['reasonCode'];
        if(!$matched)$blocking[]='STALE_PAYROLL_REMEDIATION';
        $drivers=[];
        if(!$blocking)foreach($estimate['items'] as $row){
            if(!in_array((int)$row['id'],$driverIds,true)||!$row['estimate_requires_confirmation'])continue;
            $drivers[]=['driverId'=>(int)$row['id'],'driverName'=>trim((string)$row['first_name'].' '.(string)$row['last_name']),
                'grossRials'=>$row['gross_earned'],'deductionsRials'=>$row['total_deductions'],'netRials'=>$row['net_earned'],
                'paidRials'=>$row['paid'],'balanceRials'=>$row['balance']];
        }
        return ['matched'=>$matched,'verified'=>$matched&&!$blocking,'drivers'=>$drivers,'blockingReasonCodes'=>array_values(array_unique($blocking))];
    }

    public static function previewDriverBasisCorrection(int $uid,int $aid,string $from,string $to,
        int $serviceId,int $studentId,int $driverId,int $amount):array
    {
        $key=$serviceId.':'.$studentId;
        $estimate=self::calculatePayroll($uid,$aid,['from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'],
            ['driverId'=>$driverId,'starts'=>[],'basis'=>[$key=>$amount]]);
        $matched=isset($estimate['previewMatched']['basis:'.$key]);$blocking=[];
        foreach($estimate['conflicts'] as $c)
            if(PayrollDataHealth::affectsDriver($c,$driverId)||((int)$c['serviceId']===$serviceId&&(int)$c['studentId']===$studentId))
                $blocking[]=$c['reasonCode'];
        if(!$matched)$blocking[]='STALE_PAYROLL_REMEDIATION';
        if(!$blocking)foreach($estimate['items'] as $row){
            if((int)$row['id']!==$driverId||!$row['estimate_requires_confirmation'])continue;
            return ['matched'=>$matched,'verified'=>true,'grossRials'=>$row['gross_earned'],'deductionsRials'=>$row['total_deductions'],
                'netRials'=>$row['net_earned'],'paidRials'=>$row['paid'],'balanceRials'=>$row['balance'],'blockingReasonCodes'=>[]];
        }
        return ['matched'=>$matched,'verified'=>false,'blockingReasonCodes'=>array_values(array_unique($blocking))];
    }

    /**
     * Internal-only per-driver read-only estimates of the current transaction
     * state. Never reveal a partial total for a blocked driver; unrelated
     * conflicts do not hide an independently complete driver estimate.
     */
    public static function previewDriverTotals(int $uid,int $aid,string $from,string $to,array $driverIds,bool $allowEmpty=false):array
    {
        $ids=array_values(array_unique(array_filter(array_map('intval',$driverIds),static fn($id)=>$id>0)));
        sort($ids,SORT_NUMERIC);
        if(!$ids)return [];
        $estimate=self::calculatePayroll($uid,$aid,['from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'],[]);
        $rows=array_column($estimate['items'],null,'id');
        $out=[];
        foreach($ids as $id){
            $row=$rows[$id]??null;$blocking=[];
            foreach($estimate['conflicts'] as $c)
                if(PayrollDataHealth::affectsDriver($c,$id))$blocking[]=$c['reasonCode'];
            if(!$row||(empty($row['estimate_requires_confirmation'])&&!($allowEmpty&&self::emptyActualStartEstimate($row))))$blocking[]='PAYROLL_ESTIMATE_UNAVAILABLE';
            $result=['driverId'=>$id,'driverName'=>$row?trim((string)$row['first_name'].' '.(string)$row['last_name']):'',
                'verified'=>!$blocking,'blockingReasonCodes'=>array_values(array_unique($blocking))];
            if(!$blocking)$result+=['grossRials'=>$row['gross_earned'],'deductionsRials'=>$row['total_deductions'],
                'supervisionRials'=>$row['supervision_deduction'],'coordinationRials'=>$row['coordination_deduction'],
                'overheadRials'=>$row['overhead_deduction'],'insuranceRials'=>$row['insurance_deduction'],
                'policyVersion'=>$row['deduction_origin'],
                'netRials'=>$row['net_earned'],'paidRials'=>$row['paid'],'balanceRials'=>$row['balance']];
            $out[]=$result;
        }
        return $out;
    }

    /** A zero-service side of an actual-start simulation is valid only when
     * the driver has no work records and the engine reports zero gross. Cash
     * may still exist and is checked separately by the correction workflow. */
    private static function emptyActualStartEstimate(array $row):bool
    {
        return empty($row['service_details'])&&!empty($row['missing_work_records'])&&
            empty($row['recorded_basis_review_required'])&&(float)$row['gross_earned']===0.0;
    }

    public static function authorizedBasisReviewRows(int $uid,int $aid,string $from,string $to):array
    {
        return self::calculatePayroll($uid,$aid,['from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate'],null,true,true);
    }

    private static function calculatePayroll(int $uid,int $aid,array $filter,?array $startPreview=null,bool $includeMembers=false,bool $reviewAuthorization=false): array
    {
        $p=self::scope($uid,$aid,'finance.view');[$from,$to]=self::range($filter);
        try{$p->query('SELECT payment_type FROM driver_payments LIMIT 0');}
        catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)===1054||(int)($e->errorInfo[1]??0)===1146)
                throw new AuthException(503,'ابتدا میگریشن ۰۲۰۷ ثبت نوع پرداخت راننده را اجرا کنید.','DRIVER_ADVANCE_SCHEMA_REQUIRED');
            throw $e;
        }
        $estimateRequested=($filter['calculationMode']??'recorded')==='assignment_estimate';
        if(!in_array(($filter['calculationMode']??'recorded'),['recorded','assignment_estimate'],true))throw new AuthException(422,'روش محاسبه حقوق نامعتبر است.','VALIDATION_ERROR');
        $periodDays=(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days+1;
        if($estimateRequested&&($periodDays<28||$periodDays>31))throw new AuthException(422,'برآورد ماهانه فقط برای بازه کامل ۲۸ تا ۳۱ روزه مجاز است.','INVALID_ESTIMATE_PERIOD');
        if($estimateRequested&&SchoolServiceRouteAssignment::schemaReady($p)){
            $routeSplit=$p->prepare('SELECT 1 FROM service_student_route_assignments
                WHERE agency_id=? AND effective_from<=? AND (effective_to IS NULL OR effective_to>=?) LIMIT 1');
            $routeSplit->execute([$aid,$to,$from]);
            if($routeSplit->fetchColumn())
                throw new AuthException(409,'در این دوره مسیر رفت یا برگشت به راننده جدا تخصیص یافته است و نرخ مستقل مسیر ثبت نشده؛ برای جلوگیری از محاسبه کامل مبلغ دانش‌آموز برای رانندگان مختلف، «فقط کارکرد ثبت‌شده» را انتخاب کنید.','DIRECTIONAL_ROUTE_ESTIMATE_UNSUPPORTED');
        }
        $approvedBasis=$estimateRequested&&!$reviewAuthorization?PayrollAuthorizedBasis::load($p,$aid,$from,$to):[];
        $requestedMembers=$includeMembers;
        if($approvedBasis)$includeMembers=true;
        $assignmentEvidence=$estimateRequested?PayrollHistoricalAssignments::load($p,$aid,$from,$to):[];
        foreach($startPreview['assignments']??[] as $key=>$evidence)$assignmentEvidence[$key]=$evidence;
        $temporaryAssignments=$estimateRequested?ServiceTemporaryDrivers::load($p,$aid,$from,$to):[];
        $temporaryPeriods=$temporaryAssignments?ServiceTemporaryDrivers::activePeriods($p,$aid,$from,$to):[];
        $extraDriverIds=[];
        foreach($temporaryAssignments as $records)foreach($records as $replacement)
            $extraDriverIds[(int)$replacement['temporary_driver_id']]=true;
        foreach($assignmentEvidence as $evidence)foreach($evidence['segments']??[] as $s)
            if((int)($s['driverId']??0)>0)$extraDriverIds[(int)$s['driverId']]=true;
        $extraDriverSql=$extraDriverIds?' OR d.id IN ('.implode(',',array_keys($extraDriverIds)).')':'';
        $q=$p->prepare('SELECT d.id,d.first_name,d.last_name,d.mobile,d.iban,d.bank_account,d.is_active AS driver_current_active,
          (SELECT COALESCE(SUM(w.amount),0) FROM driver_work w WHERE w.driver_id=d.id AND w.agency_id=d.agency_id AND w.work_date BETWEEN :wf AND :wt AND w.status<>\'cancelled\') earned,
          (SELECT COUNT(*) FROM driver_work w WHERE w.driver_id=d.id AND w.agency_id=d.agency_id AND w.work_date BETWEEN :cf AND :ct AND w.status<>\'cancelled\') recorded_work_count,
          '.DriverPaymentEvidence::direct('d.id','d.agency_id',':pf',':pt').' paid,
          '.DriverPaymentEvidence::ledger('d.id','d.agency_id',':lf',':lt').' ledger_paid,
          '.DriverPaymentEvidence::advances('d.id','d.agency_id',':apf',':apt').' advance_paid,
          (SELECT COALESCE(SUM(s.agreed_amount),0) FROM services s WHERE s.driver_id=d.id AND s.agency_id=d.agency_id AND s.is_active=1) agreed,
          (SELECT COALESCE(SUM(st.driver_base_monthly),0)
             FROM services s
             JOIN service_students ss ON ss.service_id=s.id
             JOIN students st ON st.id=ss.student_id AND st.agency_id=s.agency_id
             WHERE s.driver_id=d.id AND s.agency_id=d.agency_id AND s.is_active=1 AND s.status=\'active\' AND st.is_active=1) assigned_monthly_base,
          (SELECT COUNT(*)
             FROM services s
             JOIN service_students ss ON ss.service_id=s.id
             JOIN students st ON st.id=ss.student_id AND st.agency_id=s.agency_id
             WHERE s.driver_id=d.id AND s.agency_id=d.agency_id AND s.is_active=1 AND s.status=\'active\' AND st.is_active=1) assigned_student_count
          FROM drivers d WHERE d.agency_id=:a AND (d.is_active=1'.$extraDriverSql.') ORDER BY d.last_name,d.first_name');
        $q->execute(['a'=>$aid,'wf'=>$from,'wt'=>$to,'cf'=>$from,'ct'=>$to,'pf'=>$from,'pt'=>$to,'lf'=>$from,'lt'=>$to,'apf'=>$from,'apt'=>$to]);$rows=$q->fetchAll();
        $driverContracts=[];
        if($estimateRequested){
            $contracts=$p->prepare("SELECT id,party_id,start_date,end_date FROM contracts
                WHERE agency_id=? AND party_type='driver' AND status='active' AND party_id IS NOT NULL
                ORDER BY party_id,start_date,id");
            $contracts->execute([$aid]);
            foreach($contracts->fetchAll(PDO::FETCH_ASSOC) as $contract)
                $driverContracts[(int)$contract['party_id']][]=$contract;
        }
        $adjustmentCash=FinalizedPayrollSettlement::period($p,$aid,$from,$to);
        $knownDrivers=array_fill_keys(array_map('intval',array_column($rows,'id')),true);
        $recordedBases=[];
        $workBasisReady=DriverDeductionPolicy::workBasisSchemaReady($p);
        if($workBasisReady){
            $work=$p->prepare("SELECT driver_id,COALESCE(SUM(CASE WHEN amount_basis='driver_share' THEN 0 ELSE amount END),0) AS deductible,
                SUM(CASE WHEN amount_basis NOT IN ('gross_before_deductions','driver_share') THEN 1 ELSE 0 END) AS unknown_count
                FROM driver_work WHERE agency_id=? AND work_date BETWEEN ? AND ? AND status<>'cancelled' GROUP BY driver_id");
            $work->execute([$aid,$from,$to]);
            foreach($work->fetchAll(\PDO::FETCH_ASSOC) as $row)$recordedBases[(int)$row['driver_id']]=$row;
        }
        // Use date-scoped signed vehicle-class rates in assignment estimates
        // only. Recorded driver_work and approved payroll remain immutable.
        $rateHistory=[];$ratePreviewMatched=[];
        if(VehicleClassSchema::exists($p)){
            $rateQuery=$p->prepare("SELECT rp.subject_id,rp.service_id,rp.id,rp.effective_date,
                    rp.old_monthly_irr,rp.new_monthly_irr,rp.fee_source,ch.decision_snapshot,ch.driver_id AS rate_driver_id
                FROM vehicle_class_rate_periods rp
                JOIN vehicle_class_changes ch ON ch.id=rp.change_id
                    AND ch.agency_id=rp.agency_id AND ch.update_driver_pay=1
                WHERE rp.agency_id=? AND rp.subject_type='driver_pay'
                ORDER BY rp.subject_id,rp.service_id,rp.effective_date,rp.id");
            $rateQuery->execute([$aid]);
            $periods=$rateQuery->fetchAll(\PDO::FETCH_ASSOC);
            if($estimateRequested)$periods=PayrollHistoricalRates::overlay($p,$aid,$periods);
            foreach($periods as $period){
                $id=(int)$period['id'];
                if(isset($startPreview['rates'][$id])&&(int)$period['rate_driver_id']===$startPreview['driverId']&&
                    (int)$period['service_id']===$startPreview['rateServiceId']&&(int)$period['subject_id']===$startPreview['rateStudentId']){
                    $rate=$startPreview['rates'][$id];
                    $period['old_monthly_irr']=$rate['oldMonthlyIrr'];$period['new_monthly_irr']=$rate['newMonthlyIrr'];
                    $ratePreviewMatched['rate:'.$id]=true;
                }
                $rateHistory[(int)$period['subject_id'].':'.(int)$period['service_id']][]=$period;
            }
        }
        // Signed individual discounts affect estimates only; recorded work and
        // approved payroll remain immutable. Driver and parent bases are separate.
        $distanceOverlays=$estimateRequested?FinancialReconstructionService::distanceRateOverlays($p,$aid,$from,$to):[];
        $discountHistory=[];
        if($estimateRequested&&StudentDiscountSchema::exists($p)){
            $dq=$p->prepare("SELECT d.student_id,e.service_id,e.driver_id,d.rate_milli_percent,
                d.effective_from,d.effective_to
                FROM student_discounts d JOIN student_discount_financial_effects e
                  ON e.discount_id=d.id AND e.agency_id=d.agency_id AND e.event_type='create'
                WHERE d.agency_id=? AND d.status<>'cancelled' AND d.apply_to_driver=1
                  AND d.effective_from<=? AND d.effective_to>?
                ORDER BY d.student_id,d.effective_from,d.id");
            $dq->execute([$aid,$to,$from]);
            foreach($dq->fetchAll(PDO::FETCH_ASSOC) as $entry){
                $discountHistory[(int)$entry['student_id'].':'.(int)$entry['service_id'].':'.(int)$entry['driver_id']][]=$entry;
            }
        }
        // A current assignment is not a dated ledger. Never project a full
        // historical month across a driver change without a signed day split.
        $driverChangesByService=[];
        if($estimateRequested){
            $wholeChangesOnly=PartialDriverChanges::wholeServicePredicate($p,'dc');
            $changed=$p->prepare("SELECT dc.id,dc.service_id,dc.reviewed_at,dc.old_driver_id,dc.new_driver_id
                FROM driver_changes dc
                JOIN services sv ON sv.id=dc.service_id AND sv.agency_id=dc.agency_id
                WHERE dc.agency_id=? AND dc.status='approved'
                  AND dc.reviewed_at>=? $wholeChangesOnly
                ORDER BY dc.service_id,dc.reviewed_at,dc.id");
            $changed->execute([$aid,$from]);
            foreach($changed->fetchAll(\PDO::FETCH_ASSOC) as $change){
                // Changes after the reporting period also prove that the
                // current driver cannot be assumed to have served that month.
                $driverChangesByService[(int)$change['service_id']][]=$change;
            }
        }
        $hasActualServiceDates=PayrollAssignmentDates::schemaReady($p);
        // Transfer events prove membership boundaries, not historical tariff amounts.
        // Load once per period; never infer the former rate from the destination cache.
        $closedTransfers=[];
        if($estimateRequested&&SchoolServiceChangeCenter::schemaReady($p)){
            $q=$p->prepare("SELECT service_id,student_id,effective_from FROM school_service_change_events
                WHERE agency_id=? AND status='applied' AND event_type IN ('transfer','school_transfer')
                  AND effective_from>=?");
            $q->execute([$aid,$from]);
            foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $event)
                $closedTransfers[$event['service_id'].':'.$event['student_id'].':'.$event['effective_from']]=true;
        }
        $multiplyAssigned=[];
        if($estimateRequested){
            // Detect real day overlap even when either historical service was
            // disabled or detached. Undated current memberships remain unsafe.
            if($hasActualServiceDates){
                $overlap=$p->prepare("SELECT DISTINCT a.student_id
                    FROM service_assignment_effective_dates a
                    JOIN service_assignment_effective_dates b
                      ON b.agency_id=a.agency_id AND b.student_id=a.student_id AND b.id>a.id
                    WHERE a.agency_id=? AND a.effective_from<=? AND b.effective_from<=?
                      AND (a.effective_to IS NULL OR a.effective_to>=?)
                      AND (b.effective_to IS NULL OR b.effective_to>=?)
                      AND (a.effective_to IS NULL OR a.effective_to>=b.effective_from)
                      AND (b.effective_to IS NULL OR b.effective_to>=a.effective_from)");
                $overlap->execute([$aid,$to,$to,$from,$from]);
                $multiplyAssigned=array_fill_keys(array_map('intval',$overlap->fetchAll(\PDO::FETCH_COLUMN)),true);
            }
            $duplicates=$p->prepare("SELECT ss.student_id
                FROM service_students ss
                JOIN services sv ON sv.id=ss.service_id
                JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id
                WHERE sv.agency_id=? AND sv.is_active=1 AND sv.status='active' AND st.is_active=1 ".
                ($hasActualServiceDates?"AND (NOT EXISTS (
                    SELECT 1 FROM service_assignment_effective_dates ad
                    WHERE ad.agency_id=sv.agency_id AND ad.service_id=sv.id AND ad.student_id=ss.student_id
                ) OR EXISTS (
                    SELECT 1 FROM service_assignment_effective_dates ad
                    WHERE ad.agency_id=sv.agency_id AND ad.service_id=sv.id AND ad.student_id=ss.student_id
                      AND ad.effective_to IS NULL
                ))":"")."
                GROUP BY ss.student_id HAVING COUNT(DISTINCT sv.id)>1");
            $duplicates->execute([$aid]);
            $multiplyAssigned+=array_fill_keys(array_map('intval',$duplicates->fetchAll(\PDO::FETCH_COLUMN)),true);
        }
        $actualDateSelect=$hasActualServiceDates?',sad.effective_from AS actual_service_start,
            (SELECT MAX(oldad.effective_to) FROM service_assignment_effective_dates oldad
                WHERE oldad.agency_id=sv.agency_id AND oldad.service_id=sv.id AND oldad.student_id=st.id
                  AND oldad.effective_to IS NOT NULL) AS last_service_end,
            (SELECT MAX(oldad.effective_from) FROM service_assignment_effective_dates oldad
                WHERE oldad.agency_id=sv.agency_id AND oldad.service_id=sv.id AND oldad.student_id=st.id
                  AND oldad.effective_to IS NOT NULL) AS closed_service_start,
            (SELECT COUNT(*) FROM service_assignment_effective_dates oldad
                WHERE oldad.agency_id=sv.agency_id AND oldad.service_id=sv.id AND oldad.student_id=st.id
                  AND oldad.effective_to IS NOT NULL) AS closed_service_count,
            EXISTS(SELECT 1 FROM service_assignment_effective_dates oldad
                WHERE oldad.agency_id=sv.agency_id AND oldad.student_id=st.id
                  AND oldad.effective_to IS NOT NULL) AS has_closed_assignment':',NULL AS actual_service_start,NULL AS last_service_end,NULL AS closed_service_start,0 AS closed_service_count,0 AS has_closed_assignment';
        $actualDateJoin=$hasActualServiceDates?' LEFT JOIN service_assignment_effective_dates sad ON sad.agency_id=sv.agency_id AND sad.service_id=sv.id AND sad.student_id=st.id AND sad.effective_to IS NULL':'';
        // Historical membership remains reportable after current assignment is
        // removed. UNION prevents duplicates when the member is still active.
        $closedPreviewId=(int)($startPreview['closedPeriodId']??0);
        $closedPreview=null;$closedPreviewUnion='';
        if($closedPreviewId>0&&$hasActualServiceDates&&$estimateRequested){
            $q=$p->prepare('SELECT service_id,student_id,effective_from,effective_to FROM service_assignment_effective_dates
                WHERE agency_id=? AND id=? AND effective_to IS NOT NULL');
            $q->execute([$aid,$closedPreviewId]);$closedPreview=$q->fetch(PDO::FETCH_ASSOC);
            if($closedPreview){
                // Scoped, server-resolved identifiers; include the selected
                // detached row even if its old start falls after this month.
                $closedPreviewUnion=' UNION SELECT '.(int)$closedPreview['service_id'].','.(int)$closedPreview['student_id'];
            }
        }
        $memberJoin=$hasActualServiceDates?' JOIN (
            SELECT service_id,student_id FROM service_students
            UNION
            SELECT service_id,student_id FROM service_assignment_effective_dates
              WHERE agency_id=? AND effective_from<=? AND (effective_to IS NULL OR effective_to>=?)'.$closedPreviewUnion.'
          ) ss ON ss.service_id=sv.id'
          :' JOIN service_students ss ON ss.service_id=sv.id';
        $details=$p->prepare("SELECT sv.id AS service_id,sv.driver_id,sv.title,sv.code,sv.fee_source,sv.created_at AS service_created_at,sv.is_active AS service_current_active,
            st.id AS student_id,st.first_name AS student_first_name,st.last_name AS student_last_name,st.created_at AS student_created_at,st.monthly_fee,st.driver_base_monthly,st.fee_source AS student_fee_source,st.tariff_distance_km,st.school_id,st.tariff_vehicle_class,
            dr.first_name AS driver_first_name,dr.last_name AS driver_last_name,
            dr.is_active AS driver_active,dr.status AS driver_status,
            vh.id AS vehicle_id,vh.is_active AS vehicle_active,
            vh.model AS vehicle_model,vh.plate AS vehicle_plate,vh.tariff_vehicle_class AS vehicle_class".$actualDateSelect."
            FROM services sv".$memberJoin."
            JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id AND st.is_active=1
            LEFT JOIN drivers dr ON dr.id=sv.driver_id AND dr.agency_id=sv.agency_id
            LEFT JOIN vehicles vh ON vh.id=dr.vehicle_id AND vh.agency_id=sv.agency_id".$actualDateJoin."
            WHERE sv.agency_id=? AND
              ((sv.is_active=1 AND sv.status='active') OR ".($hasActualServiceDates&&$estimateRequested?"
                EXISTS(SELECT 1 FROM service_assignment_effective_dates hist
                  WHERE hist.agency_id=sv.agency_id AND hist.service_id=sv.id
                    AND hist.student_id=st.id AND hist.effective_from<='$to'
                    AND hist.effective_to>='$from')":($hasActualServiceDates?"
                (sv.is_active=1 AND EXISTS(SELECT 1 FROM service_assignment_effective_dates hist
                  WHERE hist.agency_id=sv.agency_id AND hist.service_id=sv.id
                    AND hist.student_id=st.id AND hist.effective_from<='$to'
                    AND hist.effective_to>='$from'))":"0")).")
            ORDER BY sv.id,st.id");
        $details->execute($hasActualServiceDates?[$aid,$to,$from,$aid]:[$aid]);$tariffEvidenceCache=[];$transitionHistoryCache=[];$servicesMap=[];$conflicts=[];$previewMatched=$ratePreviewMatched;
        foreach($details->fetchAll(\PDO::FETCH_ASSOC) as $member){
            $serviceId=(int)$member['service_id'];
            $studentId=(int)$member['student_id'];
            // A documented future first assignment does not belong to this period.
            // Never suppress unresolved transfers or closed historical periods.
            $actualStart=$member['actual_service_start']??null;
            $previewKey=$serviceId.':'.$studentId;
            if($startPreview!==null && !$closedPreviewId && isset($startPreview['starts'][$previewKey]) &&
                (int)$member['driver_id']===$startPreview['driverId']){
                $actualStart=$startPreview['starts'][$previewKey];$previewMatched[$previewKey]=true;
            }
            if($actualStart!==null && $actualStart!=='' && !self::validDate((string)$actualStart))
                throw new AuthException(409,'تاریخ شروع واقعی سرویس معتبر نیست.','INVALID_SERVICE_START_DATE');
            $changes=$driverChangesByService[$serviceId]??[];
            // A single closed period can be prorated through its last served
            // day. A resumed service is monthly-estimate eligible only when
            // its documented membership rows cover every day without a gap.
            $lastServiceEnd=$member['last_service_end']??null;
            $closedCount=(int)($member['closed_service_count']??0);
            $actualEnd=null;
            if($estimateRequested && !$changes && ($actualStart===null||$actualStart==='') && $closedCount===1){
                $actualStart=(string)$member['closed_service_start'];
                $actualEnd=(string)$lastServiceEnd;
            }
            if($closedPreview&&$actualEnd!==null&&$closedCount===1&&!$changes&&
                (int)$closedPreview['service_id']===$serviceId&&(int)$closedPreview['student_id']===$studentId&&
                $closedPreview['effective_from']===$actualStart&&$closedPreview['effective_to']===$actualEnd&&
                (int)$member['driver_id']===$startPreview['driverId']&&isset($startPreview['starts'][$previewKey])){
                $proposed=$startPreview['starts'][$previewKey];
                if($proposed>$actualEnd)throw new AuthException(422,'شروع بعد از پایان خدمت مجاز نیست.','SERVICE_END_BEFORE_START');
                $actualStart=$proposed;$previewMatched[$previewKey]=true;
            }
            $hasCurrentAssignment=($member['actual_service_start']??null)!==null &&
                (string)$member['actual_service_start']!=='';
            $needsMembershipReview=$estimateRequested && !$changes && $lastServiceEnd!==null &&
                ($closedCount>1 || ($hasCurrentAssignment && $lastServiceEnd>=$from && $actualStart<=$to));
            $membershipCoverage=false;
            if($needsMembershipReview){
                $membershipQuery=$p->prepare('SELECT service_id,effective_from,effective_to
                    FROM service_assignment_effective_dates
                    WHERE agency_id=? AND service_id=? AND student_id=?
                      AND effective_from<? AND (effective_to IS NULL OR effective_to>=?)
                    ORDER BY effective_from');
                $membershipQuery->execute([$aid,$serviceId,$studentId,
                    EffectiveDatedFinancialTimeline::next($to),$from]);
                $membershipCoverage=EffectiveDatedFinancialTimeline::assignmentsCoverPeriod(
                    $membershipQuery->fetchAll(PDO::FETCH_ASSOC),$from,$to);
                if($membershipCoverage){
                    // Adjacent documented periods are continuous service. A
                    // stop on the 3rd and a restart on the 4th still covers
                    // the whole month; price it once across that full window.
                    $actualStart=$from;$actualEnd=$to;
                }
            }
            if($needsMembershipReview&&!$membershipCoverage){
                $conflicts[]=[
                    'studentId'=>$studentId,
                    'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                    'driverId'=>(int)($member['driver_id']??0),
                    'driverName'=>trim((string)$member['driver_first_name'].' '.(string)$member['driver_last_name']),
                    'serviceId'=>$serviceId,'serviceName'=>(string)$member['title'],
                    'vehicleName'=>trim((string)$member['vehicle_model'].' '.(string)$member['vehicle_plate']),
                    'vehicleClass'=>$member['vehicle_class']===null?null:(int)$member['vehicle_class'],
                    'reasonCode'=>'HISTORICAL_SERVICE_DAYS_UNVERIFIED',
                    'reason'=>'خدمت این دانش‌آموز در تاریخ مستند خاتمه یافته است؛ برآورد حقوق کل ماه مجاز نیست.',
                    'severity'=>'blocking','effectiveDate'=>$lastServiceEnd,
                    'recordedBasis'=>$member['driver_base_monthly'],
                    'suggestedAction'=>'کارکرد واقعی تا تاریخ پایان و روزهای بدون خدمت یا جایگزینی راننده را مستند کنید.'
                ];
                continue;
            }
            if($estimateRequested && $actualStart!==null && $actualStart!=='' && $actualStart>$to &&
                empty($member['has_closed_assignment']) && !$changes && !isset($multiplyAssigned[$studentId]))continue;
            if($estimateRequested && !$changes && $actualEnd!==null && $actualEnd<$from && !isset($multiplyAssigned[$studentId]))continue;
            $vehicleIssue=PayrollDataHealth::vehicleIssue($member);
            if($estimateRequested&&$vehicleIssue!==null){
                $conflicts[]=[
                    'studentId'=>$studentId,
                    'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                    'driverId'=>(int)($member['driver_id']??0),
                    'driverName'=>trim((string)$member['driver_first_name'].' '.(string)$member['driver_last_name']),
                    'serviceId'=>$serviceId,'serviceName'=>(string)$member['title'],
                    'vehicleName'=>trim((string)$member['vehicle_model'].' '.(string)$member['vehicle_plate']),
                    'vehicleClass'=>$member['vehicle_class']===null?null:(int)$member['vehicle_class'],
                    'reasonCode'=>$vehicleIssue['code'],
                    'field'=>$vehicleIssue['field'],
                    'reason'=>$vehicleIssue['message'],
                    'severity'=>'blocking','effectiveDate'=>$from,
                    'recordedBasis'=>$member['driver_base_monthly'],
                    'suggestedAction'=>$vehicleIssue['suggestedAction'],
                    'source'=>$vehicleIssue['source'],
                    'attribution'=>$vehicleIssue['attribution']
                ];
                continue;
            }
            if($member['driver_id']===null)continue;
            $currentDriver=(int)$member['driver_id'];$serviceKey=$serviceId.':'.$currentDriver;
            if(!isset($servicesMap[$serviceKey]))$servicesMap[$serviceKey]=[
                'service_id'=>$serviceId,'driver_id'=>$member['driver_id'],
                'title'=>$member['title'],'code'=>$member['code'],
                'fee_source'=>$member['fee_source'],'student_count'=>0,'monthly_gross'=>0];
            $history=array_values(array_filter(
                $rateHistory[$studentId.':'.$serviceId]??[],
                static fn(array $rate): bool=>(int)$rate['rate_driver_id']===(int)$member['driver_id']
            ));
            if($estimateRequested && isset($multiplyAssigned[$studentId])){
                $conflicts[]=[
                    'studentId'=>$studentId,
                    'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                    'driverId'=>(int)$member['driver_id'],
                    'driverName'=>trim((string)$member['driver_first_name'].' '.(string)$member['driver_last_name']),
                    'serviceId'=>$serviceId,'serviceName'=>(string)$member['title'],
                    'vehicleName'=>trim((string)$member['vehicle_model'].' '.(string)$member['vehicle_plate']),
                    'vehicleClass'=>$member['vehicle_class']===null?null:(int)$member['vehicle_class'],
                    'reasonCode'=>'DUPLICATE_ACTIVE_SERVICE_ASSIGNMENT',
                    'reason'=>'دانش‌آموز هم‌زمان در چند سرویس فعال ثبت شده و مبنای حقوق قابل تفکیک نیست.',
                    'severity'=>'blocking','effectiveDate'=>$from,
                    'recordedBasis'=>$member['driver_base_monthly'],
                    'suggestedAction'=>'تخصیص‌های فعال دانش‌آموز را بررسی و مبنای جداگانه هر خدمت را مستند کنید.'
                ];
                continue;
            }
            // A signed historical distance correction is service-scoped.
            // Retain its documented withholding source even if the current
            // destination later changes its fee source.
            if($estimateRequested&&$actualEnd!==null&&$history){
                foreach($history as $signed){
                    $decision=json_decode((string)($signed['decision_snapshot']??'{}'),true);
                    if(($decision['source']??'')==='student_distance'&&!empty($decision['historical'])){
                        $member['student_fee_source']=$signed['fee_source'];
                        $lo=max($from,(string)$actualStart);$hi=min($to,$actualEnd);
                        $member['tariff_distance_km']=$hi<$signed['effective_date']?(int)$decision['oldDistanceKm']:
                            ($lo>=$signed['effective_date']?(int)$decision['input']['distanceKm']:null);
                    }
                }
            }
            // Approval timestamp is evidence of a reassignment, not an
            // authoritative effective date for daily salary apportionment.
            // An exact-period documentary split may supersede ambiguous historic
            // assignment only. Current records and signed source rates are untouched.
            $evidence=$assignmentEvidence[$previewKey]??null;
            $segments=null;
            $substitutes=$temporaryAssignments[$previewKey]??[];
            $distanceOverlay=$distanceOverlays[$studentId.':'.$serviceId.':'.$currentDriver]??[];
            if($distanceOverlay){
                if($actualEnd===null||$changes||$evidence||$substitutes||!$history)
                    throw new AuthException(409,'سوابق خدمت پس از بازسازی مسافت تغییر کرده است.','HISTORICAL_DISTANCE_OVERLAY_CONFLICT');
                foreach($distanceOverlay as $o)if($o['from']<$actualStart||$o['to']>EffectiveDatedFinancialTimeline::next($actualEnd))
                    throw new AuthException(409,'بازه بازسازی با تخصیص مستند فعلی تطبیق ندارد.','HISTORICAL_DISTANCE_OVERLAY_CONFLICT');
                $history=HistoricalDistanceTimeline::overlayDriverRates($history,$distanceOverlay);
                $member['student_fee_source']=$distanceOverlay[0]['feeSource'];
                // A month spanning independent distance/class intervals has
                // no single historical distance; report it as mixed/unknown.
                $member['tariff_distance_km']=null;
            }
            if($estimateRequested&&$substitutes){
                $baseRate=$member['driver_base_monthly'];
                if($changes||$evidence||$history||
                   $baseRate===null||$baseRate===''||!is_numeric($baseRate)||(float)$baseRate<0){
                    $conflicts[]=[
                        'studentId'=>$studentId,
                        'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                        'driverId'=>$currentDriver,'serviceId'=>$serviceId,
                        'serviceName'=>$member['title'],'reasonCode'=>'TEMPORARY_DRIVER_RECONCILIATION_REQUIRED',
                        'reason'=>'جایگزینی موقت با تغییر دیگر راننده، تعرفه تاریخی یا مبنای حقوق ناقص هم‌زمان شده است.',
                        'severity'=>'blocking','effectiveDate'=>$from,
                        'suggestedAction'=>'پیش از تأیید حقوق، اسناد تاریخی نرخ و تخصیص رانندگان را در ویزارد مغایرت‌گیری بررسی کنید.'
                    ];
                    continue;
                }
                try{
                    $segments=ServiceTemporaryDrivers::segments($from,$to,
                        $temporaryPeriods[$previewKey]??[],$substitutes,$currentDriver,(int)round((float)$baseRate));
                    foreach($segments as $period){
                        if($period['driverId']>0&&!isset($knownDrivers[(int)$period['driverId']]))
                            throw new AuthException(409,'راننده تاریخی در بانک شرکت وجود ندارد.','TEMPORARY_DRIVER_NOT_FOUND');
                    }
                }catch(AuthException $e){
                    $conflicts[]=[
                        'studentId'=>$studentId,
                        'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                        'driverId'=>$currentDriver,'serviceId'=>$serviceId,
                        'serviceName'=>$member['title'],'reasonCode'=>$e->codeName,
                        'reason'=>$e->getMessage(),'severity'=>'blocking','effectiveDate'=>$from,
                        'suggestedAction'=>'بازه‌های شروع و خاتمه خدمت و مدارک جایگزینی موقت را اصلاح کنید.'
                    ];
                    continue;
                }
            }
            if($segments===null&&$estimateRequested&&$changes&&$evidence&&(int)$evidence['current_driver_id']===$currentDriver&&
                hash_equals(PayrollHistoricalAssignments::sourceHash($currentDriver,$actualStart,$changes),(string)$evidence['source_hash'])){
                $allowed=array_values(array_filter(PayrollHistoricalAssignments::allowedDriverIds($currentDriver,$changes),
                    static fn($id)=>isset($knownDrivers[$id])));
                try{
                    $timeline=$transitionHistoryCache[$serviceId]??=ServiceDriverTransitions::history($p,$aid,$serviceId);
                    $segments=PayrollHistoricalAssignments::normalize($from,$to,$actualStart,$allowed,$evidence['segments'],$currentDriver,$timeline);
                }
                catch(AuthException $e){if($e->status!==422)throw $e;}
            }
            // Automatically allocate only handovers with both dated membership and
            // signed, continuous rate evidence. Legacy undated changes still require review.
            if($segments===null&&$estimateRequested&&$changes&&!$evidence&&!$substitutes&&$hasActualServiceDates){
                $timeline=$transitionHistoryCache[$serviceId]??=ServiceDriverTransitions::history($p,$aid,$serviceId);
                $allRates=$rateHistory[$studentId.':'.$serviceId]??[];
                if($timeline&&count($timeline)===count($changes)&&$allRates){
                    $q=$p->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
                        WHERE agency_id=? AND service_id=? AND student_id=? AND effective_from<=?
                        AND (effective_to IS NULL OR effective_to>=?) ORDER BY effective_from');
                    $q->execute([$aid,$serviceId,$studentId,$to,$from]);
                    $segments=PayrollHistoricalAssignments::fromDatedRates($from,$to,$currentDriver,$changes,$timeline,
                        $q->fetchAll(PDO::FETCH_ASSOC),$allRates);
                }
            }
            // Applied reconstructions are the authoritative historical day
            // split. They replace only estimates, never posted payroll or work.
            if($segments===null&&$estimateRequested&&!$substitutes&&!$distanceOverlay
                &&FinancialReconstructionService::schemaReady($p)){
                $segments=FinancialReconstructionService::payrollSegments(
                    $p,$aid,$serviceId,$studentId,$from,$to);
            }
            if($segments!==null){
                // A signed handover carries the historical fee source. A
                // later student edit cannot convert a former driver share
                // into gross (or exempt a previously deductible amount).
                // A mixed stream needs explicit segment-level reconciliation.
                if($changes&&!$substitutes){
                    $signed=$rateHistory[$studentId.':'.$serviceId]??[];
                    if($signed){
                        $sources=array_values(array_unique(array_column($signed,'fee_source')));
                        if(count($sources)!==1||!in_array($sources[0],ServicePricing::SOURCES,true)){
                            $conflicts[]=['studentId'=>$studentId,'driverId'=>$currentDriver,'serviceId'=>$serviceId,
                                'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                                'serviceName'=>$member['title'],'reasonCode'=>'HISTORICAL_TRANSFER_DEDUCTION_BASIS_REQUIRED',
                                'reason'=>'مبنای کسورات در دوره‌های تاریخی تغییر کرده است؛ تفکیک مستند سهم و ناخالص لازم است.',
                                'severity'=>'blocking','effectiveDate'=>$from,
                                'suggestedAction'=>'مبنای مالی هر بازه تغییر راننده را بررسی و مستند کنید.'];
                            continue;
                        }
                        $member['student_fee_source']=$sources[0];
                    }
                }
                $discounts=[];
                foreach($segments as $segment){
                    $did=$segment['driverId'];
                    if($did)$discounts[$did]=$discountHistory[$studentId.':'.$serviceId.':'.$did]??[];
                }
                $amounts=PayrollHistoricalAssignments::amounts($segments,$periodDays,$discounts);
                // Retain the zero-entitlement estimate for the current driver
                // (do not fall back to recorded work); never count phantom students.
                if(!isset($amounts[$currentDriver]))$amounts[$currentDriver]=['amount'=>0,'discount'=>0,'days'=>0];
                foreach($amounts as $did=>$amount){
                    $key=$serviceId.':'.$did;
                    if(!isset($servicesMap[$key]))$servicesMap[$key]=[
                        'service_id'=>$serviceId,'driver_id'=>$did,'title'=>$member['title'],'code'=>$member['code'],
                        'fee_source'=>$member['fee_source'],'student_count'=>0,'monthly_gross'=>0];
                    if($amount['days']>0){
                        $servicesMap[$key]['student_count']++;
                        if($includeMembers)$servicesMap[$key]['members'][]=self::payrollMember($member)+['periodGross'=>(int)$amount['amount'],'feeSource'=>(string)$member['student_fee_source'],'activeDays'=>(int)$amount['days'],'periodDiscount'=>(int)$amount['discount']];
                    }
                    $servicesMap[$key]['monthly_gross']+=$amount['amount'];
                    $servicesMap[$key]['deductible_gross']=($servicesMap[$key]['deductible_gross']??0)+
                        DriverDeductionPolicy::deductibleBasis((float)$amount['amount'],(string)$member['student_fee_source']);
                    $servicesMap[$key]['student_discount_irr']=($servicesMap[$key]['student_discount_irr']??0)+$amount['discount'];
                    $servicesMap[$key]['historical_assignment']=true;
                }
                if(isset($startPreview['assignments'][$previewKey]))$previewMatched['assignment:'.$previewKey]=true;
                continue;
            }
            $driverContract=null;
            $contractRows=array_values(array_filter($driverContracts[$currentDriver]??[],static function(array $contract)use($from,$to):bool{
                $start=$contract['start_date']??null;$end=$contract['end_date']??null;
                if(!is_string($start)||!self::validDate($start)||($end!==null&&!self::validDate((string)$end)))return true;
                return $start<=$to&&($end===null||(string)$end>=$from);
            }));
            if($estimateRequested&&!$changes&&!$substitutes&&$contractRows){
                if(count($contractRows)!==1||!is_string($contractRows[0]['start_date'])||!self::validDate($contractRows[0]['start_date'])||
                    ($contractRows[0]['end_date']!==null&&!self::validDate((string)$contractRows[0]['end_date']))){
                    $conflicts[]=[
                        'studentId'=>$studentId,'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                        'driverId'=>$currentDriver,'driverName'=>trim((string)$member['driver_first_name'].' '.(string)$member['driver_last_name']),
                        'serviceId'=>$serviceId,'serviceName'=>(string)$member['title'],
                        'reasonCode'=>'DRIVER_CONTRACT_PERIOD_AMBIGUOUS',
                        'reason'=>'قرارداد فعال راننده برای این دوره یکتا و دارای تاریخ شروع و پایان معتبر نیست؛ برآورد حقوق با ۳۰ روز انجام نشد.',
                        'severity'=>'blocking','effectiveDate'=>$from,'recordedBasis'=>$member['driver_base_monthly'],
                        'suggestedAction'=>'قراردادهای فعال راننده را بررسی کنید و فقط قرارداد معتبر این دوره را با تاریخ‌های درست فعال نگه دارید.'
                    ];
                    continue;
                }
                $driverContract=$contractRows[0];
                if((string)$driverContract['start_date']>$to||($driverContract['end_date']!==null&&(string)$driverContract['end_date']<$from))continue;
                if($actualStart===null||$actualStart===''||(string)$actualStart<(string)$driverContract['start_date'])
                    $actualStart=(string)$driverContract['start_date'];
                if($driverContract['end_date']!==null&&($actualEnd===null||(string)$actualEnd>(string)$driverContract['end_date']))
                    $actualEnd=(string)$driverContract['end_date'];
            }
            if($driverContract!==null){
                $contractLo=max($from,(string)$driverContract['start_date'],(string)($actualStart?:$driverContract['start_date']));
                $contractHi=min($to,(string)($driverContract['end_date']??$to),(string)($actualEnd??$to));
                $servicesMap[$serviceKey]['driver_contract_start']=(string)$driverContract['start_date'];
                $servicesMap[$serviceKey]['driver_contract_end']=$driverContract['end_date'];
                $servicesMap[$serviceKey]['driver_contract_days']=$contractLo<=$contractHi
                    ?EffectiveDatedFinancialTimeline::days($contractLo,EffectiveDatedFinancialTimeline::next($contractHi)):0;
            }
            // Creation time is only a signal of missing legacy evidence, never the actual start.
            $createdInOrAfterPeriod=($actualStart===null||$actualStart==='') &&
                (substr((string)$member['student_created_at'],0,10)>$from ||
                 substr((string)$member['service_created_at'],0,10)>$from);
            if($estimateRequested && ($changes||$createdInOrAfterPeriod)){
                $reasonCode=$changes?'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED':'HISTORICAL_SERVICE_DAYS_UNVERIFIED';
                $reason=$changes
                    ?'راننده این سرویس تغییر کرده است؛ تاریخچه تخصیص برای برآورد کل ماه کافی نیست.'
                    :'تاریخ واقعی آغاز خدمت ثبت نشده است؛ تاریخ ورود اطلاعات پس از شروع دوره است و به معنای شروع خدمت نیست.';
                $conflicts[]=[
                    'studentId'=>$studentId,
                    'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                    'driverId'=>(int)$member['driver_id'],
                    'driverName'=>trim((string)$member['driver_first_name'].' '.(string)$member['driver_last_name']),
                    'serviceId'=>$serviceId,
                    'serviceName'=>(string)$member['title'],
                    'vehicleName'=>trim((string)$member['vehicle_model'].' '.(string)$member['vehicle_plate']),
                    'vehicleClass'=>$member['vehicle_class']===null?null:(int)$member['vehicle_class'],
                    'reasonCode'=>$reasonCode,'reason'=>$reason,'severity'=>'blocking',
                    'effectiveDate'=>$changes?substr((string)$changes[0]['reviewed_at'],0,10):max(substr((string)$member['student_created_at'],0,10),substr((string)$member['service_created_at'],0,10)),
                    'recordedBasis'=>$member['driver_base_monthly'],
                    'suggestedAction'=>'برای این دوره از کارکرد ثبت‌شده و مستند استفاده کنید؛ برآورد کامل ماه با تخصیص جاری مجاز نیست.'
                ];
                continue;
            }
            if(isset($startPreview['basis'][$previewKey])&&$currentDriver===$startPreview['driverId']&&!$history){
                $member['driver_base_monthly']=$startPreview['basis'][$previewKey];$previewMatched['basis:'.$previewKey]=true;
            }
            // A transferred or disabled former service must not inherit the
            // destination's mutable student rate, even if the former service
            // is still active for its other members.
            $historicalTransfer=$estimateRequested&&$actualEnd!==null&&
                isset($closedTransfers[$serviceId.':'.$studentId.':'.$actualEnd]);
            $archiveBasis=null;
            if($historicalTransfer){
                if(!$history){
                    $lo=max($from,(string)$actualStart);$hi=min($to,$actualEnd);
                    if($lo>$hi)continue;
                    $archiveBasis=HistoricalAssignmentTariffArchive::payrollBasis($p,$aid,$studentId,$serviceId,
                        $currentDriver,(string)$actualStart,$lo,$hi);
                    if($archiveBasis!==null){
                        $member['driver_base_monthly']=$archiveBasis['driverMonthly'];
                        $member['student_fee_source']=$archiveBasis['feeSource'];
                        $member['tariff_distance_km']=$archiveBasis['distanceKm'];
                        $member['tariff_vehicle_class']=$archiveBasis['vehicleClass'];
                    }
                }else{
                    $sources=array_values(array_unique(array_column($history,'fee_source')));
                    if(count($sources)!==1||!in_array($sources[0],ServicePricing::SOURCES,true))
                        throw new AuthException(409,'منبع کسورات نرخ‌های تاریخی انتقال یکسان نیست؛ تطبیق مالی لازم است.','HISTORICAL_TRANSFER_DEDUCTION_BASIS_REQUIRED');
                    $member['student_fee_source']=$sources[0];
                }
            }
            if($estimateRequested && ($historicalTransfer||(int)$member['service_current_active']!==1) && !$history && $archiveBasis===null){
                $conflicts[]=[
                    'studentId'=>$studentId,'driverId'=>$currentDriver,'serviceId'=>$serviceId,
                    'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                    'serviceName'=>$member['title'],'reasonCode'=>'HISTORICAL_SERVICE_RATE_UNVERIFIED',
                    'reason'=>'خدمت سرویس قبلی مستند است اما نرخ تاریخی آن ثبت نشده است؛ نرخ سرویس مقصد قابل استفاده نیست.',
                    'severity'=>'blocking','effectiveDate'=>$from,
                    'suggestedAction'=>'نرخ تاریخی سرویس را با اسناد معتبر بازسازی کنید.'
                ];
                continue;
            }
            $currentBasisValid=$member['driver_base_monthly']!==null
                && $member['driver_base_monthly']!==''
                && is_numeric($member['driver_base_monthly'])
                && (float)$member['driver_base_monthly']>=0;
            // An approved, signed rate history is a valid independent source
            // even when the legacy current-rate field was never backfilled.
            $historyBasisValid=count($history)>0;
            $previousRate=null;
            foreach($history as $period){
                if(!is_numeric($period['old_monthly_irr'])||!is_numeric($period['new_monthly_irr'])
                    ||(float)$period['old_monthly_irr']<0||(float)$period['new_monthly_irr']<0
                    ||($previousRate!==null && (int)$period['old_monthly_irr']!==$previousRate)){
                    // A rate series with a discontinuity cannot be silently
                    // blended; it may reflect a later manual override.
                    $historyBasisValid=false;
                    break;
                }
                $previousRate=(int)$period['new_monthly_irr'];
            }
            if($estimateRequested && (($history && !$historyBasisValid) || (!$history && !$currentBasisValid))){
                $conflicts[]=[
                    'studentId'=>$studentId,
                    'studentName'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
                    'driverId'=>(int)$member['driver_id'],
                    'driverName'=>trim((string)$member['driver_first_name'].' '.(string)$member['driver_last_name']),
                    'serviceId'=>$serviceId,
                    'serviceName'=>(string)$member['title'],
                    'vehicleName'=>trim((string)$member['vehicle_model'].' '.(string)$member['vehicle_plate']),
                    'vehicleClass'=>$member['vehicle_class']===null?null:(int)$member['vehicle_class'],
                    'reasonCode'=>$history?'INVALID_HISTORIC_DRIVER_RATE':(($member['fee_source']??'')==='taxi'?'VEHICLE_RATE_MISSING':'DRIVER_BASE_MONTHLY_REQUIRED'),
                    'reason'=>$history?'دوره تاریخی نرخ توافقی راننده دارای مبلغ نامعتبر است.':(($member['fee_source']??'')==='taxi'?'مبنای مستقل حق سرویس راننده از تعرفه یا تخصیص رسمی به پرونده منتقل نشده است.':'مبنای ماهانه حقوق راننده ثبت نشده یا نامعتبر است.'),
                    'severity'=>'blocking',
                    'effectiveDate'=>$from,
                    'recordedBasis'=>$member['driver_base_monthly'],
                    'suggestedAction'=>'مبنای توافقی حقوق راننده را در اطلاعات مالی دانش‌آموز و سرویس بررسی کنید.'
                ];
                continue;
            }
            $base=$currentBasisValid?(int)round((float)$member['driver_base_monthly']):0;
            $activeDays=$periodDays;
            $effectiveRateStart=$actualStart!==null&&$actualStart!==''?max($from,(string)$actualStart):$from;
            $effectiveRateEnd=$actualEnd===null?$to:min($to,$actualEnd);
            $monthly=$base;
            // A proven actual start replaces the record creation timestamp.
            // Sum signed daily fractions over the full accounting denominator,
            // not a rounded average multiplied by the number of served days.
            if($estimateRequested){
                if($effectiveRateStart>$effectiveRateEnd)continue;
                $activeDays=EffectiveDatedFinancialTimeline::days($effectiveRateStart,
                    EffectiveDatedFinancialTimeline::next($effectiveRateEnd));
                $monthly=MoneyRoundingPolicy::roundFinal(VehicleClassEffectiveDates::exactPeriodRate(
                    $effectiveRateStart,$effectiveRateEnd,$base,$history,$periodDays));
            }
            $individualDiscount=0;
            if($estimateRequested){
                foreach($discountHistory[$studentId.':'.$serviceId.':'.(int)$member['driver_id']]??[] as $discount){
                    $lo=max($from,(string)$discount['effective_from'],(string)($actualStart?:$from));
                    $hi=min($effectiveRateEnd,(new \DateTimeImmutable((string)$discount['effective_to']))->modify('-1 day')->format('Y-m-d'));
                    if($lo>$hi)continue;
                    $individualDiscount+=StudentDiscountMath::driverPeriodDiscount($lo,$hi,$periodDays,$base,$history,(int)$discount['rate_milli_percent']);
                }
            }
            if($individualDiscount>$monthly)throw new AuthException(409,'تخفیف راننده از مبنای سرویس بیشتر است.','DISCOUNT_FINANCIAL_RECONCILIATION_REQUIRED');
            $servicesMap[$serviceKey]['student_count']++;
            $evidence=null;
            if(($includeMembers||$estimateRequested)&&$member['student_fee_source']==='taxi'){
                $evidence=$historicalTransfer?null:self::payrollTariffEvidence($p,$aid,$member,$history,$activeDays,$periodDays,$individualDiscount,$tariffEvidenceCache);
                $servicesMap[$serviceKey]['tariff_count']=($servicesMap[$serviceKey]['tariff_count']??0)+1;
                if($evidence===null)$servicesMap[$serviceKey]['tariff_missing']=true;
                else foreach($evidence as $field=>$value)
                    $servicesMap[$serviceKey]['tariff_totals'][$field]=($servicesMap[$serviceKey]['tariff_totals'][$field]??0)+$value;
            }
            if($includeMembers)$servicesMap[$serviceKey]['members'][]=self::payrollMember($member)+['periodGross'=>$monthly-$individualDiscount,'feeSource'=>(string)$member['student_fee_source'],'activeDays'=>$activeDays??$periodDays,'periodDiscount'=>$individualDiscount,'tariffEvidence'=>$evidence];
            $servicesMap[$serviceKey]['monthly_gross']+=$monthly-$individualDiscount;
            $servicesMap[$serviceKey]['deductible_gross']=($servicesMap[$serviceKey]['deductible_gross']??0)+
                DriverDeductionPolicy::deductibleBasis((float)($monthly-$individualDiscount),(string)$member['student_fee_source']);
            $servicesMap[$serviceKey]['student_discount_irr']=($servicesMap[$serviceKey]['student_discount_irr']??0)+$individualDiscount;
        }
        $byDriver=[];
        foreach($servicesMap as $service){
            if($estimateRequested&&(int)$service['student_count']===0&&empty($service['historical_assignment']))continue;
            $byDriver[(int)$service['driver_id']][]=$service;
        }
        $overrides=$filter['serviceDays']??[];
        if(is_string($overrides))$overrides=json_decode($overrides,true);
        if(!is_array($overrides)||count($overrides)>1000)
            throw new AuthException(422,'روزهای کارکرد سرویس معتبر نیست.','INVALID_SERVICE_DAYS');
        foreach($overrides as $serviceId=>$days){
            if(!ctype_digit((string)$serviceId)||!is_numeric($days)||floor((float)$days)!==(float)$days||(int)$days<0||(int)$days>30)
                throw new AuthException(422,'روزهای کارکرد هر سرویس باید عدد صحیح بین صفر تا ۳۰ باشد.','INVALID_SERVICE_DAYS');
        }
        foreach($byDriver as $services)foreach($services as $service){
            $serviceId=(int)$service['service_id'];
            if(isset($service['driver_contract_start'])&&array_key_exists($serviceId,$overrides)&&(int)$overrides[$serviceId]!==30)
                throw new AuthException(422,'تاریخ قرارداد راننده از قبل در سهم هر دانش‌آموز اعمال شده است؛ تغییر جداگانه روزهای سرویس موجب محاسبه تکراری می‌شود.','DRIVER_CONTRACT_DAYS_LOCKED');
        }
        $rows=array_values(array_filter($rows,static fn($row)=>(int)$row['driver_current_active']===1||!empty($byDriver[(int)$row['id']])));
        $policyRates=DriverDeductionPolicy::rates($aid);
        foreach($rows as &$r){
            $tariffTotals=array_fill_keys(['parent','driver','supervision','coordination','overhead','insurance','certificate','difference'],0);$tariffKnown=true;$tariffCount=0;
            $serviceRows=[];$monthlyGross=0;$proratedGross=0;$monthlyDeductible=0;$proratedDeductible=0;
            foreach($byDriver[(int)$r['id']]??[] as $service){
                $serviceId=(int)$service['service_id'];
                $days=array_key_exists($serviceId,$overrides)?(int)$overrides[$serviceId]:30;
                if(!empty($service['historical_assignment'])&&$days!==30)
                    throw new AuthException(422,'روزهای تخصیص تاریخی مستند هستند و نباید دوباره تعدیل شوند.','HISTORICAL_ASSIGNMENT_DAYS_LOCKED');
                $amount=(int)round((float)$service['monthly_gross']);
                $prorated=ServiceFinancialBasis::prorate($amount,$days);
                $deductible=(int)round((float)($service['deductible_gross']??0));
                $periodDeductible=ServiceFinancialBasis::prorate($deductible,$days);
                $monthlyGross+=$amount;$proratedGross+=$prorated;
                $monthlyDeductible+=$deductible;$proratedDeductible+=$periodDeductible;
                if(!empty($service['historical_assignment']))$tariffKnown=false;
                $tariffCount+=(int)($service['tariff_count']??0);
                if(!empty($service['tariff_missing'])||($days!==30&&!empty($service['tariff_count'])))$tariffKnown=false;
                foreach($service['tariff_totals']??[] as $field=>$value)$tariffTotals[$field]+=$value;
                $serviceRows[]=['serviceId'=>$serviceId,'title'=>$service['title'],
                  'code'=>$service['code'],'studentCount'=>(int)$service['student_count'],
                  'feeSource'=>$service['fee_source'],'monthlyGross'=>$amount,
                  'days'=>$days,'earnedGross'=>$prorated,'deductibleGross'=>$periodDeductible,'historicalAssignment'=>!empty($service['historical_assignment']),
                  'driverContractStart'=>$service['driver_contract_start']??null,
                  'driverContractEnd'=>$service['driver_contract_end']??null,
                  'driverContractDays'=>$service['driver_contract_days']??null,
                  'studentDiscountIrr'=>ServiceFinancialBasis::prorate((int)($service['student_discount_irr']??0),$days)];
                if($includeMembers){
                    $members=$service['members']??[];$allocated=0;$cumulative=0;$deductibleCumulative=0;$deductibleAllocated=0;
                    foreach($members as &$m){
                        $cumulative+=(int)$m['periodGross'];
                        $next=ServiceFinancialBasis::prorate($cumulative,$days);
                        $m['earnedGross']=$next-$allocated;$allocated=$next;
                        $deductibleCumulative+=(int)DriverDeductionPolicy::deductibleBasis((float)$m['periodGross'],$m['feeSource']);
                        $nextDeductible=ServiceFinancialBasis::prorate($deductibleCumulative,$days);
                        $m['deductibleGross']=$nextDeductible-$deductibleAllocated;$deductibleAllocated=$nextDeductible;
                        $m['serviceDays']=$days;
                    }unset($m);
                    $serviceRows[count($serviceRows)-1]['members']=$members;
                }
            }
            $r['tariff_disclosure']=['status'=>!$estimateRequested||!$serviceRows?'unavailable':(!$tariffKnown?'incomplete':($tariffCount?'verified':'not_applicable')),
                'amounts'=>$estimateRequested&&$serviceRows&&$tariffKnown?$tariffTotals:null,
                'basis'=>'parent_tariff_not_payroll_withholding'];
            $r['service_details']=$serviceRows;
            $r['assigned_monthly_base']=$monthlyGross;
            $gross=(float)$r['earned'];
            $r['recorded_earned']=$gross;
            // Current assignments do not describe historical service dates. This
            // explicit, single-month estimate is never written to driver_work.
            $canEstimate=$estimateRequested && count($serviceRows)>0;
            if($canEstimate){
                $gross=(float)$proratedGross;
                $r['earned']=$gross;
            }
            $r['calculation_basis']=$canEstimate?'current_service_days_from_student_parent_fees':'recorded_driver_work'; // Legacy API enum; actual basis is driver_base_monthly.
            $r['estimate_requires_confirmation']=$canEstimate;
            $r['missing_work_records']=(int)$r['recorded_work_count']===0;
            $r['estimated_monthly_gross']=(float)$r['assigned_monthly_base'];
            $recordedBasis=$recordedBases[(int)$r['id']]??null;
            $r['recorded_unknown_basis_count']=$workBasisReady?(int)($recordedBasis['unknown_count']??0):(int)$r['recorded_work_count'];
            $r['recorded_basis_review_required']=!$canEstimate&&$r['recorded_unknown_basis_count']>0;
            $recordedDeductible=$workBasisReady?(float)($recordedBasis['deductible']??0):$gross;
            $deductions=DriverDeductionPolicy::settlement($gross,$canEstimate?$proratedDeductible:$recordedDeductible,$policyRates);
            $r=array_merge($r,$deductions);
            $r['historical_adjustment_settlement_irr']=$adjustmentCash[(int)$r['id']]??0;
            $r['total_cash_paid_irr']=(float)$r['paid']+(float)$r['ledger_paid'];
            $r['paid']=$r['total_cash_paid_irr']-$r['historical_adjustment_settlement_irr'];
            $r['gross_earned']=$gross;
            // Informational reconciliation ONLY: active assignments are a current
            // monthly reference, not historical work performed in this date range.
            // Never replace driver_work earnings or mutate approved payroll snapshots.
            $assignedMonthly=(float)$r['assigned_monthly_base'];
            $r['assigned_monthly_net']=DriverDeductionPolicy::settlement($assignedMonthly,$monthlyDeductible,$policyRates)['net_earned'];
            $r['work_vs_assigned_monthly_delta']=(float)$r['recorded_earned']-$assignedMonthly;
            $r['reconciliation_basis']='current_active_assignments_monthly_vs_recorded_period_work';
            $r['reconciliation_requires_review']=abs((float)$r['recorded_earned']-$assignedMonthly)>=1;
            $r['balance']=$deductions['net_earned']-$r['paid'];
        }unset($r);
        // Unknown historic ownership can understate a former driver's total,
        // even when the current-driver group alone shows the conflict.
        foreach($conflicts as &$conflict)
            $conflict['affectedDriverIds']=PayrollDataHealth::affectedDriverIds($conflict,
                $driverChangesByService[(int)$conflict['serviceId']]??[]);
        unset($conflict);
        if($approvedBasis&&!$conflicts){
            // A proposed or newly documented assignment can invalidate an
            // earlier authorization. Keep the authorization immutable and
            // report a blocking conflict rather than aborting remediation.
            try{
                $rows=PayrollAuthorizedBasis::apply($rows,$approvedBasis);
            }catch(AuthException $e){
                if($e->codeName!=='AUTHORIZED_PAYROLL_BASIS_STALE')throw $e;
                $conflicts=PayrollAuthorizedBasis::staleConflicts($rows,$approvedBasis);
                if(!$conflicts)throw $e;
            }
            if(!$requestedMembers)foreach($rows as &$row){
                foreach($row['service_details'] as &$service)unset($service['members']);
                unset($service);
            }unset($row);
        }
        if($startPreview!==null)return ['items'=>$rows,'conflicts'=>$conflicts,'previewMatched'=>$previewMatched];
        // Parallel policy verification is strictly observational. Production
        // settlement, invoices, drafts, and approval rules remain unchanged
        // until the independently sourced 129-driver fixture passes the gate.
        if($estimateRequested && !$conflicts && getenv('PAYROLL_ENGINE_SHADOW')==='true'){
            try{
                $shadow=PayrollShadowMode::probeOperational($rows);
                $summary=$shadow['summary'];
                error_log('[ServiceYar][payroll_shadow] '.json_encode([
                    'agency'=>$aid,'from'=>$from,'to'=>$to,
                    'observed'=>$summary['drivers'],'skipped'=>$summary['skipped'],
                    'unexplained'=>$summary['unexplained'],
                    'intentional_policy_changes'=>$summary['intentional_policy_changes'],
                    'can_promote'=>false
                ],JSON_THROW_ON_ERROR));
            }catch(\Throwable $error){
                error_log('[ServiceYar][payroll_shadow] diagnostic failure: '.get_class($error));
            }
        }
        if($conflicts){
            // Normalize every failure into a stable UI/API validation contract.
            foreach($conflicts as &$conflict){
                $conflict['code']=(string)($conflict['reasonCode']??'UNKNOWN');
                $conflict['entityId']=(int)($conflict['serviceId']??0);
                $conflict['field']=$conflict['field']??null;
                $conflict['blocking']=true;
                $conflict['attribution']=$conflict['attribution']??'undetermined';
            }
            unset($conflict);
            $invalidDriverIds=[];
            foreach($conflicts as $conflict)
                foreach($conflict['affectedDriverIds'] as $id)$invalidDriverIds[$id]=true;
            $partial=[];
            foreach($rows as $row){
                if(isset($invalidDriverIds[(int)$row['id']])||empty($row['service_details']))continue;
                $partial[]=[
                    'driverId'=>(int)$row['id'],
                    'driverName'=>trim((string)$row['first_name'].' '.(string)$row['last_name']),
                    'grossRials'=>(float)$row['gross_earned'],
                    'netRials'=>(float)$row['net_earned'],
                    'serviceCount'=>count($row['service_details']),
                    'provisional'=>true
                ];
            }
            throw new AuthException(409,'مبنای حقوق برخی دانش‌آموزان برای برآورد معتبر نیست؛ موارد را بررسی کنید.','DRIVER_BASE_MONTHLY_REQUIRED',[
                'period'=>['from'=>$from,'to'=>$to],
                'summary'=>['total'=>count($conflicts),'blocking'=>count($conflicts),'provisionalDrivers'=>count($partial)],
                'conflicts'=>$conflicts,'groups'=>PayrollDataHealth::groups($conflicts),'provisionalDrivers'=>$partial
            ]);
        }
        return ['items'=>$rows,'from'=>$from,'to'=>$to,'calculationMode'=>$estimateRequested?'assignment_estimate':'recorded','estimatedOnly'=>$estimateRequested,'estimatedWarning'=>'برآورد بر اساس تخصیص‌های جاری و دوره‌های تاریخ‌دار نرخ خودرو است؛ سوابق کارکرد و اسناد قطعی تغییر نمی‌کنند. روزهای واقعی سرویس را پیش از تأیید کنترل کنید.'];
    }

    /** Current quote is evidence only when both stored monetary bases agree; never reconstruct historical components from today's rate. */
    private static function payrollTariffEvidence(\PDO $p,int $aid,array $m,array $history,int $days,int $periodDays,int $discount,array &$cache):?array
    {
        if($m['student_fee_source']!=='taxi'||$history||$days!==$periodDays||$discount!==0)return null;
        $key=$m['school_id'].':'.$m['tariff_vehicle_class'].':'.$m['tariff_distance_km'];
        if(!array_key_exists($key,$cache)){
            try{$cache[$key]=TaxiOrganizationTariffs::quoteStudent($p,$aid,(int)$m['school_id'],$m['tariff_vehicle_class'],$m['tariff_distance_km']);}
            catch(AuthException $e){if($e->status!==422)throw $e;$cache[$key]=null;}
        }
        $q=$cache[$key];if(!$q||(int)$q['driverMonthly']!==(int)$m['driver_base_monthly']||(int)$q['parentMonthly']!==(int)$m['monthly_fee'])return null;
        $c=$q['parentComponents'];
        return ['parent'=>(int)$q['parentMonthly'],'driver'=>(int)$q['driverMonthly'],
            'supervision'=>(int)$c['supervisionParentShare'],'coordination'=>(int)$c['coordinationParentShare'],
            'overhead'=>(int)$c['overheadParentShare'],'insurance'=>(int)$c['insuranceParentShare'],
            'certificate'=>(int)$c['certificateParentShare'],'difference'=>(int)$c['tariffOverrideDifference']+(int)$c['roundingAdjustment']];
    }

    private static function payrollMember(array $member):array
    {
        $distance=$member['tariff_distance_km']??null;
        return ['id'=>(int)$member['student_id'],'name'=>trim((string)$member['student_first_name'].' '.(string)$member['student_last_name']),
            'distanceKm'=>is_numeric($distance)&&(float)$distance>=0?(float)$distance:null];
    }

    /** Rates are agency-specific; defaults apply when no policy has been saved. */
    public static function driverDeductions(float $gross, int $agencyId=0): array
    {
        return DriverDeductionPolicy::calculate(
            $gross,
            $agencyId>0?DriverDeductionPolicy::rates($agencyId):DriverDeductionPolicy::DEFAULTS
        );
    }

    public static function range(array $q): array
    {
        $from=(string)($q['from']??date('Y-m-01'));$to=(string)($q['to']??date('Y-m-t'));
        if(!self::validDate($from)||!self::validDate($to)||$from>$to)throw new AuthException(422,'بازه تاریخ معتبر انتخاب کنید.','VALIDATION_ERROR');return [$from,$to];
    }

    public static function ledgerReport(int $uid,int $aid,array $filter): array
    {
        $p=self::scope($uid,$aid,'finance.view');[$from,$to]=self::range($filter);
        $partyType=(string)($filter['partyType']??'');
        if(!in_array($partyType,['','student','driver'],true))
            throw new AuthException(422,'نوع طرف حساب نامعتبر است.','VALIDATION_ERROR');
        $driverIdRaw=$filter['driverId']??'';$driverId=null;
        if($driverIdRaw!==''){
            if($partyType!=='driver'||!is_scalar($driverIdRaw)||!ctype_digit((string)$driverIdRaw)||(int)$driverIdRaw<1)
                throw new AuthException(422,'فیلتر راننده معتبر نیست.','VALIDATION_ERROR');
            $driverId=(int)$driverIdRaw;DomainService::party($p,$aid,'driver',$driverId);
        }
        $partyClauses=[];$params=['a1'=>$aid,'f1'=>$from,'t1'=>$to,'a2'=>$aid,'f2'=>$from,'t2'=>$to,'a3'=>$aid,'f3'=>$from,'t3'=>$to,
            'name_a1'=>$aid,'name_a2'=>$aid,'name_a3'=>$aid,'name_a4'=>$aid,'name_a5'=>$aid];
        if($partyType!==''){$partyClauses[]='entries.party_type=:party_type';$params['party_type']=$partyType;}
        if($driverId!==null){$partyClauses[]='entries.party_id=:driver_id';$params['driver_id']=$driverId;}
        $partyFilter=$partyClauses?' WHERE '.implode(' AND ',$partyClauses):'';
        $q=$p->prepare('SELECT entries.party_type,entries.party_id,
          CAST(COALESCE(SUM(entries.receipt_amount),0) AS DECIMAL(30,2)) receipts,
          CAST(COALESCE(SUM(entries.payment_amount),0) AS DECIMAL(30,2)) payments,
          CAST(COALESCE(SUM(entries.driver_salary_paid),0) AS DECIMAL(30,2)) driver_salary_paid,
          CAST(COALESCE(SUM(entries.driver_advance_paid),0) AS DECIMAL(30,2)) driver_advance_paid,
          CAST(COALESCE(SUM(entries.driver_unclassified_paid),0) AS DECIMAL(30,2)) driver_unclassified_paid,
          CASE entries.party_type
            WHEN \'student\' THEN (SELECT CONCAT_WS(\' \',st.first_name,st.last_name) FROM students st WHERE st.id=entries.party_id AND st.agency_id=:name_a1)
            WHEN \'driver\' THEN (SELECT CONCAT_WS(\' \',dr.first_name,dr.last_name) FROM drivers dr WHERE dr.id=entries.party_id AND dr.agency_id=:name_a2)
            WHEN \'school\' THEN (SELECT sc.name FROM schools sc WHERE sc.id=entries.party_id AND sc.agency_id=:name_a3)
            WHEN \'agency\' THEN (SELECT ag.name FROM agencies ag WHERE ag.id=entries.party_id AND ag.id=:name_a4)
            WHEN \'invoice\' THEN (SELECT i.title FROM invoices i WHERE i.id=entries.party_id AND i.agency_id=:name_a5)
            ELSE NULL END party_name
        FROM (
          SELECT party_type,party_id,CASE WHEN direction=\'receipt\' THEN amount ELSE 0 END receipt_amount,
            CASE WHEN direction=\'payment\' THEN amount ELSE 0 END payment_amount,0 driver_salary_paid,0 driver_advance_paid,
            CASE WHEN party_type=\'driver\' AND direction=\'payment\' THEN amount ELSE 0 END driver_unclassified_paid
          FROM ledger_entries WHERE agency_id=:a1 AND is_active=1 AND entry_date BETWEEN :f1 AND :t1
          UNION ALL SELECT COALESCE(i.party_type,\'invoice\'),COALESCE(i.party_id,i.id),p.amount,0,0,0,0 FROM payments p JOIN invoices i ON i.id=p.invoice_id AND i.agency_id=p.agency_id WHERE p.agency_id=:a2 AND p.payment_date BETWEEN :f2 AND :t2
          UNION ALL SELECT \'driver\',driver_id,0,amount,
            CASE WHEN payment_type=\'salary_payment\' THEN amount ELSE 0 END,
            CASE WHEN payment_type=\'advance\' THEN amount ELSE 0 END,0
          FROM driver_payments WHERE agency_id=:a3 AND payment_date BETWEEN :f3 AND :t3
        ) entries'.$partyFilter.' GROUP BY entries.party_type,entries.party_id ORDER BY entries.party_type,entries.party_id');
        $q->execute($params);$items=$q->fetchAll(PDO::FETCH_ASSOC);$receipts='0';$payments='0';$salaryPaid='0';$advancePaid='0';$unclassifiedPaid='0';
        foreach($items as &$item){
            $item['net']=DecimalSum::subtract((string)$item['receipts'],(string)$item['payments']);
            $receipts=DecimalSum::add($receipts,(string)$item['receipts']);$payments=DecimalSum::add($payments,(string)$item['payments']);
            $salaryPaid=DecimalSum::add($salaryPaid,(string)$item['driver_salary_paid']);
            $advancePaid=DecimalSum::add($advancePaid,(string)$item['driver_advance_paid']);
            $unclassifiedPaid=DecimalSum::add($unclassifiedPaid,(string)$item['driver_unclassified_paid']);
        }
        unset($item);
        $driverBalances=[];$driverBalanceTotals=['driverCredit'=>null,'driverDebit'=>null,'fullyDocumented'=>false,'driverCount'=>0];
        if($partyType==='driver'){
            $reviewSql=DriverPaymentEvidence::reviewSql($aid);
            $balanceFilter=$driverId===null?'':' AND d.id=:balance_driver';
            $balanceQuery=$p->prepare("SELECT d.id driver_id,CONCAT_WS(' ',d.first_name,d.last_name) driver_name,
                COALESCE(r.approved_periods,0) approved_periods,COALESCE(r.approved_salary,0) approved_salary,
                COALESCE(r.snapshot_paid,0) snapshot_paid,COALESCE(r.ordinary_paid,0) ordinary_paid,
                COALESCE(r.adjustment_net,0) adjustment_net,COALESCE(r.adjustment_settled,0) adjustment_settled,
                COALESCE(r.unallocated_cash,0) unallocated_cash,COALESCE(r.review_state,'no_approved_period') review_state,
                r.documented_balance
                FROM drivers d LEFT JOIN ($reviewSql) r ON r.id=d.id
                WHERE d.agency_id=:balance_agency$balanceFilter ORDER BY d.last_name,d.first_name,d.id");
            $balanceParams=['balance_agency'=>$aid];if($driverId!==null)$balanceParams['balance_driver']=$driverId;
            $balanceQuery->execute($balanceParams);$driverBalances=$balanceQuery->fetchAll(PDO::FETCH_ASSOC);
            $balanceByDriver=[];$credit='0';$debit='0';$fullyDocumented=true;
            foreach($driverBalances as &$balance){
                $balance['driver_id']=(int)$balance['driver_id'];$raw=$balance['documented_balance'];
                if($balance['review_state']!=='documented_scope_only'||$raw===null){
                    $balance['driver_credit']=null;$balance['driver_debit']=null;$fullyDocumented=false;
                }elseif(str_starts_with((string)$raw,'-')){
                    $balance['driver_credit']='0';$balance['driver_debit']=substr((string)$raw,1);
                    $debit=DecimalSum::add($debit,$balance['driver_debit']);
                }else{
                    $balance['driver_credit']=(string)$raw;$balance['driver_debit']='0';
                    $credit=DecimalSum::add($credit,$balance['driver_credit']);
                }
                $balanceByDriver[$balance['driver_id']]=$balance;
            }
            unset($balance);
            foreach($items as &$item)if($item['party_type']==='driver'&&isset($balanceByDriver[(int)$item['party_id']])){
                $balance=$balanceByDriver[(int)$item['party_id']];
                $item['driver_balance_state']=$balance['review_state'];$item['driver_documented_balance']=$balance['documented_balance'];
                $item['driver_credit']=$balance['driver_credit'];$item['driver_debit']=$balance['driver_debit'];
            }
            unset($item);
            $driverBalanceTotals=['driverCredit'=>$fullyDocumented?$credit:null,'driverDebit'=>$fullyDocumented?$debit:null,
                'fullyDocumented'=>$fullyDocumented,'driverCount'=>count($driverBalances)];
        }
        return ['items'=>$items,'from'=>$from,'to'=>$to,'partyType'=>$partyType,
            'driverBalances'=>$driverBalances,'driverBalanceTotals'=>$driverBalanceTotals,
            'driverBalanceScope'=>'مانده فقط در محدوده حقوق تأییدشده و پرداخت‌های مستند؛ دوره‌های نامطمئن نیازمند تطبیق‌اند.',
            'totals'=>['receipts'=>$receipts,'payments'=>$payments,'net'=>DecimalSum::subtract($receipts,$payments),
                'driverSalaryPaid'=>$salaryPaid,'driverAdvancePaid'=>$advancePaid,'driverUnclassifiedPaid'=>$unclassifiedPaid]];
    }

    public static function schoolReport(int $uid,int $aid): array
    {
        $p=self::scope($uid,$aid,'reports.view');Authorization::requirePermission($uid,'schools.view');
        $q=$p->prepare('SELECT sc.id,sc.code,sc.name,sc.shift,sc.school_type,COUNT(st.id) students,SUM(CASE WHEN st.service_status=\'assigned\' THEN 1 ELSE 0 END) assigned,COALESCE(SUM(st.monthly_fee),0) monthly_fees FROM schools sc LEFT JOIN students st ON st.school_id=sc.id AND st.agency_id=sc.agency_id AND st.is_active=1 WHERE sc.agency_id=:a AND sc.is_active=1 GROUP BY sc.id,sc.code,sc.name,sc.shift,sc.school_type ORDER BY sc.name');$q->execute(['a'=>$aid]);return ['items'=>$q->fetchAll()];
    }

    public static function serviceSchools(int $uid,int $aid,int $service): array
    {
        self::scope($uid,$aid,'services.view');DomainService::get($uid,$aid,'services',$service);$q=Connection::get()->prepare('SELECT sc.id,sc.name,sc.latitude,sc.longitude FROM service_schools ss JOIN schools sc ON sc.id=ss.school_id WHERE ss.service_id=:s AND sc.agency_id=:a ORDER BY sc.name');$q->execute(['s'=>$service,'a'=>$aid]);return $q->fetchAll();
    }

    public static function setServiceSchools(int $uid,int $aid,int $service,array $body): array
    {
        self::scope($uid,$aid,'services.manage');$ids=self::ids($body['schoolIds']??[]);
        return self::transaction(function(PDO $p)use($uid,$aid,$service,$ids){
            $q=$p->prepare('SELECT id FROM services WHERE id=:id AND agency_id=:a FOR UPDATE');$q->execute(['id'=>$service,'a'=>$aid]);if(!$q->fetchColumn())throw new AuthException(404,'سرویس پیدا نشد.','NOT_FOUND');
            foreach($ids as $id)DomainService::party($p,$aid,'school',$id);
            $q=$p->prepare('SELECT DISTINCT st.school_id FROM service_students ss JOIN students st ON st.id=ss.student_id WHERE ss.service_id=:s AND st.agency_id=:a');$q->execute(['s'=>$service,'a'=>$aid]);foreach($q->fetchAll(PDO::FETCH_COLUMN) as $school)if(!in_array((int)$school,$ids,true))throw new AuthException(409,'برای حذف این مدرسه، ابتدا تخصیص دانش‌آموزان آن را حذف کنید.','SCHOOL_MISMATCH');
            $p->prepare('DELETE FROM service_schools WHERE service_id=?')->execute([$service]);$q=$p->prepare('INSERT INTO service_schools(service_id,school_id) VALUES(?,?)');foreach($ids as $id)$q->execute([$service,$id]);$p->prepare('UPDATE services SET school_id=:school WHERE id=:id AND agency_id=:a')->execute(['school'=>$ids[0],'id'=>$service,'a'=>$aid]);self::audit($uid,$aid,'set_service_schools','services',$service);return ['schoolIds'=>$ids];
        });
    }

    public static function queueMessages(int $uid,int $aid,array $body): array
    {
        $p=self::scope($uid,$aid,'messages.manage');$type=(string)($body['recipientType']??'');$resource=['student'=>'students','driver'=>'drivers'][$type]??null;
        if(!$resource)throw new AuthException(422,'نوع گیرنده نامعتبر است.','VALIDATION_ERROR');
        Authorization::requirePermission($uid,$resource.'.view');$ids=self::ids($body['ids']??[]);$text=trim((string)($body['body']??''));
        if($text===''||strlen($text)>6000)throw new AuthException(422,'متن پیام را وارد کنید (حداکثر ۶۰۰۰ بایت).','VALIDATION_ERROR');
        self::transaction(function(PDO $p)use($aid,$uid,$type,$ids,$text){foreach($ids as $id){DomainService::party($p,$aid,$type,$id);DomainService::save($uid,$aid,'messages',['channel'=>'sms','recipientType'=>$type,'recipientId'=>$id,'body'=>$text,'status'=>'queued']);}});
        return ['queued'=>count($ids),'delivery'=>'pending_provider'];
    }

    public static function changeDriver(int $uid,int $aid,int $id,string $status,
        ?string $effectiveStart=null,?string $reason=null,?string $previousEnd=null,
        ?array $selectedStudentIds=null,?int $targetServiceId=null): array
    {
        self::scope($uid,$aid,'services.manage');
        if(!in_array($status,['approved','rejected'],true))
            throw new AuthException(422,'وضعیت نامعتبر است.','VALIDATION_ERROR');
        if($status==='approved'){
            if($effectiveStart===null||!self::validDate($effectiveStart)||
                $previousEnd===null||!self::validDate($previousEnd)||
                $previousEnd >= $effectiveStart || trim((string)$reason)==='' ||
                mb_strlen(trim((string)$reason))>350)
                throw new AuthException(422,'تاریخ آخرین خدمت راننده قبلی، شروع راننده جدید و علت تغییر باید مستقل و معتبر باشند.','DRIVER_CHANGE_EFFECTIVE_DATE_REQUIRED');
        }
        return self::transaction(function(PDO $p)use($uid,$aid,$id,$status,$effectiveStart,$reason,$previousEnd,$selectedStudentIds,$targetServiceId){
            // Consistent company-first lock order across service change center.
            $agencyLock=$p->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $agencyLock->execute([$aid]);$agencyLock->fetchColumn();
            $q=$p->prepare('SELECT * FROM driver_changes WHERE id=:id AND agency_id=:a FOR UPDATE');
            $q->execute(['id'=>$id,'a'=>$aid]);$row=$q->fetch();
            if(!$row)throw new AuthException(404,'درخواست پیدا نشد.','NOT_FOUND');
            if($row['status']!=='pending')throw new AuthException(409,'این درخواست قبلاً بررسی شده است.','ALREADY_REVIEWED');
            if($status==='approved'){
                Authorization::requirePermission($uid,'finance.manage');
                DomainService::party($p,$aid,'driver',(int)$row['new_driver_id']);
                $q=$p->prepare('SELECT driver_id FROM services WHERE id=:id AND agency_id=:a FOR UPDATE');
                $q->execute(['id'=>$row['service_id'],'a'=>$aid]);$driver=$q->fetchColumn();
                if($driver===false)throw new AuthException(404,'سرویس پیدا نشد.','NOT_FOUND');
                if((int)$driver!==(int)$row['old_driver_id'])
                    throw new AuthException(409,'راننده سرویس تغییر کرده است؛ درخواست جدید ثبت کنید.','STALE_DRIVER');
                $serviceId=(int)$row['service_id'];
                if(!PayrollAssignmentDates::schemaReady($p))
                    throw new AuthException(503,'ابتدا میگریشن ۰۱۷۲ تاریخ خدمت را اجرا کنید.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
                if(!ServiceDriverTransitions::schemaReady($p))
                    throw new AuthException(503,'ابتدا میگریشن ۰۱۸۴ مربوط به تاریخ تغییر راننده را اجرا کنید.','SERVICE_DRIVER_TRANSITION_SCHEMA_REQUIRED');
                $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
                if($effectiveStart>$today)
                    throw new AuthException(422,'شروع واقعی راننده جدید نمی‌تواند در آینده باشد.','FUTURE_DRIVER_CHANGE_DATE');
                $q=$p->prepare('SELECT student_id FROM service_students WHERE service_id=? ORDER BY student_id FOR UPDATE');
                $q->execute([$serviceId]);$studentIds=$q->fetchAll(PDO::FETCH_COLUMN);
                if(!$studentIds)throw new AuthException(409,'سرویس دانش‌آموزی ندارد.','EMPTY_SERVICE');
                if(ServiceTemporaryDrivers::schemaReady($p)){
                    $q=$p->prepare('SELECT id FROM service_student_temporary_drivers
                       WHERE agency_id=? AND service_id=? AND effective_to>=?
                       LIMIT 1 FOR UPDATE');
                    $q->execute([$aid,$serviceId,$previousEnd]);
                    if($q->fetchColumn())
                        throw new AuthException(409,'تغییر دائم راننده با دوره جایگزینی موقت دانش‌آموز تداخل دارد؛ تاریخ‌های خدمت و جانشینی را مغایرت‌گیری کنید.','TEMPORARY_DRIVER_HANDOVER_CONFLICT');
                }

                if($selectedStudentIds!==null){
                    $selected=PartialDriverChanges::validate($p,$aid,$row,$selectedStudentIds,
                        (int)($targetServiceId??0));
                    foreach($selected as $studentId){
                        $body=[
                            'type'=>'transfer','serviceId'=>$serviceId,
                            'targetServiceId'=>(int)$targetServiceId,
                            'studentId'=>$studentId,'from'=>$previousEnd,
                            'targetStart'=>$effectiveStart,
                            'reason'=>'تغییر راننده برای دانش‌آموزان منتخب؛ '.trim((string)$reason),
                            'cause'=>'driver_resignation'
                        ];
                        $preview=SchoolServiceChangeCenter::preview($uid,$aid,$body);
                        $event=SchoolServiceChangeCenter::apply($uid,$aid,$body+[
                            'requestKey'=>hash('sha256','partial_driver_change|'.$aid.'|'.$id.'|'.$studentId),
                            'confirmed'=>true,'previewFingerprint'=>$preview['previewFingerprint']
                        ]);
                        $p->prepare('INSERT INTO driver_change_student_transfers
                            (agency_id,driver_change_id,student_id,source_service_id,target_service_id,
                             last_old_service_date,first_new_service_date,service_change_event_id)
                             VALUES(?,?,?,?,?,?,?,?)')
                            ->execute([$aid,$id,$studentId,$serviceId,$targetServiceId,
                                $previousEnd,$effectiveStart,(int)$event['id']]);
                    }
                    $p->prepare('UPDATE driver_changes SET partial_transfer=1,target_service_id=?
                        WHERE id=? AND agency_id=?')->execute([$targetServiceId,$id,$aid]);
                }else{
                $check=$p->prepare('SELECT effective_from FROM service_assignment_effective_dates
                    WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL FOR UPDATE');
                $closed=$p->prepare('SELECT MAX(effective_to) FROM service_assignment_effective_dates
                    WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NOT NULL');
                foreach($studentIds as $studentId){
                    $check->execute([$aid,$serviceId,$studentId]);
                    $openStart=$check->fetchColumn();
                    if($openStart!==false){
                        PayrollAssignmentDates::endAt($p,$uid,$aid,$serviceId,(int)$studentId,$previousEnd,
                            'تغییر راننده؛ '.trim((string)$reason));
                    }else{
                        $closed->execute([$aid,$serviceId,$studentId]);
                        $lastClosed=$closed->fetchColumn();
                        if($lastClosed!==false && $lastClosed!==null && $lastClosed!==$previousEnd)
                            throw new AuthException(409,'آخرین روز خدمت قبلی با تاریخ خاتمه مستند تطابق ندارد.','DRIVER_CHANGE_END_MISMATCH');
                    }
                    PayrollAssignmentDates::record($p,$uid,$aid,$serviceId,(int)$studentId,$effectiveStart,
                        'شروع خدمت راننده جایگزین؛ '.trim((string)$reason));
                }
                ServiceDriverTransitions::record($p,$uid,$aid,$row,$previousEnd,$effectiveStart,trim((string)$reason));
                // The driver relation is the authoritative current vehicle link.
                // Keep generated service titles and physical capacity in sync.
                $q=$p->prepare("SELECT sv.title,sv.status,sv.capacity,sv.fee_source,
                    CONCAT_WS(' ',od.first_name,od.last_name) AS old_name,
                    CONCAT_WS(' ',nd.first_name,nd.last_name) AS new_name,
                    nd.status AS driver_status,nd.is_active AS driver_active,
                    v.id AS vehicle_id,v.capacity AS vehicle_capacity,v.tariff_vehicle_class AS vehicle_class
                    FROM services sv
                    JOIN drivers od ON od.id=? AND od.agency_id=sv.agency_id
                    JOIN drivers nd ON nd.id=? AND nd.agency_id=sv.agency_id
                    LEFT JOIN vehicles v ON v.id=nd.vehicle_id AND v.agency_id=sv.agency_id AND v.is_active=1
                    WHERE sv.id=? AND sv.agency_id=? FOR UPDATE");
                $q->execute([$row['old_driver_id'],$row['new_driver_id'],$serviceId,$aid]);
                $identity=$q->fetch(PDO::FETCH_ASSOC);
                if(!$identity)throw new AuthException(409,'اطلاعات راننده جایگزین معتبر نیست.','INVALID_DRIVER');
                $capacity=(int)$identity['capacity'];
                if($identity['status']==='active' && ((int)$identity['driver_active']!==1 || $identity['driver_status']!=='active' || !$identity['vehicle_id']))
                    throw new AuthException(422,'راننده جایگزین باید فعال و دارای خودروی فعال باشد.','REPLACEMENT_VEHICLE_REQUIRED');
                if($identity['vehicle_id']){
                    $capacity=(int)$identity['vehicle_capacity'];
                    if($capacity<count($studentIds))throw new AuthException(409,'ظرفیت خودروی راننده جدید برای دانش‌آموزان سرویس کافی نیست.','CAPACITY_EXCEEDED');
                }
                $title=(string)$identity['title'];
                $suffix=' - '.trim((string)$identity['old_name']);
                if($suffix!==' - '&&str_ends_with($title,$suffix))
                    $title=mb_substr(substr($title,0,-strlen($suffix)).' - '.trim((string)$identity['new_name']),0,200);
                $p->prepare('UPDATE services SET driver_id=?,title=?,capacity=? WHERE id=? AND agency_id=?')
                    ->execute([$row['new_driver_id'],$title,$capacity,$serviceId,$aid]);
                VehicleClassChangeWorkflow::applyDriverHandover($p,$uid,$aid,$serviceId,
                    (int)$row['old_driver_id'],(int)$row['new_driver_id'],$effectiveStart,$id);
                }
            }
            $p->prepare('UPDATE driver_changes SET status=:s,reviewed_by=:u,reviewed_at=CURRENT_TIMESTAMP
                WHERE id=:id AND agency_id=:a')->execute(['s'=>$status,'u'=>$uid,'id'=>$id,'a'=>$aid]);
            self::audit($uid,$aid,'driver_change_'.$status,'driver_changes',$id);
            $datedPayroll=$status==='approved'?PayrollDatedTariffPolicy::reconcile($p,$uid,$aid):[];
            return ['status'=>$status,'actualServiceStart'=>$status==='approved'?$effectiveStart:null,
                'datedPayroll'=>$datedPayroll,
                'previousServiceEnd'=>$status==='approved'?$previousEnd:null,
                'partialTransfer'=>$status==='approved'&&$selectedStudentIds!==null,
                'targetServiceId'=>$selectedStudentIds!==null?$targetServiceId:null,
                'selectedStudentCount'=>$selectedStudentIds!==null?count($selectedStudentIds):0];
        });
    }

    public static function grouping(int $uid,int $aid,array $filter): array
    {
        $p=self::scope($uid,$aid,'services.view');Authorization::requirePermission($uid,'students.view');$school=(int)($filter['schoolId']??0);DomainService::party($p,$aid,'school',$school);
        $capacity=(int)($filter['capacity']??4);if($capacity<1||$capacity>50)throw new AuthException(422,'ظرفیت باید بین ۱ تا ۵۰ باشد.','VALIDATION_ERROR');
        $q=$p->prepare('SELECT st.id,st.first_name,st.last_name,st.latitude,st.longitude,st.address FROM students st WHERE st.agency_id=:a AND st.school_id=:s AND st.is_active=1 AND st.service_status<>\'cancelled\' AND NOT EXISTS(SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id WHERE ss.student_id=st.id AND sv.agency_id=st.agency_id AND sv.is_active=1) ORDER BY st.id LIMIT 1000');$q->execute(['a'=>$aid,'s'=>$school]);$rows=$q->fetchAll();$unlocated=[];$located=[];
        foreach($rows as $r){if($r['latitude']===null||$r['longitude']===null)$unlocated[]=$r;else $located[]=$r;}
        $groups=[];while($located){$group=[array_shift($located)];while(count($group)<$capacity&&$located){$last=$group[count($group)-1];$closest=0;$distance=INF;foreach($located as $i=>$r){$d=self::distance($last,$r);if($d<$distance){$distance=$d;$closest=$i;}}$group[]=$located[$closest];array_splice($located,$closest,1);}$groups[]=$group;}
        return ['groups'=>$groups,'unlocated'=>$unlocated,'algorithm'=>'nearest-neighbour straight-line distance; review before assigning'];
    }

    public static function createGroup(int $uid,int $aid,array $body): array
    {
        self::scope($uid,$aid,'services.manage');$ids=self::ids($body['ids']??[]);
        if(count($ids)>(int)($body['capacity']??0))throw new AuthException(422,'تعداد دانش‌آموزان از ظرفیت بیشتر است.','CAPACITY_EXCEEDED');
        return self::transaction(function()use($uid,$aid,$body,$ids){
            $service=DomainService::save($uid,$aid,'services',['title'=>$body['title']??'','schoolId'=>$body['schoolId']??null,'capacity'=>$body['capacity']??null,'status'=>'draft']);
            foreach($ids as $i=>$id)self::assign($uid,$aid,(int)$service['id'],$id,null,$i+1);
            return ['service'=>$service,'assigned'=>count($ids)];
        });
    }

    public static function distance(array $a,array $b): float
    {
        $lat1=deg2rad((float)$a['latitude']);$lat2=deg2rad((float)$b['latitude']);$dl=$lat2-$lat1;$dn=deg2rad((float)$b['longitude']-(float)$a['longitude']);$h=sin($dl/2)**2+cos($lat1)*cos($lat2)*sin($dn/2)**2;return 6371*2*asin(sqrt(min(1,max(0,$h))));
    }

    public static function distances(int $uid,int $aid,array $filter): array
    {
        $p=self::scope($uid,$aid,'reports.view');Authorization::requirePermission($uid,'students.view');$threshold=(float)($filter['km']??20);
        if($threshold<=0||$threshold>1000)throw new AuthException(422,'فاصله نامعتبر است.','VALIDATION_ERROR');
        $q=$p->prepare('SELECT st.id,st.first_name,st.last_name,st.latitude,st.longitude,sc.name school,sc.latitude school_lat,sc.longitude school_lon FROM students st JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id WHERE st.agency_id=:a AND st.is_active=1 AND st.latitude IS NOT NULL AND st.longitude IS NOT NULL AND sc.latitude IS NOT NULL AND sc.longitude IS NOT NULL LIMIT 5000');$q->execute(['a'=>$aid]);$out=[];foreach($q as $r){$r['km']=round(self::distance($r,['latitude'=>$r['school_lat'],'longitude'=>$r['school_lon']]),2);if($r['km']>=$threshold)$out[]=$r;}return ['items'=>$out,'threshold'=>$threshold];
    }

    public static function audit(int $uid,int $aid,string $action,string $type,?int $id): void
    {
        $q=Connection::get()->prepare('INSERT INTO activity_logs(agency_id,user_id,action,entity_type,entity_id) VALUES(:a,:u,:x,:t,:i)');$q->execute(['a'=>$aid,'u'=>$uid,'x'=>$action,'t'=>$type,'i'=>$id]);
    }

    public static function documents(int $uid,int $aid,int $driver): array
    {
        $p=self::scope($uid,$aid,'drivers.view');DomainService::party($p,$aid,'driver',$driver);
        $q=$p->prepare('SELECT id,document_type,document_no,expires_at,status FROM driver_documents WHERE driver_id=:d ORDER BY id DESC');$q->execute(['d'=>$driver]);return $q->fetchAll();
    }

    public static function saveDocument(int $uid,int $aid,int $driver,array $body,?int $id=null): array
    {
        $p=self::scope($uid,$aid,'drivers.manage');DomainService::party($p,$aid,'driver',$driver);
        $type=trim((string)($body['documentType']??''));$date=$body['expiresAt']??null;$status=$body['status']??'valid';
        if($type===''||strlen($type)>80||($date&&!self::validDate((string)$date))||!in_array($status,['valid','expired','revoked'],true))throw new AuthException(422,'نوع، تاریخ یا وضعیت مدرک نامعتبر است.','VALIDATION_ERROR');
        $data=['d'=>$driver,'t'=>$type,'n'=>$body['documentNo']??null,'e'=>$date?:null,'s'=>$status];
        if($id){$q=$p->prepare('SELECT id FROM driver_documents WHERE id=:id AND driver_id=:d');$q->execute(['id'=>$id,'d'=>$driver]);if(!$q->fetchColumn())throw new AuthException(404,'مدرک پیدا نشد.','NOT_FOUND');$data['id']=$id;$p->prepare('UPDATE driver_documents SET document_type=:t,document_no=:n,expires_at=:e,status=:s WHERE id=:id AND driver_id=:d')->execute($data);}
        else{$p->prepare('INSERT INTO driver_documents(driver_id,document_type,document_no,expires_at,status) VALUES(:d,:t,:n,:e,:s)')->execute($data);$id=(int)$p->lastInsertId();}
        self::audit($uid,$aid,'save_document','drivers',$driver);return ['id'=>$id];
    }
}
