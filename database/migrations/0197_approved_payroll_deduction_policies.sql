-- Preserve the actual deduction rate vector at payroll approval. No backfill
-- of historical rates from current company settings.
CREATE TABLE IF NOT EXISTS payroll_approved_deduction_policies (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  document_id BIGINT UNSIGNED NOT NULL,
  driver_id BIGINT UNSIGNED NOT NULL,
  line_fingerprint CHAR(64) NOT NULL,
  rates_json LONGTEXT NOT NULL,
  approved_by BIGINT UNSIGNED NOT NULL,
  approved_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY idx_payroll_policy_history (agency_id,document_id,driver_id,id),
  CONSTRAINT fk_approved_policy_document FOREIGN KEY (document_id) REFERENCES payroll_documents(id) ON DELETE CASCADE,
  CONSTRAINT ck_approved_policy_rates CHECK (JSON_VALID(rates_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
