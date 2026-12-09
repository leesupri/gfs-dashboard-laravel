<?php

namespace App\Services\MenuCost;

use App\Models\MenuCostAlert;
use App\Models\MenuCostPolicy;
use App\Services\Reports\ItemEngineeringReport;
use Throwable;

/**
 * Cost severity of a Menu Engineering row, from the row's existing figures (nothing is
 * recalculated here) and the cost policies.
 *
 * Thresholds, each field on its own: Item > Category > Department > Global default.
 *
 * Severity:
 *   data_issue – the calculation is incomplete (no recipe, a missing ingredient cost or
 *                inventory→recipe conversion at ANY sub-recipe level, an invalid quantity or
 *                yield, a recipe loop, a calculation limit, or no selling price). Never treated
 *                as a verified cost, never given a cost % and never compared with history.
 *   critical   – current recipe cost above the selling price (negative margin; more than
 *                Rp 0,005 above, so rounding noise never makes an item critical)
 *   high       – cost % ≥ the high-cost threshold
 *   warning    – cost % ≥ the warning threshold
 *   ok         – below the warning threshold
 * Cost % is compared at ONE decimal, the precision shown on every screen and e-mail, so an item
 * shown as "45,0%" is always classified at a 45 % threshold (44,96 % → 45,0 % → warning).
 *
 * Cost source (shown with every figure; see COST_SOURCES): only a complete RECIPE cost is a
 * verified cost. An item without a recipe keeps the report's own fallback cost (inventory average
 * cost, then purchase price ÷ conversion) for reference, but stays a data issue: Quinos data alone
 * cannot tell a resale item from a recipe that was never entered (docs/menu-cost-alerts.md §2.2).
 *
 * Changes (only between two COMPLETE calculations with the same price level and cost basis):
 * cost increase ≥ increase %, price decrease, margin deterioration ≥ increase %, newly negative
 * margin, and a threshold crossed upwards.
 */
class MenuCostEvaluator
{
    public const REASONS = [
        'cost_above_price'     => 'Recipe cost above selling price',
        'negative_margin'      => 'Negative margin',
        'high_cost'            => 'Cost % at or above the high-cost threshold',
        'above_target'         => 'Cost % at or above the warning threshold',
        'missing_recipe'       => 'Missing recipe (data issue)',
        'missing_cost'         => 'Missing ingredient cost or unit conversion (data issue)',
        'incomplete_sub_recipe' => 'Sub-recipe cost incomplete (data issue)',
        'invalid_quantity'     => 'Invalid ingredient quantity (data issue)',
        'invalid_yield'        => 'Invalid recipe yield (data issue)',
        'complexity_limit'     => 'Recipe too deeply nested or too large to verify (data issue)',
        'recipe_loop'          => 'Recipe loop (data issue)',
        'no_price'             => 'No selling price (data issue)',
        'price1_fallback'      => 'Price 2 missing: Price 1 used',
        'cost_increase'        => 'Recipe cost increased',
        'price_decrease'       => 'Selling price decreased',
        'margin_deterioration' => 'Margin deteriorated',
        'newly_negative'       => 'Margin newly negative',
        'threshold_crossed'    => 'Crossed a cost threshold',
    ];

    /** Where an item's cost comes from. Only "recipe" is a verified cost. */
    public const COST_SOURCES = [
        'recipe'            => 'Recipe cost',
        'recipe_incomplete' => 'Recipe cost (incomplete)',
        'inventory_average' => 'Inventory average cost (reference only, no recipe)',
        'purchase_price'    => 'Purchase price ÷ conversion (reference only, no recipe)',
        'last_purchase'     => 'Last purchase price (reference only, no recipe)',
        'unknown'           => 'No cost data',
    ];

    /** Rounding of cost % before it is compared with a threshold (= display precision). */
    public const PCT_DECIMALS = 1;

    public const CHANGE_REASONS = ['cost_increase', 'price_decrease', 'margin_deterioration', 'newly_negative', 'threshold_crossed'];

    /** Reasons that mean the recipe cost data is incomplete (the "Missing cost data" filter). */
    public const COST_DATA_REASONS = ['missing_cost', 'incomplete_sub_recipe', 'invalid_quantity', 'invalid_yield', 'complexity_limit', 'recipe_loop'];

    /** Department suggested for an item-level reason (line-level issues carry their own). */
    public const REASON_DEPARTMENTS = [
        'missing_recipe' => 'Kitchen (recipe owner); Accounting to confirm resale items',
        'no_price'       => 'Finance / Accounting',
        // on the sales item's own recipe (on a sub-recipe they come with its ingredient)
        'invalid_yield'    => 'Kitchen (recipe owner)',
        'complexity_limit' => 'IT / Support',
    ];

