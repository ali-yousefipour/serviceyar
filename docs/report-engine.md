# Report infrastructure

The shared report endpoints are tenant-scoped GET routes under /api/v1/reports:
- catalog: available reports, allowed columns and filters.
- preview: resource, columns, report-specific filters, sortBy, sortDir, page and limit (1–200).
- download: identical report parameters plus format=xlsx|csv|html; summaryVersion from preview rejects any change to ordered row identity, projected values, count or aggregate.

The registry is the allowlist for SQL expressions, selectable fields, sorting, filters and module permissions. ReportEngine reuses directory predicates and existing StudentBalance financial expressions. Student financial fields also require finance.view. No new database tables or environment flags are required.

Counts and monetary totals are computed in SQL using DECIMAL and returned as decimal strings. Gross/share amounts with different accounting bases are not summed as one amount. The version check hashes the ordered result with SHA-256, including a stable internal row identity and all selected values. Paging and download reject changes with HTTP 409; each preview streams the result once and retains only the requested page. No persistent cross-request snapshot or database migration is required. Each individual preview or download uses a consistent transaction. A download is staged on disk, its row count is checked, and only then is it sent to the client. CSV and XLSX use unbuffered database iteration; XLSX requires ZipArchive. Amounts exceeding Excel's 15-digit precision are preserved as text. Excel's worksheet row limit is explicitly rejected; CSV remains available. CSV text is protected against formula injection. The printable HTML output can be printed or saved as PDF using the browser.

The eleven directory/transaction reports cover schools, students, drivers, vehicles, services, invoices, payments, ledger, driver-payments, driver-work and cheques. Existing directory XLSX, student export modes, ledger export and account statement export use the shared infrastructure while retaining legacy columns and headings. Specialized financial workbooks and imported statement templates retain their existing calculation paths; migrating them requires separate domain-specific verification.

CI: tests/report-engine-db.php seeds a disposable database with 50,000 students and 5,000 drivers and validates exact totals, complete XLSX/CSV output, query count, bounded memory, tenant isolation, field permissions, invalid filters and count mismatch. API and authenticated Chromium tests exercise the real report center. Timing and memory figures are CI observations, not production hosting guarantees.

## Completion follow-up

Service-finance XLSX now streams the existing domain SQL query without introducing a competing financial formula. Imported historical statement aggregation uses SQL DECIMAL, distinguishes driver IDs rather than merging equal names, and avoids duplicate source rows when the current student identity is ambiguous. Legacy imported and debtor workbooks retain their layouts and use exact decimal addition for persisted totals. The report center supports direct client-side PDF generation from the verified HTML for up to 1,000 records, with an explicit full-report browser print alternative beyond that limit. This is not a server-side PDF API. No schema or ENV changes are needed.
