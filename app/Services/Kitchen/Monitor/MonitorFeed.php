<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Sync\KitchenSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The Live Kitchen Monitor's data (phase3-implementation.md, 2, 4 and 7), built from the
 * APPLICATION database only. No method here opens a Quinos connection: any number of screens
 * polling this feed adds no Quinos query (the collector alone reads Quinos).
 *
 * Cards are one Quinos kitchen order (one send) at one station: a bill sent three times gives
 * three cards, each showing which send it is, so additional orders stay tied to their bill.
 *
 * Item states at `now`: cancelled (Quinos voidQuantity or a voided bill, confirmed), cancel_notice
 * (a cancellation reached the station after work began and is not confirmed yet), ready, preparing,
 * acknowledged, and for items awaiting acknowledgement: scheduled (display eligibility in the
 * future), untimed (timing outside coverage or unknown: no threshold applies), normal, warning,
 * overdue (time since display eligibility). Phase 4: progress quantities, the actions the viewer may
 * take, bill movements and supervisor reviews are part of each item (phase4-implementation.md, 8).
 */
final class MonitorFeed
{
    public const STATE_ORDER = ['cancel_notice' => 10, 'overdue' => 9, 'warning' => 8, 'normal' => 7, 'untimed' => 6, 'acknowledged' => 5, 'preparing' => 4,
        'scheduled' => 3, 'ready' => 1, 'cancelled' => 0];

    /** States in which an item still needs work at the station (cards with one sort first). */
    public const ACTIVE_STATES = ['cancel_notice', 'overdue', 'warning', 'normal', 'untimed', 'acknowledged', 'preparing'];

    public const COUNT_KEYS = ['waiting', 'normal', 'warning', 'overdue', 'untimed', 'scheduled', 'acknowledged', 'preparing', 'ready', 'cancelled', 'cancel_notice'];

    public function __construct(private readonly KitchenSettings $settings)
    {
    }

