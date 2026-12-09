# Driver and fleet reporting

Open Reports → Driver and fleet reports. Driver/vehicle directories also link directly to their comprehensive dossiers; previews, selected columns, Excel/CSV and print/PDF use the existing report engine. Filters are report-specific; company scope is the authorized selected agency.

## Capacity and performance

- Capacity is a current-plan projection for today or a future date, not a reconstruction of historical shift plans or historic nominal seats. Active non-cancelled services use dated pupil assignment evidence, current vehicle ownership and dated temporary substitutions. Use the existing school shift plan (day pattern, holidays, week anchor, half-open time interval). Concurrent loads are calculated by sweeping start/end boundaries; adjacent intervals do not overlap. Uncertain membership or missing/ambiguous shift plans suppress a claim of free capacity; the documented peak is then only a lower bound. Multiple students using different shifts never imply simultaneous load. The driver view repeats shared vehicle capacity, which must not be summed across drivers. Scope filters select relevant assets, not a subset of peak occupancy.
- Driver assignment distinguishes service ownership and documented temporary replacements from unassigned drivers. Inactive vehicles are shown separately; the source does not distinguish mechanical out-of-service from other reasons for deactivation. Age is a Jalali model-year difference, not a statutory scrappage threshold.
- Historical handovers, partial transfers, temporary replacements and vehicle identity periods use stored effective dates. Missing legacy evidence remains unknown. Duration of temporary replacement is per documented pupil interval, not verified attendance or additive driver days.
- Ratings are active recorded scores within 0–5; zero samples means unknown. Parent reports without a documentary driver link are not scored as satisfaction or incidents.

## Documents

Migration **0203_vehicle_document_evidence.sql** creates only an independent append-only evidence table. It does not backfill insurance, inspection, or alter existing data. The existing deployment process distributes migrations but does not apply production SQL. Import 0203 through the approved database administration process before using the vehicle-document registration form. Older schemas keep an explicit missing/unverified read-only report rather than inferring expiry from insurance numbers.

Vehicle document registration requires a tenant-scoped driver-management role, CSRF, explicit confirmation, reference, effective date and expiry where applicable; identical retries are idempotent and older evidence is retained. As-of report selects the latest effective record known now; expiry and revocation are independent of current vehicle status. Documents warn within 30 days. Driver document expiry uses currently recorded driver document status and supplied as-of date; specifying a document type also lists drivers with that type missing.

## Finance

The work summary groups recorded rows by Persian day/month/year, status and original amount basis. School filtering uses the current linked service school, not reconstructed historical school ownership. No mixed-basis salary total is produced.

The approved payroll comparison uses original document-line exact decimal amounts and deduction snapshots. Group by Jalali month of period end, flag cross-month or overlapping documents, and suppress affected totals. Missing deduction values are null. Original gross, component deductions, calculated net, approved salary, cash at the time of the document and independently posted adjustments stay distinct. Approved payroll snapshots, adjustment settlement and documented balance reports remain existing shared projections; settlement proof uses the same scoped cash/journal checks as FM-07. The existing operational payroll calculation page is linked for estimates; the report center does not implement a separate estimate calculator. Current cash, adjustments and approved snapshot amounts are not interchangeable. Dossiers link tariff history and recorded effects; a receivable adjustment or nominal tariff is not realized income.

All report queries are read-only, scoped, sortable and exportable. Dossiers require an explicit driver or vehicle identity. Financial sections require finance.view in addition to drivers.view and reports.view. Source amounts in dossier rows are deliberately not summed. Use FM-01/08/11 for detailed historical financial evidence.

## Validation

Test fixtures are disposable; regression cases cover disjoint versus overlapping shifts, temporary substitution, missing shift anchors, expiry and renewal, idempotency, role and agency isolation, monthly work bases, approved payroll and overlapping periods, partial settlement, exact amounts, historical identity, and dossier export. Production historical data quality is not certified by test fixture success.
