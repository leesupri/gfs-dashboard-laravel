<?php

namespace App\Services\Kitchen\Recovery;

use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\Quantity;
use App\Services\Kitchen\Monitor\SourceEvidence;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use App\Services\Kitchen\Monitor\WorkItemGroups;
use App\Services\Kitchen\Routing\StationMap;

/**
 * What the local evidence says about one kitchen send at one station, for recovery
 * (phase5-implementation.md, 5). Application database only: collected snapshots and portal records,
 * never Quinos. Run on preview, on request, again on authorisation and again before handoff.
 *
 * A line is BLOCKED (cannot be recovered) when it is cancelled, waits for a cancellation confirmation,
 * has an uncertain sales-line association or bill movement, has ambiguous station routing, or conflicts
 * with recorded progress (pending supervisor review); every line is blocked while the collected source
 * evidence is stale or the station is not active. A line NEEDS REVIEW (allowed only after a supervisor
 * review) when preparation is already recorded or the current routing differs from the routing at send.
 *
 * Quantities are kept apart: sent (original), active (effective now) and the recorded preparation
 * progress. How many portions still have to be cooked is never inferred: a missing paper ticket says
 * nothing about that.
 *
 * The hash covers everything a recovery decision rests on (send, station, each selected line's source
 * row, sales evidence, work-item version and progress, cancellation and review state). Any change makes
 * an earlier preview, request or authorisation stale.
 */
final class RecoveryEvidence
{
    public const BLOCKS = [
        'stale_source' => 'Kitchen data is not current: the last successful collection from Quinos is older than the coverage limit. Recovery waits for current evidence.',
        'no_station' => 'Not assigned to a station (ambiguous or unknown routing). A recovery ticket is never sent to a guessed station.',
        'station_inactive' => 'The station is not active. Recovery is never redirected to another station automatically.',
        'ambiguous_routing' => 'Station routing at send time is uncertain for this line.',
        'cancelled' => 'Cancelled in Quinos: no active quantity.',
        'cancel_notice_unconfirmed' => 'A cancellation notice for this line is not yet confirmed at the station.',
        'source_conflict' => 'Source evidence conflicts with recorded progress (pending supervisor review on the monitor).',
        'uncertain_link' => 'The kitchen line is not linked to its sales line with certainty, so its current quantity and voids cannot be confirmed.',
        'uncertain_movement' => 'The line moved between bills and its identity is uncertain.',
        'not_on_send' => 'Not a line of this send at this station.',
    ];

    public const REVIEWS = [
        'preparation_recorded' => 'Preparation is already recorded for this line. A supervisor confirms with the station what still has to be made before a copy is authorised.',
        'routing_changed' => 'The current printer mapping no longer routes this line to the station it was sent to. The copy still goes only to the original station.',
        'repeat' => 'A recovery copy for these lines was already authorised or handed off. A repeat needs a new reason and explicit authorisation.',
        'source_removed' => 'Quinos no longer holds this kitchen record (it was removed after the send). The copy is made from the local snapshot: a supervisor confirms with the station before it is authorised.',
    ];

