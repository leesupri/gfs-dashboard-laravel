<?php

namespace App\Services\Kitchen\Analytics;

use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Expo\LogicalItems;
use App\Services\Kitchen\Monitor\Quantity;
use App\Services\Kitchen\Monitor\SourceEvidence;
use App\Services\Kitchen\Support\KitchenSchema;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only facts for kitchen analytics, built from the LOCAL kitchen tables only (analytics-architecture.md, section 3).
 * Nothing here queries Quinos, writes, locks or caches; a fixed number of queries per chunk of sends.
 *
 * One fact per logical item (a customer-facing kitchen line, LogicalItems: the same rule as the Expo), with:
 *  - its send (bill at send, Quinos send time, first observation, whether it was observed late);
 *  - its quantities in THOUSANDTHS (integers): sent, active (SourceEvidence::activeQuantity, the rule the station
 *    screens use: sent less confirmed voids, 0 for a voided bill), cancelled;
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
 *
 * Phase 6C.1A: plain rows (no model hydration), selected columns, links indexed once per chunk and integer quantities.
 * The facts are identical to the Phase 6C.1 calculation (phase6c1a-implementation.md, reconciliation).
 */
final class AnalyticsDataset
{
    /** Service events that move quantities, and the counter each one moves. */
    private const COUNTER_OF = ['collected' => 'collected', 'served' => 'served', 'handed_over' => 'served', 'served_direct' => 'direct',
        'returned' => 'returned', 'return_released' => 'released', 'return_withdrawn' => 'withdrawn'];

    private const WORK_ITEM_COLUMNS = ['id', 'source_line_id', 'source_order_id', 'station_key', 'assignment', 'status', 'workflow_mode', 'coord_role',
        'service_mode', 'eligible_at', 'timing_basis', 'acknowledged_at', 'prep_started_at', 'first_ready_at', 'ready_at', 'qty_started', 'qty_ready',
        'cancel_notice', 'needs_review'];

    private const ZERO = ['collected' => 0, 'served' => 0, 'direct' => 0, 'returned' => 0, 'released' => 0, 'withdrawn' => 0];

    public function __construct(private readonly int $chunkSize = 500)
    {
    }

    public function db(): Connection
    {
        return DB::connection((string) config('kitchen.app_connection', 'mysql'));
    }

    /**
     * The cohort's sends, in chunks: by Quinos send time (cohort basis), or by the Quinos business date of the bill at
     * send as recorded at asOf (business basis). Only sends observed by asOf.
     *
     * @param list<int>|null $scope station ids the viewer may see (null: every station)
     * @return Generator<int, array{sends: list<array<string, mixed>>, items: list<array<string, mixed>>, followers: ?int, void_lines: ?int, counter_mismatches: int}>
     *     each send also carries its own follower and void-send line counts and (business basis) its business date
     */
    public function cohort(AnalyticsWindow $w, ?array $scope = null, ?AnalyticsFilter $filter = null): Generator
    {
        $db = $this->db();
        $filter ??= AnalyticsFilter::none();
        $business = $w->basis === AnalyticsWindow::BUSINESS ? $this->businessSends($w, $filter) : null;
        $ids = $business !== null ? array_keys($business) : $this->cohortIds($w, $filter);
        foreach (array_chunk($ids, max(1, $this->chunkSize)) as $chunk) {
            $orders = $db->table('kitchen_source_orders')->whereIn('id', $chunk)->orderBy('id')
                ->get(['id', 'quinos_sales_id_at_send', 'source_created_at', 'first_seen_at', 'observed_late'])->all();
            yield $this->build($orders, $w, $scope, $business, $filter);
        }
    }

