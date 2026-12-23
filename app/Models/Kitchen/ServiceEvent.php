<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only service history (phase6b-implementation.md, section 5). Rows are never updated or
 * deleted; a correction is a new row that names the event it corrects.
 */
class ServiceEvent extends KitchenModel
{
    public const UPDATED_AT = null;

    /** Changes the counters. */
    public const QUANTITY_EVENTS = ['collected', 'served', 'handed_over', 'served_direct', 'returned', 'return_released', 'return_withdrawn'];

    /** Reports and decisions (no counter change, except a correction). */
    public const REPORT_EVENTS = ['problem_reported', 'incorrect_delivery', 'guest_complaint', 'corrected', 'review_resolved'];

    public const LABELS = [
        'collected' => 'Collected from the pass', 'served' => 'Served', 'handed_over' => 'Handed over (takeaway)', 'served_direct' => 'Served directly (no collection step)',
        'returned' => 'Returned to the pass', 'return_released' => 'Return confirmed fit to deliver again', 'return_withdrawn' => 'Return confirmed not to be delivered again',
        'problem_reported' => 'Delivery problem reported', 'incorrect_delivery' => 'Incorrect delivery reported', 'guest_complaint' => 'Guest complaint recorded',
        'corrected' => 'Service record corrected (supervisor)', 'review_resolved' => 'Service review resolved (supervisor)',
    ];

    public const BASIS_LABELS = [
        'self_reported' => 'self-reported (own sign-in)', 'selected_on_shared_screen' => 'selected on a shared screen (not verified)',
        'supervisor_recorded' => 'recorded by a supervisor',
    ];

    protected $table = 'kitchen_service_events';

    protected $casts = ['details' => 'array', 'created_at' => 'datetime', 'quantity' => 'float', 'workflow_version' => 'integer'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_staff_id');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'handler_staff_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(ServiceLine::class, 'service_line_id');
    }
}
