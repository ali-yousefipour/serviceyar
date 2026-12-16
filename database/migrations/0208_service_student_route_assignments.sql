-- Directional service membership is an operational overlay. The student's
-- billing membership remains the single row in service_students.
CREATE TABLE IF NOT EXISTS service_student_route_assignments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  direction VARCHAR(16) NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  change_event_id BIGINT UNSIGNED NOT NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_student_route_start (agency_id,student_id,direction,effective_from),
  KEY idx_route_service_period (agency_id,service_id,direction,effective_from,effective_to),
  KEY idx_route_student_period (agency_id,student_id,direction,effective_from,effective_to),
  CONSTRAINT fk_route_assignment_agency FOREIGN KEY (agency_id) REFERENCES agencies(id) ON DELETE RESTRICT,
  CONSTRAINT fk_route_assignment_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT fk_route_assignment_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE RESTRICT,
  CONSTRAINT fk_route_assignment_event FOREIGN KEY (change_event_id) REFERENCES school_service_change_events(id) ON DELETE RESTRICT,
  CONSTRAINT ck_route_assignment_direction CHECK (direction IN ('outbound','inbound')),
  CONSTRAINT ck_route_assignment_dates CHECK (effective_to IS NULL OR effective_to>=effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
