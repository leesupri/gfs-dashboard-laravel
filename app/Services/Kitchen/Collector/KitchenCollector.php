<?php

namespace App\Services\Kitchen\Collector;

use App\Models\Kitchen\CollectorState;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Services\Kitchen\Clock\ClockEvidence;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Matching\KitchenLineMatcher;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Source\QuinosKitchenSource;
use App\Services\Kitchen\Source\ReadOnlyQuery;
use App\Services\Kitchen\Source\SourceConnectionFactory;
use App\Services\Kitchen\Source\SourceGuard;
use App\Services\Kitchen\Source\SourceRefusedException;
use App\Services\Kitchen\Sync\ActivitySync;
use App\Services\Kitchen\Sync\ConfigSync;
use App\Services\Kitchen\Sync\KitchenSync;
use App\Services\Kitchen\Sync\SalesSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One collector cycle (docs/kitchen-operations/architecture.md, 4). Reads Quinos with SELECT
 * only and writes the application database only. Everything a cycle writes, watermarks
 * included, is committed in one transaction: a failed cycle leaves no partial state and the
 * next cycle reads the same rows again (every write is keyed by the Quinos id).
 */
final class KitchenCollector
{
    /** Incremental streams and their Quinos tables. */
    public const STREAMS = [
        ActivitySync::STREAM => 'tbl_activity_logs',
        KitchenSync::ORDERS => 'tbl_kitchen_orders',
        KitchenSync::LINES => 'tbl_kitchen_order_lines',
        SalesSync::LINES => 'tbl_sales_lines',
    ];

    /** Streams whose monitoring coverage is tracked. */
    public const COVERAGE_STREAMS = [ActivitySync::STREAM, KitchenSync::ORDERS, KitchenSync::LINES, SalesSync::LINES, SalesSync::BILLS];

    public function __construct(
        private readonly SourceConnectionFactory $factory,
        private readonly SourceGuard $guard,
        private readonly CollectorStateRepository $state,
        private readonly ConfigSync $config,
        private readonly ActivitySync $activity,
        private readonly KitchenSync $kitchen,
        private readonly SalesSync $sales,
        private readonly KitchenLineMatcher $matcher,
        private readonly CoverageTracker $coverage,
        private readonly ClockEvidence $clocks,
        private readonly array $cfg,
        private readonly ?WorkItemBuilder $workItems = null,
    ) {
    }

    /** Phase 6C.2G: the settings snapshot of the cycle in progress (refreshed at the start of each cycle). */
    private ?\App\Services\Kitchen\Monitor\KitchenSettings $settings = null;

