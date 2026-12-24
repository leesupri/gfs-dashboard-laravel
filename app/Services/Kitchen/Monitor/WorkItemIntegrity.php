<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\WorkItem;

/**
 * Phase 6C.2F: the shape a new work item must have before it is inserted (kitchen_work_items, migrations 2026_12_25 to
 * 2027_01_01). The same rules apply on MariaDB and SQLite, so a database never decides alone whether a value is
 * truncated, defaulted or skipped: an invalid row fails the builder's transaction (WorkItemIntegrityException).
 *
 * Also used read-only by the work-item audit (kitchen:work-item-audit) to report rows that do not meet these rules.
 */
final class WorkItemIntegrity
{
    public const ASSIGNMENTS = ['mapped', 'unassigned', 'ignored'];

    public const TIMING = ['observed', 'scheduled', 'outside_coverage', 'unavailable'];

    /** Optional strings: column => maximum length (characters). */
    private const STRINGS = [
        'routing_status' => 30, 'routing_class' => 20, 'routing_note' => 255,
        'workflow_mode' => 16, 'workflow_mode_basis' => 24,
        'coord_role' => 12, 'release_mode' => 12, 'coordination_basis' => 24,
        'service_mode' => 12, 'service_basis' => 24,
    ];

    private const COLUMNS = ['source_line_id', 'source_order_id', 'station_key', 'station_id', 'printer_ids', 'assignment', 'eligible_at', 'timing_basis',
        'prep_delay_seconds', 'status', 'version', 'created_at', 'updated_at', 'ack_completes', 'routing_rule_id', ...self::STRING_KEYS];

    private const STRING_KEYS = ['routing_status', 'routing_class', 'routing_note', 'workflow_mode', 'workflow_mode_basis', 'coord_role', 'release_mode',
        'coordination_basis', 'service_mode', 'service_basis'];

    /**
     * The row to insert (printer ids JSON-encoded), or an exception naming the first problem.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    public static function row(array $r): array
    {
        $problems = self::problems($r);
        if ($problems !== []) {
            throw new WorkItemIntegrityException(sprintf('Invalid work item for kitchen line %s at station key %s: %s.',
                var_export($r['source_line_id'] ?? null, true), var_export($r['station_key'] ?? null, true), implode('; ', $problems)));
        }
        $r['printer_ids'] = $r['printer_ids'] === null ? null : json_encode(array_map('intval', array_values($r['printer_ids'])));

        return $r;
    }

    /**
     * Every rule a planned row breaks (empty: valid).
     *
     * @param array<string, mixed> $r
     * @return list<string>
     */
    public static function problems(array $r): array
    {
        $p = [];
        foreach (array_diff(array_keys($r), self::COLUMNS) as $unknown) {
            $p[] = "unknown column {$unknown}";
        }
        foreach (['source_line_id', 'station_key', 'assignment', 'timing_basis', 'status', 'version', 'created_at', 'updated_at'] as $required) {
            if (! array_key_exists($required, $r) || $r[$required] === null || $r[$required] === '') {
                $p[] = "{$required} is missing";
            }
        }
        if ($p !== []) {
            return $p;
        }
        if (! is_int($r['source_line_id']) || $r['source_line_id'] < 1) {
            $p[] = 'source_line_id is not a positive integer';
        }
        if (! is_int($r['station_key']) || $r['station_key'] < 0) {
            $p[] = 'station_key is not a non-negative integer';
        }
        if (! in_array($r['assignment'], self::ASSIGNMENTS, true)) {
            $p[] = 'assignment "' . $r['assignment'] . '" is not one of ' . implode(', ', self::ASSIGNMENTS);
        }
        if (! in_array($r['timing_basis'], self::TIMING, true)) {
            $p[] = 'timing_basis "' . $r['timing_basis'] . '" is not one of ' . implode(', ', self::TIMING);
        }
        if (! in_array($r['status'], WorkItem::STATUSES, true)) {
            $p[] = 'status "' . $r['status'] . '" is not a work-item status';
        }
        if (! is_int($r['version']) || $r['version'] < 1) {
            $p[] = 'version is not a positive integer';
        }
        $sid = $r['station_id'] ?? null;
        if ($r['assignment'] === 'mapped' && (! is_int($r['station_key']) || $r['station_key'] < 1 || $sid !== $r['station_key'])) {
            $p[] = 'a mapped item needs a station (station_id equal to station_key)';
        }
        if ($r['assignment'] !== 'mapped' && ($r['station_key'] !== WorkItem::UNASSIGNED || $sid !== null)) {
            $p[] = 'an unassigned or ignored item has no station (station_key 0, station_id null)';
        }
        foreach (self::STRINGS as $col => $max) {
            $v = $r[$col] ?? null;
            if ($v !== null && (! is_string($v) || mb_strlen($v) > $max)) {
                $p[] = "{$col} is longer than {$max} characters or not text";
            }
        }
        if (($r['workflow_mode'] ?? null) !== null && ! in_array($r['workflow_mode'], WorkItem::MODES, true)) {
            $p[] = 'workflow_mode "' . $r['workflow_mode'] . '" is not a workflow mode';
        }
        if (($r['coord_role'] ?? null) !== null && ! in_array($r['coord_role'], [WorkItem::ROLE_REQUIREMENT, WorkItem::ROLE_OBSERVER], true)) {
            $p[] = 'coord_role "' . $r['coord_role'] . '" is not a coordination role';
        }
        $printers = $r['printer_ids'] ?? null;
        if ($printers !== null && (! is_array($printers) || array_filter($printers, static fn ($v) => ! is_int($v) || $v < 1) !== [])) {
            $p[] = 'printer_ids is not a list of printer ids';
        }
        foreach (['prep_delay_seconds', 'routing_rule_id', 'source_order_id'] as $col) {
            $v = $r[$col] ?? null;
            if ($v !== null && (! is_int($v) || $v < 0)) {
                $p[] = "{$col} is not a non-negative integer";
            }
        }
        foreach (['eligible_at', 'created_at', 'updated_at'] as $col) {
            $v = $r[$col] ?? null;
            if ($v !== null && (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v))) {
                $p[] = "{$col} is not a date and time";
            }
        }

        return $p;
    }
}
