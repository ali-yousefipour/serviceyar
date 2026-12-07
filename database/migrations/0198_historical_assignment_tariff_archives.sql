-- Explicitly attested historical rate sheets scoped to one documented membership.
-- No current tariff values are copied into past periods by this migration.
CREATE TABLE IF NOT EXISTS historical_assignment_tariff_archives (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  assignment_start DATE NOT NULL,
  driver_id BIGINT UNSIGNED NOT NULL,
  vehicle_id BIGINT UNSIGNED NOT NULL,
  effective_from DATE NOT NULL,
  effective_to DATE NOT NULL,
  evidence_hash CHAR(64) NOT NULL,
  sheet_json LONGTEXT NOT NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_historical_tariff_evidence (agency_id,evidence_hash),
  KEY idx_historical_tariff_scope (agency_id,student_id,service_id,assignment_start,effective_from,effective_to),
  CONSTRAINT fk_tariff_archive_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
  CONSTRAINT fk_tariff_archive_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT fk_tariff_archive_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT ck_tariff_archive_dates CHECK (effective_from>=assignment_start AND effective_to>effective_from),
  CONSTRAINT ck_tariff_archive_json CHECK (JSON_VALID(sheet_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