    /**
     * @param list<int> $stationIds stations the viewer may see (already checked server-side)
     * @param array{q?: ?string, station?: ?int, unassigned?: bool, ack_station_ids?: list<int>, viewer_id?: int, links?: array<string, bool>,
     *     actions?: array<int, array<string, bool>>} $opt actions: station id => what the viewer may do there (StationAccess::actionsAt)
     * @return array<string, mixed>
     */
    public function build(array $stationIds, array $opt, string $now): array
    {
        $nowC = Carbon::parse($now);
        $windowStart = $nowC->copy()->subHours($this->settings->get('monitor.window_hours'))->format('Y-m-d H:i:s');
        $ackStart = $nowC->copy()->subMinutes($this->settings->get('monitor.acknowledged_visible_minutes'))->format('Y-m-d H:i:s');
        $readyStart = $nowC->copy()->subMinutes($this->settings->get('monitor.ready_visible_minutes'))->format('Y-m-d H:i:s');
        $phase4 = Acknowledgement::phase4();
        $keys = $stationIds;
        if ($opt['unassigned'] ?? false) {
            $keys[] = WorkItem::UNASSIGNED;
        }
        $stations = Station::query()->whereIn('id', $stationIds)->orderBy('sort_order')->orderBy('name')->get()->keyBy('id');
        $thresholds = [];
        foreach ($stationIds as $sid) {
            $thresholds[$sid] = $this->settings->thresholds($sid);
        }
        $thresholds[0] = $this->settings->thresholds(null);
        $prep = $tracking = $modeNow = [];
        foreach ([...$stationIds, 0] as $sid) {
            $prep[$sid] = $this->settings->prepThresholds($sid ?: null);
            // Phase 6C.2B: the station's operating mode now (observation only, acknowledgement only, full workflow).
            $modeNow[$sid] = $sid > 0 ? $this->settings->workflowMode($sid) : null;
            $tracking[$sid] = $sid > 0 && $phase4 && $modeNow[$sid] === WorkItem::MODE_PREPARATION;
        }

        // Work in progress stays while it is in the monitor window; done work (ready, or acknowledged at a
        // station that records acknowledgement only) for its visible period; a cancellation notice until confirmed.
        $items = $keys === [] ? collect() : WorkItem::query()->whereIn('station_key', $keys)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('status', $phase4 ? ['pending', 'acknowledged', 'preparing'] : ['pending'])->where('eligible_at', '>=', $windowStart))
                ->orWhere(fn ($q) => $q->where('status', 'acknowledged')->where('acknowledged_at', '>=', $ackStart))
                ->when($phase4, fn ($q) => $q->orWhere(fn ($q) => $q->where('status', 'ready')->where('ready_at', '>=', $readyStart))
                    ->orWhere(fn ($q) => $q->where('cancel_notice', 'required')->where('eligible_at', '>=', $windowStart))))
            ->where(fn ($q) => $q->where('assignment', '!=', 'ignored'))
            ->orderBy('eligible_at')->orderBy('id')->get();
        // Acknowledged work that does not track preparation is done: it leaves after its visible period. The mode is the
        // item's own (recorded when it was created, Phase 5A); an item without a recorded mode follows the station's setting.
        $stationTracks = fn (int $sid): string => $phase4 ? ($modeNow[$sid] ?? $this->settings->workflowMode($sid)) : WorkItem::MODE_ACKNOWLEDGEMENT;
        $modeOf = [];
        foreach ($items as $w) {
            $modeOf[$w->id] = $w->resolveMode($stationTracks);
        }
        $items = $items->filter(fn (WorkItem $w) => ! ($w->status === 'acknowledged' && $modeOf[$w->id]['mode'] !== WorkItem::MODE_PREPARATION
            && $w->cancel_notice !== 'required' && ($w->acknowledged_at === null || $w->acknowledged_at->format('Y-m-d H:i:s') < $ackStart)));

        $lines = SourceLine::query()->whereIn('id', $items->pluck('source_line_id')->unique())->get()->keyBy('id');
        // A line sent before the window (an old send first observed late, e.g. a development backfill) is not current work.
        $items = $items->filter(function (WorkItem $w) use ($lines, $windowStart) {
            $l = $lines->get($w->source_line_id);

            return $l !== null && ($l->source_created_at === null || $l->source_created_at->format('Y-m-d H:i:s') >= $windowStart || $w->status === 'acknowledged');
        });
        $orders = SourceOrder::query()->whereIn('id', $items->pluck('source_order_id')->filter()->unique())->get()->keyBy('id');
        $links = LineLink::query()->whereIn('source_line_id', $lines->keys())->where('state', '!=', 'rejected')->whereIn('link_kind', ['item', 'remark'])
            ->get(['source_line_id', 'sales_line_snapshot_id', 'link_kind', 'confidence']);
        $sales = SalesLineSnapshot::query()->whereIn('id', $links->pluck('sales_line_snapshot_id')->unique())
            ->get(['id', 'quinos_sales_line_id', 'quinos_sales_id', 'quinos_sales_id_first_seen', 'quinos_item_id', 'quantity', 'void_quantity', 'void_reason',
                'source_void_at', 'presence'])->keyBy('id');
        $billIds = $orders->pluck('quinos_sales_id_at_send')->merge($sales->pluck('quinos_sales_id'))->merge($sales->pluck('quinos_sales_id_first_seen'))->filter()->unique();
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $billIds)->get(['quinos_sales_id', 'table_name', 'void_check', 'void_reason', 'closed'])->keyBy('quinos_sales_id');
        $sends = SourceOrder::query()->whereIn('quinos_sales_id_at_send', $orders->pluck('quinos_sales_id_at_send')->unique())
            ->orderBy('source_created_at')->orderBy('id')->get(['id', 'quinos_kitchen_order_id', 'quinos_sales_id_at_send', 'order_no', 'source_created_at'])
            ->groupBy('quinos_sales_id_at_send');
        $orderBill = $sends->flatten()->mapWithKeys(fn ($o) => [(int) $o->id => (int) $o->quinos_sales_id_at_send]);
        $voidSends = SourceLine::query()->whereIn('source_order_id', $orderBill->keys())->where('quantity_sent', '<', 0)
            ->get(['source_order_id', 'description', 'quantity_sent'])->groupBy(fn ($l) => $orderBill[(int) $l->source_order_id] ?? 0);
        $staff = StaffUser::query()->whereIn('id', $items->pluck('acknowledged_by')->merge($items->pluck('prep_started_by'))->merge($items->pluck('ready_by'))
            ->merge($items->pluck('cancel_ack_by'))->filter()->unique())->pluck('name', 'id');
        $name = fn ($id) => $id ? ($staff[$id] ?? ('staff #' . $id)) : null;
        $linkBy = $links->groupBy('source_line_id');

        // Phase 5A: recovery state per work item, only for viewers who may open the Recovery Centre (read-only here).
        $recovery = ($opt['links']['recovery'] ?? false) ? \App\Services\Kitchen\Recovery\RecoverySummary::forWorkItems($items->pluck('id')->all()) : [];

        // ── Item views ───────────────────────────────────────────────────────────────
        $ackable = array_flip($opt['ack_station_ids'] ?? []);
        $views = [];
        // Phase 6D: the first moment time alone changes this board (FeedGate deadline). Every included item adds the
        // moments its state or visibility depends on; a moment already past is not one. Exact to the second: the window
        // and visibility bounds are inclusive ('>='), so an item leaves one second after its bound.
        $nowTs = $nowC->getTimestamp();
        $next = null;
        $soon = static function (?int $t) use (&$next, $nowTs): void {
            if ($t !== null && $t > $nowTs && ($next === null || $t < $next)) {
                $next = $t;
            }
        };
        $windowSec = 3600 * (int) $this->settings->get('monitor.window_hours');
        $ackSec = 60 * (int) $this->settings->get('monitor.acknowledged_visible_minutes');
        $readySec = 60 * (int) $this->settings->get('monitor.ready_visible_minutes');
        foreach ($items as $w) {
            $el = $w->eligible_at?->getTimestamp();
            if ($el !== null) {
                if ($w->status === 'pending') {   // state(): only pending work is scheduled, normal, warning or overdue
                    $th = $thresholds[$w->station_key] ?? $thresholds[0];
                    $soon($el);
                    $soon($el + (int) $th['warning']);
                    $soon($el + (int) $th['overdue']);
                }
                $soon($el + $windowSec + 1);
            }
            $soon($w->acknowledged_at === null ? null : $w->acknowledged_at->getTimestamp() + $ackSec + 1);
            $soon($w->ready_at === null ? null : $w->ready_at->getTimestamp() + $readySec + 1);
            $created = $lines->get($w->source_line_id)?->source_created_at;
            $soon($created === null ? null : $created->getTimestamp() + $windowSec + 1);
        }
        foreach ($items as $w) {
            $l = $lines->get($w->source_line_id);
            $itemLink = $linkBy->get($l->id)?->firstWhere('link_kind', 'item');
            $remarkLink = $linkBy->get($l->id)?->firstWhere('link_kind', 'remark');
            $s = $itemLink ? $sales->get($itemLink->sales_line_snapshot_id) : null;
            $ev = SourceEvidence::one($l, $s, $itemLink?->confidence, $bills, (int) ($orders->get($l->source_order_id)?->quinos_sales_id_at_send ?? 0));
            $void = $ev['void'];
            $mode = $modeOf[$w->id];
            // Observation only (Phase 6C.2B): the line is shown as observed, with no urgency and no action.
            $observing = $w->station_key > 0 && $mode['mode'] === WorkItem::MODE_OBSERVATION;
            $state = $this->state($w, $void, $nowC, $thresholds[$w->station_key] ?? $thresholds[0]);
            if ($observing && in_array($state, ['normal', 'warning', 'overdue', 'scheduled'], true)) {
                $state = 'untimed';
            }
            $acts = $observing ? [] : (($opt['actions'] ?? [])[$w->station_key] ?? []);
            $track = $phase4 && $w->station_key > 0 && $mode['mode'] === WorkItem::MODE_PREPARATION;
            $notice = $phase4 && $w->cancel_notice === 'required';
            $alive = Quantity::milli($ev['active']) > 0 && ! $notice && $w->station_key !== WorkItem::UNASSIGNED;
            $started = (float) ($w->qty_started ?? 0);
            $readyQ = (float) ($w->qty_ready ?? 0);
            // The same calculation as the Expo (Readiness): a station and the Expo never disagree about an item.
            $readiness = $phase4 ? Readiness::of($w, (float) $ev['active'], (float) $ev['sent'], Readiness::tracked($w, $mode['mode']), $ev['moved']['state'] === 'uncertain') : null;
            $confirm = $readiness !== null && $readiness['confirmation_outstanding'];
            $views[$w->id] = [
                'id' => $w->id, 'line' => $l, 'w' => $w, 'sales_line' => $remarkLink?->sales_line_snapshot_id ?? $itemLink?->sales_line_snapshot_id,
                'kind' => $remarkLink !== null ? 'instruction' : 'item',
                'view' => [
                    'work_item_id' => $w->id, 'source_line_id' => $l->id, 'quinos_line_id' => (int) $l->quinos_kitchen_order_line_id,
                    'description' => $l->description, 'quantity_sent' => (float) $l->quantity_sent, 'quantity_effective' => $void['effective'],
                    'void' => $void, 'modifiers' => self::modifiers($l->modifiers_raw), 'kind' => $remarkLink !== null ? 'instruction' : 'item',
                    'eligible_at' => $w->eligible_at?->toIso8601String(), 'timing_basis' => $w->timing_basis, 'prep_delay_seconds' => $w->prep_delay_seconds,
                    'sent_at' => $l->source_created_at?->toIso8601String(), 'state' => $state,
                    'routing' => ['status' => $w->routing_status, 'class' => $w->routing_class, 'note' => $w->routing_note,
                        'uncertain' => $w->assignment !== 'mapped' || $w->routing_class !== 'inferred' || $w->routing_note !== null],
                    'ack' => $w->acknowledged_at !== null && $w->status !== 'pending' ? ['by' => $staff[$w->acknowledged_by] ?? ('staff #' . $w->acknowledged_by),
                        'at' => $w->acknowledged_at?->toIso8601String(), 'mine' => (int) $w->acknowledged_by === (int) ($opt['viewer_id'] ?? 0)] : null,
                    'quinos_completed_at' => $l->source_completed_at?->toIso8601String(),
                    'observation_only' => $observing,
                    'information_only' => $observing && $mode['basis'] === WorkItemBuilder::INFORMATION_BASIS,   // Phase 6C.2F
                    'ackable' => ! $observing && $w->status === 'pending' && $void['state'] !== 'full' && $void['state'] !== 'bill_void'
                        && $w->station_key !== WorkItem::UNASSIGNED && isset($ackable[$w->station_key]),
                    'status' => $w->status, 'version' => (int) $w->version,
                    'progress' => $phase4 ? [
                        'active' => $ev['active'], 'started' => $started, 'ready' => $readyQ, 'preparing' => Quantity::sub($started, $readyQ),
                        'prep_started_at' => $w->prep_started_at?->toIso8601String(), 'prep_started_by' => $name($w->prep_started_by),
                        'first_ready_at' => $w->first_ready_at?->toIso8601String(), 'ready_at' => $w->ready_at?->toIso8601String(), 'ready_by' => $name($w->ready_by),
                        'tracking' => $track, 'screen_seen_at' => $w->screen_seen_at?->toIso8601String(),
                        'workflow' => $mode + ['station_now' => $w->station_key > 0 ? ($modeNow[$w->station_key] ?? $this->settings->workflowMode((int) $w->station_key)) : null],
                        'readiness' => $readiness === null ? null : array_intersect_key($readiness, array_flip(['phase', 'label', 'required', 'ready', 'excess',
                            'quantity_reached', 'confirmation_outstanding', 'cancel_ack_outstanding', 'under_review', 'ready_for_release'])),
                    ] : null,
                    'cancel' => $phase4 && $w->cancel_notice !== null ? [
                        'notice' => $w->cancel_notice, 'observed_at' => $w->cancel_observed_at?->toIso8601String(), 'quantity' => $w->cancel_notice_qty,
                        'ack_at' => $w->cancel_ack_at?->toIso8601String(), 'ack_by' => $name($w->cancel_ack_by),
                    ] : null,
                    'review' => $phase4 && $w->needs_review ? ['reason' => $w->review_reason] : null,
                    'moved' => in_array($ev['moved']['state'], ['reliable', 'uncertain'], true) ? $ev['moved'] : null,
                    'weak_link' => $ev['moved']['state'] === 'weak',
                    'actions' => [
                        'ack_start' => $w->status === 'pending' && $track && $alive && ($acts['acknowledge'] ?? false) && ($acts['start'] ?? false),
                        'start' => in_array($w->status, ['acknowledged', 'preparing'], true) && $track && $alive && ($acts['start'] ?? false)
                            && Quantity::cmp($started, $ev['active']) < 0,
                        'ready' => in_array($w->status, ['acknowledged', 'preparing'], true) && $track && $alive && ($acts['ready'] ?? false)
                            && ((Quantity::cmp($readyQ, $ev['active']) < 0 && (Quantity::cmp($started, $readyQ) > 0 || ($acts['start'] ?? false))) || $confirm),
                        'confirm_ready' => $confirm && $track && $alive && ($acts['ready'] ?? false),
                        'cancel_ack' => $notice && ($acts['cancel_ack'] ?? false),
                        'correct' => $phase4 && $w->status !== 'pending' && ($acts['correct'] ?? false),
                    ],
                    'children' => [], 'instructions' => [],
                ],
            ];
        }

        // ── Cards: one send at one station; children and instructions nest under their item ──
        $cards = [];
        foreach ($views as $id => $v) {
            $key = ($v['w']->source_order_id ?? 0) . '-' . $v['w']->station_key;
            $cards[$key]['ids'][] = $id;
        }
        $out = [];
        $followerIds = [];
        foreach ($cards as $key => $c) {
            $members = array_map(fn ($id) => $views[$id], $c['ids']);
            $byQuinosLine = [];
            foreach ($members as $m) {
                $byQuinosLine[(int) $m['line']->quinos_kitchen_order_line_id] = $m['id'];
            }
            $itemBySales = [];
            foreach ($members as $m) {
                if ($m['kind'] === 'item' && $m['sales_line'] !== null && $m['line']->quinos_parent_line_id === null) {
                    $itemBySales[$m['sales_line']] ??= $m['id'];
                }
            }
            $nested = [];
            foreach ($members as $m) {
                $parent = $m['line']->quinos_parent_line_id !== null ? ($byQuinosLine[(int) $m['line']->quinos_parent_line_id] ?? null) : null;
                if ($parent === null && $m['kind'] === 'instruction' && $m['sales_line'] !== null) {
                    $parent = $itemBySales[$m['sales_line']] ?? null;
                }
                if ($parent !== null && $parent !== $m['id']) {
                    $nested[$m['id']] = $parent;
                }
            }
            $top = [];
            foreach ($members as $m) {
                if (! isset($nested[$m['id']])) {
                    $top[$m['id']] = $m['view'];
                }
            }
            foreach ($members as $m) {
                if (isset($nested[$m['id']]) && isset($top[$nested[$m['id']]])) {
                    $child = $m['view'];
                    $child['ackable'] = false;   // acknowledged, started and made ready with its item
                    $child['actions'] = array_map(static fn () => false, $child['actions']);
                    $child['actions']['cancel_ack'] = $m['view']['actions']['cancel_ack'];   // a voided modifier is confirmed on its own
                    $followerIds[$m['id']] = true;
                    $top[$nested[$m['id']]][$m['kind'] === 'instruction' ? 'instructions' : 'children'][] = $child;
                } elseif (isset($nested[$m['id']])) {
                    $top[$m['id']] = $m['view'];   // parent outside this card (deeper nesting): stays on its own
                }
            }
            $first = $members[0]['w'];
            $order = $first->source_order_id ? $orders->get($first->source_order_id) : null;
            $card = $this->card($key, $first->station_key, $stations->get($first->station_key), $order, array_values($top), $sends, $bills, $voidSends, $opt['links'] ?? [], $recovery);
            $out[] = $card;
        }

        $out = $this->filter($out, $opt);
        $live = static fn ($c) => in_array($c['state'], self::ACTIVE_STATES, true) ? 1 : 0;
        usort($out, static fn ($a, $b) => [$live($b), $a['eligible_at'] ?? ''] <=> [$live($a), $b['eligible_at'] ?? '']);
        // Phase 6D: every card stays reachable: pages of max_cards (oldest live work first), never a silent cut.
        $max = max(1, (int) config('kitchen.monitor.max_cards', 200));
        $pages = max(1, (int) ceil(count($out) / $max));
        $page = min($pages, max(1, (int) ($opt['page'] ?? 1)));

        $counts = [];
        foreach ([...$stationIds, ...(($opt['unassigned'] ?? false) ? [0] : [])] as $sid) {
            $counts[$sid] = array_fill_keys(self::COUNT_KEYS, 0);
        }
        foreach ($views as $v) {
            $sk = $v['w']->station_key;
            if (! isset($counts[$sk]) || isset($followerIds[$v['id']])) {
                continue;   // modifiers and instructions are not portions of their own
            }
            $st = $v['view']['state'];
            $counts[$sk][$st]++;
            $counts[$sk]['waiting'] += (int) in_array($st, ['normal', 'warning', 'overdue', 'untimed'], true);
        }

        $content = [
            'stations' => array_values(array_map(fn ($sid) => [
                'id' => $sid, 'code' => $stations->get($sid)?->code, 'name' => $stations->get($sid)?->name, 'thresholds' => $thresholds[$sid],
                'prep_thresholds' => $prep[$sid], 'tracks_preparation' => $tracking[$sid], 'operating_mode' => $modeNow[$sid],
                'counts' => $counts[$sid] ?? [], 'screen_seen_at' => self::screenSeen($sid),
            ], $stationIds)),
            'unassigned' => ($opt['unassigned'] ?? false) ? ['counts' => $counts[0]] : null,
            'cards' => array_slice($out, ($page - 1) * $max, $max),
            'truncated' => count($out) > $max,   // more than one page
            'card_total' => count($out),
            'page' => $page, 'pages' => $pages, 'per_page' => $max,
        ];

        return $content + [
            'version' => sha1(json_encode($content)),
            'next_change_at' => $next,
            'server_time' => $nowC->toIso8601String(),
            'health' => $this->health($nowC),
            'settings' => ['refresh_seconds' => $this->settings->get('monitor.refresh_seconds'),
                'hidden_refresh_seconds' => $this->settings->get('monitor.hidden_refresh_seconds'), 'default_thresholds' => $thresholds[0],
                'default_prep_thresholds' => $prep[0], 'screen_receipts' => $phase4 && $this->settings->get('monitor.screen_receipts') === 1],
        ];
    }

    /** Monitoring health shown on every screen: collection, coverage, configuration evidence. */
    public function health(Carbon $now): array
    {
        $global = CollectorState::query()->find(CollectorStateRepository::GLOBAL);
        $last = $global?->last_success_at;
        $age = $last === null ? null : (int) $now->diffInSeconds($last, true);
        $maxLag = (int) config('kitchen.collector.coverage_max_lag_seconds', 300);
        $state = match (true) {
            $last === null => 'unavailable',
            $age <= 30 => 'live',
            $age <= $maxLag => 'delayed',
            default => 'stale',
        };
        $period = CoveragePeriod::query()->where('stream', KitchenSync::LINES)->orderByDesc('covered_from')->first(['covered_from', 'covered_to', 'ended_reason']);
        $config = (new ConfigTimeline())->freshness($this->settings->get('routing.stale_after_seconds'), $now->format('Y-m-d H:i:s'));

        return [
            'collector' => ['state' => $state, 'last_success_at' => $last?->toIso8601String(), 'age_seconds' => $age,
                'last_error_code' => $global?->last_error_code, 'enabled' => (bool) config('kitchen.collector.enabled')],
            'coverage' => ['covered' => $period !== null && $period->covered_to === null && $state !== 'stale' && $state !== 'unavailable',
                'since' => $period?->covered_from?->toIso8601String(), 'ended_at' => $period?->covered_to?->toIso8601String(), 'ended_reason' => $period?->ended_reason],
            'config' => ['state' => $config['state'], 'last_success_at' => $config['last_success_at'] ? Carbon::parse($config['last_success_at'])->toIso8601String() : null],
        ];
    }

    /** Record that a station screen polled (cache only, at most every 15 s per station). */
    public static function screenPolled(int $stationId, string $now): void
    {
        $key = "kitchen.monitor.seen.{$stationId}";
        $prev = Cache::get($key);
        if ($prev === null || Carbon::parse($now)->diffInSeconds(Carbon::parse($prev), true) >= 15) {
            Cache::put($key, $now, 3600);
        }
    }

    public static function screenSeen(int $stationId): ?string
    {
        $v = Cache::get("kitchen.monitor.seen.{$stationId}");

        return $v === null ? null : Carbon::parse($v)->toIso8601String();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /** @return array{state: string, effective: ?float, voided: float, evidence: string, reason: ?string} */
    public static function voidState(SourceLine $l, ?SalesLineSnapshot $s, ?BillSnapshot $bill, bool $linked): array
    {
        $sent = (float) $l->quantity_sent;
        if ($bill?->void_check) {
            return ['state' => 'bill_void', 'effective' => 0.0, 'voided' => $sent, 'evidence' => 'confirmed', 'reason' => $bill->void_reason];
        }
        if (! $linked || $s === null) {
            return ['state' => 'unavailable', 'effective' => null, 'voided' => 0.0, 'evidence' => 'unavailable',
                'reason' => 'No sales-line link: voids cannot be detected for this line.'];
        }
        $effective = max(0.0, $s->effectiveQuantity());
        $state = match (true) {
            $effective <= 0 => 'full',
            $effective < $sent => 'partial',
            default => 'none',
        };

        return ['state' => $state, 'effective' => $effective, 'voided' => (float) $s->void_quantity, 'evidence' => 'confirmed', 'reason' => $s->void_reason];
    }

    private function state(WorkItem $w, array $void, Carbon $now, array $t): string
    {
        if ($w->cancel_notice === 'required') {
            return 'cancel_notice';
        }
        if (in_array($void['state'], ['full', 'bill_void'], true)) {
            return 'cancelled';
        }
        if (in_array($w->status, ['acknowledged', 'preparing', 'ready'], true)) {
            return $w->status;
        }
        if ($w->eligible_at === null || in_array($w->timing_basis, ['outside_coverage', 'unavailable'], true)) {
            return $w->eligible_at !== null && $w->eligible_at->gt($now) ? 'scheduled' : 'untimed';
        }
        if ($w->eligible_at->gt($now)) {
            return 'scheduled';
        }
        $elapsed = (int) $w->eligible_at->diffInSeconds($now, true);

        return match (true) {
            $elapsed >= $t['overdue'] => 'overdue',
            $elapsed >= $t['warning'] => 'warning',
            default => 'normal',
        };
    }

    private function card(string $key, int $stationKey, ?Station $station, ?SourceOrder $order, array $items, Collection $sends, Collection $bills, Collection $voidSends, array $links, array $recovery = []): array
    {
        $bill = $order?->quinos_sales_id_at_send;
        $siblings = $bill ? ($sends->get($bill) ?? collect()) : collect();
        $seq = $order ? $siblings->search(fn ($o) => $o->id === $order->id) : false;
        $billNow = $bill ? $bills->get($bill) : null;
        $flat = [];
        foreach ($items as $i) {
            $flat[] = $i;
            foreach ([...$i['children'], ...$i['instructions']] as $c) {
                $flat[] = $c;
            }
        }
        $states = array_map(static fn ($i) => $i['state'], $flat);
        $pending = array_filter($states, static fn ($s) => ! in_array($s, ['acknowledged', 'preparing', 'ready', 'cancelled'], true));
        $worst = 'cancelled';
        foreach ($states as $s) {
            if (self::STATE_ORDER[$s] > self::STATE_ORDER[$worst]) {
                $worst = $s;
            }
        }
        // Station-order readiness is derived from its required (top-level, not cancelled) items.
        $required = array_values(array_filter($items, static fn ($i) => ! in_array($i['state'], ['cancelled'], true)));
        $readyItems = array_filter($required, static fn ($i) => $i['state'] === 'ready');
        $ids = static fn (string $a) => array_values(array_map(static fn ($i) => $i['work_item_id'], array_filter($items, static fn ($i) => $i['actions'][$a] ?? false)));
        $eligible = array_filter(array_map(static fn ($i) => $i['eligible_at'], $flat));
        sort($eligible);
        $canRecover = ($links['recovery'] ?? false) && $order !== null && $stationKey > 0;

        return [
            'key' => $key,
            'station' => $station ? ['id' => $station->id, 'code' => $station->code, 'name' => $station->name] : null,
            'unassigned' => $stationKey === WorkItem::UNASSIGNED,
            'order' => $order ? [
                'id' => $order->id, 'quinos_kitchen_order_id' => (int) $order->quinos_kitchen_order_id, 'order_no' => $order->order_no,
                'table' => $order->table_name_at_send, 'table_now' => $billNow?->table_name, 'type' => $order->type, 'customer' => $order->customer_name, 'pax' => $order->pax,
                'bill' => $bill, 'bill_closed' => (bool) $billNow?->closed, 'sent_at' => $order->source_created_at?->toIso8601String(),
                'send_seq' => $seq === false ? null : $seq + 1, 'send_count' => $siblings->count(),
                'other_sends' => $siblings->filter(fn ($o) => $o->id !== $order->id)->map(fn ($o) => ['order_no' => $o->order_no,
                    'quinos_kitchen_order_id' => (int) $o->quinos_kitchen_order_id, 'sent_at' => $o->source_created_at?->toIso8601String()])->values()->all(),
                'void_sends' => ($voidSends->get((int) $bill) ?? collect())->map(fn ($l) => ['description' => $l->description, 'quantity' => (float) $l->quantity_sent])->values()->all(),
            ] : null,
            'eligible_at' => $eligible[0] ?? null,
            'state' => $worst,
            'pending' => count($pending),
            'items' => $items,
            'ackable_ids' => array_values(array_map(static fn ($i) => $i['work_item_id'], array_filter($items, static fn ($i) => $i['ackable']))),
            'readiness' => ['required' => count($required), 'ready' => count($readyItems), 'all_ready' => $required !== [] && count($readyItems) === count($required)],
            'action_ids' => ['ack_start' => $ids('ack_start'), 'start' => $ids('start'), 'ready' => $ids('ready'),
                'cancel_ack' => array_values(array_map(static fn ($i) => $i['work_item_id'], array_filter($flat, static fn ($i) => $i['actions']['cancel_ack'] ?? false)))],
            'links' => [
                'investigation' => ($links['investigation'] ?? false) && $bill ? route('kitchen.investigation.show', $bill) : null,
                'exceptions' => ($links['exceptions'] ?? false) && $bill ? route('kitchen.exceptions', ['q' => $bill, 'queue' => 'all']) : null,
                // The Recovery Centre page of this send at this station: a request there goes through RecoveryService (no shortcut).
                'recovery' => $canRecover ? route('kitchen.recovery.show', [$order->id, $stationKey]) : null,
            ],
            'recovery' => $canRecover ? \App\Services\Kitchen\Recovery\RecoverySummary::aggregate(array_merge(...array_map(static fn ($i) => $recovery[$i['work_item_id']] ?? [], $flat))) : null,
        ];
    }

    /** Search by bill, table, order number, item and station (supervisor view). */
    private function filter(array $cards, array $opt): array
    {
        $q = mb_strtolower(trim((string) ($opt['q'] ?? '')));
        $station = $opt['station'] ?? null;

        return array_values(array_filter($cards, function ($c) use ($q, $station) {
            if ($station !== null && ($station === 0 ? ! $c['unassigned'] : ($c['station']['id'] ?? null) !== $station)) {
                return false;
            }
            if ($q === '') {
                return true;
            }
            $hay = [(string) ($c['order']['bill'] ?? ''), (string) ($c['order']['order_no'] ?? ''), (string) ($c['order']['quinos_kitchen_order_id'] ?? ''),
                (string) ($c['order']['table'] ?? ''), (string) ($c['order']['table_now'] ?? ''), (string) ($c['station']['code'] ?? ''), (string) ($c['station']['name'] ?? '')];
            foreach ($c['items'] as $i) {
                $hay[] = (string) $i['description'];
                foreach ($i['children'] as $ch) {
                    $hay[] = (string) $ch['description'];
                }
            }

            return str_contains(mb_strtolower(implode("\n", $hay)), $q);
        }));
    }

    /** @return list<string> */
    public static function modifiers(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode('|', $raw)), static fn ($m) => $m !== ''));
    }
}
