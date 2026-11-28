'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const code=fs.readFileSync(path.join(__dirname,'../frontend/assets/payroll-discrepancy-wizard.js'),'utf8');
async function scenario(reason,vehicleId,expected,allow=true){
  let nodes=new Map(),opened=null,navigated=null,refreshed=null;
  const window={};
  const document={getElementById:id=>nodes.get(id)||null};
  vm.runInNewContext(code,{window,document});
  const group={key:'g',serviceId:11,driverId:22,reasonCode:reason,students:[{id:33}]};
  const plan={resolved:false,action:reason==='DRIVER_BASE_MONTHLY_REQUIRED'?'review_rate':'review_vehicle',
    service:{vehicle_id:vehicleId,driver_first_name:vehicleId===null?null:'Driver'},students:[{id:33,first_name:'A',last_name:'B'}]};
  const app={
    isCurrent:()=>true,write:async()=>plan,esc:String,number:String,
    dialog:(_title,html)=>{
      nodes=new Map();
      for(const m of html.matchAll(/id="([^"]+)"/g)){
        if(['syRemediationCards','syRemediationSearch'].includes(m[1]))continue;
        nodes.set(m[1],{checked:true,value:'33',textContent:'',hidden:false});
      }
    },
    closeDialog:()=>nodes.clear(),notify:()=>{},recheck:()=>{},
    canEditCorrection:()=>allow,
    openCorrection:async(resource,id,onSaved)=>{opened={resource,id,onSaved};return true;},
    refreshWizard:async key=>{refreshed=key;},navigate:target=>{navigated=target;}
  };
  window.ServiceYarPayrollRemediationWizard.open([group],{from:'2026-11-22',to:'2026-12-21'},app);
  for(let i=0;i<5;i++)await nodes.get('syRemediationNext').onclick();
  if(expected){
    assert.equal(opened.resource,expected[0]);assert.equal(opened.id,expected[1]);
    assert.equal(navigated,null);assert.equal(refreshed,null);
    await opened.onSaved();assert.equal(refreshed,'g');
  }else{assert.equal(opened,null);assert.ok(navigated);assert.equal(refreshed,null);}
}
(async()=>{
 await scenario('DRIVER_VEHICLE_MISSING',null,['drivers',22]);
 await scenario('DRIVER_VEHICLE_INACTIVE',44,['vehicles',44]);
 await scenario('VEHICLE_CLASS_MISSING',44,['vehicles',44]);
 await scenario('VEHICLE_CLASS_INVALID',44,['vehicles',44]);
 await scenario('DRIVER_BASE_MONTHLY_REQUIRED',44,['students',33]);
 await scenario('VEHICLE_CLASS_MISSING',44,null,false);
 await scenario('INVALID_DRIVER_ASSIGNMENT',44,['drivers',22]);
 await scenario('INVALID_DRIVER_ASSIGNMENT',null,['services',11]);
 await scenario('DUPLICATE_ACTIVE_SERVICE_ASSIGNMENT',44,['service-members',11]);
 console.log('Embedded payroll correction editor routing and refresh: 9 scenarios passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
