-- Signed entitlement differences against immutable approved payroll documents.
-- Not cash payments; never add these rows to the original document's bank file.
CREATE TABLE IF NOT EXISTS financial_reconstruction_finalized_payroll_deltas (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 run_id BIGINT UNSIGNED NOT NULL,
 document_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 effective_to DATE NOT NULL,
 old_member_gross_irr BIGINT UNSIGNED NOT NULL,
 new_member_gross_irr BIGINT UNSIGNED NOT NULL,
 gross_delta_irr BIGINT NOT NULL,
 deductions_delta_irr BIGINT NOT NULL,
 net_delta_irr BIGINT NOT NULL,
 evidence_json LONGTEXT NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_finalized_payroll_delta (run_id,document_id,service_id,student_id,driver_id),
 KEY idx_finalized_payroll_document (agency_id,document_id,driver_id),
 CONSTRAINT fk_finalized_delta_run FOREIGN KEY (run_id) REFERENCES financial_reconstruction_runs(id) ON DELETE RESTRICT,
 CONSTRAINT fk_finalized_delta_document FOREIGN KEY (document_id) REFERENCES payroll_documents(id) ON DELETE RESTRICT,
 CONSTRAINT ck_finalized_delta_dates CHECK (effective_from<effective_to),
 CONSTRAINT ck_finalized_delta_conservation CHECK (gross_delta_irr-deductions_delta_irr=net_delta_irr),
 CONSTRAINT ck_finalized_delta_evidence CHECK (JSON_VALID(evidence_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
