<?php

namespace App\Services\Kitchen\Expo;

use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\Quantity;
use Illuminate\Support\Carbon;

/**
 * The Expo Display's data (phase6a-implementation.md, sections 6 and 8), built from the APPLICATION
 * database only, like the Live Kitchen Monitor: no method here opens a Quinos connection, so any
 * number of Expo screens add no Quinos query.
 *
 * Scope: the groups are computed with the viewer's station scope, so a station outside it is never
 * described and a group that needs it is shown as a partial view, never as Ready. A group that
 * involves no station in scope is not shown at all.
 *
 * Visibility (phase6a-implementation.md, section 16.2): open groups stay while their work is in the
 * monitor window; completed groups (ready, ready at tracked stations) stay on the main board until the
 * historical display boundary (expo.display_boundary_minutes) and are then listed in the Outstanding
 * view until the monitor window ends. Collection is not recorded before Phase 6B, so neither ageing,
 * bill closure nor leaving the board is ever treated as collection or service. Groups imported outside
 * monitoring coverage and never touched by staff are not live work: they are listed only under
 * Outstanding, marked as imported, with no waiting time. Fully cancelled groups stay for
 * expo.cancelled_visible_minutes. Nothing is deleted.
 *
 * Collection timing (Ready, Waiting for collection, Collection overdue) is visual only, from proposed
 * thresholds: no exception is raised until collection tracking and business thresholds are approved.
 *
 * While collection is stale the feed is marked provisional and no group is shown as fully Ready
 * ("ready_unverified"): station progress is local and current, but cancellations and bill movements
 * made in Quinos since the last collection are not known yet.
 */
final class ExpoFeed
{
    public const FILTER_STATES = ['waiting', 'preparing', 'partial', 'ready', 'scheduled', 'review'];

    public const SCOPES = ['active', 'outstanding'];

    /** Group states that are complete at every station (the pass may still be waiting for collection). */
    private const COMPLETE = ['ready', 'ready_unverified', 'check_at_pass'];

    /** Requirement fields sent to the screens. */
    private const REQUIREMENT_FIELDS = ['work_item_id' => 1, 'station' => 1, 'state' => 1, 'label' => 1, 'exclusion' => 1, 'reason' => 1, 'mode' => 1,
        'ready' => 1, 'active' => 1, 'cancel' => 1, 'done_at' => 1, 'readiness' => 1];

    /** Filter state => group states it shows. */
    private const FILTER_MAP = [
        'waiting' => ['waiting'], 'preparing' => ['preparing'], 'partial' => ['partial', 'check_at_pass', 'awaiting_confirmation'], 'ready' => ['ready', 'ready_unverified'],
        'scheduled' => ['scheduled'], 'review' => ['needs_review', 'cancellation_pending', 'restricted'],
    ];

    public function __construct(private readonly KitchenSettings $settings, private readonly Coordination $coordination, private readonly MonitorFeed $monitor)
    {
    }

