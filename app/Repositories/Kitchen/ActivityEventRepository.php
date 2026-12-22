<?php

namespace App\Repositories\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Services\Kitchen\Support\SourceValue;

/** Parsed tbl_activity_logs rows of interest (transfers, table changes, print requests, ...). */
class ActivityEventRepository
{
    /** @param array<string, mixed> $parsed from ActivityLogParser */
    public function record(array $row, array $parsed, string $now, bool $late): ?ActivityEvent
    {
        $id = (int) $row['id'];
        $existing = ActivityEvent::query()->where('quinos_activity_log_id', $id)->first();
        if ($existing !== null) {
            return null;
        }

        $fromSales = $parsed['from_sales_id'] ?? null;
        unset($parsed['from_sales_id']);

        return ActivityEvent::query()->create($parsed + [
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
        ]);
    }

    /** The latest change-table event for a bill that moved it to $toTable. */
    public function changeTableEvent(int $billId, ?string $toTable): ?ActivityEvent
    {
        return ActivityEvent::query()->where('event_type', 'change_table')->where('quinos_sales_id', $billId)
            ->where('to_table', $toTable)->orderByDesc('id')->first();
    }
}
