-- Short-lived, single-use payroll remediation authorization receipts.
CREATE TABLE IF NOT EXISTS payroll_remediation_previews (
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 agency_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 evidence_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 expires_at DATETIME NOT NULL,
 consumed_at DATETIME NULL,
 KEY idx_payroll_preview_expiry(expires_at),
 KEY idx_payroll_preview_owner(agency_id,user_id),
 FOREIGN KEY(agency_id) REFERENCES agencies(id),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
