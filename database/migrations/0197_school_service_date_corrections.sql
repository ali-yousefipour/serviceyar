-- Auditable correction of a mistaken effective date. Financial documents
-- remain immutable; a separate service event and financial review case records
-- any backdated fiscal consequence.
CREATE TABLE IF NOT EXISTS school_service_date_corrections (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 event_id BIGINT UNSIGNED NOT NULL,
 assignment_period_id BIGINT UNSIGNED NOT NULL,
 identity_period_id BIGINT UNSIGNED NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 boundary_kind VARCHAR(8) NOT NULL,
 old_effective_from DATE NOT NULL,
 old_effective_to DATE NULL,
 new_effective_from DATE NOT NULL,
 new_effective_to DATE NULL,
 evidence VARCHAR(500) NOT NULL,
 impact_json LONGTEXT NOT NULL,
 request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_date_correction_request (agency_id,request_key),
 UNIQUE KEY uq_service_date_correction_event (event_id),
 KEY idx_service_date_correction_period (agency_id,assignment_period_id),
 KEY idx_service_date_correction_history (agency_id,service_id,student_id,recorded_at),
 CONSTRAINT fk_service_date_correction_agency FOREIGN KEY (agency_id)
    REFERENCES agencies(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_date_correction_event FOREIGN KEY(event_id)
    REFERENCES school_service_change_events(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_date_correction_assignment FOREIGN KEY(assignment_period_id)
    REFERENCES service_assignment_effective_dates(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_date_correction_identity FOREIGN KEY(identity_period_id)
    REFERENCES school_service_identity_periods(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_date_correction_kind CHECK(boundary_kind IN ('start','end')),
 CONSTRAINT ck_service_date_correction_dates CHECK
    (new_effective_to IS NULL OR new_effective_from<=new_effective_to),
 CONSTRAINT ck_service_date_correction_json CHECK(JSON_VALID(impact_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