    /**
     * @param list<int>|null $visible station ids in the viewer's scope (null = every station, including the unassigned queue)
     * @param array{q?: ?string, station?: ?int, type?: ?string, state?: ?string, scope?: ?string, supervisor?: bool, links?: array<string, bool>} $opt
     * @return array<string, mixed>
     */
    public function build(?array $visible, array $opt, string $now): array
    {
        $nowC = Carbon::parse($now);
        $boundary = $nowC->copy()->subMinutes($this->settings->get('expo.display_boundary_minutes'));
        $cancelStart = $nowC->copy()->subMinutes($this->settings->get('expo.cancelled_visible_minutes'));
        $scope = in_array($opt['scope'] ?? 'active', self::SCOPES, true) ? ($opt['scope'] ?? 'active') : 'active';
        $links = $opt['links'] ?? [];
        $groupOpt = ['exceptions' => ($links['exceptions'] ?? false) || ($links['investigation'] ?? false), 'recovery' => $links['recovery'] ?? false, 'links' => $links];
        $health = $this->monitor->health($nowC);
        $provisional = in_array($health['collector']['state'], ['stale', 'unavailable'], true);
        $thresholds = $this->collectionThresholds();

        // Phase 6B refinement (phase6b-implementation.md, section 2): the board and the Outstanding view come from ONE
        // computation over the sends on the board and the sends with completed work beyond the boundary, so the Outstanding
        // count is exactly the groups the Outstanding view lists. Fully cancelled groups and groups whose every portion has
        // left the pass (recorded collection or service) are not outstanding. No caching.
        $activeIds = $this->coordination->activeSends($now);
        $beyondIds = $this->coordination->outstandingSends($now, $activeIds, $visible);
        $onBoard = array_flip($activeIds);
        $serviceOn = \App\Models\Kitchen\WorkItem::serviceReady();
        $recentFrom = $serviceOn ? $nowC->copy()->subMinutes($this->settings->get('service.collected_visible_minutes')) : null;
        $main = [];
        $outstanding = [];
        $groups = $this->prepare($this->coordination->groups(array_values(array_unique([...$activeIds, ...$beyondIds])), $now, $visible, $groupOpt), $visible, $provisional, $nowC, $thresholds);
        if ($serviceOn) {
            $groups = $this->withService($groups);
        }
        foreach ($groups as $g) {
            $where = isset($onBoard[$g['send']['id']]) ? $this->place($g, $boundary, $cancelStart, $recentFrom) : $this->beyond($g);
            match ($where) {
                'main' => $main[] = $g,
                'outstanding' => $outstanding[] = $g,
                default => null,
            };
        }
        $shown = $scope === 'outstanding' ? $outstanding : $main;

        $counts = array_fill_keys(Coordination::GROUP_STATES, 0);
        foreach ($shown as $g) {
            $counts[$g['state']]++;
        }
        $filtered = $this->filter($shown, $opt);
        $rank = array_flip(Coordination::GROUP_STATES);
        usort($filtered, static function ($a, $b) use ($rank) {
            // Ready and partly ready first on the pass, then what needs attention, then the oldest; imported records last.
            $front = static fn ($g) => $g['historical'] ? 2 : (in_array($g['state'], ['ready', 'ready_unverified', 'awaiting_confirmation', 'partial', 'check_at_pass'], true) ? 0 : 1);

            return [$front($a), $rank[$a['state']], $a['eligible_at'] ?? ''] <=> [$front($b), $rank[$b['state']], $b['eligible_at'] ?? ''];
        });
        // Phase 6D: every group stays reachable: pages of max_groups, never a silent cut.
        $max = max(1, (int) config('kitchen.expo.max_groups', 200));
        $pages = max(1, (int) ceil(count($filtered) / $max));
        $page = min($pages, max(1, (int) ($opt['page'] ?? 1)));

        $content = [
            'scope' => $scope,
            'groups' => array_slice($filtered, ($page - 1) * $max, $max),
            'truncated' => count($filtered) > $max,   // more than one page
            'total' => count($filtered),
            'page' => $page, 'pages' => $pages, 'per_page' => $max,
            'counts' => $counts,
            // Outstanding view: completed work past the display boundary, and imported records outside coverage.
            'outstanding' => [
                'on_board' => count(array_filter($outstanding, static fn ($g) => ! $g['historical'])),
                'historical' => count(array_filter($outstanding, static fn ($g) => $g['historical'])),
                'total' => count($outstanding),
            ],
            'attention' => ($opt['supervisor'] ?? false) ? $this->attention($scope === 'outstanding' ? $outstanding : $main, $nowC) : null,
            'provisional' => $provisional,
        ];

        return $content + [
            'version' => sha1(json_encode($content)),
            'server_time' => $nowC->toIso8601String(),
            'health' => $health,
            'settings' => ['refresh_seconds' => $this->settings->get('monitor.refresh_seconds'), 'hidden_refresh_seconds' => $this->settings->get('monitor.hidden_refresh_seconds'),
                'display_boundary_minutes' => $this->settings->get('expo.display_boundary_minutes'),
                'collection' => $thresholds + ['proposed' => true]],
        ];
    }

