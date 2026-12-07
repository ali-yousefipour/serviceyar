# Financial completion gates (PR 74)

Baseline: 190a4b13611bd980360d19b4032bfaef03606827. No gate is PASS without executed evidence for the tested SHA.

| ID | Status | Operational path | Acceptance / next action |
|---|---|---|---|
| FIN-01 | PASS (unit, SHA 72625d2; run 47836552127) | MoneyRoundingPolicy; tests/money-rounding-policy.php | Signed allocation, ties, overflow, conservation |
| FIN-02 | Partial | FinancialReconstructionService, payroll reports and workbook | Execute new persisted preview/apply fixture; report/export parity still required; unit checks alone insufficient |
| FIN-03 | Partial (bounded API PASS) | StudentDistanceChange | Closed inactive source, documented historical rates, real HTTP/MySQL preview/apply pass; automatic tariff evidence and compound event replay still required |
| FIN-04 | Partial | EffectiveDatedFinancialTimeline | Assignment partition detects overlaps and gaps; transfer captures observed source/target basis; historical rate resolution and later event replay still required |
| FIN-05 | Partial (taxi snapshot PASS) | PayrollDocuments | Separate signed finalized taxi entitlement, original document preserved and XLSX parity; historical non-taxi policy and settlement/payment workflow still open |
| FIN-06 | Partial | Contracts, invoices, student balance | Bounded historical distance atomic appendix, signed debt/invoice and verified taxi payroll delta; broader adjustment/ledger and report parity pending |
| FIN-07 | Open | Operations UI | Browser-to-database wizard and bulk dry run |
| FIN-08 | Open | CI | Independent expected values, MySQL/API/E2E/security regression |
| FIN-09 | Open | PR 74 / deploy | Merge only after all financial gates; verify deployed SHA |

Baseline CI evidence: https://github.com/ali-yousefipour/serviceyar/actions/runs/47835208076 (general CI, not proof of FIN-02). Historical writer currently blocks closed assignments; do not remove guards without bounded financial posting.

## Assignment evidence and activation regression

- SHA 71a1b2de336724380367934ae62c673e15c671f5: full assignment partition, overlap/gap detection, tenant-scoped retry serialization, and due-rate membership guard. CI 47841189978 (PHP/JS checks, migration/transport integration and HTTP contracts) and 47841189961 completed successfully. This is not an inactive-assignment apply acceptance result.
- Transfer records now retain observed source/destination rates and identifiers in the event impact. Observed cache values are explicitly not documentary proof of rates on past days. No historical rate writer or final payroll adjustment is claimed by this change.

## Bounded historical distance implementation (staged)

- Historical correction of a single closed assignment now accepts operator-confirmed historical rate evidence, uses dated source driver/vehicle identity, and posts one bounded reconstruction debt/invoice/contract amendment plus signed rate evidence. Current destination rates are not changed. The existing financial reconstruction flag remains required.
- Unsupported compound cases (later same-service rates, repeated membership, discount or temporary driver overlap, different current deduction source) remain blocked rather than silently repriced. A reference entered by an authorized operator is an assertion, not independent verification of an external document. Finalized payroll adjustment, automatic historic tariff retrieval, full event replay, report/export parity and real browser acceptance remain open. No FIN gate is promoted solely by this change.

## Executed HTTP acceptance

- SHA 62d9ec9988014bfc206c13321272b55f25269194, CI 47854439906 / job 146751488309: 631 transport checks, 262 HTTP contract checks, dedicated historical-distance HTTP preview/apply and disposable-database verification passed. Scenario uses synthetic operator-supplied rate evidence, a closed inactive source, and independent destination driver. It does not prove automatic retrieval of production rate evidence.
- Migration 0196 and finalized-payroll delta support add a separate append-only entitlement ledger; verified taxi driver-share snapshots can be adjusted without another deduction. Non-taxi historical deduction-policy proof and legacy documents lacking member evidence remain fail-closed. Standard workbook and document UI disclose separate adjustments. These newer changes require their own executed CI evidence.

- SHA 2b182ffb130d2e88ede7941281c5ea83f22ad543, CI 47855500874 job 146755231913: approved payroll original retained; 3,000,000 to 4,000,000 IRR taxi driver share, +1,000,000 adjustment with zero repeated deductions; XLSX numeric cells reopened and verified. Migration 0196 reviewed against executed disposable MariaDB evidence. No production migration or deployment performed.
