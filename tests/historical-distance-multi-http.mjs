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
const suffix='?agencyId='+f.agency,path='/api/v1/students/'+f.student+'/distance-change/';
const request={distanceKm:7,effectiveDate:'2026-10-23',reason:'اصلاح چندبازه‌ای مسافت با حفظ کلاس ثبت شده'};
const expected=[
 ['2026-10-23','2026-10-29',1,6000000,8000000],
 ['2026-10-30','2026-11-06',2,9000000,12000000]
];
for(const [from,to,vehicleClass,oldRate,newRate] of expected){
 const blocked=(await call(path+'preview'+suffix,'POST',request,409)).error;
 assert.equal(blocked.code,'DISTANCE_MULTI_TARIFF_ARCHIVES_REQUIRED');
 assert.equal(blocked.reasonCode,'MISSING_ARCHIVE');
 assert.equal(blocked.from,from);assert.equal(blocked.last,to);
 assert.equal(blocked.vehicleClass,vehicleClass);assert.equal(blocked.oldDriver,oldRate);
 const wrong={effectiveFrom:from,effectiveTo:to,oldDistanceKm:6,vehicleClass,
  feeSource:'agency',reference:'مستند مصنوعی نامعتبر کلاس '+vehicleClass,confirmed:true,
  rates:[{distanceKm:6,parentMonthly:1,driverMonthly:1},{distanceKm:7,parentMonthly:newRate,driverMonthly:newRate}]};
 assert.equal((await call(path+'archive-evidence'+suffix,'POST',wrong,409)).error.code,'HISTORICAL_TARIFF_ARCHIVE_CONFLICT');
 await call(path+'archive-evidence'+suffix,'POST',{effectiveFrom:from,effectiveTo:to,oldDistanceKm:6,vehicleClass,
  feeSource:'agency',reference:'مستند مصنوعی نرخ تاریخی کلاس '+vehicleClass,confirmed:true,
  rates:[{distanceKm:6,parentMonthly:oldRate,driverMonthly:oldRate},{distanceKm:7,parentMonthly:newRate,driverMonthly:newRate}]});
}
const p=(await call(path+'preview'+suffix,'POST',request)).data;
assert.equal(p.historicalSegments.length,2);
assert.deepEqual(p.historicalSegments.map(r=>[r.vehicleClass,r.oldParent,r.newParent,r.parentDeltaIrr,r.grossIrr]),
 [[1,6000000,8000000,466667,1866667],[2,9000000,12000000,800000,3200000]]);
assert.equal(p.adjustmentIrr,1266667);
assert.deepEqual(p.finalizedPayrollAdjustments.map(r=>[r.oldMemberGrossIrr,r.newMemberGrossIrr,r.grossDeltaIrr,r.deductionsDeltaIrr,r.netDeltaIrr]),
 [[3800000,5066667,1266667,238133,1028534]]);
const saved=(await call(path+'apply'+suffix,'POST',{...request,confirmed:true,requestKey:f.key,previewFingerprint:p.previewFingerprint})).data;
assert.ok(saved.historical&&saved.runId>0);
const proof=(await call('/api/v1/reports/financial-audit/runs/'+saved.runId+suffix)).data;
assert.ok(['MATCHED','ALLOWED_ROUNDING'].includes(proof.audit_state),JSON.stringify(proof));
assert.equal(proof.rows.length,2);
assert.ok(proof.rows.every(row=>row.gross_difference==='0'&&row.parent_difference==='0'));
console.log('Financial audit: actual multi-rate largest-remainder allocation and parent delta conservation: OK');

const e=(await call('/api/v1/operations/payroll'+suffix+'&from=2026-10-23&to=2026-11-21&calculationMode=assignment_estimate')).data;
const driver=e.items.find(x=>Number(x.id)===f.oldDriver);const target=e.items.find(x=>Number(x.id)===f.newDriver);
assert.equal(Number(driver.gross_earned),5066667);
assert.equal(Number(target.gross_earned),Math.round(Number(f.before.student[0].driver_base_monthly)/2));
const doc=(await call('/api/v1/operations/payroll-documents/'+f.payroll+suffix)).data;
assert.equal(Number(doc.lines[0].salary),3085600);assert.equal(Number(doc.finalized_adjustments_net_irr),1028534);
const invoice=(await call('/api/v1/invoices/'+f.invoice+suffix)).data;
assert.equal(Number(invoice.effective_amount),92066667);
const report=(await call('/api/v1/operations/financial-reconciliation'+suffix+'&academicYear=1405-1406')).data;
const issue=report.items.find(x=>Number(x.student_id)===f.student);
assert.ok(issue);assert.equal(issue.expected,null);assert.equal(Number(issue.invoice_total),92066667);
assert.equal(Number(issue.contracts[0].effective_amount),92066667);
console.log('Multi-rate historical HTTP: archive per signed class, exact preview, immutable apply and payroll estimate passed');
