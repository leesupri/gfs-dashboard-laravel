<?php

namespace App\Services\Kitchen\Sync;

use App\Models\Kitchen\ActivityEvent;
use App\Repositories\Kitchen\ActivityEventRepository;
use App\Repositories\Kitchen\SalesSnapshotRepository;
use App\Services\Kitchen\Activity\ActivityLogParser;
use App\Services\Kitchen\Collector\CycleContext;

/**
 * tbl_activity_logs: transfers, table changes and print requests (stored as events), and clock
 * samples from every new row (activity rows are stamped when written, so they also give the
 * estimated upper bound).
 */
final class ActivitySync
{
    use IncrementalReads;

    public const STREAM = 'activity_logs';

    public function __construct(
        private readonly ActivityLogParser $parser,
        private readonly ActivityEventRepository $events,
        private readonly SalesSnapshotRepository $sales,
        private readonly int $batch,
        private readonly int $lookback,
    ) {
    }

    public function run(CycleContext $c, bool $previousBacklog): void
    {
        $rows = $this->readNew($c, self::STREAM, $this->batch, fn ($id, $n) => $c->src->activityLogsAfter($id, $n));
        $this->handleAll($c, $rows, false);
        if ($c->samplesAllowed(self::STREAM, $previousBacklog)) {
            foreach ($rows as $row) {
                $c->clocks->sample($row['location'] ?? null, $row['date'] ?? null, $c->now, $c->previousCycleAt, true);
            }
        }
    }

    public function reconcile(CycleContext $c): void
    {
        $missed = $this->readMissed($c, self::STREAM, $this->lookback,
            fn ($from, $to) => $c->src->activityLogsBetween($from, $to),
            fn ($ids) => ActivityEvent::query()->whereIn('quinos_activity_log_id', $ids)->pluck('quinos_activity_log_id')->map(fn ($v) => (int) $v)->all());
        $this->handleAll($c, $missed, true);
    }

    /**
     * Phase 6C.2D: the events of one read are inserted in chunks (one existence query for the read instead of one per
     * row), then counted, and their transfers related, in the order of the rows, as when each was recorded in turn.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function handleAll(CycleContext $c, array $rows, bool $late): void
    {
        if ($rows === []) {
            return;
        }
        $this->events->defer(array_map(fn ($r) => (int) $r['id'], $rows));
        foreach ($rows as $row) {
            $parsed = $this->parser->parse($row['description'] ?? null);
            if ($parsed === null) {
                continue;
            }
            $catchUp = ! $late && $c->catchUp($row['date'] ?? $row['created'] ?? null);
            $c->count('activity_events_catch_up', $catchUp ? 1 : 0);
            $this->events->record($row, $parsed, $c->now, $late || $catchUp);   // queued; written by flush()
        }
        foreach ($this->events->flush() as $event) {
            $this->handle($c, $event, $late);
        }
    }

    private function handle(CycleContext $c, ActivityEvent $event, bool $late): void
    {
        $c->count('activity_events');
        $c->count('activity_events_late', $late ? 1 : 0);

        if (! in_array($event->event_type, ['transfer', 'transfer_item', 'join_table'], true) || $event->quinos_sales_id === null) {
            $c->touch($event->quinos_sales_id, $event->target_sales_id);

            return;
        }
        // Phase 6D reliability (P1/P2): a target bill named only by its invoice is resolved when that bill has been observed
        // (the invoice id is never taken for a bill id). The stored event keeps the original text in description_raw.
        $target = $event->target_sales_id !== null ? (int) $event->target_sales_id : null;
        if ($target === null && $event->event_type !== 'join_table') {
            $invoice = $this->parser->parse($event->description_raw)['target_invoice_id'] ?? null;
            $target = $invoice !== null ? $this->sales->billIdForInvoice((int) $invoice) : null;
        }
        $c->touch($event->quinos_sales_id, $target);

        // A join names two tables, not bills: kept as unresolved evidence (no target bill), never a confirmed relation.
        $this->sales->relate([
            'from_quinos_sales_id' => (int) $event->quinos_sales_id,
            'to_quinos_sales_id' => $event->event_type === 'join_table' ? null : $target,
            'from_table' => $event->from_table,
            'to_table' => $event->to_table,
            'relation' => match ($event->event_type) {
                'transfer_item' => 'transfer_item',
                'join_table' => 'join_table',
                default => 'transfer_partial',
            },
            'evidence' => 'activity_log',
            'activity_event_id' => $event->id,
        ], $c->now);
        $c->count('bill_relations');
    }
}
