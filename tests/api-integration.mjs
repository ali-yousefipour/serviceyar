import assert from 'node:assert/strict';
const base=process.env.SERVICEYAR_TEST_URL||'http://127.0.0.1:8080';
if(process.env.SERVICEYAR_TEST_DATABASE!=='1'||!['127.0.0.1','localhost'].includes(new URL(base).hostname))throw new Error('API tests require explicit test opt-in and a loopback server.');
let cookie='',csrf='',aid=0,checks=0;
async function request(path,{method='GET',body,token=true,status=200,raw=false}={}){
 const headers={Accept:'application/json'};if(cookie)headers.Cookie=cookie;if(csrf&&token)headers['X-CSRF-Token']=csrf;
 const data=body instanceof FormData?body:body===undefined?undefined:JSON.stringify(body);if(data&&!(body instanceof FormData))headers['Content-Type']='application/json';
 const response=await fetch(base+path,{method,headers,body:data});if(response.headers.get('set-cookie'))cookie=response.headers.get('set-cookie').split(';')[0];
 const result=raw?new Uint8Array(await response.arrayBuffer()):await response.json();assert.equal(response.status,status,JSON.stringify(result));checks++;return {response,data:raw?result:result.data,error:result.error};
}
const scoped=path=>path+(path.includes('?')?'&':'?')+'agencyId='+aid;
// API JSON endpoints require an object. Arrays, scalars and malformed JSON
// must fail with 400 before the authentication/domain layer handles them.
for(const invalidBody of ['[]','null','42','"text"','{invalid']){
 const response=await fetch(base+'/api/v1/auth/login',{
  method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:invalidBody
 });
 assert.equal(response.status,400,'Invalid JSON shape must return HTTP 400: '+invalidBody);
 const parsed=await response.json();
 assert.ok(['INVALID_JSON','INVALID_JSON_OBJECT'].includes(parsed?.error?.code),'Missing JSON validation code');
 checks+=2;
}
const guestStatus=(await request('/api/v1/auth/status')).data;
assert.equal(guestStatus.authenticated,false,'Anonymous session check must return 200 with false');checks++;
await request('/api/v1/auth/me',{status:401});
for(const route of ['catalog','preview','download'])await request('/api/v1/reports/'+route+'?resource=students',{status:401});
const remediationRoutes=['preview','apply','preview-batch','apply-batch','basis-preview','basis-apply',
 'historical-rate-preview','historical-rate-apply','historical-assignment-preview','historical-assignment-apply','mixed-preview','mixed-apply'];
for(const route of remediationRoutes)
 await request('/api/v1/operations/payroll/remediation/'+route,{method:'POST',body:{},status:401});
const readiness=(await request('/api/v1/health/ready')).data;
assert.equal(readiness.api,true);assert.equal(readiness.database,true);assert.equal(readiness.payrollRemediation,true);
assert.equal(readiness.financialReconstructionSchema,true);
assert.equal(readiness.financialReconstructionEnabled,true);
assert.equal(readiness.financialReconstructionReady,true);
assert.deepEqual(Object.keys(readiness).sort(),['api','database','payrollRemediation','financialReconstructionSchema','financialReconstructionEnabled','financialReconstructionReady','time'].sort());checks+=7;
const publicOverview=(await request('/api/v1/public/overview')).data;
for(const field of ['agencies','schools','students','drivers','services'])assert.ok(Number.isInteger(publicOverview.counts[field])&&publicOverview.counts[field]>=0,'Public '+field+' must be a nonnegative count');
assert.deepEqual(Object.keys(publicOverview),['counts'],'Public overview must not expose tenant/user information');checks+=6;
await request('/api/v1/auth/login',{method:'POST',body:{username:'preview',password:'Preview-Only-2026!'}});
const me=(await request('/api/v1/auth/me')).data;csrf=me.csrfToken;aid=me.agencies[0].id;
for(const route of remediationRoutes){
 const path=scoped('/api/v1/operations/payroll/remediation/'+route);
 await request(path,{method:'POST',body:{},token:false,status:419});
 await request(path,{method:'POST',body:{},status:422});
}
const activeStatus=(await request('/api/v1/auth/status')).data;
assert.equal(activeStatus.authenticated,true,'Authenticated session status must return true');checks++;

