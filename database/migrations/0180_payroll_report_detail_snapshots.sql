-- Read-only export detail captured at document creation, never backfilled as historical fact.
CREATE TABLE IF NOT EXISTS payroll_report_detail_snapshots (
 document_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 source_mode VARCHAR(24) NOT NULL,
 details_json LONGTEXT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(document_id,driver_id),
 CONSTRAINT fk_payroll_report_details_document FOREIGN KEY(document_id) REFERENCES payroll_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
