import assert from 'node:assert/strict';
import {readFileSync,writeFileSync} from 'node:fs';
import {dirname,join} from 'node:path';
const base=process.env.SERVICEYAR_TEST_URL||'http://127.0.0.1:8080';
if(process.env.SERVICEYAR_TEST_DATABASE!=='1'||!['localhost','127.0.0.1'].includes(new URL(base).hostname))
 throw new Error('Loopback test environment required');
const fixture=JSON.parse(readFileSync(process.env.SERVICEYAR_HISTORICAL_FIXTURE,'utf8'));
let cookie='',csrf='';
async function call(path,method='GET',body,status=200,token=true){
 const headers={Accept:'application/json'};
 if(cookie)headers.Cookie=cookie;
 if(csrf&&token)headers['X-CSRF-Token']=csrf;
 if(body!==undefined)headers['Content-Type']='application/json';
 const response=await fetch(base+path,{method,headers,body:body===undefined?undefined:JSON.stringify(body)});
 if(response.headers.get('set-cookie'))cookie=response.headers.get('set-cookie').split(';')[0];
 const json=await response.json();assert.equal(response.status,status,JSON.stringify(json));return json;
}
await call('/api/v1/auth/login','POST',{username:'preview',password:'Preview-Only-2026!'});
csrf=(await call('/api/v1/auth/me')).data.csrfToken;
const path='/api/v1/students/'+fixture.student+'/distance-change/';
const scoped=(action)=>path+action+'?agencyId='+fixture.agency;
const negative=fixture.grossDelta<0;
const input={distanceKm:fixture.newDistance,effectiveDate:'2026-10-23',reason:'اصلاح تاریخ‌دار بر اساس مستند آزمایشی'};
await call(scoped('preview'),'POST',input,419,false);
assert.equal((await call(scoped('preview'),'POST',input,409)).error.code,'DISTANCE_HISTORICAL_RATE_EVIDENCE_REQUIRED');
const agencyFee=fixture.feeSource==='agency';
input.historicalEvidence={oldDistanceKm:6,vehicleClass:1,feeSource:fixture.feeSource,oldParent:agencyFee?6000000:9000000,newParent:negative?4000000:agencyFee?8000000:12000000,
 oldDriver:6000000,newDriver:negative?4000000:8000000,reference:'نرخ‌نامه مصنوعی مستقل شماره ۱'};
let archiveId=null;
if(agencyFee){
 const e=input.historicalEvidence;
 const archive={effectiveFrom:'2026-10-23',effectiveTo:'2026-11-06',oldDistanceKm:6,vehicleClass:1,
  feeSource:e.feeSource,reference:e.reference,confirmed:true,
  rates:[{distanceKm:6,parentMonthly:e.oldParent,driverMonthly:e.oldDriver},
         {distanceKm:fixture.newDistance,parentMonthly:e.newParent,driverMonthly:e.newDriver}]};
 await call(scoped('archive-evidence'),'POST',archive,419,false);
 await call(scoped('archive-evidence'),'POST',{...archive,confirmed:false},422);
 const saved=(await call(scoped('archive-evidence'),'POST',archive)).data;archiveId=saved.archiveId;
 assert.ok(archiveId>0);assert.equal(saved.alreadyArchived,false);
 assert.equal((await call(scoped('archive-evidence'),'POST',archive)).data.alreadyArchived,true);
 assert.equal((await call(scoped('archive-evidence'),'POST',{...archive,reference:'مستند متعارض شماره دیگر'},409)).error.code,'HISTORICAL_TARIFF_ARCHIVE_OVERLAP');
 assert.equal((await call(scoped('preview'),'POST',{...input,historicalEvidence:{...e,newParent:1}},409)).error.code,'HISTORICAL_TARIFF_ARCHIVE_CONFLICT');
 delete input.historicalEvidence;
 assert.equal((await call(scoped('preview'),'POST',{...input,distanceKm:8},409)).error.code,'HISTORICAL_TARIFF_ARCHIVE_RATE_MISSING');
}
const preview=(await call(scoped('preview'),'POST',input)).data;
assert.equal(preview.historicalTariffArchiveId,archiveId);
assert.equal(preview.historical,true);
assert.equal(preview.historicalEnd,'2026-11-06');
assert.equal(preview.remainingDays,15);
assert.equal(preview.adjustmentIrr,fixture.parentDelta);
assert.deepEqual(preview.finalizedPayrollAdjustments.map(r=>[r.documentId,r.oldMemberGrossIrr,r.newMemberGrossIrr,r.grossDeltaIrr,r.deductionsDeltaIrr,r.netDeltaIrr]),
 [[fixture.payroll,3000000,3000000+fixture.grossDelta,fixture.grossDelta,fixture.deductionDelta,fixture.grossDelta-fixture.deductionDelta]]);
