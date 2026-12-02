-- Dated, immutable driver vehicle swaps. The existing vehicle relation
-- is only the CURRENT pointer; all historical student/driver/car periods
-- remain in school_service_identity_periods.
CREATE TABLE IF NOT EXISTS school_service_vehicle_swaps (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 old_vehicle_id BIGINT UNSIGNED NOT NULL,
 new_vehicle_id BIGINT UNSIGNED NOT NULL,
 last_old_service_date DATE NOT NULL,
 first_new_service_date DATE NOT NULL,
 old_vehicle_class TINYINT UNSIGNED NOT NULL,
 new_vehicle_class TINYINT UNSIGNED NOT NULL,
 financial_policy VARCHAR(16) NOT NULL,
 external_class_change_id BIGINT UNSIGNED NULL,
 evidence VARCHAR(500) NOT NULL,
 impact_json LONGTEXT NOT NULL,
 request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_vehicle_swap_request (agency_id,request_key),
 KEY idx_service_vehicle_swap_history(agency_id,driver_id,first_new_service_date),
 CONSTRAINT fk_service_vehicle_swap_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_vehicle_swap_driver FOREIGN KEY(driver_id) REFERENCES drivers(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_vehicle_swap_old FOREIGN KEY(old_vehicle_id) REFERENCES vehicles(id) ON DELETE RESTRICT,
 CONSTRAINT fk_service_vehicle_swap_new FOREIGN KEY(new_vehicle_id) REFERENCES vehicles(id) ON DELETE RESTRICT,
 CONSTRAINT ck_service_vehicle_swap_policy CHECK(financial_policy IN('unchanged','reprice','preserve')),
 CONSTRAINT ck_service_vehicle_swap_dates CHECK(last_old_service_date<first_new_service_date),
 CONSTRAINT ck_service_vehicle_swap_json CHECK(JSON_VALID(impact_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE school_service_identity_periods
 ADD COLUMN vehicle_change_id BIGINT UNSIGNED NULL,
 ADD KEY idx_service_identity_vehicle_change (agency_id,vehicle_change_id),
 ADD CONSTRAINT fk_service_identity_vehicle_change FOREIGN KEY(vehicle_change_id)
   REFERENCES school_service_vehicle_swaps(id) ON DELETE RESTRICT;
