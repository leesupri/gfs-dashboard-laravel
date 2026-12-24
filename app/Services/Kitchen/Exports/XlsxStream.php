<?php

namespace App\Services\Kitchen\Exports;

use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use RuntimeException;
use XMLWriter;
use ZipArchive;

/**
 * A forward-only XLSX (SpreadsheetML) writer with constant memory (Phase 6D Part B, phase6d-implementation.md). PHP's own
 * XMLWriter and ZipArchive only (ext-xmlwriter and ext-zip: already required by PhpSpreadsheet and installed in the
 * Docker image), no new package.
 *
 * Each worksheet's XML is written row by row to a private file next to the target and flushed as it grows, so neither the
 * cells nor the XML are held in memory. Strings go to the shared-string table, itself written to a private file as they
 * come (short repeated values such as stations and statuses are stored once, through a map of bounded size); styles are
 * a small registry of distinct combinations. The package is assembled only when every sheet is complete: until finish() returns, the target
 * holds no workbook (the caller never offers a file that failed), and the part files are removed in every case.
 *
 * This is the low-level layer: KitchenWorkbook decides the layout (rows, merges, widths, formats) exactly as before.
 */
final class XlsxStream
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Rows between XMLWriter flushes to disk. */
    private const FLUSH_ROWS = 200;

    /** Built-in number formats (no numFmt element needed). */
    private const BUILTIN_FORMATS = ['General' => 0, '0' => 1, '0.00' => 2, '#,##0' => 3, '#,##0.00' => 4, '0%' => 9, '0.00%' => 10];

    private string $dir;

    /** @var list<array{name: string, file: string, defined: list<array{0: string, 1: string}>}> */
    private array $sheets = [];

    private ?XMLWriter $w = null;

    private int $pending = 0;

    /** @var array<string, int> */
    private array $fonts = [];

    /** @var array<string, int> */
    private array $fills = [];

    /** @var array<string, int> */
    private array $borders = [];

    /** @var array<string, int> */
    private array $formats = [];

    /** @var array<string, int> */
    private array $xfs = [];

    /** @var list<string> */
    private array $fontXml = [];

    /** @var list<string> */
    private array $fillXml = [];

    /** @var list<string> */
    private array $borderXml = [];

    /** @var list<string> */
    private array $xfXml = [];

    /** @var array<int, string> */
    private array $formatXml = [];

    /** @var list<string> files created here (removed by cleanup()) */
    private array $created = [];

    /** Shared strings: the table's body (a private file), the number of entries and of references, a bounded map. */
    private $sst = null;

    private int $sstUnique = 0;

    private int $sstCount = 0;

    /** @var array<string, int> */
    private array $sstMap = [];

    /** Distinct short strings remembered for re-use (memory stays bounded whatever the number of rows). */
    private const SST_MAP_SIZE = 20000;

    private const SST_MAP_LENGTH = 80;

    public function __construct(private readonly string $target)
    {
        $this->dir = $target . '.parts';
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700) && ! is_dir($this->dir)) {
            throw new RuntimeException('The workbook could not be prepared.');
        }
        // Index 0 of every collection is the default Excel expects; fills 0 and 1 are reserved by the format.
        $this->font([]);
        $this->fillXml = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>'];
        $this->fills = ['none' => 0, 'gray125' => 1];
        $this->border(false);
        $this->style([]);
        $body = $this->dir . '/sst.body';
        $this->created[] = $body;
        $this->sst = fopen($body, 'wb') ?: throw new RuntimeException('The workbook could not be prepared.');
    }

    /** The shared-string index of a text (a new entry unless this short text was stored already). */
    private function sharedString(string $s): int
    {
        $this->sstCount++;
        if (isset($this->sstMap[$s])) {
            return $this->sstMap[$s];
        }
        $xml = '<si><t xml:space="preserve">' . htmlspecialchars(StringHelper::controlCharacterPHP2OOXML($s), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</t></si>';
        if (fwrite($this->sst, $xml) !== strlen($xml)) {
            throw new RuntimeException('The workbook could not be written.');
        }
        $i = $this->sstUnique++;
        if (strlen($s) <= self::SST_MAP_LENGTH && count($this->sstMap) < self::SST_MAP_SIZE) {
            $this->sstMap[$s] = $i;
        }

        return $i;
    }

    // ── Styles ──────────────────────────────────────────────────────────────────────────────

    /**
     * The cell format index for this combination (created once).
     *
     * @param array{bold?: bool, italic?: bool, size?: int, color?: string, fill?: string, border?: bool, format?: ?string,
     *     horizontal?: string, vertical?: string, wrap?: bool, quote?: bool} $s
     */
    public function style(array $s): int
    {
        ksort($s);
        $key = json_encode($s);
        if (isset($this->xfs[$key])) {
            return $this->xfs[$key];
        }
        $font = $this->font(array_intersect_key($s, array_flip(['bold', 'italic', 'size', 'color'])));
        $fill = isset($s['fill']) ? $this->fill($s['fill']) : 0;
        $border = $this->border((bool) ($s['border'] ?? false));
        $fmt = $this->format($s['format'] ?? null);
        $align = '';
        foreach (['horizontal' => 'horizontal', 'vertical' => 'vertical'] as $k => $attr) {
            if (isset($s[$k])) {
                $align .= ' ' . $attr . '="' . $s[$k] . '"';
            }
        }
        if ($s['wrap'] ?? false) {
            $align .= ' wrapText="1"';
        }
        $attrs = 'numFmtId="' . $fmt . '" fontId="' . $font . '" fillId="' . $fill . '" borderId="' . $border . '" xfId="0"'
            . ($fmt ? ' applyNumberFormat="1"' : '') . ($font ? ' applyFont="1"' : '') . ($fill ? ' applyFill="1"' : '') . ($border ? ' applyBorder="1"' : '')
            . ($align !== '' ? ' applyAlignment="1"' : '') . (($s['quote'] ?? false) ? ' quotePrefix="1"' : '');
        $this->xfXml[] = '<xf ' . $attrs . ($align !== '' ? '><alignment' . $align . '/></xf>' : '/>');

        return $this->xfs[$key] = count($this->xfXml) - 1;
    }

    private function font(array $f): int
    {
        ksort($f);
        $key = json_encode($f);
        if (! isset($this->fonts[$key])) {
            $this->fontXml[] = '<font>' . (($f['bold'] ?? false) ? '<b/>' : '') . (($f['italic'] ?? false) ? '<i/>' : '')
                . '<sz val="' . (int) ($f['size'] ?? 11) . '"/>' . (isset($f['color']) ? '<color rgb="FF' . $f['color'] . '"/>' : '<color theme="1"/>')
                . '<name val="Calibri"/><family val="2"/><scheme val="minor"/></font>';
            $this->fonts[$key] = count($this->fontXml) - 1;
        }

        return $this->fonts[$key];
    }

    private function fill(string $rgb): int
    {
        if (! isset($this->fills[$rgb])) {
            $this->fillXml[] = '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor rgb="FF' . $rgb . '"/></patternFill></fill>';
            $this->fills[$rgb] = count($this->fillXml) - 1;
        }

        return $this->fills[$rgb];
    }

    private function border(bool $thin): int
    {
        $key = $thin ? 'thin' : 'none';
        if (! isset($this->borders[$key])) {
            $side = static fn (string $e) => $thin ? '<' . $e . ' style="thin"><color rgb="FF' . \App\Helpers\ExcelExport::COLOR_BORDER . '"/></' . $e . '>' : '<' . $e . '/>';
            $this->borderXml[] = '<border>' . $side('left') . $side('right') . $side('top') . $side('bottom') . '<diagonal/></border>';
            $this->borders[$key] = count($this->borderXml) - 1;
        }

        return $this->borders[$key];
    }

    private function format(?string $code): int
    {
        if ($code === null || $code === '' || $code === 'General') {
            return 0;
        }
        if (isset(self::BUILTIN_FORMATS[$code])) {
            return self::BUILTIN_FORMATS[$code];
        }
        if (! isset($this->formats[$code])) {
            $id = 164 + count($this->formats);
            $this->formats[$code] = $id;
            $this->formatXml[$id] = $code;
        }

        return $this->formats[$code];
    }

    // ── Sheets ──────────────────────────────────────────────────────────────────────────────

    /**
     * Open a worksheet. Everything that precedes the cells in the format is given here: the used range, the frozen header,
     * the column widths (1-based column => width).
     *
     * @param array<int, float> $widths
     */
    public function startSheet(string $name, int $lastRow, int $lastCol, ?int $freezeBelow, array $widths, bool $selected): void
    {
        if ($this->w !== null) {
            throw new RuntimeException('A sheet is already open.');
        }
        $file = $this->dir . '/sheet' . (count($this->sheets) + 1) . '.xml';
        $this->created[] = $file;
        $w = new XMLWriter();
        if (! $w->openUri($file)) {
            throw new RuntimeException('The workbook could not be written.');
        }
        $w->startDocument('1.0', 'UTF-8', 'yes');
        $w->startElement('worksheet');
        $w->writeAttribute('xmlns', self::NS);
        $w->writeAttribute('xmlns:r', self::NS_R);
        $w->writeRaw('<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>');
        $w->writeRaw('<dimension ref="A1:' . self::col(max(1, $lastCol)) . max(1, $lastRow) . '"/>');
        $view = '<sheetView workbookViewId="0"' . ($selected ? ' tabSelected="1"' : '') . '>';
        if ($freezeBelow !== null && $freezeBelow > 1) {
            $view .= '<pane ySplit="' . ($freezeBelow - 1) . '" topLeftCell="A' . $freezeBelow . '" activePane="bottomLeft" state="frozen"/>'
                . '<selection pane="bottomLeft" activeCell="A' . $freezeBelow . '" sqref="A' . $freezeBelow . '"/>';
        } else {
            $view .= '<selection activeCell="A1" sqref="A1"/>';
        }
        $w->writeRaw('<sheetViews>' . $view . '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>');
        if ($widths !== []) {
            ksort($widths);
            $cols = '';
            foreach ($widths as $c => $width) {
                $cols .= '<col min="' . $c . '" max="' . $c . '" width="' . self::num((float) $width) . '" customWidth="1"/>';
            }
            $w->writeRaw('<cols>' . $cols . '</cols>');
        }
        $w->startElement('sheetData');
        $this->w = $w;
        $this->pending = 0;
        $this->sheets[] = ['name' => $name, 'file' => $file, 'defined' => []];
    }

    /**
     * One row. Cells: 1-based column => [kind, value, style] with kind 's' (text), 'n' (number) or 'e' (styled, empty).
     *
     * @param array<int, array{0: string, 1: mixed, 2: int}> $cells
     */
    public function row(int $r, array $cells, ?float $height = null): void
    {
        $w = $this->w ?? throw new RuntimeException('No sheet is open.');
        $w->startElement('row');
        $w->writeAttribute('r', (string) $r);
        if ($height !== null) {
            $w->writeAttribute('ht', self::num($height));
            $w->writeAttribute('customHeight', '1');
        }
        ksort($cells);
        foreach ($cells as $c => [$kind, $v, $s]) {
            $w->startElement('c');
            $w->writeAttribute('r', self::col($c) . $r);
            if ($s > 0) {
                $w->writeAttribute('s', (string) $s);
            }
            if ($kind === 'n') {
                $w->writeElement('v', self::num($v));
            } elseif ($kind === 's') {
                $w->writeAttribute('t', 's');
                $w->writeElement('v', (string) $this->sharedString((string) $v));
            }
            $w->endElement();
        }
        $w->endElement();
        if (++$this->pending >= self::FLUSH_ROWS) {
            $w->flush();
            $this->pending = 0;
        }
    }

    /**
     * Close the open worksheet with what follows its cells in the format.
     *
     * @param list<string> $merges ranges such as A1:F1
     * @param array{0: int, 1: int, 2: int}|null $filter [header row, last row, last column]
     */
    public function endSheet(array $merges, ?array $filter, ?int $printTitleRow, bool $landscape, string $footer): void
    {
        $w = $this->w ?? throw new RuntimeException('No sheet is open.');
        $w->endElement();   // sheetData
        $i = count($this->sheets) - 1;
        $quoted = "'" . str_replace("'", "''", $this->sheets[$i]['name']) . "'";
        if ($filter !== null) {
            [$h, $last, $lastCol] = $filter;
            $w->writeRaw('<autoFilter ref="A' . $h . ':' . self::col($lastCol) . $last . '"/>');
            $this->sheets[$i]['defined'][] = ['_xlnm._FilterDatabase', $quoted . '!$A$' . $h . ':$' . self::col($lastCol) . '$' . $last];
        }
        if ($merges !== []) {
            $w->startElement('mergeCells');
            $w->writeAttribute('count', (string) count($merges));
            foreach ($merges as $m) {
                $w->startElement('mergeCell');
                $w->writeAttribute('ref', $m);
                $w->endElement();
            }
            $w->endElement();
        }
        if ($printTitleRow !== null) {
            $this->sheets[$i]['defined'][] = ['_xlnm.Print_Titles', $quoted . '!$' . $printTitleRow . ':$' . $printTitleRow];
        }
        $w->writeRaw('<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.25" footer="0.25"/>');
        $w->writeRaw('<pageSetup paperSize="9" orientation="' . ($landscape ? 'landscape' : 'portrait') . '" fitToWidth="1" fitToHeight="0"/>');
        $w->startElement('headerFooter');
        $w->writeElement('oddFooter', $footer);
        $w->endElement();
        $w->endElement();   // worksheet
        $w->endDocument();
        $w->flush();
        $this->w = null;
    }

    // ── Package ─────────────────────────────────────────────────────────────────────────────

    /**
     * Assemble the package at the target (overwriting it) and check it. Returns the file size.
     *
     * @param array{title: string, subject: string, creator: string, company: string} $props
     */
    public function finish(array $props): int
    {
        if ($this->w !== null || $this->sheets === []) {
            throw new RuntimeException('The workbook is incomplete.');
        }
        $zip = new ZipArchive();
        if ($zip->open($this->target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The workbook could not be written.');
        }
        $n = count($this->sheets);
        $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
        for ($i = 1; $i <= $n; $i++) {
            $types .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $zip->addFromString('[Content_Types].xml', $types . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $e = static fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" '
            . 'xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:creator>' . $e($props['creator']) . '</dc:creator><cp:lastModifiedBy>' . $e($props['creator']) . '</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '<dc:title>' . $e($props['title']) . '</dc:title><dc:subject>' . $e($props['subject']) . '</dc:subject></cp:coreProperties>');
        $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>' . $e($props['creator']) . '</Application>'
            . '<Company>' . $e($props['company']) . '</Company></Properties>');
        $sheets = '';
        $rels = '';
        $defined = '';
        foreach ($this->sheets as $i => $s) {
            $sheets .= '<sheet name="' . $e($s['name']) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
            $rels .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($i + 1) . '.xml"/>';
            foreach ($s['defined'] as [$name, $ref]) {
                $defined .= '<definedName name="' . $name . '" localSheetId="' . $i . '"' . ($name === '_xlnm._FilterDatabase' ? ' hidden="1"' : '') . '>' . $e($ref) . '</definedName>';
            }
            $zip->addFile($s['file'], 'xl/worksheets/sheet' . ($i + 1) . '.xml');
        }
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="' . self::NS . '" xmlns:r="' . self::NS_R . '"><workbookPr/><bookViews><workbookView activeTab="0"/></bookViews>'
            . '<sheets>' . $sheets . '</sheets>' . ($defined !== '' ? '<definedNames>' . $defined . '</definedNames>' : '') . '</workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels
            . '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '<Relationship Id="rId' . ($n + 2) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        $zip->addFile($this->sharedStringsFile(), 'xl/sharedStrings.xml');
        if (! $zip->close()) {
            throw new RuntimeException('The workbook could not be written.');
        }
        // The package must open again before it is offered: a damaged file is never sent.
        $check = new ZipArchive();
        if ($check->open($this->target, ZipArchive::CHECKCONS) !== true || $check->numFiles !== 8 + $n) {
            throw new RuntimeException('The workbook failed its integrity check.');
        }
        $check->close();
        clearstatcache(true, $this->target);

        return (int) filesize($this->target);
    }

    /** The shared-string part: its header (the counts are known only now), then the body written so far. */
    private function sharedStringsFile(): string
    {
        fclose($this->sst);
        $this->sst = null;
        $file = $this->dir . '/sharedStrings.xml';
        $this->created[] = $file;
        $out = fopen($file, 'wb');
        $in = fopen($this->dir . '/sst.body', 'rb');
        if ($out === false || $in === false) {
            throw new RuntimeException('The workbook could not be written.');
        }
        fwrite($out, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<sst xmlns="' . self::NS . '" count="' . $this->sstCount . '" uniqueCount="' . $this->sstUnique . '">');
        stream_copy_to_stream($in, $out);
        fwrite($out, '</sst>');
        fclose($in);
        if (! fclose($out)) {
            throw new RuntimeException('The workbook could not be written.');
        }

        return $file;
    }

    /** Remove the part files (always, whether the workbook was finished or not). */
    public function cleanup(): void
    {
        if ($this->w !== null) {
            $this->w->flush();
            $this->w = null;
        }
        if (is_resource($this->sst)) {
            fclose($this->sst);
        }
        $this->sst = null;
        $this->sstMap = [];
        foreach ($this->created as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        $this->created = [];
        if (is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    private function stylesXml(): string
    {
        $fmts = '';
        foreach ($this->formatXml as $id => $code) {
            $fmts .= '<numFmt numFmtId="' . $id . '" formatCode="' . htmlspecialchars($code, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<styleSheet xmlns="' . self::NS . '">'
            . ($fmts !== '' ? '<numFmts count="' . count($this->formatXml) . '">' . $fmts . '</numFmts>' : '')
            . '<fonts count="' . count($this->fontXml) . '">' . implode('', $this->fontXml) . '</fonts>'
            . '<fills count="' . count($this->fillXml) . '">' . implode('', $this->fillXml) . '</fills>'
            . '<borders count="' . count($this->borderXml) . '">' . implode('', $this->borderXml) . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfXml) . '">' . implode('', $this->xfXml) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    /** Column letters for a 1-based index. */
    public static function col(int $i): string
    {
        $s = '';
        for (; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }

        return $s;
    }

    /** A number as the format stores it: the shortest text that reads back as the same value. */
    private static function num(int|float|string $v): string
    {
        if (is_int($v)) {
            return (string) $v;
        }
        $v = (float) $v;
        if (! is_finite($v)) {
            throw new RuntimeException('A number cannot be written.');
        }
        $s = json_encode($v);

        return str_ends_with($s, '.0') ? substr($s, 0, -2) : $s;
    }
}
