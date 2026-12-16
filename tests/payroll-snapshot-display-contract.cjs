'use strict';
const fs=require('node:fs');
const assert=require('node:assert/strict');
const operations=fs.readFileSync('frontend/assets/operations.js','utf8');
const workbook=fs.readFileSync('backend/src/Reports/PayrollWorkbook.php','utf8');
const docs=fs.readFileSync('backend/src/Domain/PayrollDocuments.php','utf8');
const ddl=fs.readFileSync('database/migrations/0182_payroll_policy_snapshots.sql','utf8');
const start=operations.indexOf('function payrollDisplayAmounts(r){');
const end=operations.indexOf('async function renderPayroll(',start);
assert.ok(start>=0&&end>start,'Payroll display calculation missing');
const display=operations.slice(start,end);
assert.match(display,/gross:Number\(r\.earned\|\|0\)/);
assert.match(display,/total:Number\(r\.total_deductions\|\|0\)/);
assert.doesNotMatch(display,/Number\(a\?\./,'Parent-side tariff component leaked into salary figure');
assert.doesNotMatch(display,/\+share/,'Parent-side share incorrectly added to payroll');
assert.match(workbook,/\$display=\$line;/,'Workbook must use the unchanged recorded document line');
assert.doesNotMatch(workbook,/\$display\['earned'\]\s*=/,'Workbook must not inflate driver gross');
assert.doesNotMatch(workbook,/\$display\['total_deductions'\]\s*=/,'Workbook must not inflate deductions');
assert.match(workbook,/array_fill\(0,22,/,'Workbook must keep the 23-column salary layout');
for(const field of ['net_earned','deductible_gross','exempt_gross','policy_version']){
  assert.ok(ddl.includes('ADD COLUMN '+field),'Snapshot migration missing '+field);
  assert.ok(docs.includes(field),'Payroll documents must preserve '+field);
}
assert.match(docs,/PAYROLL_POLICY_VERSION_STALE/,'Draft approvals must protect financial policy versions');
assert.match(docs,/PAYROLL_LOCKED/,'Approved payroll documents must remain immutable');
console.log('Read-only payslip, XLSX and immutable policy provenance contract: OK');
