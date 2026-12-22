<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Supervisor exclusion: an item intentionally never prepared (order-integrity.md, 2.2). */
class NoPreparationRule extends KitchenModel
{
    protected $table = 'kitchen_no_preparation_rules';

    protected $casts = ['active' => 'boolean', 'deactivated_at' => 'datetime'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }

    public function matches(?int $itemId, ?string $description): bool
    {
        return match ($this->match_type) {
            'item_id' => $itemId !== null && (string) $itemId === trim((string) $this->match_value),
            'description_prefix' => $description !== null && $this->match_value !== ''
                && stripos(ltrim($description), ltrim((string) $this->match_value)) === 0,
            default => false,
        };
    }
}