assert.deepEqual(preview.assignmentTimeline.map(x=>x.serviceId),[fixture.source,fixture.target]);
const apply={...input,confirmed:true,requestKey:fixture.key,previewFingerprint:preview.previewFingerprint};
assert.equal((await call(scoped('apply'),'POST',{...apply,previewFingerprint:'0'.repeat(64)},409)).error.code,'DISTANCE_PREVIEW_STALE');
let saved;
if(agencyFee&&!negative){
 const batchPath='/api/v1/students/distance-change-batch/';
 const batchAction=action=>batchPath+action+'?agencyId='+fixture.agency;
 const items=[{studentId:fixture.student,...input}];
 await call(batchAction('preview'),'POST',{items},419,false);
 await call(batchAction('preview'),'POST',{items:[...items,...items]},422);
 const blocked=(await call(batchAction('preview'),'POST',{items:[...items,{...items[0],studentId:2147483647}]})).data;
 assert.equal(blocked.ready,1);assert.equal(blocked.blocked,1);
 assert.equal((await call(batchAction('apply'),'POST',{items:[...items,{...items[0],studentId:2147483647}],confirmed:true,
  requestKey:fixture.key+'-blocked',previewFingerprint:blocked.previewFingerprint},409)).error.code,'DISTANCE_BATCH_PREVIEW_STALE');
 assert.equal((await call(scoped('history'))).data.length,0);
 const batch=(await call(batchAction('preview'),'POST',{items})).data;
 assert.equal(batch.ready,1);assert.equal(batch.blocked,0);assert.equal(batch.netDeltaIrr,812000);
 const req={items,confirmed:true,requestKey:fixture.key,previewFingerprint:batch.previewFingerprint};
 assert.equal((await call(batchAction('apply'),'POST',{...req,previewFingerprint:'0'.repeat(64)},409)).error.code,'DISTANCE_BATCH_PREVIEW_STALE');
 const result=(await call(batchAction('apply'),'POST',req)).data;
 assert.equal(result.applied,1);saved=result.items[0];
 assert.equal((await call(batchAction('apply'),'POST',req)).data.alreadyApplied,true);
 assert.equal((await call(batchAction('apply'),'POST',{...req,items:[{...items[0],distanceKm:8}]},409)).error.code,'DISTANCE_BATCH_REQUEST_CONFLICT');
}else{
 saved=(await call(scoped('apply'),'POST',apply)).data;
 assert.equal((await call(scoped('apply'),'POST',apply)).data.alreadyApplied,true);
 assert.equal((await call(scoped('apply'),'POST',{...apply,distanceKm:8},409)).error.code,'DISTANCE_REQUEST_CONFLICT');
}
assert.equal(saved.historical,true);assert.ok(saved.runId>0);
assert.equal(saved.payrollReconciliationRequired,true);
const auditSuffix='?agencyId='+fixture.agency;
const auditProof=(await call('/api/v1/reports/financial-audit/runs/'+saved.runId+auditSuffix)).data;
assert.ok(['MATCHED','ALLOWED_ROUNDING'].includes(auditProof.audit_state),JSON.stringify(auditProof));
assert.equal(auditProof.rows.length,1);
const auditDelta=(await call('/api/v1/reports/preview'+auditSuffix+'&resource=fm-10&runId='+saved.runId)).data;
assert.equal(auditDelta.items.length,1);assert.ok(['MATCHED','ALLOWED_ROUNDING'].includes(auditDelta.items[0].audit_state));
const auditComparison=(await call('/api/v1/reports/financial-audit/payroll/'+fixture.payroll+auditSuffix)).data;
assert.equal(auditComparison.document.id,fixture.payroll);
const auditDriver=auditComparison.items.find(row=>Number(row.driver_id)===fixture.oldDriver);
assert.ok(auditDriver);
assert.equal(Number(auditDriver.stored_gross),3000000);
assert.equal(Number(auditDriver.candidate_gross),3000000+fixture.grossDelta);
assert.equal(Number(auditDriver.gross_difference),fixture.grossDelta);
assert.equal(auditDriver.audit_state,'REVIEW');
console.log('Financial audit: actual historical correction, full-run rounding, stored document vs current engine: OK');

