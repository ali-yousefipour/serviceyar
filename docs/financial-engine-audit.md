# Financial engine audit centre (FM-01–FM-15)

Open Reports → مرکز ممیزی موتور مالی. The catalog is scoped to the current agency and requires finance/reports viewing permissions. All audit queries and drill-downs are read-only; existing preview/confirmation/audit workflows remain the only correction paths. No new migration or environment flag is required. Existing financial history tables must be present.

| Report | Documentary coverage |
| --- | --- |
| FM-01 | Separate finalized payroll and parent receivable effects; contract/invoice and contract-snapshot school filters; seven grouping dimensions and signed per-run subtotals |
| FM-02 | Stored reconstruction segments, dates, rate, distance, class, exact fractions |
| FM-03 | Issued payroll member snapshots, recorded days and available rate/deduction evidence |
| FM-04 | Stored gross/member/net/salary/deduction conservation, plus document drill-down to the existing payroll engine |
| FM-05 | Pending runs, events requiring review, pending service adjustments |
| FM-06 | Missing payroll policy/snapshot evidence |
| FM-07 | Finalized adjustments, documented settlements and residual amounts |
| FM-08 | Contract amendment and recorded debt delta; missing amendment flagged |
| FM-09 | Linked invoice adjustment vs debt delta |
| FM-10 | Stored exact before/after rounding and whole-run allocation drill-down |
| FM-11 | Nominal transitions, multi-segment archived rates, separate posted receivable and finalized payroll effects |
| FM-12 | Overlapping recorded assignments and gaps requiring review |
| FM-13 | Recorded reconstruction audit events |
| FM-14 | Explicit contract/invoice/debt/payment/payroll/journal links; cash-to-journal amount, date, uniqueness, line conservation and tenant checks |
| FM-15 | Fifteen independent documentary check families, severity-preserving counts including the exact rounding policy; whole-run allocation proof remains in FM-10 |

ERROR means a demonstrated conservation/structural failure. UNVERIFIED means evidence is absent or incompatible; do not infer zero. REVIEW means the finding requires a person to establish the correct scope/basis. MATCHED means internal consistency, not independent historical verification. ALLOWED_ROUNDING is based on the stored fractions and the existing MoneyRoundingPolicy, not a numeric tolerance. RECORDED denotes a stored source record. No unrelated versions or nominal rates are summed.

The FM-04 drill-down GET /api/v1/reports/financial-audit/payroll/{id} invokes the existing payroll calculation or document-bound authorization, preserving stored service-day overrides. Candidate differences do not establish liabilities and may reflect a changed policy or finalized adjustment. A missing snapshot, blocked engine or non-exact amount yields UNVERIFIED. Exports (xlsx/csv/html) require the same summaryVersion and refuse stale results. FM-10 GET /api/v1/reports/financial-audit/runs/{id} checks the complete stored plan using Fraction and MoneyRoundingPolicy, retaining original allocation order. Up to 20,000 segment rows; browser preview shows 200. No current tariff is substituted for historical proof.

## Operational audit of Aban 1405

Select the correct agency and the actual payroll document for 2026-10-23 through 2026-11-21 (inclusive). Use FM-03, FM-04 and FM-06 with its ID, then compare the document to the engine. Examine FM-01/07 for separate finalized adjustments and settlements, and FM-02/10/12 for segment evidence. Never import or enforce a previous reference total without validating the underlying documents and dates. For an independently validated reference CSV, the existing CLI backend/bin/audit-payroll-period.php requires explicit agency, document, date bounds and reference path. It starts a read-only transaction and emits every driver with posted/reference values and exact deltas; missing identities yield UNVERIFIED and null differences, not fabricated zeros. Live agency data is not accessible to CI; the test database is disposable, and no production payroll comparison is implied by passing tests.

## Limits

Historical records cannot be reconstructed if their original evidence was not persisted. Current names are identifiers, not historical school ownership. FM-01 uses schoolName exactly as recorded in the linked contract snapshot, not today's school, and distinguishes reconstructed contracts. School membership on the service date is not implied. FM-01 scoped totals and groupDimension require runId and remain separate by effect type; groupDimension supports student, driver, service, school (recorded name, not a proven school ID), contract, invoice and payroll. Unverified or erroneous effects suppress the corresponding subtotal; ambiguous multiple contracts for the same student/run cannot multiply the underlying debt. Parent before/after absolute amounts are not inferred from nominal rates. FM-11 distinguishes monthly rates from posted receivables and salary adjustments; receivables are not realized income. FM-14 only checks explicit recorded links and is not a full accounting ledger certification; balanced journals do not prove income classification or all cash is linked. FM-15 counts overlap across independent checks and must not be summed as unique incidents. FM-06 focuses on payroll snapshot coverage. FM-15 covers selected independent checks; zero findings does not prove complete coverage. Individual member tariff snapshots may not be independent evidence of historic rates. A run proof verifies exact allocation of recorded inputs, not tariff correctness. The single-segment parent amount is not independently rounded in run proof where a stored parent fraction is absent. Cases that cannot be established remain unverified and require the existing correction workflow.
