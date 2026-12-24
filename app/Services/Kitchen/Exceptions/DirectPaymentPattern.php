<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CategorySnapshot;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceOrder;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6D reliability: the accepted direct-payment pattern (business clarification on bill 186154, 25 Dec 2026).
 *
 * At some counters (Gelato) the cashier may take payment directly without a separate Send Order. Quinos then writes no
 * kitchen record for the item, and the integrity check reports it as a missing kitchen record, correctly: the record is
 * missing. This class says, at read time, whether a missing-record finding is CONSISTENT with that accepted practice:
 *
 *  1. the finding is TXN_EXPECTED_NOT_OBSERVED or TXN_PROBABLE_NOT_OBSERVED and names its sales line;
 *  2. the item's category at the time (its routing snapshot) is configured (kitchen.exceptions.direct_payment_category_ids);
 *  3. the bill was observed closed;
 *  4. no kitchen send is recorded on the bill at or after the time the item was keyed.
 *
 * It is an annotation (evidence class inferred), never a resolution: the finding keeps its code, status and evidence,
 * nothing is stored, nothing is excluded from a count, and it is not a printer failure. A modifier line such as "T.Skip"
 * is not evidence of anything here: only the four conditions above are used.
 */
final class DirectPaymentPattern
{
    public const CODES = ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED'];

    public const LABEL = 'Consistent with accepted direct payment';

    public const HINT = 'The cashier may take payment for this category without a separate Send Order (accepted practice). Not a confirmed printer or technical failure; the finding stays open for investigation.';

    /**
     * @param iterable<ExceptionCase|object> $exceptions rows with id, code, quinos_sales_id and details (array or JSON)
     * @return array<int, array{label: string, evidence: string, summary: string, category: string, keyed_at: string}> exception id => annotation (only matching ones)
     */
    public function assess(iterable $exceptions): array
    {
        $categories = array_map('intval', (array) config('kitchen.exceptions.direct_payment_category_ids', []));
        if ($categories === []) {
            return [];
        }
        $want = [];
        foreach ($exceptions as $e) {
            $d = is_array($e->details) ? $e->details : (json_decode((string) $e->details, true) ?: []);
            if (in_array((string) $e->code, self::CODES, true) && isset($d['sales_line']) && (int) $e->quinos_sales_id > 0) {
                $want[(int) $e->id] = ['line' => (int) $d['sales_line'], 'bill' => (int) $e->quinos_sales_id];
            }
        }
        if ($want === []) {
            return [];
        }
        $lines = SalesLineSnapshot::query()->from('kitchen_sales_line_snapshots as s')
            ->leftJoin('kitchen_item_routing_snapshots as r', 'r.id', '=', 's.routing_snapshot_id')
            ->whereIn('s.quinos_sales_line_id', array_unique(array_column($want, 'line')))
            ->get(['s.quinos_sales_line_id', 's.source_created_at', 'r.category_id'])->keyBy(fn ($l) => (int) $l->quinos_sales_line_id);
        $bills = array_unique(array_column($want, 'bill'));
        $closed = BillSnapshot::query()->whereIn('quinos_sales_id', $bills)->where('closed', 1)->pluck('quinos_sales_id')->map(fn ($b) => (int) $b)->flip();
        $lastSend = SourceOrder::query()->whereIn('quinos_sales_id_at_send', $bills)->groupBy('quinos_sales_id_at_send')
            ->select('quinos_sales_id_at_send', DB::raw('MAX(source_created_at) as last_send'))->pluck('last_send', 'quinos_sales_id_at_send');
        $names = CategorySnapshot::currentNames();
        $out = [];
        foreach ($want as $id => $w) {
            $l = $lines[$w['line']] ?? null;
            $keyed = $l?->source_created_at?->format('Y-m-d H:i:s');
            $last = $lastSend[$w['bill']] ?? null;
            $last = $last === null ? null : substr((string) $last, 0, 19);
            if ($l === null || $keyed === null || $l->category_id === null || ! in_array((int) $l->category_id, $categories, true)
                || ! isset($closed[$w['bill']]) || ($last !== null && $last >= $keyed)) {
                continue;
            }
            $cat = CategorySnapshot::label((int) $l->category_id, $names);
            $out[$id] = ['label' => self::LABEL, 'evidence' => 'inferred', 'category' => $cat, 'keyed_at' => $keyed,
                'summary' => sprintf('Category %s is configured as accepted direct payment. The item was keyed at %s; %s; the bill was closed. '
                    . 'This matches the accepted practice of taking payment without a separate Send Order. It does not establish the cause, is not a confirmed printer failure, and does not resolve the finding.',
                    $cat, $keyed, $last === null ? 'no kitchen send is recorded on the bill' : 'the last kitchen send on the bill was at ' . $last . ', before it')];
        }

        return $out;
    }
}
