(function (root) {
  'use strict';
  const stop = new Set('از به در با و یا را رو این آن برای یک که من ما شما خود چگونه چطور چجوری چه کجا می میتوانم کنم کنیم کنم؟ است هست هستم میشود شود لطفا میخوام میخواهم باید کار کردن کنم کردن بده بگو راهنمایی راهنما سامانه سرویس یار'.split(' '));
  const aliases = {
    قسط: 'اقساط', قسطبندی: 'اقساط', اقساطی: 'اقساط', ماشین: 'خودرو', اتومبیل: 'خودرو',
    دستمزد: 'حقوق', حقوقی: 'حقوق', دانشاموزان: 'دانشاموز', دانشاموزها: 'دانشاموز', رانندگان: 'راننده', رانندها: 'راننده',
    مدارس: 'مدرسه', مدرسها: 'مدرسه', خودروها: 'خودرو', خودروی: 'خودرو', فاکتورها: 'فاکتور', تخفیفات: 'تخفیف',
    افزودن: 'ثبت', اضافه: 'ثبت', ایجاد: 'ثبت', تعریف: 'ثبت', جدید: 'ثبت', ثبتنام: 'ثبت',
    جستوجو: 'جستجو', پیدا: 'جستجو', جستجوی: 'جستجو', تغییر: 'اصلاح', ویرایش: 'اصلاح',
    کیلومتر: 'مسافت', مسافتها: 'مسافت', غایب: 'غیبت', غیبتها: 'غیبت', تعطیلات: 'تعطیلی',
    csv: 'اکسل', excel: 'اکسل', ورودگروهی: 'اکسل', ایمپورت: 'اکسل', پرداختی: 'پرداخت',
    واریز: 'پرداخت', دریافتی: 'دریافت', بدهکاران: 'بدهی', بدهکار: 'بدهی', رمزم: 'رمز',
    گذرواژه: 'رمز', یوزر: 'کاربر', کاربران: 'کاربر', اپراتور: 'کاربر', تصویری: 'تصویر'
  };
  function normalize(value) {
    return String(value || '').normalize('NFKC').toLocaleLowerCase('fa')
      .replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[آأإ]/g, 'ا')
      .replace(/[\u200c\u200e\u200f]/g, ' ').replace(/[ًٌٍَُِّْ]/g, '')
      .replace(/دانش\s*اموز/g, 'دانشاموز').replace(/ثبت\s*نام/g, 'ثبتنام')
      .replace(/قسط\s*بندی/g, 'قسطبندی')
      .replace(/پیش\s*پرداخت/g, 'پیشپرداخت').replace(/جست\s*و\s*جو/g, 'جستجو')
      .replace(/[۰-۹]/g, d => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)))
      .replace(/[^\p{L}\p{N}\s]/gu, ' ').replace(/\s+/g, ' ').trim();
  }
  function tokens(value) {
    return [...new Set(normalize(value).split(' ').filter(x => x && !stop.has(x)).map(x => aliases[x] || x))];
  }
  function searchKnowledge(question, chapters) {
    const query = tokens(question);
    if (!query.length) return [];
    const records = chapters.map(chapter => ({ chapter,
      title: tokens(chapter.title),
      path: tokens(chapter.path),
      body: tokens([chapter.summary, ...chapter.steps, chapter.note].join(' '))
    }));
    const frequencies = new Map(query.map(word => [word, records.filter(r => [...r.title, ...r.path, ...r.body].includes(word)).length]));
    return records.map(r => {
      let score = 0, matched = 0;
      for (const word of query) {
        const weight = r.title.includes(word) ? 5 : r.path.includes(word) ? 2 : r.body.includes(word) ? 1 : 0;
        if (weight) {
          matched++;
          score += weight * (1 + Math.log(1 + records.length / (1 + frequencies.get(word))));
        }
      }
      const coverage = matched / query.length;
      const titleCoverage = r.title.filter(word => query.includes(word)).length / Math.max(1, r.title.length);
      return { chapter: r.chapter, score: score * coverage * (0.7 + 0.3 * titleCoverage), coverage, matched };
    }).filter(r => r.matched && r.coverage >= 0.5 && r.score >= 3)
      .sort((a, b) => b.score - a.score).slice(0, 3);
  }
  function answerQuestion(question, chapters) {
    const text = normalize(question);
    if (!text) return { kind: 'empty', matches: [] };
    if (String(question).length > 600) return { kind: 'long', matches: [] };
    if (/^(سلام|درود|سلام وقت بخیر|سلام خوبی|ممنون|متشکرم)$/.test(text)) return { kind: 'greeting', matches: [] };
    const matches = searchKnowledge(question, chapters);
    if (/(ثبت|حذف|واریز|پرداخت|تایید|تسویه|انتقال|اصلاح)\s+(کن|بکن|کنید|بده)(?:\s|$)/u.test(text)) return { kind: 'action', matches };
    if (/(بدهی|مانده|حقوق|موجودی|شماره حساب|کد ملی)/.test(text) && /(چقدر|چنده|چند است|چند ریال|حساب من|حسابم)/.test(text) && !/(چطور|چگونه|چجوری|محاسبه|مشاهده|گزارش)/.test(text)) return { kind: 'private', matches };
    return { kind: matches.length ? 'answer' : 'unknown', matches };
  }
  const api = { normalize, tokens, searchKnowledge, answerQuestion };
  if (typeof module !== 'undefined') module.exports = api;
  else root.ServiceYarGuideAssistant = api;
})(typeof window !== 'undefined' ? window : this);
