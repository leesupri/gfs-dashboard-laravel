<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use App\Services\Reports\Production\ProductionFilters;
use App\Services\Reports\Production\ProductionLine;
use App\Services\Reports\Production\ProductionReport;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Production Card: the list of Quinos production documents, one document's card and its Excel workbook.
 * Read-only on Quinos.
 *
 * The list defaults to the last 30 days (it used to read the whole production history when no dates were
 * given); any range up to ProductionFilters::MAX_DAYS can be chosen. Searching no longer changes the line
 * and product counts of the documents found.
 *
 * Staff who may not see today yet (RestrictTodayReport) cannot open a card dated today by its number: not
 * on the page, in print or in Excel (403). Costs and values only with the Production Detail permission.
 */
class ProductionCardController extends Controller
{
    private const LOCKED = 'Today\'s production is not available until the day is closed.';
    private const MONEY = '#,##0.00';

    public function index(Request $request, ProductionReport $report)
    {
        $f = ProductionFilters::fromRequest($request, 30);
        $rows = $report->documents($f)->paginate(50)->withQueryString();
        $names = $report->productNames($rows->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all());
        $rows->getCollection()->each(fn ($r) => $r->products = $names[(int) $r->id] ?? '');

        return view('reports.production-card-index', [
            'title'   => 'Production Card List',
            'f'       => $f,
            'rows'    => $rows,
            'start'   => $f->start,
            'end'     => $f->end,
            'q'       => $f->q,
            'options' => $report->options(),
        ]);
    }

    public function show($id, ProductionReport $report)
    {
        $card = $this->card((int) $id, $report);

        return view('reports.production-card', [
            'title'          => 'Production Card',
            'header'         => $card['header'],
            'products'       => $card['products'],
            'outputValue'    => $card['totals']->output_value,
            'ingredientCost' => $card['totals']->input_cost,
            'uncosted'       => $card['totals']->uncosted_lines,
            'missingCost'    => $card['totals']->missing_cost_lines,
            'status'         => ProductionSummaryController::status($card['totals']),
            'costs'          => ProductionFilters::costsForCurrentUser(),
        ]);
    }

    /** One card as an Excel workbook: the document, every line grouped by product, and (with costs) the reconciliation. */
    public function export($id, ProductionReport $report)
    {
        $card = $this->card((int) $id, $report);
        $costs = ProductionFilters::costsForCurrentUser();
        $h = $card['header'];
        $date = $h->date ? Carbon::parse($h->date) : null;

        $sheets = [$this->documentSheet($card, $costs), $this->lineSheet($card, $costs)];
        if ($costs) {
            $sheets[] = ProductionSummaryController::reconciliationSheet($card['totals'], 'Production card #' . $h->id . ' (all its lines)');
        }

        return ExcelExport::downloadWorkbook('production-card-' . $h->id . '.xlsx', $sheets, period: $date ? [$date, $date] : null);
    }

    private function documentSheet(array $card, bool $costs): array
    {
        $h = $card['header'];
        $t = $card['totals'];
        $rows = [
            ['Document ID', (int) $h->id],
            ['Production date', $h->date ? Carbon::parse($h->date) : null],
            ['Warehouse', $h->warehouse],
            ['Saved by', $h->savedBy],
            ['Notes', $h->notes],
            ['Products', count(array_filter($card['products'], fn ($p) => $p['line'] !== null))],
            ['Ingredient lines', (int) $t->ingredient_lines],
            ['Quantities', 'Stored in each item\'s recipe UOM (consumption stored negative); inventory quantities use the item\'s current conversion.'],
        ];
        if ($costs) {
            $rows[] = ['Costs', 'Output unit cost per recipe unit and ingredient unit cost per inventory unit, both as recorded at the time.'
                . ' Ingredient extended cost = consumed recipe qty / current conversion x recorded unit cost: an estimate.'];
        }
        $rows[] = ['Empty cells', 'Not calculable (for example an invalid conversion), never zero.'];

        return ['title' => 'Production Card', 'heading' => 'Production Card #' . $h->id, 'headers' => ['Item', 'Value'],
            'rows' => $rows, 'table' => false, 'rowFormats' => [0 => '0', 5 => '#,##0', 6 => '#,##0']];
    }

