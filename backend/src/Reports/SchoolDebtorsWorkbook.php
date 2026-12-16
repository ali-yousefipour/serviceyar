<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use DateTimeImmutable;
use DateTimeZone;
use ServiceYar\Auth\Authorization;
use ServiceYar\Domain\SchoolDebtorsReport;
use Shuchkin\SimpleXLSXGen;

final class SchoolDebtorsWorkbook
{
    private const HEADERS = [
        'نام و نام خانوادگی',
        'کد دانش‌آموزی',
        'پایه / کلاس',
        'کل بدهی (ریال)',
        'کل پرداختی خالص (ریال)',
        'دریافت خالص فاقد دوره (ریال)',
        'مانده بدهی (ریال)',
    ];

    private static function filePart(string $value): string
    {
        $value = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '-', trim($value)) ?? '';
        $value = preg_replace('/\s+/u', '-', $value) ?? $value;
        $value = trim($value, '-. ');
        return mb_substr($value === '' ? 'گزارش' : $value, 0, 80);
    }

    public static function filename(array $report): string
    {
        $school = self::filePart((string)($report['school']['name'] ?? 'مدرسه'));
        $period = self::filePart((string)($report['periodLabel'] ?? $report['academicYear'] ?? 'دوره'));
        return 'گزارش-بدهکاران-مدارس-'.$school.'-'.$period.'.xlsx';
    }

    private static function textCell(string $value, string $alignment, string $background): string
    {
        return '<'.$alignment.'><style height="23" bgcolor="'.$background.'" border="thin#CDDED2"><raw>'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</raw></style></'.$alignment.'>';
    }

    private static function moneyCell(mixed $value, string $background = '#FFFFFF', bool $bold = false): string
    {
        $number = is_scalar($value) ? (string)$value : '0.00';
        if (!preg_match('/\A-?\d+(?:\.\d+)?\z/D', $number)) $number = '0.00';
        $strong = $bold ? '<b>' : '';
        $close = $bold ? '</b>' : '';
        return $strong.'<style numFmt="#,##0.00" bgcolor="'.$background.'" color="'.($bold ? '#005B35' : '#182820').'" border="thin#CDDED2">'.$number.'</style>'.$close;
    }

    public static function build(array $report): SimpleXLSXGen
    {
        require_once __DIR__.'/../Vendor/SimpleXLSXGen.php';
        $school = (string)($report['school']['name'] ?? 'مدرسه');
        $period = (string)($report['periodLabel'] ?? $report['academicYear'] ?? 'دوره نامشخص');
        $agency = (string)($report['agencyName'] ?? 'شرکت');
        $prepared = new DateTimeImmutable((string)($report['generatedAt'] ?? 'now'));
        $prepared = $prepared->setTimezone(new DateTimeZone('Asia/Tehran'));
        $preparedText = ExcelLocalization::digits($prepared->format('Y/m/d H:i'));

        $titleStyle = '<center><b><style font-size="15" height="30" bgcolor="#005B35" color="#FFFFFF">';
        $metaStyle = '<right><style height="21" bgcolor="#F3F8F4" color="#234B37">';
        $rows = [
            [$titleStyle.'سرویس‌یار · گزارش بدهکاران مدارس</style></b></center>'],
            [$metaStyle.'شرکت: '.htmlspecialchars($agency, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</style></right>'],
            [$metaStyle.'مدرسه: '.htmlspecialchars($school, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</style></right>'],
            [$metaStyle.'دوره: '.htmlspecialchars($period, ENT_XML1 | ENT_QUOTES, 'UTF-8').' · زمان تهیه: '.$preparedText.'</style></right>'],
            array_map(static fn(string $header): string => '<center><middle><wraptext><b><style height="34" bgcolor="#087447" color="#FFFFFF" border="thin#CDDED2">'.htmlspecialchars($header, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</style></b></wraptext></middle></center>', self::HEADERS),
        ];

        foreach (($report['items'] ?? []) as $index => $item) {
            $background = $index % 2 === 0 ? '#FFFFFF' : '#F3F8F4';
            $rows[] = [
                self::textCell((string)($item['student'] ?? '—'), 'right', $background),
                self::textCell((string)($item['student_code'] ?? '—'), 'center', $background),
                self::textCell((string)($item['grade'] ?? '—'), 'center', $background),
                self::moneyCell($item['total_debt'] ?? '0.00', $background),
                self::moneyCell($item['total_paid'] ?? '0.00', $background),
                self::moneyCell($item['unallocated_paid'] ?? '0.00', $background),
                self::moneyCell($item['balance'] ?? '0.00', $background),
            ];
        }

        $summary = $report['summary'] ?? [];
        $rows[] = [
            '<right><b><style height="27" bgcolor="#E8F5ED" color="#005B35" border="thin#CDDED2">مجموع کل</style></b></right>',
            '<style bgcolor="#E8F5ED" border="thin#CDDED2"></style>',
            '<style bgcolor="#E8F5ED" border="thin#CDDED2"></style>',
            self::moneyCell($summary['totalDebt'] ?? '0.00', '#E8F5ED', true),
            self::moneyCell($summary['totalPaid'] ?? '0.00', '#E8F5ED', true),
            self::moneyCell($summary['unallocatedReceived'] ?? '0.00', '#E8F5ED', true),
            self::moneyCell($summary['totalBalance'] ?? '0.00', '#E8F5ED', true),
        ];

        $book = (new SimpleXLSXGen())
            ->setDefaultFont('Vazirmatn')
            ->setDefaultFontSize(10)
            ->rightToLeft()
            ->addSheet($rows, 'بدهکاران مدرسه')
            ->mergeCells('A1:G1')
            ->mergeCells('A2:G2')
            ->mergeCells('A3:G3')
            ->mergeCells('A4:G4')
            ->freezePanes('A6')
            ->autoFilter('A5:G'.max(5, 5 + count($report['items'] ?? [])))
            ->a4Landscape(false);
        foreach ([30, 18, 17, 21, 21, 24, 20] as $index => $width) $book->setColWidth($index + 1, $width);
        return $book;
    }

    public static function download(int $uid, int $aid, array $filter): never
    {
        Authorization::requirePermission($uid, 'reports.view');
        $report = SchoolDebtorsReport::report($uid, $aid, $filter, true);
        header('Cache-Control: private, no-store');
        self::build($report)->downloadAs(self::filename($report));
        exit;
    }
}
