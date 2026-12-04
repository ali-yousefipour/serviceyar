---
name: serviceyar-financial-engine
description: Review or change exact ServiceYar pricing, payroll, deductions or ledger math.
---

Read references/invariants.md before financial work. Trace Fraction, FractionOverflowGuard, GrossResolver, MoneyRoundingPolicy and PayrollEngine; do not replace exact arithmetic with floats or overflow-prone scaled integers. Run node scripts/test-financial. Distinguish current behavior from proposed policy; fixture failures do not authorize a policy change.
