<?php

namespace App\Services\Kitchen\Expo;

use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationStaff;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\StationAccess;
use App\Services\Kitchen\Recovery\RecoveryService;

/**
 * Server-side access to the Expo Display (phase6a-implementation.md, section 8). Permissions are
 * granted by hand in Security Settings; none is granted automatically, and no existing permission
 * gains anything new.
 *
 *  - kitchen.expo.view       Operational Expo Mode, for the stations in the member's scope;
 *  - kitchen.expo.supervise  Supervisor Coordination Mode, every active station.
 *
 * Station scope: every active station for kitchen.expo.supervise or kitchen.monitor.all (which
 * already shows every station's detail on the monitor); otherwise only the stations the member is
 * assigned to (Monitor settings → station staff). Work at other stations is never described: a
 * group that needs a station outside the scope says only that the whole order cannot be judged
 * from this view, so a partial view never shows a misleading whole-order readiness.
 * Configuration (the expo.* settings) stays with kitchen.monitor.configure.
 */
final class ExpoAccess
{
    public const PERM_VIEW = 'kitchen.expo.view';
    public const PERM_SUPERVISE = 'kitchen.expo.supervise';

    /** @var list<int>|null */
    private ?array $ids = null;

    public function __construct(private readonly StaffUser $staff)
    {
    }

    public function staff(): StaffUser
    {
        return $this->staff;
    }

    public function canView(): bool
    {
        return $this->staff->hasAccess(self::PERM_VIEW) || $this->canSupervise();
    }

    public function canSupervise(): bool
    {
        return $this->staff->hasAccess(self::PERM_SUPERVISE);
    }

    /** Every active station is in scope. */
    public function allStations(): bool
    {
        return $this->canView() && ($this->canSupervise() || $this->staff->hasAccess(StationAccess::PERM_ALL));
    }

    /** @return list<int> ids of active stations in this member's Expo scope */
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

    public function canConfigure(): bool
    {
        return $this->staff->hasAccess(StationAccess::PERM_CONFIGURE);
    }

    /** @return array{investigation: bool, exceptions: bool, recovery: bool} links the member may follow (each checked again on its page) */
    public function links(): array
    {
        return ['investigation' => $this->staff->hasAccess('kitchen.investigation.view'), 'exceptions' => $this->staff->hasAccess('kitchen.exceptions.view'),
            'recovery' => $this->staff->hasAccess(RecoveryService::PERM_VIEW) && RecoveryService::tablesReady()];
    }
}
