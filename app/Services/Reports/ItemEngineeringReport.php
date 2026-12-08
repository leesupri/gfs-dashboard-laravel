<?php

namespace App\Services\Reports;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Item Engineering: per-item recipe cost, price, cost %, margin and (optionally) menu engineering
 * from sales of a period; plus a purchasing view of purchased items with their purchase history.
 *
 * Read-only against Quinos (reports_mysql): plain SELECTs on tbl_items, tbl_recipes,
 * tbl_categories, tbl_departments, tbl_sales/tbl_invoices/tbl_sales_lines (only when a sales
 * period is chosen) and tbl_purchase_invoices/lines/tbl_partners (only for the purchasing view or
 * the "last purchase" cost basis). The item master and recipes are small (a few thousand rows), so
 * they are loaded once and the cost tree is computed in PHP, including sub-recipes.
 *
 * Cost of one INVENTORY unit of an item, by basis (first non-zero wins):
 *   average  : averageCost → purchasePrice / purchaseToInventoryConversion → own recipe
 *   purchase : purchase price → own recipe → averageCost
 *   last     : last purchase in the look-back window → averageCost → purchase price → own recipe
 * A recipe line costs (quantity / inventoryToRecipeConversion) × that unit cost. A recipe's cost per
 * portion is its lines' total divided by the item's production (yield), as Quinos defines recipes.
 */
class ItemEngineeringReport
{
    public const VIEWS   = ['menu' => 'Menu engineering', 'purchasing' => 'Purchasing items'];
    public const BASES   = ['average' => 'Average cost', 'purchase' => 'Purchase price', 'last' => 'Last purchase price'];
    public const TYPES   = ['sales' => 'Sales items', 'recipe' => 'Items with a recipe', 'all' => 'All items'];
    public const CLASSES = ['star' => 'Star', 'plowhorse' => 'Plowhorse', 'puzzle' => 'Puzzle', 'dog' => 'Dog'];
    public const FLAGS   = [
        'missing_cost' => 'Missing ingredient cost',
        'no_recipe'    => 'No recipe',
        'over_target'  => 'Cost % above target',
        'over_price'   => 'Cost above price',
    ];
    public const SORTS = [
        'menu'       => ['name' => 'Category, name', 'cost_pct' => 'Cost % (high first)', 'margin' => 'Margin (high first)',
                         'qty' => 'Qty sold (high first)', 'cm_total' => 'Total contribution (high first)', 'cost' => 'Cost (high first)'],
        'purchasing' => ['name' => 'Category, name', 'spend' => 'Spend in window (high first)',
                         'change' => 'Price change (high first)', 'last_date' => 'Last purchase (latest first)', 'used' => 'Used in recipes (most first)'],
    ];

    /** Longest period a sales or purchase query may cover (protects Quinos). */
    public const MAX_DAYS = 366;
    /** Purchasing view without dates, and the "last purchase" basis, look back this far. */
    public const DEFAULT_WINDOW_DAYS = 90;
    public const LAST_PRICE_LOOKBACK_DAYS = 180;
    /** Kasavana & Smith popularity rule: an item is popular from 70 % of an equal share. */
    public const POPULARITY_FACTOR = 0.7;

    /** The selling price in use (sales lines are rung up at price 2); price 1 when an item has none. */
    public const DEFAULT_PRICE_LEVEL = 2;

    private array $items = [];
    private array $recipes = [];
    private array $lastPrice = [];
    private array $memo = [];
    private array $recipeMemo = [];
    /** Modifier pages (id => {id, name, forced, active}) and their option item ids in screen order. */
    private array $pages = [];
    private array $pageItems = [];
    private string $basis = 'average';

    /** Normalised filters from the query string (unknown values fall back to defaults). */
    public static function filters(Request $request): array
    {
        $pick = fn (string $key, array $allowed, string $default) =>
            array_key_exists($v = (string) $request->query($key, ''), $allowed) ? $v : $default;
        $num = fn (string $key) => is_numeric($request->query($key)) ? (float) $request->query($key) : null;
        $date = function (string $key) use ($request) {
            $v = (string) $request->query($key, '');
            try {
                return $v !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::parse($v)->toDateString() : null;
            } catch (\Throwable) {
                return null;
            }
        };

        $view = $pick('view', self::VIEWS, 'menu');
        $level = (int) $request->query('price_level', self::DEFAULT_PRICE_LEVEL);

        return [
            'view'        => $view,
            'q'           => trim((string) $request->query('q', '')),
            'dept'        => ctype_digit((string) $request->query('dept', '')) ? (string) $request->query('dept') : '',
            'category'    => ctype_digit((string) $request->query('category', '')) ? (string) $request->query('category') : '',
            'active'      => in_array($request->query('active'), ['yes', 'no'], true) ? $request->query('active') : '',
            'type'        => $pick('type', self::TYPES, 'sales'),
            'price_level' => $level >= 1 && $level <= 6 ? $level : self::DEFAULT_PRICE_LEVEL,
            'basis'       => $pick('basis', self::BASES, 'average'),
            'start'       => $date('start'),
            'end'         => $date('end'),
            'scope'       => in_array($request->query('scope'), ['category', 'all'], true) ? $request->query('scope') : 'category',
            'class'       => $pick('class', self::CLASSES, ''),
            'flag'        => $pick('flag', self::FLAGS, ''),
            'target'      => ($t = $num('target')) !== null && $t > 0 && $t < 100 ? $t : 35.0,
            'cost_min'    => $num('cost_min'),
            'cost_max'    => $num('cost_max'),
            'supplier'    => ctype_digit((string) $request->query('supplier', '')) ? (string) $request->query('supplier') : '',
            'sort'        => $pick('sort', self::SORTS[$view], 'name'),
        ];
    }

