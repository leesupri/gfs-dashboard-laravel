<?php

namespace Tests\Support\AnalyticsReference;

use App\Services\Kitchen\Analytics\AnalyticsWindow;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Expo\LogicalItems;
use App\Services\Kitchen\Monitor\Quantity;
use App\Services\Kitchen\Monitor\SourceEvidence;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * FROZEN REFERENCE: the Phase 6C.1 implementation, kept unchanged so the optimised calculation can be compared with it
 * metric by metric (phase6c1a-implementation.md, reconciliation). Never edit except to keep it running.
 *
 * Read-only facts for kitchen analytics, built from the LOCAL kitchen tables only (analytics-architecture.md, section 3).
 * Nothing here queries Quinos, writes, locks or caches; a fixed number of queries per chunk of sends.
 *
 * One fact per logical item (a customer-facing kitchen line, LogicalItems: the same rule as the Expo), with:
 *  - its send (bill at send, Quinos send time, first observation, whether it was observed late);
 *  - its quantities: sent, active (SourceEvidence: sent less confirmed voids; 0 for a voided bill), cancelled;
 *  - its station requirements (one per work item) with the recorded workflow, timestamps and status AS OF the
 *    window's asOf (a timestamp after asOf is treated as not yet happened);
 *  - its service position, REPLAYED from the append-only service events up to asOf (a supervisor correction sets
 *    the counters to the values it recorded), so a past moment is reproduced exactly; the stored counters are
 *    compared with the replay and a difference is reported, never hidden.
 * Policies are the ones RECORDED on each work item when it was created (workflow mode, coordination role, service
 * mode). The current station configuration is never applied to old records: an unrecorded policy stays "not recorded".
 *
 * Modifier and instruction lines follow their item and are never counted; negative kitchen lines (the void sends
 * Quinos adds) are evidence, counted separately, never subtracted again.
 */
final class AnalyticsDataset
{
    /** Service events that move quantities, and the counter each one moves. */
    private const COUNTER_OF = ['collected' => 'collected', 'served' => 'served', 'handed_over' => 'served', 'served_direct' => 'direct',
        'returned' => 'returned', 'return_released' => 'released', 'return_withdrawn' => 'withdrawn'];

    private const WORK_ITEM_COLUMNS = ['id', 'source_line_id', 'source_order_id', 'station_key', 'assignment', 'status', 'workflow_mode', 'coord_role',
        'service_mode', 'eligible_at', 'timing_basis', 'acknowledged_at', 'prep_started_at', 'first_ready_at', 'ready_at', 'qty_started', 'qty_ready',
        'cancel_notice', 'needs_review'];

    public function __construct(private readonly int $chunkSize = 500)
    {
    }

    public function db(): Connection
    {
        return DB::connection((string) config('kitchen.app_connection', 'mysql'));
    }

    /**
     * Sends whose Quinos send time is in the window and that had been observed by asOf, in chunks.
     *
     * @param list<int>|null $scope station ids the viewer may see (null: every station)
     * @return Generator<int, array{sends: list<array<string, mixed>>, items: list<array<string, mixed>>, followers: int, void_lines: int, counter_mismatches: int}>
     */
    public function cohort(AnalyticsWindow $w, ?array $scope = null): Generator
    {
        $ids = SourceOrder::query()->where('source_created_at', '>=', $w->fromString())->where('source_created_at', '<', $w->toString())
            ->where('first_seen_at', '<=', $w->asOfString())->orderBy('id')->pluck('id')->all();
        foreach (array_chunk($ids, max(1, $this->chunkSize)) as $chunk) {
            yield $this->build(SourceOrder::query()->whereIn('id', $chunk)->orderBy('id')->get(), $w, $scope);
        }
    }

    /** Sends with no Quinos send time first observed in the window: they cannot be dated by send, so they are counted, never placed. */
    public function undatedSends(AnalyticsWindow $w): int
    {
        return SourceOrder::query()->whereNull('source_created_at')->where('first_seen_at', '>=', $w->fromString())->where('first_seen_at', '<', $w->toString())
            ->where('first_seen_at', '<=', $w->asOfString())->count();
    }

