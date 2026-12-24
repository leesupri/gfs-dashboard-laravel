<?php

namespace App\Services\Kitchen\Service;

use App\Models\Kitchen\ServiceEvent;
use App\Models\Kitchen\ServiceLine;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\Quantity;

/**
 * The service position of each logical item (phase6b-implementation.md, section 4), DERIVED from the
 * Expo coordination of the station work items (what is ready) and the service counters (what was
 * collected, served, returned). Nothing here writes.
 *
 * Releasable: the portions that may leave the pass now. Never more than the item's active quantity
 * (sent, less confirmed voids). An item released together with others is releasable only when its
 * whole group is Ready for collection. Independent release happens only where it was explicitly
 * configured: a station recorded as releasing independently (expo.release_independently, its items
 * form their own group), or a station given service.release_partial_groups = 1 explicitly (a
 * station-level row; there is no system-wide value) for every station preparing the item. Never
 * releasable: cancelled, excluded, a cancellation not confirmed at the station, an item or group
 * under review (including an open missing-kitchen-record exception), a station outside the viewer's
 * scope, a required quantity the station has not confirmed.
 *
 * Stale source evidence (collection from Quinos stale or unavailable) BLOCKS new collection: the
 * gate "source_stale" cannot be passed with a confirmation. Food already taken can be recorded
 * only as provisional evidence for a supervisor's review (ServiceActions). The one confirmation
 * left is "check at the pass" (a station records acknowledgement only): a physical check of the
 * food, never a bypass of cancellation, quantity, permission or destination rules.
 *
 *  waiting for collection   = releasable − collected − direct + released     (never below 0)
 *  in hand                  = collected − served − returned
 *  returned, to confirm     = returned − released − withdrawn
 *  served                   = served + direct
 *
 * A cancellation that arrives after portions left the pass is never hidden by clamping: the item is
 * flagged cancelled after collection (or after service) for a supervisor.
 */
final class ServiceLedger
{
    public const STATES = ['supervisor_review', 'returned_to_pass', 'ready_for_collection', 'partially_collected', 'collected', 'partially_served',
        'served', 'handed_over', 'not_ready', 'cancelled'];

    public const STATE_LABELS = [
        'supervisor_review' => 'Supervisor review', 'returned_to_pass' => 'Returned to pass', 'ready_for_collection' => 'Ready for collection',
        'partially_collected' => 'Partially collected', 'collected' => 'Collected', 'partially_served' => 'Partially served', 'served' => 'Served',
        'handed_over' => 'Handed over', 'not_ready' => 'Not ready', 'cancelled' => 'Cancelled',
    ];

    public const GATE_LABELS = [
        'cancelled' => 'Cancelled: nothing to collect.', 'not_counted' => 'Not counted for this order (no preparation, ignored, observer or observation only).',
        'cancellation_pending' => 'A cancellation is not confirmed at the station yet.', 'under_review' => 'Under review at the station.',
        'group_review' => 'The order needs review (see the reason): nothing is released until it is resolved.',
        'outside_scope' => 'Prepared at a station outside your scope.', 'awaiting_confirmation' => 'The station has not confirmed Ready yet.',
        'group_not_ready' => 'Released together: the rest of the order is not ready yet.', 'not_ready' => 'Not ready at the station.',
        'check_at_pass' => 'A station records acknowledgement only: check the food at the pass before collecting.',
        'source_stale' => 'Collection from Quinos is stale: cancellations made since are not known, so new collection is blocked until it is current. Food already taken can be recorded as provisional for a supervisor to review.',
    ];

    /** Gates the collector may pass with an explicit, recorded confirmation (flag name): a physical check only. */
    public const CONFIRMABLE = ['check_at_pass' => 'checked_at_pass'];

    /**
     * How a refusal is reported, by cause (phase6b-implementation.md, section 20): a known cancellation, an uncertain
     * source (review, missing kitchen record, identity), or stale source evidence. None can be confirmed away.
     */
    public const GATE_RESULTS = ['cancelled' => 'cancellation_conflict', 'cancellation_pending' => 'cancellation_conflict',
        'under_review' => 'source_uncertain', 'group_review' => 'source_uncertain', 'source_stale' => 'source_stale'];

    public function __construct(private readonly KitchenSettings $settings)
    {
    }

