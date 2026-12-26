const fs=require('node:fs');
const assert=require('node:assert/strict');

const center=fs.readFileSync('backend/src/Domain/SchoolServiceChangeCenter.php','utf8');
const operations=fs.readFileSync('backend/src/Domain/OperationsService.php','utf8');
const archive=fs.readFileSync('backend/src/Domain/HistoricalAssignmentTariffArchive.php','utf8');
const batch=fs.readFileSync('backend/src/Domain/SchoolServiceBatchTransfer.php','utf8');
const ui=fs.readFileSync('frontend/assets/operations.js','utf8');

assert.ok(center.includes("$newStart,'انتقال مستند از سرویس '.$b['serviceId'].'؛ '.$b['reason'],null,null,true)"),
  'Direct transfers must use the membership-only assignment path');
assert.ok(center.includes("?self::selectedTariffEvidence($pdo,$agency,$student):null")&&
  center.includes("'tariffScheduleEvidence'=>$tariffEvidence"),
  'Transfer events must preserve a source-tariff quote that matched the observed original amounts');
assert.ok(operations.includes('payrollBasisFromObservedTariff(')&&
  archive.includes('observedTariffSnapshotMatches($observed,$captured)')&&
  archive.includes('observedMonthlyRatesMatch($observed,$parent,$driverMonthly)'),
  'Historical payroll may use transfer evidence only after identity and exact source-tariff amount checks');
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
  'The API must reject a one-direction transfer that its membership model cannot represent');
assert.ok(ui.includes('syServiceChangeDirectionWarning')&&
  ui.includes('مسیر رفت و برگشت را جدا نمی‌کند')&&ui.includes('Promise.allSettled'),
  'The transfer UI must warn about whole-service moves and render a recoverable load error');

const chosen='2026-11-22';
const prior=new Date(chosen+'T00:00:00Z');
prior.setUTCDate(prior.getUTCDate()-1);
assert.equal(prior.toISOString().slice(0,10),'2026-11-21',
  'Date derivation must work across UTC without local timezone shifts');

console.log('service-transfer-contract: passed');