    /** Each product line followed by its ingredient lines and (with costs) an ingredient subtotal. */
    private function lineSheet(array $card, bool $costs): array
    {
        $headers = ['Product Code', 'Product', 'Line Type', 'Item Code', 'Item Name', 'Category', 'Stored Qty', 'Recipe UOM',
            'Produced / Consumed Qty', 'Inventory Qty', 'Inventory UOM'];
        if ($costs) {
            array_push($headers, 'Unit Cost (recorded)', 'Unit Cost Basis', 'Extended Cost', 'Extended Cost Basis');
        }
        $headers[] = 'Warnings';

        $rows = [];
        $emphasis = [];
        foreach ($card['products'] as $p) {
            $out = $p['line']['row'] ?? null;
            $pcode = $out ? (string) ($out->code ?? '') : '';
            $pname = $out ? ($out->name ?? 'Item not found') : 'Ingredient lines without a product line';
            // The product's own checks go with its output line (or its first line when it has none).
            $checks = $costs ? $p['checks'] : array_values(array_filter($p['checks'], fn ($c) => !str_contains($c, 'cost') && !str_contains($c, 'value')));
            if ($p['line']) {
                $emphasis[count($rows)] = 'heading';
                $rows[] = $this->lineRow($pcode, $pname, $p['line'], $costs, $checks);
                $checks = [];
            }
            foreach ($p['ingredients'] as $l) {
                $rows[] = $this->lineRow($pcode, $pname, $l, $costs, $checks);
                $checks = [];
            }
            if ($costs && $p['ingredients']) {
                $emphasis[count($rows)] = 'subtotal';
                $s = $p['status'];
                $rows[] = array_merge([$pcode, $pname, 'Ingredient cost' . ($s['ingredientComplete'] ? '' : ' (incomplete)')],
                    array_fill(0, 10, null), [$p['ingredient_cost'], null, $s['message']]);
            }
        }
        // Quantities: automatic, with the decimals they need (up to 3); unit cost 3 decimals, extended cost 2.
        $formats = $costs ? [12 => '#,##0.000', 14 => self::MONEY] : [];

        return ['title' => 'Lines', 'heading' => 'Production Card #' . $card['header']->id . ': lines',
            'headers' => $headers, 'rows' => $rows, 'emphasis' => $emphasis, 'formats' => $formats];
    }

    private function lineRow(string $pcode, string $pname, array $l, bool $costs, array $checks = []): array
    {
        $r = $l['row'];
        $e = $l['eval'];
        // Without the cost permission the cost flags are not shown either.
        $flags = $costs ? $e['flags'] : array_diff($e['flags'], ['zero_cost', 'negative_cost']);
        $row = [$pcode, $pname, $e['type'] === ProductionLine::OUTPUT ? 'Output' : 'Ingredient', (string) ($r->code ?? ''),
            $r->name ?? 'Item not found', $r->category, $e['quantity'], $r->recipe_uom, $e['readable'], $e['inventory_quantity'], $r->uom];
        if ($costs) {
            $basis = $e['estimated'] ? 'Estimate (current conversion)' : 'Recorded';
            array_push($row, $e['unit_cost'], $e['cost_basis'], $e['extended'], $e['extended'] === null ? 'Not calculable (invalid conversion)' : $basis);
        }
        $row[] = implode('; ', array_merge($checks, ProductionLine::flagLabels($flags)));

        return $row;
    }

    /**
     * The card with totals in the same shape as ProductionReport::reconciliation(), so the page, the workbook
     * and the Summary share one status rule. 404 when it does not exist, 403 when it is today's and today is
     * locked for this user.
     */
    private function card(int $id, ProductionReport $report): array
    {
        $card = $report->document($id, ProductionFilters::lockedFromForCurrentUser());
        if ($card === null) {
            abort(404, 'Production card not found.');
        }
        if (isset($card['locked'])) {
            abort(403, self::LOCKED);
        }

        $t = (object) ['output_value' => null, 'input_cost' => null, 'uncosted_lines' => 0, 'missing_cost_lines' => 0,
            'estimated_lines' => 0, 'output_incomplete_lines' => 0, 'ingredient_incomplete_lines' => 0, 'ingredient_lines' => 0,
            'childless_outputs' => 0];
        foreach ($card['products'] as $p) {
            if ($p['line'] === null) {
                $t->output_incomplete_lines++;      // ingredients whose product line is not in this document
            } else {
                self::addOutput($t, $p['line']['eval']);
            }
            if ($p['ingredients'] === [] && $p['line'] !== null) {
                $t->childless_outputs++;            // a product with no ingredient lines: nothing to compare with
            }
            foreach ($p['ingredients'] as $ing) {
                self::addIngredient($t, $ing['eval']);
            }
        }

        return $card + ['totals' => $t];
    }

    private static function addOutput(object $t, array $e): void
    {
        $t->output_value = ($t->output_value ?? 0.0) + $e['extended'];
        if (ProductionLine::lacksCost($e)) {
            $t->missing_cost_lines++;
            $t->output_incomplete_lines++;
        }
    }

    private static function addIngredient(object $t, array $e): void
    {
        $t->ingredient_lines++;
        $missing = ProductionLine::lacksCost($e);
        $t->missing_cost_lines += $missing ? 1 : 0;
        if ($e['extended'] === null) {
            $t->uncosted_lines++;
        } else {
            $t->input_cost = ($t->input_cost ?? 0.0) + $e['extended'];
            $t->estimated_lines++;
        }
        if ($e['quantity'] != 0.0 && ($missing || $e['extended'] === null)) {
            $t->ingredient_incomplete_lines++;
        }
    }
}
