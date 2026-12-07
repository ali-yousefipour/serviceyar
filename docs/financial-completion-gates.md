# Financial completion gates (PR 74)

Baseline: 190a4b13611bd980360d19b4032bfaef03606827. No gate is PASS without executed evidence for the tested SHA.

| ID | Status | Operational path | Acceptance / next action |
|---|---|---|---|
| FIN-01 | PASS (unit, SHA 72625d2; run 47836552127) | MoneyRoundingPolicy; tests/money-rounding-policy.php | Signed allocation, ties, overflow, conservation |
| FIN-02 | Partial | FinancialReconstructionService, payroll reports and workbook | Execute new persisted preview/apply fixture; report/export parity still required; unit checks alone insufficient |
| FIN-03 | Open | StudentDistanceChange | Historical inactive assignment API preview/apply on MySQL |
| FIN-04 | Open | EffectiveDatedFinancialTimeline | Preserve later independent changes and document gaps |
| FIN-05 | Open | PayrollDocuments | Post historical adjustment without modifying finalized source |
| FIN-06 | Open | Contracts, invoices, student balance | Atomic appendix, debt, payroll, audit and idempotency |
| FIN-07 | Open | Operations UI | Browser-to-database wizard and bulk dry run |
| FIN-08 | Open | CI | Independent expected values, MySQL/API/E2E/security regression |
| FIN-09 | Open | PR 74 / deploy | Merge only after all financial gates; verify deployed SHA |

Baseline CI evidence: https://github.com/ali-yousefipour/serviceyar/actions/runs/47835208076 (general CI, not proof of FIN-02). Historical writer currently blocks closed assignments; do not remove guards without bounded financial posting.
