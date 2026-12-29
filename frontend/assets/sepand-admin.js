/* Super-admin Sepand registry file import. Uses the two official XLSX files. */
async function sepandAdminPanel(anchor){
 const panel=document.createElement('section');panel.id='syAdminSepand';panel.className='panel sy-super-admin-card sy-sepand-admin';
 panel.innerHTML='<header class="sy-settings-section-head"><div><h2>ورود و به‌روزرسانی اطلاعات سپند</h2><p>اطلاعات رانندگان، خودروها و پرونده‌های دانش‌آموزان را با پیش‌نمایش و کنترل تطبیق وارد کنید.</p></div></header>'+
 '<section class="sy-sepand-class-recovery"><h3>بازیابی کلاس تعرفه خودروهای قبلی</h3><p>کلاس خودروهایی که پس از ایمپورت خالی مانده‌اند، فقط با شواهد قطعی پلاک، VIN و دانش‌آموزان همان سرویس بازیابی می‌شود. کلاس‌های معتبر فعلی و سوابق مالی تغییر نمی‌کنند.</p><div class="member-actions"><button type="button" id="sySepandClassPreview">بررسی کلاس‌های خالی</button><button type="button" id="sySepandClassRestore" disabled>بازیابی کلاس‌های تأییدشده</button></div><div id="sySepandClassResult" aria-live="polite"></div></section>'+
 '<section class="sy-sepand-db-health" aria-label="وضعیت ساختار پایگاه داده"><div id="sySepandDbStatus" role="status">در حال بررسی آماده‌بودن دیتابیس سپند…</div><button type="button" id="sySepandDbRepair" hidden>آماده‌سازی دیتابیس سپند</button><p class="muted">قبل از تغییر ساختار دیتابیس، از اطلاعات هاست نسخه پشتیبان تهیه کنید. آماده‌سازی صرفاً ستون‌ها و جدول‌های لازم را اضافه می‌کند.</p></section>'+
 '<form id="sySepandImport"><div class="form-grid"><label>فایل رانندگان سپند (XLSX)<input type="file" name="drivers" accept=".xlsx" required></label><label>فایل خودروهای سپند (XLSX)<input type="file" name="vehicles" accept=".xlsx" required></label></div><p class="muted">اگر شرکت در سامانه نباشد، پس از کنترل پیش‌نمایش با نام و شناسهٔ ملی موجود در فایل ساخته می‌شود. برای شرکت‌های فاقد نام یا دارای تطبیق مبهم، مقصد را دستی انتخاب کنید.</p><div id="sySepandMapping" class="sy-sepand-mappings"></div><div class="member-actions"><button type="button" id="sySepandPreview" class="primary">پیش‌نمایش و تطبیق شرکت‌ها</button><button type="button" id="sySepandApply" disabled>تأیید و اعمال به‌روزرسانی</button></div></form><div id="sySepandResult" aria-live="polite" role="status"></div>'+
 '<section class="sy-sepand-students-import"><h3>همگام‌سازی پرونده‌های دانش‌آموزان</h3><p>فایل گزارش دانش‌آموزان سپند نام دانش‌آموز یا نام شرکت را ندارد. رکورد موجود با کد ملی یکتا به‌روزرسانی می‌شود؛ اگر مدرسه در شرکت مشخص‌شده نباشد، مدرسه با نام و در صورت وجود کد فایل ساخته می‌شود. شرکت باید از قبل در سامانه باشد یا ابتدا از گزارش رانندگان سپند وارد شود. نام پروندهٔ تازه «دانش‌آموز سپند» ثبت می‌شود. تخصیص سرویس، قرارداد، صورتحساب و پرداخت تغییر نمی‌کنند.</p><form id="sySepandStudentImport"><div class="form-grid"><label>فایل دانش‌آموزان سپند (XLSX)<input type="file" name="students" accept=".xlsx" required></label></div><div class="member-actions"><button type="button" id="sySepandStudentPreview" class="primary">بررسی فایل دانش‌آموزان</button><button type="button" id="sySepandStudentApply" disabled>تأیید و ثبت موارد قابل تطبیق</button></div></form><div id="sySepandStudentResult" aria-live="polite" role="status"></div></section>'+
 '<div class="sy-sepand-progress" id="sySepandProgress" hidden><div class="sy-sepand-progress-backdrop"></div><section class="sy-sepand-progress-dialog" role="dialog" aria-modal="true" tabindex="-1" aria-labelledby="sySepandProgressTitle" aria-describedby="sySepandProgressStatus"><header><h2 id="sySepandProgressTitle">در حال پردازش فایل</h2><button type="button" id="sySepandProgressClose" aria-label="بستن پنجره" disabled>×</button></header><p id="sySepandProgressStatus" role="status" aria-live="polite">در حال آماده‌سازی…</p><div class="sy-sepand-progress-track"><div id="sySepandProgressBar" role="progressbar" aria-label="درصد بارگذاری فایل" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div></div><div class="sy-sepand-progress-meta"><strong id="sySepandProgressPercent">۰٪</strong><span id="sySepandProgressPhase">درصد بارگذاری فایل</span></div><div class="sy-sepand-progress-counts"><div><span id="sySepandProgressImportedLabel">ثبت قطعی‌شده</span><b id="sySepandProgressImported">۰</b></div><div><span id="sySepandProgressRemainingLabel">در انتظار نتیجه</span><b id="sySepandProgressRemaining">—</b></div></div><p class="sy-sepand-progress-note" id="sySepandProgressNote">شمار ثبت نهایی پس از تأیید سرور نمایش داده می‌شود.</p></section></div>';
 anchor.after(panel);
 const progressModal=panel.querySelector('#sySepandProgress'),progressClose=panel.querySelector('#sySepandProgressClose'),progressBar=panel.querySelector('#sySepandProgressBar'),progressPercent=panel.querySelector('#sySepandProgressPercent'),progressPhase=panel.querySelector('#sySepandProgressPhase'),progressStatus=panel.querySelector('#sySepandProgressStatus'),progressImported=panel.querySelector('#sySepandProgressImported'),progressRemaining=panel.querySelector('#sySepandProgressRemaining'),progressImportedLabel=panel.querySelector('#sySepandProgressImportedLabel'),progressRemainingLabel=panel.querySelector('#sySepandProgressRemainingLabel'),progressNote=panel.querySelector('#sySepandProgressNote');
 let progressActive=false,progressCloseTimer=0;
 const setProgress=(percent,phase,status,busy=false)=>{const value=percent===null?null:Math.max(0,Math.min(100,percent));progressBar.style.width=(value===null?70:value)+'%';progressBar.classList.toggle('is-busy',busy);if(value===null)progressBar.removeAttribute('aria-valuenow');else progressBar.setAttribute('aria-valuenow',String(value));progressPercent.textContent=value===null?'۱۰۰٪ بارگذاری':number(value)+'٪';progressPhase.textContent=phase;progressStatus.textContent=status;};
 const closeProgress=()=>{if(progressActive)return;clearTimeout(progressCloseTimer);progressCloseTimer=0;progressModal.hidden=true;progressModal.classList.remove('is-complete','is-error');};
 progressClose.onclick=closeProgress;
 panel.querySelector('#sySepandProgress').addEventListener('keydown',event=>{if(event.key==='Escape'){event.preventDefault();closeProgress();}});
 const beginProgress=(title,planned=null,mode='preview')=>{clearTimeout(progressCloseTimer);progressCloseTimer=0;progressActive=true;progressModal.hidden=false;progressModal.classList.remove('is-complete','is-error');panel.querySelector('#sySepandProgressTitle').textContent=title;progressClose.disabled=true;progressImported.textContent=number(0);progressRemaining.textContent=planned===null?'پس از بررسی مشخص می‌شود':number(planned);progressImportedLabel.textContent=mode==='preview'?'ردیف بررسی‌شده':'پردازش‌شده در تراکنش';progressRemainingLabel.textContent=mode==='preview'?'ردیف باقی‌مانده':'در انتظار پردازش';progressNote.textContent=planned===null?'فایل‌ها بارگذاری می‌شوند؛ شمار ردیف‌ها پس از بررسی سرور مشخص خواهد شد.':'عدد پردازش‌شده تا تأیید نهایی سرور قطعی نیست و ممکن است در صورت خطا rollback شود.';setProgress(0,'درصد بارگذاری فایل','در حال بارگذاری فایل‌ها…');progressModal.querySelector('[role=dialog]').focus();};
 const finishProgress=(data,mode,kind)=>{progressActive=false;progressClose.disabled=false;progressModal.classList.add('is-complete');progressBar.classList.remove('is-busy');progressBar.style.width='100%';progressBar.setAttribute('aria-valuenow','100');progressPercent.textContent='۱۰۰٪';progressPhase.textContent='پایان';progressStatus.textContent=mode==='preview'?'بررسی فایل کامل شد.':(data.alreadyImported?'این فایل قبلاً ثبت شده بود.':'ثبت تراکنشی با موفقیت کامل شد.');const c=data.counts||{};let imported=0,remaining=0;if(kind==='students'){imported=Number(c.created??c.newCreated??0)+Number(c.updated??c.existingWouldUpdate??0)+Number(c.schoolsCreated??c.schoolsToCreate??0);remaining=Number(c.skippedAfterRecheck??c.skipped??0);}else{imported=Number(c.companiesCreated||0)+Number(c.driversCreated||0)+Number(c.driversUpdated||0)+Number(c.vehiclesCreated||0)+Number(c.vehiclesUpdated||0);remaining=Number(c.driversSkipped||0)+Number(c.vehiclesSkipped||0);}if(mode==='preview'){imported=kind==='students'?Number(c.newCreated||0)+Number(c.existingWouldUpdate||0)+Number(c.schoolsToCreate||0):Number(c.driversCreated||0)+Number(c.driversUpdated||0)+Number(c.vehiclesCreated||0)+Number(c.vehiclesUpdated||0)+Number(data.companiesToCreate?.length||0);remaining=kind==='students'?Number(c.skipped||0):Number(c.driversSkipped||0)+Number(c.vehiclesSkipped||0);progressImportedLabel.textContent='موارد قابل ثبت پس از تأیید';progressRemainingLabel.textContent='ردیف‌های نیازمند بررسی';progressImported.textContent=number(imported);progressRemaining.textContent=number(remaining);progressNote.textContent='این صفحه پیش‌نمایش است و هنوز چیزی ثبت نکرده؛ برای ثبت، دکمهٔ تأیید را بزنید.';}else{progressImportedLabel.textContent='ثبت‌شده';progressRemainingLabel.textContent='کنارگذاشته‌شده';progressImported.textContent=number(imported);progressRemaining.textContent=number(remaining);progressNote.textContent='آمار نهایی از پاسخ سرور پس از پایان تراکنش دریافت شد.';}progressCloseTimer=setTimeout(closeProgress,900);};
 const failProgress=message=>{progressActive=false;progressClose.disabled=false;progressModal.classList.add('is-error');progressBar.classList.remove('is-busy');progressStatus.textContent=message;progressNote.textContent='تراکنش موفق تأیید نشد؛ نتیجه را در گزارش خطا بررسی کنید.';};
 const sendImportRequest=(url,body,title,mode,planned,kind)=>new Promise((resolve,reject)=>{beginProgress(title,planned,mode);const progressId=crypto.randomUUID();body.set('progressId',progressId);const xhr=new XMLHttpRequest();let pollTimer=0,stopped=false;const poll=async()=>{if(stopped)return;try{const response=await fetch('/api/v1/admin/sepand-registry/import/progress?id='+encodeURIComponent(progressId),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});const packet=await response.json();if(response.ok&&packet.ok){const p=packet.data||{};if(Number(p.total)>0){progressImported.textContent=number(mode==='preview'?(p.processed||0):(p.imported||0));progressRemaining.textContent=number(p.remaining||0);}if(p.phase)setProgress(Number(p.percent||0),p.phase,mode==='preview'?'در حال بررسی ردیف‌های فایل…':'در حال پردازش تراکنش؛ شمار نهایی پس از commit تأیید می‌شود.',Number(p.percent||0)>=90);}}catch{}if(!stopped)pollTimer=setTimeout(poll,650);};poll();const stop=()=>{stopped=true;if(pollTimer)clearTimeout(pollTimer);};xhr.open('POST',url);xhr.withCredentials=true;xhr.setRequestHeader('X-CSRF-Token',session.csrfToken);xhr.setRequestHeader('Accept','application/json');xhr.upload.onprogress=event=>{if(event.lengthComputable){const pct=Math.min(100,Math.floor(event.loaded/event.total*100));setProgress(pct,'درصد بارگذاری فایل','در حال بارگذاری فایل‌ها…');}};xhr.upload.onload=()=>setProgress(null,'پردازش سرور','فایل دریافت شد؛ سرور در حال اعتبارسنجی و ثبت تراکنشی است…',true);xhr.onerror=()=>{stop();failProgress('ارتباط با سرور قطع شد.');reject(new Error('ارتباط با سرور برقرار نشد.'));};xhr.onload=()=>{stop();try{const packet=JSON.parse(xhr.responseText||'{}');if(xhr.status<200||xhr.status>=300||!packet.ok)throw new Error(packet?.error?.message||'عملیات انجام نشد.');finishProgress(packet.data,mode,kind);resolve(packet.data);}catch(error){failProgress(error.message);reject(error);}};xhr.send(body);});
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
   const planned=mode==='apply'?Number(report?.counts?.driversCreated||0)+Number(report?.counts?.driversUpdated||0)+Number(report?.counts?.vehiclesCreated||0)+Number(report?.counts?.vehiclesUpdated||0)+Number(report?.companiesToCreate?.length||0):null;
   const data=await sendImportRequest('/api/v1/admin/sepand-registry/import',body,mode==='apply'?'ثبت رانندگان و خودروها':'بررسی فایل‌های راننده و خودرو',mode,planned,'registry');summary(data);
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
   const c=studentReport?.counts||{};const planned=mode==='apply'?Number(c.existingWouldUpdate||0)+Number(c.newCreated||0)+Number(c.schoolsToCreate||0):null;
   const data=await sendImportRequest('/api/v1/admin/sepand-registry/students/import',body,mode==='apply'?'ثبت پرونده‌های دانش‌آموزان':'بررسی فایل دانش‌آموزان',mode,planned,'students');renderStudentReport(data);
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
