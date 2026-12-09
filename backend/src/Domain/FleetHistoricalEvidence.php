<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/** Documentary revisions, independent of operational fleet state and payroll. */
final class FleetHistoricalEvidence
{
    public static function ready(PDO $p):bool
    {
        return (int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fleet_capacity_evidence','fleet_condition_evidence','fleet_parent_feedback_evidence')")->fetchColumn()===3;
    }
    private static function invalid(string $message='شواهد، تاریخ یا تأیید ثبت معتبر نیست.'):never
    {throw new AuthException(422,$message,'INVALID_FLEET_EVIDENCE');}
    private static function stale():never
    {throw new AuthException(409,'سوابق تغییر کرده‌اند؛ پیش‌نمایش را تازه کنید.','FLEET_EVIDENCE_STALE');}
    private static function scope(int $uid,int $aid,bool $write,bool $feedback=false):PDO
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,$write?'drivers.manage':'drivers.view');
        if($feedback)Authorization::requirePermission($uid,$write?'messages.manage':'messages.view');
        $p=Connection::get();
        if(!self::ready($p))throw new AuthException(503,'میگریشن ۰۲۰۴ سوابق مستند ناوگان را وارد کنید.','FLEET_EVIDENCE_SCHEMA_REQUIRED');
        return $p;
    }
    private static function date(mixed $v):string
    {
        if(!is_string($v)||!OperationsService::validDate($v)||$v>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d'))self::invalid('تاریخ مستند گذشته یا امروز لازم است.');
        return $v;
    }
    private static function positive(mixed $v,int $max=PHP_INT_MAX):int
    {
        if(!is_int($v)||$v<1||$v>$max)self::invalid();return $v;
    }
    private static function reference(array $body):string
    {
        $v=$body['evidenceReference']??null;
        if(!is_string($v)||mb_strlen(trim($v))<5||mb_strlen($v)>500||($body['confirmed']??null)!==true)self::invalid('مرجع مستقل و تأیید صریح الزامی است.');
        return trim($v);
    }
    private static function row(PDO $p,string $sql,array $args):?array
    {$q=$p->prepare($sql);$q->execute($args);return $q->fetch(PDO::FETCH_ASSOC)?:null;}
    private static function vehicle(PDO $p,int $aid,int $id,bool $lock=false):array
    {
        $r=self::row($p,'SELECT id,plate,model,capacity FROM vehicles WHERE agency_id=? AND id=?'.($lock?' FOR UPDATE':''),[$aid,$id]);
        if(!$r)throw new AuthException(404,'خودرو یافت نشد.','NOT_FOUND');return $r;
    }
    private static function json(array $data):string{return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    private static function checkVersion(array $body,?array $latest,string $hash):?array
    {
        if($latest&&hash_equals($latest['payload_hash'],$hash))return ['id'=>(int)$latest['id'],'alreadyRecorded'=>true];
        if(!isset($body['expectedVersion'])||!is_int($body['expectedVersion'])||$body['expectedVersion']!==($latest?(int)$latest['id']:0))self::stale();
        return null;
    }
    /** One active identity and one matching assignment are necessary, never
     * enough to prove the historical roster is complete. An independent
     * attestation is required before a free-capacity value is exposed. */
    private static function roster(PDO $p,int $a,int $v,string $date):array
    {
        $sql="SELECT i.id,i.student_id,i.service_id,i.driver_id,i.vehicle_id,i.service_state,
            (SELECT COUNT(*) FROM school_service_identity_periods k WHERE k.agency_id=i.agency_id AND k.student_id=i.student_id AND k.effective_from<=? AND (k.effective_to IS NULL OR k.effective_to>=?)) identity_count,
            CASE WHEN i.service_state='active' AND d.id IS NOT NULL AND s.id IS NOT NULL AND st.id IS NOT NULL
              AND (SELECT COUNT(*) FROM school_service_identity_periods k WHERE k.agency_id=i.agency_id AND k.student_id=i.student_id AND k.effective_from<=? AND (k.effective_to IS NULL OR k.effective_to>=?))=1
              AND (SELECT COUNT(*) FROM service_assignment_effective_dates h WHERE h.agency_id=i.agency_id AND h.student_id=i.student_id AND h.effective_from<=? AND (h.effective_to IS NULL OR h.effective_to>=?))=1
              AND EXISTS(SELECT 1 FROM service_assignment_effective_dates h WHERE h.agency_id=i.agency_id AND h.student_id=i.student_id AND h.service_id=i.service_id AND h.effective_from<=? AND (h.effective_to IS NULL OR h.effective_to>=?))
              THEN 1 ELSE 0 END verified
            FROM school_service_identity_periods i
            LEFT JOIN drivers d ON d.id=i.driver_id AND d.agency_id=i.agency_id
            LEFT JOIN services s ON s.id=i.service_id AND s.agency_id=i.agency_id
            LEFT JOIN students st ON st.id=i.student_id AND st.agency_id=i.agency_id
            WHERE i.agency_id=? AND i.vehicle_id=? AND i.effective_from<=? AND (i.effective_to IS NULL OR i.effective_to>=?)
            ORDER BY i.service_id,i.driver_id,i.student_id,i.id LIMIT 10001";
        $q=$p->prepare($sql);$q->execute([$date,$date,$date,$date,$date,$date,$date,$date,$a,$v,$date,$date]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>10000)self::invalid('تعداد سوابق روز بیش از حد مجاز است.');
        $groups=[];$unknown=[];$members=[];
        foreach($rows as $r){
            if($r['service_state']==='terminated'||$r['service_state']==='suspended'){
                // A contradictory active identity is still an unresolved candidate.
                if((int)$r['identity_count']!==1)$unknown[(int)$r['student_id']]=true;
                continue;
            }
            if(!(int)$r['verified']){$unknown[(int)$r['student_id']]=true;continue;}
            $key=$r['service_id'].':'.$r['driver_id'];$groups[$key]??=['serviceId'=>(int)$r['service_id'],'driverId'=>(int)$r['driver_id'],'memberCount'=>0];
            $groups[$key]['memberCount']++;$members[]=['identityId'=>(int)$r['id'],'studentId'=>(int)$r['student_id'],'serviceId'=>(int)$r['service_id'],'driverId'=>(int)$r['driver_id']];
        }
        // IDs remain inside the archived proof; preview exposes only counts.
        return ['groups'=>array_values($groups),'members'=>$members,'unknownMembers'=>count($unknown),'rosterHash'=>hash('sha256',self::json($rows))];
    }
    public static function capacityPreview(int $uid,int $aid,int $v,mixed $raw):array
    {
        $p=self::scope($uid,$aid,false);self::vehicle($p,$aid,$v);$date=self::date($raw);
        $r=self::roster($p,$aid,$v,$date);unset($r['members']);
        $latest=self::row($p,'SELECT id,nominal_capacity,roster_complete,member_count,peak_used,overlap_peak,unknown_members,evidence_reference,recorded_by,created_at,slots_json,payload_hash FROM fleet_capacity_evidence WHERE agency_id=? AND vehicle_id=? AND service_date=? ORDER BY id DESC LIMIT 1',[$aid,$v,$date]);
        if($latest){
            if(!hash_equals($latest['payload_hash'],hash('sha256',$latest['slots_json'])))throw new AuthException(409,'تمامیت نسخه بایگانی ظرفیت تأیید نشد.','FLEET_EVIDENCE_CORRUPT');
            $proof=json_decode($latest['slots_json'],true,512,JSON_THROW_ON_ERROR);
            $latest['slots']=$proof['slots'];$latest['expectedMemberCount']=$proof['expectedMemberCount']??null;
            unset($latest['slots_json'],$latest['payload_hash']);
        }
        return $r+['date'=>$date,'latest'=>$latest,'expectedVersion'=>$latest?(int)$latest['id']:0];
    }
    /** Sum boundaries at identical times before measuring peak, so adjacent
     * intervals are not considered simultaneous. */
    public static function sweep(array $slots):array
    {
        $boundaries=[];
        foreach($slots as $r){
            if($r['off'])continue;
            foreach([[$r['start'],$r['memberCount'],1],[$r['end'],-$r['memberCount'],-1]] as [$t,$n,$c]){
                $boundaries[$t]??=[0,0];$boundaries[$t][0]+=$n;$boundaries[$t][1]+=$c;
            }
        }
        ksort($boundaries,SORT_STRING);$n=0;$c=0;$peak=0;$overlap=0;
        foreach($boundaries as [$dn,$dc]){$n+=$dn;$c+=$dc;$peak=max($peak,$n);$overlap=max($overlap,$c);}
        return ['peakUsed'=>$peak,'overlapPeak'=>$overlap];
    }
    public static function recordCapacity(int $uid,int $aid,int $v,array $body):array
    {
        self::scope($uid,$aid,true);$date=self::date($body['date']??null);$capacity=self::positive($body['nominalCapacity']??null,1000);$reference=self::reference($body);
        if($body['rosterComplete']??false){
            if(!is_int($body['expectedMemberCount']??null)||$body['expectedMemberCount']<0||$body['expectedMemberCount']>10000)self::invalid('تعداد مستقل اعضای فهرست کامل الزامی است.');
        }
        if(!is_bool($body['rosterComplete']??null)||!is_array($body['slots']??null)||!array_is_list($body['slots'])||count($body['slots'])>1000||!is_string($body['rosterHash']??null))self::invalid();
        return OperationsService::transaction(static function(PDO $p)use($uid,$aid,$v,$body,$date,$capacity,$reference){
            self::vehicle($p,$aid,$v,true);$r=self::roster($p,$aid,$v,$date);
            if(!hash_equals($r['rosterHash'],$body['rosterHash']))self::stale();
            $groups=[];foreach($r['groups'] as $g)$groups[$g['serviceId'].':'.$g['driverId']]=$g;
            $slots=[];
            foreach($body['slots'] as $s){
                if(!is_array($s)||!is_bool($s['off']??null))self::invalid();
                $key=self::positive($s['serviceId']??null).':'.self::positive($s['driverId']??null);
                if(!isset($groups[$key])||isset($slots[$key]))self::invalid('سرویس یا راننده در سابقه مستند این روز نیست یا تکراری است.');
                $from=$s['start']??null;$to=$s['end']??null;
                if(!$s['off']&&(!is_string($from)||!is_string($to)||!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$from)||!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$to)||$from>=$to))self::invalid('ساعت شروع و پایان مستند و معتبر لازم است.');
                $slots[$key]=$groups[$key]+['off'=>$s['off'],'start'=>$s['off']?null:$from,'end'=>$s['off']?null:$to];
            }
            if(count($slots)!==count($groups))self::invalid('همه سرویس‌های مستند باید تعیین تکلیف شوند.');
            ksort($slots,SORT_STRING);$slots=array_values($slots);$peak=self::sweep($slots);
            $expected=$body['rosterComplete']?$body['expectedMemberCount']:null;
            if($expected!==null&&$expected!==count($r['members']))self::invalid('تعداد اعضای مستند سامانه با تعداد مستقل اعلام‌شده برابر نیست؛ فهرست کامل تأیید نمی‌شود.');
            $complete=$body['rosterComplete']&&$r['unknownMembers']===0;
            $proof=['rosterHash'=>$r['rosterHash'],'members'=>$r['members'],'slots'=>$slots,'rosterComplete'=>$complete,'expectedMemberCount'=>$expected,'nominalCapacity'=>$capacity,'reference'=>$reference,'unknownMembers'=>$r['unknownMembers']];
            $json=self::json($proof);$hash=hash('sha256',$json);
            $latest=self::row($p,'SELECT id,payload_hash FROM fleet_capacity_evidence WHERE agency_id=? AND vehicle_id=? AND service_date=? ORDER BY id DESC LIMIT 1 FOR UPDATE',[$aid,$v,$date]);
            if($retry=self::checkVersion($body,$latest,$hash))return $retry;
            $p->prepare('INSERT INTO fleet_capacity_evidence(agency_id,vehicle_id,service_date,nominal_capacity,roster_complete,member_count,peak_used,overlap_peak,unknown_members,slots_json,evidence_reference,payload_hash,recorded_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$aid,$v,$date,$capacity,(int)$complete,count($r['members']),$peak['peakUsed'],$peak['overlapPeak'],$r['unknownMembers'],$json,$reference,$hash,$uid]);
            $id=(int)$p->lastInsertId();OperationsService::audit($uid,$aid,'record_capacity_evidence','vehicles',$v);
            return ['id'=>$id,'alreadyRecorded'=>false,'peakUsed'=>$peak['peakUsed'],'freeCapacity'=>$complete?max(0,$capacity-$peak['peakUsed']):null,'rosterComplete'=>$complete];
        });
    }
    public static function conditionHistory(int $uid,int $aid,int $v):array
    {
        $p=self::scope($uid,$aid,false);self::vehicle($p,$aid,$v);
        $q=$p->prepare('SELECT id,effective_from,operational_state,regulatory_state,evidence_reference,recorded_by,created_at FROM fleet_condition_evidence WHERE agency_id=? AND vehicle_id=? ORDER BY effective_from DESC,id DESC LIMIT 500');$q->execute([$aid,$v]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function recordCondition(int $uid,int $aid,int $v,array $body):array
    {
        self::scope($uid,$aid,true);$date=self::date($body['effectiveFrom']??null);$ref=self::reference($body);
        $op=$body['operationalState']??null;$reg=$body['regulatoryState']??null;
        if(!in_array($op,['operational','maintenance','out_of_service','retired','unknown'],true)||!in_array($reg,['eligible','restricted','retirement_required','unknown'],true))self::invalid();
        $hash=hash('sha256',self::json([$date,$op,$reg,$ref]));
        return OperationsService::transaction(static function(PDO $p)use($uid,$aid,$v,$body,$date,$op,$reg,$ref,$hash){
            self::vehicle($p,$aid,$v,true);
            $latest=self::row($p,'SELECT id,payload_hash FROM fleet_condition_evidence WHERE agency_id=? AND vehicle_id=? AND effective_from=? ORDER BY id DESC LIMIT 1 FOR UPDATE',[$aid,$v,$date]);
            if($retry=self::checkVersion($body,$latest,$hash))return $retry;
            $p->prepare('INSERT INTO fleet_condition_evidence(agency_id,vehicle_id,effective_from,operational_state,regulatory_state,evidence_reference,payload_hash,recorded_by) VALUES(?,?,?,?,?,?,?,?)')->execute([$aid,$v,$date,$op,$reg,$ref,$hash,$uid]);
            $id=(int)$p->lastInsertId();OperationsService::audit($uid,$aid,'record_vehicle_condition','vehicles',$v);return ['id'=>$id,'alreadyRecorded'=>false];
        });
    }
    private static function parentReport(PDO $p,int $a,int $report,bool $lock=false):array
    {
        $row=self::row($p,'SELECT r.id,r.student_id,r.is_active,DATE(r.created_at) report_date FROM parent_reports r JOIN students s ON s.id=r.student_id AND s.agency_id=r.agency_id WHERE r.agency_id=? AND r.id=?'.($lock?' FOR UPDATE':''),[$a,$report]);
        if(!$row)throw new AuthException(404,'گزارش والدین یافت نشد.','NOT_FOUND');return $row;
    }
    private static function parentIdentity(PDO $p,int $a,int $student,string $date):?array
    {
        $q=$p->prepare("SELECT i.id identity_id,i.service_id,i.driver_id,CONCAT_WS(' ',d.first_name,d.last_name) driver_name,i.service_state
            FROM school_service_identity_periods i LEFT JOIN drivers d ON d.id=i.driver_id AND d.agency_id=i.agency_id
            JOIN services s ON s.id=i.service_id AND s.agency_id=i.agency_id
            WHERE i.agency_id=? AND i.student_id=? AND i.effective_from<=? AND (i.effective_to IS NULL OR i.effective_to>=?) LIMIT 2");
        $q->execute([$a,$student,$date,$date]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1||$rows[0]['service_state']!=='active'||!$rows[0]['driver_id']||trim((string)$rows[0]['driver_name'])==='')return null;
        $q=$p->prepare('SELECT service_id FROM service_assignment_effective_dates WHERE agency_id=? AND student_id=? AND effective_from<=? AND (effective_to IS NULL OR effective_to>=?) LIMIT 2');$q->execute([$a,$student,$date,$date]);$h=$q->fetchAll(PDO::FETCH_COLUMN);
        return count($h)===1&&(int)$h[0]===(int)$rows[0]['service_id']?$rows[0]:null;
    }
    public static function feedbackPreview(int $uid,int $aid,int $report,mixed $raw):array
    {
        $p=self::scope($uid,$aid,false,true);$r=self::parentReport($p,$aid,$report);$date=self::date($raw);
        $latest=self::row($p,'SELECT id,driver_id,service_date,score,state,evidence_reference FROM fleet_parent_feedback_evidence WHERE agency_id=? AND parent_report_id=? ORDER BY id DESC LIMIT 1',[$aid,$report]);
        return ['identity'=>(int)$r['is_active']===1&&$date<=$r['report_date']?self::parentIdentity($p,$aid,(int)$r['student_id'],$date):null,'latest'=>$latest,'expectedVersion'=>$latest?(int)$latest['id']:0];
    }
    public static function recordFeedback(int $uid,int $aid,int $report,array $body):array
    {
        self::scope($uid,$aid,true,true);$reference=self::reference($body);$state=$body['state']??null;$date=self::date($body['date']??null);
        $score=$body['score']??null;
        if(!in_array($state,['attributed','withdrawn'],true)||($score!==null&&(!is_string($score)||!preg_match('/^(?:[0-4](?:\.[0-9])?|5(?:\.0)?)$/D',$score)))||($state==='withdrawn'&&$score!==null))self::invalid();
        return OperationsService::transaction(static function(PDO $p)use($uid,$aid,$report,$body,$date,$score,$state,$reference){
            $r=self::parentReport($p,$aid,$report,true);
            $latest=self::row($p,'SELECT * FROM fleet_parent_feedback_evidence WHERE agency_id=? AND parent_report_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE',[$aid,$report]);
            if($state==='withdrawn'){
                if(!$latest)self::invalid('انتساب قبلی وجود ندارد.');$identity=$latest;$identity['identity_id']=$latest['identity_id'];$at=$latest['service_date'];
            }else{
                if((int)$r['is_active']!==1||$date>$r['report_date'])self::invalid('گزارش والدین فعال نیست یا تاریخ خدمت پس از ثبت گزارش است.');
                $identity=self::parentIdentity($p,$aid,(int)$r['student_id'],$date);$at=$date;
                if(!$identity||self::positive($body['identityId']??null)!==(int)$identity['identity_id'])self::stale();
            }
            $canonicalScore=$score===null?null:(strlen($score)===1?$score.'.0':$score);
            $hash=hash('sha256',self::json([$state,$at,(int)$identity['identity_id'],(int)$identity['driver_id'],(int)$identity['service_id'],$canonicalScore,$reference]));
            if($retry=self::checkVersion($body,$latest,$hash))return $retry;
            $p->prepare('INSERT INTO fleet_parent_feedback_evidence(agency_id,parent_report_id,student_id,service_id,driver_id,service_date,score,state,identity_id,evidence_reference,payload_hash,recorded_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$aid,$report,$r['student_id'],$identity['service_id'],$identity['driver_id'],$at,$canonicalScore,$state,$identity['identity_id'],$reference,$hash,$uid]);
            $id=(int)$p->lastInsertId();OperationsService::audit($uid,$aid,'record_parent_feedback_attribution','parent-reports',$report);return ['id'=>$id,'alreadyRecorded'=>false];
        });
    }
}
