<?php

namespace Tests\Feature;

use App\Helpers\ExcelExport;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/** The shared Excel writer every report export goes through. */
class ExcelExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-08 14:05:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function load(StreamedResponse $response): Spreadsheet
    {
        ob_start();
        $response->sendContent();
        $bytes = ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'xl') . '.xlsx';
        file_put_contents($path, $bytes);
        try {
            return IOFactory::load($path);
        } finally {
            @unlink($path);
        }
    }

    private function fmt($sheet, string $cell): string
    {
        return $sheet->getStyle($cell)->getNumberFormat()->getFormatCode();
    }

    public function test_period_row_and_file_name(): void
    {
        $week = ExcelExport::download('sales', 'Sales', ['A'], [['x']], period: ['2026-12-01', '2026-12-07']);
        $this->assertStringContainsString('sales_2026-12-01_to_2026-12-07.xlsx', $week->headers->get('Content-Disposition'));
        $sheet = $this->load($week)->getActiveSheet();
        $this->assertSame('Sales', $sheet->getCell('A1')->getValue());
        $this->assertSame('Period: 01 Dec 2026 – 07 Dec 2026 (7 days)   ·   Generated 08 Dec 2026 14:05', $sheet->getCell('A2')->getValue());
        $this->assertSame('A', $sheet->getCell('A3')->getValue(), 'header row under the period');

        $day = ExcelExport::download('daily-hour_2026-12-07_to_2026-12-07.xlsx', 'Daily', ['A'], [['x']], period: [Carbon::parse('2026-12-07')->startOfDay(), Carbon::parse('2026-12-07')->endOfDay()]);
        $this->assertStringContainsString('filename=daily-hour_2026-12-07_to_2026-12-07.xlsx', $day->headers->get('Content-Disposition'), 'dates already in the name are not repeated');
        $this->assertStringStartsWith('Date: Monday, 07 Dec 2026', $this->load($day)->getActiveSheet()->getCell('A2')->getValue());

        $master = ExcelExport::download('recipe_board', 'Recipe Board', ['A'], [['x']]);
        $this->assertStringContainsString('recipe_board.xlsx', $master->headers->get('Content-Disposition'));
        $this->assertSame('As of 08 Dec 2026 14:05', $this->load($master)->getActiveSheet()->getCell('A2')->getValue());
    }

    public function test_values_get_real_types_and_column_formats(): void
    {
        $headers = ['Item Code', 'Invoice ID', 'Qty', 'Amount', 'Unit Cost', 'Profit %', 'Date', 'Closed', 'Note'];
        $rows = [
            ['00123', 1001, '12.5000', '15000.0000', 1234.5678, '12.50%', '2026-12-01', '01/12/2026 09:30', 'ok'],
            ['A-9', 1002, 3, 2500, 10, 7.25, '07 Dec 2026', '2026-12-07 21:15:00', '—'],
        ];
        $sheet = $this->load(ExcelExport::download('t', 'T', $headers, $rows, period: ['2026-12-01', '2026-12-07']))->getActiveSheet();

        // Codes and IDs stay text (leading zero kept).
        $this->assertSame('00123', $sheet->getCell('A4')->getValue());
        $this->assertSame('1001', $sheet->getCell('B4')->getValue());
        $this->assertSame('s', $sheet->getCell('B4')->getDataType());

        // Numbers, also from database text; formats from the data.
        $this->assertSame(12.5, $sheet->getCell('C4')->getValue());
        $this->assertSame('#,##0.0', $this->fmt($sheet, 'C4'), 'quantities keep the decimals they need');
        $this->assertEquals(15000, $sheet->getCell('D4')->getValue());
        $this->assertSame('#,##0.00', $this->fmt($sheet, 'D5'), 'money: always 2 decimals');
        $this->assertSame('#,##0.000', $this->fmt($sheet, 'E4'), 'unit cost: 3 decimals');
        $this->assertSame(1234.5678, $sheet->getCell('E4')->getValue(), 'full precision kept, rounded for display only');

        // Percent: "12.50%" text and 7.25 points in a % column both become fractions.
        $this->assertEqualsWithDelta(0.125, $sheet->getCell('F4')->getValue(), 1e-9);
        $this->assertEqualsWithDelta(0.0725, $sheet->getCell('F5')->getValue(), 1e-9);
        $this->assertSame('0.00%', $this->fmt($sheet, 'F4'));

        // Dates become Excel dates.
        $this->assertSame('2026-12-01', ExcelDate::excelToDateTimeObject($sheet->getCell('G4')->getValue())->format('Y-m-d'));
        $this->assertSame('2026-12-07', ExcelDate::excelToDateTimeObject($sheet->getCell('G5')->getValue())->format('Y-m-d'));
        $this->assertSame('dd/mm/yyyy', $this->fmt($sheet, 'G4'));
        $this->assertSame('2026-12-01 09:30', ExcelDate::excelToDateTimeObject($sheet->getCell('H4')->getValue())->format('Y-m-d H:i'));
        $this->assertSame('dd/mm/yyyy hh:mm', $this->fmt($sheet, 'H4'));

        $this->assertSame('—', $sheet->getCell('I5')->getValue());
        $this->assertSame('A4', $sheet->getFreezePane());
        $this->assertSame('A3:I5', $sheet->getAutoFilter()->getRange());
    }

    public function test_multi_section_mixed_value_column(): void
    {
        $sheet = $this->load(ExcelExport::downloadMultiSection('summary', 'Summary', [
            ['heading' => 'SUMMARY', 'headers' => ['Item', 'Value'], 'rows' => [['Sales', 1500000], ['Cost %', '32.5%'], ['First bill', '2026-12-07 08:01'], ['Cashier', 'Ana']]],
            ['heading' => 'PAYMENT', 'headers' => ['Method', 'Qty', 'Amount', 'Percent'], 'rows' => [['Cash', 3, 75000, 60], ['Card', 2, 50000, 40]]],
        ], period: ['2026-12-07', '2026-12-07']))->getActiveSheet();

        $this->assertStringStartsWith('Date: Monday, 07 Dec 2026', $sheet->getCell('A2')->getValue());
        $this->assertSame('SUMMARY', $sheet->getCell('A4')->getValue());
        $this->assertSame(1500000, $sheet->getCell('B6')->getValue());
        $this->assertSame('#,##0.00', $this->fmt($sheet, 'B6'));
        $this->assertEqualsWithDelta(0.325, $sheet->getCell('B7')->getValue(), 1e-9);
        $this->assertSame('0.00%', $this->fmt($sheet, 'B7'), 'a percent in a money column keeps its own format');
        $this->assertSame('dd/mm/yyyy hh:mm', $this->fmt($sheet, 'B8'));
        $this->assertSame('Ana', $sheet->getCell('B9')->getValue());

        $this->assertSame('PAYMENT', $sheet->getCell('A11')->getValue());
        $this->assertEqualsWithDelta(0.6, $sheet->getCell('D13')->getValue(), 1e-9);
        $this->assertSame('0.00%', $this->fmt($sheet, 'D13'));
    }

    public function test_explicit_formats_win_and_are_not_rescaled(): void
    {
        $book = $this->load(ExcelExport::downloadWorkbook('w', [
            ['title' => 'Items', 'headers' => ['Code', 'Cost %'], 'rows' => [['01', 0.32]], 'formats' => [2 => '0.0%']],
        ], ['2026-12-01', '2026-12-07']));
        $sheet = $book->getSheetByName('Items');
        $this->assertSame(0.32, $sheet->getCell('B4')->getValue(), 'explicit % format: value is already a fraction');
        $this->assertSame('0.0%', $this->fmt($sheet, 'B4'));
        $this->assertStringStartsWith('Period: 01 Dec 2026', $sheet->getCell('A2')->getValue());
    }

    public function test_quantities_counts_and_missing_values(): void
    {
        $headers = ['Total Qty', 'Sales Transactions', 'Value of items', 'Avg Cost', 'Quantity'];
        $rows = [[12, 3, 2500, 10.5, 1.23456], [7, 4, null, null, 2]];
        $sheet = $this->load(ExcelExport::download('q', 'Q', $headers, $rows, period: ['2026-12-01', '2026-12-07']))->getActiveSheet();

        $this->assertSame('#,##0', $this->fmt($sheet, 'A4'), 'a total quantity is not money');
        $this->assertSame('#,##0', $this->fmt($sheet, 'B4'), 'a count is not money');
        $this->assertSame('#,##0.00', $this->fmt($sheet, 'C4'), 'an amount of items is money');
        $this->assertSame('#,##0.000', $this->fmt($sheet, 'D4'));
        $this->assertSame('#,##0.000', $this->fmt($sheet, 'E4'), 'quantities: at most 3 decimals shown');
        $this->assertSame(1.23456, $sheet->getCell('E4')->getValue(), 'the value itself is not rounded');
        $this->assertNull($sheet->getCell('C5')->getValue(), 'missing stays empty, never 0');
        $this->assertSame('null', $sheet->getCell('C5')->getDataType());
    }

    public function test_text_never_becomes_a_formula(): void
    {
        $rows = [['=1+1', '+SUM(A1)', '@cmd', '-2+3', '00123']];
        $sheet = $this->load(ExcelExport::download('f', 'F', ['Note', 'Name', 'Other', 'Remark', 'Item Code'], $rows))->getActiveSheet();
        foreach (['A4' => '=1+1', 'B4' => '+SUM(A1)', 'C4' => '@cmd', 'E4' => '00123'] as $cell => $text) {
            $this->assertSame('s', $sheet->getCell($cell)->getDataType(), $cell);
            $this->assertSame($text, $sheet->getCell($cell)->getValue(), $cell);
        }
        $this->assertNotSame('f', $sheet->getCell('D4')->getDataType());
    }

    public function test_workbook_standard_print_emphasis_and_row_formats(): void
    {
        $book = $this->load(ExcelExport::downloadWorkbook('w', [
            ['title' => 'Lines', 'headers' => ['Group', 'Amount'], 'rows' => [['A', 1], ['A total', 1], ['All', 1]],
                'emphasis' => [0 => 'heading', 1 => 'subtotal', 2 => 'total']],
            ['title' => 'Notes', 'headers' => ['Item', 'Value'], 'rows' => [['Amount', 12.5], ['Lines', 3]], 'table' => false,
                'formats' => [2 => '#,##0.00'], 'rowFormats' => [1 => '#,##0']],
        ], period: ['2026-12-01', '2026-12-07']));

        $lines = $book->getSheetByName('Lines');
        $setup = $lines->getPageSetup();
        $this->assertSame('landscape', $setup->getOrientation());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4, $setup->getPaperSize());
        $this->assertSame(1, $setup->getFitToWidth());
        $this->assertSame([3, 3], $setup->getRowsToRepeatAtTop(), 'header row on every printed page');
        $this->assertStringContainsString('Page &P of &N', $lines->getHeaderFooter()->getOddFooter());
        $this->assertTrue($lines->getStyle('A4')->getFont()->getBold());
        $this->assertSame('F3F6F0', $lines->getStyle('A5')->getFill()->getStartColor()->getRGB());
        $this->assertSame('E8EFE3', $lines->getStyle('A6')->getFill()->getStartColor()->getRGB());
        $this->assertSame('medium', $lines->getStyle('A6')->getBorders()->getTop()->getBorderStyle());

        $notes = $book->getSheetByName('Notes');
        $this->assertSame('#,##0.00', $this->fmt($notes, 'B4'));
        $this->assertSame('#,##0', $this->fmt($notes, 'B5'), 'a count in a key / value sheet keeps a count format');
        $this->assertNull($notes->getFreezePane(), 'key / value sheets are not tables');
    }

    /** Every report export states its period, except master-data reports (shown "As of"). */
    public function test_every_report_export_passes_its_period(): void
    {
        $asOf = ['RecipeBoardController.php', 'RecipeReportController.php'];
        $missing = [];
        foreach ((new Finder())->files()->in(app_path('Http/Controllers'))->name('*.php') as $file) {
            $code = $file->getContents();
            preg_match_all('/ExcelExport::(download|downloadMultiSection|downloadWorkbook)\(/', $code, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$call, $offset]) {
                $chunk = substr($code, $offset, 4000);
                $hasPeriod = str_contains(substr($chunk, 0, $this->closeParen($chunk)), 'period:')
                    || preg_match('/\]\)*\s*,\s*\$result\[\'(period|window)\'\]\s*\)/', substr($chunk, 0, $this->closeParen($chunk) + 1));
                if (!$hasPeriod && !in_array($file->getFilename(), $asOf, true)) {
                    $missing[] = $file->getFilename();
                }
            }
            if (str_contains($code, 'fputcsv(')) {
                $missing[] = $file->getFilename() . ' (writes CSV)';
            }
        }
        $this->assertSame([], $missing);
    }

    private function closeParen(string $s): int
    {
        $depth = 0;
        $quote = null;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $ch = $s[$i];
            if ($quote) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
            } elseif ($ch === "'" || $ch === '"') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && --$depth === 0) {
                return $i;
            }
        }

        return $n;
    }
}
