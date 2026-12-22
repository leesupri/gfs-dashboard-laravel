<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\MatchGroup;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Routing\NoPreparationPolicy;
use App\Services\Kitchen\Routing\StationMap;
use App\Services\Kitchen\Routing\StationResolver;
use App\Services\Kitchen\Sync\KitchenSync;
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
    public const CLEARABLE = ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_GROUP_SHORT', 'TXN_DUPLICATE_KITCHEN_RECORD', 'TXN_QUANTITY_MISMATCH',
        'TXN_LINK_LOW_CONFIDENCE', 'TXN_KITCHEN_LINE_UNLINKED', 'COL_COLLECTOR_STALE', 'TXN_ROUTING_UNCERTAIN'];

    /** Codes folded into bursts. */
    public const BURST_CODES = ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_KITCHEN_LINE_UNLINKED', 'TXN_LINK_LOW_CONFIDENCE', 'TXN_SOURCE_REMOVED_UNEXPECTEDLY'];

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

    public function __construct(private readonly ExceptionRecorder $recorder, private readonly array $cfg)
    {
    }

    /** @return array<string, mixed> */
    public function run(string $now): array
    {
        $this->prepare($now);
        $runId = 'check-' . Carbon::parse($now)->format('YmdHis');
        $since = Carbon::parse($now)->subHours((int) $this->cfg['exceptions']['check_lookback_hours'])->format('Y-m-d H:i:s');

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($now, $runId, $since) {
            $detections = $this->notObserved(SalesLineSnapshot::query()->where('first_seen_at', '>=', $since))
                + $this->groups(MatchGroup::query()->where('updated_at', '>=', $since))
                + $this->kitchenLines(SourceLine::query()->where(fn ($q) => $q->where('first_seen_at', '>=', $since)
                    ->orWhere('removed_detected_at', '>=', $since)))
                + $this->routing(SourceLine::query()->where('first_seen_at', '>=', $since))
                + $this->recordsVsRouting(SourceLine::query()->where('first_seen_at', '>=', $since))
                + $this->coverageGaps($since)
                + $this->collectorStale();

            $skipped = $this->stats;   // before re-evaluation adds to the counters
            $results = ['created' => 0, 'observed' => 0, 'recurred' => 0];
            foreach ($detections as $d) {
                $results[$this->recorder->observe($d, $now, $runId)]++;
            }
            $cleared = $this->clear(array_keys($detections), $since);
            $grouped = $this->recorder->groupBursts(self::BURST_CODES, $now, $runId);
            $byCause = $this->recorder->groupByCause(['TXN_ROUTING_UNCERTAIN', 'ROUTING_STATION_UNRESOLVED'], $since, $now, $runId);

            return ['run' => $runId, 'detections' => count($detections)] + $results
                + ['cleared' => $cleared, 'grouped_in_bursts' => $grouped, 'grouped_by_cause' => $byCause, 'skipped' => $skipped];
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
        $this->stats = ['outside_coverage' => 0, 'within_grace' => 0, 'excluded_by_rule' => 0, 'routing_basis_unavailable' => 0,
            'bill_voided' => 0, 'in_short_group' => 0, 'routing_changed_near_send' => 0];
    }

    private function skip(string $why): void
    {
        $this->stats[$why] = ($this->stats[$why] ?? 0) + 1;
    }

    // ── TXN_EXPECTED_NOT_OBSERVED ────────────────────────────────────────────────────

    /** @return array<string, array<string, mixed>> */
    private function notObserved(Builder $lines): array
    {
        $out = [];
        $lines->where('type', 1)->where('quantity', '>', 0)->whereNull('quinos_parent_id')->where('presence', 'present')
            ->whereNotNull('kds_printer_ids')->orderBy('id')
            ->chunk(500, function (Collection $chunk) use (&$out) {
                $this->timeline->loadItems($chunk->pluck('quinos_item_id')->filter()->all());
                // A line without a Kitchen Display route is checked only for a configuration change near its send time.
                $eligible = $chunk->filter(fn (SalesLineSnapshot $s) => ! empty($s->kds_printer_ids) || $this->changesNear($s) !== []);
                if ($eligible->isEmpty()) {
                    return;
                }
                $linked = LineLink::query()->whereIn('sales_line_snapshot_id', $eligible->pluck('id'))->where('state', '!=', 'rejected')
                    ->whereIn('link_kind', ['item', 'void'])->pluck('sales_line_snapshot_id')->flip();
                $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $eligible->pluck('quinos_sales_id')->filter()->unique())
                    ->get()->keyBy('quinos_sales_id');
                $short = MatchGroup::query()->where('outcome', 'short')
                    ->whereIn('quinos_sales_id', $eligible->flatMap(fn ($s) => [$s->quinos_sales_id, $s->quinos_sales_id_first_seen])->filter()->unique())
                    ->get(['quinos_sales_id', 'group_key'])->map(fn ($g) => $g->quinos_sales_id . '|' . $g->group_key)->flip();

                foreach ($eligible as $s) {
                    if (isset($linked[$s->id]) || $s->effectiveQuantity() <= 0) {
                        continue;
                    }
                    if ($s->first_seen_at->format('Y-m-d H:i:s') > $this->cutoff) {
                        $this->skip('within_grace');
                        continue;
                    }
                    if ($s->routing_basis !== 'snapshot_at_send') {
                        $this->skip('routing_basis_unavailable');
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
                        $this->skip('outside_coverage');
                        continue;
                    }
                    $changes = $this->changesNear($s);
                    if ($changes !== []) {
                        // order-integrity.md 3.2 rule 2: the routing at send time is not certain, so this is not a missing record.
                        $this->skip('routing_changed_near_send');
                        $d = $this->uncertainLineDetection($s, $changes);
                        $out[$d['fingerprint']] = $d;
                        continue;
                    }
                    $d = $this->notObservedDetection($s);
                    $out[$d['fingerprint']] = $d;
                }
            });

        return $out;
    }

    private function notObservedDetection(SalesLineSnapshot $s): array
    {
        $printers = $this->printerList($s->kds_printer_ids);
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
                'quantity' => (float) $s->quantity, 'kds_printers' => $printers, 'grace_seconds' => $grace],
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
                ['finding_code' => 'KITCHEN_RECORD_NOT_OBSERVED', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                    'summary' => "No kitchen record was linked to this line {$grace} s after it was first observed, while kitchen records were being monitored.",
                    'source_table' => 'kitchen_coverage_periods', 'rule_code' => 'INTEGRITY_NOT_OBSERVED',
                    'rule_version' => (int) $this->cfg['matching']['rule_version'], 'observed_at' => $this->now],
                self::paperFinding($this->now),
            ],
        ];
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
                if ($sales->isEmpty() || $sales->contains(fn (SalesLineSnapshot $s) => $s->routing_basis !== 'snapshot_at_send')) {
                    $this->skip('routing_basis_unavailable');
                    continue;
                }
                $oldest = $sales->min(fn ($s) => $s->first_seen_at->format('Y-m-d H:i:s'));
                $until = Carbon::parse($newest)->addSeconds((int) $this->cfg['integrity']['grace_seconds'])->format('Y-m-d H:i:s');
                if (! $this->coverage->covered(KitchenSync::LINES, $oldest, $this->lastSuccess)
                    || ! $this->coverage->covered(KitchenSync::LINES, $until, $this->lastSuccess)) {
                    $this->skip('outside_coverage');
                    continue;
                }
            }
            $first = $sales->sortBy('source_created_at')->first();
            $code = $codes[$g->outcome];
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
                    'sales_quantity' => (float) $g->sales_quantity_total, 'kitchen_quantity' => (float) $g->kitchen_quantity_total, 'outcome' => $g->outcome],
                'findings' => [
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

    // ── Kitchen lines: ambiguous, low confidence, unlinked, removed unexpectedly ─────

    /** @return array<string, array<string, mixed>> */
    private function kitchenLines(Builder $lines): array
    {
        $out = [];
        $lines->orderBy('id')->chunk(500, function (Collection $chunk) use (&$out) {
            $low = LineLink::query()->whereIn('source_line_id', $chunk->pluck('id'))->where('state', 'auto')->where('pass', 3)
                ->whereIn('link_kind', ['item', 'void', 'remark'])->get()->keyBy('source_line_id');
            $orders = SourceOrder::query()->whereIn('id', $chunk->pluck('source_order_id')->filter()->unique())->get()->keyBy('id');
            foreach ($chunk as $k) {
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
                if ($k->match_status === 'ambiguous' || $lowLink !== null) {
                    $n = count((array) $k->match_candidates);
                    $fp = 'TXN_LINK_LOW_CONFIDENCE|source_line:' . $k->quinos_kitchen_order_line_id;
                    $out[$fp] = $base + ['code' => 'TXN_LINK_LOW_CONFIDENCE', 'fingerprint' => $fp,
                        'title' => ($k->match_status === 'ambiguous' ? 'Ambiguous kitchen match: ' : 'Low-confidence kitchen match: ') . $k->description,
                        'details' => ['kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'description' => $k->description, 'match_status' => $k->match_status,
                            'candidates' => $n, 'low_link' => $lowLink?->sales_line_snapshot_id],
                        'findings' => [$record, ['finding_code' => $k->match_status === 'ambiguous' ? 'MATCH_AMBIGUOUS' : 'MATCH_PASS3',
                            'evidence_class' => 'uncertain', 'source_kind' => 'rule',
                            'summary' => $k->match_status === 'ambiguous'
                                ? "{$n} sales lines are equally good candidates for this kitchen line. It is not linked until a supervisor decides."
                                : 'Linked only by the same table and description within ' . ((int) $this->cfg['matching']['pass3_window_seconds'] / 60) . ' minutes (pass 3).',
                            'source_table' => 'kitchen_source_lines', 'source_id' => $k->id, 'rule_code' => $k->match_status === 'ambiguous' ? 'MATCH_AMBIGUOUS' : 'MATCH_PASS3',
                            'rule_version' => (int) $this->cfg['matching']['rule_version'], 'observed_at' => $this->now]]];
                }
                if ($k->match_status === 'unlinked' && $k->first_seen_at->format('Y-m-d H:i:s') <= $this->cutoff) {
                    $fp = 'TXN_KITCHEN_LINE_UNLINKED|source_line:' . $k->quinos_kitchen_order_line_id;
                    $out[$fp] = $base + ['code' => 'TXN_KITCHEN_LINE_UNLINKED', 'fingerprint' => $fp,
                        'title' => 'Kitchen record without a sales line: ' . $k->description,
                        'details' => ['kitchen_line' => (int) $k->quinos_kitchen_order_line_id, 'description' => $k->description],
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

    // ── TXN_ROUTING_UNCERTAIN ────────────────────────────────────────────────────────

    /** Configuration changes that could affect a sales line's routing, within the change window of its send time. */
    private function changesNear(SalesLineSnapshot $s): array
    {
        if ($s->quinos_item_id === null || $s->source_created_at === null || $s->routing_basis !== 'snapshot_at_send') {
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
        $lines->where('presence', 'present')->orderBy('id')->chunk(500, function (Collection $chunk) use (&$out) {
            $links = LineLink::query()->whereIn('source_line_id', $chunk->pluck('id'))->where('state', '!=', 'rejected')
                ->where('link_kind', 'item')->get()->keyBy('source_line_id');
            if ($links->isEmpty()) {
                return;
            }
            $sales = SalesLineSnapshot::query()->whereIn('id', $links->pluck('sales_line_snapshot_id')->unique())->get()->keyBy('id');
            $this->timeline->loadItems($sales->pluck('quinos_item_id')->filter()->all());
            foreach ($chunk as $k) {
                $s = ($link = $links->get($k->id)) ? $sales->get($link->sales_line_snapshot_id) : null;
                if ($s === null || $s->routing_basis !== 'snapshot_at_send' || $s->kds_printer_ids === null) {
                    continue;
                }
                $kds = array_map('intval', (array) $s->kds_printer_ids);
                if ($kds === []) {
                    $d = $this->recordDetection($k, $s, 'record_without_route', null);
                    $out[$d['fingerprint']] = $d;
                    continue;
                }
                if ($this->resolver === null || (string) $k->station_raw === '' && (string) $k->printer_name_raw === '') {
                    continue;
                }
                $r = $this->resolve($k, ['ids' => $kds, 'basis' => 'snapshot_at_send']);
                $seen = $r['printer_ids'];
                sort($seen);
                sort($kds);
                if ($r['status'] === 'exact' && $r['basis'] === 'snapshot_at_send' && $seen !== $kds) {
                    $d = $this->recordDetection($k, $s, 'station_differs', $r);
                    $out[$d['fingerprint']] = $d;
                }
            }
        });

        return $out;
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
        foreach ($this->coverage->gaps(KitchenSync::LINES, $since) as $g) {
            $secs = (int) Carbon::parse($g['to'])->diffInSeconds(Carbon::parse($g['from']), true);
            $fp = 'COL_COVERAGE_GAP|' . $g['from'];
            $out[$fp] = ['code' => 'COL_COVERAGE_GAP', 'origin' => 'collector', 'fingerprint' => $fp,
                'title' => sprintf('Monitoring gap %s – %s (%s)', Carbon::parse($g['from'])->format('d M H:i'), Carbon::parse($g['to'])->format('H:i'),
                    ExceptionRecorder::duration($secs)),
                'subject_at' => $g['from'],
                'details' => ['from' => $g['from'], 'to' => $g['to'], 'reason' => $g['reason'], 'seconds' => $secs],
                'findings' => [['finding_code' => 'COVERAGE_GAP', 'evidence_class' => 'outside_coverage', 'source_kind' => 'portal_record',
                    'summary' => "Kitchen records were not monitored from {$g['from']} to {$g['to']} (" . ($g['reason'] ?? 'unknown') . '). Missing records in this period cannot be assessed.',
                    'source_table' => 'kitchen_coverage_periods', 'source_at' => $g['from'], 'observed_at' => $g['to']]]];
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function collectorStale(): array
    {
        $global = CollectorState::query()->find(CollectorStateRepository::GLOBAL);
        $last = $global?->last_success_at;
        $max = (int) $this->cfg['collector']['coverage_max_lag_seconds'];
        if ($last === null || Carbon::parse($this->now)->diffInSeconds($last, true) <= $max) {
            return [];
        }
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

    /** @param list<string> $holding fingerprints detected in this run */
    private function clear(array $holding, string $since): int
    {
        $candidates = ExceptionCase::query()->whereIn('code', self::CLEARABLE)->whereNull('condition_cleared_at')->whereNull('merged_into_id')
            ->whereNotIn('fingerprint', $holding === [] ? [''] : $holding)
            ->where(fn ($q) => $q->whereIn('status', ExceptionCatalogue::ACTIVE)->orWhere('last_observed_at', '>=', $since))->get();
        $cleared = 0;
        foreach ($candidates->groupBy('code') as $code => $list) {
            $still = $this->reevaluate($code, $list);
            foreach ($list as $ex) {
                if (isset($still[$ex->fingerprint])) {
                    continue;
                }
                $this->recorder->conditionCleared($ex, $this->now, $this->clearReason($ex));
                $cleared++;
            }
        }

        return $cleared;
    }

    /** Evaluate the exceptions' own subjects again, without the look-back window. */
    private function reevaluate(string $code, Collection $list): array
    {
        $subjects = fn (string $type) => ExceptionSubject::query()->whereIn('exception_id', $list->pluck('id'))
            ->where('subject_type', $type)->where('role', 'primary')->pluck('subject_id')->all();

        return match ($code) {
            'TXN_EXPECTED_NOT_OBSERVED' => $this->notObserved(SalesLineSnapshot::query()->whereIn('id', $subjects('sales_line'))),
            'TXN_GROUP_SHORT', 'TXN_DUPLICATE_KITCHEN_RECORD', 'TXN_QUANTITY_MISMATCH' => $this->groups(MatchGroup::query()->whereIn('id', $subjects('match_group'))),
            'TXN_LINK_LOW_CONFIDENCE', 'TXN_KITCHEN_LINE_UNLINKED' => $this->kitchenLines(SourceLine::query()->whereIn('id', $subjects('source_line'))),
            'TXN_ROUTING_UNCERTAIN' => $this->notObserved(SalesLineSnapshot::query()->whereIn('id', $subjects('sales_line')))
                + $this->recordsVsRouting(SourceLine::query()->whereIn('id', $subjects('source_line'))),
            default => [],   // COL_COLLECTOR_STALE is evaluated globally every run
        };
    }

    private function clearReason(ExceptionCase $ex): string
    {
        $primary = ExceptionSubject::query()->where('exception_id', $ex->id)->where('role', 'primary')->first();
        switch ($ex->code) {
            case 'TXN_EXPECTED_NOT_OBSERVED':
                $link = LineLink::query()->where('sales_line_snapshot_id', $primary?->subject_id)->where('state', '!=', 'rejected')
                    ->whereIn('link_kind', ['item', 'void'])->first();
                if ($link !== null) {
                    $k = SourceLine::query()->find($link->source_line_id);

                    return sprintf('A kitchen record is now linked: kitchen line %s (pass %d, %s confidence)%s.', $k?->quinos_kitchen_order_line_id ?? '?',
                        $link->pass, $link->confidence, $k?->observed_late ? ', observed late' : '');
                }
                $s = SalesLineSnapshot::query()->find($primary?->subject_id);

                return $s !== null && $s->effectiveQuantity() <= 0 ? 'The sales line was voided.' : 'The line no longer meets the check conditions.';
            case 'TXN_GROUP_SHORT':
            case 'TXN_DUPLICATE_KITCHEN_RECORD':
            case 'TXN_QUANTITY_MISMATCH':
                $g = MatchGroup::query()->find($primary?->subject_id);

                return 'The group outcome is now ' . ($g?->outcome ?? 'gone') . ($g && $g->state !== 'auto' ? ' (decided by a supervisor)' : '') . '.';
            case 'COL_COLLECTOR_STALE':
                return 'Collection resumed.';
            case 'TXN_ROUTING_UNCERTAIN':
                return $primary?->subject_type === 'sales_line'
                    ? 'A kitchen record is now linked to the sales line, or it no longer meets the check conditions.'
                    : 'The kitchen record\'s link was rejected or changed, so the routing question no longer applies.';
            default:
                $k = SourceLine::query()->find($primary?->subject_id);

                return 'The kitchen line is now ' . ($k?->match_status ?? 'gone') . '.';
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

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
