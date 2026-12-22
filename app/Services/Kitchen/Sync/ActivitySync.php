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
        foreach ($rows as $row) {
            $this->handle($c, $row, false);
        }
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
        foreach ($missed as $row) {
            $this->handle($c, $row, true);
        }
    }

    private function handle(CycleContext $c, array $row, bool $late): void
    {
        $parsed = $this->parser->parse($row['description'] ?? null);
        if ($parsed === null) {
            return;
        }
        $event = $this->events->record($row, $parsed, $c->now, $late);
        if ($event === null) {
            return;
        }
        $c->count('activity_events');
        $c->count('activity_events_late', $late ? 1 : 0);
        $c->touch($event->quinos_sales_id, $event->target_sales_id);

        if ($event->event_type === 'transfer' && $event->quinos_sales_id !== null) {
            $this->sales->relate([
                'from_quinos_sales_id' => (int) $event->quinos_sales_id,
                'to_quinos_sales_id' => $event->target_sales_id,
                'from_table' => $event->from_table,
                'to_table' => $event->to_table,
                'relation' => 'transfer_partial',
                'evidence' => 'activity_log',
                'activity_event_id' => $event->id,
            ], $c->now);
            $c->count('bill_relations');
        }
    }
}
