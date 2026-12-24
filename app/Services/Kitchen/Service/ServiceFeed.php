<?php

namespace App\Services\Kitchen\Service;

use App\Models\Kitchen\ServiceEvent;
use App\Models\Kitchen\ServiceLine;
use App\Models\Kitchen\Station;
use App\Models\StaffUser;
use App\Services\Kitchen\Expo\Coordination;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\Quantity;
use Illuminate\Support\Carbon;

/**
 * Data of the Expo collection view and the runner page (phase6b-implementation.md, sections 6-7).
 * APPLICATION database only, like the Expo and monitor feeds: no Quinos query, nothing written. A
 * fixed number of queries for any number of orders. Readiness comes from the station work items
 * (Coordination) and the service counters (ServiceLedger), computed on each request.
 *
 * Scope: an item is shown only when every station that prepares it is in the viewer's scope; an
 * order that also has items elsewhere is labelled "Partial view" and those items are counted, never
 * described. Portions collected by other people are shown only to those who may act on them
 * (kitchen.service.view_all, a shared screen, a supervisor).
 *
 * Visual timing only (Ready, Waiting for collection, Collection overdue; Awaiting delivery, Delivery
 * overdue) from the proposed thresholds. No exception is raised from elapsed time here.
 */
final class ServiceFeed
{
    public const FILTERS = ['all', 'waiting', 'in_hand', 'returned', 'review'];

    public function __construct(private readonly KitchenSettings $settings, private readonly Coordination $coordination, private readonly ServiceLedger $ledger,
        private readonly MonitorFeed $monitor)
    {
    }

    /**
     * Expo collection view: orders with portions waiting for collection, in hand, returned or under review, and the
     * rest of their work.
     *
     * @param array{q?: ?string, station?: ?int, filter?: ?string} $opt
     */
    public function collection(ServiceAccess $access, array $opt, string $now): array
    {
        $ctx = $this->context($access, $now);
        $q = mb_strtolower(trim((string) ($opt['q'] ?? '')));
        $station = $opt['station'] ?? null;
        $filter = in_array($opt['filter'] ?? 'all', self::FILTERS, true) ? ($opt['filter'] ?? 'all') : 'all';
        $recentFrom = Carbon::parse($now)->subMinutes($this->settings->get('service.collected_visible_minutes'));

        $out = [];
        $totals = ['waiting' => 0.0, 'in_hand' => 0.0, 'returned' => 0.0, 'review' => 0, 'orders' => 0];
        foreach ($ctx['groups'] as $g) {
            $items = [];
            $hidden = 0;
            foreach ($g['items'] as $i) {
                $p = $ctx['positions'][$i['source_line_id']] ?? null;
                if ($p === null) {
                    continue;
                }
                if (! $p['in_scope'] && $p['station_keys'] !== []) {
                    $hidden++;
                    continue;
                }
                if (in_array($i['state'], ['excluded'], true) && $p['service_line_id'] === null) {
                    continue;   // cancelled or not counted, never handled: nothing to show at the pass
                }
                $items[] = $this->itemView($g, $i, $p, $ctx, $now);
            }
            if ($items === []) {
                continue;
            }
            $sum = $this->summary($items);
            $active = Quantity::milli($sum['waiting']) > 0 || Quantity::milli($sum['in_hand']) > 0 || Quantity::milli($sum['returned']) > 0 || $sum['review'] > 0;
            $recent = $sum['last_event_at'] !== null && Carbon::parse($sum['last_event_at'])->gte($recentFrom);
            if (! $active && ! $recent && ! $this->onPass($g)) {
                continue;
            }
            $view = $this->groupView($g, $items, $sum, $hidden, $ctx, $now);
            if (! $this->matches($view, $q, $station, $filter)) {
                continue;
            }
            $out[] = $view;
            $totals['waiting'] = Quantity::add($totals['waiting'], $sum['waiting']);
            $totals['in_hand'] = Quantity::add($totals['in_hand'], $sum['in_hand']);
            $totals['returned'] = Quantity::add($totals['returned'], $sum['returned']);
            $totals['review'] += $sum['review'];
            $totals['orders']++;
        }
        usort($out, static function ($a, $b) {
            $rank = static fn ($g) => match (true) {
                $g['service']['review'] > 0 => 0, Quantity::milli($g['service']['returned']) > 0 => 1, Quantity::milli($g['service']['waiting']) > 0 => 2,
                Quantity::milli($g['service']['in_hand']) > 0 => 3, default => 4,
            };

            return [$rank($a), $a['ready_since'] ?? $a['eligible_at'] ?? ''] <=> [$rank($b), $b['ready_since'] ?? $b['eligible_at'] ?? ''];
        });
        // Phase 6D: every order stays reachable: pages of max_items, never a silent cut ('truncated': more than one
        // page, or the open-service bound below was reached, which the screen states).
        $max = max(1, (int) config('kitchen.service.max_items', 200));
        $pages = max(1, (int) ceil(count($out) / $max));
        $page = min($pages, max(1, (int) ($opt['page'] ?? 1)));
        $content = ['groups' => array_slice($out, ($page - 1) * $max, $max), 'truncated' => count($out) > $max || $this->outstandingTruncated, 'totals' => $totals, 'provisional' => $ctx['provisional'],
            'total' => count($out), 'page' => $page, 'pages' => $pages, 'per_page' => $max, 'open_service_bound' => $this->outstandingTruncated ? self::OUTSTANDING_SENDS : null];

        return $this->wrap($content, $ctx, $now);
    }

