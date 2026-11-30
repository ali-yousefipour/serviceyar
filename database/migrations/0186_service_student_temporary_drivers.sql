-- Migration 0186. Documentary temporary drivers for selected students.
-- Service owner, original driver, existing signed invoices and contracts do not change.
CREATE TABLE IF NOT EXISTS service_student_temporary_drivers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  original_driver_id BIGINT UNSIGNED NOT NULL,
  temporary_driver_id BIGINT UNSIGNED NOT NULL,
  temporary_vehicle_id BIGINT UNSIGNED NOT NULL,
  effective_from DATE NOT NULL,
  effective_to DATE NOT NULL,
  temporary_monthly_irr BIGINT UNSIGNED NOT NULL,
  change_event_id BIGINT UNSIGNED NOT NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_temporary_driver_event (change_event_id),
  KEY idx_temporary_driver_student_dates (agency_id,service_id,student_id,effective_from,effective_to),
  KEY idx_temporary_driver_driver_dates (agency_id,temporary_driver_id,effective_from),
  CONSTRAINT fk_temporary_driver_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
  CONSTRAINT fk_temporary_driver_service FOREIGN KEY(service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT fk_temporary_driver_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT fk_temporary_driver_original FOREIGN KEY(original_driver_id) REFERENCES drivers(id) ON DELETE RESTRICT,
  CONSTRAINT fk_temporary_driver_replacement FOREIGN KEY(temporary_driver_id) REFERENCES drivers(id) ON DELETE RESTRICT,
  CONSTRAINT fk_temporary_driver_vehicle FOREIGN KEY(temporary_vehicle_id) REFERENCES vehicles(id) ON DELETE RESTRICT,
  CONSTRAINT fk_temporary_driver_change FOREIGN KEY(change_event_id) REFERENCES school_service_change_events(id) ON DELETE RESTRICT,
  CONSTRAINT ck_temporary_driver_dates CHECK(effective_to>=effective_from),
  CONSTRAINT ck_temporary_driver_distinct CHECK(original_driver_id<>temporary_driver_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
