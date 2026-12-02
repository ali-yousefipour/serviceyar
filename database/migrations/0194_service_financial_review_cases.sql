-- Migration 0194: append-only documentary chain for any retrospectively
-- terminated or transferred school transport service. Monetary proposals are
-- NOT cash refunds or signed invoice mutations. Existing financial evidence
-- remains unchanged until independently approved.
CREATE TABLE IF NOT EXISTS school_service_financial_review_cases (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 event_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 contract_id BIGINT UNSIGNED NULL,
 invoice_id BIGINT UNSIGNED NULL,
 status VARCHAR(32) NOT NULL DEFAULT 'pending_review',
 evidence_json LONGTEXT NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 reviewed_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME NULL,
 UNIQUE KEY uq_service_financial_case_event (event_id),
 KEY idx_service_financial_case_student (agency_id,student_id,status),
 KEY idx_service_financial_case_service (agency_id,service_id,created_at),
 CONSTRAINT fk_service_financial_case_agency FOREIGN KEY(agency_id)
    REFERENCES agencies(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_financial_case_event FOREIGN KEY(event_id)
    REFERENCES school_service_change_events(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_financial_case_student FOREIGN KEY(student_id)
    REFERENCES students(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_financial_case_json CHECK (JSON_VALID(evidence_json)),
 CONSTRAINT ck_service_financial_case_status
    CHECK (status IN ('pending_review','reviewed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_service_financial_case_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 review_case_id BIGINT UNSIGNED NOT NULL,
 item_kind VARCHAR(48) NOT NULL,
 source_document_id BIGINT UNSIGNED NULL,
 illustrative_amount_irr BIGINT NULL,
 approved_adjustment_id BIGINT UNSIGNED NULL,
 status VARCHAR(32) NOT NULL DEFAULT 'pending_review',
 explanation VARCHAR(500) NOT NULL,
 recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_financial_case_item (review_case_id,item_kind),
 KEY idx_service_financial_item_review (agency_id,status),
 CONSTRAINT fk_service_financial_item_case FOREIGN KEY(review_case_id)
    REFERENCES school_service_financial_review_cases(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_financial_item_adjustment FOREIGN KEY(approved_adjustment_id)
    REFERENCES school_service_change_adjustments(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_financial_item_kind CHECK (item_kind IN
    ('contract_appendix','invoice_correction','student_debt','student_credit_or_refund','settled_payroll')),
 CONSTRAINT ck_service_financial_item_status CHECK
    (status IN ('pending_review','approved_adjustment','not_applicable'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Documentary documents reference an original signed record. They never
-- update its content; only the approved adjustment is counted in balances.
CREATE TABLE IF NOT EXISTS school_service_financial_supplemental_docs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 review_case_id BIGINT UNSIGNED NOT NULL,
 document_kind VARCHAR(40) NOT NULL,
 original_document_id BIGINT UNSIGNED NULL,
 adjustment_id BIGINT UNSIGNED NOT NULL,
 signed_amount_irr BIGINT NOT NULL,
 issued_by BIGINT UNSIGNED NOT NULL,
 issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_financial_supplement (review_case_id,document_kind,adjustment_id),
 KEY idx_service_supplement_agency (agency_id,original_document_id),
 CONSTRAINT fk_service_financial_supplement_case FOREIGN KEY(review_case_id)
    REFERENCES school_service_financial_review_cases(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_financial_supplement_adjustment FOREIGN KEY(adjustment_id)
    REFERENCES school_service_change_adjustments(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_financial_supplement_kind CHECK (document_kind IN
    ('contract_appendix','invoice_correction','student_debt','student_credit_or_refund','settled_payroll'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