    /** Runner page: my collected items, items awaiting delivery, ready items per station, returns, reviews and recent history. */
    public function runner(ServiceAccess $access, string $now): array
    {
        $ctx = $this->context($access, $now);
        $me = (int) $access->staff()->id;
        $mine = [];
        $others = [];
        $othersCount = 0;
        $ready = [];
        $returns = [];
        $reviews = [];
        foreach ($ctx['groups'] as $g) {
            foreach ($g['items'] as $i) {
                $p = $ctx['positions'][$i['source_line_id']] ?? null;
                if ($p === null || (! $p['in_scope'] && $p['station_keys'] !== [])) {
                    continue;
                }
                $v = null;
                $mk = function () use (&$v, $g, $i, $p, $ctx, $now) {
                    return $v ??= $this->itemView($g, $i, $p, $ctx, $now) + ['group' => $this->brief($g)];
                };
                $myQty = (float) ($p['holdings'][$me] ?? 0);
                if (Quantity::milli($myQty) > 0) {
                    $mine[] = $mk() + ['my_quantity' => Quantity::of($myQty)];
                }
                $otherQty = Quantity::sub((float) $p['in_hand'], $myQty);
                if (Quantity::milli($otherQty) > 0) {
                    $othersCount++;
                    if ($access->seesOthers()) {
                        $others[] = $mk() + ['others_quantity' => Quantity::of($otherQty)];
                    }
                }
                if (Quantity::milli($p['waiting']) > 0) {
                    foreach ($p['station_keys'] ?: [0] as $sid) {
                        $ready[$sid][] = $mk();
                    }
                }
                if (Quantity::milli($p['return_pending']) > 0) {
                    $returns[] = $mk();
                }
                if ($p['state'] === 'supervisor_review' && $access->supervisor()) {
                    $reviews[] = $mk();
                }
            }
        }
        $byWait = static fn ($a, $b) => [$a['collected_at'] ?? $a['ready_since'] ?? ''] <=> [$b['collected_at'] ?? $b['ready_since'] ?? ''];
        usort($mine, $byWait);
        usort($others, $byWait);
        $stations = Station::query()->whereIn('id', array_keys($ready))->get(['id', 'code', 'name'])->keyBy('id');
        $readyOut = [];
        foreach ($ready as $sid => $list) {
            usort($list, static fn ($a, $b) => ($a['ready_since'] ?? '') <=> ($b['ready_since'] ?? ''));
            $st = $stations->get($sid);
            $readyOut[] = ['station' => $st ? ['id' => $st->id, 'code' => $st->code, 'name' => $st->name] : null, 'items' => array_slice($list, 0, 60), 'count' => count($list)];
        }
        $content = [
            'mine' => $mine, 'others' => $others, 'others_count' => $othersCount, 'others_visible' => $access->seesOthers(),
            'ready' => $readyOut, 'returns' => $returns, 'reviews' => $reviews,
            'history' => $this->history($access, $now),
            'provisional' => $ctx['provisional'], 'truncated' => $this->outstandingTruncated,
        ];

        return $this->wrap($content, $ctx, $now);
    }

