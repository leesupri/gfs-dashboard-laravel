<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use App\Services\Reports\Production\ProductionFilters;
use App\Services\Reports\Production\ProductionLine;
use App\Services\Reports\Production\ProductionReport;
use Illuminate\Http\Request;

/**
 * Production Detail (production history): every Quinos production line, searchable, with the recorded unit
 * cost and the cost basis of each line. Completed production only: Quinos has no production-order table, so
 * nothing here is a backlog. Permission: reports.productionDetail (it also shows costs on Summary and Card).
 *
 * The Excel file uses exactly the page's filters, in the page's order, read with one query (so lines added
 * while it is built can neither repeat nor shift rows). It is built in memory, so it is limited to MAX_XLSX
 * lines; above that the user is asked to narrow the filters and nothing is cut off. ?format=csv (an earlier
 * build's parameter) returns the same Excel file.
 */
class ProductionDetailController extends Controller
{
    /**
     * Measured on the dev PC (PHP 8.5, 21 columns): 5 000 lines 5.7 s / 93 MB, 10 000 lines 11.5 s / 153 MB,
     * 20 000 lines 23.4 s / 291 MB. Time grows linearly and PHP-FPM stops a request at 30 s by default, so the
     * limit keeps a wide margin for a slower server.
     */
    public const MAX_XLSX = 10000;

    public const COLUMNS = ['Production Date', 'Document ID', 'Line Type', 'Item Code', 'Item Name', 'Product Code', 'Product Name',
        'Quantity (signed, recipe UOM)', 'Recipe UOM', 'Produced / Consumed Qty', 'Inventory Qty', 'Inventory UOM',
        'Unit Cost (recorded)', 'Cost Unit Basis', 'Extended Cost', 'Extended Cost Basis', 'Warehouse', 'Category',
        'Department', 'Saved By', 'Warnings'];

    private const MONEY = '#,##0.00';
    private const COUNT = '#,##0';

    public function index(Request $request, ProductionReport $report)
    {
        $f = ProductionFilters::fromRequest($request, 7);
        $paginator = $report->orderLines($report->lineColumns($report->lines($f)))->paginate(100)->withQueryString();
        $lines = collect($paginator->items())->map(fn ($r) => ['row' => $r, 'eval' => self::evaluate($r)]);
        $reconciliation = $report->reconciliation($f);

        return view('reports.production-detail', [
            'title'          => 'Production Detail',
            'f'              => $f,
            'paginator'      => $paginator,
            'lines'          => $lines,
            'totals'         => $report->totals($f),
            'reconciliation' => $reconciliation,
            'recStatus'      => ProductionSummaryController::status($reconciliation),
            'options'        => $report->options(),
        ]);
    }

    public function export(Request $request, ProductionReport $report)
    {
        $f = ProductionFilters::fromRequest($request, 7);
        $totals = $report->totals($f);
        if ((int) $totals->line_count > self::MAX_XLSX) {
            return redirect()->route('reports.productionDetail', $f->query())->with('export_error',
                'The Excel file is limited to ' . number_format(self::MAX_XLSX, 0, ',', '.') . ' lines and these filters match '
                . number_format((int) $totals->line_count, 0, ',', '.') . '. Nothing was exported: choose a shorter period'
                . ' (for example one month at a time) or narrow the filters.');
        }

        $rows = [];
        foreach ($report->orderLines($report->lineColumns($report->lines($f)))->cursor() as $r) {
            $rows[] = self::exportRow($r, self::evaluate($r));
        }
        if (count($rows) !== (int) $totals->line_count) {
            // Lines were added or removed between the count and the read: say so rather than hand out a file
            // whose totals do not match its rows.
            return redirect()->route('reports.productionDetail', $f->query())->with('export_error',
                'Production lines changed while the file was being built. Please export again.');
        }

        $rec = $report->reconciliation($f);

        return ExcelExport::downloadWorkbook('production-detail-' . now()->format('Ymd_His') . '.xlsx', [
            ['title' => 'Production Detail', 'headers' => self::COLUMNS, 'rows' => $rows, 'formats' => [13 => '#,##0.000', 15 => self::MONEY]],
            self::totalsSheet($f, $totals),
            ProductionSummaryController::reconciliationSheet($rec,
                'Whole production documents in the period (item, category, search and line filters do not apply)'),
        ], period: $f->doc ? null : [$f->from(), $f->to()]);
    }

    private static function totalsSheet(ProductionFilters $f, object $t): array
    {
        $n = fn ($v) => $v === null ? null : (float) $v;
        $rows = [
            ['Lines', (int) $t->line_count],
            ['Documents', (int) $t->documents],
            ['Output lines', (int) $t->output_lines],
            ['Ingredient lines', (int) $t->ingredient_lines],
            ['Lines with warnings', (int) $t->warning_lines],
            ['Invalid conversion lines (ingredient cost not calculable)', (int) $t->uncosted_lines],
            ['Lines without a usable recorded cost', (int) $t->missing_cost_lines],
            ['Estimated cost lines (current conversion)', (int) $t->estimated_lines],
            ['Output value (recorded), these lines', $n($t->output_value)],
            ['Output total complete', (int) $t->output_incomplete_lines === 0 ? 'Yes' : 'No'],
            ['Ingredient cost (current conversion), these lines', $n($t->input_cost)],
            ['Ingredient total complete', (int) $t->ingredient_incomplete_lines === 0 ? 'Yes' : 'No'],
            ['Filters', http_build_query($f->query()) ?: 'none'],
            ['Quantities', 'Line quantities are in the item\'s recipe UOM as Quinos stores them; consumption is negative'],
            ['Unit cost basis', 'Output lines: per recipe unit. Ingredient lines: per inventory unit (recorded at the time)'],
            ['Estimates', 'Inventory quantities and ingredient cost use the item\'s current conversion: Quinos stores none with the transaction'],
            ['Empty cells', 'Not calculable (for example an invalid conversion), never zero'],
        ];

        return ['title' => 'Totals', 'headers' => ['Item', 'Value'], 'rows' => $rows, 'table' => false,
            'formats' => [2 => self::MONEY], 'rowFormats' => array_fill(0, 8, self::COUNT)];
    }

    /** @return array ProductionLine::evaluate() of a detail row */
    public static function evaluate(object $r): array
    {
        return ProductionLine::evaluate([
            'parent_id'   => $r->parent_id,
            'quantity'    => $r->quantity,
            'unit_cost'   => $r->unit_cost,
            'conversion'  => $r->conversion,
            'item_exists' => $r->item_exists !== null,
        ]);
    }

    /** One export row: real numbers (empty when not calculable, never 0), the date as an Excel date, codes as text. */
    public static function exportRow(object $r, array $e): array
    {
        $basis = $e['estimated'] ? 'Estimate (current conversion)' : 'Recorded';

        return [
            $r->date,
            (string) $r->production_id,
            $e['type'] === ProductionLine::OUTPUT ? 'Output' : 'Ingredient',
            (string) $r->item_code,
            $r->item_name,
            (string) $r->product_code,
            $r->product_name,
            $e['quantity'],
            $r->recipe_uom,
            $e['readable'],
            $e['inventory_quantity'],
            $r->uom,
            $e['unit_cost'],
            $e['cost_basis'],
            $e['extended'],
            $e['extended'] === null ? 'Not calculable' : $basis,
            $r->warehouse,
            $r->category,
            $r->department,
            $r->saved_by,
            implode('; ', ProductionLine::flagLabels($e['flags'])),
        ];
    }
}
