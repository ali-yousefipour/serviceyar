-- Atomic historical-distance batch receipt. No existing records are rewritten.
CREATE TABLE IF NOT EXISTS historical_distance_batches (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 request_key VARCHAR(80) NOT NULL,
 request_hash CHAR(64) NOT NULL,
 preview_hash CHAR(64) NOT NULL,
 result_json LONGTEXT NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_distance_batch_request (agency_id,request_key),
 CONSTRAINT fk_distance_batch_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
 CONSTRAINT ck_distance_batch_result CHECK (JSON_VALID(result_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
