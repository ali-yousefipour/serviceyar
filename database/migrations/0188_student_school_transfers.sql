-- Migration 0188: immutable dated history of student's actual school.
-- No deletion or direct mutation of signed parent contracts or invoices.
CREATE TABLE IF NOT EXISTS school_student_transfer_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  old_school_id BIGINT UNSIGNED NOT NULL,
  new_school_id BIGINT UNSIGNED NOT NULL,
  old_service_id BIGINT UNSIGNED NOT NULL,
  new_service_id BIGINT UNSIGNED NOT NULL,
  old_last_service_date DATE NOT NULL,
  new_first_service_date DATE NOT NULL,
  change_event_id BIGINT UNSIGNED NOT NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_school_student_transfer_event(change_event_id),
  KEY idx_school_student_transfer_student_date(agency_id,student_id,old_last_service_date),
  KEY idx_school_student_transfer_service(agency_id,old_service_id,new_service_id),
  CONSTRAINT fk_school_student_transfer_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
  CONSTRAINT fk_school_student_transfer_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT fk_school_student_transfer_old_school FOREIGN KEY(old_school_id) REFERENCES schools(id) ON DELETE RESTRICT,
  CONSTRAINT fk_school_student_transfer_new_school FOREIGN KEY(new_school_id) REFERENCES schools(id) ON DELETE RESTRICT,
  CONSTRAINT fk_school_student_transfer_old_service FOREIGN KEY(old_service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT fk_school_student_transfer_new_service FOREIGN KEY(new_service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT fk_school_student_transfer_event FOREIGN KEY(change_event_id) REFERENCES school_service_change_events(id) ON DELETE RESTRICT,
  CONSTRAINT ck_school_student_transfer_school CHECK (old_school_id<>new_school_id),
  CONSTRAINT ck_school_student_transfer_dates CHECK (new_first_service_date>old_last_service_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