    /** @return array{waiting_minutes: int, overdue_minutes: int} visual collection thresholds (proposed, not approved) */
    private function collectionThresholds(): array
    {
        $waiting = (int) $this->settings->get('expo.collection_waiting_minutes');

        return ['waiting_minutes' => $waiting, 'overdue_minutes' => max($waiting, (int) $this->settings->get('expo.collection_overdue_minutes'))];
    }

    /**
     * Scope filtering, the stale-collection rule and the visual collection timing, per group.
     *
     * @param list<array<string, mixed>> $groups
     * @return list<array<string, mixed>>
     */
    private function prepare(array $groups, ?array $visible, bool $provisional, Carbon $now, array $thresholds): array
    {
        $out = [];
        foreach ($groups as $g) {
            if ($visible !== null) {
                // Items only at stations outside the scope are not shown; a group with none in scope is not shown at all.
                $all = count($g['items']);
                $g['items'] = array_values(array_filter($g['items'], static fn ($i) => array_filter($i['requirements'], static fn ($r) => $r['state'] !== 'hidden') !== []));
                if ($g['items'] === []) {
                    continue;
                }
                $g['counts']['hidden'] = $all - count($g['items']);   // items not shown at all (only at stations outside the scope)
                foreach ($g['items'] as &$i) {
                    $i['requirements'] = array_values(array_filter($i['requirements'], static fn ($r) => $r['state'] !== 'hidden'));
                    $i['hidden_stations'] = $i['state'] === 'hidden';
                }
                unset($i);
            }
            // Collection stale: cancellations made in Quinos since the last collection are unknown, so Ready cannot be verified.
            if ($provisional && $g['state'] === 'ready') {
                $g['state'] = 'ready_unverified';
                $g['label'] = Coordination::GROUP_LABELS['ready_unverified'];
            }
            $g['collection'] = $this->collection($g, $now, $thresholds);
            // The screens need only these per requirement (the rest stays server-side: checker, group derivation).
            foreach ($g['items'] as &$i) {
                $i['requirements'] = array_map(static fn ($r) => array_intersect_key($r, self::REQUIREMENT_FIELDS), $i['requirements']);
                unset($i['release'], $i['follower_notice']);
            }
            unset($i);
            $out[] = $g;
        }

        return $out;
    }

    /**
     * Visual collection timing of a group complete at the stations. Proposed thresholds, display only: collection is
     * not recorded before Phase 6B, so this never confirms collection and never raises an exception.
     *
     * @return array{since: string, minutes: int, level: string, label: string, proposed: bool}|null
     */
    private function collection(array $g, Carbon $now, array $t): ?array
    {
        if ($g['historical'] || ! in_array($g['state'], self::COMPLETE, true) || $g['done_at'] === null) {
            return null;
        }
        $minutes = max(0, (int) floor(Carbon::parse($g['done_at'])->diffInSeconds($now, false) / 60));
        $level = match (true) {
            $minutes >= $t['overdue_minutes'] => 'overdue',
            $minutes >= $t['waiting_minutes'] => 'waiting',
            default => 'ready',
        };

        return ['since' => $g['done_at'], 'minutes' => $minutes, 'level' => $level,
            'label' => ['ready' => 'Ready', 'waiting' => 'Waiting for collection', 'overdue' => 'Collection overdue'][$level], 'proposed' => true];
    }

    /** A send no longer on the board: listed under Outstanding unless nothing is left to collect. */
    private function beyond(array $g): string
    {
        if ($g['state'] === 'all_excluded' || ($g['service']['dispatched'] ?? false)) {
            return 'none';
        }

        return 'outstanding';
    }

