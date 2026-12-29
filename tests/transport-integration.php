<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Domain\DomainService as D;
use ServiceYar\Domain\OperationsService as O;
use ServiceYar\Domain\StudentImport;
use ServiceYar\Auth\AuthException;
use ServiceYar\Support\Uuid;
use ServiceYar\Integrations\BaleClient;
use ServiceYar\Integrations\BalePaymentService;
use ServiceYar\Integrations\NeginSms;
use ServiceYar\Domain\PayrollDocuments;
use ServiceYar\Domain\AccountingJournal as J;

final class TestBaleClient extends BaleClient {
 public array $calls=[];public array $proof=[];
 public function request(string $method,array $body): mixed{$this->calls[]=[$method,$body];return match($method){'sendInvoice'=>['message_id'=>123],'answerPreCheckoutQuery'=>true,'inquireTransaction'=>$this->proof,default=>throw new RuntimeException('Unexpected provider method')};}
}

// This suite must only ever operate on a dedicated, explicitly opted-in database.
if(getenv('SERVICEYAR_TEST_DATABASE')!=='1'||!str_starts_with((string)config('DB_DATABASE'),'serviceyar_test'))throw new RuntimeException('Set SERVICEYAR_TEST_DATABASE=1 and use a serviceyar_test* database.');
$p=Connection::get();$p->beginTransaction();$checks=0;
function check(bool $condition,string $message): void{global $checks;if(!$condition)throw new RuntimeException($message);$checks++;}
function rejected(callable $call,string $code): void{try{$call();}catch(AuthException $e){check($e->codeName===$code,'Expected '.$code.', received '.$e->codeName);return;}throw new RuntimeException('Expected rejection: '.$code);}
function insertFixture(string $table,array $data): int{global $p;$fields=array_keys($data);$p->prepare('INSERT INTO '.$table.' ('.implode(',',$fields).') VALUES ('.implode(',',array_fill(0,count($fields),'?')).')')->execute(array_values($data));return (int)$p->lastInsertId();}
try{
 $queueIndex=$p->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='messages' AND INDEX_NAME='idx_messages_sms_queue'")->fetchColumn();
 check($queueIndex==='channel,status,id','SMS queue has an indexed global FIFO claim path');

 foreach(['contracts','invoices'] as $documentTable){
  $indexQuery=$p->prepare("SELECT INDEX_NAME,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols
   FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?
   GROUP BY INDEX_NAME HAVING cols='agency_id,party_type,party_id' OR cols LIKE 'agency_id,party_type,party_id,%'");
  $indexQuery->execute([$documentTable]);
  check((bool)$indexQuery->fetch(PDO::FETCH_ASSOC),
   'Batched tenant-scoped '.$documentTable.' queries have a covering party identity index');
 }

 $tag=bin2hex(random_bytes(4));
 $uid=insertFixture('users',['uuid'=>Uuid::v4(),'username'=>'test_'.$tag,'password_hash'=>password_hash('unused-test-password',PASSWORD_DEFAULT)]);
 $viewer=insertFixture('users',['uuid'=>Uuid::v4(),'username'=>'viewer_'.$tag,'password_hash'=>'unused']);
 $role=(int)$p->query("SELECT id FROM roles WHERE name='super_admin'")->fetchColumn();$p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$uid,$role]);
 $a=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت آزمایشی الف']);$b=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت آزمایشی ب']);

 // SMS provider isolation: credentials and gateway selection are owned by
 // super-admin settings, never by company settings or public users.
 check(\ServiceYar\Integrations\SmsProvider::selected()==='negin','Existing installations retain Negin as default SMS provider');
 rejected(fn()=>\ServiceYar\Integrations\SmsProvider::configure($viewer,['provider'=>'kavenegar']),'SUPER_ADMIN_REQUIRED');
 rejected(fn()=>\ServiceYar\Integrations\KavenegarSms::overview($viewer),'SUPER_ADMIN_REQUIRED');

 // Corrupt encrypted credentials are repairable by a super administrator.
 // Keep this fixture isolated without committing or altering real provider settings.
 $p->exec('SAVEPOINT sms_credential_recovery');
 $corrupt=$p->prepare("INSERT INTO platform_settings(setting_key,setting_value) VALUES('kavenegar_api_key_enc',?)
  ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
 $corrupt->execute(['corrupted-test-ciphertext']);
 $kavenegarState=\ServiceYar\Integrations\KavenegarSms::overview($uid);
 check(($kavenegarState['configurationError']??false)===true&&!($kavenegarState['ready']??true),
  'Super admin can view and repair corrupt encrypted Kavenegar credentials');
 $p->exec('ROLLBACK TO SAVEPOINT sms_credential_recovery');
 $p->exec('RELEASE SAVEPOINT sms_credential_recovery');

 rejected(fn()=>\ServiceYar\Settings\SettingsService::put($uid,$a,['sms_provider_selected'=>'kavenegar']),'SUPER_ADMIN_REQUIRED');
 // Old tenant settings may contain reserved keys created before validation.
 // Such values must never be returned even when legacy is_secret=0.
 $p->prepare('INSERT INTO agency_settings(agency_id,setting_key,setting_value,is_secret) VALUES(?,?,?,0)')
  ->execute([$a,'kavenegar_api_key_enc','DO_NOT_EXPOSE_TEST_SECRET']);
 $visibleSettings=\ServiceYar\Settings\SettingsService::get($uid,$a);
 check(!isset($visibleSettings['kavenegar_api_key_enc']),'Legacy tenant SMS secrets are never returned from agency settings');


 $sepandSchema=\ServiceYar\Domain\SepandSchemaMaintenance::status($uid);
 check($sepandSchema['ready']===true&&$sepandSchema['missingColumns']===[],
  'Sepand preview database requirements are verified after migration');
 $sepandReady=\ServiceYar\Domain\SepandSchemaMaintenance::repair($uid,'REPAIR_SEPAND_SCHEMA');
 check(($sepandReady['alreadyReady']??false)===true,'Sepand schema preparation is safely idempotent');
 $p->exec('SAVEPOINT qa_sepand_related_entity_import');
 $createAgencyMethod=new ReflectionMethod(\ServiceYar\Domain\SepandRegistryImport::class,'createAgency');$createAgencyMethod->setAccessible(true);
 $sepandNationalId=(string)random_int(10000000000,99999999999);$sepandCompanyName='شرکت آزمایشی سپند '.$tag;
 $createdAgency=$createAgencyMethod->invoke(null,$p,$sepandCompanyName,$sepandNationalId);
 $sameAgency=$createAgencyMethod->invoke(null,$p,$sepandCompanyName,$sepandNationalId);
 check(($createdAgency['created']??false)===true&&(int)$sameAgency['id']===(int)$createdAgency['id']&&($sameAgency['created']??true)===false,
  'Missing Sepand company is created once and reused by its unique national identity');
 $persistSchools=new ReflectionMethod(\ServiceYar\Domain\SepandStudentImport::class,'persistSchools');$persistSchools->setAccessible(true);
 $virtualSchool=-9876;$schoolSpec=['agencyId'=>$a,'code'=>'SEPAND-QA-'.$tag,'name'=>'مدرسه آزمایشی سپند '.$tag];
 $createdSchool=$persistSchools->invoke(null,$p,[$virtualSchool=>$schoolSpec]);
 $sameSchool=$persistSchools->invoke(null,$p,[$virtualSchool=>$schoolSpec]);
 check((int)($createdSchool['created']??0)===1&&(int)($sameSchool['created']??-1)===0&&isset($sameSchool['ids'][$virtualSchool]),
  'Missing Sepand school is created once and reused after a concurrent or repeated preview');
 $p->exec('ROLLBACK TO SAVEPOINT qa_sepand_related_entity_import');$p->exec('RELEASE SAVEPOINT qa_sepand_related_entity_import');
 $operator=(int)$p->query("SELECT id FROM roles WHERE name='operator'")->fetchColumn();$p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$viewer,$operator]);$p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')->execute([$a,$viewer]);
 $school=D::save($uid,$a,'schools',['name'=>'مدرسه الف','schoolType'=>'متوسطه','region'=>'1']);$otherSchool=D::save($uid,$b,'schools',['name'=>'مدرسه ب','schoolType'=>'متوسطه','region'=>'1']);
 $plan=[['name'=>'شیفت یک','pattern'=>'odd_weeks','start'=>'07:10','end'=>'12:30','holidays'=>[6]]];
 check(\ServiceYar\Domain\SchoolShifts::save($uid,$a,(int)$school['id'],['shifts'=>$plan])===$plan,'School shift schedule round trips');
 rejected(fn()=>\ServiceYar\Domain\SchoolShifts::save($viewer,$a,(int)$school['id'],['shifts'=>[]]),'FORBIDDEN');
 rejected(fn()=>\ServiceYar\Domain\SchoolShifts::get($uid,$a,(int)$otherSchool['id']),'NOT_FOUND');
 $calendar=\ServiceYar\Domain\SchoolShifts::onDate($uid,$a,(int)$school['id'],['date'=>'2026-11-01']);check(count($calendar['needsWeekAnchor'])===1,'Weekly calendar requires explicit anchor');
 $calendar=\ServiceYar\Domain\SchoolShifts::onDate($uid,$a,(int)$school['id'],['date'=>'2026-11-01','weekAnchor'=>'2026-10-31']);check(count($calendar['shifts'])===1&&$calendar['weekNumber']===1,'First anchored odd week matches');
 $calendar=\ServiceYar\Domain\SchoolShifts::onDate($uid,$a,(int)$school['id'],['date'=>'2026-11-08','weekAnchor'=>'2026-10-31']);check(count($calendar['shifts'])===0,'Even week excludes odd-week shift');
 $calendar=\ServiceYar\Domain\SchoolShifts::onDate($uid,$a,(int)$school['id'],['date'=>'2026-11-06','weekAnchor'=>'2026-10-31']);check(count($calendar['shifts'])===0,'Holiday excludes matching week');
 rejected(fn()=>\ServiceYar\Domain\SchoolShifts::onDate($uid,$a,(int)$school['id'],['date'=>'2026-11-01','weekAnchor'=>'2026-11-01']),'VALIDATION_ERROR');
 $badPlan=$plan;$badPlan[0]['end']='06:00';rejected(fn()=>\ServiceYar\Domain\SchoolShifts::save($uid,$a,(int)$school['id'],['shifts'=>$badPlan]),'VALIDATION_ERROR');
 check(\ServiceYar\Domain\SchoolShifts::get($uid,$a,(int)$school['id'])===$plan,'Invalid shift update preserves saved plan');
 $s1=D::save($uid,$a,'students',['schoolId'=>$school['id'],'firstName'=>'آرمان','lastName'=>'آزمایشی','mobile'=>'09120000001','monthlyFee'=>'1000','latitude'=>36.2,'longitude'=>59.5]);
 $s2=D::save($uid,$a,'students',['schoolId'=>$school['id'],'firstName'=>'مینا','lastName'=>'آزمایشی','mobile'=>'09120000002','monthlyFee'=>'2000']);
 $foreign=D::save($uid,$b,'students',['schoolId'=>$otherSchool['id'],'firstName'=>'دانش','lastName'=>'دیگر','mobile'=>'09120000003']);
 check(!empty($s1['uuid']),'Creation generates UUID');
 rejected(fn()=>D::save($uid,$a,'students',['schoolId'=>$otherSchool['id'],'firstName'=>'x','lastName'=>'x','mobile'=>'09120000000']),'CROSS_SCOPE_REFERENCE');
 rejected(fn()=>D::save($viewer,$a,'students',['schoolId'=>$school['id'],'firstName'=>'x','lastName'=>'x','mobile'=>'09120000000']),'FORBIDDEN');
 rejected(fn()=>D::get($viewer,$b,'students',(int)$foreign['id']),'SCOPE_FORBIDDEN');
 $p->exec('SAVEPOINT qa_student_school_distance');
 $targetSchool=D::save($uid,$a,'schools',['name'=>'مدرسه مقصد ممیزی','schoolType'=>'ابتدایی','region'=>'1']);
 $movingStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],'firstName'=>'انتقال','lastName'=>'ممیزی','mobile'=>'09000000000','grade'=>'1','academicYear'=>'1405/1406']);
 $movingInput=['schoolId'=>$targetSchool['id'],'tariffDistanceKm'=>3,'tariffVehicleClass'=>1,'feeSource'=>'taxi','confirmDistanceReprice'=>true];
 $movingReview=\ServiceYar\Domain\FinancialDependencyReview::preview($uid,$a,'students',(int)$movingStudent['id'],$movingInput,$p);
 $movingInput+=['confirmDependencyImpact'=>true,'dependencyFingerprint'=>$movingReview['previewFingerprint'],'dependencyReason'=>'آزمون انتقال مدرسه و مسافت'];
 $movedStudent=D::save($uid,$a,'students',$movingInput,(int)$movingStudent['id']);
 check((int)$movedStudent['school_id']===(int)$targetSchool['id']&&(int)$movedStudent['monthly_fee']===12090569,'School and distance changes use the newly selected school tariff');
 $movingFinance=\ServiceYar\Domain\ServiceFinanceReport::report($uid,$a,['academicYear'=>'1405/1406','months'=>8.5,'from'=>'2026-09-23','to'=>'2027-09-22'],(int)$movingStudent['id']);
 check((int)$movingFinance['items'][0]['estimated_fee']===102769837,'Half-rial annual estimates round up using exact decimal SQL');
 rejected(fn()=>D::save($uid,$a,'drivers',['firstName'=>'نامعتبر','lastName'=>'ممیزی','nationalCode'=>'123']),'INVALID_DRIVER_NATIONAL_CODE');
 $p->exec('ROLLBACK TO SAVEPOINT qa_student_school_distance');
 $p->exec('RELEASE SAVEPOINT qa_student_school_distance');
 $av=D::save($uid,$a,'vehicles',['plate'=>'QA-'.$tag,'capacity'=>4,'tariffVehicleClass'=>1]);$ad=D::save($uid,$a,'drivers',['firstName'=>'تخصیص','lastName'=>'آزمون','status'=>'active','vehicleId'=>$av['id']]);$as=D::save($uid,$a,'services',['title'=>'بدون راننده','schoolId'=>$school['id'],'capacity'=>4,'agreedAmount'=>'1250000','shift'=>'صبح']);
 $sharedPlate='42ط647-59';
 $sharedVehicle=D::save($uid,$b,'vehicles',['plate'=>$sharedPlate,'capacity'=>4,'tariffVehicleClass'=>2,'model'=>'ساینا']);
 $currentPlate=D::save($uid,$a,'vehicles',['plate'=>'52ب123-65','capacity'=>4,'tariffVehicleClass'=>2,'model'=>'پژو ۲۰۶']);
 $registry=D::searchVehicleRegistry($uid,$a,'42ط647');
 check(count($registry)===1&&$registry[0]['plate']===$sharedPlate&&$registry[0]['id']===null
  &&!$registry[0]['inCurrentAgency'],'Cross-company imported plates are searchable but foreign row ids stay hidden');
 $registryLocal=D::searchVehicleRegistry($uid,$a,'52ب123');
 check(count($registryLocal)===1&&$registryLocal[0]['id']===(int)$currentPlate['id']
  &&$registryLocal[0]['inCurrentAgency'],'Local vehicles are directly selectable from driver plate lookup');
 rejected(fn()=>D::save($viewer,$b,'drivers',['vehicleId'=>$currentPlate['id']],1),'FORBIDDEN');
 check((int)$as['agreed_amount']===1250000,'Service agreed monthly driver amount persists');
 $contract=D::save($uid,$a,'contracts',['title'=>'قرارداد آزمایشی','partyType'=>'student','partyId'=>$s1['id'],'startDate'=>'2026-10-01','endDate'=>'2027-06-01','amount'=>'1200000']);
 check((int)$contract['amount']===1200000,'Contract integer rial amount stored');
 rejected(fn()=>D::save($uid,$a,'contracts',['title'=>'بازه نامعتبر','partyType'=>'student','startDate'=>'2027-06-02','endDate'=>'2027-06-01','amount'=>'1000']),'INVALID_CONTRACT_DATES');
 rejected(fn()=>D::save($uid,$a,'contracts',['title'=>'مبلغ نامعتبر','partyType'=>'student','startDate'=>'2026-10-01','endDate'=>'2027-06-01','amount'=>'100.5']),'INVALID_CONTRACT_AMOUNT');
 rejected(fn()=>D::save($uid,$a,'contracts',['endDate'=>'2026-09-01'],(int)$contract['id']),'INVALID_CONTRACT_DATES');

 // Contract documents: both independent party types, tenant isolation and
 // immutable print snapshots across template publication.
 $p->prepare('UPDATE students SET national_code=? WHERE id=? AND agency_id=?')->execute(['1234567890',$s1['id'],$a]);
 $docApi=\ServiceYar\Domain\ContractDocuments::class;
 $preview=$docApi::draftData($uid,$a,'parent',(int)$s1['id']);
 check(($preview['values']['studentName']??'')==='آرمان آزمایشی','Parent contract preflight resolves the student by company');
 check(in_array('guardianName',$preview['missing'],true),'Missing guardian is flagged before issuance');
 $issued=$docApi::issue($uid,$a,'parent',[
  'partyId'=>(int)$s1['id'],'startDate'=>'2026-09-23','endDate'=>'2027-06-22','amount'=>76500000,
  'overrides'=>['guardianName'=>'ولی آزمایشی','guardianNationalCode'=>'1234567890','guardianMobile'=>'09120000099','managerName'=>'مدیر نمونه']
 ]);
 $legacyPrint=$docApi::printable($uid,$a,(int)$contract['id']);
 check(($legacyPrint['legacyReconstructed']??false)===true
   && str_contains($legacyPrint['html'],'نسخه بازسازی‌شده'),
   'Old contracts without issuance snapshots are labeled as reconstructions, not originals');
 // Imported archival snapshots retain their stored bytes while the print view
 // carries explicit provenance. Genuine issued snapshots must not be relabeled.
 $archivedHtml='<html><body><p>قرارداد وارداتی آزمایشی</p></body></html>';
 $p->prepare('UPDATE contracts SET rendered_html=?,snapshot_json=? WHERE id=? AND agency_id=?')->execute([
   $archivedHtml,json_encode(['source'=>'sql_import_reconstruction']),$contract['id'],$a
 ]);
 $archivedPrint=$docApi::printable($uid,$a,(int)$contract['id']);
 check(($archivedPrint['legacyReconstructed']??false)===true
   && str_contains($archivedPrint['html'],'نسخه بازسازی‌شده')
   && str_contains($archivedPrint['html'],'قرارداد وارداتی آزمایشی'),
   'Archived reconstruction is labeled without losing the print content');
 check($p->query('SELECT rendered_html FROM contracts WHERE id='.(int)$contract['id'])->fetchColumn()===$archivedHtml,
   'Printing an archived reconstruction does not mutate the persisted snapshot');
 $p->prepare('UPDATE contracts SET rendered_html=NULL,snapshot_json=NULL WHERE id=? AND agency_id=?')->execute([$contract['id'],$a]);
 rejected(fn()=>D::save($uid,$a,'contracts',['amount'=>'1'],(int)$issued['id']),'ISSUED_CONTRACT_IMMUTABLE');
 $contractAccount=\ServiceYar\Domain\StudentServiceBilling::account($uid,$a,(int)$s1['id']);
 $contractListRow=D::get($uid,$a,'students',(int)$s1['id']);
 check((float)$contractAccount['totals']['invoiced']===(float)$contractListRow['invoice_total']
   &&(float)$contractAccount['totals']['balance']===(float)$contractListRow['outstanding_fee']
   &&(float)$contractAccount['totals']['credit']===(float)$contractListRow['student_credit'],
   'Contract charges are counted once and student detail agrees with financial account');
 $savedPrint=$docApi::printable($uid,$a,(int)$issued['id'])['html'];
 check(str_contains($savedPrint,'ولی آزمایشی')&&str_contains($savedPrint,'آرمان آزمایشی'),'Print snapshot contains substituted guardian and student data');
 check(str_contains($savedPrint,'ماده -12')&&str_contains($savedPrint,'ماده -11'),'Parent reference includes final legal clauses');
 check(str_contains($savedPrint,'۱۴۰۵/۰۷/۰۱'),'Contract start date printed in Jalali');
 rejected(fn()=>$docApi::printable($uid,$b,(int)$issued['id']),'NOT_FOUND');
 $firstTemplate=$docApi::publishTemplate($uid,'parent',['title'=>'قالب اصلاح‌شده آزمایشی',
  'html'=>'<h1>نسخه جدید قرارداد {{contractNo}}</h1><p>متن نمونه جدید '.str_repeat('آزمون ',25).'{{guardianName}}</p>']);
 check((int)$firstTemplate['version']===1,'Publishing first explicit parent template increments version from fallback');
 $afterPublish=$docApi::printable($uid,$a,(int)$issued['id'])['html'];
 check($savedPrint===$afterPublish,'Printing an issued contract stays byte-for-byte immutable after template publishing');
 $p->prepare('UPDATE students SET national_code=? WHERE id=? AND agency_id=?')->execute(['1234567891',$s2['id'],$a]);
 $retry=$docApi::issue($uid,$a,'parent',[
  'partyId'=>(int)$s1['id'],'startDate'=>'2026-09-23','endDate'=>'2027-06-22','amount'=>76500000,
  'overrides'=>['guardianName'=>'ولی آزمایشی','guardianNationalCode'=>'1234567890','guardianMobile'=>'09120000099','managerName'=>'مدیر نمونه']
 ]);
 check((int)$retry['id']===(int)$issued['id']&&!empty($retry['alreadyIssued']),'Same student and year issuance is idempotent after template publication');
 $newDoc=$docApi::issue($uid,$a,'parent',[
  'partyId'=>(int)$s2['id'],'startDate'=>'2026-09-23','endDate'=>'2027-06-22','amount'=>76500000,
  'overrides'=>['guardianName'=>'ولی آزمایشی','guardianNationalCode'=>'1234567890','guardianMobile'=>'09120000099','managerName'=>'مدیر نمونه']
 ]);
 $newPrint=$docApi::printable($uid,$a,(int)$newDoc['id'])['html'];
 check(str_contains($newPrint,'نسخه جدید قرارداد')&&!str_contains($savedPrint,'نسخه جدید قرارداد'),
  'New template changes only newly issued contracts');
 check(count($docApi::listing($uid,$a,'parent'))>=2,'Parent tab lists issued document history');
 check($as['shift']==='صبح','Service shift persists from setup wizard');
 $updatedService=D::save($uid,$a,'services',['agreedAmount'=>'1250000.00'],(int)$as['id']);
 check((int)$updatedService['agreed_amount']===1250000,'Unchanged SQL decimal amount remains editable');
 rejected(fn()=>D::save($uid,$a,'services',['title'=>'مبلغ نامعتبر','schoolId'=>$school['id'],'agreedAmount'=>'12.5']),'INVALID_SERVICE_AMOUNT');
 $proposal=\ServiceYar\Domain\DriverAssignment::preview($uid,$a);check(count($proposal['items'])===1,'Assignment proposes available capacity');
 $assignment=['items'=>[['serviceId'=>(int)$as['id'],'driverId'=>(int)$ad['id']]]];
 rejected(fn()=>\ServiceYar\Domain\DriverAssignment::apply($viewer,$a,$assignment),'FORBIDDEN');
 check(\ServiceYar\Domain\DriverAssignment::apply($uid,$a,$assignment)['assigned']===1,'Selected assignment persists');
 rejected(fn()=>\ServiceYar\Domain\DriverAssignment::apply($uid,$a,$assignment),'ASSIGNMENT_CONFLICT');
 check((int)D::get($uid,$a,'services',(int)$as['id'])['driver_id']===(int)$ad['id'],'Driver remains assigned after rejected duplicate');
 $driver=D::save($uid,$a,'drivers',['firstName'=>'راننده','lastName'=>'یک']);$replacement=D::save($uid,$a,'drivers',['firstName'=>'راننده','lastName'=>'دو']);
 // Vehicle-to-driver assignment is the inverse of drivers.vehicle_id;
 // both editors must use the same transactional validation and scope.
 $inverseVehicle=D::save($uid,$a,'vehicles',['plate'=>'INV-'.$tag,'capacity'=>4,'tariffVehicleClass'=>1,'driverId'=>$driver['id']]);
 check((int)D::get($uid,$a,'drivers',(int)$driver['id'])['vehicle_id']===(int)$inverseVehicle['id'],'Vehicle editor assigns a driver on create');
 rejected(fn()=>D::save($uid,$a,'vehicles',['driverId'=>$replacement['id']],(int)$inverseVehicle['id']),'VEHICLE_ASSIGNED_TO_OTHER_DRIVER');
 D::save($uid,$a,'vehicles',['driverId'=>''],(int)$inverseVehicle['id']);
 check(D::get($uid,$a,'drivers',(int)$driver['id'])['vehicle_id']===null,'Vehicle editor removes a driver assignment');
 D::save($uid,$a,'vehicles',['driverId'=>$driver['id']],(int)$inverseVehicle['id']);
 check((int)D::get($uid,$a,'drivers',(int)$driver['id'])['vehicle_id']===(int)$inverseVehicle['id'],'Vehicle editor reassigns driver on edit');
 $inactiveVehicle=D::save($uid,$a,'vehicles',['plate'=>'INV-INACTIVE-'.$tag,'isActive'=>0,'capacity'=>4]);
 rejected(fn()=>D::save($uid,$a,'drivers',['vehicleId'=>$inactiveVehicle['id']],(int)$replacement['id']),'VEHICLE_NOT_AVAILABLE');
 rejected(fn()=>D::save($uid,$a,'vehicles',['driverId'=>$replacement['id']],(int)$inactiveVehicle['id']),'VEHICLE_NOT_AVAILABLE');
 D::save($uid,$a,'vehicles',['isActive'=>1,'driverId'=>$replacement['id']],(int)$inactiveVehicle['id']);
 check((int)D::get($uid,$a,'drivers',(int)$replacement['id'])['vehicle_id']===(int)$inactiveVehicle['id'],'Activation and assignment are atomic');
 D::save($uid,$a,'vehicles',['driverId'=>''],(int)$inverseVehicle['id']);
 check(D::get($uid,$a,'drivers',(int)$driver['id'])['vehicle_id']===null,'The existing capacity-one fixture remains independent from the inverse assignment test');

 // This fixture has an explicit driver remuneration basis. Parent tuition
 // and driver pay are distinct; assignment must never infer one from the other.
 $p->prepare('UPDATE students SET driver_base_monthly=? WHERE id=? AND agency_id=?')
   ->execute([800,$s1['id'],$a]);
 $service=D::save($uid,$a,'services',['title'=>'صبح','schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>1]);
 D::assignStudent($uid,$a,(int)$service['id'],(int)$s1['id']);check(D::get($uid,$a,'students',(int)$s1['id'])['service_status']==='assigned','Assignment updates service status');
 $studentServices=D::list($uid,$a,'services',['studentSearch'=>'آرمان آزمایشی']);
 check(array_map('intval',array_column($studentServices['items'],'id'))===[(int)$service['id']],'Student name finds only the assigned service');
 check(D::list($uid,$a,'services',['studentSearch'=>'%'])['items']===[],'Student search treats wildcards literally');
 D::assignStudent($uid,$a,(int)$service['id'],(int)$s1['id'],'نشانی اصلاحی',1);check(count(D::serviceStudents($uid,$a,(int)$service['id']))===1,'Repeated assignment remains unique');
 rejected(fn()=>D::assignStudent($uid,$a,(int)$service['id'],(int)$s2['id']),'CAPACITY_EXCEEDED');
 rejected(fn()=>D::assignStudent($uid,$a,(int)$service['id'],(int)$foreign['id']),'NOT_FOUND');
 rejected(fn()=>D::save($uid,$a,'students',['serviceStatus'=>'waiting'],(int)$s1['id']),'ASSIGNMENT_CONFLICT');
 O::bulkFees($uid,$a,['ids'=>[$s1['id'],$s2['id']],'mode'=>'percent','value'=>10]);check((float)D::get($uid,$a,'students',(int)$s1['id'])['monthly_fee']===1100.0,'Percentage change persisted');
 rejected(fn()=>O::bulkFees($uid,$a,['ids'=>[$s1['id'],$foreign['id']],'mode'=>'set','value'=>5]),'CROSS_SCOPE_REFERENCE');check((float)D::get($uid,$a,'students',(int)$s1['id'])['monthly_fee']===1100.0,'Cross-company bulk write is atomic');
 rejected(fn()=>O::bulkFees($uid,$a,['ids'=>[$s1['id'],$s2['id']],'mode'=>'decrease','value'=>2000]),'VALIDATION_ERROR');check((float)D::get($uid,$a,'students',(int)$s1['id'])['monthly_fee']===1100.0,'Failed bulk write rolls back');
 $companyAccount=D::save($uid,$a,'accounts',['code'=>'BANK-'.$tag,'title'=>'حساب بانکی شرکت','bankName'=>'بانک ملی ایران','bankAccount'=>'1234567890']);$foreignAccount=D::save($uid,$b,'accounts',['code'=>'BANK-'.$tag,'title'=>'حساب شرکت دیگر']);
 check(D::get($uid,$a,'accounts',(int)$companyAccount['id'])['bank_name']==='بانک ملی ایران','Agency bank metadata stored on accounting account');
 check((string)D::get($uid,$a,'accounts',(int)$companyAccount['id'])['bank_account']==='1234567890','Agency bank account number roundtrips');
 rejected(fn()=>D::save($uid,$a,'accounts',['code'=>'INVALID-IBAN-'.$tag,'title'=>'حساب نامعتبر','bankName'=>'بانک ملی ایران','iban'=>'IR123']),'INVALID_IBAN');
 check(count(\ServiceYar\Domain\AgencyPaymentMethods::get($uid,$a))===6,'Companies start with default payment methods');
 $customMethods=[['code'=>'cash','name'=>'پرداخت نقد','active'=>true],['code'=>'custom_1','name'=>'درگاه اختصاصی','active'=>true]];
 \ServiceYar\Settings\SettingsService::put($uid,$a,['finance_payment_methods'=>$customMethods]);
 check(count(\ServiceYar\Domain\AgencyPaymentMethods::get($uid,$a))===2,'Company can replace its method catalogue');
 check(count(\ServiceYar\Domain\AgencyPaymentMethods::get($uid,$b))===6,'Company payment methods are isolated');
 rejected(fn()=>D::save($uid,$a,'ledger',['partyType'=>'driver','partyId'=>$driver['id'],'direction'=>'payment','amount'=>10,'entryDate'=>'2026-11-01','method'=>'bank','companyAccountId'=>$companyAccount['id'],'academicYear'=>'1405-1406']),'PAYMENT_METHOD_DISABLED');
 \ServiceYar\Settings\SettingsService::put($uid,$a,['finance_payment_methods'=>\ServiceYar\Domain\AgencyPaymentMethods::DEFAULTS]);
 rejected(fn()=>D::save($uid,$a,'ledger',['partyType'=>'driver','partyId'=>$driver['id'],'direction'=>'payment','amount'=>10,'entryDate'=>'2026-11-01','method'=>'cash','academicYear'=>'1405-1406']),'COMPANY_ACCOUNT_REQUIRED');

 rejected(fn()=>D::save($uid,$a,'ledger',['partyType'=>'driver','partyId'=>$driver['id'],'direction'=>'payment','amount'=>10,'entryDate'=>'2026-11-01','method'=>'cash','companyAccountId'=>$foreignAccount['id'],'academicYear'=>'1405-1406']),'CROSS_SCOPE_REFERENCE');
 $date=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');D::save($uid,$a,'driver-work',['driverId'=>$driver['id'],'workDate'=>$date,'amount'=>1000]);D::save($uid,$a,'driver-payments',['driverId'=>$driver['id'],'paymentDate'=>$date,'amount'=>200]);D::save($uid,$a,'ledger',['partyType'=>'driver','partyId'=>$driver['id'],'direction'=>'payment','amount'=>100,'entryDate'=>$date,'method'=>'cash','companyAccountId'=>$companyAccount['id'],'academicYear'=>'1405-1406']);
 $workFilters=['driverId'=>$driver['id'],'dateFrom'=>$date,'dateTo'=>$date,'status'=>'pending'];
 check(D::list($uid,$a,'driver-work',$workFilters)['pagination']['total']===1,'Work date range includes both endpoints');
 check(D::list($uid,$a,'driver-work',array_replace($workFilters,['status'=>'approved']))['items']===[],'Work review status filters the matching dates');
 rejected(fn()=>D::list($uid,$a,'driver-work',['dateFrom'=>'2026-02-30']),'VALIDATION_ERROR');
 rejected(fn()=>D::list($uid,$a,'driver-work',['dateFrom'=>'2026-11-03','dateTo'=>'2026-11-02']),'VALIDATION_ERROR');
 $defaultRates=\ServiceYar\Domain\DriverDeductionPolicy::rates($a);
 check(array_sum($defaultRates)===18.8,'New companies use default 18.8 percent deductions');
 $customRates=['supervision'=>4,'coordination'=>1,'overhead'=>7,'insurance'=>7.8];
 \ServiceYar\Settings\SettingsService::put($uid,$a,['driver_deduction_rates'=>$customRates]);
 $customDeduction=O::driverDeductions(10000.0,$a);
 check((float)$customDeduction['deduction_rate']===19.8&&(float)$customDeduction['net_earned']===8020.0,'Saved agency deduction settings affect driver net amounts');
 rejected(fn()=>\ServiceYar\Settings\SettingsService::put($uid,$a,['driver_deduction_rates'=>['supervision'=>99,'coordination'=>1,'overhead'=>7,'insurance'=>7.8]]),'INVALID_DEDUCTION_RATES');
 \ServiceYar\Settings\SettingsService::put($uid,$a,['driver_deduction_rates'=>\ServiceYar\Domain\DriverDeductionPolicy::DEFAULTS]);
 $deductionSample=O::driverDeductions(43125000.0);
 check($deductionSample['supervision_deduction']===1293750.0&&$deductionSample['coordination_deduction']===431250.0&&$deductionSample['overhead_deduction']===3018750.0&&$deductionSample['insurance_deduction']===3363750.0&&$deductionSample['total_deductions']===8107500.0&&$deductionSample['net_earned']===35017500.0,'Default driver deductions are 3+1+7+7.8=18.8 percent');
 $pay=O::payroll($uid,$a,['from'=>$date,'to'=>$date]);$paid=array_values(array_filter($pay['items'],fn($r)=>(int)$r['id']===(int)$driver['id']))[0];check((float)$paid['gross_earned']===1000.0&&(float)$paid['total_deductions']===188.0&&(float)$paid['insurance_deduction']===78.0&&(float)$paid['balance']===512.0,'Payroll deducts 18.8 percent including 7.8 insurance before real payments');
 $p->exec('SAVEPOINT explicit_work_basis_fixture');
 $netWork=D::save($uid,$a,'driver-work',['driverId'=>$driver['id'],'workDate'=>$date,'amount'=>2000,'amountBasis'=>'driver_share']);
 $mixedPay=O::payroll($uid,$a,['from'=>$date,'to'=>$date]);$mixedRow=array_column($mixedPay['items'],null,'id')[$driver['id']];
 check((float)$mixedRow['gross_earned']===3000.0&&(float)$mixedRow['total_deductions']===188.0&&(float)$mixedRow['net_earned']===2812.0,'Recorded gross and final driver share never double deduct');
 $p->prepare("UPDATE driver_work SET amount_basis='legacy_unknown' WHERE id=?")->execute([$netWork['id']]);
 $unknown=O::payroll($uid,$a,['from'=>$date,'to'=>$date]);$unknownRow=array_column($unknown['items'],null,'id')[$driver['id']];
 check($unknownRow['recorded_basis_review_required']===true,'Unknown legacy work is flagged');
 rejected(fn()=>PayrollDocuments::create($uid,$a,['from'=>$date,'to'=>$date,'lines'=>[['driverId'=>$driver['id'],'amount'=>1]]]),'DRIVER_WORK_BASIS_REQUIRED');
 $p->exec('ROLLBACK TO SAVEPOINT explicit_work_basis_fixture');$p->exec('RELEASE SAVEPOINT explicit_work_basis_fixture');
 $p->prepare("UPDATE drivers SET status='active' WHERE id=? AND agency_id=?")->execute([$replacement['id'],$a]);
 $change=D::save($uid,$a,'driver-changes',['serviceId'=>$service['id'],'newDriverId'=>$replacement['id']]);O::changeDriver($uid,$a,(int)$change['id'],'approved',$date,'تاریخ واقعی مستند آزمون',(new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d'));check((int)D::get($uid,$a,'services',(int)$service['id'])['driver_id']===(int)$replacement['id'],'Approved dated change updates service driver');rejected(fn()=>O::changeDriver($uid,$a,(int)$change['id'],'approved',$date,'تاریخ واقعی مستند آزمون',(new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d')),'ALREADY_REVIEWED');
 rejected(fn()=>D::save($uid,$a,'driver-changes',['serviceId'=>$service['id'],'newDriverId'=>$driver['id'],'status'=>'approved']),'WORKFLOW_REQUIRED');
 D::removeStudent($uid,$a,(int)$service['id'],(int)$s1['id']);check(D::get($uid,$a,'students',(int)$s1['id'])['service_status']==='waiting','Removal restores waiting status');
 $before=(int)$p->query('SELECT COUNT(*) FROM services')->fetchColumn();rejected(fn()=>O::createGroup($uid,$a,['title'=>'bad','schoolId'=>$school['id'],'capacity'=>2,'ids'=>[$s1['id'],$foreign['id']]]),'NOT_FOUND');check((int)$p->query('SELECT COUNT(*) FROM services')->fetchColumn()===$before,'Failed group creates no orphan service');
 $group=O::createGroup($uid,$a,['title'=>'group','schoolId'=>$school['id'],'capacity'=>2,'ids'=>[$s1['id'],$s2['id']]]);check($group['assigned']===2,'Group creation assigns all students');
 // The operational statement keeps tariff estimates and invoice balances separate.
 $feeAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت صورت‌وضعیت آزمون']);
 $feeSchool=D::save($uid,$feeAgency,'schools',['name'=>'مدرسه صورت‌وضعیت']);
 $feeStudent=D::save($uid,$feeAgency,'students',['schoolId'=>$feeSchool['id'],'firstName'=>'سالانه','lastName'=>'آزمایشی',
   'mobile'=>'09120000992','academicYear'=>'1405/1406','tariffDistanceKm'=>5,'tariffVehicleClass'=>1]);
 insertFixture('agency_school_tariffs',['agency_id'=>$feeAgency,'academic_year'=>'1405-1406','region'=>'',
   'vehicle_class'=>1,'distance_km'=>5,'amount_irr'=>1500000]);
 $feeService=D::save($uid,$feeAgency,'services',['title'=>'سرویس صورت‌وضعیت','schoolId'=>$feeSchool['id'],'status'=>'active']);
 D::assignStudent($uid,$feeAgency,(int)$feeService['id'],(int)$feeStudent['id']);
 check((float)D::get($uid,$feeAgency,'students',(int)$feeStudent['id'])['monthly_fee']===1500000.0,'Individual assignment fills a missing fee from the agency tariff');
 $p->prepare('UPDATE students SET grade=? WHERE id=? AND agency_id=?')->execute(['ابتدایی',(int)$feeStudent['id'],$feeAgency]);
 $annualPrimary=D::list($uid,$feeAgency,'services',['search'=>'سرویس صورت‌وضعیت'])['items'][0];
 check((float)$annualPrimary['students_monthly_total']===1500000.0&&(float)$annualPrimary['students_annual_total']===12750000.0,'Primary annual service total uses 8.5 months');
 check((float)$annualPrimary['driver_net_monthly']===1218000.0&&(float)$annualPrimary['driver_deduction_total']===282000.0,'Legacy service list computes net driver monthly payment after 18.8 percent deductions');
 $serviceDetail=D::get($uid,$feeAgency,'services',(int)$feeService['id']);
 check((float)$serviceDetail['driver_net_monthly']===1218000.0,'Legacy service detail exposes net driver monthly amount');
 $primaryStudent=D::get($uid,$feeAgency,'students',(int)$feeStudent['id']);
 check((float)$primaryStudent['annual_months']===8.5&&(float)$primaryStudent['annual_fee']===12750000.0,'Student detail shows 8.5-month annual fee');
 $primaryList=D::list($uid,$feeAgency,'students',['search'=>'آزمایشی'])['items'];
 check(count(array_filter($primaryList,fn($r)=>(int)$r['id']===(int)$feeStudent['id']&&(float)$r['annual_fee']===12750000.0))===1,'Existing student list includes calculated annual fee');
 $p->prepare('UPDATE students SET grade=? WHERE id=? AND agency_id=?')->execute(['متوسطه',(int)$feeStudent['id'],$feeAgency]);
 $annualSecondary=D::list($uid,$feeAgency,'services',['search'=>'سرویس صورت‌وضعیت'])['items'][0];
 check((float)$annualSecondary['students_annual_total']===13500000.0,'Secondary annual service total uses 9 months');
 $secondaryStudent=D::get($uid,$feeAgency,'students',(int)$feeStudent['id']);
 check((float)$secondaryStudent['annual_months']===9.0&&(float)$secondaryStudent['annual_fee']===13500000.0,'Student detail recalculates annual fee after grade change');
 $p->prepare("UPDATE schools SET school_type='متوسطه اول' WHERE id=? AND agency_id=?")->execute([(int)$feeSchool['id'],$feeAgency]);
 $p->prepare('UPDATE students SET grade=? WHERE id=? AND agency_id=?')->execute(['1',(int)$feeStudent['id'],$feeAgency]);
 $secondaryGradeOne=D::get($uid,$feeAgency,'students',(int)$feeStudent['id']);
 check((float)$secondaryGradeOne['annual_months']===9.0,'Grade one in secondary school is not classified as primary');
 $invoiceId=insertFixture('invoices',['agency_id'=>$feeAgency,'title'=>'قسط سرویس','party_type'=>'student',
   'party_id'=>$feeStudent['id'],'amount'=>'1200000.50','issue_date'=>'2026-10-01','status'=>'open']);
 foreach([['2026-10-05','200000.25'],['2026-10-06','100000.00'],['2027-10-10','400000.00']] as [$paidAt,$paid]){
   insertFixture('payments',['agency_id'=>$feeAgency,'invoice_id'=>$invoiceId,'amount'=>$paid,'payment_date'=>$paidAt]);
 }
 $filter=['academicYear'=>'1405/1406','months'=>9,'from'=>'2026-09-23','to'=>'2027-09-22'];
 $feeReport=\ServiceYar\Domain\ServiceFinanceReport::report($uid,$feeAgency,$filter);
 $item=$feeReport['items'][0];
 check($feeReport['totals']['student_count']===1&&(float)$item['estimated_fee']===13500000.0,'Annual estimate uses saved rate and explicit service months');
 $halfYear=\ServiceYar\Domain\ServiceFinanceReport::report($uid,$feeAgency,['months'=>8.5]+$filter,(int)$feeStudent['id']);
 check($halfYear['months']===8.5&&(float)$halfYear['items'][0]['estimated_fee']===12750000.0,'Individual report accepts the primary 8.5-month period');
 $autoInvoice=$p->prepare('SELECT i.amount FROM student_service_debt_invoices m JOIN invoices i ON i.id=m.invoice_id WHERE m.agency_id=? AND m.student_id=?');
 $autoInvoice->execute([$feeAgency,$feeStudent['id']]);$automaticDebt=(float)$autoInvoice->fetchColumn();
 check($automaticDebt===0.0,'Assignment alone does not create a tuition invoice');
 $unbilledStudent=insertFixture('students',['uuid'=>Uuid::v4(),'agency_id'=>$feeAgency,'school_id'=>$feeSchool['id'],'first_name'=>'بدهکار','last_name'=>'بدون فاکتور','mobile'=>'09120000993','academic_year'=>'1405/1406','monthly_fee'=>2000000,'service_status'=>'assigned']);
 $p->prepare('INSERT INTO service_students(service_id,student_id) VALUES(?,?)')->execute([$feeService['id'],$unbilledStudent]);
 $unbilledReport=\ServiceYar\Domain\StudentDebtors::report($uid,$feeAgency,['academicYear'=>'1405-1406','student'=>'بدون فاکتور']);
 check($unbilledReport['items']===[],'An unbilled assignment is not an enforceable student debt');
  $unbilledReceipt=insertFixture('ledger_entries',['agency_id'=>$feeAgency,'party_type'=>'student','party_id'=>$unbilledStudent,
   'direction'=>'receipt','amount'=>'100000000','entry_date'=>'2026-10-15','created_by'=>$uid]);
  $unbilledCredit=D::list($uid,$feeAgency,'students',['studentName'=>'بدون فاکتور','studentPaymentState'=>'unbilled']);
  $unbilledCreditRow=$unbilledCredit['items'][0]??[];
  check((int)($unbilledCreditRow['id']??0)===$unbilledStudent&&(float)($unbilledCreditRow['student_credit']??0)===100000000.0,
   'A receipt without an invoice remains visible as an unbilled advance');
  $creditedOnly=D::list($uid,$feeAgency,'students',['studentName'=>'بدون فاکتور','studentPaymentState'=>'credit']);
  check($creditedOnly['items']===[],'Unbilled advances are not mislabeled as post-invoice credits');
  $p->prepare('DELETE FROM ledger_entries WHERE id=?')->execute([$unbilledReceipt]);
 $p->prepare('DELETE FROM service_students WHERE student_id=?')->execute([$unbilledStudent]);
 $p->prepare('DELETE FROM students WHERE id=?')->execute([$unbilledStudent]);

 $listed=D::list($uid,$feeAgency,'students',[])['items'][0];
 $debtorFilter=['academicYear'=>'1405/1406','schoolId'=>$feeSchool['id'],'minDebt'=>(string)$listed['outstanding_fee']];
 $debtors=\ServiceYar\Domain\StudentDebtors::report($uid,$feeAgency,$debtorFilter);
 rejected(fn()=>\ServiceYar\Domain\StudentDebtors::report($uid,$feeAgency,
  ['academicYear'=>'1405-1406','student'=>['invalid']]),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\StudentDebtors::report($uid,$feeAgency,
  ['academicYear'=>'1405-1406','schoolName'=>str_repeat('a',161)]),'VALIDATION_ERROR');
 check(\ServiceYar\Domain\StudentDebtors::report($uid,$feeAgency,
  ['academicYear'=>'1405-1406','student'=>'%_'])['items']===[],
  'Debtor search treats SQL LIKE wildcard symbols literally');

 check(count($debtors['items'])===1&&(float)$debtors['items'][0]['debt']===(float)$listed['outstanding_fee']
   &&(float)$debtors['items'][0]['paid']===(float)$listed['paid_total']&&(float)$debtors['items'][0]['paid']>0
   &&(float)$debtors['items'][0]['monthly_fee']===(float)$listed['monthly_fee']
   &&(float)$debtors['items'][0]['invoice_total']===(float)$listed['invoice_total']
   &&(float)$debtors['items'][0]['debt_basis']===(float)$listed['invoice_total']
   &&$debtors['items'][0]['balance_source']==='invoiced',
   'Debtor report matches list balances and includes payments outside the linked annual invoice');

 // School debtors are exact per-period, read-only and use the same filtered
 // result set for pagination and exports.
 $schoolDebtorStudents=[];$schoolDebtorInvoices=[];$schoolDebtorPayments=[];$schoolDebtorLedger=[];
 $addReportStudent=function(string $first,string $code,string $mobile,int $schoolId,string $monthlyFee='0.00')use($feeAgency,&$schoolDebtorStudents):int{
   $id=insertFixture('students',['uuid'=>\ServiceYar\Support\Uuid::v4(),'agency_id'=>$feeAgency,'school_id'=>$schoolId,
     'first_name'=>$first,'last_name'=>'گزارش مدارس','national_code'=>$code,'mobile'=>$mobile,'grade'=>'پایه سوم',
     'academic_year'=>'1405-1406','monthly_fee'=>$monthlyFee,'service_status'=>'waiting']);
   $schoolDebtorStudents[]=$id;return $id;
 };
 $addReportInvoice=function(int $student,string $year,string $amount,string $status='open',bool $linked=true)use($feeAgency,$feeService,&$schoolDebtorInvoices):int{
   $id=insertFixture('invoices',['agency_id'=>$feeAgency,'title'=>'فاکتور گزارش مدرسه','party_type'=>'student','party_id'=>$student,
     'amount'=>$amount,'status'=>$status,'issue_date'=>'2026-10-01']);
   $schoolDebtorInvoices[]=$id;
   if($linked)insertFixture('student_service_debt_invoices',['agency_id'=>$feeAgency,'student_id'=>$student,
     'academic_year'=>$year,'invoice_id'=>$id,'service_id'=>$feeService['id']]);
   return $id;
 };
 $addReportPayment=function(int $invoice,string $amount)use($feeAgency,&$schoolDebtorPayments):void{
   $schoolDebtorPayments[]=insertFixture('payments',['agency_id'=>$feeAgency,'invoice_id'=>$invoice,'amount'=>$amount,'payment_date'=>'2026-10-15']);
 };
 $reportPartial=$addReportStudent('بدهکار ناقص','0000000101','09120000970',(int)$feeSchool['id'],'100.10');
 $partialOldInvoice=$addReportInvoice($reportPartial,'1404-1405','900.00');$addReportPayment($partialOldInvoice,'800.00');
 $partialInvoice=$addReportInvoice($reportPartial,'1405-1406','1000.25');$addReportPayment($partialInvoice,'250.10');
 $reportOtherDebt=$addReportStudent('بدهکار دوم','0000000102','09120000971',(int)$feeSchool['id'],'200.20');
 $otherDebtInvoice=$addReportInvoice($reportOtherDebt,'1405-1406','400.25');
 $reportFull=$addReportStudent('پرداخت کامل','0000000103','09120000972',(int)$feeSchool['id']);
 $fullInvoice=$addReportInvoice($reportFull,'1405-1406','500.00');$addReportPayment($fullInvoice,'500.00');
 $reportZero=$addReportStudent('مبلغ صفر','0000000104','09120000973',(int)$feeSchool['id']);
 $zeroInvoice=$addReportInvoice($reportZero,'1405-1406','0.00');
 $reportCancelled=$addReportStudent('فاکتور ابطال','0000000105','09120000974',(int)$feeSchool['id']);
 $cancelledInvoice=$addReportInvoice($reportCancelled,'1405-1406','700.00','cancelled');$addReportPayment($cancelledInvoice,'100.00');
 $reportRefund=$addReportStudent('برگشت وجه','0000000106','09120000975',(int)$feeSchool['id']);
 $refundInvoice=$addReportInvoice($reportRefund,'','100.50','open',false);$addReportPayment($refundInvoice,'60.25');
 $schoolOutside=D::save($uid,$feeAgency,'schools',['name'=>'مدرسه جداگانه برای گزارش بدهکاران']);
 $reportOtherSchool=$addReportStudent('مدرسه دیگر','0000000107','09120000976',(int)$schoolOutside['id']);
 $outsideInvoice=$addReportInvoice($reportOtherSchool,'1405-1406','999.99');
 $schoolRefund=insertFixture('ledger_entries',['agency_id'=>$feeAgency,'party_type'=>'student','party_id'=>$reportRefund,
   'direction'=>'payment','amount'=>'10.00','entry_date'=>'2026-10-15','created_by'=>$uid]);
 $schoolLegacyReceipt=insertFixture('ledger_entries',['agency_id'=>$feeAgency,'party_type'=>'student','party_id'=>$reportOtherSchool,
   'direction'=>'receipt','amount'=>'35.25','entry_date'=>'2026-10-15','created_by'=>$uid]);
 $schoolDebtorLedger[]=$schoolRefund;$schoolDebtorLedger[]=$schoolLegacyReceipt;
 $allocationPreview=\ServiceYar\Domain\LedgerAcademicYearAttribution::preview($uid,$feeAgency,
   ['schoolId'=>$schoolOutside['id'],'academicYear'=>'۱۴۰۵/۱۴۰۶']);
 check($allocationPreview['entryCount']===1&&$allocationPreview['studentCount']===1
   &&$allocationPreview['totalAmount']==='35.25'&&$allocationPreview['academicYear']==='1405-1406',
   'Legacy receipt preview is tenant and school scoped with exact amount and normalized Jalali year');
 rejected(fn()=>\ServiceYar\Domain\LedgerAcademicYearAttribution::applySchoolReceipts($uid,$feeAgency,[
   'schoolId'=>$schoolOutside['id'],'academicYear'=>'1405-1406','reason'=>'دریافت مربوط به دوره انتخابی است.',
    'expectedEntryCount'=>2,'expectedTotalAmount'=>'35.25','expectedSnapshotHash'=>$allocationPreview['snapshotHash'],
    'confirmation'=>'ASSIGN_UNALLOCATED_STUDENT_RECEIPTS'
 ]),'PREVIEW_STALE');
  rejected(fn()=>\ServiceYar\Domain\LedgerAcademicYearAttribution::applySchoolReceipts($uid,$feeAgency,[
    'schoolId'=>$schoolOutside['id'],'academicYear'=>'1405-1406','reason'=>'دریافت مربوط به دوره انتخابی است.',
    'expectedEntryCount'=>$allocationPreview['entryCount'],'expectedTotalAmount'=>$allocationPreview['totalAmount'],
    'expectedSnapshotHash'=>str_repeat('0',64),'confirmation'=>'ASSIGN_UNALLOCATED_STUDENT_RECEIPTS'
  ]),'PREVIEW_STALE');
 $allocationResult=\ServiceYar\Domain\LedgerAcademicYearAttribution::applySchoolReceipts($uid,$feeAgency,[
   'schoolId'=>$schoolOutside['id'],'academicYear'=>'1405-1406','reason'=>'دریافت مربوط به دوره انتخابی است.',
   'expectedEntryCount'=>$allocationPreview['entryCount'],'expectedTotalAmount'=>$allocationPreview['totalAmount'],
    'expectedSnapshotHash'=>$allocationPreview['snapshotHash'],
   'confirmation'=>'ASSIGN_UNALLOCATED_STUDENT_RECEIPTS'
 ]);
 check($allocationResult['entryCount']===1&&$allocationResult['totalAmount']==='35.25',
   'Bulk receipt classification appends one auditable period event without changing its posted amount');
 $allocatedSchoolReport=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,[
   'schoolId'=>$schoolOutside['id'],'academicYear'=>'1405-1406','positiveOnly'=>'0','search'=>'0000000107'
 ],true);
 $unallocatedSchoolReport=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,[
   'schoolId'=>$schoolOutside['id'],'academicYear'=>'unallocated','positiveOnly'=>'0','search'=>'0000000107'
 ],true);
 check(count($allocatedSchoolReport['items'])===1&&$allocatedSchoolReport['items'][0]['total_paid']==='35.25'
   &&$unallocatedSchoolReport['items'][0]['total_paid']==='0.00',
   'Assigned direct receipts move from unallocated into the selected school year exactly once');
 $bulkYearAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت تخصیص گروهی آزمون']);
 $bulkReceipt=insertFixture('ledger_entries',['agency_id'=>$bulkYearAgency,'party_type'=>'student','party_id'=>900001,'direction'=>'receipt','amount'=>'100.25','entry_date'=>'2026-10-15','created_by'=>$uid]);
 $bulkPayment=insertFixture('ledger_entries',['agency_id'=>$bulkYearAgency,'party_type'=>'driver','party_id'=>900002,'direction'=>'payment','amount'=>'25.75','entry_date'=>'2026-10-15','created_by'=>$uid]);
 $bulkReassigned=insertFixture('ledger_entries',['agency_id'=>$bulkYearAgency,'party_type'=>'school','party_id'=>900003,'direction'=>'receipt','amount'=>'50.00','entry_date'=>'2026-10-15','created_by'=>$uid]);
 $bulkAlreadyAssigned=insertFixture('ledger_entries',['agency_id'=>$bulkYearAgency,'party_type'=>'agency','party_id'=>$bulkYearAgency,'direction'=>'receipt','amount'=>'10.00','entry_date'=>'2026-10-15','created_by'=>$uid]);
 $bulkInactive=insertFixture('ledger_entries',['agency_id'=>$bulkYearAgency,'party_type'=>'student','party_id'=>900004,'direction'=>'payment','amount'=>'900.00','entry_date'=>'2026-10-15','is_active'=>0,'created_by'=>$uid]);
 $bulkForeign=insertFixture('ledger_entries',['agency_id'=>$b,'party_type'=>'student','party_id'=>900005,'direction'=>'receipt','amount'=>'700.00','entry_date'=>'2026-10-15','created_by'=>$uid]);
 insertFixture('ledger_entry_academic_year_events',['agency_id'=>$bulkYearAgency,'ledger_entry_id'=>$bulkReassigned,'academic_year'=>'1404-1405','reason'=>'تخصیص قبلی آزمایشی','created_by'=>$uid]);
 insertFixture('ledger_entry_academic_year_events',['agency_id'=>$bulkYearAgency,'ledger_entry_id'=>$bulkAlreadyAssigned,'academic_year'=>'1405-1406','reason'=>'تخصیص مقصد قبلی','created_by'=>$uid]);
 $allLedgerPreview=\ServiceYar\Domain\LedgerAcademicYearAttribution::previewAll($uid,$bulkYearAgency,['academicYear'=>'۱۴۰۵/۱۴۰۶']);
 check($allLedgerPreview['activeEntryCount']===4&&$allLedgerPreview['entryCount']===3&&$allLedgerPreview['receiptCount']===2&&$allLedgerPreview['paymentCount']===1
   &&$allLedgerPreview['receiptAmount']==='150.25'&&$allLedgerPreview['paymentAmount']==='25.75'&&$allLedgerPreview['canApply']===true,
   'Company-wide preview separates exact receipt and payment totals, reassigns older years, and scopes active entries to one tenant');
 rejected(fn()=>\ServiceYar\Domain\LedgerAcademicYearAttribution::applyAll($uid,$bulkYearAgency,[
   'academicYear'=>'1405-1406','reason'=>'همه اسناد مربوط به سال مقصد هستند.','expectedEntryCount'=>$allLedgerPreview['entryCount'],
   'expectedReceiptAmount'=>$allLedgerPreview['receiptAmount'],'expectedPaymentAmount'=>$allLedgerPreview['paymentAmount'],
   'expectedSnapshotHash'=>str_repeat('0',64),'confirmation'=>'ASSIGN_ALL_LEDGER_ENTRIES'
 ]),'PREVIEW_STALE');
 $allLedgerResult=\ServiceYar\Domain\LedgerAcademicYearAttribution::applyAll($uid,$bulkYearAgency,[
   'academicYear'=>'1405-1406','reason'=>'همه اسناد مربوط به سال مقصد هستند.','expectedEntryCount'=>$allLedgerPreview['entryCount'],
   'expectedReceiptAmount'=>$allLedgerPreview['receiptAmount'],'expectedPaymentAmount'=>$allLedgerPreview['paymentAmount'],
   'expectedSnapshotHash'=>$allLedgerPreview['snapshotHash'],'confirmation'=>'ASSIGN_ALL_LEDGER_ENTRIES'
 ]);
 $allLedgerAfter=\ServiceYar\Domain\LedgerAcademicYearAttribution::previewAll($uid,$bulkYearAgency,['academicYear'=>'1405-1406']);
 $eventCount=$p->prepare('SELECT ledger_entry_id,COUNT(*) event_count,MAX(id) latest_id FROM ledger_entry_academic_year_events WHERE agency_id=? GROUP BY ledger_entry_id');
 $eventCount->execute([$bulkYearAgency]);$yearEvents=[];foreach($eventCount->fetchAll(PDO::FETCH_ASSOC) as $event)$yearEvents[(int)$event['ledger_entry_id']]=(int)$event['event_count'];
 $latestYear=$p->prepare('SELECT academic_year FROM ledger_entry_academic_year_events WHERE agency_id=? AND ledger_entry_id=? ORDER BY id DESC LIMIT 1');
 $latestYear->execute([$bulkYearAgency,$bulkReassigned]);$reassignedYear=$latestYear->fetchColumn();
 $amountCheck=$p->prepare('SELECT amount FROM ledger_entries WHERE agency_id=? AND id=?');$amountCheck->execute([$bulkYearAgency,$bulkReceipt]);$originalReceiptAmount=$amountCheck->fetchColumn();
 check($allLedgerResult['entryCount']===3&&$allLedgerResult['receiptCount']===2&&$allLedgerResult['paymentCount']===1
   &&$allLedgerResult['receiptAmount']==='150.25'&&$allLedgerResult['paymentAmount']==='25.75'&&$allLedgerAfter['entryCount']===0
   &&$yearEvents[$bulkReceipt]===1&&$yearEvents[$bulkPayment]===1&&$yearEvents[$bulkReassigned]===2
   &&$yearEvents[$bulkAlreadyAssigned]===1&&!isset($yearEvents[$bulkInactive])&&!isset($yearEvents[$bulkForeign])
   &&$reassignedYear==='1405-1406'&&$originalReceiptAmount==='100.25',
   'Company-wide allocation preserves posted amounts and prior audit history, skips inactive/already-target rows, and leaves other tenants unchanged');
 $schoolFilter=['schoolId'=>$feeSchool['id'],'academicYear'=>'1405-1406','pageSize'=>1];
 $schoolPage1=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['page'=>1]);
 $schoolPage2=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['page'=>2]);
 check($schoolPage1['summary']['totalCount']===2&&$schoolPage2['summary']===$schoolPage1['summary']
   &&$schoolPage1['summary']['totalDebt']==='1400.50'&&$schoolPage1['summary']['totalPaid']==='250.10'
   &&$schoolPage1['summary']['totalBalance']==='1150.40'
   &&count($schoolPage1['items'])===1&&count($schoolPage2['items'])===1,
   'School report totals cover all positive filtered results across pages with exact decimal arithmetic');
 $partialReport=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['search'=>'0000000101'],true);
 check(count($partialReport['items'])===1&&$partialReport['items'][0]['student_id']===$reportPartial
   &&$partialReport['items'][0]['total_debt']==='1000.25'&&$partialReport['items'][0]['total_paid']==='250.10'
   &&$partialReport['items'][0]['balance']==='750.15',
   'School report keeps debt and partial payment attached to the selected academic year');
 check(\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['search'=>'پایه سوم'],true)['summary']['totalCount']===2,
   'School report search includes grade and class');
 check(\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['search'=>'ناموجود'],true)['summary']===
   ['totalCount'=>0,'totalDebt'=>'0.00','totalPaid'=>'0.00','totalBalance'=>'0.00'],
   'School report returns zero totals for an empty search');
 $fullReport=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['positiveOnly'=>'0','search'=>'0000000103'],true);
 $zeroReport=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['positiveOnly'=>'0','search'=>'0000000104'],true);
 $cancelledReport=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['positiveOnly'=>'0','search'=>'0000000105'],true);
 check($fullReport['items'][0]['total_debt']==='500.00'&&$fullReport['items'][0]['total_paid']==='500.00'&&$fullReport['items'][0]['balance']==='0.00'
   &&$zeroReport['items'][0]['total_debt']==='0.00'&&$zeroReport['items'][0]['balance']==='0.00'
   &&$cancelledReport['items'][0]['total_debt']==='0.00'&&$cancelledReport['items'][0]['total_paid']==='100.00'
   &&$cancelledReport['items'][0]['balance']==='0.00',
   'Zero, fully paid and cancelled invoices follow the existing student balance rules');
 $refundReport=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,[
   'schoolId'=>$feeSchool['id'],'academicYear'=>'unallocated','search'=>'برگشت'
 ],true);
 check(count($refundReport['items'])===1&&$refundReport['items'][0]['total_debt']==='100.50'
   &&$refundReport['items'][0]['total_paid']==='50.25'&&$refundReport['items'][0]['balance']==='50.25'
   &&\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter+['search'=>'0000000106'],true)['items']===[],
   'Unallocated refund stays in its own period bucket and increases the unallocated balance');
 check(!in_array($reportOtherSchool,array_column($schoolPage1['items'],'student_id'),true)
   &&\ServiceYar\Domain\SchoolDebtorsReport::options($uid,$feeAgency)['schools']!==[]
   &&in_array((int)$feeSchool['id'],array_column(\ServiceYar\Domain\SchoolDebtorsReport::options($uid,$feeAgency)['schools'],'id'),true),
   'School debtor options and rows remain inside the selected agency and school');
 rejected(fn()=>\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,
   ['schoolId'=>$school['id'],'academicYear'=>'1405-1406']),'SCHOOL_SCOPE_FORBIDDEN');
 $schoolExport=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,$schoolFilter,true);
 check(count($schoolExport['items'])===2&&$schoolExport['summary']===$schoolPage1['summary'],
   'School export dataset uses the same filters and totals as paginated pages');

 // The all-schools workbook tab uses the canonical per-student balance for
 // the selected period, then aggregates exact decimals by active tenant school.
 $summaryOptions=\ServiceYar\Domain\SchoolDebtorsReport::summaryOptions($uid,$feeAgency);
 check(in_array('1405-1406',array_column($summaryOptions['periods'],'value'),true)
   &&in_array('unallocated',array_column($summaryOptions['periods'],'value'),true),
   'All-school period options include posted years and an explicit unallocated bucket');
 $schoolSummaryFilter=['academicYear'=>'1405-1406','pageSize'=>1,'positiveOnly'=>'0'];
 $schoolSummaryPage1=\ServiceYar\Domain\SchoolDebtorsReport::summary($uid,$feeAgency,$schoolSummaryFilter+['page'=>1]);
 $schoolSummaryPage2=\ServiceYar\Domain\SchoolDebtorsReport::summary($uid,$feeAgency,$schoolSummaryFilter+['page'=>2]);
 check($schoolSummaryPage1['summary']['schoolCount']===2&&$schoolSummaryPage2['summary']===$schoolSummaryPage1['summary']
   &&count($schoolSummaryPage1['items'])===1&&count($schoolSummaryPage2['items'])===1,
   'All-school summary totals cover filtered schools across pages');
 $feeSchoolSummary=array_values(array_filter(array_merge($schoolSummaryPage1['items'],$schoolSummaryPage2['items']),
   fn($row)=>(int)$row['school_id']===(int)$feeSchool['id']))[0]??null;
 $schoolSummaryAmounts=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,
   ['schoolId'=>$feeSchool['id'],'academicYear'=>'1405-1406','positiveOnly'=>'0'],true);
 $monthlyQuery=$p->prepare('SELECT CAST(COALESCE(SUM(monthly_fee),0) AS DECIMAL(30,2)) FROM students WHERE agency_id=? AND school_id=? AND is_active=1');
 $monthlyQuery->execute([$feeAgency,$feeSchool['id']]);$monthlyExpected=(string)$monthlyQuery->fetchColumn();
 check($feeSchoolSummary!==null&&$feeSchoolSummary['total_debt']===$schoolSummaryAmounts['summary']['totalDebt']
   &&$feeSchoolSummary['total_paid']===$schoolSummaryAmounts['summary']['totalPaid']
   &&$feeSchoolSummary['total_balance']===$schoolSummaryAmounts['summary']['totalBalance']
   &&$feeSchoolSummary['monthly_amount']===$monthlyExpected,
   'School totals match the canonical student report and exact current monthly-fee sum');
 $summaryUnallocated=\ServiceYar\Domain\SchoolDebtorsReport::summary($uid,$feeAgency,
   ['academicYear'=>'unallocated','search'=>'مدرسه صورت‌وضعیت','positiveOnly'=>'0'],true);
 $studentUnallocated=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$feeAgency,
   ['schoolId'=>$feeSchool['id'],'academicYear'=>'unallocated','positiveOnly'=>'0'],true);
 check(count($summaryUnallocated['items'])===1
   &&$summaryUnallocated['items'][0]['total_debt']===$studentUnallocated['summary']['totalDebt']
   &&$summaryUnallocated['items'][0]['total_paid']===$studentUnallocated['summary']['totalPaid']
   &&$summaryUnallocated['items'][0]['total_balance']===$studentUnallocated['summary']['totalBalance'],
   'All-school unallocated period preserves direct ledger refunds without mixing school years');
 $emptySchoolSummary=\ServiceYar\Domain\SchoolDebtorsReport::summary($uid,$feeAgency,
   $schoolSummaryFilter+['search'=>'ناموجود'],true);
 check($emptySchoolSummary['items']===[]&&$emptySchoolSummary['summary']===
   ['schoolCount'=>0,'totalDebt'=>'0.00','monthlyAmount'=>'0.00','totalPaid'=>'0.00','totalBalance'=>'0.00'],
   'All-school summary returns zero totals when no school matches');
 $schoolSummaryAll=\ServiceYar\Domain\SchoolDebtorsReport::summary($uid,$feeAgency,$schoolSummaryFilter,true);
 check(!in_array((int)$otherSchool['id'],array_column($schoolSummaryAll['items'],'school_id'),true)
   &&count(array_filter($schoolSummaryAll['items'],fn($row)=>(int)$row['school_id']===(int)$schoolOutside['id']))===1,
   'All-school rows are tenant-scoped and never include another company school');

 require_once __DIR__.'/../backend/src/Reports/SchoolDebtorsSummaryWorkbook.php';
 $oneSchoolSummary=\ServiceYar\Domain\SchoolDebtorsReport::summary($uid,$feeAgency,
   $schoolSummaryFilter+['search'=>'مدرسه صورت‌وضعیت'],true);
 $summaryWorkbook=\ServiceYar\Reports\SchoolDebtorsSummaryWorkbook::build($oneSchoolSummary);
 $summaryFile=tempnam(sys_get_temp_dir(),'sy-school-summary-');$summaryZip=new ZipArchive();
 try{
   check($summaryWorkbook->saveAs($summaryFile)&&$summaryZip->open($summaryFile)===true,
     'All-school summary workbook is generated');
   $summarySheet=$summaryZip->getFromName('xl/worksheets/sheet1.xml');
   $summaryDoc=new DOMDocument();$summaryDoc->loadXML($summarySheet,LIBXML_NONET);
   $summaryPath=new DOMXPath($summaryDoc);$summaryPath->registerNamespace('s',$summaryDoc->documentElement->namespaceURI);
   check(str_contains($summarySheet,'rightToLeft="1"')&&str_contains($summarySheet,'autoFilter ref="A4:F5"')
     &&$summaryPath->evaluate('string(//s:c[@r="C5"]/s:v)')===$oneSchoolSummary['items'][0]['total_debt']
     &&$summaryPath->evaluate('string(//s:c[@r="D5"]/s:v)')===$oneSchoolSummary['items'][0]['monthly_amount']
     &&$summaryPath->evaluate('string(//s:c[@r="E5"]/s:v)')===$oneSchoolSummary['items'][0]['total_paid']
     &&$summaryPath->evaluate('string(//s:c[@r="F5"]/s:v)')===$oneSchoolSummary['items'][0]['total_balance']
     &&$summaryPath->evaluate('string(//s:c[@r="C5"]/@t)')===""
     &&$summaryPath->evaluate('string(//s:c[@r="D6"]/s:v)')===$oneSchoolSummary['summary']['monthlyAmount']
     &&str_contains(\ServiceYar\Reports\SchoolDebtorsSummaryWorkbook::filename($oneSchoolSummary),'1405-1406'),
     'Excel rows and numeric all-result totals match the filtered school report');
 }finally{$summaryZip->close();@unlink($summaryFile);}

 require_once __DIR__.'/../backend/src/Reports/SchoolDebtorsWorkbook.php';
 $reportWorkbook=\ServiceYar\Reports\SchoolDebtorsWorkbook::build($schoolExport);
 $reportFile=tempnam(sys_get_temp_dir(),'sy-school-debtors-');$reportZip=new ZipArchive();
 try{
   check($reportWorkbook->saveAs($reportFile)&&$reportZip->open($reportFile)===true,'School debtor workbook is generated');
   $reportSheet=$reportZip->getFromName('xl/worksheets/sheet1.xml');
   $reportDoc=new DOMDocument();$reportDoc->loadXML($reportSheet,LIBXML_NONET);$reportPath=new DOMXPath($reportDoc);$reportPath->registerNamespace('s',$reportDoc->documentElement->namespaceURI);
   check(str_contains($reportSheet,'rightToLeft="1"')&&str_contains($reportSheet,'autoFilter ref="A5:F7"')
     &&$reportPath->evaluate('string(//s:c[@r="D8"]/s:v)')==='1400.50'
     &&$reportPath->evaluate('string(//s:c[@r="E8"]/s:v)')==='250.10'
     &&$reportPath->evaluate('string(//s:c[@r="F8"]/s:v)')==='1150.40'
     &&$reportPath->evaluate('string(//s:c[@r="D8"]/@t)')===''
     ,'Excel stores the same exact all-result totals as numeric cells');
 }finally{$reportZip->close();@unlink($reportFile);}
 if($schoolDebtorLedger){$marks=implode(',',array_fill(0,count($schoolDebtorLedger),'?'));$p->prepare("DELETE FROM ledger_entry_academic_year_events WHERE agency_id=? AND ledger_entry_id IN ($marks)")->execute([$feeAgency,...$schoolDebtorLedger]);$p->prepare("DELETE FROM ledger_entries WHERE id IN ($marks)")->execute($schoolDebtorLedger);}
 if($schoolDebtorPayments){$marks=implode(',',array_fill(0,count($schoolDebtorPayments),'?'));$p->prepare("DELETE FROM payments WHERE id IN ($marks)")->execute($schoolDebtorPayments);}
 if($schoolDebtorStudents){$marks=implode(',',array_fill(0,count($schoolDebtorStudents),'?'));$p->prepare("DELETE FROM student_service_debt_invoices WHERE agency_id=? AND student_id IN ($marks)")->execute([$feeAgency,...$schoolDebtorStudents]);}
 if($schoolDebtorInvoices){$marks=implode(',',array_fill(0,count($schoolDebtorInvoices),'?'));$p->prepare("DELETE FROM invoices WHERE id IN ($marks)")->execute($schoolDebtorInvoices);}
 if($schoolDebtorStudents){$marks=implode(',',array_fill(0,count($schoolDebtorStudents),'?'));$p->prepare("DELETE FROM students WHERE agency_id=? AND id IN ($marks)")->execute([$feeAgency,...$schoolDebtorStudents]);}
 D::delete($uid,$feeAgency,'schools',(int)$schoolOutside['id']);

 $receipt=insertFixture('ledger_entries',['agency_id'=>$feeAgency,'party_type'=>'student','party_id'=>$feeStudent['id'],
   'direction'=>'receipt','amount'=>'250.50','entry_date'=>'2026-10-01','created_by'=>$uid]);
 $result=\ServiceYar\Domain\StudentDebtors::report($uid,$feeAgency,['academicYear'=>'1405-1406']);
 check((float)$result['items'][0]['paid']===(float)$listed['paid_total']+250.5
   &&(float)$result['total']===(float)round($listed['invoice_total']-$listed['paid_total']-250.5,2)
   &&\ServiceYar\Domain\StudentDebtors::report($uid,$feeAgency,$debtorFilter)['items']===[],
   'Ledger receipts increase payments and reduce the remaining debt used by the filter');
 $p->prepare('DELETE FROM ledger_entries WHERE id=?')->execute([$receipt]);
 check(abs((float)$item['invoiced']-($automaticDebt+1200000.50))<0.01
   &&$item['received']==='300000.25'
   &&abs((float)$item['balance']-($automaticDebt+900000.25))<0.01,
   'Manual invoice counted once without estimated tuition; later payments excluded');
 rejected(fn()=>\ServiceYar\Domain\ServiceFinanceReport::report($viewer,$feeAgency,$filter),'SCOPE_FORBIDDEN');
 rejected(fn()=>\ServiceYar\Domain\ServiceFinanceReport::report($uid,$feeAgency,['months'=>13]+$filter),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\ServiceFinanceReport::report($uid,$feeAgency,$filter,(int)$foreign['id']),'NOT_FOUND');
 D::removeStudent($uid,$feeAgency,(int)$feeService['id'],(int)$feeStudent['id']);
 check(\ServiceYar\Domain\ServiceFinanceReport::report($uid,$feeAgency,$filter)['items']===[],'Operational report omits a removed assignment');
 $individual=\ServiceYar\Domain\ServiceFinanceReport::report($uid,$feeAgency,$filter,(int)$feeStudent['id']);
 check($individual['items'][0]['service']===null&&abs((float)$individual['items'][0]['balance']-($automaticDebt+900000.25))<0.01,'Student retains invoice history after assignment removal');
 $rows=StudentImport::map([['نام','نام خانوادگی','شماره همراه ولی'],['آزمایش','واردات','۰۹۱۲۰۰۰۰۰۰۴']]);check($rows[0]['mobile']==='09120000004','Import normalizes Persian digits');
 $studentsBefore=(int)$p->query('SELECT COUNT(*) FROM students')->fetchColumn();rejected(fn()=>StudentImport::commit($uid,$a,['schoolId'=>$school['id'],'rows'=>[$rows[0],['firstName'=>'bad','lastName'=>'bad','mobile'=>'bad']]]),'VALIDATION_ERROR');check((int)$p->query('SELECT COUNT(*) FROM students')->fetchColumn()===$studentsBefore,'Import commit rolls back on invalid row');
 $result=StudentImport::commit($uid,$a,['schoolId'=>$school['id'],'rows'=>$rows]);check($result['created']===1,'Valid import persists');
 $d=D::list($uid,$a,'students',['schoolId'=>$school['id'],'serviceStatus'=>'assigned','limit'=>1,'page'=>2]);check($d['pagination']['total']===2&&count($d['items'])===1,'Filtering and paging use same dataset');
 rejected(fn()=>O::queueMessages($uid,$a,['recipientType'=>'student','ids'=>[$s1['id'],$foreign['id']],'body'=>'test']),'CROSS_SCOPE_REFERENCE');
 $messages=O::queueMessages($uid,$a,['recipientType'=>'student','ids'=>[$s1['id']],'body'=>'test']);check($messages['delivery']==='pending_provider','Queue does not claim delivery');
 check(O::validDate('2024-02-29')&&!O::validDate('2025-02-29'),'Dates validate real calendar days');check(O::distance(['latitude'=>0,'longitude'=>0],['latitude'=>0,'longitude'=>0])===0.0,'Zero distance');
 $summary=O::summary($uid,$a);check($summary['counts']['schools']===1&&$summary['counts']['students']===3,'Dashboard aggregates tenant data');
 check(isset($summary['metrics'])&&$summary['dataScope']==='agency','Company dashboard returns agency-scoped operational metrics');
 check($summary['metrics']['assignedStudents']+$summary['metrics']['unassignedStudents']===$summary['counts']['students'],
   'Dashboard real service assignments partition active students exactly');
 check($summary['metrics']['assignedStudents']>=0
   &&$summary['metrics']['assignedStudents']<=$summary['counts']['students'],'Dashboard assignment never exceeds students');
 check($summary['metrics']['servicesWithoutActiveDriver']
   ===$summary['metrics']['activeServices']-$summary['metrics']['staffedServices'],
   'Dashboard driver coverage exactly partitions active services');
 check(array_sum(array_map(static fn($sc)=>(int)$sc['students'],$summary['schools']))===$summary['counts']['students'],
   'School breakdown matches active company student count');
 foreach($summary['schools'] as $sc){
   check((int)$sc['assigned']+(int)$sc['unassigned']===(int)$sc['students'],
     'Each school partitions real assignments');
 }
 $foreignDashboard=O::summary($uid,$b);
 check($foreignDashboard['counts']['students']===1
   &&$foreignDashboard['metrics']['assignedStudents']===0,
   'Dashboard must not include students or service assignments from other agencies');
 // Portal enrollment must come only from a verified Bale contact; the helper
 // deliberately has no public HTTP route and cannot grant access by ID.
 $parentMobile='09129990001';
 $p->prepare('INSERT INTO guardians(student_id,name,mobile,is_primary) VALUES(?,?,?,1)')
    ->execute([$s1['id'],'ولی تست',$parentMobile]);
 $parentUid=\ServiceYar\Domain\PortalService::provisionVerifiedMobile($parentMobile);
 check(is_int($parentUid)&&$parentUid>0,'Verified parent contact creates a portal-only account');
 $parentLinks=\ServiceYar\Domain\PortalService::memberships($parentUid);
 check(count($parentLinks)===1&&$parentLinks[0]['portalType']==='parent'
   &&(int)$parentLinks[0]['partyId']===(int)$s1['id'],
   'Parent portal has only its verified student membership');
 $parentView=\ServiceYar\Domain\PortalService::dashboard($parentUid,'parent',$a,(int)$s1['id']);
 check((int)$parentView['student']['id']===(int)$s1['id']
    &&$parentView['hasPassword']===false,'Parent sees own student and first-password prompt');
 rejected(fn()=>\ServiceYar\Domain\PortalService::dashboard(
   $parentUid,'parent',$b,(int)$foreign['id']),'PORTAL_FORBIDDEN');
 rejected(fn()=>\ServiceYar\Domain\PortalService::dashboard(
   $parentUid,'driver',$a,(int)$driver['id']),'PORTAL_FORBIDDEN');
 $updated=\ServiceYar\Domain\PortalService::updateProfile($parentUid,'parent',$a,
   (int)$s1['id'],['address'=>'نشانی معتبر آزمایشی']);
 check($updated['student']['address']==='نشانی معتبر آزمایشی','Parent can edit own student address');
 rejected(fn()=>\ServiceYar\Domain\PortalService::updateProfile($parentUid,'parent',$a,
   (int)$s1['id'],['monthly_fee'=>'1']),'PORTAL_PROFILE_INVALID');
 \ServiceYar\Domain\PortalService::setPassword($parentUid,'ValidPassword-ForTest#123',
    'ValidPassword-ForTest#123');
 $q=$p->prepare('SELECT password_hash FROM users WHERE id=?');$q->execute([$parentUid]);
 check(password_verify('ValidPassword-ForTest#123',$q->fetchColumn()),'Parent password is stored as strong hash');
 rejected(fn()=>\ServiceYar\Domain\PortalService::setPassword($parentUid,
   'ReplacementPassword#123','ReplacementPassword#123'),'CURRENT_PASSWORD_REQUIRED');
 $p->prepare('UPDATE drivers SET mobile=? WHERE id=? AND agency_id=?')
   ->execute(['09129990002',$driver['id'],$a]);
 $driverUid=\ServiceYar\Domain\PortalService::provisionVerifiedMobile('09129990002');
 check(is_int($driverUid)&&$driverUid>0,'Verified driver contact creates portal');
 $adminPortalTargets=\ServiceYar\Auth\AdminImpersonation::users($uid,$a)['users'];
 $targetIds=array_map(static fn($u)=>(int)$u['id'],$adminPortalTargets);
 check(in_array($parentUid,$targetIds,true)&&in_array($driverUid,$targetIds,true),
   'Company-scoped super-admin impersonation lists verified parent and driver accounts');
 $parentOnlyTargets=array_map(static fn($row)=>(int)$row['id'],
   \ServiceYar\Auth\AdminImpersonation::users($uid,$a,'parent')['users']);
 $driverOnlyTargets=array_map(static fn($row)=>(int)$row['id'],
   \ServiceYar\Auth\AdminImpersonation::users($uid,$a,'driver')['users']);
 $companyOnlyTargets=array_map(static fn($row)=>(int)$row['id'],
   \ServiceYar\Auth\AdminImpersonation::users($uid,$a,'company')['users']);
 check(in_array($parentUid,$parentOnlyTargets,true)&&!in_array($driverUid,$parentOnlyTargets,true),
   'Parent impersonation modal lists only verified parents');
 check(in_array($driverUid,$driverOnlyTargets,true)&&!in_array($parentUid,$driverOnlyTargets,true),
   'Driver impersonation modal lists only verified drivers');
 check(in_array($viewer,$companyOnlyTargets,true)&&!in_array($parentUid,$companyOnlyTargets,true)
   &&!in_array($driverUid,$companyOnlyTargets,true),
   'Company impersonation modal lists only agency-associated staff');
 rejected(fn()=>\ServiceYar\Auth\AdminImpersonation::users($uid,$a,'unexpected'),'INVALID_IMPERSONATION_PANEL');
 $foreignTargetIds=array_map(static fn($u)=>(int)$u['id'],
   \ServiceYar\Auth\AdminImpersonation::users($uid,$b)['users']);
 check(!in_array($parentUid,$foreignTargetIds,true)&&!in_array($driverUid,$foreignTargetIds,true),
   'Parent and driver impersonation candidates cannot cross company boundaries');
 $driverView=\ServiceYar\Domain\PortalService::dashboard($driverUid,'driver',$a,(int)$driver['id']);
 $expectedDriverRows=$p->prepare("SELECT COUNT(*) FROM services sv JOIN service_students ss ON ss.service_id=sv.id
   JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id AND st.is_active=1
   WHERE sv.agency_id=? AND sv.driver_id=? AND sv.is_active=1 AND sv.status<>'cancelled'");
 $expectedDriverRows->execute([$a,$driver['id']]);
 check((int)$driverView['driver']['id']===(int)$driver['id']
   &&count($driverView['students'])===(int)$expectedDriverRows->fetchColumn(),
   'Driver portal shows exactly own currently active assignments, including zero after reassignment');
 rejected(fn()=>\ServiceYar\Domain\PortalService::dashboard(
   $driverUid,'parent',$a,(int)$s1['id']),'PORTAL_FORBIDDEN');
 rejected(fn()=>\ServiceYar\Domain\PortalService::updateProfile(
   $driverUid,'driver',$a,(int)$driver['id'],['plate'=>'123']),'PORTAL_PROFILE_INVALID');
 $driverEdited=\ServiceYar\Domain\PortalService::updateProfile($driverUid,'driver',$a,
    (int)$driver['id'],['firstName'=>'راننده جدید','lastName'=>'آزمایشی',
     'bankName'=>'بانک آزمایشی','iban'=>'IR490000000000000000000000']);
 check($driverEdited['driver']['first_name']==='راننده جدید'
   &&$driverEdited['driver']['last_name']==='آزمایشی'
   &&$driverEdited['driver']['iban']==='IR490000000000000000000000',
   'Driver can safely update own legal profile and validated IBAN');
 rejected(fn()=>\ServiceYar\Domain\PortalService::updateProfile($driverUid,'driver',$a,
   (int)$driver['id'],['iban'=>'IR000000000000000000000000']),'INVALID_IBAN');
 rejected(fn()=>\ServiceYar\Domain\PortalService::updateProfile($driverUid,'driver',$a,
   (int)$driver['id'],['nationalCode'=>'1234567892']),'INVALID_NATIONAL_CODE');
 $p->prepare('UPDATE drivers SET mobile=? WHERE id=? AND agency_id=?')
   ->execute(['09129990003',$driver['id'],$a]);
 check(\ServiceYar\Domain\PortalService::memberships($driverUid)===[],
   'Changing company-registered mobile immediately invalidates stale portal membership');
 rejected(fn()=>\ServiceYar\Domain\PortalService::dashboard(
   $driverUid,'driver',$a,(int)$driver['id']),'PORTAL_FORBIDDEN');
 $p->prepare('UPDATE drivers SET mobile=? WHERE id=? AND agency_id=?')
   ->execute(['09129990002',$driver['id'],$a]);
 check(\ServiceYar\Domain\PortalService::provisionVerifiedMobile('09120009999')===null,
   'Unknown phone cannot create a portal user');

 $docs=O::saveDocument($uid,$a,(int)$driver['id'],['documentType'=>'گواهینامه','documentNo'=>'demo','expiresAt'=>'2027-01-01']);check(count(O::documents($uid,$a,(int)$driver['id']))===1,'Driver document persists');
 rejected(fn()=>O::saveDocument($uid,$b,(int)$driver['id'],['documentType'=>'x']),'CROSS_SCOPE_REFERENCE');
 D::delete($uid,$a,'services',(int)$group['service']['id']);check(D::get($uid,$a,'students',(int)$s1['id'])['service_status']==='waiting','Deactivating service synchronizes student status');
 D::save($uid,$a,'services',['isActive'=>1],(int)$group['service']['id']);check(D::get($uid,$a,'students',(int)$s1['id'])['service_status']==='assigned','Restoring service synchronizes student status');
 rejected(fn()=>D::save($uid,$a,'services',['capacity'=>1],(int)$group['service']['id']),'CAPACITY_EXCEEDED');
 $invoice=D::save($uid,$a,'invoices',['title'=>'فاکتور آزمایشی','amount'=>1234,'partyType'=>'student','partyId'=>$s1['id']]);$client=new TestBaleClient();
 $intent=BalePaymentService::create($uid,$a,['invoiceId'=>$invoice['id'],'chatId'=>'99'],$client);$repeat=BalePaymentService::create($uid,$a,['invoiceId'=>$invoice['id'],'chatId'=>'99'],$client);check($repeat['alreadyPending']===true&&count($client->calls)===1,'Repeated payment creation does not resend invoice');
 $q=$p->prepare('SELECT payload FROM payment_intents WHERE id=?');$q->execute([$intent['intent']['id']]);$payload=$q->fetchColumn();$tx='tx_'.$tag;
 $event=['id'=>$tx,'from'=>['id'=>99],'currency'=>'IRR','total_amount'=>1234,'invoice_payload'=>$payload];$pre=BalePaymentService::webhook(['pre_checkout_query'=>$event],$client);check($pre['preCheckout']===true,'Matching precheckout accepted');
 $bad=$event;$bad['total_amount']=2;$pre=BalePaymentService::webhook(['pre_checkout_query'=>$bad],$client);check($pre['preCheckout']===false,'Tampered amount rejected before checkout');
 $payment=['currency'=>'IRR','total_amount'=>1234,'invoice_payload'=>$payload,'telegram_payment_charge_id'=>$tx,'provider_payment_charge_id'=>'reference'];$client->proof=['id'=>$tx,'status'=>'pending','amount'=>1234,'userID'=>99];
 rejected(fn()=>BalePaymentService::webhook(['message'=>['successful_payment'=>$payment]],$client),'PAYMENT_UNVERIFIED');
 $client->proof['status']='paid';$client->proof['amount']=3;rejected(fn()=>BalePaymentService::webhook(['message'=>['successful_payment'=>$payment]],$client),'PAYMENT_MISMATCH');
 $client->proof['amount']=1234;$settled=BalePaymentService::webhook(['message'=>['successful_payment'=>$payment]],$client);$again=BalePaymentService::webhook(['message'=>['successful_payment'=>$payment]],$client);check($settled['paid']&&$again['duplicate']&&$again['paymentId']===$settled['paymentId'],'Verified callbacks settle exactly once');
 check(D::get($uid,$a,'invoices',(int)$invoice['id'])['status']==='paid','Verified payment closes invoice');
 $q=$p->prepare('SELECT COUNT(*) FROM payments WHERE invoice_id=?');$q->execute([$invoice['id']]);check((int)$q->fetchColumn()===1,'Callback replay creates no duplicate payment');
 rejected(fn()=>BalePaymentService::create($viewer,$a,['invoiceId'=>$invoice['id'],'chatId'=>'99'],$client),'FORBIDDEN');
 check(NeginSms::result((object)['SendSmsResult'=>-123])['accepted']===true,'Negin negative success code recognized');
 check(NeginSms::result((object)['SendSmsResult'=>12])['accepted']===false,'Negin positive error code rejected');
 check(NeginSms::result((object)['SendSmsResult'=>0,'pMessageIds'=>(object)['long'=>[1001]]])['id']==='1001','Negin provider ID preserved');
 $cash=O::ledgerReport($uid,$a,['from'=>$date,'to'=>$date]);$studentCash=array_values(array_filter($cash['items'],fn($r)=>$r['party_type']==='student'&&(int)$r['party_id']===(int)$s1['id']))[0];check((float)$studentCash['receipts']===1234.0,'Financial report includes verified invoice receipts');
 $driverCash=array_values(array_filter($cash['items'],fn($r)=>$r['party_type']==='driver'&&(int)$r['party_id']===(int)$driver['id']))[0];check((float)$driverCash['payments']===300.0,'Financial report includes driver payments and ledger');
 $driverOnly=O::ledgerReport($uid,$a,['from'=>$date,'to'=>$date,'partyType'=>'driver']);
 $studentOnly=O::ledgerReport($uid,$a,['from'=>$date,'to'=>$date,'partyType'=>'student']);
 check($driverOnly['items']!==[]&&count(array_filter($driverOnly['items'],fn($r)=>$r['party_type']!=='driver'))===0
   &&(float)$driverOnly['totals']['payments']===array_sum(array_map(static fn($r)=>(float)$r['payments'],$driverOnly['items']))
   &&count(array_filter($studentOnly['items'],fn($r)=>$r['party_type']!=='student'))===0,
   'Receipt/payment report applies separate tenant-scoped party filters and full-result totals');
 rejected(fn()=>O::ledgerReport($uid,$a,['from'=>$date,'to'=>$date,'partyType'=>'school']),'VALIDATION_ERROR');
 $row=D::save($uid,$a,'ledger',['partyType'=>'driver','partyId'=>$driver['id'],'direction'=>'receipt','amount'=>10,'entryDate'=>$date,'method'=>'cash','companyAccountId'=>$companyAccount['id'],'academicYear'=>'1405-1406']);D::delete($uid,$a,'ledger',(int)$row['id']);$visible=D::list($uid,$a,'ledger',['active'=>'1']);check(!in_array($row['id'],array_column($visible['items'],'id')),'Inactive ledger entries are hidden by active filter');
 $zipFile=tempnam(sys_get_temp_dir(),'sy-import-');$zip=new ZipArchive();$zip->open($zipFile,ZipArchive::CREATE|ZipArchive::OVERWRITE);
 $zip->addFromString('xl/sharedStrings.xml','<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>firstName</t></si><si><t>lastName</t></si><si><t>mobile</t></si><si><t>آزمایش</t></si><si><t>اکسل</t></si><si><t>09120000333</t></si></sst>');
 $zip->addFromString('xl/worksheets/sheet1.xml','<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row><row r="2"><c r="A2" t="s"><v>3</v></c><c r="B2" t="s"><v>4</v></c><c r="C2" t="s"><v>5</v></c></row></sheetData></worksheet>');$zip->close();
 try{$reader=new ReflectionMethod(StudentImport::class,'xlsx');$mapped=StudentImport::map($reader->invoke(null,$zipFile));check($mapped[0]['mobile']==='09120000333','XLSX shared strings preserve leading zero');}finally{unlink($zipFile);}
 $bom=StudentImport::map([["\xEF\xBB\xBFfirstName",'lastName','mobile'],['x','y','09120000444']]);check($bom[0]['firstName']==='x','CSV BOM is normalized');
 check(O::schoolReport($uid,$a)['items'][0]['students']==3,'School report aggregates actual students');
 rejected(fn()=>PayrollDocuments::create($uid,$a,['from'=>$date,'to'=>$date,'lines'=>[['driverId'=>$driver['id'],'amount'=>700.5]]]),'INVALID_PAYROLL_SALARY');
 $doc=PayrollDocuments::create($uid,$a,['from'=>$date,'to'=>$date,'lines'=>[['driverId'=>$driver['id'],'amount'=>700]]]);check(PayrollDocuments::get($uid,$a,$doc['id'])['status']==='draft','Payroll snapshot is a draft, not a payment');
 $policyLine=PayrollDocuments::get($uid,$a,$doc['id'])['lines'][0];
 check((string)($policyLine['policy_version']??'')==='source_aware_rational_v3'
   && $policyLine['net_earned']!==null
   && $policyLine['deductible_gross']!==null
   && $policyLine['exempt_gross']!==null
   && (int)$policyLine['earned']===(int)$policyLine['net_earned']+(int)$policyLine['total_deductions'],
   'New payroll draft snapshots store the original financial policy and reconcile gross to net');
 rejected(fn()=>PayrollDocuments::create($uid,$a,['from'=>$date,'to'=>$date,'lines'=>[['driverId'=>$driver['id'],'amount'=>700]]]),'PAYROLL_EXISTS');
 rejected(fn()=>PayrollDocuments::update($uid,$a,$doc['id'],['lines'=>[['driverId'=>$driver['id'],'amount'=>750.25]]]),'INVALID_PAYROLL_SALARY');
 PayrollDocuments::update($uid,$a,$doc['id'],['lines'=>[['driverId'=>$driver['id'],'amount'=>750]]]);check((float)PayrollDocuments::get($uid,$a,$doc['id'])['total_amount']===750.0,'Draft payroll amounts can be corrected');
 rejected(fn()=>PayrollDocuments::get($uid,$b,$doc['id']),'NOT_FOUND');PayrollDocuments::approve($uid,$a,$doc['id']);rejected(fn()=>PayrollDocuments::update($uid,$a,$doc['id'],['lines'=>[['driverId'=>$driver['id'],'amount'=>800]]]),'PAYROLL_LOCKED');
 // A current-year official tariff preview must not reprice an approved
 // historical payroll document or alter its stored financial snapshot.
 $approvedBefore=PayrollDocuments::get($uid,$a,$doc['id']);
 $officialQuote=\ServiceYar\Domain\TaxiOrganizationTariffs::quote($p,6,'1',3);
 check((int)$officialQuote['driverMonthly']===12500000,'Taxi rate uses district 6 traffic in driver remuneration');
 check((int)$officialQuote['parentMonthly']===15082019,'Taxi rate retains official parent charge');
 check(($officialQuote['parentComponents']['coordinationAllocationStatus']??'')==='pending_traffic_council_decision',
    'Official coordination share has no invented beneficiary distribution');
 $approvedAfter=PayrollDocuments::get($uid,$a,$doc['id']);
 check($approvedBefore['status']==='approved'
   && $approvedAfter['status']==='approved'
   && $approvedAfter['total_amount']===$approvedBefore['total_amount']
   && $approvedAfter['lines']===$approvedBefore['lines'],
   'New tariff calculations cannot mutate approved historical payroll snapshots');
 check(PayrollDocuments::validIban('IR490000000000000000000000')&&!PayrollDocuments::validIban('IR480000000000000000000000'),'Bank export enforces IBAN checksum');
 rejected(fn()=>D::save($uid,$a,'payments',['amount'=>1],(int)$settled['paymentId']),'VERIFIED_PAYMENT_LOCKED');
 rejected(fn()=>D::save($uid,$a,'payments',['amount'=>1,'paymentDate'=>$date,'method'=>'bale','invoiceId'=>$invoice['id']]),'WORKFLOW_REQUIRED');
 $q=$p->prepare("UPDATE messages SET status='sent' WHERE agency_id=?");$q->execute([$a]);$message=D::list($uid,$a,'messages',[])['items'][0];rejected(fn()=>D::save($uid,$a,'messages',['status'=>'queued'],(int)$message['id']),'MESSAGE_LOCKED');
 $secondSchool=D::save($uid,$a,'schools',['name'=>'مدرسه دوم همین شرکت']);$secondStudent=D::save($uid,$a,'students',['schoolId'=>$secondSchool['id'],'firstName'=>'دانش','lastName'=>'مدرسه دوم','mobile'=>'09120000777']);
 $p->prepare('UPDATE students SET driver_base_monthly=? WHERE id=? AND agency_id=?')
   ->execute([500,$secondStudent['id'],$a]);
 $multi=D::save($uid,$a,'services',['title'=>'چندمدرسه‌ای','schoolId'=>$school['id'],'capacity'=>2]);
 rejected(fn()=>O::setServiceSchools($uid,$a,(int)$multi['id'],['schoolIds'=>[$school['id'],$otherSchool['id']]]),'CROSS_SCOPE_REFERENCE');
 O::setServiceSchools($uid,$a,(int)$multi['id'],['schoolIds'=>[$school['id'],$secondSchool['id']]]);check(count(O::serviceSchools($uid,$a,(int)$multi['id']))===2,'Service supports multiple schools');
 O::assign($uid,$a,(int)$multi['id'],(int)$secondStudent['id']);check(D::get($uid,$a,'students',(int)$secondStudent['id'])['service_status']==='assigned','Secondary-school student can be assigned');
 rejected(fn()=>O::setServiceSchools($uid,$a,(int)$multi['id'],['schoolIds'=>[$school['id']]]),'SCHOOL_MISMATCH');
 $eligible=D::list($uid,$a,'students',['eligibleServiceId'=>$multi['id']]);check(!in_array($foreign['id'],array_column($eligible['items'],'id')),'Multi-school eligibility remains tenant-scoped');
 $matched=D::list($uid,$a,'students',['eligibleServiceId'=>$multi['id'],'search'=>'دانش‌مدرسه دوم']);
 check(in_array((int)$secondStudent['id'],array_map('intval',array_column($matched['items'],'id')),true),'Student search matches a joined name across a half-space in a secondary school');
 check(count(\ServiceYar\Integrations\MapService::points($uid,$a,(int)$multi['id'])['schools'])===2,'Map includes all service schools');
 D::delete($uid,$a,'students',(int)$secondStudent['id']);check(count(D::serviceStudents($uid,$a,(int)$multi['id']))===0,'Deactivating a student releases occupied capacity');
 D::save($uid,$a,'students',['isActive'=>1],(int)$secondStudent['id']);check(count(D::serviceStudents($uid,$a,(int)$multi['id']))===0,'Restoring a student does not silently reassign a route');
 $cash=D::save($uid,$a,'accounts',['code'=>'TEST-1','title'=>'صندوق آزمایشی']);
 $income=D::save($uid,$a,'accounts',['code'=>'TEST-2','title'=>'درآمد آزمایشی']);
 $alien=D::save($uid,$b,'accounts',['code'=>'TEST-1','title'=>'شرکت دیگر']);
 $journal=['documentNo'=>'J-'.$tag,'documentDate'=>'2026-10-27','description'=>'سند نمونه','lines'=>[
  ['accountId'=>$cash['id'],'debit'=>'0.30','credit'=>'0','description'=>'دریافت','trackingNo'=>'TEST'],
  ['accountId'=>$income['id'],'debit'=>'0','credit'=>'0.10'],
  ['accountId'=>$income['id'],'debit'=>'0','credit'=>'0.20']]];
 $bad=$journal;$bad['lines'][1]['credit']='0.11';rejected(fn()=>J::save($uid,$a,$bad),'UNBALANCED_JOURNAL');
 $bad=$journal;$bad['lines'][0]['accountId']=$alien['id'];rejected(fn()=>J::save($uid,$a,$bad),'CROSS_SCOPE_REFERENCE');
 $bad=$journal;$bad['lines'][0]['credit']='1';rejected(fn()=>J::save($uid,$a,$bad),'VALIDATION_ERROR');
 $bad=$journal;$bad['lines'][0]['debit']='1e4';rejected(fn()=>J::save($uid,$a,$bad),'VALIDATION_ERROR');
 $journal['referenceNo']='REF-001';$journal['subsidiaryNo']='SUB-002';$bad=$journal;$bad['referenceNo']=str_repeat('x',101);rejected(fn()=>J::save($uid,$a,$bad),'VALIDATION_ERROR');
 $doc=J::save($uid,$a,$journal);check($doc['reference_no']==='REF-001'&&$doc['subsidiary_no']==='SUB-002','Journal reference and subsidiary numbers round trip');check(count($doc['lines'])===3&&$doc['total_amount']==='0.30','Exact decimal journal balances and persists lines');
 rejected(fn()=>J::save($uid,$a,$journal),'DOCUMENT_EXISTS');
 rejected(fn()=>J::get($uid,$b,(int)$doc['id']),'NOT_FOUND');
 $journal['description']='شرح اصلاح‌شده';J::save($uid,$a,$journal,(int)$doc['id']);check(J::get($uid,$a,(int)$doc['id'])['description']===$journal['description'],'Draft journal can be edited');
 $bad=$journal;$bad['lines'][1]['credit']='0.11';rejected(fn()=>J::save($uid,$a,$bad,(int)$doc['id']),'UNBALANCED_JOURNAL');check(count(J::get($uid,$a,(int)$doc['id'])['lines'])===3,'Failed draft edit preserves all original lines');
 check(J::approve($uid,$a,(int)$doc['id'])['status']==='approved','Balanced journal can be approved');
 $journalMatch=D::list($uid,$a,'accounting-documents',['search'=>'J-'.$tag,'status'=>'approved','sortBy'=>'document_date','sortDir'=>'desc']);
 check(in_array((int)$doc['id'],array_map('intval',array_column($journalMatch['items'],'id')),true),'Journal global search finds approved documents');
 $journalMissing=D::list($uid,$a,'accounting-documents',['search'=>'J-'.$tag,'status'=>'draft']);
 check(!in_array((int)$doc['id'],array_map('intval',array_column($journalMissing['items'],'id')),true),'Journal draft filter excludes approved documents');

 rejected(fn()=>J::save($uid,$a,$journal,(int)$doc['id']),'JOURNAL_LOCKED');
 rejected(fn()=>D::save($uid,$a,'accounting-documents',['totalAmount'=>999,'status'=>'draft'],(int)$doc['id']),'JOURNAL_LOCKED');
 rejected(fn()=>J::approve($uid,$a,(int)$doc['id']),'JOURNAL_LOCKED');
 $legacy=insertFixture('accounting_documents',['agency_id'=>$a,'document_no'=>'LEGACY-'.$tag,'document_date'=>'2026-10-27']);rejected(fn()=>J::approve($uid,$a,$legacy),'UNBALANCED_JOURNAL');
 $statement=\ServiceYar\Domain\AccountStatement::report($uid,$a,['accountId'=>$cash['id']]);check($statement['closing']==='0.30'&&count($statement['items'])===1,'Statement includes approved exact decimal movement');
 $statement=\ServiceYar\Domain\AccountStatement::report($uid,$a,['accountId'=>$income['id'],'from'=>'2026-10-28']);check($statement['opening']==='-0.30'&&$statement['closing']==='-0.30'&&!count($statement['items']),'Opening credit balance survives empty date range');
 rejected(fn()=>\ServiceYar\Domain\AccountStatement::report($uid,$a,['accountId'=>$alien['id']]),'NOT_FOUND');
 rejected(fn()=>\ServiceYar\Domain\AccountStatement::report($uid,$a,['accountId'=>$cash['id'],'from'=>'2026-02-30']),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\AccountStatement::report($uid,$a,['accountId'=>$cash['id'],'from'=>'2026-11-01','to'=>'2026-10-01']),'VALIDATION_ERROR');
 $draft=$journal;$draft['documentNo']='DRAFT-'.$tag;J::save($uid,$a,$draft);
 check(\ServiceYar\Domain\AccountStatement::report($uid,$a,['accountId'=>$cash['id']])['pagination']['total']===1,'Drafts do not affect account statements');
 for($i=0;$i<26;$i++){$extra=$journal;$extra['documentNo']='PAGE-'.$tag.'-'.$i;$saved=J::save($uid,$a,$extra);J::approve($uid,$a,(int)$saved['id']);}
 $statement=\ServiceYar\Domain\AccountStatement::report($uid,$a,['accountId'=>$cash['id'],'page'=>2]);check($statement['pagination']['total']===27&&$statement['items'][0]['balance']==='7.80'&&$statement['items'][1]['balance']==='8.10','Running balance continues across pages in stable date order');
 $quick=['documentNo'=>'QUICK-'.$tag,'documentDate'=>'2026-10-30','partyType'=>'students','side'=>'debit','counterAccountId'=>$income['id'],'trackingNo'=>'Q-TEST','rows'=>[['partyId'=>$s1['id'],'accountId'=>$cash['id'],'amount'=>'12.34'],['partyId'=>$s2['id'],'accountId'=>$cash['id'],'amount'=>'0.66']]];
 $qd=J::quick($uid,$a,$quick);check($qd['total_amount']==='13.00'&&count($qd['lines'])===3&&$qd['status']==='draft','Quick journal creates exact balanced draft with counter entry');
 check(str_contains($qd['lines'][0]['description'],'#'.$s1['id'])&&$qd['lines'][0]['tracking_no']==='Q-TEST','Quick journal records verified party reference and tracking');
 $bad=$quick;$bad['rows'][]=$bad['rows'][0];rejected(fn()=>J::quick($uid,$a,$bad),'VALIDATION_ERROR');
 $bad=$quick;$bad['documentNo']='QUICK-BAD-'.$tag;$bad['rows'][1]['accountId']=$alien['id'];rejected(fn()=>J::quick($uid,$a,$bad),'CROSS_SCOPE_REFERENCE');
 $bad=$quick;$bad['rows'][0]['accountId']=$income['id'];rejected(fn()=>J::quick($uid,$a,$bad),'VALIDATION_ERROR');
 $bad=$quick;$bad['rows'][0]['amount']='0';rejected(fn()=>J::quick($uid,$a,$bad),'VALIDATION_ERROR');
 $bad=$quick;$bad['rows'][1]['partyId']=999999999;rejected(fn()=>J::quick($uid,$a,$bad),'NOT_FOUND');
 $quick['documentNo'].='-C';$quick['partyType']='drivers';$quick['side']='credit';$quick['rows']=[['partyId'=>$driver['id'],'accountId'=>$cash['id'],'amount'=>'20']];$qd=J::quick($uid,$a,$quick);check($qd['lines'][0]['credit']==='20.00'&&$qd['lines'][1]['debit']==='20.00','Driver quick journal reverses counter entry for credit side');
 $defaults=\ServiceYar\Domain\FinancialAccounts::save($uid,$a,['cash'=>$cash['id'],'serviceIncome'=>$income['id']]);check($defaults['cash']===(int)$cash['id']&&$defaults['bank']===null,'Financial defaults validate and fill optional empty slots');
 check(\ServiceYar\Domain\FinancialAccounts::get($uid,$a)['serviceIncome']===(int)$income['id'],'Financial defaults persist per agency');
 check(\ServiceYar\Domain\FinancialAccounts::get($uid,$b)['cash']===null,'Financial defaults never leak across agencies');
 rejected(fn()=>\ServiceYar\Domain\FinancialAccounts::save($uid,$a,['cash'=>$alien['id']]),'CROSS_SCOPE_REFERENCE');
 rejected(fn()=>\ServiceYar\Domain\FinancialAccounts::save($uid,$a,['execute'=>'bad']),'VALIDATION_ERROR');
 check(\ServiceYar\Domain\FinancialAccounts::get($uid,$a)['cash']===(int)$cash['id'],'Failed defaults update preserves existing configuration');
 $cheque=['bankName'=>'بانک آزمایشی','branchName'=>'شعبه تست','serialNo'=>'CH-'.$tag,'bankAccount'=>'001234','receivedFrom'=>'پرداخت‌کننده نمونه','accountId'=>$cash['id'],'amount'=>'1234.50','receivedDate'=>'2026-10-30','dueDate'=>'2026-11-01','description'=>'فقط آزمایش'];
 $receipt=\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$cheque);$cid=(int)$receipt['id'];check($receipt['amount']==='1234.50'&&$receipt['status']==='received'&&count($receipt['events'])===1,'Cheque receipt preserves exact amount and initial history');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::get($uid,$b,$cid),'NOT_FOUND');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$cheque),'CHEQUE_EXISTS');
 $bad=$cheque;$bad['accountId']=$alien['id'];$bad['serialNo'].='-alien';rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$bad),'CROSS_SCOPE_REFERENCE');
 $bad=$cheque;$bad['amount']='0';rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$bad),'VALIDATION_ERROR');
 $bad=$cheque;$bad['bankName']=str_repeat('x',101);rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$bad),'VALIDATION_ERROR');
 $receipt=\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$cheque+[], $cid);check(count($receipt['events'])===2,'Cheque edit appends history');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::transition($uid,$a,$cid,['status'=>'collected','date'=>'2026-10-29','note'=>'تست']),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::transition($uid,$b,$cid,['status'=>'collected','date'=>'2026-11-01','note'=>'تست']),'NOT_FOUND');
 $receipt=\ServiceYar\Domain\ChequeReceipts::transition($uid,$a,$cid,['status'=>'collected','date'=>'2026-11-01','note'=>'ثبت آزمایشی وصول']);check($receipt['status']==='collected'&&count($receipt['events'])===3,'Cheque collection records actor and event exactly once');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::transition($uid,$a,$cid,['status'=>'bounced','date'=>'2026-11-02','note'=>'تکراری']),'CHEQUE_LOCKED');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$cheque,$cid),'CHEQUE_LOCKED');
 $auto=$cheque;$auto['serialNo'].='-journal';$autoReceipt=\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$auto);$autoId=(int)$autoReceipt['id'];
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::transition($uid,$a,$autoId,['status'=>'collected','date'=>'2026-11-01','note'=>'scope','bankAccountId'=>$alien['id']]),'CROSS_SCOPE_REFERENCE');
 check(\ServiceYar\Domain\ChequeReceipts::get($uid,$a,$autoId)['status']==='received','Failed journal rolls back cheque transition');
 $counter=D::save($uid,$a,'accounts',['code'=>'CHQ-'.$tag,'title'=>'بانک آزمون']);
 $autoReceipt=\ServiceYar\Domain\ChequeReceipts::transition($uid,$a,$autoId,['status'=>'collected','date'=>'2026-11-01','note'=>'وصول با سند','bankAccountId'=>$counter['id']]);
 $autoDoc=J::get($uid,$a,(int)$autoReceipt['collection_document_id']);
 check($autoDoc['status']==='approved'&&$autoDoc['total_amount']==='1234.50'&&count($autoDoc['lines'])===2,'Cheque collection creates approved balanced journal with exact money');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::transition($uid,$a,$autoId,['status'=>'collected','date'=>'2026-11-01','note'=>'duplicate','bankAccountId'=>$counter['id']]),'CHEQUE_LOCKED');
 $posted=$cheque;$posted['serialNo']='POST-'.$tag;$posted['counterAccountId']=$counter['id'];
 $postedReceipt=\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$posted);$postedId=(int)$postedReceipt['id'];
 check(J::get($uid,$a,(int)$postedReceipt['receipt_document_id'])['status']==='approved','Receipt creates approved journal');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::save($uid,$a,$posted,$postedId),'CHEQUE_LOCKED');
 $reversed=\ServiceYar\Domain\ChequeReceipts::transition($uid,$a,$postedId,['status'=>'bounced','date'=>'2026-11-01','note'=>'برگشت آزمایشی']);
 $reverse=J::get($uid,$a,(int)$reversed['reversal_document_id']);check($reverse['status']==='approved'&&$reverse['lines'][0]['credit']==='1234.50','Bounce reverses receipt journal exactly');
 $postDebit=D::save($uid,$a,'accounts',['code'=>'POST-D-'.$tag,'title'=>'حساب دریافت']);$postCredit=D::save($uid,$a,'accounts',['code'=>'POST-C-'.$tag,'title'=>'طرف مقابل']);
 $sourceBody=['partyType'=>'student','partyId'=>$s1['id'],'direction'=>'receipt','amount'=>'51.25','entryDate'=>'2026-11-01','method'=>'cash','companyAccountId'=>$postDebit['id']];
 rejected(fn()=>D::save($uid,$a,'ledger',$sourceBody),'LEDGER_ACADEMIC_YEAR_REQUIRED');
 rejected(fn()=>D::save($uid,$a,'ledger',['partyType'=>'driver','partyId'=>$driver['id'],'direction'=>'payment','amount'=>'1.00','entryDate'=>'2026-11-01','method'=>'cash','companyAccountId'=>$postDebit['id']]),'LEDGER_ACADEMIC_YEAR_REQUIRED');
 $source=D::save($uid,$a,'ledger',$sourceBody+['academicYear'=>'۱۴۰۵/۱۴۰۶']);
 $sourceYear=D::get($uid,$a,'ledger',(int)$source['id']);
 check($sourceYear['academic_year']==='1405-1406'&&count($sourceYear['academic_year_history'])===1,
   'New student cash receipt requires and retains a separately audited academic-year assignment');
 $postingBody=['debitAccountId'=>$postDebit['id'],'creditAccountId'=>$postCredit['id']];
 rejected(fn()=>\ServiceYar\Domain\FinancialPosting::post($viewer,$a,'ledger',(int)$source['id'],$postingBody),'FORBIDDEN');
 rejected(fn()=>\ServiceYar\Domain\FinancialPosting::post($uid,$b,'ledger',(int)$source['id'],$postingBody),'NOT_FOUND');
 $badPosting=$postingBody;$badPosting['creditAccountId']=$alien['id'];rejected(fn()=>\ServiceYar\Domain\FinancialPosting::post($uid,$a,'ledger',(int)$source['id'],$badPosting),'CROSS_SCOPE_REFERENCE');
 $postedFinancial=\ServiceYar\Domain\FinancialPosting::post($uid,$a,'ledger',(int)$source['id'],$postingBody);
 $postedDoc=J::get($uid,$a,$postedFinancial['documentId']);check($postedDoc['status']==='approved'&&$postedDoc['total_amount']==='51.25','Financial posting creates exact approved journal');
 $postedAgain=\ServiceYar\Domain\FinancialPosting::post($uid,$a,'ledger',(int)$source['id'],$postingBody);check($postedAgain['alreadyPosted']&&$postedAgain['documentId']===$postedFinancial['documentId'],'Financial posting is idempotent');
 rejected(fn()=>D::save($uid,$a,'ledger',['amount'=>'99'],(int)$source['id']),'FINANCIAL_SOURCE_LOCKED');
 rejected(fn()=>D::delete($uid,$a,'ledger',(int)$source['id']),'FINANCIAL_SOURCE_LOCKED');
 foreach(['driver-payments'=>['driverId'=>$driver['id'],'paymentDate'=>'2026-11-01','amount'=>'22.50'],'payments'=>['paymentDate'=>'2026-11-01','amount'=>'13.75','method'=>'cash']] as $sourceType=>$sourceBody){
  $financialSource=D::save($uid,$a,$sourceType,$sourceBody);$financialDoc=\ServiceYar\Domain\FinancialPosting::post($uid,$a,$sourceType,(int)$financialSource['id'],$postingBody);
  check(J::get($uid,$a,$financialDoc['documentId'])['total_amount']===$sourceBody['amount'],'Posting supports '.$sourceType);
  rejected(fn()=>D::save($uid,$a,$sourceType,['amount'=>'90'],(int)$financialSource['id']),'FINANCIAL_SOURCE_LOCKED');
 }
 $scheduleA=D::save($uid,$a,'services',['title'=>'برنامه الف','schoolId'=>$school['id'],'driverId'=>$replacement['id'],'shift'=>'شیفت یک','capacity'=>4]);
 $scheduleB=D::save($uid,$a,'services',['title'=>'برنامه ب','schoolId'=>$school['id'],'driverId'=>$replacement['id'],'shift'=>'شیفت یک','capacity'=>4]);
 $daily=\ServiceYar\Domain\DailySchedule::report($uid,$a,['date'=>'2026-11-01','weekAnchor'=>'2026-10-31']);check(count($daily['conflicts'])>=1,'Daily schedule detects overlapping driver shifts');
 check(count(array_filter($daily['items'],fn($r)=>$r['serviceId']===(int)$scheduleA['id']))===1,'Daily schedule resolves exact school shift');
 $dailyHoliday=\ServiceYar\Domain\DailySchedule::report($uid,$a,['date'=>'2026-11-06','weekAnchor'=>'2026-10-31']);check(count($dailyHoliday['items'])===0,'Daily schedule excludes weekly holidays');
 rejected(fn()=>\ServiceYar\Domain\DailySchedule::report($uid,$a,['date'=>'invalid']),'VALIDATION_ERROR');
 \ServiceYar\Settings\PlatformSettings::save($uid,['neshan_service_key'=>'service.test-secret-000000000000']);
 check(!array_key_exists('neshan_service_key',\ServiceYar\Settings\SettingsService::get($uid,$a)),'Platform service key is excluded from company settings');
 rejected(fn()=>\ServiceYar\Settings\SettingsService::put($uid,$a,['neshan_service_key'=>'service.test-secret-000000000000']),'SUPER_ADMIN_REQUIRED');
 $mapConfig=\ServiceYar\Integrations\Neshan::config($a);check($mapConfig['provider']==='neshan'&&$mapConfig['serviceConfigured']&&!isset($mapConfig['serviceKey']),'Central Neshan provider is configured without leaking service secret');
 $list=\ServiceYar\Domain\ChequeReceipts::list($uid,$a,['status'=>'collected','search'=>'CH-'.$tag]);check($list['pagination']['total']===2&&$list['amount']==='2469.00','Cheque filters and totals remain scoped');
 rejected(fn()=>\ServiceYar\Domain\ChequeReceipts::list($uid,$a,['from'=>'2026-12-01','to'=>'2026-11-01']),'VALIDATION_ERROR');
 D::delete($uid,$a,'accounts',(int)$cash['id']);check(\ServiceYar\Domain\AccountStatement::report($uid,$a,['accountId'=>$cash['id']])['closing']==='-1226.40','Inactive account retains historical statement');$journal['documentNo'].='-inactive';rejected(fn()=>J::save($uid,$a,$journal),'CROSS_SCOPE_REFERENCE');
 $rules=\ServiceYar\Domain\FinancialRules::defaults();$rules=array_merge($rules,['baseAmount'=>100000,'perKm'=>20000,'includedKm'=>2,'driverPercent'=>80,'deductionPercent'=>10,'fixedDeduction'=>1000]);
 $quote=\ServiceYar\Domain\FinancialRules::calculate($rules,['distanceKm'=>5,'days'=>22]);check($quote['monthlyFee']===160000&&$quote['driverNet']===114200,'Configurable distance tariff and driver deductions');
 $half=\ServiceYar\Domain\FinancialRules::calculate($rules,['distanceKm'=>5,'days'=>11]);check($half['monthlyFee']===80000&&$half['driverNet']===57100,'Workday proration includes fixed deductions');
 $daily=\ServiceYar\Domain\FinancialRules::calculate(array_merge($rules,['mode'=>'daily_distance']),['distanceKm'=>5,'days'=>22,'tripsPerDay'=>2]);check($daily['monthlyFee']===2740000,'Daily distance tariff counts trips and workdays');
 $fixed=\ServiceYar\Domain\FinancialRules::calculate(array_merge($rules,['mode'=>'fixed','discountPercent'=>5,'rounding'=>10000]),['distanceKm'=>5]);check($fixed['monthlyFee']===100000,'Fixed tariff ignores distance and rounds half up');
 rejected(fn()=>\ServiceYar\Domain\FinancialRules::validate(['driverPercent'=>101]),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\FinancialRules::validate(['mode'=>'eval(1)']),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\FinancialRules::calculate($rules,['days'=>23]),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\FinancialRules::calculate($rules,['distanceKm'=>-1]),'VALIDATION_ERROR');
 check(\ServiceYar\Domain\FinancialRules::calculate($rules,['days'=>0])['driverNet']===0,'Zero workdays never create a negative payment');
 $newUser=\ServiceYar\Users\UserService::save($uid,$a,['username'=>'managed_'.$tag,'password'=>'Temporary-Only-123','role'=>'operator','firstName'=>'کاربر']);
 check(isset($newUser['id'])&&!isset($newUser['password_hash']),'User management never returns password hash');
 \ServiceYar\Users\UserService::save($uid,$a,['username'=>$newUser['username'],'firstName'=>'ویرایش‌شده'],(int)$newUser['id']);check(\ServiceYar\Users\UserService::find($uid,$a,(int)$newUser['id'])['first_name']==='ویرایش‌شده','User editing persists');
 rejected(fn()=>\ServiceYar\Users\UserService::save($uid,$b,['username'=>'alien'],(int)$newUser['id']),'NOT_FOUND');
 rejected(fn()=>\ServiceYar\Users\UserService::save($uid,$a,['username'=>'badrole_'.$tag,'password'=>'Temporary-Only-123','role'=>'unknown']),'VALIDATION_ERROR');
 $q=$p->prepare('SELECT COUNT(*) FROM users WHERE username=?');$q->execute(['badrole_'.$tag]);check((int)$q->fetchColumn()===0,'Invalid role leaves no partial user');
 rejected(fn()=>\ServiceYar\Users\UserService::save($uid,0,['isActive'=>0],$uid),'SELF_PROTECTION');
 insertFixture('user_sessions',['user_id'=>$newUser['id'],'token_hash'=>hash('sha256',random_bytes(32)),'csrf_token'=>bin2hex(random_bytes(32)),'expires_at'=>'2030-01-01 00:00:00']);
 rejected(fn()=>\ServiceYar\Users\UserService::changePassword((int)$newUser['id'],$a,(int)$newUser['id'],['password'=>'Replacement-Only-123','passwordConfirmation'=>'Replacement-Only-123','currentPassword'=>'wrong']),'CURRENT_PASSWORD_INVALID');
 \ServiceYar\Users\UserService::changePassword($uid,$a,(int)$newUser['id'],['password'=>'Replacement-Only-123','passwordConfirmation'=>'Replacement-Only-123']);$q=$p->prepare('SELECT password_hash FROM users WHERE id=?');$q->execute([$newUser['id']]);check(password_verify('Replacement-Only-123',$q->fetchColumn()),'Password reset hashes the new password');
 $q=$p->prepare('SELECT COUNT(*) FROM user_sessions WHERE user_id=? AND revoked_at IS NULL');$q->execute([$newUser['id']]);check((int)$q->fetchColumn()===0,'Password reset revokes previous sessions');
 rejected(fn()=>\ServiceYar\Users\UserService::changePassword($uid,$a,(int)$newUser['id'],['password'=>'Another-Password','passwordConfirmation'=>'different']),'VALIDATION_ERROR');
 \ServiceYar\Users\UserService::changePassword((int)$newUser['id'],$a,(int)$newUser['id'],['password'=>'Self-Replacement-123','passwordConfirmation'=>'Self-Replacement-123','currentPassword'=>'Replacement-Only-123']);check(true,'Self password change verifies current password');
 $manager=insertFixture('users',['uuid'=>Uuid::v4(),'username'=>'manager_'.$tag,'password_hash'=>'unused']);$p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')->execute([$a,$manager]);$adminRole=(int)$p->query("SELECT id FROM roles WHERE name='agency_admin'")->fetchColumn();$p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$manager,$adminRole]);$p->prepare("INSERT IGNORE INTO role_permissions(role_id,permission_id) SELECT ?,id FROM permissions WHERE name='users.manage'")->execute([$adminRole]);
 rejected(fn()=>\ServiceYar\Users\UserService::save($manager,$a,['username'=>'escalate_'.$tag,'password'=>'Temporary-Only-123','role'=>'super_admin']),'ROLE_ASSIGNMENT_FORBIDDEN');
 $agencyOperator=\ServiceYar\Users\UserService::save($manager,$a,['username'=>'agency_op_'.$tag,'firstName'=>'کاربر','lastName'=>'شرکت','password'=>'Valid-Only-123','role'=>'operator']);
 check((int)$agencyOperator['is_active']===1,'Manager creates an active company operator');
 check(str_contains((string)$agencyOperator['role_names'],'operator'),'Company user receives operator role');
 check(count(array_filter(\ServiceYar\Users\UserService::list($manager,$a),fn($item)=>(int)$item['id']===(int)$agencyOperator['id']))===1,'Company operator visible to its manager');
 rejected(fn()=>\ServiceYar\Users\UserService::save($manager,$a,['username'=>'illegal_admin_'.$tag,'password'=>'Valid-Only-123','role'=>'agency_admin']),'ROLE_ASSIGNMENT_FORBIDDEN');
 $p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')->execute([$b,$newUser['id']]);rejected(fn()=>\ServiceYar\Users\UserService::changePassword($manager,$a,(int)$newUser['id'],['password'=>'Reset-Password-123','passwordConfirmation'=>'Reset-Password-123']),'PROTECTED_USER');
 rejected(fn()=>\ServiceYar\Agency\AgencyService::update($manager,$a,['name'=>'شرکت','isActive'=>0]),'FORBIDDEN');

 $inactiveAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت بازیابی آزمایشی']);
 \ServiceYar\Agency\AgencyService::deactivate($uid,$inactiveAgency);
 check((int)$p->query('SELECT is_active FROM agencies WHERE id='.(int)$inactiveAgency)->fetchColumn()===0,'Super-admin can deactivate agency');
 rejected(fn()=>\ServiceYar\Agency\AgencyService::activate($manager,$inactiveAgency),'FORBIDDEN');
 \ServiceYar\Agency\AgencyService::activate($uid,$inactiveAgency);
 check((int)$p->query('SELECT is_active FROM agencies WHERE id='.(int)$inactiveAgency)->fetchColumn()===1,'Super-admin can reactivate agency without recreation');
 \ServiceYar\Agency\AgencyService::activate($uid,$inactiveAgency);
 check((int)$p->query('SELECT is_active FROM agencies WHERE id='.(int)$inactiveAgency)->fetchColumn()===1,'Reactivation is idempotent');

 $planBody=['studentId'=>$s1['id'],'requestKey'=>'installments-test-'.$tag,'total'=>'100','advance'=>'10','count'=>3,'issueDate'=>'2026-10-01','dates'=>['2026-11-01','2026-12-01','2027-01-01']];
 rejected(fn()=>\ServiceYar\Domain\InstallmentPlan::create($uid,$a,$planBody),'INSTALLMENT_PREVIEW_REQUIRED');
 $planBody['approvalDigest']=\ServiceYar\Domain\InstallmentPlan::preview($planBody)['approvalDigest'];
 rejected(fn()=>\ServiceYar\Domain\InstallmentPlan::create($uid,$a,$planBody),'INSTALLMENT_EXISTING_INVOICE');
 $installmentStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],'firstName'=>'اقساط','lastName'=>'آزمایشی','mobile'=>'09120000088','academicYear'=>'1405-1406']);
 $planBody['studentId']=$installmentStudent['id'];
 $planBody['approvalDigest']=\ServiceYar\Domain\InstallmentPlan::preview($planBody)['approvalDigest'];
 $plan=\ServiceYar\Domain\InstallmentPlan::create($uid,$a,$planBody);check(count($plan['invoiceIds'])===4,'Installments create advance and three invoice debts');
 insertFixture('payments',['agency_id'=>$a,'invoice_id'=>$plan['invoiceIds'][1],'amount'=>'12.34','payment_date'=>'2026-11-01']);
 insertFixture('payments',['agency_id'=>$a,'invoice_id'=>$plan['invoiceIds'][2],'amount'=>'30.00','payment_date'=>'2026-11-02']);
 insertFixture('installment_plans',['agency_id'=>$a,'student_id'=>$installmentStudent['id'],
   'request_key'=>'installment-scalar-'.$tag,'payload_hash'=>str_repeat('a',64),'result_json'=>'true']);
 $installmentDebtors=\ServiceYar\Domain\StudentDebtors::report($uid,$a,['academicYear'=>'1405-1406','student'=>'اقساط آزمایشی']);
 $installmentDebt=$installmentDebtors['items'][0]??null;
 check($installmentDebt!==null&&$installmentDebt['installment_1_paid']==='12.34'
   &&$installmentDebt['installment_2_paid']==='30.00',
   'Debtor report attributes exact invoice-linked payments to the first and second installment and tolerates scalar legacy JSON');
 require_once __DIR__.'/../backend/src/Reports/StudentDebtorsWorkbook.php';
 $installmentWorkbook=\ServiceYar\Reports\StudentDebtorsWorkbook::build($installmentDebtors,false);
 $installmentFile=tempnam(sys_get_temp_dir(),'sy-installment-debtors-');$installmentZip=new ZipArchive();
 try{
   check($installmentWorkbook->saveAs($installmentFile)&&$installmentZip->open($installmentFile)===true,
     'Installment debtor workbook is generated');
   $xml=$installmentZip->getFromName('xl/worksheets/sheet1.xml');$docXml=new DOMDocument();$docXml->loadXML($xml,LIBXML_NONET);
   $path=new DOMXPath($docXml);$path->registerNamespace('s',$docXml->documentElement->namespaceURI);
   check($path->evaluate('string(//s:c[@r="P5"]/s:v)')==='12.34'
     &&$path->evaluate('string(//s:c[@r="Q5"]/s:v)')==='30.00'
     &&$path->evaluate('string(//s:c[@r="P6"]/s:f)')==='SUM(P5:P5)'
     &&$path->evaluate('string(//s:c[@r="Q6"]/s:f)')==='SUM(Q5:Q5)',
     'Excel installment values and all-result totals are numeric and match the report');
 }finally{$installmentZip->close();@unlink($installmentFile);}
 $again=\ServiceYar\Domain\InstallmentPlan::create($uid,$a,$planBody);check($again===$plan,'Retry does not create duplicate invoices');
 rejected(fn()=>\ServiceYar\Domain\InstallmentPlan::create($uid,$a,array_merge($planBody,['total'=>'101'])),'INSTALLMENT_PREVIEW_CHANGED');
 $changedPlan=array_merge($planBody,['total'=>'101']);
 $changedPlan['approvalDigest']=\ServiceYar\Domain\InstallmentPlan::preview($changedPlan)['approvalDigest'];
 rejected(fn()=>\ServiceYar\Domain\InstallmentPlan::create($uid,$a,$changedPlan),'REQUEST_CONFLICT');
 rejected(fn()=>\ServiceYar\Domain\InstallmentPlan::create($uid,$b,$planBody),'NOT_FOUND');
 $q=$p->prepare('SELECT SUM(amount) FROM invoices WHERE id IN ('.implode(',',array_fill(0,count($plan['invoiceIds']),'?')).')');$q->execute($plan['invoiceIds']);check((int)$q->fetchColumn()===100,'Installment invoice total equals agreement');
 \ServiceYar\Settings\SettingsService::put($uid,$a,['company_location'=>['latitude'=>36.3,'longitude'=>59.6]]);
 $office=\ServiceYar\Integrations\Neshan::config($a)['companyLocation'];check((float)$office['latitude']===36.3&& (float)$office['longitude']===59.6,'Company map location persists in agency settings');
 check(\ServiceYar\Integrations\Neshan::config($b)['companyLocation']===null,'Company map location is isolated by agency');
 rejected(fn()=>\ServiceYar\Settings\SettingsService::put($uid,$a,['company_location'=>['latitude'=>91,'longitude'=>59.6]]),'LOCATION_REQUIRED');
 $p->prepare("INSERT INTO agency_school_tariffs(agency_id,academic_year,region,vehicle_class,distance_km,amount_irr) VALUES(?, '1405-1406', '1', 1, 5, 18852524)")->execute([$a]);
 $tariffStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],'firstName'=>'آزمایش تعرفه','lastName'=>'سرویس','mobile'=>'09120000981','academicYear'=>'1405/1406','tariffDistanceKm'=>5,'tariffVehicleClass'=>1]);
 check((int)$tariffStudent['monthly_fee']===18852524,'Student tariff resolves Persian academic year separator');
 check(\ServiceYar\Domain\AgencySchoolTariffs::quote($p,$a,(int)$school['id'],'1405/1406','5.2',1)===null,'Fractional distance never selects an unrelated tariff');
 $p->prepare('UPDATE students SET national_code=? WHERE id=?')->execute([$tag,$tariffStudent['id']]);
 insertFixture('school_service_import_fees',['agency_id'=>$a,'academic_year'=>'1405-1406','period'=>'Mehr','student_national_code'=>$tag,'driver_id'=>$ad['id']]);
 $historical=D::list($uid,$a,'students',['search'=>$tag])['items'][0];
 check($historical['mehr_driver_name']==='تخصیص آزمون'&&(int)$historical['mehr_driver_id']===(int)$ad['id']&&$historical['driver_name']===null,'Imported driver history is separate from active assignment');
 $wizard=['title'=>'سرویس چند مدرسه','actualServiceStart'=>'2026-09-23','startReason'=>'Documented school start fixture','capacity'=>2,'schoolIds'=>[$school['id'],$secondSchool['id']],'studentIds'=>[$tariffStudent['id'],$secondStudent['id']]];
 rejected(fn()=>D::save($uid,$a,'services',$wizard),'VALIDATION_ERROR');

 $emptyWizard=['title'=>'سرویس خالی آزمون','capacity'=>4,'driverId'=>$ad['id'],
  'schoolIds'=>[$school['id']],'studentIds'=>[]];
 $emptyService=D::save($uid,$a,'services',$emptyWizard);
 check(D::serviceStudents($uid,$a,(int)$emptyService['id'])===[],
  'A service can be created with no initial student assignments');

 $p->prepare('UPDATE students SET monthly_fee=0 WHERE id=?')->execute([$tariffStudent['id']]);
 rejected(fn()=>D::save($uid,$a,'services',array_diff_key(['capacity'=>5,'driverId'=>$ad['id']]+$wizard,['actualServiceStart'=>true])),'ACTUAL_SERVICE_START_REQUIRED');
 $newService=D::save($uid,$a,'services',['capacity'=>5,'driverId'=>$ad['id']]+$wizard);
 check((int)D::get($uid,$a,'vehicles',(int)$av['id'])['capacity']===5,'New service expands registered vehicle capacity');
 check((int)$newService['capacity']===5,'New service retains expanded capacity');
 D::save($uid,$a,'vehicles',['capacity'=>4],(int)$av['id']);
 check((int)$newService['driver_id']===(int)$ad['id'],'New service retains the selected driver');
 check(count(D::serviceStudents($uid,$a,(int)$newService['id']))===2,'New service saves selected schools and students together');
 $annualFactorMembers=D::serviceStudents($uid,$a,(int)$newService['id']);
 foreach($annualFactorMembers as $member){
   check($member['actual_service_start']==='2026-09-23','Wizard persists independent service start');
   check(isset($member['student_created_at'],$member['service_created_at']),'Separate creation timestamps');
   $singleFactor=D::get($uid,$a,'students',(int)$member['id'])['annual_months'];
   check(($member['annual_months']===null&&$singleFactor===null) ||
     (float)$member['annual_months']===(float)$singleFactor,
     'Service member annual factor matches authoritative student billing period');
 }

 // Run the exact one-time migration on disposable fixtures in a savepoint.
 $ownsArtaFixture=!$p->inTransaction();
 if($ownsArtaFixture)$p->beginTransaction();
 else $p->exec('SAVEPOINT arta_start_fixture');
 $p->prepare("UPDATE agencies SET name='آرتا نوین' WHERE id=?")->execute([$a]);
 $p->prepare("UPDATE services SET created_at='2026-11-10 08:00:00',fee_source='agency' WHERE id=? AND agency_id=?")->execute([$newService['id'],$a]);
 $p->prepare("UPDATE students SET created_at='2026-11-10 08:00:00' WHERE id IN (?,?) AND agency_id=?")->execute([$tariffStudent['id'],$secondStudent['id'],$a]);
 $p->prepare('DELETE FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=?')->execute([$a,$newService['id'],$tariffStudent['id']]);
 $p->prepare("UPDATE service_assignment_effective_dates SET effective_from='2026-11-05' WHERE agency_id=? AND service_id=? AND student_id=?")->execute([$a,$newService['id'],$secondStudent['id']]);
 $script=file_get_contents(dirname(__DIR__).'/database/migrations/0178_arta_ab1405_actual_service_start.sql');
 $runArta=static function()use($p,$script):void{
   // The outer integration transaction owns BEGIN/COMMIT. Execute the same DML.
   $script=preg_replace('/^--[^\n]*\n/m','',$script);
   foreach(explode(';',$script) as $statement){
     $statement=trim($statement);
     if($statement===''||in_array($statement,['START TRANSACTION','COMMIT'],true)||str_starts_with($statement,'SELECT @sy_arta_agency'))continue;
     $p->exec($statement);
   }
 };
 $runArta();
 $dateCheck=$p->prepare('SELECT effective_from,recorded_by FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL');
 $dateCheck->execute([$a,$newService['id'],$tariffStudent['id']]);$backfilled=$dateCheck->fetch(PDO::FETCH_ASSOC);
 check($backfilled && $backfilled['effective_from']==='2026-09-23' && (int)$backfilled['recorded_by']===0,'Arta migration restores missing start only');
 $dateCheck->execute([$a,$newService['id'],$secondStudent['id']]);check($dateCheck->fetchColumn()==='2026-11-05','Existing real start is preserved');
 $q=$p->prepare("SELECT COUNT(*) FROM service_assignment_date_audit WHERE agency_id=? AND service_id=? AND student_id=? AND changed_by=0 AND reason LIKE '%migration 0178%'");
 $q->execute([$a,$newService['id'],$tariffStudent['id']]);check((int)$q->fetchColumn()===1,'Migration records exactly one audit row');
 $runArta();$q->execute([$a,$newService['id'],$tariffStudent['id']]);check((int)$q->fetchColumn()===1,'Repeated migration does not add audit duplicates');
 $q=$p->prepare('SELECT created_at FROM students WHERE id=? AND agency_id=?');$q->execute([$tariffStudent['id'],$a]);check($q->fetchColumn()==='2026-11-10 08:00:00','Migration preserves data entry timestamp');
 if($ownsArtaFixture)$p->rollBack();
 else{$p->exec('ROLLBACK TO SAVEPOINT arta_start_fixture');$p->exec('RELEASE SAVEPOINT arta_start_fixture');}
 // Run the exact one-time migration on disposable fixtures in a savepoint.
 $ownsArtaFixture=!$p->inTransaction();
 if($ownsArtaFixture)$p->beginTransaction();
 else $p->exec('SAVEPOINT arta_full_name_fixture');
 $p->prepare("UPDATE agencies SET name='آرتا نوین یزدان خراسان' WHERE id=?")->execute([$a]);
 $p->prepare("UPDATE services SET created_at='2026-11-10 08:00:00',fee_source='agency' WHERE id=? AND agency_id=?")->execute([$newService['id'],$a]);
 $p->prepare("UPDATE students SET created_at='2026-11-10 08:00:00' WHERE id IN (?,?) AND agency_id=?")->execute([$tariffStudent['id'],$secondStudent['id'],$a]);
 $p->prepare('DELETE FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=?')->execute([$a,$newService['id'],$tariffStudent['id']]);
 $p->prepare("UPDATE service_assignment_effective_dates SET effective_from='2026-11-05' WHERE agency_id=? AND service_id=? AND student_id=?")->execute([$a,$newService['id'],$secondStudent['id']]);
 $script=file_get_contents(dirname(__DIR__).'/database/migrations/0179_arta_full_name_actual_service_start.sql');
 $runArta=static function()use($p,$script):void{
   // The outer integration transaction owns BEGIN/COMMIT. Execute the same DML.
   $script=preg_replace('/^--[^\n]*\n/m','',$script);
   foreach(explode(';',$script) as $statement){
     $statement=trim($statement);
     if($statement===''||in_array($statement,['START TRANSACTION','COMMIT'],true)||str_starts_with($statement,'SELECT @sy_arta_agency'))continue;
     $p->exec($statement);
   }
 };
 $runArta();
 $dateCheck=$p->prepare('SELECT effective_from,recorded_by FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NULL');
 $dateCheck->execute([$a,$newService['id'],$tariffStudent['id']]);$backfilled=$dateCheck->fetch(PDO::FETCH_ASSOC);
 check($backfilled && $backfilled['effective_from']==='2026-09-23' && (int)$backfilled['recorded_by']===0,'Arta migration restores missing start only');
 $dateCheck->execute([$a,$newService['id'],$secondStudent['id']]);check($dateCheck->fetchColumn()==='2026-11-05','Existing real start is preserved');
 $q=$p->prepare("SELECT COUNT(*) FROM service_assignment_date_audit WHERE agency_id=? AND service_id=? AND student_id=? AND changed_by=0 AND reason LIKE '%migration 0179%'");
 $q->execute([$a,$newService['id'],$tariffStudent['id']]);check((int)$q->fetchColumn()===1,'Migration records exactly one audit row');
 $runArta();$q->execute([$a,$newService['id'],$tariffStudent['id']]);check((int)$q->fetchColumn()===1,'Repeated migration does not add audit duplicates');
 $q=$p->prepare('SELECT created_at FROM students WHERE id=? AND agency_id=?');$q->execute([$tariffStudent['id'],$a]);check($q->fetchColumn()==='2026-11-10 08:00:00','Migration preserves data entry timestamp');
 if($ownsArtaFixture)$p->rollBack();
 else{$p->exec('ROLLBACK TO SAVEPOINT arta_full_name_fixture');$p->exec('RELEASE SAVEPOINT arta_full_name_fixture');}
 $driverGross=(float)\ServiceYar\Domain\ServiceFinancialBasis::grossOfService($p,$a,(int)$newService['id']);
 check((float)$newService['monthly_fee']===\ServiceYar\Domain\ServiceFinancialBasis::payableOfService($p,$a,(int)$newService['id'])['net_earned'],'Wizard saves net driver remuneration from independent driver rates, not parent tuition');
 $matches=D::list($uid,$a,'services',['schoolId'=>$secondSchool['id'],'driverId'=>$ad['id'],'status'=>'active','search'=>'مدرسه دوم همین شرکت']);
 check(array_map('intval',array_column($matches['items'],'id'))===[(int)$newService['id']],'Service filters combine driver, status and a secondary school name');
 check(D::list($uid,$a,'services',['search'=>'تخصیص آزمون','shift'=>'no-such-shift'])['pagination']['total']===0,'Shift constrains service search by driver name');
 $officialStudentQuote=\ServiceYar\Domain\TaxiOrganizationTariffs::quoteStudent($p,$a,(int)$school['id'],1,5);
 check(($newService['fee_source']??null)==='taxi'&&
   (int)D::get($uid,$a,'students',(int)$tariffStudent['id'])['monthly_fee']===
     (int)($officialStudentQuote['parentPayableMonthly']??$officialStudentQuote['parentMonthly']),
   'New service defaults to organization tariff and saves the exact quoted student fee');
 rejected(fn()=>D::save($uid,$a,'services',['title'=>'rollback-service-'.$tag,'actualServiceStart'=>'2026-09-23','startReason'=>'Documented start fixture','capacity'=>2,'driverId'=>$ad['id'],'schoolIds'=>[$school['id']],'studentIds'=>[$secondStudent['id']]]),'SCHOOL_MISMATCH');
 $q=$p->prepare('SELECT COUNT(*) FROM services WHERE agency_id=? AND title=?');$q->execute([$a,'rollback-service-'.$tag]);check((int)$q->fetchColumn()===0,'Failed member assignment rolls back service creation');
 $draftStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],'firstName'=>'آزمون','lastName'=>'مهر','mobile'=>'09120000982']);
 $p->prepare('UPDATE students SET driver_base_monthly=? WHERE id=? AND agency_id=?')
   ->execute([300,$draftStudent['id'],$a]);
 $draft=D::save($uid,$a,'services',['title'=>'پیش‌نویس مهر','code'=>'mehr1405-d'.$tag,'schoolId'=>$school['id'],'driverId'=>$ad['id'],'capacity'=>4,'status'=>'draft','isActive'=>0]);
 insertFixture('service_students',['service_id'=>$draft['id'],'student_id'=>$draftStudent['id']]);
 D::save($uid,$a,'drivers',['status'=>'pending'],(int)$ad['id']);
 rejected(fn()=>D::save($uid,$a,'services',['isActive'=>1],(int)$draft['id']),'DRIVER_NOT_ELIGIBLE');
 D::save($uid,$a,'drivers',['status'=>'active'],(int)$ad['id']);
 rejected(fn()=>D::save($uid,$a,'services',['isActive'=>1,'capacity'=>5],(int)$draft['id']),'CAPACITY_EXCEEDED');
 $activated=D::save($uid,$a,'services',['isActive'=>1],(int)$draft['id']);
 check($activated['status']==='active'&&D::get($uid,$a,'students',(int)$draftStudent['id'])['service_status']==='assigned','Reviewed Mehr draft becomes active and assigns its members');
 // Vehicle page regression: owner is persisted independently from the linked driver.
 $vehicleRecord=D::save($uid,$a,'vehicles',['plate'=>'12ب34567','model'=>'خودروی آزمایشی','capacity'=>4,'ownerName'=>'مالک خودروی تست']);
 $vehicleDriver=D::save($uid,$a,'drivers',['firstName'=>'یاسین','lastName'=>'خودرو','status'=>'active','vehicleId'=>$vehicleRecord['id']]);
 check($vehicleRecord['owner_name']==='مالک خودروی تست','Vehicle owner name persists independently from the driver');
 // Sepand may have created a second vehicle record when old plate formatting
 // differed; the pre-existing valid class must be restored, never guessed.
 $knownClassVehicle=D::save($uid,$a,'vehicles',['plate'=>'۲۳ ب ۴۵۶ - ۷۸','capacity'=>4,'tariffVehicleClass'=>2]);
 $newImportedVehicle=D::save($uid,$a,'vehicles',['plate'=>'23ب456-78','capacity'=>4]);
 check(\ServiceYar\Domain\VehicleTariffClassRecovery::plateKey('۲۳ ب ۴۵۶ - ۷۸')===
   \ServiceYar\Domain\VehicleTariffClassRecovery::plateKey('23ب456-78'),
   'Iranian plate canonicalization handles Persian digits and separators');
 $missingClasses=\ServiceYar\Domain\VehicleTariffClassRecovery::run($uid);
 check($missingClasses['recoverable']>=1,'Missing vehicle classes with unique plate evidence are recoverable');
 $recovered=\ServiceYar\Domain\VehicleTariffClassRecovery::recoverKnownClasses($p);
 check($recovered>=1,'Class restoration backfills only empty values supported by historical evidence');
 check((int)D::get($uid,$a,'vehicles',(int)$newImportedVehicle['id'])['tariff_vehicle_class']===2,
  'New Sepand vehicle record inherits confirmed class of old same-company plate');
 check((int)D::get($uid,$a,'vehicles',(int)$knownClassVehicle['id'])['tariff_vehicle_class']===2,
  'Existing valid vehicle class is never overwritten');
 $saipaClass2=D::save($uid,$a,'vehicles',['plate'=>'40ج'.substr($tag,0,4).'11','vehicleSystem'=>'سایپا','vehicleTrim'=>'ساینا S EX','capacity'=>4]);
 $narvanClass3=D::save($uid,$a,'vehicles',['plate'=>'41ج'.substr($tag,0,4).'12','vehicleSystem'=>'نارون','vehicleTrim'=>'XML6482E YJD','capacity'=>4]);
 $conflictingModel=D::save($uid,$a,'vehicles',['plate'=>'42ج'.substr($tag,0,4).'13','vehicleSystem'=>'پراید','vehicleTrim'=>'تیبا','capacity'=>4]);
 $genericManufacturer=D::save($uid,$a,'vehicles',['plate'=>'43ج'.substr($tag,0,4).'14','vehicleSystem'=>'پارس خودرو','vehicleTrim'=>'نامشخص','capacity'=>4]);
 $detected=\ServiceYar\Domain\VehicleClassCatalog::detect($uid);
 $detectedById=array_column($detected['classified'],'vehicleClass','vehicleId');
 $unresolvedIds=array_map('intval',array_column($detected['unresolved'],'vehicleId'));
 check(($detectedById[(int)$saipaClass2['id']]??null)===2,
  'Approved Saina variants are recognized as class two');
 check(($detectedById[(int)$narvanClass3['id']]??null)===3,
  'Narvan remains class three even with a non-van Sepand type');
 check(in_array((int)$conflictingModel['id'],$unresolvedIds,true),
  'Conflicting Pride and Tiba descriptions must not be auto classified');
 check(in_array((int)$genericManufacturer['id'],$unresolvedIds,true),
  'Pars Khodro manufacturer must not be misclassified as Peugeot Pars');
 $operatorVehicle=D::save($uid,$a,'vehicles',['plate'=>'44ج'.substr($tag,0,4).'15','capacity'=>4,'tariffVehicleClass'=>1]);
 $operatorDriver=D::save($uid,$a,'drivers',['firstName'=>'آزمون','lastName'=>'ویرایش کلاس خودرو','vehicleId'=>$operatorVehicle['id'],'status'=>'active']);
 rejected(fn()=>\ServiceYar\Domain\ServicePricing::setDriverVehicleType($p,$a,(int)$operatorDriver['id'],
   ['vehicleModel'=>'دوو سی یلو','vehicleClass'=>'2']),'VEHICLE_CLASS_WORKFLOW_REQUIRED');
 check((int)D::get($uid,$a,'vehicles',(int)$operatorVehicle['id'])['tariff_vehicle_class']===1,
  'Changing a vehicle class from service editor must require the financial consent workflow');
 \ServiceYar\Domain\ServicePricing::setDriverVehicleType($p,$a,(int)$operatorDriver['id'],
   ['vehicleModel'=>'دوو سی یلو','vehicleClass'=>'1']);
 $selectedVehicle=D::get($uid,$a,'vehicles',(int)$operatorVehicle['id']);
 check((int)$selectedVehicle['tariff_vehicle_class']===1 && $selectedVehicle['model']==='دوو سی یلو',
  'An approved model update with unchanged class is still allowed');


 $unnamedVehicle=D::save($uid,$a,'vehicles',['plate'=>'77ی12345','capacity'=>4]);
 $fallbackDriver=D::save($uid,$a,'drivers',['firstName'=>'راننده','lastName'=>'مالک پیش‌فرض','status'=>'active','vehicleId'=>$unnamedVehicle['id']]);
 $fallbackRow=D::get($uid,$a,'vehicles',(int)$unnamedVehicle['id']);
 check($fallbackRow['effective_owner_name']==='راننده مالک پیش‌فرض','Vehicle without explicit owner falls back to its assigned driver');
 $fallbackList=D::list($uid,$a,'vehicles',['search'=>'77ی12345']);
 check(($fallbackList['items'][0]['effective_owner_name']??'')==='راننده مالک پیش‌فرض','Vehicle list uses driver as fallback owner');

 $ownerMatches=D::list($uid,$a,'vehicles',['search'=>'مالک خودروی تست']);
 check(in_array((int)$vehicleRecord['id'],array_map('intval',array_column($ownerMatches['items'],'id')),true),'Vehicles are searchable by owner name');
 $driverMatches=D::list($uid,$a,'vehicles',['driverSearch'=>'یاسین خودرو']);
 check(count($driverMatches['items'])===1 && (int)$driverMatches['items'][0]['id']===(int)$vehicleRecord['id'] && str_contains($driverMatches['items'][0]['driver_name'],'یاسین خودرو'),'Vehicle search resolves the assigned driver within the company');
 $plateMatches=D::list($uid,$a,'vehicles',['plateFirst'=>'۱۲','plateLetter'=>'ب','plateMiddle'=>'۳۴۵','plateRegion'=>'۶۷']);
 check(count($plateMatches['items'])===1 && (int)$plateMatches['items'][0]['id']===(int)$vehicleRecord['id'],'Iranian plate segmented filters normalize Persian numerals');
 check(D::list($uid,$a,'vehicles',['plateRegion'=>'۹۹'])['pagination']['total']===0,'Plate region limits results independently');
 rejected(fn()=>D::list($uid,$a,'vehicles',['plateLetter'=>'@']),'INVALID_PLATE_FILTER');
 D::save($uid,$a,'vehicles',['ownerName'=>'مالک اصلاح شده'],(int)$vehicleRecord['id']);
 check(D::get($uid,$a,'vehicles',(int)$vehicleRecord['id'])['owner_name']==='مالک اصلاح شده','Vehicle owner edit retains linked driver');
 // Regression: a larger linked vehicle permits assigning additional students to its running service.
 $seatVehicle=D::save($uid,$a,'vehicles',['plate'=>'88ب98765','capacity'=>4]);
 $seatDriver=D::save($uid,$a,'drivers',['firstName'=>'ظرفیت','lastName'=>'آزمایشی','status'=>'active','vehicleId'=>$seatVehicle['id']]);
 $legacyDuplicateDriver=D::save($uid,$a,'drivers',['firstName'=>'راننده','lastName'=>'اتصال تکراری','status'=>'active']);
 $p->prepare('UPDATE drivers SET vehicle_id=? WHERE id=? AND agency_id=?')->execute([$seatVehicle['id'],$legacyDuplicateDriver['id'],$a]);
 $seatService=D::save($uid,$a,'services',['title'=>'سرویس افزایش ظرفیت','schoolId'=>$school['id'],'driverId'=>$seatDriver['id'],'capacity'=>4]);
 $seatStudents=[];
 for($i=0;$i<6;$i++){
  $seatStudents[]=D::save($uid,$a,'students',['schoolId'=>$school['id'],'firstName'=>'دانش‌آموز ظرفیت','lastName'=>(string)($i+1),'mobile'=>'09120008'.str_pad((string)(100+$i),3,'0',STR_PAD_LEFT)]);
 }
 // Explicit payroll bases keep seat-capacity tests independent of tuition.
 $payrollFixture=$p->prepare('UPDATE students SET driver_base_monthly=? WHERE id=? AND agency_id=?');
 foreach($seatStudents as $seatStudent)$payrollFixture->execute([100,(int)$seatStudent['id'],$a]);
 for($i=0;$i<4;$i++)D::assignStudent($uid,$a,(int)$seatService['id'],(int)$seatStudents[$i]['id']);
 rejected(fn()=>D::assignStudent($uid,$a,(int)$seatService['id'],(int)$seatStudents[4]['id']),'CAPACITY_EXCEEDED');
 $seatVehicle=D::save($uid,$a,'vehicles',['capacity'=>5,'driverId'=>(int)$seatDriver['id']],(int)$seatVehicle['id']);
 check((int)$seatVehicle['capacity']===5,'Updated vehicle capacity persists');
 check((int)D::get($uid,$a,'drivers',(int)$seatDriver['id'])['vehicle_id']===(int)$seatVehicle['id']&&
   (int)D::get($uid,$a,'drivers',(int)$legacyDuplicateDriver['id'])['vehicle_id']===(int)$seatVehicle['id'],
   'Capacity-only save preserves legacy duplicate driver links without selecting or rewriting them');
 check((int)D::get($uid,$a,'services',(int)$seatService['id'])['capacity']===5,'Active service inherits expanded vehicle capacity');
 D::assignStudent($uid,$a,(int)$seatService['id'],(int)$seatStudents[4]['id']);
 check(count(D::serviceStudents($uid,$a,(int)$seatService['id']))===5,'The new fifth seat accepts a student');
 rejected(fn()=>D::assignStudent($uid,$a,(int)$seatService['id'],(int)$seatStudents[5]['id']),'CAPACITY_EXCEEDED');
 // Re-saving the vehicle should also repair older mismatches without changing its capacity again.
 $p->prepare('UPDATE services SET capacity=4 WHERE id=?')->execute([$seatService['id']]);
 D::save($uid,$a,'vehicles',['capacity'=>5],(int)$seatVehicle['id']);
 check((int)D::get($uid,$a,'services',(int)$seatService['id'])['capacity']===5,'Legacy capacity mismatches recover on vehicle resave');
 // Membership must still save when an unrelated missing driver base prevents
 // rebuilding the service cache; no stale or guessed total is written.
 $reviewService=D::save($uid,$a,'services',['title'=>'نیازمند بازبینی مبنای حقوق',
   'schoolId'=>$school['id'],'driverId'=>$seatDriver['id'],'capacity'=>3,'feeSource'=>'agreed']);
 $reviewStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],'firstName'=>'مبنای',
   'lastName'=>'نامشخص','mobile'=>'09120000967','monthlyFee'=>'600000','feeSource'=>'agreed']);
 $p->prepare('UPDATE students SET driver_base_monthly=NULL WHERE id=? AND agency_id=?')
   ->execute([$reviewStudent['id'],$a]);
 $reviewAssignment=O::assign($uid,$a,(int)$reviewService['id'],(int)$reviewStudent['id'],null,null,
   '2026-11-01','تخصیص مستند با نیاز به بازبینی مبنای حقوق');
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=? AND student_id=?');
 $q->execute([$reviewService['id'],$reviewStudent['id']]);
 check($reviewAssignment['payrollReviewRequired']===true&&
   ($reviewAssignment['payrollReview']['code']??null)==='DRIVER_BASE_MONTHLY_REQUIRED'&&
   (int)$q->fetchColumn()===1,
   'Valid dated assignment persists while a missing payroll base is explicitly deferred for review');
 // Official taxi tariff defaults from supplied Excel: 3 km, economy, district 1.
 $default=\ServiceYar\Domain\TaxiOrganizationTariffs::quote($p,1,'economy',3);
 check($default['driverMonthly']===10000000&&$default['parentMonthly']===12090569,'Taxi workbook fee baseline matches 1405 reference');
 $taxiSchool=D::save($uid,$a,'schools',['name'=>'مدرسه نرخ سازمانی','region'=>'ناحیه 1','schoolType'=>'ابتدایی']);
 $taxiStudent=D::save($uid,$a,'students',['schoolId'=>$taxiSchool['id'],'firstName'=>'نرخ','lastName'=>'سازمانی',
   'mobile'=>'09120000966','academicYear'=>'1405/1406','tariffDistanceKm'=>3,'tariffVehicleClass'=>1,'feeSource'=>'taxi','grade'=>'ابتدایی']);
 check((int)$taxiStudent['monthly_fee']===12090569&&(int)$taxiStudent['driver_base_monthly']===10000000,'Taxi student rate separates parent tuition and driver base');
 $taxiAccount=D::save($uid,$a,'accounts',['code'=>'TAXI-'.$tag,'title'=>'دریافت‌های تعرفه سازمانی']);
 D::save($uid,$a,'ledger',['partyType'=>'student','partyId'=>$taxiStudent['id'],'direction'=>'receipt','amount'=>1000000,
   'entryDate'=>'2026-11-05','method'=>'cash','companyAccountId'=>$taxiAccount['id'],'academicYear'=>'1405-1406']);
 $unassignedTuition=D::get($uid,$a,'students',(int)$taxiStudent['id']);
 check((int)$unassignedTuition['paid_total']===1000000&&(int)$unassignedTuition['outstanding_fee']===0&&(int)$unassignedTuition['student_credit']===1000000,
   'Unassigned student has a receipt credit but no unissued tuition debt');
 $taxiService=D::save($uid,$a,'services',['title'=>'سرویس نرخ مصوب','schoolId'=>$taxiSchool['id'],'capacity'=>1,'status'=>'active']);
 D::assignStudent($uid,$a,(int)$taxiService['id'],(int)$taxiStudent['id']);
 $tuition=D::get($uid,$a,'students',(int)$taxiStudent['id']);
 check((int)$tuition['paid_total']===1000000&&(int)$tuition['invoice_total']===0&&(int)$tuition['outstanding_fee']===0&&(int)$tuition['student_credit']===1000000,
   'Assignment alone preserves receipt credit without issuing tuition before contract approval');
 \ServiceYar\Domain\TaxiOrganizationTariffs::save($uid,['district'=>1,'vehicleClass'=>'economy',
   'rows'=>[['distanceKm'=>3,'driverMonthly'=>11000000,'parentMonthly'=>14000000]]]);
 check((int)\ServiceYar\Domain\TaxiOrganizationTariffs::quote($p,1,'economy',3)['parentMonthly']===14000000,'Admin rate overrides the selected district');
 check((int)\ServiceYar\Domain\TaxiOrganizationTariffs::quote($p,2,'economy',3)['parentMonthly']!==14000000,'Global tariff changes do not leak to other districts');
 check((int)D::get($uid,$a,'students',(int)$taxiStudent['id'])['monthly_fee']===12090569,'Historical stored rate remains fixed after tariff edit');
 $dependencyPreview=\ServiceYar\Domain\FinancialDependencyReview::preview(
  $uid,$a,'students',(int)$taxiStudent['id'],['feeSource'=>'taxi']);
 check($dependencyPreview['changed']===true&&!$dependencyPreview['requiresSpecializedWorkflow'],
   'Driver and parent repricing must be shown to user before applying');
 check(count($dependencyPreview['changes'])>=2,
   'Both parent and driver independently quoted amounts must appear in impact analysis');
 try{
  D::save($uid,$a,'students',['feeSource'=>'taxi'],(int)$taxiStudent['id']);
  throw new RuntimeException('Unconfirmed tariff repricing was permitted');
 }catch(\ServiceYar\Auth\AuthException $expected){
  check($expected->codeName==='FINANCIAL_DEPENDENCY_CONFIRMATION_REQUIRED',
   'Missing consent must return actionable dependency confirmation error');
 }

 $repriced=D::save($uid,$a,'students',[
  'feeSource'=>'taxi','confirmDependencyImpact'=>true,
  'dependencyFingerprint'=>$dependencyPreview['previewFingerprint'],
  'dependencyReason'=>'تأیید اصلاح تعرفه توسط اپراتور در آزمون'
 ],(int)$taxiStudent['id']);
 check((int)$repriced['monthly_fee']===14000000&&(int)$repriced['driver_base_monthly']===11000000,'Explicit fee selection recomputes parent and driver pricing');
 $auditQuery=$p->prepare("SELECT COUNT(*) FROM financial_dependency_change_audit
  WHERE agency_id=? AND entity_type='students' AND entity_id=?");
 $auditQuery->execute([$a,$taxiStudent['id']]);
 check((int)$auditQuery->fetchColumn()===1,
  'Approved tariff repricing must save immutable financial dependency audit');


 // Create a fresh company-priced active service; older report fixtures may
 // already have been unassigned by other test scenarios.
 $repriceSchool=D::save($uid,$feeAgency,'schools',['name'=>'مدرسه بازحساب','schoolType'=>'متوسطه اول']);
 $repriceStudent=D::save($uid,$feeAgency,'students',[
   'schoolId'=>$repriceSchool['id'],'firstName'=>'بازحساب','lastName'=>'شرکت',
   'mobile'=>'09120000994','academicYear'=>'1405/1406','tariffDistanceKm'=>5,
   'tariffVehicleClass'=>1,'feeSource'=>'agency','grade'=>'متوسطه']);
 $repriceService=D::save($uid,$feeAgency,'services',[
   'title'=>'سرویس بازحساب شرکت','schoolId'=>$repriceSchool['id'],
   'capacity'=>1,'status'=>'active','feeSource'=>'agency']);
 D::assignStudent($uid,$feeAgency,(int)$repriceService['id'],(int)$repriceStudent['id']);
 check((int)D::get($uid,$feeAgency,'students',(int)$repriceStudent['id'])['monthly_fee']===1500000,
   'Initial agency rate is quoted from the company price schedule');
 // A school user with student-editing permission but no financial
 // authorization must not be allowed to reprice tuition and driver pay.
 $tariffTestRole=insertFixture('roles',['name'=>'tariff_student_only_'.$tag,'title'=>'Student-only test role']);
 $studentManagePermission=(int)$p->query("SELECT id FROM permissions WHERE name='students.manage'")->fetchColumn();
 $p->prepare('INSERT INTO role_permissions(role_id,permission_id) VALUES(?,?)')
   ->execute([$tariffTestRole,$studentManagePermission]);
 $tariffTestUser=insertFixture('users',['uuid'=>Uuid::v4(),'username'=>'tariff_student_'.$tag,'password_hash'=>'unused']);
 $p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')
   ->execute([$tariffTestUser,$tariffTestRole]);
 $p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')
   ->execute([$feeAgency,$tariffTestUser]);
 rejected(fn()=>\ServiceYar\Domain\AgencySchoolTariffs::recalculate($tariffTestUser,$feeAgency),'FORBIDDEN');
 $p->prepare("UPDATE agency_school_tariffs SET amount_irr=? WHERE agency_id=? AND vehicle_class=1 AND distance_km=5")
   ->execute([1800000,$feeAgency]);
 $agencyReprice=\ServiceYar\Domain\AgencySchoolTariffs::recalculate($uid,$feeAgency);
 check(($agencyReprice['updated']??0)>=1&&($agencyReprice['invoicesSynced']??0)===0
   &&($agencyReprice['servicesUpdated']??0)>=1,
   'Agency reprice synchronizes rates and driver services without issuing invoices: '.json_encode($agencyReprice));
 $recalculatedStudent=D::get($uid,$feeAgency,'students',(int)$repriceStudent['id']);
 check((int)$recalculatedStudent['monthly_fee']===1800000
   &&(int)$recalculatedStudent['driver_base_monthly']===1800000,
   'Agency rate update synchronizes both tuition and driver basis');
 $recalculatedService=D::get($uid,$feeAgency,'services',(int)$repriceService['id']);
 check((int)$recalculatedService['monthly_fee']===1461600,
   'Agency rate update synchronizes net monthly driver payable after deductions');
 $recalculatedInvoice=$p->prepare("SELECT i.amount FROM student_service_debt_invoices m JOIN invoices i ON i.id=m.invoice_id WHERE m.agency_id=? AND m.student_id=?");
 $recalculatedInvoice->execute([$feeAgency,$repriceStudent['id']]);
 check($recalculatedInvoice->fetchColumn()===false,
   'Agency rate update does not issue an uncontracted tuition invoice');
 check((int)D::get($uid,$a,'students',(int)$taxiStudent['id'])['monthly_fee']===14000000,
   'Repricing one company never modifies official taxi tuition in another company');
 $repeat=\ServiceYar\Domain\AgencySchoolTariffs::recalculate($uid,$feeAgency);
 check(($repeat['updated']??-1)===0,'Repeated company tariff recalculation is idempotent');

 $classVehicle=D::save($uid,$a,'vehicles',['plate'=>'VT-'.$tag,'capacity'=>4,'tariffVehicleClass'=>2]);
 $classDriver=D::save($uid,$a,'drivers',['firstName'=>'راننده','lastName'=>'کلاس تست','status'=>'active','vehicleId'=>$classVehicle['id']]);
 D::save($uid,$a,'services',['driverId'=>$classDriver['id']],(int)$taxiService['id']);
 $expectedClassTwo=\ServiceYar\Domain\TaxiOrganizationTariffs::quote($p,1,2,3);
 $assignedAfterVehicleChange=D::get($uid,$a,'students',(int)$taxiStudent['id']);
 check((int)$assignedAfterVehicleChange['tariff_vehicle_class']===2
   &&(int)$assignedAfterVehicleChange['monthly_fee']===$expectedClassTwo['parentMonthly'],
   'Changing the service driver derives class and fare from the registered vehicle');
 rejected(fn()=>D::save($uid,$a,'vehicles',['tariffVehicleClass'=>3],(int)$classVehicle['id']),
   'VEHICLE_CLASS_WORKFLOW_REQUIRED');
 $afterRejectedVehicleEdit=D::get($uid,$a,'students',(int)$taxiStudent['id']);
 check((int)$afterRejectedVehicleEdit['tariff_vehicle_class']===2
   &&(int)$afterRejectedVehicleEdit['monthly_fee']===$expectedClassTwo['parentMonthly'],
   'Unconsented direct class changes must preserve the previous student tariff and invoice');
 $consentedClassChange=\ServiceYar\Domain\VehicleClassChangeWorkflow::apply($uid,$a,(int)$classVehicle['id'],[
    'driverId'=>(int)$classDriver['id'],'tariffVehicleClass'=>'3',
    'updateContract'=>false,'updateStudentDebt'=>false,'updateDriverPay'=>false
 ]);
 check((int)$consentedClassChange['changeId']>0,
    'An explicit vehicle-only class change is transactionally recorded');
 check((int)D::get($uid,$a,'vehicles',(int)$classVehicle['id'])['tariff_vehicle_class']===3,
    'Vehicle class is updated after the consent wizard decisions');
 $afterIndependentConsent=D::get($uid,$a,'students',(int)$taxiStudent['id']);
 check((int)$afterIndependentConsent['tariff_vehicle_class']===2
   &&(int)$afterIndependentConsent['monthly_fee']===$expectedClassTwo['parentMonthly'],
   'Declining debt and payroll adjustments preserves the previous student rates');
 $classAudit=$p->prepare('SELECT id,old_vehicle_class,new_vehicle_class,update_student_debt,update_driver_pay FROM vehicle_class_changes WHERE id=? AND agency_id=?');
 $classAudit->execute([(int)$consentedClassChange['changeId'],$a]);$auditRow=$classAudit->fetch(\PDO::FETCH_ASSOC);
 check($auditRow && (int)$auditRow['old_vehicle_class']===2&&(int)$auditRow['new_vehicle_class']===3
   &&(int)$auditRow['update_student_debt']===0&&(int)$auditRow['update_driver_pay']===0,
   'Historic class and independent consent decisions survive the transaction');
 D::save($uid,$a,'students',['address'=>'نشانی تغییر کرده بدون تغییر تعرفه'],(int)$taxiStudent['id']);
 $afterStudentEdit=D::get($uid,$a,'students',(int)$taxiStudent['id']);
 check((int)$afterStudentEdit['tariff_vehicle_class']===2
    &&(int)$afterStudentEdit['monthly_fee']===$expectedClassTwo['parentMonthly'],
    'A later unrelated student edit cannot bypass the declined student-debt repricing');
 D::save($uid,$a,'services',['title'=>'سرویس بدون تغییر نرخ'],(int)$taxiService['id']);
 $afterServiceEdit=D::get($uid,$a,'students',(int)$taxiStudent['id']);
 check((int)$afterServiceEdit['tariff_vehicle_class']===2
    &&(int)$afterServiceEdit['monthly_fee']===$expectedClassTwo['parentMonthly'],
    'A later unrelated service edit cannot overwrite the previously declined tuition change');
 // Signed-amount and invoice adjustment lifecycle: original issued documents
 // remain unchanged; an effective-dated memorandum changes enforceable debt.
 $classYear='1405-1406';
 $classStart='2026-09-23';$classEnd='2027-06-22';$classEffective='2026-11-20';
 $classOriginalMonthly=(int)$afterServiceEdit['monthly_fee'];
 $classOriginalAmount=\ServiceYar\Domain\ContractBilling::quote($classYear,$classStart,$classEnd,$classOriginalMonthly)['amount'];
 $classStudentContract=D::save($uid,$a,'contracts',[
    'title'=>'قرارداد تغییر کلاس خودرو','partyType'=>'student','partyId'=>(int)$taxiStudent['id'],
    'startDate'=>$classStart,'endDate'=>$classEnd,'amount'=>$classOriginalAmount
 ]);
 $classInvoice=insertFixture('invoices',[
    'agency_id'=>$a,'party_type'=>'student','party_id'=>(int)$taxiStudent['id'],
    'title'=>'شهریه آزمایشی تغییر کلاس','amount'=>$classOriginalAmount,
    'status'=>'open','issue_date'=>$classStart,'due_date'=>$classEnd
 ]);
 // Historical records may contain Persian digits and / separators.
 insertFixture('student_contract_invoices',[
    'agency_id'=>$a,'student_id'=>(int)$taxiStudent['id'],
    'academic_year'=>'۱۴۰۵/۱۴۰۶','contract_id'=>(int)$classStudentContract['id'],'invoice_id'=>$classInvoice
 ]);
 $paidToClassInvoice=insertFixture('payments',[
    'agency_id'=>$a,'invoice_id'=>$classInvoice,'amount'=>500000,'payment_date'=>'2026-11-03'
 ]);
 $oldClassBefore=(int)D::get($uid,$a,'vehicles',(int)$classVehicle['id'])['tariff_vehicle_class'];
 check($oldClassBefore===3,'Prior vehicle-only transition leaves the vehicle in class three');
 $allConsented=\ServiceYar\Domain\VehicleClassChangeWorkflow::apply($uid,$a,(int)$classVehicle['id'],[
    'driverId'=>(int)$classDriver['id'],'tariffVehicleClass'=>'1',
    'updateContract'=>true,'contractEffectiveDate'=>$classEffective,
    'updateStudentDebt'=>true,'studentDebtEffectiveDate'=>$classEffective,
    'updateDriverPay'=>true,'driverPayEffectiveDate'=>$classEffective
 ]);
 check((int)$allConsented['changeId']>0,'Approved class change with contractual and financial adjustments commits');
 $qClass=$p->prepare('SELECT a.amount_irr,a.academic_year FROM vehicle_class_debt_adjustments a WHERE a.agency_id=? AND a.change_id=? AND a.student_id=?');
 $qClass->execute([$a,$allConsented['changeId'],$taxiStudent['id']]);
 $classAdjustment=$qClass->fetch(\PDO::FETCH_ASSOC);
 check((bool)$classAdjustment,'Approved student rate change produces a signed adjustment memo');
 $newMonthly=(int)D::get($uid,$a,'students',(int)$taxiStudent['id'])['monthly_fee'];
 $remainingOld=\ServiceYar\Domain\ContractBilling::quote($classYear,$classEffective,$classEnd,$classOriginalMonthly)['amount'];
 $remainingNew=\ServiceYar\Domain\ContractBilling::quote($classYear,$classEffective,$classEnd,$newMonthly)['amount'];
 $expectedAdjustment=$remainingNew-$remainingOld;
 check((int)$classAdjustment['amount_irr']===$expectedAdjustment,
   'Signed class-change adjustment equals exact contractual fee difference for remaining school term');
 $qClass=$p->prepare('SELECT amount FROM invoices WHERE agency_id=? AND id=?');
 $qClass->execute([$a,$classInvoice]);
 check((int)$qClass->fetchColumn()===$classOriginalAmount,
   'Issued invoice amount remains immutable after adjustment');
 $qClass=$p->prepare('SELECT amount FROM payments WHERE agency_id=? AND id=?');
 $qClass->execute([$a,$paidToClassInvoice]);
 check((int)$qClass->fetchColumn()===500000,'Already received invoice payments survive class change');
 $classAccount=\ServiceYar\Domain\StudentServiceBilling::account($uid,$a,(int)$taxiStudent['id']);
 check((int)$classAccount['totals']['invoiced']===$classOriginalAmount+$expectedAdjustment,
   'Student account includes the signed adjustment in collectible annual tuition');
 $classInvoiceAccount=array_values(array_filter($classAccount['invoices'],static fn($i)=>(int)$i['id']===$classInvoice));
 check(count($classInvoiceAccount)===1
   &&(int)$classInvoiceAccount[0]['originalAmount']===$classOriginalAmount
   &&(int)$classInvoiceAccount[0]['effectiveAmount']===$classOriginalAmount+$expectedAdjustment
   &&(int)$classInvoiceAccount[0]['remainingAmount']===max(0,$classOriginalAmount+$expectedAdjustment-(int)$classAccount['totals']['received']),
   'Previously issued invoice displays corrected effective amount and due balance while preserving original');
 $existingContractRows=\ServiceYar\Domain\ContractDocuments::listing($uid,$a,'parent');
 $amendedContractRow=array_values(array_filter($existingContractRows,static fn($row)=>(int)$row['id']===(int)$classStudentContract['id']));
 check(count($amendedContractRow)===1
   &&(int)$amendedContractRow[0]['original_amount']===$classOriginalAmount
   &&(int)$amendedContractRow[0]['effective_amount']===$classOriginalAmount+$expectedAdjustment,
   'Previous parent contract list shows its corrected amount on the original record');
 $amendedContractEdit=\ServiceYar\Domain\ContractDocuments::editData($uid,$a,(int)$classStudentContract['id']);
 check((int)$amendedContractEdit['original_amount']===$classOriginalAmount
   &&(int)$amendedContractEdit['effective_amount']===$classOriginalAmount+$expectedAdjustment,
   'Existing contract editor reads the corrected effective value');
 $amendedPrint=\ServiceYar\Domain\ContractDocuments::printable($uid,$a,(int)$classStudentContract['id']);
 check(str_contains((string)$amendedPrint['html'],'الحاقیه تغییر کلاس خودرو')
   &&str_contains((string)$amendedPrint['html'],'تعهد اصلاح‌شده تا امروز')
   &&str_contains((string)$amendedPrint['html'],'مبلغ قرارداد اصلی'),
   'Existing contract print includes the historic original plus effective financial amendment');
 $existingInvoiceDetail=D::get($uid,$a,'invoices',$classInvoice);
 check((int)$existingInvoiceDetail['original_amount']===$classOriginalAmount
   &&(int)$existingInvoiceDetail['effective_amount']===$classOriginalAmount+$expectedAdjustment,
   'Existing invoice details expose effective amount with the original audit value');
 $listedInvoice=D::list($uid,$a,'invoices',['search'=>'شهریه آزمایشی تغییر کلاس']);
 $effectiveInvoice=null;
 foreach($listedInvoice['items'] as $row)if((int)$row['id']===$classInvoice)$effectiveInvoice=$row;
 check($effectiveInvoice!==null
   &&(int)$effectiveInvoice['class_adjustment_amount']===$expectedAdjustment
   &&(int)$effectiveInvoice['effective_amount']===$classOriginalAmount+$expectedAdjustment,
   'Invoice list clearly distinguishes original amount, signed adjustment, and revised amount');
 $classHistory=\ServiceYar\Domain\VehicleClassHistory::list($uid,$a,null,['newClass'=>'1','search'=>'کلاس تست']);
 check((bool)array_filter($classHistory,static fn($row)=>(int)$row['id']===(int)$allConsented['changeId']),
   'Filtered vehicle-class report includes committed event and driver');
 $classDetail=\ServiceYar\Domain\VehicleClassHistory::detail($uid,$a,(int)$allConsented['changeId']);
 check(count($classDetail['adjustments'])===1&&count($classDetail['contracts'])>=1
   &&count($classDetail['rates'])===2,
   'Audit detail links contract appendices, one debt adjustment, and two independent rate periods');

 $tariffPreview=\ServiceYar\Domain\LegacyServiceTariffMigration::run($uid,$a,false);
 check(($tariffPreview['servicesToChange']??-1)===
   (($tariffPreview['servicesAmountToChange']??0)+($tariffPreview['servicesSourceOnlyToChange']??0)),
   'Tariff preview separates actual monetary changes from source-only corrections');
 check(($tariffPreview['servicesReady']??-1)===
   (($tariffPreview['servicesToChange']??0)+($tariffPreview['servicesAlreadyCurrent']??0)),
   'Tariff preview accounts for unchanged service amounts instead of marking all ready rows corrected');
 check(count($tariffPreview['serviceChanges']??[])===($tariffPreview['servicesToChange']??-1),
   'Tariff preview includes persisted comparison values for every changed service');
 check(count($tariffPreview['studentChanges']??[])===($tariffPreview['studentsToChange']??-1),
   'Tariff preview lists only student rows needing a real update');
 $draftError=array_values(array_filter($tariffPreview['errors'],static fn($e)=>(int)($e['studentId']??0)===(int)$draftStudent['id']));
 check(count($draftError)>0 && ($draftError[0]['studentName']??'')==='آزمون مهر'
  && !empty($draftError[0]['schoolName']) && in_array('پیش‌نویس مهر',array_map(static fn($name)=>preg_replace('/\\s*\\(.*$/u','',$name),$draftError[0]['serviceNames']??[]),true),
  'Repricing diagnostics identify the real student, school and service instead of only numeric ids');
 // Annual driver contract uses each assigned student's gross driver basis and the
 // agency's current deductions once, not already-net services.monthly_fee.
 $contractDriver=insertFixture('drivers',['uuid'=>Uuid::v4(),'agency_id'=>$a,
  'first_name'=>'تخصیص','last_name'=>'آزمون','national_code'=>'1234567890',
  'is_active'=>1]);
 $contractPrimary=insertFixture('students',['uuid'=>Uuid::v4(),'agency_id'=>$a,
  'school_id'=>$school['id'],'first_name'=>'اول','last_name'=>'ابتدایی',
  'grade'=>'ابتدایی','fee_source'=>'agency','monthly_fee'=>18000000,'driver_base_monthly'=>10000000]);
 $contractSecondary=insertFixture('students',['uuid'=>Uuid::v4(),'agency_id'=>$a,
  'school_id'=>$school['id'],'first_name'=>'دوم','last_name'=>'دبیرستان',
  'grade'=>'متوسطه','fee_source'=>'taxi','monthly_fee'=>30000000,'driver_base_monthly'=>20000000]);
 $firstService=insertFixture('services',['uuid'=>Uuid::v4(),'agency_id'=>$a,
  'driver_id'=>$contractDriver,'school_id'=>$school['id'],'title'=>'سرویس دبستان',
  'status'=>'active','monthly_fee'=>111111]);
 $secondService=insertFixture('services',['uuid'=>Uuid::v4(),'agency_id'=>$a,
  'driver_id'=>$contractDriver,'school_id'=>$school['id'],'title'=>'سرویس دبیرستان',
  'status'=>'active','monthly_fee'=>222222]);
 $p->prepare('INSERT INTO service_students(service_id,student_id) VALUES(?,?),(?,?)')
  ->execute([$firstService,$contractPrimary,$secondService,$contractSecondary]);
 $policy=\ServiceYar\Domain\DriverDeductionPolicy::rates($a);
 $primaryNet=\ServiceYar\Domain\DriverDeductionPolicy::calculate(10000000,$policy)['net_earned'];
 $secondaryNet=20000000;
 $expectedAnnual=(int)round($primaryNet*8.5)+(int)round($secondaryNet*9);
 $driverPreview=$docApi::draftData($uid,$a,'driver',(int)$contractDriver);
 check($driverPreview['suggestedTotal']===$expectedAnnual,
  'Annual driver preview sums 8.5/9-month net fees without double deduction');
 check(count($driverPreview['driverAnnual']['services'])===2,
  'Annual preview includes every assigned student service and its duration');
 $driverDoc=$docApi::issue($uid,$a,'driver',[
  'partyId'=>(int)$contractDriver,'startDate'=>'2026-09-23','endDate'=>'2027-06-22',
  'amount'=>1, // UI value cannot override the authoritative server calculation
  'overrides'=>['managerName'=>'مدیر نمونه']
 ]);
  rejected(fn()=>$docApi::issue($uid,$a,'driver',[
   'partyId'=>(int)$contractDriver,'startDate'=>'2026-10-01','endDate'=>'2027-06-22',
   'overrides'=>['managerName'=>'مدیر نمونه']
  ]),'DRIVER_CONTRACT_PERIOD_CONFLICT');
  rejected(fn()=>D::save($uid,$a,'contracts',[
   'title'=>'نسخه هم‌پوشان قرارداد راننده','partyType'=>'driver','partyId'=>$contractDriver,
   'status'=>'active','startDate'=>'2026-10-01','endDate'=>'2027-06-22','amount'=>'1000'
  ]),'DRIVER_CONTRACT_PERIOD_CONFLICT');
  rejected(fn()=>D::save($uid,$a,'contracts',[
   'title'=>'قرارداد فعال بدون تاریخ','partyType'=>'driver','partyId'=>$contractDriver,
   'status'=>'active','amount'=>'1000'
  ]),'INVALID_CONTRACT_DATES');
 $driverContract=$p->prepare('SELECT amount,snapshot_json FROM contracts WHERE id=? AND agency_id=?');
 $driverContract->execute([$driverDoc['id'],$a]);$storedDriver=$driverContract->fetch(PDO::FETCH_ASSOC);
 check((int)$storedDriver['amount']===$expectedAnnual,
  'Server stores the actual annual net fee regardless of submitted amount');
 $calculation=json_decode($storedDriver['snapshot_json'],true)['driverAnnualCalculation'];
 check($calculation['netAnnual']===$expectedAnnual&&count($calculation['services'])===2,
  'Issued contract snapshots exact service and deduction breakdown');
 $driverPrint=$docApi::printable($uid,$a,(int)$driverDoc['id'])['html'];
 check(str_contains($driverPrint,'تخصیص آزمون')&&str_contains($driverPrint,'سرویس دبستان'),
  'Driver contract prints annual net amount and assigned services');
 check(count($docApi::listing($uid,$a,'driver'))===1,'Driver tab excludes parent contracts');
 $p->prepare('UPDATE services SET monthly_fee=0 WHERE id IN (?,?) AND agency_id=?')
  ->execute([$firstService,$secondService,$a]);
 check($docApi::printable($uid,$a,(int)$driverDoc['id'])['html']===$driverPrint,
  'Driver contract historical print is invariant when service fees later change');
 $customRates=['supervision'=>5.0,'coordination'=>2.0,'overhead'=>4.0,'insurance'=>6.0];
 $p->prepare("INSERT INTO agency_settings(agency_id,setting_key,setting_value,is_secret)
   VALUES(?,?,?,0) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")
   ->execute([$a,\ServiceYar\Domain\DriverDeductionPolicy::KEY,
    \ServiceYar\Domain\DriverDeductionPolicy::validate($customRates)]);
 $newAnnual=$docApi::draftData($uid,$a,'driver',(int)$contractDriver)['driverAnnual'];
 $customExpected=(int)round(\ServiceYar\Domain\DriverDeductionPolicy::calculate(10000000,$customRates)['net_earned']*8.5)
  +20000000*9;
 check($newAnnual['netAnnual']===$customExpected,
  'Driver contract uses current company-specific deduction percentages');
 check($docApi::printable($uid,$a,(int)$driverDoc['id'])['html']===$driverPrint,
  'Existing contract document remains unchanged after deduction policy updates');

 // Global administrator deletion must revoke sessions and preserve audit ownership.
 $userToDelete=insertFixture('users',['uuid'=>Uuid::v4(),'username'=>'delete_'.$tag,
  'password_hash'=>'unused','first_name'=>'آزمایشی','last_name'=>'حذف']);
 $p->prepare('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)')->execute([$userToDelete,$operator]);
 $p->prepare('INSERT INTO agency_users(agency_id,user_id) VALUES(?,?)')->execute([$a,$userToDelete]);
 rejected(fn()=>\ServiceYar\Users\UserService::delete($uid,$uid),'SELF_PROTECTION');
 rejected(fn()=>\ServiceYar\Users\UserService::delete($viewer,$userToDelete),'FORBIDDEN');
 $deleted=\ServiceYar\Users\UserService::delete($uid,$userToDelete);
 check($deleted['deleted']===true,'Super-admin can archive another user');
 $deletedRow=$p->prepare('SELECT is_active,deleted_at FROM users WHERE id=?');
 $deletedRow->execute([$userToDelete]);$state=$deletedRow->fetch(PDO::FETCH_ASSOC);
 check((int)$state['is_active']===0&&$state['deleted_at']!==null,
  'Removed user is disabled and soft-deleted without breaking historical links');
 check(!in_array($userToDelete,array_map('intval',array_column(
   \ServiceYar\Users\UserService::list($uid,0),'id')),true),
  'Deleted users disappear from the global management list');
 rejected(fn()=>\ServiceYar\Users\UserService::delete($uid,$userToDelete),'NOT_FOUND');
 // Expanded profile data: administrator and self-service share one validated schema.
 $profileData=\ServiceYar\Users\UserService::updateOwnProfile($viewer,[
  'firstName'=>'کاربر','lastName'=>'آزمایشی','mobile'=>'09123456789',
  'nationalCode'=>'1234567891','email'=>'sample@example.org',
  'address'=>'مشهد، نشانی نمونه','postalCode'=>'1234567890','emergencyPhone'=>'09120000000'
 ]);
 check($profileData['firstName']==='کاربر'&&$profileData['mobile']==='09123456789',
  'User may edit their own personal contact and identity information');
 check(($profileData['has_photo']??null)===false,
  'Users without portraits expose has_photo=false to avoid missing-image requests');
 $globalUsers=\ServiceYar\Users\UserService::list($uid,0);
 $viewerResult=array_values(array_filter($globalUsers,fn($item)=>(int)$item['id']===$viewer))[0]??[];
 check(($viewerResult['has_photo']??null)===false,'User list does not advertise missing portrait as an image URL');
 check(($viewerResult['national_code']??null)==='1234567891'
   &&($viewerResult['address']??null)==='مشهد، نشانی نمونه',
  'Global administrator sees saved national identifier and contact details');
 rejected(fn()=>\ServiceYar\Users\UserService::updateOwnProfile($viewer,[
  'firstName'=>'کاربر','lastName'=>'آزمایشی','nationalCode'=>'1111111111']),'INVALID_NATIONAL_CODE');
 rejected(fn()=>\ServiceYar\Users\UserService::updateOwnProfile($viewer,[
  'firstName'=>'کاربر','lastName'=>'آزمایشی','mobile'=>'123']),'INVALID_MOBILE');
 rejected(fn()=>\ServiceYar\Users\UserPhotos::remove($viewer,$a,$uid),'FORBIDDEN');
 $photoRemoval=\ServiceYar\Users\UserPhotos::remove($uid,0,$viewer);
 check($photoRemoval['removed']===true,'Only authorized managers and users may remove a portrait');
 $adminProfile=\ServiceYar\Users\UserService::save($uid,0,['mobile'=>'09121111111'], $viewer);
 check(($adminProfile['mobile']??'')==='09121111111',
  'Super administrator may correct other user contact information');
 // Validate the actual batched reconciliation engine against MariaDB,
 // including invoice grouping, SQL LIKE escaping and tenant isolation.
 $reconA=D::save($uid,$a,'students',[
  'schoolId'=>$school['id'],'firstName'=>'ممیزی','lastName'=>'مالی',
  'mobile'=>'09120000881','academicYear'=>'1405/1406','monthlyFee'=>'900'
 ]);
 $reconB=D::save($uid,$b,'students',[
  'schoolId'=>$otherSchool['id'],'firstName'=>'ممیزی','lastName'=>'مالی',
  'mobile'=>'09120000882','academicYear'=>'1405/1406','monthlyFee'=>'1200'
 ]);
 $reconInvoiceA=D::save($uid,$a,'invoices',[
  'title'=>'صورت‌حساب ممیزی الف','partyType'=>'student','partyId'=>$reconA['id'],'amount'=>'7650'
 ]);
 $reconInvoiceB=D::save($uid,$b,'invoices',[
  'title'=>'صورت‌حساب ممیزی ب','partyType'=>'student','partyId'=>$reconB['id'],'amount'=>'10200'
 ]);
 $reconReport=\ServiceYar\Domain\FinancialReconciliation::report($uid,$a,['academicYear'=>'1405-1406','student'=>'ممیزی']);
 check(($reconReport['readOnly']??false)===true,'Reconciliation must be read-only');
 $reconRows=array_values(array_filter($reconReport['items'],fn($item)=>(int)$item['student_id']===(int)$reconA['id']));
 check(count($reconRows)===1,'Batched reconciliation includes the local student with unmatched invoice');
 check(in_array((int)$reconInvoiceA['id'],array_map('intval',array_column($reconRows[0]['invoices'],'id')),true),
  'Batched reconciliation groups local invoice records correctly');
 check(!in_array((int)$reconInvoiceB['id'],array_map('intval',array_column($reconRows[0]['invoices'],'id')),true),
  'Foreign agency invoices are excluded from batched reconciliation');
 check(!in_array((int)$reconB['id'],array_map('intval',array_column($reconReport['items'],'student_id')),true),
  'Foreign agency students never appear in reconciliation');
 $literalSearch=\ServiceYar\Domain\FinancialReconciliation::report($uid,$a,['academicYear'=>'1405-1406','student'=>'%_']);
 check(($literalSearch['count']??-1)===0,'LIKE wildcard characters are interpreted literally');
 rejected(fn()=>\ServiceYar\Domain\FinancialReconciliation::report($uid,$a,['academicYear'=>'1405-1406','student'=>['invalid']]),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\FinancialReconciliation::report($uid,$a,['academicYear'=>'1405-1406','student'=>str_repeat('a',241)]),'VALIDATION_ERROR');
 rejected(fn()=>\ServiceYar\Domain\FinancialReconciliation::report($viewer,$b,['academicYear'=>'1405-1406']),'SCOPE_FORBIDDEN');
 // End-to-end no-student class swap: approval, historical contract amendment,
 // tenant isolation, idempotent retry and immutable monetary document.
 $oldClassVehicle=D::save($uid,$a,'vehicles',[
   'plate'=>'TEST-OLD-'.$tag,'capacity'=>4,'model'=>'پراید','tariffVehicleClass'=>1
 ]);
 $newClassVehicle=D::save($uid,$a,'vehicles',[
   'plate'=>'TEST-NEW-'.$tag,'capacity'=>4,'model'=>'ساینا','tariffVehicleClass'=>2
 ]);
 $classDriver=D::save($uid,$a,'drivers',[
   'firstName'=>'آزمون','lastName'=>'تغییرکلاس','status'=>'active',
   'vehicleId'=>$oldClassVehicle['id']
 ]);
 $classDriverContract=D::save($uid,$a,'contracts',[
   'title'=>'قرارداد راننده تغییر کلاس','partyType'=>'driver','partyId'=>$classDriver['id'],
   'startDate'=>'2026-09-23','endDate'=>'2027-06-22','amount'=>'8000000'
 ]);
 $classChoices=[
   'driverId'=>(int)$classDriver['id'],'tariffVehicleClass'=>2,
   'updateContract'=>true,'contractEffectiveDate'=>'2026-11-16',
   'updateStudentDebt'=>false,'updateDriverPay'=>false,
 ];
 $classSwap=\ServiceYar\Domain\VehicleClassChangeWorkflow::apply($uid,$a,(int)$newClassVehicle['id'],$classChoices);
 check((int)$classSwap['driverId']===(int)$classDriver['id']
   &&(int)$classSwap['affectedStudents']===0,'Approved empty-service swap has no invented student charges');
 $classId=(int)$classSwap['changeId'];
 $q=$p->prepare('SELECT COUNT(*) FROM vehicle_class_contract_appendices WHERE agency_id=? AND change_id=? AND contract_id=?');
 $q->execute([$a,$classId,$classDriverContract['id']]);
 check((int)$q->fetchColumn()===1,'Driver contract receives exactly one append-only amendment');
 $q=$p->prepare('SELECT amount FROM contracts WHERE agency_id=? AND id=?');
 $q->execute([$a,$classDriverContract['id']]);
 check((int)$q->fetchColumn()===8000000,'Issued driver contract amount is never rewritten by class swap');
 $q=$p->prepare('SELECT COUNT(*) FROM vehicle_class_debt_adjustments WHERE agency_id=? AND change_id=?');
 $q->execute([$a,$classId]);
 check((int)$q->fetchColumn()===0,'Declining student-debt adjustment leaves financial ledger untouched');
 rejected(fn()=>\ServiceYar\Domain\VehicleClassChangeWorkflow::apply(
   $uid,$a,(int)$newClassVehicle['id'],$classChoices),'VEHICLE_CLASS_NOT_CHANGED');
 rejected(fn()=>\ServiceYar\Domain\VehicleClassHistory::detail($uid,$b,$classId),'CHANGE_NOT_FOUND');


 // A signed 10% student discount must be reflected in the issued invoice,
 // student account, management list, and aggregate report exactly once.
 // A cancellation creates a signed opposite event, not an invoice rewrite.
 $discountScope=$p->prepare('SELECT sv.id,sv.driver_id FROM service_students ss
    JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=?
    WHERE ss.student_id=? AND sv.driver_id IS NOT NULL LIMIT 1');
 $discountScope->execute([$a,$taxiStudent['id']]);$scope=$discountScope->fetch(PDO::FETCH_ASSOC);
 check((bool)$scope,'Discount regression fixture has a real driver and service');
 $journalLookup=$p->prepare("SELECT id FROM accounting_documents WHERE agency_id=? AND status='approved' ORDER BY id LIMIT 1");
 $journalLookup->execute([$a]);$journalForTest=(int)$journalLookup->fetchColumn();
 check($journalForTest>0,'Discount financial effect references an existing approved journal');
 $discountId=insertFixture('student_discounts',[
    'agency_id'=>$a,'student_id'=>(int)$taxiStudent['id'],
    'contract_id'=>(int)$classStudentContract['id'],
    'rate_milli_percent'=>10000,'reason'=>'تخفیف آزمون هماهنگی صورت‌حساب',
    'effective_from'=>'2026-11-15','effective_to'=>'2027-06-23',
    'apply_to_student'=>1,'apply_to_driver'=>0,
    'request_key'=>\ServiceYar\Support\Uuid::v4(),'created_by'=>$uid
 ]);
 $firstDiscountEffect=insertFixture('student_discount_financial_effects',[
    'agency_id'=>$a,'discount_id'=>$discountId,
    'student_id'=>(int)$taxiStudent['id'],'driver_id'=>(int)$scope['driver_id'],
    'service_id'=>(int)$scope['id'],'contract_id'=>(int)$classStudentContract['id'],
    'invoice_id'=>$classInvoice,'academic_year'=>'1405-1406',
    'effective_date'=>'2026-11-15','event_type'=>'create',
    'student_discount_irr'=>1000,'driver_discount_irr'=>0,
    'journal_document_id'=>$journalForTest,'request_key'=>\ServiceYar\Support\Uuid::v4(),
    'calculation_snapshot'=>'{}'
 ]);
 $expectedEffectiveInvoice=$classOriginalAmount+$expectedAdjustment-1000;
 $discountInvoiceDetail=D::get($uid,$a,'invoices',$classInvoice);
 check((int)$discountInvoiceDetail['amount']===$classOriginalAmount
       && (int)$discountInvoiceDetail['student_discount_amount']===1000
       && (int)$discountInvoiceDetail['effective_amount']===$expectedEffectiveInvoice,
       'Invoice detail preserves original while reducing effective charge by a signed student discount');
 $discountInvoiceList=D::list($uid,$a,'invoices',['search'=>'شهریه آزمایشی تغییر کلاس']);
 $listedDiscountInvoice=array_values(array_filter($discountInvoiceList['items'],
    static fn($x)=>(int)$x['id']===$classInvoice));
 check(count($listedDiscountInvoice)===1
       &&(int)$listedDiscountInvoice[0]['student_discount_amount']===1000
       &&(int)$listedDiscountInvoice[0]['effective_amount']===$expectedEffectiveInvoice,
       'Invoice management list agrees with invoice detail on effective student discount');
 $discountAccount=\ServiceYar\Domain\StudentServiceBilling::account($uid,$a,(int)$taxiStudent['id']);
 $accountDiscountInvoice=array_values(array_filter($discountAccount['invoices'],
    static fn($x)=>(int)$x['id']===$classInvoice));
 check(count($accountDiscountInvoice)===1
       &&(int)$accountDiscountInvoice[0]['effectiveAmount']===$expectedEffectiveInvoice
       &&(int)$discountInvoiceList['summary']['amount']===$expectedEffectiveInvoice,
       'Parent financial account and invoice report use the same discounted debt');
  $schoolDebtReportWithDiscount=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$a,[
    'schoolId'=>$taxiSchool['id'],'academicYear'=>'1405-1406','positiveOnly'=>'0'
  ],true);
  $schoolDebtDiscountRow=array_values(array_filter($schoolDebtReportWithDiscount['items'],
    static fn($row)=>(int)$row['student_id']===(int)$taxiStudent['id']));
  $schoolDebtDiscountActual=$schoolDebtDiscountRow[0]['total_debt']??'missing';
  check(count($schoolDebtDiscountRow)===1
        &&$schoolDebtDiscountActual===number_format($expectedEffectiveInvoice,2,'.',''),
        'School debtor report applies the approved student discount exactly once in its academic year (expected '
          .number_format($expectedEffectiveInvoice,2,'.','').', got '.$schoolDebtDiscountActual.')');
 // A matching cancellation reverses the entire historical benefit without
 // modifying either the issued invoice or previously received payment.
 insertFixture('student_discount_financial_effects',[
    'agency_id'=>$a,'discount_id'=>$discountId,
    'student_id'=>(int)$taxiStudent['id'],'driver_id'=>(int)$scope['driver_id'],
    'service_id'=>(int)$scope['id'],'contract_id'=>(int)$classStudentContract['id'],
    'invoice_id'=>$classInvoice,'academic_year'=>'1405-1406',
    'effective_date'=>'2026-11-16','event_type'=>'cancel',
    'student_discount_irr'=>1000,'driver_discount_irr'=>0,
    'journal_document_id'=>$journalForTest,'request_key'=>\ServiceYar\Support\Uuid::v4(),
    'calculation_snapshot'=>'{}'
 ]);
 $cancelledDiscountDetail=D::get($uid,$a,'invoices',$classInvoice);
 check((int)$cancelledDiscountDetail['student_discount_amount']===0
       &&(int)$cancelledDiscountDetail['effective_amount']===$classOriginalAmount+$expectedAdjustment
       &&(int)$cancelledDiscountDetail['amount']===$classOriginalAmount,
       'Cancelled student discount reverses invoice effective amount without rewriting the issued charge');
  $schoolDebtReportAfterDiscountCancel=\ServiceYar\Domain\SchoolDebtorsReport::report($uid,$a,[
    'schoolId'=>$taxiSchool['id'],'academicYear'=>'1405-1406','positiveOnly'=>'0'
  ],true);
  $schoolDebtDiscountRow=array_values(array_filter($schoolDebtReportAfterDiscountCancel['items'],
    static fn($row)=>(int)$row['student_id']===(int)$taxiStudent['id']));
  check(count($schoolDebtDiscountRow)===1
        &&$schoolDebtDiscountRow[0]['total_debt']===number_format($classOriginalAmount+$expectedAdjustment,2,'.',''),
        'Reversed discount returns to the original year-specific debt without changing the invoice');


 // Service change center: strict preview, idempotency, historical dates and
 // safe suspension/resumption without editing immutable contract documents.
 $ownFixtureTransaction=!$p->inTransaction();
 if($ownFixtureTransaction)$p->beginTransaction();
 check($p->inTransaction(),'Change scenario operates inside disposable CI transaction');
 $changeStudent=D::save($uid,$a,'students',[
   'schoolId'=>$school['id'],'firstName'=>'سناریو','lastName'=>'تاریخی',
   'mobile'=>'09120000661','monthlyFee'=>'1000000'
 ]);
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")
   ->execute([$changeStudent['id'],$a]);
 $changeService=D::save($uid,$a,'services',[
   'title'=>'کنترل تغییرات سرویس','schoolId'=>$school['id'],
   'driverId'=>$driver['id'],'capacity'=>3,'status'=>'active'
 ]);
 O::assign($uid,$a,(int)$changeService['id'],(int)$changeStudent['id'],null,null,
   '2026-11-01','مستند شروع خدمت آزمایشی');
 $changeBase=[
   'serviceId'=>(int)$changeService['id'],
   'studentId'=>(int)$changeStudent['id'],
   'cause'=>'parent_request','reason'=>'ثبت مستند وقفه در مرکز تغییرات'
 ];
 $suspend=$changeBase+['type'=>'suspend','from'=>'2026-11-24'];
 $first=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$suspend);
 check(($first['impact']['invoiceChanged']??true)===false,
   'Preview does not silently rewrite issued tuition invoice');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,
   $suspend+['confirmed'=>true,'requestKey'=>str_repeat('a',64)]),'SERVICE_CHANGE_CONFIRMATION_REQUIRED');
 $accepted=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$suspend+[
   'requestKey'=>str_repeat('a',64),'confirmed'=>true,
   'previewFingerprint'=>$first['previewFingerprint']
 ]);
 check($accepted['status']==='applied','Suspension saves dated service change');
 $idq=$p->prepare('SELECT effective_from,effective_to,service_state FROM school_service_identity_periods
   WHERE agency_id=? AND service_id=? AND student_id=? ORDER BY id');
 $idq->execute([$a,$changeService['id'],$changeStudent['id']]);
 $identity=$idq->fetchAll(PDO::FETCH_ASSOC);
 check(count($identity)===1&&$identity[0]['effective_from']==='2026-11-01'
   &&$identity[0]['effective_to']==='2026-11-24'
   &&$identity[0]['service_state']==='suspended',
   'Initial identity history uses documented period start, not last served day');

 $duplicate=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$suspend+[
   'requestKey'=>str_repeat('a',64),'confirmed'=>true,
   'previewFingerprint'=>$first['previewFingerprint']
 ]);
 check($duplicate['alreadyApplied']===true&&$duplicate['id']===$accepted['id'],
   'Replay with same key cannot duplicate a service change');
 $members=D::serviceStudents($uid,$a,(int)$changeService['id']);
 check($members[0]['actual_service_status']==='suspended' &&
   $members[0]['actual_service_end']==='2026-11-24',
   'Closed service displays dated end rather than an invented active period');
 $resume=$changeBase+['type'=>'resume','from'=>'2026-11-26'];
 $resumePreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$resume);
 $resumed=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$resume+[
   'requestKey'=>str_repeat('b',64),'confirmed'=>true,
   'previewFingerprint'=>$resumePreview['previewFingerprint']
 ]);
 check($resumed['status']==='applied','Resume creates new dated service period');
 $idq->execute([$a,$changeService['id'],$changeStudent['id']]);
 $identity=$idq->fetchAll(PDO::FETCH_ASSOC);
 check(count($identity)===2&&$identity[1]['effective_from']==='2026-11-26'
   &&$identity[1]['effective_to']===null&&$identity[1]['service_state']==='active',
   'Resumed actual driver/vehicle identity has a new open, non-overlapping period');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,
   $changeBase+['type'=>'resume','from'=>'2027-01-05']),
   'FUTURE_SERVICE_CHANGE_REQUIRES_SCHEDULE');

 $members=D::serviceStudents($uid,$a,(int)$changeService['id']);
 check($members[0]['actual_service_status']==='active' &&
   $members[0]['actual_service_end']===null &&
   $members[0]['actual_service_start']==='2026-11-26',
   'Active resumed service does not display previous closed end date');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$resume),
   'SERVICE_ALREADY_ACTIVE');
 $scheduled=$changeBase+['type'=>'schedule_end','from'=>'2027-01-03'];
 $scheduledPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$scheduled);
 $pending=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$scheduled+[
   'requestKey'=>str_repeat('c',64),'confirmed'=>true,
   'previewFingerprint'=>$scheduledPreview['previewFingerprint']
 ]);
 check($pending['status']==='pending'&&D::serviceStudents($uid,$a,(int)$changeService['id'])[0]['actual_service_end']===null,
   'Future end remains pending without closing service prematurely');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,
   $changeBase+['type'=>'terminate','from'=>'2027-01-05']),
   'FUTURE_SERVICE_CHANGE_REQUIRES_SCHEDULE');
 check(count(\ServiceYar\Domain\SchoolServiceChangeCenter::history($uid,$a,(int)$changeService['id']))===3,
   'Tenant-scoped audit history includes suspension, resume and scheduled end');

 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,
   array_replace($suspend,['reason'=>'Conflicting duplicate key','requestKey'=>str_repeat('a',64),
    'confirmed'=>true,'previewFingerprint'=>$first['previewFingerprint']])),
   'SERVICE_CHANGE_IDEMPOTENCY_CONFLICT');
 $premature=\ServiceYar\Domain\SchoolServiceChangeCenter::processDue($uid,$a);
 check($premature['applied']===0&&$premature['checked']===0,
   'Future scheduled end must not close a current service');
 $detach=$changeBase+['type'=>'detach','from'=>'2026-11-28'];
 $detachPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$detach);
 $detached=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$detach+[
   'requestKey'=>hash('sha256','cancel-with-other-member-missing-basis'),'confirmed'=>true,
   'previewFingerprint'=>$detachPreview['previewFingerprint']
 ]);
 check($detached['status']==='applied','Dated detachment applies');
 $idq->execute([$a,$changeService['id'],$changeStudent['id']]);
 $identity=$idq->fetchAll(PDO::FETCH_ASSOC);
 check(count($identity)===2&&$identity[1]['effective_to']==='2026-11-28'
   &&$identity[1]['service_state']==='terminated',
   'Dated detachment closes existing identity instead of inventing one-day assignment');

 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=? AND student_id=?');
 $q->execute([$changeService['id'],$changeStudent['id']]);
 check((int)$q->fetchColumn()===0,'Detachment removes only the current membership');
 $q=$p->prepare('SELECT COUNT(*) FROM service_assignment_effective_dates
   WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NOT NULL');
 $q->execute([$a,$changeService['id'],$changeStudent['id']]);
 check((int)$q->fetchColumn()===2,'Former service history survives detachment');
 check(count(\ServiceYar\Domain\SchoolServiceChangeCenter::history($uid,$a,(int)$changeService['id']))===4,
   'Detachment is separately auditable');

 // A previously terminated row can be removed from the current roster using
 // the exact recorded last day, without ending or rewriting its closed period.
 $completedStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],
   'firstName'=>'عضویت','lastName'=>'پایان‌یافته','mobile'=>'09120000662','monthlyFee'=>'1000000']);
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")
   ->execute([$completedStudent['id'],$a]);
 $completedService=D::save($uid,$a,'services',['title'=>'پاک‌سازی عضویت پایان‌یافته',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>3,'status'=>'active']);
 O::assign($uid,$a,(int)$completedService['id'],(int)$completedStudent['id'],null,null,
   '2026-11-01','شروع مستند برای پاک‌سازی سابقه پایان‌یافته');
 $completedBase=['serviceId'=>(int)$completedService['id'],'studentId'=>(int)$completedStudent['id'],
   'cause'=>'parent_request','reason'=>'پاک‌سازی عضویت پس از پایان ثبت‌شده'];
 $terminate=$completedBase+['type'=>'terminate','from'=>'2026-11-28'];
 $terminatePreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$terminate);
 \ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$terminate+[
   'requestKey'=>hash('sha256','complete-then-cleanup-terminate'),'confirmed'=>true,
   'previewFingerprint'=>$terminatePreview['previewFingerprint']]);
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,
   $completedBase+['type'=>'detach','from'=>'2026-11-27']),
   'COMPLETED_SERVICE_END_DATE_MISMATCH');
 $cleanup=$completedBase+['type'=>'detach','from'=>'2026-11-28'];
 $cleanupPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$cleanup);
 check($cleanupPreview['impact']['completedMembershipCleanup']===true&&
   $cleanupPreview['impact']['preservedClosedServicePeriods']===true,
   'Completed membership cleanup preview preserves the closed period');
 \ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$cleanup+[
   'requestKey'=>hash('sha256','complete-then-cleanup-detach'),'confirmed'=>true,
   'previewFingerprint'=>$cleanupPreview['previewFingerprint']]);
 $q=$p->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
   WHERE agency_id=? AND service_id=? AND student_id=? ORDER BY id');
 $q->execute([$a,$completedService['id'],$completedStudent['id']]);$completedPeriods=$q->fetchAll(PDO::FETCH_ASSOC);
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=? AND student_id=?');
 $q->execute([$completedService['id'],$completedStudent['id']]);
 check(count($completedPeriods)===1&&$completedPeriods[0]['effective_from']==='2026-11-01'&&
   $completedPeriods[0]['effective_to']==='2026-11-28'&&(int)$q->fetchColumn()===0,
   'Completed cleanup removes current membership and leaves the original closed service period intact');

 // A financial correction is a signed, separately approved debt event.
 $accountBefore=\ServiceYar\Domain\StudentServiceBilling::account($uid,$a,(int)$changeStudent['id']);
 $proposalBody=[
   'changeEventId'=>$detached['id'],'kind'=>'student_credit',
   'amountIrr'=>-300000,'evidence'=>'توافق کتبی استرداد جزئی پایان خدمت'
 ];
 $proposal=\ServiceYar\Domain\SchoolServiceChangeCenter::proposeAdjustment($uid,$a,$proposalBody);
 check($proposal['status']==='pending','Parent correction awaits financial approval');
 $accountPending=\ServiceYar\Domain\StudentServiceBilling::account($uid,$a,(int)$changeStudent['id']);
 check(abs($accountBefore['totals']['net']-$accountPending['totals']['net'])<0.01,
   'Unapproved financial proposal cannot silently alter parent debt');
 $again=\ServiceYar\Domain\SchoolServiceChangeCenter::proposeAdjustment($uid,$a,$proposalBody);
 check($again['alreadyProposed']===true&&$again['id']===$proposal['id'],
   'A duplicate financial proposal cannot create a second credit');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::proposeAdjustment($uid,$a,
   array_replace($proposalBody,['amountIrr'=>-400000])),'SERVICE_FINANCE_PROPOSAL_CONFLICT');
 $review=\ServiceYar\Domain\SchoolServiceChangeCenter::decideAdjustment($uid,$a,$proposal['id'],'approved');
 check($review['accountEffect']===true,'Approved credit is a signed parent-balance amendment');
 $accountApproved=\ServiceYar\Domain\StudentServiceBilling::account($uid,$a,(int)$changeStudent['id']);
 check(abs($accountApproved['totals']['net']-($accountBefore['totals']['net']-300000))<0.01,
   'Approved credit reduces parent payable without modifying issued invoice');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::decideAdjustment($uid,$a,$proposal['id'],'approved'),
   'SERVICE_FINANCE_ALREADY_REVIEWED');
 $list=\ServiceYar\Domain\SchoolServiceChangeCenter::adjustmentHistory($uid,$a,(int)$changeStudent['id']);
 check(count($list)===1&&$list[0]['status']==='approved',
   'Audit history includes approved amendment and its effective event');
 $studentCount=$p->prepare('SELECT '.\ServiceYar\Domain\StudentBalance::invoicesSql().' AS charged FROM students WHERE agency_id=? AND id=?');
 $studentCount->execute([$a,$changeStudent['id']]);
 check((float)$studentCount->fetchColumn()===-300000.0,
   'Central student list includes approved signed adjustment once');


 // A selected student's temporary driver keeps the owner of the service
 // unchanged, records both vehicles, and returns to original automatically.
 $carPrimary=D::save($uid,$a,'vehicles',['plate'=>'QA-TP-'.$tag,'capacity'=>3,'tariffVehicleClass'=>1]);
 $carSpare=D::save($uid,$a,'vehicles',['plate'=>'QA-TS-'.$tag,'capacity'=>3,'tariffVehicleClass'=>1]);
 $driverPrimary=D::save($uid,$a,'drivers',['firstName'=>'راننده','lastName'=>'اصلی موقت',
   'vehicleId'=>$carPrimary['id'],'status'=>'active']);
 $driverSpare=D::save($uid,$a,'drivers',['firstName'=>'راننده','lastName'=>'جانشین موقت',
   'vehicleId'=>$carSpare['id'],'status'=>'active']);
 $tempMember=D::save($uid,$a,'students',['schoolId'=>$school['id'],
   'firstName'=>'موقت','lastName'=>'جایگزینی','mobile'=>'09120000662','monthlyFee'=>'1200000']);
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")
   ->execute([$tempMember['id'],$a]);
 $tempService=D::save($uid,$a,'services',['title'=>'سرویس جانشین موقت',
   'driverId'=>$driverPrimary['id'],'schoolId'=>$school['id'],
   'capacity'=>3,'feeSource'=>'agreed','status'=>'active']);
 O::assign($uid,$a,(int)$tempService['id'],(int)$tempMember['id'],null,null,
   '2026-11-01','شروع خدمت آزمایشی جانشین موقت');
 $tempBody=['type'=>'temporary_driver','serviceId'=>(int)$tempService['id'],
   'studentId'=>(int)$tempMember['id'],'from'=>'2026-11-10','to'=>'2026-11-14',
   'temporaryDriverId'=>(int)$driverSpare['id'],'temporaryMonthlyIrr'=>1200000,
   'cause'=>'vehicle_failure','reason'=>'خودروی اصلی خراب شد و صورتجلسه معرفی جانشین ثبت شد'];
 $tempPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$tempBody);
 $tempApplied=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$tempBody+[
   'requestKey'=>str_repeat('f',64),'confirmed'=>true,
   'previewFingerprint'=>$tempPreview['previewFingerprint']
 ]);
 check($tempApplied['status']==='applied','Temporary substitute event is applied after consent');
 $ownerCheck=$p->prepare('SELECT driver_id FROM services WHERE id=? AND agency_id=?');
 $ownerCheck->execute([$tempService['id'],$a]);
 check((int)$ownerCheck->fetchColumn()===(int)$driverPrimary['id'],
   'Temporary substitute does not overwrite shared service driver');
 $sub=\ServiceYar\Domain\ServiceTemporaryDrivers::load($p,$a,'2026-11-01','2026-11-30');
 $subkey=$tempService['id'].':'.$tempMember['id'];
 check(count($sub[$subkey]??[])===1&&
   (int)$sub[$subkey][0]['temporary_driver_id']===(int)$driverSpare['id'],
   'Temporary driver only affects its selected student');
 $idq=$p->prepare('SELECT driver_id,effective_from,effective_to FROM school_service_identity_periods
   WHERE agency_id=? AND service_id=? AND student_id=? ORDER BY effective_from');
 $idq->execute([$a,$tempService['id'],$tempMember['id']]);$identities=$idq->fetchAll(PDO::FETCH_ASSOC);
 check(count($identities)===3&&
   $identities[0]['effective_to']==='2026-11-09'&&
   $identities[1]['effective_from']==='2026-11-10'&&
   $identities[1]['effective_to']==='2026-11-14'&&
   (int)$identities[1]['driver_id']===(int)$driverSpare['id']&&
   $identities[2]['effective_from']==='2026-11-15'&&
   $identities[2]['effective_to']===null,
   'Original, substitute and returning driver identity periods are preserved');
 $periods=\ServiceYar\Domain\ServiceTemporaryDrivers::activePeriods($p,$a,'2026-11-01','2026-11-30');
 $segments=\ServiceYar\Domain\ServiceTemporaryDrivers::segments('2026-11-01','2026-11-30',
   $periods[$subkey],$sub[$subkey],(int)$driverPrimary['id'],1000000);
 $amounts=\ServiceYar\Domain\PayrollHistoricalAssignments::amounts($segments,30,[]);
 check($amounts[(int)$driverPrimary['id']]['days']===25&&
   $amounts[(int)$driverPrimary['id']]['amount']===833333&&
   $amounts[(int)$driverSpare['id']]['days']===5&&
   $amounts[(int)$driverSpare['id']]['amount']===200000,
   'Original driver is not paid twice for the temporary days');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,
   array_replace($tempBody,['from'=>'2026-11-12','to'=>'2026-11-13'])),
   'TEMPORARY_DRIVER_PERIOD_OVERLAP');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,
   ['type'=>'suspend','serviceId'=>(int)$tempService['id'],
    'studentId'=>(int)$tempMember['id'],'from'=>'2026-11-12',
    'cause'=>'vehicle_failure','reason'=>'درخواست خاتمه پیش از پایان جانشینی ثبت‌شده']),
   'TEMPORARY_DRIVER_END_CONFLICT');




 // Company-level school calendar treatment is auditable and never invents
 // parent credits without an issued contract that matches the current rate.
 $policy=\ServiceYar\Domain\SchoolServiceCalendarPolicy::save($uid,$a,[
    'eventType'=>'school_closure','cause'=>'official_school_closure',
    'direction'=>'both','parentCreditBps'=>2500,'driverReductionBps'=>0,
    'reason'=>'صورتجلسه سیاست تعطیلی رسمی مدارس شرکت'
 ]);
 check($policy['configured']&&$policy['parentCreditBps']===2500,
    'Administrator can configure signed no-service financial policy');
 $readPolicy=\ServiceYar\Domain\SchoolServiceCalendarPolicy::read($uid,$a,[
    'eventType'=>'school_closure','cause'=>'official_school_closure','direction'=>'both'
 ]);
 check($readPolicy['policyId']===$policy['policyId'],
    'Scoped policy read returns same signed revision');
 $policyEvent=['type'=>'school_closure','serviceId'=>(int)$tempService['id'],
    'studentId'=>(int)$tempMember['id'],'from'=>'2026-11-16','to'=>'2026-11-17',
    'cause'=>'official_school_closure','reason'=>'تعطیلی رسمی مستند آموزش و پرورش'];
 $policyPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$policyEvent);
 check($policyPreview['impact']['calendarImpact']['status']==='contract_not_reconciled',
    'Unsigned or missing contract blocks automatic parent credit proposal');
 $policyApplied=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$policyEvent+[
    'requestKey'=>str_repeat('1',64),'confirmed'=>true,
    'previewFingerprint'=>$policyPreview['previewFingerprint']
 ]);
 $q=$p->prepare('SELECT COUNT(*) FROM school_service_change_adjustments WHERE agency_id=? AND change_event_id=?');
 $q->execute([$a,$policyApplied['id']]);
 check((int)$q->fetchColumn()===0,'No amendment is posted without original contract evidence');

 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,
    array_replace($policyEvent,['type'=>'absence','cause'=>'student_absence','from'=>'2026-11-17','to'=>'2026-11-18'])),
    'SERVICE_CALENDAR_EVENT_OVERLAP');
 $closeTemp=['type'=>'detach','serviceId'=>(int)$tempService['id'],
    'studentId'=>(int)$tempMember['id'],'from'=>'2026-11-22',
    'cause'=>'parent_request','reason'=>'حذف تخصیص پس از ثبت روزهای خدمت'];
 $closePreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$closeTemp);
 \ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$closeTemp+[
    'requestKey'=>str_repeat('2',64),'confirmed'=>true,
    'previewFingerprint'=>$closePreview['previewFingerprint']
 ]);
 $retro=['type'=>'absence','serviceId'=>(int)$tempService['id'],
    'studentId'=>(int)$tempMember['id'],'from'=>'2026-11-18','to'=>'2026-11-19',
    'cause'=>'student_absence','reason'=>'غیبت ثبت‌شده پس از خاتمه سرویس'];
 $retroPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$retro);
 check($retroPreview['impact']['calendarImpact']['status']==='no_financial_change',
    'Historical absence without a configured policy is audit-only');
 $retroApplied=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$retro+[
    'requestKey'=>str_repeat('3',64),'confirmed'=>true,
    'previewFingerprint'=>$retroPreview['previewFingerprint']
 ]);
 check($retroApplied['status']==='applied',
    'A closed historical student service period still accepts documented absence');


 // Membership-only transfer must remain independent of missing payroll bases
 // elsewhere in the destination service and must not rewrite fiscal documents.
 $basisSource=D::save($uid,$a,'services',['title'=>'مبدأ انتقال با مبنای ناقص',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>4,'status'=>'active']);
 $basisTarget=D::save($uid,$a,'services',['title'=>'مقصد انتقال با مبنای ناقص',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>4,'status'=>'active']);
 $basisTransferStudents=[];
 for($n=1;$n<=2;$n++){
   $student=D::save($uid,$a,'students',['schoolId'=>$school['id'],
     'firstName'=>'انتقال مالی','lastName'=>'آزمایشی '.$n,
     'mobile'=>'0912000069'.$n,'monthlyFee'=>'1000000']);
   $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")
     ->execute([$student['id'],$a]);
   $basisTransferStudents[]=(int)$student['id'];
   O::assign($uid,$a,(int)$basisSource['id'],(int)$student['id'],null,null,
     '2026-11-01','شروع مستند انتقال با مبنای مالی');
 }
 $basisBlocker=D::save($uid,$a,'students',['schoolId'=>$school['id'],
   'firstName'=>'مبنای','lastName'=>'ناقص مقصد','mobile'=>'09120000693','monthlyFee'=>'1000000']);
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")
   ->execute([$basisBlocker['id'],$a]);
 O::assign($uid,$a,(int)$basisTarget['id'],(int)$basisBlocker['id'],null,null,
   '2026-11-01','عضویت موجود برای آزمون مبنای حقوق');
 $allBasisStudents=[...$basisTransferStudents,(int)$basisBlocker['id']];
 $marks=implode(',',array_fill(0,count($allBasisStudents),'?'));
 $p->prepare("UPDATE students SET driver_base_monthly=NULL WHERE agency_id=? AND id IN ($marks)")
   ->execute([$a,...$allBasisStudents]);
 $invoiceSnapshot=$p->prepare("SELECT m.student_id,m.invoice_id,i.amount
   FROM student_service_debt_invoices m JOIN invoices i ON i.id=m.invoice_id
   WHERE m.agency_id=? AND m.student_id IN ($marks) ORDER BY m.student_id,m.invoice_id");
 $invoiceSnapshot->execute([$a,...$allBasisStudents]);$invoicesBeforeTransfer=$invoiceSnapshot->fetchAll(PDO::FETCH_ASSOC);
 $failedPayroll=static function()use($p,$a,$basisTarget){
   try{\ServiceYar\Domain\ServiceFinancialBasis::payableOfService($p,$a,(int)$basisTarget['id']);}
   catch(\ServiceYar\Auth\AuthException $e){return $e->codeName==='DRIVER_BASE_MONTHLY_REQUIRED';}
   return false;
 };
 check($failedPayroll(),'Existing payroll calculation still fails closed on a missing driver basis');
 $basisBatchPreview=\ServiceYar\Domain\SchoolServiceBatchTransfer::preview($uid,$a,[
   'serviceId'=>(int)$basisSource['id'],'targetServiceId'=>(int)$basisTarget['id'],
   'studentIds'=>$basisTransferStudents,'lastServiceDate'=>'2026-11-22',
   'reason'=>'پیش‌نمایش انتقال گروهی با مبنای مالی ناقص'
 ]);
 check($basisBatchPreview['totalMonthlyDriverBasisIrr']===null,
   'Batch preview displays an unknown driver basis as missing instead of a zero total');
 foreach($basisTransferStudents as $index=>$studentId){
   $transfer=['type'=>'transfer','serviceId'=>(int)$basisSource['id'],
     'targetServiceId'=>(int)$basisTarget['id'],'studentId'=>$studentId,
     'from'=>'2026-11-22','targetStart'=>'2026-11-23','cause'=>'driver_resignation',
     'reason'=>'تغییر سرویس با تاریخ شروع روشن و حفظ سوابق مالی'];
   $preview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$transfer);
   check($preview['operation']['targetStart']==='2026-11-23'&&
     $preview['impact']['driverMonthlyBasisIrr']===null,
     'Transfer preview keeps an unknown driver basis explicit and records the destination first day');
   $applied=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$transfer+[
     'requestKey'=>str_repeat((string)($index+4),64),'confirmed'=>true,
     'previewFingerprint'=>$preview['previewFingerprint']
   ]);
   check($applied['status']==='applied'&&
     in_array((int)$basisTarget['id'],$applied['serviceSummary']['needsBasisReview'],true),
     'Each transfer succeeds without guessing missing bases and reports the stale target summary');
   $q=$p->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
     WHERE agency_id=? AND service_id=? AND student_id=?');
   $q->execute([$a,$basisSource['id'],$studentId]);$sourceDates=$q->fetch(PDO::FETCH_ASSOC);
   check($sourceDates['effective_to']==='2026-11-22',
     'Transfer ends the source assignment on the day before destination service begins');
   $q->execute([$a,$basisTarget['id'],$studentId]);$targetDates=$q->fetch(PDO::FETCH_ASSOC);
   check($targetDates['effective_from']==='2026-11-23'&&$targetDates['effective_to']===null,
     'Transfer starts destination service on the exact selected first service day');
 }
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=?');
 $q->execute([$basisSource['id']]);$sourceCount=(int)$q->fetchColumn();
 $q->execute([$basisTarget['id']]);$targetCount=(int)$q->fetchColumn();
 check($sourceCount===0&&$targetCount===3,
   'Two students can transfer even when the target already contains an invalid-basis student');
 $invoiceSnapshot->execute([$a,...$allBasisStudents]);
 check($invoiceSnapshot->fetchAll(PDO::FETCH_ASSOC)===$invoicesBeforeTransfer,
   'Membership-only transfers leave student invoice records and amounts unchanged');
 check($failedPayroll(),'Transfers do not silently repair payroll bases or weaken the payroll fail-closed rule');
 rejected(fn()=>O::payroll($uid,$a,['from'=>'2026-11-01','to'=>'2026-11-30',
   'calculationMode'=>'assignment_estimate']),'DRIVER_BASE_MONTHLY_REQUIRED');

 // A valid dated cancellation must commit when another current member has an
 // incomplete payroll basis. The basis remains fail-closed and is reported for
 // separate review; the service snapshot and posted financial documents stay intact.
 $cancelService=D::save($uid,$a,'services',['title'=>'خاتمه با مبنای ناقص عضو دیگر',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>3,'status'=>'active']);
 $cancelStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],
   'firstName'=>'دانش‌آموز','lastName'=>'خاتمه معتبر','mobile'=>'09120000694','monthlyFee'=>'1000000']);
 $cancelBlocker=D::save($uid,$a,'students',['schoolId'=>$school['id'],
   'firstName'=>'دانش‌آموز','lastName'=>'مبنای ناقص جاری','mobile'=>'09120000695','monthlyFee'=>'1000000']);
 foreach([$cancelStudent,$cancelBlocker] as $member){
   $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")
     ->execute([$member['id'],$a]);
   O::assign($uid,$a,(int)$cancelService['id'],(int)$member['id'],null,null,
     '2026-11-01','شروع مستند آزمون خاتمه روزشمار');
 }
 $cancelServiceMonthly=$p->prepare('SELECT monthly_fee FROM services WHERE id=? AND agency_id=?');
 $cancelServiceMonthly->execute([$cancelService['id'],$a]);
 $monthlyBeforeCancel=$cancelServiceMonthly->fetchColumn();
 $p->prepare('UPDATE students SET driver_base_monthly=NULL WHERE id=? AND agency_id=?')
   ->execute([$cancelBlocker['id'],$a]);
 $cancelInput=['type'=>'detach','serviceId'=>(int)$cancelService['id'],
   'studentId'=>(int)$cancelStudent['id'],'from'=>'2026-11-24','cause'=>'parent_request',
   'reason'=>'لغو مستند خدمت دانش‌آموز از تاریخ اعلام‌شده'];
 $cancelPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$cancelInput);
 $cancelApplied=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$cancelInput+[
   'requestKey'=>str_repeat('d',64),'confirmed'=>true,
   'previewFingerprint'=>$cancelPreview['previewFingerprint']
 ]);
 check($cancelApplied['status']==='applied'&&$cancelApplied['financialReviewRequired']===true&&
   ($cancelApplied['financialReview'][0]['code']??'')==='DRIVER_BASE_MONTHLY_REQUIRED',
   'Dated cancellation commits while reporting an incomplete current payroll basis');
 $q=$p->prepare('SELECT effective_to FROM service_assignment_effective_dates
   WHERE agency_id=? AND service_id=? AND student_id=? AND effective_to IS NOT NULL');
 $q->execute([$a,$cancelService['id'],$cancelStudent['id']]);
 check($q->fetchColumn()==='2026-11-24','Cancellation retains its inclusive actual service end date');
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=? AND student_id=?');
 $q->execute([$cancelService['id'],$cancelStudent['id']]);
 check((int)$q->fetchColumn()===0,'Cancelled student leaves current service membership');
 $cancelServiceMonthly->execute([$cancelService['id'],$a]);
 check($cancelServiceMonthly->fetchColumn()===$monthlyBeforeCancel,
   'Invalid remaining service snapshot is not replaced with a guessed payroll amount');
 $q=$p->prepare('SELECT impact_json FROM school_service_change_events WHERE agency_id=? AND id=?');
 $q->execute([$a,$cancelApplied['id']]);
 $cancelImpact=json_decode((string)$q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
 check(($cancelImpact['financialReviewRequired']??false)===true,
   'Deferred payroll review is persisted with the service change audit event');


 // Atomic split/merge: two student service memberships move together with
 // original fiscal documents intact. Insufficient capacity rolls back ALL.
 $batchStudents=[];
 for($n=1;$n<=2;$n++){
   $student=D::save($uid,$a,'students',[
     'schoolId'=>$school['id'],'firstName'=>'انتقال','lastName'=>'گروهی '.$n,
     'mobile'=>'0912000067'.$n,'monthlyFee'=>'1000000'
   ]);
   $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")
     ->execute([$student['id'],$a]);
   $batchStudents[]=(int)$student['id'];
 }
 $batchSource=D::save($uid,$a,'services',['title'=>'مبدأ انتقال گروهی',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>3,'status'=>'active']);
 $batchSmall=D::save($uid,$a,'services',['title'=>'مقصد کم‌ظرفیت',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>1,'status'=>'active']);
 $batchTarget=D::save($uid,$a,'services',['title'=>'مقصد انتقال گروهی',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>3,'status'=>'active']);
 foreach($batchStudents as $studentId)
   O::assign($uid,$a,(int)$batchSource['id'],$studentId,null,null,
     '2026-11-01','شروع مستند انتقال گروهی');
 $batchInput=['serviceId'=>(int)$batchSource['id'],
   'targetServiceId'=>(int)$batchSmall['id'],'studentIds'=>$batchStudents,
   'lastServiceDate'=>'2026-11-22','reason'=>'صورتجلسه انتقال گروهی سرویس مدارس'];
 $badPreview=\ServiceYar\Domain\SchoolServiceBatchTransfer::preview($uid,$a,$batchInput);
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceBatchTransfer::apply($uid,$a,
   $batchInput+['requestKey'=>str_repeat('e',64),'members'=>$badPreview['members'],'confirmed'=>true]),
   'CAPACITY_EXCEEDED');
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=?');
 $q->execute([$batchSource['id']]);
 check((int)$q->fetchColumn()===2,'Failed batch is completely rolled back, not partially transferred');
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=?');
 $q->execute([$batchSmall['id']]);
 check((int)$q->fetchColumn()===0,'Failed batch does not assign even the first student');
 $goodInput=array_replace($batchInput,['targetServiceId'=>(int)$batchTarget['id']]);
 $goodPreview=\ServiceYar\Domain\SchoolServiceBatchTransfer::preview($uid,$a,$goodInput);
 check($goodPreview['memberCount']===2&&count($goodPreview['members'])===2,
   'Every selected student gets an individual fresh impact preview');
 $result=\ServiceYar\Domain\SchoolServiceBatchTransfer::apply($uid,$a,
   $goodInput+['requestKey'=>str_repeat('f',64),'members'=>$goodPreview['members'],'confirmed'=>true]);
 check($result['moved']===2&&!$result['alreadyApplied'],'Two students transfer transactionally');
 $again=\ServiceYar\Domain\SchoolServiceBatchTransfer::apply($uid,$a,
   $goodInput+['requestKey'=>str_repeat('f',64),'members'=>$goodPreview['members'],'confirmed'=>true]);
 check($again['alreadyApplied']&&$again['moved']===2,'Batch replay is idempotent after previous membership removal');
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=?');
 $q->execute([$batchSource['id']]);
 check((int)$q->fetchColumn()===0,'Batch source no longer has current transferred members');
 $q->execute([$batchTarget['id']]);
 check((int)$q->fetchColumn()===2,'Batch destination has exactly the selected members');
 $historical=$p->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
   WHERE agency_id=? AND service_id=? AND student_id=? ORDER BY effective_from');
 foreach($batchStudents as $studentId){
   $historical->execute([$a,$batchSource['id'],$studentId]);
   $old=$historical->fetch(PDO::FETCH_ASSOC);
   check($old['effective_from']==='2026-11-01'&&$old['effective_to']==='2026-11-22',
      'Original student service period remains intact after batch transfer');
   $historical->execute([$a,$batchTarget['id'],$studentId]);
   $new=$historical->fetch(PDO::FETCH_ASSOC);
   check($new['effective_from']==='2026-11-23'&&$new['effective_to']===null,
      'Destination has explicit first actual service day without overlap');

   rejected(fn()=>\ServiceYar\Domain\PayrollAssignmentDates::record($p,$uid,$a,
      (int)$batchTarget['id'],$studentId,'2026-11-20',
      'تلاش برای ثبت تاریخ هم‌پوشان با سرویس قبلی'),
      'CROSS_SERVICE_HISTORICAL_OVERLAP');

 }

 // Regression: accidental legacy removal and restoration preserve one period.
 $restoreStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],
   'firstName'=>'بازیابی','lastName'=>'آزمایشی','mobile'=>'09120000688','monthlyFee'=>'1000000']);
 $restoreId=(int)$restoreStudent['id'];
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")->execute([$restoreId,$a]);
 $restoreService=D::save($uid,$a,'services',['title'=>'سرویس بازیابی آزمایشی',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>2,'status'=>'active']);
 $restoreSid=(int)$restoreService['id'];
 O::assign($uid,$a,$restoreSid,$restoreId,null,null,'2026-09-23','شروع واقعی خدمت آزمایشی');
 D::removeStudent($uid,$a,$restoreSid,$restoreId);
 $periodQuery=$p->prepare('SELECT id,effective_from,effective_to FROM service_assignment_effective_dates WHERE agency_id=? AND service_id=? AND student_id=?');
 $periodQuery->execute([$a,$restoreSid,$restoreId]);$closed=$periodQuery->fetch(PDO::FETCH_ASSOC);
 check($closed && $closed['effective_to']!==null,'Legacy removal closes the historical period');
 rejected(fn()=>O::assign($uid,$a,$restoreSid,$restoreId,null,null,'2026-09-23','شروع واقعی خدمت آزمایشی'),'OVERLAPPING_SERVICE_ASSIGNMENT_DATES');
 rejected(fn()=>O::assign($uid,$a,$restoreSid,$restoreId,null,null,'2026-09-23','بازیابی حذف اشتباهی آزمایشی',(int)$closed['id'],'2026-09-24'),'STALE_RESTORE_PERIOD');
 O::assign($uid,$a,$restoreSid,$restoreId,null,null,'2026-09-23','بازیابی حذف اشتباهی آزمایشی',(int)$closed['id'],$closed['effective_to']);
 $periodQuery->execute([$a,$restoreSid,$restoreId]);$restored=$periodQuery->fetchAll(PDO::FETCH_ASSOC);
 check(count($restored)===1&&(int)$restored[0]['id']===(int)$closed['id']&&$restored[0]['effective_to']===null&&$restored[0]['effective_from']==='2026-09-23','Restoration reopens the original period exactly once');
 check(count(D::serviceStudents($uid,$a,$restoreSid))===1,'Restoration recreates current membership');
 check(D::get($uid,$a,'students',$restoreId)['service_status']==='assigned','Restoration updates student status');
 rejected(fn()=>O::assign($uid,$a,$restoreSid,$restoreId,null,null,'2026-09-23','بازیابی حذف اشتباهی آزمایشی',(int)$closed['id'],$closed['effective_to']),'RESTORE_ASSIGNMENT_NOT_ELIGIBLE');
 \ServiceYar\Domain\OperationsService::transaction(fn(PDO $pdo)=>\ServiceYar\Domain\PayrollAssignmentDates::endAt(
   $pdo,$uid,$a,$restoreSid,$restoreId,'2026-09-24','پایان دوره آزمایشی'));
 rejected(fn()=>O::assign($uid,$a,$restoreSid,$restoreId,null,null,'2026-09-24','تخصیص هم‌پوشان با پایان قبلی'),
   'SERVICE_ACTUALLY_ENDED');
 O::assign($uid,$a,$restoreSid,$restoreId,null,null,'2026-09-25','شروع مجدد پس از پایان دوره قبلی');
 $periodQuery->execute([$a,$restoreSid,$restoreId]);$resumed=$periodQuery->fetchAll(PDO::FETCH_ASSOC);
 check(count($resumed)===2&&$resumed[0]['effective_to']==='2026-09-24'&&
   $resumed[1]['effective_from']==='2026-09-25'&&$resumed[1]['effective_to']===null,
   'Ended service can resume after the inclusive end day, while same-day overlap remains blocked');

 // Changing school in mid-year is not a silent contract cancellation:
 // old and new service histories, school ownership and posted financial
 // documents remain distinct and traceable.
 $newSchool=D::save($uid,$a,'schools',['name'=>'مدرسه مقصد انتقال تاریخ‌دار','schoolType'=>'متوسطه']);
 $schoolStudent=D::save($uid,$a,'students',['schoolId'=>$school['id'],
   'firstName'=>'انتقال','lastName'=>'مدرسه','mobile'=>'09120000691','monthlyFee'=>'1000000']);
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")
   ->execute([$schoolStudent['id'],$a]);
 $schoolSource=D::save($uid,$a,'services',['title'=>'سرویس مدرسه قبل',
   'schoolId'=>$school['id'],'driverId'=>$driver['id'],'capacity'=>3,'status'=>'active']);
 $schoolTarget=D::save($uid,$a,'services',['title'=>'سرویس مدرسه بعد',
   'schoolId'=>$newSchool['id'],'driverId'=>$driver['id'],'capacity'=>3,'status'=>'active']);
 O::assign($uid,$a,(int)$schoolSource['id'],(int)$schoolStudent['id'],null,null,
   '2026-11-01','خدمت مستند دانش‌آموز در مدرسه قبلی');
 $changeSchool=[
   'type'=>'school_transfer','serviceId'=>(int)$schoolSource['id'],
   'studentId'=>(int)$schoolStudent['id'],'targetServiceId'=>(int)$schoolTarget['id'],
   'newSchoolId'=>(int)$newSchool['id'],'from'=>'2026-11-18',
   'cause'=>'parent_request','reason'=>'تغییر مدرسه با نامه رسمی و تاریخ مؤثر'
 ];
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,
   array_replace($changeSchool,['newSchoolId'=>(int)$otherSchool['id']])),
   'SCHOOL_MISMATCH');
 $schoolPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$a,$changeSchool);
 check($schoolPreview['impact']['invoiceChanged']===false&&
   $schoolPreview['impact']['requiresFinancialReconciliation']===true,
   'School change never rewrites contract or invoice before financial approval');
 $schoolApplied=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$changeSchool+[
   'requestKey'=>str_repeat('9',64),'confirmed'=>true,
   'previewFingerprint'=>$schoolPreview['previewFingerprint']
 ]);
 check($schoolApplied['status']==='applied','School transfer is applied transactionally');
 $observed=$schoolApplied['impact'];
 check($observed['observedSourceBasis']['schoolId']===(int)$school['id']&&
   $observed['observedTargetBasis']['schoolId']===(int)$newSchool['id']&&
   $observed['observedSourceBasis']['serviceId']===(int)$schoolSource['id']&&
   $observed['observedTargetBasis']['serviceId']===(int)$schoolTarget['id']&&
   $observed['observedSourceBasis']['assignmentEnds']==='2026-11-18'&&
   $observed['observedTargetBasis']['assignmentStarts']==='2026-11-19',
   'Transfer records both observed financial identities and exact assignment boundaries');
 $q=$p->prepare('SELECT impact_json FROM school_service_change_events WHERE agency_id=? AND id=?');
 $q->execute([$a,$schoolApplied['id']]);$storedImpact=json_decode($q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
 check($storedImpact['observedSourceBasis']['evidenceKind']==='observed_cache_not_dated_rate'&&
   $storedImpact['observedTargetBasis']['parentMonthlyIrr']===1000000&&
   $storedImpact['observedSourceBasis']===$observed['observedSourceBasis']&&
   $storedImpact['observedTargetBasis']===$observed['observedTargetBasis'],
   'Observed financial evidence persists atomically and cannot be confused with dated rate proof');
 $q=$p->prepare('SELECT school_id FROM students WHERE agency_id=? AND id=?');
 $q->execute([$a,$schoolStudent['id']]);
 check((int)$q->fetchColumn()===(int)$newSchool['id'],
   'Student current school switches after effective service transfer');
 $q=$p->prepare('SELECT old_school_id,new_school_id,last_old_service_date,first_new_service_date
  FROM school_service_school_transfers WHERE agency_id=? AND student_id=?');
 $q->execute([$a,$schoolStudent['id']]);$schoolAudit=$q->fetch(PDO::FETCH_ASSOC);
 check((int)$schoolAudit['old_school_id']===(int)$school['id']&&
   (int)$schoolAudit['new_school_id']===(int)$newSchool['id']&&
   $schoolAudit['last_old_service_date']==='2026-11-18'&&
   $schoolAudit['first_new_service_date']==='2026-11-19',
   'Old/new school and exact last/first service dates stay auditable');
 $q=$p->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
    WHERE agency_id=? AND service_id=? AND student_id=?');
 $q->execute([$a,$schoolSource['id'],$schoolStudent['id']]);$oldSchoolDates=$q->fetch(PDO::FETCH_ASSOC);
 check($oldSchoolDates['effective_from']==='2026-11-01'&&
   $oldSchoolDates['effective_to']==='2026-11-18','Former school service periods remain immutable');
 $q->execute([$a,$schoolTarget['id'],$schoolStudent['id']]);$newSchoolDates=$q->fetch(PDO::FETCH_ASSOC);
 check($newSchoolDates['effective_from']==='2026-11-19'&&
   $newSchoolDates['effective_to']===null,'New school starts without any double-paid day');
 $schoolRepeat=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$a,$changeSchool+[
   'requestKey'=>str_repeat('9',64),'confirmed'=>true,
   'previewFingerprint'=>$schoolPreview['previewFingerprint']
 ]);
 check($schoolRepeat['alreadyApplied']===true&&
   $schoolRepeat['id']===$schoolApplied['id'],'School transfer is idempotent on replay');

 // Historical school projection is an independent query: unrelated legacy
 // tariff/payroll defects in this shared fixture must not block checking
 // historical school identity after a transfer.
 $schoolReport=$p->prepare('SELECT sv.id AS service_id,
     COALESCE(historic_sc.name,sc.name) AS school_name
     FROM services sv
     JOIN students st ON st.id=? AND st.agency_id=sv.agency_id
     LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
     LEFT JOIN schools historic_sc ON historic_sc.id=(
       SELECT tr.old_school_id FROM school_service_school_transfers tr
       WHERE tr.agency_id=sv.agency_id AND tr.student_id=st.id
         AND tr.source_service_id=sv.id
       ORDER BY tr.first_new_service_date ASC,tr.id ASC LIMIT 1
     ) AND historic_sc.agency_id=sv.agency_id
     WHERE sv.agency_id=? AND sv.id IN (?,?) ORDER BY sv.id');
 $schoolReport->execute([$schoolStudent['id'],$a,$schoolSource['id'],$schoolTarget['id']]);
 $byService=[];
 foreach($schoolReport->fetchAll(PDO::FETCH_ASSOC) as $row)
   $byService[(int)$row['service_id']]=$row;
 check(count($byService)===2,
   'Historical source and new destination service are both eligible for school attribution');
 check(($byService[(int)$schoolSource['id']]['school_name']??null)==='مدرسه الف',
   'Former school attribution remains historically correct');
 check(($byService[(int)$schoolTarget['id']]['school_name']??null)==='مدرسه مقصد انتقال تاریخ‌دار',
   'New school attribution uses the destination student school');




 // Approving a driver-change request for selected students must leave other
 // students and the original source driver untouched, with no phantom payroll
 // change for the remaining members.
 $partialStudents=[];
 for($n=1;$n<=2;$n++){
   $st=D::save($uid,$a,'students',['schoolId'=>$school['id'],
     'firstName'=>'گزینشی','lastName'=>'راننده '.$n,
     'mobile'=>'0912000068'.$n,'monthlyFee'=>'1000000']);
   $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed'
       WHERE agency_id=? AND id=?")->execute([$a,$st['id']]);
   $partialStudents[]=(int)$st['id'];
 }
 $partialSource=D::save($uid,$a,'services',['title'=>'سرویس مبدأ تغییر بخشی',
   'schoolId'=>$school['id'],'driverId'=>$driverPrimary['id'],
   'capacity'=>3,'feeSource'=>'agreed','status'=>'active']);
 $partialTarget=D::save($uid,$a,'services',['title'=>'سرویس مقصد تغییر بخشی',
   'schoolId'=>$school['id'],'driverId'=>$driverSpare['id'],
   'capacity'=>3,'feeSource'=>'agreed','status'=>'active']);
 foreach($partialStudents as $stId)
   O::assign($uid,$a,(int)$partialSource['id'],$stId,null,null,
     '2026-11-01','شروع مستند رانندگان مبدأ');
 $request=D::save($uid,$a,'driver-changes',[
    'serviceId'=>$partialSource['id'],'newDriverId'=>$driverSpare['id']]);
 rejected(fn()=>O::changeDriver($uid,$a,(int)$request['id'],'approved',
    '2026-11-14','درخواست تغییر راننده اعضای منتخب','2026-11-10',
    $partialStudents,(int)$partialTarget['id']),'PARTIAL_DRIVER_ALL_MEMBERS');
 $selected=O::changeDriver($uid,$a,(int)$request['id'],'approved',
   '2026-11-14','نامه جابه‌جایی راننده برای دانش‌آموز منتخب','2026-11-10',
   [$partialStudents[0]],(int)$partialTarget['id']);
 check($selected['partialTransfer']===true&&$selected['selectedStudentCount']===1,
   'Driver change approves a strict subset and records real first/last dates');
 $q=$p->prepare('SELECT driver_id FROM services WHERE id=? AND agency_id=?');
 $q->execute([$partialSource['id'],$a]);
 check((int)$q->fetchColumn()===(int)$driverPrimary['id'],
   'Source service keeps original driver for nonselected members');
 $q->execute([$partialTarget['id'],$a]);
 check((int)$q->fetchColumn()===(int)$driverSpare['id'],
   'Selected member is moved into existing replacement-driver service');
 $q=$p->prepare('SELECT student_id FROM service_students WHERE service_id=?');
 $q->execute([$partialSource['id']]);
 check(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))===[$partialStudents[1]],
   'Unselected student remains assigned to source service');
 $q->execute([$partialTarget['id']]);
 check(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))===[$partialStudents[0]],
   'Selected student is exclusively assigned to replacement service');
 $q=$p->prepare('SELECT partial_transfer,target_service_id,status FROM driver_changes WHERE id=? AND agency_id=?');
 $q->execute([$request['id'],$a]);$partialChange=$q->fetch(PDO::FETCH_ASSOC);
 check((int)$partialChange['partial_transfer']===1&&
   (int)$partialChange['target_service_id']===(int)$partialTarget['id']&&
   $partialChange['status']==='approved','Change request distinguishes partial from service-wide driver change');
 $q=$p->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
   WHERE agency_id=? AND service_id=? AND student_id=?');
 $q->execute([$a,$partialSource['id'],$partialStudents[0]]);$old=$q->fetch(PDO::FETCH_ASSOC);
 check($old['effective_from']==='2026-11-01'&&$old['effective_to']==='2026-11-10',
   'Partial old driver paid only up to actual last day');
 $q->execute([$a,$partialTarget['id'],$partialStudents[0]]);$new=$q->fetch(PDO::FETCH_ASSOC);
 check($new['effective_from']==='2026-11-14'&&$new['effective_to']===null,
   'Partial replacement starts after explicit three-day gap without overlap');
 $whole=\ServiceYar\Domain\PayrollHistoricalAssignments::history($p,$a,
     (int)$partialSource['id'],(int)$driverPrimary['id'],'2026-11-01');
 check($whole['changes']===[],'Subset handover cannot be mistaken for an entire service driver change');
 $q=$p->prepare('SELECT service_change_event_id FROM driver_change_student_transfers
   WHERE agency_id=? AND driver_change_id=? AND student_id=?');
 $q->execute([$a,$request['id'],$partialStudents[0]]);
 check((int)$q->fetchColumn()>0,'Individual student transfer has an auditable central change event');

 // Independent actual-start review must not mutate current or historical assignments.
 $reviewClass=\ServiceYar\Domain\ActualServiceStartReview::class;
 $reviewStudent=$partialStudents[0];
 $reviewContext=$reviewClass::context($uid,$a,$reviewStudent);
 check(count($reviewContext['periods'])===2,'Actual-start review includes detached historical and current assignments');
 $reviewPeriods=array_column($reviewContext['periods'],null,'service_id');
 $reviewOld=$reviewPeriods[(int)$partialSource['id']];
 $reviewNew=$reviewPeriods[(int)$partialTarget['id']];
 $reviewInput=['periodId'=>(int)$reviewNew['id'],'actualServiceStart'=>'2026-11-10',
   'startReason'=>'آزمون تداخل انتقال','months'=>[\ServiceYar\Domain\ContractBilling::accountingMonth('2026-11-10')]];
 $review=$reviewClass::preview($uid,$a,(int)$partialTarget['id'],$reviewStudent,$reviewInput);
 check(count($review['conflicts'])===1&&$review['conflicts'][0]['intersection']['days']===1,
   'Actual-start review identifies inclusive overlap with detached source');
 check($review['canApply']===false&&$review['financialImpactVerified']===false,
   'Unverified historical review cannot authorize a financial write');
 $reviewInput['periodId']=(int)$reviewOld['id'];$reviewInput['actualServiceStart']='2026-11-02';
 $review=$reviewClass::preview($uid,$a,(int)$partialSource['id'],$reviewStudent,$reviewInput);
 check($review['months'][0]['beforeDays']===10&&$review['months'][0]['afterDays']===9
   &&$review['period']['effective_to']==='2026-11-10','Closed period preview preserves end date');
 check($reviewClass::context($uid,$a,$reviewStudent)===$reviewContext,
   'Repeated actual-start review leaves assignment and document context unchanged');
 rejected(fn()=>$reviewClass::context($uid,$a,(int)$foreign['id']),'NOT_FOUND');
 rejected(fn()=>$reviewClass::context($viewer,$b,$reviewStudent),'SCOPE_FORBIDDEN');
 rejected(fn()=>$reviewClass::context($viewer,$a,$reviewStudent),'FORBIDDEN');

 // Current-month, unposted agreed-rate correction: isolated tenant and rollback-only fixture.
 $startCorrection=\ServiceYar\Domain\ActualServiceStartCorrection::class;
 $startToday=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
 $startMonth=\ServiceYar\Domain\ContractBilling::accountingMonth($startToday);
 if($startToday!==$startMonth['from']){
  $startAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت آزمایشی اصلاح تاریخ']);
  $startSchool=D::save($uid,$startAgency,'schools',['name'=>'مدرسه آزمون تاریخ','schoolType'=>'متوسطه']);
  $startCar=D::save($uid,$startAgency,'vehicles',['plate'=>'QA-START-'.$tag,'capacity'=>3,'tariffVehicleClass'=>1]);
  $startDriver=D::save($uid,$startAgency,'drivers',['firstName'=>'راننده','lastName'=>'آزمون اصلاح','vehicleId'=>$startCar['id'],'status'=>'active']);
  $startStudent=D::save($uid,$startAgency,'students',['schoolId'=>$startSchool['id'],
    'firstName'=>'دانش‌آموز','lastName'=>'آزمون تاریخ','mobile'=>'09120000991','monthlyFee'=>'1200000']);
  $startId=(int)$startStudent['id'];
  $p->prepare("UPDATE students SET driver_base_monthly=1000000,fee_source='agreed' WHERE id=? AND agency_id=?")->execute([$startId,$startAgency]);
  $startService=D::save($uid,$startAgency,'services',['title'=>'سرویس آزمون اصلاح تاریخ',
    'schoolId'=>$startSchool['id'],'driverId'=>$startDriver['id'],'capacity'=>3,'feeSource'=>'agreed','status'=>'active']);
  $startServiceId=(int)$startService['id'];
  O::assign($uid,$startAgency,$startServiceId,$startId,null,null,$startToday,'شروع اولیه آزمایشی');
  $startContext=$reviewClass::context($uid,$startAgency,$startId);
  $startPeriod=(int)$startContext['periods'][0]['id'];
  $startInput=['periodId'=>$startPeriod,'actualServiceStart'=>$startMonth['from'],'startReason'=>'اصلاح مستند تاریخ توافق',
    'months'=>[$startMonth],'basisConfirmed'=>true,'basisReference'=>'صورتجلسه توافق آزمایشی نرخ ماه جاری','notes'=>'داده ساختگی'];
  $oldFlag=getenv('SERVICEYAR_ACTUAL_START_WRITE');
  $oldEnvFlag=$_ENV['SERVICEYAR_ACTUAL_START_WRITE']??null;
  try{
   $_ENV['SERVICEYAR_ACTUAL_START_WRITE']='false';
   $disabled=$startCorrection::preview($uid,$startAgency,$startServiceId,$startId,$startInput);
   check(!$disabled['canApply']&&$disabled['previewVersion']===null,'Actual start write feature is disabled by configuration');
   $_ENV['SERVICEYAR_ACTUAL_START_WRITE']='true';
   $unconfirmed=$startCorrection::preview($uid,$startAgency,$startServiceId,$startId,array_replace($startInput,['basisConfirmed'=>false]));
   check(!$unconfirmed['canApply']&&in_array('CURRENT_MONTH_BASIS_CONFIRMATION_REQUIRED',$unconfirmed['blockingReasonCodes'],true),
     'Undocumented current agreement cannot issue an apply receipt');
   $startPlan=$startCorrection::preview($uid,$startAgency,$startServiceId,$startId,$startInput);
   check($startPlan['canApply']&&$startPlan['financialImpactVerified']&&is_string($startPlan['previewVersion']),
     'Current-month unposted documented agreement issues versioned preview: '.json_encode($startPlan['blockingReasonCodes']));
   check($startPlan['months'][0]['after']['grossRials']>$startPlan['months'][0]['before']['grossRials'],
     'Earlier service date raises unposted payroll estimate');
   $startConfirm=$startInput+['confirmed'=>true,'previewVersion'=>$startPlan['previewVersion']];
   rejected(fn()=>$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,array_replace($startConfirm,['startReason'=>'علت متفاوت'])),
     'STALE_START_CORRECTION');
   check($reviewClass::context($uid,$startAgency,$startId)===$startContext,'Stale request leaves assignment unchanged');
   $p->exec('SAVEPOINT qa_actual_start_apply');
   $startResult=$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,$startConfirm);
   check($startResult['updated']&&!$startResult['alreadyApplied']&&$startResult['trackingId']>0,'Current-month correction commits with tracking reference');
   $afterContext=$reviewClass::context($uid,$startAgency,$startId);
   check((int)$afterContext['periods'][0]['id']===$startPeriod&&$afterContext['periods'][0]['effective_from']===$startMonth['from']&&
     $afterContext['periods'][0]['effective_to']===null&&(int)$afterContext['periods'][0]['membership']===1,
     'Correction preserves period identity and membership without detachment');
   $replayed=$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,$startConfirm);
   check($replayed['alreadyApplied']&&$replayed['trackingId']===$startResult['trackingId'],'Retry returns original tracking receipt');
   rejected(fn()=>$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,array_replace($startConfirm,['notes'=>'متن دیگر'])),
     'EXPIRED_START_CORRECTION');
   $p->exec('ROLLBACK TO SAVEPOINT qa_actual_start_apply');
   $p->exec('RELEASE SAVEPOINT qa_actual_start_apply');
   check($reviewClass::context($uid,$startAgency,$startId)===$startContext,'Outer rollback restores assignment and financial audit');
   $q=$p->prepare('SELECT consumed_at FROM payroll_remediation_previews WHERE token_hash=?');
   $q->execute([hash('sha256',$startPlan['previewVersion'])]);
   check($q->fetchColumn()===null,'Rollback also restores preview receipt consumption');
   $startResult=$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,$startConfirm);
   check($startResult['updated']&&!$startResult['alreadyApplied'],'Receipt can apply after rolled-back attempt');
   $laterInput=array_replace($startInput,['actualServiceStart'=>$startToday,'startReason'=>'اصلاح مجدد به تاریخ دیرتر']);
   $laterPlan=$startCorrection::preview($uid,$startAgency,$startServiceId,$startId,$laterInput);
   check($laterPlan['canApply']&&$laterPlan['months'][0]['after']['grossRials']<$laterPlan['months'][0]['before']['grossRials'],
     'Later date uses the same authoritative payroll engine');
   $laterResult=$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,$laterInput+[
     'confirmed'=>true,'previewVersion'=>$laterPlan['previewVersion']]);
   check($laterResult['updated'],'Later actual start is applied without replacing assignment');
   $history=$startCorrection::context($uid,$startAgency,$startId)['correctionHistory'];
   check(count($history)===2&&$history[0]['trackingId']===$laterResult['trackingId']&&
     $history[0]['newStart']===$startToday&&!isset($history[0]['receiptHash']),'Correction history is scoped, ordered and omits internal receipts');
   $draft=PayrollDocuments::create($uid,$startAgency,$startMonth+[
     'calculationMode'=>'assignment_estimate','confirmEstimate'=>true,
     'lines'=>[['driverId'=>(int)$startDriver['id'],'amount'=>(int)$laterPlan['months'][0]['after']['netRials']]]]);
   $draftPlan=$startCorrection::preview($uid,$startAgency,$startServiceId,$startId,$startInput);
   check($draftPlan['canApply']&&(int)($draftPlan['draftPayroll']['documentId']??0)===(int)$draft['id'],
     'Existing reconciled estimate draft is eligible: '.json_encode($draftPlan['blockingReasonCodes']));
   $draftConfirm=$startInput+['confirmed'=>true,'previewVersion'=>$draftPlan['previewVersion']];
   $draftApplied=$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,$draftConfirm);
   check((int)$draftApplied['rebuiltDraftId']===(int)$draft['id'],'Atomic correction rebuilds the same draft document');
   $q=$p->prepare('SELECT status,total_amount FROM payroll_documents WHERE id=? AND agency_id=?');
   $q->execute([$draft['id'],$startAgency]);$draftStored=$q->fetch(PDO::FETCH_ASSOC);
   check($draftStored['status']==='draft'&&(int)$draftStored['total_amount']===(int)$draftPlan['draftPayroll']['afterTotal'],
     'Rebuilt draft preserves its identity and agrees with reviewed total');
   $draftReplay=$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,$draftConfirm);
   check($draftReplay['alreadyApplied']&&(int)$draftReplay['rebuiltDraftId']===(int)$draft['id'],'Draft retry does not rebuild twice');
   // Synthetic finalized status tests the guard only; no real document is approved.
   $p->prepare("UPDATE payroll_documents SET status='approved' WHERE id=? AND agency_id=?")->execute([$draft['id'],$startAgency]);
   $finalizedBlocked=$startCorrection::preview($uid,$startAgency,$startServiceId,$startId,$laterInput);
   check(!$finalizedBlocked['canApply']&&in_array('PAYROLL_DOCUMENT_EXISTS',$finalizedBlocked['blockingReasonCodes'],true),
     'Finalized payroll remains immutable pending a dedicated adjustment');
   $p->prepare("UPDATE payroll_documents SET status='draft' WHERE id=? AND agency_id=?")->execute([$draft['id'],$startAgency]);
   PayrollDocuments::approve($uid,$startAgency,(int)$draft['id'],['confirmEstimate'=>true]);
   $q=$p->prepare('SELECT * FROM payroll_document_lines WHERE document_id=? AND driver_id=?');
   $q->execute([$draft['id'],$startDriver['id']]);$approvedLine=$q->fetch(PDO::FETCH_ASSOC);
   $driverReceipt=insertFixture('driver_payments',['agency_id'=>$startAgency,'driver_id'=>$startDriver['id'],
     'payment_date'=>$startToday,'amount'=>(int)$approvedLine['salary']]);
   $oldReconForFinal=$_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']??null;
   $_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']='true';
   try{
    $finalInput=$laterInput+['finalizedConfirmed'=>true,'creditConfirmed'=>true];
    $withoutCredit=$startCorrection::preview($uid,$startAgency,$startServiceId,$startId,
      array_replace($finalInput,['creditConfirmed'=>false]));
    check(!$withoutCredit['canApply']&&in_array('START_DRIVER_CREDIT_CONFIRMATION_REQUIRED',$withoutCredit['blockingReasonCodes'],true),
      'Paid approved document requires explicit overpayment confirmation: '.json_encode($withoutCredit['blockingReasonCodes']));
    $finalPlan=$startCorrection::preview($uid,$startAgency,$startServiceId,$startId,$finalInput);
    check($finalPlan['canApply']&&$finalPlan['finalizedPayroll']['deltas'][0]['netDeltaIrr']<0,
      'Approved payroll snapshot yields independent signed delta: '.json_encode($finalPlan['blockingReasonCodes']));
    $finalConfirm=$finalInput+['confirmed'=>true,'previewVersion'=>$finalPlan['previewVersion']];
    $finalResult=$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,$finalConfirm);
    check($finalResult['reconstructionRunId']>0,'Approved payroll correction creates reconstruction run');
    $q->execute([$draft['id'],$startDriver['id']]);
    check($q->fetch(PDO::FETCH_ASSOC)===$approvedLine,'Approved payroll line remains byte-for-byte unchanged');
    $paymentQuery=$p->prepare('SELECT amount FROM driver_payments WHERE agency_id=? AND id=?');
    $paymentQuery->execute([$startAgency,$driverReceipt]);
    check((int)$paymentQuery->fetchColumn()===(int)$approvedLine['salary'],'Previous driver payment is retained');
    $posted=\ServiceYar\Domain\FinalizedPayrollDistanceAdjustment::forDocument($p,$startAgency,(int)$draft['id']);
    check(count($posted)===1&&(int)$posted[0]['net_delta_irr']===$finalPlan['finalizedPayroll']['deltas'][0]['netDeltaIrr'],
      'Approved salary delta is posted once through the existing finalized-payroll ledger');
    $finalReplay=$startCorrection::apply($uid,$startAgency,$startServiceId,$startId,$finalConfirm);
    check($finalReplay['alreadyApplied']&&$finalReplay['reconstructionRunId']===$finalResult['reconstructionRunId'],
      'Approved payroll retry preserves the same independent run');
   }finally{
    if($oldReconForFinal===null)unset($_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']);else $_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']=$oldReconForFinal;
   }


   // A separately signed parent contract is amended without overwriting the
   // original contract/invoice or any previous receipt.
   $contractCar=D::save($uid,$startAgency,'vehicles',['plate'=>'QA-START-C-'.$tag,'capacity'=>3,'tariffVehicleClass'=>1]);
   $contractDriver=D::save($uid,$startAgency,'drivers',['firstName'=>'راننده','lastName'=>'قرارداد آزمون',
     'vehicleId'=>$contractCar['id'],'status'=>'active']);
   $contractStudent=D::save($uid,$startAgency,'students',['schoolId'=>$startSchool['id'],
     'firstName'=>'دانش‌آموز','lastName'=>'قرارداد آزمون','mobile'=>'09120000992','monthlyFee'=>'1200000','academicYear'=>\ServiceYar\Domain\AgencySchoolTariffs::YEAR]);
   $contractStudentId=(int)$contractStudent['id'];
   $p->prepare("UPDATE students SET driver_base_monthly=1000000,monthly_fee=1200000,fee_source='agreed' WHERE id=? AND agency_id=?")->execute([$contractStudentId,$startAgency]);
   $contractService=D::save($uid,$startAgency,'services',['title'=>'سرویس آزمون الحاقیه تاریخ',
     'schoolId'=>$startSchool['id'],'driverId'=>$contractDriver['id'],'capacity'=>3,'feeSource'=>'agreed','status'=>'active']);
   $contractServiceId=(int)$contractService['id'];
   O::assign($uid,$startAgency,$contractServiceId,$contractStudentId,null,null,$startToday,'شروع اولیه قرارداد آزمایشی');
   $contractCtx=$reviewClass::context($uid,$startAgency,$contractStudentId);
   $contractYear=\ServiceYar\Domain\ContractBilling::year((string)$contractCtx['student']['academic_year']);
   $signedRate=(int)$contractCtx['student']['monthly_fee'];
   $originalQuote=\ServiceYar\Domain\ContractBilling::quote($contractYear,$startToday,$startMonth['to'],$signedRate);
   $newQuote=\ServiceYar\Domain\ContractBilling::quote($contractYear,$startMonth['from'],$startMonth['to'],$signedRate);
   $contractNo='QA-START-'.$tag;
   $contractId=insertFixture('contracts',['agency_id'=>$startAgency,'title'=>'قرارداد ساختگی آزمون تاریخ',
     'contract_no'=>$contractNo,'party_type'=>'student','party_id'=>$contractStudentId,'start_date'=>$startToday,
     'end_date'=>$startMonth['to'],'amount'=>$originalQuote['amount'],'status'=>'active',
     'snapshot_json'=>json_encode(['kind'=>'parent','values'=>['monthlyFee'=>$signedRate,'academicYear'=>$contractYear]],JSON_THROW_ON_ERROR),
     'issued_at'=>$startToday.' 00:00:00']);
   $invoiceId=\ServiceYar\Domain\ContractBilling::invoice($p,$startAgency,$contractStudentId,$contractYear,$contractId,$contractNo,$originalQuote['amount'],$startMonth['to']);
   $cash=min(10000,$originalQuote['amount']);
   $paymentId=insertFixture('payments',['agency_id'=>$startAgency,'invoice_id'=>$invoiceId,'amount'=>$cash,'payment_date'=>$startToday]);
   $contractInput=array_replace($startInput,['periodId'=>(int)$contractCtx['periods'][0]['id'],
     'billingConfirmed'=>true,'billingReference'=>'صورتجلسه اصلاح تعهد قرارداد آزمایشی']);
   $oldRecon=$_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']??null;
   $_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']='true';
   try{
    $notConfirmed=$startCorrection::preview($uid,$startAgency,$contractServiceId,$contractStudentId,
      array_replace($contractInput,['billingConfirmed'=>false]));
    check(!$notConfirmed['canApply']&&in_array('START_CONTRACT_AMENDMENT_CONFIRMATION_REQUIRED',$notConfirmed['blockingReasonCodes'],true),
      'Contract entitlement change requires independent documentary confirmation');
    $contractPlan=$startCorrection::preview($uid,$startAgency,$contractServiceId,$contractStudentId,$contractInput);
    check($contractPlan['canApply']&&$contractPlan['contractAdjustment']['deltaRials']===$newQuote['amount']-$originalQuote['amount']&&
      $contractPlan['contractAdjustment']['paidRials']===$cash,
      'Signed contract preview uses exact billing and retained receipt: '.json_encode($contractPlan['blockingReasonCodes']));
    $contractConfirm=$contractInput+['confirmed'=>true,'previewVersion'=>$contractPlan['previewVersion']];
    $contractApplied=$startCorrection::apply($uid,$startAgency,$contractServiceId,$contractStudentId,$contractConfirm);
    check($contractApplied['reconstructionRunId']>0,'Start correction creates an independent financial reconstruction run');
    $q=$p->prepare('SELECT start_date,amount FROM contracts WHERE id=? AND agency_id=?');
    $q->execute([$contractId,$startAgency]);$originalContract=$q->fetch(PDO::FETCH_ASSOC);
    check($originalContract['start_date']===$startToday&&(int)$originalContract['amount']===$originalQuote['amount'],
      'Original contract dates and amount are immutable');
    $q=$p->prepare('SELECT amount FROM invoices WHERE id=? AND agency_id=?');$q->execute([$invoiceId,$startAgency]);
    check((int)$q->fetchColumn()===$originalQuote['amount'],'Original invoice amount is unchanged');
    $q=$p->prepare('SELECT amount FROM payments WHERE id=? AND agency_id=?');$q->execute([$paymentId,$startAgency]);
    check((int)$q->fetchColumn()===$cash,'Original parent receipt remains intact');
    $q=$p->prepare('SELECT '.\ServiceYar\Domain\StudentBalance::invoicesSql().' AS charged,'.\ServiceYar\Domain\StudentBalance::receiptsSql().' AS received FROM students WHERE agency_id=? AND id=?');
    $q->execute([$startAgency,$contractStudentId]);$account=$q->fetch(PDO::FETCH_ASSOC);
    check((int)$account['charged']===$newQuote['amount']&&(int)$account['received']===$cash,
      'Canonical student account consumes exactly one debt adjustment');
    $contractReplay=$startCorrection::apply($uid,$startAgency,$contractServiceId,$contractStudentId,$contractConfirm);
    check($contractReplay['alreadyApplied']&&$contractReplay['reconstructionRunId']===$contractApplied['reconstructionRunId'],
      'Contract amendment retry returns the original run without duplicate posting');
    check(\ServiceYar\Domain\FinancialReconstructionService::payrollSegments($p,$startAgency,$contractServiceId,$contractStudentId,
      $startMonth['from'],$startMonth['to'])===null,'Actual start evidence is not a replacement payroll-rate overlay');
   }finally{
    if($oldRecon===null)unset($_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']);else $_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']=$oldRecon;
   }


  }finally{
   if($oldEnvFlag===null)unset($_ENV['SERVICEYAR_ACTUAL_START_WRITE']);else $_ENV['SERVICEYAR_ACTUAL_START_WRITE']=$oldEnvFlag;
   if($oldFlag===false)putenv('SERVICEYAR_ACTUAL_START_WRITE');else putenv('SERVICEYAR_ACTUAL_START_WRITE='.$oldFlag);
  }
 }else echo "Current-month actual-start apply fixture skipped on first accounting day.\n";

 // Historical date correction across two Persian months, with an independent
 // documented unchanged rate/policy and an isolated driver's payroll.
 $histAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت آزمون اصلاح چندماهه']);
 $histSchool=D::save($uid,$histAgency,'schools',['name'=>'مدرسه آزمون چندماهه','schoolType'=>'متوسطه']);
 $histCar=D::save($uid,$histAgency,'vehicles',['plate'=>'QA-START-H-'.$tag,'capacity'=>3,'tariffVehicleClass'=>1]);
 $histDriver=D::save($uid,$histAgency,'drivers',['firstName'=>'راننده','lastName'=>'آزمون چندماهه','vehicleId'=>$histCar['id'],'status'=>'active']);
 $histStudent=D::save($uid,$histAgency,'students',['schoolId'=>$histSchool['id'],
   'firstName'=>'دانش‌آموز','lastName'=>'آزمون چندماهه','mobile'=>'09120000993','monthlyFee'=>'1200000']);
 $histStudentId=(int)$histStudent['id'];
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,monthly_fee=1200000,fee_source='agreed' WHERE id=? AND agency_id=?")->execute([$histStudentId,$histAgency]);
 $histService=D::save($uid,$histAgency,'services',['title'=>'سرویس آزمون چندماهه',
   'schoolId'=>$histSchool['id'],'driverId'=>$histDriver['id'],'capacity'=>3,'feeSource'=>'agreed','status'=>'active']);
 $histServiceId=(int)$histService['id'];
 $histOld=$startMonth['from'];
 $histPrior=\ServiceYar\Domain\ContractBilling::accountingMonth((new DateTimeImmutable($histOld))->modify('-1 day')->format('Y-m-d'));
 $histNew=(new DateTimeImmutable($histPrior['from']))->modify('+5 days')->format('Y-m-d');
 O::assign($uid,$histAgency,$histServiceId,$histStudentId,null,null,$histOld,'شروع اولیه چندماهه آزمایشی');
 $histCtx=$reviewClass::context($uid,$histAgency,$histStudentId);
 $histBasis=['confirmed'=>true,'reference'=>'صورتجلسه مستقل آزمایشی توافق و نرخ کسورات هر دو ماه',
   'from'=>$histPrior['from'],'to'=>$startMonth['to'],'parentMonthlyRials'=>(int)$histCtx['student']['monthly_fee'],
   'driverMonthlyRials'=>(int)$histCtx['student']['driver_base_monthly'],'driverId'=>(int)$histDriver['id'],
   'vehicleId'=>(int)$histCar['id'],'deductionRates'=>\ServiceYar\Domain\DriverDeductionPolicy::rates($histAgency,$p)];
 $histInput=['periodId'=>(int)$histCtx['periods'][0]['id'],'actualServiceStart'=>$histNew,'startReason'=>'اصلاح چندماهه مستند آزمایشی',
   'months'=>[$histPrior,$startMonth],'basisConfirmed'=>true,'basisReference'=>'صورتجلسه مستقل نرخ توافقی'];
 $histFlag=$_ENV['SERVICEYAR_ACTUAL_START_WRITE']??null;
 $_ENV['SERVICEYAR_ACTUAL_START_WRITE']='true';
 try{
   $histBlocked=$startCorrection::preview($uid,$histAgency,$histServiceId,$histStudentId,$histInput);
   check(!$histBlocked['canApply']&&in_array('START_HISTORICAL_BASIS_REQUIRED',$histBlocked['blockingReasonCodes'],true),
     'Past accounting month requires independently entered historical evidence');
   $histInput['historicalBasis']=$histBasis;
   $wrongRate=$histInput;$wrongRate['historicalBasis']['driverMonthlyRials']++;
   $histBlocked=$startCorrection::preview($uid,$histAgency,$histServiceId,$histStudentId,$wrongRate);
   check(!$histBlocked['canApply']&&in_array('START_HISTORICAL_RATE_MISMATCH',$histBlocked['blockingReasonCodes'],true),
     'Historical rate disagreement cannot be replaced with current rate');
   $wrongCoverage=$histInput;$wrongCoverage['historicalBasis']['from']=$histOld;
   $histBlocked=$startCorrection::preview($uid,$histAgency,$histServiceId,$histStudentId,$wrongCoverage);
   check(!$histBlocked['canApply']&&in_array('START_HISTORICAL_BASIS_COVERAGE_REQUIRED',$histBlocked['blockingReasonCodes'],true),
     'Historical evidence must cover every affected accounting month');
   $histPlan=$startCorrection::preview($uid,$histAgency,$histServiceId,$histStudentId,$histInput);
   check($histPlan['canApply']&&count($histPlan['months'])===2,'Documented multi-month correction is eligible: '.json_encode($histPlan['blockingReasonCodes']));
   check($histPlan['months'][0]['beforeDays']===0&&$histPlan['months'][0]['before']['verified']&&
     (float)$histPlan['months'][0]['before']['grossRials']===0.0&&$histPlan['months'][0]['after']['grossRials']>0,
     'Earlier month has a verified zero-to-positive entitlement');
   $histApply=$histInput+['confirmed'=>true,'previewVersion'=>$histPlan['previewVersion']];
   $histResult=$startCorrection::apply($uid,$histAgency,$histServiceId,$histStudentId,$histApply);
   check($histResult['updated']&&$reviewClass::context($uid,$histAgency,$histStudentId)['periods'][0]['effective_from']===$histNew,
     'Multiple accounting months reconcile and commit as one assignment correction');
   $histHistory=$startCorrection::context($uid,$histAgency,$histStudentId)['correctionHistory'];
   check(count($histHistory[0]['months'])===2&&$histHistory[0]['basis']['historicalEvidence']['reference']===$histBasis['reference'],
     'Historical basis and every reconciled month are retained in audit history');
   check($startCorrection::apply($uid,$histAgency,$histServiceId,$histStudentId,$histApply)['alreadyApplied'],
     'Multi-month retry returns existing receipt');
   $histReverse=array_replace($histInput,['actualServiceStart'=>$histOld,'startReason'=>'اصلاح بازگشت چندماهه با مستند']);
   $histReversePlan=$startCorrection::preview($uid,$histAgency,$histServiceId,$histStudentId,$histReverse);
   check($histReversePlan['canApply']&&(float)$histReversePlan['months'][0]['after']['grossRials']===0.0,
     'Later date removes entire historical month without inventing earnings: '.json_encode($histReversePlan['blockingReasonCodes']));
   $histReverseResult=$startCorrection::apply($uid,$histAgency,$histServiceId,$histStudentId,$histReverse+[
     'confirmed'=>true,'previewVersion'=>$histReversePlan['previewVersion']]);
   check($histReverseResult['updated'],'Reverse multi-month correction commits');
   // An actually ended, detached assignment must stay closed; no new
   // membership, no change to end date, and no inferred service after end.
   O::transaction(static function(PDO $pdo)use($uid,$histAgency,$histServiceId,$histStudentId,$histOld){
     \ServiceYar\Domain\PayrollAssignmentDates::endAt($pdo,$uid,$histAgency,$histServiceId,$histStudentId,$histOld,'خاتمه واقعی آزمون');
     $pdo->prepare('DELETE FROM service_students WHERE service_id=? AND student_id=?')->execute([$histServiceId,$histStudentId]);
   });
   $closedCtx=$reviewClass::context($uid,$histAgency,$histStudentId);
   check(count($closedCtx['periods'])===1&&$closedCtx['periods'][0]['effective_to']===$histOld&&
     (int)$closedCtx['periods'][0]['membership']===0,'Closed detached fixture retains original period');
   $attachment=['name'=>'مستند آزمایشی.png','base64'=>'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='];
   $closedInput=array_replace($histInput,['startReason'=>'اصلاح شروع دوره خاتمه یافته بدون بازگشایی','attachment'=>$attachment]);
   rejected(fn()=>$startCorrection::preview($uid,$histAgency,$histServiceId,$histStudentId,array_replace($closedInput,[
     'attachment'=>['name'=>'../bad.png','base64'=>$attachment['base64']]])),'INVALID_START_CORRECTION_ATTACHMENT');
   $closedPlan=$startCorrection::preview($uid,$histAgency,$histServiceId,$histStudentId,$closedInput);
   check($closedPlan['canApply']&&$closedPlan['months'][1]['afterDays']===1&&$closedPlan['months'][0]['beforeDays']===0,
     'Closed period preview caps entitlement at unchanged end: '.json_encode($closedPlan['blockingReasonCodes']));
   check($closedPlan['attachment']['sha256']===hash('sha256',base64_decode($attachment['base64']))&&
     !isset($closedPlan['attachment']['base64']),'Preview exposes only evidence metadata and binds original digest');
   $changedAttachment=$closedInput;$changedAttachment['attachment']['name']='مستند دیگر.png';
   rejected(fn()=>$startCorrection::apply($uid,$histAgency,$histServiceId,$histStudentId,$changedAttachment+[
     'confirmed'=>true,'previewVersion'=>$closedPlan['previewVersion']]),'STALE_START_CORRECTION');
   $closedResult=$startCorrection::apply($uid,$histAgency,$histServiceId,$histStudentId,$closedInput+[
     'confirmed'=>true,'previewVersion'=>$closedPlan['previewVersion']]);
   $afterClosed=$reviewClass::context($uid,$histAgency,$histStudentId)['periods'][0];
   check($closedResult['updated']&&(int)$afterClosed['id']===(int)$closedCtx['periods'][0]['id']&&
     $afterClosed['effective_from']===$histNew&&$afterClosed['effective_to']===$histOld&&(int)$afterClosed['membership']===0,
     'Closed period correction preserves end, ID and detached membership');
   $closedHistory=$startCorrection::context($uid,$histAgency,$histStudentId)['correctionHistory'];
   check($closedHistory[0]['preservedEnd']===$histOld&&$closedHistory[0]['months'][1]['afterDays']===1,
     'Closed assignment audit preserves end and per-month day count');
   check($closedHistory[0]['attachment']['name']===$attachment['name']&&!isset($closedHistory[0]['attachment']['base64']),
     'Audit history exposes evidence metadata only');
   $storedEvidence=$startCorrection::evidence($uid,$histAgency,$histStudentId,$closedResult['trackingId']);
   check($storedEvidence['content']===base64_decode($attachment['base64'])&&$storedEvidence['name']===$attachment['name'],
     'Private attachment is stored with correction and verified by digest');
   rejected(fn()=>$startCorrection::evidence($uid,$histAgency,$histStudentId+1,$closedResult['trackingId']),'NOT_FOUND');
   rejected(fn()=>$startCorrection::evidence($uid,$a,$histStudentId,$closedResult['trackingId']),'NOT_FOUND');
   rejected(fn()=>$startCorrection::evidence($viewer,$histAgency,$histStudentId,$closedResult['trackingId']),'SCOPE_FORBIDDEN');

 }finally{
   if($histFlag===null)unset($_ENV['SERVICEYAR_ACTUAL_START_WRITE']);else $_ENV['SERVICEYAR_ACTUAL_START_WRITE']=$histFlag;
 }

 // A signed driver contract start must bound the estimate and advance cash
 // must be counted once, retained in the draft snapshot, and shown separately.
 $contractAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت آزمون شروع قرارداد راننده']);
 $contractSchool=D::save($uid,$contractAgency,'schools',['name'=>'مدرسه آزمون شروع قرارداد']);
 $contractCar=D::save($uid,$contractAgency,'vehicles',['plate'=>'QA-CONTRACT-'.$tag,'capacity'=>2,'tariffVehicleClass'=>1]);
 $contractDriver=D::save($uid,$contractAgency,'drivers',['firstName'=>'راننده','lastName'=>'شروع قرارداد','vehicleId'=>$contractCar['id'],'status'=>'active']);
 $contractStudent=D::save($uid,$contractAgency,'students',['schoolId'=>$contractSchool['id'],
   'firstName'=>'دانش‌آموز','lastName'=>'شروع دیرهنگام','mobile'=>'09120000991','academicYear'=>'1405-1406','monthlyFee'=>'1200000']);
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,monthly_fee=1200000,fee_source='agreed' WHERE id=? AND agency_id=?")
   ->execute([$contractStudent['id'],$contractAgency]);
 $contractService=D::save($uid,$contractAgency,'services',['title'=>'سرویس شروع قرارداد',
   'schoolId'=>$contractSchool['id'],'driverId'=>$contractDriver['id'],'capacity'=>2,'feeSource'=>'agreed','status'=>'active']);
 O::assign($uid,$contractAgency,(int)$contractService['id'],(int)$contractStudent['id'],null,null,
   '2026-09-23','شروع واقعی خدمت پیش از قرارداد راننده');
 insertFixture('contracts',['agency_id'=>$contractAgency,'title'=>'قرارداد راننده شروع دیرهنگام',
   'contract_no'=>'QA-'.$tag,'party_type'=>'driver','party_id'=>$contractDriver['id'],
   'start_date'=>'2026-11-23','end_date'=>'2027-06-30','amount'=>'1000000','status'=>'active']);
 D::save($uid,$contractAgency,'driver-payments',['driverId'=>$contractDriver['id'],
   'paymentDate'=>'2026-11-24','amount'=>'40000','paymentType'=>'advance','referenceNo'=>'QA-ADV-'.$tag]);
 $contractPayroll=O::payroll($uid,$contractAgency,['from'=>'2026-11-01','to'=>'2026-11-30',
   'calculationMode'=>'assignment_estimate'],true);
 $contractLine=array_values(array_filter($contractPayroll['items'],fn($row)=>(int)$row['id']===(int)$contractDriver['id']))[0]??null;
 $contractDetail=array_values(array_filter($contractLine['service_details']??[],fn($service)=>(int)$service['serviceId']===(int)$contractService['id']))[0]??null;
 $contractMember=$contractDetail['members'][0]??null;
 check($contractLine!==null&&$contractDetail!==null&&$contractMember!==null
   &&(int)$contractMember['activeDays']===8&&(int)$contractDetail['driverContractDays']===8
   &&(int)$contractLine['gross_earned']===266667,
   'Contract start on 23 Aban limits November estimate to eight days using exact final rounding');
 check((int)$contractLine['paid']===40000&&(int)$contractLine['advance_paid']===40000
   &&(int)$contractLine['balance']===(int)$contractLine['net_earned']-40000,
   'Advance reduces the remaining payroll balance once while staying an informational subset');
 $contractDraft=PayrollDocuments::create($uid,$contractAgency,['from'=>'2026-11-01','to'=>'2026-11-30',
   'calculationMode'=>'assignment_estimate','confirmEstimate'=>true,
   'lines'=>[['driverId'=>(int)$contractDriver['id'],'amount'=>(int)$contractLine['net_earned']]]]);
 $q=$p->prepare('SELECT paid,advance_paid FROM payroll_document_lines WHERE document_id=? AND driver_id=?');
 $q->execute([$contractDraft['id'],$contractDriver['id']]);$contractSnapshot=$q->fetch(PDO::FETCH_ASSOC);
 check((int)$contractSnapshot['paid']===40000&&(int)$contractSnapshot['advance_paid']===40000,
   'Draft payroll snapshots the advance with the existing paid total');

 // Two historical approved months: a later start removes the first
 // month's entitlement and changes the second without rewriting either doc.
 $multiAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت آزمون دو سند قطعی تاریخ']);
 $multiSchool=D::save($uid,$multiAgency,'schools',['name'=>'مدرسه آزمون دو سند','schoolType'=>'متوسطه']);
 $multiCar=D::save($uid,$multiAgency,'vehicles',['plate'=>'QA-START-M-'.$tag,'capacity'=>3,'tariffVehicleClass'=>1]);
 $multiDriver=D::save($uid,$multiAgency,'drivers',['firstName'=>'راننده','lastName'=>'دو سند قطعی','vehicleId'=>$multiCar['id'],'status'=>'active']);
 $multiStudent=D::save($uid,$multiAgency,'students',['schoolId'=>$multiSchool['id'],
   'firstName'=>'دانش‌آموز','lastName'=>'دو سند قطعی','mobile'=>'09120000994','monthlyFee'=>'1200000']);
 $multiStudentId=(int)$multiStudent['id'];
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,monthly_fee=1200000,fee_source='agreed' WHERE id=? AND agency_id=?")->execute([$multiStudentId,$multiAgency]);
 $multiService=D::save($uid,$multiAgency,'services',['title'=>'سرویس دو سند قطعی',
   'schoolId'=>$multiSchool['id'],'driverId'=>$multiDriver['id'],'capacity'=>3,'feeSource'=>'agreed','status'=>'active']);
 $multiServiceId=(int)$multiService['id'];$multiDriverId=(int)$multiDriver['id'];
 $multiFirst=\ServiceYar\Domain\ContractBilling::accountingMonth((new DateTimeImmutable($histPrior['from']))->modify('-1 day')->format('Y-m-d'));
 $multiSecond=$histPrior;
 $multiOld=(new DateTimeImmutable($multiFirst['from']))->modify('+1 day')->format('Y-m-d');
 $multiNew=(new DateTimeImmutable($multiSecond['from']))->modify('+4 days')->format('Y-m-d');
 O::assign($uid,$multiAgency,$multiServiceId,$multiStudentId,null,null,$multiOld,'شروع اولیه دو سند قطعی');
 $multiCtx=$reviewClass::context($uid,$multiAgency,$multiStudentId);
 $multiDocs=[];$multiBefore=[];
 foreach([$multiFirst,$multiSecond] as $window){
   $before=O::previewDriverTotals($uid,$multiAgency,$window['from'],$window['to'],[$multiDriverId])[0];
   check($before['verified'],'Initial monthly payroll is verified');
   $doc=PayrollDocuments::create($uid,$multiAgency,$window+['calculationMode'=>'assignment_estimate','confirmEstimate'=>true,
     'lines'=>[['driverId'=>$multiDriverId,'amount'=>(int)$before['netRials']]]]);
   PayrollDocuments::approve($uid,$multiAgency,(int)$doc['id'],['confirmEstimate'=>true]);
   $multiDocs[]=(int)$doc['id'];
   $q=$p->prepare('SELECT * FROM payroll_document_lines WHERE document_id=? AND driver_id=?');$q->execute([$doc['id'],$multiDriverId]);
   $multiBefore[]=$q->fetch(PDO::FETCH_ASSOC);
 }
 $multiFlag=$_ENV['SERVICEYAR_ACTUAL_START_WRITE']??null;$multiReconFlag=$_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']??null;
 $_ENV['SERVICEYAR_ACTUAL_START_WRITE']='true';$_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']='true';
 try{
   $multiInput=['periodId'=>(int)$multiCtx['periods'][0]['id'],'actualServiceStart'=>$multiNew,'startReason'=>'اصلاح مستند دو ماه قطعی',
     'months'=>[$multiFirst,$multiSecond],'basisConfirmed'=>true,'basisReference'=>'صورتجلسه مستقل توافق دو ماه',
     'finalizedConfirmed'=>true,'historicalBasis'=>['confirmed'=>true,'reference'=>'مستند آزمایشی توافق و سیاست هر دو ماه قطعی',
       'from'=>$multiFirst['from'],'to'=>$multiSecond['to'],'parentMonthlyRials'=>(int)$multiCtx['student']['monthly_fee'],
       'driverMonthlyRials'=>(int)$multiCtx['student']['driver_base_monthly'],'driverId'=>$multiDriverId,'vehicleId'=>(int)$multiCar['id'],
       'deductionRates'=>\ServiceYar\Domain\DriverDeductionPolicy::rates($multiAgency,$p)]];
   $multiPlan=$startCorrection::preview($uid,$multiAgency,$multiServiceId,$multiStudentId,$multiInput);
   check($multiPlan['canApply']&&count($multiPlan['finalizedPayrolls'])===2,'Two historical approved documents independently reconcile: '.json_encode($multiPlan['blockingReasonCodes']));
   check((float)$multiPlan['months'][0]['after']['grossRials']===0.0&&$multiPlan['finalizedPayrolls'][0]['deltas'][0]['netDeltaIrr']<0,
     'First approved month fully removed as signed negative entitlement');
   $multiResult=$startCorrection::apply($uid,$multiAgency,$multiServiceId,$multiStudentId,$multiInput+[
     'confirmed'=>true,'previewVersion'=>$multiPlan['previewVersion']]);
   check($multiResult['reconstructionRunId']>0,'Both approved months share one atomic reconstruction run');
   foreach($multiDocs as $i=>$doc){
     $q=$p->prepare('SELECT * FROM payroll_document_lines WHERE document_id=? AND driver_id=?');$q->execute([$doc,$multiDriverId]);
     check($q->fetch(PDO::FETCH_ASSOC)===$multiBefore[$i],'Original approved monthly line remains immutable');
     $posted=\ServiceYar\Domain\FinalizedPayrollDistanceAdjustment::forDocument($p,$multiAgency,$doc);
     check(count($posted)===1&&(int)$posted[0]['run_id']===$multiResult['reconstructionRunId']&&
       (int)$posted[0]['net_delta_irr']===$multiPlan['finalizedPayrolls'][$i]['deltas'][0]['netDeltaIrr'],
       'One exact signed delta per approved monthly document');
   }
 }finally{
   if($multiFlag===null)unset($_ENV['SERVICEYAR_ACTUAL_START_WRITE']);else $_ENV['SERVICEYAR_ACTUAL_START_WRITE']=$multiFlag;
   if($multiReconFlag===null)unset($_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']);else $_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']=$multiReconFlag;
 }

 // Independent legacy periods outside affected months may coexist without
 // touching the previous assignment. Documented transfers still fail closed.
 $legacyAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت آزمون دوره‌های مستقل']);
 $legacySchool=D::save($uid,$legacyAgency,'schools',['name'=>'مدرسه آزمون دوره مستقل','schoolType'=>'متوسطه']);
 $legacyStudent=D::save($uid,$legacyAgency,'students',['schoolId'=>$legacySchool['id'],'firstName'=>'دانش‌آموز',
   'lastName'=>'دو دوره مستقل','mobile'=>'09120000995','monthlyFee'=>'1200000']);
 $legacySid=(int)$legacyStudent['id'];
 $p->prepare("UPDATE students SET driver_base_monthly=1000000,monthly_fee=1200000,fee_source='agreed' WHERE id=? AND agency_id=?")->execute([$legacySid,$legacyAgency]);
 $legacyServices=[];$legacyDrivers=[];$legacyCars=[];
 for($i=0;$i<2;$i++){
   $car=D::save($uid,$legacyAgency,'vehicles',['plate'=>'QA-START-L'.$i.'-'.$tag,'capacity'=>3,'tariffVehicleClass'=>1]);
   $driver=D::save($uid,$legacyAgency,'drivers',['firstName'=>'راننده','lastName'=>'مستقل '.$i,'vehicleId'=>$car['id'],'status'=>'active']);
   $service=D::save($uid,$legacyAgency,'services',['title'=>'سرویس مستقل '.$i,'schoolId'=>$legacySchool['id'],
     'driverId'=>$driver['id'],'capacity'=>3,'feeSource'=>'agreed','status'=>'active']);
   $legacyServices[]=(int)$service['id'];$legacyDrivers[]=(int)$driver['id'];$legacyCars[]=(int)$car['id'];
 }
 O::assign($uid,$legacyAgency,$legacyServices[0],$legacySid,null,null,$multiFirst['from'],'شروع دوره مستقل پیشین');
 O::transaction(static function(PDO $pdo)use($uid,$legacyAgency,$legacyServices,$legacySid,$multiFirst){
   \ServiceYar\Domain\PayrollAssignmentDates::endAt($pdo,$uid,$legacyAgency,$legacyServices[0],$legacySid,$multiFirst['to'],'پایان دوره مستقل پیشین');
   $pdo->prepare('DELETE FROM service_students WHERE service_id=? AND student_id=?')->execute([$legacyServices[0],$legacySid]);
 });
 $legacyOld=(new DateTimeImmutable($multiSecond['from']))->modify('+5 days')->format('Y-m-d');
 $legacyNew=(new DateTimeImmutable($multiSecond['from']))->modify('+2 days')->format('Y-m-d');
 O::assign($uid,$legacyAgency,$legacyServices[1],$legacySid,null,null,$legacyOld,'شروع دوره مستقل بعدی');
 $legacyCtx=$reviewClass::context($uid,$legacyAgency,$legacySid);
 $legacyPeriods=array_column($legacyCtx['periods'],null,'service_id');$legacyPrevious=$legacyPeriods[$legacyServices[0]];
 $legacyInput=['periodId'=>(int)$legacyPeriods[$legacyServices[1]]['id'],'actualServiceStart'=>$legacyNew,
   'startReason'=>'اصلاح مستند دوره بعدی مستقل','months'=>[$multiSecond],'basisConfirmed'=>true,
   'basisReference'=>'صورتجلسه توافق مستقل دوره بعدی','historicalBasis'=>['confirmed'=>true,
     'reference'=>'مستند مستقل نرخ و هویت دوره بعدی','from'=>$multiSecond['from'],'to'=>$multiSecond['to'],
     'parentMonthlyRials'=>(int)$legacyCtx['student']['monthly_fee'],'driverMonthlyRials'=>(int)$legacyCtx['student']['driver_base_monthly'],
     'driverId'=>$legacyDrivers[1],'vehicleId'=>$legacyCars[1],'deductionRates'=>\ServiceYar\Domain\DriverDeductionPolicy::rates($legacyAgency,$p)]];
 $legacyFlag=$_ENV['SERVICEYAR_ACTUAL_START_WRITE']??null;$_ENV['SERVICEYAR_ACTUAL_START_WRITE']='true';
 try{
   $legacyPlan=$startCorrection::preview($uid,$legacyAgency,$legacyServices[1],$legacySid,$legacyInput);
   check($legacyPlan['canApply']&&$legacyPlan['isolatedAffectedMonths'],'Disjoint previous service outside affected month is not a false overlap: '.json_encode($legacyPlan['blockingReasonCodes']));
   $legacyResult=$startCorrection::apply($uid,$legacyAgency,$legacyServices[1],$legacySid,$legacyInput+[
     'confirmed'=>true,'previewVersion'=>$legacyPlan['previewVersion']]);
   $legacyAfter=array_column($reviewClass::context($uid,$legacyAgency,$legacySid)['periods'],null,'service_id');
   check($legacyResult['updated']&&$legacyAfter[$legacyServices[0]]===$legacyPrevious&&
     $legacyAfter[$legacyServices[1]]['effective_from']===$legacyNew,'Selected independent period changes; previous assignment stays intact');
 }finally{
   if($legacyFlag===null)unset($_ENV['SERVICEYAR_ACTUAL_START_WRITE']);else $_ENV['SERVICEYAR_ACTUAL_START_WRITE']=$legacyFlag;
 }

 // A zero-day test assignment is removed from current service calculations,
 // while the audit trail and all records from a prior service stay intact.
 $p->exec('SAVEPOINT test_assignment_void_fixture');
 $voidAgency=insertFixture('agencies',['uuid'=>Uuid::v4(),'name'=>'شرکت آزمون ابطال تخصیص']);
 $voidSchool=D::save($uid,$voidAgency,'schools',['name'=>'مدرسه آزمون ابطال','schoolType'=>'ابتدایی']);
 $voidVehicle=D::save($uid,$voidAgency,'vehicles',[
   'plate'=>'QA-VOID-'.substr(Uuid::v4(),0,8),'capacity'=>6,'tariffVehicleClass'=>1
 ]);
 $voidDriver=D::save($uid,$voidAgency,'drivers',[
   'firstName'=>'راننده','lastName'=>'ابطال آزمایشی','vehicleId'=>$voidVehicle['id'],'status'=>'active'
 ]);
 $voidPriorService=D::save($uid,$voidAgency,'services',[
   'title'=>'سرویس پیشین واقعی','schoolId'=>$voidSchool['id'],
   'driverId'=>$voidDriver['id'],'capacity'=>3,'feeSource'=>'agreed','status'=>'active'
 ]);
 $voidService=D::save($uid,$voidAgency,'services',[
   'title'=>'سرویس آزمایشی ابطال‌پذیر','schoolId'=>$voidSchool['id'],
   'driverId'=>$voidDriver['id'],'capacity'=>10,'feeSource'=>'agreed','status'=>'active'
 ]);
 $voidStudent=D::save($uid,$voidAgency,'students',[
   'schoolId'=>$voidSchool['id'],'firstName'=>'دانش‌آموز','lastName'=>'تخصیص آزمایشی',
   'mobile'=>'09120000731','monthlyFee'=>'800000'
 ]);
 $prepareVoidStudent=static function(string $first,string $last,string $mobile,string $startReason)
     use($p,$uid,$voidAgency,$voidSchool,$voidService):array{
   $student=D::save($uid,$voidAgency,'students',[
     'schoolId'=>$voidSchool['id'],'firstName'=>$first,'lastName'=>$last,
     'mobile'=>$mobile,'monthlyFee'=>'600000'
   ]);
   $p->prepare("UPDATE students SET driver_base_monthly=600000,fee_source='agreed' WHERE id=? AND agency_id=?")
     ->execute([(int)$student['id'],$voidAgency]);
   O::assign($uid,$voidAgency,(int)$voidService['id'],(int)$student['id'],null,null,
     '2026-11-23',$startReason);
   return $student;
 };
 $p->prepare("UPDATE students SET driver_base_monthly=800000,fee_source='agreed' WHERE id=? AND agency_id=?")
   ->execute([(int)$voidStudent['id'],$voidAgency]);
 O::assign($uid,$voidAgency,(int)$voidPriorService['id'],(int)$voidStudent['id'],null,null,
   '2026-10-01','شروع واقعی دوره قبلی');
 O::transaction(static function(PDO $pdo)use($uid,$voidAgency,$voidPriorService,$voidStudent):void{
   \ServiceYar\Domain\PayrollAssignmentDates::endAt($pdo,$uid,$voidAgency,
     (int)$voidPriorService['id'],(int)$voidStudent['id'],'2026-11-22','پایان دوره واقعی قبلی');
   $pdo->prepare('DELETE FROM service_students WHERE service_id=? AND student_id=?')
     ->execute([(int)$voidPriorService['id'],(int)$voidStudent['id']]);
 });
 $priorVoidInvoice=insertFixture('invoices',['agency_id'=>$voidAgency,'party_type'=>'student',
   'party_id'=>(int)$voidStudent['id'],'title'=>'فاکتور دوره واقعی قبلی',
   'amount'=>250000,'status'=>'open','issue_date'=>'2026-10-01']);
 insertFixture('student_service_debt_invoices',['agency_id'=>$voidAgency,
   'student_id'=>(int)$voidStudent['id'],'academic_year'=>'1405-1406',
   'invoice_id'=>$priorVoidInvoice,'service_id'=>(int)$voidPriorService['id']]);
 $priorVoidPayment=insertFixture('payments',['agency_id'=>$voidAgency,'invoice_id'=>$priorVoidInvoice,
   'amount'=>50000,'payment_date'=>'2026-10-05']);
 O::assign($uid,$voidAgency,(int)$voidService['id'],(int)$voidStudent['id'],null,null,
   '2026-11-23','تخصیص تستی ثبت‌شده به اشتباه');
 $voidRemaining=$prepareVoidStudent('عضو','واقعی سرویس','09120000732','شروع واقعی خدمت طبق مستند');
 $voidInvoiceStudent=$prepareVoidStudent('دانش‌آموز','دارای فاکتور','09120000733','تخصیص آزمایشی برای بررسی');
 $voidIdentityStudent=$prepareVoidStudent('دانش‌آموز','دارای هویت','09120000734','تخصیص آزمایشی برای بررسی');
 $voidPayrollStudent=$prepareVoidStudent('دانش‌آموز','دارای مبنای حقوق','09120000735','تخصیص آزمایشی برای بررسی');
 $voidUnlinkedInvoiceStudent=$prepareVoidStudent('دانش‌آموز','دارای فاکتور بی‌پیوند','09120000736','تخصیص آزمایشی برای بررسی');
 $voidCorrectedDateStudent=$prepareVoidStudent('دانش‌آموز','دارای اصلاح تاریخ','09120000737','تخصیص آزمایشی برای بررسی');
 O::transaction(static function(PDO $pdo)use($uid,$voidAgency,$voidService,$voidCorrectedDateStudent):void{
   \ServiceYar\Domain\PayrollAssignmentDates::record($pdo,$uid,$voidAgency,
     (int)$voidService['id'],(int)$voidCorrectedDateStudent['id'],'2026-11-24','اصلاح تاریخ تخصیص آزمایشی');
 });
 $voidEventStudent=$prepareVoidStudent('دانش‌آموز','دارای سابقه تغییر','09120000738','تخصیص آزمایشی برای بررسی');
 insertFixture('school_service_change_events',[
   'agency_id'=>$voidAgency,'service_id'=>(int)$voidService['id'],'student_id'=>(int)$voidEventStudent['id'],
   'event_type'=>'absence','effective_from'=>'2026-11-25','effective_to'=>'2026-11-25','status'=>'applied',
   'reason'=>'سابقه تغییر ساختگی برای آزمون ابطال','payload_json'=>'{}','impact_json'=>'{}',
   'request_key'=>str_repeat('e',64),'recorded_by'=>$uid,'applied_at'=>'2026-11-25'
 ]);
 $voidRows=D::serviceStudents($uid,$voidAgency,(int)$voidService['id']);
 $voidRowsByStudent=array_column($voidRows,null,'id');
 check((int)$voidRowsByStudent[(int)$voidStudent['id']]['has_test_assignment_reason']===1&&
   (int)$voidRowsByStudent[(int)$voidRemaining['id']]['has_test_assignment_reason']===0,
   'Service roster offers test-assignment void only when its recorded start reason is test-related');
 $voidBody=['type'=>'void_test_assignment','serviceId'=>(int)$voidService['id'],
   'studentId'=>(int)$voidStudent['id'],'from'=>'2026-11-23','to'=>'','cause'=>'other',
   'reason'=>'ابطال تخصیص آزمایشی که خدمت نگرفته است'];
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,$voidBody),
   'TEST_ASSIGNMENT_NO_SERVICE_CONFIRMATION_REQUIRED');
 $voidConfirmed=$voidBody+['confirmedNoService'=>true,'confirmedTestAssignment'=>true];
 $voidPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,$voidConfirmed);
 check($voidPreview['impact']['recordedServiceDays']===0&&
   $voidPreview['impact']['membershipRemoved']===true&&
   $voidPreview['impact']['preservedFinancialRecords']===true,
   'Void preview states zero days, only current membership removal and preserved financial history');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,
   array_replace($voidBody,['studentId'=>(int)$voidRemaining['id'],'confirmedNoService'=>true])),
   'TEST_ASSIGNMENT_TEST_CONFIRMATION_REQUIRED');
 $operatorConfirmedNonTestReason=array_replace($voidBody,['studentId'=>(int)$voidRemaining['id'],
   'confirmedNoService'=>true,'confirmedTestAssignment'=>true]);
 $operatorConfirmedPreview=\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,$operatorConfirmedNonTestReason);
 check($operatorConfirmedPreview['impact']['recordedServiceDays']===0,
   'Explicit operator attestation supports correcting an inaccurate recorded test reason');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,
   array_replace($voidConfirmed,['studentId'=>(int)$voidCorrectedDateStudent['id'],
     'from'=>'2026-11-24'])),
   'TEST_ASSIGNMENT_DATE_HISTORY_CHANGED');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,
   array_replace($voidConfirmed,['studentId'=>(int)$voidEventStudent['id']])),
   'TEST_ASSIGNMENT_HAS_SERVICE_EVENTS');

 $voidInvoice=insertFixture('invoices',['agency_id'=>$voidAgency,'party_type'=>'student',
   'party_id'=>(int)$voidInvoiceStudent['id'],'title'=>'فاکتور سرویس آزمایشی',
   'amount'=>100000,'status'=>'open','issue_date'=>'2026-11-25']);
 insertFixture('student_service_debt_invoices',['agency_id'=>$voidAgency,
   'student_id'=>(int)$voidInvoiceStudent['id'],'academic_year'=>'1405-1406',
   'invoice_id'=>$voidInvoice,'service_id'=>(int)$voidService['id']]);
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,
   array_replace($voidConfirmed,['studentId'=>(int)$voidInvoiceStudent['id']])),
   'TEST_ASSIGNMENT_HAS_SERVICE_INVOICE');
 insertFixture('invoices',['agency_id'=>$voidAgency,'party_type'=>'student',
   'party_id'=>(int)$voidUnlinkedInvoiceStudent['id'],'title'=>'فاکتور بدون پیوند سرویس',
   'amount'=>75000,'status'=>'open','issue_date'=>'2026-11-25']);
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,
   array_replace($voidConfirmed,['studentId'=>(int)$voidUnlinkedInvoiceStudent['id']])),
   'TEST_ASSIGNMENT_HAS_UNLINKED_INVOICE');

 $p->prepare('INSERT INTO school_service_identity_periods
   (agency_id,service_id,student_id,driver_id,vehicle_id,effective_from,effective_to,
    service_state,recorded_by) VALUES(?,?,?,?,?, ?,NULL,\'active\',?)')
   ->execute([$voidAgency,(int)$voidService['id'],(int)$voidIdentityStudent['id'],
     (int)$voidDriver['id'],(int)$voidVehicle['id'],'2026-11-23',$uid]);
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,
   array_replace($voidConfirmed,['studentId'=>(int)$voidIdentityStudent['id']])),
   'TEST_ASSIGNMENT_HAS_IDENTITY_HISTORY');

 $voidPayrollMembers=[['serviceId'=>(int)$voidService['id'],
   'studentId'=>(int)$voidPayrollStudent['id'],'referenceEarned'=>600000,
   'activeDays'=>30,'serviceDays'=>30,'periodDiscount'=>0,'feeSource'=>'agreed','gross'=>600000]];
 $p->prepare('INSERT INTO payroll_authorized_gross
   (agency_id,period_from,period_to,driver_id,reference_share,members_json,evidence_reference)
   VALUES(?,?,?,?,?,?,?)')->execute([$voidAgency,'2026-12-01','2026-12-31',
     (int)$voidDriver['id'],600000,json_encode($voidPayrollMembers,JSON_THROW_ON_ERROR),
     'Synthetic void guard fixture']);
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::preview($uid,$voidAgency,
   array_replace($voidConfirmed,['studentId'=>(int)$voidPayrollStudent['id']])),
   'TEST_ASSIGNMENT_HAS_AUTHORIZED_PAYROLL');

 $voidApplied=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$voidAgency,
   $voidConfirmed+['requestKey'=>str_repeat('d',64),'confirmed'=>true,
     'previewFingerprint'=>$voidPreview['previewFingerprint']]);
 check($voidApplied['status']==='applied'&&$voidApplied['impact']['recordedServiceDays']===0&&
   $voidApplied['serviceSummaryRebuilt']===true,
   'Zero-day test assignment applies only after explicit preview and refreshes the service summary');
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=? AND student_id=?');
 $q->execute([(int)$voidService['id'],(int)$voidStudent['id']]);
 check((int)$q->fetchColumn()===0,'Void removes only the target current service membership');
 $q=$p->prepare('SELECT COUNT(*) FROM service_assignment_effective_dates
   WHERE agency_id=? AND service_id=? AND student_id=?');
 $q->execute([$voidAgency,(int)$voidService['id'],(int)$voidStudent['id']]);
 check((int)$q->fetchColumn()===0,'Void removes the test start from active effective-date history');
 $q=$p->prepare('SELECT effective_from,effective_to FROM service_assignment_effective_dates
   WHERE agency_id=? AND service_id=? AND student_id=?');
 $q->execute([$voidAgency,(int)$voidPriorService['id'],(int)$voidStudent['id']]);
 $priorVoidPeriod=$q->fetch(PDO::FETCH_ASSOC);
 check($priorVoidPeriod&&$priorVoidPeriod['effective_from']==='2026-10-01'&&
   $priorVoidPeriod['effective_to']==='2026-11-22',
   'Voiding the test membership preserves the closed prior service period');
 $q=$p->prepare('SELECT i.amount,p.amount FROM invoices i JOIN payments p ON p.invoice_id=i.id
   WHERE i.agency_id=? AND i.id=? AND p.id=?');
 $q->execute([$voidAgency,$priorVoidInvoice,$priorVoidPayment]);$priorLedger=$q->fetch(PDO::FETCH_NUM);
 check((float)$priorLedger[0]===250000.0&&(float)$priorLedger[1]===50000.0,
   'Prior-service invoice and receipt remain unchanged');
 $q=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=?');
 $q->execute([(int)$voidService['id']]);
 check((int)$q->fetchColumn()===7,'Void leaves all other service members assigned');
 $q=$p->prepare('SELECT service_id,student_id FROM school_service_change_events WHERE agency_id=? AND id=?');
 $q->execute([$voidAgency,(int)$voidApplied['id']]);$voidAudit=$q->fetch(PDO::FETCH_ASSOC);
 check($voidAudit&&(int)$voidAudit['service_id']===(int)$voidService['id']&&
   (int)$voidAudit['student_id']===(int)$voidStudent['id'],
   'Void retains a company-scoped audit event after the active assignment is removed');
 $q=$p->prepare('SELECT reason FROM service_assignment_date_audit
   WHERE agency_id=? AND service_id=? AND student_id=? ORDER BY id DESC LIMIT 1');
 $q->execute([$voidAgency,(int)$voidService['id'],(int)$voidStudent['id']]);
 check(str_contains((string)$q->fetchColumn(),'تخصیص آزمایشی'),
   'Assignment-date audit records the void reason and original start');
 $q=$p->prepare('SELECT monthly_fee FROM services WHERE agency_id=? AND id=?');
 $q->execute([$voidAgency,(int)$voidService['id']]);$voidServiceNet=(int)$q->fetchColumn();
 $expectedRemainingNet=(int)round(\ServiceYar\Domain\ServiceFinancialBasis::payableOfService(
   $p,$voidAgency,(int)$voidService['id'])['net_earned']);
 $remainingMemberCount=$p->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=?');
 $remainingMemberCount->execute([(int)$voidService['id']]);$remainingMemberCount=(int)$remainingMemberCount->fetchColumn();
 check($voidServiceNet===$expectedRemainingNet,
   'Current service summary is rebuilt from the canonical basis of remaining members (stored='.$voidServiceNet.
   ', expected='.$expectedRemainingNet.', gross='.
   \ServiceYar\Domain\ServiceFinancialBasis::grossOfService($p,$voidAgency,(int)$voidService['id']).
   ', members='.$remainingMemberCount.')');
 rejected(fn()=>\ServiceYar\Domain\SchoolServiceChangeCenter::proposeAdjustment($uid,$voidAgency,[
   'changeEventId'=>(int)$voidApplied['id'],'kind'=>'debt_correction','amountIrr'=>1,
   'evidence'=>'این رویداد روز خدمت ندارد'
 ]),'TEST_ASSIGNMENT_FINANCIAL_ADJUSTMENT_NOT_APPLICABLE');
 $voidReplay=\ServiceYar\Domain\SchoolServiceChangeCenter::apply($uid,$voidAgency,
   $voidConfirmed+['requestKey'=>str_repeat('d',64),'confirmed'=>true,
     'previewFingerprint'=>$voidPreview['previewFingerprint']]);
 check($voidReplay['alreadyApplied']===true&&$voidReplay['id']===$voidApplied['id'],
   'Retry with the same idempotency key cannot create a duplicate void event');
 $p->exec('ROLLBACK TO SAVEPOINT test_assignment_void_fixture');
 $p->exec('RELEASE SAVEPOINT test_assignment_void_fixture');

 require __DIR__.'/fixtures/student-distance-db-scenarios.inc';
 // Sepand student rows are matched by verified national code and an exact
 // tenant-local school; source student names and service/finance fields are
 // intentionally absent from the sample report.
 $freshNationalCode=static function()use($p):string{
  do{
   $body=(string)random_int(100000000,999999999);$sum=0;
   for($i=0;$i<9;$i++)$sum+=(int)$body[$i]*(10-$i);
   $remainder=$sum%11;$digit=$remainder<2?$remainder:11-$remainder;$code=$body.$digit;
   $query=$p->prepare('SELECT COUNT(*) FROM students WHERE national_code=?');$query->execute([$code]);
  }while((int)$query->fetchColumn()>0);
  return $code;
 };
 $existingSepandCode=$freshNationalCode();$newSepandCode=$freshNationalCode();
 $sepandAgencyCode='91'.str_pad((string)$a,9,'0',STR_PAD_LEFT);
 $p->prepare('UPDATE agencies SET sepand_national_id=? WHERE id=?')->execute([$sepandAgencyCode,$a]);
 $sepandSchool=D::save($uid,$a,'schools',['name'=>'مدرسه آزمون سپند','code'=>'QA-SCHOOL-'.$tag,'schoolType'=>'متوسطه','region'=>'1']);
 D::save($uid,$b,'schools',['name'=>'مدرسه آزمون سپند','code'=>'QA-SCHOOL-'.$tag,'schoolType'=>'متوسطه','region'=>'1']);
 D::save($uid,$a,'students',['schoolId'=>$sepandSchool['id'],'firstName'=>'دانش‌آموز','lastName'=>'آزمایش','nationalCode'=>$existingSepandCode,'grade'=>'۱','mobile'=>'09000000000']);
 $sepandRows=[
  ['line'=>2,'fields'=>['A'=>$existingSepandCode,'B'=>'۰۹۱۲۳۴۵۶۷۸۹','C'=>'نشانی تازه','D'=>'خانم','E'=>'۲','M'=>'QA-SCHOOL-'.$tag,'N'=>'مدرسه آزمون سپند']],
  ['line'=>3,'fields'=>['A'=>$newSepandCode,'B'=>'09123334455','D'=>'آقا','E'=>'۳','M'=>'QA-SCHOOL-'.$tag,'N'=>'مدرسه آزمون سپند','O'=>$sepandAgencyCode,'G'=>'driver data must not cause assignment']],
  ['line'=>4,'fields'=>['A'=>'1111111111','M'=>'QA-SCHOOL-'.$tag,'O'=>$sepandAgencyCode]],
 ];
 $planMethod=new ReflectionMethod(\ServiceYar\Domain\SepandStudentImport::class,'plan');$planMethod->setAccessible(true);
 $sepandPlan=$planMethod->invoke(null,$p,$sepandRows);
 check($sepandPlan['counts']['existingMatched']===1&&$sepandPlan['counts']['existingWouldUpdate']===1,'Sepand student import safely matches and prepares profile updates');
 check((int)$sepandPlan['actions'][0]['agencyId']===$a,'Existing student national-code match scopes repeated school identity when source company is blank');
 check($sepandPlan['counts']['newCreated']===1&&$sepandPlan['actions'][1]['kind']==='create','Missing student can be created only with one company and one school match');
 check($sepandPlan['counts']['invalidCode']===1&&$sepandPlan['counts']['skipped']===1,'Invalid Sepand national codes are reported and skipped');
 check(!array_key_exists('driverId',$sepandPlan['actions'][1]['values'])&&!array_key_exists('serviceId',$sepandPlan['actions'][1]['values']),'Sepand driver and service request columns never create student assignments');
 check($p->inTransaction(),'Change scenario retains outer rollback protection');
 if($ownFixtureTransaction)$p->rollBack();
 echo "Transport integration: $checks checks passed. All fixtures rolled back.\n";
}finally{if($p->inTransaction())$p->rollBack();}

