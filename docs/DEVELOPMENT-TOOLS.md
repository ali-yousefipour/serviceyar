# ابزارهای توسعه و Codex سرویس‌یار

## نصب تکرارپذیر
PHP 8.2+ با افزونه‌های PDO MySQL، zip، dom، mbstring، zlib، gd، exif، curl و soap؛ Node 22.13+ و Composer 2 لازم‌اند. نصب PHP ویندوز از https://windows.php.net/download/ و Composer از https://getcomposer.org/download/ با بررسی checksum انجام شود.

```sh
composer install --no-interaction --prefer-dist --no-plugins --no-scripts
npm ci --ignore-scripts
node scripts/check-quality
composer audit --locked
npm audit --audit-level=moderate
```

وابستگی‌ها فقط توسعه‌ای هستند؛ autoloader و کد اجرایی پروژه تغییر نکرده‌اند. PHPUnit اضافه نشده: تست واقعی پروژه فایل‌های PHP و Node اجرایی است. نسخه دقیق ابزارها در composer.lock و package-lock.json ثبت می‌شود. نصب مجدد ابزارهای موجود یا افزودن MCP دیتابیس ضروری نیست.

## فرمان‌ها
همه فرمان‌ها با Node در Windows/Linux اجرا می‌شوند؛ از ریشه مخزن و با PHP در PATH:

| فرمان | کاربرد |
| --- | --- |
| `node scripts/check-quality [base]` | syntax تمام PHP و JS، PHPStan، سبک PHP به صورت dry-run، ESLint/Prettier ابزارها، ساختار مهارت‌ها و رگرسیون مالی/API |
| `node scripts/test-financial` | Fixtureهای مستقل حقوق، کسورات، خالص، تاریخ مؤثر، کلاس خودرو، تخفیف، قرارداد، صورتحساب و Excel |
| `node scripts/test-changed [base]` | Diff نسبت به merge-base به‌همراه تغییرات محلی؛ تست مستقیم و برای تغییرات مشترک مجموعه مالی و API |
| `node scripts/check-migrations [base]` | شماره/نام یکتای Migration و گزارش تغییرات؛ هیچ SQL اجرا نمی‌کند |
| `node scripts/audit-sql` | موجودی آفلاین SQL در `.cache/devtools/sql-inventory.json` |
| `node scripts/audit-sql --plan explain.json` | خلاصه JSON خروجی MySQL/MariaDB EXPLAIN؛ نوع دسترسی، index، تخمین ردیف و full scan |
| `node scripts/verify-api-contracts` | قراردادهای ایستا API، شرکت، نقش، CSRF، حقوق و کلاینت‌ها |

بدون base، test-changed تنها تغییرات محلی را می‌بیند. برای بازبینی شاخه `origin/main` را بدهید. تغییر manifest نیز تست‌های مالی/API را اجرا می‌کند. خروجی‌های حجیم در `.cache/devtools` ذخیره شوند و وارد Git نشوند.

## حدود بررسی
PHPStan سطح ۵ فعلاً هسته دقیق `Math`, `PayrollEngine`, `MoneyRoundingPolicy`, `GrossResolver` را پوشش می‌دهد؛ ادعای تحلیل کامل Backend ندارد و baseline یا ignore برای پنهان‌کردن خطا ندارد. PHP-CS-Fixer با قواعد غیرریسکی encoding/full opening tag روی سورس غیر Vendor اجرا می‌شود؛ استانداردسازی انبوه قالب‌بندی کد قدیمی جزو نصب نیست. ESLint/Prettier بر اسکریپت‌های جدید اعمال می‌شوند؛ JavaScript اجرایی موجود syntax و تست‌های قراردادی فعلی دارد.

Migration check آفلاین parser کامل MySQL نیست. تغییر Migration را برای بازبینی انسانی و آزمون مستقل مسدود می‌کند؛ برای انتشار تغییر schema لازم است نتیجه بازبینی و اجرای دوباره Migration در دیتابیس دورریختنی ثبت و gate متناسب با تغییر بازبینی شود. Migration تاریخی را بازنویسی نکنید. CI موجود با MariaDB 11.4 در `serviceyar_test`، Migration را دو بار و تست‌های integration و HTTP را اجرا می‌کند. تست قرارداد ایستا جایگزین این تست‌ها نیست.

برای Query Plan فقط خروجی `EXPLAIN FORMAT=JSON SELECT ...` از query بازبینی‌شده در محیط آزمایشی یا replica با حساب SELECT-only را به ابزار بدهید. ابزار plan هیچ اتصال یا اجرای query ندارد. روی Production از EXPLAIN ANALYZE، مجوز نوشتن، اجرای Migration و ارسال رکوردهای مالی به خروجی ابزار اجتناب شود.

Composer/npm audit وابستگی‌های lockشده را پوشش می‌دهند؛ کتابخانه‌های کپی‌شده مانند SimpleXLSXGen، Leaflet و html2pdf در این lockfileها نیستند و باید جدا با `docs/local-dependency-audit.md` بازبینی شوند.

## مهارت‌ها و مصرف context
۹ مهارت repository-scoped در `.agents/skills/serviceyar-*` هستند. فقط مهارت مربوط به وظیفه خوانده شود. AGENTS.md قواعد مشترک کوتاه را نگه می‌دارد؛ جزئیات مالی و سناریوها در referenceهای همان مهارت‌اند. جستجو، Diff، محدوده مرتبط و تست کوچک مقدم‌اند. ابزار اندازه‌گیری توکن در این نصب اضافه نشده؛ هیچ درصد صرفه‌جویی یا عدد مصرف تخمینی گزارش نمی‌شود.

## انتشار
Workflow جدید Development tools مجوز `contents: read` دارد، secret یا دسترسی دیتابیس عملیاتی ندارد. workflowهای قبلی حذف نشده‌اند. همه checkهای commit نهایی و سیاست شاخه باید پیش از merge بررسی شوند. تغییرات ابزار در مسیرهای backend/frontend/database/tests قرار نگرفته‌اند تا این نصب Deploy عملیاتی را فعال نکند. تغییر workflow انتشار یا اجرای دستی آن لازم نیست.
