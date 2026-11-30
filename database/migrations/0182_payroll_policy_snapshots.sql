-- Immutable financial-provenance fields for newly created payroll lines.
-- Historical approved documents retain NULL fields (never backfilled or recalculated).
-- Safe for MySQL 8 / MariaDB and repeated phpMyAdmin imports.
SET @sy_exists_net_earned = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payroll_document_lines' AND COLUMN_NAME='net_earned');
SET @sy_sql_net_earned = IF(@sy_exists_net_earned=0, 'ALTER TABLE payroll_document_lines ADD COLUMN net_earned DECIMAL(18,2) NULL', 'SELECT 1');
PREPARE sy_stmt FROM @sy_sql_net_earned;
EXECUTE sy_stmt;
DEALLOCATE PREPARE sy_stmt;
SET @sy_exists_deductible_gross = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payroll_document_lines' AND COLUMN_NAME='deductible_gross');
SET @sy_sql_deductible_gross = IF(@sy_exists_deductible_gross=0, 'ALTER TABLE payroll_document_lines ADD COLUMN deductible_gross DECIMAL(18,2) NULL', 'SELECT 1');
PREPARE sy_stmt FROM @sy_sql_deductible_gross;
EXECUTE sy_stmt;
DEALLOCATE PREPARE sy_stmt;
SET @sy_exists_exempt_gross = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payroll_document_lines' AND COLUMN_NAME='exempt_gross');
SET @sy_sql_exempt_gross = IF(@sy_exists_exempt_gross=0, 'ALTER TABLE payroll_document_lines ADD COLUMN exempt_gross DECIMAL(18,2) NULL', 'SELECT 1');
PREPARE sy_stmt FROM @sy_sql_exempt_gross;
EXECUTE sy_stmt;
DEALLOCATE PREPARE sy_stmt;
SET @sy_exists_policy_version = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payroll_document_lines' AND COLUMN_NAME='policy_version');
SET @sy_sql_policy_version = IF(@sy_exists_policy_version=0, 'ALTER TABLE payroll_document_lines ADD COLUMN policy_version VARCHAR(80) NULL', 'SELECT 1');
PREPARE sy_stmt FROM @sy_sql_policy_version;
EXECUTE sy_stmt;
DEALLOCATE PREPARE sy_stmt;
