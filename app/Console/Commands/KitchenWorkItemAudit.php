<?php

namespace App\Console\Commands;

use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Monitor\WorkItemIntegrity;
use Illuminate\Console\Command;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Phase 6C.2F, Part 1: a read-only audit of the stored work items (phase6c2f-implementation.md).
 *
 *  - kitchen lines with a quantity, at or below the builder's cursor, that have no work item (a row skipped in the past);
 *  - stored rows that break the rules new rows must meet (WorkItemIntegrity), such as an empty value a database defaulted;
 *  - duplicate (line, station) pairs, work items whose kitchen line or station is gone;
 *  - lines above the cursor still waiting for the builder.
 *
 * Reads the application database only, in a read-only transaction on MariaDB; refuses any statement other than SELECT.
 * It repairs nothing: what to do with a finding is a supervisor's decision. Exit code 1 when anything is found.
 */
class KitchenWorkItemAudit extends Command
{
    protected $signature = 'kitchen:work-item-audit {--json : Print the result as JSON} {--limit=200 : Rows listed per section}';

    protected $description = 'Read-only audit of kitchen work items: lines without work, malformed rows, duplicates and orphans';

    public function handle(): int
    {
        $db = DB::connection((string) config('kitchen.app_connection'));
        if (! WorkItemBuilder::tablesReady()) {
            $this->error('The kitchen work-item tables do not exist.');

            return self::FAILURE;
        }
        DB::listen(function (QueryExecuted $q) {
            if (! preg_match('/^\s*(select|pragma|set\s+(session\s+)?transaction\s+read\s+only|start\s+transaction\s+read\s+only)\b/i', $q->sql)) {
                throw new RuntimeException('Refused: the work-item audit is read only.');
            }
        });
        if ($db->getDriverName() === 'mysql') {
            $db->statement('SET TRANSACTION READ ONLY');
        }
        $db->beginTransaction();
        try {
            $report = $this->audit($db, max(1, (int) $this->option('limit')));
        } finally {
            $db->rollBack();
        }
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($report['summary'] as $k => $v) {
                $this->line(sprintf('%-28s %s', $k, is_array($v) ? json_encode($v) : $v));
            }
        }

        return $report['clean'] ? self::SUCCESS : 1;
    }

    /** @return array<string, mixed> */
    private function audit(\Illuminate\Database\ConnectionInterface $db, int $limit): array
    {
        $cursor = (int) $db->table('kitchen_work_items')->max('source_line_id');
        $eligible = fn ($q) => $q->where(fn ($w) => $w->where('l.quantity_sent', '>', 0)->orWhereNull('l.quantity_sent'));
        $gapsQ = $db->table('kitchen_source_lines as l')->where('l.id', '<=', $cursor)->tap($eligible)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('kitchen_work_items as w')->whereColumn('w.source_line_id', 'l.id'));
        $gapCount = (clone $gapsQ)->count();
        $gaps = $gapsQ->orderBy('l.id')->limit($limit)->get(['l.id', 'l.quinos_kitchen_order_line_id', 'l.description', 'l.printer_name_raw', 'l.source_created_at', 'l.first_seen_at'])
            ->map(fn ($r) => ['source_line_id' => (int) $r->id, 'quinos_kitchen_order_line_id' => (int) $r->quinos_kitchen_order_line_id, 'description' => $r->description,
                'printers' => $r->printer_name_raw, 'sent_at' => $r->source_created_at, 'first_seen_at' => $r->first_seen_at])->all();
        $pending = $db->table('kitchen_source_lines as l')->where('l.id', '>', $cursor)->tap($eligible)->count();

        $dups = $db->table('kitchen_work_items')->selectRaw('source_line_id, station_key, count(*) n')->groupBy('source_line_id', 'station_key')->havingRaw('count(*) > 1')->get();
        $orphans = $db->table('kitchen_work_items as w')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('kitchen_source_lines as l')->whereColumn('l.id', 'w.source_line_id'))->count();
        $noStation = $db->table('kitchen_work_items as w')->where('w.station_key', '>', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('kitchen_stations as s')->whereColumn('s.id', 'w.station_key'))->count();

        $columns = array_flip(['source_line_id', 'source_order_id', 'station_key', 'station_id', 'printer_ids', 'assignment', 'eligible_at', 'timing_basis',
            'prep_delay_seconds', 'status', 'version', 'created_at', 'updated_at', 'ack_completes', 'routing_rule_id', 'routing_status', 'routing_class',
            'routing_note', 'workflow_mode', 'workflow_mode_basis', 'coord_role', 'release_mode', 'coordination_basis', 'service_mode', 'service_basis']);
        $ints = ['source_line_id', 'source_order_id', 'station_key', 'station_id', 'prep_delay_seconds', 'version', 'routing_rule_id'];
        $malformed = [];
        $malformedCount = 0;
        $rows = 0;
        $by = ['assignment' => [], 'status' => [], 'workflow_mode' => [], 'coord_role' => []];
        $db->table('kitchen_work_items')->orderBy('id')->chunk(1000, function ($chunk) use (&$malformed, &$malformedCount, &$rows, &$by, $columns, $ints, $limit) {
            foreach ($chunk as $w) {
                $rows++;
                $r = array_intersect_key((array) $w, $columns);
                foreach ($ints as $c) {
                    if (array_key_exists($c, $r) && $r[$c] !== null && is_numeric($r[$c])) {
                        $r[$c] = (int) $r[$c];
                    }
                }
                foreach (['created_at', 'updated_at', 'eligible_at'] as $c) {
                    if (isset($r[$c]) && is_string($r[$c])) {
                        $r[$c] = substr($r[$c], 0, 19);
                    }
                }
                $decoded = $r['printer_ids'] === null ? null : json_decode((string) $r['printer_ids'], true);
                $r['printer_ids'] = $r['printer_ids'] === null ? null : (is_array($decoded) ? array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, $decoded) : ['invalid json']);
                $problems = WorkItemIntegrity::problems($r);
                if ($problems !== []) {
                    $malformedCount++;
                    if (count($malformed) < $limit) {
                        $malformed[] = ['work_item_id' => (int) $w->id, 'source_line_id' => (int) $w->source_line_id, 'station_key' => (int) $w->station_key, 'problems' => $problems];
                    }
                }
                foreach (array_keys($by) as $k) {
                    $v = (string) ($w->{$k} ?? 'null');
                    $by[$k][$v] = ($by[$k][$v] ?? 0) + 1;
                }
            }
        });
        $summary = ['work_items' => $rows, 'kitchen_lines' => $db->table('kitchen_source_lines')->count(), 'builder_cursor' => $cursor,
            'lines_without_work' => $gapCount, 'lines_waiting_for_builder' => $pending, 'malformed_rows' => $malformedCount, 'duplicates' => $dups->count(),
            'orphans' => $orphans, 'missing_station' => $noStation] + array_map(fn ($a) => (ksort($a) ? $a : $a), $by);

        return ['clean' => $gapCount === 0 && $malformedCount === 0 && $dups->isEmpty() && $orphans === 0 && $noStation === 0,
            'summary' => $summary, 'lines_without_work' => $gaps, 'malformed' => $malformed,
            'duplicates' => $dups->map(fn ($d) => ['source_line_id' => (int) $d->source_line_id, 'station_key' => (int) $d->station_key, 'rows' => (int) $d->n])->all(),
            'repairs_made' => false, 'note' => 'Read only. Nothing was repaired; a supervisor decides what to do with each finding.'];
    }
}