    /**
     * @param list<int>|null $selected top-level work item ids to recover (null: assess without a selection)
     * @return array<string, mixed>
     */
    public function assess(SourceOrder $order, int $stationKey, ?array $selected, string $now): array
    {
        $station = $stationKey > 0 ? Station::query()->find($stationKey) : null;
        $stale = WorkflowChecker::sourceStale($now);
        $sendBlocks = [];
        if ($stale) {
            $sendBlocks['stale_source'] = self::BLOCKS['stale_source'];
        }
        if ($stationKey === WorkItem::UNASSIGNED) {
            $sendBlocks['no_station'] = self::BLOCKS['no_station'];
        } elseif ($station === null || $station->status !== 'active') {
            $sendBlocks['station_inactive'] = self::BLOCKS['station_inactive'];
        }

        $all = WorkItem::query()->where('source_order_id', $order->id)->where('station_key', $stationKey)->where('assignment', '!=', 'ignored')->orderBy('id')->get();
        $followers = WorkItemGroups::followers($all);
        $top = $all->reject(fn (WorkItem $w) => isset($followers[$w->id]))->values();
        $groups = WorkItemGroups::expand($top);
        $lines = SourceLine::query()->whereIn('id', $all->pluck('source_line_id'))->get()->keyBy('id');
        $evidence = SourceEvidence::forLines($lines);
        $mapping = StationMap::tablesReady() ? (new StationMap())->mapping($now) : [];
        $staff = StaffUser::query()->whereIn('id', $all->pluck('acknowledged_by')->merge($all->pluck('prep_started_by'))->merge($all->pluck('ready_by'))->filter()->unique())
            ->pluck('name', 'id');

        $selectedSet = $selected === null ? [] : array_flip(array_map('intval', $selected));
        $items = [];
        foreach ($top as $w) {
            $items[$w->id] = $this->item($w, $groups[$w->id] ?? [$w], $lines, $evidence, $mapping, $stationKey, $staff, isset($selectedSet[$w->id]));
        }
        $unknown = array_diff(array_keys($selectedSet), array_keys($items));

        $chosen = array_filter($items, static fn ($i) => $i['selected']);
        $reviews = [];
        foreach ($chosen as $i) {
            $reviews += $i['reviews'];
        }
        $lineBlocked = array_filter($chosen, static fn ($i) => $i['blocks'] !== []);

        return [
            'order' => $order,
            'station' => $station,
            'station_key' => $stationKey,
            'source' => ['stale' => $stale],
            'send_blocks' => $sendBlocks,
            'items' => $items,
            'selected' => array_keys($chosen),
            'unknown_selected' => array_values($unknown),
            'can_request' => $sendBlocks === [] && $chosen !== [] && $lineBlocked === [] && $unknown === [],
            'requires_review' => $reviews !== [],
            'review_reasons' => $reviews,
            'hash' => $this->hash($order, $station, $stationKey, $chosen),
        ];
    }

