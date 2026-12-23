<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use Illuminate\Support\Collection;

/**
 * What the collected Quinos evidence says about kitchen lines now (phase4-implementation.md, 4-5).
 * Application database only (local snapshots); batch-loaded, a fixed number of queries for any number
 * of lines.
 *
 * Active quantity: the linked sales line's quantity - voidQuantity, never more than was sent, and 0 for
 * a voided bill. The negative kitchen line and the negative sales line that Quinos adds on a void are
 * evidence only and are never subtracted again, so one cancellation is never counted twice
 * (workflow-and-statuses.md, 4.1). Without a sales-line link the quantity stays as sent and voids
 * cannot be seen.
 *
 * Identity after bill movements (quinos-integration.md, 5):
 *  - reliable   the same sales line (same Quinos id) now belongs to another bill: a full transfer, or
 *               a merge that kept the line. Its work item and progress stay as they are.
 *  - uncertain  the sales line disappeared from the bill, or moved to another bill while the kitchen
 *               line was matched to it only weakly, so the transfer cannot be attributed with certainty.
 *  - weak       no movement, but the kitchen line was matched only weakly (pass 3, by table): shown,
 *               never a review by itself; a void on such a line is an uncertain cancellation.
 * A quantity that falls without a recorded void (partial transfer, split or edit) is judged against
 * the previous reconciliation (WorkItemReconciler), never from one snapshot.
 */
final class SourceEvidence
{
    /**
     * @param Collection<int, SourceLine> $lines keyed by id
     * @return array<int, array<string, mixed>> source line id => evidence
     */
    public static function forLines(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }
        $links = LineLink::query()->whereIn('source_line_id', $lines->keys())->where('state', '!=', 'rejected')->where('link_kind', 'item')
            ->get(['source_line_id', 'sales_line_snapshot_id', 'confidence'])->keyBy('source_line_id');
        $sales = SalesLineSnapshot::query()->whereIn('id', $links->pluck('sales_line_snapshot_id')->unique())->get()->keyBy('id');
        $orderBills = SourceOrder::query()->whereIn('id', $lines->pluck('source_order_id')->filter()->unique())->pluck('quinos_sales_id_at_send', 'id');
        $billIds = $sales->pluck('quinos_sales_id')->merge($sales->pluck('quinos_sales_id_first_seen'))->merge($orderBills->values())->filter()->unique();
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $billIds)->get(['quinos_sales_id', 'table_name', 'void_check', 'void_reason', 'closed'])->keyBy('quinos_sales_id');

        $out = [];
        foreach ($lines as $l) {
            $link = $links->get($l->id);
            $s = $link ? $sales->get($link->sales_line_snapshot_id) : null;
            $billAtSend = (int) ($orderBills[$l->source_order_id] ?? 0);
            $out[$l->id] = self::one($l, $s, $link?->confidence, $bills, $billAtSend);
        }

        return $out;
    }

    /**
     * The active quantity rule on plain values, the one rule behind one() and the kitchen analytics (which reads rows,
     * not models): 0 for a voided bill; as sent without a sales-line link; otherwise the sales line's quantity less its
     * void quantity, never below 0 and never more than was sent.
     */
    public static function activeQuantity(float $sent, ?float $salesQuantity, ?float $salesVoid, bool $billVoid): float
    {
        return match (true) {
            $billVoid => 0.0,
            $salesQuantity === null => $sent,
            default => Quantity::of(min($sent, max(0.0, $salesQuantity - (float) $salesVoid))),
        };
    }

    /**
     * Movement state of a kitchen line's sales line (the identity rules above), on plain values:
     * none, uncertain (removed, or moved with a weak link), reliable (moved, same line, firm link) or weak (not moved, weak link).
     */
    public static function movedState(bool $linked, ?string $presence, ?int $billNow, ?int $billFirstSeen, ?string $confidence): string
    {
        return match (true) {
            ! $linked => 'none',
            $presence === 'removed' => 'uncertain',
            $billFirstSeen !== null && $billNow !== $billFirstSeen => $confidence === 'high' || $confidence === 'medium' ? 'reliable' : 'uncertain',
            $confidence === 'low' => 'weak',
            default => 'none',
        };
    }

    /** @param Collection<int|string, BillSnapshot> $bills keyed by Quinos bill id */
    public static function one(SourceLine $l, ?SalesLineSnapshot $s, ?string $confidence, Collection $bills, int $billAtSend): array
    {
        $sent = Quantity::of((float) $l->quantity_sent);
        $billNow = $s?->quinos_sales_id ? (int) $s->quinos_sales_id : $billAtSend;
        $bill = $bills->get($billNow) ?? $bills->get($billAtSend);
        $void = MonitorFeed::voidState($l, $s, $bill, $s !== null);

        $active = self::activeQuantity($sent, $s === null ? null : (float) $s->quantity, $s === null ? null : (float) $s->void_quantity, $void['state'] === 'bill_void');
        $state = self::movedState($s !== null, $s?->presence, $s === null ? null : (int) $s->quinos_sales_id,
            $s?->quinos_sales_id_first_seen === null ? null : (int) $s->quinos_sales_id_first_seen, $confidence);

        $moved = ['state' => 'none', 'note' => null, 'bill' => $billNow ?: null, 'table' => $bill?->table_name];
        if ($state === 'uncertain' && $s->presence === 'removed') {
            $moved = ['state' => 'uncertain', 'note' => 'The sales line is no longer on the bill in Quinos (removed, merged or split): which bill it belongs to now cannot be told.',
                'bill' => $billNow ?: null, 'table' => $bill?->table_name];
        } elseif ($state === 'reliable' || $state === 'uncertain') {
            $reliable = $state === 'reliable';
            $table = trim((string) ($bills->get((int) $s->quinos_sales_id)?->table_name ?? ''));
            $moved = ['state' => $reliable ? 'reliable' : 'uncertain', 'bill' => (int) $s->quinos_sales_id, 'table' => $table !== '' ? $table : null,
                'note' => $reliable
                    ? sprintf('The same sales line moved from bill %d to bill %d%s (transfer or merge). Same item, same Quinos line: progress stays with it.',
                        (int) $s->quinos_sales_id_first_seen, (int) $s->quinos_sales_id, $table !== '' ? " ({$table})" : '')
                    : sprintf('The sales line moved from bill %d to bill %d, and this kitchen line was matched to it only by table: identity uncertain.',
                        (int) $s->quinos_sales_id_first_seen, (int) $s->quinos_sales_id)];
        } elseif ($state === 'weak') {
            // Not a movement: the link was weak from the start. Voids on it are recorded as uncertain cancellations.
            $moved = ['state' => 'weak', 'note' => 'This kitchen line was matched to its sales line only by table and time (low confidence): cancellations cannot be attributed with certainty.',
                'bill' => $billNow ?: null, 'table' => $bill?->table_name];
        }

        return [
            'void' => $void,
            'sent' => $sent,
            'active' => $active,
            'quantity' => $s === null ? null : Quantity::of((float) $s->quantity),
            'void_quantity' => $s === null ? null : Quantity::of((float) $s->void_quantity),
            'linked' => $s !== null,
            'confidence' => $confidence,
            'confirmed' => $s !== null && $confidence !== 'low',   // voids attributable with certainty
            'moved' => $moved,
            'bill_void' => $void['state'] === 'bill_void',
            'void_reason' => $void['reason'] ?? null,
        ];
    }
}
