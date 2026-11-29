-- ServiceYar: operator-authorized one-time correction of Arta Novin's
-- Aban 1405 missing service-start evidence (full legal name follow-up to 0178). Mehr 1 = 2026-09-23.
-- Run after taking a database backup, with application writes paused.
-- No changes to created_at, rates, contracts, invoices, payments or payroll.
-- recorded_by/changed_by=0 denotes a DBA-operated migration, not a user.
-- Existing dates, duplicate assignments and historical driver changes are excluded.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
START TRANSACTION;
SET @sy_arta_agency = (
 SELECT IF(COUNT(*)=1,MIN(id),NULL) FROM agencies
 WHERE REPLACE(REPLACE(REPLACE(name,' ',''),'‌',''),'آ','ا')='ارتانوینیزدانخراسان'
 AND is_active=1
);
SET @sy_arta_reason = 'اصلاح گروهی آرتا نوین یزدان خراسان؛ شروع خدمت ۱۴۰۵/۰۷/۰۱ طبق دستور مدیر سامانه (migration 0179)';
INSERT INTO service_assignment_effective_dates
 (agency_id,service_id,student_id,effective_from,recorded_by,reason)
SELECT sv.agency_id,sv.id,st.id,'2026-09-23',0,@sy_arta_reason
FROM services sv
JOIN service_students ss ON ss.service_id=sv.id
JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id AND st.is_active=1
JOIN drivers dr ON dr.id=sv.driver_id AND dr.agency_id=sv.agency_id AND dr.is_active=1 AND dr.status='active'
LEFT JOIN vehicles vh ON vh.id=dr.vehicle_id AND vh.agency_id=sv.agency_id
WHERE sv.agency_id=@sy_arta_agency AND sv.is_active=1 AND sv.status='active'
 AND (sv.fee_source<>'taxi' OR (vh.id IS NOT NULL AND vh.is_active=1 AND vh.tariff_vehicle_class IN (1,2,3)))
 AND (DATE(st.created_at)>'2026-10-23' OR DATE(sv.created_at)>'2026-10-23')
 AND DATE(st.created_at)<='2026-11-29' AND DATE(sv.created_at)<='2026-11-29'
 AND NOT EXISTS (SELECT 1 FROM service_assignment_effective_dates ad
   WHERE ad.agency_id=sv.agency_id AND ad.student_id=st.id
   AND (ad.service_id=sv.id OR ad.effective_to IS NULL OR ad.effective_to>'2026-09-23'))
 AND NOT EXISTS (SELECT 1 FROM service_students other_ss JOIN services other_sv
   ON other_sv.id=other_ss.service_id AND other_sv.agency_id=sv.agency_id
   WHERE other_ss.student_id=st.id AND other_sv.id<>sv.id
   AND other_sv.is_active=1 AND other_sv.status='active')
 AND NOT EXISTS (SELECT 1 FROM driver_changes dc WHERE dc.agency_id=sv.agency_id
   AND dc.service_id=sv.id AND dc.status='approved' AND dc.reviewed_at>='2026-09-23');
SET @sy_arta_inserted = ROW_COUNT();
SET @sy_arta_count = @sy_arta_inserted;
-- Audit the migration-owned date records only. A rerun neither modifies
-- an existing date nor duplicates a matching audit row.
INSERT INTO service_assignment_date_audit
 (agency_id,service_id,student_id,changed_by,old_effective_from,new_effective_from,reason)
SELECT ad.agency_id,ad.service_id,ad.student_id,0,NULL,ad.effective_from,@sy_arta_reason
FROM service_assignment_effective_dates ad
WHERE ad.agency_id=@sy_arta_agency AND ad.recorded_by=0
 AND ad.effective_from='2026-09-23' AND ad.reason=@sy_arta_reason
 AND NOT EXISTS (SELECT 1 FROM service_assignment_date_audit au
   WHERE au.agency_id=ad.agency_id AND au.service_id=ad.service_id
   AND au.student_id=ad.student_id AND au.changed_by=0
   AND au.new_effective_from=ad.effective_from AND au.reason=@sy_arta_reason);
SET @sy_arta_audited = ROW_COUNT();
COMMIT;
SELECT @sy_arta_agency AS agency_id,
 CASE WHEN @sy_arta_agency IS NULL THEN 'AGENCY_NOT_UNIQUELY_FOUND' ELSE 'AGENCY_FOUND' END AS agency_status,
 @sy_arta_count AS candidates,
 @sy_arta_inserted AS inserted_dates,@sy_arta_audited AS audit_rows;
