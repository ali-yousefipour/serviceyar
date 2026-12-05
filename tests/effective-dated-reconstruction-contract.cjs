'use strict';
const fs=require('node:fs');
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const read=p=>fs.readFileSync(p,'utf8');
const api=read('backend/public/index.php');
const svc=read('backend/src/Domain/FinancialReconstructionService.php');
const migration=read('database/migrations/0193_effective_dated_financial_reconstruction.sql');
const payroll=read('backend/src/Domain/OperationsService.php');
const accounts=read('backend/src/Domain/StudentBalance.php');
const ui=read('frontend/assets/operations.js');
const wizard=read('frontend/assets/financial-reconstruction.js');
const index=read('frontend/index.html');
for(const f of ['backend/src/Domain/EffectiveDatedFinancialTimeline.php',
'backend/src/Domain/FinancialReconstructionService.php','backend/src/Domain/StudentBalance.php',
'backend/src/Domain/StudentServiceBilling.php','backend/public/index.php']){
 execFileSync('php',['-l',f],{stdio:'pipe'});
}
new Function(ui);new Function(wizard);
assert.match(ui,/data-reconstruct-driver/);
assert.match(index,/financial-reconstruction\.js/);
assert.match(api,/reconstruction\/\(preview\|approve\|apply\|status\)/);
assert.match(api,/requireCsrf\(\$s\)/);
assert.match(svc,/requirePermission\(\$user,'finance\.'/);
assert.match(svc,/requireAgencyAccess/);
assert.match(svc,/FOR UPDATE/);
assert.match(svc,/alreadyApplied/);
assert.match(svc,/\$delta=\$proposed-\$alreadyPosted-\$previousReconstruction/);
assert.match(svc,/r\.version<>\?/);
assert.match(svc,/HISTORICAL_RATE_EVIDENCE_REQUIRED/);
assert.match(svc,/MULTIPLE_HANDOVERS_REQUIRE_TIMELINE/);
assert.doesNotMatch(svc,/ServicePricing::quote/);
assert.match(svc,/STALE_RECONSTRUCTION_PREVIEW/);
assert.match(svc,/INSERT INTO financial_reconstruction_invoice_adjustments/);
assert.match(svc,/INSERT INTO financial_reconstruction_student_debt_adjustments/);
assert.match(svc,/INSERT INTO financial_reconstruction_contract_amendments/);
assert.match(svc,/INSERT INTO financial_reconstruction_payroll_adjustments/);
assert.doesNotMatch(svc,/DELETE FROM (invoices|contracts|payroll_documents)|UPDATE (invoices|contracts|payroll_documents)/);
assert.match(payroll,/FinancialReconstructionService::payrollSegments/);
assert.match(accounts,/financial_reconstruction_student_debt_adjustments/);
assert.match(migration,/UNIQUE KEY uq_reconstruction_source/);
assert.match(migration,/UNIQUE KEY uq_reconstruction_invoice/);
assert.match(migration,/UNIQUE KEY uq_reconstruction_payroll/);
assert.match(migration,/CHECK \(effective_from < effective_to\)/);
console.log('Reconstruction API, UI, permissions, append-only guarantees, PHP and JS parse OK');

assert.match(wizard,/setTimeout\(\(\)=>void refresh\(\),350\)/);
assert.match(wizard,/generation!==revision/);
assert.match(wizard,/n===null\|\|n===undefined/);
assert.match(wizard,/fields\.forEach\(field=>\{field\.disabled=value/);
const distance=ui.slice(ui.indexOf('function studentDistanceWizard('),ui.indexOf('\nfunction closeDialog',ui.indexOf('function studentDistanceWizard(')));
assert.match(distance,/setTimeout\(\(\)=>void refresh\(\),350\)/);
assert.match(distance,/revision!==requestedRevision/);
assert.match(distance,/revision===requestedRevision/);
assert.match(distance,/schedule\(\);\s*\}/);
assert.match(distance,/previewFingerprint:preview\.result\.previewFingerprint,requestKey/);
console.log('Live preview structural checks passed');
