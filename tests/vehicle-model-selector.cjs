const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const source=fs.readFileSync(path.join(__dirname,'../frontend/assets/operations.js'),'utf8');
const picker=fs.readFileSync(path.join(__dirname,'../frontend/assets/vehicle-model-picker.js'),'utf8');
const app=fs.readFileSync(path.join(__dirname,'../frontend/assets/app.js'),'utf8');
const portal=fs.readFileSync(path.join(__dirname,'../frontend/assets/portal.js'),'utf8');
const payroll=fs.readFileSync(path.join(__dirname,'../frontend/assets/payroll-discrepancy-wizard.js'),'utf8');
const sepand=fs.readFileSync(path.join(__dirname,'../frontend/assets/sepand-admin.js'),'utf8');
const classes=fs.readFileSync(path.join(__dirname,'../frontend/assets/vehicle-class-admin.js'),'utf8');
const script=source.slice(source.indexOf('const persianDigits='),source.indexOf('const year='));
assert(script.includes('function iranPlate(value)'),'Plate renderer must be available');
const context=vm.createContext({window:{},esc:v=>String(v).replace(/&/g,'&amp;').replace(/"/g,'&quot;')});
const {iranPlate:render,iranPlateText:plateText}=vm.runInContext(script+';({iranPlate,iranPlateText})',context);
for(const number of ['۴۲-۶۴۷ط۵۹','42ط647-59','42-647ط59']){
 const result=render(number);
 assert(result.includes('iran-plate-main'),number+' must render as full Iranian plate');
 assert(result.includes('iran-plate-region'),number+' must include Iran region segment');
 assert(result.includes('۶۴۷'),number+' must preserve three middle digits');
}
for(const number of ['۴۲-۶۴۷ط۵۹','42ط647-59','42-647ط59','٤٢-٦٤٧ط٥٩'])
 assert.equal(plateText(number),'۴۲ ط ۶۴۷ ـ ایران ۵۹',number+' must display in Persian Iranian-plate order');
assert.equal(context.window.serviceYarIranPlateText('42ط647-59'),'۴۲ ط ۶۴۷ ـ ایران ۵۹','Shared plate formatter must be exposed to portal and admin panels');
const displayContext=vm.runInNewContext(app.slice(app.indexOf('const persianDisplay='),app.indexOf('\nlet session='))+';persianDisplay');
assert.equal(displayContext('123 ٤٥٦'),'۱۲۳ ۴۵۶','Administrative grids localize visible Latin and Arabic numerals without changing underlying IDs');
assert(picker.includes("input.setAttribute('role','combobox')"),'Vehicle picker should be searchable combobox');
assert(picker.includes('classSelect.value=String(item.vehicleClass)'),'Model selection must suggest its approved class');
assert(picker.includes("classSelect.addEventListener('change'"),'Operator should be able to change recommended class');
assert(source.includes('name="vehicleModel"'),'Service creation must expose vehicle selector');
assert(source.includes('name="vehicleClass"'),'Service creation must expose editable class');
assert(source.includes("if(key==='vehicles'){"),'Vehicle mobile layout exists');
assert(app.includes('serviceYarIranPlateText')&&portal.includes('plateText=value=>window.serviceYarIranPlateText'),'Main selectors and parent/driver portal format plates consistently');
assert(payroll.includes('serviceYarIranPlateText')&&sepand.includes('serviceYarIranPlateText')&&classes.includes('serviceYarIranPlateText'),'Payroll, Sepand and vehicle-class panels share the Iranian plate formatter');
assert(source.includes('iranPlateText(row.requested_plate)')&&source.includes('iranPlate(r.vehicle_plate)'),'Vehicle request history and service details format plates');
console.log('Vehicle model picker and Persian/Iranian plate variants: OK');
