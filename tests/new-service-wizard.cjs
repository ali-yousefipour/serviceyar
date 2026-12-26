'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync(require('node:path').join(__dirname,'../frontend/assets/operations.js'),'utf8');
const start=source.indexOf('const normalizeAgreed=',source.indexOf('async function newServicePage('));
const end=source.indexOf('const validationIssues=',start);
assert(start>=0&&end>start,'New-service amount validators are missing');
const ctx={form:{elements:{agreedAmountDisplay:{value:'',setCustomValidity(message){this.error=message;}},agreedAmount:{value:''}}},persianDigits:value=>String(value).replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)])};
vm.runInNewContext(source.slice(start,end)+'\nthis.syncAgreed=syncAgreed;this.validAgreed=validAgreed;',ctx);
const agreed=ctx.form.elements.agreedAmountDisplay;
agreed.value='۱٬۲۵۰٬۰۰۰';
assert.equal(ctx.syncAgreed(),true);
assert.equal(ctx.form.elements.agreedAmount.value,'1250000');
assert.equal(agreed.value,'۱٬۲۵۰٬۰۰۰');
for(const bad of ['۱۲٫۵','1,5','-10','۱x۲','۱٬۲۳۴٬۵۶']){
 agreed.value=bad;
 assert.equal(ctx.syncAgreed(),false,'Invalid rial string accepted: '+bad);
 assert.equal(ctx.form.elements.agreedAmount.value,'');
 assert.notEqual(agreed.error,'');
}
agreed.value='۰';assert.equal(ctx.syncAgreed(),true);assert.equal(ctx.form.elements.agreedAmount.value,'0');
assert(source.includes('id="serviceCapacityWarning"'),'Missing capacity feedback');
assert(source.includes("visible=filtered.slice(0,100)"),'Student picker needs render limit');
assert(source.includes('if(chosen.size>=Number(form.elements.capacity.value))'),'Inline student picker needs capacity validation');
const wizard=source.slice(source.indexOf('async function newServicePage('),source.indexOf('/* Agency branded',source.indexOf('async function newServicePage(')));
assert(wizard.includes('id="inlineStudentPicker"')&&wizard.includes('data-inline-add')&&wizard.includes('data-inline-remove'),'Student selection must support inline add and remove');
assert(!wizard.includes("dialog('افزودن دانش‌آموز'"),'New service must not open the legacy student selection modal');
// Exercise the real member modal renderer and click handler, not the old inline scroll implementation.
const memberSource=source.slice(source.indexOf('async function serviceMembers('),source.indexOf('async function downloadFile('));
const runMember=async(service,rows=[],adding=false)=>{
 const nodes=new Map();let markup='',title='',writes=0,dialogs=0;
 const node=id=>{if(!nodes.has(id))nodes.set(id,{isConnected:true,disabled:false,querySelectorAll:()=>[],focus(){},replaceChildren(){},append(){},closest(){return this;},style:{},elements:{studentId:{value:'',replaceChildren(){}},actualServiceStart:{value:''}}});return nodes.get(id);};
 const context={pageToken:1,lookupCache:{},$:id=>id==='modal'?{querySelector:()=>null,querySelectorAll:()=>[]}:id==='assignForm'&&!markup.includes('id="assignForm"')?null:id==='syServiceAddStudent'&&!markup.includes('id="syServiceAddStudent"')?null:node(id),
 api:async url=>url.endsWith('/students')?rows:service,scoped:x=>x,can:()=>true,number:String,percent:String,esc:String,person:()=>'',km:String,serviceAcademicMonths:()=>9,simpleTable:()=>'',notify:()=>{},confirm:()=>false,write:async()=>{writes++;},dialog:(t,m)=>{title=t;markup=m;dialogs++;},setTimeout:()=>0,clearTimeout:()=>{},Intl,Date,URLSearchParams,Option:function(){},console};
 const actualStartPermissions=source.slice(source.indexOf('function canReviewActualServiceStart('),source.indexOf('// Dedicated entry point:'));
 vm.runInNewContext(actualStartPermissions+'\n'+memberSource+'\nthis.serviceMembers=serviceMembers;',context);
 await context.serviceMembers(1,null,undefined,adding);
 return {markup,title,nodes,context,get writes(){return writes;},get dialogs(){return dialogs;},get currentMarkup(){return markup;}};
};
async function checkMemberModal(){
 const service={id:1,title:'Test',capacity:4,is_active:1,status:'active'};
 const list=await runMember(service);
 assert(list.markup.includes('id="syServiceAddStudent"'),'Available seats must expose add action');
 assert(!list.markup.includes('id="assignForm"'),'Member list must not contain inline assignment form');
 await list.nodes.get('syServiceAddStudent').onclick();
 assert(list.currentMarkup.includes('id="assignForm"'),'Add action must open dedicated assignment modal');
 assert(list.currentMarkup.includes('form="assignForm" id="syAssignSubmit"'),'Dedicated modal must expose submit action');
 const inactive=await runMember({...service,is_active:0});
 assert(inactive.markup.includes('id="syServiceAddStudent"'),'Inactive service must expose activation path');
 await inactive.nodes.get('syServiceAddStudent').onclick();
 assert.equal(inactive.writes,0,'Activation must not proceed without consent');
 const full=await runMember({...service,capacity:1},[{id:1,monthly_fee:0}]);
 assert(/id="syServiceAddStudent"\s+disabled/.test(full.markup),'Full service must disable add action');
 assert(full.markup.includes('data-member-actual-start="1"'),'Existing member must expose service start correction');
 const resumed=await runMember(service,[{id:2,actual_service_end:'2026-09-24',monthly_fee:0}]);
 assert(!/id="syServiceAddStudent"\s+disabled/.test(resumed.markup),'Historical ended period must not consume current capacity');
}
checkMemberModal().catch(err=>{console.error(err);process.exitCode=1;});
assert(source.includes('const liveRows=rows.filter(r=>!r.actual_service_end)')&&source.includes("Number(service.capacity)-liveRows.length"),'Available seats must exclude ended historical periods and derive from current service capacity');
assert(wizard.includes('id="editServiceVehicle"'),'Missing selected vehicle editor');
assert(wizard.includes("formResource('vehicles',vehicleId,")&&wizard.includes('driverVehicleCache.set(vehicleId,updated)'),'Vehicle editor must reload saved vehicle');
assert(wizard.includes('driverId!==selectedId')&&wizard.includes('selectDriver(driver);'),'Vehicle refresh must guard driver changes and synchronize capacity');
assert(!/name="actualServiceStart" required/.test(wizard),'An empty service has no student start date to require');
assert(wizard.includes('form.elements.actualServiceStart.required=chosen.size>0')&&wizard.includes('form.elements.startReason.required=chosen.size>0'),'Start date and evidence are required exactly when initial students are selected');
assert(wizard.includes("if(chosen.size&&!form.elements.actualServiceStart.value)"),'Initial student allocation still requires a real start date');
assert(wizard.includes('سرویس خالی')&&wizard.includes('بعداً'),'The wizard explains empty-service creation and later transfer');
assert(!memberSource.includes('form.elements.actualServiceStart.value=now'),'Data entry time must not be prefilled as service start');
console.log('New-service wizard financial, actual service start and capacity checks passed');
