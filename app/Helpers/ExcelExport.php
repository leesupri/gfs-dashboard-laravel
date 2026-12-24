<?php

namespace App\Helpers;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every report's Excel file goes through here, so all exports look and behave the same:
 *
 *  - Row 1 title; row 2 what the data covers ("Period: 01 Dec 2026 – 07 Dec 2026 (7 days)",
 *    "Date: Monday, 07 Dec 2026", or "As of …" when the report has no period) and when it was
 *    generated. The period is added to the file name too.
 *  - Real cell types: numbers as numbers (also numeric text from the database), "12.5%" as a
 *    percentage, date text as Excel dates; code / ID / invoice columns stay text (leading zeros).
 *  - Number formats per column worked out from the data (unless given): money #,##0.00;
 *    unit / average costs #,##0.000; counts #,##0; quantities with the decimals they need (up
 *    to 3); percentages 0.00%; dates dd/mm/yyyy (with hh:mm when there is a time). Excel shows
 *    them with the reader's separators (Indonesian: 1.234,567). Values keep full precision.
 *  - Frozen header row, filter arrows, zebra stripes, borders, column widths from the data.
 *  - Print: landscape A4, one page wide, header row repeated, page numbers in the footer.
 *  - Text is always written as text, so a value such as "=SUM(A1)" can never become a formula.
 *  - A missing value stays an empty cell, never 0.
 */
class ExcelExport
{
    // GFS brand palette (public: the Kitchen Reports workbooks use the same colours, App\Services\Kitchen\Exports\KitchenWorkbook)
    public const COLOR_HEADER_BG   = '0F1117';
    public const COLOR_HEADER_TEXT = 'FFFFFF';
    public const COLOR_COL_BG      = '1A2035';
    public const COLOR_COL_TEXT    = 'FFFFFF';
    public const COLOR_INFO_TEXT   = '4B5563';
    public const COLOR_STRIPE      = 'F5F4F1';
    public const COLOR_BORDER      = 'E5E7EB';
    public const COLOR_SECTION_BG  = '22C55E';
    public const COLOR_TOTAL_BG    = 'E8EFE3';
    public const COLOR_SUBTOTAL_BG = 'F3F6F0';

    /** Columns whose values are identifiers, never numbers or dates (matched on the header). */
    private const TEXT_HEADER = '/(\bcode\b|\bid\b|invoice|order\s*#|\bbill\b|barcode|\bplu\b|receipt|\bref\b|phone|\bno\.?$|#)/i';
    /** Money columns: always 2 decimals. */
    private const MONEY_HEADER = '/(amount|price|cost|total|sales|revenue|balance|discount|tax|service|profit|spend|paid|pay\s|payment|subtotal|diff|value|margin|contribution|nominal|rp)/i';
    /** Counts and quantities ("Total Qty", "Sales Transactions") are not money, unless the header also names an amount. */
    private const QTY_HEADER = '/(qty|quantity|guests?|\bpax\b|covers?|transactions|receipts|\bbills?\b|count|\blines\b|documents|\bdays\b|shifts|\btimes\b|\bitems\b)/i';
    private const AMOUNT_HEADER = '/(amount|value|price|cost|\brp\b|revenue|spend|paid|payment|balance|discount|tax|service\s*charge|margin|contribution|nominal)/i';
    /** Unit and average cost columns (cost of one unit): 3 decimals, before the money rule. */
    private const UNIT_COST_HEADER = '/(unit\s*cost|avg\.?\s*cost|average\s*cost|cost\s*\/\s*(unit|inv|recipe|kg|pcs)|cost\s+per\b)/i';
    private const UNIT_COST_FORMAT = '#,##0.000';
    /** Percent columns: numbers in them are percentage points (12.5 = 12.5 %). */
    private const PERCENT_HEADER = '/(%|percent)/i';

    private const DATE_FORMAT     = 'dd/mm/yyyy';
    private const DATETIME_FORMAT = 'dd/mm/yyyy hh:mm';

    /** Most decimals shown for quantities (values keep their full precision). */
    private const MAX_DECIMALS = 3;

