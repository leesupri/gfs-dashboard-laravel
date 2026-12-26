<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\MatchGroup;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\SalesLineHistory;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Routing\ConfigChangeLog;
use App\Services\Kitchen\Routing\ConfigObservation;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Routing\ExpectedRouting;
use App\Services\Kitchen\Routing\NoPreparationPolicy;
use App\Services\Kitchen\Routing\StationMap;
use App\Services\Kitchen\Routing\StationResolver;
use App\Services\Kitchen\Sync\ActivitySync;
use App\Services\Kitchen\Sync\KitchenSync;
use App\Services\Kitchen\Sync\SalesSync;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Integrity checks over the LOCAL snapshots (order-integrity.md, 3; exception-management.md, 7).
 * It never reads Quinos. Each check returns detections keyed by fingerprint; the recorder groups
 * repeated detections. Before an exception's condition is treated as cleared, its own subject is
 * evaluated again (a subject that merely left the look-back window is not "cleared").
 */
final class IntegrityChecker
{
    /** Codes whose condition can stop holding. Coverage gaps, removals, routing and bursts are historical facts. */
    public const CLEARABLE = ['TXN_SALES_LINE_ORPHANED', 'TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED', 'TXN_UNLOGGED_MOVE_CANDIDATE', 'TXN_GROUP_SHORT', 'TXN_DUPLICATE_KITCHEN_RECORD', 'TXN_QUANTITY_MISMATCH',
        'TXN_LINK_LOW_CONFIDENCE', 'TXN_KITCHEN_LINE_UNLINKED', 'TXN_KITCHEN_LINE_MOVED_OUT', 'COL_COLLECTOR_STALE', 'TXN_ROUTING_UNCERTAIN', 'COL_KITCHEN_STREAM_DELAYED'];

    /** Codes folded into bursts. */
    /** Phase 6D reliability (P6): missing-record findings grouped per bill and incident (BILL_INCIDENT). */
    public const INCIDENT_CODES = ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED', 'TXN_GROUP_SHORT'];

    public const BURST_CODES = ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED', 'TXN_KITCHEN_LINE_UNLINKED', 'TXN_LINK_LOW_CONFIDENCE', 'TXN_SOURCE_REMOVED_UNEXPECTEDLY'];

    /** Resolver results raised as ROUTING_STATION_UNRESOLVED. */
    private const BAD_ROUTING = ['ambiguous', 'unknown', 'config_mismatch', 'truncated'];

    /** Collector-stored statuses that need the resolver; exact and empty lines are settled already. */
    private const RESOLVE_STATUSES = ['ambiguous', 'unknown', 'config_mismatch', 'truncated'];

    private string $now;
    private string $cutoff;
    private ?string $lastSuccess = null;
    private CoverageTracker $coverage;
    /** @var array<int, string> */
    private array $printerNames = [];
    private NoPreparationPolicy $rules;
    private array $stats = [];
    private ConfigTimeline $timeline;
    private ?StationResolver $resolver = null;
    private ExpectedRouting $expected;
    /** @var array<int, true> kitchen source line ids reported as part of an unlogged-move candidate in this run */
    private array $moveCandidates = [];
    /** @var array<string, list<SourceLine>>|null unlinked kitchen lines by description */
    private ?array $unlinkedByDesc = null;
    private bool $kitchenBacklog = false;

    /**
     * Phase 6C.2D (Part 3): evidence still being collected. A stream with a backlog (catch-up still reading) may hold
     * the record that explains a finding: the kitchen record itself (kitchen_lines), a transfer, a bill movement or a
     * Back Office save (activity_logs), or a sales line that moved to another bill (sales_lines). A subject whose
     * evidence is pending is neither reported nor cleared: an open finding about it is held as it is, and the subject
     * is evaluated again once the streams have caught up, however long that takes (STATE_STREAM keeps the earliest
     * pending time, which widens the next run's scope).
     *
     * @var array<string, bool> kitchen, activity, sales => backlog
     */
    private array $backlog = [];

    /** @var array<string, string> "type:id" => earliest time the subject's scope query uses (first_seen_at or updated_at) */
    private array $pending = [];

    /** @var array<string, array{code: string, title: string}> "type:id" => the detection of this run whose primary subject it is */
    private array $detectedSubjects = [];

    private ?ConfigChangeLog $changeLog = null;

    /** Phase 6E.4B: start of a pause of the scheduled collector by configuration, kept for the gap's reason (null: none) */
    private ?string $pausedSince = null;

    /**
     * Phase 6E.4B (Part D): the shared delay of the kitchen-record stream measured at the start of this run.
     *
     * @var array{seconds: int, lag_seconds: ?int, pairs: int, silent_seconds: int, silent_bills: int, last_kitchen_seen_at: ?string, basis: ?string}
     */
    private array $streamDelay = ['seconds' => 0, 'lag_seconds' => null, 'pairs' => 0, 'silent_seconds' => 0, 'silent_bills' => 0, 'last_kitchen_seen_at' => null, 'basis' => null];

    /** @var list<array{type: string, id: int, bill: int, item: string, lines: int, first_seen_at: string, verify_by: string}> waiting for verification */
    private array $verification = [];

    /** @var int items raised in this run after waiting the longest verification time while the shared delay persists */
    private int $escalated = 0;

    /** The collector-state row in which the checker keeps its pending-evidence scope (no collector stream uses it). */
    public const STATE_STREAM = 'integrity_check';

    public function __construct(private readonly ExceptionRecorder $recorder, private readonly array $cfg)
    {
    }

