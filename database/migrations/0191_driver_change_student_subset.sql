-- Migration 0191. Partial driver changes move selected students to a distinct
-- destination service owned by the replacement driver. Source driver remains.
ALTER TABLE driver_changes
  ADD COLUMN partial_transfer TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN target_service_id BIGINT UNSIGNED NULL,
  ADD KEY idx_driver_change_partial(agency_id,service_id,partial_transfer,status);
CREATE TABLE IF NOT EXISTS driver_change_student_transfers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  driver_change_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  source_service_id BIGINT UNSIGNED NOT NULL,
  target_service_id BIGINT UNSIGNED NOT NULL,
  last_old_service_date DATE NOT NULL,
  first_new_service_date DATE NOT NULL,
  service_change_event_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_driver_change_selected_student(driver_change_id,student_id),
  KEY idx_driver_change_student_dates(agency_id,student_id,last_old_service_date,first_new_service_date),
  CONSTRAINT fk_driver_change_subset_change FOREIGN KEY(driver_change_id) REFERENCES driver_changes(id) ON DELETE RESTRICT,
  CONSTRAINT fk_driver_change_subset_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT fk_driver_change_subset_source FOREIGN KEY(source_service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT fk_driver_change_subset_target FOREIGN KEY(target_service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT fk_driver_change_subset_event FOREIGN KEY(service_change_event_id) REFERENCES school_service_change_events(id) ON DELETE RESTRICT,
  CONSTRAINT ck_driver_change_subset_dates CHECK(first_new_service_date > last_old_service_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
