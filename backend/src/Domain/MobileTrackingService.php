<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/** Mobile tracking endpoints. Every subject and service is re-authorized server side. */
final class MobileTrackingService {
    private static bool $schemaReady=false;
    /** Additive mobile tables are also provisioned by the first authenticated mobile call on FTP-only hosts. */
    private static function ensureSchema(): void {
        if(self::$schemaReady)return;
        $pdo=Connection::get();
        try {
            $tables=$pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
                ('mobile_parent_pickup_locations','mobile_tracking_sessions','mobile_parent_devices','mobile_nearby_events','mobile_push_queue')")
                ->fetchAll(PDO::FETCH_COLUMN);
            if(count($tables)!==5){
                $file=dirname(__DIR__,3).'/database/migrations/0210_mobile_tracking_foundation.sql';
                $sql=file_get_contents($file);
                if(!is_string($sql)||$sql==='')throw new \RuntimeException('Mobile tracking migration file missing');
                $sql=preg_replace('/^\s*--[^\n]*$/m','',$sql);
                foreach(preg_split('/;\s*(?:\r?\n|$)/',(string)$sql) as $statement)
                    if(trim($statement)!=='')$pdo->exec(trim($statement));
            }
            self::$schemaReady=true;
        }catch(\Throwable $error){
            error_log('[ServiceYar][mobile] Schema not ready: '.$error->getMessage());
            throw new AuthException(503,'زیرساخت ردیابی همراه آماده نیست؛ با پشتیبانی سامانه تماس بگیرید.','MOBILE_SCHEMA_REQUIRED');
        }
    }
    private static function rows(PDO $pdo,string $sql,array $args=[]): array {
        $q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private static function number(mixed $value,float $min,float $max,string $field): float {
        if(!is_numeric($value))throw new AuthException(422,'موقعیت مکانی معتبر نیست.','VALIDATION_ERROR');
        $n=(float)$value;
        if(!is_finite($n)||$n<$min||$n>$max)throw new AuthException(422,'موقعیت مکانی معتبر نیست.','VALIDATION_ERROR');
        return $n;
    }
    private static function driverService(int $uid,int $serviceId): array {
        self::ensureSchema();
        if($serviceId<1)throw new AuthException(422,'سرویس معتبر نیست.','VALIDATION_ERROR');
        $rows=self::rows(Connection::get(),"SELECT s.id,s.agency_id,s.driver_id,s.title,s.status
            FROM services s JOIN portal_memberships m ON m.agency_id=s.agency_id AND m.party_type='driver'
                AND m.party_id=s.driver_id AND m.user_id=?
            JOIN agencies a ON a.id=s.agency_id AND a.is_active=1
            JOIN drivers d ON d.id=s.driver_id AND d.agency_id=s.agency_id AND d.is_active=1
            WHERE s.id=? AND s.is_active=1 AND s.status<>'cancelled' LIMIT 1",[$uid,$serviceId]);
        if(!$rows)throw new AuthException(403,'این سرویس به حساب راننده تخصیص ندارد.','PORTAL_FORBIDDEN');
        PortalService::requireDriverMembership($uid,(int)$rows[0]['agency_id'],(int)$rows[0]['driver_id']);
        return $rows[0];
    }
    public static function driverServices(int $uid): array {
        self::ensureSchema();
        $members=array_values(array_filter(PortalService::memberships($uid),static fn($m)=>($m['portalType']??'')==='driver'));
        $items=[];$pdo=Connection::get();
        foreach($members as $m){
            $aid=(int)$m['agencyId'];$did=(int)$m['partyId'];
            foreach(self::rows($pdo,"SELECT s.id,s.title,s.code,s.status,s.school_id schoolId,
                sc.name schoolName,(SELECT COUNT(*) FROM service_students ss WHERE ss.service_id=s.id AND
                  (NOT EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=ss.student_id)
                   OR EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=ss.student_id
                     AND ad.effective_from<=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE) AND (ad.effective_to IS NULL OR ad.effective_to>=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE))))) studentCount,
                ts.id trackingSessionId,ts.started_at startedAt,ts.ended_at endedAt
                FROM services s LEFT JOIN schools sc ON sc.id=s.school_id AND sc.agency_id=s.agency_id
                LEFT JOIN mobile_tracking_sessions ts ON ts.agency_id=s.agency_id AND ts.service_id=s.id AND ts.ended_at IS NULL
                WHERE s.agency_id=? AND s.driver_id=? AND s.is_active=1 AND s.status<>'cancelled'
                ORDER BY s.title,s.id",[$aid,$did]) as $row){
                $row['agencyId']=$aid;$row['driverId']=$did;$row['agencyName']=$m['agencyName'];$items[]=$row;
            }
        }
        return $items;
    }
    public static function driverRoster(int $uid,int $serviceId): array {
        $s=self::driverService($uid,$serviceId);
        return self::rows(Connection::get(),"SELECT st.id studentId,st.first_name firstName,st.last_name lastName,
              ss.pickup_address pickupAddress,ss.pickup_order pickupOrder,sc.name schoolName
            FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=? AND st.is_active=1
            JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=st.agency_id AND sv.driver_id=? AND sv.is_active=1 AND sv.status<>'cancelled'
            LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
            WHERE ss.service_id=? AND (NOT EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=sv.agency_id AND ad.service_id=sv.id AND ad.student_id=st.id)
              OR EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=sv.agency_id AND ad.service_id=sv.id AND ad.student_id=st.id
                AND ad.effective_from<=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE) AND (ad.effective_to IS NULL OR ad.effective_to>=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE))))
            ORDER BY sc.name,ss.pickup_order,st.last_name,st.first_name",[(int)$s['agency_id'],(int)$s['driver_id'],$serviceId]);
    }
    public static function start(int $uid,int $serviceId): array {
        $s=self::driverService($uid,$serviceId);$pdo=Connection::get();$pdo->beginTransaction();
        try {
            $q=$pdo->prepare('SELECT id FROM services WHERE id=? AND agency_id=? AND driver_id=? AND is_active=1 AND status<>\'cancelled\' FOR UPDATE');
            $q->execute([$serviceId,(int)$s['agency_id'],(int)$s['driver_id']]);
            if(!$q->fetchColumn())throw new AuthException(409,'سرویس در دسترس نیست.','MOBILE_SERVICE_UNAVAILABLE');
            $q=$pdo->prepare('SELECT id,started_at FROM mobile_tracking_sessions WHERE agency_id=? AND service_id=? AND ended_at IS NULL LIMIT 1');
            $q->execute([(int)$s['agency_id'],$serviceId]);$active=$q->fetch(PDO::FETCH_ASSOC);
            if($active){$pdo->commit();return ['id'=>(int)$active['id'],'startedAt'=>$active['started_at'],'alreadyActive'=>true];}
            $q=$pdo->prepare('SELECT service_id FROM mobile_tracking_sessions WHERE agency_id=? AND driver_id=? AND ended_at IS NULL LIMIT 1');
            $q->execute([(int)$s['agency_id'],(int)$s['driver_id']]);
            if($q->fetchColumn())throw new AuthException(409,'سرویس دیگری برای این راننده فعال است؛ ابتدا آن را پایان دهید.','MOBILE_DRIVER_ALREADY_TRACKING');
            $pdo->prepare('INSERT INTO mobile_tracking_sessions(agency_id,service_id,driver_id,started_by_user_id) VALUES(?,?,?,?)')
                ->execute([(int)$s['agency_id'],$serviceId,(int)$s['driver_id'],$uid]);
            $id=(int)$pdo->lastInsertId();$pdo->commit();
            return ['id'=>$id,'serviceId'=>$serviceId,'started'=>true];
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function stop(int $uid,int $serviceId): array {
        $s=self::driverService($uid,$serviceId);$pdo=Connection::get();
        $q=$pdo->prepare('UPDATE mobile_tracking_sessions SET ended_at=UTC_TIMESTAMP() WHERE agency_id=? AND service_id=? AND driver_id=? AND ended_at IS NULL');
        $q->execute([(int)$s['agency_id'],$serviceId,(int)$s['driver_id']]);
        return ['serviceId'=>$serviceId,'stopped'=>$q->rowCount()>0];
    }
    public static function recordLocation(int $uid,int $serviceId,array $body): array {
        $s=self::driverService($uid,$serviceId);
        $lat=self::number($body['latitude']??null,-90,90,'latitude');$lon=self::number($body['longitude']??null,-180,180,'longitude');
        $accuracy=$body['accuracy']??null;
        if($accuracy!==null&&(!is_numeric($accuracy)||(float)$accuracy<0||(float)$accuracy>10000))throw new AuthException(422,'دقت موقعیت معتبر نیست.','VALIDATION_ERROR');
        $pdo=Connection::get();$pdo->beginTransaction();
        try {
            $q=$pdo->prepare('SELECT id FROM mobile_tracking_sessions WHERE agency_id=? AND service_id=? AND driver_id=? AND ended_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $q->execute([(int)$s['agency_id'],$serviceId,(int)$s['driver_id']]);$session=(int)($q->fetchColumn()?:0);
            if(!$session)throw new AuthException(409,'ابتدا سرویس را روشن کنید.','MOBILE_TRACKING_INACTIVE');
            $q=$pdo->prepare('SELECT recorded_at FROM service_locations WHERE agency_id=? AND service_id=? ORDER BY recorded_at DESC,id DESC LIMIT 1');
            $q->execute([(int)$s['agency_id'],$serviceId]);$last=$q->fetchColumn();
            if($last&&strtotime((string)$last.' UTC')>time()-5)throw new AuthException(429,'ارسال موقعیت با فاصلهٔ کوتاه مجاز نیست.','MOBILE_LOCATION_RATE_LIMITED');
            $pdo->prepare('INSERT INTO service_locations(agency_id,service_id,latitude,longitude,recorded_at) VALUES(?,?,?,?,UTC_TIMESTAMP())')
                ->execute([(int)$s['agency_id'],$serviceId,$lat,$lon]);
            $pdo->commit();
            $alerts=self::notifyNearby((int)$s['agency_id'],$serviceId,$session,$lat,$lon);
            return ['serviceId'=>$serviceId,'recorded'=>true,'recordedAt'=>gmdate('Y-m-d H:i:s'),
                'nearbyEvents'=>$alerts['events'],'pushQueued'=>$alerts['queued'],'pushConfigured'=>$alerts['configured']];
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function savePickupLocation(int $uid,int $agencyId,int $studentId,array $body): array {
        self::ensureSchema();
        if(($body['consent']??null)!==true)throw new AuthException(422,'برای اشتراک‌گذاری محدودهٔ سوارشدن، رضایت ولی لازم است.','LOCATION_CONSENT_REQUIRED');
        PortalService::dashboard($uid,'parent',$agencyId,$studentId);
        $pdo=Connection::get();
        if(array_key_exists('latitude',$body)||array_key_exists('longitude',$body)){
            if(!array_key_exists('latitude',$body)||!array_key_exists('longitude',$body))throw new AuthException(422,'طول و عرض جغرافیایی باید با هم ثبت شوند.','VALIDATION_ERROR');
            $lat=self::number($body['latitude'],-90,90,'latitude');$lon=self::number($body['longitude'],-180,180,'longitude');
        }else{
            $q=$pdo->prepare('SELECT latitude,longitude FROM students WHERE agency_id=? AND id=? AND is_active=1');
            $q->execute([$agencyId,$studentId]);$point=$q->fetch(PDO::FETCH_ASSOC);
            if(!$point||$point['latitude']===null||$point['longitude']===null)throw new AuthException(422,'برای این دانش‌آموز مختصات محل سوارشدن ثبت نشده است؛ شرکت باید آن را ثبت کند.','PICKUP_COORDINATES_REQUIRED');
            $lat=(float)$point['latitude'];$lon=(float)$point['longitude'];
        }
        $pdo->prepare("INSERT INTO mobile_parent_pickup_locations(agency_id,student_id,parent_user_id,latitude,longitude,consented_at,revoked_at)
            VALUES(?,?,?,?,?,UTC_TIMESTAMP(),NULL) ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),consented_at=UTC_TIMESTAMP(),revoked_at=NULL")
            ->execute([$agencyId,$studentId,$uid,$lat,$lon]);
        return ['studentId'=>$studentId,'consent'=>true,'saved'=>true];
    }
    public static function revokePickupLocation(int $uid,int $agencyId,int $studentId): array {
        self::ensureSchema();
        PortalService::dashboard($uid,'parent',$agencyId,$studentId);
        $pdo=Connection::get();$pdo->beginTransaction();
        try {
            $q=$pdo->prepare('UPDATE mobile_parent_pickup_locations SET revoked_at=UTC_TIMESTAMP() WHERE agency_id=? AND student_id=? AND parent_user_id=? AND revoked_at IS NULL');
            $q->execute([$agencyId,$studentId,$uid]);$revoked=$q->rowCount()>0;
            $pdo->prepare('UPDATE mobile_parent_devices SET revoked_at=UTC_TIMESTAMP() WHERE agency_id=? AND student_id=? AND parent_user_id=? AND revoked_at IS NULL')
                ->execute([$agencyId,$studentId,$uid]);
            $pdo->commit();return ['studentId'=>$studentId,'consent'=>false,'revoked'=>$revoked];
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function registerParentDevice(int $uid,int $agencyId,int $studentId,array $body): array {
        self::ensureSchema();
        PortalService::dashboard($uid,'parent',$agencyId,$studentId);
        $token=$body['fcmToken']??null;
        if(!is_string($token)||strlen($token)<40||strlen($token)>512||preg_match('/[\x00-\x20\x7f]/',$token))throw new AuthException(422,'شناسه اعلان معتبر نیست.','VALIDATION_ERROR');
        $q=Connection::get()->prepare('SELECT 1 FROM mobile_parent_pickup_locations WHERE agency_id=? AND student_id=? AND parent_user_id=? AND revoked_at IS NULL');
        $q->execute([$agencyId,$studentId,$uid]);if(!$q->fetchColumn())throw new AuthException(403,'ابتدا رضایت موقعیت دانش‌آموز را فعال کنید.','LOCATION_CONSENT_REQUIRED');
        Connection::get()->prepare("INSERT INTO mobile_parent_devices(agency_id,student_id,parent_user_id,fcm_token,registered_at,revoked_at)
            VALUES(?,?,?,?,UTC_TIMESTAMP(),NULL) ON DUPLICATE KEY UPDATE agency_id=VALUES(agency_id),student_id=VALUES(student_id),parent_user_id=VALUES(parent_user_id),registered_at=UTC_TIMESTAMP(),revoked_at=NULL")
            ->execute([$agencyId,$studentId,$uid,$token]);
        return ['registered'=>true];
    }
    public static function revokeParentDevice(int $uid,int $agencyId,int $studentId,array $body): array {
        self::ensureSchema();
        PortalService::dashboard($uid,'parent',$agencyId,$studentId);$token=$body['fcmToken']??null;
        if(!is_string($token)||strlen($token)>512)throw new AuthException(422,'شناسه اعلان معتبر نیست.','VALIDATION_ERROR');
        $q=Connection::get()->prepare('UPDATE mobile_parent_devices SET revoked_at=UTC_TIMESTAMP() WHERE agency_id=? AND student_id=? AND parent_user_id=? AND fcm_token=? AND revoked_at IS NULL');
        $q->execute([$agencyId,$studentId,$uid,$token]);return ['revoked'=>$q->rowCount()>0];
    }
    public static function driverPickupLocation(int $uid,int $serviceId,int $studentId): array {
        $s=self::driverService($uid,$serviceId);
        $rows=self::rows(Connection::get(),"SELECT st.first_name firstName,st.last_name lastName,
              ss.pickup_address pickupAddress,pl.latitude,pl.longitude
            FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=? AND st.is_active=1
            JOIN mobile_parent_pickup_locations pl ON pl.agency_id=st.agency_id AND pl.student_id=st.id AND pl.revoked_at IS NULL
            WHERE ss.service_id=? AND ss.student_id=? AND (NOT EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=? AND ad.service_id=? AND ad.student_id=ss.student_id)
              OR EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=? AND ad.service_id=? AND ad.student_id=ss.student_id
                AND ad.effective_from<=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE) AND (ad.effective_to IS NULL OR ad.effective_to>=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE))) LIMIT 1",
            [(int)$s['agency_id'],$serviceId,$studentId,(int)$s['agency_id'],$serviceId,(int)$s['agency_id'],$serviceId]);
        if(!$rows)throw new AuthException(404,'مختصات محل سوارشدن ثبت نشده یا رضایت ولی لغو شده است.','PICKUP_LOCATION_UNAVAILABLE');
        return $rows[0];
    }
    public static function parentLocation(int $uid,int $agencyId,int $studentId): array {
        self::ensureSchema();
        PortalService::dashboard($uid,'parent',$agencyId,$studentId);
        $pdo=Connection::get();
        $rows=self::rows($pdo,"SELECT s.id serviceId,s.title,ts.id trackingSessionId,l.latitude,l.longitude,l.recorded_at,
               pl.latitude pickupLatitude,pl.longitude pickupLongitude
            FROM service_students ss JOIN services s ON s.id=ss.service_id AND s.agency_id=? AND s.is_active=1
               AND s.status<>'cancelled' AND s.driver_id IS NOT NULL
            JOIN mobile_parent_pickup_locations pl ON pl.agency_id=s.agency_id AND pl.student_id=ss.student_id
               AND pl.parent_user_id=? AND pl.revoked_at IS NULL
            JOIN mobile_tracking_sessions ts ON ts.agency_id=s.agency_id AND ts.service_id=s.id AND ts.ended_at IS NULL
            LEFT JOIN service_locations l ON l.id=(SELECT l2.id FROM service_locations l2 WHERE l2.agency_id=s.agency_id
               AND l2.service_id=s.id ORDER BY l2.recorded_at DESC,l2.id DESC LIMIT 1)
            WHERE ss.student_id=? AND (NOT EXISTS(SELECT 1 FROM service_assignment_effective_dates ad
                WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=ss.student_id)
              OR EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=s.agency_id
                AND ad.service_id=s.id AND ad.student_id=ss.student_id AND ad.effective_from<=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE)
                AND (ad.effective_to IS NULL OR ad.effective_to>=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE))))
            ORDER BY ts.started_at DESC LIMIT 1",[$agencyId,$uid,$studentId]);
        if(!$rows)return ['active'=>false,'reason'=>'NO_ACTIVE_TRACKING_OR_CONSENT'];
        $r=$rows[0];$fresh=$r['recorded_at']!==null&&strtotime((string)$r['recorded_at'].' UTC')>=time()-90;
        $distance=$fresh?self::distance((float)$r['pickupLatitude'],(float)$r['pickupLongitude'],(float)$r['latitude'],(float)$r['longitude']):null;
        return ['active'=>true,'fresh'=>$fresh,'nearby'=>$distance!==null&&$distance<=500,
            'distanceMeters'=>$distance===null?null:(int)round($distance),'serviceId'=>(int)$r['serviceId'],
            'serviceTitle'=>$r['title'],'latitude'=>$fresh?(float)$r['latitude']:null,
            'longitude'=>$fresh?(float)$r['longitude']:null,'recordedAt'=>$r['recorded_at']];
    }
    private static function distance(float $lat1,float $lon1,float $lat2,float $lon2): float {
        $rad=static fn(float $d):float=>$d*M_PI/180;$dLat=$rad($lat2-$lat1);$dLon=$rad($lon2-$lon1);
        $a=sin($dLat/2)**2+cos($rad($lat1))*cos($rad($lat2))*sin($dLon/2)**2;
        return 6371000*2*atan2(sqrt($a),sqrt(max(0,1-$a)));
    }
    /** One notification event per consenting parent/student and live session. */
    private static function notifyNearby(int $agencyId,int $serviceId,int $sessionId,float $lat,float $lon): array {
        $pdo=Connection::get();$events=0;$queued=0;$configured=\ServiceYar\Integrations\FirebasePushService::configured();
        if(!$configured)return ['events'=>0,'sent'=>0,'configured'=>false];
        $members=self::rows($pdo,"SELECT pl.student_id,pl.parent_user_id,pl.latitude,pl.longitude
            FROM service_students ss JOIN mobile_parent_pickup_locations pl ON pl.agency_id=? AND pl.student_id=ss.student_id AND pl.revoked_at IS NULL
            WHERE ss.service_id=? AND (NOT EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=? AND ad.service_id=? AND ad.student_id=ss.student_id)
              OR EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=? AND ad.service_id=? AND ad.student_id=ss.student_id
                AND ad.effective_from<=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE) AND (ad.effective_to IS NULL OR ad.effective_to>=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE))))",
            [$agencyId,$serviceId,$agencyId,$serviceId,$agencyId,$serviceId]);
        foreach($members as $m){
            $distance=self::distance($lat,$lon,(float)$m['latitude'],(float)$m['longitude']);if($distance>500)continue;
            $q=$pdo->prepare('SELECT id FROM mobile_nearby_events WHERE tracking_session_id=? AND student_id=? AND parent_user_id=?');
            $q->execute([$sessionId,(int)$m['student_id'],(int)$m['parent_user_id']]);if($q->fetchColumn())continue;
            $devices=self::rows($pdo,'SELECT fcm_token FROM mobile_parent_devices WHERE agency_id=? AND student_id=? AND parent_user_id=? AND revoked_at IS NULL',
                [$agencyId,(int)$m['student_id'],(int)$m['parent_user_id']]);
            if(!$devices)continue;
            $q=$pdo->prepare('INSERT IGNORE INTO mobile_nearby_events(agency_id,tracking_session_id,service_id,student_id,parent_user_id) VALUES(?,?,?,?,?)');
            $q->execute([$agencyId,$sessionId,$serviceId,(int)$m['student_id'],(int)$m['parent_user_id']]);if($q->rowCount()===0)continue;
            $eventId=(int)$pdo->lastInsertId();$events++;
            foreach($devices as $device){
                $q=$pdo->prepare("INSERT IGNORE INTO mobile_push_queue(nearby_event_id,fcm_token,distance_meters,status,next_attempt_at) VALUES(?,?,?,'pending',UTC_TIMESTAMP())");
                $q->execute([$eventId,(string)$device['fcm_token'],(int)round($distance)]);if($q->rowCount()>0)$queued++;
            }
        }
        return ['events'=>$events,'queued'=>$queued,'configured'=>true];
    }
}