    /** @var array<string, array<int, MenuCostPolicy>>|null */
    private ?array $policies = null;

    public function __construct(private MenuCostSettings $settings)
    {
    }

    /** Forget loaded policies (after a change). */
    public function reset(): void
    {
        $this->policies = null;
    }

    /**
     * Thresholds for one item, each with where it came from.
     *
     * @return array{warning: float, high: float, increase: float, source: array{warning: string, high: string, increase: string}}
     */
    public function thresholds(int $itemId, mixed $categoryId, mixed $departmentId): array
    {
        $p = $this->policies();
        $chain = array_filter([
            isset($p['item'][$itemId]) ? $p['item'][$itemId] : null,
            $categoryId !== null && isset($p['category'][(int) $categoryId]) ? $p['category'][(int) $categoryId] : null,
            $departmentId !== null && isset($p['department'][(int) $departmentId]) ? $p['department'][(int) $departmentId] : null,
        ]);
        $global = $this->settings->all();
        $out = ['source' => []];

        foreach (['warning' => 'warning_pct', 'high' => 'high_pct', 'increase' => 'increase_pct'] as $name => $field) {
            $out[$name] = (float) $global[$field];
            $out['source'][$name] = 'Global default';
            foreach ($chain as $policy) {
                if ($policy->{$field} !== null) {
                    $out[$name] = (float) $policy->{$field};
                    $out['source'][$name] = MenuCostPolicy::SCOPES[$policy->scope] . ($policy->scope_name ? ': ' . $policy->scope_name : '');
                    break;
                }
            }
        }
        // A specific warning above an inherited high threshold would invert the bands.
        if ($out['high'] < $out['warning']) {
            $out['high'] = $out['warning'];
        }

        return $out;
    }

    /**
     * @param  array       $row       a menu row of ItemEngineeringReport::run()
     * @param  array|null  $previous  latest verified snapshot before this calculation (same level and basis)
     * @return array{severity: string, reasons: list<string>, complete: bool, thresholds: array, price_source: string, change: ?array}
     */
    public function evaluate(array $row, int $priceLevel, ?array $previous = null): array
    {
        $th = $this->thresholds((int) $row['id'], $row['category_id'] ?? null, $row['department_id'] ?? null);
        $flags = $row['flags'] ?? [];
        $price = (float) $row['price'];
        $cost = (float) $row['cost'];
        $reasons = [];

        $types = $row['issueTypes'] ?? [];
        $noRecipe = in_array('no_recipe', $flags, true);

        if ($noRecipe) {
            $reasons[] = 'missing_recipe';
        }
        if (array_intersect($types, ['no_cost', 'no_conversion', 'unknown_item', 'missing_sub_recipe'])
            || ($types === [] && (in_array('missing_cost', $flags, true) || ($cost <= 0 && !$noRecipe)))) {
            $reasons[] = 'missing_cost';
        }
        if (in_array('invalid_qty', $types, true)) {
            $reasons[] = 'invalid_quantity';
        }
        if (in_array('invalid_yield', $types, true)) {
            $reasons[] = 'invalid_yield';
        }
        if (array_intersect($types, ['depth_limit', 'complexity_limit'])) {
            $reasons[] = 'complexity_limit';
        }
        if (array_filter($row['issues'] ?? [], fn ($i) => !empty($i['path']))) {
            $reasons[] = 'incomplete_sub_recipe';
        }
        if (in_array('cycle', $flags, true)) {
            $reasons[] = 'recipe_loop';
        }
        if ($price <= 0) {
            $reasons[] = 'no_price';
        }
        // A row the report did not verify is never complete here, whatever the flags say.
        if (!$noRecipe && $reasons === [] && array_key_exists('verified', $row) && !$row['verified']) {
            $reasons[] = 'missing_cost';
        }
        $complete = $reasons === [];
        $pct = $row['costPct'] === null ? null : round((float) $row['costPct'], self::PCT_DECIMALS);

        if (!$complete) {
            $severity = 'data_issue';
        } elseif ($cost - $price > 0.005) {
            $severity = 'critical';
            array_push($reasons, 'cost_above_price', 'negative_margin');
        } elseif ($pct !== null && $pct >= round($th['high'], self::PCT_DECIMALS)) {
            $severity = 'high';
            $reasons[] = 'high_cost';
        } elseif ($pct !== null && $pct >= round($th['warning'], self::PCT_DECIMALS)) {
            $severity = 'warning';
            $reasons[] = 'above_target';
        } else {
            $severity = 'ok';
        }

        $fallback = in_array('price_fallback', $flags, true);
        if ($fallback) {
            $reasons[] = 'price1_fallback';
        }

        $change = null;
        if ($complete && $previous && !empty($previous['complete']) && (float) ($previous['cost'] ?? 0) > 0) {
            $change = $this->compare($row, $severity, $th, $previous);
            array_push($reasons, ...$change['reasons']);
        }

        return [
            'severity'     => $severity,
            'reasons'      => array_values(array_unique($reasons)),
            'complete'     => $complete,
            'thresholds'   => $th,
            'price_source' => $fallback ? 'price1_fallback' : 'price' . $priceLevel,
            'cost_source'  => self::costSource($row),
            'change'       => $change,
        ];
    }

