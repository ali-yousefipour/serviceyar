import assert from 'node:assert/strict';
import {readFileSync,writeFileSync,mkdirSync} from 'node:fs';
import {dirname,join} from 'node:path';
import {createRequire} from 'node:module';
const base=process.env.SERVICEYAR_TEST_URL||'http://127.0.0.1:8080';
if(process.env.SERVICEYAR_TEST_DATABASE!=='1'||!['localhost','127.0.0.1'].includes(new URL(base).hostname))
 throw new Error('Loopback test only');
const fixture=JSON.parse(readFileSync(process.env.SERVICEYAR_HISTORICAL_FIXTURE,'utf8'));
const require=createRequire(import.meta.url);
const {chromium}=require(join(process.env.SERVICEYAR_BROWSER_NODE_MODULES,'playwright'));
const out='/tmp/serviceyar-browser-evidence';mkdirSync(out,{recursive:true});
const browser=await chromium.launch({headless:true});
const context=await browser.newContext({viewport:{width:1440,height:1000},locale:'fa-IR',timezoneId:'Asia/Tehran',acceptDownloads:true});
await context.route('**/*',route=>{
 const url=new URL(route.request().url());
 return url.origin===base||url.protocol==='data:'||url.protocol==='blob:'?route.continue():route.abort();
});
const page=await context.newPage();page.setDefaultTimeout(20000);
const errors=[];page.on('pageerror',err=>errors.push(err.message));
try{
 await page.goto(base+'/#login',{waitUntil:'domcontentloaded'});
 await page.locator('#username').fill(fixture.browserUser);
 await page.locator('#password').fill(fixture.browserPassword);
 await page.locator('#loginSubmit').click();
 await page.locator('#app').waitFor({state:'visible'});
 await page.waitForFunction(()=>window.__serviceYarOperationsReady===true);
 // Real report center: server metadata, preview, export and filter invalidation.
 await page.evaluate(()=>location.hash='reports');
 await page.locator('#reportResource').selectOption('students');
 const previewResponse=page.waitForResponse(r=>r.url().includes('/api/v1/reports/preview?'));
 await page.locator('#reportPreview').click();
 const reportResponse=await previewResponse;assert.equal(reportResponse.status(),200);
 const reportData=(await reportResponse.json()).data;
 await page.locator('#reportEngineResult table').waitFor();
 assert.equal(await page.locator('#reportEngineResult tbody tr').count(),reportData.items.length);
 const exportResponse=page.waitForResponse(r=>r.url().includes('/api/v1/reports/download?')&&r.url().includes('format=csv'));
 const downloaded=page.waitForEvent('download');
 await page.locator('[data-export="csv"]').click();
 const exportResult=await exportResponse;assert.equal(exportResult.status(),200);
 const reportFile=await downloaded;assert.ok(reportFile.suggestedFilename().endsWith('.csv'));
 const pdfDownload=page.waitForEvent('download');
 await page.locator('[data-export="pdf"]').click();
 const pdfFile=await pdfDownload;
 assert.ok(pdfFile.suggestedFilename().endsWith('.pdf'));
 const pdfBytes=readFileSync(await pdfFile.path());
 assert.equal(pdfBytes.subarray(0,5).toString(),'%PDF-');
 console.log('Real downloadable PDF report: OK');
 await page.locator('#reportSortDir').selectOption('asc');
 assert.equal(await page.locator('[data-export="csv"]').isDisabled(),true);
 await page.screenshot({path:join(out,'00-report-center.png'),fullPage:true});
 console.log('Real browser report catalog, preview, CSV download and stale filter guard: OK');
 await page.locator('#reportResource').selectOption('trial-balance');
 const trialResponse=page.waitForResponse(r=>r.url().includes('/api/v1/reports/preview?')&&r.url().includes('trial-balance'));
 await page.locator('#reportPreview').click();
 assert.equal((await trialResponse).status(),200);
 await page.locator('#reportEngineResult table').waitFor();
 assert.ok((await page.locator('#reportEngineResult').innerText()).includes('مانده'));
 await page.locator('#classifyReportAccounts').click();
 await page.locator('#reportAccountClassForm').waitFor();
 await page.locator('#closeModal').click();
 await page.locator('#openBankReconcile').click();
 await page.locator('#bankReconcileForm').waitFor();
 await page.locator('#closeModal').click();
 console.log('Financial report center, account classification and bank statement UI: OK');
 await page.locator('#openReportForecast').click();
 await page.locator('#forecastForm').waitFor();
 await page.locator('#forecastAddRow').click();
 assert.equal(await page.locator('#forecastRows tr').count(),2);
 await page.locator('#closeModal').click();
 await page.getByRole('button',{name:'بایگانی همین تصویر گزارش'}).click();
 await page.locator('#reportArchiveForm').waitFor();
 await page.locator('#closeModal').click();
 await page.locator('#reportResource').selectOption('profit-by-school');
 assert.ok(await page.locator('#reportEngineFilters [name=dateFrom]').count());
 console.log('Reporting evidence forecast, archive and cost-center UI: OK');
 const auditResponse=page.waitForResponse(r=>r.url().includes('/api/v1/reports/preview?')&&r.url().includes('resource=fm-15'));
 await page.locator('#openFinancialAudit').click();
 assert.equal((await auditResponse).status(),200);
 await page.locator('#reportEngineResult table').waitFor();
 assert.equal(await page.locator('#reportResource').inputValue(),'fm-15');
 assert.equal(await page.locator('#reportResource optgroup option[value^="fm-"]').count(),15);
 console.log('Financial engine audit center in real Chromium: OK');


 await page.evaluate(()=>location.hash='students');
 const dossierResponse=page.waitForResponse(r=>r.url().includes('/api/v1/reports/preview?')&&r.url().includes('resource=student-dossier'));
 await page.locator('[data-student-dossier="'+fixture.student+'"]').click();
 const dossierResult=await dossierResponse;assert.equal(dossierResult.status(),200);
 const dossier=(await dossierResult.json()).data;
 assert.ok(dossier.items.some(r=>r.section==='identity')&&dossier.items.some(r=>r.section==='service')&&dossier.items.some(r=>r.section==='balance'));
 assert.equal(await page.locator('#reportResource').inputValue(),'student-dossier');
 await page.locator('#reportEngineResult table').waitFor();
 assert.equal(await page.locator('#reportEngineFilters [name=studentId]').inputValue(),String(fixture.student));
 assert.ok(!dossier.items.some(r=>Object.hasOwn(r,'national_code')));
 const dossierExport=await context.request.get(base+'/api/v1/reports/download?resource=student-dossier&studentId='+fixture.student+'&agencyId='+fixture.agency+'&format=xlsx&summaryVersion='+encodeURIComponent(dossier.summaryVersion)+'&columns='+encodeURIComponent(Object.keys(dossier.columns).join(','))+'&sortBy=id&sortDir=desc');
 assert.equal(dossierExport.status(),200);
 console.log('Student dossier direct navigation, restricted identity defaults and full XLSX: OK');
 await page.evaluate(()=>location.hash='students');
 await page.locator('[data-student-distance="'+fixture.student+'"]').click();
 const form=page.locator('#studentDistanceForm');
 await form.locator('[name=distanceKm]').fill('7');
 await form.locator('.solar-input').fill('۱۴۰۵/۰۸/۰۱');
 await form.locator('[name=reason]').fill('اصلاح مستند مسافت در آزمون مرورگر');
 await form.locator('[name=reason]').blur();
 await page.locator('#distanceHistoricalEvidence').waitFor({state:'visible'});
 assert.equal(await form.locator('[name=effectiveDate]').inputValue(),'2026-10-23');
 for(const [name,value] of Object.entries({oldDistanceKm:6,vehicleClass:1,oldParent:6000000,newParent:8000000,oldDriver:6000000,newDriver:8000000}))
  await form.locator('[name='+name+']').fill(String(value));
 await form.locator('[name=feeSource]').selectOption('agency');
 await form.locator('[name=reference]').fill('نرخ‌نامه مصنوعی مستقل شماره ۱');
 await form.locator('[name=reference]').blur();
 // Wait for the debounced manual preview before using the independently
 // confirmed archive button; no API response is mocked.
 await page.locator('#applyDistanceChange').waitFor({state:'visible'});
 await page.locator('#distanceArchiveConsent').check();
 const archived=page.waitForResponse(r=>r.url().includes('/distance-change/archive-evidence')&&r.request().method()==='POST');
 await page.locator('#distanceArchiveEvidence').click();
 assert.equal((await archived).status(),200);
 await page.getByText('منبع محاسبه: نرخ‌نامه مستند بایگانی‌شده شماره',{exact:false}).waitFor();
 await page.getByText('تعدیل مستقل سند قطعی حقوق',{exact:true}).waitFor();
 await page.screenshot({path:join(out,'01-archived-preview.png'),fullPage:true});
 // Confirmed values are visible in Persian. The API still receives ISO and integers.
 const text=await page.locator('#distancePreview').innerText();
 const normalized=text.replace(/[۰-۹]/g,c=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/[,٬]/g,'');
 assert.ok(normalized.includes('812000'),'Preview shows approved historical net adjustment');
 await page.locator('#distanceConsent').check();
 const applied=page.waitForResponse(r=>r.url().includes('/distance-change/apply')&&r.request().method()==='POST');
 await page.locator('#applyDistanceChange').click();
 const response=await applied;assert.equal(response.status(),200);
 const result=await response.json();assert.ok(result.data.changeId>0&&result.data.historical);
 await form.waitFor({state:'detached'});
 await page.locator('[data-student-distance="'+fixture.student+'"]').click();
 await page.locator('#distanceHistory').click();
 await page.getByText('سوابق تغییر مسافت',{exact:true}).waitFor();
 await page.locator('#distancePreview table tbody tr').first().waitFor();
 const historyText=(await page.locator('#distancePreview').innerText()).replace(/[۰-۹]/g,c=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/[,٬]/g,'');
 assert.ok(historyText.includes('1000000'),'History shows the exact parent adjustment');
 await page.screenshot({path:join(out,'02-posted-history.png'),fullPage:true});
 // Create synthetic but real database cash evidence using the manager's scoped API.
 const suffix='?agencyId='+fixture.agency;
 const csrf=await page.evaluate(()=>session.csrfToken);
 async function apiCall(path,body,expected=200){
  const r=body===undefined?await context.request.get(base+path):await context.request.post(base+path,{data:body,headers:{'X-CSRF-Token':csrf}});
  const json=await r.json();assert.equal(r.status(),expected,JSON.stringify(json));return json.data;
 }
 const distanceReport=await apiCall('/api/v1/reports/preview?resource=student-distance-history&agencyId='+fixture.agency+'&studentId='+fixture.student);
 assert.equal(distanceReport.pagination.total,1);
 const historicalChange=distanceReport.items[0];
 assert.equal(Number(historicalChange.old_distance),6);
 assert.equal(Number(historicalChange.new_distance),7);
 assert.equal(Number(historicalChange.parent_delta),1000000);
 assert.equal(Number(historicalChange.payroll_net_delta),812000);
 assert.equal(historicalChange.audit_state,'RECORDED');
 console.log('Student documentary distance report matches actual approved historical correction: OK');
 const docPath='/api/v1/operations/payroll-documents/'+fixture.payroll;
 const doc=await apiCall(docPath+suffix);
 const adj=doc.finalized_adjustments[0];const net=Number(adj.net_delta_irr);
 const date=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Tehran',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
 const debit=await apiCall('/api/v1/accounts'+suffix,{code:'BR-HIST-DR',title:'حساب راننده آزمون'},201);
 const credit=await apiCall('/api/v1/accounts'+suffix,{code:'BR-HIST-BANK',title:'بانک آزمون'},201);
 for(const amount of [Math.floor(net/2),net-Math.floor(net/2)]){
  const cash=await apiCall('/api/v1/driver-payments'+suffix,{driverId:fixture.oldDriver,paymentDate:date,amount,
   referenceNo:'BR-HIST-'+fixture.key+'-'+Math.random().toString(36).slice(2),note:'پرداخت اختصاصی تعدیل تاریخی'},201);
  await apiCall('/api/v1/accounting/post/driver-payments/'+cash.id+suffix,{debitAccountId:Number(debit.id),creditAccountId:Number(credit.id)});
 }
 await page.evaluate(id=>payrollDocument(id),fixture.payroll);
 const button=page.locator('[data-settle-historical="'+adj.id+'"]');
 for(let i=0;i<2;i++){
  await button.click();
  const settle=page.locator('#historicalSettlementForm');
  await settle.locator('[name=source]').selectOption('0');
  await settle.locator('[name=reference]').fill('تطبیق وجه ثبت شده با تعدیل حقوق تاریخی');
  await settle.locator('button[type=submit]').click();
  await page.locator('#historicalSettlementConsent').check();
  await page.screenshot({path:join(out,'03-settlement-preview-'+i+'.png'),fullPage:true});
  const response=page.waitForResponse(r=>r.url().includes('/settlement/apply')&&r.request().method()==='POST');
  await page.locator('#historicalSettlementApply').click();
  assert.equal((await response).status(),200);
  await settle.waitFor({state:'detached'});
 }
 await button.waitFor({state:'detached'});
 const reconciled=await apiCall(docPath+suffix);
 assert.equal(Number(reconciled.finalized_adjustments[0].remaining_irr),0);
 assert.equal(Number(reconciled.finalized_adjustments[0].settled_irr),net);
 await page.screenshot({path:join(out,'04-settlement-completed.png'),fullPage:true});
 const xlsx=await context.request.get(base+'/api/v1/operations/payroll-documents/'+fixture.payroll+'/xlsx?workbookFormat=standard&agencyId='+fixture.agency);
 assert.equal(xlsx.status(),200);
 writeFileSync(join(dirname(process.env.SERVICEYAR_HISTORICAL_FIXTURE),'serviceyar-historical-payroll.xlsx'),await xlsx.body());
 assert.deepEqual(errors,[],'No uncaught browser errors');
 console.log('Real Chromium browser: manager login, RTL/Jalali wizard, archive, preview, confirm, apply, history, settlement and XLSX passed');
}catch(error){
 await page.screenshot({path:join(out,'failure.png'),fullPage:true}).catch(()=>{});
 writeFileSync(join(out,'failure.txt'),String(error)+'\n'+errors.join('\n'));
 throw error;
}finally{await browser.close();}
