<?php
declare(strict_types=1);
namespace ServiceYar\Domain;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Support\Uuid;
final class DomainService {
 private const MAP=[
  'schools'=>['table'=>'schools','permission'=>'schools','fields'=>['name','code','school_type','manager_name','phone','address','latitude','longitude','region','is_active'],'search'=>['name','code','manager_name']],
  'students'=>['table'=>'students','permission'=>'students','fields'=>['school_id','first_name','last_name','national_code','grade','mobile','address','latitude','longitude','is_active'],'search'=>['first_name','last_name','national_code']],
  'drivers'=>['table'=>'drivers','permission'=>'drivers','fields'=>['first_name','last_name','national_code','mobile','gender','sepand_request_id','sepand_status','status','rating','vehicle_id','address','is_active'],'search'=>['first_name','last_name','national_code','mobile']],
  'vehicles'=>['table'=>'vehicles','permission'=>'drivers','fields'=>['plate','model','tariff_vehicle_class','capacity','owner_name','owner_national_code','vin','plate_part_1','plate_letter','plate_part_3','plate_iran','vehicle_type','vehicle_system','vehicle_trim','make_year','fuel_type','color','engine_number','chassis_number','insurance_number','sepand_status','is_active'],'search'=>['plate','model','owner_name']],
  'services'=>['table'=>'services','permission'=>'services','fields'=>['title','code','school_id','driver_id','capacity','status','start_address','end_address','pack_id','shift','monthly_fee','agreed_amount','fee_source','is_active'],'search'=>['title','code']],
  'packs'=>['table'=>'packs','permission'=>'services','fields'=>['title','status','capacity'],'search'=>['title']],
  'contracts'=>['table'=>'contracts','permission'=>'services','fields'=>['title','contract_no','party_type','party_id','start_date','end_date','amount','status'],'search'=>['title','contract_no']],
  'driver-work'=>['table'=>'driver_work','permission'=>'finance','fields'=>['driver_id','work_date','service_id','amount','amount_basis','status','note'],'search'=>['note']],
  'driver-payments'=>['table'=>'driver_payments','permission'=>'finance','fields'=>['driver_id','payment_date','amount','payment_type','reference_no','note'],'search'=>['reference_no','note']],
  'school-charges'=>['table'=>'school_charges','permission'=>'finance','fields'=>['school_id','title','amount','due_date','status'],'search'=>['title']],
  'service-charges'=>['table'=>'service_charges','permission'=>'finance','fields'=>['service_id','title','amount','due_date','status'],'search'=>['title']],
  'invoices'=>['table'=>'invoices','permission'=>'finance','fields'=>['title','party_type','party_id','amount','status','issue_date','due_date'],'search'=>['title']],
  'payments'=>['table'=>'payments','permission'=>'finance','fields'=>['invoice_id','amount','payment_date','method','reference_no','note'],'search'=>['reference_no','note']],
  'accounts'=>['table'=>'accounting_accounts','permission'=>'finance','fields'=>['code','title','bank_name','bank_account','iban','parent_id','is_active'],'search'=>['code','title','bank_name','bank_account','iban']],
  'accounting-documents'=>['table'=>'accounting_documents','permission'=>'finance','fields'=>['document_no','document_date','description','status','total_amount'],'search'=>['document_no','description']],
  'wallets'=>['table'=>'wallets','permission'=>'finance','fields'=>['owner_type','owner_id','balance'],'search'=>['owner_type']],
  'messages'=>['table'=>'messages','permission'=>'messages','fields'=>['channel','recipient_type','recipient_id','subject','body','status'],'search'=>['subject','body']],
  'driver-changes'=>['table'=>'driver_changes','permission'=>'services','fields'=>['service_id','old_driver_id','new_driver_id','status','reason'],'search'=>['reason']]
 ];
 private static function cfg(string $r): array {
  $extra=[
   'ledger'=>['table'=>'ledger_entries','permission'=>'finance','fields'=>['party_type','party_id','company_account_id','direction','amount','entry_date','method','reference_no','note'],'search'=>['reference_no','note']],
   'driver-ratings'=>['table'=>'driver_ratings','permission'=>'drivers','fields'=>['driver_id','score','note'],'search'=>['note']],
   'parent-reports'=>['table'=>'parent_reports','permission'=>'messages','fields'=>['student_id','subject','body','status','response'],'search'=>['subject','body']]
  ];
  $c=self::MAP[$r]??$extra[$r]??null;
  if(!$c)throw new AuthException(404,'ماژول مورد نظر پیدا نشد.','RESOURCE_NOT_FOUND');
  $fields=[
   'schools'=>['gender','shift','education_levels'],
   'students'=>['guardian_first_name','guardian_last_name','guardian_national_code','guardian_relation','father_name','gender','nationality','health_status','emergency_phone','return_address','academic_year','shift','service_status','monthly_fee','tariff_distance_km','tariff_vehicle_class','fee_source'],
   'drivers'=>['is_representative','bank_name','bank_account','iban'],
   'services'=>['pack_id','shift','monthly_fee','agreed_amount']
  ];
  $c['fields']=array_merge($c['fields'],$fields[$r]??[],isset($extra[$r])?['is_active']:[]);
  return $c;
 }
 private static function scope(int $uid,int $aid,string $permission): void { Authorization::requirePermission($uid,$permission.'.view'); Authorization::requireAgencyAccess($uid,$aid); }
 /**
  * Allowlisted, stable ordering: never concatenate user-provided SQL names.
  * The primary key guarantees consistent pagination for equal values.
  */
 private static function listOrdering(string $resource,array $query): string {
  $allowed=[
   'schools'=>['id','name','code','region','school_type'],
   'students'=>['id','first_name','last_name','national_code','monthly_fee','school_id','academic_year'],
   'drivers'=>['id','first_name','last_name','national_code','status','mobile'],
   'vehicles'=>['id','plate','model','capacity'],
   'services'=>['id','title','code','capacity','status'],
   'packs'=>['id','title','capacity','status'],
   'contracts'=>['id','title','start_date','end_date','amount','status'],
   'driver-work'=>['id','work_date','amount','status'],
   'driver-payments'=>['id','payment_date','amount'],
   'school-charges'=>['id','due_date','amount','title'],
   'service-charges'=>['id','due_date','amount','title'],
   'invoices'=>['id','title','issue_date','due_date','amount','status'],
   'payments'=>['id','payment_date','amount'],
   'accounts'=>['id','code','title'],
   'accounting-documents'=>['id','document_date','total_amount','status'],
   'wallets'=>['id','balance'],
   'messages'=>['id','status','subject'],
   'driver-changes'=>['id','status'],
   'ledger'=>['id','entry_date','amount','direction','method'],
   'driver-ratings'=>['id','score'],
   'parent-reports'=>['id','status','subject']
  ];
  $column=$query['sortBy']??'id';
  $direction=$query['sortDir']??'desc';
  if(!is_string($column)||!in_array($column,$allowed[$resource]??['id'],true)
     ||!is_string($direction)||!in_array(strtolower($direction),['asc','desc'],true)){
   throw new AuthException(422,'ستون یا جهت مرتب‌سازی معتبر نیست.','INVALID_SORT');
  }
  $dir=strtoupper($direction);
  // Prefix prevents ambiguity in subqueries, and the column was allowlisted.
  $table=self::cfg($resource)['table'];
  return $table.'.'.$column.' '.$dir.($column==='id'?'':', '.$table.'.id DESC');
 }
 /** Reconcile old service capacities without changing existing student assignments. */
 private static function refreshServiceCapacity(\PDO $pdo,int $aid,?int $serviceId=null): void {
  $sql="UPDATE services sv
    JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id AND d.is_active=1
    JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=sv.agency_id AND v.is_active=1
    SET sv.capacity=v.capacity
    WHERE sv.agency_id=:agency AND sv.is_active=1 AND sv.capacity<v.capacity";
  $params=['agency'=>$aid];
  if($serviceId!==null){$sql.=' AND sv.id=:service';$params['service']=$serviceId;}
  $pdo->prepare($sql)->execute($params);
 }
 /**
  * Resolve a plate against the shared vehicle registry without exposing tenant
  * ownership, drivers, or any other agency's private records.
  */
 public static function lookupVehicleByPlate(int $uid,int $aid,string $plate): array {
  self::scope($uid,$aid,'drivers');
  $plate=strtr(trim($plate),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','ي'=>'ی','ك'=>'ک']);
  $plate=preg_replace('/[\s\-\/ـ]+/u','',$plate)??'';
  $plate=str_replace('ایران','',$plate);
  if(!preg_match('/^[0-9]{2}[آ-یA-Za-z][0-9]{5}$/u',$plate))
   throw new AuthException(422,'پلاک ایران را با تمام بخش‌ها وارد کنید.','INVALID_PLATE');
  $pdo=Connection::get();
  $expr='plate';
  foreach([' ','-','/','ـ','ایران',"\t"] as $separator)$expr='REPLACE('.$expr.','.$pdo->quote($separator).", '')";
  foreach(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'] as $i=>$digit)
   $expr='REPLACE('.$expr.','.$pdo->quote($digit).','.$pdo->quote((string)($i%10)).')';
  $expr="REPLACE(REPLACE($expr,'ي','ی'),'ك','ک')";
  $stmt=$pdo->prepare("SELECT agency_id,plate,model,tariff_vehicle_class,capacity,vin,vehicle_type,vehicle_system,vehicle_trim,make_year,fuel_type,color,engine_number,chassis_number,insurance_number,sepand_status FROM vehicles WHERE $expr=:plate ORDER BY (agency_id=:agency) DESC, (sepand_status='approved') DESC, id DESC LIMIT 1");
  $stmt->execute(['plate'=>$plate,'agency'=>$aid]);
  $record=$stmt->fetch(\PDO::FETCH_ASSOC);
  if(!$record)return ['found'=>false,'plate'=>$plate];
  $sameAgency=(int)$record['agency_id']===$aid;
  unset($record['agency_id']);
  return ['found'=>true,'plate'=>$plate,'source'=>$sameAgency?'current_agency':'shared_registry','vehicle'=>$record];
 }
 /**
  * Search vehicle plate references across Sepand imports and agency records.
  * Only non-sensitive vehicle descriptors leave the source agency. The caller
  * may link only its own vehicle; foreign ones must be registered locally.
  */
 public static function searchVehicleRegistry(int $uid,int $aid,string $query,array $segments=[]): array {
  Authorization::requirePermission($uid,'drivers.view');
  Authorization::requireAgencyAccess($uid,$aid);
  $term=strtr(trim($query),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','ي'=>'ی','ك'=>'ک']);
  $term=preg_replace('/[\s\-\/ـ]+/u','',$term)??'';
  $pattern=[];$any=false;
  foreach(['plateFirst'=>2,'plateLetter'=>1,'plateMiddle'=>3,'plateRegion'=>2] as $field=>$length){
   $raw=$segments[$field]??'';
   if(!is_string($raw))throw new AuthException(422,'بخش پلاک نامعتبر است.','INVALID_PLATE_FILTER');
   $raw=strtr(trim($raw),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','ي'=>'ی','ك'=>'ک']);
   if($raw!==''&&!preg_match($field==='plateLetter'?'/^[آ-یA-Za-z]$/u':'/^[0-9]{1,'.$length.'}$/D',$raw))throw new AuthException(422,'بخش پلاک نامعتبر است.','INVALID_PLATE_FILTER');
   $any=$any||$raw!=='';
   $pattern[]=$field==='plateLetter'?($raw?:'[آ-یA-Za-z]'):$raw.'[0-9]{'.($length-strlen($raw)).'}';
  }
  if(!$any&&(mb_strlen($term)<2||mb_strlen($term)>24))return [];
  $pdo=Connection::get();
  $expr='plate';
  foreach([' ','-','/','ـ','ایران',"\t"] as $sep)$expr='REPLACE('.$expr.','.$pdo->quote($sep).", '')";
  foreach(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'] as $i=>$digit)
   $expr='REPLACE('.$expr.','.$pdo->quote($digit).','.$pdo->quote((string)($i%10)).')';
  $expr="REPLACE(REPLACE($expr,'ي','ی'),'ك','ک')";
  $condition=$any?"$expr REGEXP :q":"$expr LIKE :q";
  $q=$pdo->prepare("SELECT id,agency_id,plate,model,vehicle_trim,vehicle_type,tariff_vehicle_class,capacity
    FROM vehicles WHERE is_active=1 AND $condition
    ORDER BY (agency_id=:agency) DESC,id DESC LIMIT 80");
  $q->execute(['q'=>$any?'^'.implode('',$pattern).'$':'%'.addcslashes($term,'%_\\').'%','agency'=>$aid]);
  $out=[];$seen=[];
  while($row=$q->fetch(\PDO::FETCH_ASSOC)){
   $normalized=preg_replace('/[\s\-\/ـ]+/u','',strtr((string)$row['plate'],['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']))??'';
   if(isset($seen[$normalized]))continue;
   $seen[$normalized]=true;
   $local=(int)$row['agency_id']===$aid;
   $out[]=['id'=>$local?(int)$row['id']:null,'plate'=>$row['plate'],
    'model'=>$row['vehicle_trim']?:$row['model'],'vehicleType'=>$row['vehicle_type'],
    'tariffVehicleClass'=>$row['tariff_vehicle_class'],'capacity'=>$row['capacity'],
    'inCurrentAgency'=>$local,'source'=>$local?'company':'shared_registry'];
   if(count($out)>=25)break;
  }
  return $out;
 }
 /** Enforce non-duplicate plates for manual API registration, not Sepand's historical import reconciliation. */
 public static function createVehicleFromForm(int $uid,int $aid,array $body): array {
  self::assertNewVehiclePlate($uid,$aid,(string)($body['plate']??''));
  return self::save($uid,$aid,'vehicles',$body);
 }
 private static function assertNewVehiclePlate(int $uid,int $aid,string $plate): void {
  try{$duplicate=self::lookupVehicleByPlate($uid,$aid,$plate);}
  catch(AuthException $e){if($e->codeName!=='INVALID_PLATE')throw $e;return;}
  if(($duplicate['found']??false)&&($duplicate['source']??'')==='current_agency')
   throw new AuthException(409,'این پلاک قبلاً در شرکت شما ثبت شده است؛ خودروی موجود را ویرایش کنید.','DUPLICATE_VEHICLE_PLATE');
 }
 /** Only report existence until the operator explicitly confirms import. */
 public static function ownerDriverExists(int $uid,int $aid,string $code): array {
  self::scope($uid,$aid,'drivers');
  $code=self::normalizeOwnerCode($code);
  $stmt=Connection::get()->prepare('SELECT agency_id FROM drivers WHERE national_code=? ORDER BY (agency_id=?) DESC,id DESC LIMIT 1');
  $stmt->execute([$code,$aid]);$agency=$stmt->fetchColumn();
  return ['found'=>$agency!==false,'inCurrentAgency'=>$agency!==false&&(int)$agency===$aid];
 }
 private static function normalizeOwnerCode(string $code): string {
  $code=strtr(trim($code),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
  if(!preg_match('/^[0-9]{10}$/D',$code))throw new AuthException(422,'کد ملی مالک باید ۱۰ رقم باشد.','INVALID_OWNER_NATIONAL_CODE');
  $sum=0;for($i=0;$i<9;$i++)$sum+=(int)$code[$i]*(10-$i);
  $remainder=$sum%11;$check=$remainder<2?$remainder:11-$remainder;
  if((int)$code[9]!==$check||preg_match('/^([0-9])\1{9}$/',$code))throw new AuthException(422,'کد ملی مالک معتبر نیست.','INVALID_OWNER_NATIONAL_CODE');
  return $code;
 }
 /** Minimal preview after an explicit operator confirmation; no banking data. */
 public static function ownerDriverPreview(int $uid,int $aid,string $code): array {
  self::scope($uid,$aid,'drivers');
  $code=self::normalizeOwnerCode($code);
  $stmt=Connection::get()->prepare('SELECT agency_id,first_name,last_name,mobile,gender FROM drivers WHERE national_code=? ORDER BY (agency_id=?) DESC,id DESC LIMIT 1');
  $stmt->execute([$code,$aid]);$driver=$stmt->fetch(\PDO::FETCH_ASSOC);
  if(!$driver)return ['found'=>false];
  return ['found'=>true,'inCurrentAgency'=>(int)$driver['agency_id']===$aid,
    'firstName'=>$driver['first_name'],'lastName'=>$driver['last_name'],
    'mobile'=>$driver['mobile'],'gender'=>$driver['gender']];
 }
 /** Atomic tenant-local vehicle registration and optional owner-driver link. */
 public static function createVehicleWithOwnerDriver(int $uid,int $aid,array $body): array {
  Authorization::requirePermission($uid,'drivers.manage');
  Authorization::requireAgencyAccess($uid,$aid);
  return OperationsService::transaction(function()use($uid,$aid,$body){
   $code=self::normalizeOwnerCode((string)($body['ownerNationalCode']??''));
   $import=($body['importOwnerDriver']??false)===true;
   $pdo=Connection::get();
   $source=null;
   if($import){
    $stmt=$pdo->prepare('SELECT id,agency_id,first_name,last_name,national_code,mobile,gender,address FROM drivers WHERE national_code=? ORDER BY (agency_id=?) DESC,id DESC LIMIT 1');
    $stmt->execute([$code,$aid]);$source=$stmt->fetch(\PDO::FETCH_ASSOC);
    if(!$source)throw new AuthException(409,'راننده‌ای با کد ملی واردشده پیدا نشد.','OWNER_DRIVER_NOT_FOUND');
   }
   self::assertNewVehiclePlate($uid,$aid,(string)($body['plate']??''));
   $vehicle=self::saveRecord($uid,$aid,'vehicles',$body);
   if(!$import)return ['vehicle'=>$vehicle,'driver'=>null,'imported'=>false];
   $driverData=['vehicleId'=>(int)$vehicle['id']];
   if((int)$source['agency_id']===$aid){
    // Protect active student services from reassignment of their driver's vehicle.
    $active=$pdo->prepare("SELECT COUNT(*) FROM services WHERE driver_id=? AND agency_id=? AND is_active=1 AND status='active'");
    $active->execute([(int)$source['id'],$aid]);
    if((int)$active->fetchColumn()>0)
     throw new AuthException(409,'این راننده سرویس فعال دارد. ابتدا تخصیص خودروی او را در بخش رانندگان و سرویس‌ها بررسی کنید.','DRIVER_HAS_ACTIVE_SERVICE');
    $driver=self::saveRecord($uid,$aid,'drivers',$driverData,(int)$source['id']);
    return ['vehicle'=>$vehicle,'driver'=>$driver,'imported'=>false,'linked'=>true];
   }
   $driverData+=['firstName'=>$source['first_name'],'lastName'=>$source['last_name'],
     'nationalCode'=>$code,'mobile'=>$source['mobile'],'gender'=>$source['gender'],
     'address'=>$source['address'],'status'=>'pending','sepandStatus'=>'unknown','isActive'=>1];
   $driver=self::saveRecord($uid,$aid,'drivers',$driverData);
   return ['vehicle'=>$vehicle,'driver'=>$driver,'imported'=>true,'linked'=>true];
  });
 }
 /** Minimal school directory for finance users, restricted to their authorized agency. */
 public static function ledgerSchoolOptions(int $uid,int $aid): array {
  self::scope($uid,$aid,'finance');
  $st=Connection::get()->prepare('SELECT id,name,is_active FROM schools WHERE agency_id=? ORDER BY name,id');
  $st->execute([$aid]);
  return $st->fetchAll(\PDO::FETCH_ASSOC);
 }
 public static function list(int $uid,int $aid,string $resource,array $q,bool $reportPlan=false): array {
  $c=self::cfg($resource); self::scope($uid,$aid,$c['permission']);
  if($resource==='services'&&!$reportPlan)self::refreshServiceCapacity(Connection::get(),$aid);
  $where='agency_id=:agency';$params=['agency'=>$aid];
  if($resource==='invoices'){
   $term=trim((string)($q['search']??''));
   $term=strtr($term,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','ي'=>'ی','ك'=>'ک']);
   if($term!==''){
    $pattern='%'.strtr($term,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    $where.=" AND (invoices.title LIKE :inv_title ESCAPE '!' OR CAST(invoices.id AS CHAR) LIKE :inv_id ESCAPE '!' OR (CASE invoices.party_type WHEN 'student' THEN (SELECT CONCAT_WS(' ',s.first_name,s.last_name) FROM students s WHERE s.id=invoices.party_id AND s.agency_id=invoices.agency_id) WHEN 'driver' THEN (SELECT CONCAT_WS(' ',d.first_name,d.last_name) FROM drivers d WHERE d.id=invoices.party_id AND d.agency_id=invoices.agency_id) WHEN 'school' THEN (SELECT s.name FROM schools s WHERE s.id=invoices.party_id AND s.agency_id=invoices.agency_id) WHEN 'agency' THEN (SELECT a.name FROM agencies a WHERE a.id=invoices.party_id AND a.id=invoices.agency_id) END) LIKE :inv_name ESCAPE '!' OR (SELECT c.contract_no FROM student_contract_invoices m JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id WHERE m.invoice_id=invoices.id AND m.agency_id=invoices.agency_id AND m.student_id=invoices.party_id AND invoices.party_type='student' LIMIT 1) LIKE :inv_contract ESCAPE '!')";
    foreach(['inv_title','inv_id','inv_name','inv_contract'] as $field)$params[$field]=$pattern;
   }
   $type=$q['partyType']??'';
   if($type!==''){if(!in_array($type,['student','driver','school','agency'],true))throw new AuthException(422,'نوع طرف حساب نامعتبر است.','VALIDATION_ERROR');$where.=' AND invoices.party_type=:inv_type';$params['inv_type']=$type;}
   $state=$q['paymentState']??'';
   if($state!==''){if(!in_array($state,['open','paid','partial','overdue','cancelled'],true))throw new AuthException(422,'وضعیت فاکتور نامعتبر است.','VALIDATION_ERROR');$where.=" AND (CASE WHEN invoices.status='cancelled' THEN 'cancelled' WHEN (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)>=invoices.amount THEN 'paid' WHEN (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)>0 THEN 'partial' WHEN invoices.due_date<CURRENT_DATE() THEN 'overdue' ELSE 'open' END)=:inv_state";$params['inv_state']=$state;}
   foreach(['dateFrom'=>'>=','dateTo'=>'<='] as $field=>$op){$value=$q[$field]??'';if($value==='')continue;if(!is_string($value)||!OperationsService::validDate($value))throw new AuthException(422,'تاریخ نامعتبر است.','VALIDATION_ERROR');$where.=" AND invoices.issue_date $op :$field";$params[$field]=$value;}
   foreach(['amountMin'=>'>=','amountMax'=>'<='] as $field=>$op){$value=$q[$field]??'';if($value==='')continue;if(!is_scalar($value)||!is_numeric($value)||(float)$value<0)throw new AuthException(422,'مبلغ نامعتبر است.','VALIDATION_ERROR');$where.=" AND invoices.amount $op :$field";$params[$field]=$value;}
   if(($q['contractOnly']??'')==='1')$where.=" AND (SELECT c.contract_no FROM student_contract_invoices m JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id WHERE m.invoice_id=invoices.id AND m.agency_id=invoices.agency_id AND m.student_id=invoices.party_id AND invoices.party_type='student' LIMIT 1) IS NOT NULL";
   if(($q['remainingOnly']??'')==='1')$where.=" AND (CASE WHEN invoices.status='cancelled' THEN 0 ELSE GREATEST(0,invoices.amount-(SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)) END)>0";
  }elseif($resource==='services'){
   [$clauses,$serviceParams]=self::serviceFilters($q,$uid);
   foreach($clauses as $clause)$where.=' AND '.$clause;
   $params+=$serviceParams;
  }elseif($resource==='students'&&!empty($q['eligibleServiceId'])&&is_string($q['search']??null)){
   $term=preg_replace('/[\s\x{200c}\x{200d}]+/u','',strtr($q['search'],['ي'=>'ی','ى'=>'ی','ك'=>'ک']));
   if($term!==null&&$term!==''){
    $where.=" AND (REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(CONCAT_WS('',first_name,last_name),'ي','ی'),'ى','ی'),'ك','ک'),' ',''),'‌',''),'‍','') LIKE :member_name ESCAPE '!' OR national_code LIKE :member_code ESCAPE '!')";
    $params['member_name']=$params['member_code']='%'.strtr($term,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
   }
  }elseif($resource==='students'){
  }elseif(isset($q['search'])&&trim((string)$q['search'])!==''){ $parts=[];foreach($c['search'] as $i=>$f){if($resource==='vehicles'&&$f==='owner_name'&&!in_array('owner_name',thisColumns('vehicles',Connection::get()),true))continue;$k='s'.$i;$parts[]="$f LIKE :$k";$params[$k]='%'.trim((string)$q['search']).'%';}if(in_array($resource,['students','drivers'],true)){$parts[]="CONCAT(first_name,' ',last_name) LIKE :full_name";$params['full_name']='%'.trim((string)$q['search']).'%';}$where.=' AND ('.implode(' OR ',$parts).')';}
  foreach($resource==='services'?[]:['schoolId'=>'school_id','driverId'=>'driver_id','packId'=>'pack_id','status'=>'status','serviceStatus'=>'service_status','academicYear'=>'academic_year','schoolType'=>'school_type','active'=>'is_active','mobile'=>'mobile'] as $key=>$column){
   if(isset($q[$key]) && $q[$key]!=='' && in_array($column,$c['fields'],true)){$where.=" AND $column=:filter_$column";$params['filter_'.$column]=(string)$q[$key];}
  }
  if($resource==='students'){
   $term=$q['search']??'';
   if(!is_string($term)||mb_strlen($term)>200)throw new AuthException(422,'عبارت جست‌وجو نامعتبر است.','VALIDATION_ERROR');
   $term=preg_replace('/[\s\x{200c}\x{200d}]+/u','',strtr(trim($term),['ي'=>'ی','ى'=>'ی','ك'=>'ک','۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']));
   if($term!==''){
    $normalize=static fn($sql)=>"REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($sql,'ي','ی'),'ى','ی'),'ك','ک'),' ',''),'‌','')";
    $parts=[];$expressions=["CONCAT_WS('',students.first_name,students.last_name)",'students.national_code','students.mobile',"(SELECT sc.name FROM schools sc WHERE sc.id=students.school_id AND sc.agency_id=students.agency_id LIMIT 1)","(SELECT GROUP_CONCAT(CONCAT_WS('',d.first_name,d.last_name)) FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=students.agency_id JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=students.agency_id WHERE ss.student_id=students.id AND sv.is_active=1)"];
    foreach($expressions as $i=>$expr){$key='student_quick_'.$i;$parts[]=$normalize($expr)." LIKE :$key ESCAPE '!'";$params[$key]='%'.strtr($term,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';}
    $where.=' AND ('.implode(' OR ',$parts).')';
   }
   foreach(['grade'=>'grade','vehicleClass'=>'tariff_vehicle_class'] as $field=>$column){
    $value=$q[$field]??'';if($value==='')continue;
    if(!is_string($value)||mb_strlen($value)>50)throw new AuthException(422,'فیلتر دانش‌آموز نامعتبر است.','VALIDATION_ERROR');
    $where.=" AND students.$column=:$field";$params[$field]=$value;
   }
   $region=$q['region']??'';
   if($region!==''){if(!is_string($region)||mb_strlen($region)>100)throw new AuthException(422,'ناحیه نامعتبر است.','VALIDATION_ERROR');$where.=" AND EXISTS(SELECT 1 FROM schools sc WHERE sc.id=students.school_id AND sc.agency_id=students.agency_id AND sc.region=:student_region)";$params['student_region']=$region;}
   if(isset($q['distanceMin'],$q['distanceMax'])&&$q['distanceMin']!==''&&$q['distanceMax']!==''&&(float)$q['distanceMin']>(float)$q['distanceMax'])throw new AuthException(422,'حداقل مسافت نباید بیشتر از حداکثر باشد.','VALIDATION_ERROR');
   $contractState=$q['studentContractState']??'';
   if(!is_string($contractState)||!in_array($contractState,['','has_contract','no_contract'],true))
    throw new AuthException(422,'وضعیت قرارداد دانش‌آموز نامعتبر است.','VALIDATION_ERROR');
   if($contractState!=='')$where.=" AND ".($contractState==='no_contract'?'NOT ':'').self::studentHasContractSql();
   $paymentState=$q['studentPaymentState']??'';
   if(!is_string($paymentState)||!in_array($paymentState,['','debt','credit','settled','unbilled'],true))
    throw new AuthException(422,'وضعیت پرداخت دانش‌آموز نامعتبر است.','VALIDATION_ERROR');
   if($paymentState!==''){
    $invoiced=self::studentInvoiceTotalSql();$received=self::studentPaidTotalSql();
    $net="ROUND(($invoiced)-($received),2)";
    $condition=match($paymentState){
     'debt'=>"$net>0",
      'credit'=>"($invoiced)>0 AND $net<0",
     'settled'=>"$net=0 AND ($invoiced)>0",
      'unbilled'=>"($invoiced)<=0"
    };
    $where.=" AND ($condition)";
   }
   foreach(['studentName','nationalCode'] as $field){
    $term=$q[$field]??'';if(!is_string($term)||trim($term)==='')continue;
    $term=strtr(trim($term),['ي'=>'ی','ى'=>'ی','ك'=>'ک','۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    $term=preg_replace('/[\s\x{200c}\x{200d}]+/u','',$term);
    $column=$field==='studentName'?"REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(CONCAT_WS('',students.first_name,students.last_name),'ي','ی'),'ى','ی'),'ك','ک'),' ',''),'‌','')":"students.national_code";
    $where.=" AND $column LIKE :$field ESCAPE '!'";
    $params[$field]='%'.strtr($term,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
   }
   foreach(['distanceMin'=>'>=','distanceMax'=>'<='] as $field=>$op){
    $value=$q[$field]??'';if($value==='')continue;
    if(!is_scalar($value)||!is_numeric($value)||(float)$value<0||(float)$value>1000)throw new AuthException(422,'مسافت فیلتر نامعتبر است.','VALIDATION_ERROR');
    $where.=" AND students.tariff_distance_km $op :$field";$params[$field]=$value;
   }
  }
  if($resource==='vehicles'){
   $driverSearch=trim((string)($q['driverSearch']??''));
   $driverSearch=preg_replace('/[\s\x{200c}\x{200d}]+/u',' ',$driverSearch)??$driverSearch;
   $driverSearch=strtr($driverSearch,['ي'=>'ی','ك'=>'ک']);
   if($driverSearch!==''){
    $where.=" AND EXISTS (SELECT 1 FROM drivers vd WHERE vd.vehicle_id=vehicles.id AND vd.agency_id=vehicles.agency_id AND REPLACE(REPLACE(CONCAT_WS(' ',vd.first_name,vd.last_name),'ي','ی'),'ك','ک') LIKE :vehicle_driver_name)";
    $params['vehicle_driver_name']='%'.$driverSearch.'%';
   }
   $parts=['plateFirst'=>2,'plateLetter'=>1,'plateMiddle'=>3,'plateRegion'=>2];
   $patterns=[];$any=false;
   foreach($parts as $field=>$length){
    $raw=(string)($q[$field]??'');
    $raw=strtr($raw,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','ي'=>'ی','ك'=>'ک']);
    $raw=trim($raw);
    if($raw!=='' && ($field==='plateLetter'? !preg_match('/^[آ-یA-Za-z]$/u',$raw) : !preg_match('/^[0-9]{1,'.$length.'}$/',$raw)))
     throw new AuthException(422,'بخش‌های پلاک ایران را به‌درستی وارد کنید.','INVALID_PLATE_FILTER');
    if($raw!=='')$any=true;
    $patterns[]=$raw!==''?preg_quote($raw,'/').($field==='plateLetter'?'':'[0-9]{0,'.($length-strlen($raw)).'}'):($field==='plateLetter'?'[آ-یA-Za-z]':'[0-9]{'.$length.'}');
   }
   if($any){
    $normalized='vehicles.plate';
    foreach([' ','-','/','ـ','ایران',chr(9)] as $separator)$normalized='REPLACE('.$normalized.",'".str_replace("'","''",$separator)."','')";
    foreach(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'] as $i=>$digit)$normalized='REPLACE('.$normalized.",'".$digit."','".($i%10)."')";
    $normalized="REPLACE(REPLACE($normalized,'ي','ی'),'ك','ک')";
    $where.=" AND $normalized REGEXP :vehicle_plate_pattern";
    $params['vehicle_plate_pattern']='^'.implode('',$patterns).'$';
   }
  }
  if($resource==='ledger'){
   // A school filter covers direct school transactions and its student parties.
   // Driver/company transactions are not attributed without a documented link.
   $schoolId=$q['schoolId']??'';
   if($schoolId!==''){
    if((!is_string($schoolId)&&!is_int($schoolId))||!preg_match('/^[1-9][0-9]*$/D',(string)$schoolId)||filter_var($schoolId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false)
     throw new AuthException(422,'شناسه مدرسه معتبر نیست.','VALIDATION_ERROR');
    $school=Connection::get()->prepare('SELECT id FROM schools WHERE id=? AND agency_id=?');
    $school->execute([(int)$schoolId,$aid]);
    if(!$school->fetchColumn())throw new AuthException(404,'مدرسه در شرکت انتخاب‌شده یافت نشد.','SCHOOL_NOT_FOUND');
    $where.=" AND ((ledger_entries.party_type='school' AND ledger_entries.party_id=:ledger_school_direct)
      OR (ledger_entries.party_type='student' AND EXISTS(SELECT 1 FROM students ls
       WHERE ls.id=ledger_entries.party_id AND ls.agency_id=ledger_entries.agency_id AND ls.school_id=:ledger_school_student)))";
    $params['ledger_school_direct']=(int)$schoolId;
    $params['ledger_school_student']=(int)$schoolId;
   }
   $types=['student','driver','school','agency'];
   $partyType=$q['partyType']??'';
   if($partyType!==''&&(!is_string($partyType)||!in_array($partyType,$types,true)))
    throw new AuthException(422,'نوع طرف حساب معتبر نیست.','VALIDATION_ERROR');
   if($partyType!==''){$where.=' AND party_type=:ledger_party_type';$params['ledger_party_type']=$partyType;}
   $direction=$q['direction']??'';
   if($direction!==''&&(!is_string($direction)||!in_array($direction,['receipt','payment'],true)))
    throw new AuthException(422,'نوع عملیات معتبر نیست.','VALIDATION_ERROR');
   if($direction!==''){$where.=' AND direction=:ledger_direction';$params['ledger_direction']=$direction;}
   $method=$q['method']??'';
   if($method!==''&&(!is_string($method)||!preg_match('/^[a-z][a-z0-9_]{1,39}$/D',$method)))
    throw new AuthException(422,'روش پرداخت معتبر نیست.','VALIDATION_ERROR');
   if($method!==''){$where.=' AND method=:ledger_method';$params['ledger_method']=$method;}
   foreach(['dateFrom'=>'>=','dateTo'=>'<='] as $name=>$operator){
    $date=$q[$name]??'';
    if($date==='')continue;
    if(!is_string($date)||!OperationsService::validDate($date))
     throw new AuthException(422,'تاریخ دریافت یا پرداخت معتبر نیست.','VALIDATION_ERROR');
    $where.=" AND entry_date $operator :ledger_$name";$params['ledger_'.$name]=$date;
   }
   if(isset($params['ledger_dateFrom'],$params['ledger_dateTo'])&&$params['ledger_dateFrom']>$params['ledger_dateTo'])
    throw new AuthException(422,'تاریخ شروع باید قبل از تاریخ پایان باشد.','VALIDATION_ERROR');
   foreach(['amountMin'=>'>=','amountMax'=>'<='] as $name=>$operator){
    $amount=$q[$name]??'';
    if($amount==='')continue;
    if(!is_scalar($amount)||!is_numeric((string)$amount)||(float)$amount<0)
     throw new AuthException(422,'محدوده مبلغ معتبر نیست.','VALIDATION_ERROR');
    $where.=" AND amount $operator :ledger_$name";$params['ledger_'.$name]=(string)$amount;
   }
   if(isset($params['ledger_amountMin'],$params['ledger_amountMax'])&&(float)$params['ledger_amountMin']>(float)$params['ledger_amountMax'])
    throw new AuthException(422,'حداقل مبلغ نمی‌تواند بیشتر از حداکثر باشد.','VALIDATION_ERROR');
   $partySearch=$q['partySearch']??'';
   if($partySearch!==''&&(!is_string($partySearch)||mb_strlen($partySearch)>200))
    throw new AuthException(422,'عبارت جست‌وجوی طرف حساب معتبر نیست.','VALIDATION_ERROR');
   if(is_string($partySearch)&&trim($partySearch)!==''){
    $normalized=preg_replace('/[\\s\\x{200c}\\x{200d}]+/u','',strtr(trim($partySearch),['ي'=>'ی','ى'=>'ی','ك'=>'ک']));
    $pattern='%'.strtr($normalized??'',['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    $where.=" AND (
     (party_type='student' AND EXISTS(SELECT 1 FROM students ls WHERE ls.id=ledger_entries.party_id AND ls.agency_id=ledger_entries.agency_id AND REPLACE(REPLACE(REPLACE(REPLACE(CONCAT_WS('',ls.first_name,ls.last_name),'ي','ی'),'ك','ک'),' ',''),'‌','') LIKE :ledger_student_name ESCAPE '!'))
     OR (party_type='driver' AND EXISTS(SELECT 1 FROM drivers ld WHERE ld.id=ledger_entries.party_id AND ld.agency_id=ledger_entries.agency_id AND REPLACE(REPLACE(REPLACE(REPLACE(CONCAT_WS('',ld.first_name,ld.last_name),'ي','ی'),'ك','ک'),' ',''),'‌','') LIKE :ledger_driver_name ESCAPE '!'))
     OR (party_type='school' AND EXISTS(SELECT 1 FROM schools lsc WHERE lsc.id=ledger_entries.party_id AND lsc.agency_id=ledger_entries.agency_id AND REPLACE(REPLACE(REPLACE(lsc.name,'ي','ی'),'ك','ک'),' ','') LIKE :ledger_school_name ESCAPE '!'))
     OR (party_type='agency' AND EXISTS(SELECT 1 FROM agencies la WHERE la.id=ledger_entries.party_id AND la.id=ledger_entries.agency_id AND REPLACE(REPLACE(REPLACE(la.name,'ي','ی'),'ك','ک'),' ','') LIKE :ledger_agency_name ESCAPE '!'))
    )";
    foreach(['student','driver','school','agency'] as $type)$params['ledger_'.$type.'_name']=$pattern;
   }
  }
  if($resource==='driver-work'){
   [$workWhere,$workParams]=self::workDateFilters($q);
   foreach($workWhere as $clause)$where.=' AND '.$clause;
   $params+=$workParams;
  }
  if($resource==='students' && ($q['unassigned']??'')==='1')$where.=' AND NOT EXISTS (SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id WHERE ss.student_id=students.id AND sv.agency_id=students.agency_id AND sv.is_active=1)';
  if($resource==='students'&&!empty($q['eligibleServiceId'])){self::get($uid,$aid,'services',(int)$q['eligibleServiceId']);$where.=" AND students.service_status<>'cancelled' AND EXISTS(SELECT 1 FROM services sv LEFT JOIN service_schools ss ON ss.service_id=sv.id WHERE sv.id=:eligible_service AND sv.agency_id=students.agency_id AND (sv.school_id=students.school_id OR ss.school_id=students.school_id))";$params['eligible_service']=(int)$q['eligibleServiceId'];}
  $limit=min(max((int)($q['limit']??50),1),200);$page=max((int)($q['page']??1),1);$off=($page-1)*$limit;
  $pdo=Connection::get();
  if($resource==='ledger'&&!in_array('company_account_id',thisColumns('ledger_entries',$pdo),true))throw new AuthException(503,'ساختار حساب‌های شرکت به‌روزرسانی نشده است؛ مهاجرت دیتابیس 0031 باید اجرا شود.','FINANCE_SCHEMA_UPDATE_REQUIRED');if(!$reportPlan){$count=$pdo->prepare("SELECT COUNT(*) FROM {$c['table']} WHERE $where");$count->execute($params);}
  if($reportPlan&&$resource!=='ledger')return ['table'=>$c['table'],'where'=>$where,'params'=>$params];
  $select='*';
  if($resource==='invoices')$select="invoices.*, CASE invoices.party_type WHEN 'student' THEN (SELECT CONCAT_WS(' ',s.first_name,s.last_name) FROM students s WHERE s.id=invoices.party_id AND s.agency_id=invoices.agency_id) WHEN 'driver' THEN (SELECT CONCAT_WS(' ',d.first_name,d.last_name) FROM drivers d WHERE d.id=invoices.party_id AND d.agency_id=invoices.agency_id) WHEN 'school' THEN (SELECT s.name FROM schools s WHERE s.id=invoices.party_id AND s.agency_id=invoices.agency_id) WHEN 'agency' THEN (SELECT a.name FROM agencies a WHERE a.id=invoices.party_id AND a.id=invoices.agency_id) END AS party_name, CASE invoices.party_type WHEN 'student' THEN (SELECT sc.name FROM students s JOIN schools sc ON sc.id=s.school_id AND sc.agency_id=s.agency_id WHERE s.id=invoices.party_id AND s.agency_id=invoices.agency_id) WHEN 'driver' THEN (SELECT v.plate FROM drivers d JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id WHERE d.id=invoices.party_id AND d.agency_id=invoices.agency_id) END AS party_meta, (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id) AS paid_amount, CASE WHEN invoices.status='cancelled' THEN 0 ELSE GREATEST(0,invoices.amount-(SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)) END AS remaining_amount, CASE WHEN invoices.status='cancelled' THEN 'cancelled' WHEN (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)>=invoices.amount THEN 'paid' WHEN (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)>0 THEN 'partial' WHEN invoices.due_date<CURRENT_DATE() THEN 'overdue' ELSE 'open' END AS display_status, (SELECT c.contract_no FROM student_contract_invoices m JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id WHERE m.invoice_id=invoices.id AND m.agency_id=invoices.agency_id AND m.student_id=invoices.party_id AND invoices.party_type='student' LIMIT 1) AS contract_no";
  if($resource==='ledger')$select="ledger_entries.*,
   CASE ledger_entries.party_type
    WHEN 'student' THEN (SELECT CONCAT_WS(' ',s.first_name,s.last_name) FROM students s WHERE s.id=ledger_entries.party_id AND s.agency_id=ledger_entries.agency_id)
    WHEN 'driver' THEN (SELECT CONCAT_WS(' ',d.first_name,d.last_name) FROM drivers d WHERE d.id=ledger_entries.party_id AND d.agency_id=ledger_entries.agency_id)
    WHEN 'school' THEN (SELECT sc.name FROM schools sc WHERE sc.id=ledger_entries.party_id AND sc.agency_id=ledger_entries.agency_id)
    WHEN 'agency' THEN (SELECT a.name FROM agencies a WHERE a.id=ledger_entries.party_id AND a.id=ledger_entries.agency_id)
   END AS party_name,
   (SELECT CONCAT_WS(' · ',a.code,a.title) FROM accounting_accounts a WHERE a.id=ledger_entries.company_account_id AND a.agency_id=ledger_entries.agency_id) AS company_account_name".
   (LedgerAcademicYearAttribution::schemaReady($pdo)?','.LedgerAcademicYearAttribution::expression('ledger_entries').' AS academic_year':'');
  if($resource==='services')$select="services.*,
   (SELECT COALESCE(SUM(st.monthly_fee),0) FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=services.agency_id AND st.is_active=1 WHERE ss.service_id=services.id) AS students_monthly_total,
    (SELECT COALESCE(SUM(st.driver_base_monthly),0) FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=services.agency_id AND st.is_active=1 WHERE ss.service_id=services.id) AS driver_base_monthly_total,
     (SELECT COALESCE(SUM(CASE WHEN st.fee_source='taxi' THEN 0 ELSE st.driver_base_monthly END),0) FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=services.agency_id AND st.is_active=1 WHERE ss.service_id=services.id) AS driver_deductible_monthly_total,
   (SELECT COALESCE(SUM(ROUND(COALESCE(st.monthly_fee,0) *
     ".ServiceFinancialBasis::monthsSql('st.grade','sc.education_levels','sc.school_type').",0)),0)
    FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=services.agency_id
    LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
    WHERE ss.service_id=services.id) AS students_annual_total,
   (SELECT COUNT(*) FROM service_students ss WHERE ss.service_id=services.id) AS student_count";
  if($resource==='vehicles')$select="vehicles.*, (SELECT GROUP_CONCAT(CONCAT_WS(' ',vd.first_name,vd.last_name) ORDER BY vd.id DESC SEPARATOR '، ') FROM drivers vd WHERE vd.vehicle_id=vehicles.id AND vd.agency_id=vehicles.agency_id AND vd.is_active=1) AS driver_name, COALESCE(NULLIF(TRIM(vehicles.owner_name),''),(SELECT NULLIF(TRIM(CONCAT_WS(' ',vd.first_name,vd.last_name)),'') FROM drivers vd WHERE vd.vehicle_id=vehicles.id AND vd.agency_id=vehicles.agency_id AND vd.is_active=1 ORDER BY vd.id DESC LIMIT 1)) AS effective_owner_name";
  if($resource==='students')$select="students.*, ".self::studentHasContractSql()." AS has_contract,
   ".self::studentAnnualMonthsSql()." AS annual_months,
   ".self::studentAnnualFeeSql()." AS annual_fee, ".self::studentContractAmountSql()." AS contract_amount,
   (SELECT sv.id FROM service_students ss JOIN services sv ON sv.id=ss.service_id WHERE ss.student_id=students.id AND sv.agency_id=students.agency_id AND sv.is_active=1 AND sv.status<>'cancelled' ORDER BY sv.id LIMIT 1) AS assigned_service_id,
   (SELECT CONCAT(d.first_name,' ',d.last_name) FROM service_students ss JOIN services sv ON sv.id=ss.service_id JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=students.agency_id WHERE ss.student_id=students.id AND sv.agency_id=students.agency_id AND sv.is_active=1 LIMIT 1) driver_name,
   (SELECT CONCAT(d.first_name,' ',d.last_name) FROM school_service_import_fees f JOIN drivers d ON d.id=f.driver_id AND d.agency_id=f.agency_id
    WHERE f.agency_id=students.agency_id AND f.student_national_code=students.national_code AND f.period='Mehr'
      AND f.academic_year=COALESCE(NULLIF(REPLACE(students.academic_year,'/','-'),''),'1405-1406') LIMIT 1) mehr_driver_name,
   (SELECT f.driver_id FROM school_service_import_fees f
    WHERE f.agency_id=students.agency_id AND f.student_national_code=students.national_code AND f.period='Mehr'
      AND f.academic_year=COALESCE(NULLIF(REPLACE(students.academic_year,'/','-'),''),'1405-1406') LIMIT 1) mehr_driver_id,
   ".self::studentInvoiceTotalSql()." invoice_total,
   ".self::studentPaidTotalSql()." paid_total";
  $ordering=self::listOrdering($resource,$q);
  // Internal trusted report plan: use the very same tenant and directory
  // predicates, but do not refresh capacities, paginate or hydrate in PHP.
  if($reportPlan)return ['table'=>$c['table'],'where'=>$where,'params'=>$params,'select'=>$select,'ordering'=>$ordering];
  $s=$pdo->prepare("SELECT $select FROM {$c['table']} WHERE $where ORDER BY $ordering LIMIT $limit OFFSET $off");$s->execute($params);
   $total=(int)$count->fetchColumn();$items=$s->fetchAll();if($resource==='invoices'){
   // Issued invoice.amount is immutable. A separate, signed change-class
   // memo is included in effective tuition/remaining due (by invoice year).
   $adjustments=[];
   if(VehicleClassSchema::exists($pdo)&&$items){
    $ids=array_map(static fn($row)=>(int)$row['id'],$items);
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $qAdjust=$pdo->prepare("SELECT m.invoice_id,COALESCE(SUM(a.amount_irr),0) AS delta
      FROM student_contract_invoices m
      JOIN vehicle_class_debt_adjustments a ON a.agency_id=m.agency_id AND a.student_id=m.student_id
       AND ".StudentBalance::yearSql('a.academic_year')."=".StudentBalance::yearSql('m.academic_year')."
       AND a.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
      WHERE m.agency_id=? AND m.invoice_id IN ($marks)
      GROUP BY m.invoice_id");
    $qAdjust->execute(array_merge([$aid],$ids));
    foreach($qAdjust->fetchAll(\PDO::FETCH_ASSOC) as $adj)$adjustments[(int)$adj['invoice_id']]=(int)$adj['delta'];
   }
   $discounts=StudentInvoiceAdjustments::forInvoices($pdo,$aid,array_column($items,'id'));
   $recon=StudentInvoiceAdjustments::reconstructionForInvoices($pdo,$aid,array_column($items,'id'));
   foreach($items as &$item){
    $delta=($item['party_type']==='student'&&$item['status']!=='cancelled')?($adjustments[(int)$item['id']]??0):0;
    $discount=($item['party_type']==='student'&&$item['status']!=='cancelled')?($discounts[(int)$item['id']]??0):0;
    $historical=$recon[(int)$item['id']]??0;
    $effective=(float)$item['amount']+$delta+$historical-$discount;
    $paid=(float)($item['paid_amount']??0);
    $item['student_discount_amount']=$discount;
    $item['vehicle_class_adjustment_amount']=$delta;
    $item['reconstruction_adjustment_amount']=$historical;
    $item['class_adjustment_amount']=$delta+$historical;
    $item['effective_amount']=$effective;
    $item['effective_remaining_amount']=$item['status']==='cancelled'?0:max(0,$effective-$paid);
    $item['effective_display_status']=$item['status']==='cancelled'?'cancelled':
      ($paid>=$effective?'paid':($paid>0?'partial':((string)($item['due_date']??'')<date('Y-m-d')?'overdue':'open')));
   }unset($item);
  }
  if($resource==='services')foreach($items as &$item)self::attachServicePayable($item);if($resource==='students')foreach($items as &$item)self::attachStudentBalance($item);unset($item);$result=['items'=>$items,'pagination'=>['page'=>$page,'limit'=>$limit,'total'=>$total,'pages'=>(int)ceil($total/$limit)]];
  if($resource==='invoices'){
   $adjustSql=VehicleClassSchema::exists($pdo)
    ?"(SELECT COALESCE(SUM(a.amount_irr),0) FROM student_contract_invoices m JOIN vehicle_class_debt_adjustments a
       ON a.agency_id=m.agency_id AND a.student_id=m.student_id AND ".StudentBalance::yearSql('a.academic_year')."=".StudentBalance::yearSql('m.academic_year')."
       WHERE m.invoice_id=invoices.id AND m.agency_id=invoices.agency_id AND a.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE))":"0";
   $discountSql=StudentInvoiceAdjustments::discountSql('invoices',$pdo);
   $reconSql=StudentInvoiceAdjustments::reconstructionSql('invoices',$pdo);
   $effective="(invoices.amount + (CASE WHEN invoices.party_type='student' AND invoices.status<>'cancelled' THEN $adjustSql + $reconSql - $discountSql ELSE 0 END))";
   $summary=$pdo->prepare("SELECT COUNT(*) records,COALESCE(SUM(CASE WHEN invoices.status<>'cancelled' THEN $effective ELSE 0 END),0) amount,COALESCE(SUM((SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)),0) paid,COALESCE(SUM(CASE WHEN invoices.status='cancelled' THEN 0 ELSE GREATEST(0,$effective-(SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)) END),0) remaining FROM invoices WHERE $where");$summary->execute($params);$result['summary']=$summary->fetch();
  }
  return $result;
 }
 public static function studentHasContractSql(): string {
  // Include imported contracts without invoice mappings; ignore cancelled contracts.
  return "EXISTS (SELECT 1 FROM contracts c WHERE c.agency_id=students.agency_id AND c.party_type='student' AND c.party_id=students.id AND c.status='active')";
 }
 public static function studentAnnualMonthsSql(): string {
  $school=static fn(string $field): string => "(SELECT sc.$field FROM schools sc WHERE sc.id=students.school_id AND sc.agency_id=students.agency_id LIMIT 1)";
  return ServiceFinancialBasis::monthsSql('students.grade',$school('education_levels'),$school('school_type'));
 }
 public static function studentAnnualFeeSql(): string {
  return "ROUND(COALESCE(students.monthly_fee,0) * ".self::studentAnnualMonthsSql().",0)";
 }
 public static function studentContractAmountSql(): string {
  $base="(SELECT c.amount FROM student_contract_invoices m
     JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id
     WHERE m.agency_id=students.agency_id AND m.student_id=students.id
      AND c.status='active'
      AND ".StudentBalance::yearSql('m.academic_year')."=".StudentBalance::yearSql('students.academic_year')."
     ORDER BY c.id DESC LIMIT 1)";
  $amount=$base;
  if(VehicleClassSchema::exists()){
   $adjustments="(SELECT COALESCE(SUM(d.amount_irr),0)
     FROM vehicle_class_debt_adjustments d
     WHERE d.agency_id=students.agency_id AND d.student_id=students.id
       AND ".StudentBalance::yearSql('d.academic_year')."=".StudentBalance::yearSql('students.academic_year')."
       AND d.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE))";
   $amount="($amount + $adjustments)";
  }
  if(StudentDiscountSchema::exists()){
   $discounts="(SELECT COALESCE(SUM(CASE WHEN sd.event_type='create' THEN sd.student_discount_irr ELSE -sd.student_discount_irr END),0)
     FROM student_discount_financial_effects sd
     WHERE sd.agency_id=students.agency_id AND sd.student_id=students.id
       AND ".StudentBalance::yearSql('sd.academic_year')."=".StudentBalance::yearSql('students.academic_year')."
       AND sd.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE))";
   $amount="($amount - $discounts)";
  }
  return "(CASE WHEN $base IS NULL THEN NULL ELSE $amount END)";
 }
 public static function studentInvoiceTotalSql(): string {
  return StudentBalance::invoicesSql();
 }
 public static function studentPaidTotalSql(): string {
  return StudentBalance::receiptsSql();
 }
 private static function attachStudentBalance(array &$row): void {
  $invoiced=(float)($row['invoice_total']??0);
  $paid=(float)($row['paid_total']??0);
  $totals=StudentBalance::totals($invoiced,$paid);
  $row['outstanding_fee']=$totals['balance'];
  $row['student_credit']=$totals['credit'];
 }
 /** Current identity is derived from the current driver, not historical request rows. */
 private static function attachServiceIdentity(array &$row): void {
  $pdo=Connection::get();
  $q=$pdo->prepare("SELECT d.id,CONCAT_WS(' ',d.first_name,d.last_name) AS driver_name,
    v.id AS vehicle_id,v.plate AS vehicle_plate,v.model AS vehicle_model,
    v.tariff_vehicle_class AS current_vehicle_class,v.capacity AS vehicle_capacity
    FROM drivers d LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id AND v.is_active=1
    WHERE d.id=? AND d.agency_id=?");
  $q->execute([$row['driver_id'],$row['agency_id']]);
  $identity=$q->fetch(\PDO::FETCH_ASSOC);
  if($identity){unset($identity['id']);$row=array_merge($row,$identity);}
 }
 private static function attachServicePayable(array &$row): void {
  self::attachServiceIdentity($row);
  $gross=max(0,(float)($row['driver_base_monthly_total']??0));
  $parts=DriverDeductionPolicy::settlement($gross,(float)$row['driver_deductible_monthly_total'],DriverDeductionPolicy::rates((int)($row['agency_id']??0)));
  $row['driver_gross_monthly']=$gross;
  $row['driver_net_monthly']=$parts['net_earned'];
  $row['driver_deduction_total']=$parts['total_deductions'];
  $row['driver_deduction_rate']=$parts['deduction_rate'];
  foreach(['supervision_deduction','coordination_deduction','overhead_deduction','insurance_deduction','supervision_rate','coordination_rate','overhead_rate','insurance_rate'] as $field)$row[$field]=$parts[$field];
 }
 public static function serviceFilters(array $query,int $uid): array {
  $where=[];$params=[];
  foreach(['driverId'=>'driver_id','packId'=>'pack_id','status'=>'status','active'=>'is_active','shift'=>'shift'] as $key=>$column){
   $value=$query[$key]??'';
   if(!is_scalar($value)||trim((string)$value)==='')continue;
   $where[]="services.$column=:service_$column";$params["service_$column"]=trim((string)$value);
  }
  $school=$query['schoolId']??'';
  if(is_scalar($school)&&ctype_digit((string)$school)&&(int)$school>0){
   $where[]='(services.school_id=:main_school OR EXISTS (SELECT 1 FROM service_schools ss WHERE ss.service_id=services.id AND ss.school_id=:linked_school))';
   $params['main_school']=$params['linked_school']=(int)$school;
  }
  $search=$query['search']??'';
  if(is_scalar($search)&&trim((string)$search)!==''){
   $term='%'.strtr(trim((string)$search),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
   $where[]="(services.title LIKE :service_title ESCAPE '!' OR services.code LIKE :service_code ESCAPE '!'
    OR EXISTS (SELECT 1 FROM drivers d WHERE d.id=services.driver_id AND d.agency_id=services.agency_id AND CONCAT_WS(' ',d.first_name,d.last_name) LIKE :service_driver ESCAPE '!')
    OR EXISTS (SELECT 1 FROM schools sc WHERE sc.agency_id=services.agency_id AND sc.name LIKE :service_school ESCAPE '!'
     AND (sc.id=services.school_id OR EXISTS (SELECT 1 FROM service_schools ss WHERE ss.service_id=services.id AND ss.school_id=sc.id))))";
   foreach(['service_title','service_code','service_driver','service_school'] as $name)$params[$name]=$term;
  }
  $student=$query['studentSearch']??'';
  if(is_string($student)&&trim($student)!==''){
   Authorization::requirePermission($uid,'students.view');
   $term='%'.strtr(trim($student),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
   $where[]="EXISTS (SELECT 1 FROM service_students sm JOIN students st ON st.id=sm.student_id
    WHERE sm.service_id=services.id AND st.agency_id=services.agency_id
     AND (CONCAT_WS(' ',st.first_name,st.last_name) LIKE :student_name ESCAPE '!'
          OR st.national_code LIKE :student_code ESCAPE '!'))";
   $params['student_name']=$params['student_code']=$term;
  }
  return [$where,$params];
 }
 public static function workDateFilters(array $query): array {
  $where=[];$params=[];
  foreach(['dateFrom'=>'>=','dateTo'=>'<='] as $key=>$operator){
   $date=$query[$key]??'';
   if($date==='')continue;
   if(!is_string($date)||!OperationsService::validDate($date))
    throw new AuthException(422,'تاریخ کارکرد معتبر نیست.','VALIDATION_ERROR');
   $where[]="work_date $operator :work_$key";$params["work_$key"]=$date;
  }
  if(isset($params['work_dateFrom'],$params['work_dateTo'])&&$params['work_dateFrom']>$params['work_dateTo'])
   throw new AuthException(422,'ابتدای بازهٔ کارکرد باید پیش از پایان آن باشد.','VALIDATION_ERROR');
  return [$where,$params];
 }
 public static function get(int $uid,int $aid,string $resource,int $id): array {
  $c=self::cfg($resource);self::scope($uid,$aid,$c['permission']);
  if($resource==='services')self::refreshServiceCapacity(Connection::get(),$aid,$id);
  $s=Connection::get()->prepare('SELECT * FROM '.$c['table'].' WHERE id=:id AND agency_id=:a');$s->execute(['id'=>$id,'a'=>$aid]);
  $row=$s->fetch();if(!$row)throw new AuthException(404,'رکورد پیدا نشد.','NOT_FOUND');
  if($resource==='invoices'){
   $detail=Connection::get()->prepare("SELECT invoices.*, CASE invoices.party_type WHEN 'student' THEN (SELECT CONCAT_WS(' ',s.first_name,s.last_name) FROM students s WHERE s.id=invoices.party_id AND s.agency_id=invoices.agency_id) WHEN 'driver' THEN (SELECT CONCAT_WS(' ',d.first_name,d.last_name) FROM drivers d WHERE d.id=invoices.party_id AND d.agency_id=invoices.agency_id) WHEN 'school' THEN (SELECT s.name FROM schools s WHERE s.id=invoices.party_id AND s.agency_id=invoices.agency_id) WHEN 'agency' THEN (SELECT a.name FROM agencies a WHERE a.id=invoices.party_id AND a.id=invoices.agency_id) END AS party_name, CASE invoices.party_type WHEN 'student' THEN (SELECT sc.name FROM students s JOIN schools sc ON sc.id=s.school_id AND sc.agency_id=s.agency_id WHERE s.id=invoices.party_id AND s.agency_id=invoices.agency_id) WHEN 'driver' THEN (SELECT v.plate FROM drivers d JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id WHERE d.id=invoices.party_id AND d.agency_id=invoices.agency_id) END AS party_meta, (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id) AS paid_amount, CASE WHEN invoices.status='cancelled' THEN 0 ELSE GREATEST(0,invoices.amount-(SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)) END AS remaining_amount, CASE WHEN invoices.status='cancelled' THEN 'cancelled' WHEN (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)>=invoices.amount THEN 'paid' WHEN (SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=invoices.id AND p.agency_id=invoices.agency_id)>0 THEN 'partial' WHEN invoices.due_date<CURRENT_DATE() THEN 'overdue' ELSE 'open' END AS display_status, (SELECT c.contract_no FROM student_contract_invoices m JOIN contracts c ON c.id=m.contract_id AND c.agency_id=m.agency_id WHERE m.invoice_id=invoices.id AND m.agency_id=invoices.agency_id AND m.student_id=invoices.party_id AND invoices.party_type='student' LIMIT 1) AS contract_no FROM invoices WHERE invoices.id=? AND invoices.agency_id=?");$detail->execute([$id,$aid]);$row=$detail->fetch()?:$row;
   // Financial effect on this existing invoice: preserve the issued SQL
   // document and expose the legally recorded correction to every detail view.
   $delta=0;
   if($row['party_type']==='student'&&$row['status']!=='cancelled'&&VehicleClassSchema::exists()){
    $adjust=Connection::get()->prepare("SELECT COALESCE(SUM(a.amount_irr),0)
      FROM student_contract_invoices m JOIN vehicle_class_debt_adjustments a
        ON a.agency_id=m.agency_id AND a.student_id=m.student_id
        AND ".StudentBalance::yearSql('a.academic_year')."=".StudentBalance::yearSql('m.academic_year')."
        AND a.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
      WHERE m.agency_id=? AND m.invoice_id=? AND m.student_id=?");
    $adjust->execute([$aid,$id,$row['party_id']]);
    $delta=(int)$adjust->fetchColumn();
   }
   $discounts=StudentInvoiceAdjustments::forInvoices(Connection::get(),$aid,[$id]);
   $studentDiscount=($row['party_type']==='student'&&$row['status']!=='cancelled')?($discounts[$id]??0):0;
   $row['original_amount']=$row['amount'];
   $historical=StudentInvoiceAdjustments::reconstructionForInvoices(Connection::get(),$aid,[$id])[$id]??0;
   $row['vehicle_class_adjustment_amount']=$delta;
   $row['reconstruction_adjustment_amount']=$historical;
   $row['class_adjustment_amount']=$delta+$historical;
   $row['student_discount_amount']=$studentDiscount;
   $row['effective_amount']=(int)$row['amount']+$delta+$historical-$studentDiscount;
   $row['effective_remaining_amount']=$row['status']==='cancelled'?0:max(0,(float)$row['effective_amount']-(float)$row['paid_amount']);
   $row['effective_display_status']=$row['status']==='cancelled'?'cancelled':
      ((float)$row['paid_amount']>=(float)$row['effective_amount']?'paid':
      ((float)$row['paid_amount']>0?'partial':((string)$row['due_date']<date('Y-m-d')?'overdue':'open')));
   $payments=Connection::get()->prepare("SELECT id,amount,payment_date,method,reference_no FROM payments WHERE agency_id=? AND invoice_id=? ORDER BY payment_date DESC,id DESC");$payments->execute([$aid,$id]);$row['payments']=$payments->fetchAll();
  }
  if($resource==='vehicles'){
   $owner=trim((string)($row['owner_name']??''));
   $q=Connection::get()->prepare("SELECT NULLIF(TRIM(CONCAT_WS(' ',first_name,last_name)),'') AS name FROM drivers WHERE vehicle_id=? AND agency_id=? AND is_active=1 ORDER BY id DESC LIMIT 1");
   $q->execute([$id,$aid]);
   $driverName=$q->fetchColumn()?:null;
   $row['driver_name']=$driverName;
   $row['effective_owner_name']=$owner!==''?$owner:$driverName;
  }
  if($resource==='services'){
   $summary=Connection::get()->prepare("SELECT COALESCE(SUM(st.monthly_fee),0) AS students_monthly_total,COALESCE(SUM(st.driver_base_monthly),0) AS driver_base_monthly_total,COALESCE(SUM(CASE WHEN st.fee_source='taxi' THEN 0 ELSE st.driver_base_monthly END),0) AS driver_deductible_monthly_total FROM service_students ss JOIN students st ON st.id=ss.student_id AND st.agency_id=:agency AND st.is_active=1 WHERE ss.service_id=:service");
   $summary->execute(['agency'=>$aid,'service'=>$id]);$row=array_merge($row,$summary->fetch()?:[]);
   self::attachServicePayable($row);
  }
  if($resource==='students'){
   // Return real service membership separately from the stored status label.
   $membership=Connection::get()->prepare("SELECT sv.id,sv.title,sv.status,sv.is_active
     FROM service_students ss JOIN services sv ON sv.id=ss.service_id
     WHERE ss.student_id=? AND sv.agency_id=? ORDER BY sv.id");
   $membership->execute([$id,$aid]);
   $row['service_memberships']=$membership->fetchAll(\PDO::FETCH_ASSOC);
   $row['has_active_assignment']=count(array_filter($row['service_memberships'],
     static fn($sv)=>(int)$sv['is_active']===1&&$sv['status']!=='cancelled'))>0;
   $annual=Connection::get()->prepare("SELECT ".self::studentAnnualMonthsSql()." AS annual_months, ".self::studentAnnualFeeSql()." AS annual_fee, ".self::studentInvoiceTotalSql()." AS invoice_total, ".self::studentPaidTotalSql()." AS paid_total FROM students WHERE students.id=:id AND students.agency_id=:a");
   $annual->execute(['id'=>$id,'a'=>$aid]);$row=array_merge($row,$annual->fetch()?:[]);
   self::attachStudentBalance($row);
  }
  if($resource==='ledger'){
   if(!in_array('company_account_id',thisColumns('ledger_entries',Connection::get()),true))throw new AuthException(503,'ساختار حساب‌های شرکت نیازمند اجرای مهاجرت دیتابیس 0031 است.','FINANCE_SCHEMA_UPDATE_REQUIRED');
   $p=Connection::get()->prepare("SELECT
    CASE le.party_type
     WHEN 'student' THEN (SELECT NULLIF(TRIM(CONCAT_WS(' ',st.first_name,st.last_name)),'') FROM students st WHERE st.id=le.party_id AND st.agency_id=le.agency_id)
     WHEN 'driver' THEN (SELECT NULLIF(TRIM(CONCAT_WS(' ',dr.first_name,dr.last_name)),'') FROM drivers dr WHERE dr.id=le.party_id AND dr.agency_id=le.agency_id)
     WHEN 'school' THEN (SELECT sc.name FROM schools sc WHERE sc.id=le.party_id AND sc.agency_id=le.agency_id)
     WHEN 'agency' THEN (SELECT ag.name FROM agencies ag WHERE ag.id=le.party_id AND ag.id=le.agency_id)
    END AS party_name,
    NULLIF(TRIM(CONCAT_WS(' ',u.first_name,u.last_name)),'') AS creator_name,
    u.username AS creator_username,
    CONCAT_WS(' · ',ca.code,ca.title) AS company_account_name,
    ca.bank_name AS company_bank_name,
    ca.bank_account AS company_bank_account,
    ca.iban AS company_iban
    FROM ledger_entries le LEFT JOIN users u ON u.id=le.created_by
    LEFT JOIN accounting_accounts ca ON ca.id=le.company_account_id AND ca.agency_id=le.agency_id
    WHERE le.id=:id AND le.agency_id=:a");
   $p->execute(['id'=>$id,'a'=>$aid]);
   $row=array_merge($row,$p->fetch()?:[]);
   $row['academic_year']=null;$row['academic_year_history']=[];
   if(LedgerAcademicYearAttribution::schemaReady(Connection::get())){
    $history=Connection::get()->prepare("SELECT e.academic_year,e.reason,e.created_at,COALESCE(NULLIF(TRIM(CONCAT_WS(' ',u.first_name,u.last_name)),''),u.username) AS created_by_name
      FROM ledger_entry_academic_year_events e LEFT JOIN users u ON u.id=e.created_by
      WHERE e.agency_id=? AND e.ledger_entry_id=? ORDER BY e.id DESC LIMIT 20");
    $history->execute([$aid,$id]);$row['academic_year_history']=$history->fetchAll(\PDO::FETCH_ASSOC);
    $row['academic_year']=$row['academic_year_history'][0]['academic_year']??null;
   }
  }
  return $row;
 }
 /**
  * Distances are stored as MySQL DECIMAL (e.g. 5.00) but the UI uses
  * integer kilometers (e.g. 5). A formatting difference must not trigger
  * a contract/invoice repricing confirmation.
  */
 private static function studentDistanceChanged(mixed $before,mixed $after): bool {
  $normalize=static function(mixed $value): ?float {
   if($value===null||$value==='')return null;
   if(!is_scalar($value))return null;
   $digits=strtr(trim((string)$value),[
    '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
    '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
    '٫'=>'.'
   ]);
   return is_numeric($digits)&&is_finite((float)$digits)?(float)$digits:null;
  };
  $old=$normalize($before);$new=$normalize($after);
  if($old===null||$new===null)return (string)$before!==(string)$after;
  return abs($old-$new)>0.000001;
 }
 public static function save(int $uid,int $aid,string $resource,array $b,?int $id=null): array {
  if($resource==='accounting-documents')return AccountingJournal::save($uid,$aid,$b,$id);
  return OperationsService::transaction(function()use($uid,$aid,$resource,$b,$id){
   if($resource!=='services'||$id!==null||!array_key_exists('schoolIds',$b))return self::saveRecord($uid,$aid,$resource,$b,$id);
   Authorization::requirePermission($uid,'students.view');
   Authorization::requirePermission($uid,'services.manage');
   Authorization::requireAgencyAccess($uid,$aid);
   $schools=OperationsService::ids($b['schoolIds']);
   $rawStudents=$b['studentIds']??[];
   if(!is_array($rawStudents))throw new AuthException(422,'فهرست دانش‌آموزان نامعتبر است.','VALIDATION_ERROR');
   $students=$rawStudents===[]?[]:OperationsService::ids($rawStudents);
   if(!$schools)throw new AuthException(422,'حداقل یک مدرسه برای سرویس انتخاب کنید.','SCHOOL_REQUIRED');
   // The date of data entry is not the actual start of service.
   $start=$b['actualServiceStart']??null;$reason=$b['startReason']??null;
   if($students&&(!is_string($start)||!OperationsService::validDate($start)||
      !is_string($reason)||trim($reason)===''||mb_strlen(trim($reason))>500))
    throw new AuthException(422,'تاریخ واقعی شروع خدمت و مستند مشترک دانش‌آموزان را وارد کنید.','ACTUAL_SERVICE_START_REQUIRED');
   $capacity=(int)($b['capacity']??4);
   if($capacity<1||$capacity>200||count($students)>$capacity)throw new AuthException(422,'تعداد دانش‌آموزان از ظرفیت معتبر سرویس بیشتر است.','CAPACITY_EXCEEDED');
   $driverIds=OperationsService::ids([$b['driverId']??null]);
   if(count($driverIds)!==1)throw new AuthException(422,'راننده سرویس را انتخاب کنید.','DRIVER_REQUIRED');
   $driverId=$driverIds[0];
   $pdo=Connection::get();
   $driver=$pdo->prepare("SELECT v.id AS vehicle_id,v.capacity FROM drivers d LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id AND v.is_active=1
    WHERE d.id=? AND d.agency_id=? AND d.is_active=1 AND d.status='active' FOR UPDATE");
   $driver->execute([$driverId,$aid]);
   $vehicle=$driver->fetch(\PDO::FETCH_ASSOC);
   if(!$vehicle)throw new AuthException(422,'راننده تأییدشده و فعال را انتخاب کنید.','DRIVER_NOT_ELIGIBLE');
   if($vehicle['vehicle_id']!==null && $capacity>(int)$vehicle['capacity']){
    // Capacity is an explicit change to the registered vehicle. Require the
    // same permission as its normal editor and keep every write atomic.
    Authorization::requirePermission($uid,'drivers.manage');
    self::saveRecord($uid,$aid,'vehicles',['capacity'=>$capacity],(int)$vehicle['vehicle_id']);
   }
   // The chosen vehicle model and manually adjustable class belong to the
   // driver's registered vehicle, not to an unrelated student record.
   ServicePricing::setDriverVehicleType($pdo,$aid,$driverId,$b);
   $b['schoolId']=$schools[0];$b['status']='active';
   $service=self::saveRecord($uid,$aid,$resource,$b,null);
   OperationsService::setServiceSchools($uid,$aid,(int)$service['id'],['schoolIds'=>$schools]);
   sort($students);foreach($students as $student)
    self::assignStudent($uid,$aid,(int)$service['id'],$student,null,null,$start,trim($reason));
   // Always overwrite the student's former tariff class with the actual
   // registered vehicle's class before calculating new-service tuition.
   ServicePricing::synchronizeServiceVehicle($pdo,$aid,(int)$service['id'],
      ServicePricing::source($b['feeSource']??'taxi'),true,array_key_exists('feeSource',$b));
   if ($students && !array_key_exists('monthlyFee', $b)) {
    $gross=ServiceFinancialBasis::grossOfService($pdo,$aid,(int)$service['id']);
    $net=ServiceFinancialBasis::payableOfService($pdo,$aid,(int)$service['id'])['net_earned'];
    $pdo->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')->execute([$net,$service['id'],$aid]);
    $service=self::get($uid,$aid,'services',(int)$service['id']);
   }
   return $service;
  });
 }
 private static function saveRecord(int $uid,int $aid,string $resource,array $b,?int $id=null): array {
  $c=self::cfg($resource); Authorization::requirePermission($uid,$c['permission'].'.manage'); Authorization::requireAgencyAccess($uid,$aid);
  $pdo=Connection::get();
  // Vehicle is the inverse editor of drivers.vehicle_id. It is NOT a
  // vehicles.driver_id column. Resolve its requested driver transactionally
  // after saving the vehicle and through the same driver validation path.
  $vehicleDriverSpecified=$resource==='vehicles' && (array_key_exists('driverId',$b)||array_key_exists('driver_id',$b));
  $vehicleDriverRaw=$vehicleDriverSpecified?($b['driverId']??$b['driver_id']):null;
  $vehicleDriverId=null;
  if($vehicleDriverSpecified){
   if($vehicleDriverRaw!==null&&$vehicleDriverRaw!==''){
    if(!ctype_digit((string)$vehicleDriverRaw)||(int)$vehicleDriverRaw<1)
     throw new AuthException(422,'راننده انتخاب‌شده معتبر نیست.','INVALID_DRIVER_ID');
    $vehicleDriverId=(int)$vehicleDriverRaw;
   }
   if(!$id && $vehicleDriverId===null)
    $vehicleDriverSpecified=false;
  }
if($resource==='ledger'&&!in_array('company_account_id',thisColumns('ledger_entries',$pdo),true))throw new AuthException(503,'برای ثبت دریافت و پرداخت جدید، ابتدا مهاجرت دیتابیس 0031 را اجرا کنید.','FINANCE_SCHEMA_UPDATE_REQUIRED');if($resource==='accounts'&&!in_array('bank_name',thisColumns('accounting_accounts',$pdo),true))throw new AuthException(503,'ساختار اطلاعات بانکی حساب‌ها نیازمند اجرای مهاجرت 0031 است.','FINANCE_SCHEMA_UPDATE_REQUIRED');$data=[];foreach($c['fields'] as $f){$camel=preg_replace_callback('/_([a-z])/',fn($m)=>strtoupper($m[1]),$f);if(array_key_exists($camel,$b))$data[$f]=$b[$camel];elseif(array_key_exists($f,$b))$data[$f]=$b[$f];}
  $ledgerYearProvided=false;$ledgerAcademicYear=null;$ledgerYearReason='';
  if($resource==='ledger'){
   $ledgerYearProvided=array_key_exists('academicYear',$b)||array_key_exists('academic_year',$b);
   if($ledgerYearProvided){
    LedgerAcademicYearAttribution::requireSchema($pdo);
    $ledgerAcademicYear=LedgerAcademicYearAttribution::normalizeYear($b['academicYear']??$b['academic_year']??null);
    $reason=$b['academicYearReason']??$b['academic_year_reason']??'';
    $ledgerYearReason=is_string($reason)?$reason:'';
   }
  }
  foreach($data as $f=>$v){if(is_array($v)||is_object($v))throw new AuthException(422,'مقدار ورودی نامعتبر است.','VALIDATION_ERROR');}
  if($resource==='vehicles'&&!in_array('owner_name',thisColumns('vehicles',$pdo),true))
   throw new AuthException(503,'برای ثبت یا ویرایش مالک خودرو، مهاجرت دیتابیس 0029_vehicle_owner_name.sql باید اجرا شود.','VEHICLE_SCHEMA_UPDATE_REQUIRED');
  if($resource==='vehicles'&&array_key_exists('owner_national_code',$data)&&!in_array('owner_national_code',thisColumns('vehicles',$pdo),true))
   throw new AuthException(503,'برای فراخوانی راننده با کد ملی، ابتدا مهاجرت دیتابیس 0106_vehicle_owner_national_code.sql را اجرا کنید.','VEHICLE_OWNER_SCHEMA_UPDATE_REQUIRED');
  if($resource==='ledger'&&!$id&&(!$ledgerYearProvided||$ledgerAcademicYear===null))
   throw new AuthException(422,'سال تحصیلی این دریافت یا پرداخت را مشخص کنید.','LEDGER_ACADEMIC_YEAR_REQUIRED');
  if($id)FinancialPosting::assertEditable($aid,$resource,$id);
  if($resource==='invoices'&&$id)ContractBilling::assertInvoiceEditable($pdo,$aid,$id);
  // Capture the exact locked wallet state, not a stale directory snapshot.
  if($id&&$resource==='wallets'){
   $wallet=$pdo->prepare('SELECT * FROM wallets WHERE id=? AND agency_id=? FOR UPDATE');
   $wallet->execute([$id,$aid]);$existing=$wallet->fetch(\PDO::FETCH_ASSOC);
   if(!$existing)throw new AuthException(404,'کیف پول یافت نشد.','NOT_FOUND');
  }else $existing=$id?self::get($uid,$aid,$resource,$id):[];
  $ledgerYearRequiresReason=$resource==='ledger'&&$id!==null&&$ledgerYearProvided
   &&(string)($existing['academic_year']??'')!==(string)($ledgerAcademicYear??'');
  // MySQL DECIMAL may return "5.00" while the browser submits "5". Compare
  // normalized numeric distances, not their textual representations.
  $distanceChanged=$resource==='students'&&$id&&array_key_exists('tariff_distance_km',$data)
   &&self::studentDistanceChanged($existing['tariff_distance_km']??null,$data['tariff_distance_km']);
  if($distanceChanged){
   if(($b['confirmDistanceReprice']??false)!==true)throw new AuthException(409,'تغییر مسافت نیازمند تأیید محاسبه مجدد مبلغ سرویس، قرارداد و فاکتور است.','DISTANCE_REPRICE_CONFIRMATION_REQUIRED');
   Authorization::requirePermission($uid,'finance.manage');
  }
  if($resource==='contracts'&&$id&&!empty($existing['rendered_html']))
   throw new AuthException(409,'قرارداد صادرشده دارای نسخه چاپی ثابت است و امکان تغییر آن وجود ندارد. برای تغییر مفاد، قرارداد جدید صادر کنید.','ISSUED_CONTRACT_IMMUTABLE');
  if($id&&$resource==='messages'&&$existing['status']!=='queued')throw new AuthException(409,'پیام پردازش‌شده قابل ویرایش یا ارسال مجدد از این فرم نیست.','MESSAGE_LOCKED');
  if($id&&$resource==='payments'&&$existing['method']==='bale')throw new AuthException(409,'پرداخت استعلام‌شده بله قابل ویرایش نیست.','VERIFIED_PAYMENT_LOCKED');
  foreach($data as $f=>&$v){if($v==='')$v=null;}unset($v);
  if($resource==='vehicles'&&isset($data['owner_national_code'])&&$data['owner_national_code']!==null)$data['owner_national_code']=self::normalizeOwnerCode((string)$data['owner_national_code']);
  if($resource==='drivers'&&isset($data['national_code'])){
   try{$data['national_code']=self::normalizeOwnerCode((string)$data['national_code']);}
   catch(AuthException $e){throw new AuthException(422,'کد ملی راننده باید ده‌رقمی و معتبر باشد.','INVALID_DRIVER_NATIONAL_CODE');}
  }

  if($resource==='vehicles'){
   if(array_key_exists('owner_name',$data)&&$data['owner_name']===null){
    $driver=$pdo->prepare("SELECT NULLIF(TRIM(CONCAT_WS(' ',first_name,last_name)),'') FROM drivers WHERE vehicle_id=? AND agency_id=? AND is_active=1 ORDER BY id DESC LIMIT 1");
    if($id){$driver->execute([$id,$aid]);$name=$driver->fetchColumn();if($name)$data['owner_name']=$name;}
   }
  }
  if($resource==='schools'&&array_key_exists('region',$data)){
   $region=(string)($data['region']??'');
   $normalized=strtr(trim($region),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','٨'=>'8','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7']);
   $persianWords=['یک'=>'1','دو'=>'2','سه'=>'3','چهار'=>'4','پنج'=>'5','شش'=>'6','هفت'=>'7'];
   $normalized=preg_replace('/^(?:ناحیه|منطقه)\s*/u','',$normalized);
   $normalized=$persianWords[$normalized]??$normalized;if($normalized==='8')$normalized='تبادکان';
   if(!in_array($normalized,['1','2','3','4','5','6','7','تبادکان'],true))
    throw new AuthException(422,'ناحیه مدرسه باید یکی از نواحی ۱ تا ۷ یا تبادکان باشد.','INVALID_SCHOOL_REGION');
   $data['region']=$normalized;
  }
  if($resource==='driver-work'){
   if(!DriverDeductionPolicy::workBasisSchemaReady($pdo)){
    if(array_key_exists('amount_basis',$data))
      throw new AuthException(503,'ابتدا میگریشن ۰۱۸۱ مبنای کارکرد راننده را اجرا کنید.','DRIVER_WORK_BASIS_SCHEMA_REQUIRED');
   }else{
    if(!$id&&!array_key_exists('amount_basis',$data))$data['amount_basis']='gross_before_deductions';
    if(array_key_exists('amount_basis',$data)){
     $basis=$data['amount_basis'];
     if(!in_array($basis,['gross_before_deductions','driver_share'],true)&&
        !($id&&$basis==='legacy_unknown'&&($existing['amount_basis']??null)==='legacy_unknown'))
       throw new AuthException(422,'مبنای مبلغ کارکرد را مشخص کنید.','INVALID_DRIVER_WORK_BASIS');
    }
    if($id&&($data['amount_basis']??$existing['amount_basis']??'legacy_unknown')==='legacy_unknown'
      &&array_intersect(['amount','driver_id','service_id','work_date'],array_keys($data))){
     foreach(['amount','driver_id','service_id','work_date'] as $f)
       if(array_key_exists($f,$data)&&(string)$data[$f]!==(string)($existing[$f]??''))
         throw new AuthException(422,'برای تغییر کارکرد قدیمی ابتدا مبنای مبلغ را تعیین کنید.','DRIVER_WORK_BASIS_REQUIRED');
    }
   }
  }
  if($resource==='services'){
   // Ordinary codes are generated by the server. Preserve the special
   // Mehr-1405 import staging identifier only for an authorized super-admin
   // creating an inactive draft, because activation safety checks depend on it.
   $legacyCode=(string)($data['code']??'');
   $allowStaging=!$id && Authorization::isSuperAdmin($uid)
     && ($data['status']??'')==='draft' && (string)($data['is_active']??'')==='0'
     && preg_match('/^mehr1405-d[a-z0-9_-]{1,64}$/iD',$legacyCode);
   unset($data['code']);
   if(!$id)$data['code']=$allowStaging?$legacyCode:'SY-'.$aid.'-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
   foreach(['agreed_amount','monthly_fee'] as $moneyField){
    if(!array_key_exists($moneyField,$data)||$data[$moneyField]===null)continue;
    $value=(string)$data[$moneyField];
    // Decimal SQL columns return strings such as "1250000.00" on edit.
    // Accept only zero fractional parts; never silently round actual fractions.
    if(!preg_match('/^[0-9]{1,15}(?:\\.0{1,2})?$/D',$value))
     throw new AuthException(422,'مبلغ سرویس باید به ریال صحیح و بدون اعشار وارد شود.','INVALID_SERVICE_AMOUNT');
    $data[$moneyField]=str_contains($value,'.')?substr($value,0,strpos($value,'.')):$value;
   }
  }
  if($resource==='students'&&array_key_exists('tariff_distance_km',$data)&&$data['tariff_distance_km']!==null){
   $raw=(string)$data['tariff_distance_km'];
   $raw=strtr($raw,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.']);
   if(!is_numeric($raw)||!is_finite((float)$raw)||(float)$raw<=0||(float)$raw>1000)throw new AuthException(422,'مسافت تعرفه باید کیلومتر معتبر و مثبت باشد.','VALIDATION_ERROR');
   $data['tariff_distance_km']=max(1,(int)round((float)$raw));
  }
  if($resource==='drivers'&&array_key_exists('iban',$data)&&$data['iban']!==null){
   $data['iban']=IranBankDetails::normalize((string)$data['iban']);
   if(!PayrollDocuments::validIban($data['iban']))throw new AuthException(422,'شماره شبای راننده معتبر نیست.','INVALID_BANK_DETAILS');
   $bank=IranBankDetails::bankName($data['iban']);
   if($bank!==null)$data['bank_name']=$bank;
   // The 19-digit BBAN is bank-specific; do not fabricate a deposit account number.
  }
  if($resource==='driver-payments'&&array_key_exists('payment_type',$data)&&!in_array($data['payment_type'],['salary_payment','advance'],true))
   throw new AuthException(422,'نوع پرداخت راننده معتبر نیست.','INVALID_DRIVER_PAYMENT_TYPE');
  $defaults=['students'=>['nationality'=>'iranian','service_status'=>'no_request','monthly_fee'=>0],'drivers'=>['status'=>'pending','is_representative'=>0],'services'=>['capacity'=>4,'status'=>'draft','monthly_fee'=>0,'agreed_amount'=>0],'packs'=>['status'=>'draft','capacity'=>0],'contracts'=>['status'=>'draft','amount'=>0],'invoices'=>['status'=>'open','amount'=>0],'driver-work'=>['status'=>'pending','amount'=>0],'driver-payments'=>['payment_type'=>'salary_payment'],'school-charges'=>['status'=>'open','amount'=>0],'service-charges'=>['status'=>'open','amount'=>0],'messages'=>['status'=>'queued','channel'=>'internal'],'driver-changes'=>['status'=>'pending'],'wallets'=>['balance'=>0],'accounting-documents'=>['status'=>'draft','total_amount'=>0]];
  foreach($defaults[$resource]??[] as $f=>$default)if(array_key_exists($f,$data)&&$data[$f]===null)$data[$f]=$default;
  $required=['schools'=>['name'],'students'=>['school_id','first_name','last_name','mobile'],'drivers'=>['first_name','last_name'],'vehicles'=>['plate'],'services'=>['title'],'packs'=>['title'],'contracts'=>['title','party_type'],'driver-work'=>['driver_id','work_date'],'driver-payments'=>['driver_id','payment_date','amount'],'school-charges'=>['school_id','title'],'service-charges'=>['service_id','title'],'invoices'=>['title'],'payments'=>['payment_date','amount'],'accounts'=>['code','title'],'accounting-documents'=>['document_no','document_date'],'wallets'=>['owner_type'],'messages'=>['body'],'driver-changes'=>['service_id','new_driver_id'],'ledger'=>['party_type','party_id','direction','amount','entry_date'],'driver-ratings'=>['driver_id','score'],'parent-reports'=>['student_id','subject','body']];
  $merged=array_merge($existing,$data);
  if($resource==='contracts'){
   $start=$merged['start_date']??null;$end=$merged['end_date']??null;
   foreach([$start,$end] as $contractDate)
    if($contractDate!==null&&$contractDate!==''&&(!is_string($contractDate)||!OperationsService::validDate($contractDate)))
     throw new AuthException(422,'تاریخ شروع و پایان قرارداد باید معتبر باشند.','INVALID_CONTRACT_DATES');
   if($start!==null&&$end!==null&&$start!==''&&$end!==''&&$end<$start)
    throw new AuthException(422,'تاریخ پایان قرارداد نباید قبل از تاریخ شروع باشد.','INVALID_CONTRACT_DATES');
    if(($merged['party_type']??'')==='driver'&&($merged['status']??'')==='active'&&
       (!is_string($start)||!OperationsService::validDate($start)||!is_string($end)||!OperationsService::validDate($end)))
     throw new AuthException(422,'قرارداد فعال راننده باید تاریخ شروع و پایان معتبر داشته باشد.','INVALID_CONTRACT_DATES');
    if(($merged['party_type']??'')==='driver'&&($merged['status']??'')==='active')
     ContractDocuments::assertDriverPeriodAvailable($pdo,$aid,(int)($merged['party_id']??0),(string)$start,(string)$end,$id);
   if(array_key_exists('amount',$data)&&$data['amount']!==null){
    $amount=(string)$data['amount'];
    if(!preg_match('/^[0-9]{1,15}(?:\\.0{1,2})?$/D',$amount))
     throw new AuthException(422,'مبلغ قرارداد باید به ریال صحیح و بدون اعشار باشد.','INVALID_CONTRACT_AMOUNT');
    $data['amount']=str_contains($amount,'.')?substr($amount,0,strpos($amount,'.')):$amount;
   }
  }
  // Honor an explicit pricing source; preserve existing import amounts when
  // editing unrelated fields, and always keep the driver base separately.
  if($resource==='students'){
   // For an assigned student, the DRIVER'S registered vehicle is the only
   // authoritative source for tariff class, not the student's old dropdown.
   if($id){
    $assignedClass=ServicePricing::assignedVehicleClass($pdo,$aid,(int)$id);
    if($assignedClass!==null){
     $merged['tariff_vehicle_class']=(int)$assignedClass;
     $data['tariff_vehicle_class']=(int)$assignedClass;
    }
   }
   $source=ServicePricing::source($merged['fee_source']??'taxi');
   $data['fee_source']=$source;
   $fields=['tariff_distance_km','tariff_vehicle_class','school_id','academic_year','fee_source'];
   $changed=false;foreach($fields as $field)if(array_key_exists($field,$data)&&(!$id||(string)($existing[$field]??'')!==(string)($data[$field]??''))){$changed=true;break;}
   if($source==='agreed'){
    $quote=ServicePricing::quote($pdo,$aid,$merged,$source);
    $data['monthly_fee']=$quote['monthlyFee'];$data['driver_base_monthly']=$quote['driverBaseMonthly'];
   }elseif(array_key_exists('fee_source',$b) || array_key_exists('feeSource',$b)){
    $quote=ServicePricing::quote($pdo,$aid,$merged,$source);
    $data['monthly_fee']=$quote['monthlyFee'];$data['driver_base_monthly']=$quote['driverBaseMonthly'];
    $data['tariff_calculated_at']=date('Y-m-d H:i:s');
   }elseif($changed && !empty($merged['tariff_vehicle_class']) && !empty($merged['tariff_distance_km'])){
    // Legacy API clients did not have an explicit source selector; preserve
    // their existing contract tariff resolution without inventing a district.
    $legacy=AgencySchoolTariffs::quote($pdo,$aid,(int)($merged['school_id']??0),
       (string)(($merged['academic_year']??null)?:AgencySchoolTariffs::YEAR),
       $merged['tariff_distance_km'],$merged['tariff_vehicle_class']);
    if($legacy!==null){
     $data['monthly_fee']=$legacy;$data['driver_base_monthly']=$legacy;
     $data['fee_source']='agency';$data['tariff_calculated_at']=date('Y-m-d H:i:s');
    }
   }
  }
  if(in_array($resource,['vehicles','drivers'],true)&&array_key_exists('sepand_status',$data)){
   if(!in_array((string)$data['sepand_status'],['unknown','approved','rejected','pending'],true))
     throw new AuthException(422,'وضعیت سپند باید تأییدشده، ردشده، درحال بررسی یا نامشخص باشد.','INVALID_SEPAND_STATUS');
   if(($existing['sepand_status']??'')!==$data['sepand_status'])$data['sepand_status_updated_at']=date('Y-m-d H:i:s');
  }
  if($resource==='vehicles'&&array_key_exists('vin',$data)&&trim((string)$data['vin'])!==''){
   $data['vin']=strtoupper(trim((string)$data['vin']));
   if(!preg_match('/^[A-Z0-9]{11,40}$/D',$data['vin']))throw new AuthException(422,'شناسه VIN خودرو معتبر نیست.','INVALID_VIN');
   $test=$pdo->prepare('SELECT id FROM vehicles WHERE agency_id=? AND vin=? AND id<>? LIMIT 1');
   $test->execute([$aid,$data['vin'],$id??0]);
   if($test->fetchColumn())throw new AuthException(409,'این VIN قبلاً برای خودروی دیگری در شرکت ثبت شده است.','DUPLICATE_VIN');
  }
  if($resource==='vehicles'&&isset($data['make_year'])&&$data['make_year']!==''){
   if(!ctype_digit((string)$data['make_year'])||(int)$data['make_year']<1300||(int)$data['make_year']>1600)
    throw new AuthException(422,'سال ساخت خودرو نامعتبر است.','INVALID_MAKE_YEAR');
  }
  if($resource==='vehicles'&&$id&&array_key_exists('tariff_vehicle_class',$data)
   &&(string)($existing['tariff_vehicle_class']??'')!==(string)($data['tariff_vehicle_class']??''))
   throw new AuthException(409,'برای تغییر کلاس خودرو از فرآیند تاریخ‌دار تغییر کلاس استفاده کنید.','VEHICLE_CLASS_WORKFLOW_REQUIRED');
  if($resource==='vehicles'&&array_key_exists('tariff_vehicle_class',$data)){
   $class=(string)($data['tariff_vehicle_class']??'');
   if(!in_array($class,['1','2','3'],true))throw new AuthException(422,
     'کلاس تعرفه خودرو باید از کلاس‌های ۱، ۲ یا ۳ انتخاب شود.','INVALID_VEHICLE_TARIFF_CLASS');
   $data['tariff_vehicle_class']=(int)$class;
  }
  if($resource==='services')$data['fee_source']=ServicePricing::source($merged['fee_source']??'taxi');
  // Prevent new invalid active assignments; retain unrelated edits to legacy
  // records and never silently substitute the student's old tariff class.
  if($resource==='services'&&$id&&array_intersect(
      ['fee_source','status','is_active'],array_keys($data))
      && !(isset($data['driver_id'])&&(int)$data['driver_id']!==(int)($existing['driver_id']??0))){
   $status=(string)($data['status']??$merged['status']??'draft');
   $active=(int)($data['is_active']??$merged['is_active']??1);
   // A service may be registered before its driver and students are known.
   // Block unsafe re-activation only when it already carries assignments.
   $assigned=$pdo->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=?');
   $assigned->execute([$id]);
   if($status==='active'&&$active===1&&(int)$assigned->fetchColumn()>0){
    $driverId=(int)($data['driver_id']??$merged['driver_id']??0);
    $check=$pdo->prepare("SELECT d.id AS driver_id,d.is_active AS driver_active,
       d.status AS driver_status,v.id AS vehicle_id,v.is_active AS vehicle_active,
       v.tariff_vehicle_class AS vehicle_class
       FROM drivers d LEFT JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id
       WHERE d.id=? AND d.agency_id=?");
    $check->execute([$driverId,$aid]);
    $record=$check->fetch(\PDO::FETCH_ASSOC)?:[
       'driver_id'=>null,'driver_active'=>null,'driver_status'=>null,
       'vehicle_id'=>null,'vehicle_active'=>null,'vehicle_class'=>null];
    $record['fee_source']=(string)$data['fee_source'];
    $problem=PayrollDataHealth::vehicleIssue($record);
    if($problem){
     throw new AuthException(422,$problem['message'],$problem['code'],[
       'field'=>$problem['field'],'entityId'=>$id??0,
       'suggestedAction'=>$problem['suggestedAction'],'blocking'=>true]);
    }
   }
  }
  if($resource==='payments'&&($data['method']??'')==='bale')throw new AuthException(422,'پرداخت بله فقط پس از استعلام سرویس ثبت می‌شود.','WORKFLOW_REQUIRED');
  if($resource==='services'&&($data['status']??'')==='cancelled')$data['is_active']=0;
  if($resource==='services'&&($data['is_active']??null)==1&&($existing['status']??'')==='cancelled'&&!isset($data['status']))$data['status']='draft';
  if($resource==='driver-changes'){
   if($id)throw new AuthException(422,'درخواست تغییر راننده فقط از عملیات تأیید یا رد قابل بررسی است.','WORKFLOW_REQUIRED');
   if(($merged['status']??'pending')!=='pending')throw new AuthException(422,'درخواست جدید باید در انتظار بررسی باشد.','WORKFLOW_REQUIRED');
   $sv=self::get($uid,$aid,'services',(int)($merged['service_id']??0));$data['old_driver_id']=$sv['driver_id'];
  }
  if($resource==='messages'&&($merged['status']??'queued')!=='queued')throw new AuthException(422,'وضعیت تحویل فقط توسط سرویس ارسال پیام ثبت می‌شود.','WORKFLOW_REQUIRED');
  foreach($required[$resource]??[] as $f)if(!isset($merged[$f])||trim((string)$merged[$f])==='')throw new AuthException(422,'فیلدهای الزامی را کامل کنید: '.$f,'VALIDATION_ERROR');
  foreach(['amount','monthly_fee','agreed_amount','balance','total_amount'] as $f)if(isset($data[$f])&&(!is_numeric($data[$f])||($f!=='balance'&&(float)$data[$f]<0)||abs((float)$data[$f])>999999999999999))throw new AuthException(422,'مبلغ نامعتبر است.','VALIDATION_ERROR');
  foreach(['is_active','is_representative'] as $f)if(isset($data[$f])&&!in_array((string)$data[$f],['0','1'],true))throw new AuthException(422,'وضعیت فعال نامعتبر است.','VALIDATION_ERROR');
  foreach(['latitude'=>90,'longitude'=>180] as $f=>$max)if(isset($data[$f])&&(!is_numeric($data[$f])||abs((float)$data[$f])>$max))throw new AuthException(422,'مختصات نامعتبر است.','VALIDATION_ERROR');
  foreach(['work_date','payment_date','entry_date','document_date','issue_date','due_date','start_date','end_date'] as $f)if(isset($data[$f])&&!OperationsService::validDate((string)$data[$f]))throw new AuthException(422,'تاریخ نامعتبر است.','VALIDATION_ERROR');
  if(isset($data['mobile'])&&!preg_match('/^09[0-9]{9}$/',(string)$data['mobile']))throw new AuthException(422,'شماره همراه باید ۱۱ رقمی و با ۰۹ شروع شود.','VALIDATION_ERROR');
  if(isset($data['score'])&&(!is_numeric($data['score'])||(float)$data['score']<0||(float)$data['score']>5))throw new AuthException(422,'امتیاز باید بین صفر و پنج باشد.','VALIDATION_ERROR');
  if(isset($data['service_status'])&&!in_array($data['service_status'],['no_request','pending','prepayment','waiting','assigned','cancelled'],true))throw new AuthException(422,'وضعیت سرویس نامعتبر است.','VALIDATION_ERROR');
  if($resource==='accounts'){
   $bank=$merged['bank_name']??null;$account=$merged['bank_account']??null;$iban=$merged['iban']??null;
   if($bank!==null && !in_array((string)$bank,IranBankDetails::banks(),true))throw new AuthException(422,'نام بانک باید از فهرست بانک‌های ایرانی انتخاب شود.','INVALID_BANK');
   if($account!==null && (!is_string($account)||mb_strlen($account)>100||!preg_match('/^[0-9A-Za-z.\/-]+$/D',IranBankDetails::normalize($account))))throw new AuthException(422,'شماره حساب بانکی نامعتبر است.','INVALID_BANK_ACCOUNT');
   if($iban!==null){$iban=IranBankDetails::normalize((string)$iban);if(!PayrollDocuments::validIban($iban))throw new AuthException(422,'شماره شبا معتبر نیست.','INVALID_IBAN');$data['iban']=$iban;}
   if(($account!==null||$iban!==null)&&$bank===null)throw new AuthException(422,'برای حساب بانکی، نام بانک را نیز انتخاب کنید.','BANK_REQUIRED');
  }
  if($resource==='ledger'){
   if(!in_array($merged['direction'],['receipt','payment'],true)||(float)$merged['amount']<=0)throw new AuthException(422,'نوع دریافت/پرداخت یا مبلغ نامعتبر است.','VALIDATION_ERROR');
   $method=(string)($merged['method']??'');
   if($method==='')throw new AuthException(422,'روش دریافت یا پرداخت را انتخاب کنید.','PAYMENT_METHOD_REQUIRED');
   AgencyPaymentMethods::assertUsable($aid,$method,$id?(string)($existing['method']??''):null);
   $accountId=$merged['company_account_id']??null;
   if($accountId===null||$accountId===''){
     if(!$id)throw new AuthException(422,'حساب دریافت یا پرداخت شرکت را انتخاب کنید.','COMPANY_ACCOUNT_REQUIRED');
   }else{
     if(!ctype_digit((string)$accountId)||(int)$accountId<1)throw new AuthException(422,'حساب شرکت معتبر نیست.','COMPANY_ACCOUNT_INVALID');
     $bankQuery=$pdo->prepare('SELECT id FROM accounting_accounts WHERE id=? AND agency_id=? AND is_active=1');
     $bankQuery->execute([(int)$accountId,$aid]);
     if(!$bankQuery->fetchColumn())throw new AuthException(422,'حساب شرکت باید فعال و متعلق به همین شرکت باشد.','CROSS_SCOPE_REFERENCE');
   }
   self::party($pdo,$aid,(string)$merged['party_type'],(int)$merged['party_id']);
   if(!$id)$data['created_by']=$uid;
  }
  if($resource==='messages'&&!empty($merged['recipient_id']))self::party($pdo,$aid,(string)($merged['recipient_type']??''),(int)$merged['recipient_id']);
  if($resource==='messages'&&($merged['channel']??'internal')==='sms'){
   $target=['student'=>'students','driver'=>'drivers'][$merged['recipient_type']??'']??null;
   if(!$target||empty($merged['recipient_id']))throw new AuthException(422,'گیرنده پیامک باید دانش‌آموز یا راننده مشخص باشد.','VALIDATION_ERROR');
   $recipient=self::get($uid,$aid,$target,(int)$merged['recipient_id']);$mobile=(string)($recipient['mobile']??'');if(!preg_match('/^09\d{9}$/',$mobile))throw new AuthException(422,'شماره همراه گیرنده معتبر نیست.','VALIDATION_ERROR');$data['recipient_mobile']=$mobile;
  }
  if(in_array($resource,['wallets','contracts','invoices'],true)){
   $type=$merged[$resource==='wallets'?'owner_type':'party_type']??null;$party=$merged[$resource==='wallets'?'owner_id':'party_id']??null;
   if($party!==null)self::party($pdo,$aid,(string)$type,(int)$party);
  }
  if($resource==='drivers'&&isset($data['vehicle_id'])){
   $target=$pdo->prepare('SELECT is_active FROM vehicles WHERE id=? AND agency_id=? LIMIT 1');
   $target->execute([(int)$data['vehicle_id'],$aid]);
   $isActive=$target->fetchColumn();
   if($isActive!==false&&(int)$isActive!==1)
    throw new AuthException(422,'خودروی انتخاب‌شده غیرفعال است؛ ابتدا خودرو را فعال کنید.','VEHICLE_NOT_AVAILABLE');
  }
  self::validateRelations($pdo,$aid,$c['table'],$data);
  if(isset($data['amount']) && (!is_numeric($data['amount']) || (float)$data['amount']<0))throw new AuthException(422,'مبلغ نامعتبر است.','VALIDATION_ERROR');
  if(isset($data['capacity']) && (!ctype_digit((string)$data['capacity']) || (int)$data['capacity']<1 || (int)$data['capacity']>1000))throw new AuthException(422,'ظرفیت نامعتبر است.','VALIDATION_ERROR');
  if($id&&$resource==='services'){
   $p=$pdo->prepare('SELECT id FROM services WHERE id=:id AND agency_id=:a FOR UPDATE');$p->execute(['id'=>$id,'a'=>$aid]);
   $p=$pdo->prepare('SELECT COUNT(*) FROM service_students WHERE service_id=:s');$p->execute(['s'=>$id]);$count=(int)$p->fetchColumn();
   // Prevent silent reassignment from erasing the historical driver basis.
   // Approved driver-change requests update services directly and retain
   // their dated decision; generic service editing may not bypass that path.
   if($count>0 && (int)($existing['driver_id']??0)>0
     && array_key_exists('driver_id',$data)
     && (int)($data['driver_id']??0)!==(int)$existing['driver_id'])
    throw new AuthException(409,'برای تغییر راننده سرویس دارای دانش‌آموز، درخواست تغییر راننده را ثبت و تأیید کنید.','DRIVER_CHANGE_APPROVAL_REQUIRED');
   if(isset($data['capacity'])&&(int)$data['capacity']<$count)throw new AuthException(409,'ظرفیت از دانش‌آموزان تخصیص‌یافته کمتر است.','CAPACITY_EXCEEDED');
   if($count&&isset($data['school_id'])&&(int)$data['school_id']!==(int)$existing['school_id'])throw new AuthException(409,'ابتدا تخصیص دانش‌آموزان سرویس را حذف کنید.','SCHOOL_MISMATCH');
   if(isset($data['is_active'])&&(int)$data['is_active']===1&&(int)$existing['is_active']===0){
    if(str_starts_with((string)$existing['code'],'mehr1405-d')){
     $q=$pdo->prepare("SELECT v.capacity FROM drivers d JOIN vehicles v ON v.id=d.vehicle_id AND v.agency_id=d.agency_id AND v.is_active=1
      WHERE d.id=? AND d.agency_id=? AND d.is_active=1 AND d.status='active' FOR UPDATE");
     $q->execute([(int)$merged['driver_id'],$aid]);$vehicleCapacity=$q->fetchColumn();
     if($vehicleCapacity===false)throw new AuthException(422,'برای فعال‌سازی پیش‌نویس مهر، راننده تأییدشده و خودروی فعال لازم است.','DRIVER_NOT_ELIGIBLE');
     if((int)$merged['capacity']>(int)$vehicleCapacity||$count>(int)$merged['capacity'])
      throw new AuthException(409,'ظرفیت سرویس یا تعداد اعضا با ظرفیت خودرو سازگار نیست.','CAPACITY_EXCEEDED');
     $q=$pdo->prepare('SELECT s.agency_id,s.school_id,s.is_active,s.service_status FROM service_students ss JOIN students s ON s.id=ss.student_id WHERE ss.service_id=? ORDER BY s.id FOR UPDATE');
     $q->execute([$id]);
     foreach($q->fetchAll() as $student){
      if((int)$student['agency_id']!==$aid||(int)$student['school_id']!==(int)$merged['school_id']||!(int)$student['is_active']||$student['service_status']==='cancelled')
       throw new AuthException(409,'مدرسه یا وضعیت یکی از دانش‌آموزان پیش‌نویس تغییر کرده است.','ASSIGNMENT_CONFLICT');
     }
     $data['status']='active';
    }
    $q=$pdo->prepare('SELECT COUNT(*) FROM service_students old JOIN service_students other ON other.student_id=old.student_id AND other.service_id<>old.service_id JOIN services sv ON sv.id=other.service_id WHERE old.service_id=:id AND sv.agency_id=:a AND sv.is_active=1');$q->execute(['id'=>$id,'a'=>$aid]);if((int)$q->fetchColumn()>0)throw new AuthException(409,'برخی دانش‌آموزان سرویس فعال دیگری دارند.','ALREADY_ASSIGNED');
   }
  }
  if($id&&$resource==='students'&&(isset($data['school_id'])||isset($data['service_status']))){
   $schoolChanged=isset($data['school_id'])&&(int)$data['school_id']!==(int)$existing['school_id'];
   $statusChanged=isset($data['service_status'])&&(string)$data['service_status']!==(string)$existing['service_status'];
   if($schoolChanged||$statusChanged){
    $p=$pdo->prepare("SELECT s.id,s.title,s.school_id,s.status,s.is_active,
      EXISTS(SELECT 1 FROM service_schools sc WHERE sc.service_id=s.id AND sc.school_id=?) AS linked_school
      FROM service_students ss JOIN services s ON s.id=ss.service_id
      WHERE ss.student_id=? AND s.agency_id=? ORDER BY s.id");
    $targetSchool=(int)($data['school_id']??$existing['school_id']);
    $p->execute([$targetSchool,$id,$aid]);$memberships=$p->fetchAll(\PDO::FETCH_ASSOC);
    $active=array_values(array_filter($memberships,static fn($s)=>(int)$s['is_active']===1&&$s['status']!=='cancelled'));
    $assigned=count($active)>0;
    $details=['studentId'=>(int)$id,'previousSchoolId'=>(int)$existing['school_id'],'requestedSchoolId'=>$targetSchool,
      'previousStatus'=>$existing['service_status'],'requestedStatus'=>$data['service_status']??$existing['service_status'],
      'activeAssignment'=>$assigned,'services'=>$memberships];
    if($schoolChanged){
     foreach($memberships as $s){
      if($s['status']!=='cancelled'&&(int)$s['school_id']!==$targetSchool&&!(int)$s['linked_school'])
       throw new AuthException(409,'مدرسه انتخابی در سرویس تخصیص‌یافته تعریف نشده است: '.$s['title'],'ASSIGNMENT_CONFLICT',$details);
     }
    }
    if($statusChanged&&($assigned!==($data['service_status']==='assigned')))
     throw new AuthException(409,$assigned?'دانش‌آموز سرویس فعال دارد؛ تغییر وضعیت باید از مسیر مدیریت تخصیص انجام شود.':'دانش‌آموز تخصیص فعال ندارد؛ ابتدا سرویس مرتبط را فعال کنید یا دانش‌آموز را به سرویس فعال تخصیص دهید.','ASSIGNMENT_CONFLICT',$details);
   }
  }
  if(!$id&&$resource==='students'&&($data['service_status']??'')==='assigned')throw new AuthException(422,'ابتدا دانش‌آموز را ثبت و سپس به سرویس تخصیص دهید.','ASSIGNMENT_CONFLICT');
  $dependencyApproval=$id?FinancialDependencyReview::authorizeSave(
   $uid,$aid,$resource,(int)$id,array_merge($b,array_intersect_key($data,array_flip(['monthly_fee','driver_base_monthly','agreed_amount']))),$pdo):null;
  $wasCreate=!$id;
  if(!$id){$data['agency_id']=$aid;if(in_array('uuid',thisColumns($c['table'],$pdo),true))$data['uuid']=Uuid::v4();$cols=array_keys($data);$sql='INSERT INTO '.$c['table'].' ('.implode(',',$cols).') VALUES ('.implode(',',array_map(fn($x)=>':'.$x,$cols)).')';$st=$pdo->prepare($sql);$st->execute($data);$id=(int)$pdo->lastInsertId();}
  else{$sets=[];$params=['id'=>$id,'agency'=>$aid];foreach($data as $f=>$v){if($f==='agency_id'||$f==='uuid')continue;$sets[]="$f=:$f";$params[$f]=$v;}if(!$sets&&!$vehicleDriverSpecified)throw new AuthException(422,'تغییری ارسال نشده است.','VALIDATION_ERROR');if($sets)$pdo->prepare('UPDATE '.$c['table'].' SET '.implode(',',$sets).' WHERE id=:id AND agency_id=:agency')->execute($params);}
  if($resource==='ledger'&&$ledgerYearProvided)
   LedgerAcademicYearAttribution::record($pdo,$uid,$aid,(int)$id,$ledgerAcademicYear,$ledgerYearReason,$ledgerYearRequiresReason);
  if($resource==='wallets'){
   $wallet=$pdo->prepare('SELECT * FROM wallets WHERE id=? AND agency_id=? FOR UPDATE');
   $wallet->execute([$id,$aid]);$afterWallet=$wallet->fetch(\PDO::FETCH_ASSOC);
   ReportingEvidence::observeWallet($pdo,$uid,$aid,(int)$id,$wasCreate?null:$existing,$afterWallet);
  }
  if($dependencyApproval!==null)FinancialDependencyReview::recordApproval(
   $pdo,$uid,$aid,$resource,(int)$id,$dependencyApproval);
  if($resource==='vehicles'&&$vehicleDriverSpecified){
   if($vehicleDriverId!==null){
    $driver=$pdo->prepare("SELECT id,vehicle_id FROM drivers WHERE id=? AND agency_id=? AND is_active=1 FOR UPDATE");
    $driver->execute([$vehicleDriverId,$aid]);
    $selectedDriver=$driver->fetch(\PDO::FETCH_ASSOC);
    if(!$selectedDriver)
     throw new AuthException(422,'راننده فعال در شرکت جاری یافت نشد.','DRIVER_NOT_AVAILABLE');
    // Saving capacity or vehicle details with the existing driver is not a
    // reassignment; tolerate legacy duplicate links without changing either.
    if((int)($selectedDriver['vehicle_id']??0)!==(int)$id){
     $other=$pdo->prepare("SELECT id FROM drivers WHERE vehicle_id=? AND agency_id=? AND is_active=1 AND id<>? LIMIT 1 FOR UPDATE");
     $other->execute([$id,$aid,$vehicleDriverId]);
     if($other->fetchColumn())
      throw new AuthException(409,'این خودرو پیش‌تر به راننده دیگری تخصیص یافته است؛ ابتدا اتصال قبلی را اصلاح کنید.','VEHICLE_ASSIGNED_TO_OTHER_DRIVER');
     if((int)($data['is_active']??$existing['is_active']??1)!==1)
      throw new AuthException(422,'ابتدا خودرو را فعال کنید، سپس راننده را به آن تخصیص دهید.','VEHICLE_NOT_AVAILABLE');
     self::saveRecord($uid,$aid,'drivers',['vehicleId'=>$id],$vehicleDriverId);
    }
   }elseif($id){
    // An explicit empty selection clears only the existing active driver,
    // and never touches a driver belonging to another company.
    $current=$pdo->prepare('SELECT id FROM drivers WHERE agency_id=? AND vehicle_id=? AND is_active=1 FOR UPDATE');
    $current->execute([$aid,$id]);
    foreach($current->fetchAll(\PDO::FETCH_COLUMN) as $driverId)
     self::saveRecord($uid,$aid,'drivers',['vehicleId'=>null],(int)$driverId);
   }
  }
  // Reassigning a driver's vehicle must immediately synchronize all active
  // services with its class and capacity, rather than waiting for a service edit.
  if($resource==='drivers'&&isset($data['vehicle_id'])&&(int)$data['vehicle_id']>0){
   $other=$pdo->prepare('SELECT id FROM drivers WHERE agency_id=? AND vehicle_id=? AND id<>? AND is_active=1 LIMIT 1 FOR UPDATE');
   $other->execute([$aid,(int)$data['vehicle_id'],$id??0]);
   if($other->fetchColumn())throw new AuthException(409,'این خودرو قبلاً به راننده فعال دیگری اختصاص یافته است.','VEHICLE_ASSIGNED_TO_OTHER_DRIVER');
   $vehicle=$pdo->prepare('SELECT is_active FROM vehicles WHERE id=? AND agency_id=? FOR UPDATE');
   $vehicle->execute([(int)$data['vehicle_id'],$aid]);
   if((int)$vehicle->fetchColumn()!==1)
    throw new AuthException(422,'خودروی انتخاب‌شده غیرفعال است؛ ابتدا آن را از قسمت خودروها فعال کنید.','VEHICLE_NOT_AVAILABLE');
  }
  if($resource==='drivers'&&$id&&array_key_exists('vehicle_id',$data)
     &&(int)($existing['vehicle_id']??0)!==(int)($data['vehicle_id']??0)
     &&(int)($data['vehicle_id']??0)>0){
   // A driver can switch between vehicles freely only when their tariff classes
   // match. Crossing classes requires the explicitly consented, effective-dated
   // vehicle workflow; otherwise this path silently reprices all students.
   if((int)($existing['vehicle_id']??0)>0){
    $classCompare=$pdo->prepare("SELECT id,tariff_vehicle_class FROM vehicles WHERE agency_id=? AND id IN (?,?) FOR UPDATE");
    $classCompare->execute([$aid,(int)$existing['vehicle_id'],(int)$data['vehicle_id']]);
    $classes=[];
    foreach($classCompare->fetchAll(\PDO::FETCH_ASSOC) as $vehicleRow)
     $classes[(int)$vehicleRow['id']]=(int)($vehicleRow['tariff_vehicle_class']??0);
    $previousClass=$classes[(int)$existing['vehicle_id']]??0;
    $incomingClass=$classes[(int)$data['vehicle_id']]??0;
    if($previousClass!==$incomingClass)
     throw new AuthException(409,'تعویض خودرو باعث تغییر کلاس تعرفه می‌شود؛ ابتدا در بخش خودروها فرایند تأیید تاریخ‌دار تغییر کلاس را انجام دهید.','VEHICLE_CLASS_WORKFLOW_REQUIRED');
   }
   $vehicleCheck=$pdo->prepare('SELECT capacity,is_active FROM vehicles WHERE id=? AND agency_id=? FOR UPDATE');
   $vehicleCheck->execute([(int)$data['vehicle_id'],$aid]);$targetVehicle=$vehicleCheck->fetch(\PDO::FETCH_ASSOC);
   if(!$targetVehicle||(int)$targetVehicle['is_active']!==1)
    throw new AuthException(422,'خودروی انتخابی باید در شرکت جاری ثبت و فعال باشد.','VEHICLE_NOT_AVAILABLE');
   $occupancy=$pdo->prepare('SELECT sv.id,COUNT(ss.student_id) assigned FROM services sv
     LEFT JOIN service_students ss ON ss.service_id=sv.id
     WHERE sv.agency_id=? AND sv.driver_id=? AND sv.is_active=1 GROUP BY sv.id');
   $occupancy->execute([$aid,$id]);
   foreach($occupancy->fetchAll(\PDO::FETCH_ASSOC) as $currentService)
    if((int)$currentService['assigned']>(int)$targetVehicle['capacity'])
     throw new AuthException(409,'ظرفیت خودروی انتخابی کمتر از تعداد دانش‌آموزان سرویس فعال است؛ ابتدا ظرفیت یا تخصیص را اصلاح کنید.','VEHICLE_CAPACITY_TOO_SMALL');
   $linked=$pdo->prepare('SELECT id,fee_source FROM services WHERE agency_id=? AND driver_id=? AND is_active=1');
   $linked->execute([$aid,$id]);
   foreach($linked->fetchAll(\PDO::FETCH_ASSOC) as $service)
    ServicePricing::synchronizeServiceVehicle($pdo,$aid,(int)$service['id'],(string)($service['fee_source']??'taxi'),true,true);
   // Unlike routine capacity reconciliation, a vehicle replacement must
   // also reduce service capacity when the new vehicle has fewer seats.
   $pdo->prepare('UPDATE services SET capacity=? WHERE agency_id=? AND driver_id=? AND is_active=1')
    ->execute([(int)$targetVehicle['capacity'],$aid,$id]);
  }
  // Vehicle seating capacity must be reflected by assigned services, including older unsynchronized records.
  // Both writes share the current transaction; existing assignments are untouched.
  // Changing a vehicle's official class reprices all linked service
  // assignments in this transaction; an invalid tariff rolls everything back.
  if($resource==='vehicles'&&$id&&array_key_exists('tariff_vehicle_class',$data)){
   $linked=$pdo->prepare("SELECT sv.id,sv.fee_source FROM services sv
    JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
    WHERE sv.agency_id=? AND d.vehicle_id=? AND sv.is_active=1");
   $linked->execute([$aid,$id]);
   foreach($linked->fetchAll(\PDO::FETCH_ASSOC) as $linkedService)
    ServicePricing::synchronizeServiceVehicle($pdo,$aid,(int)$linkedService['id'],
      (string)($linkedService['fee_source']??'taxi'));
  }
  if($resource==='vehicles'&&$id&&isset($data['capacity'])){
   $newCapacity=(int)$data['capacity'];
   $sync=$pdo->prepare("UPDATE services sv JOIN drivers d ON d.id=sv.driver_id AND d.agency_id=sv.agency_id
    SET sv.capacity=:capacity
    WHERE sv.agency_id=:agency AND sv.is_active=1 AND d.is_active=1
      AND d.vehicle_id=:vehicle AND sv.capacity<:limit_capacity");
   $sync->execute(['capacity'=>$newCapacity,'agency'=>$aid,'vehicle'=>$id,'limit_capacity'=>$newCapacity]);
  }
  // Editing student tuition must refresh the stored driver net for every
  // linked service, keeping old caches and printed amounts consistent.
  if($resource==='students'&&array_intersect(['monthly_fee','driver_base_monthly','fee_source'],array_keys($data))){
   $linked=$pdo->prepare('SELECT DISTINCT sv.id FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=? WHERE ss.student_id=? AND sv.is_active=1');
   $linked->execute([$aid,$id]);
   foreach($linked->fetchAll(\PDO::FETCH_COLUMN) as $serviceId){
    $gross=ServiceFinancialBasis::grossOfService($pdo,$aid,(int)$serviceId);
    $net=ServiceFinancialBasis::payableOfService($pdo,$aid,(int)$serviceId)['net_earned'];
    $pdo->prepare('UPDATE services SET monthly_fee=? WHERE id=? AND agency_id=?')->execute([$net,$serviceId,$aid]);
   }
  }
  if($resource==='students'&&array_intersect(['monthly_fee','driver_base_monthly','fee_source','tariff_distance_km','tariff_vehicle_class','grade','school_id','academic_year'],array_keys($data))) {
   StudentServiceBilling::sync($pdo,$aid,(int)$id);
  }
  if($distanceChanged)ContractDocuments::repriceStudentAfterDistanceChange($pdo,$uid,$aid,(int)$id);
  if($resource==='services'&&!empty($data['school_id']))$pdo->prepare('INSERT IGNORE INTO service_schools(service_id,school_id) VALUES(?,?)')->execute([$id,$data['school_id']]);
  if($resource==='services'&&!$wasCreate)
   ServicePricing::setDriverVehicleType($pdo,$aid,(int)($merged['driver_id']??0),$b);
  // Every service edit re-checks the driver's CURRENT registered vehicle,
  // including changing the driver without explicitly changing fee source.
  if($resource==='services'&&!$wasCreate){
   $driverChanged=isset($data['driver_id'])&&(int)$data['driver_id']!==(int)($existing['driver_id']??0);
   $sourceChanged=(string)($data['fee_source']??'taxi')!==(string)($existing['fee_source']??'taxi');
   ServicePricing::synchronizeServiceVehicle($pdo,$aid,(int)$id,
    (string)($data['fee_source']??$merged['fee_source']??'taxi'),
    $driverChanged||$sourceChanged,$driverChanged||$sourceChanged);
  }
  if($resource==='services'&&(isset($data['is_active'])||isset($data['status'])))self::syncStudentStatus($pdo,$aid,$id,(int)($merged['is_active']??1)===1&&($merged['status']??'draft')!=='cancelled');
  if($resource==='students'&&isset($data['is_active'])){
   if((int)$data['is_active']===0)self::releaseStudent($pdo,$uid,$aid,$id);
   elseif($id&&(int)($existing['is_active']??1)===0){
    // Deactivation removes assignments and marks the student cancelled. Restoring
    // only is_active leaves the student invisible in every service picker.
    $linked=$pdo->prepare("SELECT COUNT(*) FROM service_students ss JOIN services sv ON sv.id=ss.service_id WHERE ss.student_id=? AND sv.agency_id=? AND sv.is_active=1 AND sv.status<>'cancelled'");
    $linked->execute([$id,$aid]);
    $pdo->prepare('UPDATE students SET service_status=? WHERE id=? AND agency_id=?')
     ->execute([(int)$linked->fetchColumn()>0?'assigned':'waiting',$id,$aid]);
   }
  }
  $s=$pdo->prepare('SELECT * FROM '.$c['table'].' WHERE id=:id AND agency_id=:agency');$s->execute(['id'=>$id,'agency'=>$aid]);$row=$s->fetch();if(!$row)throw new AuthException(404,'رکورد پیدا نشد.','NOT_FOUND');
  if($resource==='ledger'&&$wasCreate&&($b['sendReceiptSms']??false)===true)\ServiceYar\Integrations\SmsCenter::queueLedgerReceipt($pdo,$aid,(int)$id);
  self::activity($pdo,$aid,$uid,$wasCreate?'create':'update',$c['table'],$id);return $row;
 }
 private static function validateRelations(\PDO $pdo,int $aid,string $table,array $data): void {
  $relations=[
   'students'=>['school_id'=>'schools'],'drivers'=>['vehicle_id'=>'vehicles'],'services'=>['school_id'=>'schools','driver_id'=>'drivers','pack_id'=>'packs'],
   'driver_work'=>['driver_id'=>'drivers','service_id'=>'services'],'driver_payments'=>['driver_id'=>'drivers'],
   'school_charges'=>['school_id'=>'schools'],'service_charges'=>['service_id'=>'services'],'payments'=>['invoice_id'=>'invoices'],
   'driver_changes'=>['service_id'=>'services','old_driver_id'=>'drivers','new_driver_id'=>'drivers'],
   'driver_ratings'=>['driver_id'=>'drivers'],'parent_reports'=>['student_id'=>'students'],'accounting_accounts'=>['parent_id'=>'accounting_accounts']
  ];
  foreach($relations[$table]??[] as $field=>$parent){
   if(!isset($data[$field])||$data[$field]===''||$data[$field]===null)continue;
   if(!ctype_digit((string)$data[$field])||(int)$data[$field]<1)throw new AuthException(422,'شناسه ارتباط نامعتبر است.','VALIDATION_ERROR');
   $active=in_array('is_active',thisColumns($parent,$pdo),true)?' AND is_active=1':'';
   $q=$pdo->prepare("SELECT 1 FROM {$parent} WHERE id=:id AND agency_id=:a$active LIMIT 1");$q->execute(['id'=>(int)$data[$field],'a'=>$aid]);
   if(!$q->fetchColumn())throw new AuthException(422,'ارتباط انتخاب‌شده خارج از محدوده سازمان است.','CROSS_SCOPE_REFERENCE');
  }
 }
 public static function party(\PDO $pdo,int $aid,string $type,int $id): void {
  $table=['student'=>'students','driver'=>'drivers','school'=>'schools','agency'=>'agencies'][$type]??null;
  if(!$table||$id<1)throw new AuthException(422,'طرف حساب نامعتبر است.','VALIDATION_ERROR');
  $sql=$table==='agencies'?'SELECT 1 FROM agencies WHERE id=:id AND id=:a':'SELECT 1 FROM '.$table.' WHERE id=:id AND agency_id=:a';
  $q=$pdo->prepare($sql);$q->execute(['id'=>$id,'a'=>$aid]);if(!$q->fetchColumn())throw new AuthException(422,'طرف حساب خارج از محدوده شرکت است.','CROSS_SCOPE_REFERENCE');
 }

 private static function activity(\PDO $pdo,int $aid,int $uid,string $action,string $entity,int $entityId): void { try{$q=$pdo->prepare('INSERT INTO activity_logs(agency_id,user_id,action,entity_type,entity_id) VALUES(:a,:u,:x,:t,:i)');$q->execute(['a'=>$aid,'u'=>$uid,'x'=>$action,'t'=>$entity,'i'=>$entityId]);}catch(\Throwable $e){error_log('[ServiceYar][activity] evidence unavailable');} }
 public static function assignStudent(int $uid,int $aid,int $serviceId,int $studentId,?string $pickupAddress=null,?int $order=null,?string $effectiveFrom=null,?string $startReason=null,?int $restorePeriodId=null,?string $restoreExpectedEnd=null): array {
  return OperationsService::assign($uid,$aid,$serviceId,$studentId,$pickupAddress,$order,$effectiveFrom,$startReason,$restorePeriodId,$restoreExpectedEnd);
 }
 public static function removeStudent(int $uid,int $aid,int $serviceId,int $studentId): void {
  Authorization::requirePermission($uid,'services.manage');Authorization::requireAgencyAccess($uid,$aid);$pdo=Connection::get();
  OperationsService::transaction(function(\PDO $pdo)use($aid,$serviceId,$studentId){PayrollAssignmentDates::close($pdo,$aid,$serviceId,$studentId);$q=$pdo->prepare('DELETE ss FROM service_students ss JOIN services s ON s.id=ss.service_id WHERE ss.service_id=:s AND ss.student_id=:st AND s.agency_id=:a');$q->execute(['s'=>$serviceId,'st'=>$studentId,'a'=>$aid]);if($q->rowCount()<1)throw new AuthException(404,'تخصیص سرویس پیدا نشد.','NOT_FOUND');$q=$pdo->prepare("UPDATE students SET service_status='waiting' WHERE id=:id AND agency_id=:a AND NOT EXISTS(SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id WHERE ss.student_id=:st AND sv.agency_id=:agency AND sv.is_active=1)");$q->execute(['id'=>$studentId,'a'=>$aid,'st'=>$studentId,'agency'=>$aid]);});self::activity($pdo,$aid,$uid,'remove_student','services',$serviceId);
 }
 public static function serviceStudents(int $uid,int $aid,int $serviceId): array {
  Authorization::requirePermission($uid,'services.view');Authorization::requireAgencyAccess($uid,$aid);
  // The annual educational duration must use the same rule as invoicing and
  // reconciliation; do not silently assume nine months for unknown grades.
  $months=ServiceFinancialBasis::monthsSql('st.grade','sc.education_levels','sc.school_type');
  $pdo=Connection::get();
  $startDate=PayrollAssignmentDates::schemaReady($pdo)?'(SELECT MAX(ad.effective_from) FROM service_assignment_effective_dates ad WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=st.id AND ad.effective_to IS NULL)':'NULL';
  $testAssignmentReason=PayrollAssignmentDates::schemaReady($pdo)?"EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=st.id AND ad.effective_to IS NULL AND (ad.reason LIKE '%تست%' OR ad.reason LIKE '%آزمایش%' OR LOWER(ad.reason) LIKE '%test%'))":'0';
  $endDate=PayrollAssignmentDates::schemaReady($pdo)?'(CASE WHEN EXISTS(SELECT 1 FROM service_assignment_effective_dates current_ad WHERE current_ad.agency_id=s.agency_id AND current_ad.service_id=s.id AND current_ad.student_id=st.id AND current_ad.effective_to IS NULL) THEN NULL ELSE (SELECT MAX(ad.effective_to) FROM service_assignment_effective_dates ad WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=st.id AND ad.effective_to IS NOT NULL) END)':'NULL';
  $suspendedStatus=SchoolServiceChangeCenter::schemaReady($pdo)?' (CASE WHEN (SELECT sc.event_type FROM school_service_change_events sc
    WHERE sc.agency_id=s.agency_id AND sc.service_id=s.id AND sc.student_id=st.id
      AND sc.status=\'applied\' AND sc.event_type IN (\'suspend\',\'terminate\',\'detach\',\'transfer\',\'resume\')
    ORDER BY sc.id DESC LIMIT 1)=\'suspend\' THEN \'suspended\' ELSE \'terminated\' END)':'\'terminated\'';
  $periodStatus=PayrollAssignmentDates::schemaReady($pdo)?'(CASE WHEN EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=st.id AND ad.effective_to IS NULL) THEN \'active\' WHEN EXISTS(SELECT 1 FROM service_assignment_effective_dates ad WHERE ad.agency_id=s.agency_id AND ad.service_id=s.id AND ad.student_id=st.id) THEN '.$suspendedStatus.'
    ELSE \'pending_replacement\' END)':'\'pending_replacement\'';
  $q=$pdo->prepare("SELECT st.id,st.uuid,st.first_name,st.last_name,st.grade,st.national_code,st.is_active,
   st.created_at AS student_created_at,s.created_at AS service_created_at,$startDate AS actual_service_start,$testAssignmentReason AS has_test_assignment_reason,$endDate AS actual_service_end,$periodStatus AS actual_service_status,
   st.tariff_distance_km,st.tariff_vehicle_class,st.monthly_fee,st.driver_base_monthly,
   st.grade AS student_grade,sc.school_type AS school_type,
   $months AS annual_months,
   ss.pickup_address,ss.pickup_order FROM service_students ss
   JOIN students st ON st.id=ss.student_id AND st.agency_id=:agency_student
   LEFT JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
   JOIN services s ON s.id=ss.service_id AND s.agency_id=st.agency_id
   WHERE ss.service_id=:s AND s.agency_id=:a
   ORDER BY ss.pickup_order,st.last_name,st.first_name");
  $q->execute(['agency_student'=>$aid,'s'=>$serviceId,'a'=>$aid]);return $q->fetchAll();
 }
 /**
  * Permanent erasure is only permitted for an inactive, unreferenced student.
  * Never cascade into financial documents, contracts, attendance or services.
  */
 public static function permanentlyDeleteStudent(int $uid,int $aid,int $id): void {
  Authorization::requirePermission($uid,'students.manage');
  Authorization::requireAgencyAccess($uid,$aid);
  OperationsService::transaction(function(\PDO $pdo)use($uid,$aid,$id){
   $q=$pdo->prepare('SELECT id,is_active FROM students WHERE id=? AND agency_id=? FOR UPDATE');
   $q->execute([$id,$aid]);$student=$q->fetch(\PDO::FETCH_ASSOC);
   if(!$student)throw new AuthException(404,'دانش‌آموز یافت نشد.','NOT_FOUND');
   if((int)$student['is_active']!==0)throw new AuthException(409,'برای حذف دائمی ابتدا دانش‌آموز را غیرفعال کنید.','STUDENT_DEACTIVATE_FIRST');
   $references=[
    ['service_students','student_id'],['contracts','party_id'],['invoices','party_id'],
    ['ledger_entries','party_id'],['student_contract_invoices','student_id'],
    ['student_service_debt_invoices','student_id'],['guardians','student_id'],
    ['parent_reports','student_id']
   ];
   $tables=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE()")->fetchAll(\PDO::FETCH_ASSOC);
   $columns=[];
   foreach($tables as $column){
    $columns[$column['TABLE_NAME']][$column['COLUMN_NAME']]=true;
    if($column['COLUMN_NAME']==='student_id' && $column['TABLE_NAME']!=='students')$references[]=[$column['TABLE_NAME'],'student_id'];
   }
   // Include unforeseen foreign-key dependencies, including tables added later.
   $fk=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='students' AND REFERENCED_COLUMN_NAME='id'")->fetchAll(\PDO::FETCH_ASSOC);
   foreach($fk as $row)$references[]=[$row['TABLE_NAME'],$row['COLUMN_NAME']];
   $references=array_unique(array_map('json_encode',$references));
   foreach($references as $ref){
    [$table,$column]=json_decode($ref,true);
    if($table==='students'||!isset($columns[$table][$column]))continue;
    if(!preg_match('/^[a-zA-Z0-9_]+$/D',$table)||!preg_match('/^[a-zA-Z0-9_]+$/D',$column))continue;
    $where='`'.$column.'`=?';
    if($table==='contracts'||$table==='invoices'||$table==='ledger_entries')$where.=" AND party_type='student'";
    if(isset($columns[$table]['agency_id']))$where.=" AND agency_id=?";
    $check=$pdo->prepare("SELECT 1 FROM `".$table."` WHERE ".$where." LIMIT 1");
    $check->execute(isset($columns[$table]['agency_id'])?[$id,$aid]:[$id]);
    if($check->fetchColumn())throw new AuthException(409,'حذف دائمی ممکن نیست؛ این دانش‌آموز دارای اطلاعات مرتبط یا سوابق مالی است. ابتدا وابستگی‌ها را بررسی کنید.','STUDENT_HAS_DEPENDENCIES');
   }
   $pdo->prepare('DELETE FROM students WHERE id=? AND agency_id=? AND is_active=0')->execute([$id,$aid]);
   self::activity($pdo,$aid,$uid,'permanent_delete','students',$id);
  });
 }
 public static function delete(int $uid,int $aid,string $resource,int $id): void {
  $c=self::cfg($resource);Authorization::requirePermission($uid,$c['permission'].'.manage');Authorization::requireAgencyAccess($uid,$aid);self::get($uid,$aid,$resource,$id);$pdo=Connection::get();$columns=thisColumns($c['table'],$pdo);
  if(!in_array('is_active',$columns,true))throw new AuthException(422,'این سابقه قابل غیرفعال‌سازی نیست؛ وضعیت آن را ویرایش کنید.','DELETE_UNSUPPORTED');
  OperationsService::transaction(function(\PDO $pdo)use($c,$id,$aid,$resource,$uid){FinancialPosting::assertEditable($aid,$resource,$id);$pdo->prepare("UPDATE {$c['table']} SET is_active=0 WHERE id=:id AND agency_id=:agency")->execute(['id'=>$id,'agency'=>$aid]);if($resource==='services')self::syncStudentStatus($pdo,$aid,$id,false);if($resource==='students')self::releaseStudent($pdo,$uid,$aid,$id);});self::activity($pdo,$aid,$uid,'deactivate',$c['table'],$id);
 }
 private static function releaseStudent(\PDO $pdo,int $uid,int $aid,int $id): void {
  $q=$pdo->prepare('SELECT ss.service_id FROM service_students ss JOIN services s ON s.id=ss.service_id WHERE ss.student_id=:id AND s.agency_id=:a');$q->execute(['id'=>$id,'a'=>$aid]);$services=$q->fetchAll(\PDO::FETCH_COLUMN);
  $pdo->prepare('DELETE ss FROM service_students ss JOIN services s ON s.id=ss.service_id WHERE ss.student_id=:id AND s.agency_id=:a')->execute(['id'=>$id,'a'=>$aid]);
  $pdo->prepare("UPDATE students SET service_status='cancelled' WHERE id=:id AND agency_id=:a")->execute(['id'=>$id,'a'=>$aid]);
  if($services)$pdo->prepare("INSERT INTO activity_logs(agency_id,user_id,action,entity_type,entity_id,metadata) VALUES(:a,:u,'release_student','students',:id,:m)")->execute(['a'=>$aid,'u'=>$uid,'id'=>$id,'m'=>json_encode(['serviceIds'=>$services],JSON_THROW_ON_ERROR)]);
 }
 private static function syncStudentStatus(\PDO $pdo,int $aid,int $serviceId,bool $active): void {
  // Recompute from actual memberships rather than the submitted service flag.
  $q=$pdo->prepare("UPDATE students st JOIN service_students ss ON ss.student_id=st.id
   SET st.service_status=CASE WHEN EXISTS(SELECT 1 FROM service_students s2 JOIN services sv ON sv.id=s2.service_id
    WHERE s2.student_id=st.id AND sv.agency_id=st.agency_id AND sv.is_active=1 AND sv.status<>'cancelled')
    THEN 'assigned' ELSE 'waiting' END
   WHERE ss.service_id=:s AND st.agency_id=:a AND st.is_active=1 AND st.service_status<>'cancelled'");
  $q->execute(['s'=>$serviceId,'a'=>$aid]);
 }
}
function thisColumns(string $table,\PDO $pdo): array { static $cache=[];if(isset($cache[$table]))return $cache[$table];$s=$pdo->query("SHOW COLUMNS FROM $table");return $cache[$table]=$s->fetchAll(\PDO::FETCH_COLUMN); }