    /** Cost source of a report row (see COST_SOURCES). */
    public static function costSource(array $row): string
    {
        $flags = $row['flags'] ?? [];
        if (!in_array('no_recipe', $flags, true)) {
            $incomplete = array_key_exists('verified', $row) ? !$row['verified'] : (bool) array_intersect($flags, ['missing_cost', 'cycle']);

            return $incomplete || (float) ($row['cost'] ?? 0) <= 0 ? 'recipe_incomplete' : 'recipe';
        }
        if ((float) ($row['cost'] ?? 0) <= 0) {
            return 'unknown';
        }

        return match ($row['costSource'] ?? 'none') {
            'average'  => 'inventory_average',
            'purchase' => 'purchase_price',
            'last'     => 'last_purchase',
            default    => 'unknown',
        };
    }

    public static function costSourceLabel(?string $source): string
    {
        return self::COST_SOURCES[$source ?? 'unknown'] ?? (string) $source;
    }

    /**
     * Top-level ingredient costs per portion, for snapshots and change explanations. An ingredient
     * whose cost is not verified carries its issues as evidence: what is wrong, on which item, the
     * sub-recipe path to it and the department suggested to fix it (stored, so the evidence of a
     * sent alert never changes when the labels do).
     */
    public static function ingredients(array $row): array
    {
        $yield = (float) ($row['production'] ?? 1) > 0 ? (float) $row['production'] : 1.0;

        return array_map(function ($l) use ($yield) {
            $ok = $l['ok'] ?? (empty($l['flags']) || !array_intersect($l['flags'], ['no_cost', 'no_conversion', 'unknown_item', 'cycle']));
            $out = [
                'item_id'   => (int) $l['item_id'],
                'code'      => (string) $l['code'],
                'name'      => (string) $l['name'],
                'unit_cost' => round((float) $l['unitCost'], 4),
                'cost'      => round((float) $l['cost'] / $yield, 4),
                'ok'        => $ok,
            ];
            if (!$ok && !empty($l['issues'])) {
                $out['issues'] = array_map(fn ($i) => [
                    'type'       => (string) $i['type'],
                    'label'      => ItemEngineeringReport::ISSUES[$i['type']][0] ?? (string) $i['type'],
                    'item_code'  => mb_substr((string) $i['item_code'], 0, 60),
                    'item_name'  => mb_substr((string) $i['item_name'], 0, 200),
                    'path'       => array_map(fn ($p) => mb_substr((string) $p, 0, 200), array_slice((array) $i['path'], 0, 12)),
                    'department' => ItemEngineeringReport::ISSUES[$i['type']][1] ?? '',
                ], array_slice($l['issues'], 0, 5));
            }

            return $out;
        }, $row['lines'] ?? []);
    }

    /**
     * Why an alert item's full cost cannot be verified, one entry per cause: [path (sub-recipes from
     * the sales item down), item, problem, department]. From the stored snapshot only.
     *
     * @return list<array{path: list<string>, item: string, label: string, department: string}>
     */
    public static function evidence(array $item): array
    {
        $out = [];
        foreach ((array) ($item['ingredients'] ?? []) as $ing) {
            foreach ((array) ($ing['issues'] ?? []) as $i) {
                $out[] = [
                    'path'       => (array) ($i['path'] ?? []),
                    'item'       => trim(($i['item_name'] ?? '') . (($i['item_code'] ?? '') !== '' ? ' (' . $i['item_code'] . ')' : '')),
                    'label'      => (string) ($i['label'] ?? ''),
                    'department' => (string) ($i['department'] ?? ''),
                ];
            }
        }
        $covered = array_column(array_merge(...array_map(fn ($ing) => (array) ($ing['issues'] ?? []), (array) ($item['ingredients'] ?? []) ?: [[]])), 'type');
        foreach ((array) ($item['reasons'] ?? []) as $r) {
            $lineTypes = ['invalid_yield' => ['invalid_yield'], 'complexity_limit' => ['depth_limit', 'complexity_limit']][$r] ?? [];
            if (isset(self::REASON_DEPARTMENTS[$r]) && !array_intersect($lineTypes, $covered)) {
                $out[] = ['path' => [], 'item' => '', 'label' => self::reasonLabel($r), 'department' => self::REASON_DEPARTMENTS[$r]];
            }
        }

        return $out;
    }