const history=(await call(scoped('history'))).data;
assert.equal(history.length,1);assert.equal(Number(history[0].adjustment_irr),fixture.parentDelta);
const estimate=(await call('/api/v1/operations/payroll?agencyId='+fixture.agency+
 '&from=2026-10-23&to=2026-11-21&calculationMode=assignment_estimate')).data;
const oldDriver=estimate.items.find(r=>Number(r.id)===fixture.oldDriver);
const newDriver=estimate.items.find(r=>Number(r.id)===fixture.newDriver);
assert.ok(oldDriver&&newDriver);
assert.equal(Number(oldDriver.gross_earned),3000000+fixture.grossDelta,'Historical estimate matches corrected former driver');
assert.equal(Number(oldDriver.total_deductions),agencyFee?(3000000+fixture.grossDelta)*0.04:0,'Estimate reflects current policy, finalized delta retains approved policy');
assert.equal(Number(newDriver.gross_earned),Math.round(Number(fixture.before.student[0].driver_base_monthly)/2),'Destination uses its unchanged independent rate');
const payrollPath='/api/v1/operations/payroll-documents/'+fixture.payroll;
const payroll=(await call(payrollPath+'?agencyId='+fixture.agency)).data;
assert.equal(Number(payroll.lines[0].salary),fixture.salary,'Original approved salary unchanged');
assert.equal(payroll.finalized_adjustments.length,1);
assert.equal(Number(payroll.finalized_adjustments_net_irr),fixture.grossDelta-fixture.deductionDelta);
assert.equal((await call(payrollPath+'/reopen?agencyId='+fixture.agency,'POST',{},409)).error.code,'PAYROLL_HAS_FINALIZED_ADJUSTMENTS');
const adjustment=payroll.finalized_adjustments[0];
const settleBase='/api/v1/operations/payroll-adjustments/'+adjustment.id;
const net=fixture.grossDelta-fixture.deductionDelta;
const date=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Tehran',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
const suffix='?agencyId='+fixture.agency;
const accounts=[];
for(const [code,title] of [['HIST-DR','حساب راننده آزمایشی'],['HIST-BANK','بانک آزمایشی']]){
 const result=await call('/api/v1/accounts'+suffix,'POST',{code,title},201);
 accounts.push(Number(result.data.id));
}
let remaining=net;
const resource=negative?'ledger':'driver-payments';
if(negative){
 const wrong=(await call('/api/v1/driver-payments'+suffix,'POST',{driverId:fixture.oldDriver,paymentDate:date,amount:1,referenceNo:'WRONG-'+fixture.key},201)).data;
 assert.equal((await call(settleBase+'/settlement/preview'+suffix,'POST',{sourceResource:'driver-payments',sourceId:Number(wrong.id),reference:'آزمون رد جهت اشتباه تسویه'},422)).error.code,'SETTLEMENT_AMOUNT_MISMATCH');
 // This real ordinary payroll payment must remain outside adjustment recovery.
}
for(const amount of [Math.floor(Math.abs(net)/2),Math.abs(net)-Math.floor(Math.abs(net)/2)]){
 const referenceNo='HIST-'+fixture.key+'-'+amount+'-'+remaining;
 const body=negative?{partyType:'driver',partyId:fixture.oldDriver,entryDate:date,direction:'receipt',amount,method:'cash',companyAccountId:accounts[1],referenceNo,academicYear:'1405-1406',note:'استرداد اختصاصی تعدیل تاریخی'}:
 {driverId:fixture.oldDriver,paymentDate:date,amount,referenceNo,note:'پرداخت اختصاصی تعدیل تاریخی'};
 const cash=(await call('/api/v1/'+resource+suffix,'POST',body,201)).data;
 const input={sourceResource:resource,sourceId:Number(cash.id),reference:'وجه مستند اختصاص یافته به تعدیل حقوق تاریخی'};
 assert.equal((await call(settleBase+'/settlement/preview'+suffix,'POST',input,409)).error.code,'SETTLEMENT_POSTED_JOURNAL_REQUIRED');
 await call('/api/v1/accounting/post/'+resource+'/'+cash.id+suffix,'POST',{debitAccountId:accounts[0],creditAccountId:accounts[1]});
 const eligible=(await call(settleBase+'/settlement-candidates'+suffix)).data;
 assert.ok(eligible.some(r=>r.sourceId===Number(cash.id)&&r.sourceResource===resource));
 const preview=(await call(settleBase+'/settlement/preview'+suffix,'POST',input)).data;
 assert.equal(preview.beforeIrr,remaining);remaining-=negative?-amount:amount;assert.equal(preview.afterIrr,remaining);
 const apply={...input,confirmed:true,requestKey:fixture.key+'-settlement-'+remaining,previewFingerprint:preview.previewFingerprint};
 assert.equal((await call(settleBase+'/settlement/apply'+suffix,'POST',{...apply,previewFingerprint:'0'.repeat(64)},409)).error.code,'SETTLEMENT_PREVIEW_STALE');
 const settled=(await call(settleBase+'/settlement/apply'+suffix,'POST',apply)).data;
 assert.equal(settled.remainingIrr,remaining);assert.equal((await call(settleBase+'/settlement/apply'+suffix,'POST',apply)).data.alreadyApplied,true);
}
assert.equal(remaining,0);
const reconciled=(await call(payrollPath+suffix)).data;
assert.equal(Number(reconciled.finalized_adjustments[0].settled_irr),net);
assert.equal(Number(reconciled.finalized_adjustments[0].remaining_irr),0);
assert.equal(reconciled.finalized_adjustments[0].settlements.length,2);
assert.equal(Number(reconciled.lines[0].salary),fixture.salary);
const ordinary=(await call('/api/v1/operations/payroll'+suffix+'&from='+date+'&to='+date+'&calculationMode=recorded')).data.items.find(r=>Number(r.id)===fixture.oldDriver);
assert.equal(Number(ordinary.paid),negative?1:0);assert.equal(Number(ordinary.historical_adjustment_settlement_irr),net);
assert.equal(Number(ordinary.total_cash_paid_irr),net+(negative?1:0));
const xlsx=await fetch(base+payrollPath+'/xlsx?workbookFormat=standard&agencyId='+fixture.agency,{headers:{Cookie:cookie}});
assert.equal(xlsx.status,200);assert.equal(xlsx.headers.get('content-type'),'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
writeFileSync(join(dirname(process.env.SERVICEYAR_HISTORICAL_FIXTURE),'serviceyar-historical-payroll.xlsx'),new Uint8Array(await xlsx.arrayBuffer()));
console.log('Historical distance HTTP preview, CSRF, stale apply, signed posting, retry, finalized payroll and XLSX passed');
