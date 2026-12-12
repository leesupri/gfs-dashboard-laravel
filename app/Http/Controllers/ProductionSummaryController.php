<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use App\Services\Reports\Production\ProductionFilters;
use App\Services\Reports\Production\ProductionLine;
use App\Services\Reports\Production\ProductionReport;
use Illuminate\Http\Request;

/**
 * Production Summary: production lines per item, inventory UOM and warehouse (the original grouping), with
 * produced and consumed quantities kept apart. "Net qty" is the original report's "Quantity" (the sum of
 * Quinos v_production_card, which nets output and ingredient consumption), kept so existing totals and the
 * scheduled e-mail stay comparable. Search matches item, code, category, UOM and warehouse, as before.
 * Read-only on Quinos (ProductionReport).
 *
 * Costs and values only for staff with the Production Detail permission (ProductionFilters::$costs); the
 * scheduled e-mail runs without a signed-in user and keeps the quantity-only file it always had.
 *
 * ?export=csv returns the Excel workbook (the parameter name is kept: ReportMailer and bookmarks use it).
 */
class ProductionSummaryController extends Controller
{
    public function index(Request $request, ProductionReport $report)
    {
        $f = ProductionFilters::fromRequest($request, 1, broadSearch: true);

        if (trim((string) $request->get('export', '')) === 'csv') {
            return $this->export($report, $f);
        }

        $rows = $report->summaryRows($f)->paginate(100)->withQueryString();
        $reconciliation = $f->costs ? $report->reconciliation($f) : null;

        return view('reports.production-summary', [
            'title'          => 'Production Summary Report',
            'f'              => $f,
            'rows'           => $rows,
            'totals'         => $report->totals($f),
            'categoryTotals' => $report->categoryTotals($f),
            'warehouses'     => $report->warehouseTotals($f),
            'reconciliation' => $reconciliation,
            'recStatus'      => $reconciliation ? self::status($reconciliation) : null,
            'options'        => $report->options(),
            'canDetail'      => $f->costs,
        ]);
    }

    public static function status(object $rec): array
    {
        return ProductionLine::reconciliation(
            $rec->output_value === null ? null : (float) $rec->output_value,
            $rec->input_cost === null ? null : (float) $rec->input_cost,
            (int) $rec->output_incomplete_lines,
            (int) $rec->ingredient_incomplete_lines,
            (int) ($rec->childless_outputs ?? 0),
        );
    }

    private const OUT = 'Output Value (recorded)';
    private const IN = 'Input Cost (current conversion)';
    private const PRODUCED = 'Produced Qty';
    private const CONSUMED = 'Consumed Qty';
    private const MONEY = '#,##0.00';
    private const COUNT = '#,##0';

    private function export(ProductionReport $report, ProductionFilters $f)
    {
        $t = $report->totals($f);
        $sheets = [
            $this->summarySheet($report, $f),
            $this->categorySheet($report->categoryTotals($f), $t, $f->costs),
            $this->warehouseSheet($report->warehouseTotals($f), $t, $f->costs),
        ];
        if ($f->costs) {
            $sheets[] = self::reconciliationSheet($report->reconciliation($f),
                'Whole production documents in the period (item, category, search and line filters do not apply)');
        }
        $sheets[] = $this->notesSheet($f, $t);

        return ExcelExport::downloadWorkbook('production-summary-' . now()->format('Ymd_His') . '.xlsx', $sheets, period: [$f->from(), $f->to()]);
    }

    /** The first six columns are the original export's, unchanged; the rest follow them. */
    private function summarySheet(ProductionReport $report, ProductionFilters $f): array
    {
        $costs = $f->costs;
        $headers = ['Category', 'Item Name', 'Item Code', 'Quantity', 'UOM', 'Warehouse', 'Department', self::PRODUCED, self::CONSUMED, 'Documents'];
        $headers = array_merge($headers, $costs ? [self::OUT, self::IN] : [], ['Lines With Warnings', 'Invalid Conversion Lines']);
        $rows = [];
        foreach ($report->summaryRows($f)->get() as $r) {
            $values = $costs ? [(int) $r->output_lines ? self::num($r->output_value) : null, (int) $r->ingredient_lines ? self::num($r->input_cost) : null] : [];
            $rows[] = array_merge([$r->category, $r->item_name, (string) $r->item_code, self::num($r->net_qty), $r->uom, $r->warehouse,
                $r->department, self::num($r->produced_qty), self::num($r->consumed_qty), (int) $r->documents],
                $values, [(int) $r->warning_lines, (int) $r->invalid_conversion_lines]);
        }
        $formats = $costs ? [10 => self::COUNT, 11 => self::MONEY, 12 => self::MONEY, 13 => self::COUNT, 14 => self::COUNT]
            : [10 => self::COUNT, 11 => self::COUNT, 12 => self::COUNT];

        return ['title' => 'Production Summary', 'headers' => $headers, 'rows' => $rows, 'formats' => $formats];
    }

