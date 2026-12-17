<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Append-only academic-year attribution for posted cash ledger entries. */
final class LedgerAcademicYearAttribution
{
    private static ?bool $ready = null;

    public static function schemaReady(?PDO $pdo = null): bool
    {
        if (self::$ready === true) return true;
        $pdo ??= Connection::get();
        $q = $pdo->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute(['ledger_entry_academic_year_events']);
        $ready = (bool)$q->fetchColumn();
        if ($ready) self::$ready = true;
        return $ready;
    }

    public static function requireSchema(PDO $pdo): void
    {
        if (!self::schemaReady($pdo))
            throw new AuthException(503, 'برای تعیین سال تحصیلی دریافت و پرداخت، ابتدا به‌روزرسانی پایگاه داده اجرا شود.', 'LEDGER_ACADEMIC_YEAR_SCHEMA_REQUIRED');
    }

    public static function expression(string $alias = 'le'): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $alias)) throw new \InvalidArgumentException('Invalid ledger alias');
        return "(SELECT lae.academic_year FROM ledger_entry_academic_year_events lae WHERE lae.agency_id=$alias.agency_id AND lae.ledger_entry_id=$alias.id ORDER BY lae.id DESC LIMIT 1)";
    }

    public static function normalizeYear(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') return null;
        if (!is_scalar($raw)) throw new AuthException(422, 'سال تحصیلی معتبر نیست.', 'INVALID_CONTRACT_YEAR');
        return ContractBilling::year((string)$raw);
    }

    /** Append a classification without changing the amount, date or source row. */
    public static function record(PDO $pdo, int $uid, int $aid, int $entryId, ?string $academicYear, string $reason, bool $requireReason = false): array
    {
        self::requireSchema($pdo);
        if ($academicYear !== null) $academicYear = ContractBilling::year($academicYear);
        $entry = $pdo->prepare('SELECT party_type,is_active FROM ledger_entries WHERE id=? AND agency_id=? FOR UPDATE');
        $entry->execute([$entryId, $aid]);
        $source = $entry->fetch(PDO::FETCH_ASSOC);
        if (!$source) throw new AuthException(404, 'سند دریافت یا پرداخت پیدا نشد.', 'NOT_FOUND');
        if (!(int)$source['is_active']) throw new AuthException(409, 'برای سند غیرفعال نمی‌توان سال تحصیلی تعیین کرد.', 'INACTIVE_LEDGER_ENTRY');

        $latest = $pdo->prepare('SELECT id,academic_year FROM ledger_entry_academic_year_events WHERE agency_id=? AND ledger_entry_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $latest->execute([$aid, $entryId]);
        $previous = $latest->fetch(PDO::FETCH_ASSOC);
        if ($previous && (string)($previous['academic_year'] ?? '') === (string)($academicYear ?? ''))
            return ['changed' => false, 'academicYear' => $academicYear];

        $reason = trim($reason);
        if ($reason === '' && !$requireReason) $reason = 'تخصیص سال تحصیلی هنگام ثبت سند';
        if (mb_strlen($reason) < ($requireReason ? 10 : 1) || mb_strlen($reason) > 500)
            throw new AuthException(422, 'دلیل تخصیص باید بین ۱۰ تا ۵۰۰ نویسه باشد.', 'LEDGER_YEAR_REASON_REQUIRED');

        $insert = $pdo->prepare('INSERT INTO ledger_entry_academic_year_events(agency_id,ledger_entry_id,academic_year,reason,created_by) VALUES(?,?,?,?,?)');
        $insert->execute([$aid, $entryId, $academicYear, $reason, $uid]);
        return ['changed' => true, 'academicYear' => $academicYear];
    }

    public static function classify(int $uid, int $aid, int $entryId, array $body): array
    {
        Authorization::requirePermission($uid, 'finance.manage');
        Authorization::requireAgencyAccess($uid, $aid);
        if (($body['confirmation'] ?? null) !== 'CLASSIFY_LEDGER_ACADEMIC_YEAR')
            throw new AuthException(422, 'تأیید ثبت تخصیص سال تحصیلی لازم است.', 'CONFIRMATION_REQUIRED');
        $year = self::normalizeYear($body['academicYear'] ?? null);
        if ($year === null) throw new AuthException(422, 'برای سند دریافت یا پرداخت سال تحصیلی انتخاب کنید.', 'LEDGER_ACADEMIC_YEAR_REQUIRED');
        $reason = $body['reason'] ?? null;
        if (!is_string($reason)) throw new AuthException(422, 'دلیل تخصیص را بنویسید.', 'LEDGER_YEAR_REASON_REQUIRED');
        return OperationsService::transaction(function (PDO $pdo) use ($uid, $aid, $entryId, $year, $reason) {
            $result = self::record($pdo, $uid, $aid, $entryId, $year, $reason, true);
            return $result + ['entryId' => $entryId];
        });
    }

    private static function school(PDO $pdo, int $aid, mixed $raw): array
    {
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new AuthException(422, 'مدرسه معتبر انتخاب کنید.', 'VALIDATION_ERROR');
        $q = $pdo->prepare('SELECT id,name FROM schools WHERE id=? AND agency_id=? AND is_active=1');
        $q->execute([(int)$id, $aid]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new AuthException(403, 'مدرسه انتخاب‌شده در محدوده دسترسی این شرکت نیست.', 'SCHOOL_SCOPE_FORBIDDEN');
        return $row;
    }

    private static function unallocatedReceiptWhere(): string
    {
        return "le.agency_id=? AND le.party_type='student' AND le.direction='receipt' AND le.is_active=1 AND st.agency_id=le.agency_id AND st.id=le.party_id AND st.school_id=? AND ".self::expression('le').' IS NULL';
    }

    private static function ledgerYearDiffersFrom(string $year): string
    {
        $assigned = self::expression('le');
        return "le.agency_id=? AND le.direction IN ('receipt','payment') AND le.is_active=1 AND ($assigned IS NULL OR $assigned<>?)";
    }

    /** Hash the ordered source id and exact decimal amount pairs without exposing them to the client. */
    private static function snapshotHash(iterable $rows): string
    {
        $hash = hash_init('sha256');
        foreach ($rows as $row) {
            hash_update($hash, (string)$row['id']."\0".(string)$row['amount']."\n");
        }
        return hash_final($hash);
    }

    /** Hash the complete posted-ledger identity used by the company-wide preview. */
    private static function ledgerSnapshotHash(iterable $rows): string
    {
        $hash = hash_init('sha256');
        foreach ($rows as $row) {
            hash_update($hash, implode("\0", [(string)$row['id'], (string)$row['direction'], (string)$row['party_type'], (string)$row['party_id'], (string)$row['amount']])."\n");
        }
        return hash_final($hash);
    }

    public static function previewAll(int $uid, int $aid, array $body): array
    {
        Authorization::requirePermission($uid, 'finance.view');
        Authorization::requireAgencyAccess($uid, $aid);
        $pdo = Connection::get(); self::requireSchema($pdo);
        $year = self::normalizeYear($body['academicYear'] ?? null);
        if ($year === null) throw new AuthException(422, 'سال تحصیلی مقصد را انتخاب کنید.', 'INVALID_CONTRACT_YEAR');
        $where = self::ledgerYearDiffersFrom($year);
        $totals = $pdo->prepare("SELECT COUNT(*) entry_count,
            SUM(CASE WHEN le.direction='receipt' THEN 1 ELSE 0 END) receipt_count,
            SUM(CASE WHEN le.direction='payment' THEN 1 ELSE 0 END) payment_count,
            CAST(COALESCE(SUM(CASE WHEN le.direction='receipt' THEN le.amount ELSE 0 END),0) AS DECIMAL(30,2)) receipt_amount,
            CAST(COALESCE(SUM(CASE WHEN le.direction='payment' THEN le.amount ELSE 0 END),0) AS DECIMAL(30,2)) payment_amount
            FROM ledger_entries le WHERE $where");
        $totals->execute([$aid, $year]);
        $summary = $totals->fetch(PDO::FETCH_ASSOC) ?: [];
        $rows = $pdo->prepare("SELECT le.id,le.direction,le.party_type,le.party_id,le.amount FROM ledger_entries le WHERE $where ORDER BY le.id");
        $rows->execute([$aid, $year]);
        $count = (int)($summary['entry_count'] ?? 0);
        $active = $pdo->prepare("SELECT COUNT(*) FROM ledger_entries WHERE agency_id=? AND direction IN ('receipt','payment') AND is_active=1");
        $active->execute([$aid]);
        return ['academicYear' => $year, 'activeEntryCount' => (int)$active->fetchColumn(), 'entryCount' => $count,
            'receiptCount' => (int)($summary['receipt_count'] ?? 0), 'paymentCount' => (int)($summary['payment_count'] ?? 0),
            'receiptAmount' => (string)($summary['receipt_amount'] ?? '0.00'), 'paymentAmount' => (string)($summary['payment_amount'] ?? '0.00'),
            'canApply' => $count > 0 && $count <= 5000, 'snapshotHash' => self::ledgerSnapshotHash($rows)];
    }

    public static function applyAll(int $uid, int $aid, array $body): array
    {
        Authorization::requirePermission($uid, 'finance.manage');
        Authorization::requireAgencyAccess($uid, $aid);
        if (($body['confirmation'] ?? null) !== 'ASSIGN_ALL_LEDGER_ENTRIES')
            throw new AuthException(422, 'تأیید تخصیص همهٔ دریافت‌ها و پرداخت‌ها لازم است.', 'CONFIRMATION_REQUIRED');
        $reason = $body['reason'] ?? null;
        if (!is_string($reason) || mb_strlen(trim($reason)) < 10 || mb_strlen(trim($reason)) > 500)
            throw new AuthException(422, 'دلیل تخصیص را در ۱۰ تا ۵۰۰ نویسه وارد کنید.', 'LEDGER_YEAR_REASON_REQUIRED');
        $year = self::normalizeYear($body['academicYear'] ?? null);
        if ($year === null) throw new AuthException(422, 'سال تحصیلی مقصد را انتخاب کنید.', 'INVALID_CONTRACT_YEAR');
        $expectedCount = filter_var($body['expectedEntryCount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
        if ($expectedCount === false) throw new AuthException(422, 'تعداد اسناد پیش‌نمایش معتبر نیست.', 'PREVIEW_STALE');
        $expectedReceiptAmount = $body['expectedReceiptAmount'] ?? null;
        $expectedPaymentAmount = $body['expectedPaymentAmount'] ?? null;
        if ((!is_string($expectedReceiptAmount) && !is_numeric($expectedReceiptAmount)) ||
            (!is_string($expectedPaymentAmount) && !is_numeric($expectedPaymentAmount)))
            throw new AuthException(422, 'جمع مبالغ پیش‌نمایش معتبر نیست.', 'PREVIEW_STALE');
        $expectedReceiptAmount = self::amountKey((string)$expectedReceiptAmount);
        $expectedPaymentAmount = self::amountKey((string)$expectedPaymentAmount);
        $expectedHash = $body['expectedSnapshotHash'] ?? null;
        if (!is_string($expectedHash) || !preg_match('/^[a-f0-9]{64}$/D', $expectedHash))
            throw new AuthException(422, 'شناسه پیش‌نمایش معتبر نیست؛ دوباره پیش‌نمایش بگیرید.', 'PREVIEW_STALE');
        return OperationsService::transaction(function (PDO $pdo) use ($uid, $aid, $year, $reason, $expectedCount, $expectedReceiptAmount, $expectedPaymentAmount, $expectedHash) {
            self::requireSchema($pdo);
            $where = self::ledgerYearDiffersFrom($year);
            $q = $pdo->prepare("SELECT le.id,le.direction,le.party_type,le.party_id,le.amount FROM ledger_entries le WHERE $where ORDER BY le.id FOR UPDATE");
            $q->execute([$aid, $year]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== $expectedCount || count($rows) > 5000)
                throw new AuthException(409, 'دریافت‌ها و پرداخت‌ها از زمان پیش‌نمایش تغییر کرده‌اند؛ دوباره پیش‌نمایش بگیرید.', 'PREVIEW_STALE');
            if (!hash_equals($expectedHash, self::ledgerSnapshotHash($rows)))
                throw new AuthException(409, 'اسناد مالی از زمان پیش‌نمایش تغییر کرده‌اند؛ دوباره پیش‌نمایش بگیرید.', 'PREVIEW_STALE');
            $receiptAmount = '0.00'; $paymentAmount = '0.00'; $receiptCount = 0; $paymentCount = 0;
            foreach ($rows as $row) {
                if ($row['direction'] === 'receipt') {
                    $receiptCount++;
                    $receiptAmount = \ServiceYar\Domain\Math\DecimalSum::add($receiptAmount, (string)$row['amount']);
                } else {
                    $paymentCount++;
                    $paymentAmount = \ServiceYar\Domain\Math\DecimalSum::add($paymentAmount, (string)$row['amount']);
                }
            }
            if (self::amountKey($receiptAmount) !== $expectedReceiptAmount || self::amountKey($paymentAmount) !== $expectedPaymentAmount)
                throw new AuthException(409, 'جمع دریافت‌ها یا پرداخت‌ها از زمان پیش‌نمایش تغییر کرده است؛ دوباره پیش‌نمایش بگیرید.', 'PREVIEW_STALE');
            if (!$rows) throw new AuthException(409, 'سند دریافت یا پرداختی برای تخصیص باقی نمانده است.', 'NOTHING_TO_ALLOCATE');
            $insert = $pdo->prepare('INSERT INTO ledger_entry_academic_year_events(agency_id,ledger_entry_id,academic_year,reason,created_by) VALUES(?,?,?,?,?)');
            foreach ($rows as $row) $insert->execute([$aid, (int)$row['id'], $year, trim($reason), $uid]);
            return ['academicYear' => $year, 'entryCount' => count($rows), 'receiptCount' => $receiptCount, 'paymentCount' => $paymentCount,
                'receiptAmount' => $receiptAmount, 'paymentAmount' => $paymentAmount];
        });
    }

    public static function preview(int $uid, int $aid, array $body): array
    {
        Authorization::requirePermission($uid, 'finance.view');
        Authorization::requireAgencyAccess($uid, $aid);
        $pdo = Connection::get(); self::requireSchema($pdo);
        $school = self::school($pdo, $aid, $body['schoolId'] ?? null);
        $year = self::normalizeYear($body['academicYear'] ?? null);
        if ($year === null) throw new AuthException(422, 'سال تحصیلی مقصد را انتخاب کنید.', 'INVALID_CONTRACT_YEAR');
        $q = $pdo->prepare('SELECT COUNT(*) entry_count,COUNT(DISTINCT st.id) student_count,CAST(COALESCE(SUM(le.amount),0) AS DECIMAL(30,2)) total_amount FROM ledger_entries le JOIN students st ON st.id=le.party_id WHERE '.self::unallocatedReceiptWhere());
        $q->execute([$aid, (int)$school['id']]);
        $totals = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $rows = $pdo->prepare('SELECT le.id,le.amount FROM ledger_entries le JOIN students st ON st.id=le.party_id WHERE '.self::unallocatedReceiptWhere().' ORDER BY le.id');
        $rows->execute([$aid, (int)$school['id']]);
        return ['schoolId' => (int)$school['id'], 'schoolName' => (string)$school['name'], 'academicYear' => $year,
            'entryCount' => (int)($totals['entry_count'] ?? 0), 'studentCount' => (int)($totals['student_count'] ?? 0),
            'totalAmount' => (string)($totals['total_amount'] ?? '0.00'), 'snapshotHash' => self::snapshotHash($rows)];
    }

    private static function amountKey(string $amount): string
    {
        if (!preg_match('/^-?\d+(?:\.\d{1,2})?$/D', $amount)) throw new AuthException(422, 'جمع مبلغ پیش‌نمایش معتبر نیست.', 'VALIDATION_ERROR');
        $negative = str_starts_with($amount, '-');
        $plain = ltrim($amount, '-');
        [$whole, $fraction] = array_pad(explode('.', $plain, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = rtrim(str_pad($fraction, 2, '0'), '0');
        $key = $whole.($fraction !== '' ? '.'.$fraction : '');
        return $negative && $key !== '0' ? '-'.$key : $key;
    }

    public static function applySchoolReceipts(int $uid, int $aid, array $body): array
    {
        Authorization::requirePermission($uid, 'finance.manage');
        Authorization::requireAgencyAccess($uid, $aid);
        if (($body['confirmation'] ?? null) !== 'ASSIGN_UNALLOCATED_STUDENT_RECEIPTS')
            throw new AuthException(422, 'تأیید تخصیص گروهی دریافت‌ها لازم است.', 'CONFIRMATION_REQUIRED');
        $reason = $body['reason'] ?? null;
        if (!is_string($reason) || mb_strlen(trim($reason)) < 10 || mb_strlen(trim($reason)) > 500)
            throw new AuthException(422, 'دلیل تخصیص را در ۱۰ تا ۵۰۰ نویسه وارد کنید.', 'LEDGER_YEAR_REASON_REQUIRED');
        $year = self::normalizeYear($body['academicYear'] ?? null);
        if ($year === null) throw new AuthException(422, 'سال تحصیلی مقصد را انتخاب کنید.', 'INVALID_CONTRACT_YEAR');
        $expectedCount = filter_var($body['expectedEntryCount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
        if ($expectedCount === false) throw new AuthException(422, 'تعداد اسناد پیش‌نمایش معتبر نیست.', 'PREVIEW_STALE');
        $expectedAmount = $body['expectedTotalAmount'] ?? null;
        if (!is_string($expectedAmount) && !is_numeric($expectedAmount)) throw new AuthException(422, 'جمع مبلغ پیش‌نمایش معتبر نیست.', 'PREVIEW_STALE');
        $expectedAmount = self::amountKey((string)$expectedAmount);
        $expectedHash = $body['expectedSnapshotHash'] ?? null;
        if (!is_string($expectedHash) || !preg_match('/^[a-f0-9]{64}$/D', $expectedHash))
            throw new AuthException(422, 'شناسه پیش‌نمایش معتبر نیست؛ دوباره پیش‌نمایش بگیرید.', 'PREVIEW_STALE');
        return OperationsService::transaction(function (PDO $pdo) use ($uid, $aid, $body, $reason, $year, $expectedCount, $expectedAmount, $expectedHash) {
            self::requireSchema($pdo);
            $school = self::school($pdo, $aid, $body['schoolId'] ?? null);
            $sql = 'SELECT le.id,le.amount FROM ledger_entries le JOIN students st ON st.id=le.party_id WHERE '.self::unallocatedReceiptWhere().' ORDER BY le.id FOR UPDATE';
            $q = $pdo->prepare($sql); $q->execute([$aid, (int)$school['id']]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== $expectedCount || count($rows) > 5000)
                throw new AuthException(409, 'دریافت‌های بدون سال از زمان پیش‌نمایش تغییر کرده‌اند؛ دوباره پیش‌نمایش بگیرید.', 'PREVIEW_STALE');
            if (!hash_equals($expectedHash, self::snapshotHash($rows)))
                throw new AuthException(409, 'اسناد دریافت از زمان پیش‌نمایش تغییر کرده‌اند؛ دوباره پیش‌نمایش بگیرید.', 'PREVIEW_STALE');
            $amountQuery = $pdo->prepare('SELECT CAST(COALESCE(SUM(le.amount),0) AS DECIMAL(30,2)) FROM ledger_entries le JOIN students st ON st.id=le.party_id WHERE '.self::unallocatedReceiptWhere());
            $amountQuery->execute([$aid, (int)$school['id']]);
            $rawTotal = (string)$amountQuery->fetchColumn();
            $actualAmount = self::amountKey($rawTotal);
            if ($actualAmount !== $expectedAmount)
                throw new AuthException(409, 'جمع مبلغ دریافت‌ها از زمان پیش‌نمایش تغییر کرده است؛ دوباره پیش‌نمایش بگیرید.', 'PREVIEW_STALE');
            if (!$rows) throw new AuthException(409, 'دریافت تخصیص‌نیافته‌ای برای این مدرسه باقی نمانده است.', 'NOTHING_TO_ALLOCATE');
            $insert = $pdo->prepare('INSERT INTO ledger_entry_academic_year_events(agency_id,ledger_entry_id,academic_year,reason,created_by) VALUES(?,?,?,?,?)');
            foreach ($rows as $row) $insert->execute([$aid, (int)$row['id'], $year, trim($reason), $uid]);
            return ['schoolId' => (int)$school['id'], 'schoolName' => (string)$school['name'], 'academicYear' => $year,
                'entryCount' => count($rows), 'totalAmount' => $rawTotal];
        });
    }
}
