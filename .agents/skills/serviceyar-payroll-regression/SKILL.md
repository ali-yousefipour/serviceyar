---
name: serviceyar-payroll-regression
description: Verify payroll, driver handovers, vehicle rates and financial Excel regressions.
---

Read references/scenarios.md for test selection. Use isolated deterministic fixtures and the existing executable PHP/CJS test framework. Run node scripts/test-financial; require gross = deductions + net and stable posted snapshots. Database tests belong only in the disposable CI database, never an operational database.