    /** Quantities per category and UOM; values per category, as subtotals (quantities never added across UOMs). */
    private function categorySheet(array $categories, object $t, bool $costs): array
    {
        $rows = [];
        $emphasis = [];
        foreach ($categories as $cat => $ct) {
            $name = $cat !== '' ? $cat : 'Uncategorized';
            foreach ($ct['uoms'] as $uom => $q) {
                $rows[] = [$name, $uom !== '' ? $uom : '—', self::num($q['produced']), self::num($q['consumed'])];
            }
            if ($costs) {
                $emphasis[count($rows)] = 'subtotal';
                $rows[] = [$name . ' — total', 'values only', null, null, self::num($ct['output_value']), self::num($ct['input_cost'])];
            }
        }
        if ($costs) {
            $emphasis[count($rows)] = 'total';
            $rows[] = ['All categories', 'values only', null, null, self::num($t->output_value), self::num($t->input_cost)];
        }
        $headers = array_merge(['Category', 'UOM', self::PRODUCED, self::CONSUMED], $costs ? [self::OUT, self::IN] : []);

        return ['title' => 'By category & UOM', 'headers' => $headers, 'rows' => $rows, 'emphasis' => $emphasis,
            'formats' => $costs ? [5 => self::MONEY, 6 => self::MONEY] : []];
    }

    private function warehouseSheet($warehouses, object $t, bool $costs): array
    {
        $rows = [];
        foreach ($warehouses as $w) {
            $rows[] = array_merge([$w->warehouse ?: '(no warehouse)', (int) $w->documents],
                $costs ? [self::num($w->output_value), self::num($w->input_cost)] : []);
        }
        $emphasis = [count($rows) => 'total'];
        $rows[] = array_merge(['All warehouses', (int) $t->documents], $costs ? [self::num($t->output_value), self::num($t->input_cost)] : []);

        return ['title' => 'By warehouse', 'headers' => array_merge(['Warehouse', 'Documents'], $costs ? [self::OUT, self::IN] : []),
            'rows' => $rows, 'emphasis' => $emphasis, 'formats' => [2 => self::COUNT, 3 => self::MONEY, 4 => self::MONEY]];
    }

    private function notesSheet(ProductionFilters $f, object $t): array
    {
        $notes = [
            ['Quantity', 'Net inventory quantity: output minus ingredient consumption (the original report\'s figure)'],
            ['Quantities', 'Inventory UOM, using each item\'s current inventory-to-recipe conversion; never added across UOMs'],
            ['Empty cells', 'Not calculable (for example an invalid conversion), never zero'],
            ['Filters', http_build_query($f->query()) ?: 'none'],
            ['Documents in filter', (int) $t->documents],
        ];
        if ($f->costs) {
            $notes[] = [self::OUT, 'Output quantity x the unit cost Quinos recorded on the production'];
            $notes[] = [self::IN, 'Ingredient recipe quantity / current conversion x recorded inventory unit cost: an estimate when a conversion changed since'];
        }

        return ['title' => 'Notes', 'headers' => ['Item', 'Value'], 'rows' => $notes, 'table' => false, 'rowFormats' => [4 => self::COUNT]];
    }

    /**
     * Reconciliation as a key / value sheet, with the completeness of each total. $rec carries output_value,
     * input_cost and the ProductionReport COMPLETENESS counts (Production Card builds the same fields).
     */
    public static function reconciliationSheet(object $rec, string $scope): array
    {
        $s = self::status($rec);

        return ['title' => 'Reconciliation', 'headers' => ['Item', 'Value'], 'table' => false, 'formats' => [2 => self::MONEY],
            'rowFormats' => [7 => self::COUNT, 8 => self::COUNT, 9 => self::COUNT, 10 => self::COUNT], 'rows' => [
            ['Scope', $scope],
            ['Output value (recorded)', self::num($rec->output_value)],
            ['Output total complete', $s['outputComplete'] ? 'Yes' : 'No'],
            ['Ingredient cost (recalculated, current conversions)', self::num($rec->input_cost)],
            ['Ingredient total complete', $s['ingredientComplete'] ? 'Yes' : 'No'],
            ['Difference (output - ingredients)', $s['status'] === 'incomplete' || $s['difference'] === null ? 'not comparable: a total is incomplete or missing' : $s['difference']],
            ['Result', $s['message']],
            ['Invalid conversion lines', (int) $rec->uncosted_lines],
            ['Lines without a usable recorded cost', (int) $rec->missing_cost_lines],
            ['Estimated cost lines (current conversion)', (int) $rec->estimated_lines],
            ['Product lines without ingredient lines', (int) ($rec->childless_outputs ?? 0)],
        ]];
    }

    private static function num($v): ?float
    {
        return $v === null ? null : (float) $v;
    }
}
