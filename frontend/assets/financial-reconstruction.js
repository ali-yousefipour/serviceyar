/* Effective-dated financial reconstruction - loaded separately from legacy operations. */
(function(){
 'use strict';
 function open(changeId,deps){
  const {api,write,scoped,dialog,closeDialog,notify,esc,number,dateText,can}=deps;
  const base='/api/v1/operations/driver-changes/'+changeId+'/reconstruction/';
  const markup='<section class="sy-reconstruction" aria-label="بازسازی تاریخ‌محور مالی">'+
   '<p>اسناد قطعی، رسیدها و پرداخت‌ها بازنویسی نمی‌شوند. ابتدا مبنای هر بازه را بررسی و سپس اصلاحیه مستقل ثبت کنید.</p>'+
   '<form id="financialReconstructionForm" class="form-grid">'+
   '<label>نسخه بازسازی<input name="version" type="number" min="1" max="10000" value="1" required></label>'+
   '<label>کلاس تاریخی خودروی قبلی (فقط در صورت نبود مستند)<select name="historicalVehicleClass">'+
   '<option value="">بازیابی مستندات</option><option value="1">کلاس ۱</option><option value="2">کلاس ۲</option><option value="3">کلاس ۳</option></select></label>'+
   '<label>کلاس تاریخی خودروی جدید (در صورت نبود مستند)<select name="newVehicleClass"><option value="">بازیابی مستندات</option><option value="1">کلاس ۱</option><option value="2">کلاس ۲</option><option value="3">کلاس ۳</option></select></label>'+ 
   '<label>مرجع مستند تأیید کلاس خودرو<textarea name="historicalEvidence" maxlength="500" placeholder="شماره و تاریخ سند خودرو یا قرارداد؛ در صورت انتخاب کلاس تاریخی الزامی است"></textarea></label>'+
   '<button type="submit" class="primary">بررسی و پیش‌نمایش مالی</button></form>'+
   '<p id="reconstructionState" role="status" aria-live="polite"></p>'+
   '<div id="reconstructionPreview"></div>'+
   '<div class="member-actions"><button type="button" id="reconstructionClose">بستن</button>'+
   '<button type="button" class="primary" id="reconstructionApprove" hidden>تأیید پیش‌نمایش</button>'+
   '<button type="button" class="primary" id="reconstructionApply" hidden>اعمال نهایی بازسازی</button></div></section>';
  dialog('بازسازی مالی تغییر راننده',markup);
  const el=id=>document.getElementById(id);
  const form=el('financialReconstructionForm');
  const status=el('reconstructionState');
  const panel=el('reconstructionPreview');
  const approve=el('reconstructionApprove');
  const apply=el('reconstructionApply');
  el('reconstructionClose').onclick=closeDialog;
  let preview=null,scope=null,revision=0,locked=false,timer=0;
  const invalidate=()=>{revision++;preview=null;scope=null;approve.hidden=true;apply.hidden=true;panel.textContent='';};
  const schedule=()=>{clearTimeout(timer);timer=setTimeout(()=>{if(form.isConnected&&!locked&&form.checkValidity())form.requestSubmit();},400);};
  form.addEventListener('input',()=>{invalidate();schedule();});
  form.addEventListener('change',()=>{invalidate();schedule();});
  const money=n=>number(n||0)+' ریال';
  const safe=v=>esc(String(v===undefined||v===null||v===''?'—':v));
  function showPlan(plan){
   const info=[
    ['راننده پیشین',plan.oldDriverName],['پایان واقعی خدمت قبلی',dateText(plan.previousEnd)],
    ['راننده جایگزین',plan.newDriverName],['شروع واقعی خدمت جدید',dateText(plan.effectiveStart)],
    ['کلاس خودرو قبلی / جدید',number(plan.oldVehicleClass)+' / '+number(plan.newVehicleClass)],
    ['منبع نرخ تاریخی',plan.vehicleClassEvidence],
    ['بدهی باقیمانده پس از تعدیل قبلی',money(plan.studentDebtDeltaIrr)],
    ['ناخالص راننده قبلی',money(plan.grossByDriver?.[plan.oldDriverId])],
    ['ناخالص راننده جدید',money(plan.grossByDriver?.[plan.newDriverId])]
   ];
   const summaries='<dl class="detail-grid">'+info.map(row=>'<div><dt>'+safe(row[0])+'</dt><dd>'+safe(row[1])+'</dd></div>').join('')+'</dl>';
   const adjRows=(plan.adjustments||[]).map(a=>'<tr><td>'+safe(a.studentName)+' (#'+number(a.studentId)+')</td>'+
    '<td>'+number(a.oldClass)+' / '+number(a.newClass)+'</td>'+
    '<td>'+money(a.oldParentMonthlyIrr)+' / '+money(a.newParentMonthlyIrr)+'</td>'+
    '<td>'+money(a.proposedDeltaIrr)+'</td><td>'+money(a.alreadyPostedIrr)+'</td>'+
    '<td>'+money(a.residualDeltaIrr)+'</td><td>'+number(a.contractId)+' / '+number(a.invoiceId)+'</td></tr>').join('');
   const lineRows=(plan.lines||[]).map(r=>'<tr><td>'+number(r.studentId)+'</td>'+
    '<td>'+dateText(r.from)+' تا '+dateText(r.to)+' (انحصاری)</td>'+
    '<td>'+(r.driverId?number(r.driverId):'بدون راننده')+'</td>'+
    '<td>'+(r.vehicleClass?number(r.vehicleClass):'—')+'</td>'+
    '<td>'+(r.distanceKm==null?'—':number(r.distanceKm))+'</td>'+
    '<td>'+money(r.parentMonthlyIrr)+'</td><td>'+money(r.driverMonthlyIrr)+'</td>'+
    '<td>'+money(r.grossIrr)+'</td></tr>').join('');
   panel.innerHTML='<h4>رانندگان و مستندات</h4>'+summaries+
    '<h4>تعدیل بدهی، الحاقیه قرارداد و فاکتور</h4>'+
    '<div class="table-wrap" tabindex="0"><table><thead><tr><th>دانش‌آموز</th><th>کلاس قدیم / جدید</th>'+
    '<th>تعرفه قبلی / جدید</th><th>اختلاف نظری</th><th>تعدیل موجود</th><th>باقیمانده</th>'+
    '<th>قرارداد / فاکتور</th></tr></thead><tbody>'+adjRows+'</tbody></table></div>'+
    '<h4>بازه‌های واقعی و ناخالص کارکرد رانندگان</h4>'+
    '<div class="table-wrap" tabindex="0"><table><thead><tr><th>دانش‌آموز</th><th>بازه [شروع، پایان)</th>'+
    '<th>راننده</th><th>کلاس</th><th>مسافت</th><th>تعرفه ماهانه</th>'+
    '<th>مبنای ماهانه راننده</th><th>کارکرد ناخالص</th></tr></thead><tbody>'+
    lineRows+'</tbody></table></div>'+
    '<p role="note">کسورات قانونی مطابق سیاست حقوق راننده فقط یک‌بار در گزارش حقوق محاسبه می‌شوند؛ این جدول مبلغ ناخالص را نشان می‌دهد.</p>';
  }
  function scopeOf(){
   const oldValue=form.elements.historicalVehicleClass.value;
   const newValue=form.elements.newVehicleClass.value;
   return {version:Number(form.elements.version.value),
     ...(oldValue?{historicalVehicleClass:Number(oldValue)}:{}),
     ...(newValue?{newVehicleClass:Number(newValue)}:{}),
     historicalEvidence:form.elements.historicalEvidence.value.trim()};
  }
  function busy(value){locked=value;for(const field of form.elements)field.disabled=value;approve.disabled=value;apply.disabled=value;}
  form.onsubmit=async event=>{
   event.preventDefault();clearTimeout(timer);if(locked||!form.reportValidity())return;
   invalidate();const current=revision;scope=scopeOf();busy(true);status.textContent='بررسی مدارک تاریخی…';
   try{
    const result=await write(base+'preview',scope);
    if(!form.isConnected||current!==revision)return;preview=result;showPlan(preview);
    status.textContent='وضعیت: '+preview.status+'؛ نسخه '+number(preview.version);
    approve.hidden=preview.status!=='preview'||!can('finance','manage');
    apply.hidden=preview.status!=='approved'||!can('finance','manage');
    if(preview.status==='applied')status.textContent='بازسازی این نسخه قبلاً ثبت شده است و مجدداً ثبت نمی‌شود.';
   }catch(error){preview=null;panel.textContent='';status.textContent=error.message;notify(error.message,true);}
   finally{busy(false);}
  };
  approve.onclick=async()=>{
   if(locked||!preview||!scope||!confirm('مدارک نرخ و قرارداد بررسی و تأیید مالی شوند؟'))return;
   busy(true);
   try{
    const response=await write(base+'approve',{...scope,evidenceHash:preview.evidenceHash,confirmed:true});
    approve.hidden=true;apply.hidden=false;
    status.textContent='وضعیت: '+response.status+'. برای ایجاد اصلاحیه‌ها «اعمال نهایی» را بزنید.';
   }catch(error){status.textContent=error.message;notify(error.message,true);}finally{busy(false);}
  };
  apply.onclick=async()=>{
   if(locked||!preview||!scope||!confirm('اصلاحیه‌های مالی با حفظ اسناد اصلی به‌صورت قطعی ثبت شوند؟'))return;
   busy(true);
   try{
    const response=await write(base+'apply',{...scope,evidenceHash:preview.evidenceHash,confirmed:true});
    apply.hidden=true;approve.hidden=true;
    status.textContent='وضعیت: '+response.status+'؛ شناسه اجرا: '+number(response.runId)+
     '؛ مانده تعدیل بدهی: '+money(response.studentDebtDeltaIrr);
    notify(response.alreadyApplied?'این بازسازی قبلاً اعمال شده است.':'اصلاحیه‌های مالی بازسازی ثبت شد.');
   }catch(error){status.textContent=error.message;notify(error.message,true);}finally{busy(false);}
  };
  void api(scoped(base+'status')).then(history=>{
   if(!form.isConnected)return;
   if(history?.length&&revision===0&&!locked){
    form.elements.version.value=history[0].version||1;
    status.textContent='آخرین وضعیت: '+history[0].status+'؛ در حال بررسی مجدد…';
   }
   if(revision===0&&!locked)schedule();
  }).catch(error=>{if(form.isConnected)status.textContent=error.message;});
 }
 window.ServiceYarFinancialReconstruction={open};
})();
