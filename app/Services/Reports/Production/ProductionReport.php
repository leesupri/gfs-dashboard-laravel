<?php

namespace App\Services\Reports\Production;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Read-only Quinos queries behind Production Summary, Production Card and Production Detail.
 *
 * SELECT only, on the reports_mysql connection, with bound parameters and explicit columns (never
 * tbl_items.image). SQL stays within MySQL 5.0: no CTEs, window functions or JSON; derived tables,
 * CASE, EXISTS and GROUP_CONCAT only. Every list is bounded by a date range (indexed tbl_productions.date)
 * or a single document id, and paginated.
 *
 * Line semantics: see ProductionLine. In SQL, an output line is `pl.parent_id IS NULL`.
 */
class ProductionReport
{
    /** Inventory quantity, signed as stored (current conversion; NULL when it is not valid). */
    private const INV_QTY = 'CASE WHEN i.inventoryToRecipeConversion > 0 THEN pl.quantity / i.inventoryToRecipeConversion END';

    /** Recorded output value: quantity (recipe units) × unitCost (per recipe unit). */
    private const OUTPUT_VALUE = 'CASE WHEN pl.parent_id IS NULL THEN pl.quantity * pl.unitCost END';

    /** Ingredient cost: consumed recipe qty ÷ current conversion × recorded inventory unit cost. */
    private const INPUT_COST = 'CASE WHEN pl.parent_id IS NOT NULL AND i.inventoryToRecipeConversion > 0 THEN -pl.quantity * pl.unitCost / i.inventoryToRecipeConversion END';

    /** SQL condition for each data-quality flag (ProductionLine::FLAGS). */
    public const QUALITY_SQL = [
        'positive_ingredient' => '(pl.parent_id IS NOT NULL AND pl.quantity > 0)',
        'negative_output'     => '(pl.parent_id IS NULL AND pl.quantity < 0)',
        'zero_quantity'       => '(pl.quantity = 0)',
        'zero_cost'           => '(pl.unitCost = 0)',
        'negative_cost'       => '(pl.unitCost < 0)',
        'invalid_conversion'  => '(i.inventoryToRecipeConversion IS NULL OR i.inventoryToRecipeConversion <= 0)',
        'missing_item'        => '(i.id IS NULL)',
    ];

    /** A line with a quantity but no usable recorded cost (zero or negative unit cost, or item missing). */
    private const NO_COST = '(pl.quantity <> 0 AND (pl.unitCost <= 0 OR i.id IS NULL))';

    /**
     * Completeness counts behind every cost total (see ProductionLine::reconciliation()):
     * invalid conversions, lines without a usable recorded cost, ingredient lines costed as estimates,
     * and the lines that make the output or the ingredient total incomplete.
     */
    private const COMPLETENESS = '
            SUM(CASE WHEN pl.parent_id IS NOT NULL AND (i.inventoryToRecipeConversion IS NULL OR i.inventoryToRecipeConversion <= 0) THEN 1 ELSE 0 END) AS uncosted_lines,
            SUM(CASE WHEN ' . self::NO_COST . ' THEN 1 ELSE 0 END) AS missing_cost_lines,
            SUM(CASE WHEN pl.parent_id IS NOT NULL AND i.inventoryToRecipeConversion > 0 THEN 1 ELSE 0 END) AS estimated_lines,
            SUM(CASE WHEN pl.parent_id IS NULL AND ' . self::NO_COST . ' THEN 1 ELSE 0 END) AS output_incomplete_lines,
            SUM(CASE WHEN pl.parent_id IS NOT NULL AND pl.quantity <> 0 AND (pl.unitCost <= 0 OR i.id IS NULL
                OR i.inventoryToRecipeConversion IS NULL OR i.inventoryToRecipeConversion <= 0) THEN 1 ELSE 0 END) AS ingredient_incomplete_lines';

    public function db(): ConnectionInterface
    {
        return DB::connection('reports_mysql');
    }

