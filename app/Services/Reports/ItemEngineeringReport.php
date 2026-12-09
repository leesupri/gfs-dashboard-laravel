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
 *
 * VERIFIED cost = a recipe whose every line, at every sub-recipe level, has a cost (see ISSUES for
 * what makes it incomplete). Cost %, margin, contribution, the menu engineering class and the
 * summary averages use verified costs only. An incomplete recipe keeps its partial cost (shown as
 * partial: a lower bound) and an item without a recipe its own cost (shown as a reference); neither
 * is used as a financial result.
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

    /**
     * Why a recipe cost cannot be verified: label and the department suggested to correct it
     * (a suggestion for the alert reader; nothing is routed automatically).
     */
    public const ISSUES = [
        'no_cost'            => ['Ingredient has no cost', 'Purchasing / Inventory (Store)'],
        'missing_sub_recipe' => ['Sub-recipe has no recipe lines and no cost', 'Kitchen (recipe owner)'],
        'unknown_item'       => ['Ingredient or sub-recipe not found in the Quinos item master', 'Kitchen (recipe owner) with IT / Support'],
        'no_conversion'      => ['No inventory → recipe unit conversion', 'Inventory (Store)'],
        'invalid_qty'        => ['Ingredient quantity is zero or negative', 'Kitchen (recipe owner)'],
        'invalid_yield'      => ['Recipe yield (production) is zero or negative', 'Kitchen (recipe owner)'],
        'cycle'              => ['Recipe loop: a recipe uses itself through its sub-recipes', 'Kitchen (recipe owner) with IT / Support'],
        'depth_limit'        => ['Sub-recipes nested deeper than the calculation limit', 'IT / Support'],
        'complexity_limit'   => ['Calculation size limit reached', 'IT / Support'],
    ];

    /** Issues kept per recipe (all are counted; the first ones are listed as evidence). */
    public const MAX_ISSUES = 20;

    private array $items = [];
    private array $recipes = [];
    private array $lastPrice = [];
    private array $memo = [];
    private array $recipeMemo = [];
    /** Recipe graph of the current run: item id => component id, and recipe height. */
    private ?array $scc = null;
    private array $height = [];
    private int $linesEvaluated = 0;
    private int $maxDepth = 12;
    private int $maxLines = 250000;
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
        $this->resetCosting();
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
        $this->resetCosting();
        $this->loadMaster();
        if (!isset($this->items[$id])) {
            return null;
        }
        if ($this->basis === 'last') {
            $lookback = $this->purchaseHistory(now()->subDays(self::LAST_PRICE_LOOKBACK_DAYS - 1)->startOfDay(), now()->endOfDay());
            $this->lastPrice = $this->lastPricesFrom($lookback);
        }
        $this->loadPages();

        $row = $this->menuRows($f, $this->period($f['start'], $f['end']), $id)->first();
        if ($row !== null) {
            // Only this item's detail shows sub-recipe ingredients, so only it builds them.
            $row['lines'] = $this->expandLines($row['lines'], [$id]);
            foreach ($row['modifiers'] as &$g) {
                foreach ($g['options'] as &$o) {
                    $o['lines'] = $this->expandLines($o['lines'], [$o['id']]);
                }
                unset($o);
            }
            unset($g);
        }

        return $row;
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

    /** Forget every cost of the previous calculation (memoisation is per run, never shared). */
    private function resetCosting(): void
    {
        $this->memo = [];
        $this->recipeMemo = [];
        $this->scc = null;
        $this->height = [];
        $this->linesEvaluated = 0;
        $this->maxDepth = max(1, (int) config('menu_cost.recipe_max_depth', 12));
        $this->maxLines = max(1, (int) config('menu_cost.recipe_max_lines', 250000));
    }

    /**
     * Whether an item's cost comes from its own recipe under the current basis: it has a recipe
     * and every source tried before the recipe is empty (see the class comment). Static data only,
     * so the recipe graph below is the same wherever a calculation enters it.
     */
    private function usesOwnRecipe(int $id): bool
    {
        $i = $this->items[$id] ?? null;
        if (!$i || empty($this->recipes[$id])) {
            return false;
        }
        $avg = (float) $i->averageCost;
        $pur = $this->purchaseUnit($i);

        return match ($this->basis) {
            'purchase' => $pur <= 0,
            'last'     => ($this->lastPrice[$id] ?? 0.0) <= 0 && $avg <= 0 && $pur <= 0,
            default    => $avg <= 0 && $pur <= 0,
        };
    }

    /**
     * Recipe graph of this run (edges only to ingredients costed by their own recipe): strongly
     * connected components (iterative Tarjan, so no PHP recursion) and each recipe's height
     * (1 = no costed sub-recipe). A line to an ingredient in the recipe's own component is a loop;
     * a line to a sub-recipe at or above the depth limit is not expanded. Both make the result
     * independent of where the calculation entered the graph, so every recipe is costed once.
     */
    private function buildGraph(): void
    {
        $adj = [];
        foreach ($this->recipes as $rid => $lines) {
            $out = [];
            foreach ($lines as $l) {
                if ($this->usesOwnRecipe((int) $l->item_id)) {
                    $out[(int) $l->item_id] = true;
                }
            }
            $adj[(int) $rid] = array_keys($out);
        }

        $this->scc = [];
        $this->height = [];
        $index = [];
        $low = [];
        $onStack = [];
        $stack = [];
        $next = 0;
        $comp = 0;
        foreach (array_keys($adj) as $root) {
            if (isset($index[$root])) {
                continue;
            }
            $index[$root] = $low[$root] = $next++;
            $stack[] = $root;
            $onStack[$root] = true;
            $work = [[$root, 0]];
            while ($work) {
                $top = count($work) - 1;
                [$v, $pos] = $work[$top];
                $succ = $adj[$v] ?? [];
                if ($pos < count($succ)) {
                    $work[$top][1]++;
                    $w = $succ[$pos];
                    if (!isset($index[$w])) {
                        $index[$w] = $low[$w] = $next++;
                        $stack[] = $w;
                        $onStack[$w] = true;
                        $work[] = [$w, 0];
                    } elseif (isset($onStack[$w])) {
                        $low[$v] = min($low[$v], $index[$w]);
                    }
                    continue;
                }
                array_pop($work);
                if ($work) {
                    $p = $work[count($work) - 1][0];
                    $low[$p] = min($low[$p], $low[$v]);
                }
                if ($low[$v] === $index[$v]) {
                    $members = [];
                    do {
                        $w = array_pop($stack);
                        unset($onStack[$w]);
                        $members[] = $w;
                        $this->scc[$w] = $comp;
                    } while ($w !== $v);
                    // Components come out after everything they use, so those heights are known.
                    $h = 0;
                    foreach ($members as $m) {
                        foreach ($adj[$m] as $w) {
                            if ($this->scc[$w] !== $comp) {
                                $h = max($h, $this->height[$w]);
                            }
                        }
                    }
                    foreach ($members as $m) {
                        $this->height[$m] = $h + 1;
                    }
                    $comp++;
                }
            }
        }
    }

    /** One costing issue: what is wrong, on which item, and the sub-recipes leading to it. */
    private function issue(string $type, ?object $item, int $id): array
    {
        return [
            'type'      => $type,
            'item_id'   => $id,
            'item_code' => (string) ($item->code ?? ''),
            'item_name' => (string) ($item->name ?? ('#' . $id)),
            'path'      => [],
        ];
    }

    /** "Name (CODE)" of an item, for an issue's sub-recipe path. */
    private function label(object $item): string
    {
        return trim((string) $item->name . ((string) $item->code !== '' ? ' (' . $item->code . ')' : ''));
    }

    /** Add issues to a capped list; the total is counted separately. */
    private static function collect(array &$into, array $issues): void
    {
        foreach ($issues as $i) {
            if (count($into) >= self::MAX_ISSUES) {
                return;
            }
            $into[] = $i;
        }
    }

    /**
     * Cost of one inventory unit of an item under the current basis.
     *
     * @return array{0: float, 1: string, 2: array, 3: ?array} cost, source (average|purchase|last|recipe|none),
     *         flags, and for a recipe cost its completeness (complete, issues, issueCount, types)
     */
    public function unitCost(int $id, array $stack = []): array
    {
        if (isset($this->memo[$id])) {
            return $this->memo[$id];
        }
        $i = $this->items[$id] ?? null;
        if (!$i) {
            return [0.0, 'none', ['unknown_item'], null];
        }

        $avg = (float) $i->averageCost > 0 ? (float) $i->averageCost : 0.0;
        $pur = $this->purchaseUnit($i);
        $last = $this->lastPrice[$id] ?? 0.0;
        $info = null;
        $recipe = function () use ($id, &$info) {
            if (empty($this->recipes[$id])) {
                return [0.0, []];
            }
            $r = $this->recipeCost($id);
            $info = ['complete' => $r['complete'], 'issues' => $r['issues'], 'issueCount' => $r['issueCount'], 'types' => $r['types']];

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
        // Completeness travels with a recipe cost (also a zero one, so its causes are not lost).
        $result[3] = in_array($result[1], ['recipe', 'none'], true) ? $info : null;

        return $this->memo[$id] = $result;
    }

    /**
     * Recipe of an item: its lines with costs, the batch total and the cost of one portion
     * (batch / production), and whether that cost is COMPLETE. Incomplete = any line (at any depth)
     * without a verified cost: a missing ingredient or sub-recipe, no cost, no unit conversion,
     * a zero or negative quantity or yield, a loop, or a calculation limit. The partial total is
     * kept (a lower bound of the real cost) but must never be used as a verified cost.
     *
     * Costed once per run per recipe (memoised: same basis, price data and calculation time).
     * Lines carry no sub-recipe trees here; expandLines() adds them for the item detail only.
     */
    public function recipeCost(int $id, array $stack = []): array
    {
        if (isset($this->recipeMemo[$id])) {
            return $this->recipeMemo[$id];
        }
        if ($this->scc === null) {
            $this->buildGraph();
        }
        $item = $this->items[$id] ?? null;
        $count = count($this->recipes[$id] ?? []);

        if ($this->linesEvaluated + $count > $this->maxLines) {
            $limit = $this->issue('complexity_limit', $item, $id);

            return $this->recipeMemo[$id] = ['lines' => [], 'total' => 0.0, 'portion' => 0.0, 'missing' => 1, 'flags' => [],
                'complete' => false, 'issues' => [$limit], 'issueCount' => 1, 'types' => ['complexity_limit']];
        }
        $this->linesEvaluated += $count;

        $lines = [];
        $issues = [];
        $issueCount = 0;
        $types = [];
        $total = 0.0;
        $missing = 0;
        $own = $this->scc[$id] ?? null;

        foreach ($this->recipes[$id] ?? [] as $r) {
            $cid = (int) $r->item_id;
            $m = $this->items[$cid] ?? null;
            $qty = (float) $r->quantity;
            $conv = $m ? (float) $m->invToRecipe : 0.0;
            $invQty = $conv > 0 ? $qty / $conv : null;
            $unit = 0.0;
            $source = 'none';
            $lineFlags = [];
            $lineIssues = [];
            $lineCount = 0;

            if (!$m) {
                $lineFlags[] = 'unknown_item';
                $lineIssues[] = $this->issue('unknown_item', null, $cid);
                $lineCount++;
            } elseif ($own !== null && $this->usesOwnRecipe($cid) && ($this->scc[$cid] ?? null) === $own) {
                $lineFlags[] = 'cycle';
                $lineIssues[] = $this->issue('cycle', $m, $cid);
                $lineCount++;
            } elseif ($this->usesOwnRecipe($cid) && ($this->height[$cid] ?? 0) >= $this->maxDepth) {
                $lineFlags[] = 'depth_limit';
                $lineIssues[] = $this->issue('depth_limit', $m, $cid);
                $lineCount++;
            } else {
                $u = $this->unitCost($cid);
                [$unit, $source, $lineFlags] = $u;
                $info = $u[3] ?? null;
                if ($info && !$info['complete']) {
                    // The sub-recipe is incomplete: so is this line, for the same reasons.
                    $lineFlags[] = 'incomplete_sub';
                    $path = $this->label($m);
                    $lineIssues = array_map(function ($is) use ($path) {
                        $is['path'] = [$path, ...$is['path']];

                        return $is;
                    }, $info['issues']);
                    $lineCount += $info['issueCount'];
                    $types += array_fill_keys($info['types'], true);
                } elseif ($unit <= 0) {
                    $type = empty($this->recipes[$cid]) && (float) $m->production > 1 ? 'missing_sub_recipe' : 'no_cost';
                    $lineIssues[] = $this->issue($type, $m, $cid);
                    $lineCount++;
                }
                if ($unit <= 0) {
                    $lineFlags[] = 'no_cost';
                }
            }
            if ($m && $invQty === null) {
                $lineFlags[] = 'no_conversion';
                $lineIssues[] = $this->issue('no_conversion', $m, $cid);
                $lineCount++;
            }
            if (!($qty > 0)) {
                $lineFlags[] = 'invalid_qty';
                $lineIssues[] = $this->issue('invalid_qty', $m, $cid);
                $lineCount++;
            }

            // A line costs only with a valid quantity and conversion; never a guessed zero.
            $cost = $invQty !== null && $qty > 0 ? $invQty * $unit : 0.0;
            if ($lineCount > 0) {
                $missing++;
                $issueCount += $lineCount;
                foreach ($lineIssues as $is) {
                    $types[$is['type']] = true;
                }
                self::collect($issues, $lineIssues);
            }

            $total += $cost;
            $lines[] = [
                'item_id'   => $cid,
                'code'      => $m->code ?? '',
                'name'      => $m->name ?? ('#' . $cid),
                'qty'       => $qty,
                'recipeUom' => $m->recipeUom ?? '',
                'invQty'    => $invQty,
                'uom'       => $m->uom ?? '',
                'unitCost'  => $unit,
                'cost'      => $cost,
                'source'    => $source,
                'flags'     => array_values(array_unique($lineFlags)),
                'ok'        => $lineCount === 0,
                'issues'    => array_slice($lineIssues, 0, self::MAX_ISSUES),
                'subRecipe' => $m !== null && !empty($this->recipes[$cid]),
                'subRecipeUnit' => null,
                'children'  => [],
            ];
        }

        foreach ($lines as &$l) {
            $l['share'] = $total > 0 ? $l['cost'] / $total : null;
        }
        unset($l);

        $production = $item ? (float) $item->production : 1.0;
        if ($item && $count > 0 && !($production > 0)) {
            $missing++;
            $issueCount++;
            $types['invalid_yield'] = true;
            self::collect($issues, [$this->issue('invalid_yield', $item, $id)]);
        }
        $yield = $production > 0 ? $production : 1.0;

        return $this->recipeMemo[$id] = [
            'lines'      => $lines,
            'total'      => $total,
            'portion'    => $total / $yield,
            'missing'    => $missing,
            'flags'      => isset($types['cycle']) ? ['cycle'] : [],
            'complete'   => $issueCount === 0,
            'issues'     => $issues,
            'issueCount' => $issueCount,
            'types'      => array_keys($types),
        ];
    }

    /**
     * Lines with each sub-recipe's own ingredients, scaled to the quantity used, at any depth
     * (item detail only: built for one item, never for a whole list). A sub-recipe already on the
     * path is not opened again.
     */
    public function expandLines(array $lines, array $stack = [], int $depth = 1): array
    {
        foreach ($lines as &$l) {
            $sid = (int) $l['item_id'];
            if (!$l['subRecipe'] || $l['invQty'] === null || in_array($sid, $stack, true) || $depth > $this->maxDepth) {
                continue;
            }
            $sub = $this->recipeCost($sid);
            $yield = (float) $this->items[$sid]->production > 0 ? (float) $this->items[$sid]->production : 1.0;
            $l['children'] = $this->scaleLines($this->expandLines($sub['lines'], [...$stack, $sid], $depth + 1), $l['invQty'] / $yield);
            $l['subRecipeUnit'] = $sub['portion'];
        }
        unset($l);

        return $lines;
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
                'total' => $rc['total'], 'portion' => $rc['portion'], 'lines' => $rc['lines'], 'complete' => $rc['complete'],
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

            return ['cost' => $rc['portion'], 'source' => 'recipe', 'lines' => $rc['lines'], 'missing' => $rc['missing'],
                'flags' => $rc['flags'], 'complete' => $rc['complete']];
        }
        [$cost, $source, $flags] = $this->unitCost($id);

        return ['cost' => $cost, 'source' => $source, 'lines' => [], 'missing' => $cost > 0 ? 0 : 1, 'flags' => $flags, 'complete' => $cost > 0];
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
                'costPct'  => $price > 0 && $c['complete'] ? $c['cost'] / $price * 100 : null,
                'lines'    => $c['lines'],
                'missing'  => !$c['complete'],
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
                $rc = ['lines' => [], 'total' => $cost, 'portion' => $cost, 'missing' => $cost > 0 ? 0 : 1, 'flags' => $sub,
                    'complete' => false, 'issues' => [], 'issueCount' => 0, 'types' => []];
            }
            // Only a complete recipe cost is verified; a partial recipe cost and the own cost of an
            // item without a recipe are kept for reference but give no financial figures.
            $verified = $hasRecipe && $rc['complete'];
            $costStatus = $verified ? 'verified' : ($hasRecipe ? 'partial' : ($cost > 0 ? 'reference' : 'none'));

            [$price, $priceFallback] = $this->priceOf($i, $f['price_level']);
            $s = $sales[$id] ?? null;
            $qty = $s ? (float) $s->quantity : 0.0;
            $net = $s ? (float) $s->subtotal - (float) $s->discount : 0.0;
            $avgPrice = $qty > 0 ? $net / $qty : null;
            $cmUnit = $verified ? ($avgPrice ?? $price) - $cost : null;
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
            $costPct = $verified && $price > 0 ? $cost / $price * 100 : null;
            if ($costPct !== null && $costPct > $f['target']) {
                $flags[] = 'over_target';
            }
            if ($verified && $price > 0 && $cost > $price) {
                $flags[] = 'over_price';
            }

            $rows[] = [
                'id'          => (int) $id,
                'department'  => $i->department ?? '',
                'department_id' => $i->department_id,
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
                'costStatus'  => $costStatus,
                'verified'    => $verified,
                'costPct'     => $costPct,
                // Partial or reference cost ÷ price, never a verified cost % (a partial one is a lower bound).
                'indicativeCostPct' => !$verified && $price > 0 && $cost > 0 ? $cost / $price * 100 : null,
                'margin'      => $verified ? $price - $cost : null,
                'lines'       => $rc['lines'],
                'missing'     => $rc['missing'],
                'issues'      => $rc['issues'],
                'issueCount'  => $rc['issueCount'],
                'issueTypes'  => $rc['types'],
                'flags'       => $flags,
                'qty'         => $qty,
                'net'         => $net,
                'avgPrice'    => $avgPrice,
                'quinosCost'  => $s && $qty > 0 ? (float) $s->cost / $qty : null,
                'cmUnit'      => $cmUnit,
                'cmTotal'     => $cmUnit === null ? null : $qty * $cmUnit,
                'mix'         => null,
                'class'       => null,
                'modifiers'   => $mods['groups'],
                'modCost'     => $modCost,
                'costPctWithMods' => $verified && $modCost !== null && $price > 0 ? ($cost + $modCost) / $price * 100 : null,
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
     *
     * Comparison population: popularity (mix, N) uses every item on the menu, because it only
     * needs sales. Profitability uses VERIFIED items only: the average CM is weighted over the
     * verified items' sales, and an item without a verified cost gets no class (its mix is still
     * shown), so a partial or reference cost never moves another item's class.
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
            $verified = array_filter($keys, fn ($k) => $rows[$k]['verified']);
            $verifiedQty = array_sum(array_map(fn ($k) => $rows[$k]['qty'], $verified));
            $avgCm = $verifiedQty > 0 ? array_sum(array_map(fn ($k) => $rows[$k]['cmTotal'], $verified)) / $verifiedQty : null;
            $popular = self::POPULARITY_FACTOR / $n;

            foreach ($keys as $k) {
                $mix = $rows[$k]['qty'] / $totalQty;
                $rows[$k]['mix'] = $mix;
                if ($avgCm === null || !$rows[$k]['verified']) {
                    continue;
                }
                $highPop = $mix >= $popular;
                $highCm = $rows[$k]['cmUnit'] >= $avgCm;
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
            'margin'   => $rows->sortByDesc(fn ($r) => $nullsLast($r['margin'])),
            'qty'      => $rows->sortByDesc('qty'),
            'cm_total' => $rows->sortByDesc(fn ($r) => $nullsLast($r['cmTotal'])),
            'cost'     => $rows->sortByDesc('cost'),
            default    => $rows->sortBy(fn ($r) => mb_strtolower($r['department'] . "\x1F" . $r['category'] . "\x1F" . $r['name'])),
        };
    }

    private function menuSummary(Collection $rows, bool $withSales): array
    {
        // Financial figures from verified costs only (see classify() for the comparison population).
        $verified = $rows->filter(fn ($r) => $r['verified']);
        $priced = $verified->filter(fn ($r) => $r['price'] > 0);
        $qty = $rows->sum('qty');
        $net = $rows->sum('net');
        $verifiedNet = $verified->sum('net');
        $costSold = $verified->sum(fn ($r) => $r['qty'] * $r['cost']);

        return [
            'items'          => $rows->count(),
            'verified'       => $verified->count(),
            'unverified'     => $rows->count() - $verified->count(),
            'avgCostPct'     => $priced->count() ? $priced->avg('costPct') : null,
            'avgMargin'      => $priced->count() ? $priced->avg('margin') : null,
            'missingCost'    => $rows->filter(fn ($r) => in_array('missing_cost', $r['flags'], true))->count(),
            'noRecipe'       => $rows->filter(fn ($r) => in_array('no_recipe', $r['flags'], true))->count(),
            'overTarget'     => $rows->filter(fn ($r) => in_array('over_target', $r['flags'], true))->count(),
            'overPrice'      => $rows->filter(fn ($r) => in_array('over_price', $r['flags'], true))->count(),
            'withSales'      => $withSales,
            'qty'            => $qty,
            'net'            => $net,
            'verifiedNet'    => $verifiedNet,
            'cmTotal'        => $verified->sum('cmTotal'),
            'weightedCostPct' => $withSales && $verifiedNet > 0 ? $costSold / $verifiedNet * 100 : null,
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
            $notes['Verified cost'] = 'Cost %, margin, contribution, class and the averages use verified recipe costs only (every ingredient '
                . 'and sub-recipe costed, at every level). An incomplete recipe shows its partial cost (a lower bound) and an item without '
                . 'a recipe its own cost as a reference; neither is used as a financial result.';
            $notes['Sub-recipes'] = 'Costed per the cost basis; their own ingredients are listed scaled to the quantity used. '
                . 'A sub-recipe with a missing cost makes every recipe that uses it incomplete.';
            $notes['Modifiers'] = 'Options on the item\'s modifier pages. Cost %, margin and class are without modifiers; '
                . ($period ? '"Modifier cost / portion" is the cost of the options chosen with the item in the period ÷ quantity sold.' : 'choose a sales period to see how often each was chosen.');
            $notes['Cost % target'] = rtrim(rtrim(number_format($f['target'], 1), '0'), '.') . ' %';
            $notes['Sales period'] = $period ? $period[0]->toDateString() . ' to ' . $period[1]->toDateString() : 'none (no sales figures)';
            if ($period) {
                $notes['Menu engineering'] = 'Within ' . ($f['scope'] === 'all' ? 'all listed items' : 'each category')
                    . '. Popular: mix ≥ 70 % of an equal share (all items on the menu). High contribution: contribution per unit ≥ the '
                    . 'sales-weighted average of the items with a verified cost. Items without a verified cost get no class. '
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
