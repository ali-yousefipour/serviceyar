-- Explicit parent opt-in pickup coordinates and one live tracking session per service.
-- Historical movement is not retained here; the existing service_locations table
-- remains the current company monitoring source and its existing retention policy.
CREATE TABLE IF NOT EXISTS mobile_parent_pickup_locations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 parent_user_id BIGINT UNSIGNED NOT NULL,
 latitude DECIMAL(10,7) NOT NULL,
 longitude DECIMAL(10,7) NOT NULL,
 consented_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_mobile_pickup_parent_student(parent_user_id,student_id),
 INDEX ix_mobile_pickup_scope(agency_id,student_id,revoked_at),
 CONSTRAINT fk_mobile_pickup_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE CASCADE,
 CONSTRAINT fk_mobile_pickup_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE,
 CONSTRAINT fk_mobile_pickup_user FOREIGN KEY(parent_user_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT ck_mobile_pickup_latitude CHECK(latitude BETWEEN -90 AND 90),
 CONSTRAINT ck_mobile_pickup_longitude CHECK(longitude BETWEEN -180 AND 180)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mobile_tracking_sessions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 started_by_user_id BIGINT UNSIGNED NOT NULL,
 started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 ended_at DATETIME NULL,
 active_service_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN ended_at IS NULL THEN service_id ELSE NULL END) STORED,
 active_driver_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN ended_at IS NULL THEN driver_id ELSE NULL END) STORED,
 UNIQUE KEY uq_mobile_live_service(agency_id,active_service_id),
 UNIQUE KEY uq_mobile_live_driver(agency_id,active_driver_id),
 INDEX ix_mobile_driver_live(agency_id,driver_id,ended_at,started_at),
 CONSTRAINT fk_mobile_tracking_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE CASCADE,
 -- Keep service and driver history while active-session keys use generated columns.
 CONSTRAINT fk_mobile_tracking_service FOREIGN KEY(service_id) REFERENCES services(id) ON DELETE RESTRICT,
 CONSTRAINT fk_mobile_tracking_driver FOREIGN KEY(driver_id) REFERENCES drivers(id) ON DELETE RESTRICT,
 CONSTRAINT fk_mobile_tracking_user FOREIGN KEY(started_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mobile_parent_devices (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 parent_user_id BIGINT UNSIGNED NOT NULL,
 fcm_token VARCHAR(512) NOT NULL,
 registered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 revoked_at DATETIME NULL,
 UNIQUE KEY uq_mobile_fcm_token(fcm_token),
 INDEX ix_mobile_parent_device(agency_id,student_id,parent_user_id,revoked_at),
 CONSTRAINT fk_mobile_device_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE CASCADE,
 CONSTRAINT fk_mobile_device_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE,
 CONSTRAINT fk_mobile_device_user FOREIGN KEY(parent_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mobile_nearby_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 tracking_session_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 parent_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_mobile_nearby_event(tracking_session_id,student_id,parent_user_id),
 INDEX ix_mobile_nearby_agency(agency_id,created_at),
 CONSTRAINT fk_mobile_nearby_agency FOREIGN KEY(agency_id) REFERENCES agencies(id) ON DELETE CASCADE,
 CONSTRAINT fk_mobile_nearby_session FOREIGN KEY(tracking_session_id) REFERENCES mobile_tracking_sessions(id) ON DELETE CASCADE,
 CONSTRAINT fk_mobile_nearby_service FOREIGN KEY(service_id) REFERENCES services(id) ON DELETE CASCADE,
 CONSTRAINT fk_mobile_nearby_student FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE,
 CONSTRAINT fk_mobile_nearby_user FOREIGN KEY(parent_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mobile_push_queue (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 nearby_event_id BIGINT UNSIGNED NOT NULL,
 fcm_token VARCHAR(512) NOT NULL,
 distance_meters SMALLINT UNSIGNED NOT NULL,
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 status ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
 next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 processing_at DATETIME NULL,
 sent_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_mobile_push_event_token(nearby_event_id,fcm_token),
 INDEX ix_mobile_push_worker(status,next_attempt_at,id),
 CONSTRAINT fk_mobile_push_event FOREIGN KEY(nearby_event_id) REFERENCES mobile_nearby_events(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