const publicCompanies=(await request('/api/v1/public/companies')).data;
assert.ok(Array.isArray(publicCompanies.companies));checks++;
const publicCompany=(await request('/api/v1/public/company?id='+aid)).data;
assert.equal(Number(publicCompany.id),Number(aid));checks++;
assert.equal(publicCompany.managerMobile,null,'No mobile is configured on the initial test agency');checks++;
await request(scoped('/api/v1/settings'),{method:'PUT',body:{company_ceo_mobile:'09120000122',company_phone:'05138555000'}});
const defaultCompany=(await request('/api/v1/public/company?id='+aid)).data;
assert.equal(defaultCompany.contactType,'mobile');
assert.equal(defaultCompany.contactNumber,'09120000122','Manager mobile is publicly selected by default');
checks+=2;
await request('/api/v1/public/schools?q=x',{status:422});
const publicSchoolEmpty=(await request('/api/v1/public/schools')).data;
assert.deepEqual(publicSchoolEmpty.schools,[]);checks++;
const publicProfile=(await request(scoped('/api/v1/agency/public-profile'))).data;
assert.equal(typeof publicProfile,'object');checks++;
await request(scoped('/api/v1/agency/public-profile'),{method:'PUT',body:{public_contact_type:'mobile',public_manager_name:'مسئول ارتباط عمومی',public_manager_mobile:'09120000123',public_office_address:'نشانی دفتر قابل انتشار'}});
const publishedCompany=(await request('/api/v1/public/company?id='+aid)).data;
assert.equal(publishedCompany.managerMobile,'09120000123');checks++;
await request(scoped('/api/v1/agency/public-profile'),{method:'PUT',body:{public_contact_type:'landline',public_manager_mobile:''}});
const hiddenCompany=(await request('/api/v1/public/company?id='+aid)).data;
assert.equal(hiddenCompany.managerMobile,null,'Landline selection must not expose manager mobile');
assert.equal(hiddenCompany.contactType,'landline');
assert.equal(hiddenCompany.contactNumber,'05138555000');
checks+=3;
const logoResponse=await request(scoped('/api/v1/agency/logo'),{raw:true});
assert.ok(logoResponse.data.length>100,'Company logo must have a fallback image');checks++;
assert.ok(['image/png','image/jpeg','image/webp'].some(type=>(logoResponse.response.headers.get('content-type')||'').startsWith(type)));checks++;
const platformStatus=(await request('/api/v1/admin/platform-settings')).data;
assert.equal(typeof platformStatus.neshanServiceConfigured,'boolean');checks++;
await request(scoped('/api/v1/schools'),{method:'POST',body:{name:'not allowed'},token:false,status:419});
const school=(await request(scoped('/api/v1/schools'),{method:'POST',body:{name:'مدرسه تست HTTP'},status:201})).data;
await request(scoped('/api/v1/students'),{method:'POST',body:{schoolId:school.id,firstName:'نام',lastName:'آزمون',mobile:'bad'},status:422});
const student=(await request(scoped('/api/v1/students'),{method:'POST',body:{schoolId:school.id,firstName:'دانش‌آموز',lastName:'تست HTTP',mobile:'09120000111',monthlyFee:1000,feeSource:'agreed',academicYear:'1405/1406'},status:201})).data;
assert.ok(student.uuid);checks++;
const companyBankAccount=(await request(scoped('/api/v1/accounts'),{method:'POST',body:{code:'HTTP-BANK-'+Date.now(),title:'حساب آزمون شرکت'},status:201})).data;
const ledgerEntry=(await request(scoped('/api/v1/ledger'),{method:'POST',body:{partyType:'student',partyId:student.id,direction:'receipt',amount:12345,entryDate:'2026-11-01',method:'cash',companyAccountId:companyBankAccount.id,referenceNo:'LEDGER-SEARCH-TEST'},status:201})).data;
const ledgerSearch=async filters=>(await request(scoped('/api/v1/ledger?'+new URLSearchParams(filters)))).data.items;
const byName=await ledgerSearch({partySearch:'دانش‌آموز تست HTTP'});
assert.ok(byName.some(row=>Number(row.id)===Number(ledgerEntry.id)));checks++;
assert.equal(byName.find(row=>Number(row.id)===Number(ledgerEntry.id))?.party_name,'دانش‌آموز تست HTTP');checks++;
for(const filters of [{partyType:'student'},{direction:'receipt'},{method:'cash'},{dateFrom:'2026-11-01',dateTo:'2026-11-01'},{amountMin:'12345',amountMax:'12345'},{search:'LEDGER-SEARCH-TEST'}]){
 const rows=await ledgerSearch(filters);assert.ok(rows.some(row=>Number(row.id)===Number(ledgerEntry.id)),JSON.stringify(filters));checks++;
}
for(const filters of [{partySearch:'نام غیرمرتبط قطعی'},{direction:'payment'},{amountMin:'12346'},{dateFrom:'2026-11-02'}]){
 const rows=await ledgerSearch(filters);assert.ok(!rows.some(row=>Number(row.id)===Number(ledgerEntry.id)),JSON.stringify(filters));checks++;
}
await request(scoped('/api/v1/ledger?'+new URLSearchParams({dateFrom:'2026-11-03',dateTo:'2026-11-01'})),{status:422});
await request(scoped('/api/v1/ledger?'+new URLSearchParams({amountMin:'200',amountMax:'100'})),{status:422});