    public static function anyWarningSql(): string
    {
        return '(' . implode(' OR ', self::QUALITY_SQL) . ')';
    }

    /**
     * Production lines with their document, item, category, department, warehouse and parent product.
     * Only lines that belong to a production document (152 orphan lines without one exist locally).
     */
    public function lines(ProductionFilters $f): Builder
    {
        $q = $this->db()->table('tbl_production_lines as pl')
            ->join('tbl_productions as p', 'p.id', '=', 'pl.production_id')
            ->leftJoin('tbl_items as i', 'i.id', '=', 'pl.item_id')
            ->leftJoin('tbl_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('tbl_departments as d', 'd.id', '=', 'c.department_id')
            ->leftJoin('tbl_warehouses as w', 'w.id', '=', 'p.warehouse_id')
            ->leftJoin('tbl_production_lines as par', 'par.id', '=', 'pl.parent_id')
            ->leftJoin('tbl_items as pi', 'pi.id', '=', 'par.item_id');

        $this->applyDocumentFilters($q, $f);
        $this->applyLineFilters($q, $f);

        return $q;
    }

    /** Columns of one detail line. */
    public function lineColumns(Builder $q): Builder
    {
        return $q->select([
            'pl.id as line_id', 'pl.production_id', 'pl.parent_id', 'pl.idx', 'pl.quantity', 'pl.unitCost as unit_cost',
            'pl.description', 'p.date', 'p.savedBy as saved_by', 'p.notes', 'w.name as warehouse',
            'i.id as item_exists', 'i.code as item_code', 'i.name as item_name', 'i.uom', 'i.recipeUom as recipe_uom',
            'i.inventoryToRecipeConversion as conversion', 'c.name as category', 'd.name as department',
            DB::raw('COALESCE(pi.code, CASE WHEN pl.parent_id IS NULL THEN i.code END) as product_code'),
            DB::raw('COALESCE(pi.name, CASE WHEN pl.parent_id IS NULL THEN i.name END) as product_name'),
        ]);
    }

    /** Lines in document order: newest document first, each product followed by its ingredients. */
    public function orderLines(Builder $q): Builder
    {
        return $q->orderByDesc('p.date')->orderByDesc('p.id')
            ->orderByRaw('COALESCE(pl.parent_id, pl.id)')
            ->orderByRaw('CASE WHEN pl.parent_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('pl.idx')->orderBy('pl.id');
    }

    /** Totals of the filtered lines (same filters as the list and the export). */
    public function totals(ProductionFilters $f): object
    {
        return $this->lines($f)->selectRaw('
            COUNT(*) AS line_count,
            COUNT(DISTINCT p.id) AS documents,
            SUM(CASE WHEN pl.parent_id IS NULL THEN 1 ELSE 0 END) AS output_lines,
            SUM(CASE WHEN pl.parent_id IS NOT NULL THEN 1 ELSE 0 END) AS ingredient_lines,
            COUNT(DISTINCT CASE WHEN pl.parent_id IS NULL THEN pl.item_id END) AS produced_items,
            SUM(' . self::OUTPUT_VALUE . ') AS output_value,
            SUM(' . self::INPUT_COST . ') AS input_cost,
            SUM(CASE WHEN ' . self::anyWarningSql() . ' THEN 1 ELSE 0 END) AS warning_lines,' . self::COMPLETENESS . '
        ')->first();
    }

    /**
     * Summary rows: one per item, inventory UOM and warehouse (the existing report's grouping), with
     * produced and consumed quantities kept apart. net_qty equals the existing report's "Quantity".
     */
    public function summaryRows(ProductionFilters $f): Builder
    {
        return $this->lines($f)
            ->selectRaw('
                pl.item_id, i.code AS item_code, i.name AS item_name, i.uom, c.name AS category, d.name AS department,
                p.warehouse_id, w.name AS warehouse,
                SUM(CASE WHEN pl.parent_id IS NULL THEN ' . self::INV_QTY . ' END) AS produced_qty,
                SUM(CASE WHEN pl.parent_id IS NOT NULL THEN -(' . self::INV_QTY . ') END) AS consumed_qty,
                SUM(' . self::INV_QTY . ') AS net_qty,
                SUM(CASE WHEN pl.parent_id IS NULL THEN 1 ELSE 0 END) AS output_lines,
                SUM(CASE WHEN pl.parent_id IS NOT NULL THEN 1 ELSE 0 END) AS ingredient_lines,
                COUNT(DISTINCT p.id) AS documents,
                SUM(' . self::OUTPUT_VALUE . ') AS output_value,
                SUM(' . self::INPUT_COST . ') AS input_cost,
                SUM(CASE WHEN ' . self::QUALITY_SQL['invalid_conversion'] . ' THEN 1 ELSE 0 END) AS invalid_conversion_lines,
                SUM(CASE WHEN ' . self::anyWarningSql() . ' THEN 1 ELSE 0 END) AS warning_lines
            ')
            ->groupBy('pl.item_id', 'i.code', 'i.name', 'i.uom', 'c.name', 'd.name', 'p.warehouse_id', 'w.name')
            ->orderByRaw('c.name IS NULL')->orderBy('c.name')->orderBy('i.name')->orderBy('w.name');
    }

    /** Category subtotals: values per category, quantities per category and inventory UOM (never across UOMs). */
    public function categoryTotals(ProductionFilters $f): array
    {
        $rows = $this->lines($f)->selectRaw('
                c.name AS category, i.uom,
                SUM(CASE WHEN pl.parent_id IS NULL THEN ' . self::INV_QTY . ' END) AS produced_qty,
                SUM(CASE WHEN pl.parent_id IS NOT NULL THEN -(' . self::INV_QTY . ') END) AS consumed_qty,
                SUM(' . self::OUTPUT_VALUE . ') AS output_value,
                SUM(' . self::INPUT_COST . ') AS input_cost
            ')->groupBy('c.name', 'i.uom')->get();

        $out = [];
        foreach ($rows as $r) {
            $key = (string) ($r->category ?? '');
            // null (shown empty) when the category has no costable output or ingredient lines, never 0.
            $out[$key] ??= ['output_value' => null, 'input_cost' => null, 'uoms' => []];
            if ($r->output_value !== null) {
                $out[$key]['output_value'] = ($out[$key]['output_value'] ?? 0.0) + (float) $r->output_value;
            }
            if ($r->input_cost !== null) {
                $out[$key]['input_cost'] = ($out[$key]['input_cost'] ?? 0.0) + (float) $r->input_cost;
            }
            $out[$key]['uoms'][(string) ($r->uom ?? '')] = ['produced' => $r->produced_qty, 'consumed' => $r->consumed_qty];
        }

        return $out;
    }

    /** Warehouse subtotals of the filtered lines. */
    public function warehouseTotals(ProductionFilters $f)
    {
        return $this->lines($f)->selectRaw('
                p.warehouse_id, w.name AS warehouse, COUNT(DISTINCT p.id) AS documents,
                SUM(' . self::OUTPUT_VALUE . ') AS output_value, SUM(' . self::INPUT_COST . ') AS input_cost
            ')->groupBy('p.warehouse_id', 'w.name')->orderBy('w.name')->get();
    }

    /**
     * Cost reconciliation over whole documents (date, warehouse and saved-by filters only, so every product
     * is compared with all of its ingredients): recorded output value vs ingredient cost at current conversions,
     * with the completeness counts that say whether either total can be relied on.
     *
     * childless_outputs: product lines with no ingredient lines, as output lines minus distinct parents (a
     * parent is always an output line of the same document, and whole documents are read here), which avoids
     * a correlated subquery per line on MySQL 5.0.
     */
    public function reconciliation(ProductionFilters $f): object
    {
        return $this->lines($f->documentsOnly())->selectRaw('
            SUM(' . self::OUTPUT_VALUE . ') AS output_value,
            SUM(' . self::INPUT_COST . ') AS input_cost,
            COUNT(DISTINCT CASE WHEN pl.parent_id IS NULL THEN pl.id END) - COUNT(DISTINCT pl.parent_id) AS childless_outputs,' . self::COMPLETENESS . '
        ')->first();
    }

    /** Production documents (Production Card list), with line counts, products and recorded output value. */
    public function documents(ProductionFilters $f): Builder
    {
        $q = $this->db()->table('tbl_productions as p')
            ->leftJoin('tbl_warehouses as w', 'w.id', '=', 'p.warehouse_id')
            ->leftJoin('tbl_production_lines as pl', 'pl.production_id', '=', 'p.id')
            ->leftJoin('tbl_items as i', 'i.id', '=', 'pl.item_id');
        $this->applyDocumentFilters($q, $f);

        if ($f->q !== '') {
            $like = '%' . $f->q . '%';
            // Search whole documents: matching lines must not reduce the counts shown for the document.
            $q->where(function ($s) use ($like) {
                $s->where('p.id', 'like', $like)
                    ->orWhere('w.name', 'like', $like)
                    ->orWhere('p.notes', 'like', $like)
                    ->orWhereExists(function ($e) use ($like) {
                        $e->selectRaw('1')->from('tbl_production_lines as sl')
                            ->join('tbl_items as si', 'si.id', '=', 'sl.item_id')
                            ->whereColumn('sl.production_id', 'p.id')
                            ->where(fn ($n) => $n->where('si.name', 'like', $like)->orWhere('si.code', 'like', $like));
                    });
            });
        }

        return $q->select([
                'p.id', 'p.date', 'p.notes', 'p.savedBy', 'w.name as warehouse',
                DB::raw('COUNT(pl.id) AS total_lines'),
                DB::raw('SUM(CASE WHEN pl.parent_id IS NULL AND pl.id IS NOT NULL THEN 1 ELSE 0 END) AS total_products'),
                DB::raw('SUM(' . self::OUTPUT_VALUE . ') AS output_value'),
                DB::raw('SUM(CASE WHEN pl.id IS NOT NULL AND ' . self::anyWarningSql() . ' THEN 1 ELSE 0 END) AS warning_lines'),
            ])
            ->groupBy('p.id', 'p.date', 'p.notes', 'p.savedBy', 'w.name')
            ->orderByDesc('p.date')->orderByDesc('p.id');
    }

    /**
     * Produced item names per document, for one page of the card list (a second bounded query instead of
     * GROUP_CONCAT, which MySQL silently truncates at group_concat_max_len).
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function productNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $names = [];
        $rows = $this->db()->table('tbl_production_lines as pl')
            ->join('tbl_items as i', 'i.id', '=', 'pl.item_id')
            ->whereIn('pl.production_id', $ids)->whereNull('pl.parent_id')
            ->distinct()->orderBy('i.name')->get(['pl.production_id', 'i.name']);
        foreach ($rows as $r) {
            $names[(int) $r->production_id][] = (string) $r->name;
        }

        return array_map(fn ($n) => implode(', ', array_unique($n)), $names);
    }

    /**
     * One production document: header, and every line (also products without ingredient lines).
     * null when it does not exist; ['locked' => true] when it is dated at or after $lockedFrom
     * (today, for staff who may not see today yet), without reading its lines.
     */
    public function document(int $id, ?string $lockedFrom = null): ?array
    {
        $header = $this->db()->table('tbl_productions as p')
            ->leftJoin('tbl_warehouses as w', 'w.id', '=', 'p.warehouse_id')
            ->where('p.id', $id)
            ->first(['p.id', 'p.date', 'p.notes', 'p.savedBy', 'w.name as warehouse']);
        if (!$header) {
            return null;
        }
        if ($lockedFrom !== null && (string) $header->date >= $lockedFrom) {
            return ['locked' => true];
        }

        $lines = $this->db()->table('tbl_production_lines as pl')
            ->leftJoin('tbl_items as i', 'i.id', '=', 'pl.item_id')
            ->leftJoin('tbl_categories as c', 'c.id', '=', 'i.category_id')
            ->where('pl.production_id', $id)
            ->orderByRaw('CASE WHEN pl.parent_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('pl.idx')->orderBy('pl.id')
            ->get(['pl.id', 'pl.parent_id', 'pl.idx', 'pl.quantity', 'pl.unitCost as unit_cost', 'pl.description',
                'i.id as item_exists', 'i.code', 'i.name', 'i.uom', 'i.recipeUom as recipe_uom',
                'i.inventoryToRecipeConversion as conversion', 'c.name as category']);

        return ['header' => $header, 'products' => self::buildCard($lines->all())];
    }

    /**
     * Products with their ingredient lines, costs and checks. Ingredient lines whose parent is not an output
     * line of this document are kept under a separate "unlinked" product so nothing is hidden.
     *
     * @param  list<object>  $lines
     */
    public static function buildCard(array $lines): array
    {
        $products = [];
        foreach ($lines as $l) {
            if ($l->parent_id === null) {
                $products[(int) $l->id] = ['line' => self::describe($l), 'ingredients' => []];
            }
        }
        foreach ($lines as $l) {
            if ($l->parent_id === null) {
                continue;
            }
            $pid = isset($products[(int) $l->parent_id]) ? (int) $l->parent_id : 0;
            $products[$pid] ??= ['line' => null, 'ingredients' => []];
            $products[$pid]['ingredients'][] = self::describe($l);
        }

        foreach ($products as &$p) {
            $uncosted = 0;
            $missing = 0;
            $sum = 0.0;
            foreach ($p['ingredients'] as $ing) {
                if ($ing['eval']['extended'] === null) {
                    $uncosted++;
                } else {
                    $sum += $ing['eval']['extended'];
                    $missing += ProductionLine::lacksCost($ing['eval']) ? 1 : 0;
                }
            }
            $outputMissing = $p['line'] !== null && ProductionLine::lacksCost($p['line']['eval']);
            $p['ingredient_cost'] = $p['ingredients'] === [] ? null : $sum;
            $p['uncosted'] = $uncosted;
            $p['missing_cost'] = $missing;
            $p['output_value'] = $p['line']['eval']['extended'] ?? null;
            $p['status'] = ProductionLine::reconciliation($p['output_value'], $p['ingredient_cost'],
                ($outputMissing ? 1 : 0) + ($p['line'] === null ? 1 : 0), $uncosted + $missing, $p['ingredients'] === [] ? 1 : 0);
            $p['reconciles'] = $p['status']['status'] === 'incomplete' ? null : ProductionLine::reconciles($p['output_value'], $p['ingredient_cost']);
            $p['difference'] = $p['status']['status'] === 'incomplete' ? null : $p['status']['difference'];
            $p['checks'] = array_values(array_filter([
                $p['line'] === null ? 'Ingredient lines without a product line in this document' : null,
                $p['line'] !== null && $p['ingredients'] === [] ? 'No ingredient lines recorded for this product' : null,
                $outputMissing ? 'The product line has no usable recorded unit cost' : null,
                $uncosted > 0 ? $uncosted . ' ingredient line(s) cannot be costed (invalid conversion)' : null,
                $missing > 0 ? $missing . ' ingredient line(s) have a zero or negative recorded unit cost' : null,
                $p['reconciles'] === false ? 'Recorded output value differs from the ingredient cost at today\'s conversions (a conversion changed, or the record was edited)' : null,
            ]));
        }
        unset($p);

        return array_values($products);
    }

    /** @return array{row: object, eval: array} */
    private static function describe(object $l): array
    {
        return [
            'row'  => $l,
            'eval' => ProductionLine::evaluate([
                'parent_id'   => $l->parent_id,
                'quantity'    => $l->quantity,
                'unit_cost'   => $l->unit_cost,
                'conversion'  => $l->conversion,
                'item_exists' => $l->item_exists !== null,
            ]),
        ];
    }

    /** Filter options from the small Quinos master tables, cached briefly. */
    public function options(): array
    {
        return Cache::remember('production-report:options:v1', 600, function () {
            $db = $this->db();

            return [
                'warehouses'  => $db->table('tbl_warehouses')->orderBy('name')->get(['id', 'name'])->map(fn ($r) => (array) $r)->all(),
                'departments' => $db->table('tbl_departments')->orderBy('name')->get(['id', 'name'])->map(fn ($r) => (array) $r)->all(),
                'categories'  => $db->table('tbl_categories as c')->leftJoin('tbl_departments as d', 'd.id', '=', 'c.department_id')
                    ->orderBy('d.name')->orderBy('c.name')->get(['c.id', 'c.name', 'd.name as department'])->map(fn ($r) => (array) $r)->all(),
                'savedBy'     => $db->table('tbl_productions')->whereNotNull('savedBy')->where('savedBy', '<>', '')
                    ->distinct()->orderBy('savedBy')->limit(200)->pluck('savedBy')->all(),
            ];
        });
    }

    /** Filters that select whole documents. */
    private function applyDocumentFilters(Builder $q, ProductionFilters $f): void
    {
        if ($f->doc !== null) {
            $q->where('p.id', $f->doc);
        } else {
            $q->whereBetween('p.date', [$f->from()->format('Y-m-d H:i:s'), $f->to()->format('Y-m-d H:i:s')]);
        }
        if ($f->lockedFrom !== null) {
            // Server-side: also binds a document ID, so today's production cannot be opened by its number.
            $q->where('p.date', '<', $f->lockedFrom);
        }
        if ($f->warehouseId !== null) {
            $q->where('p.warehouse_id', $f->warehouseId);
        }
        if ($f->warehouseText !== '') {
            $q->where('w.name', 'like', '%' . $f->warehouseText . '%');
        }
        if ($f->savedBy !== '') {
            $q->where('p.savedBy', 'like', '%' . $f->savedBy . '%');
        }
    }

    /** Filters that select lines within documents. */
    private function applyLineFilters(Builder $q, ProductionFilters $f): void
    {
        if ($f->categoryId !== null) {
            $q->where('i.category_id', $f->categoryId);
        }
        if ($f->departmentId !== null) {
            $q->where('c.department_id', $f->departmentId);
        }
        if ($f->categoryText !== '') {
            $q->where('c.name', 'like', '%' . $f->categoryText . '%');
        }
        if ($f->q !== '') {
            $like = '%' . $f->q . '%';
            $q->where(function ($s) use ($like, $f) {
                $s->where('i.code', 'like', $like)->orWhere('i.name', 'like', $like);
                if ($f->broadSearch) {
                    // Production Summary's search, as before: also category, inventory UOM and warehouse.
                    $s->orWhere('c.name', 'like', $like)->orWhere('i.uom', 'like', $like)->orWhere('w.name', 'like', $like);
                }
            });
        }
        if ($f->product !== '') {
            $like = '%' . $f->product . '%';
            $q->where(function ($s) use ($like) {
                $s->where(fn ($o) => $o->whereNull('pl.parent_id')->where(fn ($n) => $n->where('i.code', 'like', $like)->orWhere('i.name', 'like', $like)))
                    ->orWhere(fn ($o) => $o->whereNotNull('pl.parent_id')->where(fn ($n) => $n->where('pi.code', 'like', $like)->orWhere('pi.name', 'like', $like)));
            });
        }
        $type = $f->type !== '' ? $f->type : ($f->show !== 'all' ? $f->show : '');
        if ($type === ProductionLine::OUTPUT) {
            $q->whereNull('pl.parent_id');
        } elseif ($type === ProductionLine::INGREDIENT) {
            $q->whereNotNull('pl.parent_id');
        }
        if ($f->quality === 'any') {
            $q->whereRaw(self::anyWarningSql());
        } elseif (isset(self::QUALITY_SQL[$f->quality])) {
            $q->whereRaw(self::QUALITY_SQL[$f->quality]);
        }
    }
}
