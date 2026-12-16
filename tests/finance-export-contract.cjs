const fs=require('node:fs');
const assert=require('node:assert/strict');

const api=fs.readFileSync('backend/public/index.php','utf8');
const operations=fs.readFileSync('backend/src/Domain/OperationsService.php','utf8');
const receiptBook=fs.readFileSync('backend/src/Reports/ReceiptPaymentWorkbook.php','utf8');
const debtor=fs.readFileSync('backend/src/Domain/StudentDebtors.php','utf8');
const debtorBook=fs.readFileSync('backend/src/Reports/StudentDebtorsWorkbook.php','utf8');
const payroll=fs.readFileSync('backend/src/Reports/PayrollWorkbook.php','utf8');
const documents=fs.readFileSync('backend/src/Domain/PayrollDocuments.php','utf8');
const ui=fs.readFileSync('frontend/assets/operations.js','utf8');

assert.ok(api.includes("$path==='/api/v1/operations/ledger.xlsx'")&&
  api.includes('ReceiptPaymentWorkbook::download'),
  'Receipt and payment Excel route must be available through the authenticated API');
assert.ok(operations.includes("$p=self::scope($uid,$aid,'finance.view')")&&
  operations.includes("['','student','driver']")&&operations.includes("'partyType'=>$partyType"),
  'Receipt and payment filters must be validated and scoped server-side');
assert.ok(operations.includes('DecimalSum::add($receipts,(string)$item[\'receipts\'])')&&
  operations.includes("'driverBalanceTotals'=>$driverBalanceTotals")&&
  operations.includes("'driverAdvancePaid'=>$advancePaid")&&operations.includes('DomainService::party($p,$aid,\'driver\',$driverId)'),
  'Report totals must use exact decimal sums across all filtered results');
assert.ok(ui.includes('<option value="driver">فقط رانندگان</option>')&&
  ui.includes('<option value="student">فقط دانش‌آموزان</option>')&&
  ui.includes("'/api/v1/operations/ledger.xlsx?'+query"),
  'The finance report must filter party types and export its current filters');
assert.ok(ui.includes("ledgerSpecialPath='/api/v1/driver-payments'")&&
  ui.includes('ledgerSpecialBody={driverId:body.partyId,paymentDate:body.entryDate,amount:body.amount,paymentType,referenceNo:body.referenceNo,note}')&&
  ui.includes("if(invoiceId!=='unallocated')")&&ui.includes("ledgerSpecialPath='/api/v1/payments'"),
  'Driver payments must be classified once, and student receipts with no academic-year allocation must remain an explicit ledger path');
assert.ok(receiptBook.includes('OperationsService::ledgerReport($uid,$aid,$filter)')&&
  receiptBook.includes('rightToLeft()')&&receiptBook.includes('freezePanes(\'A4\')')&&
  receiptBook.includes('autoFilter(\'A3:H\'')&&receiptBook.includes('مساعده (ریال)')&&
  receiptBook.includes('مانده رانندگان')&&receiptBook.includes('همه مبالغ به ریال'),
  'Finance Excel must reuse the report dataset and be RTL with currency, filter, and frozen headings');
assert.ok(operations.includes('driver_salary_paid')&&operations.includes('driver_advance_paid')&&
  operations.includes('driver_unclassified_paid')&&operations.includes('DriverPaymentEvidence::reviewSql($aid)'),
  'Driver reports separate salary and advances and use the documentary balance review');
assert.ok(ui.includes('id="financeDriverFilter"')&&ui.includes('مانده مستند رانندگان')&&
  ui.includes('row.driver_credit===null')&&ui.includes('row.driver_debit===null'),
  'The driver report exposes per-driver credit, debit and review status');
assert.ok(debtor.includes("'installment_1_paid'")&&debtor.includes("'installment_2_paid'")&&
  debtor.includes('DecimalSum::add'),
  'Installment totals must be sourced from invoice-linked payments using exact decimal addition');
assert.ok(debtorBook.includes('پرداخت قسط اول (ریال)')&&debtorBook.includes('پرداخت قسط دوم (ریال)')&&
  debtorBook.includes("'installment_1_paid','installment_2_paid'"),
  'Both installment payment columns must appear in the debtor workbook by default');
assert.ok(documents.includes("'advance'=>$r['advance_paid']??0")&&
  documents.includes("'advance_paid'")&&payroll.includes("'BA'=>'مساعده پرداخت‌شده (ریال)"),
  'Driver advances must be deducted through recorded payments and preserved in payroll exports');

console.log('finance-export-contract: passed');
