<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic kitchen records for the analytics reconciliation tests (analytics-reconciliation.md). Rows are written
 * straight into the local kitchen tables of an in-memory application database, exactly as the collector, the stations
 * and the service pages would have left them, so the expected figures can be worked out by hand from the fixture
 * alone, independently of the analytics code. No Quinos table exists in these tests.
 */
trait KitchenAnalyticsFixture
{
    use IsolatedReportDatabases;

    private int $seq = 1000;

    /** @var array<string, int> station code => id */
    protected array $stations = [];

    protected function setUpAnalytics(): void
    {
        $this->isolateDatabases();
        config(['kitchen.app_connection' => 'mysql']);
        Artisan::call('migrate', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]);
        \App\Services\Kitchen\Support\KitchenSchema::flush();
        foreach (['HOT', 'BAR', 'PASTRY'] as $i => $code) {
            $this->stations[$code] = (int) DB::table('kitchen_stations')->insertGetId(['code' => $code, 'name' => ucfirst(strtolower($code)), 'kind' => 'preparation',
                'status' => 'active', 'sort_order' => $i, 'created_by' => 1, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        }
    }

    private function next(): int
    {
        return ++$this->seq;
    }

    private function plus(string $at, int $seconds): string
    {
        return date('Y-m-d H:i:s', strtotime($at) + $seconds);
    }

    /** $o: table, void, closed, business (Quinos business date Y-m-d, default none recorded), business_seen (when recorded). */
    protected function bill(int $bill, string $openedAt, array $o = []): void
    {
        DB::table('kitchen_bill_snapshots')->insert(['quinos_sales_id' => $bill, 'table_name' => $o['table'] ?? 'T1', 'source_opened_at' => $openedAt,
            'void_check' => $o['void'] ?? false, 'closed' => $o['closed'] ?? false, 'first_seen_at' => $this->plus($openedAt, 5), 'last_seen_at' => $this->plus($openedAt, 5),
            'source_business_date' => $o['business'] ?? null,
            'business_date_seen_at' => isset($o['business']) ? ($o['business_seen'] ?? $this->plus($openedAt, 5)) : null,
            'row_hash' => sha1((string) $bill), 'created_at' => $openedAt, 'updated_at' => $openedAt]);
    }

    /** Quinos changed a bill's business date, observed by the collector at $observedAt (history row + new value, as SalesSnapshotRepository records it). */
    protected function businessDateChanged(int $bill, string $to, string $observedAt): void
    {
        $row = DB::table('kitchen_bill_snapshots')->where('quinos_sales_id', $bill)->first();
        DB::table('kitchen_bill_history')->insert(['bill_snapshot_id' => $row->id, 'field' => 'source_business_date', 'old_value' => $row->source_business_date,
            'new_value' => $to, 'observed_at' => $observedAt, 'created_at' => $observedAt, 'updated_at' => $observedAt]);
        DB::table('kitchen_bill_snapshots')->where('id', $row->id)->update(['source_business_date' => $to]);
    }

    /** A send (one Quinos kitchen order). Observed 5 s after the Quinos send time unless said otherwise. */
    protected function send(int $bill, string $at, array $o = []): int
    {
        $seen = $o['seen'] ?? $this->plus($at, 5);

        return (int) DB::table('kitchen_source_orders')->insertGetId(['quinos_kitchen_order_id' => $this->next(), 'quinos_sales_id_at_send' => $bill,
            'table_name_at_send' => $o['table'] ?? 'T1', 'type' => $o['type'] ?? 'Dine In', 'source_created_at' => array_key_exists('send_at', $o) ? $o['send_at'] : $at,
            'observed_late' => $o['late'] ?? false, 'first_seen_at' => $seen, 'last_seen_at' => $seen, 'row_hash' => sha1('o' . $this->seq),
            'created_at' => $seen, 'updated_at' => $seen]);
    }

    /**
     * A kitchen line of a send, with its sales line and link unless 'unlinked'.
     * Options: item (Quinos item id), sold (sales quantity, default = qty), void (void quantity), confidence (high),
     * bill_now (sales line now on another bill), parent (source line id of the parent: a modifier line), remark_of
     * (source line id whose sales line this line is an instruction for), terminal, at.
     *
     * @return int source line id
     */
    protected function line(int $order, string $desc, float $qty, array $o = []): int
    {
        $send = DB::table('kitchen_source_orders')->where('id', $order)->first();
        $at = $o['at'] ?? $send->source_created_at ?? $send->first_seen_at;
        $parentQuinos = isset($o['parent']) ? (int) DB::table('kitchen_source_lines')->where('id', $o['parent'])->value('quinos_kitchen_order_line_id') : null;
        $id = (int) DB::table('kitchen_source_lines')->insertGetId(['quinos_kitchen_order_line_id' => $this->next(), 'quinos_kitchen_order_id' => $send->quinos_kitchen_order_id,
            'source_order_id' => $order, 'quinos_parent_line_id' => $parentQuinos, 'description' => $desc, 'quantity_sent' => $qty, 'source_created_at' => $at,
            'observed_late' => $o['late'] ?? false, 'first_seen_at' => $send->first_seen_at, 'last_seen_at' => $send->first_seen_at, 'row_hash' => sha1('l' . $this->seq),
            'created_at' => $send->first_seen_at, 'updated_at' => $send->first_seen_at]);
        if (! ($o['unlinked'] ?? false) && $qty > 0) {
            if (isset($o['remark_of'])) {
                $salesId = (int) DB::table('kitchen_line_links')->where('source_line_id', $o['remark_of'])->where('link_kind', 'item')->value('sales_line_snapshot_id');
                $this->link($id, $salesId, 'remark', 'high');
            } else {
                $bill = (int) $send->quinos_sales_id_at_send;
                $salesId = (int) DB::table('kitchen_sales_line_snapshots')->insertGetId(['quinos_sales_line_id' => $this->next(), 'quinos_sales_id' => $o['bill_now'] ?? $bill,
                    'quinos_sales_id_first_seen' => $bill, 'quinos_item_id' => $o['item'] ?? null, 'type' => 0, 'description' => $desc, 'quantity' => $o['sold'] ?? $qty,
                    'void_quantity' => $o['void'] ?? 0, 'terminal' => $o['terminal'] ?? 'POS1', 'source_created_at' => $at, 'presence' => $o['presence'] ?? 'present',
                    'first_seen_at' => $send->first_seen_at, 'last_seen_at' => $send->first_seen_at, 'row_hash' => sha1('s' . $this->seq),
                    'created_at' => $send->first_seen_at, 'updated_at' => $send->first_seen_at]);
                $this->link($id, $salesId, 'item', $o['confidence'] ?? 'high');
            }
        }

        return $id;
    }

    private function link(int $line, int $sales, string $kind, string $confidence): void
    {
        DB::table('kitchen_line_links')->insert(['source_line_id' => $line, 'sales_line_snapshot_id' => $sales, 'link_kind' => $kind, 'pass' => 1,
            'confidence' => $confidence, 'rule_version' => 1, 'state' => 'auto', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
    }

    /**
     * A station work item for a line. Options: eligible (default: the send's first observation), ack, prep, first, ready
     * (timestamps), qty_ready, mode (preparation), role (requirement), service (full), assignment (mapped), basis (observed).
     * The status follows the timestamps.
     */
    protected function work(int $line, string $station, array $o = []): int
    {
        $l = DB::table('kitchen_source_lines')->where('id', $line)->first();
        $sid = $station === 'NONE' ? 0 : $this->stations[$station];
        $status = match (true) {
            isset($o['ready']) => 'ready',
            isset($o['prep']) => 'preparing',
            isset($o['ack']) => 'acknowledged',
            default => 'pending',
        };

        return (int) DB::table('kitchen_work_items')->insertGetId(['source_line_id' => $line, 'source_order_id' => $l->source_order_id, 'station_key' => $sid,
            'station_id' => $sid ?: null, 'assignment' => $o['assignment'] ?? ($sid ? 'mapped' : 'unassigned'),
            'eligible_at' => array_key_exists('eligible', $o) ? $o['eligible'] : $l->first_seen_at, 'timing_basis' => $o['basis'] ?? 'observed', 'status' => $status,
            'workflow_mode' => array_key_exists('mode', $o) ? $o['mode'] : 'preparation', 'workflow_mode_basis' => 'configured_at_creation',
            'coord_role' => array_key_exists('role', $o) ? $o['role'] : 'requirement', 'release_mode' => 'together', 'coordination_basis' => 'configured_at_creation',
            'service_mode' => array_key_exists('service', $o) ? $o['service'] : 'full', 'service_basis' => 'configured_at_creation',
            'acknowledged_at' => $o['ack'] ?? null, 'prep_started_at' => $o['prep'] ?? null, 'first_ready_at' => $o['first'] ?? ($o['ready'] ?? null),
            'ready_at' => $o['ready'] ?? null, 'qty_started' => isset($o['prep']) ? (float) $l->quantity_sent : 0, 'qty_ready' => $o['qty_ready'] ?? (isset($o['ready']) ? (float) $l->quantity_sent : 0),
            'created_at' => $l->first_seen_at, 'updated_at' => $l->first_seen_at]);
    }

    protected function workEvent(int $workItem, string $event, string $at): void
    {
        DB::table('kitchen_work_item_events')->insert(['work_item_id' => $workItem, 'event' => $event, 'actor_id' => 1, 'actor_type' => 'staff', 'created_at' => $at]);
    }

    /**
     * The service record of a line: events [event, quantity, at, handler basis?, details?] replayed into the stored counters,
     * exactly as ServiceActions keeps them (a correction sets the counters to its 'after' values).
     */
    protected function service(int $line, string $mode, array $events): int
    {
        $l = DB::table('kitchen_source_lines')->where('id', $line)->first();
        $c = ['collected' => 0, 'served' => 0, 'direct' => 0, 'returned' => 0, 'released' => 0, 'withdrawn' => 0];
        $map = ['collected' => 'collected', 'served' => 'served', 'handed_over' => 'served', 'served_direct' => 'direct', 'returned' => 'returned',
            'return_released' => 'released', 'return_withdrawn' => 'withdrawn'];
        $id = (int) DB::table('kitchen_service_lines')->insertGetId(['source_line_id' => $line, 'source_order_id' => $l->source_order_id, 'service_mode' => $mode,
            'service_basis' => 'configured_at_creation', 'created_at' => $events[0][2] ?? $l->first_seen_at, 'updated_at' => $events[0][2] ?? $l->first_seen_at]);
        $settled = 0;
        foreach ($events as $i => $e) {
            [$event, $q, $at] = $e;
            $details = $e[4] ?? null;
            if (isset($map[$event])) {
                $c[$map[$event]] += $q;
            } elseif ($event === 'corrected') {
                $c = array_merge($c, $details['after']);
            } elseif ($event === 'review_resolved') {
                $settled = $details['settled']['excess'];
            }
            DB::table('kitchen_service_events')->insert(['service_line_id' => $id, 'event' => $event, 'quantity' => isset($map[$event]) ? $q : null,
                'actor_staff_id' => 1, 'handler_staff_id' => 1, 'handler_basis' => $e[3] ?? 'self_reported', 'source_order_id' => $l->source_order_id,
                'service_mode' => $mode, 'workflow_version' => 1, 'request_id' => 'fixture-' . $id . '-' . $i, 'details' => $details === null ? null : json_encode($details),
                'created_at' => $at]);
        }
        DB::table('kitchen_service_lines')->where('id', $id)->update(['qty_collected' => $c['collected'], 'qty_served' => $c['served'], 'qty_direct' => $c['direct'],
            'qty_returned' => $c['returned'], 'qty_released' => $c['released'], 'qty_withdrawn' => $c['withdrawn'], 'qty_settled_excess' => $settled]);

        return $id;
    }

    protected function clock(string $terminal, string $date, ?int $min, ?int $max): void
    {
        DB::table('kitchen_terminal_clocks')->insert(['terminal' => $terminal, 'method' => 'collector_bound', 'sample_date' => $date, 'offset_min_seconds' => $min,
            'offset_max_seconds' => $max, 'sample_count' => 10, 'upper_sample_count' => 10, 'measured_at' => "{$date} 23:00:00", 'valid_from' => "{$date} 00:00:00",
            'created_at' => "{$date} 23:00:00", 'updated_at' => "{$date} 23:00:00"]);
    }

    protected function exception(string $code, array $o = []): void
    {
        DB::table('kitchen_exceptions')->insert(['reference' => 'KEX-' . $this->next(), 'origin' => $o['origin'] ?? 'integrity_check', 'check_type' => 'transaction',
            'code' => $code, 'severity' => 'warning', 'fingerprint' => 'fp-' . $this->seq, 'title' => $code, 'status' => $o['status'] ?? 'open',
            'first_observed_at' => $o['first'] ?? '2026-12-20 12:00:00', 'last_observed_at' => $o['first'] ?? '2026-12-20 12:00:00',
            'recurrence_count' => $o['recurrence'] ?? 0, 'quinos_sales_id' => $o['bill'] ?? null, 'subject_at' => $o['subject_at'] ?? '2026-12-20 12:00:00',
            'incident_category' => $o['category'] ?? null, 'reported_at' => $o['reported_at'] ?? null, 'created_at' => $o['first'] ?? '2026-12-20 12:00:00',
            'updated_at' => $o['first'] ?? '2026-12-20 12:00:00']);
    }

    protected function recoveryAttempt(int $order, string $station, string $at, array $o = []): void
    {
        $send = DB::table('kitchen_source_orders')->where('id', $order)->first();
        $case = DB::table('kitchen_recovery_cases')->where('source_order_id', $order)->where('station_key', $this->stations[$station])->value('id')
            ?? DB::table('kitchen_recovery_cases')->insertGetId(['reference' => 'RCV-' . $this->next(), 'source_order_id' => $order, 'station_key' => $this->stations[$station],
                'quinos_kitchen_order_id' => $send->quinos_kitchen_order_id, 'quinos_sales_id_at_send' => $send->quinos_sales_id_at_send, 'created_by' => 1,
                'created_at' => $at, 'updated_at' => $at]);
        DB::table('kitchen_recovery_attempts')->insert(['case_id' => $case, 'reference' => 'RCV-A-' . $this->next(), 'sequence' => 1, 'request_id' => 'rq-' . $this->seq,
            'method' => 'portal_ticket', 'status' => $o['status'] ?? 'requested', 'reason_code' => 'missing_ticket', 'reason_text' => 'Paper ticket not received',
            'evidence_hash' => sha1((string) $this->seq), 'requested_by' => 1, 'requested_at' => $at, 'handed_off_at' => $o['handed'] ?? null,
            'receipt_reported_at' => $o['reported'] ?? null, 'outcome_unknown_at' => $o['unknown'] ?? null, 'created_at' => $at, 'updated_at' => $at]);
    }

    protected function coverage(string $stream, string $from, ?string $to, ?string $reason = null): void
    {
        DB::table('kitchen_coverage_periods')->insert(['stream' => $stream, 'covered_from' => $from, 'covered_to' => $to, 'ended_reason' => $reason,
            'created_at' => $from, 'updated_at' => $from]);
    }
}
