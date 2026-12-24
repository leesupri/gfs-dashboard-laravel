<?php

namespace App\Services\Kitchen\Expo;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Monitor\Acknowledgement;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Expo coordination findings in the Exception Centre (phase6a-implementation.md, section 7). Reads
 * the application database only and reuses the Exception Centre's recorder: one exception per
 * subject (fingerprint), repeated observations deduplicated, supervisor decisions kept, bursts grouped.
 *
 *  EXPO_PROGRESS_UNAVAILABLE     per send: a counted line has no station (routing unknown) or an inactive one
 *  EXPO_READINESS_CONFLICT       per kitchen line: portions recorded ready while the line is under review
 *  EXPO_COORDINATION_INCOMPLETE  per send, informational: Quinos shows the bill closed (beyond
 *                                expo.closed_bill_grace_minutes, inside bill coverage) while kitchen work
 *                                is still open (only with expo.closed_bill_check = 1; off by default)
 *
 * Never cleared because an order became ready. EXPO_PROGRESS_UNAVAILABLE and EXPO_READINESS_CONFLICT
 * clear only when their own cause is gone (a station determined or reactivated, the line cancelled,
 * the review resolved); EXPO_COORDINATION_INCOMPLETE is never cleared automatically. Cancellations
 * that need attention are the existing WF_CANCEL_NOTICE_UNACKNOWLEDGED and WF_VOID_AFTER_PREP_START
 * findings (shown in Supervisor Coordination Mode), not new codes. No timing alert is raised: there is
 * no approved Expo standard. Nothing here changes a work item.
 */
final class CoordinationChecker
{
    public const CODES = ['EXPO_PROGRESS_UNAVAILABLE', 'EXPO_READINESS_CONFLICT', 'EXPO_COORDINATION_INCOMPLETE'];

    /** Needs current Quinos evidence (bill closed): suspended (not raised) while collection is stale. */
    public const SOURCE_CODES = ['EXPO_COORDINATION_INCOMPLETE'];

    /** Based on confirmed portal records (station assignment and status, review flags, recorded progress). */
    public const LOCAL_CODES = ['EXPO_PROGRESS_UNAVAILABLE', 'EXPO_READINESS_CONFLICT'];

    /** Never cleared by the checker: a supervisor decides. */
    public const NEVER_AUTO_CLEARED = ['EXPO_COORDINATION_INCOMPLETE'];

    public function __construct(private readonly ExceptionRecorder $recorder, private readonly KitchenSettings $settings, private readonly Coordination $coordination,
        private readonly array $cfg)
    {
    }

    public static function ready(): bool
    {
        return WorkItemBuilder::tablesReady() && Acknowledgement::phase4() && WorkItem::modeReady() && WorkItem::coordinationReady();
    }

    /** @return array<string, mixed> */
    public function run(string $now): array
    {
        if (! self::ready()) {
            return ['skipped' => 'expo coordination not migrated'];
        }
        $nowC = Carbon::parse($now);
        $since = $nowC->copy()->subHours((int) $this->cfg['exceptions']['check_lookback_hours'])->format('Y-m-d H:i:s');
        $runId = 'expo-' . $nowC->format('YmdHis');
        $stale = WorkflowChecker::sourceStale($now, (int) $this->cfg['collector']['coverage_max_lag_seconds']);
        $closedCheck = $this->settings->get('expo.closed_bill_check') === 1;

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($now, $since, $runId, $stale, $closedCheck) {
            $orderIds = WorkItem::query()->whereNotNull('source_order_id')
                ->where(fn ($q) => $q->where('eligible_at', '>=', $since)->orWhere('ready_at', '>=', $since)
                    ->orWhere(fn ($q) => $q->whereNull('eligible_at')->where('created_at', '>=', $since)))
                ->distinct()->orderBy('source_order_id')->pluck('source_order_id')->map(fn ($id) => (int) $id)->all();
            $groups = $this->coordination->groups($orderIds, $now, null);

            $detections = [];
            $evaluated = [];
            $bySend = [];
            foreach ($groups as $g) {
                $bySend[$g['send']['id']][] = $g;
            }
            foreach ($bySend as $sendGroups) {
                $this->unavailable($sendGroups, $now, $detections, $evaluated);
                $this->conflicts($sendGroups, $now, $detections, $evaluated);
                if ($closedCheck && ! $stale) {
                    $this->incomplete($sendGroups, $now, $detections);
                }
            }
            foreach ($detections as $fp => $d) {
                $detections[$fp]['findings'][] = self::basisFinding($d['code'], $now);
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
                + ['cleared' => $cleared, 'grouped_in_bursts' => $bursts, 'source_evidence' => $stale ? 'stale' : 'current',
                    'suspended' => $stale ? self::SOURCE_CODES : [], 'closed_bill_check' => $closedCheck];
        });
    }