    /** @param Collection<int, SourceOrder> $orders */
    private function build(Collection $orders, AnalyticsWindow $w, ?array $scope): array
    {
        $asOf = $w->asOfString();
        $at = static fn ($v) => $v === null ? null : (($s = is_string($v) ? substr($v, 0, 19) : $v->format('Y-m-d H:i:s')) <= $asOf ? $s : null);
        $orderIds = $orders->pluck('id')->all();
        $db = $this->db();

        $lines = SourceLine::query()->whereIn('source_order_id', $orderIds)->where('first_seen_at', '<=', $asOf)->orderBy('id')
            ->get(['id', 'source_order_id', 'quinos_kitchen_order_line_id', 'quinos_parent_line_id', 'description', 'quantity_sent', 'observed_late'])->keyBy('id');
        $links = $lines->isEmpty() ? collect() : LineLink::query()->whereIn('source_line_id', $lines->keys())->where('state', '!=', 'rejected')
            ->whereIn('link_kind', ['item', 'remark'])->get(['source_line_id', 'sales_line_snapshot_id', 'link_kind', 'confidence'])->groupBy('source_line_id');
        $itemLinks = $links->map(fn ($g) => $g->firstWhere('link_kind', 'item'))->filter();
        $sales = $itemLinks->isEmpty() ? collect() : SalesLineSnapshot::query()->whereIn('id', $itemLinks->pluck('sales_line_snapshot_id')->unique()->values())
            ->get(['id', 'quinos_sales_id', 'quinos_sales_id_first_seen', 'quinos_item_id', 'quantity', 'void_quantity', 'void_reason', 'presence', 'terminal'])->keyBy('id');
        $billIds = $orders->pluck('quinos_sales_id_at_send')->merge($sales->pluck('quinos_sales_id'))->merge($sales->pluck('quinos_sales_id_first_seen'))->filter()->unique()->values();
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $billIds)->get(['quinos_sales_id', 'table_name', 'void_check', 'void_reason', 'closed'])->keyBy('quinos_sales_id');
        $items = $db->table('kitchen_work_items')->whereIn('source_order_id', $orderIds)->orderBy('id')->get(self::WORK_ITEM_COLUMNS)->groupBy('source_line_id');
        $workIds = $items->flatten(1)->pluck('id')->all();
        $corrected = $workIds === [] ? [] : array_flip($db->table('kitchen_work_item_events')->whereIn('work_item_id', $workIds)
            ->whereIn('event', ['corrected', 'reopened'])->where('created_at', '<=', $asOf)->distinct()->pluck('work_item_id')->map(fn ($v) => (int) $v)->all());

        // Logical items per send (the Expo rule); everything else follows an item or is a void send.
        $bySend = [];
        foreach ($lines as $l) {
            $bySend[(int) $l->source_order_id][] = $l;
        }
        $logical = [];
        $followers = 0;
        $voidLines = 0;
        foreach ($bySend as $orderId => $orderLines) {
            $kitchenLines = array_values(array_filter($orderLines, static fn ($l) => $l->quantity_sent === null || (float) $l->quantity_sent > 0));
            $voidLines += count($orderLines) - count($kitchenLines);
            foreach (LogicalItems::partition($kitchenLines, $links) as $lineId => $x) {
                $logical[$lineId] = $x['line'];
                $followers += count($x['children']) + count($x['instructions']);
            }
        }

        $serviceLines = $logical === [] ? collect() : $db->table('kitchen_service_lines')->whereIn('source_line_id', array_keys($logical))
            ->get(['id', 'source_line_id', 'service_mode', 'qty_collected', 'qty_served', 'qty_direct', 'qty_returned', 'qty_released', 'qty_withdrawn', 'qty_settled_excess'])
            ->keyBy('source_line_id');
        $events = $serviceLines->isEmpty() ? collect() : $db->table('kitchen_service_events')->whereIn('service_line_id', $serviceLines->pluck('id'))
            ->where('created_at', '<=', $asOf)->orderBy('id')->get(['service_line_id', 'event', 'quantity', 'handler_basis', 'details', 'created_at'])->groupBy('service_line_id');
        // Lines with events after asOf: their stored counters are newer than the replay, so they are not compared.
        $later = $serviceLines->isEmpty() ? [] : array_flip($db->table('kitchen_service_events')->whereIn('service_line_id', $serviceLines->pluck('id'))
            ->where('created_at', '>', $asOf)->distinct()->pluck('service_line_id')->map(fn ($v) => (int) $v)->all());
        $ordersById = $orders->keyBy('id');

