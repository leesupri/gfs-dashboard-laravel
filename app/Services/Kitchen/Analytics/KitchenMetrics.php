<?php

namespace App\Services\Kitchen\Analytics;

use App\Models\Kitchen\TerminalClock;
use App\Services\Kitchen\Expo\Coordination;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The kitchen analytics calculations (analytics-metric-dictionary.md). Read-only, application database only, never
 * Quinos; no cache, no write, no lock. Every figure carries the metric id of the dictionary (V = volume, T = time,
 * Q = quality, A = activity) so a report cell can always be traced to its definition. ONE calculation service for the
 * dashboard, the reports, the XLSX exports and the investigation views (analytics-architecture.md, section 13).
 *
 * cohort()   the sends of the window (by Quinos send time, or by the Quinos business date of the bill at send) and
 *            everything that happened to them up to asOf;
 * activity() what happened inside the window by each event's own timestamp, whichever day the order was sent.
 * The two are never combined in one figure.
 *
 * Rules that hold everywhere:
 *  - transaction counts (bills, sends, lines, work items) and quantities are separate figures;
 *  - quantities are added up per item (item_key) only: Quinos records no unit with a kitchen line, so a total across
 *    items would add portions to kilograms; a cross-item quantity total is never produced;
 *  - a multi-station item is ONE customer-facing line with ONE customer quantity; each station's requirement is a
 *    separate station figure and is never added to the customer quantity;
 *  - durations use one clock: portal timestamps with portal timestamps; a Quinos (terminal) time is compared with a
 *    portal time only when that terminal's clock offset on that day is known within the tolerance (T1);
 *  - no zero is ever substituted for a missing time; exclusions are counted by reason (DurationStats).
 *
 * Phase 6C.1A: the cohort figures are built from an additive state (CohortState: counts, integer quantity sums, sets
 * and duration frequency maps), filled from plain rows in chunks. A state per day merges exactly into the state of a
 * period (cohortByDay(), fromStates()), which is what a daily summary would store. The figures are identical to the
 * Phase 6C.1 calculation (phase6c1a-implementation.md, reconciliation; intentional differences listed there).
 */
final class KitchenMetrics
{
    public function __construct(private readonly AnalyticsDataset $data)
    {
    }

    /**
     * @param array{scope?: list<int>|null, ack_threshold_seconds?: int, clock_tolerance_seconds?: int} $opt
     * @return array<string, mixed>
     */
    public function cohort(AnalyticsWindow $w, array $opt = []): array
    {
        return $this->fromStates($w, $opt, $this->states($w, $opt, false));
    }

    /**
     * The cohort state of each day of the window: the send date (cohort basis, by the window's day start) or the Quinos
     * business date (business basis). Days without sends are absent.
     *
     * @return array<string, CohortState> Y-m-d => state, ascending
     */
    public function cohortByDay(AnalyticsWindow $w, array $opt = []): array
    {
        $states = $this->states($w, $opt, true);
        ksort($states);

        return $states;
    }

    /**
     * The cohort figures of the window from states (one, or one per day: they merge exactly). The window-level figures
     * (sends without a send time or without a business date) are read for the window itself.
     *
     * @param iterable<CohortState> $states built with the same asOf, scope and parameters as $opt
     */
    public function fromStates(AnalyticsWindow $w, array $opt, iterable $states): array
    {
        $scope = $opt['scope'] ?? null;
        $total = new CohortState();
        foreach ($states as $s) {
            $total->merge($s);
        }
        $out = ['window' => $w->describe() + ['scope' => $scope]] + $total->figures($scope, $this->ackThreshold($opt));
        $out['volume']['V2b_sends_without_send_time'] = $scope === null ? $this->data->undatedSends($w) : null;
        if ($w->basis === AnalyticsWindow::BUSINESS) {
            // Never placed on a business date: disclosed with the figures (null for a restricted view: it would describe
            // sends at stations the viewer cannot see).
            $out['volume']['V2c_sends_without_business_date'] = $scope === null ? $this->data->sendsWithoutBusinessDate($w) : null;
        }

        return ['window' => $out['window'], 'volume' => $out['volume'], 'time' => $out['time'], 'quality' => $out['quality'], 'checks' => $out['checks']];
    }

