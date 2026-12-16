<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Read-only, school and academic-year scoped student balance report. */
final class SchoolDebtorsReport
{
    private const PAGE_SIZE = 50;
    private const MAX_PAGE_SIZE = 100;
    private const UNALLOCATED = 'unallocated';

    private const SORTS = [
        'student' => 'student',
        'studentCode' => 'student_code',
        'grade' => 'grade',
        'totalDebt' => 'total_debt',
        'totalPaid' => 'total_paid',
        'unallocatedReceived' => 'unallocated_paid',
        'balance' => 'balance',
    ];
    private const SUMMARY_SORTS = [
        'school' => 'school_name',
        'totalDebt' => 'total_debt',
        'monthlyAmount' => 'monthly_amount',
        'totalPaid' => 'total_paid',
        'unallocatedReceived' => 'unallocated_received',
        'balance' => 'total_balance',
    ];

    private static function authorize(int $uid, int $aid): void
    {
        Authorization::requireAgencyAccess($uid, $aid);
        Authorization::requirePermission($uid, 'finance.view');
        Authorization::requirePermission($uid, 'students.view');
    }

    private static function requestedSchool(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') return null;
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new AuthException(422, 'مدرسه معتبر انتخاب کنید.', 'VALIDATION_ERROR');
        return (int)$id;
    }

    private static function school(PDO $pdo, int $aid, int $schoolId): array
    {
        $q = $pdo->prepare('SELECT id,name FROM schools WHERE id=? AND agency_id=? AND is_active=1');
        $q->execute([$schoolId, $aid]);
        $school = $q->fetch(PDO::FETCH_ASSOC);
        if (!$school) throw new AuthException(403, 'مدرسه انتخاب‌شده در محدوده دسترسی این شرکت نیست.', 'SCHOOL_SCOPE_FORBIDDEN');
        return $school;
    }

    /** School and period options are derived only from the active tenant. */
    public static function options(int $uid, int $aid, array $filter = []): array
    {
        self::authorize($uid, $aid);
        $pdo = Connection::get();
        $q = $pdo->prepare('SELECT id,name FROM schools WHERE agency_id=? AND is_active=1 ORDER BY name,id');
        $q->execute([$aid]);
        $schools = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($schools as &$school) $school['id'] = (int)$school['id'];
        unset($school);

        $schoolId = self::requestedSchool($filter['schoolId'] ?? null);
        if ($schoolId === null) return ['schools' => $schools, 'periods' => []];
        self::school($pdo, $aid, $schoolId);

        $rawYears = [];
        $collect = static function (string $sql, array $params) use ($pdo, &$rawYears): void {
            $query = $pdo->prepare($sql);
            $query->execute($params);
            array_push($rawYears, ...$query->fetchAll(PDO::FETCH_COLUMN));
        };

        $studentYear = StudentBalance::academicYearKeySql('students.academic_year');
        $collect("SELECT DISTINCT $studentYear FROM students WHERE agency_id=? AND school_id=? AND is_active=1 AND academic_year IS NOT NULL AND TRIM(academic_year)<>''", [$aid, $schoolId]);

        $invoiceYear = StudentBalance::invoiceYearSql('i');
        $collect("SELECT DISTINCT $invoiceYear FROM invoices i JOIN students ON students.id=i.party_id AND students.agency_id=i.agency_id WHERE i.agency_id=? AND i.party_type='student' AND students.school_id=? AND students.is_active=1", [$aid, $schoolId]);

        if (VehicleClassSchema::exists($pdo)) {
            $year = StudentBalance::academicYearKeySql('adj.academic_year');
            $collect("SELECT DISTINCT $year FROM vehicle_class_debt_adjustments adj JOIN students ON students.id=adj.student_id AND students.agency_id=adj.agency_id WHERE adj.agency_id=? AND students.school_id=? AND students.is_active=1 AND adj.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)", [$aid, $schoolId]);
        }
        if (StudentDiscountSchema::exists($pdo)) {
            $year = StudentBalance::academicYearKeySql('sd.academic_year');
            $collect("SELECT DISTINCT $year FROM student_discount_financial_effects sd JOIN students ON students.id=sd.student_id AND students.agency_id=sd.agency_id WHERE sd.agency_id=? AND students.school_id=? AND students.is_active=1 AND sd.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)", [$aid, $schoolId]);
        }
        if (FinancialReconstructionService::schemaReady($pdo)) {
            $year = StudentBalance::academicYearKeySql('adj.academic_year');
            $collect("SELECT DISTINCT $year FROM financial_reconstruction_student_debt_adjustments adj JOIN financial_reconstruction_runs r ON r.id=adj.run_id AND r.agency_id=adj.agency_id JOIN students ON students.id=adj.student_id AND students.agency_id=adj.agency_id WHERE adj.agency_id=? AND students.school_id=? AND students.is_active=1 AND r.status='applied' AND adj.effective_from<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)", [$aid, $schoolId]);
        }

        $years = [];
        foreach ($rawYears as $rawYear) {
            try {
                $year = ContractBilling::year((string)$rawYear);
                $years[$year] = $year;
            } catch (AuthException) {
                // Invalid historical period labels are reported in the explicit unallocated bucket.
            }
        }
        uksort($years, static fn(string $a, string $b): int => strcmp($b, $a));
        $periods = array_map(static fn(string $year): array => ['value' => $year, 'label' => $year], array_values($years));
        $periods[] = ['value' => self::UNALLOCATED, 'label' => 'بدون سال تحصیلی · تخصیص نامشخص'];
        return ['schools' => $schools, 'periods' => $periods];
    }

