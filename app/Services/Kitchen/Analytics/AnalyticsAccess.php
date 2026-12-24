<?php

namespace App\Services\Kitchen\Analytics;

use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationStaff;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\StationAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Who may see what on the Kitchen Analytics dashboard (Phase 6C.2; analytics-architecture.md, section 8.1). Every
 * permission is granted by hand in Security Settings: none is granted automatically.
 *
 *  - kitchen.analytics.view         the page: volumes, order completion and cancellations, live work in scope;
 *  - kitchen.analytics.performance  the timing figures (T2-T12 by station and journey stage, the statistics control);
 *  - kitchen.analytics.diagnostics  the data quality detail (exclusions by reason, R1-R3 checks, V2b/V2c, Q11);
 *  - kitchen.analytics.allStations  (acceptance refinement) the analytics station scope is the whole kitchen.
 *
 * Station scope is ANALYTICAL, kept apart from the operational monitor permissions (acceptance refinement 1):
 *  - kitchen.analytics.allStations: every station (the whole kitchen, with its history);
 *  - otherwise: the active stations the viewer is actively assigned to (kitchen_station_staff), nothing else.
 * kitchen.monitor.all and kitchen.monitor.station no longer decide the analytics scope, and allStations grants nothing
 * outside analytics: no station action, no Live Monitor or Expo, no investigation evidence, no recovery, no export.
 * A request can narrow the scope to some of those stations, never widen it: a station outside it answers 403.
 *
 * Whole-kitchen sections (they have no station, so they would describe stations outside a narrower scope) are offered
 * only with every station in scope AND the permission of the page that owns the evidence: missing records and
 * exceptions need kitchen.exceptions.view; recovery needs kitchen.recovery.view (A8 and L3 are per station, so they
 * follow the scope). Links lead only where the viewer may already go. Analytics never opens raw evidence.
 */
final class AnalyticsAccess
{
    public const PERM_VIEW = 'kitchen.analytics.view';
    public const PERM_PERFORMANCE = 'kitchen.analytics.performance';
    public const PERM_DIAGNOSTICS = 'kitchen.analytics.diagnostics';
    public const PERM_ALL_STATIONS = 'kitchen.analytics.allStations';

    private ?array $options = null;

    public function __construct(private readonly StaffUser $staff)
    {
    }

    public function canView(): bool
    {
        return $this->staff->hasAccess(self::PERM_VIEW);
    }

    /** Every station in scope (the whole kitchen, with its history: also inactive stations and the unassigned queue). */
    public function wholeKitchen(): bool
    {
        return $this->staff->hasAccess(self::PERM_ALL_STATIONS);
    }

    /**
     * The active stations the viewer is actively assigned to, in the configured order. Assignment alone: no monitor
     * permission is needed or implied.
     *
     * @return list<int>
     */
    public function assignedStationIds(): array
    {
        if (! StationAccess::tablesReady()) {
            return [];
        }
        $assigned = StationStaff::query()->where('staff_user_id', $this->staff->id)->where('active', true)->pluck('station_id')->map(fn ($id) => (int) $id)->all();

        return $assigned === [] ? [] : Station::query()->whereIn('id', $assigned)->where('status', 'active')->orderBy('sort_order')->orderBy('name')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The stations the viewer may choose from: id => name, in the configured order.
     *
     * @return array<int, string>
     */
    public function stationOptions(): array
    {
        if ($this->options !== null) {
            return $this->options;
        }
        if ($this->wholeKitchen()) {
            // Active and retired stations: their history is part of the whole kitchen (draft stations never had work).
            $rows = Station::query()->whereIn('status', ['active', 'inactive'])->orderBy('sort_order')->orderBy('name')->get(['id', 'name']);
        } else {
            $ids = $this->assignedStationIds();
            $rows = $ids === [] ? collect() : Station::query()->whereIn('id', $ids)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']);
        }

        return $this->options = $rows->mapWithKeys(fn ($s) => [(int) $s->id => (string) $s->name])->all();
    }

    /**
     * The calculation scope for a request: null = the whole kitchen (only for a whole-kitchen viewer choosing no
     * station), otherwise a list of station ids. A requested station outside the viewer's stations is refused (403),
     * never silently dropped.
     *
     * @param list<int> $requested
     * @return list<int>|null
     */
    public function scope(array $requested): ?array
    {
        $allowed = $this->stationOptions();
        foreach ($requested as $id) {
            if (! isset($allowed[$id])) {
                throw new HttpException(403, 'That station is outside your analytics scope.');
            }
        }
        if ($requested !== []) {
            $ids = array_values(array_unique(array_map('intval', $requested)));
            sort($ids);

            return $ids;
        }

        return $this->wholeKitchen() ? null : array_keys($allowed);
    }

    public function performance(): bool
    {
        return $this->staff->hasAccess(self::PERM_PERFORMANCE);
    }

    public function diagnostics(): bool
    {
        return $this->staff->hasAccess(self::PERM_DIAGNOSTICS);
    }

    /** Missing records (Q6, Q6b), exceptions (Q14, L1, L2): whole kitchen only, with the Exception Centre permission. */
    public function exceptions(?array $scope): bool
    {
        return $scope === null && $this->staff->hasAccess('kitchen.exceptions.view');
    }

    /** Recovery requests by station (A8) and outcome unknown (L3), in scope. */
    public function recovery(): bool
    {
        return $this->staff->hasAccess('kitchen.recovery.view');
    }

    /** Monitoring coverage and interruptions (Q10, Q10b): not station data; with the diagnostics or System Health permission. */
    public function coverage(): bool
    {
        return $this->diagnostics() || $this->staff->hasAccess('kitchen.health.view');
    }

    /** @return array{investigation: bool, exceptions: bool, recovery: bool} the destinations a list may link to */
    public function links(): array
    {
        return ['investigation' => $this->staff->hasAccess('kitchen.investigation.view'), 'exceptions' => $this->staff->hasAccess('kitchen.exceptions.view'),
            'recovery' => $this->staff->hasAccess('kitchen.recovery.view')];
    }
}