    /**
     * @return array{rows: Collection, summary: array, period: ?array, window: ?array, notes: array}
     */
    public function run(array $f): array
    {
        $this->basis = $f['basis'];
        $this->memo = [];
        $this->recipeMemo = [];
        $this->loadMaster();

        $period = $this->period($f['start'], $f['end']);
        $window = null;

        if ($f['view'] === 'purchasing') {
            $window = $period ?? [now()->subDays(self::DEFAULT_WINDOW_DAYS - 1)->startOfDay(), now()->endOfDay()];
            $history = $this->purchaseHistory($window[0], $window[1]);
            $this->lastPrice = $this->lastPricesFrom($history);
            $rows = $this->purchasingRows($f, $history);
        } else {
            if ($this->basis === 'last') {
                $lookback = $this->purchaseHistory(now()->subDays(self::LAST_PRICE_LOOKBACK_DAYS - 1)->startOfDay(), now()->endOfDay());
                $this->lastPrice = $this->lastPricesFrom($lookback);
            }
            $this->loadPages();
            $rows = $this->menuRows($f, $period);
        }

        return [
            'rows'    => $rows,
            'summary' => $f['view'] === 'purchasing' ? $this->purchasingSummary($rows) : $this->menuSummary($rows, $period !== null),
            'period'  => $period,
            'window'  => $window,
            'notes'   => $this->notes($f, $period, $window),
        ];
    }

    /**
     * One menu item with its full detail (recipe lines with sub-recipes, modifier pages and,
     * with a period, the modifiers chosen with it), whatever the list filters are; null if unknown.
     * Sales queries are limited to this item.
     */
    public function menuItem(array $f, int $id): ?array
    {
        $this->basis = $f['basis'];
        $this->memo = [];
        $this->recipeMemo = [];
        $this->loadMaster();
        if (!isset($this->items[$id])) {
            return null;
        }
        if ($this->basis === 'last') {
            $lookback = $this->purchaseHistory(now()->subDays(self::LAST_PRICE_LOOKBACK_DAYS - 1)->startOfDay(), now()->endOfDay());
            $this->lastPrice = $this->lastPricesFrom($lookback);
        }
        $this->loadPages();

        return $this->menuRows($f, $this->period($f['start'], $f['end']), $id)->first();
    }

    /** [from, to] when both dates are given (to ≥ from, at most MAX_DAYS), else null. */
    public function period(?string $start, ?string $end): ?array
    {
        if (!$start || !$end) {
            return null;
        }
        $from = Carbon::parse($start)->startOfDay();
        $to   = Carbon::parse($end)->endOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            $from = $to->copy()->subDays(self::MAX_DAYS - 1)->startOfDay();
        }

