# ممیزی موتور حقوق دقیق — ۱۴۰۵/۰۹/۰۹ (۳۰ نوامبر ۲۰۲۶)

## محدوده این شاخه

این شاخه عمداً **برای انتشار عملیاتی یا ادغام آماده نیست**؛ زیرا شرط لازم تبدیل سیاست پرداخت، مقایسهٔ ردیف‌به‌ردیف با ۱۲۹ رانندهٔ واقعی، به دلیل نبود دسترسی مجاز به محتوای دو فایل منبع تکمیل نشده است. هیچ مبلغ واقعی، سند تأییدشده یا فایل `TaxiFareComponents.php` دستکاری نشده است. در تمام مراحل، `main` دست‌نخورده مانده است.

### موارد تکمیل‌شده و آزمایش‌شده

- `backend/src/Domain/Math/Fraction.php` و `Math/FractionOverflowGuard.php`: حساب گویا بدون float/BCMath، محاسبات میانی با قطعات ۱۶‌بیتی تا ۱۲۸ بیت، کاهش دقیق، عدم تبدیل خودکار به float؛ اگر **خود حاصل نهایی** قابل نمایش در `int` نباشد، خطای قابل‌تشخیص صادر می‌شود.
- `backend/src/Domain/GrossResolver.php`: تشخیص ناخالص اختصاصی راننده از مؤلفه‌های خدمت، روزهای کارکرد و تخفیف `Fraction` بدون گردکردن میانی؛ شهریهٔ والدین ورودی این موتور نیست.
- `backend/src/Domain/PayrollEngine.php` و `MoneyRoundingPolicy.php`: ۳٪، ۱٪، ۷٪ و ۷٫۸٪ از یک ناخالص؛ تخصیص largest remainder فقط هنگام تسویهٔ نهایی و حفظ مجموع دقیق گروه.
- `backend/src/Domain/PayrollShadowMode.php`: مقایسهٔ کاملاً خواندنی نرخ‌های جاری/جدید، گزارش تغییر قابل‌توضیح معافیت فعلی تاکسیرانی، ثبت اختلاف ناشناخته؛ شرط `can_promote` به **همهٔ** ۱۲۹ ردیف مستند، صفر مغایرت ناشناخته و مجموع‌های قطعی وابسته است. `probeOperational` فقط مقایسهٔ ثانویه است و مجوز انتشار نمی‌دهد.
- `OperationsService.php`: فراخوانی آزمایشی و فاقد نوشتن، صرفاً در صورت `PAYROLL_ENGINE_SHADOW=true` و بدون تعارض پایه؛ ثبت لاگ بدون دادهٔ هویتی. به‌صورت پیش‌فرض خاموش است.
- `frontend/assets/operations.js`: حذف جمع‌کردن سهم‌های شهریهٔ والدین با ستون ناخالص و کسورات واقعی راننده.
- `backend/src/Reports/PayrollWorkbook.php`: حفظ ۲۱ ستون بر مبنای snapshot، بدون جمع‌کردن مبالغ نمایشی اولیا با مبلغ حقوق؛ اطلاعات سهم‌های شهریه تنها در یادداشت جداگانه آمده‌اند.
- `database/migrations/0182_payroll_policy_snapshots.sql` و `PayrollDocuments.php`: برای پیش‌نویس‌های تازه، ثبت `net_earned`، `deductible_gross`، `exempt_gross` و `policy_version`؛ تغییر اصلاحی پیش‌نویس با Audit Log و تأیید نسخه؛ اسناد قطعی قفل هستند.
- `tools/payroll-shadow-compare.php`: ابزار خط فرمان خواندنی برای اعتبارسنجی fixture معتبر، با خروجی JSON و exit code غیرصفر هنگام عدم تطبیق.
- CI در PHP 8.4 و مجموعهٔ کامل MariaDB/PHP/Node برقرار شد. آزمون تنش **مصنوعی** ۱۲۹ ردیفی فقط صحت ریاضی را می‌سنجد و مطلقاً جایگزین شواهد حقوق ۱۲۹ راننده نیست.

### وضعیت ۱۱ فاز

