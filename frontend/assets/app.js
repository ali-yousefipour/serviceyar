const $=id=>document.getElementById(id);
let session=null, agencies=[], currentAgency=null;
function isPlatformAdminSession(){return Boolean(session?.roles?.includes('super_admin')&&!session?.impersonation)}
function syncSessionAgencyContext(){
 agencies=Array.isArray(session?.agencies)?session.agencies:[];
 if(session?.impersonation){
  currentAgency=agencies.find(a=>Number(a.id)===Number(session.impersonation.agencyId))||null;
  if(!currentAgency)throw new Error('شرکت انتخاب‌شده برای ورود نیابتی در دسترس حساب کاربر مقصد نیست.');
  return;
 }
 if(isPlatformAdminSession()){currentAgency=null;return;}
 currentAgency=agencies[0]||null;
 if(!currentAgency)throw new Error('شرکت فعالی برای کاربر تعریف نشده است.');
}
const resources={
 schools:['مدارس',['name','code','schoolType','managerName','phone','region']],
 students:['دانش‌آموزان',['firstName','lastName','nationalCode','grade','mobile','schoolId']],
 drivers:['رانندگان',['firstName','lastName','nationalCode','mobile','status','rating','vehicleId']],
 vehicles:['خودروها',['plate','ownerName','model','capacity']],
 services:['سرویس‌ها',['title','code','schoolId','driverId','capacity','status']],
 packs:['بسته‌ها',['title','status','capacity']], contracts:['قراردادها',['title','contractNo','partyType','amount','status']],
 'driver-work':['کارکرد رانندگان',['driverId','workDate','serviceId','amount','status']],
 'driver-payments':['پرداخت رانندگان',['driverId','paymentDate','amount','referenceNo']],
 'school-charges':['بدهی مدارس',['schoolId','title','amount','dueDate','status']],
 'service-charges':['بدهی سرویس‌ها',['serviceId','title','amount','dueDate','status']],
 invoices:['فاکتورها',['title','partyType','amount','status','issueDate','dueDate']],
 payments:['پرداخت‌ها',['invoiceId','amount','paymentDate','method','referenceNo']],
 accounts:['حساب‌ها',['code','title','parentId','isActive']],
 'accounting-documents':['اسناد حسابداری',['documentNo','documentDate','description','status','totalAmount']],
 wallets:['کیف پول',['ownerType','ownerId','balance']],
 messages:['پیام‌ها',['channel','recipientType','subject','body','status']],
 'driver-changes':['تغییر راننده',['serviceId','oldDriverId','newDriverId','status','reason']]
};
const nav=[
 ['dashboard','داشبورد'],['schools','مدارس'],['students','دانش‌آموزان'],['drivers','رانندگان'],['vehicles','خودروها'],['services','سرویس‌ها'],
 ['packs','بسته‌ها'],['contracts','قراردادها'],['driver-work','کارکرد'],['driver-payments','پرداخت رانندگان'],['school-charges','بدهی مدارس'],
 ['service-charges','بدهی سرویس‌ها'],['invoices','فاکتورها'],['payments','پرداخت‌ها'],['accounts','حسابداری'],['messages','پیام‌ها'],
 ['driver-changes','تغییر راننده'],['reports','گزارش‌ها'],['organization','گزارش سازمانی'],['settings','تنظیمات'],['companies','تنظیمات سامانه']
];
const titles=Object.fromEntries(nav);titles.admin='تنظیمات سامانه';
// The public website does not need the large operations module. Load it once
// after authentication and BEFORE rendering the private/admin UI, preserving
// classic global function overrides declared by operations.js.
let operationsModulePromise=null;
function ensureOperationsModule(){
 if(operationsModulePromise)return operationsModulePromise;
 operationsModulePromise=new Promise((resolve,reject)=>{
  const loading=window.ServiceYarLoading?.begin('در حال آماده‌سازی پنل مدیریتی…',{immediate:true});
  const script=document.createElement('script');
  const appScript=document.querySelector('script[src*="/assets/app.js"]');
  const version=appScript?new URL(appScript.src,location.href).searchParams.get('v'):null;
  script.src='/assets/operations.js'+(version?'?v='+encodeURIComponent(version):'');
  script.async=true;
  script.onload=()=>{loading?.finish();window.__serviceYarOperationsReady=true;window.dispatchEvent(new Event('serviceyar:operations-ready'));resolve();};
  script.onerror=()=>{
   loading?.finish();script.remove();operationsModulePromise=null;
   reject(new Error('بارگذاری بخش عملیاتی سامانه ناموفق بود. اتصال شبکه را بررسی و دوباره تلاش کنید.'));
  };
  document.head.append(script);
 });
 return operationsModulePromise;
}

async function api(url,options={}){
 const {loading=true,...requestOptions}=options;
 const path=String(url);
 const label=path.includes('/auth/')?'در حال بررسی نشست و دسترسی…':path.includes('/reports/')?'در حال آماده‌سازی گزارش…':path.includes('school-statement')?'در حال آماده‌سازی صورت‌وضعیت…':path.includes('/payroll')?'در حال آماده‌سازی اطلاعات حقوق رانندگان…':path.includes('/operations/import')?'در حال بررسی فایل دانش‌آموزان…':path.includes('/dashboard')||path.includes('/overview')?'در حال بارگذاری داشبورد…':'در حال دریافت یا ثبت اطلاعات…';
 const task=loading?window.ServiceYarLoading?.begin(label):null;
 try{
  const headers={Accept:'application/json',...(requestOptions.body?{'Content-Type':'application/json'}:{}),...(requestOptions.headers||{})};
  const r=await fetch(url,{...requestOptions,credentials:'same-origin',headers});
  const d=await r.json().catch(()=>({}));
  if(!r.ok||!d.ok){
   const message=d?.error?.message||(r.status===401?'نشست معتبر نیست یا ورود انجام نشده است.':r.status===419?'توکن امنیتی منقضی شده است؛ صفحه را تازه‌سازی و دوباره وارد شوید.':r.status>=500?'خطای سرور یا پایگاه داده؛ وضعیت مهاجرت‌های دیتابیس بررسی شود.':'پاسخ نامعتبر از سرور');
   const error=new Error(message);
   error.status=r.status;
   error.code=d?.error?.code;
   error.details=d?.error;
   throw error;
  }
  return d.data;
 }finally{task?.finish();}
}
function val(row,f){if(row[f]!==undefined)return row[f];const snake=f.replace(/[A-Z]/g,m=>'_'+m.toLowerCase());return row[snake]??''}
function esc(v){return String(v??'').replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]))}
const iconPaths={dashboard:'<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="13" width="7" height="8" rx="1.5"/>',schools:'<path d="m3 10 9-7 9 7"/><path d="M5 9v11h14V9M9 20v-6h6v6"/>',students:'<circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6M18 14a5 5 0 0 1 3 4v2"/>',drivers:'<circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/>',vehicles:'<path d="m5 11 2-5h10l2 5M3 11h18v7H3zM6 18v2m12-2v2"/><circle cx="7" cy="15" r="1"/><circle cx="17" cy="15" r="1"/>',services:'<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M7 6V4h10v2M7 19v2m10-2v2M3 12h18"/>',packs:'<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 12 9 5 9-5M3 16l9 5 9-5M12 13v8"/>',contracts:'<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6M8 13h8M8 17h8"/>','driver-work':'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>','driver-payments':'<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h3"/>','school-charges':'<path d="M12 3v18M17 7H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>','service-charges':'<path d="M12 3v18M17 7H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',invoices:'<path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/><path d="M9 8h6M9 12h6"/>',payments:'<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M8 15h4"/>',accounts:'<path d="M3 7h18M5 3h14v18H5zM8 11h8M8 15h5"/>',messages:'<path d="M21 11.5a8.5 8.5 0 0 1-12.4 7.6L3 21l1.9-5.1A8.5 8.5 0 1 1 21 11.5Z"/>','driver-changes':'<path d="M4 7h13l-3-3M20 17H7l3 3M17 4l3 3-3 3M7 14l-3 3 3 3"/>',reports:'<path d="M4 19V5M4 19h17"/><path d="m7 15 4-4 3 2 5-6"/>',settings:'<circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.6.9L16 20.5h-2.8l-.3-1.8a8 8 0 0 1-1.8-.8l-1.6.7-1.4-2.4 1.4-1.2a7 7 0 0 1 0-1.9l-1.4-1.2 1.4-2.4 1.7.7a8 8 0 0 1 1.6-.9l.3-1.8H16l.3 1.8a8 8 0 0 1 1.8.8l1.6-.7 1.4 2.4-1.4 1.2a7 7 0 0 1-.3 2Z"/>'};
Object.assign(iconPaths,{
 dashboard:'<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="11" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="18" width="7" height="3" rx="1.5"/>',
 schools:'<path d="m2 9 10-6 10 6-10 6Z"/><path d="M6 12v6c4 3 8 3 12 0v-6M22 9v8"/>',
 drivers:'<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3"/><path d="M3 12h6m6 0h6m-9 3v6"/>',
 services:'<rect x="5" y="3" width="14" height="17" rx="3"/><path d="M5 10h14M8 20v2m8-2v2M9 6h6"/><circle cx="9" cy="15" r="1"/><circle cx="15" cy="15" r="1"/>',
 company:'<path d="M5 21V7l7-4 7 4v14M3 21h18M9 8h1m4 0h1M9 12h1m4 0h1m-5 9v-5h4v5"/>',
 accounts:'<path d="M3 10h18L12 3ZM5 10v8m5-8v8m4-8v8m5-8v8M3 21h18"/>',
 reports:'<path d="M4 3v18h17M8 16v-4m5 4V8m5 8V5"/>'
});
const samarMenuPaths={
 dashboard:'M3 3h8v8H3zM13 3h8v5h-8zM3 13h8v8H3zM13 10h8v11h-8z',
 schools:'M12 3 1 9l11 6 9-4.91V17h2V9L12 3zm-7 10v4l7 4 7-4v-4l-7 4-7-4z',
 students:'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm0 2c-4.42 0-8 2.24-8 5v2h16v-2c0-2.76-3.58-5-8-5z',
 drivers:'M5 5h14l3 8v7h-2v-2H4v2H2v-7l3-8zm1.4 2L5 11h14l-1.4-4H6.4zM6 13a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm12 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z',
 services:'M6 7h11V4l5 4-5 4V9H6v4H4V7h2zm12 10H7v3l-5-4 5-4v3h11v-4h2v6z',
 accounts:'M4 2h16a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm1 5v2h6V7H5zm10-2-1.4 1.4L15 8l-1.4 1.6L15 11l1.5-1.6L18 11l1.4-1.4L18 8l1.4-1.6L18 5l-1.5 1.6L15 5zM7 13v2H5v2h2v2h2v-2h2v-2H9v-2H7zm7 1v2h5v-2h-5zm0 3v2h5v-2h-5z',
 reports:'M3 2h14a2 2 0 0 1 2 2v2H7v12H3a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm6 6h12a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V10a2 2 0 0 1 2-2zm1 3v2h10v-2H10zm0 4v2h3v-2h-3zm5 0v2h5v-2h-5z'
};
const samarMenuAliases={'schools/new':'schools','students/new':'students','previous-students':'students','services/new':'services','accounting-documents':'accounts','installments':'accounts','finance-report':'reports','school-report':'reports','vehicles':'drivers'};
function samarMenuIcon(key){
 const path=samarMenuPaths[samarMenuAliases[key]||key];
 return path?`<svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor" fill-rule="evenodd"><path d="${path}"/></svg>`:navIcon(key.split('/')[0]);
}
function navIcon(key){return `<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">${iconPaths[key]||iconPaths.dashboard}</svg>`}
function renderAgencySelector(){const wrap=$('agencyPickerWrap'),select=$('agencySelect');if(!wrap||!select)return;const locked=Boolean(session?.impersonation)||isPlatformAdminSession();if(locked){wrap.hidden=true;select.disabled=true;select.replaceChildren();return;}select.disabled=false;const canSwitch=(agencies||[]).length>1;wrap.hidden=!canSwitch;select.innerHTML=(agencies||[]).map(a=>`<option value="${esc(a.id)}">${esc(a.name)}${Number(a.is_active)===0?' (غیرفعال)':''}</option>`).join('');if(currentAgency)select.value=String(currentAgency.id);}
function renderNav(){ renderAgencySelector(); const perms=session?.permissions||[];const access={dashboard:'dashboard.view',schools:'schools.view',students:'students.view',drivers:'drivers.view',vehicles:'services.view',services:'services.view',packs:'services.view',contracts:'finance.view','driver-work':'finance.view','driver-payments':'finance.view','school-charges':'finance.view','service-charges':'finance.view',invoices:'finance.view',payments:'finance.view',accounts:'finance.view','accounting-documents':'finance.view',wallets:'finance.view',messages:'messages.manage','driver-changes':'services.manage',reports:'reports.view',settings:'settings.view'};const visible=nav.filter(([k])=>k==='organization'?isPlatformAdminSession()||(!session?.impersonation&&['reports.view','students.view','schools.view','drivers.view','services.view'].every(p=>perms.includes(p))):k==='companies'?session?.roles?.includes('super_admin'):session?.roles?.includes('super_admin')||perms.includes(access[k]));$('nav').innerHTML=visible.map(([k,t])=>`<a class="nav" href="#${k}" data-page="${k}">${navIcon(k)}<span>${t}</span></a>`).join('') }
function render(){let key=location.hash.slice(1)||'dashboard';if(key==='admin')key='companies';if(!titles[key])key='dashboard';document.querySelectorAll('.nav').forEach(x=>x.classList.toggle('active',x.dataset.page===key));$('pageTitle').textContent=titles[key]; if(key==='dashboard')dashboard();else if(key==='companies')companiesPage();else if(key==='organization')organizationPage();else if(resources[key])resourcePage(key);else if(key==='settings')settingsPage();else reportsPage()}
async function dashboard(){
 $('content').innerHTML='<div class="loading">در حال دریافت آمار و اطلاعات داشبورد...</div>';
 try{
  if(session?.roles?.includes('super_admin')){
   const d=await api('/api/v1/admin/overview'),c=d.counts||{},items=[['agencies','شرکت‌ها'],['users','کاربران'],['schools','مدارس'],['students','دانش‌آموزان'],['drivers','رانندگان'],['vehicles','خودروها'],['services','سرویس‌ها']],max=Math.max(1,...items.map(([k])=>Number(c[k]||0)));
   $('content').innerHTML='<section class="welcome"><h2>داشبورد مدیریتی سرویس‌یار</h2><p>نمای کلی آمار سامانه؛ تعریف شرکت‌ها و تخصیص کاربران در بخش «تنظیمات سامانه» انجام می‌شود.</p></section><div class="stats">'+items.map(([k,t])=>'<article><span>'+t+'</span><strong>'+Number(c[k]||0).toLocaleString('fa-IR')+'</strong><small>کل سامانه</small></article>').join('')+'</div><section class="panel"><h2>مقایسه اطلاعات ثبت‌شده</h2><div class="dashboard-bars">'+items.map(([k,t])=>'<div class="dashboard-bar-row"><div class="dashboard-bar-label"><span>'+t+'</span><b>'+Number(c[k]||0).toLocaleString('fa-IR')+'</b></div><div class="dashboard-bar-track"><span style="width:'+Math.max(Number(c[k]||0)>0?2:0,Math.round(Number(c[k]||0)/max*100))+'%"></span></div></div>').join('')+'</div></section>';
   return;
  }
  if(!currentAgency){$('content').innerHTML='<div class="error">برای این حساب، شرکت فعالی تعریف نشده است.</div>';return}
  const d=await api('/api/v1/dashboard/summary');
  $('content').innerHTML='<section class="welcome"><h2>نمای کلی شرکت '+esc(currentAgency?.name||'')+'</h2><p>آمار عملیاتی در محدوده دسترسی فعلی.</p></section><div class="stats">'+[['schools','مدارس'],['students','دانش‌آموزان'],['drivers','رانندگان'],['services','سرویس‌ها']].map(([k,t])=>'<article><span>'+t+'</span><strong>'+Number(d.counts?.[k]??0).toLocaleString('fa-IR')+'</strong><small>تعداد فعال</small></article>').join('')+'</div><section class="panel"><h2>خلاصه عملیاتی</h2><div class="rows"><div><span>شرکت فعال</span><b>'+esc(currentAgency?.name||'—')+'</b></div><div><span>وضعیت نشست</span><b class="ok">معتبر</b></div></div></section>';
 }catch(e){if(requestToken===pageToken)$('content').innerHTML='<div class="error">'+esc(e.message)+'</div>'}
}
const driverSelections=new Set();
async function resourcePage(key){
 if(!currentAgency){$('content').innerHTML='<div class="error">ابتدا شرکت فعال را انتخاب کنید.</div>';return}
 const [title]=resources[key];
 if(key==='drivers')driverSelections.clear();
 $('content').innerHTML=`<section class="toolbar"><div><h2>${title}</h2><p>فهرست، جست‌وجو و مدیریت اطلاعات شرکت.</p></div><div class="filters"><button class="primary" id="addBtn">ثبت جدید</button>${key==='drivers'?'<button id="bulkDriversBtn" type="button">عملیات گروهی</button>':''}</div></section><section class="panel"><div class="filters"><input id="search" placeholder="جست‌وجو..." autocomplete="off"><button id="searchBtn">جست‌وجو</button></div>${key==='drivers'?'<div id="driverSelectionCount" aria-live="polite"></div>':''}<div id="table"><div class="loading">در حال دریافت...</div></div></section><div id="modal"></div>`;
 $('searchBtn').onkeydown=e=>{if(e.key==='Enter')loadResource(key)};
 $('searchBtn').onclick=()=>loadResource(key);
 $('addBtn').onclick=()=>formResource(key,null);
 if(key==='drivers')$('bulkDriversBtn').onclick=bulkDriverDialog;
 await loadResource(key);
}
function driverSelectionLabel(){
 const el=$('driverSelectionCount');
 if(el)el.textContent=driverSelections.size.toLocaleString('fa-IR')+' راننده انتخاب شده (انتخاب‌ها هنگام جست‌وجو و تغییر صفحه حفظ می‌شوند)';
}
function bulkDriverDialog(){
 if(!driverSelections.size){alert('ابتدا رانندگان موردنظر را انتخاب کنید.');return}
 $('modal').innerHTML=`<div class="modal-backdrop"><div class="modal-card" role="dialog" aria-modal="true" aria-label="عملیات گروهی رانندگان"><h2>عملیات گروهی رانندگان</h2><p>${driverSelections.size.toLocaleString('fa-IR')} راننده انتخاب شده است.</p><div class="filters"><button type="button" id="bulkEnable" class="primary">فعال‌سازی گروهی</button><button type="button" id="bulkDisable" class="danger">غیرفعال‌سازی گروهی</button><button type="button" id="bulkClose">انصراف</button></div></div></div>`;
 $('bulkClose').onclick=()=>$('modal').innerHTML='';
 $('bulkEnable').onclick=()=>applyDriverBulk(true);
 $('bulkDisable').onclick=()=>applyDriverBulk(false);
}
async function applyDriverBulk(active){
 const ids=[...driverSelections];
 if(!ids.length)return;
 if(!confirm(`آیا از ${active?'فعال‌سازی':'غیرفعال‌سازی'} ${ids.length.toLocaleString('fa-IR')} راننده اطمینان دارید؟`))return;
 const enable=$('bulkEnable'),disable=$('bulkDisable');enable.disabled=true;disable.disabled=true;
 try{
  const result=await api('/api/v1/drivers/bulk-status?agencyId='+currentAgency.id,{method:'POST',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify({ids,active})});
  driverSelections.clear();$('modal').innerHTML='';
  await loadResource('drivers');
  alert(`عملیات انجام شد. ${Number(result.changed).toLocaleString('fa-IR')} راننده تغییر وضعیت یافت.`);
 }catch(e){alert(e.message);enable.disabled=false;disable.disabled=false}
}
async function loadResource(key){
 try{
  const d=await api('/api/v1/'+key+'?agencyId='+currentAgency.id+'&search='+encodeURIComponent($('search')?.value||''));
  const [,fields]=resources[key],drivers=key==='drivers';
  $('table').innerHTML=d.items.length?`<div class="table-wrap"><table><thead><tr>${drivers?'<th><input type="checkbox" id="driverSelectAll" aria-label="انتخاب همه رانندگان این صفحه"></th>':''}<th>#</th>${fields.map(f=>`<th>${esc(f)}</th>`).join('')}${drivers?'<th>وضعیت</th>':''}<th>عملیات</th></tr></thead><tbody>${d.items.map(row=>`<tr>${drivers?`<td><input type="checkbox" class="driver-select" data-id="${Number(row.id)}" aria-label="انتخاب راننده ${esc(val(row,'firstName'))} ${esc(val(row,'lastName'))}" ${driverSelections.has(Number(row.id))?'checked':''}></td>`:''}<td>${row.id}</td>${fields.map(f=>`<td>${esc(val(row,f))}</td>`).join('')}${drivers?`<td>${Number(val(row,'isActive'))===1?'فعال':'غیرفعال'}</td>`:''}<td><button class="link" data-edit="${row.id}">ویرایش</button><button class="link danger" data-del="${row.id}">غیرفعال</button></td></tr>`).join('')}</tbody></table></div><div class="pager">صفحه ${d.pagination.page} از ${d.pagination.pages} — ${d.pagination.total} رکورد</div>`:'<div class="empty">رکوردی یافت نشد.</div>';
  document.querySelectorAll('[data-edit]').forEach(b=>b.onclick=()=>formResource(key,Number(b.dataset.edit)));
  document.querySelectorAll('[data-del]').forEach(b=>b.onclick=async()=>{if(!confirm('این رکورد غیرفعال شود؟'))return;try{await api('/api/v1/'+key+'/'+b.dataset.del+'?agencyId='+currentAgency.id,{method:'DELETE',headers:{'X-CSRF-Token':session.csrfToken}});driverSelections.delete(Number(b.dataset.del));await loadResource(key)}catch(e){alert(e.message)}});
  if(drivers){
   const boxes=[...document.querySelectorAll('.driver-select')],all=$('driverSelectAll');
   boxes.forEach(b=>b.onchange=()=>{const id=Number(b.dataset.id);b.checked?driverSelections.add(id):driverSelections.delete(id);all.checked=boxes.every(x=>x.checked);driverSelectionLabel()});
   all.checked=boxes.every(b=>b.checked);
   all.onchange=()=>{boxes.forEach(b=>{b.checked=all.checked;const id=Number(b.dataset.id);all.checked?driverSelections.add(id):driverSelections.delete(id)});driverSelectionLabel()};
   driverSelectionLabel();
  }
 }catch(e){$('table').innerHTML='<div class="error">'+esc(e.message)+'</div>'}
}
async function formResource(key,id){const [title,fields]=resources[key];let row={};if(id){const d=await api('/api/v1/'+key+'?agencyId='+currentAgency.id);row=d.items.find(x=>Number(x.id)===id)||{}}$('modal').innerHTML=`<div class="modal-backdrop"><form class="modal" id="editForm"><div class="modal-head"><h3>${id?'ویرایش':'ثبت'} ${title}</h3><button type="button" id="closeModal">×</button></div><div class="form-grid">${fields.map(f=>`<label>${f}<input name="${f}" value="${esc(val(row,f))}"></label>`).join('')}</div><button class="primary">ذخیره</button><div id="formError" class="error" hidden></div></form></div>`;$('closeModal').onclick=()=>$('modal').innerHTML='';$('editForm').onsubmit=async e=>{e.preventDefault();const b=Object.fromEntries(new FormData(e.target).entries());try{await api('/api/v1/'+key+(id?'/'+id:''),{method:id?'PUT':'POST',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify(b)});$('modal').innerHTML='';loadResource(key)}catch(x){$('formError').textContent=x.message;$('formError').hidden=false}}}