        // The sends as stored (raw strings: no date object per read).
        $send = [];
        foreach ($orders as $o) {
            $raw = static fn (string $k) => ($v = $o->getRawOriginal($k)) === null ? null : substr((string) $v, 0, 19);
            $send[$o->id] = ['id' => (int) $o->id, 'bill' => (int) $o->quinos_sales_id_at_send, 'send_at' => $raw('source_created_at'),
                'first_seen_at' => $raw('first_seen_at'), 'observed_late' => (bool) $o->getRawOriginal('observed_late')];
        }
        $mismatches = 0;
        $facts = [];
        $scopeSet = $scope === null ? null : array_flip($scope);
        foreach ($logical as $lineId => $l) {
            $order = $ordersById->get($l->source_order_id);
            $link = $itemLinks->get($lineId);
            $s = $link ? $sales->get($link->sales_line_snapshot_id) : null;
            $ev = SourceEvidence::one($l, $s, $link?->confidence, $bills, (int) $order->quinos_sales_id_at_send);

            $reqs = [];
            foreach ($items->get($lineId, collect()) as $wi) {
                $reqs[] = $this->requirement($wi, $at, isset($corrected[(int) $wi->id]));
            }
            $counted = array_values(array_filter($reqs, static fn ($r) => $r['counted']));
            $visibility = 'full';
            if ($scopeSet !== null) {
                $seen = array_filter($counted, static fn ($r) => isset($scopeSet[$r['station_key']]));
                $visibility = $counted === [] || $seen === [] ? 'none' : (count($seen) === count($counted) ? 'full' : 'partial');
                if ($visibility === 'none') {
                    continue;   // not described at all: not even that it exists
                }
                foreach ($reqs as &$r) {
                    $r['visible'] = isset($scopeSet[$r['station_key']]);
                }
                unset($r);
            }

            $svc = null;
            if (($sl = $serviceLines->get($lineId)) !== null) {
                [$svc, $match] = $this->service($sl, $events->get($sl->id, collect()), ! isset($later[(int) $sl->id]));
                $mismatches += $match ? 0 : 1;
            }
            $recordedMode = $sl->service_mode ?? null;
            foreach ($counted as $r) {
                $recordedMode ??= $r['service_mode'];
            }

            $facts[] = [
                'line_id' => (int) $lineId, 'order_id' => (int) $order->id, 'bill' => (int) $order->quinos_sales_id_at_send,
                'send_at' => $send[$order->id]['send_at'], 'first_seen_at' => $send[$order->id]['first_seen_at'],
                'observed_late' => $send[$order->id]['observed_late'] || (bool) $l->observed_late,
                'terminal' => $s?->terminal, 'item_key' => $s?->quinos_item_id ? 'item:' . (int) $s->quinos_item_id : 'text:' . trim((string) $l->description),
                'description' => trim((string) $l->description), 'linked' => $s !== null, 'confidence' => $link?->confidence,
                'moved' => $ev['moved']['state'],
                'sent' => Quantity::of((float) $l->quantity_sent), 'active' => (float) $ev['active'],
                'cancelled' => Quantity::milli($ev['sent']) > Quantity::milli($ev['active']) ? Quantity::sub($ev['sent'], $ev['active']) : 0.0,
                'requirements' => $reqs, 'visibility' => $visibility,
                'service_mode' => $recordedMode, 'service' => $svc,
            ];
        }

        $sends = array_values($send);
        if ($scopeSet !== null) {
            $visibleSends = array_flip(array_column($facts, 'order_id'));
            $sends = array_values(array_filter($sends, static fn ($s) => isset($visibleSends[$s['id']])));
        }

