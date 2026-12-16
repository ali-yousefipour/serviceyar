'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const read = file => fs.readFileSync(file, 'utf8');

const report = read('backend/src/Domain/SchoolDebtorsReport.php');
const balance = read('backend/src/Domain/StudentBalance.php');
const ledgerYear = read('backend/src/Domain/LedgerAcademicYearAttribution.php');
const workbook = read('backend/src/Reports/SchoolDebtorsWorkbook.php');
const summaryWorkbook = read('backend/src/Reports/SchoolDebtorsSummaryWorkbook.php');
const routes = read('backend/public/index.php');
const domain = read('backend/src/Domain/DomainService.php');
const ui = read('frontend/assets/operations.js');
const css = read('frontend/assets/operations.css');
const guide = read('docs/user-guide/guide.json');

assert.match(report, /Authorization::requireAgencyAccess\(\$uid, \$aid\)/);
assert.match(report, /Authorization::requirePermission\(\$uid, 'finance\.view'\)/);
assert.match(report, /Authorization::requirePermission\(\$uid, 'students\.view'\)/);
assert.match(report, /WHERE id=\? AND agency_id=\? AND is_active=1/,
  'A selected school must be active and belong to the requested agency');
assert.match(report, /'studentCode' => 'student_code'/);
assert.match(report, /students\.national_code AS student_code/);
assert.match(report, /students\.grade/);
assert.match(report, /COUNT\(\*\) AS total_count/);
assert.match(report, /SUM\(total_debt\)/);
assert.match(report, /SUM\(total_paid\)/);
assert.match(report, /SUM\(balance\)/);
assert.match(report, /public static function summaryOptions\(/);
assert.match(report, /public static function summary\(/);
assert.match(report, /students\.monthly_fee/);
assert.match(report, /SUM\(sb\.monthly_amount\)/);
assert.match(report, /SUM\(total_balance\)/);
assert.match(report, /school_rows\.total_balance>0/);
assert.match(report, /JOIN schools sc ON sc\.id=students\.school_id AND sc\.agency_id=students\.agency_id AND sc\.is_active=1/,
  'Summary rows and period options only include active schools in the tenant');
assert.match(report, /ORDER BY '\.self::SUMMARY_SORTS\[\$sortBy\]/);
assert.match(report, /LIMIT :limit OFFSET :offset/);
assert.match(report, /\$where\[\] = 'balances\.balance>0'/);
assert.match(report, /ESCAPE '!'/);
assert.doesNotMatch(report, /\(float\)|floatval\(/,
  'Report totals must remain exact decimal strings');
assert.doesNotMatch(report, /\b(?:INSERT INTO|UPDATE\s+\w+|DELETE FROM)\b/i,
  'The report endpoint must remain read-only');

assert.match(balance, /invoicesForAcademicYearSql/);
assert.match(report, /academicYearKeySql\('adj\.academic_year'\)/);
assert.match(balance, /adj\.status='approved'/);
assert.match(balance, /ev\.status='applied'/);
assert.match(balance, /r\.status='applied'/);
assert.match(balance, /receiptsForAcademicYearSql/);
assert.match(balance, /\$invoiceYear=self::invoiceYearSql\('i'\)/);
assert.match(balance, /AND \$invoiceYear=\$period/);
assert.match(balance, /unallocatedReceiptsSql/);
assert.match(balance, /le\.is_active=1/);
assert.match(balance, /LedgerAcademicYearAttribution::expression\('le'\)/,
  'Direct student ledger entries count only in their explicitly attributed year');
assert.match(balance, /\$ledgerWhere=LedgerAcademicYearAttribution::expression\('le'\)\.' IS NULL'/,
  'Only direct receipts without an assigned year remain in the unallocated report');
assert.match(ledgerYear, /ledger_entry_academic_year_events/);
assert.match(ledgerYear, /Authorization::requirePermission\(\$uid, 'finance\.manage'\)/);
assert.match(ledgerYear, /expectedEntryCount/);
assert.match(ledgerYear, /expectedTotalAmount/);
assert.match(ledgerYear, /expectedSnapshotHash/);
assert.match(ledgerYear, /hash_equals\(\$expectedHash, self::snapshotHash\(\$rows\)\)/,
  'Bulk classification must match the exact receipt ids and amounts reviewed in preview');
assert.match(ledgerYear, /ledgerYearDiffersFrom/);
assert.match(ledgerYear, /ledgerSnapshotHash/);
assert.match(ledgerYear, /ASSIGN_ALL_LEDGER_ENTRIES/);
assert.match(ledgerYear, /expectedReceiptAmount/);
assert.match(ledgerYear, /expectedPaymentAmount/);
assert.match(ledgerYear, /FOR UPDATE/,
  'Bulk classification locks and rechecks the previewed ledger rows');
assert.match(ledgerYear, /created_by/,
  'Academic-year attribution records the actor independently from the posted transaction');
assert.match(domain, /LEDGER_ACADEMIC_YEAR_REQUIRED/,
  'Every new receipt or payment ledger record must include an academic year');

for (const path of [
  '/api/v1/operations/school-debtors/options',
  '/api/v1/operations/school-debtors',
  '/api/v1/operations/school-debtors/summary/options',
  '/api/v1/operations/school-debtors/summary',
  '/api/v1/operations/ledger-academic-year-allocation/preview',
  '/api/v1/operations/ledger-academic-year-allocation/apply',
  '/api/v1/operations/ledger-academic-year-allocation/preview-all',
  '/api/v1/operations/ledger-academic-year-allocation/apply-all',
  '/api/v1/reports/school-debtors.json',
  '/api/v1/reports/school-debtors.xlsx',
  '/api/v1/reports/school-debtors-summary.json',
  '/api/v1/reports/school-debtors-summary.xlsx',
]) assert.ok(routes.includes(path), `Missing route ${path}`);
assert.ok(routes.includes('/api/v1/ledger/(\\\\d+)/academic-year'),
  'Individual ledger academic-year classification has a CSRF-protected route');
assert.match(routes, /school-debtors\.json'[\s\S]{0,180}reports\.view/);
assert.match(routes, /school-debtors\.xlsx'[\s\S]{0,180}SchoolDebtorsWorkbook::download/);
assert.match(routes, /school-debtors-summary\.xlsx'[\s\S]{0,180}SchoolDebtorsSummaryWorkbook::download/);
assert.match(routes, /school-debtors-summary\.json'[\s\S]{0,180}reports\.view/);
assert.match(summaryWorkbook, /rightToLeft\(\)/);
assert.match(summaryWorkbook, /autoFilter\('A4:F'/);
assert.match(summaryWorkbook, /freezePanes\('A5'\)/);
assert.match(summaryWorkbook, /a4Landscape\(false\)/);
assert.match(summaryWorkbook, /'جمع ماهانهٔ مبالغ سرویس \(ریال\)'/);
assert.match(summaryWorkbook, /'مبلغ باقیمانده \(ریال\)'/);
assert.match(summaryWorkbook, /static function filename\(/);

assert.match(ui, /\['school-debtors','بدهکاران مدارس'\]/);
assert.match(ui, /schoolDebtorsPage\(token\)/);
assert.match(ui, /id="schoolDebtorsSummaryTab"/);
assert.match(ui, /id="schoolDebtorsSummaryPane"/);
assert.match(ui, /api\(scoped\('\/api\/v1\/operations\/school-debtors\/summary\?/);
assert.match(ui, /\/api\/v1\/operations\/school-debtors\/summary\/options/);
assert.match(ui, /\/api\/v1\/reports\/school-debtors-summary\.xlsx\?/);
assert.match(ui, /\/api\/v1\/reports\/school-debtors-summary\.json\?/);
assert.match(ui, /downloadSchoolDebtorsSummaryPdf\(/);
assert.match(ui, /academicYearReason/);
assert.match(ui, /schoolDebtorsAllocateReceipts/);
assert.match(ui, /ledgerAssignAllYears/);
assert.match(ui, /allocateAllLedgerEntries\(academicYearKey\(year\(\)\)/);
assert.match(ui, /if\(yearField\)yearField\.required=true/,
  'Every ledger record is saved with an explicit academic year');
assert.match(ui, /activeEntryCount/);
assert.match(ui, /expectedReceiptAmount:preview\.receiptAmount/);
assert.match(ui, /expectedPaymentAmount:preview\.paymentAmount/);
assert.match(ui, /confirmation:'ASSIGN_ALL_LEDGER_ENTRIES'/);
assert.match(ui, /preview-all/);
assert.match(ui, /expectedTotalAmount:preview\.totalAmount/);
assert.match(ui, /expectedSnapshotHash:preview\.snapshotHash/);
assert.match(ui, /data-ledger-year/);
assert.match(guide, /images\/ledger-year-attribution\.png/);
assert.match(guide, /images\/school-debtors-allocation\.png/);
assert.match(ui, /pageSize=12/);
assert.match(ui, /'مبلغ باقیمانده · ریال'/);
assert.match(ui, /ماهانه بر اساس مبالغ فعلی دانش‌آموزان فعال است/);
assert.match(ui, /data-sort/);
assert.match(ui, /schoolDebtorRial\(total\.totalDebt\)/);
assert.match(ui, /schoolDebtorRial\(total\.totalPaid\)/);
assert.match(ui, /schoolDebtorRial\(total\.totalBalance\)/);
assert.match(ui, /data-page/);
assert.match(ui, /orientation:'landscape'/);
assert.match(ui, /<thead><tr>/,
  'Each generated PDF page must render its table header again');
assert.match(ui, /summary\.totalDebt,summary\.totalPaid,summary\.totalBalance/,
  'PDF totals come from the same server summary as the table and workbook');
assert.match(ui, /downloadFile\('\/api\/v1\/reports\/school-debtors\.xlsx\?'\+params/);
assert.match(ui, /api\(scoped\('\/api\/v1\/reports\/school-debtors\.json\?'\+exportFilters\(\)\)\)/);
assert.match(css, /\.sy-school-debtor-table-wrap\{[^}]*overflow:auto/);
assert.match(css, /\.sy-school-debtor-pagination button\{[^}]*min-height:44px/);
assert.match(css, /\.sy-school-debtor-tabs button\[aria-selected="true"\]/);

const formatterSource = ui.match(/function schoolDebtorRial\(value\)\{[\s\S]*?\n\}/)?.[0];
assert.ok(formatterSource, 'Exact decimal formatter is present');
const formatRial = new Function(`${formatterSource}; return schoolDebtorRial;`)();
assert.equal(formatRial('9007199254740993.25'), '۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۰٬۹۹۳٫۲۵');
assert.equal(formatRial('0.00'), '۰');

new Function(ui);
console.log('School debtor report, access, exact totals and output contracts: OK');
