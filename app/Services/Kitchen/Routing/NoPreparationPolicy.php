<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\NoPreparationRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Which items are intentionally never prepared (order-integrity.md, 2.2; phase3-implementation.md, 1).
 *
 * Precedence, most specific first:
 *  1. an item override (match_type item_id, effect include) keeps the item expected, whatever
 *     category or description rule would exclude it;
 *  2. an item rule (item_id, exclude);
 *  3. a category rule (category_id, exclude), using the item's category at the time in question;
 *  4. a description-prefix rule.
 *
 * Rules only stop "expected" checks from raising exceptions. They never change Quinos and are
 * never created automatically for unrouted items.
 */
final class NoPreparationPolicy
{
    /** @var array<int, NoPreparationRule> */
    private array $include = [];
    /** @var array<int, NoPreparationRule> */
    private array $item = [];
    /** @var array<int, NoPreparationRule> */
    private array $category = [];
    /** @var list<NoPreparationRule> */
    private array $prefix = [];

    /** @param Collection<int, NoPreparationRule>|iterable<NoPreparationRule> $rules active rules */
    public function __construct(iterable $rules)
    {
        foreach ($rules as $r) {
            $value = trim((string) $r->match_value);
            $include = ($r->effect ?? 'exclude') === 'include';
            match (true) {
                $r->match_type === 'item_id' && $include => $this->include[(int) $value] = $r,
                $r->match_type === 'item_id' => $this->item[(int) $value] ??= $r,
                $r->match_type === 'category_id' && ! $include => $this->category[(int) $value] ??= $r,
                $r->match_type === 'description_prefix' && ! $include => $this->prefix[] = $r,
                default => null,
            };
        }
    }

    public static function load(): self
    {
        return new self(NoPreparationRule::query()->where('active', true)->orderBy('id')->get());
    }

    public static function categoriesSupported(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasColumn('kitchen_no_preparation_rules', 'effect');
    }

    /** The rule that excludes the item, or null when it is expected (no rule, or an override). */
    public function excludedBy(?int $itemId, ?int $categoryId, ?string $description): ?NoPreparationRule
    {
        if ($itemId !== null && isset($this->include[$itemId])) {
            return null;
        }
        if ($itemId !== null && isset($this->item[$itemId])) {
            return $this->item[$itemId];
        }
        if ($categoryId !== null && isset($this->category[$categoryId])) {
            return $this->category[$categoryId];
        }
        foreach ($this->prefix as $r) {
            if ($r->matches($itemId, $description)) {
                return $r;
            }
        }

        return null;
    }

    public function excluded(?int $itemId, ?int $categoryId, ?string $description): bool
    {
        return $this->excludedBy($itemId, $categoryId, $description) !== null;
    }

    /** The item override that keeps an item expected, if any. */
    public function override(?int $itemId): ?NoPreparationRule
    {
        return $itemId === null ? null : ($this->include[$itemId] ?? null);
    }

    /** The exclusion that would apply without the item's override (shown beside an override). */
    public function wouldExclude(?int $itemId, ?int $categoryId, ?string $description): ?NoPreparationRule
    {
        $without = clone $this;
        if ($itemId !== null) {
            unset($without->include[$itemId]);
        }

        return $without->excludedBy($itemId, $categoryId, $description);
    }

    public function categoryRule(int $categoryId): ?NoPreparationRule
    {
        return $this->category[$categoryId] ?? null;
    }
}
