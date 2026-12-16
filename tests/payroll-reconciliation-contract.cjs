'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const operations=fs.readFileSync('backend/src/Domain/OperationsService.php','utf8');
const documents=fs.readFileSync('backend/src/Domain/PayrollDocuments.php','utf8');
const ui=fs.readFileSync('frontend/assets/operations.js','utf8');
const start=operations.indexOf('public static function payroll(');
const end=operations.indexOf('public static function driverDeductions(',start);
assert.ok(start>=0&&end>start,'Payroll method must exist');
const payroll=operations.slice(start,end);
assert.match(payroll,/driver_work w[\s\S]*?work_date BETWEEN :wf AND :wt/,'Earnings remain period-bound driver_work');
assert.match(payroll,/JOIN service_students ss ON ss.service_id=s.id/,'Reference uses service assignments');
assert.match(payroll,/JOIN students st ON st.id=ss.student_id AND st.agency_id=s.agency_id/,'Assignments are tenant-scoped');
assert.match(payroll,/s.is_active=1 AND s.status=\\'active\\' AND st.is_active=1/,'Reference excludes inactive, draft or cancelled services and students');
assert.match(payroll,/SUM\(st.driver_base_monthly\)/,'Monthly service entitlement derives from independent driver remuneration');
assert.match(payroll,/ServiceFinancialBasis::prorate/,'Per-service days prorated over thirty days');
assert.match(payroll,/\$gross=\(float\)\$r\['earned'\]/,'Payroll continues from recorded work');
assert.match(payroll,/\$r\['assigned_monthly_net'\]/,'Monthly reference net exposed');
assert.match(payroll,/\$r\['work_vs_assigned_monthly_delta'\]/,'Reconciliation delta exposed');
assert.doesNotMatch(payroll,/\b(?:UPDATE|INSERT INTO|DELETE FROM)\s+(?:driver_work|payroll_documents|payroll_document_lines)\b/i,'Reconciliation must not rewrite historical records');
assert.match(documents,/if\(\$status!=='draft'\)throw new AuthException\(409,'سند تأییدشده قابل تغییر نیست/,'Approved payroll remains locked');
assert.match(ui,/r\.assigned_monthly_base/,'UI shows monthly assignment reference');
assert.match(ui,/r\.work_vs_assigned_monthly_delta/,'UI shows non-authoritative discrepancy');
assert.match(ui,/اختلاف مبنای ماهانه فعلی با دوره، بدهی قطعی نیست/,'UI warns against equating different periods');
// Execute the actual calculator apply callback with a gross/net fixture.
const applyStart=ui.indexOf("box.querySelector('[data-apply]').onclick=()=>{if(!quote)return;");
assert.ok(applyStart>=0,'Calculator apply handler exists');
const applyEnd=ui.indexOf('\n',applyStart);
const apply=new Function('box','quote','key','form','notify',ui.slice(applyStart,applyEnd));
const control={}, form={elements:{amount:{value:0}}};
apply({querySelector:()=>control},{driverGross:100000000,driverNet:81200000},'driver-work',form,()=>{});
control.onclick();
assert.equal(form.elements.amount.value,100000000,'Recorded driver work must be gross, never the already reduced net');
assert.match(ui,/purpose:key==='driver-work'\?'driver_work'/);
assert.match(ui,/deductions:d\.payroll\.total_deductions,driverNet:d\.payroll\.net_earned/);
const rules=fs.readFileSync('backend/src/Domain/FinancialRules.php','utf8');
assert.match(rules,/OperationsService::driverDeductions\(\(float\)\$quote\['driverGross'\],\$aid\)/);
console.log('Payroll read-only reconciliation and gross work entry contract passed');

assert.match(ui,/\['draft','approved'\]\.includes\(d\.status\)&&can\('drivers'\)/,'Both saved document statuses expose Excel');
assert.match(ui,/data-document-standard-xlsx/);
assert.match(ui,/workbookFormat=standard/);

 
// Main payroll table: keep selection/actions, only the five financial/identity columns.
const renderStart=ui.indexOf('async function renderPayroll(data,token){');
const renderEnd=ui.indexOf('function showDriverPayslip(',renderStart);
assert.ok(renderStart>=0&&renderEnd>renderStart);
const render=ui.slice(renderStart,renderEnd);
const header=render.match(/<table class="sy-payroll-driver-table"><thead><tr>(.*?)<\/tr><\/thead>/s);
assert.ok(header,'Payroll header exists');
assert.deepEqual([...header[1].matchAll(/<th scope="col">([^<]+)<\/th>/g)].map(m=>m[1]),
 ['راننده','کارکرد ناخالص','کسورات','خالص کارکرد','مبلغ حقوق سند','عملیات']);
assert.equal((header[1].match(/<th scope="col">/g)||[]).length,7,'Selection plus five columns plus actions');
const row=render.match(/<tr data-payroll-driver=.*?<\/tr>/s);
assert.ok(row,'Driver row exists');
assert.equal((row[0].match(/<td data-label="/g)||[]).length,7);
assert.doesNotMatch(row[0],/assigned_monthly_net|مبنای ماهانه فعلی/);
assert.match(render,/class="sy-payroll-detail-row" hidden><td colspan="7">/);
assert.match(render,/<td colspan="7" class="sy-payroll-empty">/);
assert.match(render,/جمع کسورات<\/span><strong>'\+number\(deductionTotal\)/);
assert.match(render,/number\(r\.net_earned\)/);
assert.match(render,/data-preview-driver/);
assert.match(render,/data-details-driver/);
assert.match(render,/data-salary/);
assert.match(render,/payrollSelected/);
console.log('Compact payroll table and preserved actions contract: OK');
