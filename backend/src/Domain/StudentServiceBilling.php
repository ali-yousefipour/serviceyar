<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** A stable invoice per assigned student and academic year. Never alters received money. */
final class StudentServiceBilling {
 public static function sync(PDO $pdo,int $agencyId,int $studentId): ?array {
  // Assignment/repricing no longer creates or changes tuition invoices.
  // The immutable issued parent contract is the only automatic billing trigger.
  return null;
 }

 public static function account(int $uid,int $agencyId,int $studentId): array {
  Authorization::requirePermission($uid,'students.view');
  Authorization::requireAgencyAccess($uid,$agencyId);
  $pdo=Connection::get();
  $q=$pdo->prepare("SELECT i.id,i.title,i.amount,i.status,i.issue_date,i.due_date
    FROM invoices i WHERE i.agency_id=? AND i.party_type='student' AND i.party_id=? AND i.status<>'cancelled' ORDER BY i.id DESC");
  $q->execute([$agencyId,$studentId]);$invoices=$q->fetchAll(PDO::FETCH_ASSOC);
  $p=$pdo->prepare("SELECT p.id,p.invoice_id,p.amount,p.payment_date,p.method,p.reference_no,'invoice' AS source
    FROM payments p JOIN invoices i ON i.id=p.invoice_id AND i.agency_id=p.agency_id
    WHERE p.agency_id=? AND i.party_type='student' AND i.party_id=? ORDER BY p.payment_date DESC,p.id DESC");
  $p->execute([$agencyId,$studentId]);$payments=$p->fetchAll(PDO::FETCH_ASSOC);
  $l=$pdo->prepare("SELECT le.id,le.amount,le.entry_date AS payment_date,le.method,le.reference_no,le.direction
    FROM ledger_entries le WHERE le.agency_id=? AND le.party_type='student' AND le.party_id=? AND le.is_active=1 ORDER BY le.entry_date DESC,le.id DESC");
  $l->execute([$agencyId,$studentId]);$ledger=$l->fetchAll(PDO::FETCH_ASSOC);
  $total=(float)array_sum(array_column($invoices,'amount'));
  $received=(float)array_sum(array_column($payments,'amount'));
  foreach($ledger as $row){$received+=($row['direction']==='receipt'?1:-1)*(float)$row['amount'];$payments[]=[
   'id'=>$row['id'],'invoice_id'=>null,'amount'=>($row['direction']==='receipt'?1:-1)*(float)$row['amount'],
   'payment_date'=>$row['payment_date'],'method'=>$row['method'],'reference_no'=>$row['reference_no'],'source'=>'ledger'];}
  $adjustments=[];
  if(VehicleClassSchema::exists($pdo)){
  $adj=$pdo->prepare("SELECT a.id,a.change_id,a.academic_year,a.effective_date,a.amount_irr,vc.old_vehicle_class,vc.new_vehicle_class,
      JSON_UNQUOTE(JSON_EXTRACT(vc.decision_snapshot,'$.source')) AS change_source,
      JSON_UNQUOTE(JSON_EXTRACT(vc.decision_snapshot,'$.oldDistanceKm')) AS old_distance_km,
      JSON_UNQUOTE(JSON_EXTRACT(vc.decision_snapshot,'$.input.distanceKm')) AS new_distance_km
      FROM vehicle_class_debt_adjustments a JOIN vehicle_class_changes vc ON vc.id=a.change_id AND vc.agency_id=a.agency_id
      WHERE a.agency_id=? AND a.student_id=? ORDER BY a.effective_date DESC,a.id DESC");
  $adj->execute([$agencyId,$studentId]);
  $adjustments=$adj->fetchAll(PDO::FETCH_ASSOC);
  $total+=(float)array_sum(array_map(static fn($a)=>((string)$a['effective_date']<=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d'))?(float)$a['amount_irr']:0.0,$adjustments));
  }
  // Apply only the effective, year-matched correction to the same
  // already-issued invoice shown on the student's financial account.
  // No SQL UPDATE is performed on the historic document or its payments.
  if($adjustments&&$invoices){
   $adjustByInvoice=$pdo->prepare("SELECT m.invoice_id,COALESCE(SUM(a.amount_irr),0) amount
     FROM student_contract_invoices m JOIN vehicle_class_debt_adjustments a
      ON a.agency_id=m.agency_id AND a.student_id=m.student_id
      AND ".StudentBalance::yearSql('a.academic_year')."=".StudentBalance::yearSql('m.academic_year')."
      AND a.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
     WHERE m.agency_id=? AND m.student_id=? GROUP BY m.invoice_id");
   $adjustByInvoice->execute([$agencyId,$studentId]);
   $deltas=[];
   foreach($adjustByInvoice->fetchAll(PDO::FETCH_ASSOC) as $item)$deltas[(int)$item['invoice_id']]=(int)$item['amount'];
   foreach($invoices as &$invoice){
    $invoice['originalAmount']=$invoice['amount'];
    $invoice['classAdjustmentAmount']=$deltas[(int)$invoice['id']]??0;
    $invoice['effectiveAmount']=(int)$invoice['amount']+$invoice['classAdjustmentAmount'];
    $invoice['amount']=$invoice['effectiveAmount'];
   }
   unset($invoice);
  }
  $studentDiscounts=[];
  if(StudentDiscountSchema::exists($pdo)){
   $q=$pdo->prepare("SELECT id,discount_id,invoice_id,contract_id,academic_year,effective_date,
       CASE WHEN event_type='create' THEN student_discount_irr ELSE -student_discount_irr END student_discount_irr,
       CASE WHEN event_type='create' THEN driver_discount_irr ELSE -driver_discount_irr END driver_discount_irr
       FROM student_discount_financial_effects
       WHERE agency_id=? AND student_id=? ORDER BY effective_date DESC,id DESC");
   $q->execute([$agencyId,$studentId]);
   $studentDiscounts=$q->fetchAll(PDO::FETCH_ASSOC);
   $discountByInvoice=[];
   foreach($studentDiscounts as $effect){
    if((string)$effect['effective_date']>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d'))continue;
    $sum=(int)$effect['student_discount_irr'];
    $total-=$sum;
    $invoiceId=(int)$effect['invoice_id'];
    $discountByInvoice[$invoiceId]=($discountByInvoice[$invoiceId]??0)+$sum;
   }
   foreach($invoices as &$invoice){
    $invoice['originalAmount']=$invoice['originalAmount']??$invoice['amount'];
    $invoice['studentDiscountAmount']=$discountByInvoice[(int)$invoice['id']]??0;
    $invoice['effectiveAmount']=(int)$invoice['amount']-$invoice['studentDiscountAmount'];
    $invoice['amount']=$invoice['effectiveAmount'];
   }
   unset($invoice);
  }
  $serviceChanges=[];
  if(SchoolServiceChangeCenter::schemaReady($pdo)){
   $q=$pdo->prepare("SELECT adj.id,adj.change_event_id,adj.adjustment_kind,adj.amount_irr,
      adj.evidence,adj.status,ev.effective_from
      FROM school_service_change_adjustments adj
      JOIN school_service_change_events ev ON ev.id=adj.change_event_id
        AND ev.agency_id=adj.agency_id
      WHERE adj.agency_id=? AND adj.student_id=?
      ORDER BY adj.id DESC");
   $q->execute([$agencyId,$studentId]);
   $serviceChanges=$q->fetchAll(PDO::FETCH_ASSOC);
   foreach($serviceChanges as $adjustment){
    if($adjustment['status']==='approved'
       &&$adjustment['adjustment_kind']!=='payroll_correction'
       &&(string)$adjustment['effective_from']<=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d')){
      $total+=(int)$adjustment['amount_irr'];
    }
   }
  }
  $reconstructionAdjustments=[];
  if(FinancialReconstructionService::schemaReady($pdo)){
   $q=$pdo->prepare("SELECT adj.id,adj.invoice_id,adj.amount_irr,adj.effective_from,
       adj.run_id
       FROM financial_reconstruction_invoice_adjustments adj
       JOIN financial_reconstruction_runs run ON run.id=adj.run_id AND run.agency_id=adj.agency_id
       WHERE adj.agency_id=? AND adj.student_id=? AND run.status='applied'
         AND adj.effective_from<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
       ORDER BY adj.id");
   $q->execute([$agencyId,$studentId]);
   $reconstructionAdjustments=$q->fetchAll(PDO::FETCH_ASSOC);
   $byInvoice=[];
   foreach($reconstructionAdjustments as $adj){
    $total+=(int)$adj['amount_irr'];
    $invoiceId=(int)$adj['invoice_id'];
    $byInvoice[$invoiceId]=($byInvoice[$invoiceId]??0)+(int)$adj['amount_irr'];
   }
   foreach($invoices as &$invoice){
    $invoice['originalAmount']=$invoice['originalAmount']??$invoice['amount'];
    $invoice['reconstructionAdjustmentAmount']=$byInvoice[(int)$invoice['id']]??0;
    $invoice['amount']=(int)$invoice['amount']+$invoice['reconstructionAdjustmentAmount'];
    $invoice['effectiveAmount']=$invoice['amount'];
   }
   unset($invoice);
  }
  StudentBalance::allocate($invoices,$received);
  return ['invoices'=>$invoices,'payments'=>$payments,'vehicleClassAdjustments'=>$adjustments,'studentDiscounts'=>$studentDiscounts,'serviceChangeAdjustments'=>$serviceChanges,'reconstructionAdjustments'=>$reconstructionAdjustments,'totals'=>StudentBalance::totals($total,$received)];
 }

 public static function driverAccount(int $uid,int $agencyId,int $driverId): array {
  Authorization::requirePermission($uid,'drivers.view');Authorization::requireAgencyAccess($uid,$agencyId);
  $pdo=Connection::get();
  $q=$pdo->prepare("SELECT sv.id,sv.code,sv.monthly_fee FROM services sv WHERE sv.agency_id=? AND sv.driver_id=? AND sv.is_active=1 AND sv.status='active'");
  $q->execute([$agencyId,$driverId]);$services=$q->fetchAll(PDO::FETCH_ASSOC);
  // The service.monthly_fee column is a persisted snapshot. Recompute
  // current monthly driver entitlement from active student driver bases,
  // exactly as the service cards do, instead of summing potentially stale
  // historical service values.
  $monthlyGross=0;
  $monthly=0;
  foreach($services as &$service){
    $gross=ServiceFinancialBasis::grossOfService($pdo,$agencyId,(int)$service['id']);
    $net=ServiceFinancialBasis::payableOfService($pdo,$agencyId,(int)$service['id']);
    $service['driver_gross_monthly']=$gross;
    $service['driver_net_monthly']=(int)$net['net_earned'];
    $service['driver_deduction_total']=(int)$net['total_deductions'];
    $monthlyGross+=$gross;
    $monthly+=(int)$net['net_earned'];
  }
  unset($service);
  // Full academic-year driver entitlement is based on each student's driver
  // tariff and actual school duration, with agency deductions applied once.
  $grossQuery=$pdo->prepare("SELECT st.id AS student_id,st.academic_year,sv.id AS service_id,st.grade,sc.school_type,sc.education_levels,st.driver_base_monthly base_monthly,st.fee_source
   FROM service_students ss JOIN services sv ON sv.id=ss.service_id
   JOIN students st ON st.id=ss.student_id AND st.agency_id=sv.agency_id
   JOIN schools sc ON sc.id=st.school_id AND sc.agency_id=st.agency_id
   WHERE sv.agency_id=? AND sv.driver_id=? AND sv.is_active=1 AND sv.status='active' AND st.is_active=1");
  $grossQuery->execute([$agencyId,$driverId]);
  $ratePeriods=[];
  if(VehicleClassSchema::exists($pdo)){
  $rateQuery=$pdo->prepare("SELECT p.id,p.subject_id,p.service_id,p.effective_date,p.old_monthly_irr,p.new_monthly_irr
      FROM vehicle_class_rate_periods p
      JOIN services sv ON sv.id=p.service_id AND sv.agency_id=p.agency_id
      WHERE p.agency_id=? AND sv.driver_id=? AND p.subject_type='driver_pay'
      ORDER BY p.subject_id,p.service_id,p.effective_date,p.id");
  $rateQuery->execute([$agencyId,$driverId]);
  foreach($rateQuery->fetchAll(PDO::FETCH_ASSOC) as $entry)
      $ratePeriods[(int)$entry['subject_id'].':'.(int)$entry['service_id']][]=$entry;
  }
  $annualGross=0;$annualDeductible=0;
  foreach($grossQuery->fetchAll(PDO::FETCH_ASSOC) as $row){
    if($row['base_monthly']===null || (float)$row['base_monthly']<0)
      throw new AuthException(409,'مبنای حقوق راننده برای یک دانش‌آموز مشخص نیست.','DRIVER_BASE_MONTHLY_REQUIRED');
    $months=ServiceFinancialBasis::monthsOfStudent($row);
    $rate=$ratePeriods[(int)$row['student_id'].':'.(int)$row['service_id']]??[];
    if($rate && !empty($row['academic_year'])){
      $year=ContractBilling::year((string)$row['academic_year']);
      $annual=VehicleClassEffectiveDates::annualEntitlement($year,$months===8.5,
          (int)round((float)$row['base_monthly']),$rate);
    }else{
      $annual=(int)round((float)$row['base_monthly']*$months);
    }
    $annualGross+=$annual;
    $annualDeductible+=DriverDeductionPolicy::deductibleBasis($annual,(string)$row['fee_source']);
  }
  $driverDiscounts=[];
  if(StudentDiscountSchema::exists($pdo)){
   $q=$pdo->prepare("SELECT e.id,e.student_id,e.service_id,e.effective_date,st.fee_source,CASE WHEN e.event_type='create' THEN e.driver_discount_irr ELSE -e.driver_discount_irr END driver_discount_irr
       FROM student_discount_financial_effects e
       JOIN students st ON st.id=e.student_id AND st.agency_id=e.agency_id AND st.is_active=1
       JOIN service_students ss ON ss.student_id=st.id AND ss.service_id=e.service_id
       JOIN services sv ON sv.id=e.service_id AND sv.agency_id=e.agency_id AND sv.driver_id=e.driver_id
       WHERE e.agency_id=? AND e.driver_id=? AND sv.is_active=1 AND sv.status='active'
        AND e.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
        AND ".StudentBalance::yearSql('e.academic_year')."=".StudentBalance::yearSql('st.academic_year')."
       ORDER BY e.effective_date,e.id");
   $q->execute([$agencyId,$driverId]);
   $driverDiscounts=$q->fetchAll(PDO::FETCH_ASSOC);
   $annualGross-=(int)array_sum(array_column($driverDiscounts,'driver_discount_irr'));
   foreach($driverDiscounts as $discount)
     $annualDeductible-=DriverDeductionPolicy::deductibleBasis((float)$discount['driver_discount_irr'],(string)$discount['fee_source']);
   if($annualGross<0)throw new AuthException(409,'کسر تخفیف از مبنای سالانه راننده بیشتر است؛ بررسی مالی لازم است.','DISCOUNT_DRIVER_RECONCILIATION_REQUIRED');
  }
  $deductions=DriverDeductionPolicy::settlement($annualGross,$annualDeductible,DriverDeductionPolicy::rates($agencyId,$pdo));
  $annualNet=(float)$deductions['net_earned'];
  $p=$pdo->prepare('SELECT id,amount,payment_date,reference_no FROM driver_payments WHERE agency_id=? AND driver_id=? ORDER BY payment_date DESC,id DESC');
  $p->execute([$agencyId,$driverId]);$paid=$p->fetchAll(PDO::FETCH_ASSOC);
  $l=$pdo->prepare("SELECT id,amount,entry_date,direction FROM ledger_entries WHERE agency_id=? AND party_type='driver' AND party_id=? AND is_active=1");
  $l->execute([$agencyId,$driverId]);$ledger=$l->fetchAll(PDO::FETCH_ASSOC);
  $paidTotal=(float)array_sum(array_column($paid,'amount'));
  foreach($ledger as $entry){
   $value=($entry['direction']==='payment'?1:-1)*(float)$entry['amount'];
   $paidTotal+=$value;
   $paid[]=['id'=>$entry['id'],'amount'=>$value,'payment_date'=>$entry['entry_date'],
    'reference_no'=>null,'source'=>'ledger'];
  }
  usort($paid,static fn($a,$b)=>strcmp((string)$b['payment_date'],(string)$a['payment_date']) ?: (int)$b['id']<=>(int)$a['id']);
  return ['services'=>$services,'payments'=>$paid,'studentDiscounts'=>$driverDiscounts,'monthlyEntitlement'=>$monthly,'monthlyGrossEntitlement'=>$monthlyGross,
   'estimatedAnnualEntitlement'=>$annualNet,'grossAnnualEntitlement'=>$annualGross,'paidTotal'=>$paidTotal,
   'remaining'=>max(0,$annualNet-$paidTotal),'overpaid'=>max(0,$paidTotal-$annualNet),
   'note'=>'برآورد سالانه بر اساس نرخ دانش‌آموزان تخصیص‌یافته و کسورات شرکت است؛ پرداخت‌های ثبت‌شده به راننده از آن کسر می‌شوند. اسناد نهایی حقوق مستقل هستند.'];
 }
}
