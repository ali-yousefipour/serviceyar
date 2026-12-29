CREATE TABLE IF NOT EXISTS sepand_student_import_runs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 file_hash CHAR(64) NOT NULL,
 performed_by BIGINT UNSIGNED NOT NULL,
 source_rows INT UNSIGNED NOT NULL,
 created_rows INT UNSIGNED NOT NULL DEFAULT 0,
 updated_rows INT UNSIGNED NOT NULL DEFAULT 0,
 skipped_rows INT UNSIGNED NOT NULL DEFAULT 0,
 report_json LONGTEXT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_sepand_student_import_hash (file_hash),
 KEY idx_sepand_student_import_actor (performed_by,created_at),
 CONSTRAINT fk_sepand_student_import_user FOREIGN KEY (performed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE students
 ADD INDEX idx_students_national_code (national_code, deleted_at, agency_id);
