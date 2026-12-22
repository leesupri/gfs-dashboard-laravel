<?php

namespace App\Models\Kitchen;

/**
 * A line selected for a recovery attempt, as it was when requested: the original sent quantity, the
 * effective active quantity and the recorded preparation progress are kept apart. Never updated.
 */
class RecoveryAttemptLine extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_recovery_attempt_lines';

    protected $casts = ['quantity_sent' => 'float', 'quantity_active' => 'float', 'qty_started' => 'float', 'qty_ready' => 'float', 'created_at' => 'datetime'];
}
