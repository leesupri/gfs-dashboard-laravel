<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only recovery history. evidence_class tells what kind of evidence an entry is:
 * system_observed (recorded by the portal or collected from Quinos), inferred (derived by a rule, such
 * as an outcome becoming unknown), human_reported (a staff statement) or decision (authorise, reject).
 */
class RecoveryEvent extends KitchenModel
{
    public const UPDATED_AT = null;

    public const CLASSES = [
        'system_observed' => 'Observed by the system',
        'inferred' => 'Inferred',
        'human_reported' => 'Reported by staff',
        'decision' => 'Staff decision',
    ];

    protected $table = 'kitchen_recovery_events';

    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_id');
    }
}