    /** @return list<int> the cohort's send ids, ascending */
    public function cohortIds(AnalyticsWindow $w, ?AnalyticsFilter $filter = null): array
    {
        if ($w->basis === AnalyticsWindow::BUSINESS) {
            return array_keys($this->businessSends($w, $filter ?? AnalyticsFilter::none()));
        }
        $q = $this->db()->table('kitchen_source_orders')->where('source_created_at', '>=', $w->fromString())
            ->where('source_created_at', '<', $w->toString())->where('first_seen_at', '<=', $w->asOfString());

        return array_map('intval', $this->orderTypes($q, $filter, 'type')->orderBy('id')->pluck('id')->all());
    }

    /** Sends with no Quinos send time first observed in the window: they cannot be dated by send, so they are counted, never placed. */
    public function undatedSends(AnalyticsWindow $w, ?AnalyticsFilter $filter = null): int
    {
        $q = $this->db()->table('kitchen_source_orders')->whereNull('source_created_at')->where('first_seen_at', '>=', $w->fromString())
            ->where('first_seen_at', '<', $w->toString())->where('first_seen_at', '<=', $w->asOfString());

        return $this->orderTypes($q, $filter, 'type')->count();
    }

    /** A counted requirement (not ignored, not an observer at a real station) at a station of the scope. */
    private function atStations($q, array $scope)
    {
        return $q->selectRaw('1')->whereIn('wi.station_key', $scope === [] ? [-1] : $scope)->where('wi.assignment', '!=', 'ignored')
            ->where(fn ($r) => $r->whereNull('wi.coord_role')->orWhere('wi.coord_role', '!=', 'observer'));
    }

    /**
     * The order types Quinos recorded on the sends of the window (send date), for a filter's choices. An empty type is
     * returned as AnalyticsFilter::NOT_RECORDED.
     *
     * @return list<string>
     */
    public function orderTypesSeen(AnalyticsWindow $w, ?array $scope = null): array
    {
        $q = $this->db()->table('kitchen_source_orders as o')->where('o.source_created_at', '>=', $w->fromString())->where('o.source_created_at', '<', $w->toString());
        if ($scope !== null) {
            $q->whereExists(fn ($e) => $this->atStations($e->from('kitchen_work_items as wi')->whereColumn('wi.source_order_id', 'o.id'), $scope));
        }
        $types = $q->distinct()->pluck('o.type')->all();
        $out = [];
        foreach ($types as $t) {
            $t = trim((string) $t);
            $out[$t === '' ? AnalyticsFilter::NOT_RECORDED : $t] = true;
        }
        $out = array_keys($out);
        sort($out);

        return $out;
    }

    /**
     * The departments and categories of the items sent in the window, for a filter's choices (linked sales lines only).
     * With a station scope: only items with a counted requirement at a station of the scope (a choice never names what
     * only another station prepared).
     *
     * @param list<int>|null $scope
     * @return array{departments: list<string>, categories: array<int, string>} category id => name as snapshotted
     */
    public function itemGroupsSeen(AnalyticsWindow $w, ?array $scope = null): array
    {
        $db = $this->db();
        // From the sends of the window (their send-time index) to their lines, links and sales lines: a join written from
        // the sales lines side was planned as a scan of every link (Phase 6C.2 benchmark, 0.2-0.5 s whatever the range).
        $q = $db->table('kitchen_source_lines as l')->join('kitchen_line_links as k', 'k.source_line_id', '=', 'l.id')
            ->join('kitchen_sales_line_snapshots as s', 's.id', '=', 'k.sales_line_snapshot_id')
            ->whereIn('l.source_order_id', fn ($o) => $o->select('id')->from('kitchen_source_orders')
                ->where('source_created_at', '>=', $w->fromString())->where('source_created_at', '<', $w->toString()))
            ->where('k.link_kind', 'item')->where('k.state', '!=', 'rejected')
            ->leftJoin('kitchen_item_routing_snapshots as r', 'r.id', '=', 's.routing_snapshot_id');
        if ($scope !== null) {
            $q->whereExists(fn ($e) => $this->atStations($e->from('kitchen_work_items as wi')->whereColumn('wi.source_line_id', 'l.id'), $scope));
        }
        $rows = $q->distinct()->get(['s.department', 'r.category_id'])->all();
        $departments = [];
        $categoryIds = [];
        foreach ($rows as $r) {
            // Phase 6D reliability (P8): only a genuine recorded department is a choice (Quinos writes a transfer remark,
            // with the employee's name, into this column on some partial transfers)
            if (($dep = \App\Services\Kitchen\Privacy\QuinosText::genuineDepartment($r->department)) !== null) {
                $departments[$dep] = true;
            }
            if ($r->category_id !== null) {
                $categoryIds[(int) $r->category_id] = true;
            }
        }
        $departments = array_keys($departments);
        sort($departments);
        $categories = [];
        if ($categoryIds !== []) {
            // The name each category had most recently (configuration history: kitchen_category_snapshots).
            foreach ($db->table('kitchen_category_snapshots')->whereIn('quinos_category_id', array_keys($categoryIds))->orderBy('observed_from')
                ->get(['quinos_category_id', 'name']) as $c) {
                $categories[(int) $c->quinos_category_id] = trim((string) $c->name) !== '' ? trim((string) $c->name) : 'Category ' . (int) $c->quinos_category_id;
            }
            foreach (array_keys($categoryIds) as $id) {
                $categories[$id] ??= 'Category ' . $id;
            }
            asort($categories);
        }

        return ['departments' => $departments, 'categories' => $categories];
    }

