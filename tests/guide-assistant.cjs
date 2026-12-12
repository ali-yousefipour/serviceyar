const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {answerQuestion, normalize} = require('../frontend/guide/assistant-engine.js');
const source = JSON.parse(fs.readFileSync('docs/user-guide/guide.json', 'utf8'));
const cases = [
  ['چطور دانش‌آموز جدید ثبت کنم؟', 'chapter-28'],
  ['چجوری دانش اموز اضافه کنم', 'chapter-28'],
  ['چطور پیش‌پرداخت و اقساط تنظیم کنم؟', 'chapter-54'],
  ['قسط بندی', 'chapter-54'],
  ['اقساط', 'chapter-54'],
  ['چطور مسافت دانش‌آموز را اصلاح کنم؟', 'student-distance'],
  ['چطور حقوق راننده را محاسبه کنم؟', 'chapter-40'],
  ['چطور راننده جدید ثبت کنم؟', 'chapter-74'],
  ['چطور شیفت مدرسه را تنظیم کنم؟', 'chapter-20'],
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
console.log('Guide assistant: 13 retrieval scenarios, unsupported/private/action boundaries, Persian normalization and deployed corpus passed.');