const service=(await request(scoped('/api/v1/services'),{method:'POST',body:{title:'سرویس HTTP',schoolId:school.id,capacity:1,status:'active'},status:201})).data;
const todayTehran=Object.fromEntries(new Intl.DateTimeFormat('en-US',{year:'numeric',month:'2-digit',day:'2-digit',timeZone:'Asia/Tehran'}).formatToParts(new Date()).filter(p=>['year','month','day'].includes(p.type)).map(p=>[p.type,p.value]));
const actualServiceStart=`${todayTehran.year}-${todayTehran.month}-${todayTehran.day}`;
await request(scoped(`/api/v1/services/${service.id}/students`),{method:'POST',body:{studentId:student.id,actualServiceStart,startReason:'تاریخ شروع تأییدشده در تست HTTP'},status:201});
const serviceListPath='/api/v1/services';
const assertServiceIncluded=async filters=>{
 const query=new URLSearchParams(filters);
 const result=(await request(scoped(serviceListPath+'?'+query))).data;
 assert.ok(Array.isArray(result.items),'Service list must return items');checks++;
 assert.ok(result.items.some(row=>Number(row.id)===Number(service.id)),'Expected service absent for '+query);checks++;
};
await assertServiceIncluded({search:'سرویس HTTP'});
await assertServiceIncluded({schoolId:String(school.id)});
await assertServiceIncluded({status:'active'});
await assertServiceIncluded({active:'1'});
await assertServiceIncluded({studentSearch:'دانش‌آموز تست HTTP'});
const emptyServiceSearch=(await request(scoped(serviceListPath+'?search='+encodeURIComponent('no-service-match-987654321')))).data;
assert.ok(emptyServiceSearch.items.every(row=>Number(row.id)!==Number(service.id)));checks++;
const emptySchoolFilter=(await request(scoped(serviceListPath+'?schoolId=99999999'))).data;
assert.ok(emptySchoolFilter.items.every(row=>Number(row.id)!==Number(service.id)));checks++;

