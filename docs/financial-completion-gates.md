# Financial completion gates (PR 74)

Baseline: 190a4b13611bd980360d19b4032bfaef03606827. No gate is PASS without executed evidence for the tested SHA.

| ID | Status | Operational path | Acceptance / next action |
|---|---|---|---|
| FIN-01 | PASS (unit, SHA 72625d2; run 47836552127) | MoneyRoundingPolicy; tests/money-rounding-policy.php | Signed allocation, ties, overflow, conservation |
| FIN-02 | Partial | FinancialReconstructionService, payroll reports and workbook | Execute new persisted preview/apply fixture; report/export parity still required; unit checks alone insufficient |
| FIN-03 | Partial (bounded API PASS) | StudentDistanceChange | Closed inactive source, documented historical rates, real HTTP/MySQL preview/apply pass; documentary archive recovery PASS; automatic capture from future assignments, legacy source discovery and compound event replay still required |
| FIN-04 | Partial | EffectiveDatedFinancialTimeline | Assignment partition detects overlaps and gaps; transfer captures observed source/target basis; historical rate resolution and later event replay still required |
| FIN-05 | Partial (taxi and approved agency policy PASS) | PayrollDocuments | Separate signed finalized taxi entitlement, original document preserved and XLSX parity; approved agency deduction vector verified; undocumented legacy/authorized aggregate gross remains open; positive cash allocation HTTP PASS |
| FIN-06 | Partial | Contracts, invoices, student balance | Bounded historical distance atomic appendix, signed debt/invoice and verified taxi payroll delta; broader adjustment/ledger and report parity pending |
| FIN-07 | Partial (historical distance browser PASS) | Operations UI | Persian calendar, archive, preview, confirm, history and XLSX exercised in Chromium; broader bulk/multi-event flows pending |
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

## Documentary rate archive and historical agency deduction policy

- SHA 1e89945f62537adec2d962ce788fc7ac998431cf, CI 47889407797 job 146875222270: migrations 0197 and 0198 applied in disposable MariaDB, second migration run skipped existing changes; 631 transport checks and 262 HTTP checks passed. Both dedicated taxi and agency historical distance scenarios passed, including exact XLSX readback. Agency delta +1,000,000 gross, +188,000 deductions, +812,000 net under the stored approval-time vector despite current settings totaling 4%. The original approved line is unchanged.
- Archive registration requires explicit attestation and independently documented rate pairs; preview/apply automatically resolve them without client-supplied amounts, validate full interval and identity, and retain the evidence digest. Archive creation does not itself post financial changes. No legacy rates have been inferred from current tables. Real production tariff import, multi-event replay, browser acceptance and settlement remain open.

## Browser acceptance and separate cash reconciliation

- SHA 44f07ddf2ceeb10a7d536f727662946de6ccbc1e, run 47890706807 job 146879854821: real Chromium with company manager login and isolated MariaDB passed the Persian/Jalali distance wizard, documentary archive, preview, approval, application, history and XLSX readback. The runner was pinned to Ubuntu 24.04 for supported Chromium.
- SHA ae284750f497d40feac5e32e9e9eb3b35cfc835b, run 47891861334 job 146883953271: migration 0199 applied and rerun skipped; both historical scenarios passed two cash allocations to existing approved accounting journals; dedicated cash excluded from ordinary payroll, original approved salary retained and workbook balances verified. Negative recovery and broader authorized-gross reconciliation remain unverified. No deployment or production cash movement.

## Batch and November audit

- 32956b1: CI 47898955342, job 146909001516 completed HTTP and database integration including one ready historical correction in a group, blocked/stale group rejection, retry, workbook and browser; migration 0200 applied and rerun skipped. Multi-member rounding, multi-rate replay and newer read paths require new executed evidence.
- The November period is 2026-10-23 through 2026-11-21 inclusive. A production audit must use the exact company/document IDs and an independent driver-ID reference, not prior aggregate figures or mutable rate tables.
- Read-only CLI: `php backend/bin/audit-payroll-period.php --agency=1 --document=9 --from=2026-10-23 --to=2026-11-21 --reference=/secure/aban-reference.csv` (IDs shown are examples; verify actual IDs first).
- CSV header: `driver_id,gross_irr,supervision_irr,coordination_irr,overhead_irr,insurance_irr,deductions_irr,net_irr`. Whole IRR, unique driver IDs, independently approved reference. Original posted document only; adjustments and cash settlement are separate. Exit 0 exact match, 2 discrepancies, 1 blocked/invalid. No production audit or release is asserted.

## Executed deployment and structural readiness (2026-12-08)

- PR 74 merged as 4dc013129b975c51512ae1f7a54089833f2edff9; all four PR workflows passed at 842ca55d. Run 47906001366 completed all release gates, 36 verified hosting changes, API/database readiness and private-path protection. Multi-rate and two-member atomic batch fixtures passed, as did browser settlement and XLSX readback.
- PR 75 merged as b8ac28c86456e46dcc39b0a55dffa08de565b5c7. Run 47990590880 completed all gates and four verified hosting changes. Production reported historical financial schema ready=true, enabled=false, ready=false. The operator reported manual migration import; history-table entries and exact legacy data remain unverified. TLS validation was skipped by the existing deployment verifier.
- The next release introduces a single structural readiness guard for privileged financial previews and writes. The production default is on only when the host has not explicitly specified a flag; explicit false or invalid configuration remains off. No historical records are rewritten or automatic adjustments triggered. A true readiness response cannot substitute for a documentary payroll audit or prove unsupported historical scenarios.
