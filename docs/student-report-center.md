# Student reporting center

Open Reports → Students and contracts, or select the comprehensive dossier from a student row. Reports use the common preview, selected-column, exact Excel/CSV and print/PDF paths; filters and export versions are validated on the server.

- Existing students report: current directory and assignment, shift, driver, service, distance, school, year, contract and invoice validity. Company scope is the authorized selected agency.
- Effective roster: one row per student on a selected service date. Inclusive assignment intervals, identity snapshots, dated handovers and temporary replacements are used; a missing or overlapping identity is not silently replaced by the current driver. Historical school requires a matching dated school transfer. Missing evidence is UNVERIFIED.
- Service events and monthly movement: recorded registration dates, effective service changes, cancellations/terminations, suspension, return and transfer. Monthly categories count distinct people independently in Jalali months. These are recorded events, not reconstructed historical enrollment counts.
- Data quality: missing identity, school, documented assignment start and candidate duplicate national codes, without exposing those codes by default.
- Year comparison: current directory year versus documentary year links to contracts and invoices, distinct students per year. An issued document is evidence of a year association, not proof of enrollment or a currently valid commitment.
- Contract status: present contract state, validity dates, linked invoice, recorded amendment count; use existing FM-08/FM-09 to check amendments. Cancelled or unlinked documents cannot be represented as valid commitments.
- Distance history: before/after recorded distance and independent posted debt/payroll effects. A missing ledger entry is null, not an inferred zero; use FM-01/FM-02/FM-10/FM-11 for full financial proof.
- Use existing FM-12 for interval overlap/gap review. Do not duplicate its financial-audit projection.
- Dossier: identity, service/driver history, contract, financial transactions, discounts, corrections, current documented balance and user activity. Section filters apply equally to preview and export. The student balance uses the existing StudentBalance ledger; cancelled invoice charges are excluded but actual receipts remain cash. Check contract/invoice validity separately. Amounts in independent source rows are not additive.

Dossier requires reports.view and students.view; finance sections require finance.view, sensitive identity columns require students.manage and are opt-in. The directory uses the same sensitive-field restriction. No report writes operational or accounting records. No schema migration is required beyond the existing historical and finance migrations.

Historical omissions and mutable current contract status cannot establish a full historical enrollment or legally valid commitment at an arbitrary past date. Review unverified evidence through the existing operational correction workflows.
