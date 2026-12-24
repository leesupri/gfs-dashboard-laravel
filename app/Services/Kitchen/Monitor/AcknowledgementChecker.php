<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Sync\KitchenSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WF_ACK_OVERDUE: a station order not acknowledged on the portal monitor in time
 * (workflow-and-statuses.md, 2: Pending Acknowledgement; phase3-implementation.md, 5).
 * Application database only.
 *
 * One exception per kitchen order (one send) per station, never per item. Raised only when all of
 * these hold, so it never stands in for a missing kitchen record (TXN_EXPECTED_NOT_OBSERVED):
 *  - the kitchen record exists and is placed at an active station with certainty;
 *  - its display eligibility is known (timing observed or scheduled, inside coverage) and passed
 *    the station's overdue threshold; preparation-delayed items count from their display time;
 *  - it is not voided (Quinos voidQuantity or a voided bill);
 *  - collection is current. While the collector is stale nothing is raised or cleared:
 *    COL_COLLECTOR_STALE is the one finding, not hundreds of item alerts.
 * It clears (AutoCleared while Open) when every item is acknowledged or voided, with the delay.
 * Overdue orders at one station within a rolling window (default 15 minutes) are grouped under
 * MONITOR_CAUSE (StationCause), with the preparation and cancellation alerts of that station.
 */
final class AcknowledgementChecker
{
    public const CODE = 'WF_ACK_OVERDUE';

    public function __construct(private readonly ExceptionRecorder $recorder, private readonly KitchenSettings $settings, private readonly array $cfg)
    {
    }

