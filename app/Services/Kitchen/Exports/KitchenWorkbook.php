<?php

namespace App\Services\Kitchen\Exports;

use App\Helpers\ExcelExport;
use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;

/**
 * Kitchen Reports workbooks (Phase 6C.4, docs/kitchen-operations/phase6c4-implementation.md). The GFS Portal palette and
 * print layout of App\Helpers\ExcelExport (the Item Engineering style), with every column typed explicitly instead of
 * guessed from its header:
 *
 *  - text / id   always a string cell, never a formula: a value starting with = + - @ (or a tab or carriage return) is
 *                written as text with Excel's quote prefix, so it stays text even when the cell is edited;
 *  - int, qty    numbers (qty with the decimals it needs, at most 3);
 *  - pct         a fraction formatted 0.0%;
 *  - dur         seconds as an Excel duration, [h]:mm:ss (periods over 24 hours stay correct);
 *  - datetime, date   Excel dates (Asia/Jakarta local time, as the reports show it);
 *  - bool        Yes / No.
 *  A null value in a number column reads "N/A" (unavailable), never 0 and never an empty cell that a sum would read as 0.
 *
 * A sheet is a list of blocks (meta rows, headings, paragraphs, tables). The first table of a sheet with 'main' => true
 * gets the frozen header, the filter arrows and the header row repeated on every printed page. Business data are
 * values, never formulas.
 *
 * Phase 6D Part B (phase6d-implementation.md): the file is streamed (XlsxStream: XMLWriter + ZipArchive) instead of built
 * as a PhpSpreadsheet object, so memory no longer grows with the number of cells; a table's rows may be a RowSpool (rows
 * on disk). Same layout, styles, number formats and print setup as 6C.4. Safety is the row volume
 * (kitchen.exports.max_rows), an optional cell ceiling (kitchen.exports.max_cells) and the request's own memory limit
 * (never raised), checked before and while writing: a workbook that does not fit is refused whole, never cut short.
 */
final class KitchenWorkbook
{
    public const NA = 'N/A';

    /** Rows in one table, at most (overridden by kitchen.exports.max_rows). */
    public const DEFAULT_MAX_ROWS = 100000;

    /** Memory kept free below the request's limit while a workbook is written. */
    public const GUARD_BYTES = 8 * 1024 * 1024;

    private const DATETIME = 'dd/mm/yyyy hh:mm';

    private const DATETIME_S = 'dd/mm/yyyy hh:mm:ss';

    private const DATE = 'dd/mm/yyyy';

    private const DURATION = '[h]:mm:ss';

    private const PERCENT = '0.0%';

    private const MUTED = '6B7280';

    private const NUMERIC = ['int', 'qty', 'pct', 'dur'];

    /** Rows whose width is measured (as before: the first 300 of each table). */
    private const WIDTH_ROWS = 300;

    /** @var list<array<string, mixed>> */
    private array $sheets = [];

    private ?XlsxStream $out = null;

    private int $written = 0;

    public function __construct(private readonly string $title, private readonly string $subject = '')
    {
    }

    /** @param list<array<string, mixed>> $blocks  @param array{landscape?: bool} $opt */
    public function sheet(string $name, string $heading, array $blocks, array $opt = []): self
    {
        $this->sheets[] = ['name' => $name, 'heading' => $heading, 'blocks' => $blocks, 'landscape' => $opt['landscape'] ?? true];

        return $this;
    }

    /** Cells the workbook will hold (every block row, headings and meta included). */
    public function cells(): int
    {
        $n = 0;
        foreach ($this->sheets as $s) {
            $n += 4;
            foreach ($s['blocks'] as $b) {
                $n += match ($b['type']) {
                    'meta' => 2 * count($b['rows']),
                    'table' => (count($b['rows']) + 1) * max(1, count($b['columns'])),
                    'paragraphs' => count($b['items']),
                    default => 1,
                };
            }
        }

        return $n;
    }

    /** Rows of the largest data table (a sheet's main table; definitions and summaries are fixed lists). */
    public function rows(): int
    {
        $n = 0;
        foreach ($this->sheets as $s) {
            foreach ($s['blocks'] as $b) {
                $n = $b['type'] === 'table' && ($b['main'] ?? false) ? max($n, count($b['rows'])) : $n;
            }
        }

        return $n;
    }

