<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

/** Trusted SQL projections of the same two recorded driver cash channels used
 * by payroll. The arguments are internal SQL expressions, not request data. */
final class DriverPaymentEvidence
{
    public static function direct(string $driver,string $agency,string $from,string $to):string
    {
        return "(SELECT COALESCE(SUM(dp.amount),0) FROM driver_payments dp WHERE dp.driver_id=$driver AND dp.agency_id=$agency AND dp.payment_date BETWEEN $from AND $to)";
    }
    public static function ledger(string $driver,string $agency,string $from,string $to):string
    {
        return "(SELECT COALESCE(SUM(CASE WHEN le.direction='payment' THEN le.amount ELSE -le.amount END),0) FROM ledger_entries le WHERE le.party_type='driver' AND le.party_id=$driver AND le.agency_id=$agency AND le.is_active=1 AND le.entry_date BETWEEN $from AND $to)";
    }
    public static function union(int $agency):string
    {
        return "SELECT CONVERT('driver-payments' USING utf8mb4) COLLATE utf8mb4_unicode_ci resource,dp.id source_id,dp.agency_id,dp.driver_id,dp.payment_date cash_date,dp.amount signed_amount,CONVERT(dp.reference_no USING utf8mb4) COLLATE utf8mb4_unicode_ci reference_no
            FROM driver_payments dp WHERE dp.agency_id=$agency
            UNION ALL
            SELECT CONVERT('ledger' USING utf8mb4) COLLATE utf8mb4_unicode_ci,le.id,le.agency_id,le.party_id,le.entry_date,
                CASE WHEN le.direction='payment' THEN le.amount ELSE -le.amount END,CONVERT(le.reference_no USING utf8mb4) COLLATE utf8mb4_unicode_ci
            FROM ledger_entries le WHERE le.agency_id=$agency AND le.party_type='driver' AND le.is_active=1";
    }
    /** Each source row remains independent until an explicit settlement
     * proves its allocation. Overlap and duplicate candidates block the
     * reconciled amount; unallocated cash is never silently netted. */
    public static function reviewSql(int $agency):string
    {
        // Agency is an already authorized integer, never arbitrary SQL.
        $a=$agency;$cash=self::union($a);$today='DATE(UTC_TIMESTAMP()+INTERVAL 210 MINUTE)';
        // Independent, grouped derived tables avoid exponential CTE
        // expansion by MariaDB when the shared report engine counts rows.
        $approved="SELECT l.id,l.driver_id,pd.id document_id,pd.date_from,pd.date_to,l.salary,l.paid
            FROM payroll_document_lines l JOIN payroll_documents pd ON pd.id=l.document_id
            WHERE pd.agency_id=$a AND pd.status='approved' AND pd.date_to<=$today";
        $adjustments="SELECT a.id,a.driver_id,a.net_delta_irr FROM financial_reconstruction_finalized_payroll_deltas a
            JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id AND r.status='applied'
            JOIN payroll_documents pd ON pd.id=a.document_id AND pd.agency_id=a.agency_id AND pd.status='approved'
            WHERE a.agency_id=$a AND pd.date_to<=$today";
        $entitlement="SELECT driver_id,COUNT(*) approved_periods,SUM(salary) approved_salary,SUM(paid) snapshot_paid
            FROM ($approved) t GROUP BY driver_id";
        $overlap="SELECT x.driver_id,COUNT(*) overlap_count FROM ($approved) x JOIN ($approved) y
            ON y.driver_id=x.driver_id AND y.id>x.id AND y.date_from<=x.date_to AND y.date_to>=x.date_from GROUP BY x.driver_id";
        $settlementRows="SELECT s.id,s.driver_id,s.adjustment_id,s.amount_irr,
            CASE WHEN ar.id IS NOT NULL AND ar.driver_id=s.driver_id AND j.id IS NOT NULL
              AND c.source_id IS NOT NULL AND c.driver_id=s.driver_id AND c.signed_amount=s.amount_irr
              AND c.cash_date=s.payment_date AND fp.document_id=j.id AND j.total_amount=ABS(s.amount_irr)
              AND NULLIF(TRIM(c.reference_no),'') IS NOT NULL
              AND ((ar.net_delta_irr>0 AND s.amount_irr>0) OR (ar.net_delta_irr<0 AND s.amount_irr<0))
              THEN 1 ELSE 0 END valid
            FROM finalized_payroll_adjustment_settlements s
            LEFT JOIN ($adjustments) ar ON ar.id=s.adjustment_id
            LEFT JOIN accounting_documents j ON j.id=s.accounting_document_id AND j.agency_id=s.agency_id AND j.status='approved'
            LEFT JOIN ($cash) c ON BINARY c.resource=BINARY s.source_resource AND c.source_id=s.source_id
            LEFT JOIN financial_postings fp ON fp.agency_id=s.agency_id AND BINARY fp.resource=BINARY s.source_resource AND fp.source_id=s.source_id
            WHERE s.agency_id=$a AND s.payment_date<=$today";
        $settlementTotals="SELECT driver_id,SUM(CASE WHEN valid=1 THEN amount_irr ELSE 0 END) adjustment_settled,
            SUM(CASE WHEN valid=0 THEN 1 ELSE 0 END) invalid_settlements FROM ($settlementRows) x GROUP BY driver_id";
        $adjustmentTotals="SELECT driver_id,SUM(net_delta_irr) adjustment_net FROM ($adjustments) ar GROUP BY driver_id";
        $cashContext="SELECT c.*,
            (SELECT COUNT(*) FROM payroll_document_lines l JOIN payroll_documents pd ON pd.id=l.document_id
                WHERE pd.agency_id=$a AND pd.status='approved' AND pd.date_to<=$today AND l.driver_id=c.driver_id
                AND c.cash_date BETWEEN pd.date_from AND pd.date_to) period_count,
            CASE WHEN EXISTS(SELECT 1 FROM finalized_payroll_adjustment_settlements s
                WHERE s.agency_id=$a AND BINARY s.source_resource=BINARY c.resource AND s.source_id=c.source_id AND s.payment_date<=$today)
                THEN 1 ELSE 0 END dedicated_adjustment,
            CASE WHEN NULLIF(TRIM(c.reference_no),'') IS NULL THEN 0
                ELSE COUNT(*) OVER (PARTITION BY c.driver_id,c.cash_date,c.signed_amount,c.reference_no) END reference_matches,
            CASE WHEN fp.document_id IS NULL THEN 0 ELSE COUNT(*) OVER (PARTITION BY fp.document_id) END journal_matches
            FROM ($cash) c LEFT JOIN financial_postings fp ON fp.agency_id=c.agency_id AND BINARY fp.resource=BINARY c.resource AND fp.source_id=c.source_id
            WHERE c.cash_date<=$today";
        $cashTotals="SELECT driver_id,
            SUM(CASE WHEN dedicated_adjustment=0 AND period_count=1 THEN signed_amount ELSE 0 END) ordinary_paid,
            SUM(CASE WHEN dedicated_adjustment=0 AND period_count=0 THEN signed_amount ELSE 0 END) unallocated_cash,
            SUM(CASE WHEN dedicated_adjustment=0 AND period_count=0 THEN 1 ELSE 0 END) unallocated_count,
            SUM(CASE WHEN dedicated_adjustment=0 AND period_count>1 THEN 1 ELSE 0 END) overlapping_cash_count,
            SUM(CASE WHEN reference_matches>1 OR journal_matches>1 THEN 1 ELSE 0 END) duplicate_cash_count
            FROM ($cashContext) x GROUP BY driver_id";
        $periodPayment=self::direct('p.driver_id',(string)$a,'p.date_from','p.date_to').'+'.self::ledger('p.driver_id',(string)$a,'p.date_from','p.date_to');
        // Same dedicated adjustment exclusion as the ordinary payroll
        // calculation; invalid evidence is separately counted and blocks balance.
        $paidCheck="SELECT driver_id,SUM(CASE WHEN paid<>current_paid THEN 1 ELSE 0 END) changed_periods FROM (
            SELECT p.driver_id,p.paid,$periodPayment-(SELECT COALESCE(SUM(s.amount_irr),0)
                FROM finalized_payroll_adjustment_settlements s WHERE s.agency_id=$a AND s.driver_id=p.driver_id
                AND s.payment_date BETWEEN p.date_from AND p.date_to) current_paid FROM ($approved) p) x GROUP BY driver_id";
        // Materialize the relevant driver IDs first. Drivers without any
        // approved obligation or cash never trigger per-driver subplans.
        $candidates="SELECT driver_id FROM ($approved) t
            UNION SELECT driver_id FROM ($adjustments) t
            UNION SELECT driver_id FROM ($cash) t WHERE cash_date<=$today
            UNION SELECT driver_id FROM finalized_payroll_adjustment_settlements WHERE agency_id=$a AND payment_date<=$today";
        $combined="SELECT d.id,d.id driver_id,CONCAT_WS(' ',d.first_name,d.last_name) driver_name,
            COALESCE(e.approved_periods,0) approved_periods,COALESCE(e.approved_salary,0) approved_salary,
            COALESCE(e.snapshot_paid,0) snapshot_paid,COALESCE(c.ordinary_paid,0) ordinary_paid,
            COALESCE(a.adjustment_net,0) adjustment_net,COALESCE(s.adjustment_settled,0) adjustment_settled,
            COALESCE(c.unallocated_cash,0) unallocated_cash,COALESCE(c.unallocated_count,0) unallocated_count,
            COALESCE(o.overlap_count,0) overlap_count,COALESCE(c.overlapping_cash_count,0) overlapping_cash_count,
            COALESCE(c.duplicate_cash_count,0) duplicate_cash_count,COALESCE(s.invalid_settlements,0) invalid_settlements,
            COALESCE(sp.changed_periods,0) changed_periods
            FROM ($candidates) candidates JOIN drivers d ON d.id=candidates.driver_id AND d.agency_id=$a
            LEFT JOIN ($entitlement) e ON e.driver_id=d.id
            LEFT JOIN ($adjustmentTotals) a ON a.driver_id=d.id LEFT JOIN ($settlementTotals) s ON s.driver_id=d.id
            LEFT JOIN ($overlap) o ON o.driver_id=d.id LEFT JOIN ($cashTotals) c ON c.driver_id=d.id
            LEFT JOIN ($paidCheck) sp ON sp.driver_id=d.id WHERE d.agency_id=$a";
        return "SELECT x.*,
            CASE WHEN approved_periods=0 THEN 'no_approved_period'
                WHEN overlap_count+overlapping_cash_count+duplicate_cash_count+invalid_settlements+unallocated_count+changed_periods>0 THEN 'review_required'
                ELSE 'documented_scope_only' END review_state,
            CASE WHEN approved_periods>0 AND overlap_count+overlapping_cash_count+duplicate_cash_count+invalid_settlements+unallocated_count+changed_periods=0
                THEN approved_salary-ordinary_paid+adjustment_net-adjustment_settled ELSE NULL END documented_balance
            FROM ($combined) x WHERE approved_periods>0 OR adjustment_net<>0 OR ordinary_paid<>0 OR unallocated_count>0 OR invalid_settlements>0 OR adjustment_settled<>0";
    }
}
