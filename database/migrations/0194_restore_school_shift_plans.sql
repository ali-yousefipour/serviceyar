-- Repair installations that recorded the original migration without its table.
CREATE TABLE IF NOT EXISTS school_shift_plans (
 school_id BIGINT UNSIGNED PRIMARY KEY,
 plan_json LONGTEXT NOT NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY (school_id) REFERENCES schools(id)
) ENGINE=InnoDB;