    /** @return array<string, CohortState> */
    private function states(AnalyticsWindow $w, array $opt, bool $byDay): array
    {
        $scope = $opt['scope'] ?? null;
        $ctx = ['asOf' => $w->asOfTimestamp(), 'ack' => $this->ackThreshold($opt), 'tolerance' => (int) ($opt['clock_tolerance_seconds'] ?? 60),
            'clocks' => $this->clocks($w), 'scoped' => $scope !== null];
        $states = [];
        $dayOf = [];
        foreach ($this->data->cohort($w, $scope) as $chunk) {
            $bySend = [];
            foreach ($chunk['items'] as $f) {
                $bySend[$f['order_id']][] = $f;
            }
            $recovery = $this->recovery(array_column($chunk['sends'], 'id'), $w);
            foreach ($chunk['sends'] as $s) {
                $day = '';
                if ($byDay) {
                    // The day of a send: its business date, or its send date counted from the window's day start
                    // (the same for every second of a minute, so computed once per minute).
                    $day = $w->basis === AnalyticsWindow::BUSINESS ? (string) $s['business_date']
                        : ($dayOf[substr($s['send_at'], 0, 16)] ??= $w->operationalDate(substr($s['send_at'], 0, 16) . ':00'));
                }
                ($states[$day] ??= new CohortState())->addSend($s, $bySend[$s['id']] ?? [], $ctx, $recovery[$s['id']] ?? null);
            }
            if (count($dayOf) > 20000) {
                $dayOf = [];
            }
        }

        return $states;
    }

    private function ackThreshold(array $opt): int
    {
        return (int) ($opt['ack_threshold_seconds'] ?? config('kitchen.monitor.ack.overdue_seconds', 300));
    }

    /**
     * Window-based quality figures that are not about a send cohort (exceptions, incidents, coverage).
     *
     * @return array<string, mixed>
     */
    public function oversight(AnalyticsWindow $w): array
    {
        $db = $this->data->db();
        $from = $w->fromString();
        $to = $w->toString();
        $asOf = $w->asOfString();
        $live = fn () => $db->table('kitchen_exceptions')->whereNull('merged_into_id')->where('created_at', '<=', $asOf);

        $missingBills = (clone $live())->whereIn('code', Coordination::MISSING_RECORD_CODES)->whereNotIn('status', ['rejected', 'auto_cleared'])
            ->where('subject_at', '>=', $from)->where('subject_at', '<', $to)->whereNotNull('quinos_sales_id')->distinct()->count('quinos_sales_id');
        $billsSeen = $db->table('kitchen_bill_snapshots')->where('source_opened_at', '>=', $from)->where('source_opened_at', '<', $to)
            ->where('first_seen_at', '<=', $asOf)->count();
        $reported = (clone $live())->where('origin', 'manual')->where('reported_at', '>=', $from)->where('reported_at', '<', $to)
            ->selectRaw('incident_category, COUNT(*) AS n')->groupBy('incident_category')->pluck('n', 'incident_category')->map(fn ($n) => (int) $n)->all();
        ksort($reported);
        $first = (clone $live())->where('first_observed_at', '>=', $from)->where('first_observed_at', '<', $to);
        $total = (clone $first)->count();
        $recurred = (clone $first)->where('recurrence_count', '>', 0)->count();
        $open = (clone $live())->whereIn('status', ['open', 'investigating'])->where('subject_at', '>=', $from)->where('subject_at', '<', $to);
        $oldest = (clone $open)->min('first_observed_at');

        return [
            'window' => $w->describe(),
            'Q6_missing_kitchen_records' => ['numerator' => $missingBills, 'denominator' => $billsSeen, 'rate' => $billsSeen > 0 ? round($missingBills / $billsSeen, 4) : null,
                'evidence' => 'system-detected (integrity check), bills opened in the window', 'codes' => Coordination::MISSING_RECORD_CODES],
            'Q6b_staff_reported_incidents' => ['by_category' => $reported, 'evidence' => 'staff statement, never combined with Q6'],
            'Q9_exception_recurrence' => ['numerator' => $recurred, 'denominator' => $total, 'rate' => $total > 0 ? round($recurred / $total, 4) : null],
            'Q10_monitoring_coverage' => $this->coverage($w),
            'Q12_unresolved_investigations' => ['open' => (clone $open)->count(), 'oldest_first_observed_at' => $oldest === null ? null : substr((string) $oldest, 0, 19),
                'status_basis' => 'current status (exceptions keep no status history by time)'],
        ];
    }