    /** The order-type part of a filter, on a query of kitchen_source_orders (column $col). */
    private function orderTypes($q, ?AnalyticsFilter $filter, string $col)
    {
        $types = $filter?->orderTypes;
        if ($types === null) {
            return $q;
        }
        $named = array_values(array_filter($types, static fn ($t) => $t !== AnalyticsFilter::NOT_RECORDED));
        $none = in_array(AnalyticsFilter::NOT_RECORDED, $types, true);

        return $q->where(function ($w) use ($named, $none, $col) {
            if ($named !== []) {
                $w->whereIn($col, $named);
            }
            if ($none) {
                $w->orWhereNull($col)->orWhere($col, '');
            }
            if ($named === [] && ! $none) {
                $w->whereRaw('1 = 0');
            }
        });
    }

    /**
     * Business basis, disclosure: sends whose Quinos send time is in the window's calendar days (00:00-24:00 WIB) but
     * whose bill at send had no Quinos business date recorded as of asOf. They are never placed on a business date; null
     * while the column does not exist yet (migration not applied).
     */
    public function sendsWithoutBusinessDate(AnalyticsWindow $w, ?AnalyticsFilter $filter = null): ?int
    {
        if (! KitchenSchema::hasBusinessDate()) {
            return null;
        }
        $asOf = $w->asOfString();
        $q = $this->db()->table('kitchen_source_orders as o')->leftJoin('kitchen_bill_snapshots as b', 'b.quinos_sales_id', '=', 'o.quinos_sales_id_at_send')
            ->where('o.source_created_at', '>=', $w->fromString())->where('o.source_created_at', '<', $w->toString())->where('o.first_seen_at', '<=', $asOf);
        $rows = $this->orderTypes($q, $filter, 'o.type')->get(['b.id as snapshot'])->all();
        $snapshots = array_values(array_unique(array_map('intval', array_filter(array_map(static fn ($r) => $r->snapshot, $rows), static fn ($v) => $v !== null))));
        $dates = $this->businessDatesAsOf($snapshots, $asOf);
        $n = 0;
        foreach ($rows as $r) {
            $n += $r->snapshot === null || ($dates[(int) $r->snapshot] ?? null) === null ? 1 : 0;
        }

        return $n;
    }

