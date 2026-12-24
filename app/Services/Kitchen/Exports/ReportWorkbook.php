<?php

namespace App\Services\Kitchen\Exports;

use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsAccess;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Reports\KitchenReports;
use App\Services\Kitchen\Reports\ReportRequest;
use Illuminate\Support\Carbon;

/**
 * One Kitchen Report as an Excel workbook (Phase 6C.4, phase6c4-implementation.md, Parts C-D). The workbook is the
 * report's own view model (KitchenReports::build()), calculated by the same service for the same selection, with every
 * authorised matching row of the main table instead of one page. Nothing is calculated here: values are copied with
 * their types. What the viewer may not see is never built, so it cannot reach the file.
 *
 * Sheets: Summary (selection, generated, coverage, management summary), Details (the main table, filterable), one sheet
 * per non-empty breakdown table, Data Quality (notes, exclusions, what is hidden and why) and Definitions.
 */
final class ReportWorkbook
{
    public const STREAMS = ['kitchen_orders' => 'Kitchen orders', 'kitchen_lines' => 'Kitchen lines', 'sales_lines' => 'Sales lines', 'activity_logs' => 'Activity log'];

    private const DATETIME = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/';

    private const DATE = '/^\d{4}-\d{2}-\d{2}$/';

    public function __construct(private readonly KitchenReports $reports, private readonly KitchenMetrics $metrics)
    {
    }

    /**
     * @param array<int, string> $stationNames id => name (the viewer's options)
     * @return array{book: KitchenWorkbook, title: string, rows: int, filename: string} (the view model itself is not kept: its
     *         copy in the workbook is the only one held while the file is written)
     */
    public function build(string $report, ReportRequest $req, AnalyticsAccess $access, StaffUser $staff, ?array $scope, array $stationNames): array
    {
        $vm = $this->reports->build($report, $req->forExport(), $access, $staff, $scope);
        $w = $req->query->window();
        $book = new KitchenWorkbook($vm['title'], self::period($req));
        $book->sheet('Summary', $vm['title'] . ' · Summary', $this->summary($vm, $req, $w, $access, $staff, $scope, $stationNames), ['landscape' => false]);
        $rows = 0;
        $empty = [];
        $defs = [];
        foreach (array_keys($vm['tables']) as $k) {   // by key: the view model's rows are handed over, not copied
            [$columns, $data] = self::lazy($vm['tables'][$k]);
            $t = array_diff_key($vm['tables'][$k], ['rows' => true]);
            unset($vm['tables'][$k]['rows']);
            $defs[] = [$t['title'], $columns];
            if (! empty($t['main'])) {
                $rows = count($data);
                $book->sheet('Details', $vm['title'] . ' · ' . $t['title'], [
                    ['type' => 'paragraphs', 'items' => array_values(array_filter([$t['hint'] ?? null, count($data) . ' row(s): every row of this selection you may see, sorted as on the report page.']))],
                    ['type' => 'table', 'columns' => $columns, 'rows' => $data, 'main' => true, 'empty' => $t['empty'] ?? 'No records for this selection.'],
                ]);
            } elseif (count($data) === 0) {
                $empty[] = $t['title'] . ': ' . ($t['empty'] ?? 'no rows for this selection') . '.';
            } else {
                $book->sheet($t['title'], $vm['title'] . ' · ' . $t['title'], [
                    ['type' => 'paragraphs', 'items' => array_values(array_filter([$t['hint'] ?? null]))],
                    ['type' => 'table', 'columns' => $columns, 'rows' => $data, 'main' => true],
                ]);
            }
        }
        $book->sheet('Data Quality', $vm['title'] . ' · Data quality', $this->quality($vm, $req, $empty), ['landscape' => false]);
        $book->sheet('Definitions', $vm['title'] . ' · Definitions', $this->definitions($vm, $defs), ['landscape' => false]);

        return ['book' => $book, 'title' => $vm['title'], 'rows' => $rows, 'filename' => self::filename($report, $req)];
    }

    public static function filename(string $report, ReportRequest $req): string
    {
        $q = $req->query;

        return 'kitchen-' . $report . '_' . $q->from . ($q->from === $q->to ? '' : '_to_' . $q->to) . '.xlsx';
    }

    public static function period(ReportRequest $req): string
    {
        $q = $req->query;
        $from = Carbon::parse($q->from);
        $to = Carbon::parse($q->to);
        $days = $q->dayCount();

        return $q->from === $q->to ? $from->format('l, d M Y') : $from->format('d M Y') . ' – ' . $to->format('d M Y') . " ({$days} days)";
    }

    // ── Sheets ──────────────────────────────────────────────────────────────────────────────

