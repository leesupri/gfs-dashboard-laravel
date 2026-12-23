<?php

namespace App\Services\Kitchen\Service;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ServiceEvent;
use App\Models\Kitchen\ServiceLine;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Expo\Coordination;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\Quantity;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Collection and service findings in the Exception Centre (phase6b-implementation.md, section 10).
 * Application database only; reuses the Exception Centre's recorder (one exception per item and code,
 * repeated observations deduplicated, supervisor decisions kept, bursts grouped, assignment, evidence
 * and resolution as for every other code). Nothing here changes a service record or a work item.
 *
 *  SERVICE_AWAITING_COLLECTION         time-based, OFF until service.collection_exception_minutes is set
 *  SERVICE_AWAITING_DELIVERY           time-based, OFF until service.delivery_exception_minutes is set
 *  SERVICE_CANCELLED_AFTER_COLLECTION  Quinos cancellation of portions already collected, not served
 *  SERVICE_CANCELLED_AFTER_SERVICE     Quinos cancellation of portions already served
 *  SERVICE_DESTINATION_CONFLICT        food in hand while its bill moved after collection, or the movement is uncertain
 *  SERVICE_INCORRECT_DELIVERY          incorrect delivery or guest complaint reported (never cleared automatically)
 *  SERVICE_RETURN_REVIEW               returned food awaiting a decision
 *  SERVICE_QUANTITY_INCONSISTENT       recorded service quantities that do not add up
 *  SERVICE_PROVISIONAL_RECORD          food recorded as already taken or served while collection was stale (open review)
 *
 * The cancellation and destination findings need current Quinos evidence and are suspended (not
 * raised) while collection is stale. A missing-kitchen-record exception (TXN_*) is never touched
 * here: serving food does not prove the record existed.
 */
final class ServiceChecker
{
    public const CODES = ['SERVICE_AWAITING_COLLECTION', 'SERVICE_AWAITING_DELIVERY', 'SERVICE_CANCELLED_AFTER_COLLECTION', 'SERVICE_CANCELLED_AFTER_SERVICE',
        'SERVICE_DESTINATION_CONFLICT', 'SERVICE_INCORRECT_DELIVERY', 'SERVICE_RETURN_REVIEW', 'SERVICE_QUANTITY_INCONSISTENT', 'SERVICE_PROVISIONAL_RECORD'];

    public const SOURCE_CODES = ['SERVICE_CANCELLED_AFTER_COLLECTION', 'SERVICE_CANCELLED_AFTER_SERVICE', 'SERVICE_DESTINATION_CONFLICT'];

    public const NEVER_AUTO_CLEARED = ['SERVICE_INCORRECT_DELIVERY'];

    public function __construct(private readonly ExceptionRecorder $recorder, private readonly KitchenSettings $settings, private readonly Coordination $coordination,
        private readonly ServiceLedger $ledger, private readonly array $cfg)
    {
    }

    public static function ready(): bool
    {
        return \App\Services\Kitchen\Expo\CoordinationChecker::ready() && WorkItem::serviceReady();
    }

