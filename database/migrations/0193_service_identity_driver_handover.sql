-- Every approved service-driver handover carries per-student driver and vehicle
-- provenance.  Existing identity rows remain intact; no historical backfill is
-- inferred from today's driver or car.
ALTER TABLE school_service_identity_periods
  ADD COLUMN driver_change_id BIGINT UNSIGNED NULL,
  ADD KEY idx_service_identity_driver_change (agency_id,driver_change_id),
  ADD CONSTRAINT fk_service_identity_driver_change
    FOREIGN KEY (driver_change_id) REFERENCES driver_changes(id) ON DELETE RESTRICT;