    public static function maxRows(): int
    {
        $v = config('kitchen.exports.max_rows');

        return is_numeric($v) && (int) $v > 0 ? (int) $v : self::DEFAULT_MAX_ROWS;
    }

    /**
     * Memory this request still has before the guard (bytes; PHP_INT_MAX without a limit). The limit is read, never
     * raised.
     */
    public static function memoryRoom(?int $limitBytes = null, ?int $usedBytes = null): int
    {
        $limit = $limitBytes ?? self::bytes((string) ini_get('memory_limit'));

        return $limit <= 0 ? PHP_INT_MAX : max(0, $limit - ($usedBytes ?? memory_get_usage()) - self::GUARD_BYTES);
    }

    /** Refuse, before anything is written, a workbook over the row volume, the cell ceiling or out of memory. */
    public function check(): void
    {
        if ($this->sheets === []) {
            throw new RuntimeException('A workbook needs at least one sheet.');
        }
        if (($rows = $this->rows()) > ($max = self::maxRows())) {
            throw new WorkbookTooLarge('rows', $rows, $max);
        }
        $ceiling = config('kitchen.exports.max_cells');
        if (is_numeric($ceiling) && (int) $ceiling > 0 && ($cells = $this->cells()) > (int) $ceiling) {
            throw new WorkbookTooLarge('cells', $cells, (int) $ceiling);
        }
        $this->guard();
    }

    /**
     * Write the workbook to $path (the caller streams it). On any failure the exception is thrown and $path holds no
     * workbook to offer; the part files are removed in every case. Returns the file size.
     */
    public function save(string $path): int
    {
        $this->check();
        $this->out = new XlsxStream($path);
        $this->written = 0;
        try {
            $names = [];
            foreach (array_keys($this->sheets) as $i) {   // by key: a by-value foreach would keep every sheet's rows alive
                $this->write($i, $this->uniqueName($this->sheets[$i]['name'], $names));
                $this->sheets[$i]['blocks'] = [];
            }

            return $this->out->finish(['title' => $this->title, 'subject' => $this->subject, 'creator' => (string) config('brand.name'),
                'company' => (string) config('brand.owner')]);
        } finally {
            $this->out->cleanup();
            $this->out = null;
        }
    }

    // ── Layout ──────────────────────────────────────────────────────────────────────────────

