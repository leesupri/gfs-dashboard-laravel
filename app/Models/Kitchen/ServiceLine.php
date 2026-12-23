<?php

namespace App\Models\Kitchen;

/**
 * Service counters of one logical item (one top-level kitchen line), created at its first service
 * action (phase6b-implementation.md, section 4). Portions, decimal-safe. Changed only inside a
 * transaction that holds this row's lock and checks its version; every change appends a ServiceEvent.
 *
 *  - in hand (collected, not yet served)   = collected − served − returned
 *  - returned, awaiting confirmation       = returned − released − withdrawn
 *  - served (customer-facing)              = served + direct
 *  - left the pass and not come back       = collected − released + direct
 */
class ServiceLine extends KitchenModel
{
    public const MODE_FULL = 'full';

    public const MODE_DIRECT = 'direct';

    public const MODE_TAKEAWAY = 'takeaway';

    public const MODES = [self::MODE_FULL, self::MODE_DIRECT, self::MODE_TAKEAWAY];

    /** The current definition of the service workflows (recorded on every row and event). */
    public const WORKFLOW_VERSION = 1;

    protected $table = 'kitchen_service_lines';

    protected $casts = [
        'qty_collected' => 'float', 'qty_served' => 'float', 'qty_direct' => 'float', 'qty_returned' => 'float',
        'qty_released' => 'float', 'qty_withdrawn' => 'float', 'qty_settled_excess' => 'float', 'needs_review' => 'boolean', 'version' => 'integer',
        'workflow_version' => 'integer', 'first_collected_at' => 'datetime', 'last_event_at' => 'datetime',
    ];

    public static function tablesReady(): bool
    {
        return \Illuminate\Support\Facades\Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_service_events');
    }
}
