<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Database\Connection;
use ServiceYar\Auth\AuthException;

/**
 * Apply approved tuition/payroll rates only when their effective date arrives.
 * The operation is idempotent; every rate period is applied exactly once and
 * previously issued contracts, invoices and payments remain unchanged.
 */
final class VehicleClassRateApplication
{
    public static function applyDue(int $agencyId): int
    {
        if(!VehicleClassSchema::exists())return 0;
        $pdo=Connection::get();
        // Only active, still-linked assignments may update current student
        // caches. Orphaned periods remain pending for explicit reconciliation,
        // but must never take the whole company's API offline.
        // Only the currently served membership can mutate the current cache.
        // Legacy undated memberships retain compatibility; historical rates
        // remain available for estimates even when cache activation is blocked.
        $membership=PayrollAssignmentDates::schemaReady($pdo)?" AND (NOT EXISTS (
            SELECT 1 FROM service_assignment_effective_dates ad
            WHERE ad.agency_id=sv.agency_id AND ad.service_id=sv.id AND ad.student_id=st.id
        ) OR EXISTS (
            SELECT 1 FROM service_assignment_effective_dates ad
            WHERE ad.agency_id=sv.agency_id AND ad.service_id=sv.id AND ad.student_id=st.id
              AND ad.effective_from<=p.effective_date
              AND ad.effective_from<=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE)
              AND (ad.effective_to IS NULL OR ad.effective_to>=DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE))
        ))":"";
        $eligible="EXISTS(SELECT 1 FROM service_students ss
              JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=p.agency_id
              JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id
              JOIN vehicle_class_changes ch ON ch.id=p.change_id AND ch.agency_id=p.agency_id
              WHERE ss.service_id=p.service_id AND ss.student_id=p.subject_id
                AND sv.driver_id=ch.driver_id
                AND ((p.subject_type='student_debt' AND ch.update_student_debt=1
                      AND st.monthly_fee=p.old_monthly_irr)
                  OR (p.subject_type='driver_pay' AND ch.update_driver_pay=1
                      AND st.driver_base_monthly=p.old_monthly_irr))
                AND st.is_active=1 AND sv.is_active=1 AND sv.status='active'".$membership.")";
        $probe=$pdo->prepare("SELECT p.id FROM vehicle_class_rate_periods p
          WHERE p.agency_id=? AND p.applied_at IS NULL
            AND p.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
            AND $eligible LIMIT 1");
        $probe->execute([$agencyId]);
        if(!$probe->fetchColumn())return 0;
        return OperationsService::transaction(function(PDO $pdo)use($agencyId,$eligible,$membership){
            $count=0;$services=[];
            // Requery until no eligible due periods remain. This also
            // activates multiple successive approved changes in date order,
            // without requiring a second login or report request.
            while(true) {
                $q=$pdo->prepare("SELECT p.id,p.change_id,p.subject_type,p.subject_id,p.service_id,
                      p.old_monthly_irr,p.new_class,p.new_monthly_irr,
                      (SELECT ch.decision_snapshot FROM vehicle_class_changes ch WHERE ch.id=p.change_id AND ch.agency_id=p.agency_id) AS decision_snapshot
                      FROM vehicle_class_rate_periods p
                      WHERE p.agency_id=? AND p.applied_at IS NULL AND p.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
                        AND $eligible
                      ORDER BY p.effective_date,p.id LIMIT 500 FOR UPDATE");
                $q->execute([$agencyId]);$pending=$q->fetchAll(PDO::FETCH_ASSOC);
                if(!$pending)break;
                $appliedThisBatch=0;
                $assignment=$pdo->prepare("SELECT st.monthly_fee,st.driver_base_monthly
                    FROM service_students ss
                    JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=?
                    JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id
                    JOIN vehicle_class_changes ch ON ch.id=? AND ch.agency_id=sv.agency_id
                    JOIN vehicle_class_rate_periods p ON p.id=? AND p.agency_id=sv.agency_id
                      AND p.change_id=ch.id AND p.service_id=ss.service_id AND p.subject_id=st.id
                    WHERE ss.service_id=? AND ss.student_id=?
                      AND sv.driver_id=ch.driver_id
                      AND st.is_active=1 AND sv.is_active=1 AND sv.status='active'".$membership."
                      LIMIT 1 FOR UPDATE");
                foreach($pending as $p){
                    // A future-dated adjustment must never overwrite a student
                    // who has since moved to an unrelated service or company.
                    $assignment->execute([$agencyId,$p['change_id'],$p['id'],$p['service_id'],$p['subject_id']]);
                    $source=$assignment->fetch(PDO::FETCH_ASSOC);
                    if(!$source)
                        continue; // A concurrent transfer is reconciled, never repriced here.
                    $sourceColumn=$p['subject_type']==='student_debt'?'monthly_fee':'driver_base_monthly';
                    if($source[$sourceColumn]===null
                       ||(int)$source[$sourceColumn] !== (int)$p['old_monthly_irr'])
                        continue; // A manual rate override requires review, never a silent overwrite.
                    if($p['subject_type']==='student_debt'){
                        $pdo->prepare("UPDATE students SET monthly_fee=?,tariff_vehicle_class=?
                            WHERE id=? AND agency_id=?")
                            ->execute([$p['new_monthly_irr'],$p['new_class'],$p['subject_id'],$agencyId]);
                        $decision=json_decode((string)$p['decision_snapshot'],true);
                        if(($decision['source']??'')==='student_distance'){
                            $pdo->prepare('UPDATE students SET tariff_distance_km=? WHERE id=? AND agency_id=?')
                                ->execute([$decision['input']['distanceKm'],$p['subject_id'],$agencyId]);
                        }
                    }else{
                        $pdo->prepare("UPDATE students SET driver_base_monthly=?
                            WHERE id=? AND agency_id=?")
                            ->execute([$p['new_monthly_irr'],$p['subject_id'],$agencyId]);
                        $services[(int)$p['service_id']]=true;
                    }
                    $pdo->prepare('UPDATE vehicle_class_rate_periods SET applied_at=NOW() WHERE id=? AND agency_id=? AND applied_at IS NULL')
                        ->execute([$p['id'],$agencyId]);
                    $count++;
                    $appliedThisBatch++;
                }
                // A concurrent assignment change can invalidate a queued
                // period after discovery. Never spin indefinitely on it.
                if($appliedThisBatch===0)break;
            }
            foreach(array_keys($services) as $serviceId){
                // Central basis validation fails closed with DRIVER_BASE_MONTHLY_REQUIRED
                // for missing or negative rates of currently served members.
                $net=ServiceFinancialBasis::payableOfService($pdo,$agencyId,(int)$serviceId)['net_earned'];
                $pdo->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')
                    ->execute([$net,$serviceId,$agencyId]);
            }
            return $count;
        });
    }
}
