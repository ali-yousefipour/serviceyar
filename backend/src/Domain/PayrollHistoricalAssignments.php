<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use DateTimeImmutable;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Documentary, period-scoped allocation; never alter approved driver changes,
 * signed vehicle rates, recorded work, invoices or finalized payroll.
 */
final class PayrollHistoricalAssignments
{
    public static function schemaReady(PDO $pdo):bool
    {
        try{$pdo->query('SELECT id FROM payroll_historical_assignment_evidence LIMIT 0');return true;}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)return false;throw $e;}
    }

    private static function requireSchema(PDO $pdo):void
    {
        if(!self::schemaReady($pdo))throw new AuthException(503,'ابتدا میگریشن ۰۱۷۷ تخصیص تاریخی راننده را اجرا کنید.','PAYROLL_HISTORICAL_ASSIGNMENT_SCHEMA_REQUIRED');
        try{$pdo->query('SELECT token_hash FROM payroll_remediation_previews LIMIT 0');}
        catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1146)throw new AuthException(503,'ابتدا میگریشن ۰۱۷۵ را اجرا کنید.','PAYROLL_REMEDIATION_PREVIEW_SCHEMA_REQUIRED');throw $e;}
    }

    public static function sourceHash(int $current,?string $actualStart,array $changes):string
    {
        $normalized=array_map(static fn($c)=>[(int)$c['id'],(int)$c['old_driver_id'],(int)$c['new_driver_id'],(string)$c['reviewed_at']],$changes);
        return hash('sha256',json_encode([$current,$actualStart?:null,$normalized],JSON_THROW_ON_ERROR));
    }

    public static function allowedDriverIds(int $current,array $changes):array
    {
        $ids=[$current];
        foreach($changes as $c){$ids[]=(int)$c['old_driver_id'];$ids[]=(int)$c['new_driver_id'];}
        return array_values(array_unique(array_filter($ids,static fn($id)=>$id>0)));
    }

    /** Whether the current driver's undated/current basis can describe the full selected period. */
    public static function currentDriverCoversPeriod(array $transitions,int $driver,string $from):bool
    {
        if(!$transitions)return true;
        usort($transitions,static fn(array $a,array $b):int=>strcmp(
            (string)$a['new_first_service_date'],(string)$b['new_first_service_date']));
        $latest=$transitions[count($transitions)-1];
        return (int)$latest['new_driver_id']===$driver&&
            (string)$latest['new_first_service_date']<=$from;
    }

    public static function history(PDO $pdo,int $agency,int $service,int $current,string $from):array
    {
        $wholeChangesOnly=PartialDriverChanges::wholeServicePredicate($pdo,'driver_changes');
        $q=$pdo->prepare("SELECT id,service_id,old_driver_id,new_driver_id,reviewed_at FROM driver_changes
            WHERE agency_id=? AND service_id=? AND status='approved' AND reviewed_at>=? $wholeChangesOnly
            ORDER BY reviewed_at,id");
        $q->execute([$agency,$service,$from]);$changes=$q->fetchAll(PDO::FETCH_ASSOC);
        $ids=self::allowedDriverIds($current,$changes);$drivers=[];
        if($ids){
            $q=$pdo->prepare('SELECT id,first_name,last_name,is_active FROM drivers WHERE agency_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY id');
            $q->execute(array_merge([$agency],$ids));$drivers=$q->fetchAll(PDO::FETCH_ASSOC);
        }
        return ['changes'=>$changes,'drivers'=>$drivers,
            'transitions'=>ServiceDriverTransitions::history($pdo,$agency,$service)];
    }

    private static function date(mixed $value):bool
    {
        return is_string($value)&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)&&OperationsService::validDate($value);
    }

    private static function integer(mixed $value,int $max):int|false
    {
        if(!is_int($value)&&(!is_string($value)||!preg_match('/^(?:0|[1-9][0-9]*)$/D',$value)))return false;
        return filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>$max]]);
    }

    /** Operator-confirmed fallback from this pupil's service fee, never
     * the aggregate service cache (which is already net). Taxi payroll
     * stores a driver share; agency/agreed payroll stores deductible gross.
     * Preserve the engine's basis contract so 18.8% is withheld once only.
     */
    public static function serviceFeeProposal(mixed $raw,string $source):?array
    {
        $gross=self::integer($raw,999999999999);
        if($gross===false||$gross===0||!in_array($source,['taxi','agency','agreed'],true))return null;
        $settlement=PayrollEngine::finalize([1=>$gross])[1];
        $net=$settlement['net_earned'];
        return ['monthlyIrr'=>$source==='taxi'?$net:$gross,
            'grossMonthlyIrr'=>$gross,'netMonthlyIrr'=>$net,
            'deductionsMonthlyIrr'=>$settlement['total_deductions'],
            'source'=>'service_fee_less_deductions',
            'reason'=>'پیشنهاد از مبلغ ماهانه همین دانش‌آموز و کسورات ۱۸٫۸ درصد؛ تطبیق مبلغ با دوره راننده قبلی الزامی است.'];
    }

    /**
     * A reviewed transition is stronger evidence than an operator's estimated
     * allocation. A driver cannot receive salary for a known no-service gap
     * or for days assigned to another driver.
     */
    public static function validateTimeline(array $segments,array $transitions):void
    {
        if(!$transitions)return;
        usort($transitions,static fn($a,$b)=>strcmp((string)$a['new_first_service_date'],(string)$b['new_first_service_date']));
        $previous=null;
        foreach($transitions as $transition){
            if($previous!==null && (
                (int)$transition['old_driver_id']!==(int)$previous['new_driver_id'] ||
                $transition['old_last_service_date']<$previous['new_first_service_date']))
                throw new AuthException(409,'سوابق تغییر راننده پیوستگی معتبر ندارند و باید بازبینی شوند.','INCONSISTENT_DRIVER_TRANSITION_HISTORY');
            $previous=$transition;
        }
        foreach($segments as $segment){
            $end=new DateTimeImmutable($segment['to']);
            for($date=new DateTimeImmutable($segment['from']);$date<=$end;$date=$date->modify('+1 day')){
                $day=$date->format('Y-m-d');
                $expected=(int)$transitions[0]['old_driver_id'];
                foreach($transitions as $transition){
                    if($day<=$transition['old_last_service_date'])break;
                    if($day<$transition['new_first_service_date']){$expected=0;break;}
                    $expected=(int)$transition['new_driver_id'];
                }
                $given=(int)$segment['driverId'];
                // A zero-service day remains valid even when a driver was
                // assigned; a nonzero driver must match the dated assignment.
                if($given!==0 && $given!==$expected)
                    throw new AuthException(422,'روز خدمت با تاریخ مستند رانندگان یا فاصله بدون سرویس تطبیق ندارد.','HISTORICAL_DRIVER_TIMELINE_MISMATCH');
                if($expected===0 && $given!==0)
                    throw new AuthException(422,'روز بدون خدمت نباید به نام راننده ثبت شود.','HISTORICAL_DRIVER_GAP_PAY_FORBIDDEN');
            }
        }
    }

    /** Every calendar day must be accounted for exactly once, including explicit no-service days. */
    public static function normalize(string $from,string $to,?string $actualStart,array $allowed,mixed $raw,?int $currentDriver=null,array $transitions=[]):array
    {
        if(!self::date($from)||!self::date($to)||$from>$to||!is_array($raw)||!array_is_list($raw)||count($raw)<1||count($raw)>31)
            throw new AuthException(422,'بازه‌های تخصیص تاریخی معتبر نیستند.','INVALID_HISTORICAL_ASSIGNMENT');
        $rows=[];
        foreach($raw as $r){
            if(!is_array($r))throw new AuthException(422,'ردیف تخصیص نامعتبر است.','INVALID_HISTORICAL_ASSIGNMENT');
            $lo=$r['from']??null;$hi=$r['to']??null;
            $driver=self::integer($r['driverId']??null,PHP_INT_MAX);
            $rate=self::integer($r['monthlyIrr']??null,999999999999);
            if(!self::date($lo)||!self::date($hi)||$lo<$from||$hi>$to||$lo>$hi||$driver===false||$rate===false||
                ($driver===0&&$rate!==0)||($driver>0&&(!in_array($driver,$allowed,true)||($actualStart&&$driver===$currentDriver&&$lo<$actualStart))))
                throw new AuthException(422,'تاریخ، راننده یا نرخ مستند یکی از بازه‌ها نامعتبر است.','INVALID_HISTORICAL_ASSIGNMENT');
            $rows[]=['from'=>$lo,'to'=>$hi,'driverId'=>$driver,'monthlyIrr'=>$rate];
        }
        usort($rows,static fn($a,$b)=>strcmp($a['from'],$b['from']));
        $cursor=$from;
        foreach($rows as $r){
            if($r['from']!==$cursor)throw new AuthException(422,'بازه‌ها باید بدون هم‌پوشانی یا روز بدون تعیین تکلیف باشند.','INVALID_HISTORICAL_ASSIGNMENT_COVERAGE');
            $cursor=(new DateTimeImmutable($r['to']))->modify('+1 day')->format('Y-m-d');
        }
        if($rows[count($rows)-1]['to']!==$to)throw new AuthException(422,'تمام روزهای دوره را تعیین تکلیف کنید.','INVALID_HISTORICAL_ASSIGNMENT_COVERAGE');
        self::validateTimeline($rows,$transitions);
        return $rows;
    }

    /** Derive daily allocation only from complete handover, membership and rate evidence. */
    public static function fromDatedRates(string $from,string $to,int $current,array $changes,array $timeline,array $membership,array $rates): ?array
    {
        if(!$timeline||!$membership||!$rates||count($timeline)!==count($changes))return null;
        $ids=array_map('intval',array_column($changes,'id'));
        $seen=array_map('intval',array_column($timeline,'driver_change_id'));
        sort($ids);sort($seen);if($ids!==$seen)return null;
        usort($timeline,static fn($a,$b)=>strcmp($a['new_first_service_date'],$b['new_first_service_date']));
        if((int)$timeline[count($timeline)-1]['new_driver_id']!==$current)return null;
        $previous=null;
        foreach($timeline as $t){
            if($t['old_last_service_date'] >= $t['new_first_service_date']||
                ($previous!==null&&((int)$t['old_driver_id']!==(int)$previous['new_driver_id']||
                $t['old_last_service_date']<$previous['new_first_service_date'])))return null;
            $previous=$t;
            // Each handover needs its own signed rate boundary, including the
            // unchanged-rate case, not an inference from today's student rate.
            $found=false;
            foreach($rates as $r)if((int)$r['rate_driver_id']===(int)$t['new_driver_id']&&
                $r['effective_date']===$t['new_first_service_date']){$found=true;break;}
            if(!$found)return null;
        }
        usort($rates,static fn($a,$b)=>strcmp($a['effective_date'],$b['effective_date'])?:((int)$a['id']<=>(int)$b['id']));
        $last=null;$lastDate=null;
        foreach($rates as $r){
            $old=self::integer($r['old_monthly_irr'],999999999999);
            $new=self::integer($r['new_monthly_irr'],999999999999);
            if($old===false||$new===false||($last!==null&&$old!==$last)||$lastDate===$r['effective_date'])return null;
            $last=$new;$lastDate=$r['effective_date'];
        }
        $out=[];$end=new DateTimeImmutable($to);
        for($d=new DateTimeImmutable($from);$d<=$end;$d=$d->modify('+1 day')){
            $day=$d->format('Y-m-d');$driver=(int)$timeline[0]['old_driver_id'];$active=0;
            foreach($membership as $m)if($day>=$m['effective_from']&&($m['effective_to']===null||$day<=$m['effective_to']))$active++;
            if($active>1)return null;
            foreach($timeline as $t){
                if($day<=$t['old_last_service_date'])break;
                if($day<$t['new_first_service_date']){$driver=0;break;}
                $driver=(int)$t['new_driver_id'];
            }
            if($active===0)$driver=0;
            $rate=(int)$rates[0]['old_monthly_irr'];
            foreach($rates as $r){if($r['effective_date']>$day)break;$rate=(int)$r['new_monthly_irr'];}
            if(!$driver)$rate=0;
            $i=count($out)-1;
            if($i>=0&&$out[$i]['driverId']===$driver&&$out[$i]['monthlyIrr']===$rate)$out[$i]['to']=$day;
            else $out[]=['from'=>$day,'to'=>$day,'driverId'=>$driver,'monthlyIrr'=>$rate];
        }
        try{return self::normalize($from,$to,null,self::allowedDriverIds($current,$changes),$out,$current,$timeline);}
        catch(AuthException $e){return null;}
    }

    public static function load(PDO $pdo,int $agency,string $from,string $to):array
    {
        if(!self::schemaReady($pdo))return [];
        $q=$pdo->prepare('SELECT e.* FROM payroll_historical_assignment_evidence e
            JOIN (SELECT MAX(id) id FROM payroll_historical_assignment_evidence WHERE agency_id=? AND period_from=? AND period_to=?
            GROUP BY service_id,student_id) latest ON latest.id=e.id WHERE e.agency_id=?');
        $q->execute([$agency,$from,$to,$agency]);$result=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $row['segments']=json_decode($row['segments_json'],true);
            $result[(int)$row['service_id'].':'.(int)$row['student_id']]=$row;
        }
        return $result;
    }

    /** Use the existing discount math, with documented driver/rate and exact days.
     * Round once per student/driver and accounting period, not once per segment.
     */
    public static function amounts(array $segments,int $periodDays,array $discountsByDriver):array
    {
        if($periodDays<1||$periodDays>366)throw new \InvalidArgumentException('Invalid payroll accounting period');
        $totals=[];
        foreach($segments as $s){
            $driver=$s['driverId'];if(!$driver)continue;
            $days=EffectiveDatedFinancialTimeline::days($s['from'],EffectiveDatedFinancialTimeline::next($s['to']));
            if($days<1||$days>$periodDays||!is_int($s['monthlyIrr'])||$s['monthlyIrr']<0)
                throw new AuthException(409,'مبنای دوره حقوق تاریخی نامعتبر است.','INVALID_HISTORICAL_ASSIGNMENT');
            if(!isset($totals[$driver]))$totals[$driver]=['gross'=>new Math\Fraction(0),'discount'=>new Math\Fraction(0),'days'=>0];
            $monthly=new Math\Fraction($s['monthlyIrr']);
            $totals[$driver]['gross']=$totals[$driver]['gross']->add($monthly->mul(new Math\Fraction($days,$periodDays)));
            $totals[$driver]['days']+=$days;
            foreach($discountsByDriver[$driver]??[] as $discount){
                $lo=max($s['from'],(string)$discount['effective_from']);
                $hi=min($s['to'],(new DateTimeImmutable((string)$discount['effective_to']))->modify('-1 day')->format('Y-m-d'));
                if($lo>$hi)continue;
                $overlap=EffectiveDatedFinancialTimeline::days($lo,EffectiveDatedFinancialTimeline::next($hi));
                $rate=(int)$discount['rate_milli_percent'];
                if($rate<1||$rate>100000)throw new AuthException(409,'نرخ تخفیف مستند نامعتبر است.','DISCOUNT_FINANCIAL_RECONCILIATION_REQUIRED');
                $exact=$monthly->mul(new Math\Fraction($rate,100000))->mul(new Math\Fraction($overlap,$periodDays));
                $totals[$driver]['discount']=$totals[$driver]['discount']->add($exact);
            }
        }
        $result=[];
        foreach($totals as $driver=>$n){
            if($n['discount']->compare($n['gross'])>0)
                throw new AuthException(409,'تخفیف راننده از مبنای مستند بیشتر است.','DISCOUNT_FINANCIAL_RECONCILIATION_REQUIRED');
            // These are the final whole-rial student/driver posting components.
            // Preserve the existing gross-minus-discount accounting identity.
            $gross=MoneyRoundingPolicy::roundFinal($n['gross']);
            $discount=MoneyRoundingPolicy::roundFinal($n['discount']);
            $result[$driver]=['amount'=>$gross-$discount,'discount'=>$discount,'days'=>$n['days']];
        }
        return $result;
    }

    private static function scope(int $user,int $agency,array $request):array
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'finance.manage');
        Authorization::requirePermission($user,'services.manage');
        $ids=[];
        foreach(['serviceId','studentId','driverId'] as $key){
            $ids[$key]=self::integer($request[$key]??null,PHP_INT_MAX);
            if(!$ids[$key])throw new AuthException(422,'شناسه تخصیص نامعتبر است.','INVALID_HISTORICAL_ASSIGNMENT');
        }
        $from=$request['from']??null;$to=$request['to']??null;$reason=$request['startReason']??null;
        if(($request['reasonCode']??null)!=='HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED'||!self::date($from)||!self::date($to)||$from>$to||
            !is_string($reason)||trim($reason)===''||mb_strlen(trim($reason))>500)
            throw new AuthException(422,'دوره و مستند تخصیص تاریخی را تکمیل کنید.','INVALID_HISTORICAL_ASSIGNMENT');
        return $ids+['from'=>$from,'to'=>$to,'reason'=>trim($reason)];
    }

    private static function build(int $user,int $agency,array $request,array $scope):array
    {
        $base=PayrollDiscrepancyWizard::plan($user,$agency,['serviceId'=>$scope['serviceId'],'driverId'=>$scope['driverId'],
            'reasonCode'=>'HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED','from'=>$scope['from'],'to'=>$scope['to']],false);
        if($base['resolved'])throw new AuthException(409,'مغایرت تخصیص دیگر فعال نیست.','STALE_PAYROLL_REMEDIATION');
        $student=null;
        foreach($base['students'] as $row)if((int)$row['id']===$scope['studentId'])$student=$row;
        if(!$student)throw new AuthException(409,'دانش‌آموز دیگر در گروه نیست.','STALE_PAYROLL_REMEDIATION');
        $history=$base['assignmentHistory'];
        if(!$history['changes'])throw new AuthException(409,'سوابق تأییدشده تغییر راننده یافت نشد.','STALE_PAYROLL_REMEDIATION');
        $allowed=array_map('intval',array_column($history['drivers'],'id'));
        $actual=$student['documented_start']??null;
        $segments=self::normalize($scope['from'],$scope['to'],$actual,$allowed,$request['segments']??null,$scope['driverId'],$history['transitions']);
        $sourceHash=self::sourceHash($scope['driverId'],$actual,$history['changes']);
        $evidence=['service_id'=>$scope['serviceId'],'student_id'=>$scope['studentId'],'current_driver_id'=>$scope['driverId'],
            'source_hash'=>$sourceHash,'segments'=>$segments];
        $financial=OperationsService::previewHistoricalAssignment($user,$agency,$scope['from'],$scope['to'],$evidence);
        if(!$financial['matched'])throw new AuthException(409,'تخصیص پیشنهادی با شواهد فعلی تطبیق ندارد.','STALE_PAYROLL_REMEDIATION');
        $hash=hash('sha256',json_encode(['historical-assignment-v1',$user,$agency,$scope,$base['group'],$base['service'],
            $student,$history,$evidence,$financial],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        return ['resolved'=>false,'segments'=>$segments,'sourceHash'=>$sourceHash,'driverEstimates'=>$financial['drivers'],
            'financialImpactVerified'=>$financial['verified'],'blockingReasonCodes'=>$financial['blockingReasonCodes'],
            'evidenceHash'=>$hash,'requiresUserConfirmation'=>true,'changesDocumentsAutomatically'=>false];
    }

    public static function preview(int $user,int $agency,array $request):array
    {
        $scope=self::scope($user,$agency,$request);$pdo=Connection::get();self::requireSchema($pdo);
        $plan=self::build($user,$agency,$request,$scope);$token=bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
            ->execute([hash('sha256',$token),$agency,$user,$plan['evidenceHash']]);
        return $plan+['previewVersion'=>$token,'previewTtlSeconds'=>600];
    }

    public static function apply(int $user,int $agency,array $request):array
    {
        $scope=self::scope($user,$agency,$request);$token=$request['previewVersion']??null;
        if(($request['confirmed']??false)!==true||!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))
            throw new AuthException(422,'تأیید و پیش‌نمایش معتبر الزامی است.','INVALID_REMEDIATION_CONFIRMATION');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$scope,$request,$token):array{
            self::requireSchema($pdo);
            $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');$q->execute([$agency]);$q->fetchColumn();
            foreach(['services'=>'serviceId','students'=>'studentId'] as $table=>$field){
                $q=$pdo->prepare('SELECT id FROM '.$table.' WHERE agency_id=? AND id=? FOR UPDATE');
                $q->execute([$agency,$scope[$field]]);
                if(!$q->fetchColumn())throw new AuthException(404,'رکورد تخصیص پیدا نشد.','NOT_FOUND');
            }
            $q=$pdo->prepare("SELECT id FROM driver_changes WHERE agency_id=? AND service_id=? AND status='approved' ORDER BY id FOR UPDATE");
            $q->execute([$agency,$scope['serviceId']]);$q->fetchAll(PDO::FETCH_COLUMN);
            $tokenHash=hash('sha256',$token);
            $q=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL FOR UPDATE');
            $q->execute([$tokenHash,$agency,$user]);$hash=$q->fetchColumn();
            if($hash===false)throw new AuthException(409,'پیش‌نمایش منقضی یا مصرف شده است.','EXPIRED_PAYROLL_REMEDIATION');
            $plan=self::build($user,$agency,$request,$scope);
            if(!hash_equals($plan['evidenceHash'],(string)$hash))throw new AuthException(409,'شواهد تخصیص تغییر کرده است.','STALE_PAYROLL_REMEDIATION');
            $pdo->prepare('INSERT INTO payroll_historical_assignment_evidence(agency_id,service_id,student_id,period_from,period_to,current_driver_id,source_hash,segments_json,reason,actor_id)
                VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$agency,$scope['serviceId'],$scope['studentId'],$scope['from'],$scope['to'],$scope['driverId'],
                $plan['sourceHash'],json_encode($plan['segments'],JSON_THROW_ON_ERROR),$scope['reason'],$user]);
            OperationsService::audit($user,$agency,'payroll_historical_assignment_evidence','service_students',$scope['studentId']);
            $pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$tokenHash]);
            $health=PayrollHealthCheck::report($user,$agency,['from'=>$scope['from'],'to'=>$scope['to']]);
            foreach($health['conflicts']??[] as $conflict)
                if((int)$conflict['studentId']===$scope['studentId']&&(int)$conflict['serviceId']===$scope['serviceId']&&
                    $conflict['reasonCode']==='HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED')
                    throw new AuthException(409,'تخصیص مستند هنوز معتبر نیست؛ هیچ تغییری ثبت نشد.','STALE_PAYROLL_REMEDIATION');
            return ['updated'=>true,'health'=>$health];
        });
    }
}
