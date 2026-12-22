<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\WorkItem;

/**
 * ONE readiness calculation for a station work item, shared by the station screens (MonitorFeed),
 * the station actions (Preparation) and the Expo (Coordination), so a station and the Expo can never
 * disagree about the same item (phase6a-implementation.md, section 16.1). Pure: it reads the item and
 * its source quantities and changes nothing.
 *
 * It keeps apart what used to be one "ready":
 *  - quantity_reached          the recorded ready portions cover the quantity still required;
 *  - confirmation_outstanding  ...but the station has not completed the item (a reduction after part was
 *                              ready). The station confirms it ("Confirm ready"); nothing closes it for them;
 *  - cancel_ack_outstanding    a cancellation reached the station after work began and is not confirmed;
 *  - ready_for_release         the station completed the item and every required portion is ready;
 *  - under_review              routing unknown, a source review, an uncertain bill movement, or a record that
 *                              contradicts itself (every portion ready on an open item with no reduction).
 *
 * Recorded progress is never reduced: when Quinos lowers the quantity after preparation, the extra
 * portions stay on record and are reported as `excess`, not erased.
 */
final class Readiness
{
    public const LABELS = [
        'cancel_ack_outstanding' => 'Cancellation acknowledgement outstanding',
        'under_review' => 'Under supervisor review',
        'inconsistent' => 'Every portion recorded ready, item still open with no quantity change: supervisor review',
        'cancelled' => 'Cancelled',
        'pending' => 'Not acknowledged yet',
        'acknowledged_only' => 'Acknowledged (preparation not tracked)',
        'acknowledged' => 'Acknowledged',
        'preparing' => 'Preparing',
        'partial' => 'Partly ready',
        'more_required' => 'More portions required since it was ready',
        'quantity_reached' => 'Required quantity reached: station confirmation outstanding',
        'ready' => 'Ready for release',
    ];

    /**
     * @param float $active the quantity still required (sent minus cancellations seen in Quinos)
     * @param float $sent the quantity sent to the kitchen
     * @param bool $tracked preparation is tracked for this item (its recorded workflow mode, or work already started)
     * @param bool $sourceUncertain the item's bill movement could not be followed reliably
     * @return array{phase: string, label: string, required: float, ready: float, recorded_ready: float, excess: float,
     *     quantity_reached: bool, confirmation_outstanding: bool, cancel_ack_outstanding: bool, under_review: bool, ready_for_release: bool, reduced: bool}
     */
    public static function of(WorkItem $w, float $active, float $sent, bool $tracked, bool $sourceUncertain = false): array
    {
        $active = max(0.0, $active);
        $recorded = (float) ($w->qty_ready ?? 0);
        $reached = Quantity::milli($active) > 0 && Quantity::cmp($recorded, $active) >= 0;
        $reduced = Quantity::cmp($active, $sent) < 0;
        $phase = match (true) {
            $w->cancel_notice === 'required' => 'cancel_ack_outstanding',
            $w->station_key === WorkItem::UNASSIGNED, (bool) $w->needs_review, $sourceUncertain => 'under_review',
            Quantity::milli($active) <= 0 => 'cancelled',
            $w->status === 'pending' => 'pending',
            ! $tracked => 'acknowledged_only',
            $w->status === 'acknowledged' => 'acknowledged',
            $w->status === 'ready' => $reached ? 'ready' : 'more_required',
            // Open at the station with every remaining portion ready: explained only by a reduction.
            $reached => $reduced ? 'quantity_reached' : 'inconsistent',
            Quantity::milli($recorded) > 0 => 'partial',
            default => 'preparing',
        };

        return [
            'phase' => $phase, 'label' => self::LABELS[$phase],
            'required' => Quantity::of($active), 'ready' => Quantity::of(min($recorded, $active)), 'recorded_ready' => Quantity::of($recorded),
            'excess' => Quantity::milli($recorded) > Quantity::milli($active) ? Quantity::sub($recorded, $active) : 0.0,
            'quantity_reached' => $reached,
            'confirmation_outstanding' => $phase === 'quantity_reached',
            'cancel_ack_outstanding' => $phase === 'cancel_ack_outstanding',
            'under_review' => in_array($phase, ['under_review', 'inconsistent'], true),
            'ready_for_release' => $phase === 'ready',
            'reduced' => $reduced,
        ];
    }

    /** Whether preparation is tracked for the item: its workflow mode, or work already started under it. */
    public static function tracked(WorkItem $w, string $mode): bool
    {
        return $mode === WorkItem::MODE_PREPARATION || in_array($w->status, ['preparing', 'ready'], true);
    }
}
