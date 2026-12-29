/* Super-admin Sepand registry file import. Uses the two official XLSX files. */
async function sepandAdminPanel(anchor){
 const panel=document.createElement('section');panel.id='syAdminSepand';panel.className='panel sy-super-admin-card sy-sepand-admin';
 panel.innerHTML='<header class="sy-settings-section-head"><div><h2>ورود و به‌روزرسانی اطلاعات سپند</h2><p>اطلاعات رانندگان، خودروها و پرونده‌های دانش‌آموزان را با پیش‌نمایش و کنترل تطبیق وارد کنید.</p></div></header>'+
 '<section class="sy-sepand-class-recovery"><h3>بازیابی کلاس تعرفه خودروهای قبلی</h3><p>کلاس خودروهایی که پس از ایمپورت خالی مانده‌اند، فقط با شواهد قطعی پلاک، VIN و دانش‌آموزان همان سرویس بازیابی می‌شود. کلاس‌های معتبر فعلی و سوابق مالی تغییر نمی‌کنند.</p><div class="member-actions"><button type="button" id="sySepandClassPreview">بررسی کلاس‌های خالی</button><button type="button" id="sySepandClassRestore" disabled>بازیابی کلاس‌های تأییدشده</button></div><div id="sySepandClassResult" aria-live="polite"></div></section>'+
 '<section class="sy-sepand-db-health" aria-label="وضعیت ساختار پایگاه داده"><div id="sySepandDbStatus" role="status">در حال بررسی آماده‌بودن دیتابیس سپند…</div><button type="button" id="sySepandDbRepair" hidden>آماده‌سازی دیتابیس سپند</button><p class="muted">قبل از تغییر ساختار دیتابیس، از اطلاعات هاست نسخه پشتیبان تهیه کنید. آماده‌سازی صرفاً ستون‌ها و جدول‌های لازم را اضافه می‌کند.</p></section>'+
 '<form id="sySepandImport"><div class="form-grid"><label>فایل رانندگان سپند (XLSX)<input type="file" name="drivers" accept=".xlsx" required></label><label>فایل خودروهای سپند (XLSX)<input type="file" name="vehicles" accept=".xlsx" required></label></div><p class="muted">اگر شرکت در سامانه نباشد، پس از کنترل پیش‌نمایش با نام و شناسهٔ ملی موجود در فایل ساخته می‌شود. برای شرکت‌های فاقد نام یا دارای تطبیق مبهم، مقصد را دستی انتخاب کنید.</p><div id="sySepandMapping" class="sy-sepand-mappings"></div><div class="member-actions"><button type="button" id="sySepandPreview" class="primary">پیش‌نمایش و تطبیق شرکت‌ها</button><button type="button" id="sySepandApply" disabled>تأیید و اعمال به‌روزرسانی</button></div></form><div id="sySepandResult" aria-live="polite" role="status"></div>'+
 '<form id="sySepandImport"><div class="form-grid"><label>فایل رانندگان سپند (XLSX)<input type="file" name="drivers" accept=".xlsx" required></label><label>فایل خودروهای سپند (XLSX)<input type="file" name="vehicles" accept=".xlsx" required></label></div><p class="muted">اگر شرکت در سامانه نباشد، پس از کنترل پیش‌نمایش با نام و شناسهٔ ملی موجود در فایل ساخته می‌شود. برای شرکت‌های فاقد نام یا دارای تطبیق مبهم، مقصد را دستی انتخاب کنید.</p><div id="sySepandMapping" class="sy-sepand-mappings"></div><div class="member-actions"><button type="button" id="sySepandPreview" class="primary">پیش‌نمایش و تطبیق شرکت‌ها</button><button type="button" id="sySepandApply" disabled>تأیید و اعمال به‌روزرسانی</button></div></form><div id="sySepandResult" aria-live="polite" role="status"></div>'+
 '<section class="sy-sepand-students-import"><h3>همگام‌سازی پرونده‌های دانش‌آموزان</h3><p>فایل گزارش دانش‌آموزان سپند نام دانش‌آموز یا نام شرکت را ندارد. رکورد موجود با کد ملی یکتا به‌روزرسانی می‌شود؛ اگر مدرسه در شرکت مشخص‌شده نباشد، مدرسه با نام و در صورت وجود کد فایل ساخته می‌شود. شرکت باید از قبل در سامانه باشد یا ابتدا از گزارش رانندگان سپند وارد شود. نام پروندهٔ تازه «دانش‌آموز سپند» ثبت می‌شود. تخصیص سرویس، قرارداد، صورتحساب و پرداخت تغییر نمی‌کنند.</p><form id="sySepandStudentImport"><div class="form-grid"><label>فایل دانش‌آموزان سپند (XLSX)<input type="file" name="students" accept=".xlsx" required></label></div><div class="member-actions"><button type="button" id="sySepandStudentPreview" class="primary">بررسی فایل دانش‌آموزان</button><button type="button" id="sySepandStudentApply" disabled>تأیید و ثبت موارد قابل تطبیق</button></div></form><div id="sySepandStudentResult" aria-live="polite" role="status"></div></section>';
 anchor.after(panel);
 const form=panel.querySelector('form'),preview=panel.querySelector('#sySepandPreview'),apply=panel.querySelector('#sySepandApply'),mapping=panel.querySelector('#sySepandMapping'),result=panel.querySelector('#sySepandResult');
 const classPreview=panel.querySelector('#sySepandClassPreview'),classRestore=panel.querySelector('#sySepandClassRestore'),classResult=panel.querySelector('#sySepandClassResult');
 const classTable=data=>{
  const summary='<div class="sy-sepand-stats">'+[
   ['خودروهای بررسی‌شده',data.vehiclesChecked],['دارای کلاس معتبر',data.classesAlreadyPresent],
   ['قابل بازیابی',data.recoverable],['نیازمند بررسی دستی',data.needManualReview]
  ].map(([label,count])=>'<div><span>'+esc(label)+'</span><b>'+number(count||0)+'</b></div>').join('')+'</div>';
  const recoverable=(data.candidates||[]).length?
   '<details><summary>نمونه خودروهای قابل بازیابی</summary>'+simpleTable(['شناسه شرکت','پلاک','VIN','راننده','کلاس قابل بازیابی'],data.candidates.map(v=>[number(v.agencyId),v.plate||'—',v.vin||'—',v.driverNames||'—',number(v.vehicleClass)]))+'</details>':'';
  const unresolved=(data.unresolved||[]).length?
   '<details><summary>موارد نیازمند بررسی دستی (تا ۱۵۰ مورد)</summary>'+simpleTable(['شناسه شرکت','پلاک','VIN','راننده','علت'],data.unresolved.map(v=>[number(v.agencyId),v.plate||'—',v.vin||'—',v.driverNames||'—',v.reason]))+'</details>':'';
  return summary+recoverable+unresolved;
 };
 classPreview.onclick=async()=>{
  classPreview.disabled=true;classRestore.disabled=true;classResult.textContent='در حال بررسی شواهد کلاس خودروها…';
  try{
   const data=await api('/api/v1/admin/sepand-registry/vehicle-classes');
   if(!panel.isConnected)return;
   classResult.innerHTML=classTable(data);
   classRestore.disabled=Number(data.recoverable||0)===0;
  }catch(e){classResult.textContent='بررسی کلاس خودروها انجام نشد: '+e.message;}
  finally{classPreview.disabled=false;}
 };
 classRestore.onclick=async()=>{
  if(!confirm('پس از تهیه پشتیبان، کلاس‌های خالی خودروها فقط در موارد دارای شواهد معتبر بازیابی شوند؟ سایر فیلدها و مبالغ مالی تغییر نمی‌کنند.'))return;
  classRestore.disabled=true;classResult.textContent='در حال بازیابی کلاس‌های دارای مدرک معتبر…';
  try{
   const data=await api('/api/v1/admin/sepand-registry/vehicle-classes',{method:'POST',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify({confirm:'RESTORE_VEHICLE_TARIFF_CLASSES'})});
   if(!panel.isConnected)return;
   classResult.innerHTML='<p>تعداد کلاس‌های بازیابی‌شده: <strong>'+number(data.updated||0)+'</strong></p>'+classTable(data);
  }catch(e){classResult.textContent='بازیابی انجام نشد: '+e.message;}
 };
 const dbStatus=panel.querySelector('#sySepandDbStatus'),dbRepair=panel.querySelector('#sySepandDbRepair');
 const checkSchema=async()=>{
  dbStatus.textContent='در حال بررسی ساختار دیتابیس سپند…';
  try{
   const state=await api('/api/v1/admin/sepand-registry/schema');
   if(!panel.isConnected)return;
   dbStatus.textContent=state.ready?'ساختار دیتابیس سپند آماده است. می‌توانید پیش‌نمایش تهیه کنید.':'ساختار دیتابیس سپند ناقص است؛ '+number(state.missingColumns?.length||0)+' ستون، '+number(state.missingIndexes?.length||0)+' ایندکس و '+number(Number(!!state.missingAuditTable)+Number(!!state.missingStudentAuditTable))+' جدول سوابق باید آماده شود.';
   dbRepair.hidden=!!state.ready;
  }catch(e){
   if(!panel.isConnected)return;
   dbStatus.textContent='بررسی وضعیت دیتابیس پاسخ معتبر نداد: '+e.message+'؛ می‌توانید بررسی فایل را اجرا کنید تا خطای دقیق مشخص شود یا پس از پشتیبان‌گیری، آماده‌سازی ساختار را امتحان کنید.';
   // A broken health endpoint must never lock both the repair operation
   // and the read-only file preview. The server independently validates
   // database readiness before any write.
   dbRepair.hidden=false;
  }finally{
   preview.disabled=false;
  }
 };
 dbRepair.onclick=async()=>{
  if(!confirm('پس از تهیه نسخه پشتیبان، ستون‌ها و جدول‌های سپند در دیتابیس ساخته شوند؟ هیچ داده راننده یا خودرویی حذف نمی‌شود.'))return;
  dbRepair.disabled=true;dbStatus.textContent='در حال آماده‌سازی ساختار دیتابیس سپند…';
  try{
   await api('/api/v1/admin/sepand-registry/schema',{method:'POST',headers:{'X-CSRF-Token':session.csrfToken},body:JSON.stringify({confirm:'REPAIR_SEPAND_SCHEMA'})});
   await checkSchema();
  }catch(e){dbStatus.textContent='آماده‌سازی دیتابیس انجام نشد: '+e.message+'؛ ابتدا مجوز ALTER/CREATE پایگاه داده و وجود مهاجرت 0103 را بررسی کنید.';dbRepair.hidden=false;}
  finally{dbRepair.disabled=false;preview.disabled=false;}
 };
 void checkSchema();
 let digest='',report=null;
 const faDigits=value=>String(value??'').replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
 const mappingValue=()=>Object.fromEntries([...mapping.querySelectorAll('[data-national]')].filter(s=>s.value).map(s=>[s.dataset.national,Number(s.value)]));
 const refreshAllowed=()=>{const ss=[...mapping.querySelectorAll('[data-national]')],v=ss.map(s=>s.value).filter(Boolean),blocked=!!report?.unmatched?.some(c=>c.canMap===false);apply.disabled=!digest||blocked||v.length!==ss.length||new Set(v).size!==v.length;};
 const summary=d=>{
  const c=d.counts||{};
  result.innerHTML=(d.alreadyImported?'<p>این دو فایل قبلاً وارد شده‌اند و مجدداً تغییری اعمال نشد.</p>':'')+
   '<div class="sy-sepand-stats">'+[['ردیف رانندگان',c.driversSource],['ردیف خودروها',c.vehiclesSource],['شرکت جدید',d.applied?c.companiesCreated:(d.companiesToCreate||[]).length],['راننده جدید',c.driversCreated],['راننده به‌روزرسانی',c.driversUpdated],['خودروی جدید',c.vehiclesCreated],['خودروی به‌روزرسانی',c.vehiclesUpdated],['راننده نیازمند بررسی',c.driversSkipped],['خودروی نیازمند بررسی',c.vehiclesSkipped]].map(([l,n])=>'<div><span>'+esc(l)+'</span><b>'+number(n||0)+'</b></div>').join('')+'</div>'+
   (d.issues?.length?'<details open><summary>موارد نیازمند بررسی</summary>'+simpleTable(['گزارش','ردیف','علت'],d.issues.map(i=>[i.type==='drivers'?'رانندگان':'خودروها',number(i.line),i.message]))+'</details>':'<p>خطای ردیف گزارش نشده است.</p>');
 };
 const send=async mode=>{
  if(!form.reportValidity())return;
  const button=mode==='apply'?apply:preview;button.disabled=true;result.textContent=mode==='apply'?'در حال به‌روزرسانی اطلاعات…':'در حال تحلیل فایل‌ها…';
  try{
   const body=new FormData(form);body.set('mode',mode);body.set('digest',digest);body.set('companyMapping',JSON.stringify(mappingValue()));
   const response=await fetch('/api/v1/admin/sepand-registry/import',{method:'POST',credentials:'same-origin',headers:{'X-CSRF-Token':session.csrfToken,'Accept':'application/json'},body});
   const packet=await response.json().catch(()=>({}));if(!response.ok||!packet.ok)throw new Error(packet?.error?.message||'خطا در تحلیل اطلاعات سپند');
   const data=packet.data;summary(data);
   if(mode==='apply'&&Number(data.counts?.vehicleClassesRecovered||0)>0){
    result.insertAdjacentHTML('beforeend','<p>کلاس تعرفه '+number(data.counts.vehicleClassesRecovered)+' خودرو نیز از سوابق معتبر بازیابی شد.</p>');
   }
   if(mode==='preview'){
    digest=data.digest;report=data;
    const opts=(data.companies||[]).map(c=>'<option value="'+esc(c.id)+'">'+esc(c.name)+(c.nationalId?' ('+esc(c.nationalId)+')':'')+'</option>').join('');
    mapping.innerHTML=(data.companiesToCreate?.length?'<h3>شرکت‌های تازه</h3><p>این شرکت‌ها در سامانه نیستند و با مشخصات موجود در فایل ساخته می‌شوند:</p>'+simpleTable(['نام شرکت','شناسهٔ ملی'],data.companiesToCreate.map(c=>[c.name,faDigits(c.nationalId)])):'')+
     (data.unmatched?.length?'<h3>تطبیق شرکت‌های نیازمند بررسی</h3><p>برای شرکت فاقد نام یا دارای تطبیق مبهم، مقصد را انتخاب کنید؛ شناسهٔ نامعتبر باید در فایل اصلاح شود.</p>'+data.unmatched.map(c=>'<label>'+esc(c.name||'نام شرکت در فایل موجود نیست')+' · '+esc(faDigits(c.nationalId||''))+(c.reason?'<small>'+esc(c.reason)+'</small>':'')+(c.canMap?'<select data-national="'+esc(c.nationalId)+'"><option value="">انتخاب شرکت متناظر</option>'+opts+'</select>':'')+'</label>').join(''):'')+
     (!data.companiesToCreate?.length&&!data.unmatched?.length?'<p>شرکت‌های گزارش با سامانه تطبیق داده شدند.</p>':'');
    mapping.querySelectorAll('select').forEach(el=>el.onchange=refreshAllowed);refreshAllowed();
   }else{digest='';apply.disabled=true;lookupCache={};}
  }catch(e){result.textContent='عملیات انجام نشد: '+e.message;if(mode==='apply')apply.disabled=false;}
  finally{if(mode==='preview')preview.disabled=false;}
 };
 form.querySelectorAll('input[type=file]').forEach(input=>input.addEventListener('change',()=>{digest='';report=null;apply.disabled=true;mapping.textContent='';result.textContent='فایل تغییر کرد؛ ابتدا پیش‌نمایش جدید بگیرید.';}));
 preview.onclick=()=>send('preview');
 apply.onclick=()=>{if(!digest||!report)return;const newCount=Number(report.companiesToCreate?.length||0);if(confirm('اطلاعات رانندگان و خودروهای تطبیق‌داده‌شده اعمال شود؟ '+(newCount?'شرکت تازه نیز با نام و شناسهٔ ملی فایل ساخته می‌شود. ':'')+'وضعیت فعالیت و سوابق مالی رانندگان تغییر نمی‌کند.'))send('apply');};
 const studentForm=panel.querySelector('#sySepandStudentImport'),studentPreview=panel.querySelector('#sySepandStudentPreview'),studentApply=panel.querySelector('#sySepandStudentApply'),studentResult=panel.querySelector('#sySepandStudentResult');
 let studentDigest='',studentReport=null;
 const renderStudentReport=data=>{
  const c=data.counts||{};const applied=!!data.applied||!!data.alreadyImported;
  const stats=applied?[
   ['ردیف فایل',c.sourceRows],['پروندهٔ جدید',c.created??c.newCreated],['مدرسهٔ جدید',c.schoolsCreated],['پروندهٔ به‌روزشده',c.updated??c.existingWouldUpdate],['ردیف کنارگذاشته‌شده',c.skippedAfterRecheck??c.skipped]
  ]:[['ردیف فایل',c.sourceRows],['پروندهٔ موجود',c.existingMatched],['قابل به‌روزرسانی',c.existingWouldUpdate],['پروندهٔ جدید',c.newCreated],['مدرسهٔ جدید',c.schoolsToCreate],['بدون تطبیق/نامعتبر',c.skipped],['تکراری در فایل',c.duplicateSource]];
  studentResult.innerHTML=(data.alreadyImported?'<p>این فایل قبلاً ثبت شده است و دوباره اعمال نشد.</p>':'')+
   '<div class="sy-sepand-stats">'+stats.map(([label,value])=>'<div><span>'+esc(label)+'</span><b>'+number(value||0)+'</b></div>').join('')+'</div>'+
   (data.issues?.length?'<details open><summary>ردیف‌های نیازمند بررسی</summary>'+simpleTable(['نوع','ردیف','دلیل'],data.issues.map(i=>[i.type==='duplicate'?'تکراری':i.type==='school'?'مدرسه':i.type==='context'?'تطبیق شرکت':i.type==='field'?'مقدار فیلد':i.type==='ambiguous'?'چند پرونده':'کد ملی',number(i.line),i.message]))+'</details>':'<p>ردیف نیازمند بررسی گزارش نشد.</p>')+
   (Number(c.skipped||0)>Number(data.issues?.length||0)?'<p class="muted">فقط '+number(data.issues.length)+' مورد از '+number(c.skipped)+' ردیف نیازمند بررسی نمایش داده شده است؛ برای جلوگیری از گزارش ناقص، ابتدا موارد نمایان را رفع و پیش‌نمایش تازه بگیرید.</p>':'')+
   '<p class="muted">فقط اطلاعات هویتی و تماسِ غیرخالی بررسی می‌شوند؛ نام منبع، وضعیت سرویس و ستون‌های مالی در فایل موجود نیستند.</p>';
 };
 const sendStudents=async mode=>{
  if(!studentForm.reportValidity())return;
  const button=mode==='apply'?studentApply:studentPreview;button.disabled=true;
  studentResult.textContent=mode==='apply'?'در حال ثبت و به‌روزرسانی پرونده‌ها…':'در حال بررسی فایل دانش‌آموزان…';
  try{
   const body=new FormData(studentForm);body.set('mode',mode);body.set('digest',studentDigest);
   const response=await fetch('/api/v1/admin/sepand-registry/students/import',{method:'POST',credentials:'same-origin',headers:{'X-CSRF-Token':session.csrfToken,'Accept':'application/json'},body});
   const packet=await response.json().catch(()=>({}));if(!response.ok||!packet.ok)throw new Error(packet?.error?.message||'بررسی فایل دانش‌آموزان انجام نشد.');
   const data=packet.data;renderStudentReport(data);
   if(mode==='preview'){
    studentDigest=data.digest;studentReport=data;
    studentApply.disabled=Number(data.counts?.existingWouldUpdate||0)+Number(data.counts?.newCreated||0)+Number(data.counts?.schoolsToCreate||0)===0;
   }else{studentDigest='';studentReport=null;studentApply.disabled=true;}
  }catch(e){studentResult.textContent='عملیات انجام نشد: '+e.message;if(mode==='apply')studentApply.disabled=false;}
  finally{if(mode==='preview')studentPreview.disabled=false;}
 };
 studentForm.querySelector('input[type=file]').addEventListener('change',()=>{studentDigest='';studentReport=null;studentApply.disabled=true;studentResult.textContent='فایل تغییر کرد؛ پیش‌نمایش تازه بگیرید.';});
 studentPreview.onclick=()=>sendStudents('preview');
 studentApply.onclick=()=>{if(!studentDigest||!studentReport)return;if(confirm('موارد تأییدشدهٔ پیش‌نمایش ثبت شوند؟ مدرسه‌های تازه با نام و در صورت وجود کد فایل، و دانش‌آموزهای جدید با نام موقت ساخته می‌شوند. شرکتِ فایل دانش‌آموزان باید از قبل وارد شده باشد. سرویس‌ها و اطلاعات مالی تغییر نمی‌کنند.'))sendStudents('apply');};
}
