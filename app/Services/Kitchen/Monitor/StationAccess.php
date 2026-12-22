<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationStaff;
use App\Models\StaffUser;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side station access for the Live Kitchen Monitor (phase3-implementation.md, 8).
 * Permissions are granted by hand in Security Settings; none is granted automatically.
 *
 *  - kitchen.monitor.station      view the stations the staff member is assigned to;
 *  - kitchen.monitor.all          view every active station, the supervisor view and the
 *                                 unassigned queue;
 *  - kitchen.monitor.acknowledge  acknowledge, only at a station the member may view;
 *  - kitchen.monitor.configure    thresholds, refresh, settings and station staff.
 * Phase 4 (phase4-implementation.md, 10), each only at a station the member may view:
 *  - kitchen.monitor.prepare      start preparation (with acknowledge: the audited "acknowledge and start");
 *  - kitchen.monitor.complete     mark portions or items ready;
 *  - kitchen.monitor.cancel_ack   confirm cancellation notices at the station;
 *  - kitchen.monitor.correct      supervisor corrections: reopen or correct progress, resolve reviews.
 * A display-only account (view permission alone) can never change progress.
 */
final class StationAccess
{
    public const PERM_STATION = 'kitchen.monitor.station';
    public const PERM_ALL = 'kitchen.monitor.all';
    public const PERM_ACK = 'kitchen.monitor.acknowledge';
    public const PERM_CONFIGURE = 'kitchen.monitor.configure';
    public const PERM_PREPARE = 'kitchen.monitor.prepare';
    public const PERM_COMPLETE = 'kitchen.monitor.complete';
    public const PERM_CANCEL_ACK = 'kitchen.monitor.cancel_ack';
    public const PERM_CORRECT = 'kitchen.monitor.correct';

    /** action => permission */
    public const ACTION_PERMISSIONS = [
        'acknowledge' => self::PERM_ACK, 'start' => self::PERM_PREPARE, 'ready' => self::PERM_COMPLETE,
        'cancel_ack' => self::PERM_CANCEL_ACK, 'correct' => self::PERM_CORRECT,
    ];

    /** @var array<int, true>|null */
    private ?array $assigned = null;
    /** @var list<int>|null */
    private ?array $ids = null;

    public function __construct(private readonly StaffUser $staff)
    {
    }

    public static function tablesReady(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_station_staff');
    }

    public function all(): bool
    {
        return $this->staff->hasAccess(self::PERM_ALL);
    }

    public function anyView(): bool
    {
        return $this->all() || $this->staff->hasAccess(self::PERM_STATION);
    }

    public function canAcknowledge(): bool
    {
        return $this->staff->hasAccess(self::PERM_ACK);
    }

    public function canConfigure(): bool
    {
        return $this->staff->hasAccess(self::PERM_CONFIGURE);
    }

    /** @return list<int> ids of active stations this member may view */
    public function stationIds(): array
    {
        return $this->ids ??= $this->resolveIds();
    }

    /** @return list<int> */
    private function resolveIds(): array
    {
        $active = Station::query()->where('status', 'active')->orderBy('sort_order')->orderBy('name')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($this->all()) {
            return $active;
        }
        if (! $this->staff->hasAccess(self::PERM_STATION)) {
            return [];
        }

        return array_values(array_filter($active, fn ($id) => isset($this->assigned()[$id])));
    }

    public function canView(int $stationId): bool
    {
        return in_array($stationId, $this->stationIds(), true);
    }

    public function canAcknowledgeAt(int $stationId): bool
    {
        return $this->canAcknowledge() && $this->canView($stationId);
    }

    /** May this member perform $action (acknowledge, start, ready, cancel_ack, correct) at the station? */
    public function canAt(string $action, int $stationId): bool
    {
        $perm = self::ACTION_PERMISSIONS[$action] ?? null;

        return $perm !== null && $stationId > 0 && $this->staff->hasAccess($perm) && $this->canView($stationId);
    }

    /** @return array<string, bool> the actions this member may perform at the station (sent to the screen) */
    public function actionsAt(int $stationId): array
    {
        $out = [];
        foreach (array_keys(self::ACTION_PERMISSIONS) as $a) {
            $out[$a] = $this->canAt($a, $stationId);
        }

        return $out;
    }

    /** @return array<int, true> */
    private function assigned(): array
    {
        if ($this->assigned === null) {
            $this->assigned = self::tablesReady()
                ? StationStaff::query()->where('staff_user_id', $this->staff->id)->where('active', true)->pluck('station_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all()
                : [];
        }

        return $this->assigned;
    }
}