    /** Period choices for the all-schools summary use only this tenant's records. */
    public static function summaryOptions(int $uid, int $aid): array
    {
        self::authorize($uid, $aid);
        $pdo = Connection::get();
        $rawYears = [];
        $collect = static function (string $sql, array $params) use ($pdo, &$rawYears): void {
            $query = $pdo->prepare($sql);
            $query->execute($params);
            array_push($rawYears, ...$query->fetchAll(PDO::FETCH_COLUMN));
        };

        $studentYear = StudentBalance::academicYearKeySql('students.academic_year');
        $collect("SELECT DISTINCT $studentYear FROM students JOIN schools sc ON sc.id=students.school_id AND sc.agency_id=students.agency_id AND sc.is_active=1 WHERE students.agency_id=? AND students.is_active=1 AND students.academic_year IS NOT NULL AND TRIM(students.academic_year)<>''", [$aid]);
        $invoiceYear = StudentBalance::invoiceYearSql('i');
        $collect("SELECT DISTINCT $invoiceYear FROM invoices i JOIN students ON students.id=i.party_id AND students.agency_id=i.agency_id JOIN schools sc ON sc.id=students.school_id AND sc.agency_id=students.agency_id AND sc.is_active=1 WHERE i.agency_id=? AND i.party_type='student' AND students.is_active=1", [$aid]);
        if (VehicleClassSchema::exists($pdo)) {
            $year = StudentBalance::academicYearKeySql('adj.academic_year');
            $collect("SELECT DISTINCT $year FROM vehicle_class_debt_adjustments adj JOIN students ON students.id=adj.student_id AND students.agency_id=adj.agency_id JOIN schools sc ON sc.id=students.school_id AND sc.agency_id=students.agency_id AND sc.is_active=1 WHERE adj.agency_id=? AND students.is_active=1 AND adj.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)", [$aid]);
        }
        if (StudentDiscountSchema::exists($pdo)) {
            $year = StudentBalance::academicYearKeySql('sd.academic_year');
            $collect("SELECT DISTINCT $year FROM student_discount_financial_effects sd JOIN students ON students.id=sd.student_id AND students.agency_id=sd.agency_id JOIN schools sc ON sc.id=students.school_id AND sc.agency_id=students.agency_id AND sc.is_active=1 WHERE sd.agency_id=? AND students.is_active=1 AND sd.effective_date<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)", [$aid]);
        }
        if (FinancialReconstructionService::schemaReady($pdo)) {
            $year = StudentBalance::academicYearKeySql('adj.academic_year');
            $collect("SELECT DISTINCT $year FROM financial_reconstruction_student_debt_adjustments adj JOIN financial_reconstruction_runs r ON r.id=adj.run_id AND r.agency_id=adj.agency_id JOIN students ON students.id=adj.student_id AND students.agency_id=adj.agency_id JOIN schools sc ON sc.id=students.school_id AND sc.agency_id=students.agency_id AND sc.is_active=1 WHERE adj.agency_id=? AND students.is_active=1 AND r.status='applied' AND adj.effective_from<=DATE(UTC_TIMESTAMP() + INTERVAL 210 MINUTE)", [$aid]);
        }

        $years = [];
        foreach ($rawYears as $rawYear) {
            try {
                $year = ContractBilling::year((string)$rawYear);
                $years[$year] = $year;
            } catch (AuthException) {
                // Invalid historical period labels remain available in the unallocated bucket.
            }
        }
        uksort($years, static fn(string $a, string $b): int => strcmp($b, $a));
        $periods = array_map(static fn(string $year): array => ['value' => $year, 'label' => $year], array_values($years));
        $periods[] = ['value' => self::UNALLOCATED, 'label' => 'بدون سال تحصیلی · تخصیص نامشخص'];
        return ['periods' => $periods];
    }