| فاز | وضعیت | توضیح |
| --- | --- | --- |
| ۱. Fraction | تکمیلِ بازهٔ قابل‌نمایش `int64` | واسط Fraction همچنان int64 است؛ حاصل خارج از دامنه صریحاً رد می‌شود. |
| ۲. PayrollEngine / MoneyRoundingPolicy | موفق | واحد و ۴۵ ردیف و ۱۲۹ ردیف **مصنوعی** آزموده شد. |
| ۳. GrossResolver | موفق | صفر، نرخ روزانه کسری، تخفیف و ورودی نامعتبر آزموده شد. |
| ۴. اتصال پرداخت نهایی OperationsService | متوقف توسط گیت | فقط اتصال خواندنی shadow انجام شده؛ مسیر واقعی هنوز قدیمی است. |
| ۵. Shadow Mode روی ۱۲۹ راننده واقعی | **مسدود** | داده‌های منبع معتبر و قابل‌خواندن در محیط اجرا موجود نیست. |
| ۶. حذف معافیت تاکسیرانی | **اجرا نشد (عمداً)** | مشروط به موفقیت فاز ۵؛ هیچ کسر جدیدی در محیط عملیاتی فعال نشده است. |
| ۷. PayrollDocuments | بخشی تکمیل | Snapshot نسخه‌دار پیش‌نویس و قفل و بررسی قبل از تأیید، اما موتور جدید هنوز فعال نیست. |
| ۸. حذف تورم نمایشی | موفق | ستون‌های سایت و Excel از مبالغ ثبت‌شده بدون اضافه‌کردن سهم شهریه تولید می‌شوند. |
| ۹. MonthlyStatements | متوقف توسط گیت | منطق تسویهٔ رسمی بدون شواهد ۱۲۹ راننده تغییر نکرده است. |
| ۱۰. اعتبارسنجی ۱۲۹ واقعی | **مسدود** | فقط تنش مصنوعی با مجموع‌های کنترلی انجام شده است. |
| ۱۱. PR | پیش‌نویس | ادغام و استقرار مجاز نیست؛ پیش‌نویس‌های جدید قابل اصلاح و اسناد قطعی قفل هستند. |

### منابع داده و مانع غیرقابل‌دورزدن

دو فایل قدیمی `payroll-draft-8.xlsx` و `payroll-draft-8-1.xlsx` در Library شناسایی شدند؛ اما دریافت **بایت‌های اصلی** با ابزار فایل ناموفق بود (`This Project file does not have an authorized raw-byte materialization path`). بدون این محتوا نمی‌توان `tests/fixtures/payroll-129-drivers.json` را به‌صورت واقعی ایجاد کرد یا برابری ۱۲۹ ردیف را تأیید نمود. ساخت اعداد ساختگی برای «عبور از تست» اکیداً ممنوع است.

برای تکمیل گیت، دو فایل واقعی باید در محیط دارای دسترسی به byte stream قرار گیرند؛ سپس fixture با شناسه راننده، مبنای ناخالص و کسر و خالص مرجع هر ردیف استخراج و صورت‌جلسهٔ کنترل شود:

```bash
php tools/payroll-shadow-compare.php tests/fixtures/payroll-129-drivers.json > /tmp/payroll-shadow-129.json
```

پیش از فعال‌سازی روی داده واقعی، تطبیق «ناخالص ۱۳٬۳۹۰٬۷۱۴٬۰۴۵»، «کسورات ۲٬۵۱۷٬۴۵۴٬۲۴۰»، «خالص ۱۰٬۸۷۳٬۲۵۹٬۸۰۵»، نرخ ۱۸٫۸٪، **صفر مغایرت غیرمنتظره** و استقلال تعرفهٔ والدین باید تأیید شود.

### قواعد انتشار و ایمنی

1. تا گیت واقعی موفق نشده، `PAYROLL_ENGINE_SHADOW=false` بماند و فاز ۶ و ۹ اجرا نشود.
2. نخست میگریشن `0182` را با پشتیبان معتبر و بررسی نسخهٔ پایگاه داده در محیط آزمایشی نصب کنید؛ تغییرات این شاخه مستقیماً روی هاست اعمال نشده است.
3. نمونهٔ ۱۲۹ ردیفی تولیدشده در آزمون، **ساختگی و فاقد هویت فردی** است؛ هرگز به‌عنوان فایل حقوق واقعی به کار نرود.
4. اسناد قطعی، پرداخت‌ها و نرخ‌های رسمی فعلی ثابت بمانند. صدور و تأیید هر سند باید با policy_version و snapshot سازگار باشد.
5. بعد از گیت، اتصال موتور جدید به OperationsService، MonthlyStatements و snapshot و گزارش نهایی باید در PR مستقل یا ادامهٔ همین شاخه با آزمون‌های یکپارچگی و مقایسهٔ دادهٔ واقعی انجام شود.