    /**
     * Activity in the window by each event's own timestamp.
     *
     * @return array<string, mixed>
     */
    public function activity(AnalyticsWindow $w): array
    {
        $db = $this->data->db();
        $from = $w->fromString();
        $to = min($w->toString(), date('Y-m-d H:i:s', $w->asOfTimestamp() + 1));
        $count = function (string $column) use ($db, $from, $to) {
            $rows = $db->table('kitchen_work_items')->where($column, '>=', $from)->where($column, '<', $to)->where('assignment', '!=', 'ignored')
                ->selectRaw('station_key, COUNT(*) AS n')->groupBy('station_key')->pluck('n', 'station_key')->map(fn ($n) => (int) $n)->all();
            ksort($rows);

            return $rows;
        };
        // Aggregated in the database by event and item (Phase 6C.1A): one row per event and item, not per service line, so
        // memory stays flat on long ranges. The item of a service line is its line's FIRST item link by id (the rule of
        // the cohort facts), as integer thousandths so the sum is exact on every driver.
        $first = 'SELECT MIN(k2.id) FROM kitchen_line_links k2 WHERE k2.source_line_id = l.id AND k2.link_kind = ? AND k2.state <> ?';
        $events = $db->table('kitchen_service_events as e')->leftJoin('kitchen_service_lines as sl', 'sl.id', '=', 'e.service_line_id')
            ->leftJoin('kitchen_source_lines as l', 'l.id', '=', 'sl.source_line_id')
            ->leftJoin('kitchen_line_links as k', fn ($j) => $j->whereRaw("k.id = ({$first})", ['item', 'rejected']))
            ->leftJoin('kitchen_sales_line_snapshots as s', 's.id', '=', 'k.sales_line_snapshot_id')
            ->where('e.created_at', '>=', $from)->where('e.created_at', '<', $to)
            ->whereIn('e.event', ['collected', 'served', 'handed_over', 'served_direct', 'returned', 'return_released', 'return_withdrawn'])
            ->groupBy('e.event', 's.quinos_item_id', 'l.description', DB::raw('CASE WHEN l.id IS NULL THEN 1 ELSE 0 END'))
            ->selectRaw('e.event AS event, s.quinos_item_id AS item, l.description AS description, CASE WHEN l.id IS NULL THEN 1 ELSE 0 END AS orphan,'
                . ' SUM(ROUND(e.quantity * 1000)) AS qm, COUNT(*) AS n')->get();
        $milli = [];
        $byEvent = [];
        foreach ($events as $e) {
            $k = (int) $e->orphan === 1 ? 'unknown' : ($e->item ? 'item:' . (int) $e->item : 'text:' . trim((string) $e->description));
            $milli[$k][$e->event] = ($milli[$k][$e->event] ?? 0) + (int) round((float) $e->qm);
            $byEvent[$e->event] = ($byEvent[$e->event] ?? 0) + (int) $e->n;
        }
        $byItem = array_map(static fn ($ev) => array_map(static fn (int $m): float => $m / 1000, $ev), $milli);
        ksort($byItem);
        ksort($byEvent);
        $attempts = $db->table('kitchen_recovery_attempts')->where('requested_at', '>=', $from)->where('requested_at', '<', $to)->count();

        return [
            'window' => $w->describe(),
            'A1_acknowledgements' => $count('acknowledged_at'),
            'A2_preparation_starts' => $count('prep_started_at'),
            'A3_first_readiness' => $count('first_ready_at'),
            'A4_full_readiness' => $count('ready_at'),
            'A5_service_events' => $byEvent,
            'A6_service_quantity' => $byItem,
            'A7_recovery_attempts' => $attempts,
        ];
    }

