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
const html = `<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>راهنمای سامانه سرویس‌یار</title><link rel="stylesheet" href="guide.css"><script src="guide.js" defer></script></head><body><a class="skip" href="#chapters">رفتن به راهنما</a><main><header><h1>راهنمای سامانه سرویس‌یار</h1><p>آموزش تصویری امکانات سامانه · نسخه ${escape(data.date)}</p><a href="../assets/serviceyar-guide.pdf" target="_blank" rel="noopener">مشاهده PDF قابل جست‌وجو</a><a href="../assets/serviceyar-guide.pdf" download>دانلود راهنمای PDF</a><a href="../#dashboard">بازگشت به سامانه</a></header><section class="search" aria-label="جست‌وجوی راهنما"><label for="guideSearch">جست‌وجو در متن راهنما</label><div><input id="guideSearch" type="search" placeholder="مثلاً اقساط یا ثبت سند حقوق" autocomplete="off"><button id="guideClear" type="button">پاک کردن جست‌وجو</button></div><p id="guideStatus" role="status" aria-live="polite">همه بخش‌های راهنما نمایش داده می‌شوند.</p></section><nav aria-label="فهرست راهنما">${data.chapters.map((c) => `<a href="#${escape(c.id)}">${escape(c.title)}</a>`).join("")}</nav><div id="chapters">${data.chapters.map((c) => `<article id="${escape(c.id)}"><h2>${escape(c.title)}</h2><ol>${c.steps.map((s) => `<li>${escape(s)}</li>`).join("")}</ol>${c.image ? `<figure><a href="${escape(c.image)}" target="_blank" rel="noopener"><img loading="lazy" src="${escape(c.image)}" alt="${escape(c.title)}"></a><figcaption>برای دیدن جزئیات، تصویر را باز کنید.</figcaption></figure>` : ""}<p class="note">${escape(c.note)}</p></article>`).join("")}</div></main></body></html>\n`;
const manifest = {
  inputs: Object.fromEntries(inputs.map((p) => [p, hash(p)])),
  pdf: hash("frontend/assets/serviceyar-guide.pdf"),
};
const target = "frontend/guide/index.html",
  stamp = "docs/user-guide/build-manifest.json";
if (process.argv.includes("--check")) {
  if (
    read(target).toString() !== html ||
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
  fs.writeFileSync(
    path.join(root, stamp),
    JSON.stringify(manifest, null, 2) + "\n",
  );
  console.log(
    "Built searchable user guide: " + data.chapters.length + " chapters.",
  );
}