async function companiesPage(){
 const requestToken=pageToken;
 if(!session?.roles?.includes('super_admin')){$('content').innerHTML='<div class="error">دسترسی به تنظیمات سامانه مجاز نیست.</div>';return}
 $('content').innerHTML='<div class="loading">در حال دریافت شرکت‌ها و کاربران...</div>';
 try{
  const d=await api('/api/v1/admin/overview');
  if(requestToken!==pageToken)return;
  const rows=(d.agencies||[]).map(a=>'<tr><td>'+esc(a.id)+'</td><td>'+esc(a.name)+'</td><td>'+esc(a.code||'—')+'</td><td>'+esc(a.manager_name||'—')+'</td><td>'+esc(a.office_phone||'—')+'</td><td>'+esc(a.office_address||'—')+'</td><td>'+(a.latitude!=null&&a.longitude!=null?esc(Number(a.latitude).toFixed(6)+' ، '+Number(a.longitude).toFixed(6)):'ثبت نشده')+'</td><td><span class="'+(Number(a.is_active)===1?'status-active':'status-inactive')+'">'+(Number(a.is_active)===1?'فعال':'غیرفعال')+'</span></td><td><button class="link" data-company-edit="'+esc(a.id)+'">ویرایش</button><button class="link" data-company-users="'+esc(a.id)+'">تعیین کاربران</button>'+(Number(a.is_active)===1?'<button class="link danger" data-company-disable="'+esc(a.id)+'">غیرفعال‌سازی</button>':'')+'</td></tr>').join('');
  $('content').innerHTML='<section class="welcome"><h2>تنظیمات سامانه</h2><p>تعریف و مدیریت شرکت‌ها و تعیین کاربران هر شرکت.</p></section><section class="panel"><div class="toolbar"><div><h2>مدیریت شرکت‌ها</h2><p>برای حفظ سوابق، حذف به‌صورت غیرفعال‌سازی انجام می‌شود.</p></div><button class="primary" id="newCompanyBtn">تعریف شرکت جدید</button></div><div class="table-wrap"><table><thead><tr><th>شناسه</th><th>نام شرکت</th><th>کد شرکت</th><th>نام مدیر</th><th>تلفن دفتر</th><th>نشانی</th><th>مختصات جغرافیایی</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>'+(rows||'<tr><td colspan="9">شرکتی ثبت نشده است.</td></tr>')+'</tbody></table></div><div id="companyEditor"></div></section><section class="panel"><div class="toolbar"><div><h2>کاربران سامانه</h2><p class="muted">می‌توانید حساب جدید بسازید یا کاربران موجود را به شرکت‌ها تخصیص دهید.</p></div><button class="primary" id="newUserBtn" >ایجاد کاربر جدید</button></div><div class="table-wrap"><table><thead><tr><th>نام کاربری</th><th>نام</th><th>نقش</th><th>شرکت‌های مرتبط</th><th>وضعیت</th></tr></thead><tbody>'+(d.users||[]).map(u=>'<tr><td>'+esc(u.username)+'</td><td>'+esc(((u.first_name||'')+' '+(u.last_name||'')).trim()||'—')+'</td><td>'+esc(u.roles||'بدون نقش')+'</td><td>'+esc(u.agencies||'بدون شرکت')+'</td><td>'+(Number(u.is_active)===1?'فعال':'غیرفعال')+'</td></tr>').join('')+'</tbody></table></div></section>';
  const companyPanel=$('newCompanyBtn').closest('section'),allCompanies=d.agencies||[];
  companyPanel.classList.add('sy-admin-agency-panel');
  companyPanel.querySelector('.table-wrap')?.classList.add('sy-agency-table-scroll');
  const fa=n=>Number(n).toLocaleString('fa-IR');
  const activeCount=allCompanies.filter(a=>Number(a.is_active)===1).length;
  const summary=document.createElement('div');summary.className='sy-agency-kpis';
  summary.innerHTML=[['کل شرکت‌ها',allCompanies.length],['شرکت‌های فعال',activeCount],['شرکت‌های غیرفعال',allCompanies.length-activeCount]].map(([label,value])=>'<article><span>'+label+'</span><strong>'+fa(value)+'</strong></article>').join('');
  companyPanel.querySelector('.toolbar').after(summary);
  const filters=document.createElement('div');filters.className='sy-agency-controls';
  filters.innerHTML='<label>جستجو<input id="syAgencySearch" type="search" placeholder="نام شرکت، مدیر، کد یا نشانی"></label><label>وضعیت<select id="syAgencyStatus"><option value="all">همه شرکت‌ها</option><option value="active">فعال</option><option value="inactive">غیرفعال</option></select></label><button type="button" id="syAgencyExcel">خروجی Excel</button><button type="button" id="syAgencyPrint">چاپ فهرست</button>';
  summary.after(filters);
  const count=document.createElement('p');count.className='sy-agency-result-count';filters.after(count);
  const table=companyPanel.querySelector('table');table.classList.add('sy-agency-data-table');
  const trs=[...table.querySelectorAll('tbody tr')];
  trs.forEach((tr,i)=>{
   const agency=allCompanies[i];if(!agency)return;
   tr.dataset.status=Number(agency.is_active)===1?'active':'inactive';
   tr.dataset.query=[agency.name,agency.code,agency.sepand_national_id,agency.manager_name,agency.office_phone,agency.office_address].join(' ').replace(/[ي]/g,'ی').replace(/[ك]/g,'ک').toLowerCase();
   if(agency.sepand_national_id&&tr.cells[1]){
    const line=document.createElement('small');line.className='sy-agency-sepand-id';line.textContent='شناسه ملی سپند: '+String(agency.sepand_national_id).replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
    tr.cells[1].append(line);
   }
   if(tr.cells[0])tr.cells[0].textContent=fa(agency.id);
   for(const cell of [...tr.cells].slice(1,8)){
    if(!cell)continue;
    const walker=document.createTreeWalker(cell,NodeFilter.SHOW_TEXT);
    while(walker.nextNode())walker.currentNode.nodeValue=walker.currentNode.nodeValue.replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
   }

   if(tr.dataset.status==='inactive'){
    const button=document.createElement('button');button.type='button';button.className='sy-agency-activate';button.textContent='فعال‌سازی مجدد';
    tr.lastElementChild?.append(button);
    button.onclick=async()=>{
     if(!confirm('شرکت «'+agency.name+'» دوباره فعال شود؟'))return;
     button.disabled=true;
     try{await api('/api/v1/admin/agencies/'+agency.id+'/activate',{method:'POST',headers:{'X-CSRF-Token':session.csrfToken}});await companiesPage();}
     catch(error){alert(error.message);button.disabled=false;}
    };
   }
  });
  const search=filters.querySelector('#syAgencySearch'),status=filters.querySelector('#syAgencyStatus');
  const refresh=()=>{
   const term=search.value.trim().replace(/[ي]/g,'ی').replace(/[ك]/g,'ک').toLowerCase();
   let shown=0;
   for(const tr of trs){const visible=(!term||tr.dataset.query?.includes(term))&&(status.value==='all'||status.value===tr.dataset.status);tr.hidden=!visible;if(visible)shown++;}
   count.textContent='نمایش '+fa(shown)+' از '+fa(allCompanies.length)+' شرکت';
  };
  search.oninput=refresh;status.onchange=refresh;refresh();
  filters.querySelector('#syAgencyExcel').onclick=async event=>{
   const button=event.currentTarget;button.disabled=true;
   try{
    const url='/api/v1/admin/agencies/export.xlsx?'+new URLSearchParams({search:search.value.trim(),status:status.value});
    await window.ServiceYarLoading.download(url,'serviceyar-agencies.xlsx');
   }catch(error){alert(error.message);}finally{button.disabled=false;}
  };
  filters.querySelector('#syAgencyPrint').onclick=()=>{
   const win=window.open('','_blank','width=1100,height=800');
   if(!win){alert('باز شدن پنجره چاپ مسدود است.');return;}
   const safe=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
   const selected=trs.filter(tr=>!tr.hidden);
   const headers=['ردیف','شرکت','کد','مدیر','تلفن','نشانی','موقعیت','وضعیت'];
   const body=selected.map((tr,i)=>'<tr><td>'+fa(i+1)+'</td>'+[1,2,3,4,5,6,7].map(j=>'<td>'+safe(tr.cells[j]?.textContent?.trim())+'</td>').join('')+'</tr>').join('');
   win.document.open();win.document.write('<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><title>شرکت‌های سرویس‌یار</title><style>@page{size:A4 landscape;margin:12mm}body{font:12px Tahoma;color:#153b2c}h1{font-size:21px}table{border-collapse:collapse;width:100%;font-size:10px}th,td{border:1px solid #c7d9cf;padding:7px;text-align:right}th{background:#145d3d;color:#fff}tr:nth-child(even){background:#f0f7f3}thead{display:table-header-group}tr{break-inside:avoid}</style></head><body><h1>سرویس‌یار | گزارش شرکت‌ها</h1><p>تعداد: '+fa(selected.length)+'</p><table><thead><tr>'+headers.map(h=>'<th>'+h+'</th>').join('')+'</tr></thead><tbody>'+body+'</tbody></table></body></html>');win.document.close();win.focus();win.addEventListener('load',()=>win.print(),{once:true});
  };
  $('newCompanyBtn').onclick=()=>companyForm(null);
  $('newUserBtn').onclick=()=>newUserForm(d.agencies||[],d.roles||[]);
  function newUserForm(companyList,roleList){
   const box=$('companyEditor'),activeCompanies=companyList.filter(a=>Number(a.is_active)===1);
   const availableRoles=roleList.filter(r=>r.name!=='super_admin');
   if(!activeCompanies.length){box.innerHTML='<div class="error">برای ایجاد کاربر ابتدا یک شرکت فعال ایجاد کنید.</div>';return}
   if(!availableRoles.length){box.innerHTML='<div class="error">هیچ نقش قابل تخصیصی در سامانه تعریف نشده است.</div>';return}
   box.innerHTML='<form id="newUserForm" class="company-editor"><h3>ایجاد کاربر جدید</h3><p class="muted">حساب جدید به شرکت انتخاب‌شده متصل می‌شود. رمز عبور باید حداقل ۸ نویسه باشد.</p><div class="form-grid"><label>شرکت<input type="hidden" name="agencyId"><select name="agencySelect" required>'+activeCompanies.map(a=>'<option value="'+esc(a.id)+'">'+esc(a.name)+'</option>').join('')+'</select></label><label>نام کاربری<input name="username" required maxlength="100" autocomplete="off"></label><label>نام<input name="firstName" maxlength="100"></label><label>نام خانوادگی<input name="lastName" maxlength="100"></label><label>رمز عبور اولیه<input name="password" type="password" required minlength="8" autocomplete="new-password"></label><label>نقش کاربر<select name="role" required>'+availableRoles.map(r=>'<option value="'+esc(r.name)+'">'+esc(r.title||r.name)+'</option>').join('')+'</select></label></div><div class="toolbar"><button class="primary">ایجاد حساب کاربری</button><button type="button" class="secondary" id="cancelNewUser">انصراف</button></div><div id="newUserError" class="error" hidden></div></form>';
   const form=$('newUserForm');form.elements.agencyId.value=activeCompanies[0].id;
   form.elements.agencySelect.onchange=()=>form.elements.agencyId.value=form.elements.agencySelect.value;
   $('cancelNewUser').onclick=()=>box.innerHTML='';
   form.onsubmit=async e=>{e.preventDefault();const f=Object.fromEntries(new FormData(form).entries());delete f.agencySelect;const agencyId=f.agencyId;delete f.agencyId;try{await api('/api/v1/users?agencyId='+encodeURIComponent(agencyId),{method:'POST',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify(f)});await companiesPage();await companyUsers(agencyId)}catch(err){$('newUserError').textContent=err.message;$('newUserError').hidden=false}};
   box.scrollIntoView({behavior:'smooth',block:'nearest'});
  }
  document.querySelectorAll('[data-company-edit]').forEach(b=>b.onclick=()=>companyForm((d.agencies||[]).find(a=>String(a.id)===b.dataset.companyEdit)));
  document.querySelectorAll('[data-company-users]').forEach(b=>b.onclick=()=>companyUsers(b.dataset.companyUsers));
  document.querySelectorAll('[data-company-disable]').forEach(b=>b.onclick=async()=>{const a=(d.agencies||[]).find(x=>String(x.id)===b.dataset.companyDisable);if(!a||!confirm('شرکت «'+a.name+'» غیرفعال شود؟ سوابق آن حذف نمی‌شود.'))return;try{await api('/api/v1/agencies/'+a.id,{method:'DELETE',headers:{'X-CSRF-Token':session.csrfToken}});await companiesPage()}catch(e){alert(e.message)}});
  function companyForm(company){
   const box=$('companyEditor'),editing=!!company;
   box.innerHTML='<form id="companyForm" class="company-editor"><h3>'+(editing?'ویرایش شرکت':'تعریف شرکت جدید')+'</h3><div class="form-grid"><label>نام شرکت<input name="name" required maxlength="255" value="'+esc(company?.name||'')+'"></label><label>کد شرکت<input name="code" maxlength="50" value="'+esc(company?.code||'')+'"></label><label>شناسه ملی شرکت در سپند (۱۱ رقم)<input name="sepandNationalId" inputmode="numeric" maxlength="11" pattern="[0-9۰-۹]{11}" placeholder="مثلاً ۱۰۳۸۰۳۶۴۱۶۰" value="'+esc(company?.sepand_national_id||'')+'"><small>برای تطبیق دقیق گزارش رانندگان و خودروهای سپند استفاده می‌شود. فقط ادمین کل مجاز به تغییر است.</small></label><label>شناسه شهر (اختیاری)<input name="cityId" type="number" min="1" value="'+esc(company?.city_id||'')+'"></label><label>نام مدیر شرکت<input name="company_manager_name" maxlength="150" value="'+esc(company?.manager_name||'')+'"></label><label>شماره همراه مدیر<input name="company_ceo_mobile" inputmode="tel" maxlength="25" value="'+esc(company?.manager_mobile||'')+'"></label><label>تلفن دفتر<input name="company_phone" inputmode="tel" maxlength="30" value="'+esc(company?.office_phone||'')+'"></label><label>نشانی دفتر<input name="company_address" maxlength="450" value="'+esc(company?.office_address||'')+'"></label><label>عرض جغرافیایی<input name="latitude" type="number" min="-90" max="90" step="any" value="'+esc(company?.latitude??'')+'"></label><label>طول جغرافیایی<input name="longitude" type="number" min="-180" max="180" step="any" value="'+esc(company?.longitude??'')+'"></label>'+(editing?'<label class="checkbox-field"><input type="checkbox" name="isActive" '+(Number(company.is_active)===1?'checked':'')+'> شرکت فعال باشد</label>':'')+'</div><div class="toolbar"><button class="primary">'+(editing?'ذخیره تغییرات':'ثبت شرکت')+'</button><button type="button" class="secondary" id="cancelCompany">انصراف</button></div><div id="companyFormError" class="error" hidden></div></form>';
   $('cancelCompany').onclick=()=>box.innerHTML='';
   $('companyForm').onsubmit=async e=>{e.preventDefault();const f=Object.fromEntries(new FormData(e.target).entries());if(editing)f.isActive=e.target.elements.isActive.checked?1:0;try{await api('/api/v1/agencies'+(editing?'/'+company.id:''),{method:editing?'PUT':'POST',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify(f)});await companiesPage()}catch(err){$('companyFormError').textContent=err.message;$('companyFormError').hidden=false}};
   box.scrollIntoView({behavior:'smooth',block:'nearest'});
  }
  async function companyUsers(companyId){
   const box=$('companyEditor'),company=(d.agencies||[]).find(a=>String(a.id)===String(companyId));box.innerHTML='<div class="loading">در حال دریافت کاربران شرکت...</div>';
   try{const result=await api('/api/v1/agencies/'+companyId+'/users'),assigned=new Set((result.assignedUserIds||[]).map(String));
    box.innerHTML='<form id="companyUsersForm" class="company-editor"><h3>تعیین کاربران شرکت '+esc(company?.name||('#'+companyId))+'</h3><p class="muted">این عملیات ارتباط کاربر با شرکت را تغییر می‌دهد و نقش سراسری کاربر را عوض نمی‌کند.</p><div class="company-user-list">'+(result.users||[]).map(u=>'<label class="company-user"><input type="checkbox" name="userIds" value="'+esc(u.id)+'" '+(assigned.has(String(u.id))?'checked':'')+'><span><b>'+esc(u.username)+'</b><small>'+esc(((u.first_name||'')+' '+(u.last_name||'')).trim()||'بدون نام')+' · '+(Number(u.is_active)===1?'فعال':'غیرفعال')+'</small></span></label>').join('')+'</div><div class="toolbar"><button class="primary">ذخیره تخصیص کاربران</button><button type="button" class="secondary" id="cancelCompanyUsers">انصراف</button></div><div id="companyUsersError" class="error" hidden></div></form>';
    $('cancelCompanyUsers').onclick=()=>box.innerHTML='';
    $('companyUsersForm').onsubmit=async e=>{e.preventDefault();const userIds=[...e.target.querySelectorAll('input[name="userIds"]:checked')].map(x=>Number(x.value));try{await api('/api/v1/agencies/'+companyId+'/users',{method:'PUT',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify({userIds})});await companiesPage()}catch(err){$('companyUsersError').textContent=err.message;$('companyUsersError').hidden=false}};
    box.scrollIntoView({behavior:'smooth',block:'nearest'});
   }catch(e){box.innerHTML='<div class="error">'+esc(e.message)+'</div>'}
  }
 }catch(e){$('content').innerHTML='<div class="error">'+esc(e.message)+'</div>'}
}
async function settingsPage(){ if(!currentAgency){$('content').innerHTML='<div class="error">برای نمایش تنظیمات شرکتی، ابتدا یک شرکت فعال ایجاد یا انتخاب کنید.</div>';return} $('content').innerHTML='<div class="loading">در حال دریافت تنظیمات...</div>';try{const [set,hol,users]=await Promise.all([api('/api/v1/settings?agencyId='+currentAgency.id),api('/api/v1/holidays?agencyId='+currentAgency.id),api('/api/v1/users?agencyId='+currentAgency.id)]);$('content').innerHTML=`<div class="tabs"><button class="tab active" data-tab="org">شرکت</button><button class="tab" data-tab="users">کاربران</button><button class="tab" data-tab="holidays">تعطیلات</button><button class="tab" data-tab="messages">پیام و SMS</button></div><section class="panel tab-pane" id="tab-org"><h2>اطلاعات و تنظیمات شرکت</h2><form id="settingsForm"><div class="form-grid">${Object.entries(set).map(([k,v])=>`<label>${k}<input name="${k}" value="${esc(v)}"></label>`).join('')}</div><button class="primary">ذخیره تنظیمات</button></form></section><section class="panel tab-pane" id="tab-users" hidden><h2>کاربران شرکت</h2><div class="table-wrap"><table><thead><tr><th>کاربر</th><th>نام</th><th>نقش</th><th>وضعیت</th></tr></thead><tbody>${users.map(u=>`<tr><td>${esc(u.username)}</td><td>${esc((u.first_name||'')+' '+(u.last_name||''))}</td><td>${esc(u.roles)}</td><td>${u.is_active?'فعال':'غیرفعال'}</td></tr>`).join('')}</tbody></table></div></section><section class="panel tab-pane" id="tab-holidays" hidden><h2>تعطیلات</h2><div class="table-wrap"><table><thead><tr><th>عنوان</th><th>تاریخ جلالی</th><th>تاریخ میلادی</th><th>وضعیت</th></tr></thead><tbody>${hol.map(h=>`<tr><td>${esc(h.title)}</td><td>${esc(h.date_jalali)}</td><td>${esc(h.date_gregorian)}</td><td>${h.is_active?'فعال':'غیرفعال'}</td></tr>`).join('')}</tbody></table></div></section><section class="panel tab-pane" id="tab-messages" hidden><h2>تنظیمات پیام و SMS</h2><p>کلیدهای تنظیمات پیام در همین بخش نگهداری می‌شوند؛ Secretها از API عمومی بازگردانده نمی‌شوند.</p></section>`;document.querySelectorAll('.tab').forEach(b=>b.onclick=()=>{document.querySelectorAll('.tab').forEach(x=>x.classList.remove('active'));document.querySelectorAll('.tab-pane').forEach(x=>x.hidden=true);b.classList.add('active');$('tab-'+b.dataset.tab).hidden=false});$('settingsForm').onsubmit=async e=>{e.preventDefault();const b=Object.fromEntries(new FormData(e.target).entries());await api('/api/v1/settings?agencyId='+currentAgency.id,{method:'PUT',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify(b)});alert('تنظیمات ذخیره شد.')}}catch(e){$('content').innerHTML='<div class="error">'+esc(e.message)+'</div>'}}
// Report metadata and permission-filtered columns come from the server.
/** Render the verified complete server HTML into a downloadable Persian PDF.
 * For very large reports the browser print path remains available; do not
 * silently render only the current page or risk exhausting device memory. */
