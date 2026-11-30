-- 0193: append-only effective-date reconstruction. Civil service dates use Asia/Tehran;
-- all recorded instants are UTC, and all periods are [from,to).
-- A reconstruction never UPDATEs an issued contract, invoice or payroll document.
CREATE TABLE IF NOT EXISTS financial_reconstruction_runs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 source_type VARCHAR(32) NOT NULL,
 source_id BIGINT UNSIGNED NOT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 request_key CHAR(64) NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'draft',
 evidence_hash CHAR(64) NOT NULL,
 options_json LONGTEXT NOT NULL,
 preview_json LONGTEXT NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 approved_by BIGINT UNSIGNED NULL,
 applied_by BIGINT UNSIGNED NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 approved_at DATETIME(6) NULL,
 applied_at DATETIME(6) NULL,
 failure_code VARCHAR(100) NULL,
 UNIQUE KEY uq_reconstruction_source (agency_id,source_type,source_id,version),
 UNIQUE KEY uq_reconstruction_request (agency_id,request_key),
 KEY idx_reconstruction_status (agency_id,status,created_at),
 CONSTRAINT fk_reconstruction_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
 CONSTRAINT ck_reconstruction_status CHECK (status IN ('draft','preview','approved','applied','failed')),
 CONSTRAINT ck_reconstruction_options CHECK (JSON_VALID(options_json)),
 CONSTRAINT ck_reconstruction_preview CHECK (JSON_VALID(preview_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_reconstruction_lines (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 run_id BIGINT UNSIGNED NOT NULL,
 agency_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NULL,
 effective_from DATE NOT NULL,
 effective_to DATE NOT NULL,
 vehicle_class TINYINT UNSIGNED NULL,
 distance_km DECIMAL(10,3) NULL,
 rate_source VARCHAR(60) NOT NULL,
 parent_monthly_irr BIGINT UNSIGNED NOT NULL,
 driver_monthly_irr BIGINT UNSIGNED NOT NULL,
 parent_delta_irr BIGINT NOT NULL DEFAULT 0,
 payroll_gross_irr BIGINT NOT NULL DEFAULT 0,
 evidence_json LONGTEXT NOT NULL,
 UNIQUE KEY uq_reconstruction_line (run_id,service_id,student_id,effective_from),
 KEY idx_reconstruction_history (agency_id,service_id,student_id,effective_from,effective_to),
 CONSTRAINT fk_reconstruction_line_run FOREIGN KEY (run_id) REFERENCES financial_reconstruction_runs(id) ON DELETE RESTRICT,
 CONSTRAINT ck_reconstruction_line_dates CHECK (effective_from < effective_to),
 CONSTRAINT ck_reconstruction_line_evidence CHECK (JSON_VALID(evidence_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_reconstruction_contract_amendments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 run_id BIGINT UNSIGNED NOT NULL,
 agency_id BIGINT UNSIGNED NOT NULL,
 contract_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 change_snapshot LONGTEXT NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_reconstruction_contract (run_id,contract_id),
 CONSTRAINT fk_reconstruction_amend_run FOREIGN KEY (run_id) REFERENCES financial_reconstruction_runs(id) ON DELETE RESTRICT,
 CONSTRAINT fk_reconstruction_amend_contract FOREIGN KEY (contract_id) REFERENCES contracts(id) ON DELETE RESTRICT,
 CONSTRAINT ck_reconstruction_amend_snapshot CHECK (JSON_VALID(change_snapshot))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_reconstruction_student_debt_adjustments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 run_id BIGINT UNSIGNED NOT NULL,
 agency_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 academic_year VARCHAR(20) NOT NULL,
 effective_from DATE NOT NULL,
 amount_irr BIGINT NOT NULL,
 evidence_json LONGTEXT NOT NULL,
 UNIQUE KEY uq_reconstruction_debt (run_id,student_id,academic_year),
 KEY idx_reconstruction_debt_student (agency_id,student_id,effective_from),
 CONSTRAINT fk_reconstruction_debt_run FOREIGN KEY (run_id) REFERENCES financial_reconstruction_runs(id) ON DELETE RESTRICT,
 CONSTRAINT ck_reconstruction_debt_evidence CHECK (JSON_VALID(evidence_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_reconstruction_invoice_adjustments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 run_id BIGINT UNSIGNED NOT NULL,
 agency_id BIGINT UNSIGNED NOT NULL,
 invoice_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 amount_irr BIGINT NOT NULL,
 UNIQUE KEY uq_reconstruction_invoice (run_id,invoice_id),
 KEY idx_reconstruction_invoice_due (agency_id,invoice_id,effective_from),
 CONSTRAINT fk_reconstruction_invoice_run FOREIGN KEY (run_id) REFERENCES financial_reconstruction_runs(id) ON DELETE RESTRICT,
 CONSTRAINT fk_reconstruction_invoice_original FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_reconstruction_payroll_adjustments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 run_id BIGINT UNSIGNED NOT NULL,
 agency_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 effective_to DATE NOT NULL,
 gross_irr BIGINT NOT NULL,
 evidence_json LONGTEXT NOT NULL,
 UNIQUE KEY uq_reconstruction_payroll (run_id,service_id,student_id,driver_id,effective_from),
 KEY idx_reconstruction_payroll_period (agency_id,driver_id,effective_from,effective_to),
 CONSTRAINT fk_reconstruction_pay_run FOREIGN KEY (run_id) REFERENCES financial_reconstruction_runs(id) ON DELETE RESTRICT,
 CONSTRAINT ck_reconstruction_pay_dates CHECK (effective_from < effective_to),
 CONSTRAINT ck_reconstruction_pay_evidence CHECK (JSON_VALID(evidence_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS financial_reconstruction_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 run_id BIGINT UNSIGNED NULL,
 agency_id BIGINT UNSIGNED NOT NULL,
 source_type VARCHAR(32) NOT NULL,
 source_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(24) NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 evidence_hash CHAR(64) NULL,
 detail_json LONGTEXT NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 KEY idx_reconstruction_audit (agency_id,source_type,source_id,created_at),
 CONSTRAINT fk_reconstruction_audit_run FOREIGN KEY (run_id) REFERENCES financial_reconstruction_runs(id) ON DELETE RESTRICT,
 CONSTRAINT ck_reconstruction_audit_details CHECK (JSON_VALID(detail_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