    /**
     * Sends whose bill at send had, as of asOf, a business date inside the window, with that date.
     *
     * @return array<int, string> send id => business date, ascending by send id
     */
    private function businessSends(AnalyticsWindow $w, AnalyticsFilter $filter): array
    {
        if (! KitchenSchema::hasBusinessDate()) {
            return [];
        }
        $db = $this->db();
        $asOf = $w->asOfString();
        // Candidate bills: the current date in the window, or a date in the window before a change recorded after asOf.
        $current = $db->table('kitchen_bill_snapshots')->whereBetween('source_business_date', [$w->firstDate, $w->lastDate])->pluck('id')->all();
        $changed = $db->table('kitchen_bill_history')->where('field', 'source_business_date')->where('observed_at', '>', $asOf)
            ->whereBetween('old_value', [$w->firstDate, $w->lastDate])->distinct()->pluck('bill_snapshot_id')->all();
        $candidates = array_values(array_unique(array_map('intval', array_merge($current, $changed))));
        $dates = $this->businessDatesAsOf($candidates, $asOf);
        $inWindow = array_keys(array_filter($dates, static fn ($d) => $d !== null && $d >= $w->firstDate && $d <= $w->lastDate));
        $out = [];
        foreach (array_chunk($inWindow, 1000) as $chunk) {
            $billDate = [];
            foreach ($db->table('kitchen_bill_snapshots')->whereIn('id', $chunk)->get(['id', 'quinos_sales_id']) as $b) {
                $billDate[(int) $b->quinos_sales_id] = $dates[(int) $b->id];
            }
            foreach ($this->orderTypes($db->table('kitchen_source_orders')->whereIn('quinos_sales_id_at_send', array_keys($billDate))->where('first_seen_at', '<=', $asOf), $filter, 'type')
                ->get(['id', 'quinos_sales_id_at_send']) as $o) {
                $out[(int) $o->id] = $billDate[(int) $o->quinos_sales_id_at_send];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The business date of each bill snapshot as of $asOf (null: not known then). Not known when the collector first
     * recorded it after asOf; otherwise the current value, unless a change was recorded after asOf, in which case the
     * value before the earliest such change (kitchen_bill_history keeps every change with when it was observed).
     *
     * @param list<int> $snapshotIds
     * @return array<int, ?string>
     */
    private function businessDatesAsOf(array $snapshotIds, string $asOf): array
    {
        $out = [];
        $db = $this->db();
        foreach (array_chunk($snapshotIds, 1000) as $ids) {
            $known = [];
            foreach ($db->table('kitchen_bill_snapshots')->whereIn('id', $ids)->get(['id', 'source_business_date', 'business_date_seen_at']) as $b) {
                $seen = $b->business_date_seen_at === null ? null : substr((string) $b->business_date_seen_at, 0, 19);
                $known[(int) $b->id] = $seen !== null && $seen <= $asOf;
                $out[(int) $b->id] = $known[(int) $b->id] && $b->source_business_date !== null ? substr((string) $b->source_business_date, 0, 10) : null;
            }
            $later = $db->table('kitchen_bill_history')->where('field', 'source_business_date')->whereIn('bill_snapshot_id', $ids)->where('observed_at', '>', $asOf)
                ->orderBy('observed_at')->orderBy('id')->get(['bill_snapshot_id', 'old_value']);
            $done = [];
            foreach ($later as $h) {
                $id = (int) $h->bill_snapshot_id;
                if (isset($done[$id]) || ! ($known[$id] ?? false)) {
                    continue;
                }
                $done[$id] = true;
                $out[$id] = $h->old_value === null || $h->old_value === '' ? null : substr((string) $h->old_value, 0, 10);
            }
        }

        return $out;
    }

    /**
     * @param list<object> $orders
     * @param array<int, string>|null $business send id => business date (business basis)
     */
    private function build(array $orders, AnalyticsWindow $w, ?array $scope, ?array $business = null, ?AnalyticsFilter $filter = null): array
    {
        $filter ??= AnalyticsFilter::none();
        $itemFilter = $filter->restrictsItems();
        $asOf = $w->asOfString();
        $at = static fn ($v) => $v === null ? null : (($s = substr((string) $v, 0, 19)) <= $asOf ? $s : null);
        $db = $this->db();

        $send = [];
        foreach ($orders as $o) {
            $send[(int) $o->id] = ['id' => (int) $o->id, 'bill' => (int) $o->quinos_sales_id_at_send,
                'send_at' => $o->source_created_at === null ? null : substr((string) $o->source_created_at, 0, 19),
                'first_seen_at' => $o->first_seen_at === null ? null : substr((string) $o->first_seen_at, 0, 19), 'observed_late' => (bool) $o->observed_late,
                'business_date' => $business[(int) $o->id] ?? null, 'followers' => 0, 'void_lines' => 0];
        }
        $orderIds = array_keys($send);

        $lines = $db->table('kitchen_source_lines')->whereIn('source_order_id', $orderIds)->where('first_seen_at', '<=', $asOf)->orderBy('id')
            ->get(['id', 'source_order_id', 'quinos_kitchen_order_line_id', 'quinos_parent_line_id', 'description', 'quantity_sent', 'observed_late'])->all();
        $lineIds = array_map(static fn ($l) => (int) $l->id, $lines);

        // Links indexed once for the whole chunk: the first item and the first remark link of each line (by link id).
        $itemOf = [];
        $remarkOf = [];
        $linkOf = [];
        if ($lineIds !== []) {
            foreach ($db->table('kitchen_line_links')->whereIn('source_line_id', $lineIds)->where('state', '!=', 'rejected')->whereIn('link_kind', ['item', 'remark'])
                ->orderBy('id')->get(['source_line_id', 'sales_line_snapshot_id', 'link_kind', 'confidence']) as $k) {
                $lid = (int) $k->source_line_id;
                if ($k->link_kind === 'item') {
                    $itemOf[$lid] ??= $k->sales_line_snapshot_id;
                    $linkOf[$lid] ??= $k;
                } else {
                    $remarkOf[$lid] ??= $k->sales_line_snapshot_id;
                }
            }
        }
        $sales = [];
        $salesIds = array_values(array_unique(array_map(static fn ($k) => (int) $k->sales_line_snapshot_id, $linkOf)));
        if ($salesIds !== []) {
            foreach ($db->table('kitchen_sales_line_snapshots')->whereIn('id', $salesIds)
                ->get(['id', 'quinos_sales_id', 'quinos_sales_id_first_seen', 'quinos_item_id', 'quantity', 'void_quantity', 'presence', 'terminal',
                    'department', 'routing_snapshot_id']) as $s) {
                $sales[(int) $s->id] = $s;
            }
        }
        // Category filter only: the category of each item in the routing snapshot in force at send.
        $categoryOf = [];
        if ($filter->needsCategory() && $sales !== []) {
            $routing = array_values(array_unique(array_filter(array_map(static fn ($s) => (int) $s->routing_snapshot_id, $sales))));
            foreach (array_chunk($routing, 1000) as $ids) {
                foreach ($db->table('kitchen_item_routing_snapshots')->whereIn('id', $ids)->get(['id', 'category_id']) as $r) {
                    $categoryOf[(int) $r->id] = $r->category_id === null ? null : (int) $r->category_id;
                }
            }
        }
        $billIds = [];
        foreach ($send as $s) {
            $billIds[$s['bill']] = true;
        }
        foreach ($sales as $s) {
            foreach ([$s->quinos_sales_id, $s->quinos_sales_id_first_seen] as $b) {
                if ($b) {
                    $billIds[(int) $b] = true;
                }
            }
        }
        unset($billIds[0]);
        $billVoid = [];
        if ($billIds !== []) {
            foreach ($db->table('kitchen_bill_snapshots')->whereIn('quinos_sales_id', array_keys($billIds))->get(['quinos_sales_id', 'void_check']) as $b) {
                $billVoid[(int) $b->quinos_sales_id] = (bool) $b->void_check;
            }
        }
        $work = [];
        $workIds = [];
        foreach ($db->table('kitchen_work_items')->whereIn('source_order_id', $orderIds)->orderBy('id')->get(self::WORK_ITEM_COLUMNS) as $wi) {
            $work[(int) $wi->source_line_id][] = $wi;
            $workIds[] = (int) $wi->id;
        }
        $corrected = $workIds === [] ? [] : array_flip(array_map('intval', $db->table('kitchen_work_item_events')->whereIn('work_item_id', $workIds)
            ->whereIn('event', ['corrected', 'reopened'])->where('created_at', '<=', $asOf)->distinct()->pluck('work_item_id')->all()));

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
            $send[$orderId]['void_lines'] = count($orderLines) - count($kitchenLines);
            $voidLines += $send[$orderId]['void_lines'];
            foreach (LogicalItems::partitionIndexed($kitchenLines, $itemOf, $remarkOf) as $lineId => $x) {
                $logical[$lineId] = $x['line'];
                $send[$orderId]['followers'] += count($x['children']) + count($x['instructions']);
            }
            $followers += $send[$orderId]['followers'];
        }

        $serviceLines = [];
        $events = [];
        $later = [];
        if ($logical !== []) {
            foreach ($db->table('kitchen_service_lines')->whereIn('source_line_id', array_keys($logical))
                ->get(['id', 'source_line_id', 'service_mode', 'qty_collected', 'qty_served', 'qty_direct', 'qty_returned', 'qty_released', 'qty_withdrawn', 'qty_settled_excess']) as $sl) {
                $serviceLines[(int) $sl->source_line_id] = $sl;
            }
        }
        if ($serviceLines !== []) {
            $slIds = array_map(static fn ($sl) => (int) $sl->id, $serviceLines);
            foreach ($db->table('kitchen_service_events')->whereIn('service_line_id', $slIds)->where('created_at', '<=', $asOf)->orderBy('id')
                ->get(['service_line_id', 'event', 'quantity', 'handler_basis', 'details', 'created_at']) as $e) {
                $events[(int) $e->service_line_id][] = $e;
            }
            // Lines with events after asOf: their stored counters are newer than the replay, so they are not compared.
            $later = array_flip(array_map('intval', $db->table('kitchen_service_events')->whereIn('service_line_id', $slIds)
                ->where('created_at', '>', $asOf)->distinct()->pluck('service_line_id')->all()));
        }

        $mismatches = 0;
        $facts = [];
        $scopeSet = $scope === null ? null : array_flip($scope);
        foreach ($logical as $lineId => $l) {
            $order = $send[(int) $l->source_order_id];
            $link = $linkOf[$lineId] ?? null;
            $s = $link !== null ? ($sales[(int) $link->sales_line_snapshot_id] ?? null) : null;
            $sent = Quantity::of((float) $l->quantity_sent);
            $billAtSend = $order['bill'];
            $billNow = $s !== null && $s->quinos_sales_id ? (int) $s->quinos_sales_id : $billAtSend;
            $void = $billVoid[$billNow] ?? $billVoid[$billAtSend] ?? false;
            $active = SourceEvidence::activeQuantity($sent, $s === null ? null : (float) $s->quantity, $s === null ? null : (float) $s->void_quantity, $void);
            $sentM = Quantity::milli($sent);
            $activeM = Quantity::milli($active);

            $reqs = [];
            foreach ($work[$lineId] ?? [] as $wi) {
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
            $match = true;
            $sl = $serviceLines[$lineId] ?? null;
            if ($sl !== null) {
                [$svc, $match] = $this->service($sl, $events[(int) $sl->id] ?? [], ! isset($later[(int) $sl->id]));
                $mismatches += $match ? 0 : 1;
            }
            $recordedMode = $sl->service_mode ?? null;
            foreach ($counted as $r) {
                $recordedMode ??= $r['service_mode'];
            }
            if ($itemFilter && ! $filter->matchesItem($recordedMode, $s?->department,
                $s !== null && $s->routing_snapshot_id ? ($categoryOf[(int) $s->routing_snapshot_id] ?? null) : null)) {
                $mismatches -= $match ? 0 : 1;   // not part of this cohort: its replay is not reported either
                continue;
            }

            $facts[] = [
                'line_id' => (int) $lineId, 'order_id' => $order['id'], 'bill' => $billAtSend,
                'send_at' => $order['send_at'], 'first_seen_at' => $order['first_seen_at'],
                'observed_late' => $order['observed_late'] || (bool) $l->observed_late,
                'terminal' => $s?->terminal, 'item_key' => $s !== null && $s->quinos_item_id ? 'item:' . (int) $s->quinos_item_id : 'text:' . trim((string) $l->description),
                'description' => trim((string) $l->description), 'linked' => $s !== null, 'confidence' => $link?->confidence,
                'moved' => SourceEvidence::movedState($s !== null, $s?->presence, $s === null ? null : (int) $s->quinos_sales_id,
                    $s === null || $s->quinos_sales_id_first_seen === null ? null : (int) $s->quinos_sales_id_first_seen, $link?->confidence),
                'sent_m' => $sentM, 'active_m' => $activeM, 'cancelled_m' => $sentM > $activeM ? $sentM - $activeM : 0,
                'requirements' => $reqs, 'visibility' => $visibility,
                'service_mode' => $recordedMode, 'service' => $svc, 'replay_mismatch' => ! $match,
            ];
        }

        $sends = array_values($send);
        if ($scopeSet !== null || $itemFilter) {
            $visibleSends = array_flip(array_column($facts, 'order_id'));
            $sends = array_values(array_filter($sends, static fn ($s) => isset($visibleSends[$s['id']])));
        }

        $whole = $scope === null && ! $itemFilter;

        return ['sends' => $sends, 'items' => $facts, 'followers' => $whole ? $followers : null, 'void_lines' => $whole ? $voidLines : null,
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
     * The service position replayed from the events up to asOf, in thousandths.
     *
     * @param list<object> $events
     * @return array{0: array<string, mixed>, 1: bool} [service, replay equals the stored counters (checked only when no event is after asOf)]
     */
    private function service(object $sl, array $events, bool $complete): array
    {
        $c = self::ZERO;
        $settled = 0;
        $handedOver = 0;
        $timeline = [];
        $corrected = false;
        $bases = [];
        foreach ($events as $e) {
            if (isset(self::COUNTER_OF[$e->event])) {
                $q = Quantity::milli((float) ($e->quantity ?? 0));
                $c[self::COUNTER_OF[$e->event]] += $q;
                if ($e->event === 'handed_over') {
                    $handedOver += $q;
                }
                $timeline[] = ['event' => $e->event, 'qty_m' => $q, 'at' => substr((string) $e->created_at, 0, 19)];
                $basis = (string) ($e->handler_basis ?? 'not_recorded');
                $bases[$basis] = ($bases[$basis] ?? 0) + 1;
            } elseif ($e->event === 'corrected') {
                $after = (array) (json_decode((string) $e->details, true)['after'] ?? []);
                foreach (array_keys($c) as $k) {
                    if (isset($after[$k])) {
                        $c[$k] = Quantity::milli((float) $after[$k]);
                    }
                }
                $corrected = true;
            } elseif ($e->event === 'review_resolved') {
                $excess = json_decode((string) $e->details, true)['settled']['excess'] ?? null;
                if ($excess !== null) {
                    $settled = Quantity::milli((float) $excess);
                }
            }
        }
        $stored = ['collected' => $sl->qty_collected, 'served' => $sl->qty_served, 'direct' => $sl->qty_direct,
            'returned' => $sl->qty_returned, 'released' => $sl->qty_released, 'withdrawn' => $sl->qty_withdrawn];
        $match = true;
        if ($complete) {
            foreach ($c as $k => $v) {
                if ($v !== Quantity::milli((float) $stored[$k])) {
                    $match = false;
                    break;
                }
            }
        }

        return [['mode' => $sl->service_mode, 'counters_m' => $c, 'handed_over_m' => $handedOver, 'settled_excess_m' => $settled, 'corrected' => $corrected,
            'timeline' => $timeline, 'handler_basis' => $bases], $match];
    }
}
