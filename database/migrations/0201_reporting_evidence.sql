-- Reporting evidence only. No backfill, accounting posting, or financial data rewrite.
CREATE TABLE IF NOT EXISTS report_line_allocation_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 line_id BIGINT UNSIGNED NOT NULL,
 document_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NOT NULL,
 document_date DATE NOT NULL,
 debit DECIMAL(18,2) NOT NULL,
 credit DECIMAL(18,2) NOT NULL,
 dimension VARCHAR(12) NOT NULL,
 dimension_id BIGINT UNSIGNED NULL,
 dimension_label VARCHAR(255) NULL,
 evidence_reference VARCHAR(500) NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 KEY ix_report_allocation_current(agency_id,dimension,line_id,id),
 CHECK (dimension IN ('school','service','driver'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_forecast_scenarios (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(200) NOT NULL,
 evidence_reference VARCHAR(500) NOT NULL,
 request_key VARCHAR(80) NOT NULL,
 evidence_hash CHAR(64) NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_report_forecast_request(agency_id,request_key),
 KEY ix_report_forecast_agency(agency_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_forecast_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scenario_id BIGINT UNSIGNED NOT NULL,
 expected_date DATE NOT NULL,
 description VARCHAR(500) NOT NULL,
 kind VARCHAR(24) NOT NULL,
 amount_irr DECIMAL(18,0) NOT NULL,
 KEY ix_report_forecast_items(scenario_id,expected_date,id),
 CONSTRAINT fk_report_forecast_scenario FOREIGN KEY(scenario_id) REFERENCES report_forecast_scenarios(id) ON DELETE RESTRICT,
 CHECK (kind IN ('income','expense','cash_in','cash_out','commitment')),
 CHECK (amount_irr >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_wallet_observations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 wallet_id BIGINT UNSIGNED NOT NULL,
 owner_type VARCHAR(30) NOT NULL,
 owner_id BIGINT UNSIGNED NULL,
 prior_owner_type VARCHAR(30) NULL,
 prior_owner_id BIGINT UNSIGNED NULL,
 before_balance DECIMAL(18,2) NULL,
 after_balance DECIMAL(18,2) NOT NULL,
 event_type VARCHAR(24) NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 KEY ix_report_wallet_history(agency_id,wallet_id,id),
 KEY ix_report_wallet_date(agency_id,recorded_at,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_account_class_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 classes_json LONGTEXT NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 KEY ix_report_class_history(agency_id,recorded_at,id),
 CHECK (JSON_VALID(classes_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_saved_snapshots (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 resource VARCHAR(60) NOT NULL,
 title VARCHAR(200) NOT NULL,
 evidence_reference VARCHAR(500) NOT NULL,
 payload_json LONGTEXT NOT NULL,
 payload_hash CHAR(64) NOT NULL,
 summary_version CHAR(64) NOT NULL,
 row_count INT UNSIGNED NOT NULL,
 request_key VARCHAR(80) NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_report_snapshot_request(agency_id,request_key),
 KEY ix_report_snapshots(agency_id,recorded_at,id),
 CHECK (JSON_VALID(payload_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