    /**
     * Phase 6B: what was collected or served of each group (recorded staff actions only). Dispatched = every counted
     * item's portions have left the pass (collected or served directly) and no return awaits a decision.
     *
     * @param list<array<string, mixed>> $groups
     * @return list<array<string, mixed>>
     */
    private function withService(array $groups): array
    {
        $ids = [];
        foreach ($groups as $g) {
            foreach ($g['items'] as $i) {
                $ids[] = (int) $i['source_line_id'];
            }
        }
        $lines = \App\Services\Kitchen\Service\ServiceLedger::lines($ids);
        foreach ($groups as &$g) {
            $s = ['items' => 0, 'dispatched_items' => 0, 'collected' => 0.0, 'in_hand' => 0.0, 'served' => 0.0, 'returned' => 0.0, 'last_event_at' => null];
            foreach ($g['items'] as $i) {
                if ($i['state'] === 'excluded') {
                    continue;
                }
                $s['items']++;
                $l = $lines[$i['source_line_id']] ?? null;
                if ($l === null) {
                    continue;
                }
                $left = Quantity::add(Quantity::sub($l->qty_collected, $l->qty_released), $l->qty_direct);
                $pending = Quantity::sub(Quantity::sub($l->qty_returned, $l->qty_released), $l->qty_withdrawn);
                $s['collected'] = Quantity::add($s['collected'], $l->qty_collected);
                $s['in_hand'] = Quantity::add($s['in_hand'], Quantity::sub(Quantity::sub($l->qty_collected, $l->qty_served), $l->qty_returned));
                $s['served'] = Quantity::add($s['served'], Quantity::add($l->qty_served, $l->qty_direct));
                $s['returned'] = Quantity::add($s['returned'], $pending);
                $s['dispatched_items'] += (int) (Quantity::milli((float) $i['effective']) > 0 && Quantity::cmp($left, (float) $i['effective']) >= 0 && Quantity::milli($pending) <= 0);
                $at = $l->last_event_at?->toIso8601String();
                if ($at !== null && ($s['last_event_at'] === null || $at > $s['last_event_at'])) {
                    $s['last_event_at'] = $at;
                }
            }
            $s['dispatched'] = $s['items'] > 0 && $s['dispatched_items'] === $s['items'];
            $s['label'] = match (true) {
                Quantity::milli($s['returned']) > 0 => 'Returned to pass',
                $s['dispatched'] && Quantity::cmp($s['served'], 0) > 0 && Quantity::milli($s['in_hand']) <= 0 => 'Served',
                $s['dispatched'] => 'Collected',
                Quantity::milli($s['collected']) > 0 || Quantity::milli($s['served']) > 0 => 'Partially collected',
                default => null,
            };
            $g['service'] = $s;
            if ($s['dispatched'] || Quantity::milli($s['collected']) > 0 || Quantity::milli($s['served']) > 0) {
                // Collection is recorded now: the waiting-for-collection timer stops once everything has left the pass.
                $g['collection'] = $s['dispatched'] ? null : $g['collection'];
            }
        }
        unset($g);

        return $groups;
    }

    /** main board, outstanding view, or neither (fully cancelled beyond its window). Judged on what the viewer may see. */
    private function place(array $g, Carbon $boundary, Carbon $cancelStart, ?Carbon $recentFrom = null): string
    {
        if ($g['historical']) {
            return ($g['service']['dispatched'] ?? false) ? 'none' : 'outstanding';
        }
        // Phase 6B: every portion has left the pass (recorded): kept briefly on the board, then not outstanding.
        if (($g['service']['dispatched'] ?? false) && $recentFrom !== null) {
            return $g['service']['last_event_at'] !== null && Carbon::parse($g['service']['last_event_at'])->gte($recentFrom) ? 'main' : 'none';
        }
        if ($g['state'] === 'all_excluded') {
            return $g['done_at'] === null || Carbon::parse($g['done_at'])->gte($cancelStart) ? 'main' : 'none';
        }
        if ($g['state'] === 'restricted') {
            $settled = array_filter($g['items'], static fn ($i) => ! in_array($i['state'], ['ready', 'excluded', 'hidden'], true)) === [];
            if (! $settled) {
                return 'main';
            }
            $times = array_filter(array_merge(...array_map(static fn ($i) => array_map(static fn ($r) => $r['done_at'], $i['requirements']), $g['items'])));
            rsort($times);

            return $times === [] || Carbon::parse($times[0])->gte($boundary) ? 'main' : 'outstanding';
        }
        if (! in_array($g['state'], self::COMPLETE, true)) {
            return 'main';
        }

        return $g['done_at'] === null || Carbon::parse($g['done_at'])->gte($boundary) ? 'main' : 'outstanding';
    }