    // ── Supporting reads ─────────────────────────────────────────────────────────────────────────

    /** @return array<string, array<string, array{min: ?int, max: ?int}>> terminal => date => offset bounds (collector evidence) */
    private function clocks(AnalyticsWindow $w): array
    {
        $out = [];
        foreach (TerminalClock::query()->where('method', 'collector_bound')->where('sample_date', '>=', Carbon::parse($w->fromString())->subDay()->format('Y-m-d'))
            ->where('sample_date', '<=', substr($w->toString(), 0, 10))->get(['terminal', 'sample_date', 'offset_min_seconds', 'offset_max_seconds']) as $c) {
            $out[$c->terminal][$c->sample_date instanceof \DateTimeInterface ? $c->sample_date->format('Y-m-d') : substr((string) $c->sample_date, 0, 10)] =
                ['min' => $c->offset_min_seconds === null ? null : (int) $c->offset_min_seconds, 'max' => $c->offset_max_seconds === null ? null : (int) $c->offset_max_seconds];
        }

        return $out;
    }

    /**
     * Recovery attempts per send, up to asOf (Q7, Q8): one aggregate query per chunk.
     *
     * @param list<int> $orderIds
     * @return array<int, array{n: int, handed: int, reported: int, unknown: int}>
     */
    private function recovery(array $orderIds, AnalyticsWindow $w): array
    {
        if ($orderIds === []) {
            return [];
        }
        $asOf = $w->asOfString();
        $out = [];
        foreach ($this->data->db()->table('kitchen_recovery_attempts as a')->join('kitchen_recovery_cases as c', 'c.id', '=', 'a.case_id')
            ->whereIn('c.source_order_id', $orderIds)->where('a.requested_at', '<=', $asOf)->groupBy('c.source_order_id')
            ->selectRaw('c.source_order_id AS o, COUNT(*) AS n, SUM(CASE WHEN a.handed_off_at IS NOT NULL AND a.handed_off_at <= ? THEN 1 ELSE 0 END) AS handed,'
                . ' SUM(CASE WHEN a.receipt_reported_at IS NOT NULL AND a.receipt_reported_at <= ? THEN 1 ELSE 0 END) AS reported,'
                . ' SUM(CASE WHEN a.outcome_unknown_at IS NOT NULL AND a.outcome_unknown_at <= ? THEN 1 ELSE 0 END) AS unknown', [$asOf, $asOf, $asOf])->get() as $r) {
            $out[(int) $r->o] = ['n' => (int) $r->n, 'handed' => (int) $r->handed, 'reported' => (int) $r->reported, 'unknown' => (int) $r->unknown];
        }

        return $out;
    }

    /** Q10: share of the elapsed window each stream was monitored (coverage periods; an open period runs to the stream's last success). */
    private function coverage(AnalyticsWindow $w): array
    {
        $db = $this->data->db();
        $from = $w->from->getTimestamp();
        $end = min($w->to->getTimestamp(), $w->asOfTimestamp());
        $elapsed = max(0, $end - $from);
        $last = $db->table('kitchen_collector_state')->pluck('last_success_at', 'stream')->all();
        $out = [];
        foreach ($db->table('kitchen_coverage_periods')->where('covered_from', '<', $w->toString())
            ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>', $w->fromString()))->orderBy('covered_from')->get() as $p) {
            $a = max($from, strtotime((string) $p->covered_from));
            $stop = $p->covered_to !== null ? strtotime((string) $p->covered_to) : (isset($last[$p->stream]) && $last[$p->stream] !== null ? strtotime((string) $last[$p->stream]) : $a);
            $b = min($end, $stop);
            $out[$p->stream] = ($out[$p->stream] ?? 0) + max(0, $b - $a);
        }
        ksort($out);

        return ['elapsed_seconds' => $elapsed, 'by_stream' => array_map(fn ($s) => ['covered_seconds' => $s, 'rate' => $elapsed > 0 ? round($s / $elapsed, 4) : null], $out),
            'note' => 'A stream with no period in the window is absent: it was not monitored at all.'];
    }
}
