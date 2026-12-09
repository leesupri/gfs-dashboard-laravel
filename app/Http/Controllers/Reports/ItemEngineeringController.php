<?php

namespace App\Http\Controllers\Reports;

use App\Helpers\ExcelExport;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RestrictTodayReport;
use App\Services\MenuCost\MenuCostPage;
use App\Services\Reports\ItemEngineeringReport;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Item Engineering: recipe cost, price, cost %, margin and menu engineering per item, and a
 * purchasing view of purchased items. The sales period is optional, so these routes are not behind
 * restrict.today.report (it would add today's dates to every visit); the same rule is applied here
 * only when a period is chosen.
 */
class ItemEngineeringController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request, ItemEngineeringReport $report)
    {
        [$f, $clamped] = $this->filters($request);
        $result = $report->run($f);

        // Menu cost alert annotations (app DB only; the rows above are not recalculated).
        $alertFilter = MenuCostPage::filter($request->query('cost_alert'));
        $alerting = ['evals' => [], 'cards' => [], 'flagged' => [], 'hasHistory' => false, 'unavailable' => true];
        if ($f['view'] === 'menu') {
            $alerting = app(MenuCostPage::class)->annotate($result['rows'], $f, $alertFilter);
            $result['rows'] = $alerting['rows'];
        }

        $page = max(1, (int) $request->query('page', 1));
        $paginator = new LengthAwarePaginator(
            $result['rows']->forPage($page, self::PER_PAGE)->values(),
            $result['rows']->count(),
            self::PER_PAGE,
            $page,
            ['path' => $request->url(), 'query' => $request->except('page')]
        );

        return view('reports.item-engineering.index', [
            'title'       => 'Item Engineering',
            'active'      => 'reports-item-engineering',
            'f'           => $f,
            'rows'        => $paginator,
            'summary'     => $result['summary'],
            'period'      => $result['period'],
            'window'      => $result['window'],
            'notes'       => $result['notes'],
            'clamped'     => $clamped,
            'categories'  => $report->categories(),
            'departments' => $report->departments(),
            'suppliers'   => $f['view'] === 'purchasing' ? $report->suppliers() : collect(),
            'alertFilter' => $alertFilter,
            'alerting'    => $alerting,
            'latestAlerts' => $f['view'] === 'menu' ? app(MenuCostPage::class)->latestAlerts($paginator->getCollection()->pluck('id')->all()) : [],
        ] + self::formatters());
    }

    /**
     * Filters for a stored query string (used by the cost alert preview, which is a POST): the
     * same normalisation and the same "today" restriction as the page.
     */
    public static function filtersFor(array $query): array
    {
        $query = array_filter($query, fn ($v) => is_scalar($v));

        return (new self())->filters(Request::create('/', 'GET', $query))[0];
    }

    /**
     * Detail of one menu item (recipe with sub-recipes, modifier pages), loaded when its row is
     * opened so the list page stays small. Same filters as the page; same permission.
     */
    public function item(Request $request, int $id)
    {
        [$f] = $this->filters($request);
        $row = app(ItemEngineeringReport::class)->menuItem($f, $id);
        abort_if($row === null, 404);

        return view('reports.item-engineering._detail', [
            'r'         => $row,
            'f'         => $f,
            'withSales' => $f['start'] !== null && $f['end'] !== null,
        ] + self::formatters());
    }

    /** Number formatting shared by the page and the item detail (Indonesian separators). */
    private static function formatters(): array
    {
        return [
            'num' => fn ($v, $d = 0) => $v === null ? '—' : number_format((float) $v, $d, ',', '.'),
            'pct' => fn ($v, $d = 1) => $v === null ? '—' : number_format((float) $v, $d, ',', '.') . '%',
            'qty' => fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 3, ',', '.'), '0'), ','),
        ];
    }

    /** Takes only the request: ReportMailer calls export($request) to build the emailed file. */
    public function export(Request $request)
    {
        [$f] = $this->filters($request);
        $report = app(ItemEngineeringReport::class);
        $result = $report->run($f);
        // The page's cost alert filter, when chosen, applies to the file too.
        if ($f['view'] === 'menu' && ($alertFilter = MenuCostPage::filter($request->query('cost_alert'))) !== '') {
            $result['rows'] = app(MenuCostPage::class)->annotate($result['rows'], $f, $alertFilter)['rows'];
        }
        $notes = collect($result['notes'])->map(fn ($v, $k) => [$k, (string) $v])->values()->all();
        $stamp = now()->format('Ymd_His');

        if ($f['view'] === 'purchasing') {
            return ExcelExport::downloadWorkbook("item_engineering_purchasing_{$stamp}.xlsx", [
                $this->purchasingSheet($result['rows'], $result['window']),
                ['title' => 'Notes', 'headers' => ['Item', 'Value'], 'rows' => $notes, 'table' => false],
            ], $result['window']);
        }

        $withSales = $result['period'] !== null;

        return ExcelExport::downloadWorkbook("item_engineering_{$stamp}.xlsx", array_values(array_filter([
            $this->menuSheet($result['rows'], $withSales, $f),
            $this->recipeLinesSheet($result['rows']),
            $this->subRecipesSheet($report->subRecipesUsed($result['rows'])),
            $this->modifiersSheet($result['rows']),
            $withSales ? $this->modifiersChosenSheet($result['rows']) : null,
            ['title' => 'Notes', 'headers' => ['Item', 'Value'], 'rows' => $notes, 'table' => false],
        ])), $result['period']);
    }

    /** Filters, with a chosen sales period clamped to yesterday for staff who may not see today yet. */
    private function filters(Request $request): array
    {
        $f = ItemEngineeringReport::filters($request);
        $clamped = false;
        $staff = app()->has('currentStaffUser') ? app('currentStaffUser') : null;

        if ($f['start'] && $f['end'] && RestrictTodayReport::isRestricted($staff, $f['start'], $f['end'])) {
            $yesterday = now()->subDay()->toDateString();
            $f['end'] = $yesterday;
            $f['start'] = min($f['start'], $yesterday);
            $clamped = true;
        }

        return [$f, $clamped];
    }

    private function menuSheet($rows, bool $withSales, array $f): array
    {
        $headers = ['Department', 'Category', 'Code', 'Item', 'Active', 'Price (level ' . $f['price_level'] . ')',
            'Cost / portion', 'Cost %', 'Margin', 'Yield', 'UOM', 'Recipe batch cost', 'Ingredients',
            'Lines without cost', 'Cost source', 'Flags'];
        $formats = [6 => '#,##0', 7 => '#,##0.00', 8 => '0.0%', 9 => '#,##0', 10 => '#,##0.###', 12 => '#,##0.00', 13 => '0', 14 => '0'];
        if ($withSales) {
            array_push($headers, 'Qty sold', 'Net sales', 'Avg sold price', 'Contribution / unit', 'Total contribution',
                'Menu mix %', 'Class', 'Quinos cost / unit at sale');
            $formats += [17 => '#,##0.##', 18 => '#,##0', 19 => '#,##0', 20 => '#,##0', 21 => '#,##0', 22 => '0.00%', 24 => '#,##0.00'];
        }
        $headers[] = 'Modifier pages';
        if ($withSales) {
            array_push($headers, 'Modifier cost / portion', 'Cost % incl. modifiers');
            $formats[count($headers) - 1] = '#,##0.00';
            $formats[count($headers)] = '0.0%';
        }

        $data = [];
        foreach ($rows as $r) {
            $line = [
                $r['department'], $r['category'], $r['code'], $r['name'], $r['active'] ? 'Yes' : 'No',
                $r['price'], $r['cost'], $r['costPct'] !== null ? $r['costPct'] / 100 : null, $r['margin'],
                $r['production'], $r['uom'], $r['batchCost'], count($r['lines']), $r['missing'],
                ucfirst($r['costSource']) . match ($r['costStatus'] ?? '') {
                    'partial' => ' (partial, not verified)', 'reference' => ' (reference, no recipe)', default => '',
                }, $this->flagText($r['flags']),
            ];
            if ($withSales) {
                array_push($line, $r['qty'], $r['net'], $r['avgPrice'], $r['cmUnit'], $r['cmTotal'], $r['mix'],
                    $r['class'] ? ItemEngineeringReport::CLASSES[$r['class']] : '', $r['quinosCost']);
            }
            $line[] = implode(', ', array_column(array_filter($r['modifiers'], fn ($g) => $g['pageId'] !== null), 'name'));
            if ($withSales) {
                array_push($line, $r['modCost'], $r['costPctWithMods'] !== null ? $r['costPctWithMods'] / 100 : null);
            }
            $data[] = $line;
        }

        return ['title' => 'Item Engineering', 'headers' => $headers, 'rows' => $data, 'formats' => $formats];
    }

    /** Each item's own recipe lines; sub-recipes are on their own sheet, once each. */
    private function recipeLinesSheet($rows): array
    {
        $data = [];
        foreach ($rows as $r) {
            foreach ($r['lines'] as $l) {
                $data[] = [$r['code'], $r['name'], ...$this->lineCells($l)];
            }
        }

        return [
            'title'   => 'Recipe lines',
            'headers' => ['Item code', 'Item', ...self::LINE_HEADERS],
            'rows'    => $data,
            'formats' => $this->lineFormats(2),
        ];
    }

    private function subRecipesSheet(array $subs): array
    {
        $data = [];
        foreach ($subs as $sr) {
            foreach ($sr['lines'] as $l) {
                $data[] = [$sr['code'], $sr['name'], $sr['production'], $sr['uom'], $sr['total'], $sr['portion'], ...$this->lineCells($l)];
            }
        }

        return [
            'title'   => 'Sub-recipes',
            'heading' => 'Sub-recipes: each one used by the listed items, with its own recipe per batch',
            'headers' => ['Sub-recipe code', 'Sub-recipe', 'Yield', 'Yield UOM', 'Batch cost', 'Cost / yield unit', ...self::LINE_HEADERS],
            'rows'    => $data,
            'formats' => [3 => '#,##0.###', 5 => '#,##0.00', 6 => '#,##0.00'] + $this->lineFormats(6),
        ];
    }

    private const LINE_HEADERS = ['Ingredient code', 'Ingredient', 'Recipe qty', 'Recipe UOM', 'Inventory qty', 'Inventory UOM',
        'Cost / inventory unit', 'Line cost (batch)', 'Share of cost', 'Cost source', 'Sub-recipe', 'Notes'];

    private function lineCells(array $l): array
    {
        return [
            $l['code'], $l['name'], $l['qty'], $l['recipeUom'], $l['invQty'], $l['uom'], $l['unitCost'], $l['cost'], $l['share'],
            ucfirst($l['source']), $l['subRecipe'] ? 'Yes' : 'No', $this->flagText($l['flags']),
        ];
    }

    /** Number formats of the line columns when $before columns precede them. */
    private function lineFormats(int $before): array
    {
        return [$before + 3 => '#,##0.####', $before + 5 => '#,##0.####', $before + 7 => '#,##0.00', $before + 8 => '#,##0.00', $before + 9 => '0.0%'];
    }

    /** Each modifier page used by the listed items, once, with its options. */
    private function modifiersSheet($rows): array
    {
        $pages = [];
        foreach ($rows as $r) {
            foreach ($r['modifiers'] as $g) {
                if ($g['pageId'] === null) {
                    continue;
                }
                $pages[$g['pageId']] ??= ['group' => $g, 'items' => 0];
                $pages[$g['pageId']]['items']++;
            }
        }
        uasort($pages, fn ($a, $b) => strcasecmp($a['group']['name'], $b['group']['name']));

        $data = [];
        foreach ($pages as $p) {
            $g = $p['group'];
            foreach ($g['options'] as $o) {
                $data[] = [
                    $g['name'], $g['forced'] ? 'Yes' : 'No', $g['active'] ? 'Yes' : 'No', $p['items'],
                    $o['code'], $o['name'], $o['active'] ? 'Yes' : 'No', $o['price'], $o['cost'],
                    $o['costPct'] !== null ? $o['costPct'] / 100 : null, ucfirst($o['source']), count($o['lines']),
                    implode(', ', $o['nested']), trim(($o['missing'] ? 'Missing cost' : '') . ($o['priceFallback'] ? ' Price 1 used' : '')),
                ];
            }
        }

        return [
            'title'   => 'Modifiers',
            'headers' => ['Modifier page', 'Forced', 'Page active', 'Used by items', 'Option code', 'Option', 'Active', 'Price', 'Cost',
                'Cost %', 'Cost source', 'Ingredients', 'Nested modifiers', 'Notes'],
            'rows'    => $data,
            'formats' => [4 => '0', 8 => '#,##0', 9 => '#,##0.00', 10 => '0.0%', 12 => '0'],
        ];
    }

    /** Options chosen with each item in the sales period (only those chosen). */
    private function modifiersChosenSheet($rows): array
    {
        $data = [];
        foreach ($rows as $r) {
            foreach ($r['modifiers'] as $g) {
                foreach ($g['options'] as $o) {
                    if (($o['sold'] ?? 0) <= 0) {
                        continue;
                    }
                    $data[] = [
                        $r['code'], $r['name'], $r['qty'], $g['name'], $o['code'], $o['name'], $o['sold'],
                        $r['qty'] > 0 ? $o['sold'] / $r['qty'] : null, $o['cost'], $o['sold'] * $o['cost'],
                    ];
                }
            }
        }

        return [
            'title'   => 'Modifiers chosen',
            'headers' => ['Item code', 'Item', 'Item qty sold', 'Modifier page', 'Option code', 'Option', 'Chosen', 'Chosen per item sold',
                'Cost / option', 'Cost of chosen'],
            'rows'    => $data,
            'formats' => [3 => '#,##0.##', 7 => '#,##0.##', 8 => '0.00', 9 => '#,##0.00', 10 => '#,##0'],
        ];
    }

    private function purchasingSheet($rows, array $window): array
    {
        $data = [];
        foreach ($rows as $r) {
            $data[] = [
                $r['department'], $r['category'], $r['code'], $r['name'], $r['active'] ? 'Yes' : 'No', $r['stocked'] ? 'Yes' : 'No',
                $r['purchaseUom'], $r['purchasePrice'], $r['purchaseToInv'], $r['uom'], $r['purchaseUnit'], $r['averageCost'],
                $r['avgVsPurchase'] !== null ? $r['avgVsPurchase'] / 100 : null, $r['recipeUom'], $r['invToRecipe'], $r['recipeUnitCost'],
                $r['purchases'], $r['invQty'], $r['spend'], $r['minPrice'], $r['maxPrice'], $r['avgPrice'],
                $r['lastDate'], $r['lastPrice'], $r['lastUom'], $r['lastUnit'], $r['lastSupplier'], $r['suppliers'],
                $r['change'] !== null ? $r['change'] / 100 : null, $r['usedIn'], $r['warningLevel'], $r['parLevel'],
            ];
        }

        return [
            'title'   => 'Purchasing items',
            'heading' => 'Purchasing items: purchases ' . $window[0]->toDateString() . ' to ' . $window[1]->toDateString(),
            'headers' => ['Department', 'Category', 'Code', 'Item', 'Active', 'Stocked', 'Purchase UOM', 'Purchase price',
                'Purchase → inventory', 'Inventory UOM', 'Purchase price / inv. unit', 'Average cost', 'Average vs purchase',
                'Recipe UOM', 'Inventory → recipe', 'Cost / recipe unit', 'Purchases', 'Qty (inv. units)', 'Spend',
                'Min price / inv. unit', 'Max price / inv. unit', 'Avg price / inv. unit', 'Last purchase', 'Last price',
                'Last UOM', 'Last price / inv. unit', 'Last supplier', 'Suppliers', 'Price change', 'Used in recipes',
                'Warning level', 'Par level'],
            'rows'    => $data,
            'formats' => [8 => '#,##0.00', 9 => '#,##0.###', 11 => '#,##0.00', 12 => '#,##0.00', 13 => '0.0%', 15 => '#,##0.###',
                16 => '#,##0.0000', 17 => '0', 18 => '#,##0.##', 19 => '#,##0', 20 => '#,##0.00', 21 => '#,##0.00', 22 => '#,##0.00',
                24 => '#,##0.00', 26 => '#,##0.00', 28 => '0', 29 => '0.0%', 30 => '0', 31 => '#,##0.##', 32 => '#,##0.##'],
        ];
    }

    private function flagText(array $flags): string
    {
        $labels = ItemEngineeringReport::FLAGS + [
            'no_conversion' => 'No inventory→recipe conversion',
            'no_cost'       => 'No cost',
            'cycle'         => 'Recipe loop',
            'price_fallback' => 'Price 1 used (no price at the chosen level)',
            'unknown_item'  => 'Unknown item',
            'incomplete_sub' => 'Sub-recipe cost incomplete',
            'invalid_qty'   => 'Invalid quantity',
            'depth_limit'   => 'Sub-recipe nesting limit',
        ];

        return implode('; ', array_map(fn ($k) => $labels[$k] ?? $k, $flags));
    }
}