    /** Recent service events: one's own, or (kitchen.service.history) anyone's at stations in scope. */
    public function history(ServiceAccess $access, string $now, int $limit = 30): array
    {
        $from = Carbon::parse($now)->subHours((int) config('kitchen.service.recent_hours', 4))->format('Y-m-d H:i:s');
        $all = $access->has(ServiceAccess::PERM_HISTORY) || $access->supervisor();
        $events = ServiceEvent::query()->with(['handler:id,name', 'actor:id,name', 'line:id,source_line_id,service_mode'])->where('created_at', '>=', $from)
            ->when(! $all, fn ($q) => $q->where(fn ($q) => $q->where('actor_staff_id', $access->staff()->id)->orWhere('handler_staff_id', $access->staff()->id)))
            ->orderByDesc('id')->limit($limit * 3)->get();
        $scope = $access->allStations() ? null : array_flip($access->stationIds());
        $out = [];
        foreach ($events as $e) {
            $keys = array_filter(array_map('intval', explode(',', (string) $e->station_keys)));
            if ($scope !== null && ($keys === [] || array_diff($keys, array_keys($scope)) !== [])) {
                continue;
            }
            $out[] = ['id' => $e->id, 'event' => $e->event, 'label' => ServiceEvent::LABELS[$e->event] ?? $e->event, 'quantity' => $e->quantity === null ? null : Quantity::of($e->quantity),
                'description' => $e->details['description'] ?? null, 'table' => $e->table_at_action, 'order_no' => $e->details['order_no'] ?? null,
                'handler' => $e->handler?->name, 'actor' => $e->actor?->name, 'basis' => $e->handler_basis, 'reason' => $e->reason,
                'at' => $e->created_at?->toIso8601String()];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    // ── Building blocks ─────────────────────────────────────────────────────────────

    /** Groups (full truth) and the service position of every item, for the sends on the pass. */
    private function context(ServiceAccess $access, string $now): array
    {
        $nowC = Carbon::parse($now);
        $health = $this->monitor->health($nowC);
        $provisional = in_array($health['collector']['state'], ['stale', 'unavailable'], true);
        $active = $this->coordination->activeSends($now);
        $sends = array_values(array_unique(array_merge($active, $this->coordination->outstandingSends($now, $active), $this->openServiceSends($now))));
        sort($sends);
        $groups = $this->coordination->groups($sends, $now, null, ['exceptions' => true, 'links' => $access->links()]);
        $lineIds = [];
        foreach ($groups as $g) {
            foreach ($g['items'] as $i) {
                $lineIds[] = (int) $i['source_line_id'];
            }
        }
        $service = ServiceLedger::lines($lineIds);
        $inHand = array_values(array_map(static fn ($l) => (int) $l->id, array_filter($service, static fn ($l) => Quantity::milli($l->qty_collected - $l->qty_served - $l->qty_returned) > 0)));
        $holdings = ServiceLedger::holdings($inHand);
        $provisionalRecords = ServiceLedger::provisionalRecords(array_values(array_map(static fn ($l) => (int) $l->id, $service)));
        $scope = $access->allStations() ? null : $access->stationIds();
        $current = $this->ledger->currentMode();
        $positions = [];
        foreach ($groups as $g) {
            foreach ($g['items'] as $i) {
                $line = $service[$i['source_line_id']] ?? null;
                $positions[$i['source_line_id']] = $this->ledger->position($g, $i, $line, $scope, $provisional, $current, $line ? ($holdings[$line->id] ?? []) : [],
                    $line ? ($provisionalRecords[$line->id] ?? 0) : 0);
            }
        }
        // Latest collection (time, table, collector) and open problem reports of items in hand.
        $collected = [];
        $problems = [];
        if ($inHand !== []) {
            foreach (ServiceEvent::query()->whereIn('service_line_id', $inHand)->whereIn('event', ['collected', 'problem_reported'])->orderBy('id')
                ->get(['id', 'service_line_id', 'event', 'table_at_action', 'handler_staff_id', 'created_at', 'reason']) as $e) {
                if ($e->event === 'collected') {
                    $collected[$e->service_line_id] = $e;
                    unset($problems[$e->service_line_id]);   // a problem before a later collection is no longer the open one
                } else {
                    $problems[$e->service_line_id] = $e;
                }
            }
        }
        $names = [];
        foreach ($positions as $p) {
            foreach (array_keys($p['holdings']) as $sid) {
                $names[$sid] = true;
            }
        }
        $names = $names === [] ? [] : StaffUser::query()->whereIn('id', array_keys($names))->pluck('name', 'id')->all();
        $stations = Station::query()->get(['id', 'code', 'name'])->keyBy('id');

        return ['groups' => $groups, 'positions' => $positions, 'provisional' => $provisional, 'health' => $health, 'collected' => $collected, 'problems' => $problems,
            'names' => $names, 'stations' => $stations, 'access' => $access,
            'thresholds' => ['waiting' => (int) $this->settings->get('expo.collection_waiting_minutes'), 'overdue' => max((int) $this->settings->get('expo.collection_waiting_minutes'), (int) $this->settings->get('expo.collection_overdue_minutes')),
                'delivery_waiting' => (int) $this->settings->get('service.delivery_waiting_minutes'),
                'delivery_overdue' => max((int) $this->settings->get('service.delivery_waiting_minutes'), (int) $this->settings->get('service.delivery_overdue_minutes'))]];
    }

    /**
     * Sends with portions still in hand (collected, not yet served, handed over or returned), returned awaiting a decision,
     * or under review: OUTSTANDING until genuinely completed or resolved, with no time limit (a delivery is never dropped
     * because it is old). Bounded by count, oldest kept first; the feed says when the bound was reached.
     */
    private function openServiceSends(string $now): array
    {
        $max = self::OUTSTANDING_SENDS;
        $ids = ServiceLine::query()
            ->where(fn ($q) => $q->whereRaw('qty_collected - qty_served - qty_returned > 0.0005')->orWhereRaw('qty_returned - qty_released - qty_withdrawn > 0.0005')
                ->orWhere('needs_review', true))
            ->groupBy('source_order_id')->orderByRaw('MIN(last_event_at)')->limit($max + 1)->pluck('source_order_id')->map(fn ($id) => (int) $id)->all();
        $this->outstandingTruncated = count($ids) > $max;

        return array_slice($ids, 0, $max);
    }

    /** At most this many sends with outstanding service are loaded per feed (the oldest first). */
    public const OUTSTANDING_SENDS = 300;

    private bool $outstandingTruncated = false;

    private function itemView(array $g, array $i, array $p, array $ctx, string $now): array
    {
        $nowC = Carbon::parse($now);
        $reqs = array_values(array_filter($i['requirements'], static fn ($r) => $r['state'] !== 'excluded' && $r['station_key'] > 0));
        $readyTimes = array_values(array_filter(array_map(static fn ($r) => $r['ready_at'] ?? $r['done_at'], $reqs)));
        rsort($readyTimes);
        $since = Quantity::milli($p['waiting']) > 0 ? ($readyTimes[0] ?? $g['done_at'] ?? $g['last_done_at']) : null;
        $minutes = $since !== null ? max(0, (int) floor(Carbon::parse($since)->diffInSeconds($nowC, false) / 60)) : null;
        $t = $ctx['thresholds'];
        $level = $minutes === null || $g['historical'] ? null : ($minutes >= $t['overdue'] ? 'overdue' : ($minutes >= $t['waiting'] ? 'waiting' : 'ready'));
        $coll = $p['service_line_id'] !== null ? ($ctx['collected'][$p['service_line_id']] ?? null) : null;
        $inHandMin = $coll !== null && Quantity::milli($p['in_hand']) > 0 ? max(0, (int) floor($coll->created_at->diffInSeconds($nowC, false) / 60)) : null;
        $deliveryLevel = $inHandMin === null ? null : ($inHandMin >= $t['delivery_overdue'] ? 'overdue' : ($inHandMin >= $t['delivery_waiting'] ? 'waiting' : 'in_hand'));
        $problem = $p['service_line_id'] !== null ? ($ctx['problems'][$p['service_line_id']] ?? null) : null;
        $access = $ctx['access'];
        $holders = [];
        foreach ($p['holdings'] as $sid => $q) {
            if ($access->seesOthers() || $sid === (int) $access->staff()->id) {
                $holders[] = ['id' => $sid, 'name' => $ctx['names'][$sid] ?? ('staff #' . $sid), 'quantity' => Quantity::of($q)];
            }
        }
        $tableNow = $g['table']['now'] ?? $g['table']['at_send'];
        $tableCollected = $coll?->table_at_action;

        return [
            'line' => (int) $i['source_line_id'], 'description' => $i['description'], 'quantity_sent' => $i['quantity_sent'], 'effective' => $p['effective'],
            'modifiers' => $i['modifiers'], 'children' => $i['children'], 'instructions' => $i['instructions'], 'notes' => $i['notes'],
            'coordination' => ['state' => $i['state'], 'ready_qty' => $i['ready_qty'], 'exclusion' => $i['exclusion']],
            'stations' => array_values(array_map(static fn ($r) => ['id' => $r['station']['id'] ?? null, 'code' => $r['station']['code'] ?? null, 'name' => $r['station']['name'] ?? null,
                'state' => $r['state'], 'label' => $r['label'], 'ready' => $r['ready'], 'cancel' => $r['cancel']], $reqs)),
            'service' => array_intersect_key($p, array_flip(['state', 'label', 'mode', 'mode_label', 'mode_basis', 'mode_fixed', 'waiting', 'in_hand', 'return_pending', 'served_total',
                'releasable', 'not_ready', 'gate', 'gate_label', 'confirm', 'cancel_after', 'cancel_excess', 'issues', 'review_reason', 'version', 'fingerprint', 'counters',
                'source_evidence', 'provisional_records'])),
            'holders' => $holders,
            'ready_since' => $since, 'waiting_minutes' => $minutes, 'collection_level' => $level,
            'collected_at' => $coll?->created_at?->toIso8601String(), 'in_hand_minutes' => $inHandMin, 'delivery_level' => $deliveryLevel,
            'table_at_collection' => $tableCollected, 'destination_changed' => $tableCollected !== null && $tableNow !== null && mb_strtolower(trim($tableCollected)) !== mb_strtolower(trim((string) $tableNow)),
            'problem' => $problem ? ['kind' => $problem->reason, 'at' => $problem->created_at?->toIso8601String()] : null,
            'cancellation' => array_filter($reqs, static fn ($r) => $r['cancel'] !== null) !== [] || $p['cancel_after'] !== null,
            'actions' => $this->actions($p, $access),
        ];
    }

    /** What this viewer may do with the item now (the server checks everything again on submit). */
    private function actions(array $p, ServiceAccess $access): array
    {
        $direct = $p['mode'] === ServiceLine::MODE_DIRECT;
        $take = $p['mode'] === ServiceLine::MODE_TAKEAWAY;
        $waiting = Quantity::milli($p['waiting']) > 0;
        $inHand = Quantity::milli($p['in_hand']) > 0;
        $review = $p['cancel_after'] !== null || $p['issues'] !== [];
        $mineOrOthers = $inHand && (isset($p['holdings'][(int) $access->staff()->id]) || $access->seesOthers());
        $stale = $p['gate'] === 'source_stale';
        $blocked = $p['gate'] !== null && isset(ServiceLedger::GATE_RESULTS[$p['gate']]) && ! $stale;
        $decide = $p['source_evidence'] !== 'stale';

        return [
            // While collection from Quinos is stale, "collect" only records food ALREADY taken, as provisional (the sheet says so).
            'collect' => $waiting && ! $direct && ! $review && ! $blocked && $access->can('collect'),
            'serve_direct' => $waiting && ! $review && ! $blocked && $access->can('serve_direct') && ($direct || $access->canDirectOverride()),
            'provisional_only' => $stale,
            'serve' => $mineOrOthers && ! $take && ! $review && $access->can('serve'),
            'handover' => $mineOrOthers && $take && ! $review && $access->can('handover'),
            'return' => $mineOrOthers && $access->can('return'),
            'problem' => ($inHand || $waiting) && $access->can('problem'),
            'incorrect_delivery' => Quantity::milli($p['served_total']) > 0 && $access->can('incorrect_delivery'),
            'complaint' => Quantity::milli($p['served_total']) > 0 && $access->can('complaint'),
            'release' => Quantity::milli($p['return_pending']) > 0 && $decide && $access->can('release') && ! $access->sharedScreen(),
            'withdraw' => Quantity::milli($p['return_pending']) > 0 && $access->can('withdraw') && ! $access->sharedScreen(),
            'resolve' => $p['state'] === 'supervisor_review' && $decide && $access->can('resolve') && ! $access->sharedScreen(),
            'correct' => $p['service_line_id'] !== null && $access->can('correct') && ! $access->sharedScreen(),
        ];
    }

    private function summary(array $items): array
    {
        $s = ['waiting' => 0.0, 'in_hand' => 0.0, 'returned' => 0.0, 'served' => 0.0, 'not_ready' => 0.0, 'review' => 0, 'items' => count($items), 'collectible' => 0, 'last_event_at' => null];
        foreach ($items as $i) {
            $sv = $i['service'];
            $s['waiting'] = Quantity::add($s['waiting'], $sv['waiting']);
            $s['in_hand'] = Quantity::add($s['in_hand'], $sv['in_hand']);
            $s['returned'] = Quantity::add($s['returned'], $sv['return_pending']);
            $s['served'] = Quantity::add($s['served'], $sv['served_total']);
            $s['not_ready'] = Quantity::add($s['not_ready'], $sv['not_ready']);
            $s['review'] += (int) ($sv['state'] === 'supervisor_review');
            $s['collectible'] += (int) (($i['actions']['collect'] || $i['actions']['serve_direct']) && ! $i['actions']['provisional_only']);
        }

        return $s;
    }

    private function groupView(array $g, array $items, array $sum, int $hidden, array $ctx, string $now): array
    {
        $lines = array_column($items, 'line');
        $last = null;
        foreach ($lines as $l) {
            $p = $ctx['positions'][$l];
            if ($p['last_event_at'] !== null && ($last === null || $p['last_event_at'] > $last)) {
                $last = $p['last_event_at'];
            }
        }
        $sum['last_event_at'] = $last;
        $readySince = array_values(array_filter(array_column($items, 'ready_since')));
        sort($readySince);
        $state = match (true) {
            $sum['review'] > 0 => 'supervisor_review',
            Quantity::milli($sum['returned']) > 0 => 'returned_to_pass',
            Quantity::milli($sum['waiting']) > 0 && Quantity::milli($sum['in_hand'] + $sum['served']) > 0 => 'partially_collected',
            Quantity::milli($sum['waiting']) > 0 => 'ready_for_collection',
            Quantity::milli($sum['in_hand']) > 0 && Quantity::milli($sum['served']) > 0 => 'partially_served',
            Quantity::milli($sum['in_hand']) > 0 => 'collected',
            Quantity::milli($sum['served']) > 0 && Quantity::milli($sum['not_ready']) > 0 => 'partially_served',
            Quantity::milli($sum['served']) > 0 => 'served',
            default => 'not_ready',
        };

        return $this->brief($g) + [
            'coordination' => ['state' => $hidden > 0 ? 'restricted' : $g['state'], 'label' => $hidden > 0 ? Coordination::GROUP_LABELS['restricted'] : $g['label'],
                'review_reason' => $g['review_reason'], 'missing' => $g['missing'] ?? [], 'release' => $g['release']],
            'service' => $sum + ['state' => $state, 'label' => ServiceLedger::STATE_LABELS[$state]],
            'hidden_items' => $hidden,
            'ready_since' => $readySince[0] ?? null,
            'eligible_at' => $g['eligible_at'],
            'items' => $items,
            'links' => $g['links'],
            'flags' => ['cancellation' => $g['flags']['cancellation'], 'open_exceptions' => $g['flags']['open_exceptions'], 'missing_record' => $g['flags']['missing_record']],
        ];
    }

    /** Something of the order is ready at a station (or the order is held at the point of release): the pass sees it and what is still to come. */
    private function onPass(array $g): bool
    {
        if (in_array($g['state'], ['awaiting_confirmation', 'partial', 'check_at_pass', 'ready_unverified', 'ready'], true)) {
            return true;
        }
        // Held (cancellation to confirm, review) after a station already produced something: the plate may be at the pass.
        $held = in_array($g['state'], ['cancellation_pending', 'needs_review'], true);
        foreach ($g['items'] as $i) {
            foreach ($i['requirements'] as $r) {
                if ($r['state'] !== 'excluded' && Quantity::milli((float) ($r['ready'] ?? 0)) > 0) {
                    return true;
                }
                if ($held && (($r['ready_at'] ?? null) !== null || ($r['done_at'] ?? null) !== null || Quantity::milli((float) ($r['started'] ?? 0)) > 0)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function brief(array $g): array
    {
        return ['key' => $g['key'], 'send' => $g['send'], 'bill' => $g['bill'], 'table' => $g['table'], 'type' => $g['type'], 'customer' => $g['customer'], 'pax' => $g['pax'],
            'historical' => $g['historical']];
    }

    private function matches(array $v, string $q, ?int $station, string $filter): bool
    {
        $s = $v['service'];
        $ok = match ($filter) {
            'waiting' => Quantity::milli($s['waiting']) > 0,
            'in_hand' => Quantity::milli($s['in_hand']) > 0,
            'returned' => Quantity::milli($s['returned']) > 0,
            'review' => $s['review'] > 0,
            default => true,
        };
        if (! $ok) {
            return false;
        }
        if ($station !== null && array_filter($v['items'], static fn ($i) => array_filter($i['stations'], static fn ($st) => $st['id'] === $station) !== []) === []) {
            return false;
        }
        if ($q === '') {
            return true;
        }
        $hay = [(string) $v['bill']['original'], (string) $v['bill']['current'], (string) $v['send']['order_no'], (string) $v['table']['at_send'], (string) $v['table']['now'], (string) $v['customer']];
        foreach ($v['items'] as $i) {
            $hay[] = (string) $i['description'];
        }

        return str_contains(mb_strtolower(implode("\n", $hay)), $q);
    }

    private function wrap(array $content, array $ctx, string $now): array
    {
        return $content + [
            'version' => sha1(json_encode($content)),
            'server_time' => Carbon::parse($now)->toIso8601String(),
            'health' => $ctx['health'],
            'settings' => ['refresh_seconds' => $this->settings->get('monitor.refresh_seconds'), 'hidden_refresh_seconds' => $this->settings->get('monitor.hidden_refresh_seconds'),
                'thresholds' => $ctx['thresholds'] + ['proposed' => true]],
        ];
    }
}
