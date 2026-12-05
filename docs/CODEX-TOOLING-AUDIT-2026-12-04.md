# ممیزی نصب ابزارهای Codex — ۲۰۲۶-۱۲-۰۴

مبنای بررسی: main در commit `91ea35c897c2858af69bfdda24a78252ba65ed04`.

- مخزن در workspace خالی clone شد؛ تغییر کاربر وجود نداشت.
- Backend: PHP مستقل 8.2+، autoload داخلی، PDO، routing در backend/public/index.php، منطق در backend/src/Domain؛ Frontend: JavaScript/CSS مستقل، RTL و Vazirmatn محلی. build framework یا Composer/npm dependency manifest قبلی وجود نداشت.
- ۸۳ فایل Migration SQL؛ schema و آزمون DB در CI موجود است. هیچ Migration محلی یا عملیاتی در نصب اجرا نشد.
- تست‌های واقعی اجرایی PHP/CJS و fixtureهای مالی از قبل موجودند؛ ابزار جدید آن‌ها را در manifest قابل‌تکرار گروه‌بندی می‌کند.
- Fraction/FractionOverflowGuard دارای cross-cancellation و محاسبات میانی chunked است؛ نتیجه خارج از integer به‌صورت fail-closed رد می‌شود. این نصب الگوریتم، نرخ‌ها، اسناد و داده مالی را تغییر نمی‌دهد.
- Git، Node، Python و ripgrep موجود بودند. GitHub connector با دسترسی مخزن تأیید شد و نصب تکراری انجام نشد. PHP/Composer در PATH نبودند؛ PHP 8.4.28 و Composer 2.11.3 با checksum رسمی در `%LOCALAPPDATA%/ServiceYar/devtools` نصب و به User PATH افزوده شدند. نشست‌های باز ممکن است نیاز به بازگشایی داشته باشند.
- PHPStan 2.4.0، PHP-CS-Fixer 3.95.33، ESLint 10.16.0 و Prettier طبق lockfile نصب شدند. Composer برای سازگاری runtime با platform PHP 8.2 حل شده است.
- تنظیمات Codex کاربر فقط برای موجودی بررسی شد؛ مدل، permissions و تنظیمات سراسری بازنویسی نشدند. تنظیمات پروژه در AGENTS.md و .agents/skills ثبت شد. هیچ MCP دیتابیس و هیچ اعتبارنامه Production افزوده نشد.
- هر ۹ مهارت با validator Skill Creator و validator داخل مخزن تأیید شدند.
- مجموعه مالی/API، PHPStan، syntax عمومی، formatterهای dry-run و audit وابستگی‌ها محلی پاس شدند. ۹۴ فرمان job بدون دیتابیس CI بازپخش شد؛ تنها شکست اولیه وابسته به CRLF در تست admin-impersonation با LF پاس شد. .gitattributes از تکرار آن در checkoutهای بعدی جلوگیری می‌کند؛ محتوای اجرایی JS تغییر نکرد.
- تست‌های DB و HTTP با دیتابیس واقعی محلی اجرا نشدند؛ شواهد آن‌ها باید از workflowهای GitHub برای SHA نهایی خوانده شود. اعتبارسنجی عملیات مالی Production یا مقایسه داده واقعی ادعا نمی‌شود.
- اسکریپت‌های جدید self-test مسیر انتخاب تست و خلاصه Query Plan دارند. خروجی‌های حجیم محلی و نادیده‌گرفته‌شده‌اند. آمار توکن یا درصد کاهش مصرف اندازه‌گیری نشده است.

نتیجه CI، PR و commit نهایی در تاریخچه GitHub همان تغییر قابل بررسی است. هیچ Deploy یا بازنویسی مالی بخشی از نصب نیست.
