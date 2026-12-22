<?php

namespace App\Services\Kitchen\Health;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Snapshot storage growth (Phase 1A). Measures the kitchen_* tables in the application
 * database and projects them to the proposed retention target. It never deletes anything.
 * On MySQL/MariaDB row counts and sizes come from information_schema (estimates, cheap);
 * elsewhere rows are counted and sizes are not available.
 */
final class KitchenStorage
{
    /** table => column holding when the row was written (the oldest row's value dates the table) */
    public const TABLES = [
        'kitchen_sales_line_snapshots' => 'first_seen_at', 'kitchen_sales_line_history' => 'observed_at',
        'kitchen_bill_snapshots' => 'first_seen_at', 'kitchen_bill_history' => 'observed_at', 'kitchen_bill_relations' => 'observed_at',
        'kitchen_source_orders' => 'first_seen_at', 'kitchen_source_lines' => 'first_seen_at', 'kitchen_activity_events' => 'observed_at',
        'kitchen_line_links' => 'created_at', 'kitchen_match_groups' => 'created_at',
        'kitchen_printer_snapshots' => 'observed_from', 'kitchen_item_routing_snapshots' => 'observed_from', 'kitchen_terminal_snapshots' => 'observed_from',
        'kitchen_collector_runs' => 'started_at', 'kitchen_coverage_periods' => 'covered_from', 'kitchen_terminal_clocks' => 'measured_at',
        'kitchen_exceptions' => 'first_observed_at', 'kitchen_exception_subjects' => 'created_at', 'kitchen_exception_observations' => 'observed_at',
        'kitchen_exception_findings' => 'created_at', 'kitchen_exception_notes' => 'created_at', 'kitchen_exception_events' => 'created_at',
        'kitchen_incident_suggestions' => 'created_at', 'kitchen_no_preparation_rules' => 'created_at',
        // Phase 3: Live Kitchen Monitor
        'kitchen_work_items' => 'created_at', 'kitchen_work_item_events' => 'created_at', 'kitchen_setting_changes' => 'created_at',
        // Phases 2, 4 and 5 (added in Phase 5A): station history, category snapshots and the Recovery Centre
        'kitchen_station_events' => 'created_at', 'kitchen_category_snapshots' => 'observed_from',
        'kitchen_recovery_cases' => 'created_at', 'kitchen_recovery_attempts' => 'created_at',
        'kitchen_recovery_attempt_lines' => 'created_at', 'kitchen_recovery_events' => 'created_at',
    ];

    /**
     * Provisional retention (400 days). Nothing is pruned: when pruning is designed, these stay regardless of age.
     * @var list<string>
     */
    public const ALWAYS_KEPT = [
        'Evidence linked to an unresolved exception or an open incident suggestion',
        'Configuration history (printer, item routing and terminal snapshots, station mappings and events, setting changes)',
        'Supervisor decisions, notes and acknowledgement records',
    ];

    /**
     * Growth is extrapolated only after this many days of collection. Before that, the rows are dominated by
     * one-time loads (the first configuration snapshot, a development backfill) and a per-day rate would mislead.
     */
    public const MIN_PROJECTION_DAYS = 7;

    /** Below this many rows the size is mostly page allocation (16 KB pages), not row width: no bytes/row. */
    public const MIN_ROWS_FOR_BYTES_PER_ROW = 1000;

    /** @return array{tables: list<array<string, mixed>>, totals: array<string, mixed>, retention_days: int, estimated: bool, pruning: string, always_kept: list<string>, projection_ready: bool, projection_note: string} */
    public function measure(): array
    {
        $db = DB::connection((string) config('kitchen.app_connection'));
        $retention = (int) config('kitchen.retention.proposed_days', 400);
        $mysql = in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
        $info = $mysql ? collect($db->select('SELECT TABLE_NAME AS t, TABLE_ROWS AS r, DATA_LENGTH + INDEX_LENGTH AS b FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?', ['kitchen\_%']))->keyBy('t') : collect();
        $schema = $db->getSchemaBuilder();
        $now = Carbon::now();
        $rows = [];
        $totals = ['rows' => 0, 'bytes' => $mysql ? 0 : null, 'projected_bytes' => $mysql ? 0 : null, 'projected_rows' => 0];
        $span = 0.0;

        foreach (self::TABLES as $table => $column) {
            if (! $schema->hasTable($table)) {
                continue;
            }
            $count = $mysql ? (int) ($info[$table]->r ?? 0) : (int) $db->table($table)->count();
            $bytes = $mysql ? (int) ($info[$table]->b ?? 0) : null;
            $oldest = $db->table($table)->orderBy('id')->value($column);
            $days = $oldest ? max(1.0, $now->diffInSeconds(Carbon::parse($oldest), true) / 86400) : null;
            $perDay = ($days !== null && $days >= self::MIN_PROJECTION_DAYS) ? $count / $days : null;
            $projectedRows = $perDay === null ? null : (int) round($perDay * $retention);
            $projectedBytes = ($perDay === null || $bytes === null || $count === 0) ? null : (int) round($bytes / $count * $projectedRows);
            $span = max($span, $oldest ? $now->diffInSeconds(Carbon::parse($oldest), true) / 86400 : 0.0);   // unclamped
            $rows[] = ['table' => $table, 'rows' => $count, 'bytes' => $bytes, 'oldest' => $oldest ? Carbon::parse($oldest)->format('Y-m-d H:i') : null,
                'bytes_per_row' => ($bytes !== null && $count >= self::MIN_ROWS_FOR_BYTES_PER_ROW) ? (int) round($bytes / $count) : null,
                'days' => $days === null ? null : round($days, 1), 'rows_per_day' => $perDay === null ? null : round($perDay, 1),
                'projected_rows' => $projectedRows, 'projected_bytes' => $projectedBytes];
            $totals['rows'] += $count;
            $totals['projected_rows'] += (int) $projectedRows;
            if ($mysql) {
                $totals['bytes'] += (int) $bytes;
                $totals['projected_bytes'] += (int) $projectedBytes;
            }
        }
        usort($rows, fn ($a, $b) => [$b['bytes'] ?? 0, $b['rows']] <=> [$a['bytes'] ?? 0, $a['rows']]);

        $ready = $span >= self::MIN_PROJECTION_DAYS;
        if (! $ready) {
            $totals['projected_rows'] = null;
            $totals['projected_bytes'] = null;
        }

        return ['tables' => $rows, 'totals' => $totals, 'retention_days' => $retention, 'estimated' => $mysql,
            'projection_ready' => $ready,
            'projection_note' => $ready ? 'Projected from the observed rows per day.'
                : sprintf('No projection yet: %.1f day(s) of collection, %d needed. Early rows are mostly one-time loads.', $span, self::MIN_PROJECTION_DAYS),
            'pruning' => 'Not implemented. Nothing is deleted; collector runs alone are pruned after 30 days.',
            'always_kept' => self::ALWAYS_KEPT];
    }

    public static function bytes(?int $b): string
    {
        if ($b === null) {
            return '—';
        }
        foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit) {
            if ($b < 1024 ** ($i + 1) || $unit === 'GB') {
                return round($b / 1024 ** $i, $i === 0 ? 0 : 1) . ' ' . $unit;
            }
        }

        return $b . ' B';
    }
}
