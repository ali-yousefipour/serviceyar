'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
async function run(stale=false){
 let nodes,html,refresh=0;const calls=[],window={};
 const document={getElementById:id=>nodes.get(id)||null};
 vm.runInNewContext(fs.readFileSync('frontend/assets/payroll-discrepancy-wizard.js','utf8'),{window,document});
 const app={isCurrent:()=>true,esc:String,number:String,notify:()=>{},closeDialog:()=>{},
  refreshWizard:async()=>refresh++,dialog:(_,body)=>{html=body;nodes=new Map();for(const m of body.matchAll(/id="([^"]+)"/g)){
   if(['syRemediationCards','syRemediationSearch'].includes(m[1]))continue;
   nodes.set(m[1],{value:'',checked:false,hidden:false,textContent:''});}},
  write:async(url,payload)=>{calls.push({url,payload});
   if(url.endsWith('dated-tariff-preview'))return {verified:true,previewVersion:'token',effectiveFrom:'2026-10-23',explanation:'dated source-aware policy',drivers:[{driverId:7,driverName:'Driver',beforeGrossRials:200,grossRials:100,deductionsRials:0,netRials:100,paidRials:10,balanceRials:90}]};
   if(stale)throw new Error('stale preview');return {updated:true};}};
 window.ServiceYarPayrollRemediationWizard.open([{key:'a',serviceId:11,driverId:7,reasonCode:'AUTHORIZED_PAYROLL_BASIS_STALE'}],{from:'2026-10-23',to:'2026-11-21'},app);
 assert.ok(html.indexOf('aria-label="محاسبه تاریخ‌دار تعرفه"')<html.indexOf('id="syRemediationCards"'));
 assert.match(html,/بررسی موردی و حفظ ناخالص قبلی/);
 await nodes.get('syDatedPolicyPreview').onclick();assert.equal(calls.length,0);
 nodes.get('syDatedPolicyReason').value='approved dated calculation';await nodes.get('syDatedPolicyPreview').onclick();
 assert.match(html,/dated source-aware policy/);assert.match(html,/Driver/);assert.equal(calls.length,1);
 await nodes.get('syDatedPolicyApply').onclick();assert.equal(calls.length,1);
 nodes.get('syDatedPolicyConfirm').checked=true;await nodes.get('syDatedPolicyApply').onclick();
 assert.equal(calls[1].payload.confirmed,true);assert.equal(calls[1].payload.previewVersion,'token');
 assert.equal(refresh,stale?0:1);
 if(stale){assert.ok(nodes.has('syDatedPolicyPreview'));assert.match(nodes.get('syRemediationError').textContent,/stale/);}
}
(async()=>{await run();await run(true);console.log('Dated payroll wizard: documentary reason, full preview, explicit confirmation, stale recovery: OK');})();
