# ServiceYar Codex
- Search with `rg` inside the relevant module, then read bounded ranges and `git diff`. Do not dump Payroll/OperationsService or the repository.
- Load only the relevant skill in `.agents/skills/serviceyar-*`; financial invariants and test scenarios live in linked references.
- Keep minimal diffs. Preserve financial history, exact rial arithmetic, approved deductions, effective dates and tenant scope. Never run operational migrations or rewrite posted data while installing development tools.
- Run focused tests first: `node scripts/test-changed [base]`, `node scripts/test-financial`, `node scripts/verify-api-contracts`; full checks: `node scripts/check-quality`.
- Do not print full query results. Save large redacted SQL reports/plans to `.cache/devtools` and extract essential findings.
- Summarize repeated failures once. Reuse verified evidence keyed by commit and paths; recheck when dependencies change.
- Report token use only from actual telemetry; do not estimate savings.
- Setup and limitations: `docs/DEVELOPMENT-TOOLS.md`. No production DB credentials or MCP write permissions are required.
