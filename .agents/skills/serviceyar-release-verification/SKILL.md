---
name: serviceyar-release-verification
description: Verify ServiceYar CI, migration readiness and release safety before merging.
---

Read docs/DEVELOPMENT-TOOLS.md. Review git diff --check and changed paths; run focused checks before general CI. Inspect branch protection, required reviews and every workflow for the exact head SHA. Merge only with successful required CI and policy satisfied. The main deploy workflow triggers on backend/frontend/database/tests paths: do not introduce runtime changes during tooling setup. Do not deploy or run operational migrations as part of this skill.
