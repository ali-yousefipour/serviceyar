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
const input={distanceKm:7,effectiveDate:'2026-10-23',reason:'اصلاح تاریخ‌دار بر اساس مستند آزمایشی'};
await call(scoped('preview'),'POST',input,419,false);
assert.equal((await call(scoped('preview'),'POST',input,409)).error.code,'DISTANCE_HISTORICAL_RATE_EVIDENCE_REQUIRED');
const agencyFee=fixture.feeSource==='agency';
input.historicalEvidence={oldDistanceKm:6,vehicleClass:1,feeSource:fixture.feeSource,oldParent:agencyFee?6000000:9000000,newParent:agencyFee?8000000:12000000,
 oldDriver:6000000,newDriver:8000000,reference:'نرخ‌نامه مصنوعی مستقل شماره ۱'};
let archiveId=null;
if(agencyFee){
 const e=input.historicalEvidence;
 const archive={effectiveFrom:'2026-10-23',effectiveTo:'2026-11-06',oldDistanceKm:6,vehicleClass:1,
  feeSource:e.feeSource,reference:e.reference,confirmed:true,
  rates:[{distanceKm:6,parentMonthly:e.oldParent,driverMonthly:e.oldDriver},
         {distanceKm:7,parentMonthly:e.newParent,driverMonthly:e.newDriver}]};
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
 [[fixture.payroll,3000000,4000000,1000000,fixture.deductionDelta,1000000-fixture.deductionDelta]]);
assert.deepEqual(preview.assignmentTimeline.map(x=>x.serviceId),[fixture.source,fixture.target]);
const apply={...input,confirmed:true,requestKey:fixture.key,previewFingerprint:preview.previewFingerprint};
assert.equal((await call(scoped('apply'),'POST',{...apply,previewFingerprint:'0'.repeat(64)},409)).error.code,'DISTANCE_PREVIEW_STALE');
const saved=(await call(scoped('apply'),'POST',apply)).data;
assert.equal(saved.historical,true);assert.ok(saved.runId>0);
assert.equal(saved.payrollReconciliationRequired,true);
assert.equal((await call(scoped('apply'),'POST',apply)).data.alreadyApplied,true);
assert.equal((await call(scoped('apply'),'POST',{...apply,distanceKm:8},409)).error.code,'DISTANCE_REQUEST_CONFLICT');
const history=(await call(scoped('history'))).data;
assert.equal(history.length,1);assert.equal(Number(history[0].adjustment_irr),fixture.parentDelta);
const estimate=(await call('/api/v1/operations/payroll?agencyId='+fixture.agency+
 '&from=2026-10-23&to=2026-11-21&calculationMode=assignment_estimate')).data;
const oldDriver=estimate.items.find(r=>Number(r.id)===fixture.oldDriver);
const newDriver=estimate.items.find(r=>Number(r.id)===fixture.newDriver);
assert.ok(oldDriver&&newDriver);
assert.equal(Number(oldDriver.gross_earned),4000000,'Historical estimate matches corrected former driver');
assert.equal(Number(oldDriver.total_deductions),agencyFee?160000:0,'Estimate reflects current policy, finalized delta retains approved policy');
assert.equal(Number(newDriver.gross_earned),Math.round(Number(fixture.before.student[0].driver_base_monthly)/2),'Destination uses its unchanged independent rate');
const payrollPath='/api/v1/operations/payroll-documents/'+fixture.payroll;
const payroll=(await call(payrollPath+'?agencyId='+fixture.agency)).data;
assert.equal(Number(payroll.lines[0].salary),fixture.salary,'Original approved salary unchanged');
assert.equal(payroll.finalized_adjustments.length,1);
assert.equal(Number(payroll.finalized_adjustments_net_irr),1000000-fixture.deductionDelta);
assert.equal((await call(payrollPath+'/reopen?agencyId='+fixture.agency,'POST',{},409)).error.code,'PAYROLL_HAS_FINALIZED_ADJUSTMENTS');
const xlsx=await fetch(base+payrollPath+'/xlsx?workbookFormat=standard&agencyId='+fixture.agency,{headers:{Cookie:cookie}});
assert.equal(xlsx.status,200);assert.equal(xlsx.headers.get('content-type'),'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
writeFileSync(join(dirname(process.env.SERVICEYAR_HISTORICAL_FIXTURE),'serviceyar-historical-payroll.xlsx'),new Uint8Array(await xlsx.arrayBuffer()));
console.log('Historical distance HTTP preview, CSRF, stale apply, signed posting, retry, finalized payroll and XLSX passed');
