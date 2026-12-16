-- Academic-year classification is separate from the posted cash transaction.
-- Historical amounts, dates and accounting postings remain untouched.
CREATE TABLE IF NOT EXISTS ledger_entry_academic_year_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 ledger_entry_id BIGINT UNSIGNED NOT NULL,
 academic_year VARCHAR(9) NULL,
 reason VARCHAR(500) NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_ledger_year_event_entry (agency_id,ledger_entry_id,id),
 KEY idx_ledger_year_event_period (agency_id,academic_year,ledger_entry_id,id),
 CONSTRAINT fk_ledger_year_event_agency FOREIGN KEY (agency_id) REFERENCES agencies(id),
 CONSTRAINT fk_ledger_year_event_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