    /** @return array<string, mixed> */
    public function run(string $now): array
    {
        if (! WorkItemBuilder::tablesReady()) {
            return ['skipped' => 'monitor tables not migrated'];
        }
        // Phase 6C.2G: the builder records modes from the same settings snapshot every checker of this run uses.
        $built = (new WorkItemBuilder((int) ($this->cfg['monitor']['timing_tolerance_seconds'] ?? 120)))->sync($now, settings: $this->settings);
        // Phase 4: record source changes (cancellations, quantity changes, bill movements) against each work item.
        $built['reconciled'] = (new WorkItemReconciler((int) ($this->cfg['monitor']['window_hours'] ?? 12), (int) ($this->cfg['monitor']['reconcile_chunk'] ?? 500)))->run($now);
        $global = CollectorState::query()->find(CollectorStateRepository::GLOBAL);
        $last = $global?->last_success_at;
        $maxLag = (int) $this->cfg['collector']['coverage_max_lag_seconds'];
        if ($last === null || Carbon::parse($now)->diffInSeconds($last, true) > $maxLag) {
            // Collector outage: one monitoring-health finding (COL_COLLECTOR_STALE, IntegrityChecker), no item alerts and no clearing.
            return ['work_items' => $built, 'paused' => 'collector_stale', 'detections' => 0];
        }
        $runId = 'ack-' . Carbon::parse($now)->format('YmdHis');
        $since = Carbon::parse($now)->subHours((int) $this->cfg['exceptions']['check_lookback_hours'])->format('Y-m-d H:i:s');

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($now, $runId, $since, $built, $last) {
            [$detections, $stats] = $this->detect($now, $since, $last->format('Y-m-d H:i:s'));
            $results = ['created' => 0, 'observed' => 0, 'recurred' => 0];
            foreach ($detections as $d) {
                $results[$this->recorder->observe($d, $now, $runId)]++;
            }
            $cleared = $this->clear(array_keys($detections), $since, $now);
            $bursts = $this->recorder->groupBursts([self::CODE], $now, $runId);
            $grouped = $this->recorder->groupByCause(StationCause::CODES, $since, $now, $runId, 'MONITOR_CAUSE');

            return ['work_items' => $built, 'detections' => count($detections)] + $results
                + ['cleared' => $cleared, 'grouped_in_bursts' => $bursts, 'grouped_by_cause' => $grouped, 'skipped' => $stats];
        });
    }

    /** @return array{0: array<string, array<string, mixed>>, 1: array<string, int>} */
    private function detect(string $now, string $since, string $lastSuccess): array
    {
        $stats = ['untimed' => 0, 'not_yet_overdue' => 0, 'voided' => 0, 'inactive_station' => 0, 'removed' => 0, 'observation_only' => 0];
        $stationMode = fn (int $sid): string => $this->settings->workflowMode($sid);
        $stations = Station::query()->get()->keyBy('id');
        $pending = WorkItem::query()->where('status', 'pending')->where('station_key', '>', 0)->where('assignment', 'mapped')
            ->where('eligible_at', '>=', $since)->where('eligible_at', '<=', $now)->orderBy('id')->get();
        $lines = SourceLine::query()->whereIn('id', $pending->pluck('source_line_id'))->get()->keyBy('id');
        $void = $this->voids($lines);
        $over = [];
        foreach ($pending as $w) {
            $station = $stations->get($w->station_key);
            if ($station === null || $station->status !== 'active') {
                $stats['inactive_station']++;
                continue;
            }
            // Phase 6C.2B: a station in observation only expects no acknowledgement.
            if ($w->observationOnly($stationMode)) {
                $stats['observation_only']++;
                continue;
            }
            if (! in_array($w->timing_basis, ['observed', 'scheduled'], true)) {
                $stats['untimed']++;
                continue;
            }
            $line = $lines->get($w->source_line_id);
            if ($line === null || $line->presence !== 'present') {
                $stats['removed']++;
                continue;
            }
            if (in_array($void[$line->id]['state'] ?? 'unavailable', ['full', 'bill_void'], true)) {
                $stats['voided']++;
                continue;
            }
            $t = $this->settings->thresholds((int) $w->station_key);
            if ($w->eligible_at->copy()->addSeconds($t['overdue'])->format('Y-m-d H:i:s') > $now) {
                $stats['not_yet_overdue']++;
                continue;
            }
            $over[$w->source_order_id . '|' . $w->station_key][] = $w;
        }

        $orders = SourceOrder::query()->whereIn('id', collect($over)->flatten()->pluck('source_order_id')->unique())->get()->keyBy('id');
        $period = CoveragePeriod::query()->where('stream', KitchenSync::LINES)->whereNull('covered_to')->orderByDesc('covered_from')->first();
        $out = [];
        foreach ($over as $items) {
            $first = $items[0];
            $station = $stations->get($first->station_key);
            $order = $orders->get($first->source_order_id);
            $d = $this->detection($station, $order, $items, $lines, $void, $period, $lastSuccess, $now);
            $out[$d['fingerprint']] = $d;
        }
        StationCause::assign($out, $this->settings->get('monitor.cause_window_minutes'), $since);

        return [$out, $stats];
    }

    /** @param list<WorkItem> $items */
    private function detection(Station $station, ?SourceOrder $order, array $items, Collection $lines, array $void, ?CoveragePeriod $period, string $lastSuccess, string $now): array
    {
        $t = $this->settings->thresholds($station->id);
        $kitchenOrder = (int) ($order?->quinos_kitchen_order_id ?? 0);
        $bill = (int) ($order?->quinos_sales_id_at_send ?? 0);
        $eligible = min(array_map(static fn ($w) => $w->eligible_at->format('Y-m-d H:i:s'), $items));
        $names = array_map(fn ($w) => $lines->get($w->source_line_id)?->description, $items);
        $label = sprintf('%s order %s%s', $station->name, $order?->order_no ? '#' . $order->order_no : 'kitchen order ' . $kitchenOrder,
            $order?->table_name_at_send ? ' (' . trim($order->table_name_at_send) . ')' : '');
        $seen = MonitorFeed::screenSeen($station->id);
        $elapsed = (int) Carbon::parse($eligible)->diffInSeconds(Carbon::parse($now), true);
        $fp = self::CODE . '|kitchen_order:' . $kitchenOrder . '|station:' . $station->id;

        $subjects = [];
        foreach ($items as $w) {
            $subjects[] = ['type' => 'source_line', 'id' => (int) $w->source_line_id];
        }
        $subjects[] = ['type' => 'station', 'id' => $station->id, 'role' => 'related'];
        if ($bill) {
            $subjects[] = ['type' => 'bill', 'id' => $bill, 'role' => 'related'];
        }

        return [
            'code' => self::CODE, 'origin' => 'integrity_check', 'fingerprint' => $fp,
            'title' => mb_substr('Not acknowledged in time: ' . $label, 0, 250),
            'quinos_sales_id' => $bill ?: null, 'station' => $station->name, 'subject_at' => $eligible,
            'subjects' => $subjects,
            'details' => ['station_id' => $station->id, 'kitchen_order' => $kitchenOrder, 'bill' => $bill ?: null, 'order_no' => $order?->order_no,
                'work_items' => array_map(static fn ($w) => (int) $w->id, $items), 'items' => array_values(array_filter($names)),
                'eligible_at' => $eligible, 'overdue_seconds' => $t['overdue'], 'warning_seconds' => $t['warning'],
                'cluster_at' => $eligible],
            'findings' => [
                ['finding_code' => 'KITCHEN_RECORD_OBSERVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('%d kitchen line(s) of kitchen order %d%s were observed: %s. The kitchen record exists; this is not a missing-record exception.',
                        count($items), $kitchenOrder, $bill ? " (bill {$bill})" : '', implode(', ', array_filter($names))),
                    'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) ($lines->get($items[0]->source_line_id)?->quinos_kitchen_order_line_id),
                    'source_at' => $order?->source_created_at?->format('Y-m-d H:i:s'), 'observed_at' => $lines->get($items[0]->source_line_id)?->first_seen_at?->format('Y-m-d H:i:s')],
                ['finding_code' => 'DISPLAY_ELIGIBLE', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                    'summary' => sprintf('Eligible for display at %s (portal clock: first observed%s). Waiting %s when detected; the overdue threshold for %s is %s.',
                        $eligible, ($items[0]->prep_delay_seconds ?? 0) > 0 ? ' plus the Quinos preparation delay of ' . ExceptionRecorder::duration((int) $items[0]->prep_delay_seconds) : '',
                        ExceptionRecorder::duration($elapsed), $station->name, ExceptionRecorder::duration($t['overdue'])),
                    'rule_code' => 'MONITOR_ELIGIBILITY', 'rule_version' => 1, 'source_table' => 'kitchen_work_items', 'observed_at' => $now],
                ['finding_code' => 'ACK_NOT_RECORDED', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                    'summary' => "No acknowledgement at {$station->name} is recorded on the portal monitor. Acknowledgement is a portal record only; it does not show whether the food was prepared from the paper ticket.",
                    'source_table' => 'kitchen_work_items', 'observed_at' => $now],
                ['finding_code' => 'MONITORING_COVERAGE', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                    'summary' => sprintf('Kitchen lines monitored continuously since %s; last successful collection %s.', $period?->covered_from?->format('Y-m-d H:i:s') ?? 'unknown', $lastSuccess),
                    'source_table' => 'kitchen_coverage_periods', 'observed_at' => $now],
                ['finding_code' => 'STATION_SCREEN', 'evidence_class' => $seen === null ? 'unavailable' : 'inferred', 'source_kind' => 'portal_record',
                    'summary' => $seen === null ? "No {$station->name} station screen has polled the monitor recently (or the server cache was cleared)."
                        : "A {$station->name} station screen last polled the monitor at " . Carbon::parse($seen)->format('Y-m-d H:i:s') . '.',
                    'observed_at' => $now],
                IntegrityChecker::paperFinding($now),
            ],
        ];
    }

    /** Clear exceptions whose items have all been acknowledged or voided (only while collection is current). */
    private function clear(array $holding, string $since, string $now): int
    {
        $candidates = ExceptionCase::query()->where('code', self::CODE)->whereNull('condition_cleared_at')->whereNull('merged_into_id')
            ->whereNotIn('fingerprint', $holding === [] ? [''] : $holding)
            ->where(fn ($q) => $q->whereIn('status', ExceptionCatalogue::ACTIVE)->orWhere('last_observed_at', '>=', $since))->get();
        $cleared = 0;
        $stationMode = fn (int $sid): string => $this->settings->workflowMode($sid);
        foreach ($candidates as $ex) {
            $ids = array_map('intval', (array) ($ex->details['work_items'] ?? []));
            $items = WorkItem::query()->whereIn('id', $ids)->get();
            $lines = SourceLine::query()->whereIn('id', $items->pluck('source_line_id'))->get()->keyBy('id');
            $void = $this->voids($lines);
            $open = $items->filter(fn ($w) => $w->status === 'pending' && ! in_array($void[$w->source_line_id]['state'] ?? 'unavailable', ['full', 'bill_void'], true));
            if ($open->isNotEmpty() && $open->every(fn (WorkItem $w) => $w->observationOnly($stationMode))) {
                $this->recorder->conditionCleared($ex, $now, 'The station is in observation only: no acknowledgement is expected for these items.');
                $cleared++;
                continue;
            }
            if ($open->isNotEmpty()) {
                continue;
            }
            $acked = $items->where('status', 'acknowledged')->sortBy('acknowledged_at');
            $lastAck = $acked->last();
            $who = $lastAck ? StaffUser::query()->whereKey($lastAck->acknowledged_by)->value('name') : null;
            $why = $lastAck
                ? sprintf('Acknowledged at the station by %s at %s, %s after display eligibility.', $who ?? 'staff #' . $lastAck->acknowledged_by,
                    $lastAck->acknowledged_at->format('H:i:s'), ExceptionRecorder::duration((int) Carbon::parse($ex->details['eligible_at'] ?? $now)->diffInSeconds($lastAck->acknowledged_at, true)))
                : 'Every item was voided in Quinos.';
            $this->recorder->conditionCleared($ex, $now, $why);
            $cleared++;
        }

        return $cleared;
    }

    /** @return array<int, array<string, mixed>> source line id => void state */
    private function voids(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }
        $links = LineLink::query()->whereIn('source_line_id', $lines->keys())->where('state', '!=', 'rejected')->where('link_kind', 'item')
            ->get(['source_line_id', 'sales_line_snapshot_id'])->keyBy('source_line_id');
        $sales = SalesLineSnapshot::query()->whereIn('id', $links->pluck('sales_line_snapshot_id'))->get()->keyBy('id');
        $orderBills = SourceOrder::query()->whereIn('id', $lines->pluck('source_order_id')->filter()->unique())->pluck('quinos_sales_id_at_send', 'id');
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $sales->pluck('quinos_sales_id')->merge($orderBills->values())->filter()->unique())->get()->keyBy('quinos_sales_id');
        $out = [];
        foreach ($lines as $l) {
            $link = $links->get($l->id);
            $s = $link ? $sales->get($link->sales_line_snapshot_id) : null;
            $bill = $bills->get($s?->quinos_sales_id ?? $orderBills[$l->source_order_id] ?? 0);
            $out[$l->id] = MonitorFeed::voidState($l, $s, $bill, $link !== null);
        }

        return $out;
    }
}