    /** @return array<string, mixed> */
    private function item(WorkItem $w, array $group, $lines, array $evidence, array $mapping, int $stationKey, $staff, bool $selected): array
    {
        $l = $lines->get($w->source_line_id);
        $e = $evidence[$w->source_line_id] ?? null;
        $blocks = [];
        $reviews = [];
        $sent = Quantity::of((float) ($l?->quantity_sent ?? 0));
        $active = $e['active'] ?? $sent;

        if ($w->assignment !== 'mapped' || $w->routing_note !== null || $w->routing_class !== 'inferred') {
            $blocks['ambiguous_routing'] = self::BLOCKS['ambiguous_routing'] . ($w->routing_note ? ' ' . $w->routing_note : '');
        }
        if (Quantity::milli($active) <= 0) {
            $blocks['cancelled'] = self::BLOCKS['cancelled'];
        }
        if ($w->cancel_notice === 'required') {
            $blocks['cancel_notice_unconfirmed'] = self::BLOCKS['cancel_notice_unconfirmed'];
        }
        if ($w->needs_review) {
            $blocks['source_conflict'] = self::BLOCKS['source_conflict'] . ($w->review_reason ? ' ' . $w->review_reason : '');
        }
        if ($e === null || ! $e['linked'] || ! $e['confirmed']) {
            $blocks['uncertain_link'] = self::BLOCKS['uncertain_link'];
        }
        if (($e['moved']['state'] ?? 'none') === 'uncertain') {
            $blocks['uncertain_movement'] = self::BLOCKS['uncertain_movement'] . ' ' . ($e['moved']['note'] ?? '');
        }
        if (Quantity::milli($w->qty_started) > 0 || Quantity::milli($w->qty_ready) > 0) {
            $reviews['preparation_recorded'] = self::REVIEWS['preparation_recorded'];
        }
        // Phase 5A: a kitchen record that Quinos no longer holds (TXN_SOURCE_REMOVED_UNEXPECTEDLY, or cleanup) is shown, never ignored.
        if ($l !== null && $l->presence !== 'present') {
            $reviews['source_removed'] = self::REVIEWS['source_removed'];
        }
        $printers = array_map('intval', (array) ($w->printer_ids ?? []));
        $now = [];
        foreach ($printers as $pid) {
            foreach ($mapping[$pid] ?? [] as $m) {
                if (in_array($m['role'], ['prepare', 'information'], true)) {   // Phase 6C.2F: an information route is a route too
                    $now[(int) $m['station']->id] = $m['station']->code;
                }
            }
        }
        $routedNow = $stationKey > 0 && isset($now[$stationKey]);
        if ($stationKey > 0 && ! $routedNow) {
            $reviews['routing_changed'] = self::REVIEWS['routing_changed'];
        }

        $follow = [];
        foreach (array_slice($group, 1) as $f) {
            $fl = $lines->get($f->source_line_id);
            $fe = $evidence[$f->source_line_id] ?? null;
            $follow[] = ['work_item' => $f, 'line' => $fl, 'role' => $fl?->quinos_parent_line_id !== null ? 'modifier' : 'instruction',
                'description' => (string) $fl?->description, 'modifiers' => MonitorFeed::modifiers($fl?->modifiers_raw),
                'quantity_sent' => Quantity::of((float) ($fl?->quantity_sent ?? 0)), 'quantity_active' => $fe['active'] ?? Quantity::of((float) ($fl?->quantity_sent ?? 0)),
                'row_hash' => $fl?->row_hash, 'version' => (int) $f->version];
        }

        return [
            'work_item' => $w, 'line' => $l, 'evidence' => $e, 'selected' => $selected,
            'description' => (string) $l?->description, 'modifiers' => MonitorFeed::modifiers($l?->modifiers_raw), 'followers' => $follow,
            'quantity_sent' => $sent, 'quantity_active' => $active,
            'qty_started' => Quantity::of((float) $w->qty_started), 'qty_ready' => Quantity::of((float) $w->qty_ready), 'status' => $w->status,
            'acknowledged' => $w->acknowledged_at ? ['by' => $staff[$w->acknowledged_by] ?? null, 'at' => $w->acknowledged_at] : null,
            'prep_started' => $w->prep_started_at ? ['by' => $staff[$w->prep_started_by] ?? null, 'at' => $w->prep_started_at] : null,
            'ready' => $w->ready_at ? ['by' => $staff[$w->ready_by] ?? null, 'at' => $w->ready_at] : null,
            'cancel' => $w->cancel_notice ? ['notice' => $w->cancel_notice, 'observed_at' => $w->cancel_observed_at, 'ack_at' => $w->cancel_ack_at] : null,
            'void' => $e['void'] ?? null, 'moved' => $e['moved'] ?? null,
            'routing' => ['historical_station_key' => $stationKey, 'printers' => $printers, 'status' => $w->routing_status, 'class' => $w->routing_class,
                'note' => $w->routing_note, 'current_stations' => $now, 'routed_now' => $routedNow],
            'blocks' => $blocks, 'reviews' => $reviews,
        ];
    }

    private function hash(SourceOrder $order, ?Station $station, int $stationKey, array $chosen): string
    {
        $parts = [(int) $order->id, (string) $order->row_hash, $stationKey, $station?->status, (int) ($station?->version ?? 0)];
        ksort($chosen);
        foreach ($chosen as $id => $i) {
            $w = $i['work_item'];
            $e = $i['evidence'];
            $parts[] = [$id, (int) $w->version, $w->status, Quantity::show($w->qty_started), Quantity::show($w->qty_ready), $w->cancel_notice, (bool) $w->needs_review,
                $w->assignment, $w->routing_note, (string) $i['line']?->row_hash, (string) $i['line']?->presence, Quantity::show($i['quantity_active']), Quantity::show($i['quantity_sent']),
                $e['quantity'] ?? null, $e['void_quantity'] ?? null, $e['confidence'] ?? null, $e['moved']['state'] ?? null, $e['moved']['bill'] ?? null,
                array_map(static fn ($f) => [(int) $f['work_item']->id, $f['version'], (string) $f['row_hash'], Quantity::show($f['quantity_active'])], $i['followers'])];
        }

        return hash('sha256', json_encode($parts));
    }
}
