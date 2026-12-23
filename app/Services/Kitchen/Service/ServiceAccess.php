<?php

namespace App\Services\Kitchen\Service;

use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationStaff;
use App\Models\StaffUser;
use App\Services\Kitchen\Expo\ExpoAccess;
use App\Services\Kitchen\Monitor\StationAccess;

/**
 * Server-side access to collection, runner and serving (phase6b-implementation.md, section 9).
 * Every permission is new and granted by hand in Security Settings; none is granted automatically
 * and no existing permission gains anything. A display-only account (kitchen.service.view alone)
 * sees the work and can take no action.
 *
 *  kitchen.service.view          collection view and runner page: eligible work at stations in scope
 *  kitchen.service.collect       collect from the pass
 *  kitchen.service.serve         confirm service (and direct service where the item's workflow is direct)
 *  kitchen.service.handover      confirm a takeaway handover
 *  kitchen.service.return        return to the pass; report a delivery problem, an incorrect delivery or a guest complaint
 *  kitchen.service.history       service history of the stations in scope (anyone's actions)
 *  kitchen.service.view_all      see, and act on, portions collected by other people
 *  kitchen.service.correct       supervisor: corrections, return decisions (fit to deliver again, withdraw), review
 *                                resolution, recording on behalf of someone (reason required, audited)
 *  kitchen.service.direct_override  supervisor override: direct service of a full-service or takeaway item. Separate from
 *                                kitchen.service.correct, and only when kitchen.service.direct_override_enabled is on
 *                                (OFF by default). Personal sign-in only, reason of 10+ characters, own audit entry.
 *  kitchen.service.shared_screen this sign-in is a shared screen: every action must name the person handling the
 *                                food, chosen from AUTHORISED STATION PERSONNEL only: active staff who hold the action's
 *                                permission themselves and are assigned (Monitor settings → station staff) to every
 *                                station that prepares the item. Recorded as selected, not verified (there is no
 *                                independent verification). The shared account itself is never recorded as the handler.
 *
 * Station scope: every active station with kitchen.service.correct, kitchen.expo.supervise or kitchen.monitor.all;
 * otherwise the stations the member is assigned to (Monitor settings → station staff). An item can be acted on only
 * when every station that prepares it is in scope.
 */
final class ServiceAccess
{
    public const PERM_VIEW = 'kitchen.service.view';
    public const PERM_COLLECT = 'kitchen.service.collect';
    public const PERM_SERVE = 'kitchen.service.serve';
    public const PERM_HANDOVER = 'kitchen.service.handover';
    public const PERM_RETURN = 'kitchen.service.return';
    public const PERM_HISTORY = 'kitchen.service.history';
    public const PERM_VIEW_ALL = 'kitchen.service.view_all';
    public const PERM_CORRECT = 'kitchen.service.correct';
    public const PERM_SHARED = 'kitchen.service.shared_screen';
    public const PERM_DIRECT_OVERRIDE = 'kitchen.service.direct_override';

    public const PERMISSIONS = [self::PERM_VIEW, self::PERM_COLLECT, self::PERM_SERVE, self::PERM_HANDOVER, self::PERM_RETURN, self::PERM_HISTORY,
        self::PERM_VIEW_ALL, self::PERM_CORRECT, self::PERM_SHARED, self::PERM_DIRECT_OVERRIDE];

    /** action => permission the handler (and a self-reporting actor) must hold */
    public const ACTION_PERMISSIONS = [
        'collect' => self::PERM_COLLECT, 'serve' => self::PERM_SERVE, 'serve_direct' => self::PERM_SERVE, 'handover' => self::PERM_HANDOVER,
        'return' => self::PERM_RETURN, 'problem' => self::PERM_RETURN, 'incorrect_delivery' => self::PERM_RETURN, 'complaint' => self::PERM_RETURN,
        'release' => self::PERM_CORRECT, 'withdraw' => self::PERM_CORRECT, 'correct' => self::PERM_CORRECT, 'resolve' => self::PERM_CORRECT,
    ];

    /** @var list<int>|null */
    private ?array $ids = null;

    /** @var array<string, bool> */
    private array $has = [];

    public function __construct(private readonly StaffUser $staff)
    {
    }

    public function staff(): StaffUser
    {
        return $this->staff;
    }

    public function has(string $perm): bool
    {
        return $this->has[$perm] ??= $this->staff->hasAccess($perm);
    }

    public function canView(): bool
    {
        return $this->has(self::PERM_VIEW) || $this->has(self::PERM_CORRECT);
    }

    public function sharedScreen(): bool
    {
        return $this->has(self::PERM_SHARED);
    }

    public function supervisor(): bool
    {
        return $this->has(self::PERM_CORRECT);
    }

