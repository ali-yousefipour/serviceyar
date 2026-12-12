function normalizeGuideText(value){return String(value).normalize('NFKC').replace(/ي/g,'ی').replace(/ك/g,'ک').replace(/[آأإ]/g,'ا').replace(/[\u200c\u200f\u200e\s]+/g,' ').trim().toLocaleLowerCase('fa');}
if(typeof document!=='undefined'){
 const search=document.getElementById('guideSearch'),chapters=[...document.querySelectorAll('article')],links=[...document.querySelectorAll('nav a')],status=document.getElementById('guideStatus');
 search.addEventListener('input',()=>{
  const words=normalizeGuideText(search.value).split(' ').filter(Boolean);let count=0;
  chapters.forEach((chapter,i)=>{const match=words.every(word=>normalizeGuideText(chapter.textContent).includes(word));chapter.hidden=!match;links[i].hidden=!match;if(match)count++;});
  status.textContent=count?'تعداد بخش‌های پیدا شده: '+new Intl.NumberFormat('fa-IR').format(count):'نتیجه‌ای پیدا نشد؛ عبارت کوتاه‌تری وارد کنید.';
 });
 document.getElementById('guideClear').onclick=()=>{search.value='';search.dispatchEvent(new Event('input'));search.focus();};
}
if(typeof module!=='undefined')module.exports={normalizeGuideText};
