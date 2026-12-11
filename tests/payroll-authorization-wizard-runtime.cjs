'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
async function run(stale=false){
 let nodes,html,refresh=0;const calls=[];const window={};
 const document={getElementById:id=>nodes.get(id)||null};
 vm.runInNewContext(fs.readFileSync('frontend/assets/payroll-discrepancy-wizard.js','utf8'),{window,document});
 const app={isCurrent:()=>true,esc:String,number:String,notify:()=>{},closeDialog:()=>{},
  refreshWizard:async()=>refresh++,navigate:()=>assert.fail('Unrelated navigation'),
  dialog:(_,body)=>{html=body;nodes=new Map();for(const m of body.matchAll(/id="([^"]+)"/g)){
   if(['syRemediationCards','syRemediationSearch'].includes(m[1]))continue;
   nodes.set(m[1],{value:'',checked:false,hidden:false,textContent:''});}},
  write:async(url,payload)=>{calls.push({url,payload});
   if(url.endsWith('/authorization-diagnose'))return {readOnly:true,drivers:[{driverId:7,driverName:'Test driver',basisReference:'source-document-9',changes:[{field:'referenceEarned',before:100,after:101}],canReconfirm:true}]};
   if(url.endsWith('/authorization-preview'))return {verified:true,previewVersion:'token',explanation:'preserve gross',changes:[{field:'activeDays',before:30,after:29}],grossRials:100,deductionsRials:20,netRials:80,paidRials:0,balanceRials:80};
   if(url.endsWith('/authorization-apply')){if(stale)throw new Error('stale evidence');return {updated:true};}
   return {resolved:false,action:'manual_review',students:[],service:{}};
  }};
 window.ServiceYarPayrollRemediationWizard.open([{key:'a',serviceId:11,driverId:7,reasonCode:'AUTHORIZED_PAYROLL_BASIS_STALE'}],{from:'2026-10-23',to:'2026-11-21'},app);
 const next=()=>nodes.get('syRemediationNext').onclick();
 await nodes.get('syAuthorizationDiagnose').onclick();
 assert.match(html,/سهم مرجع دانش‌آموز/);assert.match(html,/Test driver/);assert.match(html,/source-document-9/);
 assert.match(html,/به معنی بازیابی یا تطبیق محتوای سند نیست/);
 assert.equal(calls.length,1);assert.ok(calls[0].url.endsWith('/authorization-diagnose'));
 await next();await next();
 await next();assert.equal(calls.length,2,'Missing evidence must not request preview');
 nodes.get('syAuthorizationReason').value='documented reconfirmation';
 await next();assert.match(html,/preserve gross/);assert.match(html,/روزهای فعال/);
 assert.equal(calls.at(-1).payload.driverId,7);
 await next();await next();assert.equal(calls.length,3,'Unchecked confirmation must not apply');
 nodes.get('syRemediationConfirm').checked=true;await next();
 assert.equal(calls.at(-1).payload.previewVersion,'token');
 assert.equal(calls.at(-1).payload.confirmed,true);
 assert.equal(refresh,stale?0:1);
 if(stale){assert.ok(nodes.has('syAuthorizationReason'));assert.match(nodes.get('syRemediationError').textContent,/stale/);}
}
(async()=>{await run();await run(true);console.log('Authorization wizard evidence, preview, confirmation and stale recovery: OK');})();
