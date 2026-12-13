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
    let busy=false,closed=false,generation=0;
    let batchIds=[],batchPreviews=[],batchPlan=null;
    let queue=[],queuePlan=null,queueView=false;
    const safe=x=>app.esc(String(x??''));
    const displayDate=x=>app.toSolar?.(x)||x||'—';
    const financialMarkup=estimate=>estimate?.verified?'<h4>برآورد کل حقوق راننده پس از اصلاح (ریال)</h4><div class="sy-remediation-facts">'+[
      ['ناخالص',estimate.grossRials],['کسورات',estimate.deductionsRials],['خالص',estimate.netRials],
      ['پرداخت قبلی',estimate.paidRials],['مانده',estimate.balanceRials]
    ].map(([a,b])=>'<div><small>'+safe(a)+'</small><strong>'+safe(app.number(b))+'</strong></div>').join('')+'</div>'
      :'<p class="sy-remediation-warning">مبلغ قابل تأیید نیست؛ سایر مغایرت‌های راننده باید بررسی شوند.</p>';
    const current=()=>!closed&&app.isCurrent();
    const readValue=(id)=>document.getElementById(id)?.value;
    const group=()=>all[index];
    const isAuthorization=()=>group().reasonCode==='AUTHORIZED_PAYROLL_BASIS_STALE';
    let authorizationPlan=null;
    let authorizationDiagnosis=null;
    let datedPolicyPlan=null,datedPolicyReason='';
    const datedPolicyMarkup=()=>'<section aria-label="محاسبه تاریخ‌دار تعرفه"><h4>محاسبه روزشمار با نرخ مصوب و تاریخ اثر</h4><p>برای تغییر مسافت، خودرو، راننده یا عضویت: مبنای ثابت قدیمی با سابقه کامل حفظ و از محاسبه کنار گذاشته می‌شود. اسناد قطعی و پرداخت‌ها تغییر نمی‌کنند.</p>'+
      '<label>مستند تغییر روش محاسبه<textarea id="syDatedPolicyReason" rows="3" maxlength="500" '+(datedPolicyPlan?'readonly':'')+'>'+safe(datedPolicyReason)+'</textarea></label>'+
      (!datedPolicyPlan?'<button type="button" class="primary" id="syDatedPolicyPreview">پیش‌نمایش روزشمار همه رانندگان متأثر</button>':
        '<p>'+safe(datedPolicyPlan.explanation)+'</p><p>اجرای خودکار تغییرات بعدی شرکت از '+safe(displayDate(datedPolicyPlan.effectiveFrom))+'</p>'+
        '<table><thead><tr><th>راننده</th><th>ناخالص قبلی</th><th>ناخالص روزشمار</th><th>کسورات جدید</th><th>خالص جدید</th><th>پرداخت قبلی</th><th>مانده جدید</th></tr></thead><tbody>'+
        datedPolicyPlan.drivers.map(d=>'<tr>'+[d.driverName||d.driverId,d.beforeGrossRials,d.grossRials,d.deductionsRials,d.netRials,d.paidRials,d.balanceRials].map((v,i)=>'<td>'+safe(i?app.number(v):v)+'</td>').join('')+'</tr>').join('')+'</tbody></table>'+
        '<p>تعداد رانندگان متأثر: '+safe(app.number(datedPolicyPlan.drivers.length))+'؛ هر راننده فقط یک بار اصلاح می‌شود، حتی اگر چند گروه هشدار داشته باشد.</p>'+
        (datedPolicyPlan.drivers.some(d=>d.previouslyReconfirmed)?'<p>این پیش‌نمایش شامل '+safe(app.number(datedPolicyPlan.drivers.filter(d=>d.previouslyReconfirmed).length))+' مبنایی است که قبلاً با حفظ ناخالص ثابت تجدید تأیید شده‌اند؛ اکنون آن‌ها نیز مطابق نرخ تاریخ‌دار محاسبه می‌شوند.</p>':'')+
        '<label><input id="syDatedPolicyConfirm" type="checkbox"> مبالغ جدید، روش کسورات و محاسبه خودکار تغییرات بعدی را بررسی و تأیید کردم.</label>'+
        '<button type="button" id="syDatedPolicyReset">بازبینی مستند</button><button type="button" id="syDatedPolicyApply">ثبت محاسبه تاریخ‌دار و فعال‌سازی پیشگیری</button>')+'</section>';
    const changeNames={referenceShare:'جمع سهم مرجع (ریال)',referenceEarned:'سهم مرجع دانش‌آموز (ریال)',activeDays:'روزهای فعال',serviceDays:'روزهای خدمت',periodDiscount:'تخفیف دوره (ریال)',feeSource:'منبع نرخ',memberAdded:'عضو اضافه‌شده',memberRemoved:'عضو حذف‌شده',driverMissing:'راننده خارج از محاسبه دوره'};
    const changeMarkup=c=>'<p>'+safe(c.serviceName||((c.serviceId!=null)?'سرویس '+app.number(c.serviceId):'جمع راننده'))+' · '+safe(c.studentName||((c.studentId!=null)?'دانش‌آموز '+app.number(c.studentId):''))+' · '+safe(changeNames[c.field]||c.field)+': '+safe(c.before??'ناموجود')+' ← '+safe(c.after??'ناموجود')+'</p>';
    const diagnosisMarkup=()=>authorizationDiagnosis?'<section aria-label="گزارش تشخیص دوره"><h4>تشخیص خواندنی کل دوره</h4><p>این گزارش هیچ اصلاح یا تأیید مالی ثبت نکرده است. رانندگان دارای مغایرت: '+safe(app.number(authorizationDiagnosis.drivers.length))+'</p>'+authorizationDiagnosis.drivers.map(d=>'<section><h4>'+safe(d.driverName||app.number(d.driverId))+'</h4><p>مرجع ثبت‌شده مبنای قبلی: '+safe(d.basisReference||'ثبت نشده')+'</p><p>وجود نام مرجع، به معنی بازیابی یا تطبیق محتوای سند نیست. تغییر روز، تخفیف، منبع کسورات یا اعضا به بازسازی تاریخی نیاز دارد.</p>'+d.changes.map(changeMarkup).join('')+'<p>'+safe(d.blockReason||'تجدید تأیید با حفظ مبالغ قبلی، فقط در صورت وجود مستند مستقل معتبر بودن آن مبالغ امکان‌پذیر است.')+'</p></section>').join('')+'</section>':'';
    const authorizationPayload=()=>({driverId:Number(group().driverId),from:period.from,to:period.to,startReason:startReason.trim()});
    const action=()=>detail?.action||'manual_review';
    const isDateAction=()=>action()==='document_actual_start';
    const isHistoricRate=()=>group().reasonCode==='INVALID_HISTORIC_DRIVER_RATE';
    const isHistoricAssignment=()=>group().reasonCode==='HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED';
    let assignmentPlan=null,assignmentDraft=[];
    const assignmentPayload=()=>({serviceId:Number(group().serviceId),driverId:Number(group().driverId),
      reasonCode:group().reasonCode,from:period.from,to:period.to,studentId:selectedStudent,
      startReason:startReason.trim(),segments:assignmentDraft});
    function proposeAssignment(studentId){
            let draft=[{from:period.from,to:period.to,driverId:'',monthlyIrr:''}];
            let reason='';
            const transitions=detail?.assignmentHistory?.transitions||[];
            if(transitions.length===1){
              const t=transitions[0];
              const shift=(day,delta)=>new Date(Date.parse(day+'T12:00:00Z')+delta*86400000).toISOString().slice(0,10);
              const oldEnd=t.old_last_service_date,newStart=t.new_first_service_date;
              const proposed=[];
              if(period.from<=oldEnd)proposed.push({from:period.from,to:oldEnd<period.to?oldEnd:period.to,
                driverId:String(t.old_driver_id),monthlyIrr:''});
              const gapFrom=shift(oldEnd,1),gapTo=shift(newStart,-1);
              if(gapFrom<=gapTo && gapTo>=period.from && gapFrom<=period.to)
                proposed.push({from:gapFrom>period.from?gapFrom:period.from,to:gapTo<period.to?gapTo:period.to,
                  driverId:'0',monthlyIrr:'0'});
              if(newStart<=period.to)proposed.push({from:newStart>period.from?newStart:period.from,to:period.to,
                driverId:String(t.new_driver_id),monthlyIrr:''});
              if(proposed.length&&proposed[0].from===period.from&&proposed[proposed.length-1].to===period.to)
                draft=proposed;
            }
            const signed=detail?.assignmentHistory?.signedRates?.[studentId]||{};
            // Only a signed rate already effective at the start of this segment
            // can fill it; split the segment at subsequent signed boundaries.
            draft=draft.flatMap(row=>{
              if(Number(row.driverId)===0)return [row];
              const rates=[...(signed[Number(row.driverId)]||[])].sort((a,b)=>a.effective_date.localeCompare(b.effective_date));
              let prior=rates.filter(r=>r.effective_date<=row.from).at(-1);
              if(!prior)return [row];
              const result=[];let cursor=row.from;
              for(const rate of rates.filter(r=>r.effective_date>row.from&&r.effective_date<=row.to)){
                const end=new Date(Date.parse(rate.effective_date+'T12:00:00Z')-86400000).toISOString().slice(0,10);
                result.push({...row,from:cursor,to:end,monthlyIrr:String(prior.new_monthly_irr)});
                cursor=rate.effective_date;prior=rate;
              }
              result.push({...row,from:cursor,monthlyIrr:String(prior.new_monthly_irr)});
              if(!reason)reason='بازیابی نرخ ثبت‌شده در تاریخچه مالی؛ تطبیق با مستندات خدمت و تأیید پیش‌نمایش.';
              return result;
            });
            const suggestions=detail?.assignmentHistory?.rateSuggestions?.[studentId]||{};
            let filled=false;
            draft=draft.map(row=>{
              const proposal=suggestions[Number(row.driverId)];
              if(row.monthlyIrr===''&&proposal?.monthlyIrr!=null){
                filled=true;return {...row,monthlyIrr:String(proposal.monthlyIrr)};
              }
              return row;
            });
            if(filled){
              const evidence=[...new Set(draft.map(row=>suggestions[Number(row.driverId)]?.reason).filter(Boolean))];
              reason=[reason,...evidence].filter(Boolean).join('؛ ').slice(0,500);
            }

      return {segments:draft,startReason:reason};
    }
    let historicPlan=null,historicDraft=[];
    const historicRows=()=>detail?.historicalRates?.[selectedStudent]||[];
    const historicalPayload=()=>({serviceId:Number(group().serviceId),driverId:Number(group().driverId),
      reasonCode:group().reasonCode,from:period.from,to:period.to,studentId:selectedStudent,
      startReason:startReason.trim(),rates:historicDraft});
    const options=()=>detail?.students||[];
    const canEditRate=()=>['VEHICLE_RATE_MISSING','DRIVER_BASE_MONTHLY_REQUIRED'].includes(group().reasonCode);
    const basisQuote=()=>detail?.basisQuotes?.[selectedStudent]||null;
    const isBasisRepair=()=>canEditRate()&&basisQuote()?.available===true&&app.canRepairBasis?.();
    let basisPlan=null,basisDraft='';
    const basisPayload=()=>({serviceId:Number(group().serviceId),driverId:Number(group().driverId),
      reasonCode:group().reasonCode,from:period.from,to:period.to,studentId:selectedStudent,
      startReason:startReason.trim(),monthlyIrr:basisDraft});
    const correctionTarget=()=>{
      const c=group().reasonCode;
      if(c==='INVALID_DRIVER_ASSIGNMENT'){
        const id=Number(group().driverId);
        return id>0&&detail?.service?.driver_first_name!=null?{resource:'drivers',id}:{resource:'services',id:Number(group().serviceId)};
      }
      if(c==='DUPLICATE_ACTIVE_SERVICE_ASSIGNMENT')return {resource:'service-members',id:Number(group().serviceId)};
      if(c==='DRIVER_VEHICLE_MISSING')return {resource:'drivers',id:Number(group().driverId)};
      if(['DRIVER_VEHICLE_INACTIVE','VEHICLE_CLASS_MISSING','VEHICLE_CLASS_INVALID'].includes(c)){
        const id=Number(detail?.service?.vehicle_id||0);
        return id>0?{resource:'vehicles',id}:{resource:'drivers',id:Number(group().driverId)};
      }
      if(canEditRate())return {resource:'students',id:selectedStudent};
      return null;
    };
    const embeddedCorrection=()=>{const t=correctionTarget();return t&&Number.isInteger(t.id)&&t.id>0&&app.canEditCorrection?.(t.resource)?t:null;};
    const error=x=>{const node=document.getElementById('syRemediationError');if(node){node.hidden=false;node.textContent=x?.message||String(x);}else app.notify(x?.message||String(x),true);};
    const instructions=()=>{
      if(isAuthorization())return 'شواهد دوره با مبنای مصوب قبلی یکسان نیست. سامانه تفاوت‌ها را بررسی می‌کند و با حفظ ناخالص مصوب هر دانش‌آموز، پیشنهاد تجدید تأیید همین دوره را می‌سازد. این انتخاب فقط هنگامی درست است که طبق مستند شما مبالغ مصوب قبلی همچنان معتبر باشند. تغییر اعضا یا نقص شواهد، اصلاح خودکار را متوقف می‌کند.';
      if(group().reasonCode==='DUPLICATE_ACTIVE_SERVICE_ASSIGNMENT')return 'فهرست اعضای همین سرویس را بررسی کنید. فقط تخصیص اضافیِ مستند را از گردش رسمی مدیریت اعضا حذف کنید؛ پرونده دانش‌آموز حذف نمی‌شود.';
      if(group().reasonCode==='INVALID_DRIVER_ASSIGNMENT')return 'پرونده راننده یا تخصیص همین سرویس را بررسی کنید. تغییر راننده دارای سابقه باید از مسیر تأیید تغییر راننده انجام شود.';
      if(isBasisRepair())return 'فقط مبنای مستقل حقوق راننده را با نرخ‌نامه معتبر یا مستند توافق اصلاح کنید؛ شهریه والدین و اسناد صادرشده تغییر نمی‌کنند.';
      if(isHistoricAssignment())return 'تمام روزهای دوره را بر اساس اسناد واقعی، با راننده و نرخ ماهانه مستند یا عدم ارائه خدمت تعیین کنید. تاریخ تأیید تغییر راننده به‌تنهایی تاریخ واقعی خدمت نیست. فقط برآورد همین دوره اصلاح می‌شود.';
      if(isHistoricRate())return 'مبالغ قبل و بعد هر دوره نرخ را مطابق اسناد معتبر حقوق راننده اصلاح کنید. تاریخچه اصلی و اسناد قطعی حفظ می‌شوند؛ نرخ حدسی وارد نکنید.';
      switch(action()){
        case 'review_vehicle':return 'برای ثبت یا فعال‌سازی خودرو و اصلاح کلاس، از فرم رسمی خودرو و گردش تأیید تغییر کلاس استفاده می‌شود. فرم تخصصی همان رکورد در همین صفحه باز می‌شود و گردش تأیید تغییر کلاس حفظ خواهد شد.';
        case 'review_rate':return 'مبلغ راننده باید در پرونده یا منبع توافقی و تعرفه معتبر اصلاح شود. این ویزارد مبلغ حدسی یا صفر را جایگزین نمی‌کند؛ در اصلاح نرخ جاری، فرم رسمی دانش‌آموز و کنترل اثر بر اسناد وابسته در همین صفحه باز می‌شود.';
        case 'document_actual_start':return 'تاریخ شروع واقعی را از سند مدرسه یا سوابق معتبر انتخاب کنید. تغییر با مجوز کاربر و تاریخچه ثبت می‌شود و حقوق تأییدشده بازنویسی نمی‌شود.';
        default:return 'این نوع مغایرت به بررسی مستند و گردش کار موجود سامانه نیاز دارد. بدون تأیید، تغییر خودکار اعمال نمی‌شود.';
      }
    };
    const target=()=>{
      const c=group().reasonCode;
      return ['DRIVER_VEHICLE_MISSING','DRIVER_VEHICLE_INACTIVE','VEHICLE_CLASS_MISSING','VEHICLE_CLASS_INVALID'].includes(c)?'drivers':
        c==='HISTORICAL_DRIVER_ASSIGNMENT_UNVERIFIED'?'driver-changes':
        ['DUPLICATE_ACTIVE_SERVICE_ASSIGNMENT','INVALID_DRIVER_ASSIGNMENT'].includes(c)?'services':
        c==='HISTORICAL_SERVICE_DAYS_UNVERIFIED'?'students':'agreements';
    };
    const canQueue=()=>app.canQueueCorrections?.()===true;
    const queuedPayloads=()=>{
      if(isBasisRepair()&&basisPlan?.previewVersion)return [basisPayload()];
      if(isHistoricAssignment()&&assignmentPlan?.previewVersion)return [assignmentPayload()];
      if(isHistoricRate()&&historicPlan?.previewVersion)return [historicalPayload()];
      if(isDateAction()&&(preview?.previewVersion||batchPlan?.batchPreviewVersion)){
        const g=group();
        return (batchPreviews.length?batchPreviews.map(p=>Number(p.preview.studentId)):[selectedStudent]).map(studentId=>({
          serviceId:Number(g.serviceId),driverId:Number(g.driverId),reasonCode:g.reasonCode,
          from:period.from,to:period.to,studentId,actualServiceStart,startReason:startReason.trim()}));
      }
      return [];
    };
    const resetDraft=()=>{
      step=0;detail=null;preview=null;selectedStudent=0;actualServiceStart='';startReason='';
      batchIds=[];batchPreviews=[];batchPlan=null;historicDraft=[];historicPlan=null;
      assignmentDraft=[];assignmentPlan=null;basisDraft='';basisPlan=null;
    };
    function addToQueue(){
      if(busy||!current()||!canQueue())return;
      try{
        const additions=queuedPayloads();
        if(!additions.length)throw new Error('پیش‌نمایش معتبر لازم است.');
        const ids=new Set(queue.map(x=>x.payload.studentId));
        if(additions.some(x=>ids.has(x.studentId)))throw new Error('برای این دانش‌آموز اصلاحی در صف وجود دارد؛ ابتدا آن را حذف کنید.');
        if(queue.length+additions.length>20)throw new Error('حداکثر ۲۰ اصلاح در یک صف مجاز است.');
        queue.push(...additions.map(payload=>({payload:JSON.parse(JSON.stringify(payload)),
          label:options().filter(s=>Number(s.id)===payload.studentId).map(s=>[s.first_name,s.last_name].join(' '))[0]||String(payload.studentId),
          reason:group().reason||group().reasonCode})));
        queuePlan=null;resetDraft();render();
      }catch(e){error(e);}
    }
    function queuedDetails(p){
      if(p.actualServiceStart)return '<p>شروع خدمت: '+safe(displayDate(p.actualServiceStart))+'</p>';
      if(p.rates)return p.rates.map(r=>'<p>ردیف '+safe(app.number(r.id))+': '+safe(app.number(r.oldMonthlyIrr))+' ← '+safe(app.number(r.newMonthlyIrr))+' ریال</p>').join('');
      if(p.segments)return p.segments.map(s=>'<p>'+safe(displayDate(s.from))+' تا '+safe(displayDate(s.to))+' · '+safe(Number(s.driverId)?'شناسه راننده '+app.number(s.driverId):'عدم خدمت')+' · '+safe(app.number(s.monthlyIrr))+' ریال ماهانه</p>').join('');
      return '<p>مبنای ماهانه حقوق: '+safe(app.number(p.monthlyIrr))+' ریال</p>';
    }
    function renderQueue(){
      if(!current())return;
      queueView=true;
      const reviewed=Boolean(queuePlan);
      let body='<p>اصلاحات انتخابی از چند گروه در یک تراکنش ثبت می‌شوند. هیچ سند قطعی بازنویسی نمی‌شود.</p>'+
        '<div class="sy-remediation-facts">'+queue.map((q,i)=>'<div><small>'+safe(q.reason)+'</small><strong>'+safe(q.label)+'</strong>'+queuedDetails(q.payload)+'<p>مستند: '+safe(q.payload.startReason)+'</p>'+
          (reviewed?'':'<button type="button" data-queue-remove="'+i+'">حذف از صف</button>')+'</div>').join('')+'</div>';
      if(reviewed){
        body+='<p>تعداد اصلاحات شبیه‌سازی‌شده: '+app.number(queuePlan.items.length)+' · مغایرت باقی‌مانده: '+app.number(queuePlan.health.summary.blocking)+'</p>'+
          (queuePlan.health.summary.blocking?'<p class="sy-remediation-warning">در دوره مالی هنوز مغایرت وجود دارد. فقط برآورد کامل رانندگان بدون مغایرت نمایش داده می‌شود؛ این نتیجه مجوز قطعی کردن حقوق نیست.</p>':'')+
          (queuePlan.driverEstimates||[]).map(d=>'<section class="sy-remediation-driver"><h4>'+safe(d.driverName||('راننده '+app.number(d.driverId)))+'</h4>'+
            (d.before?.verified?'<p>خالص قبل از اصلاح: '+safe(app.number(d.before.netRials))+' ریال</p>':'<p>مبلغ قبل از اصلاح به دلیل نقص شواهد قابل تأیید نیست.</p>')+
            financialMarkup(d)+
            (d.verified&&d.before?.verified?'<p>اختلاف خالص: '+safe(app.number(d.netRials-d.before.netRials))+' ریال</p>':'')+'</section>').join('')+
          (!queuePlan.driverEstimates?.length?financialMarkup(null):'')+
          '<label class="sy-remediation-confirm"><input id="syMixedConfirm" type="checkbox"> آثار کل صف را بررسی کردم و ثبت همه موارد را تأیید می‌کنم.</label>';
      }
      app.dialog('ثبت گروهی مغایرت‌های مختلف','<div class="sy-remediation-wizard" dir="rtl"><div class="sy-remediation-body">'+body+
        '</div><p id="syRemediationError" role="alert" hidden></p><footer class="sy-remediation-footer">'+
        '<button id="syMixedBack" type="button">بازگشت به فهرست</button><button id="syMixedNext" class="primary" type="button" '+(!queue.length?'disabled':'')+'>'+
        (reviewed?'تأیید و ثبت همه اصلاحات':'پیش‌نمایش کل صف')+'</button></footer></div>');
      document.getElementById('syMixedBack').onclick=()=>{if(busy)return;queueView=false;queuePlan=null;resetDraft();render();};
      document.querySelectorAll('[data-queue-remove]').forEach(b=>b.onclick=()=>{if(!busy){queue.splice(Number(b.dataset.queueRemove),1);queuePlan=null;renderQueue();}});
      document.getElementById('syMixedNext').onclick=async()=>{
        if(busy||!current()||!queue.length)return;
        if(reviewed&&!document.getElementById('syMixedConfirm')?.checked){error(new Error('تأیید نهایی الزامی است.'));return;}
        busy=true;document.getElementById('syMixedNext').disabled=true;
        try{
          const items=queue.map(q=>q.payload);
          if(reviewed){
            const result=await app.write('/api/v1/operations/payroll/remediation/mixed-apply',{items,confirmed:true,batchPreviewVersion:queuePlan.batchPreviewVersion});
            if(!current())return;
            if(!result?.updated)throw new Error('ثبت گروهی تأیید نشد.');
            queue=[];queuePlan=null;app.notify('تمام اصلاحات صف در یک تراکنش ثبت شد.');
            await advanceResolved();return;
          }
          const result=await app.write('/api/v1/operations/payroll/remediation/mixed-preview',{items});
          if(!current())return;
          if(!result?.batchPreviewVersion||result.items?.length!==items.length)throw new Error('پیش‌نمایش گروهی معتبر نیست.');
          queuePlan=result;renderQueue();
        }catch(e){if(current()){queuePlan=null;renderQueue();error(e);}}
        finally{busy=false;const b=document.getElementById('syMixedNext');if(b)b.disabled=!queue.length;}
      };
    }
    function render(){
      if(!current())return;
      if(queueView){renderQueue();return;}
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
          '<p><strong>دوره بررسی:</strong> '+safe(displayDate(period.from))+' تا '+safe(displayDate(period.to))+'</p>'+
          (g.reasonCode==='AUTHORIZED_PAYROLL_BASIS_STALE'?'<p class="sy-remediation-warning">'+safe(instructions())+'</p>':'')+
          '<p><strong>روش اصلاح:</strong> '+safe(g.suggestedAction||instructions())+'</p>'+
          '<div class="sy-remediation-facts">'+[
            ['سرویس',d?.service?.title||g.serviceName],
            ['راننده',g.driverName],
            ['خودرو',[(d?.service?.vehicle_model||''),d?.service?.vehicle_plate?(window.serviceYarIranPlateText?.(d.service.vehicle_plate)||d.service.vehicle_plate):''].filter(Boolean).join(' ')||'ثبت نشده'],
            ['کلاس خودرو',d?.service?.vehicle_class??'نامشخص'],
            ['تعداد دانش‌آموزان',options().length]
          ].map(([title,value])=>'<div><small>'+safe(title)+'</small><strong>'+safe(value||'—')+'</strong></div>').join('')+'</div>'+
          '<p>تشخیص «خطای کاربر» یا «ایراد سیستمی» بدون سابقه تغییرات قطعی نیست.</p>';
      }
      if((step===0||step===1)&&all.some(g=>g.reasonCode==='AUTHORIZED_PAYROLL_BASIS_STALE'))body+='<button type="button" id="syAuthorizationDiagnose">تشخیص دقیق همه مغایرت‌های دوره</button>'+diagnosisMarkup();
      if(step===0&&all.some(g=>g.reasonCode==='AUTHORIZED_PAYROLL_BASIS_STALE'))body=datedPolicyMarkup()+body;
      if(step===2){
        body='<p>'+safe(instructions())+'</p>';
        if(isAuthorization())body+='<label>مستند معتبر بودن مبالغ مصوب قبلی در همین دوره<textarea id="syAuthorizationReason" rows="3" maxlength="250" required>'+safe(startReason)+'</textarea></label><p>پیشنهاد برای تمام سرویس‌های همین راننده در دوره است؛ ثبت نهایی پس از نمایش تفاوت‌ها انجام می‌شود.</p>';
        if(isDateAction()){
          body+='<label><input type="checkbox" id="syRemediationBatch" '+(batchIds.length?'checked':'')+'> اصلاح گروهی با تاریخ و مستند مشترک</label>'+
            '<fieldset id="syRemediationBatchList" '+(batchIds.length?'':'hidden')+'><legend>دانش‌آموزان دارای مستند مشترک (حداکثر ۵۰ نفر)</legend>'+options().map(st=>'<label><input type="checkbox" data-batch-student="'+Number(st.id)+'" '+(batchIds.includes(Number(st.id))?'checked':'')+'> '+safe([st.first_name,st.last_name].join(' '))+'</label>').join('')+'</fieldset>'+
            '<label id="syRemediationSingle">دانش‌آموز<select id="syRemediationStudent">'+options().map(st=>'<option value="'+Number(st.id)+'"'+(Number(st.id)===selectedStudent?' selected':'')+'>'+safe([st.first_name,st.last_name].join(' '))+'</option>').join('')+'</select></label>'+
            '<label>تاریخ واقعی شروع خدمت<input id="syRemediationDate" type="date" required value="'+safe(actualServiceStart)+'"></label>'+
            '<label>علت و مستند تاریخ شروع خدمت<textarea id="syRemediationReason" rows="3" maxlength="500" required>'+safe(startReason)+'</textarea></label>';
        }else if(isHistoricAssignment()){
          if(!assignmentDraft.length){
            const proposed=proposeAssignment(selectedStudent);
            assignmentDraft=proposed.segments;
            if(!startReason)startReason=proposed.startReason;
          }
          const drivers=detail?.assignmentHistory?.drivers||[];
          const rateProposal=detail?.assignmentHistory?.rateSuggestions?.[selectedStudent]?.[Number(group().driverId)];
          const rateError=detail?.assignmentHistory?.rateSuggestionErrors?.[selectedStudent];
          body+=(rateError?'<p class="sy-remediation-warning">استعلام تعرفه: '+safe(rateError)+'</p>':'')+
            (rateProposal?'<p>منبع پیشنهاد: '+safe(rateProposal.source==='recorded_driver_basis'?'مبنای مستقل ثبت‌شده حقوق دانش‌آموز':'نرخ‌نامه جاری')+' · '+safe(app.number(rateProposal.monthlyIrr))+' ریال</p>':'')+
            (rateProposal?.differsFromRecorded?'<p class="sy-remediation-warning">مبنای ثبت‌شده '+safe(app.number(rateProposal.recordedMonthlyIrr))+' ریال با تعرفه پیشنهادی متفاوت است؛ پیش از تأیید، نرخ معتبر دوره را بررسی کنید.</p>':'')+
            (!rateProposal&&!rateError?'<p class="sy-remediation-warning">نرخ مستقل قابل بازیابی برای راننده جاری وجود ندارد؛ مستند مالی لازم است.</p>':'');
          body+='<label>دانش‌آموز<select id="syRemediationStudent">'+options().map(st=>'<option value="'+Number(st.id)+'"'+(Number(st.id)===selectedStudent?' selected':'')+'>'+safe([st.first_name,st.last_name].join(' '))+'</option>').join('')+'</select></label>'+
            '<p>سوابق تغییر راننده و تاریخ‌های واقعیِ مستند: '+(detail?.assignmentHistory?.transitions||[]).map(t=>safe(displayDate(t.old_last_service_date))+' (پایان قبلی) ← '+safe(displayDate(t.new_first_service_date))+' (شروع جایگزین)').join('، ')+'</p><p>نرخ پیشنهادی از تعرفه مستقل یا مبنای ثبت‌شده حقوق همین دانش‌آموز دریافت می‌شود؛ مطابقت آن با دوره خدمت را تأیید کنید. برای راننده قبلی ابتدا نرخ سند تغییر راننده و در نبود آن مبلغ ماهانه همین دانش‌آموز با کسورات ۱۸٫۸ درصد پیشنهاد می‌شود. مبلغ پیشنهادی باید با دوره تاریخی تطبیق داده شود. روزهای بدون خدمت صفر ریال هستند.</p>'+
            Object.entries(detail?.assignmentHistory?.rateSuggestions?.[selectedStudent]||{}).filter(([id,p])=>Number(id)!==Number(group().driverId)&&p.source==='service_fee_less_deductions').map(([id,p])=>'<p class="sy-remediation-warning">'+safe(drivers.find(d=>Number(d.id)===Number(id))?.first_name||'راننده قبلی')+' · مبلغ سرویس '+safe(app.number(p.grossMonthlyIrr))+' · کسورات '+safe(app.number(p.deductionsMonthlyIrr))+' · خالص '+safe(app.number(p.netMonthlyIrr))+' ریال؛ پیشنهاد نیازمند تأیید تاریخی</p>').join('')+
            assignmentDraft.map((s,i)=>'<fieldset><legend>بازه '+app.number(i+1)+'</legend><label>از<input type="date" data-assignment-from="'+i+'" value="'+safe(s.from)+'"></label>'+
              '<label>تا<input type="date" data-assignment-to="'+i+'" value="'+safe(s.to)+'"></label><label>راننده<select data-assignment-driver="'+i+'"><option value="">انتخاب کنید</option>'+
              '<option value="0" '+(String(s.driverId)==='0'?'selected':'')+'>عدم ارائه خدمت</option>'+drivers.map(d=>'<option value="'+Number(d.id)+'" '+(String(s.driverId)===String(d.id)?'selected':'')+'>'+safe([d.first_name,d.last_name].join(' '))+'</option>').join('')+'</select></label>'+
              '<label>نرخ ماهانه مستند (ریال؛ عدم خدمت = صفر)<input inputmode="numeric" data-assignment-rate="'+i+'" value="'+safe(s.monthlyIrr)+'"></label>'+
              '<button type="button" data-remove-assignment="'+i+'" '+(assignmentDraft.length===1?'disabled':'')+'>حذف بازه</button></fieldset>').join('')+
            '<button type="button" id="syAddAssignment">افزودن بازه</button><label>مستند اصلاح<textarea id="syRemediationReason" maxlength="500" rows="3">'+safe(startReason)+'</textarea></label>'+
            (canQueue()&&options().length>1?'<fieldset><legend>اصلاح گروهی تخصیص تاریخی</legend><p>برای هر دانش‌آموز نرخ مستقل پیشنهاد می‌شود. موارد فاقد مستند کامل وارد صف نمی‌شوند. ثبت فقط پس از پیش‌نمایش کل صف انجام می‌شود.</p>'+
              options().map(st=>'<label><input type="checkbox" data-handover-student="'+Number(st.id)+'" checked> '+safe([st.first_name,st.last_name].join(' '))+'</label>').join('')+
              '<button type="button" id="syHandoverBatch">بررسی و افزودن انتخاب‌شده‌ها به صف</button></fieldset>':'');
        }else if(isHistoricRate()){
          body+='<label>دانش‌آموز<select id="syRemediationStudent">'+options().map(st=>'<option value="'+Number(st.id)+'"'+(Number(st.id)===selectedStudent?' selected':'')+'>'+safe([st.first_name,st.last_name].join(' '))+'</option>').join('')+'</select></label>'+
            historicRows().map(r=>{
              const draft=historicDraft.find(x=>x.id===Number(r.id));
              return '<fieldset><legend>تاریخ مؤثر '+safe(displayDate(r.effective_date))+'</legend><p>نرخ ثبت‌شده: '+safe(app.number(r.old_monthly_irr))+' ← '+safe(app.number(r.new_monthly_irr))+' ریال</p>'+
                '<label>مبلغ ماهانه قبل (ریال)<input data-historic-old="'+Number(r.id)+'" inputmode="numeric" value="'+safe(draft?.oldMonthlyIrr??r.old_monthly_irr)+'"></label>'+
                '<label>مبلغ ماهانه بعد (ریال)<input data-historic-new="'+Number(r.id)+'" inputmode="numeric" value="'+safe(draft?.newMonthlyIrr??r.new_monthly_irr)+'"></label></fieldset>';
            }).join('')+'<label>مستند اصلاح<textarea id="syRemediationReason" maxlength="500" rows="3">'+safe(startReason)+'</textarea></label>';
        }else{
          if(canEditRate()&&options().length){
            body+='<label>دانش‌آموز مورد اصلاح<select id="syRemediationStudent">'+options().map(st=>'<option value="'+Number(st.id)+'"'+(Number(st.id)===selectedStudent?' selected':'')+'>'+safe([st.first_name,st.last_name].join(' '))+'</option>').join('')+'</select></label>';
          }
          if(isBasisRepair()){
            const quote=basisQuote();
            const suggested=quote.suggestedMonthlyIrr;
            body+='<p>شهریه ماهانه والدین (بدون تغییر): '+safe(app.number(quote.parentMonthlyIrr))+' ریال</p>'+
              '<label>مبنای ماهانه حقوق راننده (ریال)<input id="syBasisAmount" inputmode="numeric" value="'+safe(suggested??basisDraft)+'" '+(suggested!==null?'readonly':'')+'></label>'+
              '<p>'+(suggested!==null?'مبلغ از موتور نرخ‌نامه معتبر دریافت شده است.':'مبلغ را فقط مطابق توافق مستند حقوق راننده وارد کنید.')+'</p>'+
              '<label>علت و مستند اصلاح<textarea id="syRemediationReason" rows="3" maxlength="500">'+safe(startReason)+'</textarea></label>';
          }else{
          if(canEditRate()&&basisQuote()?.message)body+='<p class="sy-remediation-warning">'+safe(basisQuote().message)+'</p>';
          body+=embeddedCorrection()
            ?'<p>فرم اصلی رکورد انتخاب‌شده بدون خروج از صفحه حقوق باز می‌شود. تغییر نرخ یا کلاس فقط پس از کنترل و تأییدهای تخصصی ثبت خواهد شد.</p>'
            :'<p>این مورد از طریق گردش تخصصی و با مجوز لازم در بخش مربوط قابل پیگیری است.</p>';
          }
        }
      }
      if(step===3){
        const v=preview?.preview;
        body='<p>پیش‌نمایش دوباره از موتور حقوق سامانه و اطلاعات فعلی دریافت شده است. هنوز تغییری ثبت نشده است.</p>'+
          '<p><strong>شناسه مغایرت:</strong> '+safe(g.reasonCode)+'</p>'+
          '<p><strong>اثر بر سوابق قطعی:</strong> هیچ فیش تأییدشده، پرداخت قبلی یا فاکتور موجود حذف و بازنویسی نمی‌شود.</p>';
        if(isDateAction()&&batchPreviews.length)body+='<p>تعداد اصلاحات: '+app.number(batchPreviews.length)+'</p><div class="sy-remediation-facts">'+batchPreviews.map(p=>'<div><small>'+safe(options().find(st=>Number(st.id)===Number(p.preview.studentId))?.first_name||'')+' '+safe(options().find(st=>Number(st.id)===Number(p.preview.studentId))?.last_name||'')+'</small><strong>'+safe(displayDate(p.preview.actualServiceStart))+' · '+app.number(p.preview.estimatedActiveDays)+' روز</strong></div>').join('')+'</div>'+financialMarkup(batchPlan?.driverPeriodEstimate)+'<p class="sy-remediation-warning">این برآورد گروهی از موتور اصلی حقوق است و سند قطعی محسوب نمی‌شود. همه اصلاحات در یک تراکنش ثبت می‌شوند.</p>';
        else if(isDateAction())body+='<div class="sy-remediation-facts">'+[
          ['شروع ثبت‌شده پیشنهادی',displayDate(v?.actualServiceStart)],
          ['روزهای مشمول در دوره',app.number(v?.estimatedActiveDays??'—')],
          ['کل روزهای دوره',app.number(v?.periodDays??'—')],
          ['مبنای ماهانه ثبت‌شده',v?.monthlyDriverBasisIrr==null?'نامعتبر':app.number(v.monthlyDriverBasisIrr)+' ریال'],
          ['مستند اصلاح',startReason.trim()]
        ].map(([a,b])=>'<div><small>'+safe(a)+'</small><strong>'+safe(b)+'</strong></div>').join('')+'</div>'+
          (v?.financialImpactVerified?'<h4>برآورد کل حقوق راننده پس از این اصلاح (ریال)</h4><div class="sy-remediation-facts">'+[
            ['ناخالص',v.driverPeriodEstimate.grossRials],['کسورات',v.driverPeriodEstimate.deductionsRials],
            ['خالص',v.driverPeriodEstimate.netRials],['پرداخت قبلی',v.driverPeriodEstimate.paidRials],
            ['مانده',v.driverPeriodEstimate.balanceRials]
          ].map(([a,b])=>'<div><small>'+safe(a)+'</small><strong>'+safe(app.number(b))+'</strong></div>').join('')+'</div>':'')+
          '<p class="sy-remediation-warning">'+safe(v?.reason||'برآورد مالی در دسترس نیست.')+'</p>';
        else if(isBasisRepair()){
          body+='<p>مبنای جدید: '+safe(app.number(basisPlan?.newMonthlyIrr))+' ریال · شهریه والدین بدون تغییر: '+safe(app.number(basisPlan?.parentMonthlyIrr))+' ریال</p>'+
            '<p>مستند: '+safe(startReason)+'</p>'+financialMarkup(basisPlan?.driverPeriodEstimate);
        }
        else if(isHistoricAssignment()){
          body+=(assignmentPlan?.segments||[]).map(s=>'<p>'+safe(displayDate(s.from))+' تا '+safe(displayDate(s.to))+' · '+safe(s.driverId?(detail?.assignmentHistory?.drivers||[]).filter(d=>Number(d.id)===Number(s.driverId)).map(d=>[d.first_name,d.last_name].join(' '))[0]||s.driverId:'عدم خدمت')+' · '+safe(app.number(s.monthlyIrr))+' ریال ماهانه</p>').join('')+
            '<p>مستند: '+safe(startReason)+'</p>'+
            (assignmentPlan?.financialImpactVerified?(assignmentPlan.driverEstimates||[]).map(d=>'<h4>'+safe(d.driverName)+'</h4>'+financialMarkup({...d,verified:true})).join(''):financialMarkup(null));
        }
        else if(isHistoricRate()){
          body+=(historicPlan?.rates||[]).map(r=>'<p>ردیف '+safe(app.number(r.id))+': '+safe(app.number(r.oldMonthlyIrr))+' ← '+safe(app.number(r.newMonthlyIrr))+' ریال</p>').join('')+
            '<p>مستند: '+safe(startReason)+'</p>'+financialMarkup(historicPlan?.driverPeriodEstimate);
        }
        else body+='<p class="sy-remediation-warning">'+(embeddedCorrection()?'پیش‌نمایش وابستگی مالی و تأیید نهایی در فرم تخصصی بعدی انجام می‌شود. هنوز تغییری ثبت نشده است.':'برای این مورد اصلاح مستقیم در دسترس نیست؛ گردش تخصصی لازم است.')+'</p>';
      }
      if(step===3&&isAuthorization()){
        const names={referenceShare:'جمع سهم مرجع راننده (ریال)',referenceEarned:'سهم مرجع راننده (ریال)',activeDays:'روزهای فعال',serviceDays:'روزهای خدمت',periodDiscount:'تخفیف دوره (ریال)',feeSource:'منبع نرخ'};
        body='<p>'+safe(authorizationPlan?.explanation)+'</p><p>دوره: '+safe(displayDate(period.from))+' تا '+safe(displayDate(period.to))+'</p>'+financialMarkup(authorizationPlan)+
          '<h4>تفاوت شواهد قبلی و جدید</h4>'+(authorizationPlan?.changes||[]).map(c=>'<p>سرویس '+safe(app.number(c.serviceId))+' · دانش‌آموز '+safe(app.number(c.studentId))+' · '+safe(names[c.field]||c.field)+': '+safe(c.before??'ثبت نشده')+' ← '+safe(c.after)+'</p>').join('')+
          '<p>مستند تأیید مجدد: '+safe(startReason)+'</p>';
      }
      if(step===4){
        body='<p class="sy-remediation-warning"><strong>تأیید نهایی:</strong> '+safe(instructions())+'</p>'+
          (canQueue()&&queuedPayloads().length?'<p>برای اصلاح چند نوع مغایرت، این پیشنهاد را به صف اضافه کنید؛ افزودن به صف هیچ داده‌ای را ثبت نمی‌کند.</p>':'')+
          '<label class="sy-remediation-confirm"><input id="syRemediationConfirm" type="checkbox"> اطلاعات و آثار این اصلاح را بررسی کردم و ثبت آن را تأیید می‌کنم.</label>'+
          (isDateAction()?'<p>پس از ثبت، سامانه مغایرت‌ها را دوباره بررسی می‌کند. در اصلاح گروهی، تنها دانش‌آموزان انتخاب‌شده با مستند مشترک ثبت می‌شوند.</p>':
            isAuthorization()?'<p>با تأیید، مبنای همین راننده و دوره با حفظ مبالغ مصوب تجدید می‌شود؛ نسخه قبل و بعد و مستند در تاریخچه ثبت و سلامت دوره دوباره بررسی می‌شود.</p>':'<p>ویرایش واقعی در فرم تخصصی انجام می‌شود؛ صرف باز کردن فرم به معنای ثبت یا رفع مغایرت نیست.</p>');
      }
      app.dialog('مرکز هوشمند رفع مغایرت‌های مالی',
        '<div class="sy-remediation-wizard" dir="rtl">'+
        '<ol class="sy-remediation-steps">'+labels.map((label,i)=>'<li class="'+(step===i?'active':i<step?'done':'')+'">'+safe(label)+'</li>').join('')+'</ol>'+
        '<div class="sy-remediation-body">'+body+'</div><p id="syRemediationError" role="alert" hidden></p>'+
        '<footer class="sy-remediation-footer"><button type="button" id="syRemediationExit">بستن</button>'+
        (canQueue()&&step===4&&queuedPayloads().length?'<button type="button" id="syQueueAdd">افزودن به صف اصلاحات</button>':'')+
        (canQueue()&&queue.length?'<button type="button" id="syQueueReview">بررسی صف ('+app.number(queue.length)+')</button>':'')+
        '<button type="button" id="syRemediationBack" '+(step===0?'disabled':'')+'>قبلی</button>'+
        '<button type="button" id="syRemediationNext" class="primary">'+(step===4?((isAuthorization()||isDateAction()||isHistoricRate()||isHistoricAssignment()||isBasisRepair())?'تأیید و ثبت اصلاح':embeddedCorrection()?'باز کردن فرم اصلاح':'رفتن به بخش اصلاح'):step===0&&isAuthorization()?'بررسی موردی و حفظ ناخالص قبلی':'مرحله بعد')+'</button></footer></div>');
      document.getElementById('syRemediationExit').onclick=()=>{if(busy)return;if(queue.length&&!window.confirm('اصلاحات صف هنوز ثبت نشده‌اند. از بستن مطمئن هستید؟'))return;closed=true;window.__syPayrollWizardSuppressed=true;app.closeDialog();};
      const diagnose=document.getElementById('syAuthorizationDiagnose');
      const datedReason=document.getElementById('syDatedPolicyReason');
      if(datedReason)datedReason.oninput=e=>{datedPolicyReason=e.target.value;};
      const datedReset=document.getElementById('syDatedPolicyReset');
      if(datedReset)datedReset.onclick=()=>{if(!busy){datedPolicyPlan=null;render();}};
      const datedPreview=document.getElementById('syDatedPolicyPreview');
      if(datedPreview)datedPreview.onclick=async()=>{
        if(busy)return;datedPolicyReason=String(readValue('syDatedPolicyReason')||'').trim();
        if(!datedPolicyReason||datedPolicyReason.length>500){error(new Error('مستند تغییر روش محاسبه الزامی است.'));return;}
        busy=true;datedPreview.disabled=true;
        try{const plan=await app.write('/api/v1/operations/payroll/remediation/dated-tariff-preview',{from:period.from,to:period.to,reason:datedPolicyReason});
          if(!current())return;if(plan?.verified!==true||!plan.previewVersion||!Array.isArray(plan.drivers))throw new Error('پیش‌نمایش روزشمار معتبر نیست.');
          datedPolicyPlan=plan;render();
        }catch(e){if(current())error(e);}finally{busy=false;if(current())datedPreview.disabled=false;}
      };
      const datedApply=document.getElementById('syDatedPolicyApply');
      if(datedApply)datedApply.onclick=async()=>{
        if(busy)return;if(!document.getElementById('syDatedPolicyConfirm')?.checked){error(new Error('تأیید مبالغ و سیاست جدید الزامی است.'));return;}
        busy=true;datedApply.disabled=true;
        try{const result=await app.write('/api/v1/operations/payroll/remediation/dated-tariff-apply',{from:period.from,to:period.to,reason:datedPolicyReason,previewVersion:datedPolicyPlan.previewVersion,confirmed:true});
          if(!current())return;if(result?.updated!==true)throw new Error('ثبت محاسبه روزشمار تأیید نشد.');
          await advanceResolved();
        }catch(e){if(current()){datedPolicyPlan=null;render();error(e);}}finally{busy=false;if(current())datedApply.disabled=false;}
      };
      if(diagnose)diagnose.onclick=async()=>{
        if(busy)return;busy=true;diagnose.disabled=true;
        try{const result=await app.write('/api/v1/operations/payroll/remediation/authorization-diagnose',{from:period.from,to:period.to});
          if(!current())return;if(result?.readOnly!==true||!Array.isArray(result.drivers))throw new Error('گزارش تشخیص معتبر نیست.');
          authorizationDiagnosis=result;render();
        }catch(e){if(current())error(e);}finally{busy=false;if(current())diagnose.disabled=false;}
      };
      const addQueue=document.getElementById('syQueueAdd');if(addQueue)addQueue.onclick=addToQueue;
      const reviewQueue=document.getElementById('syQueueReview');if(reviewQueue)reviewQueue.onclick=()=>{if(!busy){queuePlan=null;renderQueue();}};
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
          index=Number(btn.dataset.issueIndex);batchIds=[];batchPreviews=[];historicDraft=[];historicPlan=null;assignmentDraft=[];assignmentPlan=null;basisDraft='';basisPlan=null;detail=null;preview=null;selectedStudent=0;actualServiceStart='';startReason='';
          buttons.forEach(el=>el.setAttribute('aria-pressed',String(el===btn)));
          return next();
        });
      }
      const batchToggle=document.getElementById('syRemediationBatch');
      if(batchToggle){
        const list=document.getElementById('syRemediationBatchList');
        const single=document.getElementById('syRemediationSingle');
        const sync=()=>{list.hidden=!batchToggle.checked;single.hidden=batchToggle.checked;};
        batchToggle.onchange=()=>{if(batchToggle.checked&&!batchIds.length&&selectedStudent){batchIds=[selectedStudent];list.querySelectorAll('[data-batch-student]').forEach(el=>el.checked=batchIds.includes(Number(el.dataset.batchStudent)));}else if(!batchToggle.checked){batchIds=[];}sync();};
        sync();
      }
      const studentSelector=document.getElementById('syRemediationStudent');
      if(studentSelector)studentSelector.onchange=e=>{
        selectedStudent=Number(e.target.value);
        if(isHistoricRate()){historicDraft=[];historicPlan=null;render();}
        if(isHistoricAssignment()){assignmentDraft=[];assignmentPlan=null;startReason='';render();}
        if(canEditRate()){basisDraft='';basisPlan=null;render();}
      };
      const handoverBatch=document.getElementById('syHandoverBatch');
      if(handoverBatch)handoverBatch.onclick=()=>{
        if(busy||!current()||!canQueue())return;
        try{
          const selected=Array.from(document.querySelectorAll('[data-handover-student]:checked'),el=>Number(el.dataset.handoverStudent));
          if(!selected.length)throw new Error('حداقل یک دانش‌آموز انتخاب کنید.');
          const already=new Set(queue.map(q=>q.payload.studentId));
          const candidates=[];const missing=[];
          for(const id of selected){
            const st=options().find(r=>Number(r.id)===id);
            if(!st||already.has(id))continue;
            const proposed=proposeAssignment(id);
            if(!proposed.startReason||!proposed.segments.length||proposed.segments.some(x=>!validDate(x.from)||!validDate(x.to)||!/^\\d+$/.test(x.driverId)||!/^\\d{1,12}$/.test(x.monthlyIrr))){
              missing.push([st.first_name,st.last_name].join(' '));continue;
            }
            candidates.push({payload:{serviceId:Number(group().serviceId),driverId:Number(group().driverId),
              reasonCode:group().reasonCode,from:period.from,to:period.to,studentId:id,...proposed},
              label:[st.first_name,st.last_name].join(' '),reason:group().reason||group().reasonCode});
          }
          if(!candidates.length)throw new Error('پیشنهاد کامل جدید وجود ندارد. موارد فاقد مستند: '+missing.join('، '));
          if(queue.length+candidates.length>20)throw new Error('حداکثر ۲۰ اصلاح در یک صف مجاز است.');
          queue.push(...candidates);queuePlan=null;renderQueue();
          if(missing.length)error(new Error('این دانش‌آموزان به دلیل نبود نرخ مستند اضافه نشدند: '+missing.join('، ')));
        }catch(e){error(e);}
      };
      const addAssignment=document.getElementById('syAddAssignment');
      if(addAssignment){
        addAssignment.onclick=()=>{capture();if(assignmentDraft.length<31){assignmentDraft.push({from:'',to:'',driverId:'',monthlyIrr:''});render();}};
        document.querySelectorAll('[data-remove-assignment]').forEach(b=>b.onclick=()=>{capture();if(assignmentDraft.length>1){assignmentDraft.splice(Number(b.dataset.removeAssignment),1);render();}});
      }
      const date=document.getElementById('syRemediationDate');
      if(date)date.onchange=e=>{actualServiceStart=e.target.value;};
      const reason=document.getElementById('syRemediationReason');
      if(reason)reason.oninput=e=>{startReason=e.target.value;};
      document.getElementById('syRemediationNext').onclick=next;
    }
    function capture(){
      if(step===2&&isAuthorization())startReason=String(readValue('syAuthorizationReason')||'').trim();
      if(step===2&&isBasisRepair()){
        basisDraft=String(readValue('syBasisAmount')??'').trim().replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g,d=>'٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/[٬,]/g,'');
        startReason=readValue('syRemediationReason')||'';
      }
      if(step===2&&isHistoricAssignment()){
        const digits=value=>String(value??'').trim().replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g,d=>'٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/[٬,]/g,'');
        assignmentDraft=assignmentDraft.map((_,i)=>({from:document.querySelector('[data-assignment-from="'+i+'"]')?.value||'',
          to:document.querySelector('[data-assignment-to="'+i+'"]')?.value||'',driverId:document.querySelector('[data-assignment-driver="'+i+'"]')?.value||'',
          monthlyIrr:digits(document.querySelector('[data-assignment-rate="'+i+'"]')?.value)}));
        startReason=readValue('syRemediationReason')||'';
      }
      if(step===2&&isHistoricRate()){
        const digits=value=>String(value??'').trim().replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g,d=>'٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/[٬,]/g,'');
        historicDraft=historicRows().map(r=>({id:Number(r.id),
          oldMonthlyIrr:digits(document.querySelector('[data-historic-old="'+Number(r.id)+'"]')?.value),
          newMonthlyIrr:digits(document.querySelector('[data-historic-new="'+Number(r.id)+'"]')?.value)}));
        startReason=readValue('syRemediationReason')||'';
      }
      if(step===2&&isDateAction()){
        selectedStudent=Number(readValue('syRemediationStudent')||selectedStudent);
        batchIds=document.getElementById('syRemediationBatch')?.checked?Array.from(document.querySelectorAll('[data-batch-student]:checked'),el=>Number(el.dataset.batchStudent)):[];
        if(document.getElementById('syRemediationBatch')?.checked&&!batchIds.length)selectedStudent=0;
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
    async function advanceResolved(){
      // A disappearing reason may expose another blocking reason for the same student.
      // Rebuild the complete list from the authoritative report, not the old group.
      const preferredKey=group().key;
      if(queue.length){
        queuePlan=null;resetDraft();render();
        error(new Error('مغایرت انتخابی تغییر کرده است. صف حفظ شد؛ پیش از ثبت، پیش‌نمایش کل صف را بررسی کنید.'));
        return;
      }
      closed=true;app.closeDialog();
      if(app.refreshWizard)await app.refreshWizard(preferredKey);
      else await app.recheck();
    }
    async function next(){
      if(busy||!current())return;
      if(step===4&&!document.getElementById('syRemediationConfirm')?.checked){error(new Error('برای ثبت، تأیید آگاهانه ضروری است.'));return;}
      const button=document.getElementById('syRemediationNext');
      busy=true;if(button)button.disabled=true;
      try {
        if(step===0){
          const planned=await readPlan();
          if(!current())return;
          if(planned?.resolved){await advanceResolved();return;}
          detail=planned;
          const students=options();
          selectedStudent=Number(students[0]?.id||0);
        }
        if(step===2){
          capture();
          if(isAuthorization()){
            startReason=String(readValue('syAuthorizationReason')||'').trim();authorizationPlan=null;
            if(!startReason||startReason.length>250)throw new Error('مستند معتبر بودن مبالغ مصوب را در حداکثر ۲۵۰ نویسه وارد کنید.');
            authorizationPlan=await app.write('/api/v1/operations/payroll/remediation/authorization-preview',authorizationPayload());
            if(!current())return;
            if(!authorizationPlan?.previewVersion||authorizationPlan.verified!==true)throw new Error('پیش‌نمایش تأیید مجدد معتبر نیست.');
          }
          else if(isDateAction()){
            if((!selectedStudent&&!batchIds.length)||!validDate(actualServiceStart)||!startReason.trim())
              throw new Error('دانش‌آموز، تاریخ شروع واقعی و علت مستند را تکمیل کنید.');
            if(startReason.trim().length>500)throw new Error('علت اصلاح باید حداکثر ۵۰۰ نویسه باشد.');
            batchPreviews=[];batchPlan=null;
            if(batchIds.length>50)throw new Error('حداکثر ۵۰ دانش‌آموز انتخاب کنید.');
            if(batchIds.length){
              const g=group();
              const items=batchIds.map(studentId=>({serviceId:Number(g.serviceId),driverId:Number(g.driverId),
                reasonCode:g.reasonCode,from:period.from,to:period.to,studentId,actualServiceStart,startReason:startReason.trim()}));
              batchPlan=await app.write('/api/v1/operations/payroll/remediation/preview-batch',{items});
              if(!current())return;
              if(!batchPlan?.batchPreviewVersion||!Array.isArray(batchPlan.items)||batchPlan.items.length!==batchIds.length||
                new Set(batchPlan.items.map(p=>Number(p.preview?.studentId))).size!==batchIds.length||
                batchPlan.items.some(p=>!batchIds.includes(Number(p.preview?.studentId))||p.preview?.actualServiceStart!==actualServiceStart))
                throw new Error('پیش‌نمایش گروهی معتبر نیست.');
              batchPreviews=batchPlan.items;preview=null;
            }else preview=await readPlan({studentId:selectedStudent,actualServiceStart,startReason:startReason.trim()});
            if(preview?.resolved){await advanceResolved();return;}
          }else if(isBasisRepair()){
            if(!/^\d{1,12}$/.test(basisDraft)||!startReason.trim())throw new Error('مبلغ و مستند اصلاح مبنا را تکمیل کنید.');
            basisPlan=await app.write('/api/v1/operations/payroll/remediation/basis-preview',basisPayload());
            if(!current())return;
            if(!basisPlan?.previewVersion)throw new Error('پیش‌نمایش مبنا معتبر نیست.');
          }else if(isHistoricAssignment()){
            if(!startReason.trim()||!assignmentDraft.length||assignmentDraft.some(s=>!validDate(s.from)||!validDate(s.to)||!/^\d+$/.test(s.driverId)||!/^\d{1,12}$/.test(s.monthlyIrr)))
              throw new Error('تمام بازه‌ها، راننده، مبلغ و مستند را تکمیل کنید.');
            assignmentPlan=await app.write('/api/v1/operations/payroll/remediation/historical-assignment-preview',assignmentPayload());
            if(!current())return;
            if(!assignmentPlan?.previewVersion)throw new Error('پیش‌نمایش تخصیص معتبر نیست.');
          }else if(isHistoricRate()){
            if(!historicDraft.length||!startReason.trim()||historicDraft.some(r=>!/^\d{1,12}$/.test(r.oldMonthlyIrr)||!/^\d{1,12}$/.test(r.newMonthlyIrr)))
              throw new Error('مبالغ صحیح و علت مستند همه دوره‌ها الزامی است.');
            historicPlan=await app.write('/api/v1/operations/payroll/remediation/historical-rate-preview',historicalPayload());
            if(!current())return;
            if(!historicPlan?.previewVersion)throw new Error('پیش‌نمایش نرخ معتبر نیست.');
          }else{
            preview=await readPlan();
          }
        }
        if(step===4){
          if(queue.length)throw new Error('ابتدا صف اصلاحات را ثبت یا خالی کنید تا پیش‌نمایش‌ها از بین نروند.');
          if(!document.getElementById('syRemediationConfirm')?.checked)
            throw new Error('برای ثبت، تأیید آگاهانه ضروری است.');
          if(isAuthorization()){
            if(!authorizationPlan?.previewVersion)throw new Error('پیش‌نمایش را دوباره دریافت کنید.');
            await app.write('/api/v1/operations/payroll/remediation/authorization-apply',{...authorizationPayload(),confirmed:true,previewVersion:authorizationPlan.previewVersion});
            if(!current())return;
            app.notify('مبنای دوره با حفظ مبالغ مصوب تجدید شد؛ نتیجه کنترل مجدد دریافت می‌شود.');
            await advanceResolved();return;
          }
          if(isBasisRepair()){
            if(!basisPlan?.previewVersion)throw new Error('پیش‌نمایش مبنا را دوباره دریافت کنید.');
            await app.write('/api/v1/operations/payroll/remediation/basis-apply',{...basisPayload(),confirmed:true,previewVersion:basisPlan.previewVersion});
            if(!current())return;
            app.notify('مبنای حقوق راننده اصلاح شد؛ اسناد صادرشده بدون تغییر باقی ماندند.');
            await advanceResolved();return;
          }
          if(isHistoricAssignment()){
            if(!assignmentPlan?.previewVersion)throw new Error('پیش‌نمایش تخصیص را دوباره دریافت کنید.');
            await app.write('/api/v1/operations/payroll/remediation/historical-assignment-apply',
              {...assignmentPayload(),confirmed:true,previewVersion:assignmentPlan.previewVersion});
            if(!current())return;
            app.notify('تخصیص تاریخی مستند ثبت شد.');
            await advanceResolved();return;
          }
          if(isHistoricRate()){
            if(!historicPlan?.previewVersion)throw new Error('پیش‌نمایش نرخ را دوباره دریافت کنید.');
            await app.write('/api/v1/operations/payroll/remediation/historical-rate-apply',
              {...historicalPayload(),confirmed:true,previewVersion:historicPlan.previewVersion});
            if(!current())return;
            app.notify('اصلاح مستند نرخ تاریخی ثبت شد.');
            await advanceResolved();return;
          }
          if(isDateAction()&&batchPreviews.length){
            const g=group();
            const items=batchPreviews.map(p=>({serviceId:Number(g.serviceId),driverId:Number(g.driverId),
              reasonCode:g.reasonCode,from:period.from,to:period.to,studentId:Number(p.preview.studentId),
              actualServiceStart:p.preview.actualServiceStart,startReason:startReason.trim(),confirmed:true}));
            if(!batchPlan?.batchPreviewVersion)throw new Error('پیش‌نمایش گروهی را دوباره دریافت کنید.');
            const result=await app.write('/api/v1/operations/payroll/remediation/apply-batch',{items,batchPreviewVersion:batchPlan.batchPreviewVersion});
            if(!current())return;
            app.notify('اصلاحات گروهی ثبت شد. نتیجه از موتور حقوق بررسی می‌شود.');
            await advanceResolved();return;
          }
          // The apply endpoint revalidates the reviewed evidence under lock.
          // Do not issue a second unused receipt while confirming the first.
          if(isDateAction()){
            if(!preview?.previewVersion||Number(preview.preview?.studentId)!==selectedStudent)
              throw new Error('پیش‌نمایش قبلی معتبر نیست. دوباره بررسی کنید.');
            await app.write('/api/v1/operations/payroll/remediation/apply',
              {serviceId:Number(group().serviceId),driverId:Number(group().driverId),
                reasonCode:group().reasonCode,from:period.from,to:period.to,studentId:selectedStudent,
                actualServiceStart,startReason:startReason.trim(),confirmed:true,previewVersion:preview.previewVersion});
            app.notify('تاریخ شروع واقعی ثبت و در سوابق ذخیره شد. بررسی مغایرت‌ها از نو انجام می‌شود.');
            if(!current())return;
            await advanceResolved();return;
          }
          const latest=await readPlan();
          if(!current())return;
          if(latest?.resolved){await advanceResolved();return;}
          detail=latest;
          if(canEditRate()&&!options().some(st=>Number(st.id)===selectedStudent)){
            step=2;selectedStudent=Number(options()[0]?.id||0);render();
            throw new Error('فهرست دانش‌آموزان تغییر کرده است؛ مورد اصلاح را دوباره انتخاب کنید.');
          }
          const correction=embeddedCorrection();
          if(correction){
            const preferredKey=group().key;
            const opened=await app.openCorrection(correction.resource,correction.id,async()=>{
              if(app.isCurrent())await app.refreshWizard(preferredKey);
            });
            if(!opened){render();throw new Error('فرم اصلاح باز نشد یا دسترسی لازم وجود ندارد.');}
            closed=true;return;
          }
          closed=true;app.closeDialog();
          app.navigate(target()); // Existing authorized editor or approval workflow.
          return;
        }
        if(!current())return;
        step++;render();
      }catch(err){if(current()){if(step===4&&(isAuthorization()||isDateAction()||isHistoricRate()||isHistoricAssignment()||isBasisRepair())){step=2;authorizationPlan=null;preview=null;historicPlan=null;assignmentPlan=null;basisPlan=null;batchPreviews=[];render();}error(err);}}
      finally {busy=false;const live=document.getElementById('syRemediationNext');if(live)live.disabled=false;}
    }
    render();
  }
  return {open};
})();
