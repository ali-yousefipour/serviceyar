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