    /** One evidence entry as text: "Bread › Dough (P-DOUGH): Salt (R-SALT) — problem · suggested: department". */
    public static function evidenceText(array $e, string $parent): string
    {
        $where = implode(' › ', array_filter([$parent, ...$e['path']], fn ($p) => $p !== ''));
        $what = $where === '' ? $e['item'] : ($e['item'] === '' ? $where : $where . ': ' . $e['item']);

        return ($what === '' ? '' : $what . ' — ') . $e['label'] . ($e['department'] !== '' ? ' · suggested: ' . $e['department'] : '');
    }

    public static function reasonLabel(string $key): string
    {
        return self::REASONS[$key] ?? $key;
    }

    private function compare(array $row, string $severity, array $th, array $prev): array
    {
        $cost = (float) $row['cost'];
        $price = (float) $row['price'];
        $margin = (float) $row['margin'];
        $pCost = (float) $prev['cost'];
        $pPrice = (float) ($prev['price'] ?? 0);
        $pMargin = (float) ($prev['margin'] ?? 0);
        $costChange = ($cost - $pCost) / $pCost * 100;
        $reasons = [];

        if ($costChange >= $th['increase']) {
            $reasons[] = 'cost_increase';
        }
        if ($pPrice > 0 && $price < $pPrice - 0.005) {
            $reasons[] = 'price_decrease';
        }
        if ($pMargin > 0 && ($pMargin - $margin) / $pMargin * 100 >= $th['increase']) {
            $reasons[] = 'margin_deterioration';
        }
        if ($pMargin >= 0 && $margin < 0) {
            $reasons[] = 'newly_negative';
        }
        $prevSeverity = (string) ($prev['severity'] ?? 'ok');
        if (in_array($severity, ['warning', 'high', 'critical'], true)
            && (MenuCostAlert::SEVERITY_RANK[$severity] ?? 0) > (MenuCostAlert::SEVERITY_RANK[$prevSeverity] ?? 0)) {
            $reasons[] = 'threshold_crossed';
        }

        return [
            'reasons'          => $reasons,
            'cost_change_pct'  => round($costChange, 2),
            'previous'         => [
                'cost'          => $pCost,
                'price'         => $pPrice,
                'margin'        => $pMargin,
                'severity'      => $prevSeverity,
                'calculated_at' => $prev['calculated_at'] ?? null,
            ],
            'ingredients'      => $this->ingredientChanges(self::ingredients($row), (array) ($prev['ingredients'] ?? [])),
        ];
    }

    /** Ingredients whose cost per portion changed, largest change first (top 5). */
    private function ingredientChanges(array $now, array $before): array
    {
        $old = [];
        foreach ($before as $i) {
            if (isset($i['item_id'])) {
                $old[(int) $i['item_id']] = $i;
            }
        }
        $out = [];
        foreach ($now as $i) {
            $o = $old[$i['item_id']] ?? null;
            if (!$o || !$i['ok'] || empty($o['ok'])) {
                continue;
            }
            $delta = (float) $i['cost'] - (float) $o['cost'];
            if (abs($delta) < 0.005) {
                continue;
            }
            $out[] = [
                'name'           => $i['name'],
                'code'           => $i['code'],
                'previous_cost'  => (float) $o['cost'],
                'cost'           => (float) $i['cost'],
                'delta'          => round($delta, 4),
                'unit_change_pct' => (float) $o['unit_cost'] > 0 ? round(((float) $i['unit_cost'] - (float) $o['unit_cost']) / (float) $o['unit_cost'] * 100, 2) : null,
            ];
        }
        usort($out, fn ($a, $b) => abs($b['delta']) <=> abs($a['delta']));

        return array_slice($out, 0, 5);
    }

    private function policies(): array
    {
        if ($this->policies !== null) {
            return $this->policies;
        }
        $this->policies = ['department' => [], 'category' => [], 'item' => []];
        try {
            foreach (MenuCostPolicy::all() as $p) {
                $this->policies[$p->scope][(int) $p->scope_id] = $p;
            }
        } catch (Throwable) {
            // App DB unavailable: global defaults only.
        }

        return $this->policies;
    }
}