        return [$from, $to];
    }

    /* ─────────────────────────────── data loading ─────────────────────────────── */

    private function db()
    {
        return DB::connection('reports_mysql');
    }

    /** Item master (never the image blob), categories, departments and every recipe line. */
    private function loadMaster(): void
    {
        $this->items = $this->db()->table('tbl_items as i')
            ->leftJoin('tbl_categories as c', 'i.category_id', '=', 'c.id')
            ->leftJoin('tbl_departments as d', 'c.department_id', '=', 'd.id')
            ->selectRaw("
                i.id, i.code, i.name, i.category_id, c.name AS category, c.department_id, d.name AS department,
                CASE WHEN i.active = 1 THEN 1 ELSE 0 END AS active,
                CASE WHEN i.sales = 1 THEN 1 ELSE 0 END AS sales,
                CASE WHEN i.purchased = 1 THEN 1 ELSE 0 END AS purchased,
                CASE WHEN i.stocked = 1 THEN 1 ELSE 0 END AS stocked,
                CASE WHEN i.inclusive = 1 THEN 1 ELSE 0 END AS inclusive,
                i.production, i.uom, i.recipeUom, i.inventoryToRecipeConversion AS invToRecipe,
                i.purchasePrice, i.purchaseUom, i.purchaseToInventoryConversion AS purchaseToInv,
                i.averageCost, i.price1, i.price2, i.price3, i.price4, i.price5, i.price6,
                i.warningLevel, i.parLevel,
                i.page_id, i.position, i.modifier1_id, i.modifier2_id, i.modifier3_id, i.modifier4_id
            ")
            ->get()
            ->keyBy('id')
            ->all();

        $this->recipes = [];
        foreach ($this->db()->table('tbl_recipes')->select(['recipe_item_id', 'item_id', 'quantity', 'idx'])
                     ->orderBy('recipe_item_id')->orderBy('idx')->orderBy('id')->get() as $line) {
            $this->recipes[$line->recipe_item_id][] = $line;
        }
    }

    /** Modifier pages and which items sit on each (an item's modifierN_id points at a page). */
    private function loadPages(): void
    {
        $this->pages = $this->db()->table('tbl_pages')
            ->selectRaw('id, name, CASE WHEN forcedModifier = 1 THEN 1 ELSE 0 END AS forced, CASE WHEN active = 1 THEN 1 ELSE 0 END AS active')
            ->get()
            ->keyBy('id')
            ->all();

        $this->pageItems = [];
        $onPages = array_filter($this->items, fn ($i) => $i->page_id !== null && isset($this->pages[$i->page_id]));
        uasort($onPages, fn ($a, $b) => [(int) $a->position, mb_strtolower((string) $a->name)] <=> [(int) $b->position, mb_strtolower((string) $b->name)]);
        foreach ($onPages as $id => $i) {
            $this->pageItems[$i->page_id][] = (int) $id;
        }
    }

    /** Purchase invoice lines in [from, to], newest first, with the supplier name. */
    private function purchaseHistory(Carbon $from, Carbon $to): Collection
    {
        return $this->db()->table('tbl_purchase_invoice_lines as pil')
            ->join('tbl_purchase_invoices as pi', 'pil.purchase_invoice_id', '=', 'pi.id')
            ->leftJoin('tbl_partners as p', 'pi.partner_id', '=', 'p.id')
            ->whereBetween('pi.date', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->whereNotNull('pil.item_id')
            ->select([
                'pil.item_id', 'pi.date', 'pi.partner_id', 'p.name as supplier', 'pil.quantity', 'pil.unitPrice',
                'pil.purchaseConversion', 'pil.purchaseUom',
            ])
            ->orderByDesc('pi.date')->orderByDesc('pil.id')
            ->get();
    }

    /** item_id => price of one inventory unit at its most recent purchase. */
    private function lastPricesFrom(Collection $history): array
    {
        $out = [];
        foreach ($history as $h) {
            if (isset($out[$h->item_id])) {
                continue;
            }
            $unit = $this->inventoryUnitPrice($h);
            if ($unit !== null && $unit > 0) {
                $out[$h->item_id] = $unit;
            }
        }

        return $out;
    }

    private function inventoryUnitPrice(object $line): ?float
    {
        $conv = (float) $line->purchaseConversion;
        if ($conv <= 0) {
            $conv = (float) ($this->items[$line->item_id]->purchaseToInv ?? 0);
        }

        return $conv > 0 ? (float) $line->unitPrice / $conv : null;
    }

    /* ─────────────────────────────── costing ─────────────────────────────── */

    /** Price of one purchase unit converted to one inventory unit, or 0. */
    private function purchaseUnit(object $i): float
    {
        return (float) $i->purchaseToInv > 0 ? (float) $i->purchasePrice / (float) $i->purchaseToInv : 0.0;
    }

    /**
     * Cost of one inventory unit of an item under the current basis.
     *
     * @return array{0: float, 1: string, 2: array} cost, source (average|purchase|last|recipe|none), flags
     */
    public function unitCost(int $id, array $stack = []): array
    {
        if (isset($this->memo[$id])) {
            return $this->memo[$id];
        }
        $i = $this->items[$id] ?? null;
        if (!$i) {
            return [0.0, 'none', ['unknown_item']];
        }

        $avg = (float) $i->averageCost > 0 ? (float) $i->averageCost : 0.0;
        $pur = $this->purchaseUnit($i);
        $last = $this->lastPrice[$id] ?? 0.0;
        $recipe = function () use ($id, $stack) {
            if (empty($this->recipes[$id])) {
                return [0.0, []];
            }
            $r = $this->recipeCost($id, $stack);

            return [$r['portion'], $r['flags']];
        };

        $order = match ($this->basis) {
            'purchase' => ['purchase', 'recipe', 'average'],
            'last'     => ['last', 'average', 'purchase', 'recipe'],
            default    => ['average', 'purchase', 'recipe'],
        };

        $result = [0.0, 'none', []];
        foreach ($order as $source) {
            [$value, $flags] = match ($source) {
                'average'  => [$avg, []],
                'purchase' => [$pur, []],
                'last'     => [$last, []],
                'recipe'   => $recipe(),
            };
            if ($value > 0) {
                $result = [$value, $source, $flags];
                break;
            }
            if ($source === 'recipe' && $flags) {
                $result[2] = $flags;
            }
        }

        // A cycle result depends on where the walk entered it; never cache it.
        if (!in_array('cycle', $result[2], true)) {
            $this->memo[$id] = $result;
        }

        return $result;
    }

    /**
     * Recipe of an item: its lines with costs, the batch total and the cost of one portion
     * (batch / production).
     */
    public function recipeCost(int $id, array $stack = []): array
    {
        $item = $this->items[$id] ?? null;
        $lines = [];
        $flags = [];
        $total = 0.0;
        $missing = 0;

        if (in_array($id, $stack, true)) {
            return ['lines' => [], 'total' => 0.0, 'portion' => 0.0, 'missing' => 1, 'flags' => ['cycle']];
        }
        if (isset($this->recipeMemo[$id])) {
            return $this->recipeMemo[$id];
        }
        $stack[] = $id;

        foreach ($this->recipes[$id] ?? [] as $r) {
            $m = $this->items[$r->item_id] ?? null;
            $conv = $m ? (float) $m->invToRecipe : 0.0;
            $invQty = $conv > 0 ? (float) $r->quantity / $conv : null;
            [$unit, $source, $sub] = $m ? $this->unitCost((int) $r->item_id, $stack) : [0.0, 'none', ['unknown_item']];

            $lineFlags = $sub;
            if ($invQty === null) {
                $lineFlags[] = 'no_conversion';
            }
            if ($unit <= 0) {
                $lineFlags[] = 'no_cost';
            }
            $cost = $invQty !== null ? $invQty * $unit : 0.0;
            if ($invQty === null || $unit <= 0) {
                $missing++;
            }
            if (in_array('cycle', $sub, true)) {
                $flags[] = 'cycle';
            }

            // A sub-recipe line shows the sub-recipe's own ingredients, scaled to the quantity used
            // (inventory quantity ÷ the sub-recipe's yield).
            $children = [];
            $subRecipeUnit = null;
            if ($m && !empty($this->recipes[$r->item_id]) && $invQty !== null) {
                $sub = $this->recipeCost((int) $r->item_id, $stack);
                if (!in_array('cycle', $sub['flags'], true)) {
                    $yield = (float) $m->production > 0 ? (float) $m->production : 1.0;
                    $children = $this->scaleLines($sub['lines'], $invQty / $yield);
                    $subRecipeUnit = $sub['portion'];
                }
            }

            $total += $cost;
            $lines[] = [
                'item_id'   => (int) $r->item_id,
                'code'      => $m->code ?? '',
                'name'      => $m->name ?? ('#' . $r->item_id),
                'qty'       => (float) $r->quantity,
                'recipeUom' => $m->recipeUom ?? '',
                'invQty'    => $invQty,
                'uom'       => $m->uom ?? '',
                'unitCost'  => $unit,
                'cost'      => $cost,
                'source'    => $source,
                'flags'     => array_values(array_unique($lineFlags)),
                'subRecipe' => $m !== null && !empty($this->recipes[$r->item_id]),
                'subRecipeUnit' => $subRecipeUnit,
                'children'  => $children,
            ];
        }

        foreach ($lines as &$l) {
            $l['share'] = $total > 0 ? $l['cost'] / $total : null;
        }
        unset($l);

        $production = $item && (float) $item->production > 0 ? (float) $item->production : 1.0;

        $result = [
            'lines'   => $lines,
            'total'   => $total,
            'portion' => $total / $production,
            'missing' => $missing,
            'flags'   => array_values(array_unique($flags)),
        ];
        // A loop result depends on where the walk entered it; never cache it.
        if (!in_array('cycle', $result['flags'], true)) {
            $this->recipeMemo[$id] = $result;
        }

        return $result;
    }

    /**
     * Every sub-recipe used by these rows (in their recipes or their modifier options, at any
     * depth), once each with its own batch recipe. Call after run() with the same report.
     *
     * @return array<int, array{id:int, code:string, name:string, production:float, uom:string, total:float, portion:float, lines:array}>
     */
    public function subRecipesUsed(Collection $rows): array
    {
        $found = [];
        $walk = function (array $lines) use (&$walk, &$found) {
            foreach ($lines as $l) {
                if ($l['subRecipe'] && isset($this->items[$l['item_id']]) && !isset($found[$l['item_id']])) {
                    $found[$l['item_id']] = true;
                    $walk($this->recipeCost($l['item_id'])['lines']);
                }
            }
        };
        foreach ($rows as $r) {
            $walk($r['lines']);
            foreach ($r['modifiers'] as $g) {
                foreach ($g['options'] as $o) {
                    $walk($o['lines']);
                }
            }
        }

        $out = [];
        foreach (array_keys($found) as $id) {
            $i = $this->items[$id];
            $rc = $this->recipeCost($id);
            $out[$id] = [
                'id' => $id, 'code' => $i->code ?? '', 'name' => $i->name ?? '',
                'production' => (float) $i->production > 0 ? (float) $i->production : 1.0, 'uom' => $i->uom ?? '',
                'total' => $rc['total'], 'portion' => $rc['portion'], 'lines' => $rc['lines'],
            ];
        }
        uasort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return array_values($out);
    }

    /** Recipe lines (and their sub-recipe lines) multiplied by $factor; shares stay as they are. */
    private function scaleLines(array $lines, float $factor): array
    {
        return array_map(function ($l) use ($factor) {
            $l['qty'] *= $factor;
            $l['invQty'] = $l['invQty'] === null ? null : $l['invQty'] * $factor;
            $l['cost'] *= $factor;
            $l['children'] = $this->scaleLines($l['children'], $factor);

            return $l;
        }, $lines);
    }

    /** Price at the chosen level; price 1 when the item has none at that level. @return array{0: float, 1: bool} */
    private function priceOf(object $i, int $level): array
    {
        $price = (float) $i->{'price' . $level};
        if ($price <= 0 && $level !== 1 && (float) $i->price1 > 0) {
            return [(float) $i->price1, true];
        }

        return [$price, false];
    }

    /** Cost of one sold unit of an item: its recipe ÷ yield, or its own unit cost. */
    private function sellCost(int $id): array
    {
        if (!empty($this->recipes[$id])) {
            $rc = $this->recipeCost($id);

            return ['cost' => $rc['portion'], 'source' => 'recipe', 'lines' => $rc['lines'], 'missing' => $rc['missing'], 'flags' => $rc['flags']];
        }
        [$cost, $source, $flags] = $this->unitCost($id);

        return ['cost' => $cost, 'source' => $source, 'lines' => [], 'missing' => $cost > 0 ? 0 : 1, 'flags' => $flags];
    }

    /**
     * Modifier pages of an item with each option's price and cost; with a period, how often each
     * option was chosen with this item, and add-ons chosen that are not on its pages ("Other").
     *
     * @param  array<int, float>  $sold  option item id => quantity chosen with this item
     * @return array{groups: array, cost: float} cost = total cost of the options chosen
     */
    private function modifierGroups(object $i, int $level, ?array $sold): array
    {
        $groups = [];
        $listed = [];
        foreach ([1, 2, 3, 4] as $n) {
            $pageId = $i->{'modifier' . $n . '_id'};
            if (!$pageId || !isset($this->pages[$pageId]) || isset($groups[$pageId])) {
                continue;
            }
            $page = $this->pages[$pageId];
            $groups[$pageId] = ['pageId' => (int) $pageId]
                + $this->modifierGroup($page->name, (bool) $page->forced, (bool) $page->active, $this->pageItems[$pageId] ?? [], $level, $sold);
            array_push($listed, ...($this->pageItems[$pageId] ?? []));
        }

        $others = $sold === null ? [] : array_keys(array_diff_key(array_filter($sold, fn ($q) => $q > 0), array_flip($listed)));
        $others = array_values(array_filter($others, fn ($id) => isset($this->items[$id])));
        if ($others) {
            $groups['other'] = ['pageId' => null] + $this->modifierGroup('Other add-ons chosen', false, true, $others, $level, $sold);
        }

        $cost = 0.0;
        foreach ($groups as $g) {
            $cost += $g['soldCost'];
        }

        return ['groups' => array_values($groups), 'cost' => $cost];
    }

    private function modifierGroup(string $name, bool $forced, bool $active, array $ids, int $level, ?array $sold): array
    {
        $options = [];
        foreach ($ids as $id) {
            $m = $this->items[$id];
            $c = $this->sellCost($id);
            [$price, $fallback] = $this->priceOf($m, $level);
            $nested = [];
            foreach ([1, 2, 3, 4] as $n) {
                $p = $m->{'modifier' . $n . '_id'};
                if ($p && isset($this->pages[$p])) {
                    $nested[] = $this->pages[$p]->name;
                }
            }
            $options[] = [
                'id'       => $id,
                'code'     => $m->code ?? '',
                'name'     => $m->name ?? '',
                'active'   => (int) $m->active === 1,
                'price'    => $price,
                'priceFallback' => $fallback,
                'cost'     => $c['cost'],
                'source'   => $c['source'],
                'costPct'  => $price > 0 ? $c['cost'] / $price * 100 : null,
                'lines'    => $c['lines'],
                'missing'  => $c['missing'] > 0,
                'nested'   => array_values(array_unique($nested)),
                'sold'     => $sold === null ? null : (float) ($sold[$id] ?? 0),
            ];
        }

        $activeCosts = array_column(array_filter($options, fn ($o) => $o['active']), 'cost');

        return [
            'name'     => $name,
            'forced'   => $forced,
            'active'   => $active,
            'options'  => $options,
            'minCost'  => $activeCosts ? min($activeCosts) : null,
            'maxCost'  => $activeCosts ? max($activeCosts) : null,
            'sold'     => $sold === null ? null : array_sum(array_column($options, 'sold')),
            'soldCost' => array_sum(array_map(fn ($o) => ($o['sold'] ?? 0) * $o['cost'], $options)),
        ];
    }

    /* ─────────────────────────────── menu view ─────────────────────────────── */

    private function structural(object $i, array $f): bool
    {
        if ($f['active'] !== '' && (int) $i->active !== ($f['active'] === 'yes' ? 1 : 0)) {
            return false;
        }
        if ($f['category'] !== '' && (string) $i->category_id !== $f['category']) {
            return false;
        }
        if ($f['dept'] !== '' && (string) $i->department_id !== $f['dept']) {
            return false;
        }

        return true;
    }

    private function matchesSearch(array $row, string $q): bool
    {
        if ($q === '') {
            return true;
        }
        $hay = mb_strtolower($row['code'] . ' ' . $row['name'] . ' ' . $row['category'] . ' ' . $row['department']);

        return str_contains($hay, mb_strtolower($q));
    }

    private function menuRows(array $f, ?array $period, ?int $onlyId = null): Collection
    {
        $sales = $period ? $this->salesByItem($period[0], $period[1], $onlyId) : [];
        $modSales = $period ? $this->modifierSales($period[0], $period[1], $onlyId) : [];
        $rows = [];

        foreach ($this->items as $id => $i) {
            $hasRecipe = !empty($this->recipes[$id]);
            $inType = match ($f['type']) {
                'recipe' => $hasRecipe,
                'all'    => true,
                default  => (int) $i->sales === 1,
            };
            if ($onlyId !== null ? (int) $id !== $onlyId : (!$inType || !$this->structural($i, $f))) {
                continue;
            }

            if ($hasRecipe) {
                $rc = $this->recipeCost((int) $id);
                $cost = $rc['portion'];
                $source = 'recipe';
            } else {
                [$cost, $source, $sub] = $this->unitCost((int) $id);
                $rc = ['lines' => [], 'total' => $cost, 'portion' => $cost, 'missing' => $cost > 0 ? 0 : 1, 'flags' => $sub];
            }

            [$price, $priceFallback] = $this->priceOf($i, $f['price_level']);
            $s = $sales[$id] ?? null;
            $qty = $s ? (float) $s->quantity : 0.0;
            $net = $s ? (float) $s->subtotal - (float) $s->discount : 0.0;
            $avgPrice = $qty > 0 ? $net / $qty : null;
            $cmUnit = ($avgPrice ?? $price) - $cost;
            $mods = $this->modifierGroups($i, $f['price_level'], $period ? ($modSales[$id] ?? []) : null);
            $modCost = $qty > 0 ? $mods['cost'] / $qty : null;

            $flags = [];
            if (!$hasRecipe) {
                $flags[] = 'no_recipe';
            }
            if ($priceFallback) {
                $flags[] = 'price_fallback';
            }
            if ($rc['missing'] > 0) {
                $flags[] = 'missing_cost';
            }
            if (in_array('cycle', $rc['flags'], true)) {
                $flags[] = 'cycle';
            }
            $costPct = $price > 0 ? $cost / $price * 100 : null;
            if ($costPct !== null && $costPct > $f['target']) {
                $flags[] = 'over_target';
            }
            if ($price > 0 && $cost > $price) {
                $flags[] = 'over_price';
            }

            $rows[] = [
                'id'          => (int) $id,
                'department'  => $i->department ?? '',
                'category'    => $i->category ?? '',
                'category_id' => $i->category_id,
                'code'        => $i->code ?? '',
                'name'        => $i->name ?? '',
                'active'      => (int) $i->active === 1,
                'sales'       => (int) $i->sales === 1,
                'inclusive'   => (int) $i->inclusive === 1,
                'production'  => (float) $i->production > 0 ? (float) $i->production : 1.0,
                'uom'         => $i->uom ?? '',
                'price'       => $price,
                'batchCost'   => $rc['total'],
                'cost'        => $cost,
                'costSource'  => $source,
                'costPct'     => $costPct,
                'margin'      => $price - $cost,
                'lines'       => $rc['lines'],
                'missing'     => $rc['missing'],
                'flags'       => $flags,
                'qty'         => $qty,
                'net'         => $net,
                'avgPrice'    => $avgPrice,
                'quinosCost'  => $s && $qty > 0 ? (float) $s->cost / $qty : null,
                'cmUnit'      => $cmUnit,
                'cmTotal'     => $qty * $cmUnit,
                'mix'         => null,
                'class'       => null,
                'modifiers'   => $mods['groups'],
                'modCost'     => $modCost,
                'costPctWithMods' => $modCost !== null && $price > 0 ? ($cost + $modCost) / $price * 100 : null,
            ];
        }

        if ($onlyId !== null) {
            return collect($rows);
        }
        if ($period) {
            $rows = $this->classify($rows, $f['scope']);
        }

        $rows = collect($rows)->filter(function ($r) use ($f) {
            return $this->matchesSearch($r, $f['q'])
                && ($f['class'] === '' || $r['class'] === $f['class'])
                && ($f['flag'] === '' || in_array($f['flag'], $r['flags'], true))
                && ($f['cost_min'] === null || ($r['costPct'] !== null && $r['costPct'] >= $f['cost_min']))
                && ($f['cost_max'] === null || ($r['costPct'] !== null && $r['costPct'] <= $f['cost_max']));
        });

        return $this->sortMenu($rows, $f['sort'])->values();
    }

    /**
     * Menu engineering (Kasavana & Smith) within each category, or across all rows.
     * Popular: mix ≥ 70 % of an equal share (0.7 / N). High contribution: CM per unit ≥ the
     * group's sales-weighted average CM. A group with no sales gets no class. Inactive items that
     * did not sell are not on the menu: they get no class and do not count towards N.
     */
    public function classify(array $rows, string $scope): array
    {
        $groups = [];
        foreach ($rows as $k => $r) {
            if (!$r['active'] && $r['qty'] <= 0) {
                continue;
            }
            $groups[$scope === 'all' ? 'all' : (string) $r['category_id']][] = $k;
        }

        foreach ($groups as $keys) {
            $n = count($keys);
            $totalQty = array_sum(array_map(fn ($k) => $rows[$k]['qty'], $keys));
            if ($totalQty <= 0) {
                continue;
            }
            $avgCm = array_sum(array_map(fn ($k) => $rows[$k]['cmTotal'], $keys)) / $totalQty;
            $popular = self::POPULARITY_FACTOR / $n;

            foreach ($keys as $k) {
                $mix = $rows[$k]['qty'] / $totalQty;
                $highPop = $mix >= $popular;
                $highCm = $rows[$k]['cmUnit'] >= $avgCm;
                $rows[$k]['mix'] = $mix;
                $rows[$k]['class'] = match (true) {
                    $highPop && $highCm  => 'star',
                    $highPop && !$highCm => 'plowhorse',
                    !$highPop && $highCm => 'puzzle',
                    default              => 'dog',
                };
            }
        }

        return $rows;
    }

    /** Same source and rules as the Item Sales report (voided checks and void quantities excluded). */
    private function salesByItem(Carbon $from, Carbon $to, ?int $onlyId = null): array
    {
        return $this->db()->table('tbl_sales as s')
            ->join('tbl_invoices as inv', 's.invoice_id', '=', 'inv.id')
            ->join('tbl_sales_lines as sl', 's.id', '=', 'sl.sales_id')
            ->whereBetween('s.dateIndex', [(int) $from->format('Ym'), (int) $to->format('Ym')])
            ->whereBetween('s.date', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->where('s.voidCheck', 0)
            ->where('sl.quantity', '>', 0)
            ->when($onlyId !== null, fn ($q) => $q->where('sl.item_id', $onlyId))
            ->groupBy('sl.item_id')
            ->selectRaw('
                sl.item_id,
                SUM(sl.quantity - sl.voidQuantity) AS quantity,
                SUM((sl.quantity - sl.voidQuantity) * sl.unitPrice) AS subtotal,
                SUM((sl.quantity - sl.voidQuantity) * sl.unitCost) AS cost,
                SUM(sl.discountAmount) AS discount
            ')
            ->get()
            ->keyBy('item_id')
            ->all();
    }

    /**
     * Modifiers chosen with each item: Quinos records a modifier as a sales line whose parent_id
     * is the item's line. @return array<int, array<int, float>> parent item id => [option id => qty]
     */
    private function modifierSales(Carbon $from, Carbon $to, ?int $onlyId = null): array
    {
        $rows = $this->db()->table('tbl_sales as s')
            ->join('tbl_sales_lines as c', 'c.sales_id', '=', 's.id')
            ->join('tbl_sales_lines as p', 'p.id', '=', 'c.parent_id')
            ->whereBetween('s.dateIndex', [(int) $from->format('Ym'), (int) $to->format('Ym')])
            ->whereBetween('s.date', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->where('s.voidCheck', 0)
            ->where('c.quantity', '>', 0)
            ->when($onlyId !== null, fn ($q) => $q->where('p.item_id', $onlyId))
            ->groupBy('p.item_id', 'c.item_id')
            ->selectRaw('p.item_id AS parent_id, c.item_id AS item_id, SUM(c.quantity - c.voidQuantity) AS quantity')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            if ($r->parent_id !== null && $r->item_id !== null) {
                $out[(int) $r->parent_id][(int) $r->item_id] = (float) $r->quantity;
            }
        }

        return $out;
    }

    private function sortMenu(Collection $rows, string $sort): Collection
    {
        $nullsLast = fn ($v) => $v ?? -INF;

        return match ($sort) {
            'cost_pct' => $rows->sortByDesc(fn ($r) => $nullsLast($r['costPct'])),
            'margin'   => $rows->sortByDesc('margin'),
            'qty'      => $rows->sortByDesc('qty'),
            'cm_total' => $rows->sortByDesc('cmTotal'),
            'cost'     => $rows->sortByDesc('cost'),
            default    => $rows->sortBy(fn ($r) => mb_strtolower($r['department'] . "\x1F" . $r['category'] . "\x1F" . $r['name'])),
        };
    }

    private function menuSummary(Collection $rows, bool $withSales): array
    {
        $priced = $rows->filter(fn ($r) => $r['price'] > 0);
        $qty = $rows->sum('qty');
        $net = $rows->sum('net');
        $costSold = $rows->sum(fn ($r) => $r['qty'] * $r['cost']);

        return [
            'items'          => $rows->count(),
            'avgCostPct'     => $priced->count() ? $priced->avg('costPct') : null,
            'avgMargin'      => $priced->count() ? $priced->avg('margin') : null,
            'missingCost'    => $rows->filter(fn ($r) => in_array('missing_cost', $r['flags'], true))->count(),
            'noRecipe'       => $rows->filter(fn ($r) => in_array('no_recipe', $r['flags'], true))->count(),
            'overTarget'     => $rows->filter(fn ($r) => in_array('over_target', $r['flags'], true))->count(),
            'overPrice'      => $rows->filter(fn ($r) => in_array('over_price', $r['flags'], true))->count(),
            'withSales'      => $withSales,
            'qty'            => $qty,
            'net'            => $net,
            'cmTotal'        => $rows->sum('cmTotal'),
            'weightedCostPct' => $withSales && $net > 0 ? $costSold / $net * 100 : null,
            'classes'        => collect(self::CLASSES)->map(fn ($l, $k) => $rows->where('class', $k)->count())->all(),
        ];
    }

    /* ─────────────────────────────── purchasing view ─────────────────────────────── */

    private function purchasingRows(array $f, Collection $history): Collection
    {
        $usedIn = [];
        foreach ($this->recipes as $recipeId => $lines) {
            foreach ($lines as $l) {
                $usedIn[$l->item_id][$recipeId] = true;
            }
        }
        $byItem = $history->groupBy('item_id');
        $rows = [];

        foreach ($this->items as $id => $i) {
            if ((int) $i->purchased !== 1 || !$this->structural($i, $f)) {
                continue;
            }
            $h = $byItem->get($id, collect());
            if ($f['supplier'] !== '' && !$h->contains(fn ($x) => (string) $x->partner_id === $f['supplier'])) {
                continue;
            }

            $unitPrices = $h->map(fn ($x) => $this->inventoryUnitPrice($x))->filter(fn ($v) => $v !== null && $v > 0)->values();
            $invQty = $h->sum(fn ($x) => (float) $x->quantity * ((float) $x->purchaseConversion > 0 ? (float) $x->purchaseConversion : (float) $i->purchaseToInv));
            $spend = $h->sum(fn ($x) => (float) $x->quantity * (float) $x->unitPrice);
            $last = $h->first();
            $first = $h->last();
            $lastUnit = $last ? $this->inventoryUnitPrice($last) : null;
            $firstUnit = $first ? $this->inventoryUnitPrice($first) : null;
            [$unit, $source] = $this->unitCost((int) $id);
            $pur = $this->purchaseUnit($i);
            $avg = (float) $i->averageCost;
            $conv = (float) $i->invToRecipe;

            $rows[] = [
                'id'            => (int) $id,
                'department'    => $i->department ?? '',
                'category'      => $i->category ?? '',
                'code'          => $i->code ?? '',
                'name'          => $i->name ?? '',
                'active'        => (int) $i->active === 1,
                'stocked'       => (int) $i->stocked === 1,
                'sales'         => (int) $i->sales === 1,
                'purchaseUom'   => $i->purchaseUom ?? '',
                'purchasePrice' => (float) $i->purchasePrice,
                'purchaseToInv' => (float) $i->purchaseToInv,
                'uom'           => $i->uom ?? '',
                'purchaseUnit'  => $pur,
                'averageCost'   => $avg,
                'avgVsPurchase' => $pur > 0 && $avg > 0 ? ($avg - $pur) / $pur * 100 : null,
                'recipeUom'     => $i->recipeUom ?? '',
                'invToRecipe'   => $conv,
                'unitCost'      => $unit,
                'costSource'    => $source,
                'recipeUnitCost' => $conv > 0 ? $unit / $conv : null,
                'purchases'     => $h->count(),
                'invQty'        => $invQty,
                'spend'         => $spend,
                'minPrice'      => $unitPrices->min(),
                'maxPrice'      => $unitPrices->max(),
                'avgPrice'      => $invQty > 0 ? $spend / $invQty : null,
                'lastDate'      => $last ? Carbon::parse($last->date)->toDateString() : null,
                'lastPrice'     => $last ? (float) $last->unitPrice : null,
                'lastUom'       => $last->purchaseUom ?? null,
                'lastUnit'      => $lastUnit,
                'lastSupplier'  => $last->supplier ?? null,
                'suppliers'     => $h->pluck('partner_id')->filter()->unique()->count(),
                'change'        => $lastUnit && $firstUnit && $h->count() > 1 ? ($lastUnit - $firstUnit) / $firstUnit * 100 : null,
                'usedIn'        => isset($usedIn[$id]) ? count($usedIn[$id]) : 0,
                'warningLevel'  => (float) $i->warningLevel,
                'parLevel'      => (float) $i->parLevel,
            ];
        }

        $rows = collect($rows)->filter(fn ($r) => $this->matchesSearch($r, $f['q']));
        $nullsLast = fn ($v) => $v ?? -INF;

        return (match ($f['sort']) {
            'spend'     => $rows->sortByDesc('spend'),
            'change'    => $rows->sortByDesc(fn ($r) => $nullsLast($r['change'])),
            'last_date' => $rows->sortByDesc(fn ($r) => $r['lastDate'] ?? ''),
            'used'      => $rows->sortByDesc('usedIn'),
            default     => $rows->sortBy(fn ($r) => mb_strtolower($r['department'] . "\x1F" . $r['category'] . "\x1F" . $r['name'])),
        })->values();
    }

    private function purchasingSummary(Collection $rows): array
    {
        return [
            'items'      => $rows->count(),
            'purchased'  => $rows->where('purchases', '>', 0)->count(),
            'spend'      => $rows->sum('spend'),
            'increases'  => $rows->filter(fn ($r) => $r['change'] !== null && $r['change'] > 5)->count(),
            'noPrice'    => $rows->filter(fn ($r) => $r['purchaseUnit'] <= 0 && $r['averageCost'] <= 0)->count(),
            'unused'     => $rows->where('usedIn', 0)->where('sales', false)->count(),
        ];
    }

    /* ─────────────────────────────── helpers ─────────────────────────────── */

    /** Suppliers for the purchasing filter. */
    public function suppliers(): Collection
    {
        return $this->db()->table('tbl_partners')
            ->whereRaw('supplier = 1')
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public function categories(): Collection
    {
        return $this->db()->table('tbl_categories as c')
            ->leftJoin('tbl_departments as d', 'c.department_id', '=', 'd.id')
            ->orderBy('d.name')->orderBy('c.name')
            ->get(['c.id', 'c.name', 'c.department_id', 'd.name as department']);
    }

    public function departments(): Collection
    {
        return $this->db()->table('tbl_departments')->orderBy('name')->get(['id', 'name']);
    }

    /** Human-readable description of what the figures are based on (UI and Excel "Notes"). */
    private function notes(array $f, ?array $period, ?array $window): array
    {
        $notes = [
            'Generated'  => now()->format('Y-m-d H:i'),
            'View'       => self::VIEWS[$f['view']],
            'Cost basis' => self::BASES[$f['basis']] . match ($f['basis']) {
                'purchase' => ' (item purchase price; then the item\'s own recipe; then average cost)',
                'last'     => ' (last purchase in ' . ($f['view'] === 'purchasing' ? 'the purchase window' : 'the last ' . self::LAST_PRICE_LOOKBACK_DAYS . ' days')
                    . '; then average cost; then purchase price; then own recipe)',
                default    => ' (Quinos average cost; then purchase price; then the item\'s own recipe)',
            },
        ];
        if ($f['view'] === 'menu') {
            $notes['Items'] = self::TYPES[$f['type']];
            $notes['Price'] = 'Price level ' . $f['price_level'] . ' as stored in Quinos'
                . ($f['price_level'] !== 1 ? '; items without it use price 1 (flagged)' : '');
            $notes['Cost per portion'] = 'Recipe total ÷ production (yield). Items without a recipe use their own unit cost.';
            $notes['Sub-recipes'] = 'Costed per the cost basis; their own ingredients are listed scaled to the quantity used.';
            $notes['Modifiers'] = 'Options on the item\'s modifier pages. Cost %, margin and class are without modifiers; '
                . ($period ? '"Modifier cost / portion" is the cost of the options chosen with the item in the period ÷ quantity sold.' : 'choose a sales period to see how often each was chosen.');
            $notes['Cost % target'] = rtrim(rtrim(number_format($f['target'], 1), '0'), '.') . ' %';
            $notes['Sales period'] = $period ? $period[0]->toDateString() . ' to ' . $period[1]->toDateString() : 'none (no sales figures)';
            if ($period) {
                $notes['Menu engineering'] = 'Within ' . ($f['scope'] === 'all' ? 'all listed items' : 'each category')
                    . '. Popular: mix ≥ 70 % of an equal share. High contribution: contribution per unit ≥ the sales-weighted average. '
                    . 'Contribution uses the average net sold price (after discount) minus the current cost.';
            }
        } else {
            $notes['Purchase window'] = $window[0]->toDateString() . ' to ' . $window[1]->toDateString();
            $notes['Prices'] = 'Per inventory unit = invoice unit price ÷ the line\'s purchase conversion.';
        }
        $filters = array_filter([
            'Search'   => $f['q'],
            'Active'   => $f['active'],
            'Class'    => $f['class'] ? self::CLASSES[$f['class']] : '',
            'Flag'     => $f['flag'] ? self::FLAGS[$f['flag']] : '',
            'Cost % ≥' => $f['cost_min'],
            'Cost % ≤' => $f['cost_max'],
        ], fn ($v) => $v !== '' && $v !== null);
        foreach ($filters as $k => $v) {
            $notes['Filter: ' . $k] = (string) $v;
        }

        return $notes;
    }
}
