'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const {execFileSync}=require('node:child_process');
const read=path=>fs.readFileSync(path,'utf8');
const api=read('backend/public/index.php');
const dates=read('backend/src/Domain/PayrollAssignmentDates.php');
const domain=read('backend/src/Domain/DomainService.php');
const payroll=read('backend/src/Domain/OperationsService.php');
const changes=read('backend/src/Domain/SchoolServiceChangeCenter.php');
const ui=read('frontend/assets/operations.js');
new Function(ui);
for(const php of ['backend/public/index.php','backend/src/Domain/PayrollAssignmentDates.php',
  'backend/src/Domain/DomainService.php','backend/src/Domain/OperationsService.php',
  'backend/src/Domain/SchoolServiceChangeCenter.php']){
  execFileSync('php',['-l',php],{stdio:'pipe'});
}
assert.match(api,/\/api\/v1\/services\/\(\[0-9\]\+\)\/actual-end/);
assert.match(api,/\/students\/\(\[0-9\]\+\)\/actual-end/);
assert.match(api,/requireCsrf\(\$s\)/);
assert.match(api,/PayrollAssignmentDates::endAt/);
assert.match(dates,/public static function endAt\(/);
assert.match(dates,/Authorization::requireAgencyAccess/);
assert.match(dates,/Authorization::requirePermission\(\$user,'services.manage'\)/);
assert.match(dates,/if\(\$lastDay<\(string\)\$active\['effective_from'\]\)/);
assert.match(dates,/SET effective_to=\?,updated_at=NOW\(\)/);
assert.match(dates,/service_assignment_date_audit/);
assert.match(dates,/effective_to>=\?/);
assert.doesNotMatch(dates.slice(dates.indexOf('public static function endAt('),
  dates.indexOf('/** Ends the currently open')), /UPDATE\s+contracts|DELETE\s+FROM\s+contracts|UPDATE\s+invoices/i);
assert.match(domain,/actual_service_end/);
assert.match(ui,/ثبت پایان واقعی خدمت کل سرویس/);
assert.match(ui,/data-end-member/);
assert.match(ui,/wholeServiceEndForm/);
assert.match(ui,/serviceEndForm/);
assert.match(payroll,/last_service_end/);
assert.match(payroll,/HISTORICAL_SERVICE_DAYS_UNVERIFIED/);
assert.match(payroll,/public static function changeDriver\(/);
assert.match(payroll,/DRIVER_CHANGE_EFFECTIVE_DATE_REQUIRED/);
assert.match(payroll,/PayrollAssignmentDates::endAt/);
assert.match(payroll,/PayrollAssignmentDates::record/);
assert.match(payroll,/SERVICE_ACTUALLY_ENDED/);
assert.match(changes,/private static function refreshServiceSnapshot\(/);
assert.match(changes,/DRIVER_BASE_MONTHLY_REQUIRED/);
assert.match(changes,/\$savepoint='service_change_payroll_reconcile'/);
assert.match(changes,/financialReviewRequired/);
assert.match(changes,/void_test_assignment[\s\S]{0,180}zero-day removal needs no/);
assert.match(ui,/saved\.financialReviewRequired&&Array\.isArray\(saved\.financialReview\)/,
  'Applied changes must show deferred payroll review instead of implying it finished');
assert.match(api,/effectiveStart/);
assert.match(ui,/approveDriverChangeForm/);
assert.match(ui,/serviceActuallyEnded/);
assert.match(ui,/err\.code==='DRIVER_BASE_MONTHLY_REQUIRED'/);
assert.match(ui,/item\.studentName\?'دانش‌آموز '\+item\.studentName/);
assert.match(ui,/item\.serviceName\?'سرویس '\+item\.serviceName/);
assert.match(ui,/item\.reason\|\|''/);
console.log('Service end date separation, payroll protection, frontend syntax, and PHP syntax: OK');
