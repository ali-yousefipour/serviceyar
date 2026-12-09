-- Exact documented allocation components; legacy full-line allocations are unchanged.
CREATE TABLE IF NOT EXISTS report_line_allocation_parts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  version_id BIGINT UNSIGNED NOT NULL,
  dimension_id BIGINT UNSIGNED NOT NULL,
  dimension_label VARCHAR(255) NOT NULL,
  debit DECIMAL(18,2) NOT NULL,
  credit DECIMAL(18,2) NOT NULL,
  UNIQUE KEY uq_report_allocation_part(version_id,dimension_id),
  CONSTRAINT fk_report_allocation_part_version FOREIGN KEY(version_id) REFERENCES report_line_allocation_versions(id) ON DELETE RESTRICT,
  CHECK (debit >= 0 AND credit >= 0 AND (debit > 0 OR credit > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
