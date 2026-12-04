---
name: serviceyar-mysql-transactions
description: Review ServiceYar transaction boundaries, locks, idempotency, indexes and migration safety.
---

Inspect backend/src/Database/Connection.php and the transaction caller before changing SQL. Keep posting and audit writes atomic; rollback exceptions, lock competing financial writers in stable order, enforce idempotency with database constraints. Run node scripts/check-migrations and node scripts/audit-sql. Read references/database-safety.md before query plans or migration verification.
