<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Database\Connection;
use ServiceYar\Integrations\FirebasePushService;

/** Bounded retrying outbox worker; never runs provider calls in GPS request path. */
final class MobilePushQueue {
    public static function process(int $limit=25): array {
        $limit=max(1,min(100,$limit));
        if(!FirebasePushService::configured())return ['configured'=>false,'claimed'=>0,'sent'=>0,'retrying'=>0,'failed'=>0];
        $pdo=Connection::get();$pdo->beginTransaction();
        try {
            $pdo->exec("UPDATE mobile_push_queue SET status='pending',processing_at=NULL,next_attempt_at=UTC_TIMESTAMP()
                WHERE status='processing' AND processing_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)");
            $q=$pdo->prepare("SELECT id,fcm_token,distance_meters,attempts,nearby_event_id,
                (SELECT service_id FROM mobile_nearby_events WHERE id=nearby_event_id) service_id
                FROM mobile_push_queue WHERE status='pending' AND next_attempt_at<=UTC_TIMESTAMP()
                ORDER BY id LIMIT ".$limit." FOR UPDATE SKIP LOCKED");
            $q->execute();$items=$q->fetchAll(\PDO::FETCH_ASSOC);
            if($items){$ids=array_map(static fn($r)=>(int)$r['id'],$items);$pdo->prepare("UPDATE mobile_push_queue SET status='processing',processing_at=UTC_TIMESTAMP(),attempts=attempts+1 WHERE id IN (".implode(',',array_fill(0,count($ids),'?')).")")->execute($ids);}
            $pdo->commit();
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        $result=['configured'=>true,'claimed'=>count($items),'sent'=>0,'retrying'=>0,'failed'=>0];
        foreach($items as $item){
            $ok=FirebasePushService::nearby((string)$item['fcm_token'],(int)$item['distance_meters'],(int)$item['service_id']);
            if($ok){$pdo->prepare("UPDATE mobile_push_queue SET status='sent',sent_at=UTC_TIMESTAMP(),processing_at=NULL WHERE id=? AND status='processing'")->execute([(int)$item['id']]);$result['sent']++;continue;}
            $attempt=(int)$item['attempts']+1;
            if($attempt>=5){$pdo->prepare("UPDATE mobile_push_queue SET status='failed',processing_at=NULL WHERE id=? AND status='processing'")->execute([(int)$item['id']]);$result['failed']++;}
            else{$delay=min(3600,60*(2**($attempt-1)));$pdo->prepare("UPDATE mobile_push_queue SET status='pending',processing_at=NULL,next_attempt_at=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP()) WHERE id=? AND status='processing'")->execute([$delay,(int)$item['id']]);$result['retrying']++;}
        }
        return $result;
    }
}
