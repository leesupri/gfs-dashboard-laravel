<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/**
 * Station acknowledgement (phase3-implementation.md, 3). Application database only: it never
 * writes Quinos, never sets a Quinos `completed` or employee field, and an acknowledgement says
 * only that a staff member at the station accepted the item on the portal monitor. It is not
 * evidence that a paper ticket printed or that the food was prepared.
 *
 *  - Per work item = per kitchen line per station: acknowledging a line shared with another
 *    station leaves that station's work item pending.
 *  - An item is acknowledged with its child lines (modifiers with their own kitchen line) and its
 *    preparation instructions (remark lines) at the same station.
 *  - Each item is a conditional update of the PENDING row: of two overlapping requests exactly one
 *    wins, and the other is told who acknowledged it and when. Nothing is ever overwritten.
 *  - Repeating a request (same request id, a double tap, a retried poll) changes nothing.
 *  - Fully voided items and items of a voided bill are not acknowledged (nothing to prepare).
 */
final class Acknowledgement
{
    /**
     * @param list<int> $ids work items the screen showed (an item, or every visible item of one card)
     * @return array{results: list<array<string, mixed>>, acknowledged: int}
     */
    public function acknowledge(StaffUser $staff, StationAccess $access, array $ids, string $requestId, string $via, ?string $feedVersion, string $now): array
    {
        $requested = WorkItem::query()->whereIn('id', array_values(array_unique(array_map('intval', $ids))))->get()->keyBy('id');
        $groups = WorkItemGroups::expand($requested);
        $results = [];
        $done = 0;
        $settings = app(KitchenSettings::class);
        $stationMode = fn (int $station): string => $settings->workflowMode($station);
        foreach ($ids as $id) {
            $id = (int) $id;
            $w = $requested->get($id);
            if ($w === null) {
                $results[] = ['work_item_id' => $id, 'result' => 'not_found'];
                continue;
            }
            if ($w->station_key === WorkItem::UNASSIGNED || ! $access->canAcknowledgeAt((int) $w->station_key)) {
                $results[] = ['work_item_id' => $id, 'result' => 'not_permitted'];
                continue;
            }
            // Phase 6C.2B: a station in observation only records no workflow (the mode the item was created with).
            if ($w->observationOnly($stationMode)) {
                $results[] = ['work_item_id' => $id, 'result' => 'observation_only', 'message' => 'This station is in observation only: nothing is acknowledged here.'];
                continue;
            }
            foreach ($groups[$id] ?? [$w] as $member) {
                $r = $this->one($staff, $member, $member->id === $w->id ? $via : 'with_item', $w->id, $requestId, $feedVersion, $now);
                $done += (int) ($r['result'] === 'acknowledged');
                $results[] = $r;
            }
        }
        if ($done > 0) {
            StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_monitor.acknowledge',
                'description' => mb_substr(sprintf('Acknowledged %d kitchen item(s) on the Live Kitchen Monitor (%s, request %s). Portal record only: Quinos unchanged.',
                    $done, $via, $requestId), 0, 500)]);
        }

        return ['results' => $results, 'acknowledged' => $done];
    }

    private function one(StaffUser $staff, WorkItem $w, string $via, int $requestedId, string $requestId, ?string $feedVersion, string $now): array
    {
        $line = SourceLine::query()->find($w->source_line_id);
        $void = $this->voidOf($line);
        if (in_array($void['state'], ['full', 'bill_void'], true)) {
            return ['work_item_id' => $w->id, 'result' => 'cancelled', 'message' => 'Voided in Quinos: nothing to acknowledge.'];
        }

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($staff, $w, $via, $requestedId, $requestId, $feedVersion, $now, $line, $void) {
            $won = WorkItem::query()->whereKey($w->id)->where('status', 'pending')
                ->update(['status' => 'acknowledged', 'acknowledged_at' => $now, 'acknowledged_by' => $staff->id,
                    'version' => DB::raw('version + 1'), 'updated_at' => $now]);
            if ($won !== 1) {
                $cur = WorkItem::query()->find($w->id);
                if ((int) $cur?->acknowledged_by === (int) $staff->id) {
                    return ['work_item_id' => $w->id, 'result' => 'already_yours', 'at' => $cur->acknowledged_at?->toIso8601String()];
                }
                $by = $cur?->acknowledged_by ? StaffUser::query()->whereKey($cur->acknowledged_by)->value('name') : null;

                return ['work_item_id' => $w->id, 'result' => 'already_acknowledged', 'by' => $by, 'at' => $cur?->acknowledged_at?->toIso8601String()];
            }
            WorkItemEvent::query()->create([
                'work_item_id' => $w->id, 'event' => 'acknowledged', 'station_id' => $w->station_id, 'actor_id' => $staff->id,
                'request_id' => mb_substr($requestId, 0, 64), 'created_at' => $now]
                + (self::phase4() ? ['actor_type' => 'staff', 'from_status' => 'pending', 'to_status' => 'acknowledged', 'source_version' => $line?->row_hash] : []) + [
                'source_snapshot' => $line === null ? null : [
                    'source_line_id' => $line->id, 'quinos_kitchen_order_line_id' => (int) $line->quinos_kitchen_order_line_id,
                    'description' => $line->description, 'modifiers_raw' => $line->modifiers_raw, 'quantity_sent' => (float) $line->quantity_sent,
                    'quantity_effective' => $void['effective'], 'void_state' => $void['state'], 'station_raw' => $line->station_raw,
                    'source_created_at' => $line->source_created_at?->format('Y-m-d H:i:s'), 'source_display_at' => $line->source_display_at?->format('Y-m-d H:i:s'),
                    'source_completed_at' => $line->source_completed_at?->format('Y-m-d H:i:s'), 'row_hash' => $line->row_hash,
                    'last_seen_at' => $line->last_seen_at?->format('Y-m-d H:i:s'),
                ],
                'details' => ['via' => $via, 'requested_work_item_id' => $requestedId, 'feed_version' => $feedVersion,
                    'eligible_at' => $w->eligible_at?->format('Y-m-d H:i:s'), 'timing_basis' => $w->timing_basis,
                    'seconds_since_eligible' => $w->eligible_at && $w->eligible_at->format('Y-m-d H:i:s') <= $now ? (int) $w->eligible_at->diffInSeconds($now, true) : null],
            ]);

            return ['work_item_id' => $w->id, 'result' => 'acknowledged', 'at' => \Illuminate\Support\Carbon::parse($now)->toIso8601String()];
        });
    }

    /** Are the Phase 4 event columns migrated? (checked once per process) */
    public static function phase4(): bool
    {
        static $ready = null;

        return $ready ??= \Illuminate\Support\Facades\Schema::connection((string) config('kitchen.app_connection'))->hasColumn('kitchen_work_item_events', 'to_status');
    }

    /** Void evidence for one line (as on the monitor). */
    private function voidOf(?SourceLine $line): array
    {
        if ($line === null) {
            return ['state' => 'unavailable', 'effective' => null];
        }
        $link = LineLink::query()->where('source_line_id', $line->id)->where('state', '!=', 'rejected')->where('link_kind', 'item')->first();
        $sales = $link ? SalesLineSnapshot::query()->find($link->sales_line_snapshot_id) : null;
        $billId = $sales?->quinos_sales_id ?? SourceOrder::query()->whereKey($line->source_order_id)->value('quinos_sales_id_at_send');
        $bill = $billId ? BillSnapshot::query()->where('quinos_sales_id', $billId)->first() : null;

        return MonitorFeed::voidState($line, $sales, $bill, $link !== null);
    }
}