assert.equal((await request(scoped(`/api/v1/students/${student.id}`))).data.service_status,'assigned');checks++;
assert.equal((await request(scoped(`/api/v1/services/${service.id}/students`))).data.length,1);checks++;
const serviceFinanceQuery='academicYear=1405-1406&months=9&from=2026-09-23&to=2027-09-22';
const serviceFinance=(await request(scoped('/api/v1/operations/service-finance?'+serviceFinanceQuery))).data;
assert.ok(serviceFinance.items.some(row=>Number(row.student_id)===Number(student.id)&&Number(row.estimated_fee)===9000));checks++;
const studentFinance=(await request(scoped(`/api/v1/students/${student.id}/service-finance?`+serviceFinanceQuery))).data;
assert.equal(Number(studentFinance.totals.estimated_fee),9000);checks++;
const financeExcel=await request(scoped('/api/v1/reports/service-finance.xlsx?'+serviceFinanceQuery),{raw:true});
assert.equal(financeExcel.response.headers.get('content-type'),'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
assert.equal(String.fromCharCode(...financeExcel.data.slice(0,2)),'PK');checks+=2;
await request(scoped(`/api/v1/services/${service.id}/students?studentId=${student.id}`),{method:'DELETE'});
await request(scoped('/api/v1/operations/fees'),{method:'POST',body:{ids:[student.id],mode:'increase',value:50}});
assert.equal(Number((await request(scoped(`/api/v1/students/${student.id}`))).data.monthly_fee),1050);checks++;
await request(scoped('/api/v1/operations/messages'),{method:'POST',body:{recipientType:'student',ids:[student.id],body:'فقط صف آزمایشی؛ ارسال نمی‌شود'},status:201});
const file=new FormData();file.set('file',new Blob(['نام,نام خانوادگی,شماره همراه ولی\nورود,آزمایشی,09120000222\n'],{type:'text/csv'}),'students.csv');
const preview=(await request(scoped('/api/v1/operations/import/preview'),{method:'POST',body:file})).data;
assert.equal(preview.rows.length,1);checks++;
await request(scoped('/api/v1/operations/import'),{method:'POST',body:{schoolId:school.id,rows:preview.rows},status:201});
const excel=await request(scoped(`/api/v1/reports/export?resource=students&schoolId=${school.id}`),{raw:true});assert.equal(excel.response.headers.get('content-type'),'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');assert.equal(String.fromCharCode(...excel.data.slice(0,2)),'PK');checks+=2;
const reportCatalog=(await request(scoped('/api/v1/reports/catalog'))).data;
assert.ok(reportCatalog.some(r=>r.key==='students'&&r.columns.some(c=>c.key==='school_name')));checks++;
const reportQuery=new URLSearchParams({resource:'students',schoolId:String(school.id),columns:'id,first_name,last_name,school_name,monthly_fee',sortBy:'id',sortDir:'asc',limit:'200'});
const reportPreview=(await request(scoped('/api/v1/reports/preview?'+reportQuery))).data;
assert.equal(reportPreview.pagination.total,reportPreview.items.length);
assert.ok(reportPreview.items.some(r=>Number(r.id)===Number(student.id)&&r.school_name===school.name));
assert.equal(typeof reportPreview.totals.monthly_fee,'string');checks+=3;
for(const format of ['xlsx','csv','html']){
 const out=await request(scoped('/api/v1/reports/download?'+reportQuery+'&format='+format),{raw:true});
 assert.equal(Number(out.response.headers.get('content-length')),out.data.length);
 if(format==='xlsx')assert.equal(String.fromCharCode(...out.data.slice(0,2)),'PK');
 else if(format==='csv')assert.equal(new TextDecoder().decode(out.data).trim().split(/\r?\n/).length,reportPreview.pagination.total+1);
 else assert.ok(new TextDecoder().decode(out.data).includes('dir="rtl"'));
 checks+=2;
}
await request(scoped('/api/v1/reports/preview?resource=students&columns=id,agency_id'),{status:422});
await request(scoped('/api/v1/reports/preview?resource=students&sortBy=unknown'),{status:422});
for(const path of ['/operations/dashboard','/operations/schools','/operations/payroll-documents','/integrations/status','/operations/payroll','/operations/ledger','/monitoring/activity','/monitoring/users','/operations/grouping?schoolId='+school.id,'/operations/distances','/integrations/bale/invoices'])await request(scoped('/api/v1'+path));
await request(scoped('/api/v1/integrations/bale/invoices'),{method:'POST',body:{invoiceId:1,chatId:'123'},status:503});
await request('/api/v1/integrations/bale/webhook/fake',{method:'POST',body:{},status:403});
await request(scoped('/api/v1/maps/route'),{method:'POST',body:{studentId:student.id},status:422});
await request(scoped(`/api/v1/services/${service.id}/map`));
await request(scoped('/api/v1/operations/payroll-documents'),{method:'POST',body:{lines:[]},status:422});
await request(scoped('/api/v1/operations/payroll-documents/0/bank'),{status:404});
const payrollDriver=(await request(scoped('/api/v1/drivers'),{method:'POST',body:{firstName:'راننده',lastName:'آزمون اکسل'},status:201})).data;
const payrollPath='/api/v1/operations/payroll-documents';
const payrollDoc=(await request(scoped(payrollPath),{method:'POST',body:{from:'2026-09-23',to:'2026-10-22',lines:[{driverId:payrollDriver.id,amount:900}]},status:201})).data;
const payrollXlsx=scoped(payrollPath+'/'+payrollDoc.id+'/xlsx');
await request(payrollXlsx,{status:422});
const draftWorkbook=await request(payrollXlsx+'&workbookFormat=standard',{raw:true});
assert.equal(draftWorkbook.response.headers.get('content-type'),'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
assert.match(draftWorkbook.response.headers.get('content-disposition'),/payroll-draft-/);
assert.equal(String.fromCharCode(...draftWorkbook.data.slice(0,2)),'PK');checks+=3;
assert.equal((await request(scoped(payrollPath+'/'+payrollDoc.id))).data.status,'draft');checks++;
await request(scoped(payrollPath+'/'+payrollDoc.id+'/bank'),{status:422});
await request(scoped(payrollPath+'/'+payrollDoc.id+'/approve'),{method:'POST'});
const approvedWorkbook=await request(payrollXlsx,{raw:true});
const approvedStandard=await request(payrollXlsx+'&workbookFormat=standard',{raw:true});
assert.match(approvedStandard.response.headers.get('content-disposition'),/payroll-approved-/);
assert.equal(String.fromCharCode(...approvedStandard.data.slice(0,2)),'PK');checks+=2;
assert.equal(approvedWorkbook.response.headers.get('content-type'),'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
assert.equal(String.fromCharCode(...approvedWorkbook.data.slice(0,2)),'PK');checks+=2;
const settingsBefore=(await request(scoped('/api/v1/settings'))).data;
const financialRules={mode:'monthly_distance',baseAmount:100000,perKm:20000,includedKm:2,driverPercent:80};
await request(scoped('/api/v1/settings'),{method:'PUT',body:{finance_rules:{driverPercent:101}},status:422});
await request(scoped('/api/v1/operations/financial-preview'),{method:'POST',body:{rules:financialRules,input:{distanceKm:5}},token:false,status:419});
const unsavedQuote=(await request(scoped('/api/v1/operations/financial-preview'),{method:'POST',body:{rules:financialRules,input:{distanceKm:5}}})).data;assert.equal(unsavedQuote.monthlyFee,160000);checks++;
await request(scoped('/api/v1/settings'),{method:'PUT',body:{finance_rules:financialRules}});
const storedQuote=(await request(scoped('/api/v1/operations/financial-preview'),{method:'POST',body:{input:{distanceKm:5}}})).data;assert.equal(storedQuote.driverNet,128000);checks++;
await request(scoped('/api/v1/settings'),{method:'PUT',body:{finance_rules:settingsBefore.finance_rules||{mode:'monthly_distance'}}});
const tag=Date.now().toString();
const cash=(await request(scoped('/api/v1/accounts'),{method:'POST',body:{code:'C-'+tag,title:'صندوق HTTP'},status:201})).data;
const income=(await request(scoped('/api/v1/accounts'),{method:'POST',body:{code:'I-'+tag,title:'درآمد HTTP'},status:201})).data;
const journal={documentNo:'HTTP-'+tag,documentDate:'2026-10-27',description:'سند آزمایشی HTTP',lines:[{accountId:cash.id,debit:'100.25',credit:'0'},{accountId:income.id,debit:'0',credit:'100.25'}]};
await request(scoped('/api/v1/accounting/journal'),{method:'POST',body:journal,token:false,status:419});
await request(scoped('/api/v1/accounting-documents'),{method:'POST',body:{documentNo:'INVALID-'+tag,documentDate:'2026-10-27',status:'approved',totalAmount:999},status:422});
const journalDoc=(await request(scoped('/api/v1/accounting/journal'),{method:'POST',body:journal,status:201})).data;
assert.equal(journalDoc.lines.length,2);checks++;
await request(scoped('/api/v1/accounting/journal/'+journalDoc.id));
await request(scoped('/api/v1/accounting/journal/'+journalDoc.id),{method:'PUT',body:{...journal,description:'شرح اصلاح‌شده'}});
await request(scoped('/api/v1/accounting/journal/'+journalDoc.id+'/approve'),{method:'POST',body:{},token:false,status:419});
await request(scoped('/api/v1/accounting/journal/'+journalDoc.id+'/approve'),{method:'POST',body:{}});
await request(scoped('/api/v1/accounting-documents/'+journalDoc.id),{method:'PUT',body:{status:'draft',totalAmount:1},status:409});
const statement=(await request(scoped('/api/v1/accounting/statement?accountId='+cash.id))).data;
assert.equal(statement.closing,'100.25');assert.equal(statement.items.length,1);checks+=2;
await request(scoped('/api/v1/accounting/statement?accountId='+cash.id+'&from=2026-02-30'),{status:422});
await request(scoped('/api/v1/accounting/statement?accountId=0'),{status:422});
const statementExcel=await request(scoped('/api/v1/accounting/statement/export?accountId='+cash.id),{raw:true});assert.equal(String.fromCharCode(...statementExcel.data.slice(0,2)),'PK');checks++;
const quickBody={documentNo:'QHTTP-'+tag,documentDate:'2026-10-30',partyType:'students',side:'debit',counterAccountId:income.id,rows:[{partyId:student.id,accountId:cash.id,amount:'15.25'}]};
await request(scoped('/api/v1/accounting/quick'),{method:'POST',body:quickBody,token:false,status:419});
const quickDoc=(await request(scoped('/api/v1/accounting/quick'),{method:'POST',body:quickBody,status:201})).data;assert.equal(quickDoc.total_amount,'15.25');assert.equal(quickDoc.status,'draft');checks+=2;
await request(scoped('/api/v1/accounting/quick'),{method:'POST',body:{...quickBody,documentNo:'QBAD-'+tag,rows:[]},status:422});
const previousDefaults=(await request(scoped('/api/v1/accounting/defaults'))).data;
await request(scoped('/api/v1/accounting/defaults'),{method:'PUT',body:{cash:cash.id},token:false,status:419});
const savedDefaults=(await request(scoped('/api/v1/accounting/defaults'),{method:'PUT',body:{cash:cash.id,serviceIncome:income.id}})).data;assert.equal(savedDefaults.cash,cash.id);checks++;
await request(scoped('/api/v1/accounting/defaults'),{method:'PUT',body:{unknown:1},status:422});
// Do not restore stale seed account IDs: API now correctly rejects inactive or cross-company defaults.
assert(previousDefaults&&typeof previousDefaults==='object');
const chequeBody={bankName:'بانک HTTP',serialNo:'HTTP-'+tag,receivedFrom:'نمونه تست',accountId:cash.id,amount:'500.25',receivedDate:'2026-10-30',dueDate:'2026-11-01'};
await request(scoped('/api/v1/accounting/cheques'),{method:'POST',body:chequeBody,token:false,status:419});
const chequeDoc=(await request(scoped('/api/v1/accounting/cheques'),{method:'POST',body:chequeBody,status:201})).data;assert.equal(chequeDoc.status,'received');checks++;
await request(scoped('/api/v1/accounting/cheques/'+chequeDoc.id));
await request(scoped('/api/v1/accounting/cheques/'+chequeDoc.id+'/transition'),{method:'POST',body:{status:'bounced',date:'2026-11-01',note:'آزمون HTTP'}});
await request(scoped('/api/v1/accounting/cheques/'+chequeDoc.id+'/transition'),{method:'POST',body:{status:'collected',date:'2026-11-01',note:'تکراری'},status:409});
await request(scoped('/api/v1/accounting/cheques/'+chequeDoc.id),{method:'PUT',body:chequeBody,status:409});
await request(scoped('/api/v1/accounting/cheques?status=bounced'));
const chequeXlsx=await request(scoped('/api/v1/reports/export?resource=cheques'),{raw:true});assert.equal(String.fromCharCode(...chequeXlsx.data.slice(0,2)),'PK');checks++;
const managed=(await request(scoped('/api/v1/users'),{method:'POST',body:{username:'managed_'+tag,password:'Temporary-Only-123',role:'operator',firstName:'نمونه'},status:201})).data;
await request('/api/v1/admin/users/'+managed.id);
await request('/api/v1/admin/users/'+managed.id,{method:'PUT',body:{username:managed.username,firstName:'ویرایش‌شده',isActive:1}});
await request('/api/v1/admin/users/'+managed.id+'/password',{method:'POST',body:{password:'Replacement-Only-123',passwordConfirmation:'Replacement-Only-123'},token:false,status:419});
await request('/api/v1/admin/users/'+managed.id+'/password',{method:'POST',body:{password:'Replacement-Only-123',passwordConfirmation:'Replacement-Only-123'}});
await request('/api/v1/auth/password',{method:'POST',body:{currentPassword:'wrong',password:'Never-Applied-123',passwordConfirmation:'Never-Applied-123'},status:422});
await request('/api/v1/auth/logout',{method:'POST'});await request(scoped('/api/v1/students'),{status:401});
await request('/api/v1/auth/login',{method:'POST',body:{username:managed.username,password:'Temporary-Only-123'},status:401});
await request('/api/v1/auth/login',{method:'POST',body:{username:managed.username,password:'Replacement-Only-123'}});
csrf=(await request('/api/v1/auth/me')).data.csrfToken;
await request('/api/v1/admin/users',{status:403});
await request('/api/v1/auth/password',{method:'POST',body:{currentPassword:'Replacement-Only-123',password:'Self-Replacement-123',passwordConfirmation:'Self-Replacement-123'}});
await request('/api/v1/auth/me',{status:401});
console.log(`API integration: ${checks} checks passed. No external provider calls were made.`);
