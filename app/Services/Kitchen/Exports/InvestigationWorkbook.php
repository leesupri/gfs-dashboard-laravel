<?php

namespace App\Services\Kitchen\Exports;

use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use Illuminate\Support\Carbon;

/**
 * The per-bill investigation workbook (Phase 6C.4, phase6c4-implementation.md, Part E): the Order Journey of one bill
 * (KitchenReports' station-scoped view model) and, for a whole-kitchen viewer with Order Investigation access, the
 * investigation evidence (OrderInvestigation). Nothing is recalculated: values are copied from the two services.
 *
 * Every row says what kind of evidence it is: a recorded fact, an inferred finding, an uncertain finding, outside
 * monitoring coverage, or unavailable evidence. Paper printing is always "Not observable"; a reprint request is a
 * request, never a confirmation that paper was printed.
 *
 * Personal information: staff appear as "staff #id" (never by name), Quinos activity descriptions and staff-written
 * notes and reasons of exceptions are left out, raw snapshot evidence is never included, and the bill's customer and
 * payment details are not read at all. A sheet the viewer may not see is not built (no hidden sheets).
 */
final class InvestigationWorkbook
{
    public const CLASSES = [
        'confirmed' => 'Recorded fact',
        'inferred' => 'Inferred finding',
        'uncertain' => 'Uncertain finding',
        'outside_coverage' => 'Outside monitoring coverage',
        'unavailable' => 'Unavailable evidence',
    ];

    public const STAGE_STATES = [
        'recorded' => 'Recorded fact',
        'not_recorded' => 'Not recorded',
        'not_applicable' => 'Not applicable',
        'not_observable' => 'Not observable',
    ];

    public const NOT_OBSERVABLE = 'Not observable';

    private const SERVICE = ['full' => 'Full service', 'direct' => 'Direct service', 'takeaway' => 'Takeaway'];

    /**
     * @param array $j the Order Journey view model (OrderJourney::build, already scoped)
     * @param array|null $inv OrderInvestigation::build(..., fullTimeline: true), or null when the viewer may not see it
     * @param array{performance: bool, exceptions: bool, recovery: bool, whole: bool, investigation: bool} $can
     * @param array<int, string> $stationNames
     * @return array{book: KitchenWorkbook, filename: string, sheets: list<string>, omitted: list<string>}
     */
    public function build(array $j, ?array $inv, array $can, StaffUser $staff, ?array $scope, array $stationNames): array
    {
        $bill = (int) $j['bill'];
        $omitted = [];
        if ($inv === null) {
            $omitted[] = $can['whole']
                ? 'Bill and Table History, Event Timeline and the investigation findings need Order Investigation access (kitchen.investigation.view).'
                : 'Bill and Table History, Event Timeline and the investigation findings cover the whole bill: they are not available to a station-restricted viewer.';
        }
        if (! $can['exceptions']) {
            $omitted[] = 'Exceptions and incidents of this bill are not included with your permissions or station scope.';
        }
        if (! $can['recovery']) {
            $omitted[] = 'Portal recovery attempts are not included with your permissions (kitchen.recovery.view).';
        }
        if (! $can['whole']) {
            $omitted[] = 'Sales lines without a kitchen record, Quinos reprint requests and other bill-level records name no station: they are shown to whole-kitchen viewers only.';
        }

        $book = new KitchenWorkbook('Order investigation · Bill ' . $bill, 'Bill ' . $bill);
        $sheets = [];
        $add = function (string $name, array $blocks, bool $landscape = true) use ($book, $bill, &$sheets) {
            $book->sheet($name, 'Bill ' . $bill . ' · ' . $name, $blocks, ['landscape' => $landscape]);
            $sheets[] = $name;
        };
        $add('Investigation Summary', $this->summary($j, $inv, $staff, $scope, $stationNames, $omitted), false);
        if ($inv !== null) {
            $add('Bill and Table History', $this->history($inv));
        }
        $add('Sales Items and Modifiers', $inv !== null ? $this->salesItems($inv) : $this->journeyItems($j));
        $add('Kitchen Records', $this->kitchenRecords($j));
        $add('Station Routing', $this->routing($j, $inv));
        if ($inv !== null) {
            $add('Event Timeline', $this->timeline($inv));
        }
        $add('Exceptions and Findings', $this->findings($j, $inv, $can));
        $add('Recovery and Reprint History', $this->recovery($j, $inv, $can));

        return ['book' => $book, 'filename' => 'kitchen-bill-' . $bill . '_investigation.xlsx', 'sheets' => $sheets, 'omitted' => $omitted];
    }