async function downloadReportPdf(params,filename,expectedCount,endpoint='/api/v1/reports/download'){
 if(expectedCount>1000)throw new Error('برای بیش از ۱۰۰۰ ردیف، از چاپ / ذخیره PDF مرورگر یا Excel استفاده کنید. هیچ ردیفی حذف نشده است.');
 const task=window.ServiceYarLoading?.begin('ساخت فایل PDF گزارش…',{immediate:true});
 const wrap=document.createElement('div'),sheet=document.createElement('div');
 wrap.style.cssText='position:fixed;top:0;left:0;z-index:-1;pointer-events:none';
 sheet.dir='rtl';
 sheet.style.cssText='box-sizing:border-box;width:1046px;background:#fff;color:#17283b;font:13px/1.45 Vazirmatn,Tahoma,sans-serif;direction:rtl;padding:12px';
 wrap.append(sheet);
 try{
  const q=new URLSearchParams(params);q.set('format','html');
  const response=await fetch(endpoint+'?'+q,{credentials:'same-origin',headers:{Accept:'text/html, application/json'}});
  if(!response.ok){const d=await response.json().catch(()=>null);throw new Error(d?.error?.message||'دریافت نسخه PDF ناموفق بود.');}
  const doc=new DOMParser().parseFromString(await response.text(),'text/html');
  const headers=[...doc.querySelectorAll('table thead th')].map(n=>n.textContent);
  const rows=[...doc.querySelectorAll('table tbody tr')].map(tr=>[...tr.cells].map(td=>td.textContent));
  if(!headers.length||rows.length!==expectedCount||rows.some(row=>row.length!==headers.length))throw new Error('تعداد ردیف‌های PDF با گزارش تأییدشده مطابقت ندارد.');
  const totals=[...doc.querySelectorAll('body > p')].filter(n=>!n.classList.contains('print-hint')).map(n=>n.textContent);
  await loadHtml2Pdf();
  document.body.append(wrap);
  await document.fonts?.ready;
  const pageSize=headers.length>12?6:12,totalPages=Math.max(1,Math.ceil(rows.length/pageSize));
  const cell='border:1px solid #d5dbe2;padding:6px;overflow-wrap:anywhere;white-space:pre-wrap;';
  let pdf;
  for(let index=0;index<totalPages;index++){
   const group=rows.slice(index*pageSize,(index+1)*pageSize);
   sheet.innerHTML='<h2 style="background:#123b53;color:white;padding:9px;margin:0 0 8px">گزارش سرویس‌یار</h2>'+
    totals.map(t=>'<p style="margin:4px 0">'+esc(t)+'</p>').join('')+
    '<table style="width:100%;border-collapse:collapse;table-layout:fixed"><thead><tr>'+headers.map(h=>'<th style="'+cell+'background:#e5edf5">'+esc(h)+'</th>').join('')+'</tr></thead><tbody>'+
    group.map(row=>'<tr>'+row.map(v=>'<td style="'+cell+'">'+esc(v)+'</td>').join('')+'</tr>').join('')+'</tbody></table>'+
    '<p style="text-align:center">صفحه '+(index+1)+' / '+totalPages+'</p>';
   const worker=window.html2pdf().set({margin:8,image:{type:'jpeg',quality:0.9},jsPDF:{unit:'mm',format:'a4',orientation:'landscape'},html2canvas:{scale:1.5,backgroundColor:'#fff',scrollX:0,scrollY:0},pagebreak:{mode:[]}}).from(sheet);
   const canvas=await worker.toCanvas().get('canvas');
   if(!pdf){
    pdf=await worker.toPdf().get('pdf');
    // Use a single scaled image per logical page, avoiding auto-split rows.
    const generated=pdf.getNumberOfPages();
    pdf.addPage('a4','landscape');
    for(let n=0;n<generated;n++)pdf.deletePage(1);
   }else pdf.addPage('a4','landscape');
   const width=Math.min(281,194*canvas.width/canvas.height);
   pdf.addImage(canvas.toDataURL('image/jpeg',0.9),'JPEG',(297-width)/2,8,width,width*canvas.height/canvas.width);
   canvas.width=0;canvas.height=0;
   task?.update?.({percent:Math.min(99,Math.round((index+1)/totalPages*100))});
  }
  if(!pdf||pdf.getNumberOfPages()!==totalPages)throw new Error('تعداد صفحات PDF معتبر نیست.');
  pdf.save(filename);
 }finally{wrap.remove();task?.finish();}
}

async function openReportWindow(url,label='ساخت نسخه چاپی گزارش'){
 const win=window.open('','_blank');
 if(!win)throw new Error('مرورگر بازشدن پنجره گزارش را مسدود کرد. اجازه بازشدن پنجره را بدهید و دوباره تلاش کنید.');
 win.opener=null;
 const task=window.ServiceYarLoading?.begin(label,{immediate:true});
 try{
  task?.update({detail:'در حال دریافت و آماده‌سازی نسخه چاپی…'});
  const response=await fetch(url,{credentials:'same-origin',headers:{Accept:'text/html, application/json'}});
  const content=await response.text();
  if(!response.ok||String(response.headers.get('content-type')||'').includes('application/json')){
   let data={};try{data=JSON.parse(content);}catch(_){}
   throw new Error(data?.error?.message||'ساخت گزارش چاپی ناموفق بود.');
  }
  if(!/<html[\s>]/i.test(content)&&!/<table[\s>]/i.test(content))throw new Error('پاسخ سرور، گزارش چاپی معتبری نیست.');
  win.document.open();win.document.write(content);win.document.close();
 }catch(error){win.close();throw error;}
 finally{task?.finish();}
}

// RFC 4180 CSV input; preserve decimal and reference text instead of Number().
function parseBankStatementCsv(source){
 const text=source.replace(/^\uFEFF/,'');const rows=[];let row=[],field='',quoted=false,closed=false;
 const push=()=>{row.push(field);field='';closed=false;};
 for(let i=0;i<text.length;i++){
  const c=text[i];
  if(quoted){if(c==='"'){if(text[i+1]==='"'){field+='"';i++;}else{quoted=false;closed=true;}}else field+=c;continue;}
  if(c==='"'&&!field&&!closed){quoted=true;continue;}
  if(c===','){push();continue;}
  if(c==='\n'||c==='\r'){if(c==='\r'&&text[i+1]==='\n')i++;push();if(row.some(x=>x!==''))rows.push(row);row=[];continue;}
  if(closed||c==='"')throw new Error('ساختار CSV معتبر نیست.');
  field+=c;
 }
 if(quoted)throw new Error('علامت نقل‌قول CSV ناقص است.');
 push();if(row.some(x=>x!==''))rows.push(row);
 if(!rows.length||rows.shift().map(x=>x.trim()).join(',')!=='date,reference,inflow,outflow')throw new Error('سرستون فایل باید date,reference,inflow,outflow باشد.');
 if(rows.length>10000||rows.some(r=>r.length!==4))throw new Error('حداکثر ۱۰۰۰۰ ردیف با چهار ستون معتبر مجاز است.');
 return rows.map(([date,reference,inflow,outflow])=>{
  date=date.trim();
  if(!/^\d{4}-\d{2}-\d{2}$/.test(date))date=window.ServiceYarDates.toISO(date);
  if(!date)throw new Error('تاریخ صورتحساب معتبر نیست.');
  return {date,reference:reference.trim(),inflow:window.ServiceYarDates.digits(inflow.trim()||'0'),outflow:window.ServiceYarDates.digits(outflow.trim()||'0')};
 });
}

