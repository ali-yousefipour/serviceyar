const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {answerQuestion, normalize} = require('../frontend/guide/assistant-engine.js');
const source = JSON.parse(fs.readFileSync('docs/user-guide/guide.json', 'utf8'));
const cases = [
  ['اصلاح تاریخ شروع خدمت دانش‌آموز', 'actual-service-start-review'],
  ['تاریخ ورود دانش‌آموز به سرویس را از کجا تغییر بدهم؟', 'actual-service-start-review'],
  ['چطور دانش‌آموز جدید ثبت کنم؟', 'chapter-28'],
  ['چجوری دانش اموز اضافه کنم', 'chapter-28'],
  ['چطور پیش‌پرداخت و اقساط تنظیم کنم؟', 'chapter-54'],
  ['قسط بندی', 'chapter-54'],
  ['اقساط', 'chapter-54'],
  ['چطور مسافت دانش‌آموز را اصلاح کنم؟', 'student-distance'],
  ['چطور حقوق راننده را محاسبه کنم؟', 'chapter-40'],
  ['چطور فقط مسیر برگشت دانش‌آموز را به راننده دیگری منتقل کنم؟', 'chapter-35'],
  ['انتقال کامل دانش‌آموز بعد از لغو سرویس راننده', 'chapter-35'],
  ['راننده رفت و برگشت دانش‌آموز فرق دارد', 'chapter-35'],
  ['چطور راننده جدید ثبت کنم؟', 'chapter-74'],
  ['چطور شیفت مدرسه را تنظیم کنم؟', 'chapter-20'],
  ['چگونه فایل اکسل دانش‌آموزان را وارد کنم؟', 'chapter-55'],
  ['پیش پرداخت و برنامه قسط دانش آموز', 'chapter-54'],
  ['افزودن اتومبیل جدید', 'chapter-67'],
  ['ثبت نام راننده و اتصال ماشین', 'chapter-74'],
  ['مشاهده بدهی دانش آموزان', 'chapter-51'],
  ['پیدا کردن فاکتور دانش آموز', 'chapter-49'],
  ['فایل اکسل دانش آموزها', 'chapter-55'],
  ['ماشین اضافه کنم', 'chapter-67'],
  ['مدارک راننده', 'chapter-137'],
  ['گزارش بدهکاران', 'chapter-51'],
];
for (const [question, id] of cases) {
  const result = answerQuestion(question, source.chapters);
  assert.equal(result.kind, 'answer', question);
  assert.equal(result.matches[0].chapter.id, id, question);
  assert(result.matches.every(r => source.chapters.includes(r.chapter)));
}
assert.equal(normalize('كيفيت دانش‌آموز'), normalize('کیفیت دانش آموز'));
for (const q of ['آب و هوا امروز چگونه است؟', 'برنامه نویسی پایتون', '<script>alert(1)</script>']) assert.equal(answerQuestion(q, source.chapters).kind, 'unknown', q);
for (const q of ['ثبت', 'راننده']) assert.equal(answerQuestion(q, source.chapters).kind, 'unknown', q);
for (const q of ['بدهی دانش‌آموز چقدر است؟', 'حقوق راننده چنده؟']) assert.equal(answerQuestion(q, source.chapters).kind, 'private', q);
for (const q of ['دانش آموز ثبت کن', 'حقوق راننده پرداخت کنید', 'فاکتور حذف کن']) assert.equal(answerQuestion(q, source.chapters).kind, 'action', q);
assert.equal(answerQuestion('سلام', source.chapters).kind, 'greeting');
assert.equal(answerQuestion('   ', source.chapters).kind, 'empty');
assert.equal(answerQuestion('الف'.repeat(601), source.chapters).kind, 'long');
// The deployed corpus is built from the same user-facing source, never the QA archive.
const sandbox = {window:{}};
vm.runInNewContext(fs.readFileSync('frontend/guide/assistant-data.js', 'utf8'), sandbox);
assert.deepEqual(JSON.parse(JSON.stringify(sandbox.window.ServiceYarAssistantKnowledge.chapters)), source.chapters);
const html = fs.readFileSync('frontend/guide/assistant.html','utf8');
assert(html.includes('maxlength="600"') && html.includes('role="log"'));
const ui = fs.readFileSync('frontend/guide/assistant-ui.js','utf8');
assert.doesNotMatch(ui, /innerHTML|fetch\(|XMLHttpRequest|localStorage|sessionStorage|sendBeacon/);
assert(fs.readFileSync('frontend/assets/operations.js','utf8').includes("assistantLink.href='/guide/assistant.html'"));
assert(fs.readFileSync('frontend/assets/operations.js','utf8').includes("assistantLink.addEventListener('click',event=>{const launcher=document.querySelector('.sy-assistant-launcher');if(!launcher)return;event.preventDefault();launcher.click();})"));
const widget = fs.readFileSync('frontend/guide/assistant-widget.js','utf8');
assert(widget.includes("dialog.showModal()") && widget.includes("/guide/assistant.html?embed=1"));
assert(widget.includes("new URLSearchParams(window.location.search).get('embed') === '1'"));
assert.doesNotMatch(widget, /window\.self\s*!==\s*window\.top/);
assert(fs.readFileSync('frontend/guide/assistant-widget.css','utf8').includes('.sy-assistant-launcher{position:fixed'));
assert(widget.includes('function safeImageUrl(source)') && widget.includes('imageDialog.showModal()') && widget.includes('event.source !== frame.contentWindow'));
assert(widget.includes('wheel') && widget.includes('dblclick') && widget.includes('pointermove') && widget.includes('serviceyar:image-viewer:open'));
assert(widget.includes("document.getElementById('syAccountName')") && widget.includes("type: 'serviceyar:assistant:user-name'") && widget.includes('window.location.origin'));
assert(fs.readFileSync('frontend/guide/assistant-widget.css','utf8').includes('.sy-image-viewer[open]'));
assert(ui.includes('typeAnswer(answer)') && ui.includes('نمایش کامل پاسخ'));
assert(ui.includes("event.source !== window.parent") && ui.includes("event.data?.type !== 'serviceyar:assistant:user-name'"));
assert(ui.includes('function address(text)') && ui.includes("address('پاسخ راهنمای شما')") && ui.includes("address(messages[result.kind])"));
assert(ui.includes('function followText(node)') && ui.includes('feed.scrollTop = feed.scrollHeight') && ui.includes('followText(item.node)'));
assert(ui.includes("link.dataset.syImageViewer = 'true'") && ui.includes("serviceyar:image-viewer:open") && ui.includes('window.ServiceYarImageViewer?.open'));
assert(ui.includes("element('li', (index + 1) + '. ' + step)"));
assert(ui.includes('stepPrefix + 1'));
assert(ui.includes("answer.style.display = 'none'") && ui.includes('item.reveal.forEach'));
assert(ui.indexOf("window.matchMedia('(prefers-reduced-motion: reduce)').matches") < ui.indexOf("nodes.forEach(item => { item.node.data = ''; });"));
assert(fs.readFileSync('frontend/guide/assistant.css','utf8').includes('.assistant-answer ol{padding-right:0;list-style:none}'));
assert(fs.readFileSync('frontend/index.html','utf8').includes('/guide/assistant-widget.js'));
console.log('Guide assistant: retrieval, ambiguity, privacy/action boundaries, typing modal and guide corpus passed.');