    /** One sheet: a planning pass (rows, widths, formats), then the rows in order. */
    private function write(int $index, string $name): void
    {
        $s = $this->sheets[$index];
        $x = $this->out;
        $cols = 2;
        foreach ($s['blocks'] as $b) {
            $cols = max($cols, $b['type'] === 'table' ? count($b['columns']) : 2);
        }
        $last = XlsxStream::col($cols);

        // Planning: where each block starts, the column widths, a table's decimals and its main range.
        $row = 4;
        $widths = [];
        $plans = [];
        $main = null;
        foreach ($s['blocks'] as $k => $b) {
            $p = ['start' => $row];
            switch ($b['type']) {
                case 'heading':
                    $row++;
                    break;
                case 'meta':
                    foreach ($b['rows'] as [$key, $v]) {
                        $widths[1] = max($widths[1] ?? 0, mb_strlen((string) $key));
                        $widths[2] = max($widths[2] ?? 0, min(40, is_string($v) ? mb_strlen($v) : 12));
                        $row++;
                    }
                    break;
                case 'paragraphs':
                    $row += count($b['items']);
                    break;
                case 'table':
                    $p += $this->planTable($b, $row);
                    foreach ($p['widths'] as $c => $w) {
                        $widths[$c] = max($widths[$c] ?? 0, $w);
                    }
                    if (($b['main'] ?? false) && $main === null) {
                        $main = [$p['header'], $p['empty'] ? $p['header'] : $p['last'], count($b['columns'])];
                    }
                    $row = $p['last'] + 1;
                    break;
            }
            $plans[$k] = $p;
            $row++;   // a blank row between blocks
        }
        $lastRow = max(2, $row - 2);
        $colWidths = [];
        foreach ($widths as $c => $w) {
            $colWidths[$c] = min(60, max(9, $w + 2));
        }

        $x->startSheet($name, $lastRow, $cols, $main === null ? null : $main[0] + 1, $colWidths, $index === 0);
        $merges = ["A1:{$last}1", "A2:{$last}2"];
        $x->row(1, [1 => $this->textCell($s['heading'], ['bold' => true, 'size' => 13, 'color' => ExcelExport::COLOR_HEADER_TEXT, 'fill' => ExcelExport::COLOR_HEADER_BG,
            'horizontal' => 'left', 'vertical' => 'center'])], 22);
        $x->row(2, [1 => $this->textCell((string) config('brand.owner') . ' · ' . (string) config('brand.name') . ($this->subject !== '' ? ' · ' . $this->subject : ''),
            ['italic' => true, 'color' => ExcelExport::COLOR_INFO_TEXT])]);
        $section = ['bold' => true, 'color' => 'FFFFFF', 'fill' => ExcelExport::COLOR_SECTION_BG];
        foreach ($s['blocks'] as $k => $b) {
            $row = $plans[$k]['start'];
            switch ($b['type']) {
                case 'heading':
                    $x->row($row, [1 => $this->textCell($b['text'], $section)]);
                    $merges[] = "A{$row}:{$last}{$row}";
                    break;
                case 'meta':
                    foreach ($b['rows'] as [$key, $v]) {
                        $cells = [1 => $this->textCell((string) $key, ['bold' => true])];
                        $long = is_string($v) && mb_strlen($v) > 60;
                        $c = $this->valueCell($v, is_int($v) ? 'int' : (is_float($v) ? 'qty' : ($v instanceof DateTimeInterface ? 'datetime' : 'text')),
                            $long ? ['wrap' => true, 'vertical' => 'top'] : [], false);
                        if ($c !== null) {
                            $cells[2] = $c;
                        }
                        $height = null;
                        if ($long) {
                            $merges[] = "B{$row}:{$last}{$row}";
                            $height = 15 * min(6, (int) ceil(mb_strlen($v) / max(60, 12 * $cols)));
                        }
                        $x->row($row, $cells, $height);
                        $row++;
                    }
                    break;
                case 'paragraphs':
                    foreach ($b['items'] as $text) {
                        $x->row($row, [1 => $this->textCell((string) $text, ['wrap' => true, 'vertical' => 'top'])],
                            15 * max(1, min(8, (int) ceil(mb_strlen((string) $text) / max(80, 14 * $cols)))));
                        $merges[] = "A{$row}:{$last}{$row}";
                        $row++;
                    }
                    break;
                case 'table':
                    $this->writeTable($b, $plans[$k], $merges);
                    break;
            }
        }
        $footer = '&L&8' . str_replace('&', '&&', (string) config('brand.owner') . ' · ' . $this->title) . '&C&8&A&R&8Page &P of &N';
        $x->endSheet($merges, $main !== null && $main[1] > $main[0] ? $main : null, $main[0] ?? null, (bool) $s['landscape'], $footer);
    }

    /** @return array{title: bool, header: int, first: int, last: int, empty: bool, decimals: array<int, int>, widths: array<int, int>} */
    private function planTable(array $b, int $row): array
    {
        $columns = array_values($b['columns']);
        $title = ($b['title'] ?? null) !== null;
        $header = $row + ($title ? 1 : 0);
        $widths = [];
        foreach ($columns as $i => $c) {
            $widths[$i + 1] = min(18, mb_strlen($c['label']));
        }
        $n = count($b['rows']);
        if ($n === 0) {
            return ['title' => $title, 'header' => $header, 'first' => $header + 1, 'last' => $header + 1, 'empty' => true, 'decimals' => [], 'widths' => $widths];
        }
        $decimals = array_fill(0, count($columns), 0);
        $qty = array_keys(array_filter($columns, static fn ($c) => $c['type'] === 'qty'));
        $r = 0;
        foreach ($b['rows'] as $data) {
            foreach ($qty as $i) {
                $v = $data[$i] ?? null;
                if (is_int($v) || is_float($v)) {
                    $decimals[$i] = max($decimals[$i], self::decimals((float) $v));
                }
            }
            if ($r < self::WIDTH_ROWS) {
                foreach ($columns as $i => $c) {
                    [$type, $v] = self::typed($data[$i] ?? null, $c['type']);
                    $widths[$i + 1] = max($widths[$i + 1] ?? 0, self::width($v, $type));
                }
            } elseif ($qty === []) {
                break;   // nothing else to learn from the rest
            }
            $r++;
        }
        foreach ($columns as $i => $c) {
            if ($c['wrap'] ?? false) {
                $widths[$i + 1] = min($widths[$i + 1] ?? 0, 50);
            }
        }

        return ['title' => $title, 'header' => $header, 'first' => $header + 1, 'last' => $header + $n, 'empty' => false, 'decimals' => $decimals, 'widths' => $widths];
    }

