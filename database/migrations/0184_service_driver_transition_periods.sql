-- Migration 0184: effective service handover is independent from contract dates.
-- Never infer/backfill legacy transitions from reviewed_at. Existing financial
-- documents, invoices, service assignments and contracts are unchanged.
CREATE TABLE IF NOT EXISTS service_driver_transitions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    agency_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    driver_change_id BIGINT UNSIGNED NOT NULL,
    old_driver_id BIGINT UNSIGNED NOT NULL,
    new_driver_id BIGINT UNSIGNED NOT NULL,
    old_last_service_date DATE NOT NULL,
    new_first_service_date DATE NOT NULL,
    reason VARCHAR(350) NOT NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_service_driver_transition_change (driver_change_id),
    KEY idx_service_driver_transition_history (agency_id, service_id, new_first_service_date),
    KEY idx_service_driver_transition_driver (agency_id, old_driver_id, new_driver_id),
    CONSTRAINT fk_service_driver_transition_agency FOREIGN KEY (agency_id)
      REFERENCES agencies(id) ON DELETE RESTRICT,
    CONSTRAINT fk_service_driver_transition_service FOREIGN KEY (service_id)
      REFERENCES services(id) ON DELETE RESTRICT,
    CONSTRAINT fk_service_driver_transition_change FOREIGN KEY (driver_change_id)
      REFERENCES driver_changes(id) ON DELETE RESTRICT,
    CONSTRAINT ck_service_driver_transition_dates CHECK (old_last_service_date < new_first_service_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Gap days are represented by (old_last_service_date, new_first_service_date),
-- exclusive of both endpoints. No phantom driver, contract amendment or invoice.
