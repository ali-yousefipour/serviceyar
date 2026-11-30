-- Dated, per-student driver remuneration periods. No original payroll,
-- student contract, invoice or payment rows are rewritten.
CREATE TABLE IF NOT EXISTS school_service_agreed_driver_rate_changes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 evidence VARCHAR(500) NOT NULL,
 snapshot_json LONGTEXT NOT NULL,
 request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_agreed_driver_request(agency_id,request_key),
 KEY idx_service_agreed_driver_changes(agency_id,service_id,effective_from),
 CONSTRAINT fk_service_agreed_rate_change_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_agreed_rate_change_service FOREIGN KEY(service_id) REFERENCES services(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_agreed_rate_change_driver FOREIGN KEY(driver_id) REFERENCES drivers(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_agreed_rate_change_json CHECK (JSON_VALID(snapshot_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_service_agreed_driver_rate_periods (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 change_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 old_monthly_irr BIGINT UNSIGNED NOT NULL,
 new_monthly_irr BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_agreed_driver_rate_date (agency_id,service_id,student_id,effective_from),
 KEY idx_service_agreed_rate_dates (agency_id,student_id,service_id,effective_from),
 CONSTRAINT fk_service_agreed_rate_period_change FOREIGN KEY(change_id)
   REFERENCES school_service_agreed_driver_rate_changes(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_agreed_rate_period_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_service_agreed_payroll_corrections (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 change_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 payroll_document_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 approved_delta_irr BIGINT NULL,
 estimated_delta_irr BIGINT NOT NULL,
 status VARCHAR(32) NOT NULL DEFAULT 'pending_review',
 reason VARCHAR(500) NULL,
 reviewed_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_agreed_payroll_document(change_id,student_id,payroll_document_id),
 KEY idx_service_agreed_payroll_corrections(agency_id,status,change_id),
 CONSTRAINT fk_service_agreed_payroll_change FOREIGN KEY(change_id)
   REFERENCES school_service_agreed_driver_rate_changes(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_agreed_payroll_original FOREIGN KEY(payroll_document_id)
   REFERENCES payroll_documents(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_agreed_payroll_status CHECK
    (status IN('pending_review','approved','rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_service_agreed_payroll_supplemental_docs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 correction_id BIGINT UNSIGNED NOT NULL,
 original_document_id BIGINT UNSIGNED NOT NULL,
 signed_delta_irr BIGINT NOT NULL,
 issued_by BIGINT UNSIGNED NOT NULL,
 issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_agreed_payroll_supplement(correction_id),
 CONSTRAINT fk_service_agreed_payroll_supplement_correction FOREIGN KEY(correction_id)
   REFERENCES school_service_agreed_payroll_corrections(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_agreed_payroll_supplement_original FOREIGN KEY(original_document_id)
   REFERENCES payroll_documents(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Driver contract additions are documentary; the original signed contract
-- retains its price and version. Multiple matching contracts are rejected
-- by the application before an addendum can be issued.
CREATE TABLE IF NOT EXISTS school_service_agreed_driver_contract_addenda (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 change_id BIGINT UNSIGNED NOT NULL,
 contract_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 original_contract_snapshot LONGTEXT NOT NULL,
 issued_by BIGINT UNSIGNED NOT NULL,
 issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_agreed_contract_addendum(change_id,contract_id),
 CONSTRAINT fk_service_agreed_driver_addendum_change FOREIGN KEY(change_id)
   REFERENCES school_service_agreed_driver_rate_changes(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_agreed_driver_addendum_original FOREIGN KEY(contract_id)
   REFERENCES contracts(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_agreed_driver_contract_snapshot CHECK(JSON_VALID(original_contract_snapshot))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