    /**
     * Plain (non-locking) read. There is deliberately no locking variant by source line: a locking read of lines that
     * may not exist takes a gap lock (lockExisting() below; section 21.2 of phase6b-implementation.md).
     *
     * @param list<int> $sourceLineIds
     * @return array<int, ServiceLine> source_line_id => line
     */
    public static function lines(array $sourceLineIds): array
    {
        if ($sourceLineIds === []) {
            return [];
        }

        return ServiceLine::query()->whereIn('source_line_id', array_values(array_unique($sourceLineIds)))->orderBy('id')
            ->get()->keyBy('source_line_id')->all();
    }

    /**
     * The existing service lines of these items, locked by primary key (record locks only). Rows that do not
     * exist are never read with a lock: on MariaDB/MySQL that read takes a gap lock, and two first collections
     * inserting into the same gap deadlock (ServiceActions docblock). Call while holding the work-item locks.
     *
     * @return array<int, ServiceLine> keyed by source_line_id
     */
    public static function lockExisting(array $sourceLineIds): array
    {
        if ($sourceLineIds === []) {
            return [];
        }
        $ids = ServiceLine::query()->whereIn('source_line_id', array_values(array_unique($sourceLineIds)))->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        return ServiceLine::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('source_line_id')->all();
    }

    /**
     * Who holds collected portions, replayed from the events' holding changes (details.holdings).
     *
     * @param list<int> $serviceLineIds
     * @return array<int, array<int, float>> service_line_id => [staff id => portions in hand]
     */
    public static function holdings(array $serviceLineIds): array
    {
        if ($serviceLineIds === []) {
            return [];
        }
        $out = [];
        foreach (ServiceEvent::query()->whereIn('service_line_id', $serviceLineIds)->whereIn('event', [...ServiceEvent::QUANTITY_EVENTS, 'corrected'])
            ->orderBy('id')->get(['id', 'service_line_id', 'details']) as $e) {
            foreach ((array) ($e->details['holdings'] ?? []) as $sid => $q) {
                $out[(int) $e->service_line_id][(int) $sid] = Quantity::add($out[(int) $e->service_line_id][(int) $sid] ?? 0.0, (float) $q);
            }
        }
        foreach ($out as $lid => $h) {
            $out[$lid] = array_filter($h, static fn ($q) => Quantity::milli($q) > 0);
        }

        return $out;
    }

