# Payroll remediation implementation checklist

## Release scope

- [x] Single and simultaneous group start-date simulation through the payroll engine; ten-minute single-use receipts, transaction and stale/replay checks (PRs 14, 15, 17, 18).
- [x] Vehicle/driver/class correction through authorized editors with existing class-change and dependency approvals (PR 16).
- [x] Duplicate assignments and invalid driver corrections through existing member/driver/service forms; full authoritative report refresh (PR 19, merge `237b4ac28464d3853f73fc0461ea733e50eb2cd6`).
- [x] Invalid historical driver-rate correction using append-only, source-bound overlays; original signed rates retained (PR 20, merge `9af3ebfd65fc3a380b71f5d8b7fa638462e0bbb2`).
- [x] Historical allocation with documented, non-overlapping full-period segments, tenant-scoped driver IDs, gross rates and driver-specific discounts; no double proration (PR 21, merge `a34788706a39dd0081113f86769914c94b735440`).
- [x] Independent driver-basis restoration using canonical tariff quote or documented agreed rate; parent tuition and issued documents preserved (PR 22, merge `0e4fb562116af772d7edad399ecca3029b810cab`).
- [x] Existing conflict search, Excel export and financial dependency safeguards retained.
- [x] CI checks passed for PRs 19–22: PHP lint, runtime contracts, MariaDB integration, MySQL audit, effective-date regression.
- [x] PR 25 mixed queue release deployed at build 0d9f4950a337; public assets, API/database and remediation schema readiness verified in deployment run 46159910592.
- [x] Independent per-driver before/after estimates for mixed batches; unresolved historical ownership blocks every affected driver, not only the current driver.
- [ ] Authenticated production-browser smoke test with operator access; do not insert synthetic financial fixtures in production.

## Migrations and deployment

Prerequisites: 0168, 0172, 0174 and 0175. New additive migrations: 0176 and 0177. FTP publishes SQL but does not execute it. Use the host migration CLI or import SQL in phpMyAdmin after backup. The aggregate feature flag at GET /api/v1/health/ready indicates whether required tables exist; it does not expose tenant records. The deploy verifier checks the actual homepage build, wizard assets, API/database connectivity and schema readiness.

## Limits

- Historical allocation is documentary and period-scoped, never inferred from approval timestamps. Rate overlays affect driver-pay estimates only.
- Official tariff corrections require available canonical tariff data; missing inputs must be repaired in the specialized workflow, not guessed.
- Mixed atomic queue supports documented actual-start, independent basis, historical rate and historical driver allocation corrections across different students and services in one period, up to 20 items. A savepoint rehearsal uses original specialized handlers, with rollback and a single reviewed receipt. Vehicle, driver and duplicate membership edits retain specialized approval workflows and are not queued. Rehearsal may leave gaps in auto-increment sequences but no committed financial or audit records. A newly exposed conflict for the same student requires a new review.
- CI success is not proof of authenticated production behavior.
