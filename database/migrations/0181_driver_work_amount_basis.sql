-- Classify the financial meaning of manually recorded work without guessing legacy amounts.
-- MySQL/MariaDB-compatible guarded DDL; safe to import once or repeat.
SET @sy_work_basis_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='driver_work' AND COLUMN_NAME='amount_basis');
SET @sy_work_basis_ddl = IF(@sy_work_basis_exists=0, 'ALTER TABLE driver_work ADD COLUMN amount_basis VARCHAR(32) NOT NULL DEFAULT ''legacy_unknown'' AFTER amount', 'SELECT 1');
PREPARE sy_work_basis_stmt FROM @sy_work_basis_ddl;
EXECUTE sy_work_basis_stmt;
DEALLOCATE PREPARE sy_work_basis_stmt;
