<?php
declare(strict_types=1);

$root=dirname(__DIR__);

$required=[
 'backend/public/index.php',
 'backend/src/Auth/AuthService.php',
 'backend/src/Auth/Authorization.php',
 'backend/src/Domain/DomainService.php',
 'backend/src/Reports/ExportService.php',
 'frontend/index.html',
 'frontend/assets/app.js',
 'database/migrations/0007_auth_sessions.sql'
];

foreach($required as $p){
    if(!is_file($root.'/'.$p)){
        throw new RuntimeException("Missing required file: $p");
    }
}

$files=glob($root.'/database/migrations/*.sql')?:[];
$names=array_map('basename',$files);
$sorted=$names;
sort($sorted,SORT_STRING);

if($names!==$sorted){
    throw new RuntimeException('Migration order is not deterministic.');
}

$prefixes=[];
foreach($names as $name){
    if(!preg_match('/^(\d{4})_/', $name, $m)){
        throw new RuntimeException("Migration filename must start with a four-digit sequence: $name");
    }
    if(isset($prefixes[$m[1]])){
        throw new RuntimeException("Duplicate migration sequence {$m[1]}: {$prefixes[$m[1]]} and $name");
    }
    $prefixes[$m[1]]=$name;
}

$expected=[
 '0001_create_migrations_table.sql',
 '0002_create_core_tables.sql',
 '0003_agency_settings.sql',
 '0004_school_transport_domain.sql',
 '0005_cross_module_tables.sql',
 '0006_security_hardening.sql',
 '0007_auth_sessions.sql'
];

foreach($expected as $name){
    if(!isset($prefixes[substr($name,0,4)]) || $prefixes[substr($name,0,4)]!==$name){
        throw new RuntimeException("Unexpected migration sequence: expected $name");
    }
}

if(($prefixes['0020']??'')==='0020_auth_sessions.sql' || is_file($root.'/database/migrations/002_auth_sessions.sql')){
    throw new RuntimeException('Legacy unordered auth migration is still present.');
}

foreach($files as $file){
    $sql=file_get_contents($file);
    if($sql===false || trim($sql)===''){
        throw new RuntimeException('Empty migration: '.basename($file));
    }
}

$index=file_get_contents($root.'/backend/public/index.php');
if($index===false){
    throw new RuntimeException('Cannot read backend entry point.');
}

$checks=[
 '/api/v1/auth/login',
 '/api/v1/dashboard/summary',
 '/api/v1/reports/export',
 '/api/v1/monitoring/activity',
 '/api/v1/ai/history'
];

foreach($checks as $route){
    if(strpos($index,$route)===false){
        throw new RuntimeException("Missing route: $route");
    }
}

$mutatingChecks=[
 '/api/v1/auth/logout',
 '/api/v1/agencies',
 '/api/v1/settings',
 '/api/v1/holidays',
 '/api/v1/users',
 '/api/v1/ai/conversations',
 '/api/v1/services/',
];
foreach($mutatingChecks as $route){
    $pos=strpos($index,$route);
    if($pos===false)throw new RuntimeException("Missing mutating route family: $route");
    $window=substr($index,max(0,$pos-250),900);
    if(strpos($window,'requireCsrf')===false)throw new RuntimeException("Missing CSRF enforcement near: $route");
}

$domain=file_get_contents($root.'/backend/src/Domain/DomainService.php');
if($domain===false)throw new RuntimeException('Cannot read DomainService.');
foreach(['requirePermission','requireAgencyAccess','validateRelations','activity'] as $guard){
    if(strpos($domain,$guard)===false)throw new RuntimeException("Domain security guard missing: $guard");
}
if(strpos($domain,"rowCount()<1")===false)throw new RuntimeException('Delete/assignment not-found guard missing.');

$bootstrap=file_get_contents($root.'/backend/src/bootstrap.php');
if($bootstrap===false)throw new RuntimeException('Cannot read bootstrap.');
foreach(['Content-Security-Policy','Strict-Transport-Security','X-Content-Type-Options','X-Frame-Options','Referrer-Policy'] as $header){
    if(strpos($bootstrap,$header)===false)throw new RuntimeException("Security header missing: $header");
}

$auth=file_get_contents($root.'/database/migrations/0007_auth_sessions.sql');
if($auth===false || strpos($auth,'CREATE TABLE IF NOT EXISTS user_sessions')===false){
    throw new RuntimeException('Ordered auth migration does not create user_sessions.');
}

$export=file_get_contents($root.'/backend/src/Reports/ExportService.php');
if($export===false)throw new RuntimeException('Cannot read Excel export service.');
$export.=file_get_contents($root.'/backend/src/Reports/ReportRegistry.php').file_get_contents($root.'/backend/src/Reports/ReportEngine.php').file_get_contents($root.'/backend/src/Reports/ReportOutput.php');
foreach(["'schools' =>","'students' =>","'drivers' =>","'services' =>","'invoices' =>","'payments' =>","'driver-work' =>","شناسه","نام مدرسه","autoFilter","inlineStr","ReportEngine::rows","requirePermission","requireAgencyAccess","dateFrom","dateTo","amountMin","amountMax","schoolId","driverId","serviceId"] as $token){
    if(strpos($export,$token)===false)throw new RuntimeException("Excel export schema or safety feature missing: $token");
}
$frontend=file_get_contents($root.'/frontend/assets/app.js');
if($frontend===false)throw new RuntimeException('Cannot read frontend application.');
foreach(["مرکز جامع گزارش‌گیری","reportSearch","reportCustomGroup","data-export","/api/v1/reports/catalog","/api/v1/reports/preview","/api/v1/reports/download","reportEngineColumns","reportSortBy","reportEngineFilters","dateFrom","dateTo","amountMin","amountMax","پاک کردن فیلترها"] as $token){
    if(strpos($frontend,$token)===false)throw new RuntimeException("Excel report UI feature missing: $token");
}
if(str_contains($export,'LIMIT 5000'))throw new RuntimeException('Silent export row cap remains.');
if(strpos($frontend,'در مسیر Phase 11 توسعه داده می‌شود')!==false){
    throw new RuntimeException('Placeholder report screen is still present.');
}

// Legacy databases may not have migration 0019's financial_postings table yet.
// Deletion of an unposted ledger entry must remain a soft-delete, while
// financial sources already attached to a journal remain protected.
$posting=file_get_contents($root.'/backend/src/Domain/FinancialPosting.php');
$domain=file_get_contents($root.'/backend/src/Domain/DomainService.php');
if($posting===false || $domain===false)throw new RuntimeException('Cannot read financial deletion services.');
foreach(['===1146','financial_postings','throw $e;','FINANCIAL_SOURCE_LOCKED'] as $token){
    if(strpos($posting,$token)===false)throw new RuntimeException("Posting protection / legacy fallback missing: $token");
}
foreach(['FinancialPosting::assertEditable($aid,$resource,$id)','SET is_active=0 WHERE id=:id AND agency_id=:agency'] as $token){
    if(strpos($domain,$token)===false)throw new RuntimeException("Ledger soft delete or posting lock missing: $token");
}

echo "Static smoke tests passed.\n";