    private function writeTable(array $b, array $p, array &$merges): void
    {
        $x = $this->out;
        $columns = array_values($b['columns']);
        $n = max(1, count($columns));
        $lastCol = XlsxStream::col($n);
        $row = $p['start'];
        if ($p['title']) {
            $x->row($row, [1 => $this->textCell((string) $b['title'], ['bold' => true, 'color' => 'FFFFFF', 'fill' => ExcelExport::COLOR_SECTION_BG])]);
            $merges[] = "A{$row}:{$lastCol}{$row}";
        }
        $headerStyle = ['bold' => true, 'color' => ExcelExport::COLOR_COL_TEXT, 'fill' => ExcelExport::COLOR_COL_BG, 'horizontal' => 'center', 'vertical' => 'center',
            'wrap' => true, 'border' => ! $p['empty']];
        $cells = [];
        foreach ($columns as $i => $c) {
            $cells[$i + 1] = $this->textCell((string) $c['label'], $headerStyle);
        }
        $x->row($p['header'], $cells, 30);
        if ($p['empty']) {
            $r = $p['header'] + 1;
            $x->row($r, [1 => $this->textCell((string) ($b['empty'] ?? 'No records for this selection.'), ['italic' => true, 'color' => self::MUTED])]);
            $merges[] = "A{$r}:{$lastCol}{$r}";

            return;
        }
        // The style each column gives its cells (format, alignment, wrapping, border), as the 6C.4 ranges did.
        $base = [];
        foreach ($columns as $i => $c) {
            $s = ['border' => true];
            $format = self::format($c['type'], $p['decimals'][$i] ?? 0, (bool) ($c['seconds'] ?? false));
            if ($format !== null) {
                $s['format'] = $format;
            }
            if (in_array($c['type'], self::NUMERIC, true)) {
                $s['horizontal'] = 'right';
            }
            if ($c['wrap'] ?? false) {
                $s['wrap'] = true;
                $s['vertical'] = 'top';
            }
            $base[$i] = $s;
        }
        $emphasis = array_flip(array_map('intval', $b['emphasis'] ?? []));
        $r = $p['first'];
        $k = 0;
        foreach ($b['rows'] as $data) {
            $strong = isset($emphasis[$k]) ? ['bold' => true, 'fill' => ExcelExport::COLOR_TOTAL_BG] : [];
            $cells = [];
            foreach ($columns as $i => $c) {
                $cells[$i + 1] = $this->valueCell($data[$i] ?? null, $c['type'], $strong + $base[$i], true) ?? ['e', null, $x->style($strong + $base[$i])];
            }
            $x->row($r, $cells);
            $r++;
            $k++;
            if (++$this->written % 500 === 0) {
                $this->guard();
            }
        }
    }

    // ── Cells ───────────────────────────────────────────────────────────────────────────────

    /**
     * One typed cell, or null for an empty one. $style is the column's style; an unavailable number reads N/A in italic
     * grey; an 'auto' cell takes its own number format and alignment.
     *
     * @return array{0: string, 1: mixed, 2: int}|null
     */
    private function valueCell(mixed $v, string $type, array $style, bool $table): ?array
    {
        $auto = $type === 'auto';
        [$type, $v] = self::typed($v, $type);
        if ($v === null || $v === '') {
            if (in_array($type, self::NUMERIC, true)) {
                return ['s', self::NA, $this->out->style(['italic' => true, 'color' => self::MUTED] + $style)];
            }

            return null;
        }
        if ($auto && $table && ($f = self::format($type, is_numeric($v) ? self::decimals((float) $v) : 0, false)) !== null) {
            $style = ['format' => $f, 'horizontal' => 'right'] + $style;
        }
        switch ($type) {
            case 'int':
            case 'qty':
                if (is_numeric($v)) {
                    return ['n', $type === 'int' ? (int) $v : (float) $v, $this->out->style($style)];
                }
                break;
            case 'pct':
                if (is_numeric($v)) {
                    return ['n', (float) $v, $this->out->style($style)];
                }
                break;
            case 'dur':
                if (is_numeric($v)) {
                    return ['n', (float) $v / 86400, $this->out->style($style)];
                }
                break;
            case 'datetime':
            case 'date':
                $d = $v instanceof DateTimeInterface ? $v : self::parseLocal((string) $v);
                if ($d !== null) {
                    return ['n', (float) ExcelDate::PHPToExcel($d), $this->out->style($style)];
                }
                break;
            case 'bool':
                return $this->textCell($v ? 'Yes' : 'No', $style);
        }

        return $this->textCell(is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v, $style);
    }

