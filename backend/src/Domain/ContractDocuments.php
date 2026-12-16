<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/**
 * A contract is issued once and its rendered document is never recomputed.
 * Template publishing appends a version; earlier versions are immutable.
 */
final class ContractDocuments {
 private static function scope(int $uid,int $agencyId,bool $manage=false): void {
  Authorization::requirePermission($uid,$manage?'services.manage':'services.view');
  Authorization::requireAgencyAccess($uid,$agencyId);
 }
 private static function ensureSchema(PDO $pdo): void {
  try {
   $pdo->query('SELECT id FROM contract_templates LIMIT 0');
   $pdo->query('SELECT rendered_html,snapshot_json FROM contracts LIMIT 0');
  } catch(\PDOException $error) {
   throw new AuthException(503,'ابتدا مهاجرت دیتابیس 0107_versioned_contract_documents.sql را اجرا کنید.','CONTRACT_SCHEMA_REQUIRED');
  }
 }
 public static function defaultHtml(string $kind): string {
  if($kind==='driver')return <<<'HTML'
<h1>قرارداد ارائه خدمات حمل‌ونقل دانش‌آموزی با راننده</h1>
<p class="center">شماره: {{contractNo}} | تاریخ صدور: {{issueDate}}</p>
<h2>ماده ۱ ـ طرفین قرارداد</h2>
<p>این قرارداد فی‌مابین شرکت {{companyName}} به نمایندگی {{managerName}} به نشانی {{companyAddress}} و راننده آقای/خانم {{driverName}} به شماره ملی {{driverNationalCode}} و شماره همراه {{driverMobile}} منعقد می‌گردد.</p>
<h2>ماده ۲ ـ موضوع قرارداد</h2>
<p>ارائه خدمات حمل‌ونقل دانش‌آموزی مطابق سرویس‌های تخصیص‌یافته، مقررات مرتبط و گواهی صلاحیت معتبر راننده.</p>
<h2>ماده ۳ ـ مدت و مبلغ قرارداد</h2>
<p>شروع: {{startDate}} | پایان: {{endDate}} | مبلغ خالص سالانه قرارداد راننده پس از کسورات: {{totalAmount}} ریال.</p>
<p>جمع مبلغ ناخالص سالانه سرویس‌های تخصیص‌یافته: {{grossAnnual}} ریال؛ جمع کسورات طبق تنظیمات شرکت: {{deductionsAnnual}} ریال (نرخ کل: {{driverDeductionRate}} درصد).</p>
<p>ریز سرویس‌های مبنای محاسبه: {{driverServicesSummary}}</p>
<h2>ماده ۴ ـ تعهدات راننده</h2>
<p>رعایت زمان‌بندی، ظرفیت مجاز خودرو، مقررات ایمنی، بیمه، گواهی صلاحیت و ضوابط خدمت‌رسانی به دانش‌آموزان الزامی است.</p>
<h2>ماده ۵ ـ تعهدات شرکت</h2>
<p>هماهنگی سرویس، نظارت بر اجرای تعهدات و تسویه مبالغ بر اساس مفاد قرارداد و مقررات جاری بر عهده شرکت است.</p>
<p class="signatures">نام و امضای راننده: {{driverName}}　　مهر و امضای شرکت: {{managerName}}</p>
HTML;
  // Text of articles 2 and 5-12 is transcribed from the two-page user-supplied reference.
  return <<<'HTML'
<div class="contract-top"><strong>قرارداد معین‌شده حمل‌ونقل دانش‌آموزان</strong><span>شماره: {{contractNo}}<br>تاریخ: {{issueDate}}</span></div>
<h2>مقدمه:</h2>
<p>قرارداد حاضر بر اساس پیمان منعقده فیمابین سازمان مدیریت و نظارت بر تاکسیرانی شهرداری مشهد مقدس و طرف دوم موصوف در ماده یک و در اجرای بند 9 از ماده 1 آئیننامه اجرایی حمل‌ونقل دانش‌آموزان مصوبه شماره /105024 ت 61289 هیأت وزیران و به منظور ساماندهی ،هماهنگی و یکپارچگی ضوابط در ارائه خدمات حمل‌ونقل دانش‌آموزان در سال تحصیلی ، {{academicYear}} بین طرفین به شرح ذیل منعقد می‌گردد.</p>
<h2>ماده ۱- طرفین قرارداد:</h2>
<p>طرف اول :آقای/خانم {{guardianName}} فرزند {{guardianFatherName}} با کد ملی {{guardianNationalCode}} به نشانی مشهد مقدس،</p>
<p>{{guardianAddress}} با شماره همراه {{guardianMobile}} که از این پس در قرارداد ولی دانش‌آموز خوانده میشود.</p>
<p><strong>تبصره 1:</strong> مشخصات دانش آموز به شرح ذیل می باشد:</p>
<p>نام و نام خانوادگی: {{studentName}}　 کد ملی: {{studentNationalCode}}　 نام مدرسه: {{schoolName}}　 ناحیه: {{schoolRegion}}</p>
<p>طرف دوم :شرکت {{companyName}} به شماره ثبت {{companyRegistration}} با شناسه ملی {{companyNationalId}} به نمایندگی آقای/خانم {{managerName}} با کد ملی {{managerNationalCode}} به</p>
<p>عنوان مدیر عامل/رئیس هیأت مدیره {{managerTitle}} به نشانی مشهد مقدس {{companyAddress}} ،با شماره تماس</p>
<p>{{companyPhone}} که به اختصار شرکت نامیده می‌گردد.</p>
<h2>ماده ۲- موضوع قرارداد:</h2>
<p>ارائه خدمات حمل‌ونقل دانش‌آموز/دانش‌آموزان برابر ضوابط مندرج در آئیننامه اجرایی حمل‌ونقل دانش‌آموزی در ساعات رسمی آموزشی و مطابق با فرم ارائه خدمات پیوست با پرداخت بهای ارائه خدمات حمل‌ونقل دانش‌آموزی وفق مصوبه شماره /6/1404/20084 ش مورخه 1404/11/14 شورای اسلامی شهر مشهد مقدس.</p>
<h2>ماده ۳- مدت قرارداد:</h2>
<p>مدت قرارداد از تاریخ {{startDate}} لغایت {{endDate}} به مدت {{durationMonths}} ماه شمسی می‌باشد.</p>
<h2>ماده ۴- مبلغ قرارداد:</h2>
<p>مبلغ کل قرارداد برای ارائه خدمات حمل‌ونقل دانش‌آموزی بر مبنای مسافت {{distanceKm}} کیلومتر (میانگین مسافت رفت و برگشت) معادل {{totalAmount}} ریال می‌باشد که مستند به سوابق مندرج در سامانه سپند و فرم ارائه خدمات (پیوست) و بهاء ارائه خدمات حمل‌ونقل دانش‌آموزی (مشتمل بر نرخ خرید خدمات راننده به همراه هزینه‌های بالاسری از جمله آموزش ،تجهیز ناوگان به علائم ممیزه و غیره) که توسط ولی دانش‌آموز به حساب شرکت پرداخت می‌گردد.</p>
<p><strong>تبصره ۲:</strong> در صورت درخواست ولی دانش‌آموز به دریافت ارائه خدمات در صرفاً یک مسیر (رفت یا برگشت) حداکثر تا میزان ۷۰٪ بهای خدمات وفق مصوبه شورای اسلامی شهر مشهد مقدس قابل دریافت خواهد بود.</p>
<p><strong>تبصره ۳:</strong> دریافت هرگونه وجوهاتی خارج از مصوبه شورای اسلامی شهر مشهد مقدس از ولی دانش‌آموز برای ارائه خدمات موضوع قرارداد مجاز نمی‌باشد.</p>
<h2>ماده ۵- نحوه پرداخت:</h2>
<p>الف :پرداخت مبلغ {{payment40}} ریال (حداقل معادل ۴۰٪ مبلغ کل قرارداد) به صورت نقد در زمان انعقاد قرارداد صرفاً در وجه شرکت به شماره حساب {{bankAccount}} نزد بانک {{bankName}} واریز و رسید مربوطه پیوست قرارداد گردد.</p>
<p>ب :پرداخت مبلغ {{payment20}} ریال)حداقل معادل ۲۰٪ مبلغ کل قرارداد( به صورت واریز به حساب یا چک صیادی در بازه زمانی نیمه ابتدایی آبانماه سال جاری صرفاً در وجه شرکت به شماره حساب {{bankAccount}} نزد بانک {{bankName}} پرداخت و رسید مربوطه تحویل شرکت گردد.</p>
<p>ج :پرداخت مبلغ {{payment20}} ریال)حداقل معادل ۲۰٪ مبلغ کل قرارداد( به صورت واریز به حساب یا چک صیادی در بازه زمانی نیمه ابتدایی آذرماه سال جاری صرفاً در وجه شرکت به شماره حساب {{bankAccount}} نزد بانک {{bankName}} پرداخت و رسید مربوطه تحویل شرکت گردد.</p>
<p>د :پرداخت مبلغ {{payment20}} ریال)حداقل معادل ۲۰٪ مبلغ کل قرارداد( به صورت واریز به حساب یا چک صیادی در بازه زمانی نیمه ابتدایی بهمنماه سال جاری صرفاً در وجه شرکت به شماره حساب {{bankAccount}} نزد بانک {{bankName}} پرداخت و رسید مربوطه تحویل شرکت گردد.</p>
<h2>ماده -6 تعهدات ولی دانش‌آموز:</h2>
<p>6-1- پرداخت به موقع مبلغ قرارداد مطابق شرایط توافق شده در ماده پنج</p>
<p>6-2- حضور به موقع دانش‌آموز در مبداء ارائه خدمات)در زمان رفت(</p>
<p>6-3- حضور و تحویلگیری دانش‌آموز در مقصد ارائه خدمات)در زمان برگشت(</p>
<p>6-4- نصب نرم افزار سامانه سپند و مشارکت در نظارت بر حسن انجام کار شرکت</p>
<p>6-5- کنترل و نظارت بر ارائه خدمات توسط راننده دارای گواهی صلاحیت معتبر)صادر شده از سامانه سپند(</p>
<p>6-6- اعلام عدم حضور دانش‌آموز در مبداء)منزل( حداقل یک ساعت پیش از موعد ارائه خدمت</p>
<p>6-7- تأکید بر رعایت نکات بهداشتی ،استفاده از تجهیزات ایمنی خودرو ،عدم مکالمه غیرضروری با راننده و رعایت شئونات اخلاقی و اسلامی توسط دانش‌آموز تحت سرپرستی</p>
<p>6-8- ثبت گزارش تخلفات و شکایات احتمالی از شرکت در سامانه سپند</p>
<h2>ماده -7 تعهدات شرکت:</h2>
<p>7-1- تامین راننده و ناوگان دانش‌آموزی دارای گواهی صلاحیت معتبر مطابق با ضوابط مندرج در آئیننامه اجرایی حمل‌ونقل دانش‌آموزان</p>
<hr>
<p>7-2- جایگزینی راننده و ناوگان دانش‌آموزی صرفاً با هماهنگی ولی دانش‌آموز و با شرط دارا بودن گواهی صلاحیت معتبر</p>
<p><strong>تبصره 4:</strong> در صورت تخلف ،مطابق ضوابط و مقررات انضباطی اعمال قانون خواهد گردید.</p>
<p>7-3- تخصیص ناوگان دانش‌آموزی با رعایت حداکثر یک ساعت مدت زمان رفت و برگشت دانش‌آموز</p>
<p>7-4- برنامهریزی به مقصد رسیدن دانش‌آموز حداقل 5 و حداکثر 15 دقیقه پیش از شروع فعالیت مدرسه و در دسترس بودن حداکثر 15 دقیقه پس از پایان فعالیت مدرسه</p>
<p>7-5- ممنوعیت سوار نمودن افراد غیر در زمان ارائه خدمات</p>
<p>7-6- رعایت تعداد سرنشینان مطابق با کارت خودرو در زمان ارائه خدمات</p>
<p>7-7- اخذ بیمه حوادث)خارج از مدرسه( و مسئولیت سرنشین برای ناوگان</p>
<p>7-8- نظارت بر رعایت نکات بهداشتی ،استفاده از تجهیزات ایمنی خودرو ،عدم مکالمه غیرضروری راننده با دانش‌آموز ،رعایت شئونات اخلاقی و سایر ضوابط ارائه خدمات دانش‌آموزی</p>
<p>7-9- اعلام غیبت راننده به ولی دانش‌آموز و جایگزین نمودن ناوگان دانش‌آموزی دارای گواهی صلاحیت بدون مطالبه وجه مازاد از ایشان</p>
<p><strong>تبصره 5:</strong> در صورت عدم معرفی ناوگان دانش‌آموزی جایگزین ،ولی دانش‌آموز مجاز است نسبت به تأمین خودروی جایگزین اقدام نموده و هزینه مربوطه را با ۲۰٪ خسارت از شرکت مطالبه نماید .بدیهی است در این شرایط ،تمامی مسئولیتهای مترتب از انتخاب خودروی جایگزین بر عهده ولی دانش‌آموز خواهد بود.</p>
<p>7-10- عودت به موقع وجوه مرتبط با عدم ارائه خدمات در ایام برگزاری غیرحضوری مدارس)پس از کسر هزینه‌های بالاسری( وفق شرایط مندرج در ماده 11 قرارداد</p>
<p>7-11- عدم مجوز واگذاری موضوع قرارداد به اشخاص دیگر بصورت کلی یا جزئی)اعم از حقیقی یا حقوقی(</p>
<p>7-12- راهنمایی اولیا جهت بهرهمندی اختیاری و صرفا رایگان از نرم‌افزارهای جانبی در خصوص سرویس مدارس)مورد استفاده شرکت(</p>
<h2>ماده -8 تضمین قرارداد:</h2>
<p>به منظور حسن انجام تعهدات مندرج در قرارداد ،شرکت تضامین معتبر در اختیار مرجع صدور گواهی صلاحیت قرار داده است .بدیهی در صورت اجرای صحیح و به موقع تعهدات مندرج در قرارداد و تأیید ناظر قرارداد ،تضامین در پایان دوره به ایشان عودت داده خواهد گردید .در غیر اینصورت کلیه خسارات وارده احتمالی با تأیید دستگاه نظارت از محل تضامین دریافتی جبران می‌گردد.</p>
<h2>ماده -9 ناظر قرارداد:</h2>
<p>سازمان مدیریت و نظارت بر تاکسیرانی شهرداری مشهد مقدس ناظر قرارداد و مرجع حل اختلاف طرفین می‌باشد.</p>
<h2>ماده -10 خاتمه قرارداد:</h2>
<p>10-1- درصورت عدم انجام پرداخت به موقع تمام یا قسمتی از تعهدات وفق ماده 5 قرارداد ،شرکت ضمن اعلام کتبی موضوع به سازمان ،مجاز به عدم سرویس دهی و پیگیری وصول مطالبات از طریق مراجع قضائی خواهد بود.</p>
<p>10-2- در صورت انصراف ولی دانش‌آموز از دریافت خدمات حمل‌ونقل دانش‌آموزی در ماه اول استفاده از سرویس ۲۰٪ ،و در ماه‌های آتی به ازای هر ماه ۱۰٪ مازاد از مبلغ قرارداد کسر و مابقی ظرف حداکثر مدت یکماه از تاریخ اعلام انصراف به ایشان مسترد می‌گردد.</p>
<p><strong>تبصره 6:</strong> در صورت انصراف ،هزینه تعداد روزهای استفاده از سرویس در آن ماه از مبلغ پرداختی به ولی دانش آموز کسر می گردد.</p>
<p><strong>تبصره 7:</strong> درصورت انصراف ولی دانش‌آموز بعد از پایان اسفندماه ،هیچگونه وجهی به ایشان عودت نخواهد گردید.</p>
<h2>ماده -11 حوادث قهری:</h2>
<p>هرگاه اجرای تمام یا بخشی از تعهدات هریک از طرفین بهعلت بروز هرگونه حادثه خارج از اراده و کنترل از جمله جنگ اما نه صرفا محدود به حوادث طبیعی مانند زلزله ،سیل ،طوفان ،آتشسوزی گسترده ،بیماریهای همهگیر ،جنگ ،شورش ،اعتصابهای سراسری ،تحریمها و مقررات ناگهانی دولتی بهطور موقت یا دائم غیرممکن گردد و منجر به برگزاری کلاس های مدارس به صورت غیر حضوری )مجازی( شود ،جزء حوادث قهری به شمار می رود و در صورت بروز آنها ،حق‌الزحمه رانندگان ناوگان حمل‌ونقل دانش‌آموزی به طریق ذیل محاسبه و پرداخت خواهد گردید:</p>
<p>○ در صورتیکه کمتر از سی درصد مجموع روزهای آموزشی هر ماه کلاسها به صورت غیرحضوری برگزار شود ،حق‌الزحمه رانندگان بصورت کامل پرداخت شود.</p>
<p>○ در صورتیکه بیش از سی درصد مجموع روزهای آموزشی هر ماه کلاسها به صورت غیرحضوری برگزار شود ،حق‌الزحمه رانندگان به تناسب برگزاری حضوری کلاسها محاسبه و پرداخت شود.</p>
<p><strong>تبصره 8:</strong> نسبت برگزاری حضوری کلاسها از سوی دستگاه نظارت محاسبه و بصورت کتبی به شرکت ابلاغ می‌گردد.</p>
<h2>ماده -12 نسخ قرارداد:</h2>
<p>این قرارداد مشتمل بر دوازده ماده و هشت تبصره در دو نسخه منعقد گردیده که هر دو نسخه پس از امضای طرفین حکم واحد را داشته و لازم‌الاجراء می‌باشد.</p>
<div class="signatures"><div>ولی دانش‌آموز: {{guardianName}}<br>امضا:</div><div>نام و نام خانوادگی صاحب امضاء مجاز: {{managerName}}<br>نام شرکت: {{companyName}}<br>مهر و امضاء:</div></div>
HTML;
 }
 private static function cleanHtml(string $html): string {
  return ContractTemplateMarkup::sanitize($html);
 }
 public static function previewTemplate(int $uid,string $kind,array $body): array {
  if(!Authorization::isSuperAdmin($uid))throw new AuthException(403,'فقط مدیر کل مجاز است.','SUPER_ADMIN_REQUIRED');
  $html=(string)($body['html']??'');
  if(strlen($html)>800000)throw new AuthException(422,'حجم قالب بیش از حد مجاز است.','INVALID_CONTRACT_TEMPLATE');
  $values=['contractNo'=>'100000','issueDate'=>'۱۴۰۵/۰۷/۰۱','startDate'=>'۱۴۰۵/۰۷/۰۱','endDate'=>'۱۴۰۶/۰۳/۳۱','durationMonths'=>'۹','academicYear'=>'۱۴۰۵-۱۴۰۶','companyName'=>'شرکت نمونه','guardianName'=>'ولی دانش‌آموز','managerName'=>'مدیر شرکت','totalAmount'=>'۱۲٬۵۰۰٬۰۰۰','distanceKm'=>'۶','payment40'=>'۵٬۰۰۰٬۰۰۰','payment20'=>'۲٬۵۰۰٬۰۰۰','driverName'=>'راننده نمونه'];
  if($kind==='parent')$values['studentName']='دانش‌آموز نمونه';
  return ['html'=>self::document(self::cleanHtml($html),$values)];
 }
 private static function template(PDO $pdo,string $kind): array {
  $q=$pdo->prepare('SELECT * FROM contract_templates WHERE kind=? ORDER BY version DESC LIMIT 1');
  $q->execute([$kind]);$template=$q->fetch(PDO::FETCH_ASSOC);
  if($template){
   // Upgrade only the old reference-shaped template missing notes 2 and 3.
   // Custom templates and all issued snapshots remain untouched.
   if($kind==='parent'&&str_contains($template['body_html'],'قرارداد معین‌شده حمل‌ونقل دانش‌آموزان')&&str_contains($template['body_html'],'ماده -8 تضمین قرارداد: به منظور')&&str_contains($template['body_html'],'ماده -12 نسخ قرارداد: این قرارداد')&&!str_contains($template['body_html'],'دریافت هرگونه وجوهاتی خارج از مصوبه')){
    $template['body_html']=self::defaultHtml('parent');
   }
   return $template;
  }
  return ['id'=>null,'kind'=>$kind,'version'=>1,'title'=>$kind==='parent'?'قرارداد حمل‌ونقل دانش‌آموزان با ولی':'قرارداد شرکت با راننده','body_html'=>self::defaultHtml($kind)];
 }
 public static function templateEditor(int $uid,string $kind): array {
  if(!Authorization::isSuperAdmin($uid))throw new AuthException(403,'ویرایش قالب تنها برای ادمین کل مجاز است.','SUPER_ADMIN_REQUIRED');
  if(!in_array($kind,['parent','driver'],true))throw new AuthException(422,'نوع قرارداد نامعتبر است.','INVALID_CONTRACT_TYPE');
  $pdo=Connection::get();self::ensureSchema($pdo);
  $template=self::template($pdo,$kind);
  return ['kind'=>$kind,'version'=>(int)$template['version'],'title'=>$template['title'],'html'=>$template['body_html']];
 }
 public static function publishTemplate(int $uid,string $kind,array $body): array {
  if(!Authorization::isSuperAdmin($uid))throw new AuthException(403,'ویرایش قالب تنها برای ادمین کل مجاز است.','SUPER_ADMIN_REQUIRED');
  if(!in_array($kind,['parent','driver'],true))throw new AuthException(422,'نوع قرارداد نامعتبر است.','INVALID_CONTRACT_TYPE');
  $html=(string)($body['html']??'');$title=trim((string)($body['title']??''));
  if(strlen($html)>800000||mb_strlen($html)<100||$title===''||mb_strlen($title)>200)throw new AuthException(422,'عنوان یا متن قالب قرارداد نامعتبر است.','INVALID_CONTRACT_TEMPLATE');
  $html=self::cleanHtml($html);
  $pdo=Connection::get();self::ensureSchema($pdo);
  return OperationsService::transaction(function(PDO $pdo)use($uid,$kind,$html,$title) {
   $pdo->query('SELECT id FROM contract_templates ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetchColumn();
   $q=$pdo->prepare('SELECT COALESCE(MAX(version),0)+1 FROM contract_templates WHERE kind=?');$q->execute([$kind]);$version=(int)$q->fetchColumn();
   $pdo->prepare('INSERT INTO contract_templates(kind,version,title,body_html,created_by) VALUES(?,?,?,?,?)')->execute([$kind,$version,$title,$html,$uid]);
   return ['kind'=>$kind,'version'=>$version,'title'=>$title];
  });
 }
 /**
  * A driver's contracted annual income is derived from the *gross driver base*
  * of active assigned students, never from services.monthly_fee (already net).
  * Apply the existing agency deduction policy once per service/month tier.
  * Elementary: 8.5 months; secondary: 9 months.
  */
 private static function driverAnnualAmount(PDO $pdo,int $agencyId,int $driverId): array {
  $query=$pdo->prepare("SELECT sv.id service_id,sv.title service_title,st.id student_id,
   st.grade,st.academic_year,sc.school_type,sc.education_levels,st.driver_base_monthly base_monthly,st.fee_source
   FROM services sv
   JOIN service_students ss ON ss.service_id=sv.id
   JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id
   LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=sv.agency_id
   WHERE sv.agency_id=? AND sv.driver_id=? AND sv.is_active=1
    AND sv.status NOT IN ('cancelled','inactive')
    AND st.is_active=1 AND st.deleted_at IS NULL
   ORDER BY sv.id,st.id");
  $query->execute([$agencyId,$driverId]);$rows=$query->fetchAll(PDO::FETCH_ASSOC);
  $historical=[];
  if(VehicleClassSchema::exists($pdo)){
   $ratesQuery=$pdo->prepare("SELECT p.subject_id,p.service_id,p.id,p.effective_date,
      p.old_monthly_irr,p.new_monthly_irr FROM vehicle_class_rate_periods p
      JOIN services sv ON sv.id=p.service_id AND sv.agency_id=p.agency_id
      WHERE p.agency_id=? AND sv.driver_id=? AND p.subject_type='driver_pay'
      ORDER BY p.subject_id,p.service_id,p.effective_date,p.id");
   $ratesQuery->execute([$agencyId,$driverId]);
   foreach($ratesQuery->fetchAll(PDO::FETCH_ASSOC) as $period)
    $historical[(int)$period['subject_id'].':'.(int)$period['service_id']][]=$period;
  }
  $grouped=[];
  foreach($rows as $row){
   $months=ServiceFinancialBasis::monthsOfStudent($row);
   $key=(int)$row['service_id'].':'.$months.':'.$row['fee_source'];
   if(!isset($grouped[$key]))$grouped[$key]=['serviceId'=>(int)$row['service_id'],
    'serviceTitle'=>(string)$row['service_title'],'months'=>$months,
    'students'=>0,'grossMonthly'=>0,'grossAnnual'=>0,'feeSource'=>$row['fee_source']];
   if($row['base_monthly']===null)
    throw new AuthException(409,'مبنای حقوق راننده برای دانش‌آموز مشخص نشده است.','DRIVER_BASE_MONTHLY_REQUIRED');
   $base=(float)$row['base_monthly'];
   if(!is_finite($base)||$base<0)throw new AuthException(422,'مبلغ پایه راننده برای یکی از دانش‌آموزان نامعتبر است.','INVALID_DRIVER_BASE');
   $periods=$historical[(int)$row['student_id'].':'.(int)$row['service_id']]??[];
   if($periods && empty($row['academic_year']))
    throw new AuthException(409,'سال تحصیلی دانش‌آموز برای محاسبه نرخ تاریخی راننده مشخص نیست.','DRIVER_CONTRACT_YEAR_REQUIRED');
   $grossAnnual=$periods
    ?VehicleClassEffectiveDates::annualEntitlement(
        ContractBilling::year((string)$row['academic_year']),$months===8.5,(int)round($base),$periods)
    :(int)round($base*$months);
   $grouped[$key]['grossMonthly']+=$base;
   $grouped[$key]['grossAnnual']+=$grossAnnual;
   $grouped[$key]['students']++;
  }
  if(!$grouped)throw new AuthException(409,'این راننده سرویس فعال دارای دانش‌آموز ندارد و مبلغ سالانه قابل محاسبه نیست.','DRIVER_CONTRACT_NO_SERVICES');
  $rates=DriverDeductionPolicy::rates($agencyId);
  $totalGross=0;$totalDeducted=0;$totalNet=0;$detail=[];
  foreach($grouped as $row){
   $gross=(int)round($row['grossAnnual']);
   $annualPolicy=DriverDeductionPolicy::settlement($gross,DriverDeductionPolicy::deductibleBasis($gross,$row['feeSource']),$rates);
   $monthly=DriverDeductionPolicy::settlement($gross/$row['months'],DriverDeductionPolicy::deductibleBasis($gross/$row['months'],$row['feeSource']),$rates);
   $net=(int)round($annualPolicy['net_earned']);
   $deductions=[];
   foreach(array_keys(DriverDeductionPolicy::DEFAULTS) as $key)
    $deductions[$key]=(int)round($annualPolicy[$key.'_deduction']);
   $deducted=$gross-$net;
   $detail[]=$row+['grossAnnual'=>$gross,'netMonthly'=>(int)$monthly['net_earned'],
    'deductionsAnnual'=>$deductions,'totalDeductionsAnnual'=>$deducted,'netAnnual'=>$net];
   $totalGross+=$gross;$totalDeducted+=$deducted;$totalNet+=$net;
  }
  return ['grossAnnual'=>$totalGross,'deductionsAnnual'=>$totalDeducted,
   'netAnnual'=>$totalNet,'rates'=>$rates,'services'=>$detail,'studentCount'=>count($rows)];
 }
 private static function data(PDO $pdo,int $agencyId,string $kind,int $partyId,?string $historicalYear=null): array {
  $q=$pdo->prepare('SELECT a.name,a.sepand_national_id FROM agencies a WHERE a.id=?');$q->execute([$agencyId]);$agency=$q->fetch(PDO::FETCH_ASSOC);
  if(!$agency)throw new AuthException(404,'شرکت یافت نشد.','NOT_FOUND');
  $settings=$pdo->prepare('SELECT setting_key,setting_value FROM agency_settings WHERE agency_id=?');$settings->execute([$agencyId]);
  $setting=[];foreach($settings->fetchAll(PDO::FETCH_ASSOC) as $item)$setting[$item['setting_key']]=$item['setting_value'];
  $values=['companyLogoData'=>\ServiceYar\Agency\AgencyLogo::contractDataUri($agencyId),'companyName'=>$agency['name'],'companyNationalId'=>$setting['company_national_id']??$agency['sepand_national_id']??'',
   'companyRegistration'=>$setting['company_registration_number']??'','managerName'=>$setting['company_manager_name']??'',
   'managerTitle'=>$setting['company_manager_title']??'مدیرعامل',
   'managerNationalCode'=>$setting['company_manager_national_code']??'','companyAddress'=>$setting['company_address']??'',
   'companyPhone'=>$setting['company_phone']??'','bankName'=>$setting['company_bank_name']??'',
   'bankAccount'=>$setting['company_bank_account']??'','academicYear'=>$setting['academic_year']??'۱۴۰۵-۱۴۰۶'];
  if($kind==='parent'){
   $q=$pdo->prepare('SELECT st.id,st.first_name,st.last_name,st.national_code,st.mobile,st.address,st.guardian_first_name,st.guardian_last_name,st.guardian_national_code,st.father_name,st.tariff_distance_km,st.monthly_fee,st.grade,st.academic_year,sc.name AS school_name,sc.region,sc.school_type,sc.education_levels FROM students st LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id WHERE st.id=? AND st.agency_id=?'.($historicalYear===null?' AND st.is_active=1 AND sc.id IS NOT NULL':''));
   $q->execute([$partyId,$agencyId]);$row=$q->fetch(PDO::FETCH_ASSOC);
   if(!$row)throw new AuthException(404,$historicalYear===null?'دانش‌آموز انتخاب‌شده در شرکت یافت نشد.':'پرونده دانش‌آموز '.$partyId.' در شرکت '.$agencyId.' موجود نیست؛ ارتباط قرارداد باید بررسی شود.','STUDENT_NOT_FOUND');
   $values['academicYear']=ContractBilling::year($historicalYear??(string)($row['academic_year']?:AgencySchoolTariffs::YEAR));
   $g=$pdo->prepare('SELECT name,mobile FROM guardians WHERE student_id=? ORDER BY is_primary DESC,id LIMIT 1');$g->execute([$partyId]);$guardian=$g->fetch(PDO::FETCH_ASSOC)?:[];
   $name=trim((string)($row['guardian_first_name']??'').' '.(string)($row['guardian_last_name']??''));
   $values+=['studentName'=>trim($row['first_name'].' '.$row['last_name']),'studentNationalCode'=>$row['national_code'],
    'schoolName'=>$row['school_name'],'schoolRegion'=>$row['region'],'guardianName'=>$name!==''?$name:($guardian['name']??''),
    'guardianNationalCode'=>$row['guardian_national_code'],'guardianFatherName'=>'',
    'guardianMobile'=>$guardian['mobile']??$row['mobile'],'guardianAddress'=>$row['address'],
    'distanceKm'=>$row['tariff_distance_km'],'monthlyFee'=>$row['monthly_fee'],'grade'=>$row['grade'],
    'schoolType'=>$row['school_type'],'educationLevels'=>$row['education_levels']];
  }else{
   $q=$pdo->prepare('SELECT first_name,last_name,national_code,mobile FROM drivers WHERE id=? AND agency_id=? AND is_active=1');
   $q->execute([$partyId,$agencyId]);$driver=$q->fetch(PDO::FETCH_ASSOC);
   if(!$driver)throw new AuthException(404,'راننده انتخاب‌شده در شرکت یافت نشد.','DRIVER_NOT_FOUND');
   $values+=['driverName'=>trim($driver['first_name'].' '.$driver['last_name']),
    'driverNationalCode'=>$driver['national_code'],'driverMobile'=>$driver['mobile']];
  }
  return $values;
 }
 /**
  * Read-only issuance preflight. Only source fields accessible to the company
  * are returned; no old contract, other tenant or bank secret is read.
  */
 public static function draftData(int $uid,int $agencyId,string $kind,int $partyId,?string $start=null,?string $end=null): array {
  self::scope($uid,$agencyId);
  if(!in_array($kind,['parent','driver'],true)||$partyId<1)
   throw new AuthException(422,'نوع قرارداد یا طرف قرارداد معتبر نیست.','INVALID_CONTRACT_PARTY');
  $pdo=Connection::get();$data=self::data($pdo,$agencyId,$kind,$partyId);
  $required=$kind==='parent'
   ?['guardianName','guardianNationalCode','guardianMobile','studentName','studentNationalCode','schoolName','schoolRegion','managerName','companyName']
   :['driverName','driverNationalCode','managerName','companyName'];
  $missing=[];foreach($required as $field)if(trim((string)($data[$field]??''))==='')$missing[]=$field;
  $annual=$kind==='driver'?self::driverAnnualAmount($pdo,$agencyId,$partyId):null;
  $period=null;
  if($kind==='parent'){
   $defaults=ContractBilling::defaults($data['academicYear'],ServiceFinancialBasis::monthsOfStudent(['grade'=>$data['grade'],'school_type'=>$data['schoolType'],'education_levels'=>$data['educationLevels']??''])===8.5);
   $period=ContractBilling::quote($data['academicYear'],$start??$defaults['startDate'],$end??$defaults['endDate'],(int)round((float)$data['monthlyFee']));
  }
  return ['values'=>$data,'missing'=>$missing,'suggestedTotal'=>$period['amount']??$annual['netAnnual'],
   'academicMonths'=>$period['months']??null,'period'=>$period,'driverAnnual'=>$annual];
 }
 private static function resolvedOverrides(array $body): array {
  $allowed=['guardianName','guardianNationalCode','guardianFatherName','guardianMobile','guardianAddress',
   'companyName','companyRegistration','companyNationalId','managerName','managerTitle','managerNationalCode',
   'companyAddress','companyPhone','bankName','bankAccount','distanceKm','durationMonths','academicYear'];
  $out=[];
  foreach($body as $key=>$value){
   if(!in_array($key,$allowed,true)||!is_string($value)||mb_strlen($value)>500)
    throw new AuthException(422,'فیلد تکمیلی قرارداد نامعتبر است.','INVALID_CONTRACT_OVERRIDE');
   // Blank form overrides must not erase verified student, guardian or agency data.
   // The issuance preflight and final validation must resolve the same sources.
   $normalized=trim($value);
   if($normalized==='')continue;
   $out[$key]=$normalized;
  }
  return $out;
 }
 private static function persian(string $text): string {
  return strtr($text,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
 }
 private static function jalali(string $isoDate): string {
  if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})/',$isoDate,$m))return self::persian($isoDate);
  $gy=(int)$m[1];$gm=(int)$m[2];$gd=(int)$m[3];
  $offsets=[0,31,59,90,120,151,181,212,243,273,304,334];
  $gy2=$gm>2?$gy+1:$gy;
  $days=355666+365*$gy+intdiv($gy2+3,4)-intdiv($gy2+99,100)+intdiv($gy2+399,400)+$gd+$offsets[$gm-1];
  $jy=-1595+33*intdiv($days,12053);$days%=12053;
  $jy+=4*intdiv($days,1461);$days%=1461;
  if($days>365){$jy+=intdiv($days-1,365);$days=($days-1)%365;}
  $jm=$days<186?1+intdiv($days,31):7+intdiv($days-186,30);
  $jd=1+($days<186?$days%31:($days-186)%30);
  return self::persian(sprintf('%04d/%02d/%02d',$jy,$jm,$jd));
 }
 private static function document(string $html,array $values): string {
  $parent=array_key_exists('studentName',$values);
  $html=ContractTemplateMarkup::resolveLogos($html,(string)($values['companyLogoData']??''));
  $html=strtr($html,['دانش آموز'=>'دانش‌آموز','دانشآموز'=>'دانش‌آموز','حملونقل'=>'حمل‌ونقل','میباشد'=>'می‌باشد','میگردد'=>'می‌گردد','میگردند'=>'می‌گردند','میخوانده'=>'می‌خوانده','خوانده میشود'=>'خوانده می‌شود','برنامهریزی'=>'برنامه‌ریزی','تحویلگیری'=>'تحویل‌گیری','بهرهمندی'=>'بهره‌مندی','مسئولیتهای'=>'مسئولیت‌های','کلاسها'=>'کلاس‌ها','بیماریهای'=>'بیماری‌های','همهگیر'=>'همه‌گیر','اعتصابهای'=>'اعتصاب‌های','تحریمها'=>'تحریم‌ها','آتشسوزی'=>'آتش‌سوزی','بهعلت'=>'به علت','بهطور'=>'به طور','یکماه'=>'یک ماه','هیچگونه'=>'هیچ‌گونه','درصورت'=>'در صورت','آبانماه'=>'آبان‌ماه','آذرماه'=>'آذرماه','بهمنماه'=>'بهمن‌ماه','اسفندماه'=>'اسفندماه','کدملی'=>'کد ملی','نرم افزار'=>'نرم‌افزار']);
  $html=preg_replace('/([\p{Arabic}])(?=\{\{)/u','$1 ',$html)??$html;
  $html=preg_replace('/(\}\})(?=[\p{Arabic}])/u','$1 ',$html)??$html;
  if(isset($values['distanceKm'])&&is_numeric($values['distanceKm']))$values['distanceKm']=(string)round((float)$values['distanceKm']);
  $output=preg_replace_callback('/\{\{([a-zA-Z][a-zA-Z0-9]*)\}\}/',
   static function(array $match)use($values){
    $value=trim((string)($values[$match[1]]??''));
    if($value==='')$value='................';
    return '<span class="contract-value">'.htmlspecialchars(self::persian($value),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</span>';
   },$html);
  // Explicit pages, rather than browser-dependent HR pagination.
  $pages=$parent?preg_split('/<hr\s*\/?>/i',$output):[$output];
  $body='';
  foreach($pages as $page)$body.='<section class="contract-sheet">'.ContractTemplateMarkup::positionLogos($page).'</section>';
  return '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>قرارداد '.htmlspecialchars((string)($values['contractNo']??''),ENT_QUOTES,'UTF-8').'</title><link rel="stylesheet" href="/assets/contract-print.css?v=2"></head><body class="'.($parent?'contract-parent':'contract-driver').'"><div class="contract-toolbar"><button type="button" id="syContractPrint">چاپ قرارداد / ذخیره PDF</button></div>'.$body.'</body></html>';
 }
 private static function nextNumber(PDO $pdo): string {
  $pdo->exec("INSERT IGNORE INTO contract_number_sequence(id,next_number) VALUES(1,100000)");
  $n=(int)$pdo->query("SELECT next_number FROM contract_number_sequence WHERE id=1 FOR UPDATE")->fetchColumn();
  $max=(int)$pdo->query("SELECT COALESCE(MAX(CAST(contract_no AS UNSIGNED)),99999) FROM contracts WHERE contract_no REGEXP '^[0-9]+$'")->fetchColumn();
  $n=max(100000,$n,$max+1);
  $pdo->prepare('UPDATE contract_number_sequence SET next_number=? WHERE id=1')->execute([$n+1]);
  return (string)$n;
 }
 /**
  * Apply an explicitly confirmed student-distance tariff change to active,
  * uniquely linked parent contracts and their tuition invoices. Must run in
  * the same outer transaction as the student update.
  */
 public static function repriceStudentAfterDistanceChange(PDO $pdo,int $uid,int $aid,int $studentId): int {
  Authorization::requirePermission($uid,'finance.manage');
  self::ensureSchema($pdo);ContractSchemaMaintenance::requireReady($pdo);
  $student=ContractBilling::lockStudent($pdo,$aid,$studentId);
  $currentYear=ContractBilling::year((string)$student['academic_year']);
  $currentStart=ContractBilling::defaults($currentYear,false)['startDate'];
  $nextYear=(int)substr($currentYear,0,4)+1;
  $nextStart=ContractBilling::defaults($nextYear.'-'.($nextYear+1),false)['startDate'];
  $q=$pdo->prepare("SELECT * FROM contracts WHERE agency_id=? AND party_type='student' AND party_id=? AND status='active' ORDER BY id FOR UPDATE");
  $q->execute([$aid,$studentId]);$contracts=$q->fetchAll(PDO::FETCH_ASSOC);
  $updated=0;
  foreach($contracts as $old){
   // Previous/future school-year contracts do not belong to the current tariff
   // change. Skip before validating their potentially legacy invoice mappings.
   if((string)$old['end_date']<$currentStart||(string)$old['start_date']>=$nextStart)continue;
   $id=(int)$old['id'];
   $m=$pdo->prepare('SELECT invoice_id,academic_year FROM student_contract_invoices WHERE agency_id=? AND contract_id=? AND student_id=? FOR UPDATE');
   $m->execute([$aid,$id,$studentId]);$mapping=$m->fetchAll(PDO::FETCH_ASSOC);
   if(count($mapping)!==1)throw new AuthException(409,'ارتباط فاکتور این قرارداد یکتا نیست؛ پیش از اصلاح تعرفه، تطبیق مالی لازم است.','CONTRACT_INVOICE_MAPPING_REQUIRED');
   $invoiceId=(int)$mapping[0]['invoice_id'];
   $i=$pdo->prepare("SELECT id,amount,status,due_date FROM invoices WHERE id=? AND agency_id=? AND party_type='student' AND party_id=? FOR UPDATE");
   $i->execute([$invoiceId,$aid,$studentId]);$invoice=$i->fetch(PDO::FETCH_ASSOC);
   if(!$invoice||$invoice['status']==='cancelled')throw new AuthException(409,'فاکتور مرتبط با قرارداد معتبر نیست.','CONTRACT_INVOICE_CONFLICT');
   $year=ContractBilling::year((string)$mapping[0]['academic_year']);
   if($year!==$currentYear)throw new AuthException(409,'سال تحصیلی ثبت‌شده فاکتور با تاریخ قرارداد جاری مطابقت ندارد؛ تطبیق مالی لازم است.','CONTRACT_YEAR_MAPPING_CONFLICT');
   $period=ContractBilling::quote($year,(string)$old['start_date'],(string)$old['end_date'],(int)round((float)$student['monthly_fee']));
   $amount=(int)$period['amount'];
   if($amount<=0)throw new AuthException(422,'تعرفه جدید معتبر نیست.','CONTRACT_FEE_REQUIRED');
   $snapshot=json_decode((string)$old['snapshot_json'],true);
   if(!is_array($snapshot))$snapshot=[];
   $values=is_array($snapshot['values']??null)?$snapshot['values']:self::data($pdo,$aid,'parent',$studentId);
   $distance=$pdo->prepare('SELECT tariff_distance_km FROM students WHERE id=? AND agency_id=?');
   $distance->execute([$studentId,$aid]);
   $values['distanceKm']=(string)$distance->fetchColumn();
   $values['monthlyFee']=(int)$student['monthly_fee'];
   $values['totalAmount']=self::persian(number_format($amount,0,'.',','));
   $values['payment40']=self::persian(number_format((int)round($amount*.4),0,'.',','));
   $values['payment20']=self::persian(number_format((int)round($amount*.2),0,'.',','));
   $values['durationMonths']=self::persian(rtrim(rtrim(number_format($period['months'],2,'.',''),'0'),'.'));
   $template=null;
   if(!empty($old['template_id'])){
    $t=$pdo->prepare("SELECT * FROM contract_templates WHERE id=? AND kind='parent'");
    $t->execute([(int)$old['template_id']]);$template=$t->fetch(PDO::FETCH_ASSOC)?:null;
   }
   if(!$template)$template=self::template($pdo,'parent');
   $snapshot['values']=$values;
   $old['invoiceBeforeDistanceReprice']=$invoice;
   $old['distanceRepriceNewAmount']=$amount;
   $pdo->prepare('INSERT INTO contract_revisions(agency_id,contract_id,edited_by,previous_json) VALUES(?,?,?,?)')
    ->execute([$aid,$id,$uid,json_encode($old,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)]);
   $pdo->prepare('UPDATE contracts SET amount=?,rendered_html=?,snapshot_json=? WHERE id=? AND agency_id=?')
    ->execute([$amount,self::document((string)$template['body_html'],$values),
      json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$id,$aid]);
   $paid=$pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=? AND agency_id=?');
   $paid->execute([$invoiceId,$aid]);$received=(float)$paid->fetchColumn();
   $status=$received >= $amount?'paid':($received>0?'partial':'open');
   $pdo->prepare('UPDATE invoices SET amount=?,status=? WHERE id=? AND agency_id=?')
    ->execute([$amount,$status,$invoiceId,$aid]);
   $updated++;
  }
  return $updated;
 }
 public static function editData(int $uid,int $aid,int $id): array {
  self::scope($uid,$aid,true);$pdo=Connection::get();
  $q=$pdo->prepare('SELECT id,contract_no,party_type,party_id,start_date,end_date,amount,status,snapshot_json FROM contracts WHERE id=? AND agency_id=?');
  $q->execute([$id,$aid]);$row=$q->fetch(PDO::FETCH_ASSOC);
  if(!$row)throw new AuthException(404,'قرارداد یافت نشد.','NOT_FOUND');
  $snapshot=json_decode((string)$row['snapshot_json'],true);
  $kind=$row['party_type']==='student'?'parent':'driver';
  $values=$snapshot['values']??self::data($pdo,$aid,$kind,(int)$row['party_id']);
  // A previously issued contract can have an effective, consented tuition
  // amendment without replacing its signed HTML or stored base amount.
  $row['original_amount']=$row['amount'];
  $row['class_adjustment_amount']=0;
  $row['effective_amount']=$row['amount'];
  if($kind==='parent'&&VehicleClassSchema::exists($pdo)){
   $adj=$pdo->prepare("SELECT COALESCE(SUM(d.amount_irr),0) FROM student_contract_invoices m
      JOIN vehicle_class_debt_adjustments d ON d.agency_id=m.agency_id AND d.student_id=m.student_id
       AND ".StudentBalance::yearSql('d.academic_year')."=".StudentBalance::yearSql('m.academic_year')."
       AND d.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
      WHERE m.agency_id=? AND m.contract_id=? AND m.student_id=?");
   $adj->execute([$aid,$id,$row['party_id']]);
   $row['class_adjustment_amount']=(int)$adj->fetchColumn();
   $row['effective_amount']=(int)$row['amount']+$row['class_adjustment_amount'];
  }
  unset($row['snapshot_json']);return $row+['values'=>$values,'kind'=>$kind];
 }
 public static function edit(int $uid,int $aid,int $id,array $input): array {
  self::scope($uid,$aid,true);Authorization::requirePermission($uid,'finance.manage');ContractSchemaMaintenance::requireReady(Connection::get());
  $start=(string)($input['startDate']??'');$end=(string)($input['endDate']??'');
  if(!OperationsService::validDate($start)||!OperationsService::validDate($end)||$end<$start)throw new AuthException(422,'بازه قرارداد نامعتبر است.','INVALID_CONTRACT_DATES');
  if(!is_array($input['overrides']??null))throw new AuthException(422,'مشخصات نامعتبر است.','INVALID_CONTRACT_OVERRIDE');
  $overrides=self::resolvedOverrides($input['overrides']);
  $confirmInvoiceUpdate=($input['confirmInvoiceUpdate']??false)===true;
  return OperationsService::transaction(function(PDO $pdo)use($uid,$aid,$id,$start,$end,$overrides,$confirmInvoiceUpdate){
   $q=$pdo->prepare('SELECT * FROM contracts WHERE id=? AND agency_id=? FOR UPDATE');$q->execute([$id,$aid]);$old=$q->fetch(PDO::FETCH_ASSOC);
   if(!$old)throw new AuthException(404,'قرارداد یافت نشد.','NOT_FOUND');
   if($old['status']!=='active')throw new AuthException(409,'تنها قرارداد فعال قابل ویرایش است.','CONTRACT_NOT_ACTIVE');
   $kind=$old['party_type']==='student'?'parent':'driver';
   $snapshot=json_decode((string)$old['snapshot_json'],true)?:[];
   $values=$snapshot['values']??self::data($pdo,$aid,$kind,(int)$old['party_id']);
   unset($overrides['academicYear'],$overrides['durationMonths']);
   $values=array_replace($values,$overrides);
   $amount=(int)$old['amount'];$invoice=null;
   if($kind==='parent'){
    $student=ContractBilling::lockStudent($pdo,$aid,(int)$old['party_id']);
    $year=null;
    // Historical snapshots sometimes store 1405-06 instead of 1405-1406.
    foreach([$values['academicYear']??'', $student['academic_year']??''] as $candidate){
     try{$year=ContractBilling::year((string)$candidate);break;}catch(AuthException $ignore){}
    }
    if($year===null)throw new AuthException(422,'سال تحصیلی قرارداد و پرونده دانش‌آموز نامعتبر است؛ ابتدا پرونده را اصلاح کنید.','INVALID_CONTRACT_YEAR');
    $values['academicYear']=$year;
    $rate=(int)round((float)($values['monthlyFee']??$student['monthly_fee']));
    $period=ContractBilling::quote($year,$start,$end,$rate);
    $changed=$start!==$old['start_date']||$end!==$old['end_date'];
    if($changed)$amount=$period['amount'];
    if($amount<=0)throw new AuthException(422,'مبلغ قرارداد نامعتبر است.','CONTRACT_FEE_REQUIRED');
    $q=$pdo->prepare('SELECT invoice_id FROM student_contract_invoices WHERE agency_id=? AND contract_id=? FOR UPDATE');$q->execute([$aid,$id]);$invoice=(int)$q->fetchColumn();
    if($changed){
     if(!$confirmInvoiceUpdate)throw new AuthException(409,'برای تغییر تاریخ قرارداد، تأیید اصلاح مبلغ قرارداد و فاکتور مرتبط الزامی است.','CONTRACT_INVOICE_CONFIRMATION_REQUIRED');
     if(!$invoice)throw new AuthException(409,'قرارداد قدیمی فاقد ارتباط مالی معتبر است؛ تغییر تاریخ نیازمند تطبیق فاکتور است.','LEGACY_CONTRACT_INVOICE_REQUIRED');
     $q=$pdo->prepare("SELECT id,status FROM invoices WHERE id=? AND agency_id=? AND party_type='student' AND party_id=? FOR UPDATE");$q->execute([$invoice,$aid,$old['party_id']]);$inv=$q->fetch(PDO::FETCH_ASSOC);
     if(!$inv||$inv['status']==='cancelled')throw new AuthException(409,'فاکتور مرتبط معتبر نیست.','CONTRACT_INVOICE_CONFLICT');
     $pdo->prepare("UPDATE invoices SET amount=?,due_date=?,status=CASE WHEN (SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=invoices.id AND agency_id=invoices.agency_id)>=? THEN 'paid' ELSE 'open' END WHERE id=? AND agency_id=?")->execute([$amount,$end,$amount,$invoice,$aid]);
    }
    $values['durationMonths']=self::persian(rtrim(rtrim(number_format($period['months'],2,'.',''),'0'),'.'));
   }elseif($start!==$old['start_date']||$end!==$old['end_date']){
    throw new AuthException(409,'تغییر تاریخ قرارداد راننده نیازمند بازبینی مستقل حقوق است.','DRIVER_CONTRACT_PERIOD_LOCKED');
   }
   $values['contractNo']=self::persian((string)$old['contract_no']);
   $values['startDate']=self::jalali($start);$values['endDate']=self::jalali($end);
   $values['totalAmount']=self::persian(number_format($amount,0,'.',','));
   $values['payment40']=self::persian(number_format((int)round($amount*.4),0,'.',','));
   $values['payment20']=self::persian(number_format((int)round($amount*.2),0,'.',','));
   $template=self::template($pdo,$kind);
   $pdo->prepare('INSERT INTO contract_revisions(agency_id,contract_id,edited_by,previous_json) VALUES(?,?,?,?)')->execute([$aid,$id,$uid,json_encode($old,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)]);
   $snapshot['values']=$values;$snapshot['templateVersion']=$template['version'];
   $pdo->prepare('UPDATE contracts SET start_date=?,end_date=?,amount=?,rendered_html=?,snapshot_json=?,template_id=? WHERE id=? AND agency_id=?')->execute([$start,$end,$amount,self::document($template['body_html'],$values),json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$template['id'],$id,$aid]);
   return ['id'=>$id,'contractNo'=>$old['contract_no'],'amount'=>$amount,'invoiceId'=>$invoice];
  });
 }
 public static function issue(int $uid,int $agencyId,string $kind,array $input): array {
  self::scope($uid,$agencyId,true);
  return self::issueInternal($uid,$agencyId,$kind,$input);
 }
 /** Offline migration only: use the same validated issuance and billing transaction. */
 public static function issueAssignedStudentForMigration(int $agencyId,int $studentId): array {
  if(PHP_SAPI!=='cli')throw new \LogicException('CLI migration only');
  $pdo=Connection::get();
  $data=self::data($pdo,$agencyId,'parent',$studentId);
  $defaults=ContractBilling::defaults($data['academicYear'],ServiceFinancialBasis::monthsOfStudent(['grade'=>$data['grade'],'school_type'=>$data['schoolType'],'education_levels'=>$data['educationLevels']??''])===8.5);
  return self::issueInternal(0,$agencyId,'parent',['partyId'=>$studentId]+$defaults);
 }
  /** Serialize active driver contract issuance and reject ambiguous periods. */
  public static function assertDriverPeriodAvailable(PDO $pdo,int $agencyId,int $driverId,string $start,string $end,?int $exceptContractId=null): void {
   if(!OperationsService::validDate($start)||!OperationsService::validDate($end)||$end<$start)
    throw new AuthException(422,'بازه زمانی قرارداد راننده نامعتبر است.','INVALID_CONTRACT_DATES');
   $driver=$pdo->prepare('SELECT id FROM drivers WHERE id=? AND agency_id=? AND is_active=1 FOR UPDATE');
   $driver->execute([$driverId,$agencyId]);
   if(!$driver->fetchColumn())throw new AuthException(404,'راننده قرارداد در شرکت پیدا نشد.','DRIVER_NOT_FOUND');
   $sql="SELECT id FROM contracts WHERE agency_id=? AND party_type='driver' AND party_id=? AND status='active' AND ".
    ($exceptContractId===null?'':'id<>? AND ').
    "(start_date IS NULL OR end_date IS NULL OR start_date='0000-00-00' OR end_date='0000-00-00' OR (start_date<=? AND end_date>=?)) ORDER BY id LIMIT 1 FOR UPDATE";
   $params=[$agencyId,$driverId];if($exceptContractId!==null)$params[]=$exceptContractId;
   array_push($params,$end,$start);
   $overlap=$pdo->prepare($sql);$overlap->execute($params);$conflict=$overlap->fetchColumn();
   if($conflict!==false)throw new AuthException(409,
    'برای این راننده قرارداد فعال دیگری با بازه هم‌پوشان یا تاریخ ناقص وجود دارد؛ قرارداد پیشین را با مدرک معتبر تعیین تکلیف کنید.',
    'DRIVER_CONTRACT_PERIOD_CONFLICT',['conflictingContractId'=>(int)$conflict]);
  }
 private static function issueInternal(int $uid,int $agencyId,string $kind,array $input): array {
  $pdo=Connection::get();self::ensureSchema($pdo);ContractSchemaMaintenance::requireReady($pdo);
  if(!in_array($kind,['parent','driver'],true))throw new AuthException(422,'نوع قرارداد نامعتبر است.','INVALID_CONTRACT_TYPE');
  $partyId=filter_var($input['partyId']??null,FILTER_VALIDATE_INT);
  if($partyId===false||$partyId<1)throw new AuthException(422,'طرف قرارداد را انتخاب کنید.','INVALID_CONTRACT_PARTY');
  $start=(string)($input['startDate']??'');$end=(string)($input['endDate']??'');
  if(!OperationsService::validDate($start)||!OperationsService::validDate($end)||$end<$start)throw new AuthException(422,'بازه زمانی قرارداد نامعتبر است.','INVALID_CONTRACT_DATES');
  $amount=0;
  $values=self::data($pdo,$agencyId,$kind,(int)$partyId);
  $overrides=$input['overrides']??[];
  if(!is_array($overrides))throw new AuthException(422,'اطلاعات تکمیلی قرارداد معتبر نیست.','INVALID_CONTRACT_OVERRIDE');
  $academicYear=$values['academicYear'];
  $values=array_replace($values,self::resolvedOverrides($overrides));
  if($kind==='parent')$values['academicYear']=$academicYear;
  $required=$kind==='parent'?['guardianName','guardianNationalCode','guardianMobile','studentName','studentNationalCode','schoolName','managerName','companyName']:['driverName','driverNationalCode','managerName','companyName'];
  $labels=['guardianName'=>'نام ولی','guardianNationalCode'=>'کد ملی ولی','guardianMobile'=>'شماره همراه ولی','studentName'=>'نام دانش‌آموز','studentNationalCode'=>'کد ملی دانش‌آموز','schoolName'=>'نام مدرسه','managerName'=>'نام مدیر شرکت','companyName'=>'نام شرکت','driverName'=>'نام راننده','driverNationalCode'=>'کد ملی راننده'];
  $missing=[];
  foreach($required as $field)if(trim((string)($values[$field]??''))==='')$missing[]=$labels[$field]??$field;
  if($missing)throw new AuthException(422,'ثبت قرارداد ممکن نیست؛ اطلاعات زیر تکمیل نشده است: '.implode('، ',$missing).'. لطفاً اطلاعات پرونده دانش‌آموز، ولی یا شرکت را تکمیل و دوباره تلاش کنید.','CONTRACT_REQUIRED_DATA_MISSING');
  $template=self::template($pdo,$kind);
  return OperationsService::transaction(function(PDO $pdo)use($uid,$agencyId,$kind,$partyId,$start,$end,$amount,$values,$template) {
    if($kind==='driver')self::assertDriverPeriodAvailable($pdo,$agencyId,(int)$partyId,$start,$end);
   $annual=$kind==='driver'?self::driverAnnualAmount($pdo,$agencyId,(int)$partyId):null;
   $period=null;
   if($kind==='parent'){
    $student=ContractBilling::lockStudent($pdo,$agencyId,(int)$partyId);
    $year=ContractBilling::year((string)($student['academic_year']?:AgencySchoolTariffs::YEAR));
    $period=ContractBilling::quote($year,$start,$end,(int)round((float)$student['monthly_fee']));
    $amount=$period['amount'];
    if($amount<=0)throw new AuthException(422,'ابتدا تعرفه ماهانه معتبر دانش‌آموز را ثبت کنید.','CONTRACT_FEE_REQUIRED');
    $values['academicYear']=$year;
    $values['monthlyFee']=$student['monthly_fee'];
    $prior=ContractBilling::existing($pdo,$agencyId,(int)$partyId,$year,$start,$end,$amount);
    if($prior)return $prior;
   }
   if($annual!==null)$amount=$annual['netAnnual'];
   $contractNo=self::nextNumber($pdo);
   $months=$period['months']??0;
   unset($values['durationMonths']);
   $data=$values+['contractNo'=>self::persian($contractNo),'issueDate'=>self::jalali(date('Y-m-d')),'startDate'=>self::jalali($start),'endDate'=>self::jalali($end),
    'durationMonths'=>self::persian(rtrim(rtrim(number_format($months,2,'.',''),'0'),'.')),'totalAmount'=>self::persian(number_format($amount,0,'.',',')),
    'payment40'=>self::persian(number_format((int)round($amount*.4),0,'.',',')),
    'payment20'=>self::persian(number_format((int)round($amount*.2),0,'.',','))];
   if($annual!==null){
    $summary=[];
    foreach($annual['services'] as $row)$summary[]=$row['serviceTitle'].' ('.self::persian((string)$row['months']).' ماه، خالص '.self::persian(number_format($row['netAnnual'],0,'.',',')).' ریال)';
    $data['grossAnnual']=self::persian(number_format($annual['grossAnnual'],0,'.',','));
    $data['deductionsAnnual']=self::persian(number_format($annual['deductionsAnnual'],0,'.',','));
    $data['driverServicesSummary']=implode('؛ ',$summary);
    $data['driverDeductionRate']=self::persian((string)array_sum($annual['rates']));
   }
   $rendered=self::document((string)$template['body_html'],$data);
   $title=(string)$template['title'].' - '.($kind==='parent'?$values['studentName']:$values['driverName']);
   $pdo->prepare("INSERT INTO contracts(agency_id,title,contract_no,party_type,party_id,start_date,end_date,amount,status,template_id,rendered_html,snapshot_json,issued_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NOW())")->execute([
    $agencyId,$title,$contractNo,$kind==='parent'?'student':'driver',$partyId,$start,$end,$amount,'active',$template['id'],$rendered,
    json_encode(['templateVersion'=>$template['version'],'kind'=>$kind,'values'=>$data,'driverAnnualCalculation'=>$annual],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
   $id=(int)$pdo->lastInsertId();
   $invoiceId=$kind==='parent'?ContractBilling::invoice($pdo,$agencyId,(int)$partyId,$year,$id,$contractNo,$amount,$end):null;
   return ['id'=>$id,'contractNo'=>$contractNo,'templateVersion'=>$template['version'],'title'=>$title,'amount'=>$amount,'invoiceId'=>$invoiceId];
  });
 }
 public static function cancel(int $uid,int $aid,int $id,bool $contractOnly=false): array {
  self::scope($uid,$aid,true);Authorization::requirePermission($uid,'finance.manage');
  ContractSchemaMaintenance::requireReady(Connection::get());
  return OperationsService::transaction(function(PDO $pdo)use($uid,$aid,$id,$contractOnly){
   $q=$pdo->prepare('SELECT * FROM contracts WHERE id=? AND agency_id=? FOR UPDATE');$q->execute([$id,$aid]);$old=$q->fetch(PDO::FETCH_ASSOC);
   if(!$old)throw new AuthException(404,'قرارداد یافت نشد.','NOT_FOUND');
   if($old['status']==='cancelled')return ['id'=>$id,'cancelled'=>true,'alreadyCancelled'=>true];
   if(!in_array($old['status'],['active','draft'],true))throw new AuthException(409,'قرارداد در این وضعیت قابل حذف نیست.','CONTRACT_NOT_CANCELLABLE');
   $invoice=null;$mapping=null;$legacyPreserved=false;
   if($old['party_type']==='student'){
    ContractBilling::lockStudent($pdo,$aid,(int)$old['party_id']);
    $q=$pdo->prepare('SELECT * FROM student_contract_invoices WHERE agency_id=? AND contract_id=? FOR UPDATE');$q->execute([$aid,$id]);$mapping=$q->fetch(PDO::FETCH_ASSOC);
    if(!$mapping){
     // Only a uniquely identified automatic tuition invoice in the contract's own year may be cancelled.
     $snapshot=json_decode((string)$old['snapshot_json'],true)?:[];
     $years=[$snapshot['values']['academicYear']??''];
     $student=ContractBilling::lockStudent($pdo,$aid,(int)$old['party_id']);$years[]=$student['academic_year'];
     $year=null;
     foreach($years as $candidate){
      try{$normalized=ContractBilling::year((string)$candidate);ContractBilling::quote($normalized,(string)$old['start_date'],(string)$old['end_date'],0);$year=$normalized;break;}catch(AuthException $ignore){}
     }
     if($year!==null){
      $q=$pdo->prepare("SELECT m.*,i.amount AS invoice_amount FROM student_service_debt_invoices m JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=m.agency_id AND i.party_type='student' AND i.party_id=m.student_id WHERE m.agency_id=? AND m.student_id=? AND i.status<>'cancelled' AND NOT EXISTS(SELECT 1 FROM student_contract_invoices c WHERE c.invoice_id=m.invoice_id) FOR UPDATE");
      $q->execute([$aid,$old['party_id']]);$candidates=[];
      foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
       try{if(ContractBilling::year((string)$row['academic_year'])===$year&&(string)$row['invoice_amount']===(string)$old['amount'])$candidates[]=$row;}catch(AuthException $ignore){}
      }
      $q=$pdo->prepare("SELECT id FROM contracts WHERE agency_id=? AND party_type='student' AND party_id=? AND id<>? AND status='active' AND start_date<=? AND end_date>=? LIMIT 1 FOR UPDATE");
      $q->execute([$aid,$old['party_id'],$id,$old['end_date'],$old['start_date']]);
      if(count($candidates)===1&&!$q->fetchColumn()&&!$contractOnly)$mapping=$candidates[0];
     }
    }
    if($mapping){
     $q=$pdo->prepare("SELECT * FROM invoices WHERE id=? AND agency_id=? AND party_type='student' AND party_id=? FOR UPDATE");$q->execute([$mapping['invoice_id'],$aid,$old['party_id']]);$invoice=$q->fetch(PDO::FETCH_ASSOC);
     if(!$invoice)throw new AuthException(409,'فاکتور مرتبط معتبر نیست.','CONTRACT_INVOICE_CONFLICT');
     $q=$pdo->prepare('SELECT id FROM payments WHERE invoice_id=? AND agency_id=? LIMIT 1 FOR UPDATE');$q->execute([$invoice['id'],$aid]);
     if($q->fetchColumn()||$invoice['status']==='paid')throw new AuthException(409,'برای فاکتور قرارداد پرداخت ثبت شده است؛ ابتدا تسویه یا استرداد را از مسیر مالی بررسی کنید.','CONTRACT_HAS_PAYMENTS');
     $tables=$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
     if(in_array('payment_intents',$tables,true)){
      $q=$pdo->prepare("SELECT id FROM payment_intents WHERE invoice_id=? AND agency_id=? AND status IN ('sending','pending','uncertain','paid') LIMIT 1 FOR UPDATE");$q->execute([$invoice['id'],$aid]);
      if($q->fetchColumn())throw new AuthException(409,'درخواست پرداخت مرتبط نیازمند تعیین تکلیف است.','CONTRACT_PAYMENT_PENDING');
     }
    }else{
     $q=$pdo->prepare("SELECT id FROM invoices WHERE agency_id=? AND party_type='student' AND party_id=? AND status<>'cancelled' LIMIT 1 FOR UPDATE");$q->execute([$aid,$old['party_id']]);
     if($q->fetchColumn()){if(!$contractOnly)throw new AuthException(409,'فاکتور قطعی این قرارداد قدیمی مشخص نیست. می‌توانید فقط قرارداد را ابطال کنید؛ فاکتورها و مانده بدهی بدون تغییر باقی می‌مانند.','LEGACY_CONTRACT_INVOICE_REQUIRED');$legacyPreserved=true;}
    }
   }
   $archive=$old;$archive['revisionAction']='cancel';$archive['invoiceBeforeCancellation']=$invoice;$archive['invoiceMapping']=$mapping;$archive['legacyInvoicesPreserved']=$legacyPreserved;
   $pdo->prepare('INSERT INTO contract_revisions(agency_id,contract_id,edited_by,previous_json) VALUES(?,?,?,?)')->execute([$aid,$id,$uid,json_encode($archive,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)]);
   if($invoice){
    $pdo->prepare("UPDATE invoices SET status='cancelled' WHERE id=? AND agency_id=?")->execute([$invoice['id'],$aid]);
    $pdo->prepare('DELETE FROM student_service_debt_invoices WHERE agency_id=? AND student_id=? AND invoice_id=?')->execute([$aid,$old['party_id'],$invoice['id']]);
    $pdo->prepare('DELETE FROM student_contract_invoices WHERE agency_id=? AND contract_id=?')->execute([$aid,$id]);
   }
   $pdo->prepare("UPDATE contracts SET status='cancelled' WHERE id=? AND agency_id=?")->execute([$id,$aid]);
   return ['id'=>$id,'cancelled'=>true,'invoiceCancelled'=>(bool)$invoice,'legacyInvoicesPreserved'=>$legacyPreserved];
  });
 }
 public static function listing(int $uid,int $agencyId,string $kind): array {
  self::scope($uid,$agencyId);if(!in_array($kind,['parent','driver'],true))throw new AuthException(422,'نوع قرارداد نامعتبر است.','INVALID_CONTRACT_TYPE');
  $pdo=Connection::get();self::ensureSchema($pdo);
  $q=$pdo->prepare("SELECT id,title,contract_no,party_type,party_id,start_date,end_date,amount,status,issued_at,
    CASE WHEN rendered_html IS NULL OR rendered_html='' THEN 0 ELSE 1 END AS printable
    FROM contracts WHERE agency_id=? AND party_type=? ORDER BY id DESC");
  $q->execute([$agencyId,$kind==='parent'?'student':'driver']);
  $records=$q->fetchAll(PDO::FETCH_ASSOC);
  if($kind==='parent'&&VehicleClassSchema::exists($pdo)){
   // The financial overview must show the effective obligation on the *old*
   // contract row, not only inside the printable amendment.
   $adjust=$pdo->prepare("SELECT c.id AS contract_id,COALESCE(SUM(d.amount_irr),0) AS delta
     FROM contracts c JOIN student_contract_invoices m ON m.contract_id=c.id AND m.agency_id=c.agency_id AND m.student_id=c.party_id
     JOIN vehicle_class_debt_adjustments d ON d.agency_id=m.agency_id AND d.student_id=m.student_id
       AND ".StudentBalance::yearSql('d.academic_year')."=".StudentBalance::yearSql('m.academic_year')."
       AND d.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
     WHERE c.agency_id=? AND c.party_type='student' AND c.status<>'cancelled'
     GROUP BY c.id");
   $adjust->execute([$agencyId]);
   $byId=[];
   foreach($adjust->fetchAll(PDO::FETCH_ASSOC) as $a)$byId[(int)$a['contract_id']]=(int)$a['delta'];
   foreach($records as &$row){
    $row['original_amount']=$row['amount'];
    $row['class_adjustment_amount']=$row['status']==='cancelled'?0:($byId[(int)$row['id']]??0);
    $row['effective_amount']=(int)$row['amount']+$row['class_adjustment_amount'];
   }
   unset($row);
  }
  if($kind==='parent'&&StudentDiscountSchema::exists($pdo)){
   $q=$pdo->prepare("SELECT contract_id,COALESCE(SUM(CASE WHEN event_type='create' THEN student_discount_irr ELSE -student_discount_irr END),0) discount_irr
       FROM student_discount_financial_effects
       WHERE agency_id=? AND effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
       GROUP BY contract_id");
   $q->execute([$agencyId]);
   $amounts=[];
   foreach($q->fetchAll(PDO::FETCH_ASSOC) as $a)$amounts[(int)$a['contract_id']]=(int)$a['discount_irr'];
   foreach($records as &$row){
    $row['original_amount']=$row['original_amount']??$row['amount'];
    $row['student_discount_amount']=$row['status']==='cancelled'?0:($amounts[(int)$row['id']]??0);
    $row['effective_amount']=(int)($row['effective_amount']??$row['amount'])-$row['student_discount_amount'];
   }
   unset($row);
  }
  return $records;
 }
 /** Freeze a reconstructed copy of a SQL-imported student contract without issuing new debt. */
 public static function archiveImportedStudentContract(int $id): bool {
  if(PHP_SAPI!=='cli')throw new \LogicException('CLI migration only');
  return self::archiveImportedInternal($id,null);
 }
 public static function archiveImportedBatch(int $uid,int $agencyId,int $after): array {
  self::scope($uid,$agencyId,true);
  Authorization::requirePermission($uid,'finance.manage');
  $pdo=Connection::get();self::ensureSchema($pdo);ContractSchemaMaintenance::requireReady($pdo);
  $q=$pdo->prepare("SELECT c.id FROM contracts c JOIN student_contract_invoices m ON m.contract_id=c.id AND m.agency_id=c.agency_id AND m.student_id=c.party_id WHERE c.agency_id=? AND c.id>? AND c.party_type='student' AND (c.rendered_html IS NULL OR c.rendered_html='') ORDER BY c.id LIMIT 20");
  $q->execute([$agencyId,max(0,$after)]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$done=0;$errors=[];
  foreach($ids as $id){
   $after=(int)$id;
   try{if(self::archiveImportedInternal($after,$agencyId))++$done;}
   catch(AuthException $e){$errors[]=['id'=>$after,'message'=>$e->getMessage()];}
  }
  return ['archived'=>$done,'errors'=>$errors,'after'=>$after,'more'=>count($ids)===20];
 }
 private static function archiveImportedInternal(int $id,?int $agencyId): bool {
  return OperationsService::transaction(function(PDO $pdo)use($id,$agencyId){
   $q=$pdo->prepare("SELECT c.*,m.academic_year AS billing_year,m.invoice_id FROM contracts c JOIN student_contract_invoices m ON m.contract_id=c.id AND m.agency_id=c.agency_id AND m.student_id=c.party_id JOIN invoices i ON i.id=m.invoice_id AND i.agency_id=c.agency_id AND i.party_type='student' AND i.party_id=c.party_id WHERE c.id=? AND c.party_type='student' AND (c.rendered_html IS NULL OR c.rendered_html='') AND (? IS NULL OR c.agency_id=?) FOR UPDATE");
   $q->execute([$id,$agencyId,$agencyId]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)throw new AuthException(409,'قرارداد یا ارتباط فاکتور معتبر نیست.','CONTRACT_INVOICE_CONFLICT');
   $aid=(int)$row['agency_id'];$old=(string)$row['contract_no'];$number=$old;
   if(preg_match('/^([0-9]+)\\.0+$/D',$old,$match)){
    $number=$match[1];
    $pdo->exec("INSERT IGNORE INTO contract_number_sequence(id,next_number) VALUES(1,100000)");
    $seq=(int)$pdo->query("SELECT next_number FROM contract_number_sequence WHERE id=1 FOR UPDATE")->fetchColumn();
    $collision=$pdo->prepare("SELECT id FROM contracts WHERE id<>? AND (contract_no=? OR (contract_no REGEXP '^[0-9]+[.]0+$' AND SUBSTRING_INDEX(contract_no,'.',1)=?)) LIMIT 1");
    $collision->execute([$id,$number,$number]);
    if($collision->fetchColumn())$number=self::nextNumber($pdo);
    $pdo->prepare('UPDATE contracts SET contract_no=? WHERE id=? AND agency_id=?')->execute([$number,$id,$aid]);
    $pdo->prepare('UPDATE contract_number_sequence SET next_number=GREATEST(next_number,?) WHERE id=1')->execute([(int)$number+1]);
    $pdo->prepare('UPDATE invoices SET title=? WHERE id=? AND agency_id=? AND BINARY title=BINARY ?')->execute(['شهریه قرارداد '.$number.' · '.$row['billing_year'],$row['invoice_id'],$aid,'شهریه قرارداد '.$old.' · '.$row['billing_year']]);
   }
   $year=ContractBilling::year((string)$row['billing_year']);
   $data=self::data($pdo,$aid,'parent',(int)$row['party_id'],$year);
   $period=ContractBilling::quote($year,(string)$row['start_date'],(string)$row['end_date'],0);
   $total=(int)round((float)$row['amount']);
   $data['academicYear']=$year;
   $values=$data+['contractNo'=>self::persian($number),'issueDate'=>self::jalali((string)$row['created_at']),
    'startDate'=>self::jalali((string)$row['start_date']),'endDate'=>self::jalali((string)$row['end_date']),
    'durationMonths'=>self::persian(rtrim(rtrim(number_format($period['months'],2,'.',''),'0'),'.')),
    'totalAmount'=>self::persian(number_format($total,0,'.',',')),
    'payment40'=>self::persian(number_format((int)round($total*.4),0,'.',',')),
    'payment20'=>self::persian(number_format((int)round($total*.2),0,'.',','))];
   $template=self::template($pdo,'parent');
   $html=self::document($template['body_html'],$values);
   $snapshot=['kind'=>'parent','templateVersion'=>$template['version'],'values'=>$values,'source'=>'sql_import_reconstruction','archivedAt'=>gmdate('c'),'previousContractNo'=>$old];
   $pdo->prepare('UPDATE contracts SET rendered_html=?,snapshot_json=?,template_id=? WHERE id=? AND agency_id=?')->execute([$html,json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$template['id'],$id,$aid]);
   return true;
  });
 }
 /** Mark reconstructed printouts visibly without changing persisted issuance snapshots. */
 private static function markReconstructed(string $html): string {
  if(str_contains($html,'نسخه بازسازی‌شده'))return $html;
  $notice='<p class="contract-provenance" dir="rtl" style="font-size:11px;text-align:center;margin:12px 0">نسخه بازسازی‌شده از اطلاعات موجود؛ این سند تصویر نسخه اصلی امضاشده نیست.</p>';
  if(str_contains($html,'</body>'))return str_replace('</body>',$notice.'</body>',$html);
  return $html.$notice;
 }
 private static function vehicleClassAppendixPrint(\PDO $pdo,int $aid,int $id,string $html): string {
  // Original signed HTML and base amounts stay immutable. The appendices show
  // approved class and financial adjustments without rewriting prior invoices.
  if(!VehicleClassSchema::exists($pdo))return $html;
  $yearMatch="EXISTS(SELECT 1 FROM student_contract_invoices m
       WHERE m.agency_id=c.agency_id AND m.contract_id=c.id AND m.student_id=c.party_id
         AND ".StudentBalance::yearSql('m.academic_year')."=".StudentBalance::yearSql('d.academic_year').")";
  $query=$pdo->prepare("SELECT a.change_id,a.effective_date,a.old_class,a.new_class,ch.old_vehicle_model,ch.new_vehicle_model,
      ch.update_student_debt,ch.student_debt_effective_date,ch.decision_snapshot,c.party_type,c.party_id,c.amount AS original_amount,
      (SELECT COALESCE(SUM(d.amount_irr),0) FROM vehicle_class_debt_adjustments d
       WHERE d.agency_id=a.agency_id AND d.change_id=a.change_id
         AND c.party_type='student' AND d.student_id=c.party_id AND $yearMatch) AS adjustment_amount,
      (SELECT COALESCE(SUM(d.amount_irr),0) FROM vehicle_class_debt_adjustments d
       WHERE d.agency_id=a.agency_id AND c.party_type='student' AND d.student_id=c.party_id
         AND $yearMatch AND d.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)) AS total_due_adjustments
    FROM vehicle_class_contract_appendices a
    JOIN vehicle_class_changes ch ON ch.id=a.change_id AND ch.agency_id=a.agency_id
    JOIN contracts c ON c.id=a.contract_id AND c.agency_id=a.agency_id
    WHERE a.agency_id=? AND a.contract_id=? ORDER BY a.effective_date,a.id");
  $query->execute([$aid,$id]);$rows=$query->fetchAll(\PDO::FETCH_ASSOC);
  if(!$rows)return $html;
  $content='<section class="contract-sheet vehicle-class-contract-appendix" dir="rtl"><h2>الحاقیه تغییر تعرفه سرویس</h2><p>سند اصلی صادرشده بدون تغییر باقی می‌ماند. مبالغ زیر صرفاً تعدیل‌های مستقل و تاریخ‌دار هستند.</p>';
  foreach($rows as $entry){
   $old=htmlspecialchars((string)($entry['old_vehicle_model']??'نامشخص'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
   $new=htmlspecialchars((string)($entry['new_vehicle_model']??'نامشخص'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
   $date=htmlspecialchars(self::jalali((string)$entry['effective_date']),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
   $decision=json_decode((string)$entry['decision_snapshot'],true);
   if(($decision['source']??'')==='student_distance'){
    $content.='<div class="contract-appendix-record"><h3>اصلاح مسافت دانش‌آموز</h3><p>شماره اصلاحیه: '.self::persian((string)$entry['change_id']).' | تاریخ اثر: '.$date.'</p>'
     .'<p>مسافت قبلی: '.self::persian((string)$decision['oldDistanceKm']).' کیلومتر | مسافت جدید: '.self::persian((string)$decision['input']['distanceKm']).' کیلومتر</p>'
     .'<p>علت: '.htmlspecialchars($decision['input']['reason'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>';
   }else{
   $content.='<h3>الحاقیه تغییر کلاس خودرو</h3>';
   $content.='<div class="contract-appendix-record"><p><strong>شماره تغییر:</strong> '.self::persian((string)$entry['change_id']).' | <strong>تاریخ اعمال کلاس:</strong> '.$date.'</p>'
    .'<p>خودروی قبلی: '.$old.'، کلاس '.self::persian((string)($entry['old_class']??'—')).'</p>'
    .'<p>خودروی جدید: '.$new.'، کلاس '.self::persian((string)$entry['new_class']).'</p>';
   }
   if($entry['party_type']==='student'){
    $original=(int)$entry['original_amount'];$adjust=(int)$entry['adjustment_amount'];
    $effective=(string)($entry['student_debt_effective_date']??'');
    $future=$effective!==''&&$effective>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
    $content.='<p><strong>مبلغ قرارداد اصلی:</strong> '.self::persian(number_format($original)).' ریال</p>';
    if((int)$entry['update_student_debt']===1){
     $content.='<p><strong>تعدیل مربوط به این تغییر:</strong> '.self::persian(number_format($adjust)).' ریال، از تاریخ '.htmlspecialchars(self::jalali($effective),ENT_QUOTES,'UTF-8').($future?' (زمان‌بندی‌شده)':' (اعمال‌شده)').'</p>';
     $content.='<p><strong>تعهد اصلاح‌شده تا امروز:</strong> '.self::persian(number_format($original+(int)$entry['total_due_adjustments'])).' ریال</p>';
    }else{$content.='<p>مطابق تصمیم ثبت‌کننده، بدهی دانش‌آموز تغییر نکرده است.</p>';}
   }
   $content.='</div>';
  }
  $content.='<p>این الحاقیه به‌جای تغییر مبلغ یا متن سند امضاشده، سابقه و مبالغ تعدیل را مستند می‌کند.</p></section>';
  // The approved amendment is presented before the historical signed copy,
  // so the effective payable amount is not buried after several pages.
  // The persisted original HTML is never overwritten.
  $content='<div class="vehicle-class-amendment-front" style="direction:rtl;font-family:Vazirmatn,Tahoma,sans-serif;padding:18px;line-height:2;border:2px solid #b7d4c4;margin:12px 0;break-after:page">'.$content.'</div>';
  if(preg_match('/<body\\b[^>]*>/i',$html,$match,PREG_OFFSET_CAPTURE)){
   $position=$match[0][1]+strlen($match[0][0]);
   return substr($html,0,$position).$content.substr($html,$position);
  }
  return $content.$html;
 }

 private static function studentDiscountAppendixPrint(\PDO $pdo,int $agencyId,int $contractId,string $html): string {
  if(!StudentDiscountSchema::exists($pdo))return $html;
  $q=$pdo->prepare("SELECT a.appendix_number,a.effective_from,a.effective_to,
       a.old_amount_irr,a.discount_amount_irr,a.effective_amount_irr,a.terms,
       d.rate_milli_percent,d.reason
       FROM student_discount_contract_appendices a
       JOIN student_discounts d ON d.id=a.discount_id AND d.agency_id=a.agency_id
       WHERE a.agency_id=? AND a.contract_id=? ORDER BY a.effective_from,a.id");
  $q->execute([$agencyId,$contractId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
  if(!$rows)return $html;
  $content='<section class="contract-sheet" dir="rtl" style="font-family:Vazirmatn,Tahoma,sans-serif;padding:20px;line-height:2;break-after:page">';
  $content.='<h2>الحاقیه تخفیف حق سرویس دانش‌آموز</h2><p>قرارداد اصلی و پرداخت‌های ثبت‌شده بدون تغییر باقی می‌مانند.</p>';
  foreach($rows as $a){
   $from=htmlspecialchars(self::jalali((string)$a['effective_from']),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
   $until=(new \DateTimeImmutable((string)$a['effective_to']))->modify('-1 day')->format('Y-m-d');
   $end=htmlspecialchars(self::jalali($until),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
   $no=htmlspecialchars(self::persian((string)$a['appendix_number']),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
   $reason=htmlspecialchars((string)$a['reason'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
   $terms=htmlspecialchars((string)$a['terms'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
   $content.='<div style="border:1px solid #c0d6cc;padding:12px;margin:12px 0">'
       .'<p>شماره الحاقیه: <strong>'.$no.'</strong> | بازه: '.$from.' تا '.$end.'</p>'
       .'<p>درصد: '.self::persian(number_format((int)$a['rate_milli_percent']/1000,3)).'٪ | علت: '.$reason.'</p>'
       .'<p>مبلغ اولیه: '.self::persian(number_format((int)$a['old_amount_irr'])).' ریال</p>'
       .'<p>تخفیف: '.self::persian(number_format((int)$a['discount_amount_irr'])).' ریال</p>'
       .'<p>مبلغ اصلاح‌شده: '.self::persian(number_format((int)$a['effective_amount_irr'])).' ریال</p>'
       .'<p>'.$terms.'</p></div>';
  }
  $content.='<p>این الحاقیه صرفاً ثبت رسمی تعدیل است و به معنای امضای تازه والدین نیست.</p></section>';
  if(preg_match('/<body\\b[^>]*>/i',$html,$match,PREG_OFFSET_CAPTURE)){
   $position=$match[0][1]+strlen($match[0][0]);
   return substr($html,0,$position).$content.substr($html,$position);
  }
  return $content.$html;
 }
 /** Render applied reconstruction amendments without changing the archived contract. */
 private static function reconstructionAppendixPrint(\PDO $pdo,int $agencyId,int $contractId,string $html):string {
  if(!FinancialReconstructionService::schemaReady($pdo))return $html;
  $q=$pdo->prepare("SELECT a.run_id,a.effective_from,a.change_snapshot,r.source_type,r.source_id,r.version,
       COALESCE(d.amount_irr,0) AS residual_irr
       FROM financial_reconstruction_contract_amendments a
       JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id AND r.status='applied'
       LEFT JOIN financial_reconstruction_student_debt_adjustments d ON d.run_id=a.run_id
         AND d.agency_id=a.agency_id AND d.student_id=a.student_id
       WHERE a.agency_id=? AND a.contract_id=? ORDER BY a.effective_from,a.id");
  $q->execute([$agencyId,$contractId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
  if(!$rows)return $html;
  $esc=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
  $irr=static fn(int $v):string=>self::persian(number_format($v,0,'.',',')).' ریال';
  $content='<section class="contract-sheet" dir="rtl" style="font-family:Vazirmatn,Tahoma,sans-serif;padding:20px;line-height:2;break-after:page">';
  $content.='<h2>الحاقیه بازسازی مالی تاریخ‌دار</h2><p>اصل قرارداد و پرداخت‌ها بدون تغییر است. ارقام تعدیل فقط اختلاف باقی‌مانده پس از اصلاحات قبلی را نشان می‌دهند.</p>';
  foreach($rows as $row){
   $snapshot=json_decode((string)$row['change_snapshot'],true,512,JSON_THROW_ON_ERROR);
   $content.='<div style="border:1px solid #c0d6cc;padding:12px;margin:12px 0">'
     .'<p>شماره اصلاحیه: <strong>'.self::persian((string)$row['run_id']).'</strong> | نسخه: '.self::persian((string)$row['version'])
     .' | تاریخ اثر: '.$esc(self::jalali((string)$row['effective_from'])).'</p>';
   if(($row['source_type']??null)==='actual_start'&&isset($snapshot['oldStart'],$snapshot['newStart'])){
    $content.='<p>اصلاح تاریخ واقعی شروع خدمت: '.$esc(self::jalali($snapshot['oldStart'])).' به '.$esc(self::jalali($snapshot['newStart'])).'</p>';
    $content.='<p>مبلغ تعهد قبل: '.$irr((int)$snapshot['beforeAmountRials']).' | مبلغ تعهد بعد: '.$irr((int)$snapshot['afterAmountRials']).' | مستند: '.$esc((string)$snapshot['reference']).'</p>';
   }
   if(isset($snapshot['oldDistanceKm'],$snapshot['newDistanceKm'],$snapshot['effectiveToInclusive'])){
    $content.='<p>اصلاح مسافت تاریخی: '.self::persian((string)$snapshot['oldDistanceKm']).' به '.self::persian((string)$snapshot['newDistanceKm']).' کیلومتر | تا '.$esc(self::jalali((string)$snapshot['effectiveToInclusive'])).'</p>';
    $content.='<p>مستند: '.$esc((string)($snapshot['reference']??'')).'</p>';
   }
   if(!empty($snapshot['historicalSegments'])){
    foreach($snapshot['historicalSegments'] as $segment){
     $e=$segment['archive']['evidence'];
     $content.='<p>از '.$esc(self::jalali($segment['from'])).' تا '.$esc(self::jalali((new \DateTimeImmutable($segment['to']))->modify('-1 day')->format('Y-m-d'))).
       ' | کلاس '.self::persian((string)$e['vehicleClass']).' | شهریه قبل '.$irr((int)$e['oldParent']).' | شهریه بعد '.$irr((int)$e['newParent']).
       ' | تعدیل '.$irr((int)$segment['parentDeltaIrr']).' | مستند '.$esc($e['reference']).'</p>';
    }
   }elseif(isset($snapshot['oldParentMonthlyIrr'],$snapshot['newParentMonthlyIrr']))
    $content.='<p>نرخ ماهانه قبل: '.$irr((int)$snapshot['oldParentMonthlyIrr']).' | نرخ ماهانه بعد: '.$irr((int)$snapshot['newParentMonthlyIrr']).'</p>';
   $content.='<p>تعدیل ثبت‌شده بدهی: <strong>'.$irr((int)$row['residual_irr']).'</strong></p></div>';
  }
  $content.='<p>این الحاقیه ثبت اصلاح مالی است و به معنای امضای جدید طرف قرارداد نیست.</p></section>';
  if(preg_match('/<body\b[^>]*>/i',$html,$match,PREG_OFFSET_CAPTURE)){
   $position=$match[0][1]+strlen($match[0][0]);
   return substr($html,0,$position).$content.substr($html,$position);
  }
  return $content.$html;
 }

 public static function printable(int $uid,int $agencyId,int $contractId): array {
  self::scope($uid,$agencyId);$pdo=Connection::get();self::ensureSchema($pdo);
  $q=$pdo->prepare('SELECT id,contract_no,rendered_html,snapshot_json,issued_at,party_type,party_id,start_date,end_date,amount FROM contracts WHERE id=? AND agency_id=?');
  $q->execute([$contractId,$agencyId]);$row=$q->fetch(PDO::FETCH_ASSOC);
  if(!$row)throw new AuthException(404,'قرارداد یافت نشد.','NOT_FOUND');
  if($row['rendered_html']){
   $snapshot=json_decode((string)($row['snapshot_json']??''),true);
   $reconstructed=is_array($snapshot)&&($snapshot['source']??'')==='sql_import_reconstruction';
   // Do not alter an archived document in storage. Label reconstructed copies
   // only in the returned print view, never as an original signed issuance.
   $html=$reconstructed?self::markReconstructed((string)$row['rendered_html']):(string)$row['rendered_html'];
   return ['html'=>self::reconstructionAppendixPrint($pdo,$agencyId,$contractId,self::studentDiscountAppendixPrint($pdo,$agencyId,$contractId,self::vehicleClassAppendixPrint($pdo,$agencyId,$contractId,$html))),'contractNo'=>$row['contract_no'],'legacyReconstructed'=>$reconstructed];
  }
  // Existing records before versioned issuance have no historical content.
  // Provide an explicitly watermarked reconstruction, never claim it is the
  // original and never overwrite the legal issuance snapshot column.
  $kind=$row['party_type']==='student'?'parent':($row['party_type']==='driver'?'driver':null);
  if(!$kind||!(int)$row['party_id'])throw new AuthException(409,'نوع یا طرف قرارداد قدیمی برای بازسازی مشخص نیست.','LEGACY_CONTRACT_DATA_MISSING');
  $data=self::data($pdo,$agencyId,$kind,(int)$row['party_id']);
  $total=(int)round((float)$row['amount']);
  $months=$kind==='parent'?(preg_match('/ابتدایی|دبستان|primary|elementary/u',(string)($data['schoolType']??'').(string)($data['grade']??''))?8.5:9):0;
  $values=$data+['contractNo'=>self::persian((string)($row['contract_no']??'—')),'issueDate'=>$row['issued_at']?self::jalali((string)$row['issued_at']):'نامشخص',
   'startDate'=>self::jalali((string)($row['start_date']??'')),
   'endDate'=>self::jalali((string)($row['end_date']??'')),
   'durationMonths'=>self::persian((string)$months),
   'totalAmount'=>self::persian(number_format($total,0,'.',',')),
   'payment40'=>self::persian(number_format((int)round($total*.4),0,'.',',')),
   'payment20'=>self::persian(number_format((int)round($total*.2),0,'.',','))];
  // The current-data reconstruction must remain distinguishable from an original.
  $html=self::markReconstructed(self::document(self::template($pdo,$kind)['body_html'],$values));
  return ['html'=>self::reconstructionAppendixPrint($pdo,$agencyId,$contractId,self::studentDiscountAppendixPrint($pdo,$agencyId,$contractId,self::vehicleClassAppendixPrint($pdo,$agencyId,$contractId,$html))),'contractNo'=>$row['contract_no'],'legacyReconstructed'=>true];
 }
}
