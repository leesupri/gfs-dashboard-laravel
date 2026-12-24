<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Compares each recent work item with the collected source evidence and records what changed
 * (phase4-implementation.md, 4-5). Application database only. Runs after collection and before each
 * check; idempotent: it acts only on a difference from what it recorded last time.
 *
 *  - Confirmed cancellation (Quinos voidQuantity rose, or the bill was voided): a `source_cancelled`
 *    event with the stage the item had reached. Before acknowledgement the notice is `automatic`
 *    (nothing was started); after acknowledgement, during preparation or after readiness it is
 *    `required`: the station must confirm it. Existing progress is never reduced or deleted.
 *  - The quantity fell without a recorded void (partial transfer, split or edit), or the line's identity
 *    became uncertain: an event and `needs_review`. It is not treated as a cancellation, and progress
 *    is never moved to another line on an uncertain match.
 *  - The same sales line moved to another bill (full transfer or merge): `source_moved`; progress stays.
 *  - The quantity rose (an un-void, or more than was sent): recorded; reviewed only when progress exists.
 * A change bumps the work item's version, so a staff action based on the earlier screen is refused as stale.
 */
final class WorkItemReconciler
{
    /** @param int $chunk work items reconciled together (Phase 6C.2C: memory stays bounded after a long catch-up) */
    public function __construct(private readonly int $windowHours = 12, private readonly int $chunk = 500)
    {
    }

    /** @return array{checked: int, cancelled: int, reduced: int, increased: int, moved: int, uncertain: int} */
    public function run(string $now): array
    {
        $stats = ['checked' => 0, 'cancelled' => 0, 'reduced' => 0, 'increased' => 0, 'exceeded' => 0, 'moved' => 0, 'uncertain' => 0];
        if (! Acknowledgement::phase4()) {
            return $stats;
        }
        $since = Carbon::parse($now)->subHours($this->windowHours)->format('Y-m-d H:i:s');
        // Phase 6C.2C (P4): in chunks of $chunk work items (same items, same order). Work items created by a catch-up
        // have no eligible time, so after a long outage every catch-up item is in the window by its creation time:
        // three days of trading loaded at once exhausted 128 MB.
        WorkItem::query()->where(fn ($q) => $q->where('eligible_at', '>=', $since)
            ->orWhere(fn ($q) => $q->whereNull('eligible_at')->where('created_at', '>=', $since)))
            ->where('assignment', '!=', 'ignored')
            ->chunkById(max(1, $this->chunk), function ($items) use (&$stats, $now) {
                $lines = SourceLine::query()->whereIn('id', $items->pluck('source_line_id')->unique())->get()->keyBy('id');
                $evidence = SourceEvidence::forLines($lines);
                foreach ($items as $w) {
                    $e = $evidence[$w->source_line_id] ?? null;
                    if ($e === null) {
                        continue;
                    }
                    $stats['checked']++;
                    foreach ($this->one($w, $lines->get($w->source_line_id), $e, $now) as $k) {
                        $stats[$k]++;
                    }
                }
            });

        return $stats;
    }

