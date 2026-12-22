<?php

namespace App\Services\Kitchen\Recovery;

use App\Models\Kitchen\RecoveryAttempt;
use App\Models\Kitchen\RecoveryAttemptLine;
use App\Models\Kitchen\RecoveryEvent;

/**
 * Read-only recovery state per station work item, for the Live Monitor cards and the station history
 * (Phase 5A refinement). It shows existing attempts, pending requests, unknown outcomes and confirmed
 * recoveries, and links to the Recovery Centre. It never starts, authorises or prints anything: every
 * action stays on the Recovery Centre pages, behind RecoveryService and all its checks.
 *
 * States, in the order they are shown:
 *  - pending          requested or under review: waiting for a supervisor
 *  - authorised       authorised or document generated, not handed off yet
 *  - handed_off       handed off (or released for a Quinos reprint), no outcome yet
 *  - outcome_unknown  nobody reported the copy arriving in time
 *  - receipt_reported a named staff member reported the copy at the station
 *  - confirmed        a supervisor confirmed the operational recovery (exception resolved as recovered)
 *  - closed           rejected, superseded or closed without a confirmed recovery
 */
final class RecoverySummary
{
    public const GROUPS = [
        'pending' => 'Recovery requested', 'authorised' => 'Recovery authorised', 'handed_off' => 'Recovery handed off',
        'outcome_unknown' => 'Recovery outcome unknown', 'receipt_reported' => 'Recovery copy reported received',
        'confirmed' => 'Recovery confirmed', 'closed' => 'Recovery closed',
    ];

    private const STATUS_GROUP = [
        'requested' => 'pending', 'under_review' => 'pending', 'authorised' => 'authorised', 'document_generated' => 'authorised',
        'handed_off' => 'handed_off', 'outcome_unknown' => 'outcome_unknown', 'receipt_reported' => 'receipt_reported',
        'rejected' => 'closed', 'superseded' => 'closed', 'closed' => 'closed',
    ];

    /**
     * @param list<int> $workItemIds
     * @return array<int, list<array{id: int, reference: string, status: string, group: string, label: string, at: ?string, url: string}>> work item id => attempts
     */
    public static function forWorkItems(array $workItemIds): array
    {
        if ($workItemIds === [] || ! RecoveryService::tablesReady()) {
            return [];
        }
        $lines = RecoveryAttemptLine::query()->whereIn('work_item_id', array_values(array_unique($workItemIds)))->get(['attempt_id', 'work_item_id']);
        if ($lines->isEmpty()) {
            return [];
        }
        $attempts = RecoveryAttempt::query()->whereIn('id', $lines->pluck('attempt_id')->unique())
            ->get(['id', 'reference', 'status', 'requested_at', 'authorised_at', 'handed_off_at', 'outcome_unknown_at', 'receipt_reported_at', 'closed_at'])->keyBy('id');
        $confirmed = RecoveryEvent::query()->whereIn('attempt_id', $attempts->keys())->where('event', 'operational_recovery_confirmed')->pluck('attempt_id')->flip();

        $out = [];
        foreach ($lines as $l) {
            $x = $attempts->get($l->attempt_id);
            if ($x === null) {
                continue;
            }
            $group = isset($confirmed[$x->id]) ? 'confirmed' : (self::STATUS_GROUP[$x->status] ?? 'closed');
            $at = $x->closed_at ?? $x->receipt_reported_at ?? $x->outcome_unknown_at ?? $x->handed_off_at ?? $x->authorised_at ?? $x->requested_at;
            $out[(int) $l->work_item_id][$x->id] = ['id' => (int) $x->id, 'reference' => (string) $x->reference, 'status' => (string) $x->status, 'group' => $group,
                'label' => (RecoveryService::STATUSES[$x->status] ?? $x->status) . ($group === 'confirmed' ? ' · recovery confirmed' : ''),
                'at' => $at?->toIso8601String(), 'url' => route('kitchen.recovery.attempt', $x->id)];
        }

        return array_map(static fn ($a) => array_values($a), $out);
    }

    /**
     * One summary for several work items (a card: one send at one station).
     *
     * @param list<array<string, mixed>> $attempts entries from forWorkItems()
     * @return array{counts: array<string, int>, attempts: list<array<string, mixed>>, latest: ?array<string, mixed>, attention: bool}|null
     */
    public static function aggregate(array $attempts): ?array
    {
        $unique = [];
        foreach ($attempts as $a) {
            $unique[$a['id']] = $a;
        }
        if ($unique === []) {
            return null;
        }
        ksort($unique);
        $list = array_values($unique);
        $counts = array_fill_keys(array_keys(self::GROUPS), 0);
        foreach ($list as $a) {
            $counts[$a['group']]++;
        }

        return ['counts' => array_filter($counts), 'attempts' => $list, 'latest' => $list[count($list) - 1],
            'attention' => $counts['pending'] + $counts['authorised'] + $counts['outcome_unknown'] > 0];
    }
}
