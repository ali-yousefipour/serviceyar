/* Guided financial discrepancy repair. Never guesses dates, class or tariffs. */
'use strict';
window.ServiceYarPayrollRemediationWizard=(function(){
  const labels=['انتخاب مغایرت','بررسی شواهد','انتخاب اصلاح','پیش‌نمایش واقعی','تأیید و کنترل مجدد'];
  const validDate=s=>typeof s==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(s)&&!Number.isNaN(Date.parse(s+'T00:00:00Z'));
  const canStart=group=>group&&Number(group.serviceId)>0&&Number.isInteger(Number(group.driverId))&&Number(group.driverId)>=0;
  function open(groups,period,app){
    window.__syPayrollWizardSuppressed=false;
    if(!Array.isArray(groups)||!groups.length||!app||!app.isCurrent())return;
    const ids=new Set();
    const all=groups.filter(g=>canStart(g)&&!ids.has(g.key)&&ids.add(g.key));
    if(!all.length)return;
    const initialCount=all.length;
    let index=0,step=0,detail=null,selectedStudent=0,actualServiceStart='',startReason='',preview=null;
    let busy=false,closed=false,generation=0,batchMode=false,batchDraft={};
    const safe=x=>app.esc(String(x??''));
    const displayDate=x=>app.toSolar?.(x)||x||'—';
    const current=()=>!closed&&app.isCurrent();
    const readValue=(id)=>document.getElementById(id)?.value;
    const group=()=>all[index];
    const action=()=>detail?.action||'manual_review';
    const isDateAction=()=>action()==='document_actual_start';
    const options=()=>detail?.students||[];
    const correctionRows=()=>Object.values(batchDraft).filter(x=>x.selected).map(({studentId,actualServiceStart,startReason})=>({studentId,actualServiceStart,startReason:startReason.trim()})).sort((a,b)=>a.studentId-b.studentId);
    const resetBatch=()=>{batchMode=false;batchDraft={};};
    const error=x=>{const node=document.getElementById('syRemediationError');if(node){node.hidden=false;node.textContent=x?.message||String(x);}else app.notify(x?.message||String(x),true);};
    const instructions=()=>{
      switch(action()){
        case 'review_vehicle':return 'برای ثبت یا فعال‌سازی خودرو و اصلاح کلاس، از فرم رسمی خودرو و گردش تأیید تغییر کلاس استفاده می‌شود. در این ویزارد کلاس یا خودرو به‌صورت مستقیم تغییر نمی‌کند.';
        case 'review_rate':return 'مبلغ راننده باید در پرونده یا منبع توافقی و تعرفه معتبر اصلاح شود. این ویزارد مبلغ حدسی یا صفر را جایگزین نمی‌کند.';
        case 'document_actual_start':return 'تاریخ شروع واقعی را از سند مدرسه یا سوابق معتبر انتخاب کنید. تغییر با مجوز کاربر و تاریخچه ثبت می‌شود و حقوق تأییدشده بازنویسی نمی‌شود.';
        default:return 'این نوع مغایرت به بررسی مستند و گردش کار موجود سامانه نیاز دارد. بدون تأیید، تغییر خودکار اعمال نمی‌شود.';
      }
    };
    const target=()=>{
      const c=group().reasonCode;
      return ['DRIVER_VEHICLE_MISSING','DRIVER_VEHICLE_INACTIVE','VEHICLE_CLASS_MISSING','VEHICLE_CLASS_INVALID'].includes(c)?'drivers':
        c==='HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED'?'driver-changes':
        c==='DUPLICATE_ACTIVE_SERVICE_ASSIGNMENT'?'services':
        c==='HISTORICAL_SERVICE_DAYS_UNVERIFIED'?'students':'agreements';
    };
    function render(){
      if(!current())return;
      const g=group(),d=detail,actionType=action();
      let body='';
      if(step===0){
        body='<p>از میان مغایرت‌های شناسایی‌شده، مورد موردنظر را انتخاب کنید. هر اصلاح فقط پس از تأیید شما ثبت می‌شود.</p>'+
          '<div class="sy-remediation-facts"><div><small>کل گروه‌ها</small><strong>'+app.number(initialCount)+'</strong></div><div><small>رفع‌شده طبق بررسی سرور</small><strong>'+app.number(initialCount-all.length)+'</strong></div><div><small>باقی‌مانده</small><strong>'+app.number(all.length)+'</strong></div></div>'+
          '<label>جستجوی مغایرت<input id="syRemediationSearch" type="search" placeholder="راننده، سرویس، دانش‌آموز یا نوع مغایرت"></label>'+
          '<div id="syRemediationCards">'+all.map((it,i)=>'<button type="button" class="sy-remediation-issue" data-issue-index="'+i+'" aria-pressed="'+(i===index)+'" style="display:block;width:100%;text-align:right;white-space:normal;margin-block:6px;padding:12px"><strong>'+safe(it.reason||it.reasonCode)+'</strong><br>'+safe(it.serviceName||'سرویس '+it.serviceId)+' · '+safe(it.driverName||'راننده')+'<br>دانش‌آموزان مرتبط: '+app.number(it.affectedStudents||it.students?.length||0)+' · بررسی و اصلاح</button>').join('')+'</div><p id="syRemediationEmpty" hidden>موردی یافت نشد.</p>';
      }
      if(step===1){
        body='<p><strong>علت:</strong> '+safe(g.reason||g.reasonCode)+'</p>'+
          '<p><strong>روش اصلاح:</strong> '+safe(g.suggestedAction||instructions())+'</p>'+
          '<div class="sy-remediation-facts">'+[
            ['سرویس',d?.service?.title||g.serviceName],
            ['راننده',g.driverName],
            ['خودرو',[(d?.service?.vehicle_model||''),(d?.service?.vehicle_plate||'')].join(' ')||'ثبت نشده'],
            ['کلاس خودرو',d?.service?.vehicle_class??'نامشخص'],
            ['تعداد دانش‌آموزان',options().length]
          ].map(([title,value])=>'<div><small>'+safe(title)+'</small><strong>'+safe(value||'—')+'</strong></div>').join('')+'</div>'+
          '<p>تشخیص «خطای کاربر» یا «ایراد سیستمی» بدون سابقه تغییرات قطعی نیست.</p>';
      }
      if(step===2){
        body='<p>'+safe(instructions())+'</p>';
        if(isDateAction()){
          body+='<label class="sy-remediation-confirm"><input id="syRemediationBatchMode" type="checkbox" '+(batchMode?'checked':'')+'> اصلاح گروهی با تاریخ و مستند مستقل</label>';
          if(batchMode){
            body+='<p>فقط پرونده‌های انتخاب‌شده و دارای مستند مستقل ثبت می‌شوند (حداکثر '+app.number(100)+' مورد).</p><div class="sy-remediation-batch">'+options().map(st=>{
              const id=Number(st.id),v=batchDraft[id]||{};
              return '<fieldset data-batch-student="'+id+'"><legend>'+safe([st.first_name,st.last_name].join(' '))+'</legend>'+
                '<label class="sy-remediation-confirm"><input type="checkbox" data-batch-select '+(v.selected?'checked':'')+'> انتخاب برای اصلاح</label>'+
                '<label>تاریخ واقعی شروع<input type="date" data-batch-date value="'+safe(v.actualServiceStart||'')+'"></label>'+
                '<label>علت و مستند<textarea data-batch-reason maxlength="500" rows="2">'+safe(v.startReason||'')+'</textarea></label></fieldset>';
            }).join('')+'</div>';
          }else body+='<label>دانش‌آموز<select id="syRemediationStudent">'+options().map(st=>'<option value="'+Number(st.id)+'"'+(Number(st.id)===selectedStudent?' selected':'')+'>'+safe([st.first_name,st.last_name].join(' '))+'</option>').join('')+'</select></label>'+
            '<label>تاریخ واقعی شروع خدمت<input id="syRemediationDate" type="date" required value="'+safe(actualServiceStart)+'"></label>'+
            '<label>علت و مستند تاریخ شروع خدمت<textarea id="syRemediationReason" rows="3" maxlength="500" required>'+safe(startReason)+'</textarea></label>';
        }else{
          body+='<p>اقدام در صفحه «'+safe(target())+'» و از طریق اعتبارسنجی اصلی سامانه انجام می‌شود. پس از اصلاح به این صفحه بازگردید و مجدداً مغایرت‌گیری کنید.</p>';
        }
      }
      if(step===3){
        const v=preview?.preview;
        body='<p>پیش‌نمایش دوباره از موتور حقوق سامانه و اطلاعات فعلی دریافت شده است. هنوز تغییری ثبت نشده است.</p>'+
          '<p><strong>شناسه مغایرت:</strong> '+safe(g.reasonCode)+'</p>'+
          '<p><strong>اثر بر سوابق قطعی:</strong> هیچ فیش تأییدشده، پرداخت قبلی یا فاکتور موجود حذف و بازنویسی نمی‌شود.</p>';
        if(isDateAction()&&batchMode){
          body+='<div class="sy-remediation-facts">'+[
            ['تعداد پرونده‌های انتخاب‌شده',app.number(v?.corrections?.length||0)],
            ['برآورد ناخالص راننده',v?.financialImpactVerified?app.number(v.calculatedAfterRials)+' ریال':'قابل تأیید نیست'],
            ['برآورد خالص راننده',v?.financialImpactVerified?app.number(v.calculatedAfterNetRials)+' ریال':'قابل تأیید نیست']
          ].map(([a,b])=>'<div><small>'+safe(a)+'</small><strong>'+safe(b)+'</strong></div>').join('')+'</div>'+
          '<div class="sy-remediation-batch">'+(v?.corrections||[]).map(row=>{
            const st=options().find(x=>Number(x.id)===Number(row.studentId));
            return '<article><strong>'+safe(st?[st.first_name,st.last_name].join(' '):row.studentId)+'</strong><p>شروع: '+safe(displayDate(row.actualServiceStart))+' · روزهای مشمول: '+app.number(row.estimatedActiveDays)+'</p><p>'+safe(row.startReason)+'</p></article>';
          }).join('')+'</div><p class="sy-remediation-warning">'+(v?.financialImpactVerified?'مبالغ برآوردی هستند و سند قطعی تغییر نمی‌کند.':'مغایرت‌های باقی‌مانده مانع تأیید مبلغ کامل راننده هستند؛ تنها اطلاعات مستند خدمت ثبت می‌شود.')+'</p>';
        }else if(isDateAction())body+='<div class="sy-remediation-facts">'+[
          ['شروع ثبت‌شده پیشنهادی',displayDate(v?.actualServiceStart)],
          ['روزهای مشمول در دوره',app.number(v?.estimatedActiveDays??'—')],
          ['کل روزهای دوره',app.number(v?.periodDays??'—')],
          ['مبنای ماهانه ثبت‌شده',v?.monthlyDriverBasisIrr==null?'نامعتبر':app.number(v.monthlyDriverBasisIrr)+' ریال'],
          ['برآورد ناخالص راننده پس از اصلاح',v?.financialImpactVerified?app.number(v.calculatedAfterRials)+' ریال':'قابل تأیید نیست'],
          ['برآورد خالص راننده پس از اصلاح',v?.financialImpactVerified?app.number(v.calculatedAfterNetRials)+' ریال':'قابل تأیید نیست']
        ].map(([a,b])=>'<div><small>'+safe(a)+'</small><strong>'+safe(b)+'</strong></div>').join('')+'</div>'+
          '<p class="sy-remediation-warning">'+safe(v?.reason||'برآورد حقوق به معنای تأیید سند قطعی نیست.')+'</p>';
        else body+='<p class="sy-remediation-warning">در این مرحله صرفاً راهکار مجاز نشان داده می‌شود؛ اصلاح خودرو یا نرخ باید در ویرایشگر اصلی ثبت شود.</p>';
      }
      if(step===4){
        body='<p class="sy-remediation-warning"><strong>تأیید نهایی:</strong> '+safe(instructions())+'</p>'+
          '<label class="sy-remediation-confirm"><input id="syRemediationConfirm" type="checkbox"> اطلاعات و آثار این اصلاح را بررسی کردم و ثبت آن را تأیید می‌کنم.</label>'+
          (isDateAction()?'<p>پس از ثبت، سامانه مغایرت‌ها را دوباره بررسی می‌کند. سایر دانش‌آموزان این سرویس جداگانه نیازمند بررسی هستند.</p>':
            '<p>ویرایش واقعی در بخش تخصصی انجام می‌شود؛ این مرحله به‌تنهایی مغایرت را رفع‌شده اعلام نمی‌کند.</p>');
      }
      app.dialog('مرکز هوشمند رفع مغایرت‌های مالی',
        '<div class="sy-remediation-wizard" dir="rtl">'+
        '<ol class="sy-remediation-steps">'+labels.map((label,i)=>'<li class="'+(step===i?'active':i<step?'done':'')+'">'+safe(label)+'</li>').join('')+'</ol>'+
        '<div class="sy-remediation-body">'+body+'</div><p id="syRemediationError" role="alert" hidden></p>'+
        '<footer class="sy-remediation-footer"><button type="button" id="syRemediationExit">بستن</button>'+
        '<button type="button" id="syRemediationBack" '+(step===0?'disabled':'')+'>قبلی</button>'+
        '<button type="button" id="syRemediationNext" class="primary">'+(step===4?(isDateAction()?'تأیید و ثبت اصلاح':'رفتن به بخش اصلاح'):'مرحله بعد')+'</button></footer></div>');
      document.getElementById('syRemediationExit').onclick=()=>{closed=true;window.__syPayrollWizardSuppressed=true;app.closeDialog();};
      document.getElementById('syRemediationBack').onclick=()=>{if(busy)return;capture();if(step>0){step--;render();}};
      const cards=document.getElementById('syRemediationCards');
      if(cards){
        const buttons=Array.from(cards.querySelectorAll('[data-issue-index]'));
        const search=document.getElementById('syRemediationSearch');
        search.oninput=()=>{
          const q=search.value.trim().toLocaleLowerCase('fa');
          let count=0;
          buttons.forEach(btn=>{
            const item=all[Number(btn.dataset.issueIndex)];
            const hay=[btn.textContent,item.reasonCode,JSON.stringify(item.students||[])].join(' ').toLocaleLowerCase('fa');
            btn.hidden=!hay.includes(q);
            btn.style.display=btn.hidden?'none':'block';
            if(!btn.hidden)count++;
          });
          document.getElementById('syRemediationEmpty').hidden=count!==0;
        };
        buttons.forEach(btn=>btn.onclick=()=>{
          if(busy)return;
          resetBatch();index=Number(btn.dataset.issueIndex);detail=null;preview=null;selectedStudent=0;actualServiceStart='';startReason='';
          buttons.forEach(el=>el.setAttribute('aria-pressed',String(el===btn)));
          next();
        });
      }
      const toggle=document.getElementById('syRemediationBatchMode');
      if(toggle)toggle.onchange=()=>{capture();batchMode=toggle.checked;preview=null;render();};
      const studentSelector=document.getElementById('syRemediationStudent');
      if(studentSelector)studentSelector.onchange=e=>{selectedStudent=Number(e.target.value);};
      const date=document.getElementById('syRemediationDate');
      if(date)date.onchange=e=>{actualServiceStart=e.target.value;};
      const reason=document.getElementById('syRemediationReason');
      if(reason)reason.oninput=e=>{startReason=e.target.value;};
      document.getElementById('syRemediationNext').onclick=next;
    }
    function capture(){
      if(step===2&&isDateAction()){
        if(batchMode){
          document.querySelectorAll('[data-batch-student]').forEach(el=>{
            const studentId=Number(el.dataset.batchStudent);
            batchDraft[studentId]={studentId,selected:el.querySelector('[data-batch-select]').checked,
              actualServiceStart:el.querySelector('[data-batch-date]').value,
              startReason:el.querySelector('[data-batch-reason]').value};
          });
          return;
        }
        selectedStudent=Number(readValue('syRemediationStudent')||selectedStudent);
        actualServiceStart=readValue('syRemediationDate')||'';
        startReason=readValue('syRemediationReason')||'';
      }
    }
    async function readPlan(extra={}){
      const g=group();
      const payload={serviceId:Number(g.serviceId),driverId:Number(g.driverId),
        reasonCode:g.reasonCode,from:period.from,to:period.to,...extra};
      const data=await app.write('/api/v1/operations/payroll/remediation/preview',payload);
      if(!current())return null;
      return data;
    }
    function advanceResolved(){
      all.splice(index,1);
      if(!all.length){closed=true;window.__syPayrollWizardSuppressed=true;app.closeDialog();app.recheck();return;}
      index=Math.min(index,all.length-1);
      resetBatch();detail=null;preview=null;selectedStudent=0;actualServiceStart='';startReason='';step=0;
      render();
    }
    async function next(){
      if(busy||!current())return;
      const button=document.getElementById('syRemediationNext');
      busy=true;if(button)button.disabled=true;
      try {
        if(step===0){
          const planned=await readPlan();
          if(!current())return;
          if(planned?.resolved){app.notify('مغایرت قبلاً برطرف شده است.');advanceResolved();return;}
          detail=planned;
          const students=options();
          selectedStudent=Number(students[0]?.id||0);
        }
        if(step===2){
          capture();
          if(isDateAction()&&batchMode){
            const corrections=correctionRows();
            if(!corrections.length||corrections.length>100||corrections.some(x=>!validDate(x.actualServiceStart)||!x.startReason||x.startReason.length>500))
              throw new Error('برای هر دانش‌آموز انتخاب‌شده تاریخ معتبر و مستند مستقل ثبت کنید.');
            preview=await readPlan({corrections});
            if(preview?.resolved){advanceResolved();return;}
          }else if(isDateAction()){
            if(!selectedStudent||!validDate(actualServiceStart)||!startReason.trim())
              throw new Error('دانش‌آموز، تاریخ شروع واقعی و علت مستند را تکمیل کنید.');
            if(startReason.trim().length>500)throw new Error('علت اصلاح باید حداکثر ۵۰۰ نویسه باشد.');
            preview=await readPlan({studentId:selectedStudent,actualServiceStart});
            if(preview?.resolved){advanceResolved();return;}
          }else{
            preview=await readPlan();
          }
        }
        if(step===4){
          if(!document.getElementById('syRemediationConfirm')?.checked)
            throw new Error('برای ثبت، تأیید آگاهانه ضروری است.');
          // Always invalidate the preview if the server reports a changed group.
          const latest=await readPlan(isDateAction()?(batchMode?{corrections:correctionRows()}:{studentId:selectedStudent,actualServiceStart}):{});
          if(!current())return;
          if(latest?.resolved){advanceResolved();return;}
          if(isDateAction()&&batchMode){
            if(!preview?.preview?.previewVersion||latest?.preview?.previewVersion!==preview.preview.previewVersion){
              preview=latest;step=3;render();throw new Error('پیش‌نمایش گروهی تغییر کرده است؛ دوباره تأیید کنید.');
            }
            const result=await app.write('/api/v1/operations/payroll/remediation/apply-batch',{
              serviceId:Number(group().serviceId),driverId:Number(group().driverId),
              reasonCode:group().reasonCode,from:period.from,to:period.to,
              corrections:correctionRows(),previewVersion:preview.preview.previewVersion,confirmed:true
            });
            if(!current())return;
            app.notify(result?.updated?'اصلاحات مستند گروهی ثبت شدند.':'این گروه قبلاً اصلاح شده است.');
            if(result?.resolved){advanceResolved();return;}
            detail=result?.remaining||await readPlan();resetBatch();preview=null;
            selectedStudent=Number(options()[0]?.id||0);actualServiceStart='';startReason='';step=2;render();return;
          }
          if(isDateAction()){
            if(!latest?.preview||Number(latest.preview.studentId)!==selectedStudent)
              throw new Error('پیش‌نمایش قبلی تغییر کرده است. دوباره بررسی کنید.');
            if(!preview?.preview?.previewVersion||latest.preview.previewVersion!==preview.preview.previewVersion){
              preview=latest;step=3;render();
              throw new Error('پیش‌نمایش تغییر کرده است؛ اطلاعات جدید را بررسی و دوباره تأیید کنید.');
            }
            await app.write('/api/v1/operations/payroll/remediation/apply',{
              serviceId:Number(group().serviceId),driverId:Number(group().driverId),
              reasonCode:group().reasonCode,from:period.from,to:period.to,
              studentId:selectedStudent,actualServiceStart,startReason:startReason.trim(),
              previewVersion:preview.preview.previewVersion,confirmed:true
            });
            app.notify('تاریخ شروع واقعی ثبت و در سوابق ذخیره شد. بررسی مغایرت‌ها از نو انجام می‌شود.');
            const refreshed=await readPlan();
            if(!current())return;
            if(refreshed?.resolved){
              all.splice(index,1);
              if(!all.length){closed=true;app.closeDialog();app.recheck();return;}
              index=Math.min(index,all.length-1);
              detail=null;preview=null;selectedStudent=0;actualServiceStart='';startReason='';step=0;
            }else{
              detail=refreshed;preview=null;actualServiceStart='';startReason='';
              selectedStudent=Number(options()[0]?.id||0);step=2;
            }
            render();
            return;
          }
          closed=true;app.closeDialog();
          app.navigate(target()); // Existing authorized editor or approval workflow.
          return;
        }
        if(!current())return;
        step++;render();
      }catch(err){if(current())error(err);}
      finally {busy=false;const live=document.getElementById('syRemediationNext');if(live)live.disabled=false;}
    }
    render();
  }
  return {open};
})();
