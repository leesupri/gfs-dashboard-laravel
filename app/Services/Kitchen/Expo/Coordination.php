<?php

namespace App\Services\Kitchen\Expo;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\Quantity;
use App\Services\Kitchen\Monitor\Readiness;
use App\Services\Kitchen\Monitor\SourceEvidence;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Routing\NoPreparationPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Expo coordination, DERIVED at read time from the station work items (phase6a-implementation.md,
 * sections 3-5). There is no second preparation workflow and nothing here writes: readiness is
 * recomputed from station progress on every call, so it cannot drift from what the stations recorded.
 * Application database only (local snapshots); a fixed number of queries for any number of sends.
 *
 * Identities are kept apart: the send (one Quinos kitchen order, the unit Quinos creates per save of
 * new lines) belongs to its ORIGINAL bill (quinos_sales_id_at_send); the current bill and table come
 * from the collected evidence; a logical item is ONE top-level source kitchen line, counted once
 * however many stations it is placed at; each station work item is a requirement of that item.
 * Modifier lines and remark lines follow their item and are never counted. Unrelated sends are never
 * combined because they share a table.
 *
 * Release groups partition a send's items:
 *  - scheduled    items Quinos delays on purpose (item prepTime: a display delay at send); grouped by
 *                 their delay, released on their own, their elapsed time starting at their own
 *                 eligibility (a delayed dessert never makes the main group overdue);
 *  - independent  items whose every preparing station releases independently (expo.release_independently);
 *  - together     everything else in the send.
 * No station names, categories or courses are assumed; the policies come from settings recorded on
 * each work item when it was created.
 *
 * Requirement (one work item) states: excluded (cancelled and resolved, no-preparation rule, every
 * printer Ignore, expo/pass station), cancel_pending (cancellation not confirmed at the station),
 * review (no station, source review, uncertain bill movement), unavailable (station inactive),
 * hidden (station outside the viewer's scope), scheduled, waiting, acknowledged, preparing, partial,
 * ready, not_tracked (acknowledgement-only, check at the pass), complete_ack (acknowledgement-only,
 * configured to complete the station's responsibility: never food readiness). An item still open at
 * the station counts as ready only when every remaining portion is recorded ready after a quantity
 * reduction (the cancelled portions were never made); the same record without a reduction is a review.
 *
 * A group is Ready for collection only when every counted item is ready (or complete by configured
 * acknowledgement). Anything unknown, unconfirmed or hidden keeps it incomplete; a group whose
 * items are all cancelled or excluded is never Ready.
 */
final class Coordination
{
    /** Group states, most urgent first (also the sort order on the screens). */
    public const GROUP_STATES = ['needs_review', 'cancellation_pending', 'restricted', 'awaiting_confirmation', 'partial', 'check_at_pass', 'ready_unverified', 'ready',
        'preparing', 'waiting', 'scheduled', 'all_excluded'];

    public const GROUP_LABELS = [
        'needs_review' => 'Needs review', 'cancellation_pending' => 'Cancellation to confirm', 'restricted' => 'Partial view',
        'awaiting_confirmation' => 'Station to confirm Ready', 'partial' => 'Partly ready', 'check_at_pass' => 'Ready at tracked stations',
        'ready_unverified' => 'Ready at stations: not verified (collection stale)', 'ready' => 'Ready for collection',
        'preparing' => 'In preparation', 'waiting' => 'Waiting', 'scheduled' => 'Scheduled', 'all_excluded' => 'Nothing to collect',
    ];

    /**
     * Phase 6E.1 (RM-01): an all-excluded group with an observation-only (or information-only) item. The food may still
     * be made and taken; the portal records no workflow for it, so it is neither "Nothing to collect" nor cancelled.
     */
    public const OBSERVATION_GROUP_LABEL = 'Observation only: preparation not tracked';

    public const REQUIREMENT_LABELS = [
        'excluded' => 'Not counted', 'cancel_pending' => 'Cancellation not confirmed', 'review' => 'Needs review', 'unavailable' => 'Station inactive',
        'hidden' => 'Not in your view', 'scheduled' => 'Scheduled', 'waiting' => 'Waiting', 'acknowledged' => 'Acknowledged', 'preparing' => 'Preparing',
        'partial' => 'Partly ready', 'ready' => 'Ready', 'quantity_reached' => 'Required quantity ready: station to confirm',
        'not_tracked' => 'Acknowledged, preparation not tracked: check at the pass',
        'complete_ack' => 'Acknowledged: station responsibility complete (preparation not tracked)',
    ];

    public const EXCLUSION_LABELS = [
        'cancelled' => 'Cancelled', 'no_preparation' => 'No preparation (rule)', 'ignored' => 'Every printer set to Ignore or legacy', 'observer' => 'Expo or pass station (sees, does not prepare)',
        'observation' => 'Station in observation only (no workflow recorded)',
        'information' => 'Information only at this station (shown, never prepared here)',
    ];

    /** Exception codes meaning a sales line has no kitchen record: an order with one open is never declared complete. */
    public const MISSING_RECORD_CODES = ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_GROUP_SHORT'];

    /** Requirement states that hold the group as incomplete whatever the rest is. */
    private const BLOCKING = ['cancel_pending', 'review', 'unavailable', 'hidden'];

    public function __construct(private readonly KitchenSettings $settings)
    {
    }

    /**
     * Sends on the main Expo board: open work in the monitor window, work completed (ready, acknowledged)
     * since the historical display boundary, and cancellations seen within the cancelled window.
     * Leaving the board is never collection or service: completed work older than the boundary is
     * listed by outstandingSends() until the monitor window ends. Application database only.
     *
     * @return list<int> source order ids
     */
    public function activeSends(string $now): array
    {
        [$windowStart, $boundary, $cancelStart] = $this->bounds($now);

        return WorkItem::query()->whereNotNull('source_order_id')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', 'pending')->where('eligible_at', '>=', $windowStart)
                    ->where(fn ($q) => $q->whereNull('cancel_notice')->orWhere('cancel_notice', 'required')))
                ->orWhere(fn ($q) => $q->where('status', 'preparing')->where('eligible_at', '>=', $windowStart))
                ->orWhere(fn ($q) => $q->where('status', 'acknowledged')->where('eligible_at', '>=', $windowStart)
                    ->where(fn ($q) => $q->where('workflow_mode', WorkItem::MODE_PREPARATION)->orWhereNull('workflow_mode')->orWhere('acknowledged_at', '>=', $boundary)))
                ->orWhere(fn ($q) => $q->where('cancel_notice', 'required')->where('eligible_at', '>=', $windowStart))
                ->orWhere('ready_at', '>=', $boundary)
                ->orWhere('cancel_observed_at', '>=', $cancelStart)
                ->orWhere('cancel_ack_at', '>=', $cancelStart))
            ->distinct()->orderBy('source_order_id')->pluck('source_order_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Sends with completed (ready or acknowledged) work in the monitor window that is older than the
     * display boundary and so no longer on the main board. Collection is not recorded before Phase 6B,
     * so this work is still outstanding as far as the portal knows: the Outstanding view lists it.
     *
     * @param list<int> $exclude sends already on the main board
     * @param list<int>|null $visible station ids in the viewer's scope (null = every station)
     * @return list<int> source order ids
     */
    public function outstandingSends(string $now, array $exclude = [], ?array $visible = null): array
    {
        [$windowStart, $boundary] = $this->bounds($now);
        $ids = WorkItem::query()->whereNotNull('source_order_id')->where('eligible_at', '>=', $windowStart)
            ->when($visible !== null, fn ($q) => $q->whereIn('station_key', $visible === [] ? [-1] : $visible))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'ready')->where('ready_at', '<', $boundary))
                ->orWhere(fn ($q) => $q->where('status', 'acknowledged')->where('acknowledged_at', '<', $boundary)))
            ->distinct()->orderBy('source_order_id')->pluck('source_order_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_diff($ids, $exclude));
    }

    /** @return array{0: string, 1: string, 2: string} monitor window start, display boundary, cancelled-visible start */
    private function bounds(string $now): array
    {
        $nowC = Carbon::parse($now);
        $f = static fn (Carbon $c) => $c->format('Y-m-d H:i:s');

        return [
            $f($nowC->copy()->subHours($this->settings->get('monitor.window_hours'))),
            $f($nowC->copy()->subMinutes($this->settings->get('expo.display_boundary_minutes'))),
            $f($nowC->copy()->subMinutes($this->settings->get('expo.cancelled_visible_minutes'))),
        ];
    }

    /**
     * Coordination groups of the given sends.
     *
     * @param list<int> $orderIds source order ids
     * @param list<int>|null $visible station ids the viewer may see in detail (null = every station)
     * @param array{exceptions?: bool, recovery?: bool, links?: array<string, bool>} $opt
     * @return list<array<string, mixed>>
     */
    public function groups(array $orderIds, string $now, ?array $visible = null, array $opt = []): array
    {
        if ($orderIds === []) {
            return [];
        }
        $nowC = Carbon::parse($now);
        $visibleSet = $visible === null ? null : array_flip($visible);
        $orders = SourceOrder::query()->whereIn('id', $orderIds)->get()->keyBy('id');
        $items = WorkItem::query()->whereIn('source_order_id', $orders->keys())->orderBy('id')->get();
        $lines = SourceLine::query()->whereIn('id', $items->pluck('source_line_id')->unique())->get()->keyBy('id');
        $links = LineLink::query()->whereIn('source_line_id', $lines->keys())->where('state', '!=', 'rejected')->whereIn('link_kind', ['item', 'remark'])
            ->get(['source_line_id', 'sales_line_snapshot_id', 'link_kind', 'confidence'])->groupBy('source_line_id');
        $sales = SalesLineSnapshot::query()->whereIn('id', $links->flatten()->pluck('sales_line_snapshot_id')->unique())->get()->keyBy('id');
        $billIds = $orders->pluck('quinos_sales_id_at_send')->merge($sales->pluck('quinos_sales_id'))->merge($sales->pluck('quinos_sales_id_first_seen'))->filter()->unique()->values();
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $billIds)->get(['quinos_sales_id', 'table_name', 'void_check', 'void_reason', 'closed', 'closed_seen_at'])->keyBy('quinos_sales_id');
        $sends = SourceOrder::query()->whereIn('quinos_sales_id_at_send', $orders->pluck('quinos_sales_id_at_send')->unique())
            ->orderBy('source_created_at')->orderBy('id')->get(['id', 'quinos_sales_id_at_send', 'source_created_at'])->groupBy('quinos_sales_id_at_send');
        $missing = $this->missingRecords($sends, $billIds->all());
        $stations = Station::query()->get(['id', 'code', 'name', 'kind', 'status'])->keyBy('id');
        $policy = NoPreparationPolicy::load();
        $itemIds = $sales->pluck('quinos_item_id')->filter()->unique()->values();
        $categories = $itemIds->isEmpty() ? collect() : ItemRoutingSnapshot::query()->whereIn('quinos_item_id', $itemIds)->whereNull('observed_to')->pluck('category_id', 'quinos_item_id');
        $openExceptions = ($opt['exceptions'] ?? false) ? \App\Models\Kitchen\ExceptionCase::query()->whereIn('quinos_sales_id', $billIds)
            ->whereIn('status', ['open', 'investigating', 'confirmed'])->whereNull('merged_into_id')
            ->selectRaw('quinos_sales_id, count(*) as n')->groupBy('quinos_sales_id')->pluck('n', 'quinos_sales_id') : collect();
        $recovery = ($opt['recovery'] ?? false) ? \App\Services\Kitchen\Recovery\RecoverySummary::forWorkItems($items->pluck('id')->all()) : [];

        // The station's policy now (for work created before policies were recorded: labelled "not recorded").
        $current = [];
        $currentPolicy = function (int $sid) use (&$current, $stations): array {
            if (! isset($current[$sid])) {
                $p = WorkItemBuilder::coordinationAtCreation($this->settings, $sid, $stations->get($sid)?->kind);
                $current[$sid] = ['role' => $p['coord_role'], 'release' => $p['release_mode'], 'ack_completes' => $p['ack_completes']];
            }

            return $current[$sid];
        };
        $tracks = [];
        $stationTracks = function (int $sid) use (&$tracks): string {
            return $tracks[$sid] ??= $this->settings->workflowMode($sid);
        };

        // ── Requirements (work items) ─────────────────────────────────────────────
        $reqs = [];
        $lineEv = [];
        foreach ($items as $w) {
            $l = $lines->get($w->source_line_id);
            if ($l === null) {
                continue;
            }
            $order = $orders->get($w->source_order_id);
            $itemLink = $links->get($l->id)?->firstWhere('link_kind', 'item');
            $s = $itemLink ? $sales->get($itemLink->sales_line_snapshot_id) : null;
            $ev = $lineEv[$l->id] ??= SourceEvidence::one($l, $s, $itemLink?->confidence, $bills, (int) ($order?->quinos_sales_id_at_send ?? 0));
            $itemId = $s?->quinos_item_id ? (int) $s->quinos_item_id : null;
            $noPrep = $policy->excludedBy($itemId, $itemId !== null && isset($categories[$itemId]) ? (int) $categories[$itemId] : null, $l->description);
            $reqs[$w->id] = $this->requirement($w, $ev, $w->resolveCoordination($currentPolicy), $w->resolveMode($stationTracks), $stations->get($w->station_key),
                $noPrep !== null, $visibleSet, $nowC, $recovery[$w->id] ?? []);
        }

        // ── Logical items: one top-level kitchen line; modifiers and remarks nest under it ──
        $byOrder = [];
        foreach ($lines as $l) {
            $byOrder[(int) $l->source_order_id][] = $l;
        }
        $reqsByLine = [];
        foreach ($items as $w) {
            if (isset($reqs[$w->id])) {
                $reqsByLine[$w->source_line_id][] = $reqs[$w->id];
            }
        }

        $groups = [];
        foreach ($byOrder as $orderId => $orderLines) {
            $order = $orders->get($orderId);
            if ($order === null) {
                continue;
            }
            // One rule for what a customer-facing item is, shared with the kitchen analytics (LogicalItems).
            $logical = LogicalItems::partition($orderLines, $links);

            $views = [];
            foreach ($logical as $lineId => $x) {
                $followers = [];
                foreach ([...$x['children'], ...$x['instructions']] as $f) {
                    foreach ($reqsByLine[$f->id] ?? [] as $r) {
                        $followers[] = $r;
                    }
                }
                $views[] = $this->item($x['line'], $reqsByLine[$lineId] ?? [], $followers, $lineEv[$lineId] ?? null, $x['children'], $x['instructions'], $lineEv);
            }

            // Partition into release groups.
            $parts = [];
            foreach ($views as $v) {
                $parts[$v['release']['key']][] = $v;
            }
            $billAtSend = (int) $order->quinos_sales_id_at_send;
            $siblings = $sends->get($billAtSend) ?? collect();
            $seq = $siblings->search(fn ($o) => (int) $o->id === (int) $order->id);
            foreach ($parts as $key => $members) {
                $groups[] = $this->group($order, $key, $members, $seq === false ? null : $seq + 1, $siblings->count(), $bills, $openExceptions, $nowC, $opt['links'] ?? [], $opt['recovery'] ?? false,
                    $missing[(int) $order->id] ?? []);
            }
        }

        return $groups;
    }

    /** @return array<string, mixed> */
    private function requirement(WorkItem $w, array $ev, array $coord, array $mode, ?Station $station, bool $noPrep, ?array $visible, Carbon $now, array $recovery): array
    {
        $active = (float) $ev['active'];
        $tracked = Readiness::tracked($w, $mode['mode']);
        // The station's own readiness (shared with the station screens): Expo adds only what is about coordination.
        $rd = Readiness::of($w, $active, (float) $ev['sent'], $tracked, $ev['moved']['state'] === 'uncertain');
        $readyQ = $rd['ready'];
        $reason = null;
        $exclusion = null;
        $state = match (true) {
            // First: a station outside the viewer's scope is never described (not even whether its line was cancelled).
            $visible !== null && ! isset($visible[$w->station_key]) => 'hidden',
            $w->assignment === 'ignored' => 'excluded',
            $w->station_key > 0 && $mode['mode'] === WorkItem::MODE_OBSERVATION => 'excluded',
            $w->station_key > 0 && $coord['role'] === WorkItem::ROLE_OBSERVER => 'excluded',
            $noPrep => 'excluded',
            $rd['phase'] === 'cancel_ack_outstanding' => 'cancel_pending',
            $rd['under_review'] => 'review',
            $rd['phase'] === 'cancelled' => 'excluded',
            $station === null || $station->status !== 'active' => 'unavailable',
            $rd['phase'] === 'pending' => $w->eligible_at !== null && $w->eligible_at->gt($now) ? 'scheduled' : 'waiting',
            $rd['phase'] === 'acknowledged_only' => $coord['ack_completes'] ? 'complete_ack' : 'not_tracked',
            $rd['phase'] === 'acknowledged' => 'acknowledged',
            $rd['phase'] === 'ready' => 'ready',
            // Required quantity reached, the station has not confirmed: never Ready for release until it does.
            $rd['phase'] === 'quantity_reached' => 'quantity_reached',
            in_array($rd['phase'], ['partial', 'more_required'], true) => 'partial',
            default => 'preparing',
        };
        if ($state === 'excluded') {
            $exclusion = match (true) {   // the same order as the conditions above
                $w->assignment === 'ignored' => 'ignored',
                // Phase 6C.2F: an information-only route is recorded as observation; it is named as what it is.
                $w->station_key > 0 && $mode['mode'] === WorkItem::MODE_OBSERVATION && $mode['basis'] === \App\Services\Kitchen\Monitor\WorkItemBuilder::INFORMATION_BASIS => 'information',
                // Phase 6E.1 (RM-01): a line voided in Quinos is a cancellation at an observation station too; a live one is observation only.
                $w->station_key > 0 && $mode['mode'] === WorkItem::MODE_OBSERVATION && Quantity::milli($active) <= 0 => 'cancelled',
                $w->station_key > 0 && $mode['mode'] === WorkItem::MODE_OBSERVATION => 'observation',
                $w->station_key > 0 && $coord['role'] === WorkItem::ROLE_OBSERVER => 'observer',
                $noPrep => 'no_preparation',
                default => 'cancelled',
            };
        }
        if ($state === 'review') {
            $reason = match (true) {
                $w->station_key === WorkItem::UNASSIGNED => 'No station could be determined for this line (routing unknown): its progress cannot be tracked.',
                (bool) $w->needs_review => (string) ($w->review_reason ?: 'A source change needs a supervisor review.'),
                $ev['moved']['state'] === 'uncertain' => (string) ($ev['moved']['note'] ?? 'The bill movement is uncertain.'),
                default => 'Every portion is recorded ready but the item is still open with no quantity change: a supervisor checks the record.',
            };
        }
        if ($state === 'unavailable') {
            $reason = 'The station is not active: no screen can record progress for it.';
        }
        $hidden = $state === 'hidden';

        return [
            'work_item_id' => $w->id, 'source_line_id' => (int) $w->source_line_id, 'station_key' => (int) $w->station_key,
            'station' => $hidden || $station === null ? null : ['id' => $station->id, 'code' => $station->code, 'name' => $station->name],
            'state' => $state, 'label' => $exclusion !== null ? self::EXCLUSION_LABELS[$exclusion] : self::REQUIREMENT_LABELS[$state],
            'exclusion' => $exclusion, 'reason' => $hidden ? null : $reason,
            'mode' => $mode['mode'] === WorkItem::MODE_OBSERVATION ? WorkItem::MODE_OBSERVATION : ($tracked ? WorkItem::MODE_PREPARATION : WorkItem::MODE_ACKNOWLEDGEMENT), 'mode_recorded' => $mode['recorded'],
            'release' => $coord['release'], 'ack_completes' => $coord['ack_completes'], 'policy_recorded' => $coord['recorded'],
            'role' => $w->station_key > 0 ? $coord['role'] : WorkItem::ROLE_REQUIREMENT,
            'active' => $active, 'ready' => $hidden ? null : $readyQ, 'started' => $hidden ? null : (float) ($w->qty_started ?? 0),
            'eligible_at' => $w->eligible_at?->toIso8601String(), 'prep_delay_seconds' => (int) ($w->prep_delay_seconds ?? 0),
            'readiness' => $hidden ? null : ['phase' => $rd['phase'], 'excess' => $rd['excess'], 'confirmation_outstanding' => $rd['confirmation_outstanding']],
            'timing_basis' => $w->timing_basis, 'touched' => $w->status !== 'pending',
            'service_mode' => $w->getAttribute('service_mode'), 'ready_at' => $hidden ? null : $w->ready_at?->toIso8601String(),
            'done_at' => $hidden ? null : match ($state) {
                'ready' => $w->ready_at?->toIso8601String(),
                'complete_ack', 'not_tracked' => $w->acknowledged_at?->toIso8601String(),
                'excluded' => ($w->cancel_ack_at ?? $w->cancel_observed_at)?->toIso8601String(),
                default => null,
            },
            'acknowledged_at' => $hidden ? null : $w->acknowledged_at?->toIso8601String(),
            'cancel' => $hidden || $w->cancel_notice === null ? null : ['notice' => $w->cancel_notice, 'quantity' => $w->cancel_notice_qty === null ? null : (float) $w->cancel_notice_qty,
                'observed_at' => $w->cancel_observed_at?->toIso8601String(), 'confirmed_at' => $w->cancel_ack_at?->toIso8601String()],
            'moved' => $hidden ? null : (in_array($ev['moved']['state'], ['reliable', 'uncertain'], true) ? $ev['moved'] : null),
            'recovery' => $hidden ? [] : $recovery,
        ];
    }

    /**
     * One logical item: its requirements decide its state; quantities are this line's own (never summed with
     * another line, never counted twice for a shared line).
     *
     * @param list<array<string, mixed>> $reqs
     * @param list<array<string, mixed>> $followers requirements of its modifier and remark lines
     * @return array<string, mixed>
     */
    private function item(SourceLine $l, array $reqs, array $followers, ?array $ev, array $children, array $instructions, array $lineEv): array
    {
        $counted = array_values(array_filter($reqs, static fn ($r) => $r['state'] !== 'excluded'));
        $states = array_map(static fn ($r) => $r['state'], $counted);
        $has = static fn (string ...$s) => array_intersect($states, $s) !== [];
        $only = static fn (string ...$s) => $states !== [] && array_diff($states, $s) === [];
        $followerNotice = array_filter($followers, static fn ($r) => $r['state'] === 'cancel_pending') !== [];
        $tracked = array_values(array_filter($counted, static fn ($r) => $r['mode'] === WorkItem::MODE_PREPARATION && $r['ready'] !== null));
        $readyQty = $tracked === [] ? null : min(array_map(static fn ($r) => (float) $r['ready'], $tracked));
        $active = $ev !== null ? (float) $ev['active'] : (float) $l->quantity_sent;

        $state = match (true) {
            $counted === [] && ! $followerNotice => 'excluded',
            $has('cancel_pending') || $followerNotice => 'cancel_pending',
            $has('review', 'unavailable') => 'review',
            $has('hidden') => 'hidden',
            $only('ready', 'complete_ack') => 'ready',
            $only('ready', 'complete_ack', 'quantity_reached') => 'awaiting_confirmation',
            $only('ready', 'complete_ack', 'not_tracked') => 'check_at_pass',
            $has('ready', 'partial', 'quantity_reached') || ($readyQty !== null && Quantity::milli($readyQty) > 0) => 'partial',
            $has('acknowledged', 'preparing', 'not_tracked', 'complete_ack') => 'preparing',
            $only('scheduled') => 'scheduled',
            default => 'waiting',
        };
        $exclusion = null;
        if ($state === 'excluded') {
            $reasons = array_filter(array_map(static fn ($r) => $r['exclusion'], $reqs));
            // Phase 6E.1 (RM-01): 'observation' was missing here, so an observation-only line fell through to 'cancelled'.
            foreach (['cancelled', 'no_preparation', 'observer', 'information', 'observation', 'ignored'] as $why) {
                if (in_array($why, $reasons, true)) {
                    $exclusion = $why;
                    break;
                }
            }
            $exclusion ??= 'cancelled';
        }

        // Release group: scheduled (Quinos display delay) first, then independent only if EVERY preparing station releases independently.
        $delay = max([0, ...array_map(static fn ($r) => (int) $r['prep_delay_seconds'], $reqs)]);
        $prep = array_values(array_filter($reqs, static fn ($r) => $r['role'] === WorkItem::ROLE_REQUIREMENT && $r['station_key'] > 0));
        $independent = $prep !== [] && array_filter($prep, static fn ($r) => $r['release'] !== WorkItem::RELEASE_INDEPENDENT) === []
            && array_filter($reqs, static fn ($r) => $r['station_key'] === WorkItem::UNASSIGNED) === [];
        $stationKeys = array_values(array_unique(array_map(static fn ($r) => $r['station_key'], $prep)));
        sort($stationKeys);
        $release = match (true) {
            $delay > 0 => ['key' => 'scheduled:' . $delay, 'mode' => 'scheduled', 'delay_seconds' => $delay],
            $independent => ['key' => 'independent:' . substr(sha1(implode('-', $stationKeys)), 0, 10), 'mode' => 'independent', 'delay_seconds' => 0],
            default => ['key' => 'together', 'mode' => 'together', 'delay_seconds' => 0],
        };

        $notes = [];
        if ($ev !== null && ! $ev['linked']) {
            $notes[] = 'No sales-line link: cancellations of this line cannot be seen.';
        } elseif ($ev !== null && $ev['moved']['state'] === 'weak') {
            $notes[] = 'Matched to its sales line only by table and time: cancellations are uncertain.';
        }
        if (array_filter($counted, static fn ($r) => ! $r['policy_recorded']) !== []) {
            $notes[] = 'Coordination policy not recorded (work created before Phase 6A): follows the current settings.';
        }

        return [
            'source_line_id' => (int) $l->id, 'quinos_line_id' => (int) $l->quinos_kitchen_order_line_id, 'description' => $l->description,
            'quantity_sent' => Quantity::of((float) $l->quantity_sent), 'effective' => Quantity::of($active),
            'ready_qty' => $readyQty === null ? null : Quantity::of($readyQty),
            'state' => $state, 'exclusion' => $exclusion, 'release' => $release,
            'modifiers' => MonitorFeed::modifiers($l->modifiers_raw),
            'children' => array_map(static fn (SourceLine $c) => ['description' => $c->description, 'quantity' => Quantity::of((float) $c->quantity_sent),
                'cancelled' => isset($lineEv[$c->id]) && Quantity::milli($lineEv[$c->id]['active']) <= 0], $children),
            'instructions' => array_map(static fn (SourceLine $c) => $c->description, $instructions),
            'requirements' => $reqs,
            'follower_notice' => $followerNotice,
            'notes' => $notes,
        ];
    }

    /**
     * @param list<array<string, mixed>> $members logical items
     * @return array<string, mixed>
     */
    /** @param list<array{id: int, reference: string, code: string}> $missing open missing-kitchen-record exceptions that may concern this send */
    private function group(SourceOrder $order, string $key, array $members, ?int $seq, int $count, Collection $bills, Collection $openExceptions, Carbon $now, array $links, bool $recoveryOn,
        array $missing = []): array
    {
        $counted = array_values(array_filter($members, static fn ($m) => $m['state'] !== 'excluded'));
        $states = array_map(static fn ($m) => $m['state'], $counted);
        $has = static fn (string ...$s) => array_intersect($states, $s) !== [];
        $only = static fn (string ...$s) => $states !== [] && array_diff($states, $s) === [];
        $state = match (true) {
            // A sales line of this bill has no kitchen record (an open exception): the order cannot be confirmed complete.
            $missing !== [] => 'needs_review',
            $has('review') => 'needs_review',
            $has('cancel_pending') => 'cancellation_pending',
            $counted === [] => 'all_excluded',
            $has('hidden') => 'restricted',
            $only('ready') => 'ready',
            $only('ready', 'check_at_pass', 'awaiting_confirmation') && $has('awaiting_confirmation') => 'awaiting_confirmation',
            $only('ready', 'check_at_pass') => 'check_at_pass',
            $has('ready', 'partial', 'check_at_pass', 'awaiting_confirmation') => 'partial',
            $has('preparing') => 'preparing',
            $only('scheduled') => 'scheduled',
            default => 'waiting',
        };

        $allReqs = array_merge(...array_map(static fn ($m) => $m['requirements'], $members));
        $countedReqs = array_values(array_filter($allReqs, static fn ($r) => $r['state'] !== 'excluded' && $r['state'] !== 'hidden'));
        $eligible = array_values(array_filter(array_map(static fn ($r) => $r['eligible_at'], array_filter($allReqs, static fn ($r) => $r['state'] !== 'excluded'))));
        sort($eligible);
        $done = array_values(array_filter(array_map(static fn ($r) => $r['done_at'], $allReqs)));
        rsort($done);

        // Stations: only visible ones are named; a hidden station is never described.
        $stations = [];
        foreach ($allReqs as $r) {
            if ($r['station'] === null || $r['state'] === 'excluded') {
                continue;
            }
            $sid = $r['station']['id'];
            $stations[$sid] ??= ['id' => $sid, 'code' => $r['station']['code'], 'name' => $r['station']['name'], 'items' => 0, 'ready' => 0, 'states' => [],
                'mode' => $r['mode'], 'ack_completes' => $r['ack_completes'], 'release' => $r['release']];
            $stations[$sid]['items']++;
            $stations[$sid]['ready'] += (int) in_array($r['state'], ['ready', 'complete_ack'], true);
            $stations[$sid]['states'][] = $r['state'];
        }
        foreach ($stations as $sid => $s) {
            $stations[$sid]['state'] = match (true) {
                array_intersect($s['states'], ['cancel_pending']) !== [] => 'cancel_pending',
                array_intersect($s['states'], ['review', 'unavailable']) !== [] => 'review',
                array_diff($s['states'], ['ready', 'complete_ack']) === [] => in_array('ready', $s['states'], true) ? 'ready' : 'complete_ack',
                array_diff($s['states'], ['ready', 'complete_ack', 'quantity_reached']) === [] => 'quantity_reached',
                array_diff($s['states'], ['ready', 'complete_ack', 'not_tracked']) === [] => 'not_tracked',
                array_intersect($s['states'], ['ready', 'partial', 'quantity_reached']) !== [] => 'partial',
                array_intersect($s['states'], ['acknowledged', 'preparing']) !== [] => 'preparing',
                array_diff($s['states'], ['scheduled']) === [] => 'scheduled',
                default => 'waiting',
            };
            unset($stations[$sid]['states']);
        }

        // Bill and table: the send's original bill; the current one only where the collected evidence moved every item reliably.
        $billAtSend = (int) $order->quinos_sales_id_at_send;
        $moves = array_values(array_filter(array_map(static fn ($r) => $r['moved'], $allReqs)));
        $reliable = array_values(array_unique(array_map(static fn ($m) => (int) $m['bill'], array_filter($moves, static fn ($m) => $m['state'] === 'reliable'))));
        $uncertainMove = array_filter($moves, static fn ($m) => $m['state'] === 'uncertain') !== [];
        $movedAll = count($reliable) === 1 && count(array_filter($counted, static fn ($m) => array_filter($m['requirements'], static fn ($r) => ($r['moved']['state'] ?? null) === 'reliable') !== [])) === count($counted) && $counted !== [];
        $billNow = $movedAll ? $reliable[0] : $billAtSend;
        $billRow = $bills->get($billNow) ?? $bills->get($billAtSend);
        $tableNow = trim((string) ($bills->get($billNow)?->table_name ?? ''));

        $n = static fn (string $s) => count(array_filter($counted, static fn ($m) => $m['state'] === $s));
        $hidden = array_filter($allReqs, static fn ($r) => $r['state'] === 'hidden') !== [];
        $recovery = $recoveryOn ? \App\Services\Kitchen\Recovery\RecoverySummary::aggregate(array_merge(...array_map(static fn ($r) => $r['recovery'], $allReqs))) : null;
        $notTracked = count(array_filter($countedReqs, static fn ($r) => $r['state'] === 'not_tracked'));
        $ackComplete = count(array_filter($countedReqs, static fn ($r) => $r['state'] === 'complete_ack'));
        $release = $members[0]['release'];
        $billLinkable = $billAtSend > 0;

        return [
            'key' => 'send:' . $order->id . ':' . $key,
            'state' => $state,
            'label' => $state === 'all_excluded' && array_filter($members, static fn ($m) => in_array($m['exclusion'], ['observation', 'information'], true)) !== []
                ? self::OBSERVATION_GROUP_LABEL : self::GROUP_LABELS[$state],
            'send' => ['id' => $order->id, 'quinos_kitchen_order_id' => (int) $order->quinos_kitchen_order_id, 'order_no' => $order->order_no,
                'seq' => $seq, 'count' => $count, 'additional' => $seq !== null && $seq > 1, 'sent_at' => $order->source_created_at?->toIso8601String()],
            'bill' => ['original' => $billAtSend ?: null, 'current' => $billNow ?: null, 'moved' => $movedAll ? 'reliable' : ($uncertainMove ? 'uncertain' : ($reliable !== [] ? 'partly' : null)),
                'closed' => (bool) $billRow?->closed, 'closed_seen_at' => $billRow?->closed ? $billRow->closed_seen_at?->toIso8601String() : null, 'void' => (bool) $billRow?->void_check],
            'table' => ['at_send' => $order->table_name_at_send, 'now' => $tableNow !== '' ? $tableNow : null],
            'type' => $order->type, 'pax' => $order->pax, 'customer' => $order->customer_name,
            'release' => ['mode' => $release['mode'], 'delay_seconds' => $release['delay_seconds'],
                'label' => match ($release['mode']) {
                    'scheduled' => 'Scheduled: delayed ' . (int) round($release['delay_seconds'] / 60) . ' min at send (Quinos preparation time)',
                    'independent' => 'Released on its own',
                    default => 'Released together',
                }],
            'eligible_at' => $eligible[0] ?? null,
            // Imported outside monitoring coverage, already older than the display boundary when first seen, and never
            // touched by staff: a historical record, not live work. A late line seen minutes after its send stays live.
            'historical' => $this->historical($order, $countedReqs),
            'review_reason' => $missing !== [] ? 'Held: a sales line on this bill has no kitchen record (' . implode(', ', array_column($missing, 'reference'))
                . '). Which send would have carried it cannot be told, so no send of the bill made since is confirmed complete until the exception is resolved.' : null,
            // Phase 6B refinement: the blocking exceptions, linked where the viewer may open the Exception Centre.
            'missing' => array_map(static fn ($m) => ['reference' => $m['reference'], 'code' => $m['code'],
                'url' => ($links['exceptions'] ?? false) ? route('kitchen.exceptions.show', $m['id']) : null], $missing),
            'done_at' => in_array($state, ['ready', 'check_at_pass', 'all_excluded'], true) ? ($done[0] ?? null) : null,
            // Last staff completion on a group still at the stations' side (awaiting confirmation): the board keeps it while open.
            'last_done_at' => $done[0] ?? null,
            'stations' => array_values($stations),
            'hidden_stations' => $hidden,
            'items' => $members,
            'counts' => ['items' => count($counted), 'ready' => $n('ready'), 'partial' => $n('partial'), 'check_at_pass' => $n('check_at_pass'),
                'preparing' => $n('preparing'), 'waiting' => $n('waiting'), 'scheduled' => $n('scheduled'), 'review' => $n('review'),
                'cancel_pending' => $n('cancel_pending'), 'hidden' => $n('hidden'), 'awaiting_confirmation' => $n('awaiting_confirmation'), 'excluded' => count($members) - count($counted),
                'not_tracked' => $notTracked, 'ack_complete' => $ackComplete],
            'flags' => [
                'cancellation' => array_filter($allReqs, static fn ($r) => $r['cancel'] !== null) !== [],
                'cancel_pending' => $has('cancel_pending'),
                'review' => $has('review'),
                'policy_not_recorded' => array_filter($countedReqs, static fn ($r) => ! $r['policy_recorded']) !== [],
                'missing_record' => count($missing),
                'open_exceptions' => (int) ($openExceptions[$billAtSend] ?? 0) + ($billNow !== $billAtSend ? (int) ($openExceptions[$billNow] ?? 0) : 0),
            ],
            'recovery' => $recovery,
            'links' => [
                'investigation' => ($links['investigation'] ?? false) && $billLinkable ? route('kitchen.investigation.show', $billAtSend) : null,
                'exceptions' => ($links['exceptions'] ?? false) && $billLinkable ? route('kitchen.exceptions', ['q' => $billAtSend, 'queue' => 'all']) : null,
            ],
        ];
    }
    /** @param list<array<string, mixed>> $countedReqs */
    private function historical(SourceOrder $order, array $countedReqs): bool
    {
        if ($countedReqs === [] || array_filter($countedReqs, static fn ($r) => ! in_array($r['timing_basis'], ['outside_coverage', 'unavailable'], true) || $r['touched']) !== []) {
            return false;
        }
        if ($order->source_created_at === null || $order->first_seen_at === null) {
            return true;   // no send time: its age cannot be known, so it is never presented as live, overdue work
        }

        return $order->source_created_at->diffInSeconds($order->first_seen_at, false) > 60 * (int) $this->settings->get('expo.display_boundary_minutes');
    }

    /**
     * Open "kitchen record missing" exceptions (TXN_EXPECTED_NOT_OBSERVED, TXN_GROUP_SHORT) mapped to the sends they may
     * concern: every send of the bill made at or after the sales line (within two minutes before it), or the bill's
     * latest send when none was made after it. Which send would have carried the line cannot be told, so none of
     * them is declared complete while the exception is open (phase6a-implementation.md, section 16.4).
     *
     * @param Collection<int|string, Collection<int, SourceOrder>> $sends sends per original bill
     * @param list<int> $billIds
     * @return array<int, list<array{id: int, reference: string, code: string}>> send id => exceptions
     */
    private function missingRecords(Collection $sends, array $billIds): array
    {
        if ($billIds === []) {
            return [];
        }
        $open = \App\Models\Kitchen\ExceptionCase::query()->whereIn('code', self::MISSING_RECORD_CODES)->whereIn('quinos_sales_id', $billIds)
            ->whereIn('status', ['open', 'investigating', 'confirmed'])->whereNull('merged_into_id')->whereNull('condition_cleared_at')
            ->get(['id', 'reference', 'quinos_sales_id', 'subject_at', 'code']);
        $out = [];
        foreach ($open as $ex) {
            $billSends = $sends->get((int) $ex->quinos_sales_id) ?? collect();
            if ($billSends->isEmpty()) {
                continue;
            }
            $from = $ex->subject_at?->copy()->subMinutes(2);
            $hit = $from === null ? collect() : $billSends->filter(fn ($o) => $o->source_created_at !== null && $o->source_created_at->gte($from));
            if ($hit->isEmpty()) {
                $hit = collect([$billSends->last()]);
            }
            foreach ($hit as $o) {
                $out[(int) $o->id][] = ['id' => (int) $ex->id, 'reference' => (string) ($ex->reference ?: ('#' . $ex->id)), 'code' => (string) $ex->code];
            }
        }

        return $out;
    }
}
