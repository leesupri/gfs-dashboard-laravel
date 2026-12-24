<?php

namespace App\Repositories\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Services\Kitchen\Activity\ActivityLogParser;
use App\Services\Kitchen\Support\BulkInsert;
use App\Services\Kitchen\Support\SourceValue;

/** Parsed tbl_activity_logs rows of interest (transfers, table changes, print requests, ...). */
class ActivityEventRepository
{
    /**
     * Phase 6C.2D: between defer() and flush(), the stored log ids are known from one query (storedIds()) and new
     * events are inserted in chunks; flush() gives the queued models their ids.
     *
     * @var array<int, true>|null stored Quinos activity log ids
     */
    private ?array $stored = null;

    /** @var list<ActivityEvent> */
    private array $queue = [];

    /** @param list<int> $logIds the rows about to be recorded */
    public function defer(array $logIds): void
    {
        $this->stored = [];
        $this->queue = [];
        foreach (array_chunk(array_values(array_unique($logIds)), 1000) as $chunk) {
            foreach (ActivityEvent::query()->whereIn('quinos_activity_log_id', $chunk)->pluck('quinos_activity_log_id') as $id) {
                $this->stored[(int) $id] = true;
            }
        }
    }

    /** @return list<ActivityEvent> the queued events, now saved, in the order they were recorded */
    public function flush(): array
    {
        $models = $this->queue;
        $this->queue = [];
        $this->stored = null;
        BulkInsert::insert($models, 'quinos_activity_log_id');

        return $models;
    }

    /** @param array<string, mixed> $parsed from ActivityLogParser */
    public function record(array $row, array $parsed, string $now, bool $late): ?ActivityEvent
    {
        $id = (int) $row['id'];
        if ($this->stored !== null ? isset($this->stored[$id]) : ActivityEvent::query()->where('quinos_activity_log_id', $id)->exists()) {
            return null;
        }

        $fromSales = $parsed['from_sales_id'] ?? null;
        // Phase 6D reliability: only the stored columns (the parser also returns values used when the row is handled).
        $parsed = array_intersect_key($parsed, array_flip(ActivityLogParser::STORED));
        unset($parsed['from_sales_id']);

        $values = $parsed + [
            'quinos_activity_log_id' => $id,
            // The row's salesId is sometimes 0; the description then names the bill.
            'quinos_sales_id' => SourceValue::id($row['salesId'] ?? null) ?? $fromSales,
            'description_raw' => SourceValue::str($row['description'] ?? null),
            'terminal' => SourceValue::str($row['location'] ?? null, 120),
            'quinos_employee_id' => SourceValue::id($row['employee_id'] ?? null),
            'activity_type' => SourceValue::int($row['type'] ?? null),
            'source_at' => SourceValue::dt($row['date'] ?? null),
            'observed_at' => $now,
            'observed_late' => $late,
        ];
        if ($this->stored !== null) {
            $this->stored[$id] = true;   // a repeated row in one read is recorded once
            $event = BulkInsert::prepare(ActivityEvent::class, $values);
            $this->queue[] = $event;

            return $event;
        }

        return ActivityEvent::query()->create($values);
    }

    /** The latest change-table event for a bill that moved it to $toTable. */
    public function changeTableEvent(int $billId, ?string $toTable): ?ActivityEvent
    {
        return ActivityEvent::query()->where('event_type', 'change_table')->where('quinos_sales_id', $billId)
            ->where('to_table', $toTable)->orderByDesc('id')->first();
    }
}
