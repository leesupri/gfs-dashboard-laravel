<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;

/**
 * What a category no-preparation rule would do, before a supervisor applies it
 * (phase3-implementation.md, 1). Reads the current item routing snapshots only.
 *
 * Every item currently in the category is listed with its routing and its outcome:
 *  - excluded           the rule would exclude it;
 *  - kept_by_override   an item override keeps it expected;
 *  - already_excluded   an item rule already excludes it.
 * Items with Kitchen Display or paper routing are flagged: excluding them silences missing-record
 * checks for items that Quinos does send to the kitchen. Items that join the category later are
 * excluded too; the page says so. The hash binds the decision to the list that was reviewed.
 */
final class CategoryRulePreview
{
    public function __construct(private readonly ConfigTimeline $timeline = new ConfigTimeline())
    {
    }

    /** @return array<string, mixed> */
    public function preview(int $categoryId): array
    {
        $policy = NoPreparationPolicy::load();
        $routing = new ItemRouting($this->timeline);
        $rows = [];
        $counts = ['excluded' => 0, 'kept_by_override' => 0, 'already_excluded' => 0, 'routed' => 0, 'inactive_or_not_for_sale' => 0];
        $items = ItemRoutingSnapshot::query()->whereNull('observed_to')->where('category_id', $categoryId)->orderBy('quinos_item_id')->get();
        foreach ($items as $item) {
            $id = (int) $item->quinos_item_id;
            $a = $routing->analyse($item, null);
            $override = $policy->override($id);
            $existing = $policy->excludedBy($id, null, $item->name);   // without the category: item or prefix rules
            $outcome = match (true) {
                $override !== null => 'kept_by_override',
                $existing !== null => 'already_excluded',
                default => 'excluded',
            };
            $routed = $a['kds_printer_ids'] !== [] || $a['slot_printer_ids'] !== [];
            $counts[$outcome]++;
            $counts['routed'] += (int) ($routed && $outcome === 'excluded');
            $counts['inactive_or_not_for_sale'] += (int) (! $item->active || ! $item->sales);
            $rows[] = [
                'id' => $id, 'name' => $item->name, 'active' => (bool) $item->active, 'sales' => (bool) $item->sales, 'modifier' => (bool) $item->is_modifier,
                'kds' => $a['kds_printer_ids'], 'slots' => $a['slot_printer_ids'], 'routed' => $routed, 'outcome' => $outcome,
                'override' => $override?->only(['id', 'reason']), 'existing' => $existing?->only(['id', 'match_type', 'match_value', 'reason']),
                'routing_hash' => $item->routing_hash,
            ];
        }
        $open = ExceptionCase::query()->where('code', 'CFG_NO_PRINTER_NOT_EXCLUDED')->where('fingerprint', 'CFG_NO_PRINTER_NOT_EXCLUDED|category:' . $categoryId)
            ->whereIn('status', ExceptionCatalogue::ACTIVE)->get(['id', 'reference', 'status']);

        return [
            'category_id' => $categoryId,
            'category_name' => \App\Models\Kitchen\CategorySnapshot::currentNames()[$categoryId] ?? null,
            'existing_rule' => $policy->categoryRule($categoryId)?->only(['id', 'reason', 'created_at']),
            'items' => $rows,
            'counts' => $counts + ['total' => count($rows)],
            'open_exceptions' => $open->map(fn ($e) => ['id' => $e->id, 'reference' => $e->reference, 'status' => $e->status])->all(),
            'hash' => self::hash($categoryId, $rows),
        ];
    }

    private static function hash(int $categoryId, array $rows): string
    {
        return sha1(json_encode([$categoryId, array_map(static fn ($r) => [$r['id'], $r['routing_hash'], $r['outcome']], $rows)]));
    }
}
