---
name: serviceyar-api-contracts
description: Change or verify ServiceYar API payloads shared by company, portal and frontend clients.
---

Search backend/public/index.php and all frontend/assets callers for the affected route. Preserve response keys, status codes, nullability, money units and date formats; check company scope and CSRF on mutations. Run node scripts/verify-api-contracts. HTTP behavior tests in tests/api-integration.mjs require a disposable local database and server; static contracts alone do not prove runtime authorization.
