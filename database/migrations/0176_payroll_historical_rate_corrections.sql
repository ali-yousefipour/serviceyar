-- Append-only corrections to driver-pay rate history; never alter the original signed rate.
CREATE TABLE IF NOT EXISTS payroll_historical_rate_corrections (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 rate_period_id BIGINT UNSIGNED NOT NULL,
 driver_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 original_effective_date DATE NOT NULL,
 original_old_monthly_irr BIGINT NOT NULL,
 original_new_monthly_irr BIGINT NOT NULL,
 previous_old_monthly_irr BIGINT NOT NULL,
 previous_new_monthly_irr BIGINT NOT NULL,
 corrected_old_monthly_irr BIGINT UNSIGNED NOT NULL,
 corrected_new_monthly_irr BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(500) NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_payroll_rate_correction (agency_id,rate_period_id,id),
 FOREIGN KEY(agency_id) REFERENCES agencies(id),
 FOREIGN KEY(rate_period_id) REFERENCES vehicle_class_rate_periods(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
