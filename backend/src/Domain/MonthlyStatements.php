<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/** Preview-only calculation and explicit finalization of monthly school-service statements. */
final class MonthlyStatements
{
    private const MONTHS=['','فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'];

    private static function authorize(int $uid,int $aid,bool $write=false): void
    {
        Authorization::requirePermission($uid,$write?'finance.manage':'finance.view');
        Authorization::requireAgencyAccess($uid,$aid);
        self::ensureStorage();
    }

    /** Hosting is FTP-only; initialize the new archive table on first authorized use. */
    private static function ensureStorage(): void
    {
        static $ready=false;
        if($ready)return;
        $pdo=Connection::get();
        try{$pdo->query('SELECT id FROM school_monthly_statements LIMIT 0');$ready=true;return;}
        catch(\PDOException $e){
            if(($e->errorInfo[1]??null)!==1146)throw $e;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS school_monthly_statements (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            agency_id BIGINT UNSIGNED NOT NULL,
            jalali_year SMALLINT UNSIGNED NOT NULL,
            jalali_month TINYINT UNSIGNED NOT NULL,
            period_start DATE NOT NULL,
            period_end DATE NOT NULL,
            academic_year VARCHAR(15) NOT NULL,
            status ENUM('final','deleted') NOT NULL DEFAULT 'final',
            snapshot_json LONGTEXT NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            deleted_by BIGINT UNSIGNED NULL,
            deleted_at DATETIME NULL,
            restored_by BIGINT UNSIGNED NULL,
            restored_at DATETIME NULL,
            INDEX idx_school_statement_agency_period(agency_id,jalali_year,jalali_month,status),
            CONSTRAINT fk_school_statement_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ready=true;
    }

    private static function range(array $input): array
    {
        $year=filter_var($input['year']??null,FILTER_VALIDATE_INT);
        $month=filter_var($input['month']??null,FILTER_VALIDATE_INT);
        $from=(string)($input['from']??'');
        $to=(string)($input['to']??'');
        if($year===false||$year<1400||$year>1500||$month===false||$month<1||$month>12||
           !OperationsService::validDate($from)||!OperationsService::validDate($to)||
           $from>$to||((strtotime($to)-strtotime($from))/86400)<27||
           ((strtotime($to)-strtotime($from))/86400)>30){
            throw new AuthException(422,'سال، ماه یا بازه صورت‌وضعیت معتبر نیست.','INVALID_STATEMENT_PERIOD');
        }
        // Verify Persian month boundaries; dates must not span a full academic year.
        $start=self::jalaliToGregorian($year,$month,1);
        $end=self::jalaliToGregorian($month===12?$year+1:$year,$month===12?1:$month+1,1);
        $end=date('Y-m-d',strtotime($end.' -1 day'));
        if($from!==$start||$to!==$end)throw new AuthException(422,'بازه انتخابی باید دقیقاً یک ماه شمسی باشد.','INVALID_STATEMENT_PERIOD');
        return [$year,$month,$from,$to];
    }

    private static function jalaliToGregorian(int $jy,int $jm,int $jd): string
    {
        // Integer arithmetic conversion (Jalali 33-year cycle).
        $jy+=1595;
        $days=-355668+365*$jy+intdiv($jy,33)*8+intdiv(($jy%33)+3,4)
             +$jd+($jm<7?($jm-1)*31:($jm-7)*30+186);
        $gy=400*intdiv($days,146097);$days%=146097;
        if($days>36524){$gy+=100*intdiv(--$days,36524);$days%=36524;if($days>=365)$days++;}
        $gy+=4*intdiv($days,1461);$days%=1461;
        if($days>365){$gy+=intdiv($days-1,365);$days=($days-1)%365;}
        $gd=$days+1;$leap=($gy%4===0&&($gy%100!==0||$gy%400===0));
        foreach([31,$leap?29:28,31,30,31,30,31,31,30,31,30,31] as $m=>$length){
            if($gd<=$length)return sprintf('%04d-%02d-%02d',$gy,$m+1,$gd);
            $gd-=$length;
        }
        throw new \LogicException('Invalid Jalali conversion');
    }

    /** Stable digest of the exact financial inputs approved in preview. */
    private static function approvalDigest(array $data): string
    {
        $business=[
            'year'=>$data['year'],'month'=>$data['month'],
            'from'=>$data['from'],'to'=>$data['to'],
            'items'=>$data['items'],'reference_totals'=>$data['reference_totals'],
            'reference_drivers'=>$data['reference_drivers'],
            'contractual_drivers'=>$data['drivers']??[],
            'rates'=>$data['rates']
        ];
        return hash('sha256',json_encode($business,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));
    }

    public static function preview(int $uid,int $aid,array $input): array
    {
        self::authorize($uid,$aid);
        [$year,$month,$from,$to]=self::range($input);
        $academic=$month>=7?$year.'-'.($year+1):($year-1).'-'.$year;
        $pdo=Connection::get();
        $hasHistory=PayrollAssignmentDates::schemaReady($pdo);
        $membershipSource=$hasHistory?'
             (SELECT DISTINCT ad.service_id,ad.student_id
              FROM service_assignment_effective_dates ad
              WHERE ad.agency_id=:histagency AND ad.effective_from<=:histto
                AND (ad.effective_to IS NULL OR ad.effective_to>=:histfrom)
              UNION
              SELECT ss.service_id,ss.student_id FROM service_students ss
              JOIN students legacy_student ON legacy_student.id=ss.student_id
                AND legacy_student.is_active=1
              WHERE NOT EXISTS (
                 SELECT 1 FROM service_assignment_effective_dates ad2
                 WHERE ad2.agency_id=:histagencyLegacy AND ad2.student_id=ss.student_id
              ))':'service_students';
        // Historic rows must survive later service/student deactivation.
        // Date values come from the validated Jalali month range above.
        $serviceVisibility=$hasHistory?"((sv.is_active=1 AND sv.status='active') OR EXISTS(
             SELECT 1 FROM service_assignment_effective_dates ad3
             WHERE ad3.agency_id=sv.agency_id AND ad3.service_id=sv.id AND ad3.student_id=st.id
               AND ad3.effective_from<='$to'
               AND (ad3.effective_to IS NULL OR ad3.effective_to>='$from')
           ))":"sv.is_active=1 AND sv.status='active'";
        $studentVisibility=$hasHistory?'1=1':'st.is_active=1';
        // A student moving schools must not retroactively relabel prior
        // service statement rows with the student's *current* school.
        // The optional 0190 migration is additive; keep legacy installs safe.
        $historicalSchoolReady=false;
        try{
            $pdo->query('SELECT id FROM school_service_school_transfers LIMIT 0');
            $historicalSchoolReady=true;
        }catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)!==1146)throw $e;
        }
        $oldSchoolJoin=$historicalSchoolReady?"
          LEFT JOIN schools historic_sc ON historic_sc.id=(
            SELECT tr.old_school_id FROM school_service_school_transfers tr
            WHERE tr.agency_id=sv.agency_id AND tr.student_id=st.id
              AND tr.source_service_id=sv.id
            ORDER BY tr.first_new_service_date ASC,tr.id ASC LIMIT 1
          ) AND historic_sc.agency_id=sv.agency_id":"";
        $schoolName=$historicalSchoolReady?'COALESCE(historic_sc.name,sc.name)':'sc.name';
        $schoolRegion=$historicalSchoolReady?'COALESCE(historic_sc.region,sc.region)':'sc.region';
        $schoolType=$historicalSchoolReady?'COALESCE(historic_sc.school_type,sc.school_type)':'sc.school_type';
        $q=$pdo->prepare("SELECT st.id AS student_id,CONCAT_WS(' ',st.first_name,st.last_name) student_name,
          st.national_code student_national_code,st.grade,st.monthly_fee,st.driver_base_monthly,st.fee_source,st.tariff_distance_km,st.tariff_vehicle_class,
          st.guardian_first_name,st.guardian_last_name,st.mobile,st.address,
          $schoolName school_name,$schoolRegion region,$schoolType school_type,
          sv.id service_id,sv.title service_name,sv.code service_code,
          dr.id driver_id,CONCAT_WS(' ',dr.first_name,dr.last_name) driver_name,dr.national_code driver_national_code,
          dr.mobile driver_mobile,dr.iban driver_iban,dr.bank_name,dr.bank_account,
          vh.plate vehicle_plate,vh.model vehicle_model
          FROM $membershipSource ss
          JOIN students st ON st.id=ss.student_id AND st.agency_id=:a
          JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=:agency
            AND $serviceVisibility
          LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
          $oldSchoolJoin
          LEFT JOIN drivers dr ON dr.id=sv.driver_id AND dr.agency_id=sv.agency_id
          LEFT JOIN vehicles vh ON vh.id=dr.vehicle_id AND vh.agency_id=dr.agency_id
          WHERE $studentVisibility AND (REPLACE(st.academic_year,'/','-')=:academic OR st.academic_year IS NULL OR st.academic_year='')
          ORDER BY dr.last_name,dr.first_name,sc.name,st.last_name,st.first_name");
        $params=['a'=>$aid,'agency'=>$aid,'academic'=>$academic];
        if($hasHistory)$params+=['histagency'=>$aid,'histto'=>$to,'histfrom'=>$from,'histagencyLegacy'=>$aid];
        $q->execute($params);
        $rates=DriverDeductionPolicy::rates($aid);
        $tariffCache=[];
        $items=[];$drivers=[];$seenStudents=[];$totals=['students'=>0,'drivers'=>0,'schools'=>0,'gross'=>0.0,'deductions'=>0.0,'net'=>0.0,
            'supervision'=>0.0,'coordination'=>0.0,'overhead'=>0.0,'insurance'=>0.0];
        $schools=[];
        // Keep source-workbook accounting separate from the configurable driver
        // deduction policy. The two models are not interchangeable.
        $referenceKeys=['driver_fee','oversight_3pct','municipality_2_75pct',
            'municipality_vat_10pct','road_police_0_25pct','education_1pct',
            'company_7pct','certificate_fee','insurance_fee','parent_total',
            'statement_excluding_certificate_insurance'];
        $referenceTotals=array_fill_keys($referenceKeys,0.0);
        $referenceDrivers=[];
        $validationErrors=[];$reconciliationWarnings=[];$missingDriver=[];
        // Read all approved driver-pay effective dates once (no per-row queries).
        // Existing finalized statement snapshots remain immutable.
        $rateHistory=[];$parentRateHistory=[];
        if(VehicleClassSchema::exists($pdo)){
        $rateRows=$pdo->prepare("SELECT p.id,p.subject_type,p.subject_id,p.service_id,p.effective_date,
                    p.old_class,p.new_class,p.old_monthly_irr,p.new_monthly_irr
                    FROM vehicle_class_rate_periods p
                    WHERE p.agency_id=? AND p.subject_type IN ('driver_pay','student_debt')
                    ORDER BY p.subject_id,p.service_id,p.effective_date,p.id");
        $rateRows->execute([$aid]);
        foreach($rateRows->fetchAll(\PDO::FETCH_ASSOC) as $period){
            $key=(int)$period['subject_id'].':'.(int)$period['service_id'];
            if($period['subject_type']==='driver_pay')$rateHistory[$key][]=$period;
            else $parentRateHistory[$key][]=$period;
        }
        }
        foreach($q->fetchAll() as $row){
            if(isset($seenStudents[$row['student_id']]) && $seenStudents[$row['student_id']]!==(int)$row['service_id']){
                // A student may transfer mid-period, but overlapping
                // assignments are never permitted to duplicate charges.
                if(!$hasHistory)throw new AuthException(409,'تخصیص هم‌زمان دانش‌آموز به دو سرویس معتبر نیست.','DUPLICATE_STUDENT_ASSIGNMENT');
                $overlap=$pdo->prepare('SELECT 1
                   FROM service_assignment_effective_dates a
                   JOIN service_assignment_effective_dates b
                     ON b.student_id=a.student_id AND b.agency_id=a.agency_id
                    AND b.service_id=? AND a.service_id<>b.service_id
                   WHERE a.agency_id=? AND a.student_id=? AND a.service_id=?
                     AND GREATEST(a.effective_from,b.effective_from,?) <=
                         LEAST(COALESCE(a.effective_to,\'9999-12-31\'),COALESCE(b.effective_to,\'9999-12-31\'),?)
                   LIMIT 1');
                $overlap->execute([(int)$row['service_id'],$aid,(int)$row['student_id'],
                    (int)$seenStudents[$row['student_id']],$from,$to]);
                if($overlap->fetchColumn())
                    throw new AuthException(409,'بازه واقعی خدمت دانش‌آموز در دو سرویس هم‌پوشانی دارد.','DUPLICATE_STUDENT_ASSIGNMENT');
            }
            $seenStudents[$row['student_id']]=(int)$row['service_id'];
            // The currently assigned driver is not the historical payroll
            // source. Historical segments are validated below by their own
            // driver identities; a missing current pointer must not block
            // a fully documented former-driver statement.
            if(empty($row['driver_id'])&&!$hasHistory){
                $missingDriver[]=[
                    'student_id'=>(int)$row['student_id'],
                    'student_name'=>$row['student_name'],
                    'service_id'=>(int)$row['service_id'],
                    'message'=>'راننده برای سرویس تعیین نشده است.'
                ];
            }
            $periods=$rateHistory[(int)$row['student_id'].':'.(int)$row['service_id']]??[];
            $parentPeriods=$parentRateHistory[(int)$row['student_id'].':'.(int)$row['service_id']]??[];
            // Never substitute a parent's tuition for a missing payroll basis.
            // The preview may surface the defective row, but finalization is blocked.
            $invalidDriverRate=$row['driver_base_monthly']===null
                || $row['driver_base_monthly']==='' || !is_numeric($row['driver_base_monthly'])
                || (float)$row['driver_base_monthly']<0;
            if($invalidDriverRate){
                $validationErrors[]=[
                    'student_id'=>(int)$row['student_id'],
                    'student_name'=>$row['student_name'],
                    'message'=>'مبنای ماهانه حقوق راننده برای این دانش‌آموز معتبر نیست. ابتدا نرخ راننده را تعیین کنید.'
                ];
            }
            $gross=$invalidDriverRate?0.0:max(0,(float)VehicleClassEffectiveDates::blendedRate(
                $from,$to,(int)round((float)$row['driver_base_monthly']),$periods));
            $calc=DriverDeductionPolicy::settlement($gross,DriverDeductionPolicy::deductibleBasis($gross,(string)$row['fee_source']),$rates);
            $effectiveParent=VehicleClassEffectiveDates::blendedRate($from,$to,(int)round((float)$row['monthly_fee']),$parentPeriods);
            $allocation=DriverDeductionPolicy::parentAllocation($effectiveParent,$rates);
            $allocation['driverNetRials']=(int)$calc['net_earned'];
            $allocation['reconciliationDifferenceRials']=$allocation['remainingRials']-(int)$calc['net_earned'];
            // Historical parent charges and driver rates may have independent
            // effective dates. Never invent historical statutory components by
            // applying the company's percentages to billed tuition.
            if($row['fee_source']==='taxi'){
                $allocation['basis']='company_common_basis_comparison_only';
                $row['parent_common_basis_comparison']=$allocation;
                $row['parent_share_allocation']=null;
                $row['parent_share_allocation_status']='historical_components_require_evidence';
            }else{
                $row['parent_share_allocation']=$allocation;
            }
            // SchoolServiceStatement follows the original 1405 reference file:
            // service fee + 3% oversight + 1% coordination + 7% company
            // + qualification + 7.8% insurance on that subtotal.
            // Municipality / VAT / police are tracked separately, not
            // mistakenly deducted from the driver's net pay.
            $region=trim((string)($row['region']??''));
            $region=strtr($region,[
                '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
                '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
                '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
            ]);
            if(preg_match('/^[1-7]$/',$region))$region='ناحیه '.$region;
            try{
                // For a mid-month class switch, blend every component of
                // the official workbook rate using actual effective-day shares.
                $weights=VehicleClassEffectiveDates::classWeights(
                    $from,$to,$parentPeriods,(int)($row['tariff_vehicle_class']??0));
                $reference=[];
                foreach($weights as $historicClass=>$share){
                    // Current approved organization quotes replace the obsolete
                    // embedded rate table. A historical parent rate must still
                    // reconcile with the frozen amount, otherwise finalization
                    // remains blocked pending documentary evidence.
                    $district=TaxiOrganizationTariffs::district($region);
                    $cacheKey=$district.':'.$historicClass.':'.(string)$row['tariff_distance_km'];
                    if(!isset($tariffCache[$cacheKey])){
                        $official=TaxiOrganizationTariffs::quote($pdo,$district,$historicClass,$row['tariff_distance_km']??null);
                        $components=$official['parentComponents'];
                        $quote=SchoolServiceStatement::fromWorkbookRate((string)$official['driverMonthly'],30,true,true);
                        $quote['certificate_fee']=(float)$components['certificateParentShare'];
                        $quote['insurance_fee']=(float)$components['insuranceParentShare'];
                        $quote['parent_total']=(float)$official['parentMonthly'];
                        $quote['official_component_difference']=$quote['parent_total']-($quote['statement_excluding_certificate_insurance']+$quote['certificate_fee']+$quote['insurance_fee']);
                        $quote['source']='taxi-organization-approved-quote';
                        $tariffCache[$cacheKey]=$quote;
                    }
                    $quote=$tariffCache[$cacheKey];
                    foreach($quote as $key=>$value){
                        if(is_numeric($value))$reference[$key]=($reference[$key]??0)+(float)$value*$share;
                        elseif(!array_key_exists($key,$reference))$reference[$key]=$value;
                    }
                }
                if(count($weights)>1)$reference['source']='taxi-organization-class-weighted-quote';
                $row['historic_class_weights']=$weights;
                $row['reference_tariff_verified']=true;
                $parentMonthly=VehicleClassEffectiveDates::blendedRate(
                    $from,$to,(int)round((float)$row['monthly_fee']),$parentPeriods);
                if($row['fee_source']!=='taxi'||abs((float)$reference['parent_total']-$parentMonthly)>1.0||abs((float)($reference['official_component_difference']??0))>3.0){
                    $reconciliationWarnings[]=[
                        'student_id'=>(int)$row['student_id'],
                        'student_name'=>$row['student_name'],
                        'recorded_monthly_fee'=>(float)$row['monthly_fee'],
                        'effective_parent_monthly_fee'=>(float)$parentMonthly,
                        'reference_parent_fee'=>$reference['parent_total'],
                        'message'=>'تعرفه ثبت‌شده یا اجزای نرخ مصوب با صورت‌وضعیت رسمی تطبیق ندارد؛ مستندات نرخ و اجزا را بررسی کنید.'
                    ];
                }
            }catch(AuthException $e){
                $validationErrors[]=[
                    'student_id'=>(int)$row['student_id'],
                    'student_name'=>$row['student_name'],
                    'vehicle_class'=>$row['tariff_vehicle_class']??null,
                    'distance_km'=>$row['tariff_distance_km']??null,
                    'region'=>$region,
                    'message'=>'کلاس خودرو، مسافت یا ناحیه در جدول تعرفه مرجع معتبر نیست.'
                ];
                // Preview estimate only. This row may NOT be finalized as an
                // official statement until the missing tariff is corrected.
                $reference=SchoolServiceStatement::fromWorkbookRate((string)$gross,30,true,true);
                $row['reference_tariff_verified']=false;
            }
            $row['reference']=$reference;
            $row['gross']=$gross;
            $row['deductions']=$calc['total_deductions'];
            $row['net']=$calc['net_earned'];
            foreach(['supervision','coordination','overhead','insurance'] as $key)$row[$key]=$calc[$key.'_deduction'];
            $items[]=$row;
            $id=(int)$row['driver_id'];
            if(!isset($referenceDrivers[$id])){
                $referenceDrivers[$id]=['driver_id'=>$id,'driver_name'=>$row['driver_name']?:'راننده نامشخص',
                    'driver_iban'=>$row['driver_iban'],'student_count'=>0]
                    +array_fill_keys($referenceKeys,0.0);
            }
            $referenceDrivers[$id]['student_count']++;
            $rvals=[
                'driver_fee'=>$reference['driver_fee'],
                'oversight_3pct'=>$reference['oversight_3pct'],
                'municipality_2_75pct'=>$reference['municipality_2_75pct'],
                'municipality_vat_10pct'=>$reference['municipality_vat_10pct'],
                'road_police_0_25pct'=>$reference['road_police_0_25pct'],
                'education_1pct'=>$reference['education_1pct'],
                'company_7pct'=>$reference['company_7pct'],
                'certificate_fee'=>$reference['certificate_fee'],
                'insurance_fee'=>$reference['insurance_fee'],
                'parent_total'=>$reference['parent_total'],
                'statement_excluding_certificate_insurance'=>$reference['statement_excluding_certificate_insurance']
            ];
            foreach($rvals as $key=>$val){
                $referenceTotals[$key]+=(float)$val;
                $referenceDrivers[$id][$key]+=(float)$val;
            }
            if(!isset($drivers[$id]))$drivers[$id]=['driver_id'=>$id,'driver_name'=>$row['driver_name']?:'راننده نامشخص',
                'driver_iban'=>$row['driver_iban'],'student_count'=>0,'gross'=>0.0,'deductions'=>0.0,'net'=>0.0,
                'supervision'=>0.0,'coordination'=>0.0,'overhead'=>0.0,'insurance'=>0.0];
            $drivers[$id]['student_count']++;
            foreach(['gross','deductions','net','supervision','coordination','overhead','insurance'] as $key){
                $drivers[$id][$key]+=$row[$key];$totals[$key]+=$row[$key];
            }
            $schools[(string)$row['school_name']]=true;
        }
        // Reconcile every official member with the central contractual engine.
        // Do not silently substitute current assignments for historical splits.
        $payroll=OperationsService::payroll($uid,$aid,[
            'from'=>$from,'to'=>$to,'calculationMode'=>'assignment_estimate',
            'serviceDays'=>$input['serviceDays']??[]
        ],true);
        $central=[];$membersByKey=[];$officialKeys=[];
        foreach($items as $item)$officialKeys[(int)$item['service_id'].':'.(int)$item['student_id']]=true;
        foreach($payroll['items'] as $pay){
            if(empty($pay['estimate_requires_confirmation']))continue;
            $id=(int)$pay['id'];
            $central[$id]=[
                'driver_id'=>$id,'driver_name'=>trim($pay['first_name'].' '.$pay['last_name']),
                'driver_iban'=>$pay['iban'],'student_count'=>0,
                'gross'=>0.0,'deductible_gross'=>0.0,'deductions'=>0.0,'net'=>0.0,'supervision'=>0.0,
                'coordination'=>0.0,'overhead'=>0.0,'insurance'=>0.0,'service_details'=>[]
            ];
            $authorized=($pay['gross_basis_type']??null)==='authorized_period_gross';
            foreach($pay['service_details'] as $service){
                foreach($service['members']??[] as $member){
                    $key=(int)$service['serviceId'].':'.(int)$member['id'];
                    if(!isset($officialKeys[$key]))continue;
                    $membersByKey[$key][]=$member+['driver_id'=>$id];
                    $central[$id]['gross']+=(int)$member['earnedGross'];
                    $central[$id]['deductible_gross']+=(int)$member['deductibleGross'];
                    $central[$id]['student_count']++;
                    if($authorized){
                        foreach(['supervision','coordination','overhead','insurance'] as $field)
                            $central[$id][$field]+=(int)$member['authorizedDeductions'][$field];
                    }
                }
            }
            if(!$central[$id]['student_count']){unset($central[$id]);continue;}
            if($authorized){
                $central[$id]['deductions']=$central[$id]['supervision']+$central[$id]['coordination']+$central[$id]['overhead']+$central[$id]['insurance'];
                $central[$id]['net']=$central[$id]['gross']-$central[$id]['deductions'];
                continue;
            }
            $calc=DriverDeductionPolicy::settlement($central[$id]['gross'],$central[$id]['deductible_gross'],$rates);
            foreach(['supervision','coordination','overhead','insurance'] as $key)$central[$id][$key]=$calc[$key.'_deduction'];
            $central[$id]['deductions']=$calc['total_deductions'];$central[$id]['net']=$calc['net_earned'];
        }
        foreach($items as &$item){
            $key=(int)$item['service_id'].':'.(int)$item['student_id'];
            $members=$membersByKey[$key]??[];
            $item['contractual_members']=$members;
            $item['gross']=array_sum(array_column($members,'earnedGross'));
            $item['driver_discount']=array_sum(array_column($members,'periodDiscount'));
            $item['actual_service_days']=array_sum(array_column($members,'activeDays'));
            // Per-member deductions are allocated below from driver totals,
            // so rounding cannot change the aggregate payable.
            foreach(['supervision','coordination','overhead','insurance','deductions','net'] as $field)$item[$field]=0;
        }unset($item);
        // Source payroll must be complete before a dated multi-driver
        // statement can be approved. A missing member is never attributed
        // silently to the most recent service driver.
        foreach($items as $item){
            $members=$item['contractual_members'];
            if(!$members){
                $validationErrors[]=['student_id'=>(int)$item['student_id'],
                    'student_name'=>$item['student_name'],
                    'message'=>'کارکرد مستند رانندگان این دانش‌آموز برای دوره موجود نیست.'];
                continue;
            }
            foreach($members as $member){
                $memberDriver=(int)($member['driver_id']??0);
                if(!$memberDriver||!isset($central[$memberDriver])){
                    $validationErrors[]=['student_id'=>(int)$item['student_id'],
                        'student_name'=>$item['student_name'],
                        'message'=>'راننده تاریخی دارای اطلاعات مالی معتبر نیست.'];
                }
            }
        }
        // Allocate each rounded driver deduction cumulatively to its members.
        $cumulative=[];$allocated=[];
        foreach($items as &$item){
            foreach($item['contractual_members'] as &$member){
                $id=$member['driver_id'];$gross=$central[$id]['deductible_gross'];
                $cumulative[$id]=($cumulative[$id]??0)+(int)$member['deductibleGross'];
                $member['deductions']=0;
                foreach(['supervision','coordination','overhead','insurance'] as $field){
                    if(isset($member['authorizedDeductions']))$part=(int)$member['authorizedDeductions'][$field];
                    else{
                        $target=$gross>0?(int)round($central[$id][$field]*$cumulative[$id]/$gross):0;
                        $part=$target-($allocated[$id][$field]??0);
                        $allocated[$id][$field]=$target;
                    }
                    $member[$field]=$part;$member['deductions']+=$part;$item[$field]+=$part;
                }
                $member['net']=(int)$member['earnedGross']-$member['deductions'];
                $item['deductions']+=$member['deductions'];$item['net']+=$member['net'];
            }unset($member);
            foreach(['parent_share_allocation','parent_common_basis_comparison'] as $field){
                if(!is_array($item[$field]??null))continue;
                $item[$field]['driverNetRials']=(int)$item['net'];
                $item[$field]['reconciliationDifferenceRials']=$item[$field]['remainingRials']-(int)$item['net'];
            }
        }unset($item);
        // Rebuild the official rollups after applying the central engine's
        // documented service-day coverage. The official and contractual
        // amounts are separate; a driver discount must not change official fees.
        $referenceTotals=array_fill_keys($referenceKeys,0.0);$referenceDrivers=[];$schools=[];
        $statementRows=[];
        $periodDays=(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days+1;
        foreach($items as &$item){
            $ref=$item['reference'];$weightedDays=0.0;
            foreach($item['contractual_members'] as $member)
                $weightedDays+=(int)$member['activeDays']*(int)$member['serviceDays']/$periodDays;
            $days=max(0.0,min(30.0,$weightedDays));
            $ratio=$days/30.0;
            $ref['service_days']=$days;
            foreach(['driver_fee','oversight_3pct','municipality_2_75pct','municipality_vat_10pct',
                'road_police_0_25pct','education_1pct','company_7pct','statement_excluding_certificate_insurance'] as $field)
                $ref[$field]=(float)$ref[$field]*$ratio;
            $ref['certificate_fee']=$ref['driver_fee']>0?(float)$ref['certificate_fee']:0.0;
            if(abs($ratio-1.0)>0.0000001){
                $subtotal=$ref['statement_excluding_certificate_insurance']+$ref['certificate_fee'];
                $ref['insurance_fee']=$subtotal*0.078;
                $ref['parent_total']=$subtotal+$ref['insurance_fee'];
            }
            $item['reference']=$ref;
            // Group repeated segments of the same driver within one student
            // and distribute each official amount exactly once. Remainder
            // stays on the last row; summed reference totals are unchanged.
            $allocation=MonthlyStatementDriverAllocation::split($ref,$item['contractual_members']);
            if(!$allocation){
                foreach($referenceKeys as $field)$referenceTotals[$field]+=(float)$ref[$field];
                $schools[(string)$item['school_name']]=true;
                continue;
            }
            foreach($allocation as $id=>$alloc){
                $driverRef=$alloc['reference'];
                foreach($referenceKeys as $field)$referenceTotals[$field]+=(float)$driverRef[$field];
                $driver=$central[$id]??null;
                if(!$driver)continue;
                $row=$item;
                $row['driver_id']=$id;$row['driver_name']=$driver['driver_name'];
                $row['driver_iban']=$driver['driver_iban'];
                $row['reference']=$driverRef;
                $row['gross']=array_sum(array_map(
                    static fn($m)=>(int)($m['driver_id']??0)===$id?(int)$m['earnedGross']:0,
                    $item['contractual_members']));
                $row['actual_service_days']=$alloc['activeDays'];
                $row['statement_split_driver_count']=count($allocation);
                $statementRows[]=$row;
                if(!isset($referenceDrivers[$id]))$referenceDrivers[$id]=[
                    'driver_id'=>$id,'driver_name'=>$driver['driver_name'],
                    'driver_iban'=>$driver['driver_iban'],'student_count'=>0
                ]+array_fill_keys($referenceKeys,0.0);
                $referenceDrivers[$id]['student_count']++;
                foreach($referenceKeys as $field)
                    $referenceDrivers[$id][$field]+=(float)$driverRef[$field];
            }
            $schools[(string)$item['school_name']]=true;
        }unset($item);
        foreach(['gross','deductions','net','supervision','coordination','overhead','insurance'] as $key)
            $totals[$key]=array_sum(array_column($central,$key));
        $drivers=$central;
        $totals['students']=count($seenStudents);$totals['drivers']=count($drivers);$totals['schools']=count($schools);
        $data=['year'=>$year,'month'=>$month,'month_name'=>self::MONTHS[$month],'from'=>$from,'to'=>$to,
          'academic_year'=>$academic,'rates'=>$rates,'totals'=>$totals,'drivers'=>array_values($drivers),
          'items'=>$items,'statement_rows'=>$statementRows,'reference_totals'=>$referenceTotals,
          'contractual_basis'=>'central_payroll_assignment_estimate',
          'service_days_overrides'=>$input['serviceDays']??[],
          'reference_drivers'=>array_values($referenceDrivers),
          'validation_errors'=>$validationErrors,
          'missing_driver_errors'=>$missingDriver,
          'reconciliation_warnings'=>$reconciliationWarnings,
          'reference_basis'=>['service_days'=>30,'certificate_on_positive_fee'=>true,
              'insured'=>true,'currency'=>'IRR','tariff_source'=>'taxi_organization_approved_quote_with_recorded_rate_reconciliation',
              'review_required'=>true,'tariff_verified'=>!$validationErrors],
          'status'=>'preview','source'=>'dated_service_assignment_periods'];
        $data['approval_digest']=self::approvalDigest($data);
        return $data;
    }

    public static function list(int $uid,int $aid,bool $includeDeleted=false): array
    {
        self::authorize($uid,$aid);
        $q=Connection::get()->prepare('SELECT id,jalali_year,jalali_month,period_start,period_end,academic_year,status,created_at,deleted_at,restored_at,JSON_EXTRACT(snapshot_json,\'$.totals\') AS totals_json,JSON_EXTRACT(snapshot_json,\'$.reference_totals\') AS reference_totals_json FROM school_monthly_statements WHERE agency_id=:a '.($includeDeleted?'':'AND status=\'final\'').' ORDER BY jalali_year DESC,jalali_month DESC,id DESC LIMIT 200');
        $q->execute(['a'=>$aid]);
        return array_map(static function($r){$r['totals']=json_decode((string)$r['totals_json'],true)?:[];$r['reference_totals']=json_decode((string)($r['reference_totals_json']??''),true)?:[];unset($r['totals_json'],$r['reference_totals_json']);return $r;},$q->fetchAll());
    }

    public static function get(int $uid,int $aid,int $id): array
    {
        self::authorize($uid,$aid);
        $q=Connection::get()->prepare('SELECT * FROM school_monthly_statements WHERE id=:id AND agency_id=:a');
        $q->execute(['id'=>$id,'a'=>$aid]);$r=$q->fetch();
        if(!$r)throw new AuthException(404,'صورت‌وضعیت یافت نشد.','NOT_FOUND');
        $snapshot=json_decode((string)$r['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
        $snapshot['id']=(int)$r['id'];$snapshot['status']=$r['status'];
        $snapshot['created_at']=$r['created_at'];$snapshot['deleted_at']=$r['deleted_at'];
        return $snapshot;
    }

    public static function finalize(int $uid,int $aid,array $input): array
    {
        self::authorize($uid,$aid,true);
        $data=self::preview($uid,$aid,$input);
        $acceptedDigest=$input['approvalDigest']??null;
        if(!is_string($acceptedDigest)||!preg_match('/^[a-f0-9]{64}$/D',$acceptedDigest)){
            throw new AuthException(422,'برای ثبت صورت‌وضعیت ابتدا پیش‌نمایش جدید تهیه و تأیید کنید.','STATEMENT_PREVIEW_REQUIRED');
        }
        if(!hash_equals($data['approval_digest'],$acceptedDigest)){
            throw new AuthException(409,'اطلاعات مالی پس از پیش‌نمایش تغییر کرده است؛ پیش‌نمایش را دوباره تهیه و بررسی کنید.','STATEMENT_PREVIEW_CHANGED');
        }
        if(!$data['items'])throw new AuthException(422,'برای این ماه هیچ تخصیص فعال و قابل محاسبه‌ای وجود ندارد.','STATEMENT_EMPTY');
        if(!empty($data['validation_errors'])){
            throw new AuthException(422,'نرخ راننده یا اطلاعات کلاس خودرو، مسافت و ناحیه برای برخی دانش‌آموزان نامعتبر است. پیش از ثبت نهایی اصلاح کنید.','STATEMENT_TARIFF_UNVERIFIED');
        }
        if(!empty($data['missing_driver_errors'])){
            throw new AuthException(422,'برای تعدادی از سرویس‌ها راننده تعیین نشده است. پیش از ثبت نهایی راننده‌ها را مشخص کنید.','STATEMENT_DRIVER_UNASSIGNED');
        }
        if(!empty($data['reconciliation_warnings'])){
            throw new AuthException(422,'مبلغ ثبت‌شده بعضی دانش‌آموزان با نرخ‌نامه مرجع مغایرت دارد. پیش از ثبت نهایی، مبالغ را اصلاح و دوباره بررسی کنید.','STATEMENT_FEE_MISMATCH');
        }
        $pdo=Connection::get();$pdo->beginTransaction();
        try{
            $agencyLock=$pdo->prepare('SELECT id FROM agencies WHERE id=:a FOR UPDATE');$agencyLock->execute(['a'=>$aid]);
             // The first preview was outside the lock. Rebuild under the same
             // agency lock used for dated transfers and driver changes; a
             // concurrent change must invalidate the approved fingerprint.
             $lockedPreview=self::preview($uid,$aid,$input);
             if(!hash_equals($lockedPreview['approval_digest'],$acceptedDigest))
                 throw new AuthException(409,'سرویس یا دوره حقوق پس از پیش‌نمایش تغییر کرده است. پیش‌نمایش جدید ضروری است.','STATEMENT_PREVIEW_CHANGED');
             $data=$lockedPreview;
            $lock=$pdo->prepare("SELECT id FROM school_monthly_statements WHERE agency_id=:a AND jalali_year=:y AND jalali_month=:m AND status='final' LIMIT 1 FOR UPDATE");
            $lock->execute(['a'=>$aid,'y'=>$data['year'],'m'=>$data['month']]);
            if($lock->fetchColumn())throw new AuthException(409,'برای این ماه صورت‌وضعیت نهایی ثبت شده است.','STATEMENT_EXISTS');
            $q=$pdo->prepare("INSERT INTO school_monthly_statements(agency_id,jalali_year,jalali_month,period_start,period_end,academic_year,snapshot_json,created_by) VALUES(:a,:y,:m,:f,:t,:academic,:json,:u)");
            $q->execute(['a'=>$aid,'y'=>$data['year'],'m'=>$data['month'],'f'=>$data['from'],'t'=>$data['to'],
                'academic'=>$data['academic_year'],'json'=>json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'u'=>$uid]);
            $id=(int)$pdo->lastInsertId();$pdo->commit();
            return self::get($uid,$aid,$id);
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }

    public static function changeStatus(int $uid,int $aid,int $id,bool $restore): array
    {
        self::authorize($uid,$aid,true);
        $pdo=Connection::get();$pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT * FROM school_monthly_statements WHERE id=:id AND agency_id=:a FOR UPDATE');
            $q->execute(['id'=>$id,'a'=>$aid]);$row=$q->fetch();
            if(!$row)throw new AuthException(404,'صورت‌وضعیت یافت نشد.','NOT_FOUND');
            $expected=$restore?'deleted':'final';
            if($row['status']!==$expected)throw new AuthException(409,'وضعیت صورت‌وضعیت تغییر کرده است.','INVALID_STATEMENT_STATUS');
            if($restore){
                $q=$pdo->prepare("SELECT id FROM school_monthly_statements WHERE agency_id=:a AND jalali_year=:y AND jalali_month=:m AND status='final' LIMIT 1 FOR UPDATE");
                $q->execute(['a'=>$aid,'y'=>$row['jalali_year'],'m'=>$row['jalali_month']]);
                if($q->fetchColumn())throw new AuthException(409,'برای این ماه صورت‌وضعیت فعال دیگری وجود دارد.','STATEMENT_EXISTS');
            }
            $sql=$restore?"UPDATE school_monthly_statements SET status='final',restored_by=:u,restored_at=NOW(),deleted_at=NULL,deleted_by=NULL WHERE id=:id AND agency_id=:a"
                :"UPDATE school_monthly_statements SET status='deleted',deleted_by=:u,deleted_at=NOW() WHERE id=:id AND agency_id=:a";
            $pdo->prepare($sql)->execute(['u'=>$uid,'id'=>$id,'a'=>$aid]);$pdo->commit();
            return self::get($uid,$aid,$id);
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}
