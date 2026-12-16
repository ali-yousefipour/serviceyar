<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use DateTimeImmutable;
use DateTimeZone;
use ServiceYar\Auth\Authorization;
use ServiceYar\Domain\SchoolDebtorsReport;
use Shuchkin\SimpleXLSXGen;

final class SchoolDebtorsSummaryWorkbook
{
    private static function filePart(string $value): string
    {
        $value = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '-', trim($value)) ?? '';
        $value = preg_replace('/\s+/u', '-', $value) ?? $value;
        return mb_substr(trim($value, '-. '), 0, 80) ?: 'گزارش';
    }

    public static function filename(array $report): string
    {
        $period = self::filePart((string)($report['periodLabel'] ?? $report['academicYear'] ?? 'دوره'));
        return 'گزارش-خلاصه-بدهکاران-مدارس-'.$period.'.xlsx';
    }

    private static function textCell(string $value, string $alignment, string $background): string
    {
        return '<'.$alignment.'><style height="24" bgcolor="'.$background.'" border="thin#CDDED2"><raw>'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</raw></style></'.$alignment.'>';
    }

    private static function moneyCell(mixed $value, string $background = '#FFFFFF', bool $bold = false): string
    {
        $number = is_scalar($value) ? (string)$value : '0.00';
        if (!preg_match('/\A-?\d+(?:\.\d+)?\z/D', $number))
            throw new \InvalidArgumentException('Exact decimal amount required for school summary workbook');
        $strong = $bold ? '<b>' : '';
        $close = $bold ? '</b>' : '';
        return $strong.'<style numFmt="#,##0.00" bgcolor="'.$background.'" color="'.($bold ? '#005B35' : '#182820').'" border="thin#CDDED2">'.$number.'</style>'.$close;
    }

    public static function build(array $report): SimpleXLSXGen
    {
        require_once __DIR__.'/../Vendor/SimpleXLSXGen.php';
        $period = (string)($report['periodLabel'] ?? $report['academicYear'] ?? 'دوره نامشخص');
        $agency = (string)($report['agencyName'] ?? 'شرکت');
        $prepared = new DateTimeImmutable((string)($report['generatedAt'] ?? 'now'));
        $prepared = ExcelLocalization::digits($prepared->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i'));
        $title = '<center><b><style font-size="15" height="31" bgcolor="#005B35" color="#FFFFFF">سرویس‌یار · خلاصه بدهکاران مدارس</style></b></center>';
        $meta = '<right><style height="22" bgcolor="#F3F8F4" color="#234B37">';
        $headers = ['ردیف','نام آموزشگاه','کل بدهی دوره (ریال)','جمع ماهانهٔ مبالغ سرویس (ریال)','مبلغ دریافتی خالص (ریال)','دریافت خالص فاقد دوره (ریال)','مبلغ باقیمانده (ریال)'];
        $rows = [
            [$title],
            [$meta.'شرکت: '.htmlspecialchars($agency, ENT_XML1 | ENT_QUOTES, 'UTF-8').' · سال تحصیلی / دوره: '.htmlspecialchars($period, ENT_XML1 | ENT_QUOTES, 'UTF-8').' · زمان تهیه: '.$prepared.'</style></right>'],
            [$meta.'جمع ماهانه از مبالغ فعلی دانش‌آموزان فعال هر مدرسه است؛ دریافت فاقد دوره جداست و در انتخاب دورهٔ بدون سال داخل مبلغ دریافتی منظور شده است.</style></right>'],
            array_map(static fn(string $header): string => '<center><middle><wraptext><b><style height="38" bgcolor="#087447" color="#FFFFFF" border="thin#CDDED2">'.htmlspecialchars($header, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</style></b></wraptext></middle></center>', $headers),
        ];
        foreach (($report['items'] ?? []) as $index => $item) {
            $background = $index % 2 === 0 ? '#FFFFFF' : '#F3F8F4';
            $rows[] = [
                self::textCell(ExcelLocalization::digits((string)($index + 1)), 'center', $background),
                self::textCell((string)($item['school_name'] ?? '—'), 'right', $background),
                self::moneyCell($item['total_debt'] ?? '0.00', $background),
                self::moneyCell($item['monthly_amount'] ?? '0.00', $background),
                self::moneyCell($item['total_paid'] ?? '0.00', $background),
                self::moneyCell($item['unallocated_received'] ?? '0.00', $background),
                self::moneyCell($item['total_balance'] ?? '0.00', $background),
            ];
        }
        $summary = $report['summary'] ?? [];
        $rows[] = [
            '<right><b><style height="29" bgcolor="#E8F5ED" color="#005B35" border="thin#CDDED2">جمع کل</style></b></right>',
            '<style bgcolor="#E8F5ED" border="thin#CDDED2"></style>',
            self::moneyCell($summary['totalDebt'] ?? '0.00', '#E8F5ED', true),
            self::moneyCell($summary['monthlyAmount'] ?? '0.00', '#E8F5ED', true),
            self::moneyCell($summary['totalPaid'] ?? '0.00', '#E8F5ED', true),
            self::moneyCell($summary['unallocatedReceived'] ?? '0.00', '#E8F5ED', true),
            self::moneyCell($summary['totalBalance'] ?? '0.00', '#E8F5ED', true),
        ];

        $lastRow = 4 + count($report['items'] ?? []);
        $book = (new SimpleXLSXGen())
            ->setDefaultFont('Vazirmatn')
            ->setDefaultFontSize(10)
            ->rightToLeft()
            ->addSheet($rows, 'خلاصه مدارس')
            ->mergeCells('A1:G1')
            ->mergeCells('A2:G2')
            ->mergeCells('A3:G3')
            ->freezePanes('A5')
            ->autoFilter('A4:G'.max(4, $lastRow))
            ->a4Landscape(false);
        foreach ([9, 28, 20, 25, 21, 23, 22] as $index => $width) $book->setColWidth($index + 1, $width);
        return $book;
    }

    public static function download(int $uid, int $aid, array $filter): never
    {
        Authorization::requirePermission($uid, 'reports.view');
        $report = SchoolDebtorsReport::summary($uid, $aid, $filter, true);
        header('Cache-Control: private, no-store');
        self::build($report)->downloadAs(self::filename($report));
        exit;
    }
}