    /**
     * @param array{init_lookback_ids?: ?int} $options init_lookback_ids: on a stream's first cycle, start
     *        this many ids below the current maximum instead of at it (development only)
     * @return array<string, mixed> cycle report
     */
    public function cycle(string $now, array $options = []): array
    {
        $started = microtime(true);
        $db = $this->factory->connect();
        $this->guard->check($db);
        $q = new ReadOnlyQuery($db);
        $src = new QuinosKitchenSource($q, (int) $this->cfg['batch']['pk_list']);

        $serverNow = $src->serverNow();   // cheap first query: a down server costs one attempt
        $global = $this->state->get(CollectorStateRepository::GLOBAL);
        $prev = $global->last_success_at;
        $continuous = $prev !== null && Carbon::parse($now)->diffInSeconds($prev, true) <= (int) $this->cfg['coverage_max_lag_seconds'];
        $c = new CycleContext($src, $now, $continuous ? $prev->format('Y-m-d H:i:s') : null, $this->clocks, $this->catchUpBefore($now, $continuous));
        // Phase 6C.2G: one settings snapshot per cycle. The collector process runs cycles for ~50 s; the container's
        // KitchenSettings and the printer classification cache would otherwise keep what they first read. Reset here,
        // every service of this cycle then reads (once) the values stored now; a change saved meanwhile applies next cycle.
        $this->settings = app(\App\Services\Kitchen\Monitor\KitchenSettings::class);
        $this->settings->refresh();
        \App\Services\Kitchen\Routing\PrinterClassification::flush();

        try {
            $match = DB::connection((string) config('kitchen.app_connection'))->transaction(
                fn () => $this->steps($c, $global, $options));
        } catch (\Throwable $e) {
            $this->clocks->discard();
            throw $e;
        }

        return [
            'now' => $now,
            'rows' => $c->rows,
            'counts' => $c->counts,
            'backlog' => array_keys($c->backlog),
            'activity' => $c->activity,
            'initialised' => array_keys($c->initialised),
            'watermarks' => $c->watermarks,
            'bills_matched' => count($c->bills),
            'matching' => $match,
            'queries' => $q->count(),
            'db_clock_offset_seconds' => $this->clocks->serverOffset($serverNow, $now),
            'gap_seconds' => $prev === null ? null : (int) Carbon::parse($now)->diffInSeconds($prev, true),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    private function steps(CycleContext $c, CollectorState $global, array $options): array
    {
        $before = [];
        foreach ([...self::COVERAGE_STREAMS, ConfigSync::STREAM, KitchenSync::RECHECK] as $stream) {
            $before[$stream] = $this->state->get($stream);
        }
        $this->initialise($c, $before, $options['init_lookback_ids'] ?? null);
        $startSalesWatermark = isset($c->initialised[SalesSync::LINES]) ? null : $c->watermarks[SalesSync::LINES];
        $backlog = fn (string $s) => (bool) (($before[$s]->extra ?? [])['backlog'] ?? false);

        $configRan = false;
        if ($this->config->due($c->now)) {
            $this->config->run($c);
            $configRan = true;
        }

        $this->activity->run($c, $backlog(ActivitySync::STREAM));
        $this->kitchen->orders($c);
        $this->kitchen->lines($c);
        $this->sales->lines($c, $backlog(SalesSync::LINES));

        $cycleNo = (int) (($global->extra ?? [])['cycles'] ?? 0) + 1;
        if ($cycleNo % max(1, (int) $this->cfg['reconcile']['every_cycles']) === 0) {
            $this->activity->reconcile($c);
            $this->kitchen->reconcile($c);
            $this->sales->reconcile($c);
        }

        $this->sales->bills($c, $startSalesWatermark);
        $this->kitchen->recheck($c);
        foreach ([SalesSync::LINES, ActivitySync::STREAM] as $stream) {
            if ($backlog($stream) && ! isset($c->backlog[$stream])) {
                $this->settleAfterCatchUp($c);
                break;
            }
        }
        $match = $this->matcher->matchBills(array_keys($c->bills));
        $c->count('clock_terminals', $this->clocks->flush($c->now));

        foreach (self::COVERAGE_STREAMS as $stream) {
            $this->coverage->succeeded($stream, $c->now, $before[$stream], $global);
            $state = $this->state->succeeded($stream, $c->now, $c->watermarks[$stream] ?? null, $c->activity);
            $state->extra = ['backlog' => isset($c->backlog[$stream])] + ($state->extra ?? []);
            $state->save();
        }
        $this->state->succeeded(KitchenSync::RECHECK, $c->now);
        // Phase 3: place the new kitchen lines at their stations (application database only; after the
        // coverage update, so a line's timing knows whether it was seen while monitored).
        if ($this->workItems !== null) {
            $c->count('work_items', $this->workItems->sync($c->now, settings: $this->settings)['created']);
            // Phase 4: record cancellations, quantity changes and bill movements against the work items,
            // when this cycle saw bill or sales-line changes (and every 20th cycle as a safety net).
            $changed = 0;
            foreach (['bills_changed', 'bills_removed', 'sales_lines_changed', 'sales_lines_removed', 'sales_lines_moved', 'work_items'] as $k) {
                $changed += (int) ($c->counts[$k] ?? 0);
            }
            if ($changed > 0 || $cycleNo % 20 === 0) {
                $r = (new \App\Services\Kitchen\Monitor\WorkItemReconciler((int) config('kitchen.monitor.window_hours', 12), (int) config('kitchen.monitor.reconcile_chunk', 500)))->run($c->now);
                $c->count('work_items_reconciled', $r['cancelled'] + $r['reduced'] + $r['increased'] + $r['moved'] + $r['uncertain']);
            }
        }
        if ($configRan) {
            $this->state->succeeded(ConfigSync::STREAM, $c->now);
        }
        $g = $this->state->recovered($c->now, $c->activity);
        $g->extra = ['cycles' => $cycleNo] + ($g->extra ?? []);
        $g->save();

        return $match;
    }

    /**
     * Phase 6C.2D (Part 3): the sales-line or activity catch-up finished in this cycle. During it, a kitchen record may
     * have been matched before the sales line or the transfer that explains it was read (on another bill, or on the
     * same table, so not touched by its arrival). The bills of kitchen records still unlinked or ambiguous, first seen
     * within the check look-back (or earlier, while the integrity check still holds evidence as pending), are matched
     * once more. The matcher's rules are unchanged; confirmed and rejected links are kept as they are.
     */
    private function settleAfterCatchUp(CycleContext $c): void
    {
        $since = Carbon::parse($c->now)->subHours((int) config('kitchen.exceptions.check_lookback_hours', 24))->format('Y-m-d H:i:s');
        $pending = ($this->state->get(\App\Services\Kitchen\Exceptions\IntegrityChecker::STATE_STREAM)->extra ?? [])['pending_since'] ?? null;
        if (is_string($pending) && $pending < $since) {
            $since = $pending;
        }
        $orders = \App\Models\Kitchen\SourceLine::query()->whereIn('match_status', ['unlinked', 'ambiguous'])->where('presence', 'present')
            ->where('first_seen_at', '>=', $since)->distinct()->pluck('source_order_id')->all();
        $bills = [];
        foreach (array_chunk($orders, 1000) as $chunk) {
            array_push($bills, ...\App\Models\Kitchen\SourceOrder::query()->whereIn('id', $chunk)->distinct()->pluck('quinos_sales_id_at_send')->map(fn ($v) => (int) $v)->all());
        }
        $c->touch(...$bills);
        $c->count('bills_rematched_after_catch_up', count(array_unique($bills)));
    }

    /**
     * Phase 6C.2B (P1-2): the source time before which a row counts as catch-up: the start of the current kitchen-line
     * coverage period (this cycle, after an outage or on the first cycle) less catch_up_tolerance_seconds, which
     * absorbs terminal clock differences. Such rows are stored as observed late: they are evidence for investigation,
     * but no live workflow timing is applied to them.
     */
    private function catchUpBefore(string $now, bool $continuous): ?string
    {
        $start = $continuous
            ? \App\Models\Kitchen\CoveragePeriod::query()->where('stream', KitchenSync::LINES)->whereNull('covered_to')->orderByDesc('id')->value('covered_from')
            : $now;
        if ($start === null) {
            $start = $now;
        }

        return Carbon::parse($start)->subSeconds((int) ($this->cfg['catch_up_tolerance_seconds'] ?? 900))->format('Y-m-d H:i:s');
    }

    /** @param array<string, CollectorState> $before */
    private function initialise(CycleContext $c, array $before, ?int $lookback): void
    {
        if ($lookback !== null && app()->environment('production')) {
            throw new SourceRefusedException('init_lookback_not_allowed', 'Refused: an initial look-back is for development only.');
        }
        foreach (self::STREAMS as $stream => $table) {
            if ($before[$stream]->watermark_id !== null) {
                $c->watermarks[$stream] = (int) $before[$stream]->watermark_id;
                continue;
            }
            // First cycle: start at the current end (no history backfill) unless a development look-back is given.
            $max = $c->src->maxId($table);
            $c->watermarks[$stream] = max(0, $max - max(0, (int) $lookback));
            $this->state->initialise($stream, $c->watermarks[$stream], $c->now);
            $c->initialised[$stream] = true;
        }
    }
}
