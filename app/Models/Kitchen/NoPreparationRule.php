<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Supervisor exclusion: an item intentionally never prepared (order-integrity.md, 2.2).
 * match_type item_id, category_id or description_prefix; effect exclude, or include for an item
 * override of a category rule. Precedence: App\Services\Kitchen\Routing\NoPreparationPolicy.
 */
class NoPreparationRule extends KitchenModel
{
    protected $table = 'kitchen_no_preparation_rules';

    protected $casts = ['active' => 'boolean', 'deactivated_at' => 'datetime'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }

    public const TYPES = ['item_id' => 'Item', 'category_id' => 'Category', 'description_prefix' => 'Description starts with'];

    /** Does the rule's match apply (ignoring its effect)? Use NoPreparationPolicy for the decision. */
    public function matches(?int $itemId, ?string $description, ?int $categoryId = null): bool
    {
        return match ($this->match_type) {
            'category_id' => $categoryId !== null && (string) $categoryId === trim((string) $this->match_value),
            'item_id' => $itemId !== null && (string) $itemId === trim((string) $this->match_value),
            'description_prefix' => $description !== null && $this->match_value !== ''
                && stripos(ltrim($description), ltrim((string) $this->match_value)) === 0,
            default => false,
        };
    }
}