async function reportBankReconciliation(){
 const agency=String(currentAgency?.id||'');
 try{
  const accounts=(await api('/api/v1/reports/account-classes?agencyId='+encodeURIComponent(agency))).filter(a=>a.classification==='cash_asset');
  if(String(currentAgency?.id)!==agency)return;
  dialog('مغایرت بانکی با صورتحساب مستند','<p>صورتحساب بانک را در قالب CSV با ستون‌های date,reference,inflow,outflow و مبلغ ریالی از دید شرکت وارد کنید. ورود به حساب مثبت و خروج از حساب مثبت در ستون جداگانه است. اصالت فایل باید مستقل بررسی شود؛ هیچ سندی به‌صورت خودکار ایجاد نمی‌شود.</p>'+
   '<form id="bankReconcileForm"><div class="report-filters"><label>حساب<select name="accountId" required><option value="">انتخاب حساب</option>'+accounts.map(a=>'<option value="'+esc(a.id)+'">'+esc(a.code+' · '+a.title)+'</option>').join('')+'</select></label><label>از تاریخ<input type="date" name="from" required></label><label>تا تاریخ<input type="date" name="to" required></label><label>مانده ابتدا (ریال)<input name="opening" required inputmode="decimal"></label><label>مانده پایان (ریال)<input name="closing" required inputmode="decimal"></label><label>مرجع صورتحساب<input name="evidenceReference" required minlength="5" maxlength="200"></label><label>فایل CSV<input name="statement" type="file" accept=".csv,text/csv" required></label></div><button type="submit" class="primary">تطبیق صورتحساب</button><p id="bankReconcileError" role="alert" hidden></p></form><div id="bankReconcileResult"></div>');
  const form=$('bankReconcileForm'),result=$('bankReconcileResult'),error=$('bankReconcileError');
  form.onchange=()=>{result.innerHTML='';error.hidden=true;};
  form.onsubmit=async e=>{
   e.preventDefault();const button=form.querySelector('[type=submit]');button.disabled=true;error.hidden=true;result.innerHTML='';
   try{
    if(String(currentAgency?.id)!==agency)throw new Error('شرکت فعال تغییر کرده است.');
    const fields=new FormData(form),file=fields.get('statement');
    if(!file||file.size>5000000)throw new Error('حجم فایل CSV نباید بیش از ۵ مگابایت باشد.');
    const body={accountId:String(fields.get('accountId')),from:String(fields.get('from')),to:String(fields.get('to')),opening:ServiceYarDates.digits(fields.get('opening')),closing:ServiceYarDates.digits(fields.get('closing')),evidenceReference:String(fields.get('evidenceReference')),entries:parseBankStatementCsv(await file.text())};
    const data=await api('/api/v1/reports/bank-reconciliation?agencyId='+encodeURIComponent(agency),{method:'POST',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify(body)});
    if(!form.isConnected||String(currentAgency?.id)!==agency)return;
    const labels={bank_opening:'مانده اول بانک',bank_closing:'مانده پایان بانک',book_opening:'مانده اول دفتر',book_closing:'مانده پایان دفتر',opening_difference:'اختلاف اول',closing_difference:'اختلاف پایان',matched:'منطبق',ambiguous:'نیازمند بررسی',bank_only:'فقط بانک',book_only:'فقط دفتر',bank:'بانک',journal:'دفتر',both:'هر دو'};
    const columns=Object.entries(data.columns),display=v=>esc(labels[v]??v??'—');
    const table=()=>'<table><thead><tr>'+columns.map(([k,t])=>'<th>'+esc(t)+'</th>').join('')+'</tr></thead><tbody>'+data.items.map(row=>'<tr>'+columns.map(([k])=>'<td>'+display(row[k])+'</td>').join('')+'</tr>').join('')+'</tbody></table>';
    result.innerHTML='<p>'+esc(data.note)+'</p><p>منطبق: '+data.matched+' · نیازمند بررسی: '+data.unmatched+'</p><div class="stats">'+Object.entries(data.totals).map(([k,v])=>'<article><span>'+esc(labels[k])+'</span><strong>'+esc(v)+'</strong></article>').join('')+'</div><div class="member-actions"><button type="button" id="bankExport">Excel کامل</button><button type="button" id="bankPrint">چاپ / ذخیره PDF</button></div><div class="table-wrap"><table><thead><tr>'+columns.map(([k,t])=>'<th>'+esc(t)+'</th>').join('')+'</tr></thead><tbody>'+data.items.slice(0,200).map(row=>'<tr>'+columns.map(([k])=>'<td>'+display(row[k])+'</td>').join('')+'</tr>').join('')+'</tbody></table></div><p>نمایش حداکثر ۲۰۰ ردیف در پیش‌نمایش؛ خروجی شامل تمام '+data.items.length+' ردیف است.</p>';
    $('bankExport').onclick=async ev=>{const b=ev.currentTarget;b.disabled=true;try{await ServiceYarLoading.download('/api/v1/reports/bank-reconciliation.xlsx?agencyId='+encodeURIComponent(agency),'bank-reconciliation.xlsx',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':session.csrfToken},body:JSON.stringify({...body,version:data.version})});}catch(err){notify(err.message,true);}finally{if(b.isConnected)b.disabled=false;}};
    $('bankPrint').onclick=()=>{const w=window.open('','_blank');if(!w){notify('مرورگر پنجره چاپ را مسدود کرده است.',true);return;}w.opener=null;w.document.write('<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><title>مغایرت بانکی</title><style>body{font-family:Tahoma}table{border-collapse:collapse;width:100%;font-size:12px}th,td{border:1px solid #ddd;padding:4px}thead{display:table-header-group}@page{size:A4 landscape}</style><h2>مغایرت بانکی</h2><p>'+esc(data.note)+'</p>'+Object.entries(data.totals).map(([k,v])=>'<p>'+esc(labels[k])+': '+esc(v)+'</p>').join('')+table());w.document.close();w.focus();w.print();};
   }catch(err){if(form.isConnected){error.textContent=err.message;error.hidden=false;}}
   finally{if(button.isConnected)button.disabled=false;}
  };
 }catch(e){notify(e.message,true);}
}

async function reportAccountClassification(){
 const agency=String(currentAgency?.id||'');
 const types={asset:'دارایی',cash_asset:'نقد و بانک',liability:'بدهی',equity:'سرمایه',income:'درآمد',expense:'هزینه'};
 try{
  const rows=await api('/api/v1/reports/account-classes?agencyId='+encodeURIComponent(agency));
  if(String(currentAgency?.id)!==agency)return;
  dialog('طبقه‌بندی حساب‌ها برای گزارش مالی','<p>طبقه حساب را طبق سرفصل مصوب شرکت انتخاب کنید. این تنظیم هیچ سند مالی را تغییر نمی‌دهد. حساب فاقد طبقه در گزارش سود و زیان و ترازنامه به‌عنوان نقص داده نمایش داده می‌شود.</p><form id="reportAccountClassForm"><div class="table-wrap"><table><thead><tr><th>کد</th><th>عنوان حساب</th><th>طبقه</th></tr></thead><tbody>'+
   rows.map(row=>'<tr><td>'+esc(row.code)+'</td><td>'+esc(row.title)+'</td><td><select data-account-class="'+esc(row.id)+'"><option value="">طبقه‌بندی نشده</option>'+Object.entries(types).map(([key,label])=>'<option value="'+key+'" '+(row.classification===key?'selected':'')+'>'+label+'</option>').join('')+'</select></td></tr>').join('')+'</tbody></table></div><label><input id="confirmReportAccountClass" type="checkbox" required> طبقه‌بندی با سرفصل مصوب شرکت تطبیق داده شده است.</label><button type="submit" class="primary">ذخیره طبقه‌بندی</button><p role="alert" id="reportAccountClassError" hidden></p></form>');
  $('reportAccountClassForm').onsubmit=async e=>{
   e.preventDefault();const form=e.currentTarget,button=form.querySelector('button'),error=$('reportAccountClassError');
   if(String(currentAgency?.id)!==agency)return;
   const classes=Object.fromEntries([...form.querySelectorAll('[data-account-class]')].filter(c=>c.value).map(c=>[c.dataset.accountClass,c.value]));
   button.disabled=true;
   try{await write('/api/v1/reports/account-classes?agencyId='+encodeURIComponent(agency),{classes},'PUT');notify('طبقه‌بندی حساب‌ها ذخیره شد. پیش‌نمایش را تازه کنید.');if(form.isConnected){closeDialog();await reportsPage();}}
   catch(err){error.textContent=err.message;error.hidden=false;}
   finally{if(button.isConnected)button.disabled=false;}
  };
 }catch(e){notify(e.message,true);}
}

// Reporting evidence writes require explicit authorization and confirmation.
function reportEvidenceKey(){return typeof crypto.randomUUID==='function'?crypto.randomUUID():Array.from(crypto.getRandomValues(new Uint8Array(24)),x=>x.toString(16).padStart(2,'0')).join('');}
async function reportAllocationDialog(lineId,agency){
 const url='/api/v1/reports/allocations/'+encodeURIComponent(lineId)+'?agencyId='+encodeURIComponent(agency);
 try{
  const data=await api(url);
  if(String(currentAgency?.id)!==agency)return;
  const source=data.source;
  dialog('تخصیص مستند ردیف حسابداری','<p>سند '+esc(source.document_no)+' · '+esc(source.account_name)+' · '+esc(source.description||'')+'</p><p>بدهکار: '+esc(source.debit)+' ریال · بستانکار: '+esc(source.credit)+' ریال</p><p>تخصیص کامل یا تسهیم مستند را انتخاب کنید. جمع اجزا باید دقیقاً با بدهکار و بستانکار اصلی برابر باشد. هیچ سند حسابداری تغییر نمی‌کند. شناسه صفر در حالت تخصیص کامل، تخصیص را حذف می‌کند.</p>'+
   '<form id="reportAllocForm"><div class="report-filters"><label>بُعد<select name="dimension"><option value="school">مدرسه</option><option value="service">سرویس</option><option value="driver">راننده</option></select></label>'+(data.splitReady?'<label>روش تخصیص<select id="reportAllocMode"><option value="full">کامل / حذف تخصیص</option><option value="split">تسهیم مستند بین مراکز</option></select></label>':'')+'<label id="reportAllocSingle">مرکز هزینه<input name="dimensionId" list="reportAllocTargets" inputmode="numeric" pattern="[0-9]+" required><datalist id="reportAllocTargets"></datalist></label><label>مرجع و علت مستند<input name="evidenceReference" minlength="10" maxlength="500" required></label></div>'+(data.splitReady?'<div id="reportAllocSplit" hidden><div class="table-wrap"><table><thead><tr><th>شناسه مرکز</th><th>بدهکار (ریال)</th><th>بستانکار (ریال)</th><th></th></tr></thead><tbody id="reportAllocParts"></tbody></table></div><button type="button" id="reportAllocAdd">افزودن مرکز</button></div>':'')+'<p id="reportAllocCurrent"></p><label><input type="checkbox" required> تخصیص و مستند مبالغ را بررسی و تأیید می‌کنم.</label><div class="member-actions"><button type="submit" class="primary">ثبت تخصیص</button><button type="button" id="cancelReportAlloc">بازگشت</button></div><p id="reportAllocError" role="alert" hidden></p></form>');
  const form=$('reportAllocForm'),kind=form.elements.dimension,target=form.elements.dimensionId,list=$('reportAllocTargets'),info=$('reportAllocCurrent'),error=$('reportAllocError');let generation=0;
  const mode=$('reportAllocMode'),parts=$('reportAllocParts');
  const addPart=(part={})=>{
   if(!parts||parts.children.length>=200)return;
   const tr=document.createElement('tr');
   tr.innerHTML='<td><input aria-label="مرکز هزینه" data-part="dimensionId" list="reportAllocTargets" inputmode="numeric" required></td><td><input aria-label="بدهکار" data-part="debit" inputmode="decimal" required></td><td><input aria-label="بستانکار" data-part="credit" inputmode="decimal" required></td><td><button type="button">حذف</button></td>';
   tr.querySelector('[data-part=dimensionId]').value=part.dimension_id||'';
   tr.querySelector('[data-part=debit]').value=part.debit??'0';
   tr.querySelector('[data-part=credit]').value=part.credit??'0';
   parts.append(tr);tr.querySelector('button').onclick=()=>{if(parts.children.length>2)tr.remove();};
  };
  const showMode=()=>{
   if(!mode)return;
   const split=mode.value==='split';
   $('reportAllocSingle').hidden=split;target.disabled=split;target.required=!split;
   $('reportAllocSplit').hidden=!split;
   if(split&&!parts.children.length){addPart();addPart();}
   for(const input of parts.querySelectorAll('input'))input.disabled=!split;
  };
  if(mode){mode.onchange=showMode;$('reportAllocAdd').onclick=()=>addPart();}
  const load=async()=>{
   const n=++generation,dim=kind.value,v=data.allocations[dim],resource={school:'schools',service:'services',driver:'drivers'}[dim];
   target.value=String(v?.dimension_id||0);list.innerHTML='';info.textContent=v?'تخصیص ثبت‌شده: '+(v.parts?.length?'تسهیم '+v.parts.length+' مرکز':v.dimension_label||'بدون تخصیص')+' · '+v.evidence_reference:'تخصیص قبلی ندارد.';
   if(mode){parts.replaceChildren();mode.value=v?.parts?.length?'split':'full';for(const part of v?.parts||[])addPart(part);showMode();}
   try{const rows=await lookup(resource);if(!form.isConnected||n!==generation||String(currentAgency?.id)!==agency)return;
    list.innerHTML=rows.map(r=>'<option value="'+esc(r.id)+'">'+esc(r.name||r.title||[r.first_name,r.last_name].filter(Boolean).join(' '))+'</option>').join('');
   }catch(_){/* Historic inactive targets may be entered by verified ID. */}
  };
  kind.onchange=load;await load();$('cancelReportAlloc').onclick=closeDialog;
  form.onsubmit=async e=>{
   e.preventDefault();const button=form.querySelector('button[type=submit]');button.disabled=true;error.hidden=true;
   try{
    if(String(currentAgency?.id)!==agency)throw new Error('شرکت فعال تغییر کرده است.');
    const fd=new FormData(form),dimension=String(fd.get('dimension'));
    const allocation=mode?.value==='split'?{parts:[...parts.rows].map(tr=>Object.fromEntries([...tr.querySelectorAll('[data-part]')].map(input=>[input.dataset.part,ServiceYarDates.digits(input.value.trim())])))}:{dimensionId:String(fd.get('dimensionId'))};
    await write(url,{dimension,...allocation,evidenceReference:String(fd.get('evidenceReference')),expectedVersion:String(data.allocations[dimension]?.id||0),fingerprint:data.fingerprint,confirmed:true},'PUT');
    notify('تخصیص مستند ثبت شد؛ پیش‌نمایش سودآوری را تازه کنید.');if(form.isConnected)closeDialog();
   }catch(err){if(form.isConnected){error.textContent=err.message;error.hidden=false;}}
   finally{if(button.isConnected)button.disabled=false;}
  };
 }catch(e){notify(e.message,true);}
}

async function reportForecastDialog(agency){
 const kinds={income:'درآمد',expense:'هزینه',cash_in:'دریافت',cash_out:'پرداخت',commitment:'تعهد'};
 dialog('سناریوی پیش‌بینی مالی','<p>این ارقام فرضی‌اند و به هیچ سند واقعی افزوده نمی‌شوند. مبنای هر مبلغ و مرجع مستند را مشخص کنید؛ درآمد و هزینه از دریافت و پرداخت جدا هستند.</p>'+
  '<form id="forecastForm"><div class="report-filters"><label>عنوان سناریو<input name="title" minlength="3" maxlength="200" required></label><label>مرجع مفروضات و تاریخ تهیه<input name="evidenceReference" minlength="10" maxlength="500" required></label></div><div class="table-wrap"><table><thead><tr><th>تاریخ برآورد</th><th>نوع</th><th>مبلغ ریال</th><th>شرح فرض</th><th></th></tr></thead><tbody id="forecastRows"></tbody></table></div><button type="button" id="forecastAddRow">افزودن ردیف</button><label><input type="checkbox" required> مفروضات مستند را بررسی کرده‌ام و می‌دانم این مقادیر قطعی نیستند.</label><div class="member-actions"><button type="submit" class="primary">ثبت سناریو</button><button type="button" id="cancelForecast">بازگشت</button></div><p id="forecastError" role="alert" hidden></p></form>');
 const form=$('forecastForm'),rows=$('forecastRows'),error=$('forecastError');const requestKey=reportEvidenceKey();
 const add=()=>{
  if(rows.children.length>=1000)return;
  const tr=document.createElement('tr');tr.innerHTML='<td><input aria-label="تاریخ" name="date" type="date" required></td><td><select aria-label="نوع" name="kind">'+Object.entries(kinds).map(([v,t])=>'<option value="'+v+'">'+t+'</option>').join('')+'</select></td><td><input name="amount" aria-label="مبلغ" inputmode="numeric" required></td><td><input name="description" aria-label="شرح فرض" minlength="3" maxlength="500" required></td><td><button type="button">حذف</button></td>';
  rows.append(tr);tr.querySelector('button').onclick=()=>{if(rows.children.length>1)tr.remove();};
 };
 add();$('forecastAddRow').onclick=add;$('cancelForecast').onclick=closeDialog;
 form.onsubmit=async e=>{
  e.preventDefault();const btn=form.querySelector('button[type=submit]');btn.disabled=true;error.hidden=true;
  try{
   if(String(currentAgency?.id)!==agency)throw new Error('شرکت فعال تغییر کرده است.');
   const fd=new FormData(form),items=[...rows.querySelectorAll('tr')].map(tr=>({date:tr.querySelector('[name=date]').value,kind:tr.querySelector('[name=kind]').value,amount:ServiceYarDates.digits(tr.querySelector('[name=amount]').value.trim()),description:tr.querySelector('[name=description]').value.trim()}));
   const data=await write('/api/v1/reports/forecast-scenarios?agencyId='+encodeURIComponent(agency),{title:String(fd.get('title')),evidenceReference:String(fd.get('evidenceReference')),items,requestKey,confirmed:true},'POST');
   notify('سناریو '+data.id+' ثبت شد. از گزارش پیش‌بینی مالی آن را انتخاب کنید.');if(form.isConnected){closeDialog();await reportsPage();if($('reportResource')){$('reportResource').value='forecast-scenario';$('reportResource').dispatchEvent(new Event('change'));}}
  }catch(err){if(form.isConnected){error.textContent=err.message;error.hidden=false;}}
  finally{if(btn.isConnected)btn.disabled=false;}
 };
}

function reportArchiveDialog(agency,params,resource){
 const requestKey=reportEvidenceKey(),version=params.get('summaryVersion');
 dialog('بایگانی تصویر گزارش مالی','<p>تصویر تمام ردیف‌ها و جمع‌های همین پیش‌نمایش، با زمان واقعی ثبت و اثر انگشت ذخیره می‌شود. بایگانی به معنی بازسازی وضعیت ناشناخته گذشته نیست و سند مالی را تغییر نمی‌دهد.</p><form id="reportArchiveForm"><label>عنوان بایگانی<input name="title" minlength="3" maxlength="200" required></label><label>مرجع و علت بایگانی<input name="evidenceReference" minlength="10" maxlength="500" required></label><label><input type="checkbox" required> تمام مقادیر و مبنای گزارش را بررسی کردم.</label><div class="member-actions"><button type="submit" class="primary">ثبت تصویر تغییرناپذیر</button><button type="button" id="cancelArchive">بازگشت</button></div><p id="archiveError" role="alert" hidden></p></form>');
 const form=$('reportArchiveForm'),error=$('archiveError');$('cancelArchive').onclick=closeDialog;
 form.onsubmit=async e=>{
  e.preventDefault();const button=form.querySelector('button[type=submit]');button.disabled=true;error.hidden=true;
  try{
   if(String(currentAgency?.id)!==agency||!version)throw new Error('پیش‌نمایش معتبر لازم است.');
   const fd=new FormData(form),filter=Object.fromEntries(params);
   const data=await write('/api/v1/reports/archive?agencyId='+encodeURIComponent(agency),{resource,filter,summaryVersion:version,title:String(fd.get('title')),evidenceReference:String(fd.get('evidenceReference')),requestKey,confirmed:true},'POST');
   notify('بایگانی شماره '+data.id+' ثبت شد.');if(form.isConnected){closeDialog();await reportsPage();if($('reportResource')){$('reportResource').value='financial-snapshot-list';$('reportResource').dispatchEvent(new Event('change'));}}
  }catch(err){if(form.isConnected){error.textContent=err.message;error.hidden=false;}}
  finally{if(button.isConnected)button.disabled=false;}
 };
}

async function financialAuditDrilldown(agency,kind,id){
 const url='/api/v1/reports/financial-audit/'+kind+'/'+encodeURIComponent(id)+'?agencyId='+encodeURIComponent(agency);
 try{
  const data=await api(url);if(String(currentAgency?.id)!==agency)return;
  const states={ERROR:'خطای قطعی',UNVERIFIED:'فاقد شواهد',REVIEW:'نیازمند بررسی',ALLOWED_ROUNDING:'گردکردن مجاز',MATCHED:'تطابق داخلی'};
  const showValue=v=>esc(states[v]??v??'—');
  const columns=kind==='runs'?{id:'ردیف',student_id:'دانش‌آموز',driver_id:'راننده',effective_from:'از',effective_to:'تا (غیرشامل)',gross_exact:'کسر دقیق',posted_gross:'مبلغ ثبت‌شده',expected_gross:'گردکردن موتور',gross_difference:'اختلاف',posted_parent:'اثر بدهی',expected_parent:'اثر مورد انتظار',parent_difference:'اختلاف بدهی',audit_state:'نتیجه'}:data.columns;
  const rows=kind==='runs'?data.rows:data.items,entries=Object.entries(columns);
  const title=kind==='runs'?'کنترل کامل گردکردن بازسازی':'تطبیق ردیف‌به‌ردیف موتور و سند حقوق';
  const details=kind==='runs'?'<p>بازسازی '+esc(id)+' · '+showValue(data.audit_state)+' · '+esc(data.reason)+'</p><p>کنترل کسرها و تخصیص ذخیره‌شده؛ نه تأیید مستقل نرخ تاریخی.</p>':
   '<p>سند '+esc(data.document.document_no)+' · '+esc(data.basis)+'</p><p>'+esc(data.note)+'</p>'+
   '<p>'+Object.entries(data.counts).map(([k,v])=>esc(states[k]||k)+': '+esc(v)).join(' · ')+'</p>'+
   (data.blocking.length?'<p class="error">'+esc([...new Set(data.blocking.map(x=>x.reasonCode||x.code))].join(' · '))+'</p>':'');
  dialog(title,details+(kind==='payroll'?'<div class="member-actions"><button type="button" id="auditCompareExcel">Excel کامل</button><button type="button" id="auditComparePrint">چاپ / ذخیره PDF</button></div>':'')+
   '<div class="table-wrap"><table><thead><tr>'+entries.map(([k,t])=>'<th>'+esc(t)+'</th>').join('')+'</tr></thead><tbody>'+rows.slice(0,200).map(row=>'<tr>'+entries.map(([k])=>'<td>'+showValue(row[k])+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>'+
   (rows.length>200?'<p>نمایش ۲۰۰ ردیف از '+esc(rows.length)+'؛ '+(kind==='payroll'?'خروجی شامل همه ردیف‌هاست.':'برای همه ردیف‌ها از FM-02 استفاده کنید.')+'</p>':'')+(rows.length?'':'<p>ردیف قابل تأیید موجود نیست.</p>'));
  if(kind==='payroll'){
   const downloadUrl=format=>url+'&format='+format+'&summaryVersion='+encodeURIComponent(data.summaryVersion);
   $('auditCompareExcel').onclick=async e=>{const btn=e.currentTarget;btn.disabled=true;try{await ServiceYarLoading.download(downloadUrl('xlsx'),'payroll-engine-audit-'+id+'.xlsx',{method:'GET'});}catch(err){notify(err.message,true);}finally{if(btn.isConnected)btn.disabled=false;}};
    $('auditComparePrint').onclick=async()=>{try{await openReportWindow(downloadUrl('html'),'ساخت نسخه چاپی بررسی حقوق');}catch(err){notify(err.message,true);}};
  }
 }catch(e){notify(e.message,true);}
}

window.openRecordAuditHistory=function(entityType,id){
 if(!session?.permissions?.includes('monitoring.view')||!session?.permissions?.includes('reports.view'))return;
 if(!/^[a-z_-]+$/.test(entityType)||!/^\d+$/.test(String(id)))return;
 window.serviceyarSupervisionRequest={agency:String(currentAgency?.id||''),entityType,id};
 if(typeof closeDialog==='function')closeDialog();
 if(location.hash==='#reports')void reportsPage();else location.hash='reports';
};
function supervisionSnapshot(raw){
 if(raw==null)return {};
 try{const x=typeof raw==='string'?JSON.parse(raw):raw;return x&&typeof x==='object'&&!Array.isArray(x)?x:{};}catch{return {};}
}
function supervisionFieldLabel(key){
 return ({is_active:'فعال بودن',status:'وضعیت',service_status:'وضعیت خدمت',school_id:'مدرسه',driver_id:'راننده',vehicle_id:'خودرو',service_id:'سرویس',student_id:'دانش‌آموز',amount:'مبلغ (ریال)',monthly_fee:'شهریه ماهانه',driver_base_monthly:'مبنای ماهانه راننده',capacity:'ظرفیت',role_id:'نقش',permission_id:'مجوز',salary:'حقوق',earned:'کارکرد',paid:'پرداخت',effective_from:'شروع اثر',effective_to:'پایان اثر',response_present:'دارای پاسخ',reason_present:'دارای علت ثبت‌شده',tariff_distance_km:'مسافت',tariff_vehicle_class:'کلاس تعرفه',document_id:'سند مرتبط',run_id:'بازسازی',gross_delta_irr:'اختلاف ناخالص',net_delta_irr:'اختلاف خالص'})[key]||key;
}
function supervisionValue(v){return v===null||v===undefined?'—':String(v);}
function supervisionDiff(row){
 const before=supervisionSnapshot(row.before_json),after=supervisionSnapshot(row.after_json);
 const keys=[...new Set([...Object.keys(before),...Object.keys(after)])];
 const changed=keys.filter(k=>before[k]!==after[k]);
 const all=changed.length?changed:keys;
 const heading='<p>شناسه رویداد: '+esc(row.id)+' · رکورد '+esc(row.entity_type||'')+' #'+esc(row.entity_id||'—')+'</p>'+
 '<p>'+esc(row.history_state==='incomplete'?'تاریخچه ناقص؛ مقدار قبلی و جدید قابل بازیابی نیست.':'فقط فیلدهای مجاز ثبت شده‌اند؛ مقادیر حساس هرگز نمایش داده نمی‌شوند.')+'</p>'+
 (Number(row.restricted_change)===1?'<p>حداقل یک فیلد غیرقابل نمایش تغییر کرده است.</p>':'');
 const html=heading+(all.length?'<div class="table-wrap"><table><thead><tr><th>فیلد</th><th>قبل</th><th>بعد</th></tr></thead><tbody>'+all.map(k=>'<tr><th>'+esc(supervisionFieldLabel(k))+'</th><td>'+esc(supervisionValue(before[k]))+'</td><td>'+esc(supervisionValue(after[k]))+'</td></tr>').join('')+'</tbody></table></div>':'<p>مقادیر قابل نمایش موجود نیست.</p>')+
 '<p>زمان ثبت: '+esc(row.recorded_at||'—')+' · تاریخ اثر: '+esc(row.effective_date||'—')+'</p><p>شناسه پیگیری: '+esc(row.correlation_id||'—')+' · سند مرتبط: '+esc(row.document_id||'—')+'</p>';
 dialog('جزئیات تغییرات ثبت‌شده',html);
}
async function organizationPage(){
 const root=$('content');root.innerHTML='<p class="loading">در حال آماده‌سازی مرکز سازمانی…</p>';
 let options;try{options=await api('/api/v1/reports/organization/options');}catch(e){if(location.hash==='#organization')root.textContent=e.message;return;}
 if(location.hash!=='#organization')return;
 const opts=(arr)=>arr.map(v=>'<option value="'+esc(v)+'">'+esc(v)+'</option>').join('');
 const companies=options.companies.map(a=>'<option value="'+esc(a.id)+'" '+(!options.multiCompany&&String(a.id)===String(currentAgency?.id)?'selected':'')+'>'+esc(a.name)+(Number(a.is_active)===0?' (غیرفعال)':'')+'</option>').join('');
 root.innerHTML='<section class="toolbar"><div><h2>مرکز گزارش‌گیری سازمانی</h2><p>مقایسه شرکت‌ها بر مبنای شواهد و محدوده دسترسی</p></div></section><section class="panel"><form id="orgForm"><div class="form-grid"><label>محدوده<select name="scope">'+(options.multiCompany?'<option value="all">همه شرکت‌های مجاز</option><option value="selected">شرکت‌های انتخاب‌شده</option>':'')+'<option value="current">یک شرکت</option></select></label><label id="orgCompanyLabel">شرکت‌ها<select name="companies" multiple size="5">'+companies+'</select></label><label>گروه شاخص<select name="section"><option value="operations">عملیاتی و پوشش</option>'+(options.financeAllowed?'<option value="finance">مالی</option>':'')+(options.activityAllowed?'<option value="activity">فعالیت و پاسخ‌گویی</option>':'')+'</select></label><label>سال تحصیلی<select name="academicYear"><option value="">همه سال‌های ثبت‌شده</option>'+opts(options.academicYears)+'</select></label><label>ناحیه<select name="region"><option value="">همه نواحی</option>'+opts(options.regions)+'</select></label><label>از تاریخ<input type="date" name="dateFrom"></label><label>تا تاریخ<input type="date" name="dateTo"></label></div><p class="muted">بازه زمانی برای رویدادها و اسناد دوره است؛ شمارش پرونده‌ها وضعیت فعلی را نشان می‌دهد.</p><button class="primary">نمایش گزارش</button></form><p id="orgError" class="error" hidden></p></section><section class="panel"><div class="toolbar"><button data-org-export="xlsx" disabled>Excel</button><button data-org-export="csv" disabled>CSV</button><button data-org-export="pdf" disabled>PDF</button><button data-org-export="html" disabled>چاپ</button></div><div id="orgResults" aria-live="polite"></div><div class="toolbar"><button id="orgPrev" disabled>قبل</button><span id="orgPage"></span><button id="orgNext" disabled>بعد</button></div></section><section class="panel" id="orgDrill" hidden></section>';
 const form=$('orgForm'),box=$('orgResults'),error=$('orgError'),buttons=[...root.querySelectorAll('[data-org-export]')];
 if(!options.supervisionReady){const notice=document.createElement('div');notice.className='panel';notice.innerHTML='<strong>زیرساخت ثبت نظارتی کامل نیست؛ برخی شاخص‌ها نامشخص‌اند.</strong>'+(options.supervisionDiagnostics?'<details><summary>تشخیص فنی مدیر کل</summary><p>تریگرهای موجود: '+esc(options.supervisionDiagnostics.installedTriggers)+' / '+esc(options.supervisionDiagnostics.expectedTriggers)+'</p><pre style="white-space:pre-wrap">'+esc(options.supervisionDiagnostics.issues.join('\n'))+'</pre></details>':'');root.prepend(notice);}
 let revision=0,applied=null,data=null,drillRevision=0;
 const live=()=>location.hash==='#organization'&&form.isConnected;
 const val=v=>v===null||v===undefined?'نامشخص':String(v);
 const table=(cols,rows,extra)=>'<div class="table-wrap"><table><thead><tr>'+Object.values(cols).map(v=>'<th>'+esc(v)+'</th>').join('')+(extra?'<th>جزئیات</th>':'')+'</tr></thead><tbody>'+rows.map((r,i)=>'<tr>'+Object.keys(cols).map(k=>'<td>'+esc(val(r[k]))+'</td>').join('')+(extra?'<td>'+(r.id===null?'فاقد انتساب معتبر':'<button type="button" data-org-row="'+i+'">مشاهده</button>')+'</td>':'')+'</tr>').join('')+'</tbody></table></div>';
 function controls(){const s=form.elements.scope.value,op=form.elements.section.value==='operations';form.elements.companies.multiple=s==='selected';$('orgCompanyLabel').hidden=s==='all';form.elements.region.disabled=!op;form.elements.academicYear.disabled=!op;if(!op){form.elements.region.value='';form.elements.academicYear.value='';}}
 function reset(){revision++;drillRevision++;applied=null;data=null;buttons.forEach(b=>b.disabled=true);$('orgPrev').disabled=true;$('orgNext').disabled=true;$('orgDrill').hidden=true;box.textContent='برای مشاهده گزارش جدید، نمایش گزارش را بزنید.';controls();}
 function query(){const q=new URLSearchParams();const scope=form.elements.scope.value;q.set('scope',scope);const ids=[...form.elements.companies.selectedOptions].map(o=>o.value);if(scope==='selected'){if(!ids.length)throw Error('حداقل یک شرکت انتخاب کنید.');q.set('agencyIds',ids.join(','));}if(scope==='current'){if(ids.length!==1)throw Error('یک شرکت انتخاب کنید.');q.set('agencyId',ids[0]);}for(const k of ['section','region','academicYear','dateFrom','dateTo'])if(!form.elements[k].disabled&&form.elements[k].value)q.set(k,form.elements[k].value);q.set('limit','50');return q;}
 async function evidence(company,key='',page=1){
  if(!applied)return;const rev=++drillRevision,host=$('orgDrill'),q=new URLSearchParams(applied);q.delete('summaryVersion');q.set('companyId',company);q.set('page',page);if(key)q.set('detailKey',key);host.hidden=false;host.textContent='در حال دریافت مستندات…';
  try{const d=await api('/api/v1/reports/organization/drill?'+q);if(!live()||rev!==drillRevision)return;host.innerHTML='<div class="toolbar"><h3>مستندات شرکت '+esc(company)+'</h3><button id="orgEvidenceClose">بستن</button></div><label>گزارش مرجع<select id="orgEvidenceKey">'+Object.entries(d.catalog).map(([k,v])=>'<option value="'+esc(k)+'" '+(k===d.detailKey?'selected':'')+'>'+esc(v)+'</option>').join('')+'</select></label><p>'+esc(d.note||'')+'</p>'+table(d.columns,d.items,false)+'<div class="toolbar"><button id="orgEvidencePrev">قبل</button><span>'+esc(page)+' / '+esc(Math.max(1,d.pagination.pages))+'</span><button id="orgEvidenceNext">بعد</button></div>'; $('orgEvidenceClose').onclick=()=>{drillRevision++;host.hidden=true};$('orgEvidenceKey').onchange=e=>evidence(company,e.target.value);$('orgEvidencePrev').disabled=page<=1;$('orgEvidenceNext').disabled=page>=d.pagination.pages;$('orgEvidencePrev').onclick=()=>evidence(company,d.detailKey,page-1);$('orgEvidenceNext').onclick=()=>evidence(company,d.detailKey,page+1);host.scrollIntoView({block:'start',behavior:'smooth'});
  }catch(e){if(live()&&rev===drillRevision){host.innerHTML='<p class="error">'+esc(e.message)+'</p><button id="orgEvidenceClose">بستن</button><button id="orgEvidenceBack">بازگشت به گزارش پیش‌فرض</button>';$('orgEvidenceClose').onclick=()=>{drillRevision++;host.hidden=true};$('orgEvidenceBack').onclick=()=>evidence(company);}}
 }
 async function drill(company,level='schools',school=null,service=null,page=1){
  if(!applied)return;const rev=++drillRevision,host=$('orgDrill'),q=new URLSearchParams(applied);q.delete('summaryVersion');q.set('companyId',company);q.set('level',level);q.set('page',page);if(school)q.set('schoolId',school);if(service)q.set('serviceId',service);host.hidden=false;host.textContent='در حال دریافت جزئیات…';
  try{const d=await api('/api/v1/reports/organization/drill?'+q);if(!live()||rev!==drillRevision)return;const columns=level==='schools'?{id:'شناسه',name:'مدرسه',region:'ناحیه',is_active:'فعال',students:'پرونده فعال'}:level==='services'?{id:'شناسه',name:'سرویس',students:'اعضای ثبت‌شده مدرسه'}:{id:'شناسه دانش‌آموز',service_status:'وضعیت درخواست',incomplete:'نقص پایه'};
   host.innerHTML='<div class="toolbar"><h3>جزئیات شرکت '+esc(company)+'</h3><button id="orgDrillClose">بستن</button><button id="orgDrillBack">مدارس شرکت</button></div>'+table(columns,d.items,level!=='students')+'<div class="toolbar"><button id="orgDrillPrev">قبل</button><span>'+esc(d.pagination.page)+' / '+esc(Math.max(1,d.pagination.pages))+'</span><button id="orgDrillNext">بعد</button></div>';
   $('orgDrillClose').onclick=()=>{drillRevision++;host.hidden=true};$('orgDrillBack').onclick=()=>drill(company);$('orgDrillPrev').disabled=page<=1;$('orgDrillNext').disabled=page>=d.pagination.pages;$('orgDrillPrev').onclick=()=>drill(company,level,school,service,page-1);$('orgDrillNext').onclick=()=>drill(company,level,school,service,page+1);host.querySelectorAll('[data-org-row]').forEach(b=>b.onclick=()=>{const r=d.items[Number(b.dataset.orgRow)];if(level==='schools')drill(company,'services',r.id);else drill(company,'students',school,r.id);});host.scrollIntoView({block:'start',behavior:'smooth'});
  }catch(e){if(live()&&rev===drillRevision)host.textContent=e.message;}
 }
 async function show(q,page=1){const rev=++revision;drillRevision++;$('orgDrill').hidden=true;buttons.forEach(b=>b.disabled=true);error.hidden=true;box.textContent='در حال محاسبه شاخص‌ها…';try{
  const p=new URLSearchParams(q);p.set('page',page);const d=await api('/api/v1/reports/organization?'+p);if(!live()||rev!==revision)return;data=d;applied=new URLSearchParams(q);applied.set('summaryVersion',d.summaryVersion);
  const op=form.elements.section.value==='operations',metric=op?'active_students':form.elements.section.value==='finance'?'income':'request_count';
  const score=op?'conflict_rate':form.elements.section.value==='finance'?'posting_issue_rate':'error_rate';
  const bars=d.items.filter(r=>r[metric]!==null&&Number.isFinite(Number(r[metric]))&&Number(r[metric])>=0).slice().sort((a,b)=>Number(b[metric])-Number(a[metric])).slice(0,12),max=Math.max(1,...bars.map(r=>Number(r[metric])));
  const ranked=d.ranking||[];
  const periods=d.series.filter(r=>r.kind==='year');
  box.innerHTML='<div class="toolbar"><strong>شرکت‌ها: '+esc(d.summary.companies)+'</strong>'+(op?'<strong>پرونده فعال: '+esc(d.summary.active_students)+'</strong><strong>مدارس مرجع پوشش‌داده‌شده: '+esc(d.summary.unique_catalog_schools)+' / '+esc(d.summary.catalog_denominator)+'</strong>':'')+'</div><p>زمان دریافت: '+esc(d.updatedAt)+'</p><details open><summary>تعریف، محدوده و اعتبار شاخص‌ها</summary><p>'+esc(d.note)+'</p>'+table({label:'شاخص',source:'مبنای محاسبه',numerator:'صورت',denominator:'مخرج',missing:'اعتبار'},d.definitions,false)+'</details><h3>مقایسه '+esc(d.columns[metric])+' (صفحه فعلی)</h3>'+bars.map(r=>'<div class="toolbar"><span>'+esc(r.company_name)+'</span><progress max="'+max+'" value="'+Math.max(0,Number(r[metric]))+'"></progress><b>'+esc(val(r[metric]))+'</b></div>').join('')+'<h3>موارد نیازمند رسیدگی بر اساس نرخ '+esc(d.columns[score])+' (کل محدوده انتخابی)</h3><p>مخرج صفر یا نامشخص حذف شده؛ در تساوی، شناسه شرکت تعیین‌کننده ترتیب نمایش است. رتبه، حکم تخلف نیست.</p>'+table({company_name:'شرکت',[score]:d.columns[score],numerator:'صورت',denominator:'مخرج'},ranked,false)+table(d.columns,d.items,true)+'<details><summary>هشدارها در محدوده انتخابی ('+esc(d.alerts.length)+')</summary>'+table({company_name:'شرکت',metric:'شاخص',count:'تعداد'},d.alerts.map(a=>({...a,metric:d.columns[a.metric]||a.metric})),false)+'</details><details><summary>مقایسه دوره‌ای مستند</summary><p>'+esc(d.series_basis||d.summary.series_basis||'')+'</p>'+table({agency_id:'شرکت',period:'ماه شمسی',...(op?{registrations:'ایجاد پرونده',termination_events:'رویداد خاتمه',transfer_events:'رویداد انتقال'}:form.elements.section.value==='finance'?{income:'درآمد',expense:'هزینه',profit:'نتیجه',unclassified:'طبقه‌بندی‌نشده'}:{requests:'درخواست',errors:'خطا'})},d.series.filter(r=>r.kind==='month'),false)+table({agency_id:'شرکت',period:'سال شمسی',...(op?{registrations:'ایجاد پرونده',termination_events:'رویداد خاتمه',transfer_events:'رویداد انتقال'}:form.elements.section.value==='finance'?{income:'درآمد',expense:'هزینه',profit:'نتیجه',unclassified:'طبقه‌بندی‌نشده'}:{requests:'درخواست',errors:'خطا'})},periods,false)+'</details>'+(form.elements.section.value==='activity'?'<details><summary>میزان استفاده ثبت‌شده از ماژول‌ها</summary>'+table({agency_id:'شرکت',module:'ماژول',request_count:'درخواست',error_count:'خطا',recorded_actors:'کاربران ثبت‌شده'},d.moduleUsage,false)+'</details>':'');
  box.querySelectorAll('[data-org-row]').forEach(b=>b.onclick=()=>{const id=d.items[Number(b.dataset.orgRow)].agency_id;if(op)drill(id);else evidence(id);});$('orgPrev').disabled=page<=1;$('orgNext').disabled=page>=d.pagination.pages;$('orgPage').textContent=page+' / '+Math.max(1,d.pagination.pages);buttons.forEach(b=>b.disabled=false);
 }catch(e){if(live()&&rev===revision){applied=null;data=null;box.textContent='گزارش در دسترس نیست.';error.textContent=e.message;error.hidden=false;}}}
 form.onchange=reset;form.onsubmit=e=>{e.preventDefault();try{show(query());}catch(err){error.textContent=err.message;error.hidden=false;}};$('orgPrev').onclick=()=>{if(applied&&data)show(applied,data.pagination.page-1)};$('orgNext').onclick=()=>{if(applied&&data)show(applied,data.pagination.page+1)};
 for(const b of buttons)b.onclick=async()=>{if(!applied||!data)return;const q=new URLSearchParams(applied),format=b.dataset.orgExport,endpoint='/api/v1/reports/organization/export';q.set('format',format);b.disabled=true;try{if(format==='html')await openReportWindow(endpoint+'?'+q,'ساخت نسخه چاپی گزارش سازمانی');else if(format==='pdf')await downloadReportPdf(q,'organization-report.pdf',data.pagination.total,endpoint);else await window.ServiceYarLoading.download(endpoint+'?'+q,'organization-report.'+format,{method:'GET'});}catch(e){if(live()){error.textContent=e.message;error.hidden=false;}}finally{if(live()&&applied)b.disabled=false;}};
 controls();if(options.multiCompany||currentAgency)form.requestSubmit();
}

async function reportsPage(){
 const root=$('content'),agency=String(currentAgency?.id||'');
 if(!agency){root.innerHTML='<div class="error">ابتدا یک شرکت انتخاب کنید.</div>';return;}
 root.innerHTML='<p class="loading">در حال آماده‌سازی گزارش‌ها…</p>';
 let catalog,unavailable=0;
 try{const response=await api('/api/v1/reports/catalog?includeStatus=1&agencyId='+encodeURIComponent(agency));catalog=response.items;unavailable=Number(response.schemaUnavailableCount||0);}
 catch(e){if(root.isConnected&&String(currentAgency?.id)===agency)root.textContent=e.message;return;}
 if(String(currentAgency?.id)!==agency||!location.hash.startsWith('#reports'))return;
 if(!catalog.length){root.innerHTML='<p class="panel">'+(unavailable?'زیرساخت برخی گزارش‌ها کامل نیست. با مدیر سامانه تماس بگیرید.':'گزارش قابل دسترس نیست.')+'</p><button id="reportRetryCatalog">تلاش مجدد</button>';$('reportRetryCatalog').onclick=()=>reportsPage();return;}
 root.innerHTML='<section class="toolbar sy-report-page-heading"><div><h2>مرکز جامع گزارش‌گیری</h2><p>گزارش‌های تخصصی، گزارش‌ساز امن، پیش‌نمایش و دریافت فایل در یک محیط</p></div>'+(catalog.some(r=>r.key==='trial-balance')&&session?.permissions?.includes('finance.manage')?'<button type="button" id="classifyReportAccounts">طبقه‌بندی حساب‌های مالی</button>':'')+(catalog.some(r=>r.key==='cash-flow')?'<button type="button" id="openBankReconcile">مغایرت بانکی</button>':'')+(catalog.some(r=>r.key==='forecast-scenario')&&session?.permissions?.includes('finance.manage')?'<button type="button" id="openReportForecast">ثبت سناریوی پیش‌بینی</button>':'')+(catalog.some(r=>r.key==='fm-15')?'<button type="button" id="openFinancialAudit">مرکز ممیزی موتور مالی</button>':'')+(catalog.some(r=>r.studentSource)?'<button type="button" id="openStudentReports">گزارش دانش‌آموزان</button>':'')+(catalog.some(r=>r.fleetSource)?'<button type="button" id="openFleetReports">گزارش رانندگان و ناوگان</button>':'')+(catalog.some(r=>r.schoolOperations)?'<button type="button" id="openSchoolOperations">گزارش مدارس و بهره‌وری سرویس‌ها</button>':'')+(catalog.some(r=>r.supervisionSource)?'<button type="button" id="openSupervisionReports">مرکز گزارش‌های نظارتی</button>':'')+'</section>'+
 '<section class="panel"><form id="reportEngineForm"><label>نوع گزارش<select id="reportResource">'+catalog.filter(r=>!r.financialAudit&&!r.studentSource&&!r.fleetSource&&!r.schoolOperations&&!r.supervisionSource).map(r=>'<option value="'+esc(r.key)+'">'+esc(r.title)+'</option>').join('')+(catalog.some(r=>r.supervisionSource)?'<optgroup label="ممیزی و نظارت">'+catalog.filter(r=>r.supervisionSource).map(r=>'<option value="'+esc(r.key)+'">'+esc(r.title)+'</option>').join('')+'</optgroup>':'')+(catalog.some(r=>r.schoolOperations)?'<optgroup label="مدارس و سرویس‌ها">'+catalog.filter(r=>r.schoolOperations).map(r=>'<option value="'+esc(r.key)+'">'+esc(r.title)+'</option>').join('')+'</optgroup>':'')+(catalog.some(r=>r.fleetSource)?'<optgroup label="رانندگان و ناوگان">'+catalog.filter(r=>r.fleetSource).map(r=>'<option value="'+esc(r.key)+'">'+esc(r.title)+'</option>').join('')+'</optgroup>':'')+(catalog.some(r=>r.studentSource)?'<optgroup label="دانش‌آموزان و قراردادها">'+catalog.filter(r=>r.studentSource).map(r=>'<option value="'+esc(r.key)+'">'+esc(r.title)+'</option>').join('')+'</optgroup>':'')+(catalog.some(r=>r.financialAudit)?'<optgroup label="مرکز ممیزی موتور مالی">'+catalog.filter(r=>r.financialAudit).map(r=>'<option value="'+esc(r.key)+'">'+esc(r.title)+'</option>').join('')+'</optgroup>':'')+'</select></label>'+
 '<div class="report-filters" id="reportEngineFilters"></div><details><summary>تنظیم ستون‌های گزارش</summary><div id="reportEngineColumns" class="report-filters"></div></details>'+
 '<div class="report-filters"><label>مرتب‌سازی<select id="reportSortBy"></select></label><label>جهت<select id="reportSortDir"><option value="desc">نزولی</option><option value="asc">صعودی</option></select></label><label>تعداد در صفحه<select id="reportPageSize"><option>50</option><option>100</option><option>200</option></select></label></div>'+
 '<div class="member-actions"><button type="submit" class="primary" id="reportPreview">پیش‌نمایش گزارش</button><button type="button" id="clearReportFilters">پاک کردن فیلترها</button></div></form><p id="reportError" class="error" role="alert" hidden></p></section>'+
 '<section class="panel"><div class="member-actions"><button type="button" data-export="xlsx" disabled>Excel</button><button type="button" data-export="csv" disabled>CSV</button><button type="button" data-export="pdf" disabled>دریافت PDF</button><button type="button" data-export="html" disabled>چاپ / ذخیره PDF</button></div><div id="reportEngineResult" aria-live="polite"><p>برای مشاهده گزارش، پیش‌نمایش را انتخاب کنید.</p></div><div class="member-actions"><button type="button" id="reportPrev" disabled>صفحه قبل</button><span id="reportPageLabel"></span><button type="button" id="reportNext" disabled>صفحه بعد</button></div></section>';
 const form=$('reportEngineForm'),box=$('reportEngineResult'),error=$('reportError'),buttons=[...root.querySelectorAll('[data-export]')];
 if(unavailable){const notice=document.createElement('p');notice.className='panel';notice.setAttribute('role','status');notice.textContent=unavailable.toLocaleString('fa-IR')+' گزارش به دلیل کامل نبودن ساختار دیتابیس در دسترس نیست. این وضعیت به معنی نبود داده یا مقدار صفر نیست؛ پس از تکمیل ساختار، صفحه را تازه‌سازی کنید.';root.prepend(notice);}
 const categories={finance:'مالی و حسابداری',audit:'موتور مالی و مغایرت‌ها',students:'دانش‌آموزان و قراردادها',drivers:'رانندگان و حقوق',fleet:'خودروها و ناوگان',schools:'مدارس و سرویس‌ها',supervision:'نظارت و سوابق تغییرات',organization:'مدیریت سازمانی'};
 const popular=['students','student-balances','payroll-snapshots','profit-loss','school-coverage','fleet-capacity','fm-15','supervision-history'];
 const identity=String(session?.user?.id??session?.id??'');
 const storageKey='sy.report.preferences.v2:'+identity+':'+agency;
 const persistAllowed=Boolean(identity)&&!session?.impersonation;
 let prefs={favorites:[],recent:[],templates:{}};
 if(persistAllowed)try{const saved=JSON.parse(localStorage.getItem(storageKey)||'null');if(saved&&typeof saved==='object'){prefs.favorites=Array.isArray(saved.favorites)?saved.favorites.filter(x=>typeof x==='string').slice(0,100):[];prefs.recent=Array.isArray(saved.recent)?saved.recent.filter(x=>typeof x==='string').slice(0,12):[];prefs.templates=saved.templates&&typeof saved.templates==='object'&&!Array.isArray(saved.templates)?saved.templates:{};}}catch{}
 const savePrefs=()=>{if(persistAllowed)try{localStorage.setItem(storageKey,JSON.stringify(prefs));}catch{}};
 const browser=document.createElement('section');browser.className='panel sy-report-browser';browser.innerHTML='<div class="sy-report-browser-head"><label>جست‌وجوی گزارش<input id="reportSearch" type="search" placeholder="مثلاً حقوق، بدهکار، مدرسه…"></label><label>دسته گزارش<select id="reportCategory"><option value="">همه دسته‌ها</option>'+Object.entries(categories).map(([k,v])=>'<option value="'+esc(k)+'">'+esc(v)+'</option>').join('')+'</select></label><label>نمایش<select id="reportCollection"><option value="all">همه گزارش‌ها</option><option value="popular">پرکاربرد پیشنهادی</option><option value="favorites">علاقه‌مندی</option><option value="recent">اخیر</option></select></label></div><div id="reportBrowseResults" class="sy-report-browser-grid"></div><p id="reportBrowseCount" role="status"></p>';
 form.parentElement.before(browser);
 const custom=document.createElement('details');custom.innerHTML='<summary>گزارش‌ساز سفارشی و گروه‌بندی</summary><p>فقط فیلدهای مجاز و گروه‌بندی‌های تأییدشده؛ بدون SQL آزاد.</p><div class="report-filters"><label>گروه‌بندی<select id="reportCustomGroup"><option value="">بدون گروه‌بندی</option></select></label><label>تجمیع<select id="reportCustomMeasure"><option value="count">تعداد رکورد</option></select></label></div>';
 $('reportEngineColumns').parentElement.after(custom);
 const tools=document.createElement('div');tools.className='member-actions';tools.innerHTML='<button type="button" id="reportSaveTemplate">ذخیره تنظیمات این گزارش</button><button type="button" id="reportLoadTemplate">بازیابی تنظیمات</button><button type="button" id="reportDeleteTemplate">حذف تنظیمات ذخیره‌شده</button><label><input type="checkbox" id="reportAutoPreview"> پیش‌نمایش خودکار</label><span id="reportTemplateStatus" role="status"></span>';
 custom.after(tools);
 const groupControl=$('reportCustomGroup'),measureControl=$('reportCustomMeasure');
 const normalizeReportText=v=>String(v??'').replace(/ي/g,'ی').replace(/ك/g,'ک').replace(/[\u200c\u200d]/g,' ').toLowerCase();
 const renderBrowse=()=>{const category=$('reportCategory').value,collection=$('reportCollection').value,search=normalizeReportText($('reportSearch').value).trim();const list=collection==='favorites'?prefs.favorites:collection==='recent'?prefs.recent:collection==='popular'?popular:null;
  let matches=catalog.filter(r=>(!category||category===r.category)&&(!list||list.includes(r.key))&&(!search||normalizeReportText([r.title,r.key,categories[r.category],r.note,...r.columns.map(c=>c.label)].join(' ')).includes(search)));
  if(list)matches.sort((a,b)=>list.indexOf(a.key)-list.indexOf(b.key));
  $('reportBrowseResults').innerHTML=matches.map(r=>'<article class="sy-report-tile"><button type="button" class="sy-report-pick" data-report-pick="'+esc(r.key)+'"><strong>'+esc(r.title)+'</strong><small>'+esc(categories[r.category]||'گزارش')+'</small></button><button type="button" class="sy-report-star" data-report-star="'+esc(r.key)+'" aria-pressed="'+prefs.favorites.includes(r.key)+'" aria-label="علاقه‌مندی '+esc(r.title)+'">'+(prefs.favorites.includes(r.key)?'★':'☆')+'</button></article>').join('')+((!category||category==='organization')&&!list&&(!search||normalizeReportText('مدیریت سازمانی مقایسه شرکت ها').includes(search))&&['reports.view','students.view','schools.view','drivers.view','services.view'].every(k=>session?.permissions?.includes(k))&&!session?.impersonation?'<a class="sy-report-tile" href="#organization">مدیریت سازمانی و مقایسه شرکت‌ها</a>':'');$('reportBrowseCount').textContent=matches.length.toLocaleString('fa-IR')+' گزارش در این فهرست';
  browser.querySelectorAll('[data-report-pick]').forEach(b=>b.onclick=()=>{$('reportResource').value=b.dataset.reportPick;setup();form.scrollIntoView({block:'start',behavior:'smooth'});});
  browser.querySelectorAll('[data-report-star]').forEach(b=>b.onclick=()=>{const k=b.dataset.reportStar;prefs.favorites=prefs.favorites.includes(k)?prefs.favorites.filter(x=>x!==k):[...prefs.favorites,k].slice(-100);savePrefs();renderBrowse();});
 };
 for(const id of ['reportSearch','reportCategory','reportCollection'])$(id).addEventListener(id==='reportSearch'?'input':'change',renderBrowse);
 renderBrowse();
 let revision=0,applied=null,currentPage=1,pages=0,confirmedCount=0,previewController=null,previewTimer=null,exportBusy=false;
 if($('classifyReportAccounts'))$('classifyReportAccounts').onclick=reportAccountClassification;
 if($('openBankReconcile'))$('openBankReconcile').onclick=reportBankReconciliation;
 if($('openReportForecast'))$('openReportForecast').onclick=()=>reportForecastDialog(agency);
 const labels={actorId:'شناسه کاربر',auditModule:'ماژول',entityType:'موجودیت',entityId:'شناسه رکورد',auditOperation:'عملیات',correlationId:'شناسه درخواست',httpStatus:'کد HTTP',companyId:'شناسه شرکت مجاز',catalogSchoolId:'شناسه مدرسه مرجع',schoolState:'وضعیت مدرسه',coverageState:'وضعیت پوشش',operationState:'آمادگی سرویس',vehicleId:'خودرو',weekAnchor:'مبدأ شنبه برای هفته‌های زوج/فرد',capacityState:'وضعیت ظرفیت',operationalState:'وضعیت مستند بهره‌برداری',regulatoryState:'نظر مرجع ذی‌صلاح',fleetState:'وضعیت ناوگان',driverState:'وضعیت راننده',driverAssignment:'تخصیص راننده',documentState:'اعتبار مدرک',documentType:'نوع مدرک',periodKind:'گروه زمانی',vehicleType:'نوع خودرو',model:'مدل خودرو',makeYear:'سال ساخت شمسی',asOf:'تاریخ اثر (وضعیت مستند)',serviceState:'وضعیت مستند خدمت',serviceAssignmentState:'وضعیت تخصیص فعلی',studentValidity:'اعتبار قرارداد امروز',studentInvoiceState:'اعتبار فاکتور سال ثبت‌شده',contractState:'وضعیت سند قرارداد',validity:'اعتبار قرارداد',eventType:'نوع رویداد',section:'بخش پرونده',groupDimension:'گروه‌بندی (شناسه بازسازی لازم است)',contractId:'شناسه قرارداد',invoiceId:'شناسه فاکتور',schoolName:'نام دقیق مدرسه در سند قرارداد',effectKind:'نوع اثر مالی',runId:'شناسه بازسازی',payrollId:'شناسه سند حقوق',studentId:'شناسه دانش‌آموز',scenarioId:'سناریوی پیش‌بینی',walletId:'شناسه کیف پول',accountId:'حساب',accountType:'طبقه حساب',balanceState:'وضعیت مانده',ageBucket:'گروه سررسید',search:'جست‌وجو',dateFrom:'از تاریخ',dateTo:'تا تاریخ',schoolId:'مدرسه',driverId:'راننده',serviceId:'سرویس',packId:'بسته',status:'وضعیت',active:'فعال بودن',schoolType:'نوع مدرسه',serviceStatus:'وضعیت سرویس',academicYear:'سال تحصیلی',grade:'پایه',vehicleClass:'کلاس خودرو',region:'ناحیه',distanceMin:'حداقل مسافت',distanceMax:'حداکثر مسافت',studentContractState:'قرارداد',studentPaymentState:'وضعیت بدهی',studentName:'نام دانش‌آموز',nationalCode:'کد ملی',mobile:'شماره همراه',driverSearch:'نام راننده',plateFirst:'پلاک ـ دو رقم',plateLetter:'پلاک ـ حرف',plateMiddle:'پلاک ـ سه رقم',plateRegion:'پلاک ـ ایران',shift:'شیفت',studentSearch:'نام دانش‌آموز سرویس',partyType:'طرف حساب',partySearch:'نام طرف حساب',paymentState:'وضعیت پرداخت',direction:'نوع عملیات',method:'روش پرداخت',amountMin:'حداقل مبلغ (ریال)',amountMax:'حداکثر مبلغ (ریال)',contractOnly:'فقط قرارداددار',remainingOnly:'فقط مانده‌دار'};
 const documentValidity=[['valid','معتبر'],['invalid','نامعتبر'],['missing','فاقد سند'],['unverified','فاقد مستند کافی']];
 const options={auditModule:[['students','دانش‌آموزان'],['drivers','رانندگان و خودروها'],['schools','مدارس'],['services','سرویس‌ها'],['finance','مالی'],['messages','پیام‌ها و درخواست‌ها'],['users','کاربران و امنیت'],['reports','گزارش‌ها'],['operations','عملیات'],['monitoring','نظارت']],schoolState:[['active','فعال'],['inactive','غیرفعال']],coverageState:[['no_service','بدون سرویس فعال'],['unassigned','متقاضی بدون تخصیص'],['conflict','تخصیص متعارض'],['complete','پوشش کامل متقاضیان'],['no_applicants','بدون متقاضی ثبت‌شده']],operationState:[['ready','آماده'],['inactive','غیرفعال'],['no_driver','فاقد راننده معتبر'],['no_vehicle','فاقد خودرو معتبر'],['no_students','فاقد عضو فعال'],['missing_school','فاقد مدرسه'],['unverified','شواهد ناقص']],capacityState:[['free','ظرفیت آزاد'],['full','تکمیل ظرفیت'],['over_capacity','اضافه ظرفیت قطعی'],['overlap','تداخل زمان سرویس'],['unverified','شواهد ناقص'],['no_service','بدون سرویس'],['inactive','غیرفعال']],
  operationalState:[['unknown','نامشخص'],['operational','قابل بهره‌برداری'],['maintenance','در تعمیر'],['out_of_service','خارج از خدمت'],['retired','از رده خارج']],regulatoryState:[['unknown','نامشخص'],['eligible','مجاز طبق نظر ثبت‌شده'],['restricted','دارای محدودیت'],['retirement_required','الزام خروج از رده طبق مستند']],
  fleetState:[['active','فعال'],['inactive','غیرفعال / خارج از خدمت'],['no_driver','فاقد راننده'],['no_service','فاقد سرویس'],['no_vehicle','فاقد خودرو']],
  driverAssignment:[['assigned','دارای سرویس یا جایگزینی'],['unassigned','بدون سرویس']],driverState:[['active','فعال'],['inactive','غیرفعال'],['pending','در انتظار تأیید'],['rejected','رد شده']],
  documentState:[['valid','معتبر'],['expired','منقضی'],['expiring','تا ۳۰ روز مانده'],['missing','فاقد شماره یا مدرک'],['invalid','نامعتبر'],['unverified','فاقد شواهد اعتبار']],
  periodKind:[['daily','روزانه'],['monthly','ماهانه'],['yearly','سالانه']],
  serviceAssignmentState:[['assigned','دارای سرویس فعال'],['unassigned','بدون سرویس'],['inactive_service','سرویس غیرفعال'],['overlap','چند تخصیص']],studentValidity:documentValidity,studentInvoiceState:documentValidity,
  serviceState:[['assigned','تخصیص مستند'],['suspended','توقف موقت'],['ended','خاتمه خدمت'],['gap','گسست انتقال'],['driver_gap','گسست راننده'],['overlap','تداخل'],['unknown','نامشخص']],
  contractState:[['active','فعال'],['draft','پیش‌نویس'],['pending','در انتظار تأیید'],['waiting_approval','در انتظار تأیید'],['cancelled','ابطال‌شده'],['terminated','فسخ‌شده']],
  validity:[['valid','معتبر'],['missing','فاقد قرارداد'],['cancelled','ابطال‌شده'],['not_active','غیرفعال'],['outside_period','خارج از دوره'],['unverified','فاقد شواهد']],
  eventType:[['registration','ثبت پرونده'],['terminate','خاتمه خدمت'],['detach','حذف تخصیص'],['suspend','توقف موقت'],['resume','بازگشت'],['transfer','انتقال سرویس'],['school_transfer','انتقال مدرسه'],['temporary_driver','راننده موقت'],['schedule_end','خاتمه برنامه‌ریزی‌شده'],['absence','غیبت'],['school_closure','تعطیلی مدرسه'],['direction_cancel','لغو مسیر']],
  section:[['identity','هویت و اطلاعات فعلی'],['service','سوابق خدمت و انتقال'],['contract','قراردادها و الحاقیه‌ها'],['finance','فاکتورها و دریافت‌ها'],['discount','تخفیف‌ها'],['correction','اصلاحات مالی'],['balance','مانده حساب فعلی'],['audit','فعالیت کاربران']],
  groupDimension:[['student','دانش‌آموز'],['driver','راننده'],['service','سرویس'],['school','نام مدرسه در سند'],['contract','قرارداد'],['invoice','فاکتور'],['payroll','سند حقوق']],effectKind:[['monthly_rate','تغییر نرخ ماهانه'],['parent_receivable','اصلاح بدهی والدین'],['payroll_adjustment','تعدیل حقوق قطعی']],accountType:[['asset','دارایی'],['cash_asset','نقد و بانک'],['liability','بدهی'],['equity','سرمایه'],['income','درآمد'],['expense','هزینه'],['unclassified','طبقه‌بندی نشده']],balanceState:[['debt','بدهکار'],['credit','بستانکار'],['settled','تسویه']],ageBucket:[['not_due','سررسیدنشده'],['1_30','۱ تا ۳۰ روز'],['31_60','۳۱ تا ۶۰ روز'],['61_90','۶۱ تا ۹۰ روز'],['over_90','بیش از ۹۰ روز'],['unknown_due','بدون سررسید'],['settled','تسویه']],active:[['1','فعال'],['0','غیرفعال']],partyType:[['student','دانش‌آموز'],['driver','راننده'],['school','مدرسه'],['agency','شرکت']],direction:[['receipt','دریافت'],['payment','پرداخت']],paymentState:[['open','باز'],['paid','پرداخت شده'],['partial','پرداخت ناقص'],['overdue','معوق'],['cancelled','لغو شده']],studentContractState:[['has_contract','دارای قرارداد'],['no_contract','فاقد قرارداد']],studentPaymentState:[['debt','بدهکار'],['credit','بستانکار'],['settled','تسویه'],['unbilled','بدون فاکتور']],contractOnly:[['1','بله']],remainingOnly:[['1','بله']],vehicleClass:[['1','۱'],['2','۲'],['3','۳']],serviceStatus:[['assigned','تخصیص‌یافته'],['waiting','در انتظار'],['unassigned','بدون سرویس'],['cancelled','لغو شده']],shift:[['morning','صبح'],['afternoon','بعدازظهر'],['both','هردو']]};
 const live=()=>form.isConnected&&String(currentAgency?.id)===agency;
 const reset=()=>{revision++;previewController?.abort();clearTimeout(previewTimer);applied=null;pages=0;box.removeAttribute('aria-busy');buttons.forEach(b=>b.disabled=true);$('reportPrev').disabled=true;$('reportNext').disabled=true;$('reportPageLabel').textContent='';box.innerHTML='<p>فیلتر یا ستون تغییر کرده است؛ پیش‌نمایش را تازه کنید.</p>';error.hidden=true;$('reportPreview').disabled=false;};
 const selected=()=>catalog.find(r=>r.key===$('reportResource').value);
 const selectField=(key,values)=>'<select name="'+esc(key)+'"><option value="">همه</option>'+values.map(([v,t])=>'<option value="'+esc(v)+'">'+esc(t)+'</option>').join('')+'</select>';
 const setup=()=>{
  const d=selected();reset();
  const fields=d.customFields||{groups:[],sums:[]};groupControl.innerHTML='<option value="">بدون گروه‌بندی</option>'+fields.groups.map(k=>'<option value="'+esc(k)+'">'+esc(d.columns.find(c=>c.key===k)?.label||k)+'</option>').join('');measureControl.innerHTML='<option value="count">تعداد رکورد</option>'+fields.sums.map(k=>'<option value="'+esc(k)+'">جمع '+esc(d.columns.find(c=>c.key===k)?.label||k)+'</option>').join('');custom.hidden=!fields.groups.length;measureControl.disabled=true;$('reportEngineColumns').parentElement.hidden=false;
  $('reportTemplateStatus').textContent=persistAllowed?'تنظیمات در همین مرورگر و برای همین حساب/شرکت ذخیره می‌شود. فیلترهای متنی آزاد و شناسه‌های اشخاص ذخیره نمی‌شوند.':'ذخیره پایدار برای این نشست غیرفعال است.';
  $('reportEngineFilters').innerHTML=d.filters.map(key=>{
   const type=['dateFrom','dateTo','asOf','weekAnchor'].includes(key)?'date':/^(actorId|entityId|httpStatus|runId|payrollId|contractId|invoiceId|studentId|scenarioId|walletId|accountId|schoolId|catalogSchoolId|companyId|driverId|vehicleId|serviceId|packId|amountMin|amountMax|distanceMin|distanceMax|makeYear)$/.test(key)?'number':'text';
   return '<label>'+esc(labels[key]||key)+(options[key]?selectField(key,key==='section'&&['school-dossier','service-dossier'].includes(d.key)?[['identity','مشخصات فعلی'],['operations','عملیات و ظرفیت'],['history','سوابق تغییر'],...(d.key==='school-dossier'&&session?.permissions?.includes('messages.view')?[['performance','بازخورد والدین']]:[]),...(d.columns.some(c=>c.key==='amount')?[['finance','مالی']]:[])]:key==='eventType'&&d.key==='service-activity-history'?[['bulk_status_active','فعال‌سازی گروهی'],['bulk_status_inactive','غیرفعال‌سازی گروهی'],['bulk_status_draft','پیش‌نویس گروهی'],['create','ایجاد'],['update','ویرایش'],['delete','حذف'],['restore','بازیابی']]:key==='section'&&['driver-dossier','vehicle-dossier'].includes(d.key)?[['identity','مشخصات فعلی'],['history','سوابق تغییر و تخصیص'],['documents','مدارک'],...(d.key==='driver-dossier'?[['performance','عملکرد']]:[]),...(d.columns.some(c=>c.key==='amount')?[['finance','مالی']]:[]),['audit','فعالیت کاربران']]:key==='effectKind'&&d.key==='fm-01'?options[key].filter(([v])=>v!=='monthly_rate'):key==='section'&&!d.columns.some(c=>c.key==='amount')?options[key].filter(([v])=>['identity','service','audit'].includes(v)):options[key]):'<input name="'+esc(key)+'" type="'+type+'" '+(type==='number'?'min="0" step="any"':'')+' autocomplete="off">')+'</label>';
  }).join('');
  if(d.key==='student-dossier')form.querySelector('[name="studentId"]').required=true;
  if(['school-dossier','service-dossier'].includes(d.key))form.querySelector('[name="'+(d.key==='school-dossier'?'schoolId':'serviceId')+'"]').required=true;
  if(['profit-by-school','profit-by-service','profit-by-driver'].includes(d.key))for(const name of ['dateFrom','dateTo'])form.querySelector('[name="'+name+'"]').required=true;
  if(['driver-dossier','vehicle-dossier'].includes(d.key)){
   const field=form.querySelector('[name="'+(d.key==='driver-dossier'?'driverId':'vehicleId')+'"]');field.required=true;
  }
  if(['driver-work-summary','driver-temporary-summary','driver-payroll-estimate','driver-payroll-monthly'].includes(d.key))for(const name of ['dateFrom','dateTo'])form.querySelector('[name="'+name+'"]').required=true;
  if(d.key==='student-monthly-movement')for(const name of ['dateFrom','dateTo'])form.querySelector('[name="'+name+'"]').required=true;
  $('reportEngineColumns').innerHTML=d.columns.map(c=>'<div class="sy-report-column"><label><input type="checkbox" name="reportColumn" value="'+esc(c.key)+'" '+(d.defaultColumns.includes(c.key)?'checked':'')+'> '+esc(c.label)+'</label><button type="button" data-col-move="up" aria-label="انتقال ستون به قبل">↑</button><button type="button" data-col-move="down" aria-label="انتقال ستون به بعد">↓</button></div>').join('');
  $('reportEngineColumns').querySelectorAll('[data-col-move]').forEach(b=>b.onclick=()=>{const row=b.parentElement,other=b.dataset.colMove==='up'?row.previousElementSibling:row.nextElementSibling;if(other){if(b.dataset.colMove==='up')other.before(row);else other.after(row);reset();}});
  $('reportSortBy').innerHTML=d.columns.filter(c=>d.key!=='fm-10'||!['audit_state','rounding_note'].includes(c.key)).map(c=>'<option value="'+esc(c.key)+'">'+esc(c.label)+'</option>').join('');$('reportSortBy').value='id';
  if(d.key==='forecast-scenario'){
   const input=form.querySelector('[name="scenarioId"]'),n=revision;
   api('/api/v1/reports/forecast-scenarios?agencyId='+encodeURIComponent(agency)).then(rows=>{
    if(!live()||n!==revision||!input?.isConnected)return;
    const select=document.createElement('select');select.name='scenarioId';select.required=true;
    select.innerHTML='<option value="">انتخاب سناریو</option>'+rows.map(r=>'<option value="'+esc(r.id)+'">'+esc(r.title)+' · '+esc(r.id)+'</option>').join('');input.replaceWith(select);
   }).catch(()=>{});
  }
  // Reuse tenant-scoped lookups only when the related module is available.
  for(const [key,resource] of [['schoolId','schools'],['driverId','drivers'],['vehicleId','vehicles'],['serviceId','services'],['accountId','accounts']]){
   const input=form.querySelector('[name="'+key+'"]');
   if(!input||typeof lookup!=='function'||typeof can!=='function'||!can(resource))continue;
   const version=revision;
   lookup(resource).then(rows=>{
    if(!live()||version!==revision||!input.isConnected)return;
    const select=document.createElement('select');select.name=key;select.required=input.required;select.disabled=input.disabled;
    select.innerHTML='<option value="">'+(input.required?'انتخاب کنید':'همه')+'</option>'+rows.map(r=>'<option value="'+esc(r.id)+'">'+esc(r.name||r.title||(key==='vehicleId'?[r.plate,r.model].filter(Boolean).join(' · '):[r.first_name,r.last_name].filter(Boolean).join(' ')))+'</option>').join('');
    select.value=input.value;if(input.value&&!select.value)return;
    input.replaceWith(select);
   }).catch(()=>{});
  }
 };
 const display=(v,key)=>{
  if(v===null||v===undefined)return '—';
  if(key==='history_state')return ({recorded:'مستند ثبت‌شده',incomplete:'تاریخچه ناقص',activity:'ثبت فعالیت (بدون تصویر مستقل)',unverified:'فاقد زمان یا شواهد کافی'})[v]||String(v);
  if(key==='before_json'||key==='after_json'){const x=supervisionSnapshot(v);return Object.entries(x).map(([k,val])=>supervisionFieldLabel(k)+': '+supervisionValue(val)).join(' · ')||'—';}
  if(selected().supervisionSource&&key==='operation')return ({insert:'ایجاد',update:'ویرایش',delete:'حذف',deactivate:'غیرفعال‌سازی',restore:'بازیابی',record:'ثبت رویداد',submit:'ارسال درخواست',export:'خروجی',import:'ورود اطلاعات',login:'ورود',logout:'خروج',apply:'اعمال',preview:'پیش‌نمایش'})[v]||String(v);
  if(key==='audit_state')return ({ERROR:'خطای قطعی',UNVERIFIED:'فاقد شواهد کافی',REVIEW:'نیازمند بررسی',ALLOWED_ROUNDING:'گردکردن مجاز',RECORDED:'مستند ثبت‌شده',MATCHED:'تطابق داخلی',NO_FINDINGS:'بدون مورد در کنترل'})[v]||String(v);
  if(key==='effect_kind')return ({monthly_rate:'تغییر نرخ ماهانه',parent_receivable:'اصلاح بدهی والدین',payroll_adjustment:'تعدیل حقوق قطعی'})[v]||String(v);
  if(key==='group_dimension')return ({detail:'ریز مستندات',student:'دانش‌آموز',driver:'راننده',service:'سرویس',school:'نام مدرسه در سند',contract:'قرارداد',invoice:'فاکتور',payroll:'سند حقوق'})[v]||String(v);
  const optionKey=({capacity_state:'capacityState',operation_state:'operationState',school_state:'schoolState',operational_state:'operationalState',regulatory_state:'regulatoryState',fleet_state:'fleetState',driver_state:'driverState',driver_assignment:'driverAssignment',document_state:'documentState',assignment_state:'serviceAssignmentState',valid_contract_state:'studentValidity',valid_invoice_state:'studentInvoiceState',service_state:'serviceState',contract_status:'contractState',validity:'validity',event_type:'eventType',section:'section'})[key];
  if(key==='section'&&['school-dossier','service-dossier'].includes(selected().key))return ({identity:'مشخصات فعلی',operations:'عملیات و ظرفیت',history:'سوابق تغییر',performance:'بازخورد والدین',finance:'مالی'})[v]||String(v);
   if(key==='section'&&['driver-dossier','vehicle-dossier'].includes(selected().key))return ({identity:'مشخصات فعلی',history:'سوابق تغییر و تخصیص',documents:'مدارک',performance:'عملکرد',finance:'مالی',audit:'فعالیت کاربران'})[v]||String(v);
  if(optionKey)return options[optionKey]?.find(([value])=>value===String(v))?.[1]||String(v);
  if(key==='is_active')return String(v)==='1'?'فعال':'غیرفعال';
  if(key.endsWith('_date')||['created_at','recorded_at','effective_from','effective_to','as_of','expires_at'].includes(key)){if(typeof dateText==='function')return dateText(v);}
  const c=selected().columns.find(c=>c.key===key);
  // Format exact decimal strings without Number conversion.
  if(c?.money||['receipts','payments','balance'].includes(key)){
   const raw=String(v),parts=raw.split('.');return parts[0].replace(/\B(?=(\d{3})+(?!\d))/g,'٬')+(parts[1]&&!/^0+$/.test(parts[1])?'٫'+parts[1]:'');
  }
  return String(v);
 };
 const query=()=>{
  const p=new URLSearchParams({agencyId:agency,resource:selected().key,sortBy:$('reportSortBy').value,sortDir:$('reportSortDir').value,limit:$('reportPageSize').value});
  for(const control of $('reportEngineFilters').querySelectorAll('[name]'))if(control.value.trim())p.set(control.name,control.value.trim());
  if(groupControl.value){p.set('customGroup',groupControl.value);p.set('customMeasure',measureControl.value);return p;}
  const keys=[...form.querySelectorAll('[name="reportColumn"]:checked')].map(c=>c.value);
  if(!keys.length)throw new Error('حداقل یک ستون را انتخاب کنید.');
  p.set('columns',keys.join(','));return p;
 };
 const show=async(page,params)=>{
  previewController?.abort();const controller=new AbortController();previewController=controller;
  const version=++revision;error.hidden=true;$('reportPreview').disabled=true;buttons.forEach(b=>b.disabled=true);$('reportPrev').disabled=true;$('reportNext').disabled=true;box.setAttribute('aria-busy','true');
  try{
   const p=new URLSearchParams(params);p.set('page',String(page));
   const data=await api('/api/v1/reports/preview?'+p,{signal:controller.signal});
   if(!live()||version!==revision)return;
   applied=new URLSearchParams(params);applied.set('summaryVersion',data.summaryVersion);confirmedCount=data.pagination.total;currentPage=data.pagination.page;pages=data.pagination.pages;
   prefs.recent=[selected().key,...prefs.recent.filter(k=>k!==selected().key)].slice(0,12);savePrefs();if($('reportCollection').value==='recent')renderBrowse();
   const columns=Object.entries(data.columns);
   if(params.has('customGroup')){const fmt=v=>v===null||v===undefined?'نامشخص':String(v);box.innerHTML='<p>'+esc(data.note||'')+'</p><div class="stats">'+Object.entries(data.totals).map(([k,v])=>'<article><span>'+esc(data.columns[k]||k)+'</span><strong>'+esc(fmt(v))+'</strong></article>').join('')+'</div><p>تعداد گروه: '+esc(data.pagination.total)+'</p><div class="table-wrap"><table><thead><tr>'+columns.map(([k,v])=>'<th>'+esc(v)+'</th>').join('')+'</tr></thead><tbody>'+data.items.map(r=>'<tr>'+columns.map(([k])=>'<td>'+esc(fmt(r[k]))+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>'+(data.items.length?'':'<p>رکوردی یافت نشد.</p>');const max=Math.max(1,...data.items.map(r=>Number(r.record_count)));const chart=document.createElement('section');chart.innerHTML='<h3>تعداد رکورد در گروه‌های صفحه جاری</h3>'+data.items.map(r=>'<div class="sy-report-bar"><span>'+esc(fmt(r.group_value))+'</span><progress max="'+max+'" value="'+Number(r.record_count)+'"></progress><span>'+esc(r.record_count)+'</span></div>').join('');box.prepend(chart);$('reportPageLabel').textContent=currentPage+' / '+Math.max(1,pages);$('reportPrev').disabled=currentPage<=1;$('reportNext').disabled=currentPage>=pages;buttons.forEach(b=>b.disabled=exportBusy);return;}
   box.innerHTML=(data.note?'<p class="panel">'+esc(data.note)+'</p>':'')+'<p>تعداد کل: <strong>'+esc(data.pagination.total.toLocaleString('fa-IR'))+'</strong></p>'+
    (Object.keys(data.totals).length?'<div class="stats">'+Object.entries(data.totals).map(([k,v])=>'<article><span>'+esc(data.columns[k]||({receipts:'جمع دریافت',payments:'جمع پرداخت',balance:'مانده خالص',equation_difference:'اختلاف معادله حسابداری',profit:'سود ثبت‌شده',unclassified:'طبقه‌بندی‌نشده',income:'درآمد',expense:'هزینه',unallocated_income:'درآمد تخصیص‌نیافته',unallocated_expense:'هزینه تخصیص‌نیافته',projected_profit:'نتیجه برآوردی',documented_balance:'مانده محدوده اسناد'}[k])||k)+'</span><strong>'+esc(display(v,k))+'</strong><small>ریال · کل نتایج</small></article>').join('')+'</div>':'')+
    '<div class="table-wrap sy-report-table-wrap"><table class="sy-report-table"><thead><tr>'+columns.map(([k,t])=>'<th scope="col">'+esc(t)+'</th>').join('')+'</tr></thead><tbody>'+data.items.map(row=>'<tr>'+columns.map(([k,t])=>'<td data-label="'+esc(t)+'">'+esc(display(row[k],k))+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>'+(data.items.length?'':'<p>رکوردی یافت نشد.</p>');
   if(catalog.some(r=>r.key==='financial-snapshot-list')&&session?.permissions?.includes('finance.manage')&&['trial-balance','general-ledger','profit-loss','balance-sheet','cash-flow','monthly-results','yearly-results','profit-by-school','profit-by-service','profit-by-driver'].includes(selected().key)){
    const archive=document.createElement('button');archive.type='button';archive.textContent='بایگانی همین تصویر گزارش';
    archive.onclick=()=>{if(applied)reportArchiveDialog(agency,new URLSearchParams(applied),selected().key);};box.prepend(archive);
   }
   if(['student-dossier','driver-dossier','vehicle-dossier'].includes(selected().key)){
    const header=document.createElement('section');header.className='panel';
    const name=data.items.find(row=>row.student_name)?.student_name||data.items.find(row=>row.driver_name)?.driver_name||data.items.find(row=>row.plate)?.plate;
    header.innerHTML='<h3>'+esc(name?'پرونده '+name:'پرونده منتخب')+'</h3><p>بخش مورد نیاز را انتخاب کنید. چاپ و خروجی، تمام ردیف‌های فیلتر انتخابی را شامل می‌شود.</p>';
    const controls=document.createElement('div');controls.className='member-actions';
    const section=form.querySelector('[name="section"]');
    for(const option of section.options){
     const btn=document.createElement('button');btn.type='button';btn.textContent=option.value?option.textContent:'همه بخش‌ها';btn.setAttribute('aria-pressed',String(section.value===option.value));
     if(section.value===option.value)btn.className='primary';
     btn.onclick=()=>{section.value=option.value;reset();form.requestSubmit();};controls.append(btn);
    }
    header.append(controls);box.prepend(header);
   }
   if(selected().supervisionSource){
    const controls=document.createElement('div');controls.className='member-actions';
    for(const entry of catalog.filter(r=>r.supervisionSource&&r.key!==selected().key)){
     const button=document.createElement('button');button.type='button';button.textContent=entry.title;button.onclick=()=>{$('reportResource').value=entry.key;setup();form.requestSubmit();};controls.append(button);
    }
    const rows=box.querySelectorAll('tbody tr');
    data.items.forEach((row,i)=>{
      const first=rows[i]?.cells[0];if(!first)return;
      if(data.columns.before_json||data.columns.after_json){const b=document.createElement('button');b.type='button';b.className='link';b.textContent='مشاهده قبل و بعد';b.onclick=()=>supervisionDiff(row);first.append(document.createElement('br'),b);}
      if(typeof window.openSupervisionSource==='function'&&row.entity_type&&/^[1-9]\d*$/.test(String(row.entity_id||''))){const b=document.createElement('button');b.type='button';b.className='link';b.textContent='رکورد مرتبط';b.onclick=()=>window.openSupervisionSource(row.entity_type,row.entity_id);first.append(document.createElement('br'),b);}
      if(row.correlation_id&&catalog.some(r=>r.key==='supervision-requests')&&selected().key!=='supervision-requests'&&row.agency_id){const b=document.createElement('button');b.type='button';b.className='link';b.textContent='درخواست مرتبط';b.onclick=()=>{$('reportResource').value='supervision-requests';setup();form.elements.correlationId.value=row.correlation_id;form.requestSubmit();};first.append(document.createElement('br'),b);}
    });
    box.prepend(controls);
   }
   if(selected().schoolOperations){
    const controls=document.createElement('div');controls.className='member-actions';
    const go=(key,filter={})=>{if(!catalog.some(r=>r.key===key))return;$('reportResource').value=key;setup();for(const [name,value] of Object.entries(filter)){const el=form.elements[name];if(el&&value!==null&&value!==undefined)el.value=String(value);}if(!form.querySelector('[name="dateFrom"][required], [name="dateTo"][required]')||[...form.querySelectorAll('input[required]')].every(el=>el.value))form.requestSubmit();};
    for(const [key,label] of [['school-agency-overview','خلاصه یکتای شرکت'],['school-coverage','پوشش مدارس'],['school-capacity-status','وضعیت ظرفیت مدارس'],['school-grade-shift','پایه و شیفت'],['school-region-comparison','مقایسه نواحی'],['school-company-comparison','مدارس مشترک'],['service-operations','ظرفیت سرویس'],['service-shift-conflicts','تداخل برنامه'],['service-historical-identity','تاریخچه سرویس'],['service-activity-history','عملیات ثبت‌شده سرویس'],['school-service-movements','رویدادها'],['school-parent-feedback','بازخورد والدین'],['service-tariff-review','کنترل تعرفه'],['service-financial-evidence','آثار مالی تاریخی'],['profit-by-school','سود مستند مدرسه'],['profit-by-service','سود مستند سرویس'],['fm-03','ریز مستند حقوق']]){
     if(!catalog.some(r=>r.key===key)||key===selected().key)continue;
     const b=document.createElement('button');b.type='button';b.textContent=label;b.onclick=()=>{$('reportResource').value=key;setup();};controls.append(b);
    }
    const metric=data.columns.coverage_percent?'coverage_percent':data.columns.utilization_percent?'utilization_percent':null;
    if(metric){
      const chart=document.createElement('div');chart.className='panel';chart.innerHTML='<h3>مقایسه درصد در صفحه جاری</h3>'+data.items.filter(row=>row[metric]!==null&&row[metric]!==undefined&&Number.isFinite(Number(row[metric]))).map(row=>{const n=Number(row[metric]);return '<div style="display:grid;grid-template-columns:minmax(150px,1fr) 2fr;gap:8px;margin:6px 0"><span>'+esc((row.school_name||row.service_name||row.region||'—')+(row.company_name?' · '+row.company_name:'')+' · '+n.toLocaleString('fa-IR')+'٪')+'</span><div style="background:#e5edf5;border-radius:4px;height:12px;overflow:hidden"><div style="height:12px;background:'+(n>100?'#b45309':'#123b53')+';width:'+Math.max(0,Math.min(100,n))+'%"></div></div></div>';}).join('');
      box.insertBefore(chart,box.querySelector('.sy-report-table-wrap'));
    }
    const trs=box.querySelectorAll('tbody tr');
    data.items.forEach((row,i)=>{
      const first=trs[i]?.cells[0];if(!first)return;
      const schoolId=row.school_id,serviceId=row.service_id;
      const links=schoolId?[['school-dossier','پرونده جامع مدرسه',{schoolId}],['school-capacity-status','ظرفیت مدرسه',{schoolId}],['school-grade-shift','پایه و شیفت',{schoolId}],['service-operations','سرویس‌های مدرسه',{schoolId}],['school-service-movements','رویدادهای مستند',{schoolId}],['school-parent-feedback','بازخورد والدین',{schoolId}],['student-balances','مانده حساب دانش‌آموزان',{schoolId}],['profit-by-school','سود مستند مدرسه',{schoolId}]]:serviceId?[['service-dossier','پرونده جامع سرویس',{serviceId}],['service-activity-history','سوابق عملیات',{serviceId}],['service-historical-identity','هویت تاریخی',{serviceId}],['service-shift-conflicts','تداخل‌ها',{serviceId}],['service-financial-evidence','آثار مالی',{serviceId}],['fm-03','ریز حقوق مستند',{serviceId}],['service-tariff-review','کنترل تعرفه',{serviceId}],['profit-by-service','سود مستند سرویس',{serviceId}]]:[];
      for(const [key,label,filter] of links){if(!catalog.some(r=>r.key===key)||key===selected().key)continue;const b=document.createElement('button');b.type='button';b.textContent=label;b.className='link';b.onclick=()=>go(key,filter);first.append(document.createElement('br'),b);}
    });
    box.prepend(controls);
   }
   if(selected().fleetSource||['payroll-snapshots','driver-payable-review','payroll-adjustments'].includes(selected().key)){
    if(['fleet-capacity','fleet-historical-capacity','fleet-condition','driver-capacity','driver-document-status','vehicle-document-status','driver-performance'].includes(selected().key)){
     const field=selected().key.endsWith('document-status')?'document_state':selected().key==='driver-performance'?'audit_state':selected().key==='fleet-condition'?'operational_state':'capacity_state';
     if(data.columns[field]){
      const counts=new Map();for(const row of data.items)counts.set(row[field],(counts.get(row[field])||0)+1);
      const chart=document.createElement('div');chart.className='panel';chart.innerHTML='<h3>وضعیت‌های صفحه جاری</h3>'+[...counts].map(([key,n])=>'<div style="display:grid;grid-template-columns:minmax(130px,1fr) 2fr;gap:8px;margin:6px 0"><span>'+esc(display(key,field))+' · '+esc(n.toLocaleString('fa-IR'))+'</span><div style="background:#e5edf5;border-radius:4px;height:12px;overflow:hidden"><div style="height:12px;background:#123b53;width:'+(100*n/Math.max(1,data.items.length))+'%"></div></div></div>').join('');
      box.insertBefore(chart,box.querySelector('.sy-report-table-wrap'));
     }
    }
    const controls=document.createElement('div');controls.className='member-actions';
    for(const [key,label] of [['driver-capacity','ظرفیت رانندگان'],['fleet-capacity','ظرفیت خودروها'],['fleet-historical-capacity','ظرفیت تاریخی مستند'],['fleet-condition','وضعیت و فرسودگی مستند'],['driver-performance','کارنامه و رضایت والدین'],['driver-document-status','اعتبار مدارک راننده'],['vehicle-document-status','اعتبار مدارک خودرو'],['driver-work-summary','کارکرد'],['driver-temporary-summary','مدت یکتای جایگزینی'],['driver-payroll-estimate','برآورد مستقیم حقوق'],['driver-payroll-monthly','مقایسه ماهانه حقوق'],['payroll-snapshots','حقوق قطعی'],['payroll-adjustments','تعدیل حقوق'],['driver-payable-review','مانده مستند حقوق']]){
     if(!catalog.some(r=>r.key===key)||key===selected().key)continue;
     const button=document.createElement('button');button.type='button';button.textContent=label;button.onclick=()=>{$('reportResource').value=key;setup();};controls.append(button);
    }
    if(typeof can==='function'&&can('payroll')){const b=document.createElement('button');b.type='button';b.textContent='برآورد از موتور اصلی حقوق';b.onclick=()=>{location.hash='payroll';};controls.append(b);}
    box.prepend(controls);
   }
   if(selected().studentSource&&['student-monthly-movement','student-year-comparison'].includes(selected().key)&&data.items.length){
    const keys=selected().key==='student-monthly-movement'?['registered_count','terminated_count','suspended_count','resumed_count','transfer_count']:['current_records','contract_records','invoice_records','documented_students'];
    const values=keys.filter(k=>data.columns[k]).flatMap(k=>data.items.map(row=>({label:(row.period||row.academic_year||'')+' · '+data.columns[k],value:Number(row[k]??0)}))).filter(x=>Number.isFinite(x.value)&&x.value>=0);
    if(values.length){const max=Math.max(1,...values.map(x=>x.value)),chart=document.createElement('div');chart.className='panel';
     chart.innerHTML='<h3>نمودار آماری صفحه جاری</h3>'+values.map(x=>'<div style="display:grid;grid-template-columns:minmax(120px,1fr) 2fr;gap:8px;margin:6px 0"><span>'+esc(x.label)+' · '+esc(x.value.toLocaleString('fa-IR'))+'</span><div style="background:#e5edf5;border-radius:4px;height:12px;overflow:hidden"><div style="background:#123b53;height:12px;width:'+(100*x.value/max)+'%"></div></div></div>').join('');
     box.insertBefore(chart,box.querySelector('.sy-report-table-wrap'));
    }
   }
   if(selected().financialSource||selected().studentSource||selected().fleetSource||selected().schoolOperations||['students','drivers','vehicles'].includes(selected().key)){
    const labels={income:'درآمد',expense:'هزینه',profit:'نتیجه ثبت‌شده',receivable:'مانده فاکتور',credit_balance:'مازاد پرداخت',debit:'بدهکار',credit:'بستانکار',assets:'دارایی',liabilities:'بدهی'};
    const values=Object.entries(data.totals).filter(([k,v])=>labels[k]&&v!==null&&/^-?\d+(?:\.\d+)?$/.test(String(v)));
    if(values.length>1){
     // Chart only is approximate; labels and export remain exact strings.
     const max=Math.max(1,...values.map(([,v])=>Math.abs(Number(v))));
     const chart=document.createElement('div');chart.className='panel';
     chart.innerHTML='<h3>نمودار مقایسه‌ای جمع گزارش</h3>'+values.map(([k,v])=>'<div style="display:grid;grid-template-columns:minmax(100px,1fr) 2fr;gap:8px;margin:8px 0"><span>'+esc(labels[k])+' · '+esc(display(v,k))+'</span><div style="background:#e5edf5;height:16px;border-radius:4px;overflow:hidden"><div style="height:16px;background:'+(String(v).startsWith('-')?'#b45309':'#123b53')+';width:'+(Math.abs(Number(v))/max*100)+'%"></div></div></div>').join('');
     box.insertBefore(chart,box.querySelector('.sy-report-table-wrap'));
    }
    const trs=box.querySelectorAll('tbody tr');
    data.items.forEach((row,i)=>{
     const first=trs[i]?.cells[0],validId=/^[1-9]\d*$/.test(String(row.id??''));
     if(first&&!['driver-dossier','vehicle-dossier'].includes(selected().key)){
      for(const [kind,id] of [['driver',selected().key==='drivers'?row.id:row.driver_id],['vehicle',selected().key==='vehicles'?row.id:row.vehicle_id]]){
       if(!catalog.some(r=>r.key===kind+'-dossier')||!/^[1-9]\d*$/.test(String(id??'')))continue;
       const btn=document.createElement('button');btn.type='button';btn.className='link';btn.textContent=kind==='driver'?'پرونده راننده':'پرونده خودرو';
       btn.onclick=()=>openFleetDossier(kind,id);first.append(document.createElement('br'),btn);
      }
     }
     const studentId=selected().key==='students'?row.id:row.student_id;
     if(first&&selected().key!=='student-dossier'&&catalog.some(r=>r.key==='student-dossier')&&/^[1-9]\d*$/.test(String(studentId??''))&&(selected().studentSource||selected().key==='students')){
      const btn=document.createElement('button');btn.type='button';btn.className='link';btn.textContent='پرونده جامع دانش‌آموز';btn.onclick=()=>openDossier(studentId);first.append(document.createElement('br'),btn);
     }
     if(first&&validId&&catalog.some(r=>r.key==='profit-by-school')&&session?.permissions?.includes('finance.manage')&&['accounting-journal','unallocated-profit'].includes(selected().key)){
      const btn=document.createElement('button');btn.type='button';btn.className='link';btn.textContent='تخصیص مستند';btn.onclick=()=>reportAllocationDialog(row.id,agency);first.append(document.createElement('br'),btn);
     }
     if(first&&validId&&selected().key==='financial-snapshot-list'){
      for(const [format,label] of [['xlsx','Excel بایگانی'],['csv','CSV بایگانی'],['html','چاپ بایگانی']]){
       const btn=document.createElement('button');btn.type='button';btn.className='link';btn.textContent=label;
       btn.onclick=async()=>{const url='/api/v1/reports/archive/'+encodeURIComponent(row.id)+'?agencyId='+encodeURIComponent(agency)+'&format='+format;
        if(format==='html'){try{await openReportWindow(url,'ساخت نسخه چاپی گزارش بایگانی');}catch(e){notify(e.message,true);}return;}
        btn.disabled=true;try{await ServiceYarLoading.download(url,'financial-snapshot-'+row.id+'.'+format,{method:'GET'});}catch(e){notify(e.message,true);}finally{if(btn.isConnected)btn.disabled=false;}};
       first.append(document.createElement('br'),btn);
      }
     }
     if(selected().financialAudit){
      for(const [field,kind,label] of [['run_id','runs','کنترل کامل کسرها'],['payroll_id','payroll','مقایسه با موتور مالی']]){
       const id=row[field];if(!/^[1-9]\d*$/.test(String(id??''))||!trs[i]?.cells[0])continue;
       const btn=document.createElement('button');btn.type='button';btn.className='link';btn.textContent=label;
       btn.onclick=()=>financialAuditDrilldown(agency,kind,id);trs[i].cells[0].append(document.createElement('br'),btn);
      }
     }
     const refs=[['contract_id','/api/v1/contracts/','قرارداد'],['document_id','/api/v1/accounting/journal/','سند حسابداری'],['payroll_id','/api/v1/operations/payroll-documents/','سند حقوق'],['invoice_id','/api/v1/invoices/','فاکتور']];
     if(['invoice-aging','installment-due','future-invoice-commitments'].includes(selected().key))refs.push(['id','/api/v1/invoices/','فاکتور']);
     for(const [key,path,label] of refs){
      if(!row[key]||!/^[1-9]\d*$/.test(String(row[key])))continue;
      const td=trs[i]?.cells[0];if(!td)continue;
      const btn=document.createElement('button');btn.type='button';btn.className='link';btn.textContent='مشاهده '+label;
      btn.onclick=async()=>{try{
       const source=await api(path+encodeURIComponent(row[key])+'?agencyId='+encodeURIComponent(agency));
       if(!live())return;
       const fields=['document_no','document_date','status','title','amount','total_amount','date_from','date_to','description'];
       const details=fields.filter(k=>source[k]!==undefined).map(k=>'<p>'+esc(({document_no:'شماره سند',document_date:'تاریخ سند',status:'وضعیت',title:'عنوان',amount:'مبلغ',total_amount:'جمع مبلغ',date_from:'شروع',date_to:'پایان',description:'شرح'})[k])+': '+esc(display(source[k],k))+'</p>').join('');
       dialog(label,details+(Array.isArray(source.lines)?'<div class="table-wrap"><table><thead><tr><th>عنوان حساب / راننده</th><th>بدهکار / حقوق</th><th>بستانکار / پرداخت</th></tr></thead><tbody>'+source.lines.map(l=>'<tr><td>'+esc(l.title||[l.first_name,l.last_name].filter(Boolean).join(' '))+'</td><td>'+esc(l.debit??l.salary??'')+'</td><td>'+esc(l.credit??l.paid??'')+'</td></tr>').join('')+'</tbody></table></div>':''));
      }catch(err){notify(err.message,true);}};
      td.append(document.createElement('br'),btn);
     }
    });
   }
   $('reportPageLabel').textContent=String(currentPage)+' / '+String(Math.max(1,pages));$('reportPrev').disabled=currentPage<=1;$('reportNext').disabled=currentPage>=pages;buttons.forEach(b=>b.disabled=exportBusy);
  }catch(e){if(live()&&version===revision&&e.name!=='AbortError'){error.textContent=e.message;error.hidden=false;applied=null;}}
  finally{if(live()&&version===revision){box.removeAttribute('aria-busy');$('reportPreview').disabled=false;}}
 };
 const openDossier=id=>{
  if(!catalog.some(r=>r.key==='student-dossier'))return;
  $('reportResource').value='student-dossier';setup();form.querySelector('[name="studentId"]').value=String(id);form.requestSubmit();
 };
 const openFleetDossier=(kind,id)=>{
  const report=kind+'-dossier';if(!catalog.some(r=>r.key===report))return;
  $('reportResource').value=report;setup();form.querySelector('[name="'+kind+'Id"]').value=String(id);form.requestSubmit();
 };
 if($('openSupervisionReports'))$('openSupervisionReports').onclick=()=>{$('reportResource').value='supervision-history';setup();form.requestSubmit();};
 if($('openSchoolOperations'))$('openSchoolOperations').onclick=()=>{$('reportResource').value=catalog.some(r=>r.key==='school-coverage')?'school-coverage':catalog.some(r=>r.key==='service-operations')?'service-operations':catalog.find(r=>r.schoolOperations).key;setup();if(form.checkValidity())form.requestSubmit();};
 if($('openFleetReports'))$('openFleetReports').onclick=()=>{$('reportResource').value='fleet-capacity';setup();form.requestSubmit();};
 if($('openStudentReports'))$('openStudentReports').onclick=()=>{$('reportResource').value='students';setup();};
 if($('openFinancialAudit'))$('openFinancialAudit').onclick=()=>{$('reportResource').value='fm-15';setup();form.requestSubmit();};
 $('reportResource').onchange=setup;
 const groupSort=()=>{const d=selected(),on=Boolean(groupControl.value);measureControl.disabled=!on;$('reportEngineColumns').parentElement.hidden=on;$('reportSortBy').innerHTML=on?'<option value="record_count">تعداد</option><option value="group_value">گروه</option>'+(measureControl.value!=='count'?'<option value="measure_sum">جمع مبلغ</option>':''):d.columns.filter(c=>d.key!=='fm-10'||!['audit_state','rounding_note'].includes(c.key)).map(c=>'<option value="'+esc(c.key)+'">'+esc(c.label)+'</option>').join('');if(!on)$('reportSortBy').value='id';};
 const auto=()=>{if($('reportAutoPreview').checked&&form.checkValidity())previewTimer=setTimeout(()=>{if(live()&&form.checkValidity())form.requestSubmit();},500);};
 form.addEventListener('change',e=>{if(e.target===groupControl||e.target===measureControl)groupSort();if(e.target.id!=='reportResource'){reset();auto();}});
 form.addEventListener('input',e=>{if(e.target.tagName==='INPUT'&&e.target.type!=='checkbox'){reset();auto();}});
 form.onsubmit=e=>{e.preventDefault();if($('reportPreview').disabled)return;try{clearTimeout(previewTimer);show(1,query());}catch(err){error.textContent=err.message;error.hidden=false;}};
 const templateStatus=t=>$('reportTemplateStatus').textContent=t;
 const safeFilters=new Set(['dateFrom','dateTo','asOf','weekAnchor','active','shift','status','serviceStatus','schoolType','partyType','direction','method','grade','academicYear','vehicleClass','documentState','capacityState','operationState','periodKind','balanceState','eventType','auditModule','auditOperation','httpStatus']);
 const safeValue=(el,v)=>safeFilters.has(el.name)&&typeof v==='string'&&v.length<=40&&(v===''||(el.tagName==='SELECT'&&[...el.options].some(o=>o.value===v))||(['dateFrom','dateTo','asOf','weekAnchor'].includes(el.name)&&/^\d{4}-\d{2}-\d{2}$/.test(v))||(['grade','academicYear','httpStatus'].includes(el.name)&&/^[0-9۰-۹\-\/]{1,15}$/.test(v)));
 $('reportSaveTemplate').onclick=()=>{if(!persistAllowed){templateStatus('ذخیره در این نشست مجاز نیست.');return;}const d=selected(),fields={};for(const el of $('reportEngineFilters').querySelectorAll('[name]'))if(safeValue(el,el.value))fields[el.name]=el.value;prefs.templates[d.key]={fields,columns:[...form.querySelectorAll('[name=reportColumn]')].map(el=>({key:el.value,checked:el.checked})),group:groupControl.value,measure:measureControl.value,sort:$('reportSortBy').value,dir:$('reportSortDir').value,size:$('reportPageSize').value};savePrefs();templateStatus('تنظیمات این گزارش ذخیره شد.');};
 $('reportLoadTemplate').onclick=()=>{const d=selected(),t=prefs.templates[d.key];if(!t||typeof t!=='object'){templateStatus('تنظیمات ذخیره‌شده وجود ندارد.');return;}setup();for(const [k,v] of Object.entries(t.fields||{})){const el=form.elements[k];if(el&&safeValue(el,v))el.value=v;}const colHost=$('reportEngineColumns');if(Array.isArray(t.columns))for(const item of t.columns){const el=[...colHost.querySelectorAll('[name=reportColumn]')].find(x=>x.value===item?.key);if(el){el.checked=item.checked===true;colHost.append(el.closest('.sy-report-column'));}}if([...groupControl.options].some(o=>o.value===t.group))groupControl.value=t.group;if([...measureControl.options].some(o=>o.value===t.measure))measureControl.value=t.measure;groupSort();for(const [id,value] of [['reportSortBy',t.sort],['reportSortDir',t.dir],['reportPageSize',t.size]])if([...$(id).options].some(o=>o.value===value))$(id).value=value;reset();templateStatus('تنظیمات بازیابی شد؛ پیش‌نمایش جدید بگیرید.');};
 $('reportDeleteTemplate').onclick=()=>{delete prefs.templates[selected().key];savePrefs();templateStatus('تنظیمات حذف شد.');};
 $('clearReportFilters').onclick=setup;
 $('reportPrev').onclick=()=>{if(applied&&currentPage>1)show(currentPage-1,applied);};
 $('reportNext').onclick=()=>{if(applied&&currentPage<pages)show(currentPage+1,applied);};
 for(const button of buttons)button.onclick=async()=>{
  if(!applied||exportBusy)return;const p=new URLSearchParams(applied),format=button.dataset.export,reportKey=selected().key,count=confirmedCount,exportRevision=revision;p.set('format',format);p.delete('limit');
  exportBusy=true;buttons.forEach(b=>b.disabled=true);const oldText=button.textContent;button.textContent='در حال تهیه فایل…';
   try{if(format==='html')await openReportWindow('/api/v1/reports/download?'+p,'ساخت نسخه چاپی گزارش');
    else if(format==='pdf')await downloadReportPdf(p,reportKey+'-report.pdf',count);
   else await window.ServiceYarLoading.download('/api/v1/reports/download?'+p,reportKey+'-report.'+format,{method:'GET'});}
  catch(e){if(live()&&exportRevision===revision){error.textContent=e.message;error.hidden=false;}}
  finally{exportBusy=false;if(live()){button.textContent=oldText;if(applied&&!$('reportPreview').disabled)buttons.forEach(b=>b.disabled=false);}}
 };
 setup();
 const requested=window.serviceyarStudentDossierRequest;delete window.serviceyarStudentDossierRequest;
 if(requested&&String(requested.agency)===agency&&catalog.some(r=>r.key==='student-dossier'))openDossier(requested.id);
 const supervisionRequest=window.serviceyarSupervisionRequest;delete window.serviceyarSupervisionRequest;
 if(supervisionRequest&&String(supervisionRequest.agency)===agency){
  if(catalog.some(r=>r.key==='supervision-history')){$('reportResource').value='supervision-history';setup();form.elements.entityType.value=supervisionRequest.entityType;form.elements.entityId.value=String(supervisionRequest.id);form.requestSubmit();}
  else notify('گزارش نظارتی در دسترس نیست؛ نصب میگریشن ۰۲۰۵ و مجوزهای نظارتی را بررسی کنید.',true);
 }
 const fleetRequest=window.serviceyarFleetDossierRequest;delete window.serviceyarFleetDossierRequest;
 if(fleetRequest&&String(fleetRequest.agency)===agency&&['driver','vehicle'].includes(fleetRequest.kind))openFleetDossier(fleetRequest.kind,fleetRequest.id);
}

async function boot(){try{const authStatus=await api('/api/v1/auth/status');if(!authStatus.authenticated)throw new Error('GUEST_SESSION');session=await api('/api/v1/auth/me');if((session.roles||[]).some(r=>r==='parent_portal'||r==='driver_portal'||r==='representative_portal')&&!(session.roles||[]).some(r=>!['parent_portal','driver_portal','representative_portal'].includes(r))){
 window.serviceyarPortalActive=true;window.serviceyarSessionActive=true;window.serviceyarPublic?.hide();
 $('login').hidden=true;$('app').hidden=false;
 try{await window.serviceyarPortal.mount(session)}catch(portalError){
   $('content').innerHTML='<div class="error">'+esc(portalError.message||'بارگذاری پنل شخصی ناموفق بود.')+'</div>';
 }return;
}await ensureOperationsModule();window.serviceyarPortalActive=false;$('app').classList.remove('sy-portal-mode');
const accountMenu=document.getElementById('syAccountMenu');if(accountMenu)accountMenu.hidden=false;
syncSessionAgencyContext();const isSuperAdmin=isPlatformAdminSession();const route=location.hash.slice(1).split('/')[0];if(session.impersonation){if(route.startsWith('admin-')||route==='companies'||route==='admin')history.replaceState(history.state,'',location.pathname+location.search+'#dashboard');}else if(isSuperAdmin&&!route.startsWith('admin-')){history.replaceState(history.state,'',location.pathname+location.search+'#admin-dashboard');}window.serviceyarSessionActive=true;window.serviceyarPublic?.hide();renderNav();$('login').hidden=true;$('app').hidden=false;render()}catch(e){
 if(session&&String(e.message||'').includes('بارگذاری بخش عملیاتی سامانه ناموفق بود')){
  window.serviceyarSessionActive=true;
  window.serviceyarPublic?.hide();
  $('app').hidden=false;$('login').hidden=true;
  $('content').innerHTML='<section class="panel"><h2>بارگذاری کامل نشد</h2><p class="error">'+esc(e.message)+'</p><button type="button" id="retryOperationsLoad" class="primary">تلاش مجدد برای بارگذاری</button></section>';
  $('retryOperationsLoad').onclick=()=>void boot();
  return;
 }
 session=null;agencies=[];currentAgency=null;window.serviceyarSessionActive=false;window.serviceyarPortalActive=false;$('app').classList.remove('sy-portal-mode');$('app').hidden=true;await window.serviceyarPublic?.show();
}}
// Remove legacy credential query parameters before any app routing or navigation.
(function clearLeakedLoginQuery(){
 const params=new URLSearchParams(location.search);
 if(![...params.keys()].some(key=>/^(username|password|passwd|pass)$/i.test(key)))return;
 for(const key of [...params.keys()])if(/^(username|password|passwd|pass)$/i.test(key))params.delete(key);
 const clean=location.pathname+(params.toString()?'?'+params.toString():'')+location.hash;
 history.replaceState(history.state,'',clean);
})();
$('loginForm').addEventListener('submit',async e=>{e.preventDefault();const username=$('username').value.trim().replace(/[۰-۹]/g,ch=>String(ch.charCodeAt(0)-1776)).replace(/[٠-٩]/g,ch=>String(ch.charCodeAt(0)-1632)),password=$('password').value,button=$('loginSubmit'),error=$('loginError');error.hidden=true;error.textContent='';$('username').removeAttribute('aria-invalid');$('password').removeAttribute('aria-invalid');if(!username||!password){error.textContent=!username?'نام کاربری را وارد کنید.':'رمز عبور را وارد کنید.';error.hidden=false;(!username?$('username'):$('password')).setAttribute('aria-invalid','true');(!username?$('username'):$('password')).focus();return}button.disabled=true;button.classList.add('is-loading');button.querySelector('span').textContent='در حال بررسی اطلاعات...';try{const d=await api('/api/v1/auth/login',{method:'POST',body:JSON.stringify({username,password})});session={user:d.user,csrfToken:d.csrfToken};const m=await api('/api/v1/auth/me');session={...session,...m};
if((session.roles||[]).some(r=>['parent_portal','driver_portal','representative_portal'].includes(r))&&!(session.roles||[]).some(r=>!['parent_portal','driver_portal','representative_portal'].includes(r))){
 $('password').value='';window.serviceyarPortalActive=true;window.serviceyarSessionActive=true;window.serviceyarPublic?.hide();$('login').hidden=true;$('app').hidden=false;
 try{await window.serviceyarPortal.mount(session);}
 catch(portalError){$('content').innerHTML='<div class="error">'+esc(portalError.message||'بارگذاری پنل شخصی ناموفق بود.')+'</div>';}
 return;
}
await ensureOperationsModule();syncSessionAgencyContext();$('password').value='';window.serviceyarSessionActive=true;window.serviceyarPublic?.hide();$('app').hidden=false;if(isPlatformAdminSession())history.replaceState(history.state,'',location.pathname+location.search+'#admin-dashboard');else if(['login','home','about','contact','features','faq','admin-dashboard'].includes(location.hash.slice(1)))history.replaceState(history.state,'',location.pathname+location.search+'#dashboard');renderNav();render()}catch(e){error.textContent=e.message||'ورود انجام نشد؛ اطلاعات واردشده را بررسی کنید.';error.hidden=false;if(/نام کاربری/.test(error.textContent)){$('username').setAttribute('aria-invalid','true');$('username').focus()}else if(/رمز عبور|حساب کاربری غیرفعال/.test(error.textContent)){$('password').setAttribute('aria-invalid','true');$('password').focus()}else $('username').focus()}finally{button.disabled=false;button.classList.remove('is-loading');button.querySelector('span').textContent='ورود به سامانه'}});
async function returnFromImpersonation(){if(window.serviceyarAdminDriverInspection){window.location.replace(window.location.pathname+window.location.search+'#admin-dashboard');window.location.reload();return;}const button=$('syAdminReturn');if(button)button.disabled=true;try{await api('/api/v1/admin/impersonation/stop',{method:'POST',headers:{'X-CSRF-Token':session.csrfToken}});history.replaceState(history.state,'',location.pathname+location.search+'#admin-dashboard');await boot();}catch(error){alert(error.message||'بازگشت به پنل ادمین ناموفق بود.');if(button)button.disabled=false;}}
$('syAdminReturn')?.addEventListener('click',returnFromImpersonation);
$('logout').addEventListener('click',async()=>{if(window.serviceyarAdminDriverInspection){window.location.replace(window.location.pathname+window.location.search+'#admin-dashboard');window.location.reload();return;}if(session?.impersonation){await returnFromImpersonation();return;}try{await api('/api/v1/auth/logout',{method:'POST',headers:{'X-CSRF-Token':session.csrfToken}})}finally{session=null;window.serviceyarSessionActive=false;$('app').hidden=true;history.replaceState(history.state,'',location.pathname+location.search+'#home');await window.serviceyarPublic?.show()}});
$('agencySelect')?.addEventListener('change',e=>{if(isPlatformAdminSession()||session?.impersonation)return;const selected=(agencies||[]).find(a=>String(a.id)===e.target.value);if(selected){currentAgency=selected;render()}});
addEventListener('hashchange',()=>{if(!session)return;if(window.serviceyarPortalActive||window.serviceyarAdminDriverInspection){window.serviceyarPortal?.selectPortalRoute(location.hash.slice(1));return;}render()});
if(document.readyState==='loading'||document.readyState==='interactive')document.addEventListener('DOMContentLoaded',()=>void boot(),{once:true});else void boot();

$('togglePassword')?.addEventListener('click',()=>{const input=$('password'),button=$('togglePassword'),show=input.type==='password';input.type=show?'text':'password';button.textContent=show?'پنهان':'نمایش';button.setAttribute('aria-label',show?'پنهان کردن رمز عبور':'نمایش رمز عبور');button.setAttribute('aria-pressed',String(show));input.focus()});
$('username')?.addEventListener('input',()=>{$('username').removeAttribute('aria-invalid');if(!$('loginError').hidden){$('loginError').hidden=true}});
$('password')?.addEventListener('input',()=>{$('password').removeAttribute('aria-invalid');if(!$('loginError').hidden){$('loginError').hidden=true}});