        return ['sends' => $sends, 'items' => $facts, 'followers' => $scope === null ? $followers : null, 'void_lines' => $scope === null ? $voidLines : null,
            'counter_mismatches' => $mismatches];
    }

    /** One station requirement (work item) with its recorded policy and its timestamps as of asOf. */
    private function requirement(object $wi, callable $at, bool $corrected): array
    {
        $ack = $at($wi->acknowledged_at);
        $prep = $at($wi->prep_started_at);
        $first = $at($wi->first_ready_at);
        $ready = $at($wi->ready_at);
        $status = match (true) {
            $ready !== null => 'ready',
            $prep !== null => 'preparing',
            $ack !== null => 'acknowledged',
            default => 'pending',
        };
        $stationKey = (int) $wi->station_key;
        $counted = $wi->assignment !== 'ignored' && ! ($stationKey > 0 && $wi->coord_role === WorkItem::ROLE_OBSERVER);

        return [
            'work_item_id' => (int) $wi->id, 'station_key' => $stationKey, 'assignment' => $wi->assignment,
            'counted' => $counted, 'excluded' => $counted ? null : ($wi->assignment === 'ignored' ? 'ignored' : 'observer'),
            'role' => $wi->coord_role,                                    // null: not recorded (work created before Phase 6A)
            'mode' => $wi->workflow_mode,                                 // preparation | acknowledgement | null (not recorded)
            'tracked' => $wi->workflow_mode === WorkItem::MODE_PREPARATION || $prep !== null,
            'service_mode' => $wi->service_mode,
            'status' => $status,
            'eligible_at' => $wi->eligible_at === null ? null : substr((string) $wi->eligible_at, 0, 19), 'timing_basis' => $wi->timing_basis,
            'acknowledged_at' => $ack, 'prep_started_at' => $prep, 'first_ready_at' => $first, 'ready_at' => $ready,
            'qty_ready' => (float) $wi->qty_ready, 'cancel_notice' => $wi->cancel_notice, 'needs_review' => (bool) $wi->needs_review,
            'corrected' => $corrected, 'visible' => true,
        ];
    }

    /**
     * The service position replayed from the events up to asOf.
     *
     * @return array{0: array<string, mixed>, 1: bool} [service, replay equals the stored counters (checked only when no event is after asOf)]
     */
    private function service(object $sl, Collection $events, bool $complete): array
    {
        $c = ['collected' => 0.0, 'served' => 0.0, 'direct' => 0.0, 'returned' => 0.0, 'released' => 0.0, 'withdrawn' => 0.0];
        $settled = 0.0;
        $handedOver = 0.0;
        $timeline = [];
        $corrected = false;
        $bases = [];
        foreach ($events as $e) {
            $q = (float) ($e->quantity ?? 0);
            if (isset(self::COUNTER_OF[$e->event])) {
                $c[self::COUNTER_OF[$e->event]] = Quantity::add($c[self::COUNTER_OF[$e->event]], $q);
                if ($e->event === 'handed_over') {
                    $handedOver = Quantity::add($handedOver, $q);
                }
                $timeline[] = ['event' => $e->event, 'qty' => $q, 'at' => substr((string) $e->created_at, 0, 19)];
                $basis = (string) ($e->handler_basis ?? 'not_recorded');
                $bases[$basis] = ($bases[$basis] ?? 0) + 1;
            } elseif ($e->event === 'corrected') {
                $after = (array) (json_decode((string) $e->details, true)['after'] ?? []);
                foreach (array_keys($c) as $k) {
                    if (isset($after[$k])) {
                        $c[$k] = Quantity::of((float) $after[$k]);
                    }
                }
                $corrected = true;
            } elseif ($e->event === 'review_resolved') {
                $excess = json_decode((string) $e->details, true)['settled']['excess'] ?? null;
                if ($excess !== null) {
                    $settled = Quantity::of((float) $excess);
                }
            }
        }
        $stored = ['collected' => (float) $sl->qty_collected, 'served' => (float) $sl->qty_served, 'direct' => (float) $sl->qty_direct,
            'returned' => (float) $sl->qty_returned, 'released' => (float) $sl->qty_released, 'withdrawn' => (float) $sl->qty_withdrawn];
        $match = ! $complete || array_filter(array_keys($c), static fn ($k) => Quantity::cmp($c[$k], $stored[$k]) !== 0) === [];

        return [['mode' => $sl->service_mode, 'counters' => $c, 'handed_over' => $handedOver, 'settled_excess' => $settled, 'corrected' => $corrected,
            'timeline' => $timeline, 'handler_basis' => $bases], $match];
    }
}