    // ── Sheets ──────────────────────────────────────────────────────────────────────────────

    private function summary(array $j, ?array $inv, StaffUser $staff, ?array $scope, array $names, array $omitted): array
    {
        $sends = $j['sends'];
        $historical = count(array_filter($sends, static fn ($s) => $s['observed_late']));
        $meta = [
            ['Bill', (string) $j['bill']],
            ['Invoice', $j['invoice'] === null ? 'Not recorded' : (string) $j['invoice']],
            ['Table', $j['table'] ?? 'Not recorded'],
            ['Business date', $j['business_date'] ?? 'Not recorded'],
            ['Opened', $j['opened_at'] ?? 'Not recorded'],
            ['Bill state', ($j['closed'] ? 'Closed' : 'Open') . ($j['void'] ? ' · voided' : '')],
            ['Kitchen sends', count($sends) . ($historical > 0 ? " ({$historical} historical import" . ($historical === 1 ? '' : 's') . ': collected after the fact, never used for timing or compliance)' : '')],
            ['Stations', $scope === null ? 'All stations (whole kitchen)' : 'Your stations: ' . implode(', ', array_map(static fn ($id) => $names[$id] ?? "Station #{$id}", $scope))],
            ['Monitoring coverage', $inv !== null ? $inv['coverage']['label'] . ($inv['span']['from'] ? ' (' . $inv['span']['from'] . ' – ' . $inv['span']['to'] . ')' : '')
                : 'Not assessed in this workbook (needs Order Investigation)'],
            ['Generated', Carbon::now(AnalyticsWindow::TIMEZONE)->format('d M Y H:i:s') . ' (Asia/Jakarta)'],
            ['Generated by', trim((string) $staff->name) !== '' ? trim((string) $staff->name) : 'Staff #' . $staff->id],
            ['Source', 'GFS Portal kitchen records (application database). Quinos is not queried by this workbook.'],
        ];
        if ($j['truncated']) {
            $meta[] = ['Note', 'The bill\'s sends span more than 31 days: kitchen records after the first 31 days are not included.'];
        }
        if ($inv !== null && $inv['lines_truncated']) {
            $meta[] = ['Note', 'The bill has ' . $inv['line_count'] . ' sales lines: only the first ones are included (the investigation limit).'];
        }
        $blocks = [['type' => 'meta', 'rows' => $meta]];

        $blocks[] = ['type' => 'heading', 'text' => 'Kitchen sends'];
        $rows = [];
        foreach ($sends as $s) {
            $rows[] = [(string) $s['id'], (string) $s['quinos_order'], $s['order_no'], $s['table'], $s['type'], $s['sent_at'], $s['first_seen_at'],
                $s['observed_late'] ? 'Historical import' : 'Observed live', self::outcome($s['outcome']), count($s['items'])];
        }
        $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Send', 'type' => 'id'], ['label' => 'Quinos kitchen order', 'type' => 'id'], ['label' => 'Order no.', 'type' => 'id'],
            ['label' => 'Table at send', 'type' => 'text'], ['label' => 'Order type', 'type' => 'text'], ['label' => 'Sent (Quinos)', 'type' => 'datetime'],
            ['label' => 'First seen by the portal', 'type' => 'datetime'], ['label' => 'Monitoring', 'type' => 'text'], ['label' => 'Order outcome', 'type' => 'text'],
            ['label' => 'Items', 'type' => 'int']], 'rows' => $rows, 'empty' => 'No kitchen send of this bill is visible to you.'];

        if ($inv !== null) {
            $counts = array_fill_keys(array_keys(self::CLASSES), 0);
            foreach ($inv['findings'] as $f) {
                $counts[$f['class']] = ($counts[$f['class']] ?? 0) + 1;
            }
            $blocks[] = ['type' => 'heading', 'text' => 'Findings by kind of evidence'];
            $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Kind of evidence', 'type' => 'text'], ['label' => 'Findings', 'type' => 'int']],
                'rows' => array_map(static fn ($k, $n) => [self::CLASSES[$k] ?? $k, $n], array_keys($counts), $counts)];
        }

        $blocks[] = ['type' => 'heading', 'text' => 'Kinds of evidence'];
        $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Kind', 'type' => 'text'], ['label' => 'Meaning', 'type' => 'text', 'wrap' => true]], 'rows' => [
            ['Recorded fact', 'A record exists: Quinos stored it and the portal collected it, or staff recorded it in the portal.'],
            ['Inferred finding', 'Derived from recorded facts by a stated rule (for example a match between a kitchen record and a sales line).'],
            ['Uncertain finding', 'The records allow more than one explanation; it is not proof.'],
            ['Outside monitoring coverage', 'The portal was not collecting at that time: an absence of records proves nothing.'],
            ['Unavailable evidence', 'No source holds the information.'],
            [self::NOT_OBSERVABLE, 'Physical paper printing: no source confirms it. A kitchen record or a reprint request is never proof that paper was printed.'],
        ]];
        if ($omitted !== []) {
            $blocks[] = ['type' => 'heading', 'text' => 'Not included with your permissions'];
            $blocks[] = ['type' => 'paragraphs', 'items' => $omitted];
        }

        return $blocks;
    }

    private function history(array $inv): array
    {
        $rows = [];
        foreach ($inv['identity'] as $b) {
            $e = $b['evidence'];
            $bill = $b['bill'];
            $rows[] = [(string) $b['sales_id'], $b['role'] === 'requested' ? 'Requested bill' : 'Related bill', $b['invoice'] === null ? null : (string) $b['invoice'],
                implode(' → ', $b['tables']), $bill?->source_opened_at, $bill?->closed_seen_at, $b['original'], $b['current'],
                self::cls($e['class']), $e['source'], $e['source_at'], $e['observed_at'], $e['note']];
        }
        $moves = [];
        foreach ($inv['movements'] as $m) {
            $e = $m['evidence'];
            $line = $m['line'];
            $activity = str_contains((string) $m['kind'], '(activity log)');
            $moves[] = [$m['kind'], $m['from'] === null ? null : (string) $m['from'], $m['to'] === null ? null : (string) $m['to'], $m['from_table'], $m['to_table'],
                $line === null ? null : (string) $line->quinos_sales_line_id, $line?->description, self::time($m['at']),
                $activity ? null : ($m['description'] ?? null), self::cls($e['class']), $e['source'], $e['note']];
        }

        return [
            ['type' => 'heading', 'text' => 'Bills'],
            ['type' => 'table', 'columns' => [['label' => 'Bill', 'type' => 'id'], ['label' => 'Role', 'type' => 'text'], ['label' => 'Invoice', 'type' => 'id'],
                ['label' => 'Tables observed', 'type' => 'text'], ['label' => 'Opened (Quinos)', 'type' => 'datetime'], ['label' => 'Observed closed', 'type' => 'datetime'],
                ['label' => 'Lines that left the bill', 'type' => 'text', 'wrap' => true], ['label' => 'Lines that arrived', 'type' => 'text', 'wrap' => true],
                ['label' => 'Evidence', 'type' => 'text'], ['label' => 'Source', 'type' => 'text'], ['label' => 'Source time', 'type' => 'datetime'],
                ['label' => 'Observed', 'type' => 'datetime'], ['label' => 'Note', 'type' => 'text', 'wrap' => true]], 'rows' => $rows, 'main' => true],
            ['type' => 'heading', 'text' => 'Movements and table changes'],
            ['type' => 'table', 'columns' => [['label' => 'Movement', 'type' => 'text'], ['label' => 'From bill', 'type' => 'id'], ['label' => 'To bill', 'type' => 'id'],
                ['label' => 'From table', 'type' => 'text'], ['label' => 'To table', 'type' => 'text'], ['label' => 'Sales line', 'type' => 'id'], ['label' => 'Item', 'type' => 'text'],
                ['label' => 'At', 'type' => 'datetime'], ['label' => 'Description', 'type' => 'text', 'wrap' => true], ['label' => 'Evidence', 'type' => 'text'],
                ['label' => 'Source', 'type' => 'text'], ['label' => 'Note', 'type' => 'text', 'wrap' => true]], 'rows' => $moves, 'empty' => 'No movement or table change recorded.'],
        ];
    }

    private function salesItems(array $inv): array
    {
        $rows = [];
        $row = function (array $r, ?int $parent) use (&$rows) {
            $s = $r['line'];
            $e = $r['evidence'];
            $rows[] = [(string) $s->quinos_sales_line_id, $parent === null ? null : (string) $parent, $r['type'], $s->description, (float) $s->quantity,
                (float) $s->void_quantity, (float) $r['effective'], match ($r['void']) { 'full' => 'Full void', 'partial' => 'Partial void', default => null },
                $s->void_reason, (string) $s->quinos_sales_id, $s->quinos_sales_id_first_seen === null ? null : (string) $s->quinos_sales_id_first_seen, $r['moved'],
                $s->terminal, $s->source_created_at, $s->first_seen_at, (bool) $s->observed_late, count($r['links']), self::cls($e['class']), $e['source'], $e['note']];
        };
        foreach ($inv['items'] as $r) {
            $row($r, null);
            foreach ($r['children'] as $c) {
                $row($c, (int) $r['line']->quinos_sales_line_id);
            }
        }

        return [
            ['type' => 'paragraphs', 'items' => ['Every sales line of the bill and of the bills its lines moved between. Modifiers and instructions follow their item (Parent line).']],
            ['type' => 'table', 'columns' => [['label' => 'Sales line', 'type' => 'id'], ['label' => 'Parent line', 'type' => 'id'], ['label' => 'Line type', 'type' => 'text'],
                ['label' => 'Description', 'type' => 'text', 'wrap' => true], ['label' => 'Quantity', 'type' => 'qty'], ['label' => 'Void quantity', 'type' => 'qty'],
                ['label' => 'Effective quantity', 'type' => 'qty'], ['label' => 'Void', 'type' => 'text'], ['label' => 'Void reason', 'type' => 'text', 'wrap' => true],
                ['label' => 'Bill now', 'type' => 'id'], ['label' => 'First seen on bill', 'type' => 'id'], ['label' => 'Moved', 'type' => 'bool'], ['label' => 'POS terminal', 'type' => 'text'],
                ['label' => 'Created (Quinos)', 'type' => 'datetime'], ['label' => 'First seen by the portal', 'type' => 'datetime'], ['label' => 'Observed late', 'type' => 'bool'],
                ['label' => 'Kitchen records linked', 'type' => 'int'], ['label' => 'Evidence', 'type' => 'text'], ['label' => 'Source', 'type' => 'text'],
                ['label' => 'Note', 'type' => 'text', 'wrap' => true]], 'rows' => $rows, 'main' => true, 'empty' => 'No sales line of this bill was observed.'],
        ];
    }

    /** Without Order Investigation access: the items as the kitchen records show them, and the unrecorded lines (whole kitchen). */
    private function journeyItems(array $j): array
    {
        $rows = [];
        foreach ($j['sends'] as $s) {
            foreach ($s['items'] as $i) {
                $rows[] = [(string) $s['id'], (string) $i['line_id'], $i['description'], $i['modifiers'], $i['sent'], $i['active'], $i['cancelled'],
                    $i['confidence'] === 'unlinked' ? 'No sales line linked' : 'Linked (' . $i['confidence'] . ' confidence)', $i['moved'] ? 'Yes' : 'No', $i['stages']['sale']['at'] ?? null];
            }
        }
        $blocks = [
            ['type' => 'paragraphs', 'items' => ['Items as the kitchen records show them (the sales lines themselves are in Order Investigation).']],
            ['type' => 'table', 'columns' => [['label' => 'Send', 'type' => 'id'], ['label' => 'Kitchen line', 'type' => 'id'], ['label' => 'Item', 'type' => 'text', 'wrap' => true],
                ['label' => 'Modifiers and instructions', 'type' => 'text', 'wrap' => true], ['label' => 'Sent', 'type' => 'qty'], ['label' => 'Active', 'type' => 'qty'],
                ['label' => 'Cancelled', 'type' => 'qty'], ['label' => 'Sales line', 'type' => 'text'], ['label' => 'Moved between bills', 'type' => 'text'],
                ['label' => 'Sale recorded', 'type' => 'datetime']], 'rows' => $rows, 'main' => true, 'empty' => 'No item of this bill is visible to you.'],
        ];
        if ($j['whole']) {
            $blocks[] = ['type' => 'heading', 'text' => 'Sales lines with no kitchen record'];
            $blocks[] = self::unrecordedTable($j);
        }

        return $blocks;
    }

    private function kitchenRecords(array $j): array
    {
        $rows = [];
        foreach ($j['sends'] as $s) {
            foreach ($s['items'] as $i) {
                $st = $i['stages'];
                $rows[] = [(string) $s['id'], $s['order_no'], (string) $i['line_id'], $i['description'], $i['modifiers'], $i['sent'], $i['active'], $i['cancelled'],
                    self::state($st['sale']), $st['sale']['at'] ?? null, $st['kitchen_record']['at'] ?? null, $st['kitchen_record']['note'] ?? null, self::NOT_OBSERVABLE,
                    $st['routing']['note'] ?? self::state($st['routing']), self::state($st['collected']), $st['collected']['at'] ?? null, self::state($st['served']), $st['served']['at'] ?? null,
                    $i['service_mode'] === null ? 'Not recorded' : (self::SERVICE[$i['service_mode']] ?? $i['service_mode']),
                    $i['visibility'] === 'full' ? 'All stations of the item' : 'Only your stations of the item', $s['observed_late'] ? 'Historical import' : 'Observed live'];
            }
        }

        return [
            ['type' => 'paragraphs', 'items' => ['One row per kitchen item. A kitchen record shows that Quinos wrote the line for the kitchen display; it never shows that paper was printed (Paper printed: Not observable).']],
            ['type' => 'table', 'columns' => [['label' => 'Send', 'type' => 'id'], ['label' => 'Order no.', 'type' => 'id'], ['label' => 'Kitchen line', 'type' => 'id'],
                ['label' => 'Item', 'type' => 'text', 'wrap' => true], ['label' => 'Modifiers and instructions', 'type' => 'text', 'wrap' => true], ['label' => 'Sent', 'type' => 'qty'],
                ['label' => 'Active', 'type' => 'qty'], ['label' => 'Cancelled', 'type' => 'qty'], ['label' => 'Sale recorded', 'type' => 'text'], ['label' => 'Sale at', 'type' => 'datetime'],
                ['label' => 'Kitchen record at', 'type' => 'datetime'], ['label' => 'Kitchen record', 'type' => 'text', 'wrap' => true], ['label' => 'Paper printed', 'type' => 'text'],
                ['label' => 'Observed routing', 'type' => 'text', 'wrap' => true], ['label' => 'Collected', 'type' => 'text'], ['label' => 'Collected at', 'type' => 'datetime'],
                ['label' => 'Served', 'type' => 'text'], ['label' => 'Served at', 'type' => 'datetime'], ['label' => 'Service workflow', 'type' => 'text'],
                ['label' => 'Stations shown', 'type' => 'text'], ['label' => 'Monitoring', 'type' => 'text']], 'rows' => $rows, 'main' => true,
                'empty' => 'No kitchen record of this bill is visible to you.'],
        ];
    }

    private function routing(array $j, ?array $inv): array
    {
        $rows = [];
        foreach ($j['sends'] as $s) {
            foreach ($s['items'] as $i) {
                foreach ($i['stations'] as $st) {
                    $rows[] = [(string) $s['id'], (string) $i['line_id'], $i['description'], $st['station'], $st['assignment'], (bool) $st['counted'], $st['role'], $st['mode'],
                        str_replace('_', ' ', (string) $st['status']), self::state($st['screen']), $st['screen']['at'] ?? null,
                        self::state($st['acknowledged']), $st['acknowledged']['at'] ?? null, self::state($st['started']), $st['started']['at'] ?? null,
                        self::state($st['ready']), $st['ready']['at'] ?? null, $st['cancel_notice'] ? 'Yes' : null, $st['timing_note']];
                }
            }
        }
        $blocks = [
            ['type' => 'heading', 'text' => 'Station responsibilities'],
            ['type' => 'paragraphs', 'items' => ['One row per item and station. A screen observation is not a staff action; an Observation Only station records no staff action at all.']],
            ['type' => 'table', 'columns' => [['label' => 'Send', 'type' => 'id'], ['label' => 'Kitchen line', 'type' => 'id'], ['label' => 'Item', 'type' => 'text', 'wrap' => true],
                ['label' => 'Station', 'type' => 'text'], ['label' => 'Assignment', 'type' => 'text'], ['label' => 'Counted', 'type' => 'bool'], ['label' => 'Role', 'type' => 'text'],
                ['label' => 'Operating mode (at the time)', 'type' => 'text'], ['label' => 'Status', 'type' => 'text'], ['label' => 'Screen observation', 'type' => 'text'],
                ['label' => 'Screen at', 'type' => 'datetime'], ['label' => 'Staff acknowledgement', 'type' => 'text'], ['label' => 'Acknowledged at', 'type' => 'datetime'],
                ['label' => 'Preparation started', 'type' => 'text'], ['label' => 'Started at', 'type' => 'datetime'], ['label' => 'Ready', 'type' => 'text'],
                ['label' => 'Ready at', 'type' => 'datetime'], ['label' => 'Cancellation notice', 'type' => 'text'], ['label' => 'Timing note', 'type' => 'text', 'wrap' => true]],
                'rows' => $rows, 'main' => true, 'empty' => 'No station work of this bill is visible to you.'],
        ];
        if ($inv !== null) {
            $exp = [];
            foreach ($inv['routing'] as $r) {
                $s = $r['line'];
                $e = $r['expected_evidence'];
                $exp[] = [(string) $s->quinos_sales_line_id, $s->description, $r['expected_kds'], $r['expected_paper'], str_replace('_', ' ', (string) $r['send_basis']), self::cls($e['class']),
                    self::cls($r['paper_evidence']['class']), implode(', ', array_unique(array_map(static fn ($x) => $x['name'] . ' (' . $x['role'] . ')', $r['stations']))) ?: null,
                    count($r['observed']), $r['current']['kds'] ?? null,
                    implode("\n", array_map(static fn ($d) => '[' . self::cls($d['class']) . '] ' . $d['text'], $r['discrepancies'])) ?: null, self::NOT_OBSERVABLE];
            }
            $blocks[] = ['type' => 'heading', 'text' => 'Expected routing at send time'];
            $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Sales line', 'type' => 'id'], ['label' => 'Item', 'type' => 'text', 'wrap' => true],
                ['label' => 'Expected Kitchen Display', 'type' => 'text'], ['label' => 'Expected paper route', 'type' => 'text'], ['label' => 'Routing basis', 'type' => 'text'],
                ['label' => 'Expected routing evidence', 'type' => 'text'], ['label' => 'Paper route evidence', 'type' => 'text'], ['label' => 'Portal stations', 'type' => 'text', 'wrap' => true],
                ['label' => 'Kitchen records observed', 'type' => 'int'], ['label' => 'Kitchen Display now', 'type' => 'text'], ['label' => 'Discrepancies', 'type' => 'text', 'wrap' => true],
                ['label' => 'Paper printed', 'type' => 'text']], 'rows' => $exp, 'empty' => 'No item line to route.'];
        }

        return $blocks;
    }

    private function timeline(array $inv): array
    {
        $rows = [];
        foreach ($inv['timeline_all'] ?? [] as $e) {
            $ev = $e['evidence'];
            $rows[] = [$e['est'], $e['at'], match (true) {
                $e['time_kind'] === 'observed' => 'Portal clock / observation time',
                $e['corrected'] => 'Terminal clock, corrected for its known offset',
                default => 'Quinos time',
            }, $e['order_uncertain'], ucfirst($e['kind']), $e['plain'], self::cls($ev['class']), $ev['source'], $ev['source_at'], $ev['observed_at'],
                $e['private_note'] ? null : $ev['note']];
        }

        return [
            ['type' => 'paragraphs', 'items' => ['Every recorded event in time order. Staff are shown as staff #id; Quinos activity descriptions and staff-written notes are not included.',
                'Order uncertain: two events from different POS terminals within the clock tolerance; their order cannot be told.']],
            ['type' => 'table', 'columns' => [['label' => 'Time (best estimate)', 'type' => 'datetime'], ['label' => 'Time recorded', 'type' => 'datetime'], ['label' => 'Clock', 'type' => 'text'],
                ['label' => 'Order uncertain', 'type' => 'bool'], ['label' => 'Kind', 'type' => 'text'], ['label' => 'Event', 'type' => 'text', 'wrap' => true],
                ['label' => 'Evidence', 'type' => 'text'], ['label' => 'Source', 'type' => 'text'], ['label' => 'Source time', 'type' => 'datetime'], ['label' => 'Observed', 'type' => 'datetime'],
                ['label' => 'Note', 'type' => 'text', 'wrap' => true]], 'rows' => $rows, 'main' => true, 'empty' => 'No event recorded.'],
        ];
    }

    private function findings(array $j, ?array $inv, array $can): array
    {
        $blocks = [];
        if ($inv !== null) {
            $rows = array_map(static fn ($f) => [self::cls($f['class']), $f['summary'], $f['source'], $f['source_at'], $f['observed_at'], $f['rule']], $inv['findings']);
            $blocks[] = ['type' => 'heading', 'text' => 'Findings'];
            $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Evidence', 'type' => 'text'], ['label' => 'Finding', 'type' => 'text', 'wrap' => true], ['label' => 'Source', 'type' => 'text'],
                ['label' => 'Source time', 'type' => 'datetime'], ['label' => 'Observed', 'type' => 'datetime'], ['label' => 'Rule', 'type' => 'id']], 'rows' => $rows, 'main' => true,
                'empty' => 'No finding.'];
        }
        if ($can['exceptions']) {
            $rows = array_map(static fn ($e) => [$e['reference'], $e['title'], ucfirst((string) $e['kind']), $e['severity'], $e['status'], $e['origin'], $e['first_observed_at']], $j['exceptions']);
            $blocks[] = ['type' => 'heading', 'text' => 'Exceptions and incidents'];
            $blocks[] = ['type' => 'paragraphs', 'items' => ['Case notes and staff-written reasons are not included.']];
            $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Reference', 'type' => 'id'], ['label' => 'Exception', 'type' => 'text', 'wrap' => true], ['label' => 'Kind', 'type' => 'text'],
                ['label' => 'Severity', 'type' => 'text'], ['label' => 'Status', 'type' => 'text'], ['label' => 'Origin', 'type' => 'text'], ['label' => 'First observed', 'type' => 'datetime']],
                'rows' => $rows, 'main' => $inv === null, 'empty' => 'No exception or incident recorded for this bill.'];
        }
        if ($j['whole']) {
            $blocks[] = ['type' => 'heading', 'text' => 'Sales lines with no kitchen record'];
            $blocks[] = self::unrecordedTable($j);
        }
        if ($blocks === []) {
            $blocks[] = ['type' => 'paragraphs', 'items' => ['No findings or exceptions are available with your permissions and station scope.']];
        }

        return $blocks;
    }

    private function recovery(array $j, ?array $inv, array $can): array
    {
        $blocks = [];
        if ($j['whole']) {
            $rows = [];
            if ($inv !== null) {
                foreach ($inv['prints'] as $p) {
                    $a = $p['event'];
                    $rows[] = [$p['label'], $a->source_at, $a->terminal, (bool) $a->observed_late ? 'Historical import' : 'Observed live', self::NOT_OBSERVABLE, $p['evidence']['source']];
                }
            } else {
                foreach ($j['quinos_reprints'] as $r) {
                    $rows[] = [$r['what'] . ' requested', $r['at'], $r['terminal'], $r['observed_late'] ? 'Historical import' : 'Observed live', self::NOT_OBSERVABLE, 'tbl_activity_logs'];
                }
            }
            $blocks[] = ['type' => 'heading', 'text' => 'Print and reprint requests in Quinos'];
            $blocks[] = ['type' => 'paragraphs', 'items' => ['A request recorded in the Quinos activity log. It is not a confirmation that paper was printed: the physical result is not observable.']];
            $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Request', 'type' => 'text'], ['label' => 'Requested at', 'type' => 'datetime'], ['label' => 'POS terminal', 'type' => 'text'],
                ['label' => 'Monitoring', 'type' => 'text'], ['label' => 'Paper printed', 'type' => 'text'], ['label' => 'Source', 'type' => 'text']], 'rows' => $rows, 'main' => true,
                'empty' => 'No print or reprint request recorded.'];
        }
        if ($can['recovery']) {
            $rows = array_map(static fn ($r) => [$r['reference'], (string) $r['order'], $r['station'], ucfirst($r['status']), ucfirst($r['reason']), $r['requested_at'], $r['handed_off_at'],
                $r['receipt_reported_at']], $j['recovery']);
            $blocks[] = ['type' => 'heading', 'text' => 'Portal recovery attempts'];
            $blocks[] = ['type' => 'paragraphs', 'items' => ['Recovery is a portal workflow, separate from acknowledgement, preparation and printing. Receipt reported: staff reported the station received it.']];
            $blocks[] = ['type' => 'table', 'columns' => [['label' => 'Reference', 'type' => 'id'], ['label' => 'Send', 'type' => 'id'], ['label' => 'Station', 'type' => 'text'],
                ['label' => 'Status', 'type' => 'text'], ['label' => 'Reason', 'type' => 'text'], ['label' => 'Requested', 'type' => 'datetime'], ['label' => 'Handed off', 'type' => 'datetime'],
                ['label' => 'Receipt reported', 'type' => 'datetime']], 'rows' => $rows, 'main' => ! $j['whole'], 'empty' => 'No recovery attempt recorded.'];
        }
        if ($blocks === []) {
            $blocks[] = ['type' => 'paragraphs', 'items' => ['No recovery or reprint records are available with your permissions and station scope.']];
        }

        return $blocks;
    }

    // ── Values ──────────────────────────────────────────────────────────────────────────────

    private static function unrecordedTable(array $j): array
    {
        $rows = array_map(static fn ($u) => [$u['description'], $u['quantity'], $u['void_quantity'], $u['sold_at'], $u['terminal'], $u['expected'], $u['state']['text'],
            implode(', ', array_column($u['findings'], 'reference')) ?: null], $j['unrecorded']);

        return ['type' => 'table', 'columns' => [['label' => 'Sales line', 'type' => 'text', 'wrap' => true], ['label' => 'Quantity', 'type' => 'qty'], ['label' => 'Void quantity', 'type' => 'qty'],
            ['label' => 'Sold at', 'type' => 'datetime'], ['label' => 'POS terminal', 'type' => 'text'], ['label' => 'Expected routing at sale', 'type' => 'text', 'wrap' => true],
            ['label' => 'Assessment', 'type' => 'text'], ['label' => 'Exceptions', 'type' => 'id']], 'rows' => $rows, 'empty' => 'Every sales line has a kitchen record or was not expected in the kitchen.'];
    }

    public static function cls(?string $class): string
    {
        return self::CLASSES[(string) $class] ?? ($class === null ? 'Unavailable evidence' : str_replace('_', ' ', $class));
    }

    private static function state(array $stage): string
    {
        return self::STAGE_STATES[$stage['state']] ?? str_replace('_', ' ', (string) $stage['state']);
    }

    private static function outcome(?string $o): string
    {
        return $o === null ? 'Outside the analysed days' : ucfirst(str_replace('_', ' ', $o));
    }

    private static function time(mixed $t): ?string
    {
        return $t instanceof \DateTimeInterface ? $t->format('Y-m-d H:i:s') : ($t === null ? null : (string) $t);
    }
}
