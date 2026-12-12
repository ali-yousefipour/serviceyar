const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const cp = require("node:child_process");
const root = path.resolve(__dirname, "..");
const read = (p) => fs.readFileSync(path.join(root, p));
const hash = (p) =>
  crypto
    .createHash("sha256")
    .update(
      /\.(json|py|js|cjs|css)$/.test(p)
        ? read(p).toString("utf8").replace(/\r\n/g, "\n")
        : read(p),
    )
    .digest("hex");
const escape = (s) =>
  String(s).replace(
    /[&<>"']/g,
    (c) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[
        c
      ],
  );
const data = JSON.parse(read("docs/user-guide/guide.json"));
const images = [...new Set(data.chapters.map((c) => c.image).filter(Boolean))];
for (const name of images)
  if (!/^images\/[a-zA-Z0-9._-]+\.(png|jpg)$/.test(name))
    throw new Error("Invalid guide image path: " + name);
const inputs = [
  "docs/user-guide/guide.json",
  "scripts/build-user-guide.cjs",
  "docs/user-guide/build_pdf.py",
  "frontend/guide/guide.js",
  "frontend/guide/guide.css",
  "frontend/guide/assistant-engine.js",
  "frontend/guide/assistant-ui.js",
  "frontend/guide/assistant.css",
  "frontend/guide/assistant-widget.js",
  "frontend/guide/assistant-widget.css",
  ...images.map((p) => "frontend/guide/" + p),
];
const pdfProof = JSON.parse(read("docs/user-guide/pdf-manifest.json"));
for (const p of [
  "docs/user-guide/guide.json",
  "docs/user-guide/build_pdf.py",
  "frontend/assets/Vazirmatn-Regular.woff2",
  ...images.map((p) => "frontend/guide/" + p),
]) {
  if (pdfProof.sources[p] !== hash(p))
    throw new Error(
      "PDF source changed; rebuild with python docs/user-guide/build_pdf.py: " +
        p,
    );
}
if (pdfProof.pdf !== hash("frontend/assets/serviceyar-guide.pdf"))
  throw new Error("PDF does not match its verified source build.");
const groups = [...new Set(data.chapters.map((c) => c.group))];
const contents = groups
  .map(
    (group) =>
      `<section class="contents-group"><h3>${escape(group)}</h3>${data.chapters
        .filter((c) => c.group === group)
        .map((c) => `<a href="#${escape(c.id)}">${escape(c.title)}</a>`)
        .join("")}</section>`,
  )
  .join("");
const articles = data.chapters
  .map(
    (c) =>
      `<article id="${escape(c.id)}"><p class="eyebrow">${escape(c.group)}</p><h2>${escape(c.title)}</h2><p class="summary">${escape(c.summary)}</p><p class="route"><strong>مسیر دسترسی:</strong> <bdi>${escape(c.path)}</bdi></p><ol>${c.steps.map((s) => `<li>${escape(s)}</li>`).join("")}</ol>${c.note ? `<aside class="note"><strong>نکته کاربردی</strong><p>${escape(c.note)}</p></aside>` : ""}${c.image ? `<figure><a href="${escape(c.image)}" data-sy-image-viewer aria-label="بزرگ‌نمایی: ${escape(c.title)}"><img loading="lazy" src="${escape(c.image)}" alt="${escape(c.imageCaption)}"></a><figcaption>${escape(c.imageCaption)} · برای نمایش تمام‌صفحه و بزرگ‌نمایی، تصویر را انتخاب کنید.</figcaption></figure>` : ""}</article>`,
  )
  .join("");
const html = `<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>راهنمای کار با سامانه سرویس‌یار</title><link rel="stylesheet" href="guide.css?v=${hash("frontend/guide/guide.css").slice(0, 12)}"><link rel="stylesheet" href="assistant-widget.css?v=${hash("frontend/guide/assistant-widget.css").slice(0, 12)}"><script src="guide.js?v=${hash("frontend/guide/guide.js").slice(0, 12)}" defer></script><script src="assistant-widget.js?v=${hash("frontend/guide/assistant-widget.js").slice(0, 12)}" defer></script></head><body><a class="skip" href="#chapters">رفتن به راهنما</a><main><header><p class="eyebrow">مرجع کاربری سرویس‌یار</p><h1>راهنمای کار با سامانه</h1><p>از تشکیل پرونده و تخصیص سرویس تا پیگیری امور مالی و حقوق رانندگان</p><p class="edition">نسخه ${escape(data.date)} · ${data.chapters.length.toLocaleString("fa-IR")} آموزش کاربردی</p><a href="../assets/serviceyar-guide.pdf?v=${pdfProof.pdf.slice(0, 12)}" target="_blank" rel="noopener">مشاهده PDF قابل جست‌وجو</a><a href="../assets/serviceyar-guide.pdf?v=${pdfProof.pdf.slice(0, 12)}" download>دانلود راهنمای PDF</a><a href="assistant.html">پرسش از دستیار راهنما</a><a href="../#dashboard">بازگشت به سامانه</a></header><section class="search" aria-label="جست‌وجوی راهنما"><label for="guideSearch">چه کاری می‌خواهید انجام دهید؟</label><div><input id="guideSearch" aria-label="جست‌وجو در متن راهنما" type="search" placeholder="مثلاً ثبت دانش‌آموز، اقساط یا حقوق راننده" autocomplete="off"><button id="guideClear" type="button">پاک کردن جست‌وجو</button></div><p id="guideStatus" role="status" aria-live="polite">همه بخش‌های راهنما نمایش داده می‌شوند.</p></section><h2 class="contents-heading">فهرست آموزش‌ها</h2><nav aria-label="فهرست راهنما">${contents}</nav><div id="chapters">${articles}</div></main></body></html>\n`;
const assistantData =
  "window.ServiceYarAssistantKnowledge=" +
  JSON.stringify({ date: data.date, chapters: data.chapters }) +
  ";\n";
const knowledgeHash = crypto
  .createHash("sha256")
  .update(assistantData)
  .digest("hex")
  .slice(0, 12);
const assistantHtml = `<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="same-origin"><title>دستیار راهنمای سرویس‌یار</title><link rel="icon" href="../assets/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="assistant.css?v=${hash("frontend/guide/assistant.css").slice(0, 12)}"><link rel="stylesheet" href="assistant-widget.css?v=${hash("frontend/guide/assistant-widget.css").slice(0, 12)}"><script src="assistant-widget.js?v=${hash("frontend/guide/assistant-widget.js").slice(0, 12)}" defer></script><script src="assistant-data.js?v=${knowledgeHash}" defer></script><script src="assistant-engine.js?v=${hash("frontend/guide/assistant-engine.js").slice(0, 12)}" defer></script><script src="assistant-ui.js?v=${hash("frontend/guide/assistant-ui.js").slice(0, 12)}" defer></script></head><body><a class="skip" href="#assistantQuestion">رفتن به نوشتن سؤال</a><main class="assistant-shell"><header class="assistant-header"><div class="assistant-brand"><img src="../assets/logo.png" alt="" width="48" height="48"><div><h1>دستیار راهنما</h1><p>همراه شما در کار با سرویس‌یار</p></div></div><nav aria-label="پیوندهای دستیار"><a href="./">راهنمای کامل</a><a href="../#dashboard">بازگشت به سامانه</a></nav></header><div class="assistant-layout"><aside class="assistant-topics"><h2>از اینجا شروع کنید</h2><button type="button" data-assistant-question="چطور دانش‌آموز جدید ثبت کنم؟">ثبت دانش‌آموز</button><button type="button" data-assistant-question="چطور پیش‌پرداخت و اقساط تنظیم کنم؟">تنظیم اقساط</button><button type="button" data-assistant-question="چطور مسافت دانش‌آموز را اصلاح کنم؟">اصلاح مسافت و تعرفه</button><button type="button" data-assistant-question="چطور حقوق راننده را محاسبه کنم؟">محاسبه حقوق راننده</button><button type="button" data-assistant-question="چطور راننده جدید ثبت کنم؟">ثبت راننده</button><button type="button" data-assistant-question="چطور شیفت مدرسه را تنظیم کنم؟">تنظیم شیفت مدرسه</button><p>پرسش‌ها فقط در همین صفحه نگه داشته می‌شوند و با بستن یا تازه‌سازی آن پاک می‌شوند.</p></aside><div><section class="assistant-welcome"><span class="assistant-badge">پاسخ مستند از راهنمای سامانه</span><h2>چه کاری می‌خواهید انجام دهید؟</h2><p>پرسش‌تان را بنویسید تا مسیر و مراحل کار را ببینید.</p><p>این دستیار اطلاعات پرونده‌ها را نمی‌بیند و عملیات ثبت یا پرداخت انجام نمی‌دهد.</p></section><div id="assistantFeed" role="log" aria-label="گفتگو با دستیار راهنما" aria-live="off" aria-relevant="additions"></div><form id="assistantForm" class="assistant-composer"><label for="assistantQuestion">سؤال شما</label><textarea id="assistantQuestion" name="question" rows="3" maxlength="600" placeholder="مثلاً چطور برنامه اقساط تنظیم کنم؟" aria-describedby="assistantPrivacy assistantStatus"></textarea><div class="assistant-controls"><button type="submit" class="primary">پیدا کردن پاسخ</button><button type="button" id="assistantClear">پاک کردن گفتگو</button></div><small id="assistantPrivacy">نام، رمز و اطلاعات خصوصی را در پرسش ننویسید. در پنجرهٔ سامانه، نام نمایشی حساب فقط برای خطاب پاسخ استفاده می‌شود و ذخیره نمی‌شود.</small><p id="assistantStatus" class="assistant-status" role="status" aria-live="polite"></p></form><noscript><p>برای استفاده از دستیار، JavaScript مرورگر را فعال کنید یا <a href="./">راهنمای کامل</a> را بخوانید.</p></noscript></div></div></main></body></html>\n`;
const assistantOutputs = {
  "frontend/guide/assistant.html": assistantHtml,
  "frontend/guide/assistant-data.js": assistantData,
};
const manifest = {
  inputs: Object.fromEntries(inputs.map((p) => [p, hash(p)])),
  pdf: hash("frontend/assets/serviceyar-guide.pdf"),
};
const target = "frontend/guide/index.html",
  stamp = "docs/user-guide/build-manifest.json";
if (process.argv.includes("--check")) {
  if (
    read(target).toString() !== html ||
    Object.entries(assistantOutputs).some(
      ([p, content]) => read(p).toString() !== content,
    ) ||
    JSON.stringify(JSON.parse(read(stamp))) !== JSON.stringify(manifest)
  )
    throw new Error(
      "Guide is stale. Update guide.json/images, run python docs/user-guide/build_pdf.py and node scripts/build-user-guide.cjs.",
    );
  const base = process.argv[process.argv.indexOf("--check") + 1];
  if (base) {
    const git = (...args) =>
      cp
        .execFileSync("git", args, { cwd: root, encoding: "utf8" })
        .trim()
        .split(/\r?\n/);
    const changed = [
      ...git("diff", "--name-only", base + "...HEAD"),
      ...git("diff", "--name-only", "HEAD"),
      ...git(
        "ls-files",
        "--others",
        "--exclude-standard",
        "docs/user-guide/guide.json",
      ),
    ];
    const behavior = changed.some(
      (p) =>
        /^frontend\/assets\/.*\.(js|css)$/.test(p) ||
        /^frontend\/guide\/assistant(?:-(?:engine|ui))?\.(js|css)$/.test(p) ||
        /^frontend\/(index|portal)\.html$/.test(p) ||
        /^backend\/src\/(Domain|Payroll|Reports|Http|Auth)\//.test(p),
    );
    if (behavior && !changed.includes("docs/user-guide/guide.json"))
      throw new Error(
        "Application items changed: update docs/user-guide/guide.json with the affected instructions, evidence and review date.",
      );
  }
  console.log("User guide: source, images, HTML and PDF provenance verified.");
} else {
  fs.writeFileSync(path.join(root, target), html);
  for (const [p, content] of Object.entries(assistantOutputs))
    fs.writeFileSync(path.join(root, p), content);
  fs.writeFileSync(
    path.join(root, stamp),
    JSON.stringify(manifest, null, 2) + "\n",
  );
  console.log(
    "Built searchable user guide: " + data.chapters.length + " chapters.",
  );
}
