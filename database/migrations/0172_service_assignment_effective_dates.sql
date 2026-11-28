-- Historical service start is distinct from record creation time.
-- Existing assignments are intentionally NOT backfilled with guessed dates.
CREATE TABLE IF NOT EXISTS service_assignment_effective_dates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 effective_to DATE NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(500) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NULL,
 UNIQUE KEY uq_service_assignment_dates (agency_id,service_id,student_id,effective_from),
 INDEX idx_service_assignment_dates (agency_id,effective_from,effective_to),
 CONSTRAINT fk_service_assignment_dates_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_assignment_dates_service FOREIGN KEY(service_id) REFERENCES services(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_assignment_dates_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_assignment_date_range CHECK (effective_to IS NULL OR effective_to >= effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_assignment_date_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 changed_by BIGINT UNSIGNED NOT NULL,
 old_effective_from DATE NULL,
 new_effective_from DATE NOT NULL,
 reason VARCHAR(500) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_assignment_date_audit (agency_id,service_id,student_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
