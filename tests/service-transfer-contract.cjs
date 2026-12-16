const fs=require('node:fs');
const assert=require('node:assert/strict');

const center=fs.readFileSync('backend/src/Domain/SchoolServiceChangeCenter.php','utf8');
const operations=fs.readFileSync('backend/src/Domain/OperationsService.php','utf8');
const batch=fs.readFileSync('backend/src/Domain/SchoolServiceBatchTransfer.php','utf8');
const routes=fs.readFileSync('backend/src/Domain/SchoolServiceRouteAssignment.php','utf8');
const routeMigration=fs.readFileSync('database/migrations/0208_service_student_route_assignments.sql','utf8');
const ui=fs.readFileSync('frontend/assets/operations.js','utf8');

assert.ok(center.includes("$newStart,'انتقال مستند از سرویس '.$b['serviceId'].'؛ '.$b['reason'],null,null,true)"),
  'Direct transfers must use the membership-only assignment path');
assert.ok(center.includes("$snapshot['student']['driver_base_monthly']===null?null:"),
  'A missing driver basis must remain explicit in the transfer preview');
assert.ok(center.includes("$e->codeName!=='DRIVER_BASE_MONTHLY_REQUIRED'"),
  'Only missing payroll bases may defer service-summary refresh');
assert.ok(center.includes("'needsBasisReview'=>[]"),
  'The transfer response must identify summaries that require basis review');
assert.ok(operations.includes('if($preserveFinancialBasis){')&&
  operations.indexOf('if($preserveFinancialBasis){')<operations.indexOf('StudentServiceBilling::sync($p,$aid,$studentId);'),
  'Membership-only assignment must return before tariff repricing and invoice synchronization');
assert.ok(ui.includes("'اولین روز خدمت سرویس مقصد'")&&
  ui.includes("body.targetStart=raw.from;")&&ui.includes("firstDay.setUTCDate(firstDay.getUTCDate()-1);"),
  'The transfer form must send the chosen destination date and derive the prior source date in UTC');
assert.ok(batch.includes("'totalMonthlyDriverBasisIrr'=>$grossComplete?$gross:null"),
  'Batch transfer preview must not report an unknown basis as zero');
assert.ok(center.includes("SERVICE_TRANSFER_DIRECTION_UNSUPPORTED")&&
  center.includes('کل تخصیص دانش‌آموز را جابه‌جا می‌کند'),
  'The API must keep full service transfers distinct from a one-direction route change');
assert.ok(center.includes("'route_transfer'=>'تغییر راننده یک مسیر'")&&
  center.includes('SchoolServiceRouteAssignment::preview')&&center.includes('SchoolServiceRouteAssignment::apply'),
  'The existing preview/apply workflow must route directional changes through their own model');
assert.ok(routeMigration.includes('service_student_route_assignments')&&
  routeMigration.includes('uq_student_route_start')&&routeMigration.includes("CHECK (direction IN ('outbound','inbound'))"),
  'Directional assignments must be effective dated and unique by student and direction');
assert.ok(routes.includes('self::resolve(')&&
  routes.includes('CAPACITY_EXCEEDED')&&routes.includes('SCHOOL_MISMATCH'),
  'Route assignment must validate the current route, tenant school and destination capacity');
assert.ok(routes.includes("'billingMembershipUnchanged'=>true")&&
  routes.includes('closeForMembershipChange')&&
  routes.includes('UPDATE school_service_change_events SET effective_to=?'),
  'Directional changes must preserve single billing membership and close stale overrides on whole transfers');
const domain=fs.readFileSync('backend/src/Domain/DomainService.php','utf8');
assert.ok(domain.includes('SchoolServiceRouteAssignment::closeForMembershipChange($pdo,$aid,$studentId,$today)')&&
  domain.includes('SchoolServiceRouteAssignment::closeForMembershipChange($pdo,$aid,$id,$today)')&&
  domain.includes('SchoolServiceRouteAssignment::assertServiceCanBeDeactivated'),
  'Legacy removal and student release paths must close active directional overrides');
const bulkStatus=fs.readFileSync('backend/src/Domain/ServiceBulkStatus.php','utf8');
assert.ok(routes.includes('assertServiceCanBeDeactivated')&&bulkStatus.includes('assertServiceCanBeDeactivated'),
  'Single and bulk service deactivation must not strand an active directional route');
assert.ok(operations.includes('DIRECTIONAL_ROUTE_ESTIMATE_UNSUPPORTED')&&
  operations.includes('فقط کارکرد ثبت‌شده'),
  'Payroll assignment estimates must fail closed when no route-specific rate exists');
assert.ok(ui.includes("type==='route_transfer'")&&ui.includes('syRouteRosterForm')&&
  ui.includes("['عضویت مالی دانش‌آموز','بدون تغییر']"),
  'The UI must expose directional assignment and its route-specific roster');
assert.ok(ui.includes('syServiceChangeDirectionWarning')&&
  ui.includes('مسیر رفت و برگشت را جدا نمی‌کند')&&ui.includes('Promise.allSettled'),
  'The transfer UI must warn about whole-service moves and render a recoverable load error');

const chosen='2026-11-22';
const prior=new Date(chosen+'T00:00:00Z');
prior.setUTCDate(prior.getUTCDate()-1);
assert.equal(prior.toISOString().slice(0,10),'2026-11-21',
  'Date derivation must work across UTC without local timezone shifts');

console.log('service-transfer-contract: passed');
