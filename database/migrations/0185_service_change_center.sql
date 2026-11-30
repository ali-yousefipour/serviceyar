-- Migration 0185: auditable, tenant-scoped service change control.
-- Existing contracts, finalized statements, invoices and payments stay immutable.
CREATE TABLE IF NOT EXISTS school_service_change_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NULL,
  event_type VARCHAR(40) NOT NULL,
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'applied',
  reason VARCHAR(500) NOT NULL,
  payload_json LONGTEXT NOT NULL,
  impact_json LONGTEXT NOT NULL,
  request_key CHAR(64) NOT NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  applied_at DATETIME NULL,
  UNIQUE KEY uq_service_change_request (agency_id,request_key),
  KEY idx_service_change_period (agency_id,service_id,effective_from,effective_to),
  KEY idx_service_change_student (agency_id,student_id,effective_from),
  KEY idx_service_change_pending (agency_id,status,effective_from),
  CONSTRAINT fk_service_change_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
  CONSTRAINT fk_service_change_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT fk_service_change_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT ck_service_change_event_dates CHECK (effective_to IS NULL OR effective_to>=effective_from),
  CONSTRAINT ck_service_change_payload_json CHECK (JSON_VALID(payload_json)),
  CONSTRAINT ck_service_change_impact_json CHECK (JSON_VALID(impact_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Immutable identity of actual driver/vehicle at the moment of service, not
-- inferred from the current service row after a reassignment.
CREATE TABLE IF NOT EXISTS school_service_identity_periods (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  driver_id BIGINT UNSIGNED NULL,
  vehicle_id BIGINT UNSIGNED NULL,
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  service_state VARCHAR(32) NOT NULL,
  change_event_id BIGINT UNSIGNED NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_identity_service_start (agency_id,service_id,student_id,effective_from),
  KEY idx_identity_student_period (agency_id,student_id,effective_from,effective_to),
  KEY idx_identity_driver_period (agency_id,driver_id,effective_from),
  CONSTRAINT fk_identity_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
  CONSTRAINT fk_identity_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT fk_identity_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT fk_identity_change FOREIGN KEY (change_event_id) REFERENCES school_service_change_events(id) ON DELETE RESTRICT,
  CONSTRAINT ck_identity_dates CHECK (effective_to IS NULL OR effective_to>=effective_from),
  CONSTRAINT ck_identity_state CHECK (service_state IN ('active','suspended','terminated','pending_replacement'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Financial impacts are proposed adjustments, never in-place updates of signed
-- contract/invoice/payroll source documents.
CREATE TABLE IF NOT EXISTS school_service_change_adjustments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  change_event_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  adjustment_kind VARCHAR(32) NOT NULL,
  amount_irr BIGINT NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'pending',
  evidence VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_at DATETIME NULL,
  approved_by BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_change_adjustment (change_event_id,student_id,adjustment_kind),
  KEY idx_change_adjustment_agency (agency_id,status,student_id),
  CONSTRAINT fk_change_adjustment_event FOREIGN KEY (change_event_id) REFERENCES school_service_change_events(id) ON DELETE RESTRICT,
  CONSTRAINT fk_change_adjustment_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT ck_change_adjustment_status CHECK (status IN ('pending','approved','rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