    public static function basisFinding(string $code, string $now): array
    {
        $source = in_array($code, self::SOURCE_CODES, true);

        return ['finding_code' => 'EVIDENCE_BASIS', 'evidence_class' => 'confirmed', 'source_kind' => $source ? 'quinos_snapshot' : 'portal_record',
            'summary' => $source
                ? 'Depends on current Quinos evidence (the bill snapshot). While collection is stale this finding is not raised.'
                : 'Based entirely on confirmed portal records (station assignment and status, review flags, recorded progress). Evaluated during collector outages too.',
            'observed_at' => $now];
    }

    private function base(array $g, string $code, string $fp, string $title, array $lineIds, string $subjectAt, array $details): array
    {
        $bill = $g['bill']['original'];
        $subjects = array_map(static fn ($id) => ['type' => 'source_line', 'id' => (int) $id], array_values(array_unique($lineIds)));
        if ($bill) {
            $subjects[] = ['type' => 'bill', 'id' => (int) $bill, 'role' => 'related'];
        }

        return ['code' => $code, 'origin' => 'integrity_check', 'fingerprint' => $fp, 'title' => mb_substr($title, 0, 250),
            'quinos_sales_id' => $bill, 'station' => null, 'subject_at' => $subjectAt, 'subjects' => $subjects,
            'details' => $details + ['send_id' => $g['send']['id'], 'quinos_kitchen_order_id' => $g['send']['quinos_kitchen_order_id'], 'cluster_at' => $subjectAt],
            'findings' => []];
    }

    private static function at(?string $iso, string $now): string
    {
        return $iso ? Carbon::parse($iso)->format('Y-m-d H:i:s') : $now;
    }

    /** Lines that count for the order but whose station progress cannot be recorded. */
    private function unavailable(array $groups, string $now, array &$out, array &$evaluated): void
    {
        $g0 = $groups[0];
        $fp = 'EXPO_PROGRESS_UNAVAILABLE|kitchen_order:' . $g0['send']['quinos_kitchen_order_id'];
        $evaluated[$fp] = 'Every counted line of the send has an active station now (or was cancelled).';
        // Phase 6C.2B: Expo coordination exists only for a send with work at a station that records a workflow
        // (acknowledgement only or full workflow). A send whose stations are all in observation only, or whose lines
        // have no station at all, is not coordinated, and history (imported or caught up, untouched) is never live work.
        if (array_filter($groups, static fn ($g) => ! ($g['historical'] ?? false)) === []) {
            $evaluated[$fp] = 'The send is history (observed outside live coverage): no live Expo coordination is expected.';

            return;
        }
        $coordinated = false;
        foreach ($groups as $g) {
            foreach ($g['items'] as $i) {
                foreach ($i['requirements'] as $r) {
                    $coordinated = $coordinated || ($r['station_key'] > 0 && ! in_array($r['state'], ['excluded', 'hidden'], true));
                }
            }
        }
        if (! $coordinated) {
            $evaluated[$fp] = 'No station of the send records a workflow (observation only, or no station determined): no Expo coordination is expected.';

            return;
        }
        $lines = [];
        foreach ($groups as $g) {
            foreach ($g['items'] as $i) {
                foreach ($i['requirements'] as $r) {
                    if ($r['state'] === 'unavailable' || ($r['state'] === 'review' && $r['station_key'] === WorkItem::UNASSIGNED)) {
                        $lines[$i['source_line_id']] = [$i['description'], $r['state'] === 'unavailable' ? 'station inactive' : 'no station determined', $r['station']['name'] ?? null];
                    }
                }
            }
        }
        if ($lines === []) {
            return;
        }
        $d = $this->base($g0, 'EXPO_PROGRESS_UNAVAILABLE', $fp, sprintf('Station progress unavailable for %d line(s) of order %s (table %s)', count($lines),
            $g0['send']['order_no'] ?? $g0['send']['quinos_kitchen_order_id'], $g0['table']['now'] ?? $g0['table']['at_send'] ?? '?'),
            array_keys($lines), self::at($g0['eligible_at'], $now), ['lines' => array_map(static fn ($x) => ['description' => $x[0], 'why' => $x[1], 'station' => $x[2]], array_values($lines))]);
        $d['findings'][] = ['finding_code' => 'PROGRESS_NOT_RECORDABLE', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
            'summary' => implode(' ', array_map(static fn ($x) => sprintf('"%s": %s%s.', $x[0], $x[1], $x[2] ? " ({$x[2]})" : ''), array_values($lines)))
                . ' Expo shows the send as needing review; it is never declared ready while these lines count.',
            'source_table' => 'kitchen_work_items', 'observed_at' => $now];
        $out[$fp] = $d;
    }

