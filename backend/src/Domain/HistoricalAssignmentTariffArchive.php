<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;

/** Documentary catalog, deliberately not a reconstruction from mutable tariff tables. */
final class HistoricalAssignmentTariffArchive
{
    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM historical_assignment_tariff_archives LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }

    private static function rows(PDO $pdo,string $sql,array $args):array
    {
        $q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function isPublishedTaxiYear(mixed $raw):bool
    {
        try{return ContractBilling::year((string)$raw)===TaxiOrganizationTariffs::YEAR;}
        catch(AuthException){return false;}
    }

    /** Normalize an independently documented original km and alternatives. */
    public static function sheet(array $body):array
    {
        $old=$body['oldDistanceKm']??null;$class=$body['vehicleClass']??null;$source=$body['feeSource']??null;
        $reference=$body['reference']??null;$rows=$body['rates']??null;
        if(!is_int($old)||$old<1||$old>999||!is_int($class)||$class<1||$class>3
            ||!is_string($source)||!in_array($source,ServicePricing::SOURCES,true)
            ||!is_string($reference)||mb_strlen(trim($reference))<10||mb_strlen(trim($reference))>500
            ||!is_array($rows)||!array_is_list($rows)||count($rows)<2||count($rows)>200)
            throw new AuthException(422,'نرخ‌نامه مستند شامل مسافت اصلی و حداقل یک مسافت جایگزین الزامی است.','INVALID_HISTORICAL_TARIFF_SHEET');
        $rates=[];
        foreach($rows as $row){
            if(!is_array($row)||!is_int($row['distanceKm']??null)||$row['distanceKm']<1||$row['distanceKm']>999
                ||isset($rates[$row['distanceKm']]))
                throw new AuthException(422,'مسافت تکراری یا نامعتبر در نرخ‌نامه.','INVALID_HISTORICAL_TARIFF_SHEET');
            foreach(['parentMonthly','driverMonthly'] as $k)
                if(!is_int($row[$k]??null)||$row[$k]<0||$row[$k]>999999999999)
                    throw new AuthException(422,'مبلغ نرخ‌نامه باید ریال صحیح باشد.','INVALID_HISTORICAL_TARIFF_SHEET');
            $rates[$row['distanceKm']]=['parentMonthly'=>$row['parentMonthly'],'driverMonthly'=>$row['driverMonthly']];
        }
        if(!isset($rates[$old]))throw new AuthException(422,'نرخ مسافت قبلی در سند لازم است.','INVALID_HISTORICAL_TARIFF_SHEET');
        if($source==='agreed')foreach($rates as $rate)if($rate!==$rates[$old])
            throw new AuthException(422,'تغییر مسافت نرخ توافقی را تغییر نمی‌دهد.','HISTORICAL_AGREED_RATE_CHANGE_FORBIDDEN');
        ksort($rates,SORT_NUMERIC);
        return ['oldDistanceKm'=>$old,'vehicleClass'=>$class,'feeSource'=>$source,'reference'=>trim($reference),'rates'=>$rates];
    }

    private static function digest(int $agency,int $student,int $service,string $start,int $driver,int $vehicle,string $from,string $to,array $sheet):string
    {
        return hash('sha256',json_encode([$agency,$student,$service,$start,$driver,$vehicle,$from,$to,$sheet],JSON_THROW_ON_ERROR));
    }

    public static function record(int $user,int $agency,int $student,array $body):array
    {
        Authorization::requireAgencyAccess($user,$agency);
        foreach(['students.manage','services.manage','finance.manage'] as $permission)Authorization::requirePermission($user,$permission);
        $from=VehicleClassEffectiveDates::requireDate($body['effectiveFrom']??null,'شروع اعتبار مستند');
        $last=VehicleClassEffectiveDates::requireDate($body['effectiveTo']??null,'آخرین روز اعتبار مستند');
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if(($body['confirmed']??null)!==true||$last<$from||$last>=$today)
            throw new AuthException(422,'تأیید صریح اعتبار و بازه خاتمه‌یافته مستند ضروری است.','HISTORICAL_TARIFF_CONFIRMATION_REQUIRED');
        $sheet=self::sheet($body);$to=EffectiveDatedFinancialTimeline::next($last);
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$student,$from,$last,$to,$sheet){
            if(!self::schemaReady($pdo)||!SchoolServiceChangeCenter::schemaReady($pdo)||!PayrollAssignmentDates::schemaReady($pdo))
                throw new AuthException(503,'میگریشن ۰۱۹۸ بایگانی مستند نرخ را اجرا کنید.','HISTORICAL_TARIFF_SCHEMA_REQUIRED');
            $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$agency]);
            $q=$pdo->prepare('SELECT id FROM students WHERE agency_id=? AND id=? FOR UPDATE');$q->execute([$agency,$student]);
            if(!$q->fetchColumn())throw new AuthException(404,'دانش‌آموز یافت نشد.','STUDENT_NOT_FOUND');
            $history=self::rows($pdo,'SELECT service_id,effective_from,effective_to FROM service_assignment_effective_dates
                WHERE agency_id=? AND student_id=? ORDER BY effective_from,id FOR UPDATE',[$agency,$student]);
            $a=EffectiveDatedFinancialTimeline::assignmentOn($history,$from);
            if(!$a||$a['effective_to']===null||$a['effective_to']<$last)
                throw new AuthException(409,'سند باید داخل یک تخصیص خاتمه‌یافته باشد.','HISTORICAL_TARIFF_ASSIGNMENT_REQUIRED');
            $partition=EffectiveDatedFinancialTimeline::assignmentPartition($history,$from,$to);
            if(count($partition)!==1||(int)$partition[0]['serviceId']!==(int)$a['service_id'])
                throw new AuthException(409,'بازه نرخ‌نامه دارای تداخل یا وقفه است.','HISTORICAL_TARIFF_ASSIGNMENT_REQUIRED');
            $service=(int)$a['service_id'];$start=$a['effective_from'];
            $identity=self::rows($pdo,'SELECT driver_id,vehicle_id FROM school_service_identity_periods
                WHERE agency_id=? AND student_id=? AND service_id=? AND effective_from<=? AND effective_to>=?
                ORDER BY id FOR UPDATE',[$agency,$student,$service,$from,$last]);
            if(count($identity)!==1||!(int)$identity[0]['driver_id']||!(int)$identity[0]['vehicle_id'])
                throw new AuthException(409,'راننده و خودروی تاریخی باید مستند باشند.','DISTANCE_HISTORICAL_IDENTITY_REQUIRED');
            $driver=(int)$identity[0]['driver_id'];$vehicle=(int)$identity[0]['vehicle_id'];
            // Reject an inconsistent immutable archive before it can poison
            // future previews. Signed streams are stronger than attestation.
            $rates=self::rows($pdo,"SELECT p.*,ch.driver_id,ch.vehicle_id,ch.decision_snapshot FROM vehicle_class_rate_periods p
                JOIN vehicle_class_changes ch ON ch.id=p.change_id AND ch.agency_id=p.agency_id
                WHERE p.agency_id=? AND p.subject_id=? AND p.service_id=? ORDER BY p.effective_date,p.id FOR UPDATE",
                [$agency,$student,$service]);
            if($rates){
                $original=HistoricalDistanceTimeline::original($rates,$driver,$vehicle,$from,$to);
                $old=$sheet['rates'][$sheet['oldDistanceKm']];
                foreach($original as $segment){
                    if($segment['vehicleClass']!==$sheet['vehicleClass']||$segment['feeSource']!==$sheet['feeSource']
                        ||$segment['oldParent']!==$old['parentMonthly']||$segment['oldDriver']!==$old['driverMonthly'])
                        throw new AuthException(409,'نرخ‌نامه با نرخ یا کلاس ثبت‌شده همین بازه مغایرت دارد.','HISTORICAL_TARIFF_ARCHIVE_CONFLICT');
                }
                $basis=HistoricalDistanceEvidence::signedBasis($rates,$driver,$vehicle,$from,$to);
                if($basis&&$basis['oldDistanceKm']!==$sheet['oldDistanceKm'])
                    throw new AuthException(409,'مسافت قدیم با مستند ثبت‌شده مغایرت دارد.','HISTORICAL_TARIFF_ARCHIVE_CONFLICT');
            }
            $hash=self::digest($agency,$student,$service,$start,$driver,$vehicle,$from,$to,$sheet);
            $overlap=self::rows($pdo,'SELECT id,evidence_hash FROM historical_assignment_tariff_archives
                WHERE agency_id=? AND student_id=? AND service_id=? AND assignment_start=?
                AND effective_from<? AND effective_to>? ORDER BY id FOR UPDATE',[$agency,$student,$service,$start,$to,$from]);
            if(count($overlap)===1&&hash_equals($overlap[0]['evidence_hash'],$hash))
                return ['archiveId'=>(int)$overlap[0]['id'],'alreadyArchived'=>true];
            if($overlap)throw new AuthException(409,'برای این بازه مستند دیگری وجود دارد؛ بازنویسی مستند تاریخی مجاز نیست.','HISTORICAL_TARIFF_ARCHIVE_OVERLAP');
            $pdo->prepare('INSERT INTO historical_assignment_tariff_archives(agency_id,student_id,service_id,assignment_start,
                driver_id,vehicle_id,effective_from,effective_to,evidence_hash,sheet_json,recorded_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$agency,$student,$service,$start,$driver,$vehicle,$from,$to,$hash,json_encode($sheet,JSON_THROW_ON_ERROR),$user]);
            $id=(int)$pdo->lastInsertId();
            OperationsService::audit($user,$agency,'archive_historical_tariff','students',$student);
            return ['archiveId'=>$id,'alreadyArchived'=>false];
        });
    }

    /** Read a verified, closed assignment's original rate for payroll.
     * The observed transfer cache is NOT documentary rate evidence. */
    public static function payrollBasis(PDO $pdo,int $agency,int $student,int $service,int $driver,
        string $assignmentStart,string $from,string $last):?array
    {
        if(!self::schemaReady($pdo))return null;
        $to=EffectiveDatedFinancialTimeline::next($last);
        $rows=self::rows($pdo,'SELECT * FROM historical_assignment_tariff_archives
            WHERE agency_id=? AND student_id=? AND service_id=? AND assignment_start=? AND effective_from<? AND effective_to>?
            ORDER BY id',[$agency,$student,$service,$assignmentStart,$to,$from]);
        if(!$rows)return null;
        $reject=static function():never{
            throw new AuthException(409,'مستند نرخ انتقال برای تمام بازه و راننده تاریخی معتبر نیست.','HISTORICAL_TARIFF_ARCHIVE_CONFLICT');
        };
        if(count($rows)!==1)$reject();
        $r=$rows[0];
        if($r['effective_from']>$from||$r['effective_to']<$to||(int)$r['driver_id']!==$driver)$reject();
        $identity=self::rows($pdo,'SELECT driver_id,vehicle_id FROM school_service_identity_periods
            WHERE agency_id=? AND student_id=? AND service_id=? AND effective_from<=? AND effective_to>=?
            ORDER BY id',[$agency,$student,$service,$from,$last]);
        if(count($identity)!==1||(int)$identity[0]['driver_id']!==$driver
            ||(int)$identity[0]['vehicle_id']!==(int)$r['vehicle_id'])$reject();
        $sheet=json_decode($r['sheet_json'],true,512,JSON_THROW_ON_ERROR);
        $digest=self::digest($agency,$student,$service,$assignmentStart,$driver,(int)$r['vehicle_id'],
            $r['effective_from'],$r['effective_to'],$sheet);
        if(!hash_equals($r['evidence_hash'],$digest))$reject();
        $rate=$sheet['rates'][$sheet['oldDistanceKm']]??null;
        if(!is_array($rate)||!is_int($rate['driverMonthly']??null)||$rate['driverMonthly']<0
            ||!in_array($sheet['feeSource']??null,ServicePricing::SOURCES,true))$reject();
        return ['driverMonthly'=>$rate['driverMonthly'],'feeSource'=>$sheet['feeSource'],
            'distanceKm'=>$sheet['oldDistanceKm'],'vehicleClass'=>$sheet['vehicleClass'],
            'archiveId'=>(int)$r['id']];
    }

    /**
     * A transfer event stores the exact source basis observed before moving a
     * member. It can support payroll only when the old identity covers the
     * complete requested period and the selected tariff row still reproduces
     * both recorded monthly amounts exactly. A destination cache, stale rate,
     * agreed amount or incomplete identity never qualifies.
     */
    public static function payrollBasisFromObservedTariff(PDO $pdo,int $agency,int $student,int $service,
        int $driver,string $from,string $last,array $observed):?array
    {
        if(!self::schemaReady($pdo)||!self::observedTariffShapeMatches(
            $observed,$agency,$student,$service,$driver))return null;
        $identity=self::rows($pdo,'SELECT driver_id,vehicle_id FROM school_service_identity_periods
            WHERE agency_id=? AND student_id=? AND service_id=? AND effective_from<=? AND effective_to>=?
            ORDER BY id',[$agency,$student,$service,$from,$last]);
        if(count($identity)!==1||(int)$identity[0]['driver_id']!==$driver||!(int)$identity[0]['vehicle_id'])return null;

        $source=(string)$observed['studentFeeSource'];
        $class=(int)$observed['vehicleClass'];$distance=$observed['distanceKm'];
        $school=(int)$observed['schoolId'];$captured=$observed['tariffScheduleEvidence']??null;
        if($captured!==null){
            if(!is_array($captured)||!self::observedTariffSnapshotMatches($observed,$captured))return null;
            $parent=(int)$captured['parentMonthlyIrr'];$driverMonthly=(int)$captured['driverMonthlyIrr'];
        }else{
            try{
                if($source==='taxi'){
                    if(!self::isPublishedTaxiYear($observed['academicYear']??null))return null;
                    $quote=TaxiOrganizationTariffs::quotePublishedStudent($pdo,$agency,$school,$class,$distance);
                    $parent=(int)($quote['parentPayableMonthly']??$quote['parentMonthly']??-1);
                    $driverMonthly=(int)($quote['driverMonthly']??-1);
                }elseif($source==='agency'){
                    $year=(string)(($observed['academicYear']??null)?:AgencySchoolTariffs::YEAR);
                    $amount=AgencySchoolTariffs::quote($pdo,$agency,$school,$year,$distance,$class);
                    if($amount===null)return null;
                    $parent=(int)$amount;$driverMonthly=(int)$amount;
                }else{
                    return null;
                }
            }catch(AuthException $e){
                if($e->status===422)return null;
                throw $e;
            }
        }
        if(!self::observedMonthlyRatesMatch($observed,$parent,$driverMonthly))return null;
        return ['driverMonthly'=>$driverMonthly,'feeSource'=>$source,'distanceKm'=>$distance,
            'vehicleClass'=>$class,'identityVehicleId'=>(int)$identity[0]['vehicle_id'],
            'evidenceKind'=>$captured?'captured_selected_tariff':'observed_transfer_matches_selected_tariff'];
    }

    /** Recover a closed, non-transfer assignment only from its existing
     * student/service rate fields when those fields exactly reproduce the
     * immutable annual taxi workbook and a dated driver/vehicle identity
     * covers every requested day. Never use a destination rate or mutable
     * override as historical evidence. */
    public static function payrollBasisFromRecordedTaxiTariff(PDO $pdo,int $agency,int $student,int $service,
        int $driver,string $from,string $last,array $recorded):?array
    {
        if(!self::schemaReady($pdo)||!self::observedTariffShapeMatches($recorded,$agency,$student,$service,$driver)
            ||($recorded['studentFeeSource']??null)!=='taxi'||($recorded['serviceFeeSource']??null)!=='taxi'
            ||!self::isPublishedTaxiYear($recorded['academicYear']??null))return null;
        $identity=self::rows($pdo,'SELECT driver_id,vehicle_id FROM school_service_identity_periods
            WHERE agency_id=? AND student_id=? AND service_id=? AND effective_from<=? AND effective_to>=?
            ORDER BY id',[$agency,$student,$service,$from,$last]);
        if(count($identity)!==1||(int)$identity[0]['driver_id']!==$driver||!(int)$identity[0]['vehicle_id'])return null;
        try{
            $quote=TaxiOrganizationTariffs::quotePublishedStudent($pdo,$agency,(int)$recorded['schoolId'],
                (int)$recorded['vehicleClass'],$recorded['distanceKm']);
        }catch(AuthException $e){if($e->status===422)return null;throw $e;}
        $parent=(int)($quote['parentPayableMonthly']??$quote['parentMonthly']??-1);
        $driverMonthly=(int)($quote['driverMonthly']??-1);
        if(!self::observedMonthlyRatesMatch($recorded,$parent,$driverMonthly))return null;
        return ['driverMonthly'=>$driverMonthly,'feeSource'=>'taxi','distanceKm'=>$recorded['distanceKm'],
            'vehicleClass'=>(int)$recorded['vehicleClass'],'identityVehicleId'=>(int)$identity[0]['vehicle_id'],
            'evidenceKind'=>'recorded_rate_matches_published_taxi_tariff'];
    }

    /** Pure boundary used by the report and deterministic regression tests. */
    public static function observedTariffShapeMatches(array $observed,int $agency,int $student,int $service,int $driver):bool
    {
        return (int)($observed['studentId']??0)===$student
            &&(int)($observed['schoolId']??0)>0
            &&(int)($observed['serviceId']??0)===$service
            &&(int)($observed['driverId']??0)===$driver
            &&in_array($observed['studentFeeSource']??null,['taxi','agency'],true)
            &&in_array((int)($observed['vehicleClass']??0),[1,2,3],true)
            &&is_numeric($observed['distanceKm']??null)&&(float)$observed['distanceKm']>=3
            &&is_numeric($observed['parentMonthlyIrr']??null)&&(float)$observed['parentMonthlyIrr']>=0
            &&is_numeric($observed['driverMonthlyIrr']??null)&&(float)$observed['driverMonthlyIrr']>=0
            &&(int)($observed['agencyId']??$agency)===$agency;
    }

    public static function observedMonthlyRatesMatch(array $observed,int $parentMonthly,int $driverMonthly):bool
    {
        return is_numeric($observed['parentMonthlyIrr']??null)
            &&is_numeric($observed['driverMonthlyIrr']??null)
            &&$parentMonthly===(int)$observed['parentMonthlyIrr']
            &&$driverMonthly===(int)$observed['driverMonthlyIrr'];
    }

    public static function observedTariffSnapshotMatches(array $observed,array $snapshot):bool
    {
        $year=($observed['studentFeeSource']??null)==='taxi'?TaxiOrganizationTariffs::YEAR
            :(string)(($observed['academicYear']??null)?:AgencySchoolTariffs::YEAR);
        return ($snapshot['feeSource']??null)===($observed['studentFeeSource']??null)
            &&(int)($snapshot['schoolId']??0)===(int)($observed['schoolId']??0)
            &&(string)($snapshot['academicYear']??'')===$year
            &&(int)($snapshot['vehicleClass']??0)===(int)($observed['vehicleClass']??0)
            &&is_numeric($snapshot['distanceKm']??null)
            &&is_numeric($observed['distanceKm']??null)
            &&(float)$snapshot['distanceKm']===(float)$observed['distanceKm']
            &&is_numeric($snapshot['parentMonthlyIrr']??null)
            &&is_numeric($snapshot['driverMonthlyIrr']??null)
            &&self::observedMonthlyRatesMatch($observed,(int)$snapshot['parentMonthlyIrr'],(int)$snapshot['driverMonthlyIrr']);
    }

    /** One archived sheet must cover the entire correction, and its identity
     * and content must still match. Partial sheets cannot be silently merged. */
    public static function resolve(PDO $pdo,int $agency,int $student,int $service,array $assignment,int $driver,int $vehicle,
        string $from,string $to,int $newDistance):?array
    {
        if(!self::schemaReady($pdo))return null;
        $rows=self::rows($pdo,'SELECT * FROM historical_assignment_tariff_archives
            WHERE agency_id=? AND student_id=? AND service_id=? AND assignment_start=? AND effective_from<? AND effective_to>?
            ORDER BY id FOR UPDATE',[$agency,$student,$service,$assignment['effective_from'],$to,$from]);
        if(!$rows)return null;
        if(count($rows)!==1||$rows[0]['effective_from']>$from||$rows[0]['effective_to']<$to
            ||(int)$rows[0]['driver_id']!==$driver||(int)$rows[0]['vehicle_id']!==$vehicle)
            throw new AuthException(409,'مستند نرخ تمام بازه و هویت تاریخی را پوشش نمی‌دهد.','HISTORICAL_TARIFF_ARCHIVE_INCOMPLETE');
        $r=$rows[0];$sheet=json_decode($r['sheet_json'],true,512,JSON_THROW_ON_ERROR);
        $digest=self::digest($agency,$student,$service,$assignment['effective_from'],$driver,$vehicle,
            $r['effective_from'],$r['effective_to'],$sheet);
        if(!hash_equals($r['evidence_hash'],$digest))
            throw new AuthException(409,'مستند نرخ تاریخی تغییر کرده یا ناسازگار است.','HISTORICAL_TARIFF_ARCHIVE_CONFLICT');
        $old=$sheet['rates'][$sheet['oldDistanceKm']]??null;$new=$sheet['rates'][$newDistance]??null;
        if(!$old||!$new)
            throw new AuthException(409,'نرخ دقیق مسافت در مستند بایگانی‌شده وجود ندارد.','HISTORICAL_TARIFF_ARCHIVE_RATE_MISSING');
        $e=HistoricalStudentDistanceChange::evidence([
            'oldDistanceKm'=>$sheet['oldDistanceKm'],'vehicleClass'=>$sheet['vehicleClass'],'feeSource'=>$sheet['feeSource'],
            'oldParent'=>$old['parentMonthly'],'oldDriver'=>$old['driverMonthly'],'newParent'=>$new['parentMonthly'],
            'newDriver'=>$new['driverMonthly'],'reference'=>$sheet['reference']]);
        return ['evidence'=>$e,'archiveId'=>(int)$r['id'],'hash'=>$digest,'recordedBy'=>(int)$r['recorded_by'],
            'from'=>$r['effective_from'],'to'=>$r['effective_to']];
    }
}
