-- Explicit, independently approved payroll gross by driver and period.
-- No existing financial records are modified. No default policy is enabled.
CREATE TABLE IF NOT EXISTS payroll_authorized_gross (
 agency_id BIGINT UNSIGNED NOT NULL,
 period_from DATE NOT NULL,
 period_to DATE NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 reference_share BIGINT UNSIGNED NOT NULL,
 members_json JSON NOT NULL,
 evidence_reference VARCHAR(250) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (agency_id,period_from,period_to,driver_id),
 CONSTRAINT fk_payroll_auth_gross_agency FOREIGN KEY (agency_id) REFERENCES agencies(id),
 CONSTRAINT fk_payroll_auth_gross_driver FOREIGN KEY (driver_id) REFERENCES drivers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
