'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const code=fs.readFileSync(path.join(__dirname,'../frontend/assets/payroll-discrepancy-wizard.js'),'utf8');
const period={from:'2026-11-22',to:'2026-12-21'};
const groups=[
 {key:'date',serviceId:11,driverId:22,reasonCode:'HISTORICAL_SERVICE_DAYS_UNVERIFIED',students:[{id:33}]},
 {key:'basis',serviceId:12,driverId:22,reasonCode:'DRIVER_BASE_MONTHLY_REQUIRED',students:[{id:34}]}
];
let nodes=new Map(),cards=[],activeHtml='',calls=[],refreshed=null,failApply=true;
const window={confirm:()=>true};
const document={getElementById:id=>nodes.get(id)||null,querySelectorAll:()=>[]};
vm.runInNewContext(code,{window,document});
const app={
 isCurrent:()=>true,esc:String,number:String,canQueueCorrections:()=>true,canRepairBasis:()=>true,canEditCorrection:()=>true,
 dialog:(_title,html)=>{
  activeHtml=html;nodes=new Map();cards=[];
  for(const m of html.matchAll(/data-issue-index="(\d+)"/g))cards.push({dataset:{issueIndex:m[1]},setAttribute:()=>{},style:{},textContent:'group'});
  for(const m of html.matchAll(/id="([^"]+)"/g)){
   const id=m[1];const values={syRemediationStudent:html.includes('value="34"')?'34':'33',
    syRemediationDate:'2026-11-25',syRemediationReason:'Verified documentary evidence',syBasisAmount:'1000000'};
   nodes.set(id,{value:values[id]||'',checked:false,hidden:true,textContent:'',querySelectorAll:selector=>selector==='[data-issue-index]'?cards:[]});
  }
 },
 closeDialog:()=>nodes.clear(),notify:()=>{},refreshWizard:async key=>{refreshed=key;},
 write:async(route,body)=>{
  calls.push({route,body:JSON.parse(JSON.stringify(body))});
  if(route.endsWith('/mixed-preview'))return {batchPreviewVersion:'m'.repeat(64),items:body.items,
   health:{summary:{blocking:1}},financialImpactVerified:true,driverEstimates:[{driverName:'Driver',verified:true,grossRials:1900000,netRials:1750000,before:{verified:false}}]};
  if(route.endsWith('/mixed-apply')){
   if(failApply){failApply=false;throw new Error('Stale evidence');}
   return {updated:true};
  }
  if(route.endsWith('/basis-preview'))return {previewVersion:'b'.repeat(64),newMonthlyIrr:1000000,parentMonthlyIrr:1200000};
  if(route.endsWith('/preview')){
   const date=body.reasonCode===groups[0].reasonCode;
   return {action:date?'document_actual_start':'review_rate',resolved:false,
    students:[{id:date?33:34,first_name:'Student',last_name:date?'A':'B'}],
    basisQuotes:date?{}:{34:{available:true,suggestedMonthlyIrr:null,parentMonthlyIrr:1200000}},
    ...(body.studentId?{previewVersion:'a'.repeat(64),preview:{studentId:body.studentId,actualServiceStart:body.actualServiceStart}}:{})};
  }
  throw new Error('Unexpected route '+route);
 }
};
const click=async id=>{assert.ok(nodes.get(id),id+' missing');await nodes.get(id).onclick();};
(async()=>{
 window.ServiceYarPayrollRemediationWizard.open(groups,period,app);
 for(let i=0;i<4;i++)await click('syRemediationNext');
 await click('syQueueAdd');
 assert.ok(nodes.get('syQueueReview'));
 // Select second conflict group, prepare its proposal and add without writing.
 await cards[1].onclick();
 for(let i=0;i<3;i++)await click('syRemediationNext');
 await click('syQueueAdd');
 assert.equal(calls.filter(c=>c.route.endsWith('apply')).length,0);
 await click('syQueueReview');
 assert.ok(activeHtml.includes('2026-11-25')&&activeHtml.includes('1000000'));
 await click('syMixedNext');
 assert.ok(activeHtml.includes('1900000')&&activeHtml.includes('1750000')&&activeHtml.includes('مبلغ قبل از اصلاح')&&activeHtml.includes('هنوز مغایرت وجود دارد'));
 assert.ok(nodes.get('syMixedConfirm'));
 await click('syMixedNext');
 assert.equal(calls.filter(c=>c.route.endsWith('mixed-apply')).length,0,'Confirmation must be explicit');
 nodes.get('syMixedConfirm').checked=true;await click('syMixedNext');
 assert.ok(nodes.get('syMixedNext')&&activeHtml.includes('Student A')&&activeHtml.includes('Student B'),'Failed apply must keep queue');
 await click('syMixedNext');
 nodes.get('syMixedConfirm').checked=true;await click('syMixedNext');
 const writes=calls.filter(c=>c.route.endsWith('mixed-apply'));
 assert.equal(writes.length,2);
 assert.deepEqual(writes[1].body.items.map(i=>i.reasonCode),groups.map(g=>g.reasonCode));
 assert.equal(writes[1].body.confirmed,true);
 assert.equal(writes[1].body.batchPreviewVersion,'m'.repeat(64));
 assert.equal(refreshed,'basis');
 console.log('Mixed payroll queue runtime: two groups, review, explicit consent, retry and refresh passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