    private function summary(array $vm, ReportRequest $req, AnalyticsWindow $w, AnalyticsAccess $access, StaffUser $staff, ?array $scope, array $stationNames): array
    {
        $q = $req->query;
        $meta = [
            ['Report', $vm['title']],
            ['About this report', $vm['summary']],
            ['Period', self::period($req) . ($vm['window']['provisional'] ? ' — still running: figures as of generation' : '')],
            ['Date basis', $q->basis === AnalyticsWindow::BUSINESS ? 'Quinos business date (sends without a recorded business date are not placed on any date; see Data Quality)'
                : 'Kitchen send time (Asia/Jakarta calendar day)'],
            ['Day definition', (string) ($vm['window']['day_definition'] ?? '')],
            ['Stations', self::stations($q->stations, $scope, $stationNames)],
            ['Applied filters', self::filters($req)],
            ['Generated', Carbon::now(AnalyticsWindow::TIMEZONE)->format('d M Y H:i:s') . ' (Asia/Jakarta)'],
            ['Generated by', trim((string) $staff->name) !== '' ? trim((string) $staff->name) : 'Staff #' . $staff->id],
            ['Source', 'GFS Portal kitchen records (application database). Quinos is not queried by this workbook.'],
        ];
        if ($req->ignored !== []) {
            $meta[] = ['Ignored filters', implode('; ', $req->ignored)];
        }
        $blocks = [['type' => 'meta', 'rows' => $meta]];

        $cov = $access->coverage() ? $this->metrics->monitoringCoverage($w) : null;
        $blocks[] = ['type' => 'heading', 'text' => 'Monitoring coverage'];
        if ($cov === null) {
            $blocks[] = ['type' => 'paragraphs', 'items' => ['Not shown with your permissions (needs kitchen.analytics.diagnostics or kitchen.health.view).']];
        } else {
            $rows = [];
            foreach (self::STREAMS as $k => $label) {
                $s = $cov['by_stream'][$k] ?? null;
                $rows[] = [$label, $s === null ? null : $s['rate'], $s === null ? null : $s['covered_seconds'], $s === null ? 'Not monitored in this period' : null];
            }
            $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Stream', 'type' => 'text'], ['label' => 'Share of the elapsed period monitored', 'type' => 'pct'],
                ['label' => 'Time monitored', 'type' => 'dur'], ['label' => 'Note', 'type' => 'text']], 'rows' => $rows];
            $blocks[] = ['type' => 'paragraphs', 'items' => ['Coverage is a share of time, not of orders. Elapsed period: ' . self::duration($cov['elapsed_seconds']) . '. ' . $cov['note']]];
        }

        $blocks[] = ['type' => 'heading', 'text' => 'Management summary'];
        $rows = [];
        foreach ($vm['cards'] as $c) {
            $rows[] = [$c['label'], self::typed($c['value'] ?? null, $c['format'] ?? 'int'), self::text($c['sub'] ?? null), (string) $c['id']];
        }
        $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Measure', 'type' => 'text'], ['label' => 'Value', 'type' => 'auto'],
            ['label' => 'Detail', 'type' => 'text', 'wrap' => true], ['label' => 'Metric', 'type' => 'id']], 'rows' => $rows, 'empty' => 'No summary figures for this selection.'];

        return $blocks;
    }

    private function quality(array $vm, ReportRequest $req, array $empty): array
    {
        $blocks = [['type' => 'heading', 'text' => 'How to read these figures'], ['type' => 'paragraphs', 'items' => array_values(array_unique($vm['notes']))]];
        $hidden = $vm['hidden'];
        if ($hidden !== []) {
            $blocks[] = ['type' => 'heading', 'text' => 'Not included with your permissions'];
            $blocks[] = ['type' => 'paragraphs', 'items' => $hidden];
        }
        if ($req->ignored !== []) {
            $blocks[] = ['type' => 'heading', 'text' => 'Filters ignored'];
            $blocks[] = ['type' => 'paragraphs', 'items' => $req->ignored];
        }
        if ($empty !== []) {
            $blocks[] = ['type' => 'heading', 'text' => 'Breakdowns with no rows (no sheet created)'];
            $blocks[] = ['type' => 'paragraphs', 'items' => $empty];
        }
        $blocks[] = ['type' => 'heading', 'text' => 'Evidence rules'];
        $blocks[] = ['type' => 'paragraphs', 'items' => [
            'N/A means not available: no eligible record, or no trustworthy timestamp. It is never zero, and it is excluded from any sum.',
            'Historical imports (records collected after the fact) and Observation Only work are never used for staff performance: acknowledgement, preparation, collection and serving compliance judge eligible work only (Data Quality of each figure: the excluded counts and their reasons).',
            'Durations exclude unavailable timings rather than treating them as zero; median, P90 and P95 are over valid samples only.',
            'An item prepared at several stations is one order item and one station work item at each station: it is never counted twice as an order item.',
            'Physical paper printing is not observable: a kitchen record shows Quinos sent the line, never that paper was printed. A reprint request is not a confirmation of printing.',
        ]];

        return $blocks;
    }

    private function definitions(array $vm, array $defs): array
    {
        $types = ['text' => 'Text', 'id' => 'Identifier (text, never a number)', 'int' => 'Count', 'qty' => 'Quantity (portions, up to 3 decimals)',
            'pct' => 'Percentage of the eligible records', 'dur' => 'Duration (hours:minutes:seconds; can exceed 24 hours)', 'datetime' => 'Date and time (Asia/Jakarta)',
            'date' => 'Date (Asia/Jakarta)', 'auto' => 'As stated on each row'];
        $rows = [];
        foreach ($defs as [$table, $columns]) {
            foreach ($columns as $c) {
                $rows[] = [$table, $c['label'], $types[$c['type']] ?? $c['type']];
            }
        }
        $terms = [
            ['Sale recorded', 'A Quinos sales line exists for the item (the portal\'s copy).'],
            ['Kitchen record observed', 'Quinos wrote the line to its kitchen order tables and the portal collected it.'],
            ['Expected station / observed routing', 'Where the portal\'s configuration placed the work, and which Quinos printer(s) the kitchen record named.'],
            ['Missing kitchen record', 'System-detected: a sales line routed to a Kitchen Display with no kitchen record, inside monitoring coverage.'],
            ['Uncertain kitchen record', 'Inferred: the configuration or the monitoring coverage at the time was not observed, so the absence is not proof.'],
            ['Screen observation', 'A screen showed the work. It is not a staff action.'],
            ['Staff acknowledgement / preparation started / ready', 'Portal actions recorded by staff (portal clock).'],
            ['Collected / served', 'Pass and service actions recorded in the portal.'],
            ['Historical import', 'A send recorded after the fact (catch-up): what Quinos stored, not live kitchen work.'],
            ['Observation Only', 'A station mode that displays work and records no staff action. Its work owes no acknowledgement, readiness, collection or service.'],
            ['Paper printed', 'Always "Not observable": no source confirms physical printing.'],
            ['N/A', 'Not available (never zero).'],
        ];
        foreach ($vm['cards'] as $c) {
            $terms[] = [$c['id'] . ' · ' . $c['label'], self::text($c['sub'] ?? null) ?? ''];
        }

        return [
            ['type' => 'heading', 'text' => 'Terms'],
            ['type' => 'table', 'columns' => [['label' => 'Term', 'type' => 'text'], ['label' => 'Meaning', 'type' => 'text', 'wrap' => true]], 'rows' => $terms],
            ['type' => 'heading', 'text' => 'Columns'],
            ['type' => 'table', 'columns' => [['label' => 'Sheet / table', 'type' => 'text'], ['label' => 'Column', 'type' => 'text'], ['label' => 'Kind of value', 'type' => 'text']], 'rows' => $rows],
        ];
    }

    // ── Values ──────────────────────────────────────────────────────────────────────────────

    /**
     * A report table as workbook columns and rows: links are left out (they need the portal), cells keep their values
     * and types; a text column whose every value is a local date (time) becomes a date (time) column.
     *
     * @return array{0: list<array{label: string, type: string, wrap?: bool}>, 1: list<list<mixed>>}
     */
    public static function table(array $t): array
    {
        [$columns, $data] = self::lazy($t);

        return [$columns, is_array($data) ? $data : iterator_to_array($data, false)];
    }

    /**
     * Phase 6D: table() without holding the rows: the rows of a RowSpool are converted as they are read (MappedRows);
     * the column types are worked out in one reading pass.
     *
     * @return array{0: list<array{label: string, type: string, wrap?: bool}>, 1: list<list<mixed>>|MappedRows}
     */
    public static function lazy(array $t): array
    {
        $cols = array_values(array_filter($t['columns'], static fn ($c) => ($c['format'] ?? '') !== 'links'));
        $map = static function (array $r) use ($cols): array {
            $out = [];
            foreach ($cols as $c) {
                $out[] = self::cell($r[$c['key']] ?? null, $c['format'] ?? 'text');
            }

            return $out;
        };
        $data = $t['rows'] instanceof RowSpool ? new MappedRows($t['rows'], $map) : array_map($map, array_values($t['rows']));
        $types = [];
        $text = [];
        foreach ($cols as $i => $c) {
            $types[$i] = match ($c['format'] ?? 'text') {
                'int' => 'int', 'qty' => 'qty', 'pct' => 'pct', 'dur' => 'dur', 'id' => 'id',
                default => 'text',
            };
            if ($types[$i] === 'text') {
                $text[$i] = ['any' => false, 'datetime' => true, 'date' => true, 'long' => 0];
            }
        }
        if ($text !== []) {
            foreach ($data as $row) {
                foreach ($text as $i => &$x) {
                    $v = $row[$i];
                    if (is_string($v)) {
                        $x['long'] = max($x['long'], mb_strlen($v));
                    }
                    if ($v === null || $v === '') {
                        continue;
                    }
                    $x['any'] = true;
                    if ($x['datetime'] && (! is_string($v) || ! preg_match(self::DATETIME, $v))) {
                        $x['datetime'] = false;
                    }
                    if ($x['date'] && (! is_string($v) || ! preg_match(self::DATE, $v))) {
                        $x['date'] = false;
                    }
                }
                unset($x);
            }
        }
        $columns = [];
        foreach ($cols as $i => $c) {
            $type = $types[$i];
            $long = false;
            if ($type === 'text') {
                $x = $text[$i];
                $type = $x['any'] && $x['datetime'] ? 'datetime' : ($x['any'] && $x['date'] ? 'date' : 'text');
                $long = $type === 'text' && $x['long'] > 50;
            }
            $columns[] = ['label' => (string) $c['label'], 'type' => $type] + ($long ? ['wrap' => true] : []);
        }

        return [$columns, $data];
    }

    /** One report cell as a plain value: a number, a text, or null (unavailable / not recorded). */
    public static function cell(mixed $v, string $format): mixed
    {
        if ($v === null) {
            return null;
        }

        return match ($format) {
            'int', 'qty', 'pct', 'dur' => is_array($v) ? ($v['value'] ?? null) : (is_numeric($v) ? $v + 0 : null),
            'id' => is_array($v) ? (string) ($v['text'] ?? '') : (string) $v,
            'reasons' => is_array($v) && $v !== [] ? implode('; ', array_map(static fn ($k, $n) => str_replace('_', ' ', (string) $k) . ' ' . $n, array_keys($v), $v)) : null,
            'badge', 'cell' => is_array($v) ? self::text($v['text'] ?? null) : self::text((string) $v),
            default => is_array($v) ? self::text($v['text'] ?? null) : (is_bool($v) ? ($v ? 'Yes' : 'No') : self::text((string) $v)),
        };
    }

    /** @return array{__t: string, v: mixed} */
    private static function typed(mixed $v, string $format): array
    {
        $type = in_array($format, ['int', 'qty', 'pct', 'dur'], true) ? $format : 'text';

        return ['__t' => $type, 'v' => $type === 'text' ? self::cell($v, $format) : (is_numeric($v) ? $v + 0 : null)];
    }

    private static function text(?string $s): ?string
    {
        $s = $s === null ? null : trim($s);

        return $s === '' ? null : $s;
    }

    private static function stations(array $requested, ?array $scope, array $names): string
    {
        if ($requested === [] && $scope === null) {
            return 'All stations (whole kitchen)';
        }
        $ids = $requested !== [] ? $requested : ($scope ?? []);

        return ($requested === [] ? 'Your stations: ' : '') . implode(', ', array_map(static fn ($id) => $names[$id] ?? ($id === 0 ? 'Unassigned' : "Station #{$id}"), $ids));
    }

    private static function filters(ReportRequest $req): string
    {
        $labels = ['order_type' => 'Order type', 'service_mode' => 'Service workflow', 'department' => 'Department', 'category' => 'Category',
            'bill' => 'Bill', 'invoice' => 'Invoice', 'order' => 'Order number', 'table' => 'Table', 'item' => 'Item', 'printer' => 'Printer #', 'terminal' => 'POS terminal',
            'exception' => 'Exception reference', 'time_from' => 'Send time from', 'time_to' => 'Send time to', 'confidence' => 'Evidence confidence', 'coverage' => 'Monitoring coverage'];
        $out = [];
        foreach ($req->query->filter->describe() as $k => $v) {
            $out[] = ($labels[$k] ?? $k) . ': ' . implode(', ', array_map(static fn ($x) => $x === \App\Services\Kitchen\Analytics\AnalyticsFilter::NOT_RECORDED ? 'not recorded' : (string) $x, (array) $v));
        }
        foreach ($req->filters as $k => $v) {
            $v = match ($k) {
                'confidence' => ReportRequest::CONFIDENCE[$v] ?? $v,
                'coverage' => ReportRequest::COVERAGE[$v] ?? $v,
                default => $v,
            };
            $out[] = ($labels[$k] ?? $k) . ': ' . $v;
        }

        return $out === [] ? 'None' : implode('; ', $out);
    }

    private static function duration(int $s): string
    {
        return intdiv($s, 3600) . ' h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . ' min';
    }
}
