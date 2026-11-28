-- Documented historical driver allocation for one exact accounting period.
CREATE TABLE IF NOT EXISTS payroll_historical_assignment_evidence (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 period_from DATE NOT NULL,
 period_to DATE NOT NULL,
 current_driver_id BIGINT UNSIGNED NOT NULL,
 source_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 segments_json JSON NOT NULL,
 reason VARCHAR(500) NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_payroll_assignment_evidence (agency_id,period_from,period_to,service_id,student_id,id),
 FOREIGN KEY(agency_id) REFERENCES agencies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
