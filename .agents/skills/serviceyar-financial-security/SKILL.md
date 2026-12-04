---
name: serviceyar-financial-security
description: Audit financial authorization, tenant isolation, validation and audit trails.
---

Trace session-derived agency scope through Auth/Authorization.php, OperationsService and report/export queries. Never trust a client agencyId as authorization. Check object ownership on reads, writes and exports, CSRF, amount/date validation and audit actor/reason records. Run tenant-identifier-contract, api-route-guard-contract and portal-access-contract tests through node scripts/verify-api-contracts. Do not copy real financial records or secrets into fixtures or logs.