    /** @return array<string, mixed> */
    public function run(string $now): array
    {
        $this->prepare($now);
        $runId = 'check-' . Carbon::parse($now)->format('YmdHis');
        $since = Carbon::parse($now)->subHours((int) $this->cfg['exceptions']['check_lookback_hours'])->format('Y-m-d H:i:s');
        // Phase 6C.2D: subjects whose evidence was pending at an earlier run are evaluated however old they are now.
        $pendingSince = (CollectorState::query()->find(self::STATE_STREAM)?->extra ?? [])['pending_since'] ?? null;
        $windowSince = $since;
        if (is_string($pendingSince) && $pendingSince < $since) {
            $since = $pendingSince;
        }

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($now, $runId, $since, $windowSince) {
            $detections = $this->notObserved(SalesLineSnapshot::query()->where('first_seen_at', '>=', $since))
                + $this->groups(MatchGroup::query()->where('updated_at', '>=', $since))
                + $this->kitchenLines(SourceLine::query()->where(fn ($q) => $q->where('first_seen_at', '>=', $since)
                    ->orWhere('removed_detected_at', '>=', $since)))
                + $this->routing(SourceLine::query()->where('first_seen_at', '>=', $since))
                + $this->legacyActivity(SourceLine::query()->where('first_seen_at', '>=', $since))
                + $this->recordsVsRouting(SourceLine::query()->where('first_seen_at', '>=', $since))
                + $this->coverageGaps($since)
                + $this->collectorStale()
                + $this->changedAfterClose($since)
                + $this->streamDelayDetection();   // last: it reports what the checks above held for verification

            $skipped = $this->stats;   // before re-evaluation adds to the counters
            $results = ['created' => 0, 'observed' => 0, 'recurred' => 0];
            foreach ($detections as $d) {
                $results[$this->recorder->observe($d, $now, $runId)]++;
            }
            $this->detectedSubjects = [];
            foreach ($detections as $d) {
                $primary = collect($d['subjects'] ?? [])->first(fn ($x) => ! isset($x['role']));
                if ($primary !== null) {
                    $this->detectedSubjects[$primary['type'] . ':' . $primary['id']] ??= ['code' => $d['code'], 'title' => (string) ($d['title'] ?? '')];
                }
            }
            [$cleared, $held] = $this->clear(array_keys($detections), $since);
            $pending = $this->savePending($now);
            // Phase 6D reliability (P6): a bill's missing-record findings that happened together form one incident; bursts are then
            // grouped by when things happened (bill incidents included), never by when they were found.
            $byBill = $this->recorder->groupBillIncidents(self::INCIDENT_CODES, $since, $now, $runId);
            $grouped = $this->recorder->groupBursts([...self::BURST_CODES, 'BILL_INCIDENT'], $now, $runId);
            $byCause = $this->recorder->groupByCause(['TXN_ROUTING_UNCERTAIN', 'ROUTING_STATION_UNRESOLVED', 'TXN_POSSIBLE_NOT_OBSERVED'], $since, $now, $runId);

            return ['run' => $runId, 'detections' => count($detections)] + $results
                + ['cleared' => $cleared, 'held_evidence_pending' => $held, 'grouped_in_bursts' => $grouped, 'grouped_by_bill' => $byBill, 'grouped_by_cause' => $byCause, 'skipped' => $skipped,
                    'scope_since' => $since, 'scope_widened' => $since !== $windowSince, 'evidence_pending' => $pending];
        });
    }

    private function prepare(string $now): void
    {
        $this->now = $now;
        $this->cutoff = Carbon::parse($now)->subSeconds((int) $this->cfg['integrity']['grace_seconds'])->format('Y-m-d H:i:s');
        $this->lastSuccess = CollectorState::query()->find(KitchenSync::LINES)?->last_success_at?->format('Y-m-d H:i:s');
        $this->coverage = new CoverageTracker((int) $this->cfg['collector']['coverage_max_lag_seconds']);
        $this->printerNames = PrinterSnapshot::query()->orderBy('observed_from')->get(['quinos_printer_id', 'name'])
            ->mapWithKeys(fn ($p) => [(int) $p->quinos_printer_id => trim((string) $p->name)])->all();
        $this->rules = NoPreparationPolicy::load();
        $this->timeline = new ConfigTimeline();
        // The station resolver reads the portal station mapping; before the Phase 2 migrations it is not available.
        $this->resolver = StationMap::tablesReady() ? new StationResolver($this->timeline, new StationMap()) : null;
        $this->expected = new ExpectedRouting($this->timeline, (int) ($this->cfg['routing']['terminal_cache_seconds'] ?? 0),
            (int) $this->cfg['routing']['change_window_seconds'], (int) ($this->cfg['routing']['evidence_tolerance_seconds'] ?? 900));
        $this->moveCandidates = [];
        $this->unlinkedByDesc = null;
        $this->followingParent = [];
        // A kitchen-line backlog (catch-up still reading) means a missing record may simply not be collected yet.
        $this->kitchenBacklog = (bool) ((CollectorState::query()->find(KitchenSync::LINES)?->extra ?? [])['backlog'] ?? false);
        $this->backlog = ['kitchen' => $this->kitchenBacklog,
            'activity' => (bool) ((CollectorState::query()->find(ActivitySync::STREAM)?->extra ?? [])['backlog'] ?? false),
            'sales' => (bool) ((CollectorState::query()->find(SalesSync::LINES)?->extra ?? [])['backlog'] ?? false)];
        $this->pending = [];
        $this->detectedSubjects = [];
        $this->pausedSince = (CollectorState::query()->find(self::STATE_STREAM)?->extra ?? [])['collector_paused_since'] ?? null;
        $this->verification = [];
        $this->escalated = 0;
        $this->streamDelay = $this->measureStreamDelay();
        $this->changeLog = new ConfigChangeLog();
        $this->stats = ['outside_coverage' => 0, 'within_grace' => 0, 'excluded_by_rule' => 0, 'routing_basis_unavailable' => 0,
            'bill_voided' => 0, 'in_short_group' => 0, 'routing_changed_near_send' => 0, 'not_routed' => 0, 'not_routed_before_logged_change' => 0, 'kitchen_backlog' => 0,
            'activity_backlog' => 0, 'sales_backlog' => 0, 'unlogged_move_candidate' => 0, 'short_group_move_candidate' => 0, 'kitchen_stream_delayed' => 0];
    }

    private function skip(string $why): void
    {
        $this->stats[$why] = ($this->stats[$why] ?? 0) + 1;
    }

    /**
     * Phase 6C.2D: the first of these streams that still has a backlog (kitchen_backlog, activity_backlog or
     * sales_backlog), or null when the evidence they hold is complete. A pending subject is remembered: held, not
     * cleared, and in scope again at the next run.
     *
     * @param list<string> $streams kitchen, activity, sales
     */
    private function evidencePending(string $type, int $id, ?\DateTimeInterface $scopeAt, array $streams): ?string
    {
        foreach ($streams as $stream) {
            if ($this->backlog[$stream] ?? false) {
                $at = $scopeAt?->format('Y-m-d H:i:s') ?? $this->now;
                $key = $type . ':' . $id;
                $this->pending[$key] = isset($this->pending[$key]) ? min($this->pending[$key], $at) : $at;

                return $stream . '_backlog';
            }
        }

        return null;
    }

    /**
     * Keep (or clear) the earliest time of a subject whose evidence is still pending, for the next run's scope.
     *
     * @return array{subjects: int, since: ?string, streams: list<string>}
     */
    private function savePending(string $now): array
    {
        $since = $this->pending === [] ? null : min($this->pending);
        $state = CollectorState::query()->find(self::STATE_STREAM);
        $extra = $state?->extra ?? [];
        $previous = $extra['pending_since'] ?? null;
        // Phase 6E.4B: the pause note (collector switched off by configuration) is kept until collection is current again
        $pause = $this->pausedSince;
        $changed = $since !== $previous || $pause !== ($extra['collector_paused_since'] ?? null);
        if ($changed && ($state !== null || $since !== null || $pause !== null)) {
            $state ??= new CollectorState(['stream' => self::STATE_STREAM, 'consecutive_failures' => 0]);
            $state->extra = ['pending_since' => $since, 'pending_subjects' => count($this->pending), 'updated_by_check_at' => $now]
                + ($pause !== null ? ['collector_paused_since' => $pause] : []);
            $state->save();
        }

        return ['subjects' => count($this->pending), 'since' => $since, 'streams' => array_keys(array_filter($this->backlog))];
    }

    // ── Phase 6E.4B (Part C): bills changed after they closed ─────────────────────────

    /**
     * A bill that changed after the portal saw it close: reopened, or its lines or values changed while it stayed closed
     * (found by the bounded closed-bill re-read). Always for a supervisor to review: nothing is corrected or backdated. The
     * time of each change is when the portal first observed it; when it was made in Quinos is not recorded. Kitchen work
     * already done is never changed by it (the work-item reconciler records its own events). One finding per bill and
     * close, updated as further changes are observed; never cleared (it is a historical fact).
     *
     * @return array<string, array<string, mixed>>
     */
    private function changedAfterClose(string $since): array
    {
        $lineRows = SalesLineHistory::query()->where('observed_at', '>=', $since)->orderBy('id')->get();
        $billRows = BillHistory::query()->where('observed_at', '>=', $since)->orderBy('id')->get();
        if ($lineRows->isEmpty() && $billRows->isEmpty()) {
            return [];
        }
        $lines = SalesLineSnapshot::query()->whereIn('id', $lineRows->pluck('sales_line_snapshot_id')->unique())->get()->keyBy('id');
        $byBill = [];
        foreach ($lineRows as $h) {
            $l = $lines->get($h->sales_line_snapshot_id);
            if ($l === null) {
                continue;
            }
            $bills = [(int) $l->quinos_sales_id];
            if ($h->field === 'quinos_sales_id' && is_numeric($h->old_value)) {
                $bills[] = (int) $h->old_value;   // a line moved off a bill changes that bill too
            }
            foreach (array_unique($bills) as $b) {
                $byBill[$b][] = ['at' => $h->observed_at->format('Y-m-d H:i:s'), 'what' => 'line', 'line' => (int) $l->quinos_sales_line_id,
                    'item' => (string) $l->description, 'field' => $h->field, 'old' => $h->old_value, 'new' => $h->new_value];
            }
        }
        $snapIds = $billRows->pluck('bill_snapshot_id')->unique();
        $snapBills = BillSnapshot::query()->whereIn('id', $snapIds)->pluck('quinos_sales_id', 'id');
        foreach ($billRows as $h) {
            $b = (int) ($snapBills[$h->bill_snapshot_id] ?? 0);
            if ($b > 0) {
                $byBill[$b][] = ['at' => $h->observed_at->format('Y-m-d H:i:s'), 'what' => 'bill', 'field' => $h->field, 'old' => $h->old_value, 'new' => $h->new_value];
            }
        }
        $out = [];
        foreach (BillSnapshot::query()->whereIn('quinos_sales_id', array_keys($byBill) ?: [0])->get() as $bill) {
            $closedAt = $bill->closed_seen_at?->format('Y-m-d H:i:s');
            $rows = $byBill[(int) $bill->quinos_sales_id];
            $reopen = array_values(array_filter($rows, fn ($r) => $r['what'] === 'bill' && $r['field'] === 'closed' && (string) $r['old'] === '1' && (string) $r['new'] === '0'));
            $whileClosed = $bill->closed && $closedAt !== null ? array_values(array_filter($rows, fn ($r) => $r['at'] > $closedAt)) : [];
            if ($reopen === [] && $whileClosed === []) {
                continue;
            }
            $changes = array_merge($reopen, $whileClosed);
            usort($changes, fn ($a, $b) => $a['at'] <=> $b['at']);
            $first = $changes[0]['at'];
            $fp = 'TXN_CHANGED_AFTER_CLOSE|' . $bill->quinos_sales_id . '|' . ($whileClosed !== [] ? $closedAt : $reopen[0]['at']);
            $kinds = array_unique(array_map(fn ($r) => self::changeKind($r), $changes));
            $out[$fp] = ['code' => 'TXN_CHANGED_AFTER_CLOSE', 'origin' => 'integrity_check', 'fingerprint' => $fp,
                'title' => sprintf('Bill %d changed after it closed: %s', $bill->quinos_sales_id, implode(', ', $kinds)),
                'quinos_sales_id' => (int) $bill->quinos_sales_id, 'subject_at' => $first,
                'subjects' => [['type' => 'bill', 'id' => (int) $bill->quinos_sales_id]],
                'details' => ['bill' => (int) $bill->quinos_sales_id, 'closed_seen_at' => $closedAt, 'reopened' => $reopen !== [],
                    'first_observed_at' => $first, 'changes' => array_slice($changes, 0, 40)],
                'findings' => [['finding_code' => 'CHANGED_AFTER_CLOSE', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                    'summary' => sprintf('Bill %d was seen closed at %s. %d change(s) were first observed after that, the first at %s (%s). '
                        . 'The time shown is when the portal observed the change; when it was made in Quinos is not recorded, and nothing is backdated.',
                        $bill->quinos_sales_id, $closedAt ?? 'an unknown time', count($changes), $first, implode('; ', array_map(fn ($r) => self::changeText($r), array_slice($changes, 0, 5)))),
                    'source_table' => 'kitchen_sales_line_history', 'source_at' => $first, 'observed_at' => $this->now],
                    ['finding_code' => 'CHANGED_AFTER_CLOSE_REVIEW', 'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                        'summary' => 'Whether this was a correction, a late addition or a cancellation is for a supervisor to decide. Kitchen work already recorded is not changed by it.',
                        'observed_at' => $this->now]]];
        }

        return $out;
    }

    private static function changeKind(array $r): string
    {
        return match (true) {
            $r['what'] === 'bill' && $r['field'] === 'closed' => 'reopened',
            $r['what'] === 'bill' => 'bill ' . str_replace('_', ' ', $r['field']),
            $r['field'] === 'void_quantity' => 'cancellation',
            $r['field'] === 'quantity' => 'quantity changed',
            $r['field'] === 'quinos_sales_id' => 'line moved',
            default => 'line ' . str_replace('_', ' ', $r['field']),
        };
    }

    private static function changeText(array $r): string
    {
        $what = $r['what'] === 'line' ? sprintf('line %d %s', $r['line'], trim($r['item'])) : 'bill';

        return sprintf('%s %s %s to %s', $what, str_replace('_', ' ', $r['field']), $r['old'] ?? 'none', $r['new'] ?? 'none');
    }

    // ── Phase 6E.4B (Part D): kitchen records delayed for everyone ──────────────────

    /**
     * How late the kitchen-record stream is relative to the sales lines, from two kinds of evidence that need no terminal
     * clock correction:
     *  1. lag: for kitchen records linked to their sales line and first read in the window, the time between reading the
     *     sales line and reading its kitchen record, less the time between their own Quinos times (both written by the
     *     same terminal, so the clock offset cancels). Normally both are read in the same cycle; a stalled or slow writer
     *     shows here. The second largest of the 5 pairs read most recently (from at least 3): older normal pairs do not
     *     hide a delay that is starting, and a single slow record does not make one.
     *  2. silence: no kitchen record read at all for a while, although sales lines that need one were read on two or more
     *     bills since the last one. Silence alone (a quiet period) proves nothing and is not used.
     * Records read by reconciliation or catch-up (observed late) are not live evidence and are left out.
     *
     * @return array{seconds: int, lag_seconds: ?int, pairs: int, silent_seconds: int, silent_bills: int, last_kitchen_seen_at: ?string, basis: ?string}
     */
    private function measureStreamDelay(): array
    {
        $cfg = $this->cfg['integrity'];
        $min = (int) ($cfg['stream_delay_min_seconds'] ?? 60);
        $now = Carbon::parse($this->now);
        $from = $now->copy()->subSeconds((int) ($cfg['stream_delay_window_seconds'] ?? 1200))->format('Y-m-d H:i:s');
        $pairs = DB::connection((string) config('kitchen.app_connection'))->table('kitchen_line_links as l')
            ->join('kitchen_source_lines as k', 'k.id', '=', 'l.source_line_id')
            ->join('kitchen_sales_line_snapshots as s', 's.id', '=', 'l.sales_line_snapshot_id')
            ->where('l.state', '!=', 'rejected')->where('l.link_kind', 'item')->where('k.observed_late', false)->where('s.observed_late', false)
            ->whereBetween('k.first_seen_at', [$from, $this->now])->whereNotNull('k.source_created_at')->whereNotNull('s.source_created_at')
            ->orderByDesc('k.first_seen_at')->orderByDesc('k.id')->limit(5)
            ->get(['k.first_seen_at as kf', 's.first_seen_at as sf', 'k.source_created_at as kc', 's.source_created_at as sc']);
        $lags = $pairs->map(fn ($p) => max(0, (strtotime((string) $p->kf) - strtotime((string) $p->sf)) - max(0, strtotime((string) $p->kc) - strtotime((string) $p->sc))))
            ->sort()->values();
        $lag = $lags->count() >= 3 ? (int) $lags[$lags->count() - 2] : null;   // the second largest: two late records, not one

        $lastKitchen = SourceLine::query()->where('observed_late', false)->where('first_seen_at', '<=', $this->now)->max('first_seen_at');
        $silent = 0;
        $bills = 0;
        if ($lastKitchen !== null && $now->diffInSeconds(Carbon::parse($lastKitchen), true) >= 2 * $min) {
            // only sales lines read live: lines read by catch-up or reconciliation arrive in bulk after the kitchen backlog
            // and say nothing about the kitchen stream (Phase 6E.4B regression on the 23-25 Dec catch-up)
            $bills = SalesLineSnapshot::query()->where('observed_late', false)->where('first_seen_at', '>', Carbon::parse($lastKitchen)->addSeconds($min)->format('Y-m-d H:i:s'))
                ->where('first_seen_at', '<=', $this->now)->where('type', 1)->whereNull('quinos_parent_id')->where('presence', 'present')
                ->where('quantity', '>', 0)->whereNotNull('kds_printer_ids')->where('quinos_sales_id', '>', 0)->distinct()->count('quinos_sales_id');
            $silent = $bills >= 2 ? (int) $now->diffInSeconds(Carbon::parse($lastKitchen), true) : 0;
        }
        $lagUsed = $lag !== null && $lag >= $min ? $lag : 0;
        $seconds = max($lagUsed, $silent);

        return ['seconds' => $seconds, 'lag_seconds' => $lag, 'pairs' => $lags->count(), 'silent_seconds' => $silent, 'silent_bills' => $bills,
            'last_kitchen_seen_at' => $lastKitchen === null ? null : Carbon::parse($lastKitchen)->format('Y-m-d H:i:s'),
            'basis' => $seconds === 0 ? null : ($silent >= $lagUsed ? 'silence' : 'lag')];
    }

    /**
     * Hold a subject that would be raised as missing while the shared delay lasts and it has waited less than grace + the
     * measured delay (capped at the escalation limit). Callers hold only subjects read live: a line read by catch-up is
     * retrospective, and a delay of the live stream says nothing about it. It stays in scope and is held, never cleared, so a finding raised
     * before the delay was seen keeps its state.
     */
    private function awaitingVerification(string $type, int $id, \DateTimeInterface $firstSeen, int $bill, string $item, int $lines): bool
    {
        $delay = (int) $this->streamDelay['seconds'];
        if ($delay <= 0) {
            return false;
        }
        $cap = (int) ($this->cfg['integrity']['stream_delay_escalation_seconds'] ?? 900);
        $verifyBy = Carbon::instance($firstSeen)->addSeconds((int) $this->cfg['integrity']['grace_seconds'] + min($delay, $cap));
        if ($verifyBy->format('Y-m-d H:i:s') <= $this->now) {
            return false;   // waited the longest verification time: raised, with the delay noted
        }
        $this->skip('kitchen_stream_delayed');
        $key = $type . ':' . $id;
        $at = Carbon::instance($firstSeen)->format('Y-m-d H:i:s');
        $this->pending[$key] = isset($this->pending[$key]) ? min($this->pending[$key], $at) : $at;
        $this->verification[] = ['type' => $type, 'id' => $id, 'bill' => $bill, 'item' => mb_substr($item, 0, 80), 'lines' => $lines,
            'first_seen_at' => $at, 'verify_by' => $verifyBy->format('Y-m-d H:i:s')];

        return true;
    }

    /** A finding raised while the shared delay persists says so: it may still be a late record, and it clears if one arrives. */
    private function noteEscalation(array &$d, \DateTimeInterface $firstSeen): void
    {
        $i = $this->cfg['integrity'];
        $recent = Carbon::instance($firstSeen)->addSeconds((int) $i['grace_seconds'] + (int) ($i['stream_delay_escalation_seconds'] ?? 900)
            + (int) ($i['stream_delay_window_seconds'] ?? 1200))->format('Y-m-d H:i:s') >= $this->now;
        if ((int) $this->streamDelay['seconds'] <= 0 || ! $recent) {
            return;   // no shared delay, or an older item the delay did not hold
        }
        $this->escalated++;
        $d['findings'][] = ['finding_code' => 'KITCHEN_STREAM_DELAYED', 'evidence_class' => 'uncertain', 'source_kind' => 'portal_record',
            'summary' => sprintf('Kitchen records were arriving late for all orders at the time (%s). This item waited the longest verification time and is raised so it is not hidden; it may still be a late record and clears by itself if one arrives.',
                $this->delayText()),
            'source_table' => 'kitchen_line_links', 'observed_at' => $this->now];
    }

    private function delayText(): string
    {
        $d = $this->streamDelay;

        return $d['basis'] === 'silence'
            ? sprintf('no kitchen record read for %s while orders on %d bills continued', ExceptionRecorder::duration((int) $d['silent_seconds']), $d['silent_bills'])
            : sprintf('linked kitchen records read about %s after their sales lines, from %d recent records', ExceptionRecorder::duration((int) $d['lag_seconds']), $d['pairs']);
    }

    /**
     * One system finding while items wait for verification because of the shared delay (none otherwise; it clears by
     * itself when the delay is over). It lists the items waiting, at most 50, and when each will be raised if its kitchen
     * record still has not arrived.
     *
     * @return array<string, array<string, mixed>>
     */
    private function streamDelayDetection(): array
    {
        $open = ExceptionCase::query()->where('code', 'COL_KITCHEN_STREAM_DELAYED')->whereNull('condition_cleared_at')->orderByDesc('id')->first(['fingerprint', 'subject_at']);
        if ($this->verification === []) {
            // one warning per delay: between two waves of orders nothing may be held for a check while records are still
            // late (25 Dec replay: one stall gave two warnings 5 minutes apart). It ends when the delay itself ends.
            if ($open === null || (int) $this->streamDelay['seconds'] <= 0) {
                return [];
            }
        }
        $since = $this->verification === [] ? Carbon::parse($open->subject_at)->format('Y-m-d H:i:s') : min(array_column($this->verification, 'first_seen_at'));
        $fp = $open?->fingerprint ?? 'COL_KITCHEN_STREAM_DELAYED|' . $since;
        $items = array_sum(array_column($this->verification, 'lines'));
        $bills = count(array_unique(array_column($this->verification, 'bill')));
        $latest = $this->verification === [] ? null : max(array_column($this->verification, 'verify_by'));
        $waiting = $latest === null
            ? 'No item is awaiting verification at the moment; items are held again if their records are late.'
            : sprintf('%d item(s) on %d bill(s) are not yet reported as missing; each is checked again when its record arrives, and raised by %s at the latest if it has not.', $items, $bills,
                Carbon::parse($latest)->format('H:i:s'));

        return [$fp => ['code' => 'COL_KITCHEN_STREAM_DELAYED', 'origin' => 'collector', 'fingerprint' => $fp,
            'title' => $latest === null ? 'Kitchen records arriving late: no item awaiting verification now'
                : sprintf('Kitchen records arriving late: %d item(s) on %d bill(s) awaiting verification', $items, $bills),
            'subject_at' => $since,
            'details' => ['items' => $items, 'bills' => $bills, 'delay' => $this->streamDelay, 'verify_by_latest' => $latest,
                'escalation_seconds' => (int) ($this->cfg['integrity']['stream_delay_escalation_seconds'] ?? 900),
                'waiting' => array_slice($this->verification, 0, 50)],
            'findings' => [['finding_code' => 'KITCHEN_STREAM_DELAYED', 'evidence_class' => 'inferred', 'source_kind' => 'portal_record',
                'summary' => 'Kitchen records are arriving later than their orders: ' . $this->delayText() . '. ' . $waiting
                    . ' A delay and a send failure look the same until then.',
                'source_table' => 'kitchen_line_links', 'observed_at' => $this->now]]]];
    }

    // ── TXN_EXPECTED_NOT_OBSERVED ────────────────────────────────────────────────────

    /**
     * Missing kitchen records, separated by how well the routing at send time is known (Phase 6C.2B):
     * TXN_EXPECTED_NOT_OBSERVED (confirmed), TXN_PROBABLE_NOT_OBSERVED (routing inferred from kitchen
     * records during an outage), TXN_POSSIBLE_NOT_OBSERVED (routing unknown: configuration not observed,
     * or the terminal may still use the previous routing), TXN_UNLOGGED_MOVE_CANDIDATE (a matching kitchen
     * record sits on another bill the line may have been moved from without a transfer record).
     *
     * @return array<string, array<string, mixed>>
     */
    private function notObserved(Builder $lines): array
    {
        $out = [];
        $lines->where('type', 1)->where('quantity', '>', 0)->whereNull('quinos_parent_id')->where('presence', 'present')
            ->where(fn ($q) => $q->whereNotNull('kds_printer_ids')->orWhere('routing_basis', ConfigObservation::UNOBSERVED))->orderBy('id')
            ->chunk(500, function (Collection $chunk) use (&$out) {
                $this->timeline->loadItems($chunk->pluck('quinos_item_id')->filter()->all());
                $linked = LineLink::query()->whereIn('sales_line_snapshot_id', $chunk->pluck('id'))->where('state', '!=', 'rejected')
                    ->whereIn('link_kind', ['item', 'void'])->pluck('sales_line_snapshot_id')->flip();
                $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $chunk->pluck('quinos_sales_id')->filter()->unique())
                    ->get()->keyBy('quinos_sales_id');
                $short = MatchGroup::query()->where('outcome', 'short')
                    ->whereIn('quinos_sales_id', $chunk->flatMap(fn ($s) => [$s->quinos_sales_id, $s->quinos_sales_id_first_seen])->filter()->unique())
                    ->get(['quinos_sales_id', 'group_key'])->map(fn ($g) => $g->quinos_sales_id . '|' . $g->group_key)->flip();

                foreach ($chunk as $s) {
                    if (isset($linked[$s->id]) || $s->effectiveQuantity() <= 0) {
                        continue;
                    }
                    // Phase 6D reliability (P4): a line whose bill cannot be identified (Quinos sales_id 0, or a bill never
                    // observed) is not a missing kitchen send. It passes the same gates as any line (routing, grace, coverage,
                    // pending evidence), and where a missing record would have been raised it is kept as orphaned evidence.
                    $orphan = (int) $s->quinos_sales_id === 0 ? 'no_bill_id' : ($bills->has($s->quinos_sales_id) ? null : 'bill_not_observed');
                    $changes = $this->changesNear($s);
                    $eval = $this->expected->evaluate($s);
                    if ($eval['level'] === ExpectedRouting::NONE && $changes === []) {
                        $this->skip(match (true) {
                            in_array('routing_basis_unavailable', $eval['reasons'], true) => 'routing_basis_unavailable',
                            in_array('backoffice_save_after_send', $eval['reasons'], true) => 'not_routed_before_logged_change',   // Phase 6C.2C
                            default => 'not_routed',
                        });
                        continue;
                    }
                    if ($s->first_seen_at->format('Y-m-d H:i:s') > $this->cutoff) {
                        $this->skip('within_grace');
                        continue;
                    }
                    if ($this->excluded($s)) {
                        $this->skip('excluded_by_rule');
                        continue;
                    }
                    $key = '1|' . mb_substr((string) $s->description, 0, 253);
                    if (isset($short[$s->quinos_sales_id . '|' . $key]) || isset($short[$s->quinos_sales_id_first_seen . '|' . $key])) {
                        $this->skip('in_short_group');   // raised once for the group (TXN_GROUP_SHORT)
                        continue;
                    }
                    $bill = $bills->get($s->quinos_sales_id);
                    if ($bill !== null && $bill->void_check && $this->voidedWithinGrace($bill, $s)) {
                        $this->skip('bill_voided');
                        continue;
                    }
                    $seen = $s->first_seen_at->format('Y-m-d H:i:s');
                    $until = $s->first_seen_at->copy()->addSeconds((int) $this->cfg['integrity']['grace_seconds'])->format('Y-m-d H:i:s');
                    if (! $this->coverage->covered(KitchenSync::LINES, $seen, $this->lastSuccess)
                        || ! $this->coverage->covered(KitchenSync::LINES, $until, $this->lastSuccess)) {
                        // Phase 6C.2F: no missing record is ever claimed outside coverage. Only a move candidate, which rests on
                        // records that exist, is assessed afterwards, and only when the historical evidence is complete enough.
                        if (($why = $this->evidencePending('sales_line', $s->id, $s->first_seen_at, ['kitchen', 'activity'])) !== null) {
                            $this->skip($why);
                            continue;
                        }
                        $hist = $changes === [] && $orphan === null ? $this->historicalMove($s) : null;
                        if ($hist !== null) {
                            $this->skip('historical_move_candidate');
                            $d = $this->moveDetection($s, $hist['records'], $hist);
                            $out[$d['fingerprint']] = $d;
                            continue;
                        }
                        $this->skip('outside_coverage');
                        continue;
                    }
                    // re-evaluated once the kitchen records (and, Phase 6C.2D, transfers and Back Office saves) have caught up
                    if (($why = $this->evidencePending('sales_line', $s->id, $s->first_seen_at, ['kitchen', 'activity'])) !== null) {
                        $this->skip($why);
                        continue;
                    }
                    if ($orphan !== null) {
                        $this->skip('orphaned_line');
                        $d = $this->orphanDetection($s, $orphan);
                        $out[$d['fingerprint']] = $d;
                        continue;
                    }
                    if ($changes !== []) {
                        // order-integrity.md 3.2 rule 2: the routing at send time is not certain, so this is not a missing record.
                        $this->skip('routing_changed_near_send');
                        $d = $this->uncertainLineDetection($s, $changes);
                        $out[$d['fingerprint']] = $d;
                        continue;
                    }
                    $move = $this->moveCandidate($s);
                    if ($move !== null) {
                        $this->skip('unlogged_move_candidate');
                        $d = $this->moveDetection($s, $move);
                        $out[$d['fingerprint']] = $d;
                        continue;
                    }
                    // Phase 6E.4B (Part D): kitchen records are measurably arriving late for every order (a shared delay), so
                    // this one is not yet missing: it waits for verification, at most grace + escalation, then it is raised.
                    if (! $s->observed_late && $this->awaitingVerification('sales_line', $s->id, $s->first_seen_at, (int) $s->quinos_sales_id, (string) $s->description, 1)) {
                        continue;
                    }
                    $d = match ($eval['level']) {
                        ExpectedRouting::CONFIRMED => $this->notObservedDetection($s, $eval),
                        default => $this->uncertainMissingDetection($s, $eval),
                    };
                    $this->noteEscalation($d, $s->first_seen_at);
                    $out[$d['fingerprint']] = $d;
                }
            });

        return $out;
    }

    /**
     * An unlinked kitchen record on another bill with the same item and quantity, sent after this line was
     * created, on a bill that has no sales line of that item: the line may have been moved without a transfer
     * record (P2-2). Only when the collector never saw the line on another bill. Nothing is linked.
     *
     * @return list<SourceLine>|null
     */
    private function moveCandidate(SalesLineSnapshot $s): ?array
    {
        if ($s->source_created_at === null || (int) $s->quinos_sales_id_first_seen !== (int) $s->quinos_sales_id) {
            return null;
        }
        if ($this->unlinkedByDesc === null) {
            $this->unlinkedByDesc = [];
            $since = Carbon::parse($this->now)->subHours((int) $this->cfg['exceptions']['check_lookback_hours'] + 1)->format('Y-m-d H:i:s');
            foreach (SourceLine::query()->where('match_status', 'unlinked')->where('presence', 'present')->where('first_seen_at', '>=', $since)
                ->where(fn ($q) => $q->where('quantity_sent', '>', 0)->orWhereNull('quantity_sent'))->with('order')->get() as $k) {
                $this->unlinkedByDesc[(string) $k->description][] = $k;
            }
        }
        $from = $s->source_created_at->copy()->subSeconds(5)->format('Y-m-d H:i:s');
        $to = $s->source_created_at->copy()->addSeconds((int) $this->cfg['matching']['pass1_extended_window_seconds'])->format('Y-m-d H:i:s');
        $found = [];
        foreach ($this->unlinkedByDesc[(string) $s->description] ?? [] as $k) {
            $at = $k->source_created_at?->format('Y-m-d H:i:s');
            $other = (int) ($k->order?->quinos_sales_id_at_send ?? 0);
            if ($at === null || $at < $from || $at > $to || $other === 0 || $other === (int) $s->quinos_sales_id
                || abs((float) $k->quantity_sent - (float) $s->quantity) > 1e-9) {
                continue;
            }
            $onOther = SalesLineSnapshot::query()->where('description', $s->description)
                ->where(fn ($q) => $q->where('quinos_sales_id', $other)->orWhere('quinos_sales_id_first_seen', $other))->exists();
            if (! $onOther) {
                $found[] = $k;
            }
        }
        if ($found === []) {
            return null;
        }
        foreach ($found as $k) {
            $this->moveCandidates[$k->id] = true;
        }

        return $found;
    }

    /**
     * Phase 6C.2F: conservative historical reassessment of a line read outside coverage (phase6c2f-implementation.md, Part 2).
     * A possible unlogged move (never a confirmed one, never a missing record) when, besides the move-candidate rule:
     *  - collection is complete for it: the kitchen-record stream has been read, without a backlog, to at least the line's
     *    send time plus the terminal-clock tolerance (routing.evidence_tolerance_seconds), and nothing it needs is pending;
     *  - the records still existed when read: the line and every candidate record were first read within
     *    integrity.cleanup_days of their source time (Quinos removes bumped kitchen orders after about 7 days, so an older
     *    read cannot show what else existed);
     *  - nothing about the item's routing changed near the send (a changed routing is reported as uncertain instead).
     * Other sales lines that compete for the same records (duplicate descriptions and quantities) are reported with it.
     *
     * @return array{records: list<SourceLine>, historical: array<string, mixed>}|null
     */
    private function historicalMove(SalesLineSnapshot $s): ?array
    {
        if ($s->source_created_at === null) {
            return null;
        }
        $tolerance = (int) ($this->cfg['routing']['evidence_tolerance_seconds'] ?? 900);
        $cleanupDays = (int) ($this->cfg['integrity']['cleanup_days'] ?? 7);
        $state = CollectorState::query()->find(KitchenSync::LINES);
        if ($state === null || (bool) (($state->extra ?? [])['backlog'] ?? false) || $state->watermark_id === null) {
            return null;
        }
        $reached = SourceLine::query()->where('quinos_kitchen_order_line_id', '<=', (int) $state->watermark_id)->max('source_created_at');
        if ($reached === null || Carbon::parse($reached)->lt($s->source_created_at->copy()->addSeconds($tolerance))) {
            return null;   // the kitchen records may not all have been read yet
        }
        if ($s->first_seen_at->diffInDays($s->source_created_at, true) > $cleanupDays) {
            return null;
        }
        $records = $this->moveCandidate($s);
        if ($records === null) {
            return null;
        }
        foreach ($records as $k) {
            if ($k->source_created_at === null || $k->first_seen_at->diffInDays($k->source_created_at, true) > $cleanupDays) {
                foreach ($records as $r) {
                    unset($this->moveCandidates[$r->id]);
                }

                return null;
            }
        }
        $first = $records[0];
        $other = (int) $first->order?->quinos_sales_id_at_send;
        $competing = SalesLineSnapshot::query()->where('id', '!=', $s->id)->where('description', $s->description)->where('quantity', $s->quantity)
            ->where('type', 1)->where('presence', 'present')
            ->whereBetween('source_created_at', [$s->source_created_at->copy()->subSeconds($tolerance)->format('Y-m-d H:i:s'), $s->source_created_at->copy()->addSeconds($tolerance)->format('Y-m-d H:i:s')])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('kitchen_line_links as k')->whereColumn('k.sales_line_snapshot_id', 'kitchen_sales_line_snapshots.id')
                ->where('k.state', '!=', 'rejected')->whereIn('k.link_kind', ['item', 'void']))
            ->pluck('quinos_sales_line_id')->map(fn ($v) => (int) $v)->all();
        $otherLines = SalesLineSnapshot::query()->where('quinos_sales_id', $other)->where('presence', 'present')->where('type', 1)->count();

        return ['records' => $records, 'historical' => [
            'first_read_at' => $s->first_seen_at->format('Y-m-d H:i:s'), 'kitchen_stream_reached' => Carbon::parse($reached)->format('Y-m-d H:i:s'),
            'tolerance_seconds' => $tolerance, 'cleanup_days' => $cleanupDays, 'competing_sales_lines' => $competing,
            'other_bill_sales_lines' => $otherLines,
            // Kitchen records carry no terminal, so the two clocks cannot be compared: the window stays the move-candidate rule's.
            'clock_basis' => 'kitchen_record_terminal_unknown',
        ]];
    }

    /** @param list<SourceLine> $records */
    private function moveDetection(SalesLineSnapshot $s, array $records, ?array $hist = null): array
    {
        $created = $s->source_created_at?->format('Y-m-d H:i:s');
        $first = $records[0];
        $other = (int) $first->order?->quinos_sales_id_at_send;
        $subjects = [['type' => 'sales_line', 'id' => $s->id], ['type' => 'bill', 'id' => (int) $s->quinos_sales_id, 'role' => 'related']];
        foreach ($records as $k) {
            $subjects[] = ['type' => 'source_line', 'id' => $k->id, 'role' => 'related'];
        }
        $subjects[] = ['type' => 'bill', 'id' => $other, 'role' => 'related'];

        return [
            'code' => 'TXN_UNLOGGED_MOVE_CANDIDATE',
            'fingerprint' => 'TXN_UNLOGGED_MOVE_CANDIDATE|sales_line:' . $s->quinos_sales_line_id,
            'title' => sprintf('Possible move from bill %d without a transfer record: %s', $other, $s->description),
            'quinos_sales_id' => (int) $s->quinos_sales_id, 'station' => $first->station_raw, 'terminal' => $s->terminal, 'subject_at' => $created,
            'subjects' => $subjects,
            'details' => ['sales_line' => (int) $s->quinos_sales_line_id, 'bill' => (int) $s->quinos_sales_id, 'other_bill' => $other,
                'description' => $s->description, 'quantity' => (float) $s->quantity,
                'kitchen_lines' => array_map(static fn ($k) => (int) $k->quinos_kitchen_order_line_id, $records), 'candidates' => count($records)]
                + ($hist !== null ? ['historical' => $hist['historical']] : []),
            'findings' => [
                ['finding_code' => 'SALES_LINE_SAVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Sales line %d on bill %d: %s × %s, created %s at %s. No kitchen record is linked to it.', $s->quinos_sales_line_id,
                        $s->quinos_sales_id, self::qty($s->quantity), $s->description, $created ?? 'unknown time', $s->terminal ?? 'an unknown terminal'),
                    'source_table' => 'tbl_sales_lines', 'source_id' => (int) $s->quinos_sales_line_id, 'source_at' => $created,
                    'source_terminal' => $s->terminal, 'observed_at' => $s->first_seen_at->format('Y-m-d H:i:s')],
                ['finding_code' => 'KITCHEN_RECORD_ON_OTHER_BILL', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Kitchen line %d (order %s) on bill %d: %s × %s, sent %s, has no sales line; bill %d has no sales line of this item.',
                        $first->quinos_kitchen_order_line_id, $first->quinos_kitchen_order_id ?? '?', $other, self::qty($first->quantity_sent), $first->description,
                        $first->source_created_at?->format('Y-m-d H:i:s') ?? '?', $other) . (count($records) > 1 ? ' ' . (count($records) - 1) . ' other record(s) fit as well.' : ''),
                    'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) $first->quinos_kitchen_order_line_id,
                    'source_at' => $first->source_created_at?->format('Y-m-d H:i:s'), 'observed_at' => $first->first_seen_at->format('Y-m-d H:i:s')],
                ['finding_code' => 'MOVE_WITHOUT_TRANSFER_RECORD', 'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                    'summary' => 'No transfer record, transfer remark or observed bill change explains a move between the two bills, so the kitchen record is not linked. '
                        . 'If the line was moved, the kitchen record exists and nothing is missing; if not, the line has no kitchen record. A supervisor decides.',
                    'rule_code' => 'UNLOGGED_MOVE', 'rule_version' => 1, 'observed_at' => $this->now],
                ...($hist !== null ? [self::historicalFinding($s, $hist['historical'], $this->now)] : []),
                self::paperFinding($this->now),
            ],
        ];
    }

    /** Phase 6C.2F: how a move candidate for a line read outside coverage was assessed afterwards. */
    private static function historicalFinding(SalesLineSnapshot $s, array $h, string $now): array
    {
        $parts = [sprintf('Assessed after the fact: the sales line was first read at %s, outside continuous collection, so no missing record is claimed.', $h['first_read_at']),
            sprintf('Kitchen records were read to %s (past the send time plus %d s), within %d days of the send, so they had not yet been cleaned up in Quinos.',
                $h['kitchen_stream_reached'], $h['tolerance_seconds'], $h['cleanup_days']),
            $h['other_bill_sales_lines'] === 0 ? 'The other bill has no sales line left.' : sprintf('The other bill still has %d sales line(s).', $h['other_bill_sales_lines'])];
        if ($h['competing_sales_lines'] !== []) {
            $parts[] = sprintf('%d other unlinked sales line(s) of the same item and quantity (%s) could fit the same records.', count($h['competing_sales_lines']), implode(', ', $h['competing_sales_lines']));
        }
        $parts[] = 'Kitchen records carry no terminal, so terminal clocks were not compared. Nothing is linked or confirmed.';

        return ['finding_code' => 'HISTORICAL_ASSESSMENT', 'evidence_class' => 'outside_coverage', 'source_kind' => 'rule', 'summary' => mb_substr(implode(' ', $parts), 0, 1000),
            'source_table' => 'kitchen_sales_line_snapshots', 'source_id' => (int) $s->quinos_sales_line_id, 'rule_code' => 'HISTORICAL_MOVE', 'rule_version' => 1, 'observed_at' => $now];
    }

    /** TXN_PROBABLE_NOT_OBSERVED / TXN_POSSIBLE_NOT_OBSERVED. */
    private function uncertainMissingDetection(SalesLineSnapshot $s, array $eval): array
    {
        $probable = $eval['level'] === ExpectedRouting::PROBABLE;
        $code = $probable ? 'TXN_PROBABLE_NOT_OBSERVED' : 'TXN_POSSIBLE_NOT_OBSERVED';
        $created = $s->source_created_at?->format('Y-m-d H:i:s');
        $printers = $this->printerList($eval['printers']);
        $why = match (true) {
            in_array('config_unobserved', $eval['reasons'], true) => 'The Quinos configuration at send time was not observed: the collector was not reading it (outage), and it changed before the next read.',
            in_array('backoffice_save_before_send_unconfirmed', $eval['reasons'], true) => 'A Back Office save of the item or one of its printers was logged inside a monitoring outage before the send, and the only later change was first observed after another outage: the configuration a terminal used at send time is not established.',
            in_array('saved_repeatedly_inside_outage', $eval['reasons'], true) => 'The reads around the monitoring outage are identical, but the item or one of its printers was saved more than once inside it before the send: an intermediate configuration cannot be excluded.',
            ($eval['outage'] ?? []) !== [] => 'A routing change was first observed at the end of a monitoring outage (its time is unknown), and Quinos terminals keep the configuration they loaded at start-up, so this terminal may still have used the last confirmed routing.',
            default => 'A routing change was observed shortly before the send, and Quinos terminals keep the configuration they loaded at start-up, so this terminal may still have used the previous routing.',
        };
        $cands = implode('; ', array_map(fn ($c) => $c['label'] . ': ' . ($this->printerList($c['printers']) ?? 'no Kitchen Display printer'), $eval['candidates']));
        $findings = [
            ['finding_code' => 'SALES_LINE_SAVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                'summary' => sprintf('Sales line %d on bill %d: %s × %s, created %s at %s.', $s->quinos_sales_line_id, $s->quinos_sales_id,
                    self::qty($s->quantity), $s->description, $created ?? 'unknown time', $s->terminal ?? 'an unknown terminal'),
                'source_table' => 'tbl_sales_lines', 'source_id' => (int) $s->quinos_sales_line_id, 'source_at' => $created,
                'source_terminal' => $s->terminal, 'observed_at' => $s->first_seen_at->format('Y-m-d H:i:s')],
            ['finding_code' => 'ROUTING_AT_SEND_NOT_OBSERVED', 'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                'summary' => $why . ' Candidate routings: ' . $cands . '.',
                'source_table' => 'kitchen_item_routing_snapshots', 'source_id' => $s->routing_snapshot_id, 'source_at' => $created,
                'rule_code' => 'ROUTING_CANDIDATES', 'rule_version' => 1, 'observed_at' => $this->now],
        ];
        foreach ((array) ($eval['outage'] ?? []) as $o) {
            // Phase 6D reliability (P7): what is known across the outage, kept apart
            $findings[] = ['finding_code' => 'CONFIG_ACROSS_OUTAGE', 'evidence_class' => $o['used_earlier'] ? 'inferred' : 'uncertain', 'source_kind' => 'rule',
                'summary' => mb_substr(implode(' ', [$o['last_confirmed'], $o['saved'], $o['first_observed'], $o['routing_evidence'], 'Effective configuration: ' . $o['effective']]), 0, 1000),
                'source_table' => 'kitchen_coverage_periods', 'rule_code' => 'CONFIG_ACROSS_OUTAGE', 'rule_version' => 1, 'observed_at' => $this->now];
        }
        foreach ($eval['evidence'] as $e) {
            $findings[] = ['finding_code' => 'ROUTING_INFERRED_FROM_RECORDS', 'evidence_class' => 'inferred', 'source_kind' => 'rule', 'summary' => $e,
                'source_table' => 'kitchen_source_lines', 'rule_code' => 'ROUTING_RECORD_EVIDENCE', 'rule_version' => 1, 'observed_at' => $this->now];
        }
        $findings[] = ['finding_code' => 'KITCHEN_RECORD_NOT_OBSERVED', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
            'summary' => 'No kitchen record was linked to this line ' . (int) $this->cfg['integrity']['grace_seconds'] . ' s after it was first observed, while kitchen records were being monitored. '
                . ($probable ? 'Every candidate routing left after the evidence sends it to Kitchen Display, so a missing record is probable, not confirmed.'
                    : 'Some candidate routings do not send it to Kitchen Display, so the absence may be correct. It is kept for investigation and not counted as a confirmed failure.'),
            'source_table' => 'kitchen_coverage_periods', 'rule_code' => 'INTEGRITY_NOT_OBSERVED',
            'rule_version' => (int) $this->cfg['matching']['rule_version'], 'observed_at' => $this->now];
        $findings[] = self::paperFinding($this->now);

        return [
            'code' => $code,
            'fingerprint' => $code . '|sales_line:' . $s->quinos_sales_line_id,
            'title' => ($probable ? 'Probable missing kitchen record: ' : 'Possible missing kitchen record (routing unknown): ') . $s->description,
            'quinos_sales_id' => (int) $s->quinos_sales_id, 'station' => $printers, 'terminal' => $s->terminal, 'subject_at' => $created,
            'subjects' => [['type' => 'sales_line', 'id' => $s->id], ['type' => 'bill', 'id' => (int) $s->quinos_sales_id, 'role' => 'related'],
                ['type' => 'item', 'id' => (int) $s->quinos_item_id, 'role' => 'related']],
            'details' => ['sales_line' => (int) $s->quinos_sales_line_id, 'bill' => (int) $s->quinos_sales_id, 'description' => $s->description,
                'quantity' => (float) $s->quantity, 'kds_printers' => $printers, 'level' => $eval['level'], 'reasons' => $eval['reasons'],
                'routing_basis' => $eval['basis'], 'candidates' => array_map(fn ($c) => ['label' => $c['label'], 'printers' => $c['printers']], $eval['candidates']),
                'grace_seconds' => (int) $this->cfg['integrity']['grace_seconds'],
                'cause_key' => in_array('config_unobserved', $eval['reasons'], true) ? 'config_unobserved' : 'terminal_cache:item:' . (int) $s->quinos_item_id,
                'configuration' => $this->configEvidence($s, $eval)] + $this->modifierDetails([$s]),
            'findings' => $findings,
        ];
    }

    private function notObservedDetection(SalesLineSnapshot $s, ?array $eval = null): array
    {
        $printers = $this->printerList($s->kds_printer_ids);
        $alternatives = $eval !== null && count($eval['candidates']) > 1;
        $created = $s->source_created_at?->format('Y-m-d H:i:s');
        $grace = (int) $this->cfg['integrity']['grace_seconds'];

        return [
            'code' => 'TXN_EXPECTED_NOT_OBSERVED',
            'fingerprint' => 'TXN_EXPECTED_NOT_OBSERVED|sales_line:' . $s->quinos_sales_line_id,
            'title' => 'Expected kitchen record not observed: ' . $s->description,
            'quinos_sales_id' => (int) $s->quinos_sales_id, 'station' => $printers, 'terminal' => $s->terminal, 'subject_at' => $created,
            'subjects' => [['type' => 'sales_line', 'id' => $s->id], ['type' => 'bill', 'id' => (int) $s->quinos_sales_id, 'role' => 'related'],
                ['type' => 'item', 'id' => (int) $s->quinos_item_id, 'role' => 'related']],
            'details' => ['sales_line' => (int) $s->quinos_sales_line_id, 'bill' => (int) $s->quinos_sales_id, 'description' => $s->description,
                'quantity' => (float) $s->quantity, 'kds_printers' => $printers, 'grace_seconds' => $grace]
                + ($eval !== null ? ['configuration' => $this->configEvidence($s, $eval)] : []) + $this->modifierDetails([$s]),
            'findings' => [
                ['finding_code' => 'SALES_LINE_SAVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Sales line %d on bill %d: %s × %s, created %s at %s.', $s->quinos_sales_line_id, $s->quinos_sales_id,
                        self::qty($s->quantity), $s->description, $created ?? 'unknown time', $s->terminal ?? 'an unknown terminal'),
                    'source_table' => 'tbl_sales_lines', 'source_id' => (int) $s->quinos_sales_line_id, 'source_at' => $created,
                    'source_terminal' => $s->terminal, 'observed_at' => $s->first_seen_at->format('Y-m-d H:i:s')],
                ['finding_code' => 'ROUTING_AT_SEND', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                    'summary' => 'Routed at send time to Kitchen Display printer(s): ' . $printers . ' (item routing snapshot in force at the creation time).',
                    'source_table' => 'kitchen_item_routing_snapshots', 'source_id' => $s->routing_snapshot_id, 'source_at' => $created,
                    'rule_code' => 'ROUTING_AT_SEND', 'rule_version' => 1, 'observed_at' => $s->first_seen_at->format('Y-m-d H:i:s')],
                ...($alternatives ? [['finding_code' => 'ROUTING_ALTERNATIVES_ALL_ROUTED', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                    'summary' => 'Other candidate routings exist (' . implode('; ', array_map(fn ($c) => $c['label'] . ': ' . $this->printerList($c['printers']), $eval['candidates']))
                        . '), and every one of them sends this line to Kitchen Display, so the missing record does not depend on which applied.',
                    'rule_code' => 'ROUTING_CANDIDATES', 'rule_version' => 1, 'observed_at' => $this->now]] : []),
                ['finding_code' => 'KITCHEN_RECORD_NOT_OBSERVED', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                    'summary' => "No kitchen record was linked to this line {$grace} s after it was first observed, while kitchen records were being monitored.",
                    'source_table' => 'kitchen_coverage_periods', 'rule_code' => 'INTEGRITY_NOT_OBSERVED',
                    'rule_version' => (int) $this->cfg['matching']['rule_version'], 'observed_at' => $this->now],
                self::paperFinding($this->now),
            ],
        ];
    }

    /**
     * Phase 6D reliability (P4): TXN_SALES_LINE_ORPHANED. A saved line whose bill cannot be identified is evidence to keep,
     * not a missing kitchen send: without the bill, its table, its other sends and its transfers cannot be checked.
     */
    private function orphanDetection(SalesLineSnapshot $s, string $why): array
    {
        $created = $s->source_created_at?->format('Y-m-d H:i:s');
        $summary = $why === 'no_bill_id'
            ? 'Quinos holds this line without a bill (sales_id 0): it was never attached to a bill, or its bill was removed. Its table, its other sends and any transfer cannot be checked.'
            : sprintf('The line names bill %d, but the collector never observed that bill. Its table, its other sends and any transfer cannot be checked.', (int) $s->quinos_sales_id);

        return [
            'code' => 'TXN_SALES_LINE_ORPHANED',
            'fingerprint' => 'TXN_SALES_LINE_ORPHANED|sales_line:' . $s->quinos_sales_line_id,
            'title' => 'Sales line without an identifiable bill: ' . $s->description,
            'quinos_sales_id' => (int) $s->quinos_sales_id ?: null, 'station' => $this->printerList($s->kds_printer_ids), 'terminal' => $s->terminal, 'subject_at' => $created,
            'subjects' => [['type' => 'sales_line', 'id' => $s->id], ['type' => 'item', 'id' => (int) $s->quinos_item_id, 'role' => 'related']],
            'details' => ['sales_line' => (int) $s->quinos_sales_line_id, 'bill' => (int) $s->quinos_sales_id ?: null, 'description' => $s->description,
                'quantity' => (float) $s->quantity, 'reason' => $why, 'kds_printers' => $this->printerList($s->kds_printer_ids)] + $this->modifierDetails([$s]),
            'findings' => [
                ['finding_code' => 'SALES_LINE_SAVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Sales line %d: %s × %s, created %s at %s.', $s->quinos_sales_line_id, self::qty($s->quantity), $s->description,
                        $created ?? 'unknown time', $s->terminal ?? 'an unknown terminal'),
                    'source_table' => 'tbl_sales_lines', 'source_id' => (int) $s->quinos_sales_line_id, 'source_at' => $created,
                    'source_terminal' => $s->terminal, 'observed_at' => $s->first_seen_at->format('Y-m-d H:i:s')],
                ['finding_code' => 'BILL_NOT_IDENTIFIED', 'evidence_class' => 'uncertain', 'source_kind' => 'rule', 'summary' => $summary
                    . ' It is kept for investigation and not counted as a missing kitchen record.',
                    'source_table' => 'kitchen_sales_line_snapshots', 'source_id' => $s->id, 'rule_code' => 'ORPHANED_LINE', 'rule_version' => 1, 'observed_at' => $this->now],
            ],
        ];
    }

    /**
     * Phase 6D reliability (P5): the modifier lines of these items (children on the same bill). They follow their parent's
     * evidence: a modifier of an item without a kitchen record has none either, and is listed here, not raised on its own.
     *
     * @param iterable<SalesLineSnapshot> $parents
     * @return array{modifiers?: list<array<string, mixed>>}
     */
    private function modifierDetails(iterable $parents): array
    {
        $out = [];
        foreach ($parents as $p) {
            foreach (SalesLineSnapshot::query()->where('quinos_parent_id', $p->quinos_sales_line_id)->where('presence', 'present')->orderBy('id')
                ->get(['quinos_sales_line_id', 'description', 'quantity', 'kds_printer_ids']) as $c) {
                $out[] = ['parent_sales_line' => (int) $p->quinos_sales_line_id, 'sales_line' => (int) $c->quinos_sales_line_id,
                    'description' => trim((string) $c->description), 'quantity' => (float) $c->quantity, 'routed_to_kds' => ! empty($c->kds_printer_ids)];
            }
        }

        return $out === [] ? [] : ['modifiers' => $out];
    }

    /** The sales lines of a group without an item or void link. */
    /**
     * The move candidates of a short group's missing lines, when every missing line has one and they account for the whole
     * shortfall; null otherwise (and no record is then marked as a move candidate).
     *
     * @return list<array{0: SalesLineSnapshot, 1: list<SourceLine>}>|null
     */
    private function groupMoveCandidates(MatchGroup $g, Collection $sales): ?array
    {
        $missing = $this->unlinkedOf($sales);
        if ($missing->isEmpty() || $missing->count() !== max(0, (int) $g->sales_line_count - (int) $g->kitchen_line_count)) {
            return null;
        }
        $marked = $this->moveCandidates;
        $out = [];
        foreach ($missing as $s) {
            $records = $this->moveCandidate($s);
            if ($records === null) {
                $this->moveCandidates = $marked;

                return null;
            }
            $out[] = [$s, $records];
        }

        return $out;
    }

    private function unlinkedOf(Collection $sales): Collection
    {
        $linked = LineLink::query()->whereIn('sales_line_snapshot_id', $sales->pluck('id'))->where('state', '!=', 'rejected')
            ->whereIn('link_kind', ['item', 'void'])->pluck('sales_line_snapshot_id')->flip();

        return $sales->filter(fn ($s) => ! isset($linked[$s->id]) && $s->quinos_parent_id === null)->values();
    }

    /**
     * Phase 6C.2D (Part 3): three different things about the configuration a line was sent with, kept apart.
     *  - saved: what the Quinos activity log shows was saved in Back Office (a save is not proof that a terminal used it);
     *  - observed: what the collector read from the Quinos configuration tables, and when;
     *  - effective at the terminal: never observed directly. A Quinos terminal routes with the configuration it loaded
     *    at start-up; only a kitchen record from that terminal after a change shows which state it used.
     *
     * @return array{saved: string, observed: string, effective_at_terminal: string}
     */
    private function configEvidence(SalesLineSnapshot $s, array $eval): array
    {
        $at = $s->source_created_at?->format('Y-m-d H:i:s');
        $itemId = $s->quinos_item_id === null ? null : (int) $s->quinos_item_id;
        $gap = $at === null ? null : $this->timeline->observation()->gapAt($at);
        $cache = (int) ($this->cfg['routing']['terminal_cache_seconds'] ?? 0);
        $basis = (string) $eval['basis'];
        $observed = match (true) {
            $basis === ConfigObservation::OBSERVED => 'Observed: a configuration read by the collector covers the send time.',
            $basis === ConfigObservation::BRACKETED => 'Not observed at the send time (no read between ' . ($gap['from'] ?? '?') . ' and ' . ($gap['to'] ?? '?') . '); the reads on both sides are identical.',
            $basis === ConfigObservation::UNOBSERVED => 'Not observed: no read between ' . ($gap['from'] ?? '?') . ' and ' . ($gap['to'] ?? '?') . ', and the configuration differs on the two sides.',
            $basis === ConfigObservation::AGREED => 'Not observed: no read between ' . ($gap['from'] ?? '?') . ' and ' . ($gap['to'] ?? '?') . '; it changed, but every candidate routes this line the same way.',
            default => 'Not observed: the line was sent before the configuration was first read (basis ' . ($basis === '' ? 'unknown' : $basis) . ').',
        };

        $saved = 'Not assessed (no item or send time).';
        if ($itemId !== null && $at !== null) {
            [$from, $to] = $gap !== null ? [$gap['from'], $gap['to']] : [Carbon::parse($at)->subSeconds($cache)->format('Y-m-d H:i:s'), $at];
            $entities = [[ConfigChangeLog::ITEM, $itemId]];
            [$item, , $alt] = $this->timeline->itemStateAt($itemId, $at);
            foreach (array_filter([$item, $alt]) as $state) {
                foreach ([1, 2, 3, 4] as $slot) {
                    if ($state->{"printer{$slot}_id"} !== null) {
                        $entities[ConfigChangeLog::PRINTER . (int) $state->{"printer{$slot}_id"}] = [ConfigChangeLog::PRINTER, (int) $state->{"printer{$slot}_id"}];
                    }
                }
            }
            $saves = [];
            foreach ($entities as [$type, $id]) {
                foreach ($this->changeLog->savesOf($type, $id, $from, $to) as $save) {
                    $saves[] = "{$type} #{$id} saved at {$save['at']}" . ($save['terminal'] ? " on {$save['terminal']}" : '');
                }
            }
            $saved = $saves === [] ? "No Back Office save of the item or its printers is logged between {$from} and {$to}."
                : 'Back Office log: ' . implode('; ', array_slice($saves, 0, 5)) . (count($saves) > 5 ? ' (and ' . (count($saves) - 5) . ' more)' : '') . '.';
        }

        $effective = 'Not observable directly: a Quinos terminal routes with the configuration it loaded at start-up.';
        if (in_array('terminal_may_use_previous_routing', $eval['reasons'], true)) {
            $label = collect($eval['candidates'])->pluck('label')->first(fn ($l) => str_starts_with((string) $l, 'previous routing') || str_starts_with((string) $l, 'last confirmed routing'));
            $effective .= ' ' . ($s->terminal ?? 'The terminal') . ' has not yet shown, in a kitchen record, which routing it used' . ($label ? ' (' . $label . ')' : '') . '.';
        }
        foreach ($eval['evidence'] as $e) {
            if (str_starts_with($e, 'Kitchen records')) {
                $effective .= ' ' . $e;
            }
        }

        // Phase 6D reliability (P7): the five things kept apart across an outage, per case that applied.
        $outage = [];
        foreach ((array) ($eval['outage'] ?? []) as $o) {
            $outage[] = ['case' => $o['case']] + array_map(static fn ($v) => mb_substr((string) $v, 0, 500),
                array_intersect_key($o, array_flip(['last_confirmed', 'saved', 'first_observed', 'routing_evidence', 'effective'])));
        }
        if ($outage !== []) {
            $observed .= ' This read is not taken as proof of the routing used across the monitoring outage (see across_outage).';
        }

        return ['saved' => mb_substr($saved, 0, 1000), 'observed' => $observed, 'effective_at_terminal' => mb_substr($effective, 0, 1000)]
            + ($outage === [] ? [] : ['across_outage' => $outage]);
    }

    private function voidedWithinGrace(BillSnapshot $bill, SalesLineSnapshot $s): bool
    {
        $at = BillHistory::query()->where('bill_snapshot_id', $bill->id)->where('field', 'void_check')->orderBy('id')->value('observed_at');
        if ($at === null) {
            return true;   // void-checked when first observed
        }

        return Carbon::parse($at)->lte($s->first_seen_at->copy()->addSeconds((int) $this->cfg['integrity']['grace_seconds']));
    }

    /** No-preparation rules; a category rule uses the item's category in force when the line was created. */
    private function excluded(SalesLineSnapshot $s): bool
    {
        $itemId = $s->quinos_item_id === null ? null : (int) $s->quinos_item_id;
        $category = $itemId === null ? null : $this->timeline->itemAt($itemId, $s->source_created_at?->format('Y-m-d H:i:s'))[0]?->category_id;

        return $this->rules->excluded($itemId, $category === null ? null : (int) $category, $s->description);
    }

    // ── Duplicate-item groups ────────────────────────────────────────────────────────

    /** @return array<string, array<string, mixed>> */
    private function groups(Builder $groups): array
    {
        $codes = ['short' => 'TXN_GROUP_SHORT', 'surplus' => 'TXN_DUPLICATE_KITCHEN_RECORD', 'quantity_differs' => 'TXN_QUANTITY_MISMATCH'];
        $out = [];
        foreach ($groups->whereIn('outcome', array_keys($codes))->where('state', 'auto')->get() as $g) {
            $desc = (string) substr((string) $g->group_key, (int) strpos((string) $g->group_key, '|') + 1);
            $sales = SalesLineSnapshot::query()->where(fn ($q) => $q->where('quinos_sales_id', $g->quinos_sales_id)
                ->orWhere('quinos_sales_id_first_seen', $g->quinos_sales_id))->where('description', $desc)->get();
            $newest = $sales->max(fn ($s) => $s->first_seen_at->format('Y-m-d H:i:s'));
            if ($newest !== null && $newest > $this->cutoff) {
                $this->skip('within_grace');
                continue;
            }
            // "Short" and "quantity differs" say kitchen records are missing: the same evidence rules as a single
            // missing line apply (routing at send time known, inside coverage). A surplus rests on records that exist.
            if ($g->outcome !== 'surplus') {
                if ($sales->isEmpty()) {
                    $this->skip('routing_basis_unavailable');
                    continue;
                }
                // Phase 6C.2B: the group's lines must be routed under every candidate routing to be a confirmed shortfall.
                $levels = $sales->map(fn (SalesLineSnapshot $s) => $this->expected->evaluate($s)['level'])->unique()->values()->all();
                $level = in_array(ExpectedRouting::NONE, $levels, true) && count($levels) === 1 ? ExpectedRouting::NONE
                    : (array_intersect($levels, [ExpectedRouting::POSSIBLE, ExpectedRouting::NONE]) !== [] ? ExpectedRouting::POSSIBLE
                        : (in_array(ExpectedRouting::PROBABLE, $levels, true) ? ExpectedRouting::PROBABLE : ExpectedRouting::CONFIRMED));
                if ($level === ExpectedRouting::NONE) {
                    $this->skip(in_array(false, $sales->map(fn ($s) => ConfigObservation::confirmed($s->routing_basis) || $s->routing_basis === ConfigObservation::UNOBSERVED)->all(), true)
                        ? 'routing_basis_unavailable' : 'not_routed');
                    continue;
                }
                if (($why = $this->evidencePending('match_group', $g->id, $g->updated_at, ['kitchen', 'activity'])) !== null) {
                    $this->skip($why);
                    continue;
                }
                $oldest = $sales->min(fn ($s) => $s->first_seen_at->format('Y-m-d H:i:s'));
                $until = Carbon::parse($newest)->addSeconds((int) $this->cfg['integrity']['grace_seconds'])->format('Y-m-d H:i:s');
                if (! $this->coverage->covered(KitchenSync::LINES, $oldest, $this->lastSuccess)
                    || ! $this->coverage->covered(KitchenSync::LINES, $until, $this->lastSuccess)) {
                    $this->skip('outside_coverage');
                    continue;
                }
                // Phase 6D reliability (P5): a shortfall whose every missing line has an unlinked kitchen record on another bill
                // (the move-candidate rule) is the same uncertain move as a single line, not a confirmed group shortfall.
                if ($g->outcome === 'short' && ($moves = $this->groupMoveCandidates($g, $sales)) !== null) {
                    foreach ($moves as [$line, $records]) {
                        $d = $this->moveDetection($line, $records);
                        $out[$d['fingerprint']] = $d;
                    }
                    $this->skip('short_group_move_candidate');
                    continue;
                }
                // Phase 6E.4B (Part D): kitchen records are arriving late for everyone; the shortfall waits for verification
                if ($sales->contains(fn ($x) => ! $x->observed_late)
                    && $this->awaitingVerification('match_group', $g->id, Carbon::parse($newest), (int) $g->quinos_sales_id, (string) $desc, $sales->count())) {
                    continue;
                }
            } elseif (($why = $this->evidencePending('match_group', $g->id, $g->updated_at, ['activity'])) !== null) {
                // Phase 6C.2D: a surplus disappears when a transfer still being read shows one record belongs elsewhere.
                $this->skip($why);
                continue;
            } else {
                // Phase 6C.2F: more kitchen records than sales lines is not by itself a duplicate. It needs positive evidence.
                $duplicate = $this->duplicateEvidence($g, $desc, $sales);
                if (! $duplicate['duplicate']) {
                    $this->skip($duplicate['skip']);
                    $this->surplusReasons[$g->id] = $duplicate['reason'];
                    continue;
                }
            }
            $first = $sales->sortBy('source_created_at')->first();
            $code = $codes[$g->outcome];
            $groupLevel = $g->outcome === 'surplus' ? ExpectedRouting::CONFIRMED : $level;
            if ($groupLevel !== ExpectedRouting::CONFIRMED) {
                // The shortfall rests on a routing that is inferred or unknown: kept separate from confirmed failures.
                $code = $groupLevel === ExpectedRouting::PROBABLE ? 'TXN_PROBABLE_NOT_OBSERVED' : 'TXN_POSSIBLE_NOT_OBSERVED';
            }
            $n = (int) $g->sales_line_count;
            $k = (int) $g->kitchen_line_count;
            $title = match ($g->outcome) {
                'short' => sprintf('%d of %d not observed: %s', max(0, $n - $k), $n, $desc),
                'surplus' => sprintf('%d kitchen records for %d sales line(s): %s', $k, $n, $desc),
                default => sprintf('Kitchen quantity %s, bill quantity %s: %s', self::qty($g->kitchen_quantity_total), self::qty($g->sales_quantity_total), $desc),
            };
            $out[$code . '|match_group:' . $g->id] = [
                'code' => $code, 'fingerprint' => $code . '|match_group:' . $g->id, 'title' => $title,
                'quinos_sales_id' => (int) $g->quinos_sales_id, 'terminal' => $first?->terminal,
                'station' => $first ? $this->printerList($first->kds_printer_ids) : null,
                'subject_at' => $first?->source_created_at?->format('Y-m-d H:i:s'),
                'subjects' => array_merge([['type' => 'match_group', 'id' => $g->id], ['type' => 'bill', 'id' => (int) $g->quinos_sales_id, 'role' => 'related']],
                    $sales->map(fn ($s) => ['type' => 'sales_line', 'id' => $s->id, 'role' => 'related'])->values()->all()),
                'details' => ['bill' => (int) $g->quinos_sales_id, 'description' => $desc, 'sales_lines' => $n, 'kitchen_lines' => $k,
                    'sales_quantity' => (float) $g->sales_quantity_total, 'kitchen_quantity' => (float) $g->kitchen_quantity_total, 'outcome' => $g->outcome]
                    + ($groupLevel !== ExpectedRouting::CONFIRMED ? ['level' => $groupLevel, 'reason' => 'routing at send time not confirmed for every line of the group'] : [])
                    + ($g->outcome === 'surplus' ? ['duplicate_rule' => 2, 'duplicate_pairs' => $duplicate['pairs_detail'], 'explained_records' => $duplicate['explained_detail']]
                        : $this->modifierDetails($this->unlinkedOf($sales))),
                'findings' => [
                    ...($g->outcome === 'surplus' ? [$duplicate['finding']] : []),
                    ['finding_code' => 'GROUP_' . strtoupper($g->outcome), 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                        'summary' => "Bill {$g->quinos_sales_id} has {$n} sales line(s) and {$k} kitchen line(s) of \"{$desc}\" (quantities "
                            . self::qty($g->sales_quantity_total) . ' and ' . self::qty($g->kitchen_quantity_total) . ').',
                        'source_table' => 'kitchen_match_groups', 'source_id' => $g->id, 'rule_code' => 'MATCH_GROUP',
                        'rule_version' => (int) $this->cfg['matching']['rule_version'], 'observed_at' => $g->updated_at?->format('Y-m-d H:i:s')],
                    ['finding_code' => 'GROUP_PAIRING_UNDETERMINED', 'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                        'summary' => 'Which individual line is ' . ($g->outcome === 'surplus' ? 'duplicated' : 'missing') . ' cannot be determined from the records.',
                        'source_table' => 'kitchen_match_groups', 'source_id' => $g->id, 'rule_code' => 'MATCH_GROUP',
                        'rule_version' => (int) $this->cfg['matching']['rule_version'], 'observed_at' => $this->now],
                ],
            ];
        }

        return $out;
    }

    /** @var array<int, string> match group id => why its surplus is not a duplicate (Phase 6C.2F), for the clear reason */
    private array $surplusReasons = [];

    /** @var array<int, int> kitchen modifier line => its parent's Quinos kitchen line id (Phase 6D reliability, P5), for the clear reason */
    private array $followingParent = [];

    /**
     * Phase 6C.2F: positive evidence that a surplus group holds a duplicate kitchen record (order-integrity.md, 3.4).
     *
     *  - the bill has at least one sales line of the item (zero sales lines: the records are reported one by one as
     *    unlinked or moved out; nothing shows one item was sent twice);
     *  - a surplus record (one not linked, or with every record linked, a later one) has a twin: another record of the
     *    item on the bill with the same quantity, sent within kitchen.integrity.duplicate_window_seconds of it;
     *  - and nothing logged explains it: no transfer of the item off the bill after it (it may belong to the transfer's
     *    target), no void of the item on the bill near it (the line was re-entered), no reprint of the item near it.
     *
     * @return array{duplicate: bool, skip?: string, reason?: string, finding?: array, pairs_detail?: list<array>, explained_detail?: list<array>}
     */
    private function duplicateEvidence(MatchGroup $g, string $desc, Collection $sales): array
    {
        $bill = (int) $g->quinos_sales_id;
        if ((int) $g->sales_line_count === 0 || $sales->isEmpty()) {
            return ['duplicate' => false, 'skip' => 'surplus_without_sales_line',
                'reason' => sprintf('Bill %d has no sales line of "%s", so nothing shows one item was sent twice. The kitchen records are reported one by one (unlinked or moved out).', $bill, trim($desc))];
        }
        $window = (int) ($this->cfg['integrity']['duplicate_window_seconds'] ?? 300);
        $records = SourceLine::query()->whereHas('order', fn ($q) => $q->where('quinos_sales_id_at_send', $bill))->where('description', $desc)
            ->where('presence', 'present')->where(fn ($q) => $q->where('quantity_sent', '>', 0)->orWhereNull('quantity_sent'))
            ->orderBy('source_created_at')->orderBy('id')->get();
        $unlinked = $records->where('match_status', '!=', 'linked')->values();
        $candidates = $unlinked->isNotEmpty() ? $unlinked : $records->slice(1)->values();
        $pairs = [];
        $explained = [];
        foreach ($candidates as $k) {
            $why = $this->surplusExplanation($k, $bill);
            if ($why !== null) {
                $explained[] = ['kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'explanation' => $why];
                continue;
            }
            $twin = $records->first(fn (SourceLine $r) => $r->id !== $k->id && $r->source_created_at !== null && $k->source_created_at !== null
                && abs((float) $r->quantity_sent - (float) $k->quantity_sent) < 1e-9 && abs($r->source_created_at->diffInSeconds($k->source_created_at, true)) <= $window);
            if ($twin !== null) {
                $pairs[] = ['kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'twin' => (int) $twin->quinos_kitchen_order_line_id,
                    'seconds_apart' => (int) abs($twin->source_created_at->diffInSeconds($k->source_created_at, true)), 'quantity' => (float) $k->quantity_sent,
                    'same_send' => (int) $twin->source_order_id === (int) $k->source_order_id];
            }
        }
        if ($pairs === []) {
            $text = $explained !== [] ? implode(' ', array_map(fn ($e) => "Kitchen line {$e['kitchen_line']}: {$e['explanation']}", $explained))
                : sprintf('No surplus record has a twin of the same quantity sent within %d seconds.', $window);

            return ['duplicate' => false, 'skip' => $explained !== [] ? 'surplus_explained' : 'surplus_not_duplicate_like',
                'reason' => mb_substr("No positive evidence of a duplicate on bill {$bill}: {$text} The kitchen records are reported one by one.", 0, 900)];
        }

        return ['duplicate' => true, 'pairs_detail' => $pairs, 'explained_detail' => $explained,
            'finding' => ['finding_code' => 'DUPLICATE_EVIDENCE', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                'summary' => mb_substr(implode(' ', array_map(fn ($p) => sprintf('Kitchen line %d repeats kitchen line %d (same quantity %s, %d s apart%s).',
                    $p['kitchen_line'], $p['twin'], self::qty($p['quantity']), $p['seconds_apart'], $p['same_send'] ? ', same send' : ''), $pairs))
                    . ' No transfer off the bill, void or reprint of this item explains it.', 0, 1000),
                'source_table' => 'kitchen_source_lines', 'rule_code' => 'DUPLICATE_EVIDENCE', 'rule_version' => 2, 'observed_at' => $this->now]];
    }

    /** Phase 6C.2F: a logged reason one surplus kitchen record is not a duplicate, or null. Reads only; uses no transfer budget. */
    private function surplusExplanation(SourceLine $k, int $bill): ?string
    {
        if ($k->source_created_at === null) {
            return null;
        }
        $name = trim((string) $k->description);
        $tolerance = (int) ($this->cfg['routing']['evidence_tolerance_seconds'] ?? 900);
        $sent = $k->source_created_at;
        $events = ActivityEvent::query()->where('quinos_sales_id', $bill)->whereIn('event_type', ['transfer', 'transfer_item', 'void_before_done', 'reprint_order'])
            ->where('source_at', '>=', $sent->copy()->subSeconds($tolerance)->format('Y-m-d H:i:s'))->orderBy('source_at')->get()
            ->filter(fn (ActivityEvent $e) => trim((string) $e->item_description) === $name);
        foreach ($events as $e) {
            $at = $e->source_at?->format('Y-m-d H:i:s');
            // Phase 6D reliability: an item transfer ("Transfer item ...") records no quantity: the whole line moved.
            if (in_array($e->event_type, ['transfer', 'transfer_item'], true) && ($e->quantity === null || (float) $e->quantity >= (float) ($k->quantity_sent ?? 1))) {
                return sprintf('a transfer of %s × %s off the bill was logged at %s (activity log %d); the record may belong to the transfer\'s target.',
                    $e->quantity === null ? 'the line' : self::qty($e->quantity), $name, $at, $e->quinos_activity_log_id);
            }
            if (! in_array($e->event_type, ['transfer', 'transfer_item'], true) && abs($e->source_at->diffInSeconds($sent, true)) <= $tolerance) {
                return sprintf('a %s of %s × %s on the bill was logged at %s (activity log %d).', $e->event_type === 'reprint_order' ? 'reprint' : 'void before saving',
                    self::qty($e->quantity), $name, $at, $e->quinos_activity_log_id);
            }
        }

        return null;
    }

    // ── Kitchen lines: ambiguous, low confidence, unlinked, removed unexpectedly ─────

    /** @return array<string, array<string, mixed>> */
    private function kitchenLines(Builder $lines): array
    {
        $out = [];
        $this->movedOutBudget = [];
        $lines->orderBy('id')->chunk(500, function (Collection $chunk) use (&$out) {
            $low = LineLink::query()->whereIn('source_line_id', $chunk->pluck('id'))->where('state', 'auto')->where('pass', 3)
                ->whereIn('link_kind', ['item', 'void', 'remark'])->get()->keyBy('source_line_id');
            $orders = SourceOrder::query()->whereIn('id', $chunk->pluck('source_order_id')->filter()->unique())->get()->keyBy('id');
            // Phase 6D reliability (P5): kitchen modifier lines (quinos_parent_line_id) and their parents, both ways.
            $parentIds = $chunk->pluck('quinos_parent_line_id')->filter()->unique()->values()->all();
            $parents = $parentIds === [] ? collect() : SourceLine::query()->whereIn('quinos_kitchen_order_line_id', $parentIds)
                ->get(['id', 'quinos_kitchen_order_line_id', 'match_status', 'source_order_id'])->keyBy('quinos_kitchen_order_line_id');
            $childLines = SourceLine::query()->whereIn('quinos_parent_line_id', $chunk->pluck('quinos_kitchen_order_line_id')->filter()->all() ?: [0])
                ->get(['id', 'quinos_kitchen_order_line_id', 'quinos_parent_line_id', 'description', 'match_status', 'source_order_id'])->groupBy('quinos_parent_line_id');
            foreach ($chunk as $k) {
                $parent = $k->quinos_parent_line_id !== null ? $parents->get($k->quinos_parent_line_id) : null;
                if ($parent !== null && (int) $parent->source_order_id === (int) $k->source_order_id && in_array($k->match_status, ['unlinked', 'ambiguous'], true)
                    && in_array($parent->match_status, ['unlinked', 'ambiguous'], true) && $k->presence === 'present') {
                    // follows its parent: the parent's finding lists it (modifier_lines)
                    $this->skip('modifier_follows_parent');
                    $this->followingParent[$k->id] = (int) $parent->quinos_kitchen_order_line_id;
                    continue;
                }
                $mods = ($childLines->get($k->quinos_kitchen_order_line_id) ?? collect())
                    ->filter(fn ($c) => (int) $c->source_order_id === (int) $k->source_order_id && in_array($c->match_status, ['unlinked', 'ambiguous'], true))
                    ->map(fn ($c) => ['kitchen_line' => (int) $c->quinos_kitchen_order_line_id, 'description' => trim((string) $c->description)])->values()->all();
                $order = $orders->get($k->source_order_id);
                $bill = $order ? (int) $order->quinos_sales_id_at_send : null;
                $base = ['quinos_sales_id' => $bill, 'station' => $k->station_raw, 'subject_at' => $k->source_created_at?->format('Y-m-d H:i:s'),
                    'subjects' => array_values(array_filter([['type' => 'source_line', 'id' => $k->id],
                        $bill ? ['type' => 'bill', 'id' => $bill, 'role' => 'related'] : null]))];
                $record = ['finding_code' => 'KITCHEN_RECORD_WRITTEN', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Kitchen line %d (order %s): %s × %s at station "%s", created %s. A kitchen display record, not proof of a paper ticket.',
                        $k->quinos_kitchen_order_line_id, $k->quinos_kitchen_order_id ?? '?', self::qty($k->quantity_sent), $k->description,
                        $k->station_raw, $k->source_created_at?->format('Y-m-d H:i:s') ?? 'unknown time'),
                    'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) $k->quinos_kitchen_order_line_id,
                    'source_at' => $k->source_created_at?->format('Y-m-d H:i:s'), 'observed_at' => $k->first_seen_at->format('Y-m-d H:i:s')];

                $lowLink = $low->get($k->id);
                // Phase 6C.2D: a sales line or transfer still being read may link, or settle the match of, this record.
                $matchPending = in_array($k->match_status, ['ambiguous', 'unlinked'], true) || $lowLink !== null
                    ? $this->evidencePending('source_line', $k->id, $k->first_seen_at, ['activity', 'sales']) : null;
                if ($matchPending !== null) {
                    $this->skip($matchPending);
                } elseif ($k->match_status === 'ambiguous' || $lowLink !== null) {
                    $n = count((array) $k->match_candidates);
                    $fp = 'TXN_LINK_LOW_CONFIDENCE|source_line:' . $k->quinos_kitchen_order_line_id;
                    $out[$fp] = $base + ['code' => 'TXN_LINK_LOW_CONFIDENCE', 'fingerprint' => $fp,
                        'title' => ($k->match_status === 'ambiguous' ? 'Ambiguous kitchen match: ' : 'Low-confidence kitchen match: ') . $k->description,
                        'details' => ['kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'description' => $k->description, 'match_status' => $k->match_status,
                            'candidates' => $n, 'low_link' => $lowLink?->sales_line_snapshot_id] + ($mods !== [] ? ['modifier_lines' => $mods] : []),
                        'findings' => [$record, ['finding_code' => $k->match_status === 'ambiguous' ? 'MATCH_AMBIGUOUS' : 'MATCH_PASS3',
                            'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                            'summary' => $k->match_status === 'ambiguous'
                                ? "{$n} sales lines are equally good candidates for this kitchen line. It is not linked until a supervisor decides."
                                : 'Linked only by the same table and description within ' . ((int) $this->cfg['matching']['pass3_window_seconds'] / 60) . ' minutes (pass 3).',
                            'source_table' => 'kitchen_source_lines', 'source_id' => $k->id, 'rule_code' => $k->match_status === 'ambiguous' ? 'MATCH_AMBIGUOUS' : 'MATCH_PASS3',
                            'rule_version' => (int) $this->cfg['matching']['rule_version'], 'observed_at' => $this->now]]];
                }
                if ($matchPending !== null) {
                    // held: neither reported nor cleared until the evidence is complete
                } elseif ($k->match_status === 'unlinked' && isset($this->moveCandidates[$k->id])) {
                    $this->skip('unlinked_in_move_candidate');   // reported with the sales line (TXN_UNLOGGED_MOVE_CANDIDATE)
                } elseif ($k->match_status === 'unlinked' && $k->first_seen_at->format('Y-m-d H:i:s') <= $this->cutoff
                    && ($moved = $this->movedOut($k, $bill)) !== null) {
                    // Phase 6C.2C: the item left the bill by a logged transfer whose target the log does not name.
                    $fp = 'TXN_KITCHEN_LINE_MOVED_OUT|source_line:' . $k->quinos_kitchen_order_line_id;
                    $out[$fp] = $base + ['code' => 'TXN_KITCHEN_LINE_MOVED_OUT', 'fingerprint' => $fp,
                        'title' => 'Kitchen record of a line moved to an unnamed bill: ' . $k->description,
                        'details' => ['kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'description' => $k->description,
                            'transfer_activity' => (int) $moved->quinos_activity_log_id, 'transfer_at' => $moved->source_at?->format('Y-m-d H:i:s'),
                            'to' => $moved->to_table !== null ? 'table ' . $moved->to_table : 'a bill the log does not name'] + ($mods !== [] ? ['modifier_lines' => $mods] : []),
                        'findings' => [$record, ['finding_code' => 'MOVED_BY_TRANSFER', 'evidence_class' => 'inferred', 'source_kind' => 'quinos_snapshot',
                            'summary' => sprintf('Quinos logged "%s" at %s from bill %s, after this kitchen record was written. The sales line left the bill; the log does not name where it went, so it is not linked.',
                                // P8: the description as ordinary views show it (a Quinos text that may name an employee is withheld)
                                \App\Services\Kitchen\Privacy\QuinosText::instance()->activityText($moved->description_raw, $moved->event_type),
                                $moved->source_at?->format('Y-m-d H:i:s') ?? '?', $bill ?? '?'),
                            'source_table' => 'tbl_activity_logs', 'source_id' => (int) $moved->quinos_activity_log_id, 'rule_code' => 'MOVED_BY_TRANSFER',
                            'rule_version' => 1, 'observed_at' => $this->now]]];
                } elseif ($k->match_status === 'unlinked' && $k->first_seen_at->format('Y-m-d H:i:s') <= $this->cutoff) {
                    $fp = 'TXN_KITCHEN_LINE_UNLINKED|source_line:' . $k->quinos_kitchen_order_line_id;
                    $out[$fp] = $base + ['code' => 'TXN_KITCHEN_LINE_UNLINKED', 'fingerprint' => $fp,
                        'title' => 'Kitchen record without a sales line: ' . $k->description,
                        'details' => ['kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'description' => $k->description] + ($mods !== [] ? ['modifier_lines' => $mods] : []),
                        'findings' => [$record, ['finding_code' => 'MATCH_NONE', 'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                            'summary' => 'No sales line on the bill at send time, a related bill or the same table matches this kitchen line.',
                            'source_table' => 'kitchen_source_lines', 'source_id' => $k->id, 'rule_code' => 'MATCH_NONE',
                            'rule_version' => (int) $this->cfg['matching']['rule_version'], 'observed_at' => $this->now]]];
                }
                if ($k->presence === 'removed' && $k->removal_expected === false) {
                    $fp = 'TXN_SOURCE_REMOVED_UNEXPECTEDLY|source_line:' . $k->quinos_kitchen_order_line_id;
                    $out[$fp] = $base + ['code' => 'TXN_SOURCE_REMOVED_UNEXPECTEDLY', 'fingerprint' => $fp,
                        'title' => 'Kitchen record removed unexpectedly: ' . $k->description,
                        'details' => ['kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'removed_detected_at' => $k->removed_detected_at?->format('Y-m-d H:i:s')],
                        'findings' => [$record, ['finding_code' => 'SOURCE_REMOVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                            'summary' => 'Quinos no longer has this kitchen line (detected ' . $k->removed_detected_at?->format('Y-m-d H:i:s')
                                . '). It was not bumped or was younger than 7 days, so Quinos cleanup does not explain it. The local copy is kept.',
                            'source_table' => 'kitchen_source_lines', 'source_id' => $k->id,
                            'observed_at' => $k->removed_detected_at?->format('Y-m-d H:i:s')]]];
                }
            }
        });

        return $out;
    }

    // ── Routing ──────────────────────────────────────────────────────────────────────

    /**
     * ROUTING_STATION_UNRESOLVED: kitchen station text that the resolver (station-routing.md, 3) cannot
     * settle, grouped by status and exact text. A line settled by its linked sales line's routing in
     * force at send time is not raised.
     *
     * @return array<string, array<string, mixed>>
     */
    private function routing(Builder $lines): array
    {
        $out = [];
        $rows = $lines->whereIn('routing_status', self::RESOLVE_STATUSES)->orderBy('id')->limit(2000)
            ->get(['id', 'station_raw', 'printer_name_raw', 'routing_status', 'source_created_at', 'quinos_kitchen_order_line_id']);
        $expected = $this->expectedKdsFor($rows->pluck('id')->all());
        $groups = [];
        foreach ($rows as $l) {
            $r = $this->resolve($l, $expected[$l->id] ?? null);
            if (! in_array($r['status'], self::BAD_ROUTING, true)) {
                continue;
            }
            $groups[$r['status'] . '|' . $r['raw']][] = [$l, $r];
        }
        foreach ($groups as $members) {
            [$l, $r] = $members[0];
            $fp = 'ROUTING_STATION_UNRESOLVED|' . $r['status'] . '|' . sha1((string) $r['raw']);
            $label = ['ambiguous' => 'matches more than one printer', 'unknown' => 'matches no printer',
                'config_mismatch' => 'does not match the printer configuration at send time',
                'truncated' => 'is cut at Quinos\' 255-character limit'][$r['status']];
            $n = count($members);
            $classes = array_unique(array_map(static fn ($m) => $m[1]['class'], $members));
            $out[$fp] = ['code' => 'ROUTING_STATION_UNRESOLVED', 'fingerprint' => $fp,
                'title' => sprintf('Station "%s" %s', mb_strimwidth($r['raw'], 0, 80, '…'), $label),
                'station' => mb_substr($r['raw'], 0, 255), 'subject_at' => min(array_map(static fn ($m) => $m[0]->source_created_at?->format('Y-m-d H:i:s') ?? '9999', $members)),
                'subjects' => array_map(static fn ($m) => ['type' => 'source_line', 'id' => $m[0]->id], $members),
                'details' => ['station_raw' => $r['raw'], 'field' => $r['field'], 'routing_status' => $r['status'], 'lines' => $n,
                    'candidates' => array_column($r['candidates'], 'label'), 'resolver' => StationResolver::RULE,
                    'cause_key' => 'station_text:' . sha1($r['raw'])],
                'findings' => [
                    ['finding_code' => 'STATION_TEXT_RECORDED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                        'summary' => sprintf('%d kitchen line(s) carry the %s text "%s" (kept exactly as recorded, spaces included).', $n, $r['field'], mb_strimwidth($r['raw'], 0, 300, '…')),
                        'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) $l->quinos_kitchen_order_line_id,
                        'source_at' => $l->source_created_at?->format('Y-m-d H:i:s'), 'observed_at' => $this->now],
                    ['finding_code' => 'ROUTING_' . strtoupper($r['status']), 'evidence_class' => in_array('uncertain', $classes, true) ? 'uncertain' : $r['class'],
                        'source_kind' => 'rule', 'summary' => $r['summary'],
                        'source_table' => 'kitchen_printer_snapshots', 'rule_code' => 'STATION_RESOLVE', 'rule_version' => 2, 'observed_at' => $this->now],
                ]];
        }

        return $out;
    }

    // ── ROUTING_LEGACY_PRINTER_ACTIVITY (Phase 6C.2F) ────────────────────────────────

    /**
     * Kitchen records sent AFTER a printer was classified legacy that still name it: one finding per printer and send
     * date. Records sent before the classification are historical evidence and never reported here. A legacy printer
     * that has a station assignment in force at the send time is routed on purpose and not reported.
     *
     * @return array<string, array<string, mixed>>
     */
    private function legacyActivity(Builder $lines): array
    {
        $legacy = \App\Services\Kitchen\Routing\PrinterClassification::legacyIds();
        if ($legacy === []) {
            return [];
        }
        $since = \App\Models\Kitchen\KitchenSetting::query()->where('scope', \App\Services\Kitchen\Routing\PrinterClassification::SCOPE)
            ->where('key', \App\Services\Kitchen\Routing\PrinterClassification::KEY)->whereIn('scope_id', array_keys($legacy))
            ->get(['scope_id', 'created_at', 'updated_at'])->mapWithKeys(fn ($r) => [(int) $r->scope_id => ($r->updated_at ?? $r->created_at)?->format('Y-m-d H:i:s')])
            ->filter()->all();
        if ($since === []) {
            return [];
        }
        $rows = $lines->where('source_created_at', '>=', min($since))->where(fn ($q) => $q->where('quantity_sent', '>', 0)->orWhereNull('quantity_sent'))
            ->orderBy('id')->limit(2000)->get(['id', 'station_raw', 'printer_name_raw', 'routing_status', 'source_created_at', 'quinos_kitchen_order_line_id', 'description']);
        $expected = $this->expectedKdsFor($rows->pluck('id')->all());
        $groups = [];
        foreach ($rows as $l) {
            $at = $l->source_created_at?->format('Y-m-d H:i:s');
            if ($at === null) {
                continue;
            }
            $r = $this->resolve($l, $expected[$l->id] ?? null);
            foreach ($r['printer_ids'] ?? [] as $pid) {
                $pid = (int) $pid;
                if (! isset($since[$pid]) || $at < $since[$pid]) {
                    continue;
                }
                $routed = array_filter($r['stations'] ?? [], static fn ($s) => (int) $s['printer_id'] === $pid && $s['basis'] === 'in_force');
                if ($routed !== []) {
                    continue;
                }
                $groups[$pid . '|' . substr($at, 0, 10)][] = $l;
            }
        }
        $out = [];
        $printers = $this->timeline->currentPrinters();
        foreach ($groups as $key => $members) {
            [$pid, $date] = explode('|', $key);
            $pid = (int) $pid;
            $name = $printers[$pid]->name ?? ('#' . $pid);
            $fp = 'ROUTING_LEGACY_PRINTER_ACTIVITY|printer:' . $pid . '|date:' . $date;
            $n = count($members);
            $first = $members[0];
            $items = array_values(array_unique(array_map(static fn ($m) => trim((string) $m->description), $members)));
            $out[$fp] = ['code' => 'ROUTING_LEGACY_PRINTER_ACTIVITY', 'fingerprint' => $fp,
                'title' => sprintf('%d new kitchen record(s) on legacy printer "%s" (#%d) on %s', $n, $name, $pid, Carbon::parse($date)->format('d M')),
                'station' => mb_substr((string) $name, 0, 255), 'subject_at' => $first->source_created_at?->format('Y-m-d H:i:s'),
                'subjects' => array_map(static fn ($m) => ['type' => 'source_line', 'id' => $m->id], array_slice($members, 0, 50)),
                'details' => ['printer_id' => $pid, 'date' => $date, 'classified_legacy_at' => $since[$pid], 'records' => $n,
                    'kitchen_lines' => array_map(static fn ($m) => (int) $m->quinos_kitchen_order_line_id, array_slice($members, 0, 50)),
                    'items' => array_slice($items, 0, 20), 'cause_key' => 'printer:' . $pid],
                'findings' => [
                    ['finding_code' => 'LEGACY_CLASSIFICATION', 'evidence_class' => 'confirmed', 'source_kind' => 'portal_record',
                        'summary' => sprintf('Printer #%d "%s" was classified legacy on the portal at %s; it has no station assignment in force.', $pid, $name, $since[$pid]),
                        'source_table' => 'kitchen_settings', 'observed_at' => $this->now],
                    ['finding_code' => 'KITCHEN_RECORDS_AFTER_CLASSIFICATION', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                        'summary' => mb_substr(sprintf('%d kitchen record(s) sent on %s after the classification name the printer: %s.', $n, $date, implode(', ', array_slice($items, 0, 10))), 0, 1000),
                        'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) $first->quinos_kitchen_order_line_id,
                        'source_at' => $first->source_created_at?->format('Y-m-d H:i:s'), 'observed_at' => $this->now],
                ]];
        }

        return $out;
    }

    // ── TXN_ROUTING_UNCERTAIN ────────────────────────────────────────────────────────

    /** Configuration changes that could affect a sales line's routing, within the change window of its send time. */
    private function changesNear(SalesLineSnapshot $s): array
    {
        if ($s->quinos_item_id === null || $s->source_created_at === null || ! ConfigObservation::confirmed($s->routing_basis)) {
            return [];
        }

        return $this->timeline->changesNear((int) $s->quinos_item_id, $s->source_created_at->format('Y-m-d H:i:s'),
            (int) $this->cfg['routing']['change_window_seconds']);
    }

    private function uncertainLineDetection(SalesLineSnapshot $s, array $changes): array
    {
        $created = $s->source_created_at?->format('Y-m-d H:i:s');
        $expected = ! empty($s->kds_printer_ids);
        $printers = $this->printerList($s->kds_printer_ids);
        $window = (int) $this->cfg['routing']['change_window_seconds'];
        $first = $changes[0];
        $changeText = implode('; ', array_map(fn ($c) => ($c['entity'] === 'item' ? 'item routing' : 'Kitchen Display flag of ' . $this->printerList([$c['id']]))
            . ' changed at ' . $c['at'], $changes));

        return [
            'code' => 'TXN_ROUTING_UNCERTAIN',
            'fingerprint' => 'TXN_ROUTING_UNCERTAIN|sales_line:' . $s->quinos_sales_line_id,
            'title' => 'Routing uncertain at send time: ' . $s->description,
            'quinos_sales_id' => (int) $s->quinos_sales_id, 'station' => $printers, 'terminal' => $s->terminal, 'subject_at' => $created,
            'subjects' => [['type' => 'sales_line', 'id' => $s->id], ['type' => 'bill', 'id' => (int) $s->quinos_sales_id, 'role' => 'related'],
                ['type' => 'item', 'id' => (int) $s->quinos_item_id, 'role' => 'related']],
            'details' => ['reason' => $expected ? 'config_changed_near_send' : 'no_route_config_changed', 'sales_line' => (int) $s->quinos_sales_line_id,
                'bill' => (int) $s->quinos_sales_id, 'description' => $s->description, 'kds_printers' => $printers, 'changes' => $changes,
                'cause_key' => 'config_change:' . $first['entity'] . ':' . $first['id'] . '@' . $first['at']],
            'findings' => [
                ['finding_code' => 'SALES_LINE_SAVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Sales line %d on bill %d: %s × %s, created %s at %s.', $s->quinos_sales_line_id, $s->quinos_sales_id,
                        self::qty($s->quantity), $s->description, $created ?? 'unknown time', $s->terminal ?? 'an unknown terminal'),
                    'source_table' => 'tbl_sales_lines', 'source_id' => (int) $s->quinos_sales_line_id, 'source_at' => $created,
                    'source_terminal' => $s->terminal, 'observed_at' => $s->first_seen_at->format('Y-m-d H:i:s')],
                ['finding_code' => 'CONFIG_CHANGED_NEAR_SEND', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => "Configuration snapshots show a change within {$window} s of the send: {$changeText}.",
                    'source_table' => $first['entity'] === 'item' ? 'kitchen_item_routing_snapshots' : 'kitchen_printer_snapshots',
                    'source_at' => $first['at'], 'observed_at' => $first['at']],
                ['finding_code' => 'ROUTING_UNCERTAIN', 'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                    'summary' => ($expected
                        ? "The snapshot in force at send time routes this line to {$printers}, and no kitchen record was linked. "
                        : 'The snapshot in force at send time has no Kitchen Display route for this line, and no kitchen record was linked. ')
                        . 'Because the configuration changed so close to the send, which routing Quinos used is not certain. It is not reported as a missing kitchen record.',
                    'source_table' => 'kitchen_item_routing_snapshots', 'source_id' => $s->routing_snapshot_id, 'rule_code' => 'ROUTING_CHANGE_WINDOW',
                    'rule_version' => 1, 'observed_at' => $this->now],
                self::paperFinding($this->now),
            ],
        ];
    }

    /**
     * Kitchen records whose linked sales line's routing at send time does not explain them:
     *   record_without_route  the item had no Kitchen Display printer in Printer 1-4 at send time
     *   station_differs       the station text names other printers than the item's routing at send time
     * Only lines whose routing at send time is known (snapshot_at_send) are judged.
     *
     * @return array<string, array<string, mixed>>
     */
    private function recordsVsRouting(Builder $lines): array
    {
        $out = [];
        $previous = [];
        $lines->where('presence', 'present')->orderBy('id')->chunk(500, function (Collection $chunk) use (&$out, &$previous) {
            $links = LineLink::query()->whereIn('source_line_id', $chunk->pluck('id'))->where('state', '!=', 'rejected')
                ->where('link_kind', 'item')->get()->keyBy('source_line_id');
            if ($links->isEmpty()) {
                return;
            }
            $sales = SalesLineSnapshot::query()->whereIn('id', $links->pluck('sales_line_snapshot_id')->unique())->get()->keyBy('id');
            $this->timeline->loadItems($sales->pluck('quinos_item_id')->filter()->all());
            foreach ($chunk as $k) {
                $s = ($link = $links->get($k->id)) ? $sales->get($link->sales_line_snapshot_id) : null;
                if ($s === null || ! ConfigObservation::confirmed($s->routing_basis) || $s->kds_printer_ids === null) {
                    continue;
                }
                $kds = array_map('intval', (array) $s->kds_printer_ids);
                $observed = null;
                if ($this->resolver !== null && ((string) $k->station_raw !== '' || (string) $k->printer_name_raw !== '')) {
                    $r = $this->resolve($k, ['ids' => $kds, 'basis' => (string) $s->routing_basis]);
                    if ($r['status'] === 'exact' && ConfigObservation::confirmed($r['basis'])) {
                        $observed = $r['printer_ids'];
                        sort($observed);
                    }
                }
                sort($kds);
                $differs = $kds === [] || ($observed !== null && $observed !== $kds);
                if (! $differs) {
                    continue;
                }
                // Phase 6C.2B (P2-1): a record that follows the routing in force before a recent observed change is the
                // terminal's cached configuration, reported once per change (ROUTING_PREVIOUS_IN_USE), not as a routing error.
                $prev = $s->quinos_item_id !== null && $s->source_created_at !== null
                    ? $this->expected->previousRouting((int) $s->quinos_item_id, $s->source_created_at->format('Y-m-d H:i:s'), $s->terminal) : null;
                if ($prev !== null && $prev['printers'] !== [] && ($observed ?? null) === $prev['printers']) {
                    $previous[(int) $s->quinos_item_id . '@' . $prev['changed_at']][] = [$k, $s, $prev, $kds];
                    continue;
                }
                if ($kds === []) {
                    $d = $this->recordDetection($k, $s, 'record_without_route', null);
                    $out[$d['fingerprint']] = $d;
                    continue;
                }
                $d = $this->recordDetection($k, $s, 'station_differs', $r);
                $out[$d['fingerprint']] = $d;
            }
        });
        foreach ($previous as $members) {
            $d = $this->previousRoutingDetection($members);
            $out[$d['fingerprint']] = $d;
        }

        return $out;
    }

    /** @param list<array{0: SourceLine, 1: SalesLineSnapshot, 2: array, 3: list<int>}> $members */
    private function previousRoutingDetection(array $members): array
    {
        [$k0, $s0, $prev, $kds] = $members[0];
        $item = (int) $s0->quinos_item_id;
        $terminals = array_values(array_unique(array_filter(array_map(static fn ($m) => $m[1]->terminal, $members))));
        $times = array_map(static fn ($m) => $m[0]->source_created_at?->format('Y-m-d H:i:s') ?? '', $members);
        $subjects = [['type' => 'item', 'id' => $item]];
        foreach ($members as $m) {
            $subjects[] = ['type' => 'source_line', 'id' => $m[0]->id, 'role' => 'related'];
        }

        return [
            'code' => 'ROUTING_PREVIOUS_IN_USE', 'origin' => 'integrity_check',
            'fingerprint' => 'ROUTING_PREVIOUS_IN_USE|item:' . $item . '@' . $prev['changed_at'],
            'title' => sprintf('Terminal(s) still using the previous routing of %s after the change at %s', $s0->description, Carbon::parse($prev['changed_at'])->format('d M H:i')),
            'station' => $this->printerList($prev['printers']), 'terminal' => count($terminals) === 1 ? $terminals[0] : null, 'subject_at' => min($times),
            'subjects' => $subjects,
            'details' => ['item' => $item, 'description' => $s0->description, 'changed_at' => $prev['changed_at'], 'previous_kds' => $this->printerList($prev['printers']),
                'current_kds' => $this->printerList($kds) ?? 'none', 'records' => count($members), 'terminals' => $terminals, 'first' => min($times), 'last' => max($times),
                'cache_seconds' => (int) ($this->cfg['routing']['terminal_cache_seconds'] ?? 0)],
            'findings' => [
                ['finding_code' => 'ROUTING_CHANGE_OBSERVED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('The item\'s Kitchen Display routing changed from %s to %s at %s (collector read).', $this->printerList($prev['printers']),
                        $this->printerList($kds) ?? 'no Kitchen Display printer', $prev['changed_at']),
                    'source_table' => 'kitchen_item_routing_snapshots', 'source_at' => $prev['changed_at'], 'observed_at' => $prev['changed_at']],
                ['finding_code' => 'RECORDS_FOLLOW_PREVIOUS_ROUTING', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('%d kitchen record(s) from %s, %s – %s, still follow the previous routing.', count($members),
                        $terminals === [] ? 'unknown terminals' : implode(', ', $terminals), min($times), max($times)),
                    'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) $k0->quinos_kitchen_order_line_id, 'observed_at' => $this->now],
                ['finding_code' => 'TERMINAL_CONFIGURATION_CACHED', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                    'summary' => 'Quinos terminals load printer and item configuration at start-up (KitchenOrderService), so a change applies after the terminal is restarted. '
                        . 'These records are not routing errors. Restarting the listed terminals applies the change.',
                    'rule_code' => 'TERMINAL_CACHE', 'rule_version' => 1, 'observed_at' => $this->now],
            ],
        ];
    }

    private function recordDetection(SourceLine $k, SalesLineSnapshot $s, string $reason, ?array $r): array
    {
        $at = $k->source_created_at?->format('Y-m-d H:i:s');
        $expected = $this->printerList($s->kds_printer_ids);
        $observed = $r === null ? null : $this->printerList($r['printer_ids']);
        $item = (int) $s->quinos_item_id;
        $changes = $this->changesNear($s);
        $kdsKey = implode(',', array_map('intval', (array) $s->kds_printer_ids));

        return [
            'code' => 'TXN_ROUTING_UNCERTAIN',
            'fingerprint' => 'TXN_ROUTING_UNCERTAIN|source_line:' . $k->quinos_kitchen_order_line_id,
            'title' => ($reason === 'record_without_route' ? 'Kitchen record for an item without Kitchen Display routing: ' : 'Kitchen record at another station than its routing: ')
                . $k->description,
            'quinos_sales_id' => (int) $s->quinos_sales_id, 'station' => $k->station_raw, 'terminal' => $s->terminal, 'subject_at' => $at,
            'subjects' => [['type' => 'source_line', 'id' => $k->id], ['type' => 'sales_line', 'id' => $s->id, 'role' => 'related'],
                ['type' => 'bill', 'id' => (int) $s->quinos_sales_id, 'role' => 'related'], ['type' => 'item', 'id' => $item, 'role' => 'related']],
            'details' => ['reason' => $reason, 'kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'sales_line' => (int) $s->quinos_sales_line_id,
                'description' => $k->description, 'station_raw' => $k->station_raw, 'expected_kds' => $expected, 'observed_printers' => $observed,
                'changes' => $changes,
                'cause_key' => $reason === 'record_without_route' ? 'item_routing:item:' . $item
                    : 'station_differs:item:' . $item . ':' . $kdsKey . '>' . implode(',', $r['printer_ids'] ?? [])],
            'findings' => [
                ['finding_code' => 'KITCHEN_RECORD_WRITTEN', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Kitchen line %d: %s × %s at station "%s", created %s. A kitchen display record, not proof of a paper ticket.',
                        $k->quinos_kitchen_order_line_id, self::qty($k->quantity_sent), $k->description, $k->station_raw, $at ?? 'unknown time'),
                    'source_table' => 'tbl_kitchen_order_lines', 'source_id' => (int) $k->quinos_kitchen_order_line_id, 'source_at' => $at,
                    'observed_at' => $k->first_seen_at->format('Y-m-d H:i:s')],
                ['finding_code' => 'ROUTING_AT_SEND', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                    'summary' => $reason === 'record_without_route'
                        ? "The linked sales line's item routing in force at send time has no Kitchen Display printer in Printer 1-4."
                        : "The linked sales line's item routing in force at send time routes it to {$expected}; the station text names {$observed}.",
                    'source_table' => 'kitchen_item_routing_snapshots', 'source_id' => $s->routing_snapshot_id, 'source_at' => $s->source_created_at?->format('Y-m-d H:i:s'),
                    'rule_code' => 'ROUTING_AT_SEND', 'rule_version' => 1, 'observed_at' => $this->now],
                ['finding_code' => 'ROUTING_UNEXPLAINED', 'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                    'summary' => 'The configuration snapshots do not explain this record. Possible causes: a configuration change between collector reads'
                        . ($changes !== [] ? ' (a change was observed within the change window)' : '') . ', a wrong link, or a modifier or combo routed through its parent. No cause is assumed.',
                    'source_table' => 'kitchen_line_links', 'rule_code' => 'ROUTING_RECORD_CHECK', 'rule_version' => 1, 'observed_at' => $this->now],
            ],
        ];
    }

    /** @return array<int, array{ids: list<int>, basis: string}> source line id => linked sales line's Kitchen Display printers at send time */
    private function expectedKdsFor(array $sourceLineIds): array
    {
        if ($sourceLineIds === []) {
            return [];
        }
        $links = LineLink::query()->whereIn('source_line_id', $sourceLineIds)->where('state', '!=', 'rejected')->where('link_kind', 'item')
            ->get(['source_line_id', 'sales_line_snapshot_id']);
        $sales = SalesLineSnapshot::query()->whereIn('id', $links->pluck('sales_line_snapshot_id')->unique())->get(['id', 'kds_printer_ids', 'routing_basis'])->keyBy('id');
        $out = [];
        foreach ($links as $l) {
            $s = $sales->get($l->sales_line_snapshot_id);
            if ($s !== null && $s->kds_printer_ids !== null) {
                $out[(int) $l->source_line_id] = ['ids' => array_map('intval', (array) $s->kds_printer_ids), 'basis' => (string) $s->routing_basis];
            }
        }

        return $out;
    }

    /** Resolver result, or the collector-stored result before the Phase 2 migrations. */
    private function resolve(SourceLine $l, ?array $expected): array
    {
        if ($this->resolver !== null) {
            return $this->resolver->resolve($l->station_raw, $l->printer_name_raw, $l->source_created_at?->format('Y-m-d H:i:s'), $expected);
        }
        $raw = (string) $l->station_raw !== '' ? (string) $l->station_raw : (string) $l->printer_name_raw;

        return ['field' => (string) $l->station_raw !== '' ? 'station' : 'printerName', 'raw' => $raw, 'status' => (string) $l->routing_status,
            'basis' => 'snapshot_at_send', 'class' => $l->routing_status === 'ambiguous' ? 'uncertain' : 'inferred', 'printer_ids' => [],
            'candidates' => [], 'summary' => sprintf('The station text "%s" was not resolved when collected (%s).', $raw, $l->routing_status)];
    }

    // ── Collector coverage ───────────────────────────────────────────────────────────

    /** @return array<string, array<string, mixed>> */
    private function coverageGaps(string $since): array
    {
        $out = [];
        // Phase 6E.4B: every gap that ended in the window, with its original start however long ago it began (a 32-hour stop
        // is one gap of 32 hours). The fingerprint is the start, so a gap is one exception however often it is seen.
        foreach ($this->coverage->gaps(KitchenSync::LINES, $since) as $g) {
            $secs = (int) Carbon::parse($g['to'])->diffInSeconds(Carbon::parse($g['from']), true);
            $fp = 'COL_COVERAGE_GAP|' . $g['from'];
            $paused = $g['reason'] === CoverageTracker::REASON_DISABLED;
            $out[$fp] = ['code' => 'COL_COVERAGE_GAP', 'origin' => 'collector', 'fingerprint' => $fp,
                'title' => sprintf($paused ? 'Monitoring paused by configuration %s – %s (%s)' : 'Monitoring gap %s – %s (%s)', Carbon::parse($g['from'])->format('d M H:i'),
                    Carbon::parse($g['to'])->format(Carbon::parse($g['to'])->isSameDay(Carbon::parse($g['from'])) ? 'H:i' : 'd M H:i'),
                    ExceptionRecorder::duration($secs)),
                'subject_at' => $g['from'],
                'details' => ['from' => $g['from'], 'to' => $g['to'], 'reason' => $g['reason'], 'seconds' => $secs, 'state' => 'recovered'],
                'findings' => [['finding_code' => 'COVERAGE_GAP', 'evidence_class' => 'outside_coverage', 'source_kind' => 'portal_record',
                    'summary' => "Kitchen records were not monitored from {$g['from']} to {$g['to']} (" . ($g['reason'] ?? 'unknown') . '). Missing records in this period cannot be assessed.'
                        . ' Records from this period were read after it ended (catch-up), not by live monitoring.'
                        . ($paused ? ' The scheduled collector was switched off by configuration: a planned pause, not a failure.' : ''),
                    'source_table' => 'kitchen_coverage_periods', 'source_at' => $g['from'], 'observed_at' => $g['to']]]]
                + ($paused ? ['severity' => 'info'] : []);
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function collectorStale(): array
    {
        $global = CollectorState::query()->find(CollectorStateRepository::GLOBAL);
        $last = $global?->last_success_at;
        $max = (int) $this->cfg['collector']['coverage_max_lag_seconds'];
        $kept = (CollectorState::query()->find(self::STATE_STREAM)?->extra ?? [])['collector_paused_since'] ?? null;
        if ($last === null || Carbon::parse($this->now)->diffInSeconds($last, true) <= $max) {
            $this->pausedSince = null;   // collection is current again: the pause note has done its work

            return [];
        }
        // Phase 6E.4B: the scheduled collector switched off by configuration is a planned pause, not an outage. No error is
        // raised; the note lets the gap be labelled when collection resumes, and System Health shows the pause meanwhile.
        if (CoverageTracker::paused()) {
            $this->pausedSince = is_string($kept) ? $kept : $last->format('Y-m-d H:i:s');

            return [];
        }
        $this->pausedSince = is_string($kept) ? $kept : null;
        $fp = 'COL_COLLECTOR_STALE|' . $last->format('Y-m-d H:i:s');

        return [$fp => ['code' => 'COL_COLLECTOR_STALE', 'origin' => 'collector', 'fingerprint' => $fp,
            'title' => 'No successful collection since ' . $last->format('d M H:i:s'), 'subject_at' => $last->format('Y-m-d H:i:s'),
            'details' => ['last_success_at' => $last->format('Y-m-d H:i:s'), 'last_error_code' => $global->last_error_code],
            'findings' => [['finding_code' => 'COLLECTOR_STALE', 'evidence_class' => 'outside_coverage', 'source_kind' => 'portal_record',
                'summary' => 'The last successful collection was at ' . $last->format('Y-m-d H:i:s') . ($global->last_error_code ? " (last error: {$global->last_error_code})" : '')
                    . '. Until collection resumes, absent kitchen records cannot be assessed.',
                'source_table' => 'kitchen_collector_state', 'observed_at' => $this->now]]]];
    }

    // ── Clearing ─────────────────────────────────────────────────────────────────────

    /**
     * @param list<string> $holding fingerprints detected in this run
     * @return array{0: int, 1: int} cleared, held because their evidence is still pending (Phase 6C.2D)
     */
    private function clear(array $holding, string $since): array
    {
        $candidates = ExceptionCase::query()->whereIn('code', self::CLEARABLE)->whereNull('condition_cleared_at')->whereNull('merged_into_id')
            ->whereNotIn('fingerprint', $holding === [] ? [''] : $holding)
            ->where(fn ($q) => $q->whereIn('status', ExceptionCatalogue::ACTIVE)->orWhere('last_observed_at', '>=', $since))->get();
        $primary = $candidates->isEmpty() ? [] : ExceptionSubject::query()->whereIn('exception_id', $candidates->pluck('id'))->where('role', 'primary')
            ->get(['exception_id', 'subject_type', 'subject_id'])->keyBy('exception_id')->all();
        $cleared = 0;
        $held = 0;
        foreach ($candidates->groupBy('code') as $code => $list) {
            $still = $this->reevaluate($code, $list);
            foreach ($list as $ex) {
                if (isset($still[$ex->fingerprint])) {
                    continue;
                }
                $p = $primary[$ex->id] ?? null;
                if ($p !== null && isset($this->pending[$p->subject_type . ':' . $p->subject_id])) {
                    $held++;   // the evidence that decides it is still being collected: kept as it is
                    continue;
                }
                $this->recorder->conditionCleared($ex, $this->now, $this->clearReason($ex));
                $cleared++;
            }
        }

        return [$cleared, $held];
    }

    /** Evaluate the exceptions' own subjects again, without the look-back window. */
    private function reevaluate(string $code, Collection $list): array
    {
        $subjects = fn (string $type) => ExceptionSubject::query()->whereIn('exception_id', $list->pluck('id'))
            ->where('subject_type', $type)->where('role', 'primary')->pluck('subject_id')->all();

        return match ($code) {
            'TXN_EXPECTED_NOT_OBSERVED', 'TXN_UNLOGGED_MOVE_CANDIDATE', 'TXN_SALES_LINE_ORPHANED' => $this->notObserved(SalesLineSnapshot::query()->whereIn('id', $subjects('sales_line'))),
            'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED' => $this->notObserved(SalesLineSnapshot::query()->whereIn('id', $subjects('sales_line')))
                + $this->groups(MatchGroup::query()->whereIn('id', $subjects('match_group'))),
            'TXN_GROUP_SHORT', 'TXN_DUPLICATE_KITCHEN_RECORD', 'TXN_QUANTITY_MISMATCH' => $this->groups(MatchGroup::query()->whereIn('id', $subjects('match_group'))),
            'TXN_LINK_LOW_CONFIDENCE', 'TXN_KITCHEN_LINE_UNLINKED', 'TXN_KITCHEN_LINE_MOVED_OUT' => $this->kitchenLines(SourceLine::query()->whereIn('id', $subjects('source_line'))),
            'TXN_ROUTING_UNCERTAIN' => $this->notObserved(SalesLineSnapshot::query()->whereIn('id', $subjects('sales_line')))
                + $this->recordsVsRouting(SourceLine::query()->whereIn('id', $subjects('source_line'))),
            default => [],   // COL_COLLECTOR_STALE is evaluated globally every run
        };
    }

    private function clearReason(ExceptionCase $ex): string
    {
        $primary = ExceptionSubject::query()->where('exception_id', $ex->id)->where('role', 'primary')->first();
        // Phase 6C.2D: the same subject is now reported under another code (evidence collected since changed its class).
        $now = $primary === null ? null : ($this->detectedSubjects[$primary->subject_type . ':' . $primary->subject_id] ?? null);
        if ($now !== null && $now['code'] !== $ex->code) {
            return mb_substr('Reassessed with the evidence collected since: now reported as ' . $now['code'] . ' ("' . $now['title']
                . '"). The original finding and its evidence are kept.', 0, 1000);
        }
        switch ($ex->code) {
            case 'TXN_PROBABLE_NOT_OBSERVED':
            case 'TXN_POSSIBLE_NOT_OBSERVED':
            case 'TXN_UNLOGGED_MOVE_CANDIDATE':
                if ($primary?->subject_type === 'match_group') {
                    $g = MatchGroup::query()->find($primary->subject_id);

                    return 'The group outcome is now ' . ($g?->outcome ?? 'gone') . ', or its routing is now known.';
                }
                // no break: the same reasons as a confirmed missing record, or the finding moved to another code
            case 'TXN_EXPECTED_NOT_OBSERVED':
                $link = LineLink::query()->where('sales_line_snapshot_id', $primary?->subject_id)->where('state', '!=', 'rejected')
                    ->whereIn('link_kind', ['item', 'void'])->first();
                if ($link !== null) {
                    $k = SourceLine::query()->find($link->source_line_id);

                    return sprintf('A kitchen record is now linked: kitchen line %s (pass %d, %s confidence)%s.', $k?->quinos_kitchen_order_line_id ?? '?',
                        $link->pass, $link->confidence, $k?->observed_late ? ', observed late' : '');
                }
                $s = SalesLineSnapshot::query()->find($primary?->subject_id);
                if ($s !== null && $s->effectiveQuantity() > 0) {
                    // Phase 6C.2C: reassessed with evidence that was not used before (a Back Office save after the send).
                    // Phase 6C.2D: for every code, a confirmed finding included (a save logged later is evidence too).
                    $eval = $this->expected->evaluate($s);
                    if ($eval['level'] === ExpectedRouting::NONE && in_array('backoffice_save_after_send', $eval['reasons'], true)) {
                        return mb_substr('Reassessed: not expected. ' . implode(' ', $eval['evidence'])
                            . ' The original finding and its evidence are kept.', 0, 1000);
                    }
                }

                return $s !== null && $s->effectiveQuantity() <= 0 ? 'The sales line was voided.' : 'The line no longer meets the check conditions.';
            case 'TXN_GROUP_SHORT':
            case 'TXN_DUPLICATE_KITCHEN_RECORD':
            case 'TXN_QUANTITY_MISMATCH':
                if ($ex->code === 'TXN_DUPLICATE_KITCHEN_RECORD' && isset($this->surplusReasons[(int) $primary?->subject_id])) {
                    return mb_substr('Reassessed (a duplicate needs positive evidence): ' . $this->surplusReasons[(int) $primary->subject_id]
                        . ' The original finding and its evidence are kept.', 0, 1000);
                }
                $g = MatchGroup::query()->find($primary?->subject_id);
                if ($g?->outcome === 'follows_parent') {
                    return 'Reassessed: the difference is the modifier lines of items that have no kitchen record themselves; they are now listed with their parent item\'s finding, not raised on their own. The original finding and its evidence are kept.';
                }

                return 'The group outcome is now ' . ($g?->outcome ?? 'gone') . ($g && $g->state !== 'auto' ? ' (decided by a supervisor)' : '') . '.';
            case 'COL_KITCHEN_STREAM_DELAYED':
                return 'Kitchen records are arriving with their orders again: no item is waiting for verification. Items whose record still did not arrive are raised on their own.';
            case 'COL_COLLECTOR_STALE':
                return CoverageTracker::paused()
                    ? 'The scheduled collector was switched off by configuration: monitoring is paused on purpose, not failing. System Health shows the pause.'
                    : 'Collection resumed.';
            case 'TXN_SALES_LINE_ORPHANED':
                $s = SalesLineSnapshot::query()->find($primary?->subject_id);

                return $s !== null && (int) $s->quinos_sales_id > 0 ? sprintf('The line is now on bill %d and is checked as any other line.', $s->quinos_sales_id)
                    : 'The line no longer meets the check conditions.';
            case 'TXN_ROUTING_UNCERTAIN':
                return $primary?->subject_type === 'sales_line'
                    ? 'A kitchen record is now linked to the sales line, or it no longer meets the check conditions.'
                    : 'The kitchen record\'s link was rejected or changed, so the routing question no longer applies.';
            default:
                $k = SourceLine::query()->find($primary?->subject_id);
                if ($k !== null && $k->match_status === 'unlinked' && isset($this->moveCandidates[$k->id])) {
                    // Phase 6C.2F: the record is now explained, as a possibility, by a move without a transfer record.
                    return 'Reassessed: this kitchen record is now reported with a sales line on another bill as a possible move without a transfer '
                        . 'record (TXN_UNLOGGED_MOVE_CANDIDATE, for a supervisor to decide). Nothing is linked. The original finding and its evidence are kept.';
                }
                if ($k !== null && isset($this->followingParent[$k->id])) {
                    return 'Reassessed: this is a modifier line of kitchen line ' . $this->followingParent[$k->id] . ', which has the same problem; it is now listed with that line\'s finding. The original finding and its evidence are kept.';
                }

                return 'The kitchen line is now ' . ($k?->match_status ?? 'gone') . '.';
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /**
     * Phase 6C.2C: a logged transfer off the kitchen record's bill, of the same item (names compared trimmed: kitchen
     * descriptions keep trailing spaces, the parsed log does not) with at least its quantity, after the record was
     * written, whose target the log does not name (Quinos writes "#000000" or "SalesID 000000" for a new split bill,
     * or only the table). Only a transfer the log ties to this bill counts; a similar line on another bill is never used.
     * Each transfer counts once: transfers already explained by a LINKED kitchen record of the same item whose sales
     * line left the bill are not available, and every unlinked record uses up one.
     *
     * @var array<string, array{events: list<ActivityEvent>, used: int}>
     */
    private array $movedOutBudget = [];

    private function movedOut(SourceLine $k, ?int $bill): ?ActivityEvent
    {
        if ($bill === null || $k->source_created_at === null) {
            return null;
        }
        $name = trim((string) $k->description);
        $key = $bill . '|' . $name;
        if (! isset($this->movedOutBudget[$key])) {
            $events = ActivityEvent::query()->whereIn('event_type', ['transfer', 'transfer_item'])->where('quinos_sales_id', $bill)->whereNull('target_sales_id')
                ->orderBy('source_at')->orderBy('quinos_activity_log_id')->get()
                ->filter(fn (ActivityEvent $e) => trim((string) $e->item_description) === $name)->values()->all();
            $moved = $events === [] ? 0 : DB::connection((string) config('kitchen.app_connection'))->table('kitchen_source_lines as k')
                ->join('kitchen_source_orders as o', 'o.id', '=', 'k.source_order_id')
                ->join('kitchen_line_links as l', 'l.source_line_id', '=', 'k.id')
                ->join('kitchen_sales_line_snapshots as s', 's.id', '=', 'l.sales_line_snapshot_id')
                ->where('o.quinos_sales_id_at_send', $bill)->where('l.link_kind', 'item')->where('l.state', '!=', 'rejected')
                ->where('s.quinos_sales_id', '!=', $bill)->get(['k.description'])
                ->filter(fn ($r) => trim((string) $r->description) === $name)->count();
            $this->movedOutBudget[$key] = ['events' => $events, 'used' => $moved];
        }
        $budget = &$this->movedOutBudget[$key];
        $after = $k->source_created_at->copy()->subSeconds((int) ($this->cfg['routing']['evidence_tolerance_seconds'] ?? 900));
        $available = array_slice($budget['events'], $budget['used']);
        foreach ($available as $e) {
            if ($e->source_at !== null && $e->source_at->gte($after) && ($e->quantity === null || (float) $e->quantity >= (float) ($k->quantity_sent ?? 1))) {
                $budget['used']++;

                return $e;
            }
        }

        return null;
    }

    private function printerList(?array $ids): ?string
    {
        if (empty($ids)) {
            return null;
        }

        return implode(', ', array_map(fn ($id) => $this->printerNames[(int) $id] ?? ('printer ' . $id), $ids));
    }

    public static function paperFinding(string $now): array
    {
        return ['finding_code' => 'PAPER_NOT_OBSERVABLE', 'evidence_class' => 'unavailable', 'source_kind' => 'rule',
            'summary' => 'Paper ticket: Not observable. Quinos does not record kitchen ticket printing results, and a kitchen record is never proof that paper printed.',
            'rule_code' => 'PAPER_NOT_OBSERVABLE', 'rule_version' => 1, 'observed_at' => $now];
    }

    private static function qty(mixed $q): string
    {
        $f = (float) $q;

        return abs($f - round($f)) < 1e-9 ? (string) (int) round($f) : rtrim(rtrim(number_format($f, 3, '.', ''), '0'), '.');
    }
}
