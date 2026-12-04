---
name: serviceyar-codebase-navigation
description: Locate ServiceYar modules, functions and API callers before a focused change.
---

Use rg --files to find the module, then rg -n for symbols and callers. Read bounded line ranges and git diff first. Backend entrypoint: backend/public/index.php; domain: backend/src/Domain; clients: frontend/assets. Avoid full OperationsService.php or PayrollDocuments.php reads. Keep a short evidence note with commit, paths, commands and unresolved questions; invalidate only when relevant code changes.
