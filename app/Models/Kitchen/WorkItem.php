<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One kitchen line at one station (workflow-and-statuses.md; phase3-implementation.md, 3).
 * station_key 0 holds lines that could not be placed at a station with certainty. Local status
 * only (phase4-implementation.md, 2): pending (awaiting acknowledgement), acknowledged, preparing,
 * ready. Cancelled is derived from Quinos void evidence, never stored. Nothing here is written to Quinos.
 */
class WorkItem extends KitchenModel
{
    public const UNASSIGNED = 0;

    public const STATUSES = ['pending', 'acknowledged', 'preparing', 'ready'];

    protected $table = 'kitchen_work_items';

    protected $casts = [
        'printer_ids' => 'array',
        'eligible_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'qty_started' => 'float',
        'qty_ready' => 'float',
        'qty_active_seen' => 'float',
        'src_quantity_seen' => 'float',
        'src_void_seen' => 'float',
        'cancel_notice_qty' => 'float',
        'screen_seen_at' => 'datetime',
        'prep_started_at' => 'datetime',
        'first_ready_at' => 'datetime',
        'ready_at' => 'datetime',
        'cancel_observed_at' => 'datetime',
        'cancel_ack_at' => 'datetime',
        'needs_review' => 'boolean',
        'ack_completes' => 'boolean',
        'prep_delay_seconds' => 'integer',
        'version' => 'integer',
    ];

    public const MODE_PREPARATION = 'preparation';

    public const MODE_ACKNOWLEDGEMENT = 'acknowledgement';

    /** Phase 5A: the workflow mode is stored per item (2026_12_28_000001), once that migration has run. Call once per request. */
    public static function modeReady(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection((string) config('kitchen.app_connection'))->hasColumn('kitchen_work_items', 'workflow_mode');
    }

    /**
     * The workflow this item follows (phase5a-integration-acceptance.md, section 5). A recorded mode is kept
     * whatever the station's setting is now. Without one (items created before the mode was stored, with no
     * recorded preparation), the item follows the station's current setting, and says so: nothing is inferred.
     *
     * @param  callable(int): bool  $stationTracks  the station's current setting
     * @return array{mode: string, recorded: bool, basis: ?string}
     */
    public function resolveMode(callable $stationTracks): array
    {
        $stored = $this->getAttribute('workflow_mode');
        if (in_array($stored, [self::MODE_PREPARATION, self::MODE_ACKNOWLEDGEMENT], true)) {
            return ['mode' => $stored, 'recorded' => true, 'basis' => $this->getAttribute('workflow_mode_basis')];
        }
        $tracks = $this->station_key > 0 && $stationTracks((int) $this->station_key);

        return ['mode' => $tracks ? self::MODE_PREPARATION : self::MODE_ACKNOWLEDGEMENT, 'recorded' => false, 'basis' => null];
    }

    public const ROLE_REQUIREMENT = 'requirement';

    public const ROLE_OBSERVER = 'observer';

    public const RELEASE_TOGETHER = 'together';

    public const RELEASE_INDEPENDENT = 'independent';

    /** Phase 6A: the Expo coordination policy is stored per item (2026_12_29_000001), once that migration has run. Call once per request. */
    public static function coordinationReady(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection((string) config('kitchen.app_connection'))->hasColumn('kitchen_work_items', 'coord_role');
    }

    /** Phase 6B: the service workflow is stored per item and the service tables exist (2026_12_30_000001). Call once per request. */
    public static function serviceReady(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection((string) config('kitchen.app_connection'))->hasColumn('kitchen_work_items', 'service_mode')
            && \App\Models\Kitchen\ServiceLine::tablesReady();
    }

    /**
     * The Expo coordination policy of this item (phase6a-implementation.md, section 4). A recorded policy is kept
     * whatever the settings are now; without one the current settings apply, and the result says so.
     *
     * @param  callable(int): array{role: string, release: string, ack_completes: bool}  $current  the station's current policy
     * @return array{role: string, release: string, ack_completes: bool, recorded: bool}
     */
    public function resolveCoordination(callable $current): array
    {
        $role = $this->getAttribute('coord_role');
        if (in_array($role, [self::ROLE_REQUIREMENT, self::ROLE_OBSERVER], true)) {
            return ['role' => $role, 'release' => $this->getAttribute('release_mode') === self::RELEASE_INDEPENDENT ? self::RELEASE_INDEPENDENT : self::RELEASE_TOGETHER,
                'ack_completes' => (bool) $this->getAttribute('ack_completes'), 'recorded' => true];
        }
        if ($this->station_key <= 0) {
            return ['role' => self::ROLE_REQUIREMENT, 'release' => self::RELEASE_TOGETHER, 'ack_completes' => false, 'recorded' => false];
        }

        return $current((int) $this->station_key) + ['recorded' => false];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(SourceLine::class, 'source_line_id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'station_id');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'acknowledged_by');
    }
}
