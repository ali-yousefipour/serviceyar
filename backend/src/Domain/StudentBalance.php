<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;

/** Student account: non-cancelled invoices are charges; actual cash remains cash
 * even if a charge is cancelled. Refunds are negative ledger receipts. */
final class StudentBalance {
 public static function yearSql(string $column): string {
  $expr="TRIM($column)";
  foreach(['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','/'=>'-',' '=>'','–'=>'-','—'=>'-'] as $from=>$to)
   $expr="REPLACE($expr,'$from','$to')";
  return "CONVERT($expr USING utf8mb4) COLLATE utf8mb4_unicode_ci";
 }
 /**
  * One canonical list of posted student balance facts. Correlated directory
  * expressions and the grouped reporting projection share these predicates.
  */
 private static function sources(bool $receipts): array {
  if($receipts)return [
   ['payments p JOIN invoices i ON i.id=p.invoice_id AND i.agency_id=p.agency_id','p.agency_id','i.party_id','p.amount',"i.party_type='student'"],
   ['ledger_entries le','le.agency_id','le.party_id',"CASE WHEN le.direction='receipt' THEN le.amount ELSE -le.amount END","le.party_type='student' AND le.is_active=1"],
  ];
  $date='DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)';
  $sources=[['invoices i','i.agency_id','i.party_id','i.amount',"i.party_type='student' AND i.status<>'cancelled'"]];
  if(VehicleClassSchema::exists())$sources[]=['vehicle_class_debt_adjustments adj','adj.agency_id','adj.student_id','adj.amount_irr',"adj.effective_date<=$date"];
  if(StudentDiscountSchema::exists())$sources[]=['student_discount_financial_effects sd','sd.agency_id','sd.student_id',"(CASE WHEN sd.event_type='create' THEN -sd.student_discount_irr ELSE sd.student_discount_irr END)","sd.effective_date<=$date"];
  if(SchoolServiceChangeCenter::schemaReady(\ServiceYar\Database\Connection::get()))
   $sources[]=['school_service_change_adjustments adj JOIN school_service_change_events ev ON ev.id=adj.change_event_id AND ev.agency_id=adj.agency_id','adj.agency_id','adj.student_id','adj.amount_irr',
    "adj.status='approved' AND adj.adjustment_kind<>'payroll_correction' AND ev.status='applied' AND ev.effective_from<=$date"];
  if(FinancialReconstructionService::schemaReady(\ServiceYar\Database\Connection::get()))
   $sources[]=['financial_reconstruction_student_debt_adjustments adj JOIN financial_reconstruction_runs r ON r.id=adj.run_id AND r.agency_id=adj.agency_id','adj.agency_id','adj.student_id','adj.amount_irr',
    "r.status='applied' AND adj.effective_from<=$date"];
  return $sources;
 }
 private static function correlated(bool $receipts):string {
  $parts=[];
  foreach(self::sources($receipts) as [$from,$agency,$student,$amount,$where])
   $parts[]="(SELECT COALESCE(SUM($amount),0) FROM $from WHERE $agency=students.agency_id AND $student=students.id AND $where)";
  return '('.implode(' + ',$parts).')';
 }
 public static function invoicesSql(): string {return self::correlated(false);}
 public static function receiptsSql(): string {return self::correlated(true);}
 /** Aggregate each source once for a previously authorized company. No
  * student-by-student financial scans or parallel financial formula. */
 public static function groupedSql(int $agency): string {
  if($agency<1)throw new \InvalidArgumentException('Invalid agency');
  $facts=[];
  foreach([false,true] as $receipts){
   foreach(self::sources($receipts) as [$from,$scope,$student,$amount,$where]){
    $billed=$receipts?'0':"COALESCE(SUM($amount),0)";
    $received=$receipts?"COALESCE(SUM($amount),0)":'0';
    $facts[]="SELECT $student student_id,$billed billed,$received received FROM $from WHERE $scope=$agency AND $where GROUP BY $student";
   }
  }
  return 'SELECT student_id,SUM(billed) billed,SUM(received) received FROM ('.implode(' UNION ALL ',$facts).') facts GROUP BY student_id';
 }
 /** Canonical year key, including the abbreviated 1405-06 form accepted by ContractBilling. */
 public static function academicYearKeySql(string $column): string {
  if(!preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D',$column))throw new \InvalidArgumentException('Invalid SQL year column');
  $normalized=self::yearSql($column);
  $start="SUBSTRING_INDEX($normalized,'-',1)";
  $end="SUBSTRING_INDEX($normalized,'-',-1)";
  return "(CASE WHEN $normalized REGEXP '^1[34][0-9]{2}-[0-9]{2}$' THEN CONCAT($start,'-',LEFT($start,2),$end) ELSE $normalized END)";
 }
 private static function periodExpression(string $expression): string {
  if(!preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D',$expression))throw new \InvalidArgumentException('Invalid SQL period expression');
  return $expression;
 }
 /** Exact posted invoice and signed financial adjustments assigned to one school year. */
 public static function invoicesForAcademicYearSql(string $periodExpression): string {
  $period=self::periodExpression($periodExpression);
  $invoiceYear=self::invoiceYearSql('i');
  $base="(SELECT COALESCE(SUM(i.amount),0) FROM invoices i WHERE i.party_type='student' AND i.party_id=students.id AND i.agency_id=students.agency_id AND i.status<>'cancelled' AND $invoiceYear=$period)";
  if(VehicleClassSchema::exists())$base="($base + (SELECT COALESCE(SUM(adj.amount_irr),0) FROM vehicle_class_debt_adjustments adj WHERE adj.student_id=students.id AND adj.agency_id=students.agency_id AND ".self::academicYearKeySql('adj.academic_year')."=$period AND adj.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)))";
  if(StudentDiscountSchema::exists())$base="($base - (SELECT COALESCE(SUM(CASE WHEN sd.event_type='create' THEN sd.student_discount_irr ELSE -sd.student_discount_irr END),0) FROM student_discount_financial_effects sd WHERE sd.student_id=students.id AND sd.agency_id=students.agency_id AND ".self::academicYearKeySql('sd.academic_year')."=$period AND sd.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)))";
  if(FinancialReconstructionService::schemaReady(\ServiceYar\Database\Connection::get()))
   $base="($base + (SELECT COALESCE(SUM(adj.amount_irr),0) FROM financial_reconstruction_student_debt_adjustments adj JOIN financial_reconstruction_runs r ON r.id=adj.run_id AND r.agency_id=adj.agency_id WHERE adj.agency_id=students.agency_id AND adj.student_id=students.id AND ".self::academicYearKeySql('adj.academic_year')."=$period AND r.status='applied' AND adj.effective_from<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)))";
  // School service-change adjustments have no academic-year link; they remain in the explicit unallocated bucket.
  return $base;
 }
 /** Payments remain attributed to the academic year of their invoice, including cash on cancelled invoices. */
 public static function receiptsForAcademicYearSql(string $periodExpression): string {
  $period=self::periodExpression($periodExpression);
  $invoiceYear=self::invoiceYearSql('i');
  $ledger='0';
  if(LedgerAcademicYearAttribution::schemaReady()){
   $assigned=LedgerAcademicYearAttribution::expression('le');
   $ledger="(SELECT COALESCE(SUM(CASE WHEN le.direction='receipt' THEN le.amount ELSE -le.amount END),0) FROM ledger_entries le WHERE le.agency_id=students.agency_id AND le.party_type='student' AND le.party_id=students.id AND le.is_active=1 AND $assigned=$period)";
  }
  return "((SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN invoices i ON i.id=p.invoice_id AND i.agency_id=p.agency_id WHERE i.party_type='student' AND i.party_id=students.id AND p.agency_id=students.agency_id AND $invoiceYear=$period) + $ledger)";
 }
 private static function unallocatedInvoiceCondition(string $alias): string {
  $year=self::invoiceYearSql($alias);
  $valid="($year REGEXP '^1[34][0-9]{2}-1[34][0-9]{2}$' AND CAST(SUBSTRING_INDEX($year,'-',-1) AS UNSIGNED)=CAST(SUBSTRING_INDEX($year,'-',1) AS UNSIGNED)+1)";
  return "($year IS NULL OR NOT $valid)";
 }
 /** Unlinked invoices and yearless approved adjustments match annualBreakdown's unallocated group. */
 public static function unallocatedInvoicesSql(): string {
  $base="(SELECT COALESCE(SUM(i.amount),0) FROM invoices i WHERE i.party_type='student' AND i.party_id=students.id AND i.agency_id=students.agency_id AND i.status<>'cancelled' AND ".self::unallocatedInvoiceCondition('i').")";
  if(SchoolServiceChangeCenter::schemaReady(\ServiceYar\Database\Connection::get()))
   $base="($base + (SELECT COALESCE(SUM(adj.amount_irr),0) FROM school_service_change_adjustments adj JOIN school_service_change_events ev ON ev.id=adj.change_event_id AND ev.agency_id=adj.agency_id WHERE adj.agency_id=students.agency_id AND adj.student_id=students.id AND adj.status='approved' AND adj.adjustment_kind<>'payroll_correction' AND ev.status='applied' AND ev.effective_from<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)))";
  return $base;
 }
 /** Direct ledger receipts/refunds without an explicit year stay unallocated. */
 public static function unallocatedReceiptsSql(): string {
  $ledgerWhere='1=1';
  if(LedgerAcademicYearAttribution::schemaReady())$ledgerWhere=LedgerAcademicYearAttribution::expression('le').' IS NULL';
  return "((SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN invoices i ON i.id=p.invoice_id AND i.agency_id=p.agency_id WHERE i.party_type='student' AND i.party_id=students.id AND p.agency_id=students.agency_id AND ".self::unallocatedInvoiceCondition('i').") + (SELECT COALESCE(SUM(CASE WHEN le.direction='receipt' THEN le.amount ELSE -le.amount END),0) FROM ledger_entries le WHERE le.agency_id=students.agency_id AND le.party_type='student' AND le.party_id=students.id AND le.is_active=1 AND $ledgerWhere))";
 }
 /** Explicit contract/legacy invoice year; unknown documents remain unallocated. */
 public static function invoiceYearSql(string $alias='i'): string {
  if(!preg_match('/^[a-z][a-z0-9_]*$/D',$alias))throw new \InvalidArgumentException('Invalid SQL alias');
  return "COALESCE((SELECT ".self::academicYearKeySql('m.academic_year')." FROM student_contract_invoices m WHERE m.invoice_id=$alias.id AND m.agency_id=$alias.agency_id AND m.student_id=$alias.party_id),(SELECT ".self::academicYearKeySql('l.academic_year')." FROM student_service_debt_invoices l WHERE l.invoice_id=$alias.id AND l.agency_id=$alias.agency_id AND l.student_id=$alias.party_id))";
 }
 public static function annualBreakdown(PDO $pdo,int $agency,int $student): array {
  $year=self::invoiceYearSql('i');
  $q=$pdo->prepare("SELECT $year academic_year, SUM(CASE WHEN i.status<>'cancelled' THEN i.amount ELSE 0 END) invoiced, SUM((SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=i.id AND p.agency_id=i.agency_id)) received FROM invoices i WHERE i.agency_id=? AND i.party_type='student' AND i.party_id=? GROUP BY academic_year");
  $q->execute([$agency,$student]);$groups=[];
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
   try{$key=ContractBilling::year((string)$row['academic_year']);}catch(\ServiceYar\Auth\AuthException $e){$key='unallocated';}
   if(!isset($groups[$key]))$groups[$key]=['invoiced'=>0.0,'received'=>0.0];
   $groups[$key]['invoiced']+=(float)$row['invoiced'];$groups[$key]['received']+=(float)$row['received'];
  }
  $ledgerYear=LedgerAcademicYearAttribution::schemaReady($pdo)?LedgerAcademicYearAttribution::expression('le'):'NULL';
  $q=$pdo->prepare("SELECT $ledgerYear academic_year,COALESCE(SUM(CASE WHEN le.direction='receipt' THEN le.amount ELSE -le.amount END),0) received FROM ledger_entries le WHERE le.agency_id=? AND le.party_type='student' AND le.party_id=? AND le.is_active=1 GROUP BY academic_year");
  $q->execute([$agency,$student]);
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
   try{$key=ContractBilling::year((string)$row['academic_year']);}catch(\ServiceYar\Auth\AuthException $e){$key='unallocated';}
   $groups[$key]??=['invoiced'=>0.0,'received'=>0.0];$groups[$key]['received']+=(float)$row['received'];
  }
  // Class-change adjustments are signed charges, never cash receipts.
  // A negative adjustment reduces outstanding debt without mutating a
  // previously issued invoice or the student's payment history.
  if(VehicleClassSchema::exists($pdo)){
  $adjust=$pdo->prepare("SELECT academic_year,SUM(amount_irr) amount FROM vehicle_class_debt_adjustments WHERE agency_id=? AND student_id=? AND effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE) GROUP BY academic_year");
  $adjust->execute([$agency,$student]);
  foreach($adjust->fetchAll(PDO::FETCH_ASSOC) as $row){
   $key=ContractBilling::year((string)$row['academic_year']);
   $groups[$key]??=['invoiced'=>0.0,'received'=>0.0];
   $groups[$key]['invoiced']+=(float)$row['amount'];
  }
  }
  if(StudentDiscountSchema::exists($pdo)){
   $q=$pdo->prepare("SELECT academic_year,SUM(CASE WHEN event_type='create' THEN student_discount_irr ELSE -student_discount_irr END) amount FROM student_discount_financial_effects
       WHERE agency_id=? AND student_id=? AND effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
       GROUP BY academic_year");
   $q->execute([$agency,$student]);
   foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
    $key=ContractBilling::year((string)$row['academic_year']);
    $groups[$key]??=['invoiced'=>0.0,'received'=>0.0];
    $groups[$key]['invoiced']-=(float)$row['amount'];
   }
  }
  // Contract-independent amendments have no guaranteed original invoice year.
  // Keep them in an explicit unallocated bucket; never guess a school year.
  if(SchoolServiceChangeCenter::schemaReady($pdo)){
   $q=$pdo->prepare("SELECT COALESCE(SUM(adj.amount_irr),0)
     FROM school_service_change_adjustments adj
     JOIN school_service_change_events ev ON ev.id=adj.change_event_id
        AND ev.agency_id=adj.agency_id
     WHERE adj.agency_id=? AND adj.student_id=? AND adj.status='approved'
       AND adj.adjustment_kind<>'payroll_correction' AND ev.status='applied'
       AND ev.effective_from<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)");
   $q->execute([$agency,$student]);$delta=(float)$q->fetchColumn();
   if($delta!==0.0){
    $groups['unallocated']??=['invoiced'=>0.0,'received'=>0.0];
    $groups['unallocated']['invoiced']+=$delta;
   }
  }
  if(FinancialReconstructionService::schemaReady($pdo)){
   $q=$pdo->prepare("SELECT adj.academic_year,SUM(adj.amount_irr) amount
     FROM financial_reconstruction_student_debt_adjustments adj
     JOIN financial_reconstruction_runs r ON r.id=adj.run_id AND r.agency_id=adj.agency_id
     WHERE adj.agency_id=? AND adj.student_id=? AND r.status='applied'
       AND adj.effective_from<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
     GROUP BY adj.academic_year");
   $q->execute([$agency,$student]);
   foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
    $year=ContractBilling::year((string)$row['academic_year']);
    $groups[$year]??=['invoiced'=>0.0,'received'=>0.0];
    $groups[$year]['invoiced']+=(float)$row['amount'];
   }
  }
  ksort($groups);
  foreach($groups as $key=>$row)$groups[$key]=self::totals($row['invoiced'],$row['received']);
  return $groups;
 }
 public static function totals(float $invoiced,float $received): array {
  $net=round($invoiced-$received,2);
  return ['invoiced'=>$invoiced,'received'=>$received,'balance'=>max(0,$net),'credit'=>max(0,-$net),'net'=>$net];
 }
 /** Allocate cumulative net receipts oldest first; refund excess remains account debt. */
 public static function allocate(array &$invoices,float $received): void {
  $indices=array_keys($invoices);
  usort($indices,static fn($a,$b)=>strcmp((string)($invoices[$a]['issue_date']??''),(string)($invoices[$b]['issue_date']??'')) ?: ((int)$invoices[$a]['id']<=>(int)$invoices[$b]['id']));
  $available=max(0,$received);
  foreach($indices as $index){
   // Credit adjustments may exceed an issued invoice. Never allocate a
   // negative invoice amount as a payment or increase the cash available.
   $amount=max(0.0,(float)$invoices[$index]['amount']);$allocated=min($amount,$available);
   $available=round($available-$allocated,2);
   $invoices[$index]['paidAmount']=$allocated;
   $invoices[$index]['remainingAmount']=max(0,round($amount-$allocated,2));
   $invoices[$index]['displayStatus']=$allocated >= $amount?'paid':($allocated>0?'partial':'open');
  }
 }
}