    /**
     * Events recorded on provisional evidence (made while collection from Quinos was stale or unavailable), per line.
     * They stay labelled provisional: evidence quality is never upgraded silently.
     *
     * @param list<int> $serviceLineIds
     * @return array<int, int> service_line_id => provisional events
     */
    public static function provisionalRecords(array $serviceLineIds): array
    {
        if ($serviceLineIds === []) {
            return [];
        }

        return ServiceEvent::query()->whereIn('service_line_id', $serviceLineIds)->where('details->evidence', 'provisional')
            ->selectRaw('service_line_id, COUNT(*) AS n')->groupBy('service_line_id')->pluck('n', 'service_line_id')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * The service position of one logical item of a coordination group (computed with the full truth: visible = null).
     *
     * @param array<string, mixed> $group a Coordination group
     * @param array<string, mixed> $item one of its items
     * @param list<int>|null $scope station ids the viewer may act on (null = every station)
     * @return array<string, mixed>
     */
    public function position(array $group, array $item, ?ServiceLine $line, ?array $scope, bool $provisional, callable $currentMode, array $holdings = [],
        int $provisionalRecords = 0): array
    {
        $effective = (float) $item['effective'];
        $counted = array_values(array_filter($item['requirements'], static fn ($r) => $r['state'] !== 'excluded'));
        $prep = array_values(array_filter($counted, static fn ($r) => $r['station_key'] > 0));
        $stationKeys = array_values(array_unique(array_map(static fn ($r) => (int) $r['station_key'], $prep)));
        sort($stationKeys);
        $inScope = $scope === null || ($stationKeys !== [] && array_diff($stationKeys, $scope) === []);

        if ($line !== null) {
            $mode = ['mode' => $line->service_mode, 'basis' => $line->service_basis, 'fixed' => true];
        } else {
            $mode = ServicePolicy::resolve(array_map(static fn ($r) => ['mode' => $r['service_mode'] ?? null, 'station_key' => (int) $r['station_key']], $prep),
                $group['type'] ?? null, $currentMode, $this->orderTypeModes()) + ['fixed' => false];
        }

        [$releasable, $gate] = $this->releasable($group, $item, $inScope, $provisional, $stationKeys);
        $c = [
            'collected' => (float) ($line?->qty_collected ?? 0), 'served' => (float) ($line?->qty_served ?? 0), 'direct' => (float) ($line?->qty_direct ?? 0),
            'returned' => (float) ($line?->qty_returned ?? 0), 'released' => (float) ($line?->qty_released ?? 0), 'withdrawn' => (float) ($line?->qty_withdrawn ?? 0),
            'settled_excess' => (float) ($line?->qty_settled_excess ?? 0),
        ];
        $left = Quantity::add(Quantity::sub($c['collected'], $c['released']), $c['direct']);        // left the pass and not come back
        $waitingRaw = Quantity::sub($releasable, $left);
        $waiting = Quantity::milli($waitingRaw) > 0 ? $waitingRaw : 0.0;
        $inHand = Quantity::sub(Quantity::sub($c['collected'], $c['served']), $c['returned']);
        $pending = Quantity::sub(Quantity::sub($c['returned'], $c['released']), $c['withdrawn']);
        $servedTotal = Quantity::add($c['served'], $c['direct']);

        $issues = [];
        if (Quantity::milli($inHand) < 0 || Quantity::milli($pending) < 0) {
            $issues[] = 'Recorded quantities do not add up (in hand ' . Quantity::show($inHand) . ', returned awaiting ' . Quantity::show($pending) . ').';
        }
        // Cancelled after the food left the pass: portions served, or still out (in hand, returned awaiting a decision),
        // beyond the active quantity. A supervisor review settles it (qty_settled_excess); returns withdrawn reduce it.
        $settled = (float) ($line?->qty_settled_excess ?? 0);
        $cancelAfter = null;
        $excess = 0.0;
        $overServed = Quantity::sub($servedTotal, $effective);
        $overOut = Quantity::sub(Quantity::sub($left, $c['withdrawn']), $effective);
        if (Quantity::cmp($overServed, $settled) > 0) {
            $cancelAfter = 'service';
            $excess = $overServed;
        } elseif (Quantity::cmp($overOut, $settled) > 0) {
            $cancelAfter = 'collection';
            $excess = $overOut;
        }

        $state = match (true) {
            (bool) $line?->needs_review || $cancelAfter !== null || $issues !== [] => 'supervisor_review',
            Quantity::milli($pending) > 0 => 'returned_to_pass',
            Quantity::milli($effective) <= 0 && Quantity::milli($left) <= 0 => 'cancelled',
            Quantity::milli($servedTotal) > 0 && Quantity::cmp($servedTotal, $effective) >= 0 && Quantity::milli($inHand) <= 0
                => $mode['mode'] === ServiceLine::MODE_TAKEAWAY ? 'handed_over' : 'served',
            Quantity::milli($servedTotal) > 0 => 'partially_served',
            Quantity::milli($inHand) > 0 && Quantity::milli($waiting) <= 0 && Quantity::cmp($left, $effective) >= 0 => 'collected',
            Quantity::milli($inHand) > 0 => 'partially_collected',
            Quantity::milli($waiting) > 0 => 'ready_for_collection',
            default => 'not_ready',
        };
        $p = [
            'source_line_id' => (int) $item['source_line_id'], 'service_line_id' => $line?->id, 'version' => (int) ($line?->version ?? 0),
            'mode' => $mode['mode'], 'mode_label' => ServicePolicy::LABELS[$mode['mode']] ?? $mode['mode'], 'mode_basis' => $mode['basis'], 'mode_fixed' => $mode['fixed'],
            'station_keys' => $stationKeys, 'in_scope' => $inScope,
            'effective' => Quantity::of($effective), 'releasable' => Quantity::of($releasable), 'gate' => $gate,
            'gate_label' => $gate !== null ? self::GATE_LABELS[$gate] : null, 'confirm' => $gate !== null ? (self::CONFIRMABLE[$gate] ?? null) : null,
            'source_evidence' => $provisional ? 'stale' : 'current', 'provisional_records' => $provisionalRecords,
            'waiting' => Quantity::of($waiting), 'in_hand' => Quantity::of(max(0.0, $inHand)), 'return_pending' => Quantity::of(max(0.0, $pending)),
            'served_total' => Quantity::of($servedTotal), 'counters' => array_map([Quantity::class, 'of'], $c),
            'not_ready' => Quantity::of(max(0.0, Quantity::sub($effective, max($releasable, $left)))),
            'state' => $state, 'label' => self::STATE_LABELS[$state],
            'review_reason' => $line?->needs_review ? $line->review_reason : null,
            'cancel_after' => $cancelAfter, 'cancel_excess' => Quantity::of($excess),
            'issues' => $issues,
            'holdings' => $holdings,
            'first_collected_at' => $line?->first_collected_at?->toIso8601String(),
            'last_event_at' => $line?->last_event_at?->toIso8601String(),
        ];
        $p['fingerprint'] = self::fingerprint($p);

        return $p;
    }

    /**
     * What may leave the pass now, and why not (or what must be confirmed).
     *
     * @return array{0: float, 1: ?string} [releasable portions, gate]
     */
    private function releasable(array $group, array $item, bool $inScope, bool $provisional, array $stationKeys = []): array
    {
        $effective = (float) $item['effective'];
        $gate = match ($item['state']) {
            'excluded' => $item['exclusion'] === 'cancelled' ? 'cancelled' : 'not_counted',
            'cancel_pending' => 'cancellation_pending',
            'review', 'hidden' => 'under_review',
            default => null,
        };
        if ($gate !== null) {
            return [0.0, $gate];
        }
        if ($group['state'] === 'needs_review') {
            return [0.0, 'group_review'];
        }
        if (! $inScope) {
            return [0.0, 'outside_scope'];
        }
        $partialGroups = $stationKeys !== [] && array_filter($stationKeys, fn ($sid) => ! $this->releasesPartially((int) $sid)) === [];
        $q = 0.0;
        $gate = null;
        switch ($group['state']) {
            case 'ready':
                $q = $effective;
                break;
            case 'check_at_pass':
                $q = $effective;
                $gate = 'check_at_pass';
                break;
            case 'all_excluded':
                return [0.0, 'cancelled'];
            default:
                // Partly ready group: only where every preparing station was explicitly given service.release_partial_groups = 1
                // (station-level setting), and only what the stations confirmed.
                [$q, $gate] = match ($item['state']) {
                    'ready' => [$effective, null],
                    'check_at_pass' => [$effective, 'check_at_pass'],
                    'partial' => [(float) ($item['ready_qty'] ?? 0), null],
                    'awaiting_confirmation' => [0.0, 'awaiting_confirmation'],
                    default => [0.0, 'not_ready'],
                };
                if (! $partialGroups && Quantity::milli($q) > 0) {
                    return [0.0, 'group_not_ready'];
                }
        }
        $q = min($q, $effective);
        if (Quantity::milli($q) <= 0) {
            return [0.0, $gate ?? 'not_ready'];
        }
        if ($provisional) {
            // Releasable by the stations' own records, but not verified against Quinos: no new collection (this also
            // replaces "check at the pass": a physical check cannot tell whether the guest cancelled).
            $gate = 'source_stale';
        }

        return [Quantity::of($q), $gate];
    }

    /** What the screen showed: a stale selection never acts on newly cancelled, changed or already collected quantities. */
    public static function fingerprint(array $p): string
    {
        return substr(sha1(json_encode([$p['source_line_id'], $p['version'], $p['mode'], (string) $p['effective'], (string) $p['releasable'], $p['gate'],
            (string) $p['waiting'], (string) $p['in_hand'], (string) $p['return_pending'], (string) $p['served_total'], $p['state'], $p['cancel_after']])), 0, 16);
    }

    /** @var array<int, bool> */
    private array $partial = [];

    /** Explicitly configured at the station (a station-level row): a system-wide or default value never releases partly ready orders. */
    private function releasesPartially(int $sid): bool
    {
        return $this->partial[$sid] ??= (function () use ($sid) {
            $d = $this->settings->describe('service.release_partial_groups', $sid);

            return $d['source'] === 'station' && $d['value'] === 1;
        })();
    }

    private ?array $orderTypes = null;

    /** The order-type mapping restricted to verified Quinos order types (ServicePolicy::verifiedOrderTypeModes), once per instance. */
    public function orderTypeModes(): array
    {
        return $this->orderTypes ??= ServicePolicy::verifiedOrderTypeModes();
    }

    /** The station's service workflow now (for work created before Phase 6B: labelled "not recorded"). */
    public function currentMode(): callable
    {
        $cache = [];

        return function (int $sid) use (&$cache): string {
            return $cache[$sid] ??= ServicePolicy::modeOfSetting($this->settings->get('service.workflow', $sid));
        };
    }

    /** @param list<array<string, mixed>> $reqs */
    public static function stationsOf(array $reqs): string
    {
        $keys = array_values(array_unique(array_map(static fn ($r) => (int) $r['station_key'], array_filter($reqs, static fn ($r) => $r['station_key'] > WorkItem::UNASSIGNED))));
        sort($keys);

        return implode(',', $keys);
    }
}
