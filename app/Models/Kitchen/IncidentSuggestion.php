<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A record the system suggests for a manual incident. Attached only when a person accepts it. */
class IncidentSuggestion extends KitchenModel
{
    protected $table = 'kitchen_incident_suggestions';

    protected $casts = ['decided_at' => 'datetime'];

    public function decider(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'decided_by');
    }
}
