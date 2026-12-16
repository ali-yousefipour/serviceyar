-- Classify future direct driver payments so advances remain visible in payroll.
-- Existing payment rows keep the default salary_payment type; no posted amount is rewritten.
ALTER TABLE driver_payments
 ADD COLUMN payment_type VARCHAR(24) NOT NULL DEFAULT 'salary_payment' AFTER amount,
 ADD KEY idx_driver_payments_agency_driver_type_date (agency_id,driver_id,payment_type,payment_date);

-- Snapshot the advance amount into each newly created or rebuilt payroll draft.
ALTER TABLE payroll_document_lines
 ADD COLUMN advance_paid DECIMAL(18,2) NOT NULL DEFAULT 0 AFTER paid;
