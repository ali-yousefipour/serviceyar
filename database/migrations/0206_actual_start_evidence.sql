-- Optional, private evidence for an independently reviewed actual-service-start correction.
-- No data backfill. Evidence is created atomically with the existing financial audit record.
CREATE TABLE IF NOT EXISTS actual_start_evidence (
 audit_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 file_name VARCHAR(180) NOT NULL,
 media_type VARCHAR(32) CHARACTER SET ascii NOT NULL,
 size_bytes INT UNSIGNED NOT NULL,
 content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 content MEDIUMBLOB NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_actual_start_evidence_student (agency_id,student_id,audit_id),
 CONSTRAINT fk_actual_start_evidence_audit FOREIGN KEY (audit_id) REFERENCES financial_dependency_change_audit(id) ON DELETE RESTRICT,
 CONSTRAINT ck_actual_start_evidence_size CHECK (size_bytes BETWEEN 1 AND 2097152 AND OCTET_LENGTH(content)=size_bytes),
 CONSTRAINT ck_actual_start_evidence_media CHECK (media_type IN ('application/pdf','image/jpeg','image/png'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
