<?php
declare(strict_types=1);
namespace ServiceYar\Auth {
    final class Authorization {
        public static function requireAgencyAccess(...$args):void{}
        public static function requirePermission(...$args):void{}
    }
}
namespace ServiceYar\Database {
    final class Connection {
        public static \PDO $pdo;
        public static function get():\PDO{return self::$pdo;}
    }
}
namespace {
require __DIR__.'/../backend/src/bootstrap.php';
ini_set('display_errors','1');
ini_set('error_log','/dev/stderr');
error_reporting(E_ALL);
use ServiceYar\Domain\FinancialReconstructionService as R;
$dsn=getenv('SERVICEYAR_TEST_DSN')?:'';
if(!$dsn || !preg_match('/(?:^|;)dbname=serviceyar_test(?:;|$)/',$dsn))throw new RuntimeException('Disposable test DSN required');
$p=new PDO($dsn,getenv('SERVICEYAR_TEST_USER')?:'root',getenv('SERVICEYAR_TEST_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$schema='sy_rounding_'.bin2hex(random_bytes(8));
$p->exec('CREATE DATABASE '.$schema);
register_shutdown_function(static function()use($p,$schema){$p->exec('DROP DATABASE '.$schema);});
$p->exec('USE '.$schema);
\ServiceYar\Database\Connection::$pdo=$p;
$_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']='1';
function eq(mixed $a,mixed $b,string $m):void{if($a!==$b)throw new RuntimeException($m.': '.json_encode([$a,$b]));}
foreach([
'agencies'=>'id BIGINT UNSIGNED PRIMARY KEY',
'driver_changes'=>'id INT,agency_id INT,service_id INT,old_driver_id INT,new_driver_id INT,reviewed_at DATETIME,partial_transfer INT,target_service_id INT,status VARCHAR(20)',
'service_driver_transitions'=>'id INT,agency_id INT,service_id INT,driver_change_id INT,old_last_service_date DATE,new_first_service_date DATE',
'services'=>'id BIGINT UNSIGNED PRIMARY KEY,agency_id INT,fee_source VARCHAR(20),status VARCHAR(20),is_active INT',
'drivers'=>'id INT,agency_id INT,first_name VARCHAR(30),last_name VARCHAR(30),vehicle_id INT',
'vehicles'=>'id INT,agency_id INT,tariff_vehicle_class INT',
'vehicle_class_changes'=>'id INT,agency_id INT,old_vehicle_class INT,new_vehicle_class INT,created_at DATETIME,decision_snapshot JSON',
'students'=>'id BIGINT UNSIGNED PRIMARY KEY,agency_id INT,first_name VARCHAR(30),last_name VARCHAR(30),school_id INT,tariff_distance_km INT',
'schools'=>'id INT,agency_id INT,school_type VARCHAR(30),education_levels VARCHAR(30)',
'service_assignment_effective_dates'=>'agency_id INT,service_id INT,student_id INT,effective_from DATE,effective_to DATE',
'contracts'=>'id BIGINT UNSIGNED PRIMARY KEY,agency_id INT,start_date DATE,end_date DATE,amount BIGINT,status VARCHAR(20)',
'invoices'=>'id BIGINT UNSIGNED PRIMARY KEY,agency_id INT,amount BIGINT,status VARCHAR(20)',
'student_contract_invoices'=>'id INT,agency_id INT,student_id INT,academic_year VARCHAR(20),invoice_id INT,contract_id INT',
'vehicle_class_rate_periods'=>'id INT,agency_id INT,service_id INT,subject_id INT,change_id INT,subject_type VARCHAR(30),old_monthly_irr BIGINT,new_monthly_irr BIGINT,old_class INT,new_class INT,effective_date DATE,calculation_snapshot JSON,applied_at DATETIME NULL',
'vehicle_class_debt_adjustments'=>'id INT,agency_id INT,service_id INT,student_id INT,change_id INT,amount_irr BIGINT',
'vehicle_class_contract_appendices'=>'id INT',
'activity_logs'=>'agency_id INT,user_id INT,action VARCHAR(100),entity_type VARCHAR(100),entity_id INT',
'payroll_documents'=>'id BIGINT UNSIGNED PRIMARY KEY',
'accounting_documents'=>'id BIGINT UNSIGNED PRIMARY KEY',
// Minimal prerequisite shapes for this isolated rounding-only fixture.
// The full schemas are exercised by the migration/transport and readiness tests.
'school_service_change_events'=>'id BIGINT UNSIGNED PRIMARY KEY,agency_id BIGINT UNSIGNED',
'school_service_identity_periods'=>'id BIGINT UNSIGNED PRIMARY KEY,agency_id BIGINT UNSIGNED,student_id BIGINT UNSIGNED,service_id BIGINT UNSIGNED,driver_id BIGINT UNSIGNED,vehicle_id BIGINT UNSIGNED,effective_from DATE,effective_to DATE',
'school_service_change_adjustments'=>'id BIGINT UNSIGNED PRIMARY KEY,agency_id BIGINT UNSIGNED',
'service_student_temporary_drivers'=>'id BIGINT UNSIGNED PRIMARY KEY,agency_id BIGINT UNSIGNED',
'student_discounts'=>'id BIGINT UNSIGNED PRIMARY KEY,status VARCHAR(20)',
'student_discount_audit_logs'=>'id BIGINT UNSIGNED PRIMARY KEY',
'student_discount_financial_effects'=>'id BIGINT UNSIGNED PRIMARY KEY',
'student_discount_contract_appendices'=>'id BIGINT UNSIGNED PRIMARY KEY'
] as $table=>$cols)$p->exec("CREATE TABLE $table($cols) ENGINE=InnoDB");
// Run unmodified production migration with real foreign keys in disposable schema.
// A unique disposable schema avoids MySQL temporary-table reopen restrictions.
foreach(['0193_effective_dated_financial_reconstruction.sql','0196_finalized_payroll_reconstruction_deltas.sql',
    '0197_approved_payroll_deduction_policies.sql','0198_historical_assignment_tariff_archives.sql',
    '0199_finalized_payroll_adjustment_settlements.sql','0200_historical_distance_batches.sql'] as $migration){
    $sql=file_get_contents(__DIR__.'/../database/migrations/'.$migration);
    $sql=preg_replace('/^\s*--.*$/m','',$sql);
    foreach(explode(';',$sql) as $s)if(trim($s)!=='')$p->exec($s);
}
\ServiceYar\Domain\FinancialProductionReadiness::requireReady($p);
$p->exec("INSERT INTO agencies VALUES(1);
INSERT INTO driver_changes VALUES(1,1,7,10,20,NULL,0,NULL,'approved');
INSERT INTO service_driver_transitions VALUES(1,1,7,1,'2026-11-01','2026-11-02');
INSERT INTO services VALUES(7,1,'agreed','active',1);
INSERT INTO drivers VALUES(10,1,'Old','Driver',1),(20,1,'New','Driver',2);
INSERT INTO vehicles VALUES(1,1,1),(2,1,2);
INSERT INTO vehicle_class_changes VALUES(1,1,1,2,NOW(),JSON_OBJECT('driverChangeId',1));
INSERT INTO schools VALUES(1,1,'secondary','secondary')");
for($i=1;$i<=3;$i++){
    $p->exec("INSERT INTO students VALUES($i,1,'Student','$i',1,6);
    INSERT INTO service_assignment_effective_dates VALUES(1,7,$i,'2026-11-01',NULL);
    INSERT INTO contracts VALUES($i,1,'2026-11-01','2026-11-03',100,'active');
    INSERT INTO invoices VALUES($i,1,100,'open');
    INSERT INTO student_contract_invoices VALUES($i,1,$i,'1405-1406',$i,$i);
    INSERT INTO vehicle_class_rate_periods VALUES(".(2*$i).",1,7,$i,1,'student_debt',30,60,1,2,'2026-11-02',JSON_OBJECT(),NULL),(".(2*$i+1).",1,7,$i,1,'driver_pay',10,10,1,2,'2026-11-02',JSON_OBJECT(),NULL)");
}
// Three old-driver fractions of 1/3 and three new-driver fractions of 2/3.
$request=['changeRequestId'=>1,'version'=>1];
$preview=R::preview(1,1,$request);
eq($preview['grossByDriver'],[10=>1,20=>2],'independent gross');
$amounts=[];foreach($preview['lines'] as $r)$amounts[$r['driverId']]=($amounts[$r['driverId']]??0)+$r['grossIrr'];
eq($amounts,[10=>1,20=>2],'preview line conservation');
foreach($preview['students'] as $s)eq($s['segments'],array_values(array_filter($preview['lines'],static fn($r)=>$r['studentId']===$s['studentId'])),'student summary parity');
$request+=['confirmed'=>true,'evidenceHash'=>$preview['evidenceHash']];
R::approve(1,1,$request);$applied=R::apply(1,1,$request);
eq($applied['status'],'applied','apply');
foreach(['financial_reconstruction_lines'=>'payroll_gross_irr','financial_reconstruction_payroll_adjustments'=>'gross_irr'] as $table=>$field){
    $rows=$p->query("SELECT driver_id,SUM($field) AS total FROM $table GROUP BY driver_id ORDER BY driver_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    eq(array_map('intval',$rows),[10=>1,20=>2],$table);
}
eq((int)$p->query('SELECT SUM(amount) FROM contracts')->fetchColumn(),300,'original contracts');
eq((int)$p->query('SELECT SUM(amount) FROM invoices')->fetchColumn(),300,'original invoices');
eq(R::apply(1,1,$request)['alreadyApplied'],true,'retry');
eq((int)$p->query('SELECT COUNT(*) FROM financial_reconstruction_lines')->fetchColumn(),6,'no duplicate lines');
// Verify that applied accounting amendments are shown without modifying
// the immutable source contract HTML or leaking a different tenant's data.
$render=new \ReflectionMethod(\ServiceYar\Domain\ContractDocuments::class,'reconstructionAppendixPrint');
$original='<html><body><p>ORIGINAL-SIGNED-CONTRACT</p></body></html>';
$rendered=$render->invoke(null,$p,1,1,$original);
eq(str_contains($rendered,'الحاقیه بازسازی مالی تاریخ‌دار'),true,'Applied reconstruction appendix visible');
eq(str_contains($rendered,'ORIGINAL-SIGNED-CONTRACT'),true,'Original archived text preserved');
eq($render->invoke(null,$p,2,1,$original),$original,'Appendix tenant isolation');
echo "FIN-02 reconstruction preview/apply/database conservation passed\n";
}