    private static function period(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '')
            throw new AuthException(422, 'سال تحصیلی یا دوره را انتخاب کنید.', 'VALIDATION_ERROR');
        if (trim($raw) === self::UNALLOCATED)
            return ['value' => self::UNALLOCATED, 'label' => 'بدون سال تحصیلی · تخصیص نامشخص'];
        $year = ContractBilling::year($raw);
        return ['value' => $year, 'label' => $year];
    }

    private static function pageNumber(mixed $raw, int $fallback, int $max): int
    {
        if ($raw === null || $raw === '') return $fallback;
        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($value === false) throw new AuthException(422, 'شماره صفحه یا اندازه صفحه معتبر نیست.', 'VALIDATION_ERROR');
        return (int)$value;
    }

    private static function escapeLike(string $value): string
    {
        return '%'.strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private static function normalizeSearch(string $value): string
    {
        return str_replace(['ي', 'ى', 'ك', '‌', '‍', ' ', "\t"], ['ی', 'ی', 'ک', '', '', '', ''], trim($value));
    }

    private static function moneyString(mixed $value): string
    {
        $raw = is_scalar($value) ? (string)$value : '0';
        if (!preg_match('/\A(-?)(\d+)(?:\.(\d+))?\z/D', $raw, $m)) return '0.00';
        $whole = ltrim($m[2], '0');
        if ($whole === '') $whole = '0';
        $fraction = substr(str_pad($m[3] ?? '', 2, '0'), 0, 2);
        return ($m[1] ?? '').$whole.'.'.$fraction;
    }

    /** Paginated API report, or the same complete filtered set for export. */
    public static function report(int $uid, int $aid, array $filter, bool $allRows = false): array
    {
        self::authorize($uid, $aid);
        $pdo = Connection::get();
        $schoolId = self::requestedSchool($filter['schoolId'] ?? null);
        if ($schoolId === null) throw new AuthException(422, 'مدرسه را انتخاب کنید.', 'SCHOOL_REQUIRED');
        $school = self::school($pdo, $aid, $schoolId);
        $period = self::period($filter['academicYear'] ?? null);

        $search = $filter['search'] ?? '';
        if (!is_string($search) || mb_strlen($search) > 160)
            throw new AuthException(422, 'عبارت جست‌وجو معتبر یا در محدوده مجاز نیست.', 'VALIDATION_ERROR');
        $search = trim($search);

        $positiveOnly = $filter['positiveOnly'] ?? '1';
        if (!in_array((string)$positiveOnly, ['0', '1'], true))
            throw new AuthException(422, 'گزینه نمایش مانده بدهی معتبر نیست.', 'VALIDATION_ERROR');
        $positiveOnly = (string)$positiveOnly === '1';

        $sortBy = $filter['sortBy'] ?? 'balance';
        if (!is_string($sortBy) || !isset(self::SORTS[$sortBy]))
            throw new AuthException(422, 'ستون مرتب‌سازی معتبر نیست.', 'VALIDATION_ERROR');
        $direction = strtolower((string)($filter['sortDirection'] ?? 'desc'));
        if (!in_array($direction, ['asc', 'desc'], true))
            throw new AuthException(422, 'جهت مرتب‌سازی معتبر نیست.', 'VALIDATION_ERROR');

        $pageSize = self::pageNumber($filter['pageSize'] ?? null, self::PAGE_SIZE, self::MAX_PAGE_SIZE);
        $page = self::pageNumber($filter['page'] ?? null, 1, 1000000);

        $periodSql = 'report_period.academic_year';
        $chargeSql = $period['value'] === self::UNALLOCATED
            ? StudentBalance::unallocatedInvoicesSql()
            : StudentBalance::invoicesForAcademicYearSql($periodSql);
        $paidSql = $period['value'] === self::UNALLOCATED
            ? StudentBalance::unallocatedReceiptsSql()
            : StudentBalance::receiptsForAcademicYearSql($periodSql);
        // Direct ledger receipts have no academic-year attribution. Keep them
        // visible beside (never inside) the selected year's invoice payments.
        $unallocatedPaidSql = $period['value'] === self::UNALLOCATED
            ? '0'
            : StudentBalance::unallocatedReceiptsSql();

        $where = [];
        $params = ['academicYear' => $period['value'], 'agency' => $aid, 'school' => $schoolId];
        if ($positiveOnly) $where[] = 'balances.balance>0';
        if ($search !== '') {
            $name = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(balances.student,''),'ي','ی'),'ى','ی'),'ك','ک'),'‌',''),' ','')";
            $grade = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(balances.grade,''),'ي','ی'),'ى','ی'),'ك','ک'),'‌',''),' ','')";
            $nameSearch = self::normalizeSearch($search);
            $codeSearch = strtr($search, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
            $where[] = "($name LIKE :searchName ESCAPE '!' OR balances.student_code LIKE :searchCode ESCAPE '!' OR $grade LIKE :searchGrade ESCAPE '!')";
            $params['searchName'] = self::escapeLike($nameSearch);
            $params['searchCode'] = self::escapeLike($codeSearch);
            $params['searchGrade'] = self::escapeLike($nameSearch);
        }

        $filterSql = $where ? ' WHERE '.implode(' AND ', $where) : '';
        $with = "WITH report_period AS (
            SELECT CAST(:academicYear AS CHAR(20) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS academic_year
        ), student_amounts AS (
            SELECT students.id AS student_id,
                   CONCAT_WS(' ',students.first_name,students.last_name) AS student,
                   students.national_code AS student_code,
                   COALESCE(NULLIF(TRIM(students.grade),''),'—') AS grade,
                   $chargeSql AS total_debt,
                   $paidSql AS total_paid,
                   $unallocatedPaidSql AS unallocated_paid
            FROM students
            JOIN schools sc ON sc.id=students.school_id AND sc.agency_id=students.agency_id AND sc.is_active=1
            CROSS JOIN report_period
            WHERE students.agency_id=:agency AND students.school_id=:school AND students.is_active=1
        ), balances AS (
            SELECT student_amounts.*,
                   CAST(GREATEST(0,ROUND(total_debt-total_paid,2)) AS DECIMAL(30,2)) AS balance
            FROM student_amounts
        ), filtered AS (
            SELECT balances.* FROM balances$filterSql
        )";

        $summaryQuery = $pdo->prepare($with.' SELECT COUNT(*) AS total_count,
            CAST(COALESCE(SUM(total_debt),0) AS DECIMAL(30,2)) AS total_debt,
            CAST(COALESCE(SUM(total_paid),0) AS DECIMAL(30,2)) AS total_paid,
            CAST(COALESCE(SUM(unallocated_paid),0) AS DECIMAL(30,2)) AS unallocated_paid,
            CAST(COALESCE(SUM(balance),0) AS DECIMAL(30,2)) AS total_balance FROM filtered');
        $summaryQuery->execute($params);
        $summary = $summaryQuery->fetch(PDO::FETCH_ASSOC) ?: [];
        $count = (int)($summary['total_count'] ?? 0);
        $totalPages = max(1, (int)ceil($count / $pageSize));
        $page = min($page, $totalPages);

        $order = self::SORTS[$sortBy];
        $select = $with.' SELECT student_id,student,student_code,grade,total_debt,total_paid,unallocated_paid,balance FROM filtered ORDER BY '.$order.' '.$direction.',student ASC,student_id ASC';
        if (!$allRows) {
            $select .= ' LIMIT :limit OFFSET :offset';
        }
        $itemsQuery = $pdo->prepare($select);
        foreach ($params as $key => $value) $itemsQuery->bindValue(':'.$key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        if (!$allRows) {
            $itemsQuery->bindValue(':limit', $pageSize, PDO::PARAM_INT);
            $itemsQuery->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
        }
        $itemsQuery->execute();
        $items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            $item['student_id'] = (int)$item['student_id'];
            $item['total_debt'] = self::moneyString($item['total_debt']);
            $item['total_paid'] = self::moneyString($item['total_paid']);
            $item['unallocated_paid'] = self::moneyString($item['unallocated_paid']);
            $item['balance'] = self::moneyString($item['balance']);
        }
        unset($item);

        $agencyQuery = $pdo->prepare('SELECT name FROM agencies WHERE id=?');
        $agencyQuery->execute([$aid]);
        $generatedAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
        return [
            'items' => $items,
            'school' => ['id' => (int)$school['id'], 'name' => (string)$school['name']],
            'academicYear' => $period['value'],
            'periodLabel' => $period['label'],
            'agencyName' => (string)($agencyQuery->fetchColumn() ?: 'شرکت'),
            'generatedAt' => $generatedAt->format(DateTimeImmutable::ATOM),
            'summary' => [
                'totalCount' => $count,
                'totalDebt' => self::moneyString($summary['total_debt'] ?? '0'),
                'totalPaid' => self::moneyString($summary['total_paid'] ?? '0'),
                'unallocatedReceived' => self::moneyString($summary['unallocated_paid'] ?? '0'),
                'totalBalance' => self::moneyString($summary['total_balance'] ?? '0'),
            ],
            'pagination' => ['page' => $page, 'pageSize' => $pageSize, 'totalPages' => $totalPages],
            'filters' => ['search' => $search, 'positiveOnly' => $positiveOnly, 'sortBy' => $sortBy, 'sortDirection' => $direction],
        ];
    }

    /** School-level aggregation using the same period debt and receipt expressions as the student report. */
    public static function summary(int $uid, int $aid, array $filter, bool $allRows = false): array
    {
        self::authorize($uid, $aid);
        $pdo = Connection::get();
        $period = self::period($filter['academicYear'] ?? null);
        $search = $filter['search'] ?? '';
        if (!is_string($search) || mb_strlen($search) > 160)
            throw new AuthException(422, 'عبارت جست‌وجو معتبر یا در محدوده مجاز نیست.', 'VALIDATION_ERROR');
        $search = trim($search);

        $positiveOnly = $filter['positiveOnly'] ?? '1';
        if (!in_array((string)$positiveOnly, ['0', '1'], true))
            throw new AuthException(422, 'گزینه نمایش مانده بدهی معتبر نیست.', 'VALIDATION_ERROR');
        $positiveOnly = (string)$positiveOnly === '1';
        $sortBy = $filter['sortBy'] ?? 'balance';
        if (!is_string($sortBy) || !isset(self::SUMMARY_SORTS[$sortBy]))
            throw new AuthException(422, 'ستون مرتب‌سازی معتبر نیست.', 'VALIDATION_ERROR');
        $direction = strtolower((string)($filter['sortDirection'] ?? 'desc'));
        if (!in_array($direction, ['asc', 'desc'], true))
            throw new AuthException(422, 'جهت مرتب‌سازی معتبر نیست.', 'VALIDATION_ERROR');
        $pageSize = self::pageNumber($filter['pageSize'] ?? null, self::PAGE_SIZE, self::MAX_PAGE_SIZE);
        $page = self::pageNumber($filter['page'] ?? null, 1, 1000000);

        $periodSql = 'report_period.academic_year';
        $chargeSql = $period['value'] === self::UNALLOCATED
            ? StudentBalance::unallocatedInvoicesSql()
            : StudentBalance::invoicesForAcademicYearSql($periodSql);
        $paidSql = $period['value'] === self::UNALLOCATED
            ? StudentBalance::unallocatedReceiptsSql()
            : StudentBalance::receiptsForAcademicYearSql($periodSql);
        $unallocatedPaidSql = $period['value'] === self::UNALLOCATED
            ? '0'
            : StudentBalance::unallocatedReceiptsSql();

        $where = [];
        $params = ['academicYear' => $period['value'], 'studentAgency' => $aid, 'schoolAgency' => $aid];
        if ($positiveOnly) $where[] = 'school_rows.total_balance>0';
        if ($search !== '') {
            $where[] = "school_rows.school_name LIKE :schoolSearch ESCAPE '!'";
            $params['schoolSearch'] = self::escapeLike($search);
        }
        $filterSql = $where ? ' WHERE '.implode(' AND ', $where) : '';
        $with = "WITH report_period AS (
            SELECT CAST(:academicYear AS CHAR(20) CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS academic_year
        ), student_amounts AS (
            SELECT students.id AS student_id,students.school_id,COALESCE(students.monthly_fee,0) AS monthly_amount,
                   $chargeSql AS total_debt,$paidSql AS total_paid,$unallocatedPaidSql AS unallocated_paid
            FROM students
            JOIN schools sc ON sc.id=students.school_id AND sc.agency_id=students.agency_id AND sc.is_active=1
            CROSS JOIN report_period
            WHERE students.agency_id=:studentAgency AND students.is_active=1
        ), student_balances AS (
            SELECT student_id,school_id,monthly_amount,total_debt,total_paid,unallocated_paid,
                   CAST(GREATEST(0,ROUND(total_debt-total_paid,2)) AS DECIMAL(30,2)) AS balance
            FROM student_amounts
        ), school_rows AS (
            SELECT sc.id AS school_id,sc.name AS school_name,COUNT(sb.student_id) AS student_count,
                   CAST(COALESCE(SUM(sb.total_debt),0) AS DECIMAL(30,2)) AS total_debt,
                   CAST(COALESCE(SUM(sb.monthly_amount),0) AS DECIMAL(30,2)) AS monthly_amount,
                   CAST(COALESCE(SUM(sb.total_paid),0) AS DECIMAL(30,2)) AS total_paid,
                   CAST(COALESCE(SUM(sb.unallocated_paid),0) AS DECIMAL(30,2)) AS unallocated_received,
                   CAST(COALESCE(SUM(sb.balance),0) AS DECIMAL(30,2)) AS total_balance
            FROM schools sc LEFT JOIN student_balances sb ON sb.school_id=sc.id
            WHERE sc.agency_id=:schoolAgency AND sc.is_active=1
            GROUP BY sc.id,sc.name
        ), filtered AS (
            SELECT school_rows.* FROM school_rows$filterSql
        )";

        $summaryQuery = $pdo->prepare($with.' SELECT COUNT(*) AS school_count,
            CAST(COALESCE(SUM(total_debt),0) AS DECIMAL(30,2)) AS total_debt,
            CAST(COALESCE(SUM(monthly_amount),0) AS DECIMAL(30,2)) AS monthly_amount,
            CAST(COALESCE(SUM(total_paid),0) AS DECIMAL(30,2)) AS total_paid,
            CAST(COALESCE(SUM(unallocated_received),0) AS DECIMAL(30,2)) AS unallocated_received,
            CAST(COALESCE(SUM(total_balance),0) AS DECIMAL(30,2)) AS total_balance FROM filtered');
        $summaryQuery->execute($params);
        $summary = $summaryQuery->fetch(PDO::FETCH_ASSOC) ?: [];
        $count = (int)($summary['school_count'] ?? 0);
        $totalPages = max(1, (int)ceil($count / $pageSize));
        $page = min($page, $totalPages);

        $select = $with.' SELECT school_id,school_name,student_count,total_debt,monthly_amount,total_paid,unallocated_received,total_balance FROM filtered ORDER BY '.self::SUMMARY_SORTS[$sortBy].' '.$direction.',school_name ASC,school_id ASC';
        if (!$allRows) $select .= ' LIMIT :limit OFFSET :offset';
        $itemsQuery = $pdo->prepare($select);
        foreach ($params as $key => $value) $itemsQuery->bindValue(':'.$key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        if (!$allRows) {
            $itemsQuery->bindValue(':limit', $pageSize, PDO::PARAM_INT);
            $itemsQuery->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
        }
        $itemsQuery->execute();
        $items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            $item['school_id'] = (int)$item['school_id'];
            $item['student_count'] = (int)$item['student_count'];
            $item['total_debt'] = self::moneyString($item['total_debt']);
            $item['monthly_amount'] = self::moneyString($item['monthly_amount']);
            $item['total_paid'] = self::moneyString($item['total_paid']);
            $item['unallocated_received'] = self::moneyString($item['unallocated_received']);
            $item['total_balance'] = self::moneyString($item['total_balance']);
        }
        unset($item);

        $agencyQuery = $pdo->prepare('SELECT name FROM agencies WHERE id=?');
        $agencyQuery->execute([$aid]);
        $generatedAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
        return [
            'items' => $items,
            'academicYear' => $period['value'],
            'periodLabel' => $period['label'],
            'agencyName' => (string)($agencyQuery->fetchColumn() ?: 'شرکت'),
            'generatedAt' => $generatedAt->format(DateTimeImmutable::ATOM),
            'summary' => [
                'schoolCount' => $count,
                'totalDebt' => self::moneyString($summary['total_debt'] ?? '0'),
                'monthlyAmount' => self::moneyString($summary['monthly_amount'] ?? '0'),
                'totalPaid' => self::moneyString($summary['total_paid'] ?? '0'),
                'unallocatedReceived' => self::moneyString($summary['unallocated_received'] ?? '0'),
                'totalBalance' => self::moneyString($summary['total_balance'] ?? '0'),
            ],
            'pagination' => ['page' => $page, 'pageSize' => $pageSize, 'totalPages' => $totalPages],
            'filters' => ['search' => $search, 'positiveOnly' => $positiveOnly, 'sortBy' => $sortBy, 'sortDirection' => $direction],
        ];
    }
}
