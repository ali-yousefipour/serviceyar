-- Migration 0187: configurable school-day financial policy, no retroactive re-posting.
-- Default without a matching row: no financial credit or driver deduction.
CREATE TABLE IF NOT EXISTS school_service_calendar_policies (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  event_type VARCHAR(32) NOT NULL,
  cause VARCHAR(40) NOT NULL,
  direction VARCHAR(12) NOT NULL DEFAULT 'both',
  parent_credit_bps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  driver_reduction_bps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  change_reason VARCHAR(500) NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_service_calendar_policy (agency_id,event_type,cause,direction),
  CONSTRAINT fk_service_calendar_policy_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
  CONSTRAINT ck_service_calendar_parent_pct CHECK (parent_credit_bps<=10000),
  CONSTRAINT ck_service_calendar_driver_pct CHECK (driver_reduction_bps<=10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_service_calendar_policy_audit (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  policy_id BIGINT UNSIGNED NOT NULL,
  previous_parent_credit_bps SMALLINT UNSIGNED NULL,
  previous_driver_reduction_bps SMALLINT UNSIGNED NULL,
  new_parent_credit_bps SMALLINT UNSIGNED NOT NULL,
  new_driver_reduction_bps SMALLINT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_calendar_policy_audit_agency (agency_id,policy_id,created_at),
  CONSTRAINT fk_service_calendar_policy_audit_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
  CONSTRAINT fk_service_calendar_policy_audit_policy FOREIGN KEY (policy_id) REFERENCES school_service_calendar_policies(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