## کشف جدید از سه خروجی واقعی ارائه‌شده در ۳۰ نوامبر ۲۰۲۶

کاربر سه فایل Excel `فایل قدیم.xlsx`، `فایل جدید.xlsx` و `محاسبه درست در ستون اخر.xlsx` را در گفتگو ارائه کرد. هر سه شامل ۱۲۹ ردیف حقوق شرکت آرتا نوین یزدان خراسان در آبان ۱۴۰۵ هستند. **هر سه فایل از منظر ستون‌های مالی اصلی همان اعداد قبلی را دارند**؛ در فایل سوم ستون جدید آخر، کسر صحیح ۱۸٫۸٪ را از ناخالص ستون G نشان می‌دهد.

| کنترل تجمعی ریال | خروجی قدیم و جدید | محاسبه مورد انتظار ستون آخر |
| --- | ---: | ---: |
| ناخالص نمایش‌داده‌شده، G | ۱۳٬۳۹۰٬۷۱۴٬۰۴۵ | ۱۳٬۳۹۰٬۷۱۴٬۰۴۵ |
| جمع کسورات، L | ۲٬۲۱۱٬۹۶۴٬۰۴۵ | ۲٬۵۱۷٬۴۵۴٬۲۴۰ |
| خالص، M | ۱۱٬۱۷۸٬۷۵۰٬۰۰۰ | ۱۰٬۸۷۳٬۲۵۹٬۸۰۵ |
| اختلاف خالص | — | ۳۰۵٬۴۹۰٬۱۹۵ |

نمونهٔ ردیف اول: ناخالص ستون G برابر ۶۷٬۶۸۱٬۹۳۲، کسورات ثبت‌شده ۱۱٬۴۳۱٬۹۳۲ و خالص فعلی ۵۶٬۲۵۰٬۰۰۰ است؛ در ستون مرجع کسر ۱۲٬۷۲۴٬۲۰۳٫۲۱۶ از ۱۸٫۸٪ ناخالص آمده و خروجی ریالیِ مقصد ۱۲٬۷۲۴٬۲۰۳ کسر و ۵۴٬۹۵۷٬۷۲۹ خالص است.

یک Fixture پاکسازی‌شده با **شناسه صرفاً ردیف Excel** در `tests/fixtures/payroll-129-rows-anonymized.json` ثبت شد. این fixture هیچ نام، شماره ملی، شماره حساب، شبا یا شناسهٔ واقعی `drivers.id` ندارد؛ هم مقدار پیشین و هم مبنای هدف را بازتولید می‌کند. محاسبات ۴ جزء کسور با تخصیص کنترل‌شدهٔ بزرگ‌ترین باقیمانده، به جمع ریالی هدف می‌رسد و تست Shadow Mode موفق است. از آنجا که منبع `fee_source` هر ردیف و اتصال شناسه‌های ردیف به `drivers.id` هنوز در دیتابیس احراز نشده است، `can_promote=false` باقی می‌ماند.

**نکتهٔ ریشه‌ای:** ستون G سند خروجی سابق با افزودن اجزای نرخ‌نامه والدین به `earned` تشکیل شده بود، در حالی که کسورات واقعی روی `earned` دیگری ثبت شده‌اند. تفاوت دو مبنا و روشن‌نبودن مبنای قراردادی ۱۲۹ راننده، علت عدم انطباق خروجی است. بدون تعیین دقیق اینکه پایه مورد تأیید ۶۷٬۶۸۱٬۹۳۲ یا ۵۶٬۲۵۰٬۰۰۰ ریال است، جایگزینی خودکار `driver_base_monthly` با اطلاعات شهریه می‌تواند منجر به سند مالی خلاف قرارداد شود. نتیجهٔ این بررسی صرفاً به معنای تأیید **محاسبهٔ ریاضی مورد درخواست روی ستون G** است، نه اعتبار مستقل قراردادی این ستون.

