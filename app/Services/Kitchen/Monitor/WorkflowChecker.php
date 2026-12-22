<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\LineLink;
use App\Services\Kitchen\Sync\KitchenSync;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Preparation-workflow findings in the Exception Centre (phase4-implementation.md, 9). Reads the
 * application database only and reuses the Exception Centre's recorder: one exception per subject
 * (fingerprint), repeated observations deduplicated, supervisor decisions kept, conditions cleared
 * only after re-evaluating the subject itself, bursts and station causes grouped.
 *
 *  TXN_VOID_AFTER_SEND              per kitchen line: Quinos voided it after the kitchen record was observed
 *  WF_VOID_AFTER_PREP_START         per station item: the cancellation arrived during preparation or after ready
 *  WF_CANCEL_NOTICE_UNACKNOWLEDGED  per station item: a required cancellation notice not confirmed in time
 *  WF_PREP_OVERDUE                  per send and station: only where an approved preparation threshold exists
 *  WF_PROGRESS_QUANTITY_INCONSISTENT per station item: progress exceeds the Quinos quantity without a confirmed cancellation
 *  WF_SOURCE_IDENTITY_UNCERTAIN     per station item: bill movement or edit made the line's identity uncertain
 *  WF_VOID_UNATTRIBUTED             per bill and item: a void send that no linked voidQuantity explains
 *  WF_QUANTITY_INCREASED            per station item: Quinos now shows more than was sent, risen after the send (Phase 5A)
 *  WF_MODIFIER_AMBIGUOUS            per kitchen line and modifier: a voided modifier listed more than once on the item (Phase 5A)
 *  WF_MODIFIER_TRUNCATED            per kitchen line and modifier: a voided modifier beyond the 255-character cut (Phase 5A)
 *  TXN_VOID_NOT_OBSERVED            per bill and item: a void recorded in Quinos with no void send collected (info, Phase 5A)
 *
 * Nothing here classifies waste or financial loss, and nothing changes a work item.
 *
 * Evidence basis (phase5-implementation.md, 1.1). SOURCE_CODES compare recorded work with the Quinos
 * evidence collected now: while the collector is stale they are neither raised nor cleared (the
 * subject is not re-evaluated), because a missing cancellation or quantity change could simply not
 * have been collected yet. LOCAL_CODES rest entirely on confirmed portal records (a notice already
 * observed, a recorded preparation start, a review flag) and are evaluated during outages too. Each
 * finding names its basis (EVIDENCE_BASIS). Notices and progress are never changed here.
 */
final class WorkflowChecker
{
    public const CODES = ['TXN_VOID_AFTER_SEND', 'WF_VOID_AFTER_PREP_START', 'WF_CANCEL_NOTICE_UNACKNOWLEDGED', 'WF_PREP_OVERDUE',
        'WF_PROGRESS_QUANTITY_INCONSISTENT', 'WF_SOURCE_IDENTITY_UNCERTAIN', 'WF_VOID_UNATTRIBUTED',
        'WF_QUANTITY_INCREASED', 'WF_MODIFIER_AMBIGUOUS', 'WF_MODIFIER_TRUNCATED', 'TXN_VOID_NOT_OBSERVED'];

    /** Findings that need current Quinos evidence: suspended (not raised, not cleared) while collection is stale. */
    public const SOURCE_CODES = ['TXN_VOID_AFTER_SEND', 'WF_VOID_AFTER_PREP_START', 'WF_PROGRESS_QUANTITY_INCONSISTENT', 'WF_VOID_UNATTRIBUTED',
        'WF_QUANTITY_INCREASED', 'WF_MODIFIER_AMBIGUOUS', 'WF_MODIFIER_TRUNCATED', 'TXN_VOID_NOT_OBSERVED'];

    /** Findings based entirely on confirmed portal records. */
    public const LOCAL_CODES = ['WF_CANCEL_NOTICE_UNACKNOWLEDGED', 'WF_PREP_OVERDUE', 'WF_SOURCE_IDENTITY_UNCERTAIN'];

    private const REVIEW_EVENTS = ['identity_uncertain', 'source_quantity_reduced', 'cancellation_uncertain'];

    public function __construct(private readonly ExceptionRecorder $recorder, private readonly KitchenSettings $settings, private readonly array $cfg)
    {
    }