    public function seesOthers(): bool
    {
        return $this->has(self::PERM_VIEW_ALL) || $this->supervisor() || $this->sharedScreen();
    }

    /** May this account take the action at all (as itself, or on a shared screen for a selected handler)? */
    public function can(string $action): bool
    {
        $perm = self::ACTION_PERMISSIONS[$action] ?? null;
        if ($perm === null || ! $this->canView()) {
            return false;
        }

        return $this->has($perm) || $this->supervisor();
    }

    /**
     * May this sign-in direct-serve an item whose workflow is not direct (supervisor override)? Off by default
     * (kitchen.service.direct_override_enabled), its own permission, never on a shared screen.
     */
    public function canDirectOverride(): bool
    {
        return (bool) config('kitchen.service.direct_override_enabled', false) && ! $this->sharedScreen() && $this->canView() && $this->has(self::PERM_DIRECT_OVERRIDE);
    }

    public function allStations(): bool
    {
        return $this->canView() && ($this->supervisor() || $this->staff->hasAccess(ExpoAccess::PERM_SUPERVISE) || $this->staff->hasAccess(StationAccess::PERM_ALL));
    }

    /** @return list<int> ids of active stations in this member's service scope */
    public function stationIds(): array
    {
        if ($this->ids !== null) {
            return $this->ids;
        }
        if (! $this->canView()) {
            return $this->ids = [];
        }
        $active = Station::query()->where('status', 'active')->orderBy('sort_order')->orderBy('name')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($this->allStations()) {
            return $this->ids = $active;
        }
        $assigned = StationAccess::tablesReady()
            ? StationStaff::query()->where('staff_user_id', $this->staff->id)->where('active', true)->pluck('station_id')->map(fn ($id) => (int) $id)->flip()->all()
            : [];

        return $this->ids = array_values(array_filter($active, fn ($id) => isset($assigned[$id])));
    }

    /**
     * Authorised station personnel who may be named as the handler of an action on a shared screen: active, holding the
     * action's permission themselves, not shared-screen accounts, and assigned (active) to at least one of the given
     * stations. Each entry lists the stations the person is assigned to: the server accepts the person for an item only
     * when they are assigned to EVERY station that prepares it (handlerCovers).
     *
     * @param list<int> $stationIds the shared screen's stations
     * @return list<array{id: int, name: string, stations: list<int>}>
     */
    public static function handlers(string $action, array $stationIds): array
    {
        $perm = self::ACTION_PERMISSIONS[$action] ?? null;
        if ($perm === null || $stationIds === [] || ! StationAccess::tablesReady()) {
            return [];
        }
        $assigned = StationStaff::query()->where('active', true)->whereIn('station_id', $stationIds)->get(['staff_user_id', 'station_id'])
            ->groupBy('staff_user_id')->map(fn ($rows) => $rows->pluck('station_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all());
        if ($assigned->isEmpty()) {
            return [];
        }

        return StaffUser::query()->where('is_active', true)->whereIn('id', $assigned->keys())
            ->whereHas('permissions', fn ($q) => $q->where('route_name', $perm)->where('can_view', true))
            ->whereDoesntHave('permissions', fn ($q) => $q->where('route_name', self::PERM_SHARED)->where('can_view', true))
            ->orderBy('name')->limit(200)->get(['id', 'name'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'name' => (string) $s->name, 'stations' => $assigned->get($s->id, [])])->all();
    }

    /** Does the (active, non-shared) person hold the action's permission themselves? (a supervisor recording on someone's behalf) */
    public static function holdsPermission(int $staffId, string $action): bool
    {
        $perm = self::ACTION_PERMISSIONS[$action] ?? null;

        return $perm !== null && StaffUser::query()->whereKey($staffId)->where('is_active', true)
            ->whereHas('permissions', fn ($q) => $q->where('route_name', $perm)->where('can_view', true))
            ->whereDoesntHave('permissions', fn ($q) => $q->where('route_name', self::PERM_SHARED)->where('can_view', true))->exists();
    }

    /** Is the person assigned (active) to every one of the stations? (shared-screen handler check, per item) */
    public static function handlerCovers(int $staffId, array $stationKeys): bool
    {
        if ($stationKeys === [] || ! StationAccess::tablesReady()) {
            return false;
        }
        $mine = StationStaff::query()->where('staff_user_id', $staffId)->where('active', true)->whereIn('station_id', $stationKeys)->pluck('station_id')
            ->map(fn ($id) => (int) $id)->unique()->all();

        return array_diff($stationKeys, $mine) === [];
    }

    /** @return array{investigation: bool, exceptions: bool} */
    public function links(): array
    {
        return ['investigation' => $this->staff->hasAccess('kitchen.investigation.view'), 'exceptions' => $this->staff->hasAccess('kitchen.exceptions.view')];
    }
}