**تغییر عملیاتی مجاز فعلاً:** فقط پیش‌نمایش و گزارش تطبیق، نه حذف معافیت قدیمی، تغییر سند تاییدشده، یا بازنویسی driver_work. مسیر فعال‌سازی نیازمند تطبیق `national_code` فایل با راننده واقعی در محیط امن و تأیید سند مبنا است.

---

## آزمون‌های خودکار

- `.github/workflows/payroll-gross-policy.yml` — PHP 8.4، تست‌های حساب گویا، shadow و UI/XLSX.
- `.github/workflows/ci.yml` — PHP 8.2، تست‌های مالی، گردش اسناد، endpointها و MariaDB روی شاخه توسعه.
- `tests/payroll-gross-policy.php`: ۴۵ ردیف، ۱۲۹ ردیف مصنوعی، کنترل مجموع و الگوریتم ۱۲۸بیتی.
- `tests/payroll-shadow-policy.php`: توقف انتشار با داده‌های ناقص یا مغایر.
- `tests/payroll-snapshot-display-contract.cjs`: عدم تورم نمایشی، ۲۱ ستون Excel، provenance و قفل اسناد.
- `tests/transport-integration.php` و `tests/xlsx-writer.php`: Snapshot قابل‌ممیزی، قفل سند قطعی و صحت ستون‌های فایل.

**دقت ادعا:** موفقیت تست‌ها اثبات سلامت کد و دادهٔ مصنوعی است؛ صحت ۱۲۹ ردیف واقعی و ایمنی فعال‌سازی در محیط عملیاتی هنوز تأیید نشده است.

## Follow-up: read-only production export of draft 9

- Source: user-provided SQL export, agency 1, 2026-10-23 through 2026-11-21. No raw identifiers or source export are committed.
- 129 document lines, 164 service snapshots, 634 member snapshots, all taxi source; 10 zero-earning drivers. Posted driver share and salary each 11,178,750,000 IRR; posted deductions zero. Service and member totals independently equal the document gross.
- 617 members have tariff disclosure; 17 across three positive-earning drivers lack it. Verified tariff shares: driver 10,860,625,000 IRR; parent 13,072,589,045 IRR. The historical report bridge adds 2,211,964,045 IRR, reproducing displayed gross 13,390,714,045 IRR. For the three incomplete drivers the original report left the driver share unchanged. This is NOT independent proof of gross contractual salary.
- Financial pairs in database export order and anonymized Excel fixture have matching FNV-1a checksums (a9c8d8aa ordered, 90c58cb4 sorted); four rows have non-unique name sort keys. Do not use row position alone as legal identity proof.
- 114 contract reference records for 109 distinct drivers (108 distinct active). These contain contract totals and dates, not a verified monthly contractual gross. Existing paid amounts total 9,148,958,806 IRR; do not automatically post the Excel target as a new bank payment.
- The requested 18.8% scenario is valid arithmetic on the reconstructed historical display basis, not verified contractual payroll. Keep the old source-aware treatment until an authorized basis has been explicitly recorded per affected driver, including missing evidence. No approved documents or production data modified.
- Operational exact whole-rial source-aware settlement is now wired in the development branch (previous sections describe its earlier shadow-only state); deployment remains blocked. Latest CI issue: two standalone tests must load new engine dependencies, addressed in this commit.

## Explicit period-authorized policy implementation

Migration 0183 adds a period-scoped finance decision table; no policy is enabled by default. Approved member-level gross is compared against original earned share, member identity, service days, discount and fee source. Any changed or missing member fails closed. The batch exact engine calculates 18.8%, allocates the posted amounts to members and uses the same amounts in MonthlyStatements, draft lines and reports. Existing draft correction preview/apply can change gross and all snapshots only after validating the original report and payments; the audit includes before and after. Drafts with manually edited salary or nonzero legacy withholding are not automatically corrected by this basis transition. New authorized salaries cannot be manually overridden.

The source-specific SQL is deliberately not committed to this public repository. It is provided privately to the operator, with a disabled-by-default approval flag for the three drivers whose tariff evidence is incomplete. Activation is limited to agency 1 and the exact Aban period. No raw production driver/member identifiers are in Git. No approved document or previous payment is changed. Future periods require their own documented basis; current parent tuition is not implicitly promoted. Existing live assignments can differ from the historical snapshot, and the API intentionally refuses stale authorizations rather than substituting current rates or members.
