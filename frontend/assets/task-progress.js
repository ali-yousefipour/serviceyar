'use strict';
/* Shared, truthful progress UI: never derive percentages from elapsed time. */
(() => {
 let sequence=0;
 const pending=new Map();
 let root, dialog, title, detail, meter, percent, returnFocus=null;
 const fa=value=>Number(value).toLocaleString('fa-IR',{maximumFractionDigits:0});
 function ensure(){
  if(root)return;
  root=document.createElement('div');
  root.className='sy-task-overlay';
  root.hidden=true;
  root.innerHTML='<section class="sy-task-progress" role="dialog" aria-modal="true" tabindex="-1" aria-labelledby="syTaskTitle" aria-describedby="syTaskDetail"><div class="sy-task-progress-heading"><span class="sy-task-progress-spinner" aria-hidden="true"></span><h2 id="syTaskTitle" data-task-title></h2><b data-task-percent hidden></b></div><p id="syTaskDetail" data-task-detail role="status" aria-live="polite"></p><progress data-task-bar max="100" aria-label="درصد پیشرفت عملیات" hidden></progress><div data-task-indeterminate class="sy-task-indeterminate" aria-hidden="true"></div></section>';
  document.body.append(root);
  dialog=root.querySelector('[role="dialog"]');
  title=root.querySelector('[data-task-title]');
  detail=root.querySelector('[data-task-detail]');
  meter=root.querySelector('[data-task-bar]');
  percent=root.querySelector('[data-task-percent]');
  root.addEventListener('keydown',event=>{
   if(root.hidden)return;
   if(event.key==='Escape'||event.key==='Tab'){event.preventDefault();dialog.focus({preventScroll:true});}
  });
 }
 function paint(){
  ensure();
  const entries=[...pending.values()].filter(t=>t.visible);
  if(!entries.length){
   if(!root.hidden){root.hidden=true;const target=returnFocus;returnFocus=null;if(target?.isConnected)requestAnimationFrame(()=>target.focus?.({preventScroll:true}));}
   return;
  }
  const task=entries[entries.length-1];
  if(root.hidden){const active=document.activeElement;returnFocus=active&&active!==document.body?active:null;root.hidden=false;dialog.focus({preventScroll:true});}
  title.textContent=task.label;
  detail.textContent=task.detail||'در حال پردازش درخواست…';
  const measured=Number.isFinite(task.progress);
  meter.hidden=!measured;
  root.querySelector('[data-task-indeterminate]').hidden=measured;
  percent.hidden=!measured;
  if(measured){meter.value=Math.max(0,Math.min(100,task.progress));percent.textContent=fa(Math.round(meter.value))+'٪';}
 }
 function begin(label,options={}){
  const id=++sequence;
  const task={label:String(label||'در حال دریافت اطلاعات…'),detail:'',progress:null,visible:false,timer:null};
  pending.set(id,task);
  task.timer=setTimeout(()=>{if(pending.has(id)){task.visible=true;paint();}},options.immediate?0:250);
  return {
   update({label:nextLabel,detail:nextDetail,percent:nextPercent}={}){
    if(!pending.has(id))return;
    if(nextLabel!==undefined)task.label=String(nextLabel);
    if(nextDetail!==undefined)task.detail=String(nextDetail);
    if(nextPercent===null)task.progress=null;
    else if(typeof nextPercent==='number'&&Number.isFinite(nextPercent))task.progress=Math.max(0,Math.min(100,nextPercent));
    paint();
   },
   finish(){clearTimeout(task.timer);pending.delete(id);paint();}
  };
 }
 async function track(promise,label){
  const task=begin(label);
  try{return await promise;}finally{task.finish();}
 }
 // Content-Length is the only supported download percentage source. When it is
 // unavailable or transformed by compression, retain an indeterminate bar.
 async function download(url,filename,options={}){
  const task=begin('دریافت و آماده‌سازی فایل',{immediate:true});
  try{
   task.update({detail:'در انتظار پاسخ سرور و تولید فایل…'});
   const response=await fetch(url,{credentials:'same-origin',...options});
   const type=response.headers.get('content-type')||'';
   if(!response.ok||type.includes('application/json')){
    const data=await response.json().catch(()=>({}));
    throw new Error(data?.error?.message||'ساخت یا دریافت فایل ناموفق بود.');
   }
   const length=Number(response.headers.get('content-length'));
   const measurable=Number.isSafeInteger(length)&&length>0&&!response.headers.get('content-encoding');
   let blob;
   if(response.body&&typeof response.body.getReader==='function'){
    const reader=response.body.getReader(),chunks=[];
    let received=0;
    while(true){
     const {done,value}=await reader.read();
     if(done)break;
     chunks.push(value);received+=value.byteLength;
     task.update({detail:'دریافت '+fa(received)+' بایت'+(measurable?' از '+fa(length)+' بایت':'')+'…',percent:measurable?Math.min(99,received/length*100):null});
    }
    blob=new Blob(chunks,{type:type||'application/octet-stream'});
   }else{
    task.update({detail:'در حال دریافت فایل…',percent:null});
    blob=await response.blob();
   }
   if(!blob.size)throw new Error('فایل دریافت‌شده خالی است.');
   task.update({detail:'فایل آماده دریافت است.',percent:100});
   const objectUrl=URL.createObjectURL(blob);
   try{
    const anchor=document.createElement('a');
    anchor.href=objectUrl;anchor.download=filename||'report.xlsx';
    document.body.append(anchor);anchor.click();anchor.remove();
   }finally{setTimeout(()=>URL.revokeObjectURL(objectUrl),60000);}
   return blob.size;
  }finally{task.finish();}
 }
 // XMLHttpRequest exposes actual uploaded bytes. Server-side validation and
 // processing have no known duration and return to indeterminate progress.
 function upload(url,body,{headers={},method='POST'}={}){
  const task=begin('ارسال و اعتبارسنجی فایل',{immediate:true});
  task.update({detail:'در حال ارسال اطلاعات به سرور…'});
  return new Promise((resolve,reject)=>{
   const xhr=new XMLHttpRequest();
   xhr.open(method,url,true);
   xhr.withCredentials=true;
   xhr.setRequestHeader('Accept','application/json');
   for(const [key,value] of Object.entries(headers))xhr.setRequestHeader(key,value);
   xhr.upload.onprogress=event=>{
    if(event.lengthComputable&&event.total>0){
     task.update({detail:'ارسال '+fa(event.loaded)+' از '+fa(event.total)+' بایت…',percent:Math.min(99,event.loaded/event.total*100)});
    }else task.update({detail:'در حال ارسال فایل…',percent:null});
   };
   xhr.upload.onload=()=>task.update({detail:'فایل ارسال شد؛ در انتظار پردازش سرور…',percent:null});
   xhr.onerror=()=>{task.finish();reject(new Error('ارتباط با سرور هنگام بارگذاری قطع شد.'));};
   xhr.ontimeout=()=>{task.finish();reject(new Error('مهلت بارگذاری پایان یافت.'));};
   xhr.onabort=()=>{task.finish();reject(new Error('بارگذاری لغو شد.'));};
   xhr.onload=()=>{
    task.finish();
    let data={};try{data=JSON.parse(xhr.responseText);}catch(_){}
    if(xhr.status<200||xhr.status>=300||!data.ok){
     reject(new Error(data?.error?.message||'بارگذاری یا پردازش فایل ناموفق بود.'));
    }else resolve(data);
   };
   xhr.send(body);
  });
 }
 window.ServiceYarLoading={begin,track,download,upload};
})();