    /** @return array<string, mixed> */
    public function run(string $now): array
    {
        if (! self::ready()) {
            return ['skipped' => 'service tables not migrated'];
        }
        $nowC = Carbon::parse($now);
        $since = $nowC->copy()->subHours((int) $this->cfg['exceptions']['check_lookback_hours'])->format('Y-m-d H:i:s');
        $runId = 'service-' . $nowC->format('YmdHis');
        $stale = WorkflowChecker::sourceStale($now, (int) $this->cfg['collector']['coverage_max_lag_seconds']);
        $collectAfter = (int) $this->settings->get('service.collection_exception_minutes');
        $deliverAfter = (int) $this->settings->get('service.delivery_exception_minutes');

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($now, $nowC, $since, $runId, $stale, $collectAfter, $deliverAfter) {
            $orderIds = ServiceLine::query()->where('last_event_at', '>=', $since)->distinct()->pluck('source_order_id')->map(fn ($id) => (int) $id)->all();
            if ($collectAfter > 0) {
                $orderIds = array_merge($orderIds, WorkItem::query()->whereNotNull('source_order_id')->where('status', 'ready')->where('ready_at', '>=', $since)
                    ->distinct()->pluck('source_order_id')->map(fn ($id) => (int) $id)->all());
            }
            $orderIds = array_values(array_unique($orderIds));
            sort($orderIds);
            $groups = $this->coordination->groups($orderIds, $now, null);
            $ids = [];
            foreach ($groups as $g) {
                foreach ($g['items'] as $i) {
                    $ids[] = (int) $i['source_line_id'];
                }
            }
            $lines = ServiceLedger::lines($ids);
            $holdings = ServiceLedger::holdings(array_values(array_map(static fn ($l) => (int) $l->id, $lines)));
            $lastCollected = [];
            $reports = [];
            if ($lines !== []) {
                foreach (ServiceEvent::query()->whereIn('service_line_id', array_map(static fn ($l) => $l->id, $lines))
                    ->whereIn('event', ['collected', 'incorrect_delivery', 'guest_complaint', 'review_resolved'])->orderBy('id')
                    ->get(['id', 'service_line_id', 'event', 'table_at_action', 'created_at', 'reason', 'handler_staff_id']) as $e) {
                    if ($e->event === 'collected') {
                        $lastCollected[$e->service_line_id] = $e;
                    } elseif ($e->event === 'review_resolved') {
                        unset($reports[$e->service_line_id]);
                    } else {
                        $reports[$e->service_line_id] = $e;
                    }
                }
            }
            $current = $this->ledger->currentMode();

            $detections = [];
            $evaluated = [];
            foreach ($groups as $g) {
                foreach ($g['items'] as $i) {
                    $line = $lines[$i['source_line_id']] ?? null;
                    $p = $this->ledger->position($g, $i, $line, null, $stale, $current, $line ? ($holdings[$line->id] ?? []) : []);
                    $this->item($g, $i, $p, $line, $lastCollected, $reports, $stale, $collectAfter, $deliverAfter, $nowC, $now, $detections, $evaluated);
                }
            }
            foreach ($detections as $fp => $d) {
                $source = in_array($d['code'], self::SOURCE_CODES, true);
                $detections[$fp]['findings'][] = ['finding_code' => 'EVIDENCE_BASIS', 'evidence_class' => 'confirmed', 'source_kind' => $source ? 'quinos_snapshot' : 'portal_record',
                    'summary' => $source ? 'Compares recorded collection and service with current Quinos evidence (voids, bill movements). Not raised while collection is stale.'
                        : 'Based on portal records: staff collection, service and return actions (who, when, how many).', 'observed_at' => $now];
            }
            $results = ['created' => 0, 'observed' => 0, 'recurred' => 0];
            foreach ($detections as $d) {
                $results[$this->recorder->observe($d, $now, $runId)]++;
            }
            $cleared = 0;
            foreach (ExceptionCase::query()->whereIn('code', array_diff(self::CODES, self::NEVER_AUTO_CLEARED))->whereNull('condition_cleared_at')->whereNull('merged_into_id')->get() as $ex) {
                if (isset($detections[$ex->fingerprint]) || ! isset($evaluated[$ex->fingerprint])) {
                    continue;
                }
                $this->recorder->conditionCleared($ex, $now, $evaluated[$ex->fingerprint]);
                $cleared++;
            }
            $bursts = $this->recorder->groupBursts(self::CODES, $now, $runId);

            return ['detections' => count($detections), 'by_code' => array_count_values(array_map(static fn ($d) => $d['code'], $detections))] + $results
                + ['cleared' => $cleared, 'grouped_in_bursts' => $bursts, 'source_evidence' => $stale ? 'stale' : 'current', 'suspended' => $stale ? self::SOURCE_CODES : [],
                    'time_based' => ['collection_minutes' => $collectAfter ?: 'off', 'delivery_minutes' => $deliverAfter ?: 'off'],
                    'order_type_mapping' => self::orderTypeMappingReport()];
        });
    }

    /**
     * The order-type mapping against what Quinos actually recorded: a mapped type never seen on a collected order is not a
     * verified Quinos order type (it may be misspelt or differ in case). Read-only; empty mapping = nothing to verify.
     *
     * @return array{entries: int, invalid: int, verified: list<string>, not_seen_in_collected_orders: list<string>}
     */
    public static function orderTypeMappingReport(): array
    {
        $raw = (array) config('kitchen.service.order_type_modes', []);
        $map = ServicePolicy::orderTypeModes();
        $seen = $map === [] ? [] : \App\Models\Kitchen\SourceOrder::query()->whereIn('type', array_keys($map))->distinct()->pluck('type')->map(fn ($t) => (string) $t)->all();

        return ['entries' => count($raw), 'invalid' => count($raw) - count($map), 'verified' => array_values(array_intersect(array_keys($map), $seen)),
            'not_seen_in_collected_orders' => array_values(array_diff(array_keys($map), $seen))];
    }

    private function item(array $g, array $i, array $p, ?ServiceLine $line, array $lastCollected, array $reports, bool $stale, int $collectAfter, int $deliverAfter,
        Carbon $nowC, string $now, array &$out, array &$evaluated): void
    {
        $lid = (int) $i['source_line_id'];
        $fp = static fn (string $code) => $code . '|source_line:' . $lid;
        $coll = $line ? ($lastCollected[$line->id] ?? null) : null;
        $desc = sprintf('%s (order %s, table %s)', $i['description'], $g['send']['order_no'] ?? $g['send']['quinos_kitchen_order_id'], $g['table']['now'] ?? $g['table']['at_send'] ?? '?');

        // Time-based: only with an approved threshold.
        if ($collectAfter > 0) {
            $evaluated[$fp('SERVICE_AWAITING_COLLECTION')] = 'The ready portions were collected, served or cancelled.';
            $since = $g['done_at'] ?? null;
            if (Quantity::milli($p['waiting']) > 0 && $p['gate'] === null && $since !== null && ! $g['historical']
                && Carbon::parse($since)->lte($nowC->copy()->subMinutes($collectAfter))) {
                $out[$fp('SERVICE_AWAITING_COLLECTION')] = $this->base($g, 'SERVICE_AWAITING_COLLECTION', $fp('SERVICE_AWAITING_COLLECTION'), 'Ready, not collected: ' . $desc, $lid,
                    Carbon::parse($since)->format('Y-m-d H:i:s'), ['waiting' => $p['waiting'], 'ready_since' => $since, 'threshold_minutes' => $collectAfter],
                    ['finding_code' => 'READY_NOT_COLLECTED', 'summary' => sprintf('%s portion(s) ready since %s, not collected (threshold %d min).', Quantity::show($p['waiting']),
                        Carbon::parse($since)->format('H:i'), $collectAfter), 'source_table' => 'kitchen_work_items'], $now);
            }
        }
        if ($deliverAfter > 0 && $line !== null) {
            $evaluated[$fp('SERVICE_AWAITING_DELIVERY')] = 'The collected portions were served, handed over or returned.';
            if (Quantity::milli($p['in_hand']) > 0 && $coll !== null && $coll->created_at->lte($nowC->copy()->subMinutes($deliverAfter))) {
                $out[$fp('SERVICE_AWAITING_DELIVERY')] = $this->base($g, 'SERVICE_AWAITING_DELIVERY', $fp('SERVICE_AWAITING_DELIVERY'), 'Collected, not served: ' . $desc, $lid,
                    $coll->created_at->format('Y-m-d H:i:s'), ['in_hand' => $p['in_hand'], 'collected_at' => $coll->created_at->toIso8601String(), 'threshold_minutes' => $deliverAfter],
                    ['finding_code' => 'COLLECTED_NOT_SERVED', 'summary' => sprintf('%s portion(s) collected at %s, not recorded as served (threshold %d min).', Quantity::show($p['in_hand']),
                        $coll->created_at->format('H:i'), $deliverAfter), 'source_table' => 'kitchen_service_events'], $now);
            }
        }
        if ($line === null) {
            return;
        }
        // Source-dependent: suspended while collection is stale (not evaluated, so nothing is cleared either).
        if (! $stale) {
            foreach (['collection' => 'SERVICE_CANCELLED_AFTER_COLLECTION', 'service' => 'SERVICE_CANCELLED_AFTER_SERVICE'] as $when => $code) {
                $evaluated[$fp($code)] = 'The portions beyond the active quantity were returned and withdrawn, or a supervisor settled the review.';
                if ($p['cancel_after'] === $when) {
                    $out[$fp($code)] = $this->base($g, $code, $fp($code), ($when === 'service' ? 'Cancelled after service: ' : 'Cancelled after collection: ') . $desc, $lid,
                        $line->last_event_at?->format('Y-m-d H:i:s') ?? $now, ['effective' => $p['effective'], 'excess' => $p['cancel_excess'], 'counters' => $p['counters']],
                        ['finding_code' => $when === 'service' ? 'VOID_AFTER_SERVICE' : 'VOID_AFTER_COLLECTION', 'source_kind' => 'quinos_snapshot',
                            'summary' => sprintf('Active quantity now %s; %s portion(s) beyond it %s.', Quantity::show($p['effective']), Quantity::show($p['cancel_excess']),
                                $when === 'service' ? 'were already served' : 'had already left the pass (in hand or returned)'), 'source_table' => 'kitchen_sales_line_snapshots'], $now);
                }
            }
            $code = 'SERVICE_DESTINATION_CONFLICT';
            $evaluated[$fp($code)] = 'The food was served or returned, or the bill movement was settled.';
            $tableNow = trim((string) ($g['table']['now'] ?? $g['table']['at_send'] ?? ''));
            $tableColl = trim((string) ($coll?->table_at_action ?? ''));
            $moved = $tableColl !== '' && $tableNow !== '' && mb_strtolower($tableColl) !== mb_strtolower($tableNow);
            if ((Quantity::milli($p['in_hand']) > 0 || Quantity::milli($p['return_pending']) > 0) && ($g['bill']['moved'] === 'uncertain' || $moved)) {
                $out[$fp($code)] = $this->base($g, $code, $fp($code), 'Destination changed after collection: ' . $desc, $lid, $coll?->created_at?->format('Y-m-d H:i:s') ?? $now,
                    ['table_at_collection' => $tableColl ?: null, 'table_now' => $tableNow ?: null, 'bill_moved' => $g['bill']['moved']],
                    ['finding_code' => $g['bill']['moved'] === 'uncertain' ? 'MOVEMENT_UNCERTAIN' : 'TABLE_CHANGED', 'source_kind' => 'quinos_snapshot',
                        'summary' => $g['bill']['moved'] === 'uncertain' ? 'The bill movement is uncertain: where the food belongs cannot be told.'
                            : "Collected for table {$tableColl}; the bill is now at table {$tableNow}.", 'source_table' => 'kitchen_bill_snapshots'], $now);
            }
        }
        $code = 'SERVICE_INCORRECT_DELIVERY';
        if (isset($reports[$line->id]) && $line->needs_review) {
            $r = $reports[$line->id];
            $out[$fp($code)] = $this->base($g, $code, $fp($code), ($r->event === 'guest_complaint' ? 'Guest complaint: ' : 'Incorrect delivery: ') . $desc, $lid, $r->created_at->format('Y-m-d H:i:s'),
                ['event_id' => $r->id, 'reason' => $r->reason], ['finding_code' => $r->event === 'guest_complaint' ? 'GUEST_COMPLAINT' : 'INCORRECT_DELIVERY',
                    'summary' => (string) $r->reason, 'source_table' => 'kitchen_service_events'], $now);
        }
        $code = 'SERVICE_RETURN_REVIEW';
        $evaluated[$fp($code)] = 'The returned portions were confirmed fit to deliver again or withdrawn.';
        if (Quantity::milli($p['return_pending']) > 0) {
            $out[$fp($code)] = $this->base($g, $code, $fp($code), 'Returned to the pass: ' . $desc, $lid, $line->last_event_at?->format('Y-m-d H:i:s') ?? $now,
                ['return_pending' => $p['return_pending']], ['finding_code' => 'RETURN_PENDING', 'summary' => Quantity::show($p['return_pending']) . ' returned portion(s) await a decision at the pass.',
                    'source_table' => 'kitchen_service_lines'], $now);
        }
        $code = 'SERVICE_PROVISIONAL_RECORD';
        $evaluated[$fp($code)] = 'A supervisor resolved the review of the provisional record.';
        if ($line->needs_review && str_starts_with((string) $line->review_reason, 'Provisional:')) {
            $out[$fp($code)] = $this->base($g, $code, $fp($code), 'Provisional service record: ' . $desc, $lid, $line->last_event_at?->format('Y-m-d H:i:s') ?? $now,
                ['review_reason' => $line->review_reason], ['finding_code' => 'RECORDED_WHILE_SOURCE_STALE', 'summary' => (string) $line->review_reason, 'source_table' => 'kitchen_service_events'], $now);
        }
        $code = 'SERVICE_QUANTITY_INCONSISTENT';
        $evaluated[$fp($code)] = 'The service record was corrected.';
        if ($p['issues'] !== []) {
            $out[$fp($code)] = $this->base($g, $code, $fp($code), 'Service quantities inconsistent: ' . $desc, $lid, $line->last_event_at?->format('Y-m-d H:i:s') ?? $now,
                ['counters' => $p['counters']], ['finding_code' => 'COUNTERS_INCONSISTENT', 'summary' => implode(' ', $p['issues']), 'source_table' => 'kitchen_service_lines'], $now);
        }
    }

    private function base(array $g, string $code, string $fp, string $title, int $lineId, string $subjectAt, array $details, array $finding, string $now): array
    {
        $bill = $g['bill']['original'];
        $subjects = [['type' => 'source_line', 'id' => $lineId]];
        if ($bill) {
            $subjects[] = ['type' => 'bill', 'id' => (int) $bill, 'role' => 'related'];
        }

        return ['code' => $code, 'origin' => 'integrity_check', 'fingerprint' => $fp, 'title' => mb_substr($title, 0, 250), 'quinos_sales_id' => $bill, 'station' => null,
            'subject_at' => $subjectAt, 'subjects' => $subjects,
            'details' => $details + ['send_id' => $g['send']['id'], 'quinos_kitchen_order_id' => $g['send']['quinos_kitchen_order_id'], 'cluster_at' => $subjectAt],
            'findings' => [$finding + ['evidence_class' => 'confirmed', 'source_kind' => $finding['source_kind'] ?? 'portal_record', 'observed_at' => $now]]];
    }
}
