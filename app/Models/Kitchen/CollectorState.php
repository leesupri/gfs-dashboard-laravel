<?php

namespace App\Models\Kitchen;

class CollectorState extends KitchenModel
{
    protected $table = 'kitchen_collector_state';

    protected $primaryKey = 'stream';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'initialised_at' => 'datetime',
        'last_success_at' => 'datetime',
        'previous_success_at' => 'datetime',
        'last_attempt_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'backoff_until' => 'datetime',
        'circuit_open_since' => 'datetime',
        'last_error_at' => 'datetime',
        'extra' => 'array',
    ];
}
