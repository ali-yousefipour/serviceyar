-- Reconcile posted historical entitlement adjustments with existing, approved
-- cash evidence. This does not create cash or change original payroll documents.
CREATE TABLE IF NOT EXISTS finalized_payroll_adjustment_settlements (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 adjustment_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 source_resource VARCHAR(24) NOT NULL,
 source_id BIGINT UNSIGNED NOT NULL,
 accounting_document_id BIGINT UNSIGNED NOT NULL,
 payment_date DATE NOT NULL,
 amount_irr BIGINT NOT NULL,
 request_key VARCHAR(80) NOT NULL,
 evidence_json LONGTEXT NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_settlement_source (agency_id,source_resource,source_id),
 UNIQUE KEY uq_settlement_journal (agency_id,accounting_document_id),
 UNIQUE KEY uq_settlement_request (agency_id,request_key),
 KEY idx_settlement_adjustment (agency_id,adjustment_id),
 KEY idx_settlement_period (agency_id,payment_date,driver_id),
 CONSTRAINT fk_settlement_adjustment FOREIGN KEY (adjustment_id) REFERENCES financial_reconstruction_finalized_payroll_deltas(id) ON DELETE RESTRICT,
 CONSTRAINT fk_settlement_journal FOREIGN KEY (accounting_document_id) REFERENCES accounting_documents(id) ON DELETE RESTRICT,
 CONSTRAINT ck_settlement_amount CHECK (amount_irr<>0),
 CONSTRAINT ck_settlement_resource CHECK (source_resource IN ('driver-payments','ledger')),
 CONSTRAINT ck_settlement_evidence CHECK (JSON_VALID(evidence_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