    /** Station, table, bill or order number, order type and state filters. */
    private function filter(array $groups, array $opt): array
    {
        $q = mb_strtolower(trim((string) ($opt['q'] ?? '')));
        $station = $opt['station'] ?? null;
        $type = trim((string) ($opt['type'] ?? ''));
        $states = isset($opt['state']) && isset(self::FILTER_MAP[$opt['state']]) ? self::FILTER_MAP[$opt['state']] : null;

        return array_values(array_filter($groups, static function ($g) use ($q, $station, $type, $states) {
            if ($states !== null && ! in_array($g['state'], $states, true)) {
                return false;
            }
            if ($type !== '' && mb_strtolower((string) $g['type']) !== mb_strtolower($type)) {
                return false;
            }
            if ($station !== null && array_filter($g['stations'], static fn ($s) => $s['id'] === $station) === []) {
                return false;
            }
            if ($q === '') {
                return true;
            }
            $hay = [(string) $g['bill']['original'], (string) $g['bill']['current'], (string) $g['send']['order_no'], (string) $g['send']['quinos_kitchen_order_id'],
                (string) $g['table']['at_send'], (string) $g['table']['now'], (string) $g['customer']];
            foreach ($g['items'] as $i) {
                $hay[] = (string) $i['description'];
            }

            return str_contains(mb_strtolower(implode("\n", $hay)), $q);
        }));
    }

    /**
     * Supervisor Coordination Mode: longest waiting, ready longest (collection not confirmed), pending cancellations,
     * delayed (scheduled) work and unresolved work. Elapsed times only: no exception is raised from them.
     */
    private function attention(array $groups, Carbon $now): array
    {
        $groups = array_values(array_filter($groups, static fn ($g) => ! $g['historical']));   // imported records are not live work
        $open = array_values(array_filter($groups, static fn ($g) => ! in_array($g['state'], [...self::COMPLETE, 'all_excluded', 'scheduled'], true) && $g['eligible_at'] !== null
            && Carbon::parse($g['eligible_at'])->lte($now)));
        $complete = array_values(array_filter($groups, static fn ($g) => $g['collection'] !== null));
        usort($complete, static fn ($a, $b) => $a['collection']['since'] <=> $b['collection']['since']);
        usort($open, static fn ($a, $b) => $a['eligible_at'] <=> $b['eligible_at']);
        $brief = static fn ($g) => ['key' => $g['key'], 'state' => $g['state'], 'label' => $g['label'], 'table' => $g['table']['now'] ?? $g['table']['at_send'],
            'bill' => $g['bill']['original'], 'order_no' => $g['send']['order_no'], 'seq' => $g['send']['seq'], 'eligible_at' => $g['eligible_at'],
            'items' => $g['counts']['items'], 'links' => $g['links'], 'collection' => $g['collection']];

        return [
            'longest_waiting' => array_map($brief, array_slice($open, 0, 8)),
            // Ready the longest: collection is not recorded before Phase 6B, so this is time since Ready, not proof of anything.
            'ready_longest' => array_map($brief, array_slice($complete, 0, 8)),
            'pending_cancellations' => array_map($brief, array_values(array_filter($groups, static fn ($g) => $g['flags']['cancel_pending']))),
            'delayed' => array_map($brief, array_values(array_filter($groups, static fn ($g) => $g['state'] === 'scheduled'))),
            'unresolved' => array_map($brief, array_values(array_filter($groups, static fn ($g) => in_array($g['state'], ['needs_review', 'restricted'], true)
                || $g['bill']['moved'] === 'uncertain' || $g['flags']['open_exceptions'] > 0))),
        ];
    }
}
