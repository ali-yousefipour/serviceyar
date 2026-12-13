(function (root) {
  'use strict';
  const stop = new Set('از به در با و یا را رو این آن برای یک که من ما شما خود چگونه چطور چجوری چه کجا می میتوانم کنم کنیم کنید کند کرد چگونه اش لطفا میخوام میخواهم باید کار کردن بده بدهم بدهیم بگو راهنمایی راهنما سامانه سرویس یار لطفاً آیا اگر جستجو مشاهده بررسی مدیریت پیگیری انجام'.split(' '));
  const aliases = {
    قسط: 'اقساط', قسطبندی: 'اقساط', اقساطی: 'اقساط', پیشپرداختها: 'پیشپرداخت', ماشین: 'خودرو', اتومبیل: 'خودرو', اتومبیلها: 'خودرو',
    دستمزد: 'حقوق', حقوقی: 'حقوق', حقوقم: 'حقوق', حقوقها: 'حقوق', دانشاموزان: 'دانشاموز', دانشاموزها: 'دانشاموز', دانشآموز: 'دانشاموز', رانندگان: 'راننده', رانندها: 'راننده', رانندم: 'راننده',
    مدارس: 'مدرسه', مدرسها: 'مدرسه', خودروها: 'خودرو', خودروی: 'خودرو', فاکتورها: 'فاکتور', تخفیفات: 'تخفیف',
    افزودن: 'ثبت', اضافه: 'ثبت', ایجاد: 'ثبت', بسازم: 'ثبت', ساخت: 'ثبت', تعریف: 'ثبت', جدید: 'ثبت', ثبتنام: 'ثبت', واردکردن: 'ثبت',
    جستوجو: 'جستجو', پیداکردن: 'جستجو', پیدا: 'جستجو', جستجوی: 'جستجو', بیابم: 'جستجو', تغییر: 'اصلاح', ویرایش: 'اصلاح', درستکردن: 'اصلاح',
    کیلومتر: 'مسافت', مسافتها: 'مسافت', غایب: 'غیبت', غیبتها: 'غیبت', تعطیلات: 'تعطیلی',
    csv: 'اکسل', excel: 'اکسل', ورودگروهی: 'اکسل', ایمپورت: 'اکسل', پرداختی: 'پرداخت',
    واریز: 'پرداخت', واریزی: 'پرداخت', دریافتی: 'دریافت', بدهکاران: 'بدهی', بدهکار: 'بدهی', طلبکار: 'بستانکار', رمزم: 'رمز',
    گذرواژه: 'رمز', یوزر: 'کاربر', کاربران: 'کاربر', اپراتور: 'کاربر', تصویری: 'تصویر', عکس: 'تصویر', شهریه: 'هزینه', کرایه: 'هزینه', مبلغ: 'هزینه',
    غیاب: 'غیبت', غایبین: 'غیبت', پروندهها: 'پرونده', قراردادها: 'قرارداد', سرویسها: 'سرویس',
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
    return [...new Set(normalize(value).split(' ').filter(x => x && !stop.has(x)).map(x => aliases[x] || x).filter(x => !stop.has(x)))];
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
    const titleFrequencies = new Map(query.map(word => [word, records.filter(r => r.title.includes(word)).length]));
    const importance = new Map(query.map(word => [word, 1 + Math.log(1 + records.length / (1 + titleFrequencies.get(word)))]));
    const totalImportance = [...importance.values()].reduce((sum, value) => sum + value, 0);
    const minimumCoverage = query.length >= 3 ? 0.62 : 0.5;
    if (query.length === 1) {
      const titleFrequency = records.filter(r => r.title.includes(query[0])).length;
      if (titleFrequency > 6) return [];
    }
    return records.map(r => {
      let score = 0, matched = 0, matchedImportance = 0, titleSignal = 0;
      for (const word of query) {
        const weight = r.title.includes(word) ? 5 : r.path.includes(word) ? 2 : r.body.includes(word) ? 1 : 0;
        if (weight) {
          matched++;
          matchedImportance += importance.get(word);
          score += weight * (1 + Math.log(1 + records.length / (1 + frequencies.get(word))));
          if (r.title.includes(word)) titleSignal += 3.5 * (1 + Math.log(1 + records.length / (1 + titleFrequencies.get(word))));
        }
      }
      const coverage = matchedImportance / totalImportance;
      const titleCoverage = r.title.filter(word => query.includes(word)).length / Math.max(1, r.title.length);
      const titleMatches = r.title.filter(word => query.includes(word)).length;
      const phraseBonus = query.length > 1 && titleMatches === query.length ? 7 : titleMatches > 0 ? 2 : 0;
      return { chapter: r.chapter, score: score * coverage * (0.7 + 0.3 * titleCoverage) + phraseBonus + titleSignal, coverage, matched, titleMatches };
    }).filter(r => r.matched && r.coverage >= minimumCoverage && r.score >= 3)
      .sort((a, b) => b.score - a.score || b.titleMatches - a.titleMatches || b.coverage - a.coverage).slice(0, 3);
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