    /** @return list<string> what was recorded */
    private function one(WorkItem $w, SourceLine $line, array $e, string $now): array
    {
        $first = $w->qty_active_seen === null;
        $prevActive = $first ? $e['sent'] : (float) $w->qty_active_seen;
        $prevQty = $w->src_quantity_seen;
        $prevVoid = $w->src_void_seen ?? 0.0;
        $active = $e['active'];
        $set = [];
        $events = [];
        $done = [];
        $stage = self::stage($w);
        $progress = $w->status !== 'pending' || Quantity::milli($w->qty_started) > 0;

        $fell = Quantity::cmp($active, $prevActive) < 0;
        $rose = Quantity::cmp($active, $prevActive) > 0;
        $voidRose = $e['bill_void'] || ($e['linked'] && Quantity::cmp($e['void_quantity'], $prevVoid) > 0);
        // At the first reconciliation a sales quantity below the sent quantity without a void is the
        // matcher's TXN_QUANTITY_MISMATCH, not a change seen here: it becomes the baseline.
        if ($fell && $first && ! $voidRose) {
            $fell = false;
        }
        if ($fell) {
            $qtyFell = $e['linked'] && $prevQty !== null && Quantity::cmp($e['quantity'], $prevQty) < 0;
            if ($voidRose && $e['confirmed']) {
                $notice = $w->status === 'pending' && Quantity::milli($w->qty_started) === 0 ? 'automatic' : 'required';
                $set += ['cancel_notice' => $notice, 'cancel_observed_at' => $now, 'cancel_notice_qty' => $active, 'cancel_ack_at' => null, 'cancel_ack_by' => null];
                $events[] = ['event' => 'source_cancelled', 'quantity' => Quantity::sub($prevActive, $active), 'reason' => $e['void_reason'],
                    'details' => ['from' => $prevActive, 'to' => $active, 'stage' => $stage, 'evidence' => $e['bill_void'] ? 'bill_void' : 'void_quantity',
                        'void_quantity' => $e['void_quantity'], 'quinos_quantity' => $e['quantity'], 'notice' => $notice,
                        'ready_kept' => (float) $w->qty_ready, 'started_kept' => (float) $w->qty_started,
                        'also_quantity_reduced' => $qtyFell]];
                $done[] = 'cancelled';
            } else {
                $why = $voidRose ? 'A void was recorded, but this kitchen line is linked to its sales line only weakly: the cancellation cannot be attributed with certainty.'
                    : sprintf('The Quinos quantity fell from %s to %s without a recorded void (partial transfer, split or edit). It is not treated as a cancellation; progress is kept.',
                        Quantity::show($prevActive), Quantity::show($active));
                $set += ['needs_review' => true, 'review_reason' => mb_substr($why, 0, 255)];
                $events[] = ['event' => $voidRose ? 'cancellation_uncertain' : 'source_quantity_reduced', 'quantity' => Quantity::sub($prevActive, $active),
                    'reason' => null, 'details' => ['from' => $prevActive, 'to' => $active, 'stage' => $stage, 'note' => $why]];
                $done[] = $voidRose ? 'uncertain' : 'reduced';
            }
        } elseif ($rose && ! $first) {
            $events[] = ['event' => 'source_quantity_increased', 'quantity' => Quantity::sub($active, $prevActive), 'reason' => null,
                'details' => ['from' => $prevActive, 'to' => $active, 'stage' => $stage]];
            if ($w->cancel_notice !== null && Quantity::cmp($active, $e['sent']) >= 0) {
                $set += ['cancel_notice' => null, 'cancel_notice_qty' => null];   // un-voided: no cancellation stands (history kept in events)
            }
            if ($progress) {
                $set += ['needs_review' => true, 'review_reason' => mb_substr(sprintf('The Quinos quantity rose from %s to %s after work began (un-void or change). Check the recorded progress.',
                    Quantity::show($prevActive), Quantity::show($active)), 0, 255)];
            }
            $done[] = 'increased';
        }

        // Phase 5A: the Quinos quantity rose ABOVE what was sent to the kitchen, after the send (the active quantity is
        // capped at the sent quantity, so this is not an un-void). Recorded as evidence only: preparation quantities are
        // never increased from it. WorkflowChecker raises WF_QUANTITY_INCREASED. A difference already present when the
        // line was first reconciled is the matcher's TXN_QUANTITY_MISMATCH, not a rise.
        if (! $first && $e['confirmed'] && $prevQty !== null && Quantity::cmp($e['quantity'], (float) $prevQty) > 0) {
            $effective = Quantity::sub($e['quantity'], $e['void_quantity'] ?? 0.0);
            if (Quantity::cmp($effective, $e['sent']) > 0) {
                $events[] = ['event' => 'source_quantity_exceeds_sent', 'quantity' => Quantity::sub($effective, $e['sent']), 'reason' => null,
                    'details' => ['from' => (float) $prevQty, 'to' => $e['quantity'], 'effective' => $effective, 'sent' => $e['sent'], 'stage' => $stage, 'progress_changed' => false]];
                $done[] = 'exceeded';
            }
        }

        // Bill movements only (a weak link that never moved is not one; see SourceEvidence).
        $note = in_array($e['moved']['state'], ['reliable', 'uncertain'], true) ? mb_substr((string) $e['moved']['note'], 0, 255) : null;
        if ($note !== $w->source_note && $note !== null) {
            $uncertain = $e['moved']['state'] === 'uncertain';
            $events[] = ['event' => $uncertain ? 'identity_uncertain' : 'source_moved', 'quantity' => null, 'reason' => null,
                'details' => ['moved' => $e['moved'], 'stage' => $stage, 'progress_kept' => true]];
            $set['source_note'] = $note;
            if ($uncertain) {
                $set += ['needs_review' => true, 'review_reason' => $note];
            }
            $done[] = $uncertain ? 'uncertain' : 'moved';
        }

        $baseline = ['qty_active_seen' => $active, 'src_quantity_seen' => $e['quantity'], 'src_void_seen' => $e['void_quantity'] ?? 0.0];
        $changedBaseline = $first || Quantity::cmp($active, (float) $w->qty_active_seen) !== 0 || Quantity::cmp($e['quantity'], $w->src_quantity_seen) !== 0
            || Quantity::cmp($e['void_quantity'] ?? 0.0, $w->src_void_seen) !== 0;
        if (! $changedBaseline && $set === [] && $events === []) {
            return [];
        }

        DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($w, $set, $baseline, $events, $line, $e, $now) {
            $bump = $set !== [] || $events !== [];
            $n = WorkItem::query()->whereKey($w->id)->where('version', $w->version)->update($baseline + $set
                + ($bump ? ['version' => DB::raw('version + 1')] : []) + ['updated_at' => $now]);
            if ($n !== 1) {
                return;   // changed concurrently by a staff action: the next run compares again
            }
            foreach ($events as $ev) {
                WorkItemEvent::query()->create(['work_item_id' => $w->id, 'event' => $ev['event'], 'station_id' => $w->station_id, 'actor_id' => null,
                    'actor_type' => 'system', 'from_status' => $w->status, 'to_status' => $w->status, 'quantity' => $ev['quantity'], 'reason' => $ev['reason'] ? mb_substr($ev['reason'], 0, 255) : null,
                    'source_version' => $line->row_hash, 'request_id' => null, 'created_at' => $now,
                    'source_snapshot' => ['source_line_id' => $line->id, 'quantity_sent' => (float) $line->quantity_sent, 'void_state' => $e['void']['state'],
                        'active' => $e['active'], 'quinos_quantity' => $e['quantity'], 'void_quantity' => $e['void_quantity'], 'moved' => $e['moved']['state']],
                    'details' => $ev['details']]);
            }
        });

        return $done;
    }

    /** before_ack, after_ack, during_prep, after_ready */
    public static function stage(WorkItem $w): string
    {
        return match ($w->status) {
            'ready' => 'after_ready',
            'preparing' => 'during_prep',
            'acknowledged' => 'after_ack',
            default => Quantity::milli($w->qty_started) > 0 ? 'during_prep' : 'before_ack',
        };
    }
}
