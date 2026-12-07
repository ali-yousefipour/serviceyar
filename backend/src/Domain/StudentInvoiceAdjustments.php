<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;

/**
 * One signed, effective-date-aware student invoice discount basis.
 * The original invoice, refunds and receipts are never edited here.
 */
final class StudentInvoiceAdjustments
{
    public static function discountSql(string $invoiceAlias='invoices', ?PDO $pdo=null): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D',$invoiceAlias))
            throw new \InvalidArgumentException('Invalid invoice SQL alias');
        if (!StudentDiscountSchema::exists($pdo)) return '0';
        return "(SELECT COALESCE(SUM(CASE WHEN e.event_type='create'
             THEN e.student_discount_irr ELSE -e.student_discount_irr END),0)
             FROM student_discount_financial_effects e
             WHERE e.agency_id=$invoiceAlias.agency_id
               AND e.invoice_id=$invoiceAlias.id
               AND e.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE))";
    }

    /** Separate invoice memo rows from the same atomic reconstruction run.
     * StudentBalance consumes the debt ledger, not this memo ledger, so
     * account totals must never add both representations. */
    public static function reconstructionSql(string $alias='invoices',?PDO $pdo=null):string
    {
        if(!preg_match('/^[a-z][a-z0-9_]*$/D',$alias))throw new \InvalidArgumentException('Invalid invoice SQL alias');
        $pdo??=\ServiceYar\Database\Connection::get();
        if(!FinancialReconstructionService::schemaReady($pdo))return '0';
        return "(SELECT COALESCE(SUM(a.amount_irr),0)
            FROM financial_reconstruction_invoice_adjustments a
            JOIN financial_reconstruction_runs r ON r.id=a.run_id AND r.agency_id=a.agency_id
            WHERE a.agency_id=$alias.agency_id AND a.invoice_id=$alias.id AND a.student_id=$alias.party_id
              AND $alias.party_type='student' AND $alias.status<>'cancelled' AND r.status='applied'
              AND a.effective_from<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE))";
    }

    public static function reconstructionForInvoices(PDO $pdo,int $agency,array $invoiceIds):array
    {
        $ids=array_values(array_unique(array_filter(array_map('intval',$invoiceIds),static fn($id)=>$id>0)));
        if(!$ids||!FinancialReconstructionService::schemaReady($pdo))return [];
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $sql=self::reconstructionSql('i',$pdo);
        $q=$pdo->prepare("SELECT i.id,$sql AS delta FROM invoices i
            WHERE i.agency_id=? AND i.party_type='student' AND i.status<>'cancelled' AND i.id IN ($marks)");
        $q->execute([$agency,...$ids]);$out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$out[(int)$row['id']]=(int)$row['delta'];
        return $out;
    }

    /** Discount totals per issued invoice, after cancellation and termination events. */
    public static function forInvoices(PDO $pdo,int $agencyId,array $invoiceIds): array
    {
        $ids=array_values(array_unique(array_filter(array_map('intval',$invoiceIds),static fn(int $id):bool=>$id>0)));
        if(!$ids || !StudentDiscountSchema::exists($pdo))return [];
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $q=$pdo->prepare("SELECT e.invoice_id,
            COALESCE(SUM(CASE WHEN e.event_type='create' THEN e.student_discount_irr
                ELSE -e.student_discount_irr END),0) AS discount_irr
            FROM student_discount_financial_effects e
            JOIN invoices i ON i.id=e.invoice_id AND i.agency_id=e.agency_id
                AND i.party_type='student' AND i.status<>'cancelled'
            WHERE e.agency_id=? AND e.invoice_id IN ($marks)
                AND e.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)
            GROUP BY e.invoice_id");
        $q->execute([$agencyId,...$ids]);$out=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)
            $out[(int)$row['invoice_id']]=(int)$row['discount_irr'];
        return $out;
    }
}
