-- New independent evidence store; no existing data is changed or backfilled.
CREATE TABLE IF NOT EXISTS vehicle_document_evidence (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 vehicle_id BIGINT UNSIGNED NOT NULL,
 document_type VARCHAR(80) NOT NULL,
 document_no VARCHAR(120) NOT NULL,
 effective_from DATE NOT NULL,
 expires_at DATE NULL,
 status VARCHAR(20) NOT NULL,
 evidence_reference VARCHAR(255) NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_vehicle_doc_latest(agency_id,vehicle_id,document_type,effective_from,id),
 CONSTRAINT fk_vehicle_doc_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
 CONSTRAINT fk_vehicle_doc_vehicle FOREIGN KEY(vehicle_id) REFERENCES vehicles(id) ON DELETE RESTRICT,
 CONSTRAINT fk_vehicle_doc_user FOREIGN KEY(recorded_by) REFERENCES users(id) ON DELETE RESTRICT,
 CONSTRAINT ck_vehicle_doc_dates CHECK(expires_at IS NULL OR expires_at>=effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
