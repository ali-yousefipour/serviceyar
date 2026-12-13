<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/**
 * Independent, read-only actual-start review. No document or assignment writes
 * are performed here. Historical driver labels are deliberately current labels.
 */
final class ActualServiceStartReview
{
    private static function access(int $user,int $agency): PDO
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.manage');
        Authorization::requirePermission($user,'students.view');
        Authorization::requirePermission($user,'finance.view');
        Authorization::requirePermission($user,'finance.manage');
        $pdo=Connection::get();
        if(!PayrollAssignmentDates::schemaReady($pdo))
            throw new AuthException(503,'ابتدا میگریشن تاریخ واقعی خدمت را اجرا کنید.','SERVICE_ASSIGNMENT_DATES_SCHEMA_REQUIRED');
        return $pdo;
    }

    public static function context(int $user,int $agency,int $student):array
    {
        $pdo=self::access($user,$agency);
        $q=$pdo->prepare('SELECT st.id,st.first_name,st.last_name,sc.name AS school_name,
            st.monthly_fee,st.driver_base_monthly,st.fee_source,st.academic_year,st.tariff_distance_km,st.tariff_vehicle_class,st.is_active
            FROM students st LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
            WHERE st.id=? AND st.agency_id=?');
        $q->execute([$student,$agency]);$record=$q->fetch(PDO::FETCH_ASSOC);
        if(!$record)throw new AuthException(404,'دانش‌آموز یافت نشد.','NOT_FOUND');
        // Include ended/detached history as well as a current membership with no recorded date.
        $q=$pdo->prepare('SELECT p.id,p.service_id,p.effective_from,p.effective_to,sv.title,
            sv.driver_id,sv.is_active AS service_active,sv.status AS service_status,sv.fee_source AS service_fee_source,dr.vehicle_id,dr.first_name AS driver_first_name,dr.last_name AS driver_last_name,
            vh.model AS vehicle_model,vh.plate AS vehicle_plate,
            EXISTS(SELECT 1 FROM service_students ss WHERE ss.service_id=sv.id AND ss.student_id=?) AS membership
            FROM (
                SELECT id,service_id,effective_from,effective_to
                FROM service_assignment_effective_dates WHERE agency_id=? AND student_id=?
                UNION ALL
                SELECT NULL,ss.service_id,NULL,NULL FROM service_students ss
                JOIN services sx ON sx.id=ss.service_id AND sx.agency_id=?
                WHERE ss.student_id=? AND NOT EXISTS (
                    SELECT 1 FROM service_assignment_effective_dates ad
                    WHERE ad.agency_id=sx.agency_id AND ad.service_id=ss.service_id AND ad.student_id=ss.student_id
                )
            ) p JOIN services sv ON sv.id=p.service_id AND sv.agency_id=?
            LEFT JOIN drivers dr ON dr.id=sv.driver_id AND dr.agency_id=sv.agency_id
            LEFT JOIN vehicles vh ON vh.id=dr.vehicle_id AND vh.agency_id=sv.agency_id
            ORDER BY p.effective_from,p.id,p.service_id');
        $q->execute([$student,$agency,$student,$agency,$student,$agency]);
        $periods=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$pdo->prepare("SELECT id,contract_no,status,amount,start_date,end_date FROM contracts
            WHERE agency_id=? AND party_type='student' AND party_id=? ORDER BY id");
        $q->execute([$agency,$student]);$contracts=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$pdo->prepare("SELECT id,amount,status FROM invoices
            WHERE agency_id=? AND party_type='student' AND party_id=? ORDER BY id");
        $q->execute([$agency,$student]);$invoices=$q->fetchAll(PDO::FETCH_ASSOC);
        return ['student'=>$record,'periods'=>$periods,'contracts'=>$contracts,'invoices'=>$invoices];
    }

    private static function date(mixed $value):bool
    {
        return is_string($value)&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)===1
            &&OperationsService::validDate($value);
    }

    /** Inclusive intersection; null end means open, null start means unknown. */
    public static function intersection(string $start,?string $end,?string $otherStart,?string $otherEnd):?array
    {
        if($otherStart===null)return ['from'=>null,'to'=>null,'days'=>null,'unknown'=>true];
        $from=max($start,$otherStart);
        $to=$end===null?$otherEnd:($otherEnd===null?$end:min($end,$otherEnd));
        if($to!==null&&$from>$to)return null;
        return ['from'=>$from,'to'=>$to,'days'=>$to===null?null:self::days($from,$to),'unknown'=>false];
    }

    private static function days(string $from,string $to):int
    {
        return (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days+1;
    }

    public static function serviceDays(?string $start,?string $end,string $from,string $to):?int
    {
        if($start===null)return null;
        $first=max($start,$from);$last=$end===null?$to:min($end,$to);
        return $first>$last?0:self::days($first,$last);
    }

    /** A later non-overlapping candidate is guidance, never an automatic
     * boundary edit or proof of the actual service date. */
    public static function nonOverlappingCandidate(string $start,?string $end,array $others,string $today):?string
    {
        $candidate=$start;
        for($i=0;$i<=count($others);$i++){
            $next=$candidate;
            foreach($others as $other){
                if(self::intersection($candidate,$end,$other['effective_from'],$other['effective_to'])===null)continue;
                if($other['effective_from']===null||$other['effective_to']===null)return null;
                $next=max($next,(new \DateTimeImmutable($other['effective_to']))->modify('+1 day')->format('Y-m-d'));
            }
            if($next>$today||($end!==null&&$next>$end))return null;
            if($next===$candidate)return $candidate===$start?null:$candidate;
            $candidate=$next;
        }
        return null;
    }

    private static function windows(mixed $raw,?string $old,string $date):array
    {
        if(!is_array($raw)||!array_is_list($raw)||count($raw)<1||count($raw)>15)
            throw new AuthException(422,'بازه ماهانه بررسی نامعتبر است.','INVALID_START_REVIEW_PERIODS');
        $out=[];$previous=null;
        foreach($raw as $window){
            $from=$window['from']??null;$to=$window['to']??null;
            if(!self::date($from)||!self::date($to)||$from>$to||ContractBilling::accountingMonth($from)!==['from'=>$from,'to'=>$to]||
                self::days($from,$to)<28||self::days($from,$to)>31||
                ($previous!==null&&(new \DateTimeImmutable($previous))->modify('+1 day')->format('Y-m-d')!==$from))
                throw new AuthException(422,'ماه‌های بررسی باید کامل و متوالی باشند.','INVALID_START_REVIEW_PERIODS');
            $out[]=['from'=>$from,'to'=>$to];$previous=$to;
        }
        $first=min($old??$date,$date);$last=max($old??$date,$date);
        if($out[0]['from']>$first||$previous<$last)
            throw new AuthException(422,'همه ماه‌های متاثر از تاریخ اصلاح را انتخاب کنید.','INCOMPLETE_START_REVIEW_PERIODS');
        return $out;
    }

    public static function preview(int $user,int $agency,int $service,int $student,array $input):array
    {
        $ctx=self::context($user,$agency,$student);
        $date=$input['actualServiceStart']??null;$reason=$input['startReason']??null;
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if(!self::date($date)||$date>$today)
            throw new AuthException(422,'تاریخ واقعی شروع باید معتبر و حداکثر امروز باشد.','INVALID_SERVICE_START_DATE');
        if(!is_string($reason)||trim($reason)===''||mb_strlen(trim($reason))>500)
            throw new AuthException(422,'علت اصلاح الزامی است.','SERVICE_START_REASON_REQUIRED');
        $periodId=filter_var($input['periodId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if($periodId===false)throw new AuthException(422,'دوره خدمت را انتخاب کنید.','INVALID_SERVICE_PERIOD');
        $target=null;$others=[];
        foreach($ctx['periods'] as $p){
            if((int)$p['service_id']===$service&&(int)$p['id']===$periodId){$target=$p;continue;}
            $others[]=$p;
        }
        if($target===null)throw new AuthException(404,'دوره خدمت یافت نشد.','SERVICE_PERIOD_NOT_FOUND');
        $old=$target['effective_from'];$end=$target['effective_to'];
        if($end!==null&&$date>$end)
            throw new AuthException(422,'شروع خدمت نمی‌تواند پس از پایان دوره باشد.','SERVICE_END_BEFORE_START');
        $windows=self::windows($input['months']??null,$old,$date);
        $conflicts=[];
        foreach($others as $other){
            $overlap=self::intersection($date,$end,$other['effective_from'],$other['effective_to']);
            if($overlap!==null)$conflicts[]=['period'=>$other,'intersection'=>$overlap];
        }
        $driver=(int)$target['driver_id'];$months=[];
        // Multiple legacy assignments are eligible only if all other periods
        // are completely outside the accounting months under correction.
        // Same-service closed history is not uniquely representable by the
        // current payroll engine's single closed-period projection.
        $isolated=true;
        foreach($others as $other){
            if($end!==null&&(int)$other['service_id']===$service){$isolated=false;break;}
            if(self::intersection($windows[0]['from'],$windows[count($windows)-1]['to'],$other['effective_from'],$other['effective_to'])!==null){
                $isolated=false;break;
            }
        }
        $canEstimate=!$conflicts&&$isolated&&$driver>0&&($end===null?(int)$target['membership']===1:((int)$target['service_active']===1&&$target['service_status']==='active'));
        foreach($windows as $window){
            $from=$window['from'];$to=$window['to'];
            $row=$window+['beforeDays'=>self::serviceDays($old,$end,$from,$to),
                'afterDays'=>self::serviceDays($date,$end,$from,$to),
                'before'=>null,'after'=>null,'blockingReasonCodes'=>[]];
            if($canEstimate){
                try{
                    $row['before']=OperationsService::previewDriverTotals($user,$agency,$from,$to,[$driver],$row['beforeDays']===0)[0]??null;
                    $row['after']=OperationsService::previewAssignmentStart($user,$agency,$from,$to,$service,$student,$driver,$date,$row['afterDays']===0,$end===null?null:(int)$target['id']);
                }catch(AuthException $e){
                    if(!in_array($e->status,[409,422],true))throw $e;
                    $row['blockingReasonCodes'][]=$e->codeName;
                }
            }else $row['blockingReasonCodes'][]=$conflicts?'OVERLAPPING_SERVICE_ASSIGNMENT_DATES':'HISTORICAL_ASSIGNMENT_RECONSTRUCTION_REQUIRED';
            $months[]=$row;
        }
        return ['period'=>$target,'proposedStart'=>$date,'conflicts'=>$conflicts,'months'=>$months,
            'driverEstimateAvailable'=>$canEstimate,'isolatedAffectedMonths'=>$isolated,
            'nonOverlappingCandidate'=>$conflicts?self::nonOverlappingCandidate($date,$end,$others,$today):null,
            'financialImpactVerified'=>false,'canApply'=>false,
            'blockingReasonCodes'=>['DEPENDENT_DOCUMENT_RECONSTRUCTION_REQUIRED'],
            'contracts'=>$ctx['contracts'],'invoices'=>$ctx['invoices'],
            'note'=>'برآورد حقوق در این مرحله صرفاً آزمایشی است و ممکن است از مبانی جاری موتور استفاده کند؛ مبانی تاریخی هنوز تأیید نشده‌اند. تا بازسازی آثار قرارداد، فاکتور و اسناد وابسته، ثبت نهایی در این مسیر مجاز نیست.'];
    }
}