    /**
     * Stream a single-sheet Excel download.
     *
     * @param  string   $filename  Output filename (with or without .xlsx); the period is added when missing
     * @param  string   $title     Title shown in the first row (and the sheet tab)
     * @param  array    $headers   Column header labels
     * @param  array    $rows      2D array of data rows
     * @param  array|null  $period [from, to] (Carbon or Y-m-d) the data covers; null = "as of now"
     * @param  array    $formats   1-based column => Excel number format, overriding the automatic one
     */
    public static function download(
        string $filename,
        string $title,
        array  $headers,
        array  $rows,
        ?array $period = null,
        array  $formats = [],
    ): StreamedResponse {
        self::raiseMemoryLimit();
        [$from, $to] = self::normalisePeriod($period);
        $spreadsheet = self::newSpreadsheet($title, $from, $to);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::sheetTitle($title));

        $totalCols = max(1, count($headers));
        $row = self::writeTitle($sheet, $title, $totalCols, $from, $to);
        $end = self::writeTable($sheet, $row, $headers, $rows, $formats);
        self::finishTable($sheet, $row, $end, $totalCols, true);
        self::setWidths($sheet, $headers, $rows, $formats);

        return self::stream($spreadsheet, self::filename($filename, $from, $to));
    }

    /**
     * Stream a multi-section Excel download (one sheet, sections one under the other).
     *
     * $sections = [
     *   ['heading' => 'PAYMENT',  'headers' => ['Method','Qty','Amount'], 'rows' => [...], 'formats' => [...]],
     *   ['heading' => 'VOID',     'headers' => ['Reason','Qty','Amount'], 'rows' => [...]],
     * ]
     */
    public static function downloadMultiSection(
        string $filename,
        string $title,
        array  $sections,
        ?array $period = null,
    ): StreamedResponse {
        self::raiseMemoryLimit();
        [$from, $to] = self::normalisePeriod($period);
        $spreadsheet = self::newSpreadsheet($title, $from, $to);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::sheetTitle($title));

        $maxCols = 1;
        foreach ($sections as $s) {
            $maxCols = max($maxCols, count($s['headers'] ?? []));
        }
        $rowNum = self::writeTitle($sheet, $title, $maxCols, $from, $to) + 1;

        foreach ($sections as $section) {
            $headers  = $section['headers'] ?? [];
            $colCount = max(1, count($headers));
            $lastCol  = Coordinate::stringFromColumnIndex($colCount);

            if (($section['heading'] ?? null) !== null) {
                $sheet->setCellValue("A{$rowNum}", $section['heading']);
                $sheet->mergeCells("A{$rowNum}:{$lastCol}{$rowNum}");
                $sheet->getStyle("A{$rowNum}")->applyFromArray([
                    'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_SECTION_BG]],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getRowDimension($rowNum)->setRowHeight(16);
                $rowNum++;
            }

            $end = self::writeTable($sheet, $rowNum, $headers, $section['rows'] ?? [], $section['formats'] ?? []);
            self::finishTable($sheet, $rowNum, $end, $colCount, false);
            $rowNum = $end + 2; // blank gap between sections
        }

        $allRows = array_merge(...array_map(fn ($s) => array_merge([$s['headers'] ?? []], $s['rows'] ?? []), $sections ?: [[]]));
        self::setWidths($sheet, [], $allRows, []);

        return self::stream($spreadsheet, self::filename($filename, $from, $to));
    }

    /**
     * Stream a workbook with several sheets, each a typed, filterable table.
     *
     * $sheets = [[
     *   'title'   => 'Item Engineering',          // sheet tab (max 31 chars) and title row
     *   'heading' => 'Item Engineering: …',       // optional title row text (default: title)
     *   'headers' => ['Code', 'Price', 'Cost %'],
     *   'rows'    => [['A1', 25000, 0.32], ...],   // with an explicit % format, give fractions (0.32 = 32 %)
     *   'formats' => [2 => '#,##0', 3 => '0.0%'],   // 1-based column => Excel number format (else automatic)
     *   'table'   => true,                          // false: plain key/value sheet (no filter/freeze)
     *   'emphasis'=> [4 => 'subtotal', 9 => 'total', 0 => 'heading'],  // 0-based data row => row style
     *   'rowFormats' => [3 => '#,##0'],             // 0-based data row => number format (key/value sheets
     *                                               // mixing amounts and counts in one column)
     * ], ...]
     */
    public static function downloadWorkbook(string $filename, array $sheets, ?array $period = null): StreamedResponse
    {
        self::raiseMemoryLimit();
        [$from, $to] = self::normalisePeriod($period);
        $spreadsheet = self::newSpreadsheet((string) ($sheets[0]['title'] ?? 'Report'), $from, $to);
        $spreadsheet->removeSheetByIndex(0);

        foreach (array_values($sheets) as $n => $def) {
            $sheet = $spreadsheet->createSheet($n);
            $title = (string) ($def['title'] ?? ('Sheet ' . ($n + 1)));
            $sheet->setTitle(self::sheetTitle($title));

            $headers   = $def['headers'] ?? [];
            $rows      = $def['rows'] ?? [];
            $formats   = $def['formats'] ?? [];
            $totalCols = max(1, count($headers));

            $row = self::writeTitle($sheet, $def['heading'] ?? $title, $totalCols, $from, $to);
            $end = self::writeTable($sheet, $row, $headers, $rows, $formats);
            self::finishTable($sheet, $row, $end, $totalCols, $def['table'] ?? true);
            self::emphasise($sheet, $row, $totalCols, $def['emphasis'] ?? []);
            foreach ($def['rowFormats'] ?? [] as $index => $format) {
                $r = $row + 1 + (int) $index;
                $sheet->getStyle("A{$r}:" . Coordinate::stringFromColumnIndex($totalCols) . $r)->getNumberFormat()->setFormatCode($format);
            }
            self::setWidths($sheet, $headers, $rows, $formats);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return self::stream($spreadsheet, self::filename($filename, $from, $to));
    }

    /** What a file covers, for headings and mail subjects: "01 Dec 2026 – 07 Dec 2026 (7 days)". */
    public static function periodLabel(?array $period): string
    {
        [$from, $to] = self::normalisePeriod($period);
        if (!$from) {
            return 'As of ' . now()->format('d M Y H:i');
        }
        if ($from->isSameDay($to)) {
            return 'Date: ' . $from->format('l, d M Y');
        }
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;

        return 'Period: ' . $from->format('d M Y') . ' – ' . $to->format('d M Y') . " ({$days} days)";
    }

    // ── Layout ───────────────────────────────────────────────────────────

    private static function newSpreadsheet(string $title, ?CarbonInterface $from, ?CarbonInterface $to): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator((string) config('brand.name'))
            ->setCompany((string) config('brand.owner'))
            ->setTitle($title)
            ->setSubject(self::periodLabel($from ? [$from, $to] : null));

        return $spreadsheet;
    }

    /** Title row and the "Period / Generated" row; returns the row for the column headers. */
    private static function writeTitle(Worksheet $sheet, string $title, int $cols, ?CarbonInterface $from, ?CarbonInterface $to): int
    {
        $lastCol = Coordinate::stringFromColumnIndex(max(1, $cols));

        $sheet->setCellValueExplicit('A1', $title, DataType::TYPE_STRING);
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 13, 'color' => ['rgb' => self::COLOR_HEADER_TEXT]],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_HEADER_BG]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);

        $info = self::periodLabel($from ? [$from, $to] : null);
        if ($from) {
            $info .= '   ·   Generated ' . now()->format('d M Y H:i');
        }
        $sheet->setCellValueExplicit('A2', $info, DataType::TYPE_STRING);
        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->getStyle('A2')->applyFromArray([
            'font'      => ['italic' => true, 'color' => ['rgb' => self::COLOR_INFO_TEXT]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(18);

        return 3;
    }

    /**
     * Header row at $row, data below it, typed and formatted. Returns the last row written.
     */
    private static function writeTable(Worksheet $sheet, int $row, array $headers, array $rows, array $formats): int
    {
        $headers = array_values($headers);
        $cols = max(1, count($headers), ...array_map(fn ($r) => count($r), $rows ?: [[]]));
        $lastCol = Coordinate::stringFromColumnIndex($cols);

        if ($headers) {
            foreach ($headers as $i => $h) {
                $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1) . $row, (string) $h, DataType::TYPE_STRING);
            }
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'font'      => ['bold' => true, 'color' => ['rgb' => self::COLOR_COL_TEXT]],
                'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_COL_BG]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            ]);
        }

        // Pass 1: what each column holds.
        $kinds = [];
        for ($c = 1; $c <= $cols; $c++) {
            $header = (string) ($headers[$c - 1] ?? '');
            $kinds[$c] = [
                'text'     => $header !== '' && preg_match(self::TEXT_HEADER, $header) === 1,
                'percent'  => !isset($formats[$c]) && preg_match(self::PERCENT_HEADER, $header) === 1,
                'money'    => preg_match(self::MONEY_HEADER, $header) === 1
                    && !(preg_match(self::QTY_HEADER, $header) === 1 && preg_match(self::AMOUNT_HEADER, $header) !== 1),
                'unitCost' => preg_match(self::UNIT_COST_HEADER, $header) === 1,
                'decimals' => 0, 'numbers' => 0, 'dates' => 0, 'times' => 0, 'pcts' => 0,
                'cells'    => [],   // coordinate => own format (percent / date cells), used when the column's format is another kind
            ];
        }

        // Pass 2: write typed values.
        $r = $row + 1;
        foreach ($rows as $data) {
            $c = 1;
            foreach (array_values($data) as $value) {
                $coord = Coordinate::stringFromColumnIndex($c) . $r;
                $k = &$kinds[$c];
                [$type, $v] = self::classify($value, $k['text'] ?? false);

                if ($type === 'number') {
                    if ($k['percent']) {
                        $v /= 100;
                        $k['pcts']++;
                    } else {
                        $k['decimals'] = max($k['decimals'], self::decimalsOf($v));
                        $k['numbers']++;
                    }
                    $sheet->setCellValueExplicit($coord, $v, DataType::TYPE_NUMERIC);
                } elseif ($type === 'percent') {
                    $k['pcts']++;
                    $k['cells'][$coord] = '0.00%';
                    $sheet->setCellValueExplicit($coord, $v, DataType::TYPE_NUMERIC);
                } elseif ($type === 'date' || $type === 'datetime') {
                    $k['dates']++;
                    $k['times'] += $type === 'datetime' ? 1 : 0;
                    $k['cells'][$coord] = $type === 'datetime' ? self::DATETIME_FORMAT : self::DATE_FORMAT;
                    $sheet->setCellValueExplicit($coord, ExcelDate::PHPToExcel($v), DataType::TYPE_NUMERIC);
                } elseif ($type === 'string') {
                    $sheet->setCellValueExplicit($coord, $v, DataType::TYPE_STRING);
                }
                unset($k);
                $c++;
            }
            $r++;
        }
        $last = max($row, $r - 1);

        // Pass 3: one number format per column.
        if ($last > $row) {
            foreach ($kinds as $c => $k) {
                $format = $formats[$c] ?? self::autoFormat($k);
                if ($format !== null) {
                    $letter = Coordinate::stringFromColumnIndex($c);
                    $sheet->getStyle("{$letter}" . ($row + 1) . ":{$letter}{$last}")->getNumberFormat()->setFormatCode($format);
                }
                // A percent or date in a column formatted as something else (e.g. a "Value" column).
                $columnIsDate = in_array($format, [self::DATE_FORMAT, self::DATETIME_FORMAT], true);
                foreach ($k['cells'] as $coord => $own) {
                    $sameKind = $own === '0.00%' ? str_contains((string) $format, '%') : $columnIsDate;
                    if (!$sameKind) {
                        $sheet->getStyle($coord)->getNumberFormat()->setFormatCode($own);
                    }
                }
            }
        }

        return $last;
    }

    /** Stripes, borders and (for a single table) frozen header and filter arrows. */
    private static function finishTable(Worksheet $sheet, int $headerRow, int $lastRow, int $cols, bool $asTable): void
    {
        $lastCol = Coordinate::stringFromColumnIndex(max(1, $cols));

        if ($lastRow > $headerRow) {
            // Zebra stripes as one conditional format instead of a style per row.
            $stripe = new Conditional();
            $stripe->setConditionType(Conditional::CONDITION_EXPRESSION)->addCondition('MOD(ROW(),2)=0');
            // Excel reads a conditional fill's colour from the end colour; set both for other readers.
            $fill = $stripe->getStyle()->getFill()->setFillType(Fill::FILL_SOLID);
            $fill->getStartColor()->setRGB(self::COLOR_STRIPE);
            $fill->getEndColor()->setRGB(self::COLOR_STRIPE);
            $sheet->getStyle('A' . ($headerRow + 1) . ":{$lastCol}{$lastRow}")->setConditionalStyles([$stripe]);
        }

        $sheet->getStyle("A{$headerRow}:{$lastCol}{$lastRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER]]],
        ]);

        if ($asTable) {
            $sheet->freezePane('A' . ($headerRow + 1));
            $sheet->setAutoFilter("A{$headerRow}:{$lastCol}{$lastRow}");
        }
        self::printSetup($sheet, $headerRow, $asTable);
    }

    /** Landscape A4, one page wide, the header row on every page, page numbers in the footer. */
    private static function printSetup(Worksheet $sheet, int $headerRow, bool $asTable): void
    {
        $setup = $sheet->getPageSetup();
        $setup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)->setFitToHeight(0);
        if ($asTable) {
            $setup->setRowsToRepeatAtTopByStartAndEnd($headerRow, $headerRow);
        }
        $sheet->getPageMargins()->setTop(0.5)->setBottom(0.5)->setLeft(0.4)->setRight(0.4)->setHeader(0.25)->setFooter(0.25);
        $sheet->getHeaderFooter()->setOddFooter('&L&8' . str_replace('&', '&&', (string) config('brand.name')) . '&C&8&A&R&8Page &P of &N');
    }

    /** Group headings, subtotals and totals: bold rows with a light fill and a rule above totals. */
    private static function emphasise(Worksheet $sheet, int $headerRow, int $cols, array $emphasis): void
    {
        $lastCol = Coordinate::stringFromColumnIndex(max(1, $cols));
        foreach ($emphasis as $index => $kind) {
            $r = $headerRow + 1 + (int) $index;
            $style = ['font' => ['bold' => true]];
            if ($kind === 'total' || $kind === 'subtotal') {
                $style['fill'] = ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $kind === 'total' ? self::COLOR_TOTAL_BG : self::COLOR_SUBTOTAL_BG]];
            }
            if ($kind === 'total') {
                $style['borders'] = ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '527C42']]];
            }
            $sheet->getStyle("A{$r}:{$lastCol}{$r}")->applyFromArray($style);
        }
    }

    /**
     * Widths from the header and a sample of rows: PhpSpreadsheet's auto-size measures every
     * cell, twice (here and again when writing), which takes seconds on a few thousand rows.
     */
    private static function setWidths(Worksheet $sheet, array $headers, array $rows, array $formats): void
    {
        foreach (self::columnWidths($headers, $rows, $formats) as $c => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth($width);
        }
    }

    // ── Values ───────────────────────────────────────────────────────────

    /**
     * What a value is and the value to write.
     *
     * @return array{0: string, 1: mixed} type (empty|number|percent|date|datetime|string), value
     */
    private static function classify(mixed $value, bool $textColumn): array
    {
        if ($value === null || $value === '') {
            return ['empty', null];
        }
        if (is_bool($value)) {
            return ['string', $value ? 'Yes' : 'No'];
        }
        if ($value instanceof \DateTimeInterface) {
            return [$value->format('H:i:s') === '00:00:00' ? 'date' : 'datetime', $value];
        }
        if ((is_int($value) || is_float($value)) && !$textColumn) {
            return is_finite((float) $value) ? ['number', $value] : ['string', (string) $value];
        }

        $s = trim((string) $value);
        if ($textColumn) {
            return ['string', (string) $value];
        }
        // Numbers from the database arrive as text ("12.5000"); keep codes with leading zeros as text.
        if (is_numeric($s) && strlen($s) <= 15 && !preg_match('/^[+-]?0\d/', $s) && !preg_match('/[eE]/', $s)) {
            return ['number', $s + 0];
        }
        if (preg_match('/^(-?\d+(?:\.\d+)?)\s?%$/', $s, $m)) {
            return ['percent', (float) $m[1] / 100];
        }
        if ($date = self::parseDate($s)) {
            return $date;
        }

        return ['string', (string) $value];
    }

    /** Date text the reports produce (Y-m-d, d/m/Y, d M Y, with or without a time). */
    private static function parseDate(string $s): ?array
    {
        if (strlen($s) < 8 || strlen($s) > 19 || !preg_match('/^\d{1,4}[-\/ ]/', $s)) {
            return null;
        }
        foreach ([
            'Y-m-d' => 'date', 'd/m/Y' => 'date', 'd M Y' => 'date',
            'Y-m-d H:i:s' => 'datetime', 'Y-m-d H:i' => 'datetime', 'd/m/Y H:i:s' => 'datetime',
            'd/m/Y H:i' => 'datetime', 'd M Y H:i' => 'datetime',
        ] as $format => $type) {
            $d = \DateTime::createFromFormat('!' . $format, $s);
            if ($d && $d->format($format) === $s) {
                if ($type === 'datetime' && $d->format('H:i:s') === '00:00:00' && str_ends_with($s, '00:00:00')) {
                    $type = 'date';
                }

                return [$type, $d];
            }
        }

        return null;
    }

    /** Decimal places a number needs, up to MAX_DECIMALS. */
    private static function decimalsOf(int|float $v): int
    {
        for ($d = 0; $d < self::MAX_DECIMALS; $d++) {
            if (abs($v - round($v, $d)) < 1e-9 * max(1, abs($v))) {
                return $d;
            }
        }

        return self::MAX_DECIMALS;
    }

    private static function autoFormat(array $k): ?string
    {
        if ($k['pcts'] > 0 && $k['numbers'] === 0) {
            return '0.00%';
        }
        if ($k['dates'] > 0 && $k['numbers'] === 0) {
            return $k['times'] > 0 ? self::DATETIME_FORMAT : self::DATE_FORMAT;
        }
        if ($k['numbers'] === 0) {
            return null;
        }
        if ($k['unitCost']) {
            return self::UNIT_COST_FORMAT;
        }
        if ($k['money']) {
            return '#,##0.00';
        }
        $d = $k['decimals'];

        return '#,##0' . ($d > 0 ? '.' . str_repeat('0', $d) : '');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @return array{0: ?Carbon, 1: ?Carbon} */
    private static function normalisePeriod(?array $period): array
    {
        if (!$period || count($period) < 2 || $period[0] === null || $period[0] === '' || $period[1] === null || $period[1] === '') {
            return [null, null];
        }
        $from = $period[0] instanceof CarbonInterface ? Carbon::instance($period[0]) : Carbon::parse($period[0]);
        $to   = $period[1] instanceof CarbonInterface ? Carbon::instance($period[1]) : Carbon::parse($period[1]);

        return $to->lt($from) ? [$to, $from] : [$from, $to];
    }

    /** Adds the period to the file name when it is not already in it. */
    private static function filename(string $filename, ?CarbonInterface $from, ?CarbonInterface $to): string
    {
        $base = preg_replace('/\.(csv|xlsx)$/i', '', $filename);
        if ($from && !str_contains($base, $from->format('Y-m-d')) && !str_contains($base, $from->format('Ymd'))) {
            $base .= '_' . $from->format('Y-m-d') . ($from->isSameDay($to) ? '' : '_to_' . $to->format('Y-m-d'));
        }

        return $base . '.xlsx';
    }

    private static function sheetTitle(string $title): string
    {
        return mb_substr(trim(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $title)), 0, 31) ?: 'Sheet';
    }

    /**
     * Column widths (in characters) from the header (it wraps, so long headers count up to 18
     * characters) and the first 500 rows, numbers measured as they will be displayed.
     *
     * @return array<int, float> 1-based column => width
     */
    private static function columnWidths(array $headers, array $rows, array $formats): array
    {
        $widths = [];
        foreach (array_values($headers) as $i => $h) {
            $widths[$i + 1] = min(18, mb_strlen((string) $h));
        }
        foreach (array_slice($rows, 0, 500) as $row) {
            foreach (array_values($row) as $i => $v) {
                $c = $i + 1;
                if (is_int($v) || is_float($v)) {
                    $len = self::displayLength($v, (string) ($formats[$c] ?? ''));
                } elseif ($v instanceof \DateTimeInterface) {
                    $len = 17;
                } else {
                    $len = mb_strlen((string) $v);
                }
                $widths[$c] = max($widths[$c] ?? 0, $len);
            }
        }

        return array_map(fn ($w) => min(60, max(8, $w + 2)), $widths);
    }

    /** Approximate characters a number takes in Excel with the given format. */
    private static function displayLength(int|float $v, string $format): int
    {
        if (str_contains($format, '%')) {
            return strlen(number_format($v * 100, 1)) + 1;
        }
        $decimals = preg_match('/\.([0#]+)/', $format, $m) ? strlen($m[1]) : 2;

        return strlen(number_format($v, $decimals));
    }

    /**
     * PhpSpreadsheet keeps every cell in memory (~1 KB each), so a month of
     * line-level data can exceed PHP's default 128M. Raise it for this request only.
     */
    private static function raiseMemoryLimit(string $limit = '1024M'): void
    {
        $current = ini_get('memory_limit');
        if ($current !== '-1' && self::toBytes($current) < self::toBytes($limit)) {
            ini_set('memory_limit', $limit);
        }
    }

    private static function toBytes(string $value): int
    {
        $value = trim($value);
        $num   = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'G'     => $num * 1024 ** 3,
            'M'     => $num * 1024 ** 2,
            'K'     => $num * 1024,
            default => $num,
        };
    }

    private static function stream(Spreadsheet $spreadsheet, string $filename): StreamedResponse
    {
        $filename = preg_replace('/\.(csv|xlsx)$/i', '', $filename) . '.xlsx';
        $writer   = new Xlsx($spreadsheet);

        return response()->streamDownload(
            fn () => $writer->save('php://output'),
            $filename,
            [
                'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control'       => 'max-age=0',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]
        );
    }
}
