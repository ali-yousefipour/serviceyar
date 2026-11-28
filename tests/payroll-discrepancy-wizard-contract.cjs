'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const src=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8');
const ui=src('frontend/assets/payroll-discrepancy-wizard.js');
const operations=src('frontend/assets/operations.js');
const html=src('frontend/index.html');
const api=src('backend/public/index.php');
const server=src('backend/src/Domain/PayrollDiscrepancyWizard.php');
new Function(ui);
new Function(operations);
assert.match(html,/payroll-discrepancy-wizard\.js\?v=__BUILD_ID__/);
assert.match(html,/payroll-discrepancy-wizard\.css\?v=__BUILD_ID__/);
assert.match(operations,/launchPayrollWizard\(groups\)/);
assert.match(operations,/payrollWizardLaunch/);
assert.match(operations,/data-payroll-wizard/);
assert.match(ui,/const labels=\['انتخاب مغایرت','بررسی شواهد','انتخاب اصلاح','پیش‌نمایش واقعی','تأیید و کنترل مجدد'\]/);
assert.match(ui,/\/api\/v1\/operations\/payroll\/remediation\/preview/);
assert.match(ui,/syRemediationConfirm/);
assert.match(ui,/\/api\/v1\/operations\/payroll\/remediation\/apply/);
assert.match(ui,/previewVersion:preview\.previewVersion/);
assert.match(api,/PayrollDiscrepancyWizard::apply/);
assert.match(server,/hash_equals/);
assert.match(server,/OperationsService::transaction/);
assert.match(server,/PayrollAssignmentDates::record/);
assert.match(ui,/app\.recheck\(\)/);
assert.match(ui,/app\.navigate\(target\(\)\)/);
assert.match(api,/PayrollDiscrepancyWizard::plan/);
assert.match(api,/requireCsrf\(\$s\)/);
assert.match(server,/PayrollHealthCheck::report/);
assert.match(server,/Authorization::requireAgencyAccess/);
assert.match(server,/Authorization::requirePermission/);
assert.match(server,/financialImpactVerified'=>\$financial\['verified'\]/);
assert.match(server,/OperationsService::previewAssignmentStart/);
assert.match(ui,/driverPeriodEstimate\.netRials/);
console.log('Payroll discrepancy wizard route, consent, staged flow and safe workflow contracts passed');

assert.match(server,/expires_at>UTC_TIMESTAMP\(\)/);
assert.match(server,/consumed_at IS NULL/);
assert.match(server,/random_bytes\(32\)/);
assert.match(server,/hash_equals/);
assert.match(src('database/migrations/0175_payroll_remediation_previews.sql'),/PRIMARY KEY/);

assert.match(api,/PayrollDiscrepancyWizard::applyBatch/);
assert.match(server,/DUPLICATE_REMEDIATION_ITEM/);
assert.match(server,/\$validated\[\]=\$item;[\s\S]*foreach\(\$validated as \$item\)[\s\S]*PayrollAssignmentDates::record/);

assert.match(ui,/\/api\/v1\/operations\/payroll\/remediation\/apply-batch/);
assert.match(ui,/data-batch-student/);
assert.match(ui,/batchPreviews\.map/);
assert.match(ui,/batchIds\.length>50/);

// Run executable server-side validation alongside the static wizard contract.
require('node:child_process').execFileSync('php',[path.join(__dirname,'../backend/tests/payroll_wizard_date_validation_test.php')],{stdio:'inherit'});

assert.match(ui,/app\.openCorrection\(correction\.resource,correction\.id/);
assert.match(ui,/app\.refreshWizard\(preferredKey\)/);
assert.match(operations,/await formResource\(resource,id,resume\)/);
assert.match(operations,/ادامه رفع مغایرت پس از بررسی هشدار/);
assert.match(operations,/canEditCorrection:resource=>can\('finance','manage'\)/);
require('node:child_process').execFileSync(process.execPath,[path.join(__dirname,'payroll-wizard-editor-runtime.cjs')],{stdio:'inherit'});

assert.match(api,/PayrollDiscrepancyWizard::planBatch/);
assert.match(server,/OperationsService::previewAssignmentStarts/);
assert.match(ui,/remediation\/preview-batch/);
assert.match(ui,/batchPreviewVersion:batchPlan\.batchPreviewVersion/);

assert.match(ui,/DUPLICATE_ACTIVE_SERVICE_ASSIGNMENT'\)return \{resource:'service-members'/);
assert.match(operations,/await serviceMembers\(id,async\(\)=>\{closeDialog\(\);await onSaved\(\);\}/);
assert.match(ui,/await app\.refreshWizard\(preferredKey\)/);

assert.match(api,/PayrollHistoricalRates::preview/);
assert.match(api,/PayrollHistoricalRates::apply/);
assert.match(ui,/remediation\/historical-rate-preview/);
assert.match(ui,/remediation\/historical-rate-apply/);
assert.match(src('backend/src/Domain/OperationsService.php'),/PayrollHistoricalRates::overlay/);
assert.match(src('database/migrations/0176_payroll_historical_rate_corrections.sql'),/CREATE TABLE IF NOT EXISTS payroll_historical_rate_corrections/);

assert.match(api,/PayrollHistoricalAssignments::preview/);
assert.match(api,/PayrollHistoricalAssignments::apply/);
assert.match(ui,/remediation\/historical-assignment-preview/);
assert.match(ui,/remediation\/historical-assignment-apply/);
assert.match(src('backend/src/Domain/OperationsService.php'),/PayrollHistoricalAssignments::amounts/);
assert.match(src('database/migrations/0177_payroll_historical_assignment_evidence.sql'),/CREATE TABLE IF NOT EXISTS payroll_historical_assignment_evidence/);

assert.match(api,/PayrollDriverBasisCorrection::preview/);
assert.match(api,/PayrollDriverBasisCorrection::apply/);
assert.match(ui,/remediation\/basis-preview/);
assert.match(ui,/remediation\/basis-apply/);
assert.match(src('backend/src/Domain/PayrollDriverBasisCorrection.php'),/ServiceFinancialBasis::quoteStudent/);
assert.match(src('backend/src/Domain/PayrollDriverBasisCorrection.php'),/FinancialDependencyReview::recordApproval/);

assert.match(server,/'actual-start-v2'[^\n]*trim\(\$startReason\)/);
assert.match(ui,/readPlan\(\{studentId:selectedStudent,actualServiceStart,startReason:startReason\.trim\(\)\}\)/);

assert.match(api,/PayrollMixedRemediation::preview/);
assert.match(api,/PayrollMixedRemediation::apply/);
assert.match(ui,/remediation\/mixed-preview/);
assert.match(ui,/remediation\/mixed-apply/);
assert.match(src('backend/src/Domain/PayrollMixedRemediation.php'),/ROLLBACK TO SAVEPOINT/);
assert.match(src('backend/src/Domain/PayrollMixedRemediation.php'),/hash_equals/);

require('node:child_process').execFileSync(process.execPath,[path.join(__dirname,'payroll-mixed-queue-runtime.cjs')],{stdio:'inherit'});