    /** Untrusted text: always a string cell; a leading formula character is kept as text with the quote prefix. */
    private function textCell(string $s, array $style): array
    {
        $s = self::clean($s);

        return ['s', $s, $this->out->style($style + (self::risky($s) ? ['quote' => true] : []))];
    }

    /** @return array{0: string, 1: mixed} the cell's own type and value (an 'auto' column names it per cell) */
    private static function typed(mixed $v, string $type): array
    {
        if (is_array($v) && array_key_exists('__t', $v)) {
            return [$v['__t'], $v['v']];
        }

        return [$type === 'auto' ? 'text' : $type, $v];
    }

    /** Text as written: valid UTF-8, control characters (other than line breaks) removed, at most Excel's 32,767 characters. */
    public static function clean(string $s): string
    {
        $s = mb_scrub($s, 'UTF-8');
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';

        return mb_substr($s, 0, 32767);
    }

    /** A value Excel (or another spreadsheet) could read as a formula or a command when it is retyped. */
    public static function risky(string $s): bool
    {
        return $s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true);
    }

    /** Stop before the request's memory limit: the workbook is refused whole (never sent partly written). */
    private function guard(): void
    {
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit > 0 && self::memoryRoom($limit) === 0) {
            throw new WorkbookTooLarge('memory', memory_get_usage(), $limit);
        }
    }

    private static function format(string $type, int $decimals, bool $seconds): ?string
    {
        return match ($type) {
            'int' => '#,##0',
            'qty' => '#,##0' . ($decimals > 0 ? '.' . str_repeat('0', $decimals) : ''),
            'pct' => self::PERCENT,
            'dur' => self::DURATION,
            'datetime' => $seconds ? self::DATETIME_S : self::DATETIME,
            'date' => self::DATE,
            default => null,
        };
    }

    private static function parseLocal(string $s): ?\DateTimeImmutable
    {
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $f) {
            $d = \DateTimeImmutable::createFromFormat('!' . $f, $s);
            if ($d !== false && $d->format($f) === $s) {
                return $d;
            }
        }

        return null;
    }

    private static function decimals(float $v): int
    {
        for ($d = 0; $d < 3; $d++) {
            if (abs($v - round($v, $d)) < 1e-9) {
                return $d;
            }
        }

        return 3;
    }

    private static function width(mixed $v, string $type): int
    {
        return match ($type) {
            'datetime' => 17,
            'date' => 11,
            'dur' => 10,
            'pct' => 8,
            'int', 'qty' => $v === null ? 4 : (is_numeric($v) ? strlen(number_format((float) $v, 2)) : mb_strlen((string) $v)),
            default => $v === null ? 0 : min(60, mb_strlen(is_bool($v) ? 'Yes' : (string) $v)),
        };
    }

    /** Excel sheet names: at most 31 characters, none of []:*?/\, unique within the workbook. */
    private function uniqueName(string $name, array &$used): string
    {
        $base = mb_substr(trim(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $name)), 0, 31) ?: 'Sheet';
        $n = $base;
        for ($i = 2; isset($used[mb_strtolower($n)]); $i++) {
            $n = mb_substr($base, 0, 31 - strlen(" ($i)")) . " ($i)";
        }
        $used[mb_strtolower($n)] = true;

        return $n;
    }

    private static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int) $v;

        return match (strtoupper(substr($v, -1))) {
            'G' => $n * 1024 ** 3,
            'M' => $n * 1024 ** 2,
            'K' => $n * 1024,
            default => $n,
        };
    }
}