    /** @return array<string, mixed> */
    public function run(string $now): array
    {
        if (! WorkItemBuilder::tablesReady() || ! Acknowledgement::phase4()) {
            return ['skipped' => 'preparation workflow not migrated'];
        }
        $since = Carbon::parse($now)->subHours((int) $this->cfg['exceptions']['check_lookback_hours'])->format('Y-m-d H:i:s');
        $runId = 'wf-' . Carbon::parse($now)->format('YmdHis');
        $stale = self::sourceStale($now, (int) $this->cfg['collector']['coverage_max_lag_seconds']);

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($now, $since, $runId, $stale) {
            $items = WorkItem::query()->where(fn ($q) => $q->where('eligible_at', '>=', $since)->orWhere('ready_at', '>=', $since)
                ->orWhere(fn ($q) => $q->whereNull('eligible_at')->where('created_at', '>=', $since)))->orderBy('id')->get();
            $lines = SourceLine::query()->whereIn('id', $items->pluck('source_line_id')->unique())->get()->keyBy('id');
            $evidence = SourceEvidence::forLines($lines);
            $events = WorkItemEvent::query()->whereIn('work_item_id', $items->pluck('id'))->where('actor_type', 'system')->orderBy('id')->get()->groupBy('work_item_id');
            $stations = Station::query()->get()->keyBy('id');
            $orders = SourceOrder::query()->whereIn('id', $lines->pluck('source_order_id')->filter()->unique())->get()->keyBy('id');

            $detections = [];
            $evaluated = [];   // fingerprints whose subject was re-evaluated now (condition true or false)
            if (! $stale) {
                $this->voids($items, $lines, $evidence, $events, $stations, $orders, $now, $detections, $evaluated);
            }
            $this->notices($items, $lines, $stations, $orders, $now, $detections, $evaluated);
            $this->prep($items, $lines, $evidence, $stations, $orders, $now, $detections, $evaluated);
            $this->progress($items, $lines, $evidence, $events, $stations, $orders, $now, $detections, $evaluated, ! $stale);
            if (! $stale) {
                $this->unattributed($since, $now, $detections, $evaluated);
                $this->modifiers($items, $lines, $evidence, $stations, $orders, $now, $detections, $evaluated);
                $this->voidNotObserved($since, $now, $detections, $evaluated);
            }
            foreach ($detections as $fp => $d) {
                $detections[$fp]['findings'][] = self::basisFinding($d['code'], $now);
            }

            $station = array_filter($detections, static fn ($d) => in_array($d['code'], StationCause::CODES, true));
            StationCause::assign($station, $this->settings->get('monitor.cause_window_minutes'), $since);
            $detections = array_replace($detections, $station);

            $results = ['created' => 0, 'observed' => 0, 'recurred' => 0];
            foreach ($detections as $d) {
                $results[$this->recorder->observe($d, $now, $runId)]++;
            }
            $cleared = 0;
            // Clear only subjects re-evaluated in this run with the condition no longer true.
            foreach (ExceptionCase::query()->whereIn('code', self::CODES)->whereNull('condition_cleared_at')->whereNull('merged_into_id')->get() as $ex) {
                if (isset($detections[$ex->fingerprint]) || ! isset($evaluated[$ex->fingerprint])) {
                    continue;
                }
                $this->recorder->conditionCleared($ex, $now, $evaluated[$ex->fingerprint] ?: 'The condition no longer holds.');
                $cleared++;
            }
            $bursts = $this->recorder->groupBursts(self::CODES, $now, $runId);
            $grouped = $this->recorder->groupByCause(StationCause::CODES, $since, $now, $runId, 'MONITOR_CAUSE');
            $byCode = array_count_values(array_map(static fn ($d) => $d['code'], $detections));

            return ['detections' => count($detections), 'by_code' => $byCode] + $results + ['cleared' => $cleared, 'grouped_in_bursts' => $bursts, 'grouped_by_cause' => $grouped,
                'source_evidence' => $stale ? 'stale' : 'current', 'suspended' => $stale ? self::SOURCE_CODES : []];
        });
    }

    /** True when the last successful collection is older than the coverage lag (or never happened). */
    public static function sourceStale(string $now, ?int $maxLag = null): bool
    {
        $last = \App\Models\Kitchen\CollectorState::query()->find(\App\Repositories\Kitchen\CollectorStateRepository::GLOBAL)?->last_success_at;
        $maxLag ??= (int) config('kitchen.collector.coverage_max_lag_seconds', 300);

        return $last === null || Carbon::parse($now)->diffInSeconds($last, true) > $maxLag;
    }

    /** @return array<string, mixed> */
    public static function basisFinding(string $code, string $now): array
    {
        $source = in_array($code, self::SOURCE_CODES, true);

        return ['finding_code' => 'EVIDENCE_BASIS', 'evidence_class' => 'confirmed', 'source_kind' => $source ? 'quinos_snapshot' : 'portal_record',
            'summary' => $source
                ? 'Depends on current Quinos evidence (collected snapshots). While collection is stale this finding is neither raised nor cleared, and an open one is shown as provisional.'
                : 'Based entirely on confirmed portal records (a notice already observed, a recorded preparation time or a review flag). Evaluated during collector outages too.',
            'observed_at' => $now];
    }

    // ── Cancellations ────────────────────────────────────────────────────────────────

    private function voids(Collection $items, Collection $lines, array $evidence, Collection $events, Collection $stations, Collection $orders, string $now, array &$out, array &$evaluated): void
    {
        $byLine = [];
        foreach ($items as $w) {
            $cancel = ($events->get($w->id) ?? collect())->where('event', 'source_cancelled');
            if ($cancel->isEmpty()) {
                continue;
            }
            $e = $evidence[$w->source_line_id] ?? null;
            $stands = $e !== null && Quantity::cmp($e['active'], $e['sent']) < 0;
            $byLine[$w->source_line_id][] = [$w, $cancel, $stands];

            // Per station item: the cancellation reached it during preparation or after ready.
            $late = $cancel->first(fn ($ev) => in_array($ev->details['stage'] ?? '', ['during_prep', 'after_ready'], true));
            if ($late !== null && $w->station_key > 0) {
                $fp = 'WF_VOID_AFTER_PREP_START|work_item:' . $w->id;
                $evaluated[$fp] = 'The cancellation was reversed in Quinos (quantity restored).';
                if ($stands) {
                    $out[$fp] = $this->voidAfterPrep($w, $late, $lines->get($w->source_line_id), $e, $stations->get($w->station_key), $orders, $now, $fp);
                }
            }
        }
        foreach ($byLine as $lineId => $rows) {
            $fp = 'TXN_VOID_AFTER_SEND|source_line:' . $lineId;
            $evaluated[$fp] = 'The void was reversed in Quinos (quantity restored).';
            $standing = array_filter($rows, static fn ($r) => $r[2]);
            if ($standing !== []) {
                $out[$fp] = $this->voidAfterSend($lines->get($lineId), $rows, $evidence[$lineId], $stations, $orders, $now, $fp);
            }
        }
    }

    private function voidAfterSend(SourceLine $l, array $rows, array $e, Collection $stations, Collection $orders, string $now, string $fp): array
    {
        $first = $rows[0][1]->first();
        $order = $orders->get($l->source_order_id);
        $bill = (int) ($e['moved']['bill'] ?? $order?->quinos_sales_id_at_send ?? 0);
        $stageText = [];
        $findings = [[
            'finding_code' => 'VOID_RECORDED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
            'summary' => sprintf('%s × %s: %s. Active quantity now %s of %s sent. First observed by the portal at %s.', Quantity::show($l->quantity_sent), $l->description,
                $e['bill_void'] ? 'the whole bill was voided' : 'voidQuantity ' . Quantity::show($e['void_quantity']) . ($e['void_reason'] ? " ({$e['void_reason']})" : ''),
                Quantity::show($e['active']), Quantity::show($e['sent']), Carbon::parse($first->created_at)->format('Y-m-d H:i:s')),
            'source_table' => 'tbl_sales_lines', 'observed_at' => Carbon::parse($first->created_at)->format('Y-m-d H:i:s'),
        ]];
        foreach ($rows as [$w, $cancel]) {
            $st = $stations->get($w->station_key);
            $ev = $cancel->last();
            $stage = ['before_ack' => 'before acknowledgement', 'after_ack' => 'after acknowledgement', 'during_prep' => 'during preparation',
                'after_ready' => 'after the item was ready'][$ev->details['stage'] ?? ''] ?? 'at an unknown stage';
            $seen = match ($w->cancel_notice) {
                'acknowledged' => 'confirmed at the station by ' . (StaffUser::query()->whereKey($w->cancel_ack_by)->value('name') ?? 'staff') . ' at ' . $w->cancel_ack_at?->format('H:i:s'),
                'required' => 'NOT confirmed at the station yet',
                'automatic' => 'nothing had been started, so no confirmation was needed (the screen showed it as void)',
                default => 'no notice recorded',
            };
            $stageText[] = ($st?->code ?? 'unassigned') . ': ' . $stage;
            $findings[] = ['finding_code' => 'STATION_STAGE', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                'summary' => sprintf('%s: cancellation observed %s (%s ready of %s started); %s.', $st?->name ?? 'Not assigned to a station', $stage,
                    Quantity::show($ev->details['ready_kept'] ?? 0), Quantity::show($ev->details['started_kept'] ?? 0), $seen),
                'source_table' => 'kitchen_work_items', 'observed_at' => $now];
        }
        $findings[] = ['finding_code' => 'COUNTED_ONCE', 'evidence_class' => 'inferred', 'source_kind' => 'rule', 'rule_code' => 'VOID_COUNTED_ONCE', 'rule_version' => 1,
            'summary' => 'The cancelled quantity is taken once, from voidQuantity on the original line. Negative kitchen lines and negative sales lines are evidence of the same void and are not subtracted again.',
            'observed_at' => $now];

        return [
            'code' => 'TXN_VOID_AFTER_SEND', 'origin' => 'integrity_check', 'fingerprint' => $fp,
            'title' => mb_substr(sprintf('Cancelled after sending: %s × %s (%s)', Quantity::show($l->quantity_sent), $l->description, implode(', ', $stageText)), 0, 250),
            'quinos_sales_id' => $bill ?: null, 'subject_at' => Carbon::parse($first->created_at)->format('Y-m-d H:i:s'),
            'subjects' => array_values(array_filter([['type' => 'source_line', 'id' => (int) $l->id], $bill ? ['type' => 'bill', 'id' => $bill, 'role' => 'related'] : null])),
            'details' => ['source_line_id' => $l->id, 'bill' => $bill ?: null, 'sent' => $e['sent'], 'active' => $e['active'], 'void_quantity' => $e['void_quantity'],
                'bill_void' => $e['bill_void'], 'stations' => $stageText],
            'findings' => $findings,
        ];
    }

    private function voidAfterPrep(WorkItem $w, WorkItemEvent $ev, ?SourceLine $l, ?array $e, ?Station $st, Collection $orders, string $now, string $fp): array
    {
        $order = $l ? $orders->get($l->source_order_id) : null;
        $stage = ($ev->details['stage'] ?? '') === 'after_ready' ? 'after it was ready' : 'during preparation';

        return [
            'code' => 'WF_VOID_AFTER_PREP_START', 'origin' => 'integrity_check', 'fingerprint' => $fp,
            'title' => mb_substr(sprintf('Cancelled %s at %s: %s × %s', $stage, $st?->name ?? 'station', Quantity::show($l?->quantity_sent), $l?->description), 0, 250),
            'quinos_sales_id' => $order?->quinos_sales_id_at_send, 'station' => $st?->name, 'subject_at' => Carbon::parse($ev->created_at)->format('Y-m-d H:i:s'),
            'subjects' => array_values(array_filter([['type' => 'source_line', 'id' => (int) $w->source_line_id], $st ? ['type' => 'station', 'id' => $st->id, 'role' => 'related'] : null,
                $order?->quinos_sales_id_at_send ? ['type' => 'bill', 'id' => (int) $order->quinos_sales_id_at_send, 'role' => 'related'] : null])),
            'details' => ['work_item_id' => $w->id, 'station_id' => $st?->id, 'stage' => $ev->details['stage'] ?? null, 'started_kept' => $ev->details['started_kept'] ?? null,
                'ready_kept' => $ev->details['ready_kept'] ?? null, 'active' => $e['active'] ?? null],
            'findings' => [
                ['finding_code' => 'CANCELLED_AFTER_START', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                    'summary' => sprintf('Quinos cancelled %s portion(s) %s: %s started and %s ready were recorded at %s. The recorded progress is kept.',
                        Quantity::show($ev->quantity), $stage, Quantity::show($ev->details['started_kept'] ?? 0), Quantity::show($ev->details['ready_kept'] ?? 0), $st?->name ?? 'the station'),
                    'source_table' => 'kitchen_work_item_events', 'source_id' => $ev->id, 'observed_at' => Carbon::parse($ev->created_at)->format('Y-m-d H:i:s')],
                ['finding_code' => 'WASTE_NOT_CLASSIFIED', 'evidence_class' => 'unavailable', 'source_kind' => 'rule', 'rule_code' => 'NO_WASTE_INFERENCE', 'rule_version' => 1,
                    'summary' => 'Whether the prepared food was wasted, reused or given away, and whether there was a loss, is not known from preparation progress. A supervisor records the outcome; nothing is written to Quinos or inventory.',
                    'observed_at' => $now],
            ],
        ];
    }

    private function notices(Collection $items, Collection $lines, Collection $stations, Collection $orders, string $now, array &$out, array &$evaluated): void
    {
        foreach ($items as $w) {
            if ($w->station_key <= 0) {
                continue;
            }
            $fp = 'WF_CANCEL_NOTICE_UNACKNOWLEDGED|work_item:' . $w->id;
            $evaluated[$fp] = $w->cancel_notice === 'acknowledged'
                ? 'Confirmed at the station by ' . (StaffUser::query()->whereKey($w->cancel_ack_by)->value('name') ?? 'staff') . ' at ' . $w->cancel_ack_at?->format('H:i:s') . '.'
                : 'No confirmation is needed any more.';
            if ($w->cancel_notice !== 'required' || $w->cancel_observed_at === null) {
                continue;
            }
            $limit = $this->settings->get('monitor.cancel_ack_overdue_seconds', (int) $w->station_key);
            $waited = (int) $w->cancel_observed_at->diffInSeconds(Carbon::parse($now), true);
            if ($waited < $limit) {
                continue;
            }
            $st = $stations->get($w->station_key);
            $l = $lines->get($w->source_line_id);
            $order = $l ? $orders->get($l->source_order_id) : null;
            $out[$fp] = [
                'code' => 'WF_CANCEL_NOTICE_UNACKNOWLEDGED', 'origin' => 'integrity_check', 'fingerprint' => $fp,
                'title' => mb_substr(sprintf('Cancellation not confirmed at %s: %s', $st?->name ?? 'station', $l?->description), 0, 250),
                'quinos_sales_id' => $order?->quinos_sales_id_at_send, 'station' => $st?->name, 'subject_at' => $w->cancel_observed_at->format('Y-m-d H:i:s'),
                'subjects' => array_values(array_filter([['type' => 'source_line', 'id' => (int) $w->source_line_id], $st ? ['type' => 'station', 'id' => $st->id, 'role' => 'related'] : null,
                    $order?->quinos_sales_id_at_send ? ['type' => 'bill', 'id' => (int) $order->quinos_sales_id_at_send, 'role' => 'related'] : null])),
                'details' => ['work_item_id' => $w->id, 'station_id' => $st?->id, 'cluster_at' => $w->cancel_observed_at->format('Y-m-d H:i:s'),
                    'observed_at' => $w->cancel_observed_at->format('Y-m-d H:i:s'), 'threshold_seconds' => $limit, 'status' => $w->status],
                'findings' => [
                    ['finding_code' => 'NOTICE_SHOWN', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                        'summary' => sprintf('The cancellation (%s → %s active) has been shown at %s since %s, while the item was %s. Not confirmed after %s (threshold %s).',
                            Quantity::show($l?->quantity_sent), Quantity::show($w->cancel_notice_qty), $st?->name ?? 'the station', $w->cancel_observed_at->format('H:i:s'), $w->status,
                            ExceptionRecorder::duration($waited), ExceptionRecorder::duration($limit)),
                        'source_table' => 'kitchen_work_items', 'observed_at' => $now],
                    ['finding_code' => 'NOT_PROOF_OF_RECEIPT', 'evidence_class' => 'unavailable', 'source_kind' => 'rule', 'rule_code' => 'NOTICE_NOT_RECEIVED', 'rule_version' => 1,
                        'summary' => 'A cancellation existing in Quinos, or shown on a screen, does not mean the station saw it. Only a confirmation at the station is recorded as seen.',
                        'observed_at' => $now],
                    IntegrityChecker::paperFinding($now),
                ],
            ];
        }
    }

    private function prep(Collection $items, Collection $lines, array $evidence, Collection $stations, Collection $orders, string $now, array &$out, array &$evaluated): void
    {
        $groups = [];
        foreach ($items as $w) {
            if ($w->station_key <= 0 || $w->source_order_id === null || ! in_array($w->status, ['preparing', 'ready'], true)) {
                continue;
            }
            $groups[$w->source_order_id . '|' . $w->station_key][] = $w;
        }
        foreach ($groups as $members) {
            $first = $members[0];
            $st = $stations->get($first->station_key);
            $order = $orders->get($first->source_order_id);
            $fp = 'WF_PREP_OVERDUE|kitchen_order:' . (int) ($order?->quinos_kitchen_order_id ?? 0) . '|station:' . $first->station_key;
            $evaluated[$fp] = 'Every item of the order is ready or cancelled.';
            $t = $this->settings->prepThresholds((int) $first->station_key);
            if ($t['overdue'] <= 0 || $st === null) {
                continue;   // no approved threshold: nothing is assumed
            }
            $late = array_filter($members, function ($w) use ($evidence, $t, $now) {
                $e = $evidence[$w->source_line_id] ?? null;

                return $w->status === 'preparing' && $w->prep_started_at !== null && Quantity::milli($e['active'] ?? 1) > 0 && $w->cancel_notice !== 'required'
                    && $w->prep_started_at->copy()->addSeconds($t['overdue'])->format('Y-m-d H:i:s') <= $now;
            });
            if ($late === []) {
                continue;
            }
            $start = min(array_map(static fn ($w) => $w->prep_started_at->format('Y-m-d H:i:s'), $late));
            $names = array_map(fn ($w) => $lines->get($w->source_line_id)?->description, $late);
            $out[$fp] = [
                'code' => 'WF_PREP_OVERDUE', 'origin' => 'integrity_check', 'fingerprint' => $fp,
                'title' => mb_substr(sprintf('Preparation over %s at %s: order %s', ExceptionRecorder::duration($t['overdue']), $st->name, $order?->order_no ? '#' . $order->order_no : (string) $order?->quinos_kitchen_order_id), 0, 250),
                'quinos_sales_id' => $order?->quinos_sales_id_at_send, 'station' => $st->name, 'subject_at' => $start,
                'subjects' => array_values(array_filter([...array_map(static fn ($w) => ['type' => 'source_line', 'id' => (int) $w->source_line_id], $late),
                    ['type' => 'station', 'id' => $st->id, 'role' => 'related'], $order?->quinos_sales_id_at_send ? ['type' => 'bill', 'id' => (int) $order->quinos_sales_id_at_send, 'role' => 'related'] : null])),
                'details' => ['station_id' => $st->id, 'kitchen_order' => (int) ($order?->quinos_kitchen_order_id ?? 0), 'work_items' => array_values(array_map(static fn ($w) => $w->id, $late)),
                    'items' => array_values(array_filter($names)), 'cluster_at' => $start, 'prep_overdue_seconds' => $t['overdue']],
                'findings' => [
                    ['finding_code' => 'PREP_STARTED', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                        'summary' => sprintf('Preparation started at %s (%s); not ready after %s. The approved threshold for %s is %s.', $start, implode(', ', array_filter($names)),
                            ExceptionRecorder::duration((int) Carbon::parse($start)->diffInSeconds(Carbon::parse($now), true)), $st->name, ExceptionRecorder::duration($t['overdue'])),
                        'source_table' => 'kitchen_work_items', 'observed_at' => $now],
                    IntegrityChecker::paperFinding($now),
                ],
            ];
        }
    }

    // ── Progress against the source ──────────────────────────────────────────────────

    private function progress(Collection $items, Collection $lines, array $evidence, Collection $events, Collection $stations, Collection $orders, string $now, array &$out, array &$evaluated, bool $sourceCurrent = true): void
    {
        $sentTotal = $sourceCurrent ? $this->sentPerSalesLine($items->where('station_key', '>', 0)->pluck('source_line_id')->unique()) : [];
        foreach ($items as $w) {
            if ($w->station_key <= 0) {
                continue;
            }
            $e = $evidence[$w->source_line_id] ?? null;
            $l = $lines->get($w->source_line_id);
            if ($e === null || $l === null) {
                continue;
            }
            $st = $stations->get($w->station_key);
            $order = $orders->get($l->source_order_id);
            $sys = $events->get($w->id) ?? collect();
            $lastChange = $sys->whereIn('event', ['source_cancelled', ...self::REVIEW_EVENTS, 'source_quantity_increased'])->last();
            $explained = $lastChange !== null && $lastChange->event === 'source_cancelled';

            // Progress against the quantity (current Quinos evidence: skipped while collection is stale).
            $fp = 'WF_PROGRESS_QUANTITY_INCONSISTENT|work_item:' . $w->id;
            if ($sourceCurrent) {
                $evaluated[$fp] = 'The recorded progress fits the Quinos quantity again.';
            }
            $over = Quantity::cmp($w->qty_started, $e['active']) > 0;
            $problem = ! $sourceCurrent ? null : match (true) {
                Quantity::cmp($w->qty_started, $e['sent']) > 0 => sprintf('%s started of %s sent.', Quantity::show($w->qty_started), Quantity::show($e['sent'])),
                $over && ! $explained => sprintf('%s started and %s ready, but Quinos now shows %s active (of %s sent) without a confirmed cancellation.',
                    Quantity::show($w->qty_started), Quantity::show($w->qty_ready), Quantity::show($e['active']), Quantity::show($e['sent'])),
                $w->status === 'ready' && Quantity::cmp($w->qty_ready, $e['active']) < 0 => sprintf('Marked ready with %s portion(s), but Quinos now shows %s active.',
                    Quantity::show($w->qty_ready), Quantity::show($e['active'])),
                default => null,
            };
            if ($problem !== null) {
                $out[$fp] = $this->itemDetection('WF_PROGRESS_QUANTITY_INCONSISTENT', $fp, $w, $l, $st, $order, $now,
                    sprintf('Progress inconsistent at %s: %s', $st?->name ?? 'station', $l->description),
                    [['finding_code' => 'PROGRESS_EXCEEDS_SOURCE', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record', 'summary' => $problem,
                        'source_table' => 'kitchen_work_items', 'observed_at' => $now]],
                    ['qty_started' => (float) $w->qty_started, 'qty_ready' => (float) $w->qty_ready, 'active' => $e['active'], 'sent' => $e['sent']]);
            }

            // Phase 5A: Quinos now shows more than was sent, and the rise was observed after the send. Never added to the work.
            $fp = 'WF_QUANTITY_INCREASED|work_item:' . $w->id;
            if ($sourceCurrent) {
                $evaluated[$fp] = 'The Quinos quantity is within what was sent to the kitchen again.';
                $rise = $sys->where('event', 'source_quantity_exceeds_sent')->last();
                $effective = $e['linked'] ? Quantity::sub($e['quantity'], $e['void_quantity'] ?? 0.0) : null;
                $allSent = $sentTotal[$w->source_line_id] ?? $e['sent'];   // a later send of the extra portions is linked to the same sales line
                if ($rise !== null && $e['confirmed'] && $effective !== null && Quantity::cmp($effective, $allSent) > 0) {
                    $out[$fp] = $this->itemDetection('WF_QUANTITY_INCREASED', $fp, $w, $l, $st, $order, $now,
                        sprintf('Quantity increased after sending at %s: %s (%s sent, %s now)', $st?->name ?? 'station', $l->description, Quantity::show($e['sent']), Quantity::show($effective)),
                        [['finding_code' => 'QUANTITY_ROSE', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                            'summary' => sprintf('Quinos now shows %s for this sales line; %s were sent to the kitchen in this send. The rise (Quinos quantity %s → %s) was first observed by the portal at %s.',
                                Quantity::show($effective), Quantity::show($e['sent']), Quantity::show($rise->details['from'] ?? null), Quantity::show($rise->details['to'] ?? null),
                                Carbon::parse($rise->created_at)->format('Y-m-d H:i:s')),
                            'source_table' => 'tbl_sales_lines', 'observed_at' => Carbon::parse($rise->created_at)->format('Y-m-d H:i:s')],
                            ['finding_code' => 'NO_AUTOMATIC_INCREASE', 'evidence_class' => 'confirmed', 'source_kind' => 'rule', 'rule_code' => 'NO_QUANTITY_INCREASE', 'rule_version' => 1,
                                'summary' => sprintf('The station keeps the %s sent: preparation quantities are never increased from a sales-line change. Whether the extra quantity reached the station (another send, paper or in person) is not known from this kitchen record.',
                                    Quantity::show($e['sent'])), 'observed_at' => $now],
                            IntegrityChecker::paperFinding($now)],
                        ['sent' => $e['sent'], 'sent_all_lines' => $allSent, 'quinos_effective' => $effective, 'extra' => Quantity::sub($effective, $allSent), 'rise_event_id' => $rise->id]);
                }
            }

            // Identity after bill movements and edits.
            $fp = 'WF_SOURCE_IDENTITY_UNCERTAIN|work_item:' . $w->id;
            $evaluated[$fp] = 'A supervisor resolved the review.';
            $review = $sys->whereIn('event', self::REVIEW_EVENTS)->last();
            if ($w->needs_review && $review !== null) {
                $out[$fp] = $this->itemDetection('WF_SOURCE_IDENTITY_UNCERTAIN', $fp, $w, $l, $st, $order, $now,
                    sprintf('Identity uncertain at %s: %s', $st?->name ?? 'station', $l->description),
                    [['finding_code' => strtoupper($review->event), 'evidence_class' => 'uncertain', 'source_kind' => 'quinos_snapshot',
                        'summary' => (string) ($review->details['note'] ?? $review->details['moved']['note'] ?? $w->review_reason ?? 'The line changed in Quinos.'),
                        'source_table' => 'kitchen_sales_line_snapshots', 'observed_at' => Carbon::parse($review->created_at)->format('Y-m-d H:i:s')],
                        ['finding_code' => 'PROGRESS_NOT_MOVED', 'evidence_class' => 'confirmed', 'source_kind' => 'rule', 'rule_code' => 'NO_UNCERTAIN_TRANSFER', 'rule_version' => 1,
                            'summary' => sprintf('Recorded progress (%s, %s ready of %s started) stays with this kitchen line. Nothing is moved to another line on an uncertain match.',
                                $w->status, Quantity::show($w->qty_ready), Quantity::show($w->qty_started)), 'observed_at' => $now]],
                    ['review_event' => $review->event, 'moved' => $e['moved']['state']]);
            }
        }
    }

    /**
     * Kitchen line id => what all kitchen lines linked (item link) to the same sales line sent, so a later send of extra
     * portions is not read as an unsent increase. Two queries for any number of lines.
     *
     * @return array<int, float>
     */
    private function sentPerSalesLine(Collection $lineIds): array
    {
        if ($lineIds->isEmpty()) {
            return [];
        }
        $mine = LineLink::query()->whereIn('source_line_id', $lineIds)->where('state', '!=', 'rejected')->where('link_kind', 'item')
            ->pluck('sales_line_snapshot_id', 'source_line_id');
        if ($mine->isEmpty()) {
            return [];
        }
        $totals = LineLink::query()->from('kitchen_line_links as k')->join('kitchen_source_lines as l', 'l.id', '=', 'k.source_line_id')
            ->whereIn('k.sales_line_snapshot_id', $mine->unique()->values())->where('k.state', '!=', 'rejected')->where('k.link_kind', 'item')
            ->where('l.quantity_sent', '>', 0)->groupBy('k.sales_line_snapshot_id')
            ->selectRaw('k.sales_line_snapshot_id as s, SUM(l.quantity_sent) as total')->pluck('total', 's');

        return $mine->mapWithKeys(fn ($sid, $lid) => [(int) $lid => Quantity::of((float) ($totals[$sid] ?? 0))])->all();
    }

    private function itemDetection(string $code, string $fp, WorkItem $w, SourceLine $l, ?Station $st, ?SourceOrder $order, string $now, string $title, array $findings, array $details): array
    {
        return [
            'code' => $code, 'origin' => 'integrity_check', 'fingerprint' => $fp, 'title' => mb_substr($title, 0, 250),
            'quinos_sales_id' => $order?->quinos_sales_id_at_send, 'station' => $st?->name, 'subject_at' => $w->eligible_at?->format('Y-m-d H:i:s') ?? $now,
            'subjects' => array_values(array_filter([['type' => 'source_line', 'id' => (int) $w->source_line_id], $st ? ['type' => 'station', 'id' => $st->id, 'role' => 'related'] : null,
                $order?->quinos_sales_id_at_send ? ['type' => 'bill', 'id' => (int) $order->quinos_sales_id_at_send, 'role' => 'related'] : null])),
            'details' => ['work_item_id' => $w->id, 'station_id' => $st?->id, 'status' => $w->status] + $details,
            'findings' => $findings,
        ];
    }

    // ── Void sends that no voidQuantity explains ─────────────────────────────────────

    private function unattributed(string $since, string $now, array &$out, array &$evaluated): void
    {
        $grace = Carbon::parse($now)->subSeconds((int) ($this->cfg['integrity']['grace_seconds'] ?? 300))->format('Y-m-d H:i:s');
        $neg = SourceLine::query()->where('quantity_sent', '<', 0)->where('first_seen_at', '>=', $since)->where('first_seen_at', '<=', $grace)->get();
        if ($neg->isEmpty()) {
            return;
        }
        $orders = SourceOrder::query()->whereIn('id', $neg->pluck('source_order_id')->filter()->unique())->get()->keyBy('id');
        foreach ($neg->groupBy(fn ($l) => (int) ($orders->get($l->source_order_id)?->quinos_sales_id_at_send ?? 0)) as $bill => $lines) {
            if ($bill === 0) {
                continue;
            }
            $sales = SalesLineSnapshot::query()->where(fn ($q) => $q->where('quinos_sales_id', $bill)->orWhere('quinos_sales_id_first_seen', $bill))->where('quantity', '>', 0)->get();
            $billVoided = (bool) BillSnapshot::query()->where('quinos_sales_id', $bill)->value('void_check');
            foreach ($lines->groupBy(fn ($l) => mb_strtolower(trim((string) $l->description))) as $desc => $group) {
                $fp = 'WF_VOID_UNATTRIBUTED|bill:' . $bill . '|item:' . substr(sha1($desc), 0, 12);
                $evaluated[$fp] = 'A matching voidQuantity is now recorded on the bill.';
                $sent = Quantity::of(abs((float) $group->sum('quantity_sent')));
                $voided = $billVoided ? $sent : Quantity::of((float) $sales->filter(fn ($s) => mb_strtolower(trim((string) $s->description)) === $desc)->sum('void_quantity'));
                if (Quantity::cmp($voided, $sent) >= 0) {
                    continue;
                }
                $first = $group->sortBy('first_seen_at')->first();
                $order = $orders->get($first->source_order_id);
                $out[$fp] = [
                    'code' => 'WF_VOID_UNATTRIBUTED', 'origin' => 'integrity_check', 'fingerprint' => $fp,
                    'title' => mb_substr(sprintf('Void send not attributable: %s × %s on bill %d', Quantity::show($sent), $first->description, $bill), 0, 250),
                    'quinos_sales_id' => $bill, 'subject_at' => $first->first_seen_at->format('Y-m-d H:i:s'),
                    'subjects' => [...$group->map(fn ($l) => ['type' => 'source_line', 'id' => (int) $l->id])->values()->all(), ['type' => 'bill', 'id' => $bill, 'role' => 'related']],
                    'details' => ['bill' => $bill, 'description' => $first->description, 'void_sent' => $sent, 'void_recorded' => $voided, 'kitchen_order' => (int) ($order?->quinos_kitchen_order_id ?? 0)],
                    'findings' => [
                        ['finding_code' => 'VOID_SEND_OBSERVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                            'summary' => sprintf('Quinos sent %s × %s as a cancellation (negative kitchen line) to %s.', Quantity::show($sent), $first->description, trim((string) $first->station_raw)),
                            'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) $first->quinos_kitchen_order_line_id, 'observed_at' => $first->first_seen_at->format('Y-m-d H:i:s')],
                        ['finding_code' => 'NO_MATCHING_VOID', 'evidence_class' => 'uncertain', 'source_kind' => 'rule', 'rule_code' => 'VOID_ATTRIBUTION', 'rule_version' => 1,
                            'summary' => sprintf('Linked sales lines of the bill record %s voided for this item. Which station item the cancellation belongs to cannot be told, so no work item was changed.', Quantity::show($voided)),
                            'observed_at' => $now],
                    ],
                ];
            }
        }
    }
    // ── Modifier cancellations that cannot be placed (Phase 5A) ─────────────────────

    /**
     * A modifier sent inside its item's kitchen line (`modifiers` text, pipe-separated, cut at 255 characters) was voided.
     * If its description is listed more than once, which one was cancelled cannot be told (WF_MODIFIER_AMBIGUOUS). If the
     * text was cut and the description is not in the part kept, whether the station saw it cannot be told
     * (WF_MODIFIER_TRUNCATED). Nothing on the card is changed in either case.
     */
    private function modifiers(Collection $items, Collection $lines, array $evidence, Collection $stations, Collection $orders, string $now, array &$out, array &$evaluated): void
    {
        $byLine = $items->filter(fn ($w) => $w->station_key > 0)->groupBy('source_line_id')
            ->filter(fn ($ws, $lineId) => trim((string) $lines->get($lineId)?->modifiers_raw) !== '');
        if ($byLine->isEmpty()) {
            return;
        }
        // The item's sales line, then its child sales lines (modifiers). A child with a kitchen line of its own is not a text modifier.
        $itemLinks = LineLink::query()->whereIn('source_line_id', $byLine->keys())->where('state', '!=', 'rejected')->where('link_kind', 'item')
            ->pluck('sales_line_snapshot_id', 'source_line_id');
        $parents = SalesLineSnapshot::query()->whereIn('id', $itemLinks->unique()->values())->get(['id', 'quinos_sales_line_id'])->keyBy('id');
        if ($parents->isEmpty()) {
            return;
        }
        $kids = SalesLineSnapshot::query()->whereIn('quinos_parent_id', $parents->pluck('quinos_sales_line_id'))->get();
        $ownLine = $kids->isEmpty() ? collect() : LineLink::query()->whereIn('sales_line_snapshot_id', $kids->pluck('id'))->where('state', '!=', 'rejected')
            ->where('link_kind', 'item')->pluck('sales_line_snapshot_id')->flip();
        $kids = $kids->reject(fn ($k) => $ownLine->has($k->id))->groupBy(fn ($k) => (int) $k->quinos_parent_id);
        $norm = static fn ($t) => mb_strtolower(trim((string) $t));
        foreach ($byLine as $lineId => $ws) {
            $l = $lines->get($lineId);
            $parent = $parents->get($itemLinks[$lineId] ?? 0);
            if ($l === null || $parent === null) {
                continue;
            }
            $children = $kids->get((int) $parent->quinos_sales_line_id) ?? collect();
            $raw = (string) $l->modifiers_raw;
            $parts = array_values(array_filter(array_map($norm, explode('|', $raw)), static fn ($p) => $p !== ''));
            $cut = mb_strlen($raw) >= 255;
            if ($cut) {
                array_pop($parts);   // the last part may itself be cut: it is not a complete modifier name
            }
            $alive = Quantity::milli(($evidence[$lineId] ?? null)['active'] ?? $l->quantity_sent) > 0;
            $st = $stations->get((int) $ws->first()->station_key);
            $order = $orders->get($l->source_order_id);
            foreach ($children as $m) {
                $desc = $norm($m->description);
                $fpA = 'WF_MODIFIER_AMBIGUOUS|source_line:' . $lineId . '|sales_line:' . (int) $m->quinos_sales_line_id;
                $fpT = 'WF_MODIFIER_TRUNCATED|source_line:' . $lineId . '|sales_line:' . (int) $m->quinos_sales_line_id;
                $evaluated[$fpA] = $evaluated[$fpT] = 'The modifier is no longer voided in Quinos, or its item is cancelled as a whole.';
                if (Quantity::milli($m->void_quantity) <= 0 || ! $alive) {
                    continue;   // not voided, or the whole item is cancelled (that is TXN_VOID_AFTER_SEND)
                }
                $listed = count(array_filter($parts, static fn ($p) => $p === $desc));
                $voidedSame = $children->filter(fn ($c) => $norm($c->description) === $desc && Quantity::milli($c->void_quantity) > 0)->count();
                $voided = ['finding_code' => 'MODIFIER_VOIDED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Quinos voided %s × %s, a modifier of %s%s.', Quantity::show($m->void_quantity), $m->description, $l->description,
                        $m->source_void_at ? ' at ' . $m->source_void_at->format('Y-m-d H:i:s') : ''),
                    'source_table' => 'tbl_sales_lines', 'observed_at' => $m->source_void_at?->format('Y-m-d H:i:s') ?? $now];
                $base = ['origin' => 'integrity_check', 'quinos_sales_id' => $order?->quinos_sales_id_at_send, 'station' => $st?->name,
                    'subject_at' => $m->source_void_at?->format('Y-m-d H:i:s') ?? $now,
                    'subjects' => array_values(array_filter([['type' => 'source_line', 'id' => (int) $lineId], $st ? ['type' => 'station', 'id' => $st->id, 'role' => 'related'] : null,
                        $order?->quinos_sales_id_at_send ? ['type' => 'bill', 'id' => (int) $order->quinos_sales_id_at_send, 'role' => 'related'] : null])),
                    'details' => ['source_line_id' => (int) $lineId, 'work_items' => $ws->pluck('id')->values()->all(), 'modifier_sales_line' => (int) $m->quinos_sales_line_id,
                        'modifier' => $m->description, 'listed' => $listed, 'modifiers_length' => mb_strlen($raw)]];
                if ($listed > 1 && $voidedSame < $listed) {
                    $out[$fpA] = $base + ['code' => 'WF_MODIFIER_AMBIGUOUS', 'fingerprint' => $fpA,
                        'title' => mb_substr(sprintf('Voided modifier listed %d times: %s on %s', $listed, $m->description, $l->description), 0, 250),
                        'findings' => [$voided, ['finding_code' => 'MODIFIER_REPEATED', 'evidence_class' => 'uncertain', 'source_kind' => 'rule', 'rule_code' => 'MODIFIER_ATTRIBUTION', 'rule_version' => 1,
                            'summary' => sprintf('The kitchen record lists "%s" %d times on this item, and %d of them are voided in Quinos. Which one was cancelled cannot be told, so the card is not changed. A supervisor tells the station.',
                                $m->description, $listed, $voidedSame), 'observed_at' => $now], IntegrityChecker::paperFinding($now)]];
                } elseif ($listed === 0 && $cut) {
                    $out[$fpT] = $base + ['code' => 'WF_MODIFIER_TRUNCATED', 'fingerprint' => $fpT,
                        'title' => mb_substr(sprintf('Voided modifier beyond the cut kitchen text: %s on %s', $m->description, $l->description), 0, 250),
                        'findings' => [$voided, ['finding_code' => 'MODIFIERS_TRUNCATED', 'evidence_class' => 'unavailable', 'source_kind' => 'rule', 'rule_code' => 'MODIFIER_TEXT_CUT', 'rule_version' => 1,
                            'summary' => sprintf('The kitchen record keeps only the first 255 characters of the modifiers, and "%s" is not in the part kept. Whether the station saw this modifier, and so what the cancellation changes, cannot be told from the kitchen record. The card is not changed.',
                                $m->description), 'observed_at' => $now], IntegrityChecker::paperFinding($now)]];
                }
            }
        }
    }

    // ── A void recorded in Quinos with no void send collected (Phase 5A, info) ──────

    /**
     * Quinos records a void as a negative sales line and, by code, sends a negative kitchen line to the display (not verified on
     * production). When the item had been sent to the kitchen and no void send is collected within the grace period, this is
     * recorded as information only. A missing void send never proves the station was not told: a paper void slip, the screen
     * and a spoken message cannot be observed. The cancellation itself is taken from voidQuantity; nothing is changed here.
     */
    private function voidNotObserved(string $since, string $now, array &$out, array &$evaluated): void
    {
        $grace = (int) ($this->cfg['integrity']['grace_seconds'] ?? 300);
        $cutoff = Carbon::parse($now)->subSeconds($grace)->format('Y-m-d H:i:s');
        $neg = SalesLineSnapshot::query()->where('quantity', '<', 0)->where('type', 1)->where('first_seen_at', '>=', $since)->where('first_seen_at', '<=', $cutoff)->get();
        if ($neg->isEmpty()) {
            return;
        }
        $periods = CoveragePeriod::query()->where('stream', KitchenSync::LINES)->get();
        $covered = static fn (string $from, string $to) => $periods->contains(fn ($p) => $p->covered_from->format('Y-m-d H:i:s') <= $from
            && ($p->covered_to === null || $p->covered_to->format('Y-m-d H:i:s') >= $to));
        $norm = static fn ($t) => mb_strtolower(trim((string) $t));
        foreach ($neg->groupBy(fn ($n) => (int) $n->quinos_sales_id) as $bill => $voids) {
            $orders = SourceOrder::query()->where('quinos_sales_id_at_send', $bill)->pluck('id');
            $kitchen = $orders->isEmpty() ? collect() : SourceLine::query()->whereIn('source_order_id', $orders)->get(['id', 'source_order_id', 'quinos_kitchen_order_line_id', 'description', 'quantity_sent', 'station_raw']);
            foreach ($voids->groupBy(fn ($n) => $norm($n->description)) as $desc => $group) {
                $fp = 'TXN_VOID_NOT_OBSERVED|bill:' . $bill . '|item:' . substr(sha1($desc), 0, 12);
                $evaluated[$fp] = 'A void send for this item is now collected.';
                $sent = $kitchen->filter(fn ($k) => (float) $k->quantity_sent > 0 && $norm($k->description) === $desc);
                if ($sent->isEmpty()) {
                    continue;   // never sent to the kitchen display: no void send is expected
                }
                $voidSales = Quantity::of(abs((float) $group->sum('quantity')));
                $voidSent = Quantity::of(abs((float) $kitchen->filter(fn ($k) => (float) $k->quantity_sent < 0 && $norm($k->description) === $desc)->sum('quantity_sent')));
                if (Quantity::cmp($voidSent, $voidSales) >= 0) {
                    continue;
                }
                $first = $group->sortBy('first_seen_at')->first();
                $from = $first->first_seen_at->format('Y-m-d H:i:s');
                if (! $covered($from, Carbon::parse($from)->addSeconds($grace)->format('Y-m-d H:i:s'))) {
                    continue;   // kitchen lines were not monitored throughout: cannot be assessed
                }
                $out[$fp] = [
                    'code' => 'TXN_VOID_NOT_OBSERVED', 'origin' => 'integrity_check', 'fingerprint' => $fp,
                    'title' => mb_substr(sprintf('No void send collected: %s × %s on bill %d', Quantity::show($voidSales), $first->description, $bill), 0, 250),
                    'quinos_sales_id' => $bill, 'subject_at' => $from,
                    'subjects' => [...$sent->map(fn ($k) => ['type' => 'source_line', 'id' => (int) $k->id])->values()->all(), ['type' => 'bill', 'id' => $bill, 'role' => 'related']],
                    'details' => ['bill' => $bill, 'description' => $first->description, 'void_recorded' => $voidSales, 'void_sends_collected' => $voidSent,
                        'void_sales_lines' => $group->pluck('quinos_sales_line_id')->map(fn ($v) => (int) $v)->values()->all()],
                    'findings' => [
                        ['finding_code' => 'VOID_LINE_RECORDED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                            'summary' => sprintf('Quinos recorded %s × %s as voided on bill %d (negative sales line, first observed %s).', Quantity::show($voidSales), $first->description, $bill, $from),
                            'source_table' => 'tbl_sales_lines', 'source_id' => (int) $first->quinos_sales_line_id, 'observed_at' => $from],
                        ['finding_code' => 'SENT_TO_KITCHEN', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                            'summary' => sprintf('The item had been sent to the kitchen display: %s.', $sent->map(fn ($k) => Quantity::show($k->quantity_sent) . ' × ' . $k->description . ' to ' . trim((string) $k->station_raw))->implode('; ')),
                            'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) $sent->first()->quinos_kitchen_order_line_id, 'observed_at' => $now],
                        ['finding_code' => 'NO_VOID_SEND_COLLECTED', 'evidence_class' => 'unavailable', 'source_kind' => 'rule', 'rule_code' => 'NO_CANCEL_COMMUNICATION_INFERENCE', 'rule_version' => 1,
                            'summary' => sprintf('No negative kitchen line (the void send to the display) was collected for it within %s. This does NOT show that the station was not told: '
                                . 'whether Quinos sends void lines to the display is not verified on production, and a paper void slip, the screen or a spoken message cannot be observed. '
                                . 'The cancellation itself is taken from voidQuantity; nothing was changed.', ExceptionRecorder::duration($grace)),
                            'observed_at' => $now],
                        IntegrityChecker::paperFinding($now),
                    ],
                ];
            }
        }
    }
}