    /** Ready portions recorded on a line that is under a supervisor review. */
    private function conflicts(array $groups, string $now, array &$out, array &$evaluated): void
    {
        foreach ($groups as $g) {
            foreach ($g['items'] as $i) {
                $fp = 'EXPO_READINESS_CONFLICT|source_line:' . $i['source_line_id'];
                $evaluated[$fp] = 'The review was resolved, or the ready portions were corrected.';
                $review = array_values(array_filter($i['requirements'], static fn ($r) => $r['state'] === 'review' && $r['station_key'] > 0));
                $ready = array_values(array_filter($i['requirements'], static fn ($r) => $r['station_key'] > 0 && (float) ($r['ready'] ?? 0) > 0));
                if ($review === [] || $ready === []) {
                    continue;
                }
                $d = $this->base($g, 'EXPO_READINESS_CONFLICT', $fp, sprintf('Ready while under review: %s (order %s)', $i['description'], $g['send']['order_no'] ?? $g['send']['quinos_kitchen_order_id']),
                    [$i['source_line_id']], self::at($ready[0]['done_at'] ?? $g['eligible_at'], $now),
                    ['work_item_ids' => array_map(static fn ($r) => $r['work_item_id'], [...$review, ...$ready]), 'effective' => $i['effective']]);
                $d['findings'][] = ['finding_code' => 'READY_UNDER_REVIEW', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                    'summary' => sprintf('%s recorded %s ready of %s active, while %s: %s', implode(', ', array_map(static fn ($r) => $r['station']['name'] ?? 'a station', $ready)),
                        implode('/', array_map(static fn ($r) => (string) $r['ready'], $ready)), (string) $i['effective'],
                        implode(', ', array_map(static fn ($r) => ($r['station']['name'] ?? 'a station') . ' is under review', $review)), (string) ($review[0]['reason'] ?? '')),
                    'source_table' => 'kitchen_work_items', 'observed_at' => $now];
                $out[$fp] = $d;
            }
        }
    }

    /**
     * Informational: the bill is closed in Quinos while work of the send is still open (setting expo.closed_bill_check,
     * off by default). Reported only once the bill has been seen closed for the grace period, only where the closure
     * was observed inside bill monitoring coverage (not a bill first seen already closed when collection started or
     * resumed), and never for records imported outside coverage. Payment and closure never change any work item:
     * nothing is marked ready, collected or served because of it.
     */
    private function incomplete(array $groups, string $now, array &$out): void
    {
        $g0 = $groups[0];
        if (! $g0['bill']['closed'] || $g0['bill']['void'] || $g0['bill']['closed_seen_at'] === null) {
            return;
        }
        $closedAt = Carbon::parse($g0['bill']['closed_seen_at']);
        if ($closedAt->gt(Carbon::parse($now)->subMinutes((int) $this->settings->get('expo.closed_bill_grace_minutes')))) {
            return;   // inside the grace period
        }
        if (! $this->closureCovered($closedAt->format('Y-m-d H:i:s'))) {
            return;   // when the bill was closed is not reliably known
        }
        $open = [];
        foreach ($groups as $g) {
            if ($g['historical']) {
                continue;
            }
            foreach ($g['items'] as $i) {
                if (in_array($i['state'], ['waiting', 'preparing', 'partial', 'scheduled', 'awaiting_confirmation'], true)) {
                    $open[$i['source_line_id']] = $i['description'];
                }
            }
        }
        if ($open === []) {
            return;
        }
        $fp = 'EXPO_COORDINATION_INCOMPLETE|kitchen_order:' . $g0['send']['quinos_kitchen_order_id'];
        $d = $this->base($g0, 'EXPO_COORDINATION_INCOMPLETE', $fp, sprintf('Bill %s closed with %d open kitchen line(s) (order %s)', $g0['bill']['original'], count($open),
            $g0['send']['order_no'] ?? $g0['send']['quinos_kitchen_order_id']), array_keys($open), self::at($g0['eligible_at'], $now), ['open_lines' => array_values($open)]);
        $d['findings'][] = ['finding_code' => 'BILL_CLOSED_WORK_OPEN', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
            'summary' => 'Quinos shows the bill as closed. Still open at the stations: ' . implode(', ', array_values($open)) . '. Whether it was served without being recorded is not known.',
            'source_table' => 'kitchen_bill_snapshots', 'observed_at' => $now];
        $d['details']['bill_closed_seen_at'] = $g0['bill']['closed_seen_at'];
        $out[$fp] = $d;
    }

    /** The closure was first seen inside a bills coverage period, after its first cycle (so it happened then, not before). */
    private function closureCovered(string $at): bool
    {
        return \App\Models\Kitchen\CoveragePeriod::query()->where('stream', \App\Services\Kitchen\Sync\SalesSync::BILLS)
            ->where('covered_from', '<', $at)->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>=', $at))->exists();
    }
}
