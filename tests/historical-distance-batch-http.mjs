import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
const base=process.env.SERVICEYAR_TEST_URL||'http://127.0.0.1:8080';
if(process.env.SERVICEYAR_TEST_DATABASE!=='1'||!['localhost','127.0.0.1'].includes(new URL(base).hostname))throw new Error('Loopback test only');
const f=JSON.parse(readFileSync(process.env.SERVICEYAR_HISTORICAL_FIXTURE,'utf8'));
let cookie='',csrf='';
async function call(path,method='GET',body,status=200){
 const headers={Accept:'application/json'};if(cookie)headers.Cookie=cookie;if(csrf)headers['X-CSRF-Token']=csrf;
 if(body!==undefined)headers['Content-Type']='application/json';
 const r=await fetch(base+path,{method,headers,body:body===undefined?undefined:JSON.stringify(body)});
 if(r.headers.get('set-cookie'))cookie=r.headers.get('set-cookie').split(';')[0];
 const json=await r.json();assert.equal(r.status,status,JSON.stringify(json));return json;
}
await call('/api/v1/auth/login','POST',{username:'preview',password:'Preview-Only-2026!'});
csrf=(await call('/api/v1/auth/me')).data.csrfToken;
const suffix='?agencyId='+f.agency;
const items=[f.student,f.second.student].map(studentId=>({studentId,distanceKm:7,effectiveDate:'2026-10-23',reason:'اصلاح گروهی دو پرونده مستقل'}));
for(const item of items){
 await call('/api/v1/students/'+item.studentId+'/distance-change/archive-evidence'+suffix,'POST',{
 effectiveFrom:'2026-10-23',effectiveTo:'2026-11-06',oldDistanceKm:6,vehicleClass:1,feeSource:'agency',
 reference:'نرخ‌نامه آزمایشی دقیق سه ریال اختلاف',confirmed:true,
 rates:[{distanceKm:6,parentMonthly:6000000,driverMonthly:6000000},{distanceKm:7,parentMonthly:6000003,driverMonthly:6000003}]});
}
const path='/api/v1/students/distance-change-batch/';
const p=(await call(path+'preview'+suffix,'POST',{items})).data;
assert.equal(p.ready,2);assert.equal(p.blocked,0);assert.equal(p.studentDebtDeltaIrr,4);
assert.equal(p.grossDeltaIrr,4);assert.equal(p.deductionsDeltaIrr,1);assert.equal(p.netDeltaIrr,3);
assert.equal((await call(path+'preview'+suffix,'POST',{items:[...items].reverse()})).data.previewFingerprint,p.previewFingerprint);
const req={items,confirmed:true,requestKey:f.key,previewFingerprint:p.previewFingerprint};
assert.equal((await call(path+'apply'+suffix,'POST',{...req,previewFingerprint:'0'.repeat(64)},409)).error.code,'DISTANCE_BATCH_PREVIEW_STALE');
assert.equal((await call(path+'apply'+suffix,'POST',req)).data.applied,2);
assert.equal((await call(path+'apply'+suffix,'POST',req)).data.alreadyApplied,true);
const doc=(await call('/api/v1/operations/payroll-documents/'+f.payroll+suffix)).data;
assert.equal(Number(doc.lines[0].salary),4872000);
assert.equal(doc.finalized_adjustments.length,2);
assert.equal(Number(doc.finalized_adjustments_net_irr),3);
console.log('Two-member batch API and aggregate deduction rounding passed');
