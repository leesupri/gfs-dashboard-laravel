<?php

namespace App\Services\Kitchen\Health;

use App\Models\Kitchen\CollectorRun;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\TerminalClock;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Services\Kitchen\Collector\KitchenCollector;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Source\QuinosKitchenSource;
use App\Services\Kitchen\Source\ReadOnlyQuery;
use App\Services\Kitchen\Source\SourceConnectionFactory;
use App\Services\Kitchen\Source\SourceGuard;
use App\Services\Kitchen\Source\SourceRefusedException;
use App\Services\Kitchen\Collector\FailureClassifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Collector diagnostics (kitchen:health). Reads the application database only, unless a probe
 * is asked for: the probe passes the same source guard as the collector, then runs SELECT NOW().
 */
final class CollectorHealth
{
    public function __construct(
        private readonly SourceConnectionFactory $factory,
        private readonly SourceGuard $guard,
        private readonly FailureClassifier $classifier,
    ) {
    }

    public function tablesReady(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_collector_state');
    }

    /** @return array<string, mixed> */
    public function report(bool $probe = false): array
    {
        $cfg = (array) config('kitchen.collector');
        $out = [
            'flags' => [
                'collector_enabled' => (bool) $cfg['enabled'],
                'allow_production_source' => (bool) $cfg['allow_production_source'],
                'environment' => (string) app()->environment(),
                'source_connection' => (string) $cfg['source_connection'],
            ],
            'tables_ready' => $this->tablesReady(),
        ];
        if ($probe) {
            $out['probe'] = $this->probe();
        }
        if (! $out['tables_ready']) {
            return $out + ['status' => 'not_migrated'];
        }

        $now = Carbon::now();
        $maxLag = (int) $cfg['coverage_max_lag_seconds'];
        $global = CollectorState::query()->find(CollectorStateRepository::GLOBAL);
        $streams = [];
        foreach (KitchenCollector::COVERAGE_STREAMS as $stream) {
            $s = CollectorState::query()->find($stream);
            $streams[$stream] = [
                'watermark' => $s?->watermark_id,
                'last_success_at' => $s?->last_success_at?->format('Y-m-d H:i:s'),
                'seconds_since_success' => $s?->last_success_at ? (int) $now->diffInSeconds($s->last_success_at, true) : null,
                'catching_up' => (bool) (($s?->extra ?? [])['backlog'] ?? false),
            ];
        }
        $coverage = new CoverageTracker($maxLag);
        $since = $now->copy()->subDay()->format('Y-m-d H:i:s');

        $out += [
            'collector' => self::collectorRow($global),
            'streams' => $streams,
            // Phase 6E.4B: gaps that ENDED in the last 24 hours, each with its original start (however long ago it began)
            'coverage_gaps_24h' => array_merge(...array_map(fn ($s) => array_map(fn ($g) => ['stream' => $s] + $g,
                $coverage->gaps($s, $since)), KitchenCollector::COVERAGE_STREAMS)),
            'coverage_interrupted_now' => $coverage->current(\App\Services\Kitchen\Sync\KitchenSync::LINES, $streams[\App\Services\Kitchen\Sync\KitchenSync::LINES]['last_success_at'] ?? null, $now->format('Y-m-d H:i:s')),
            'recent_runs' => CollectorRun::query()->orderByDesc('id')->limit(5)->get()->map(fn (CollectorRun $r) => [
                'trigger' => $r->trigger, 'status' => $r->status, 'started_at' => $r->started_at?->format('Y-m-d H:i:s'),
                'cycles' => $r->cycles, 'failed_cycles' => $r->failed_cycles, 'queries' => $r->queries,
                'duration_ms' => $r->duration_ms, 'error_code' => $r->error_code,
            ])->all(),
            'kitchen_lines_24h' => [
                'routing' => SourceLine::query()->where('first_seen_at', '>=', $since)->selectRaw('routing_status AS k, COUNT(*) AS n')
                    ->groupBy('routing_status')->pluck('n', 'k')->all(),
                'matching' => SourceLine::query()->where('first_seen_at', '>=', $since)->selectRaw('match_status AS k, COUNT(*) AS n')
                    ->groupBy('match_status')->pluck('n', 'k')->all(),
                'observed_late' => SourceLine::query()->where('first_seen_at', '>=', $since)->where('observed_late', true)->count(),
            ],
            'terminal_clocks_today' => TerminalClock::query()->where('sample_date', $now->toDateString())->orderBy('terminal')->get()
                ->map(fn (TerminalClock $t) => ['terminal' => $t->terminal, 'offset_min' => $t->offset_min_seconds,
                    'offset_max' => $t->offset_max_seconds, 'samples' => $t->sample_count])->all(),
        ];
        $out['status'] = $this->status($out, $now, $maxLag);

        return $out;
    }

    /**
     * The collector's status and last success only (Phase 6C.2, the analytics dashboard): the same rule as report(),
     * from the collector state row alone, without the 24-hour line counts, runs and clocks report() also reads.
     *
     * @return array{status: string, collector?: array<string, mixed>}
     */
    public function brief(): array
    {
        if (! $this->tablesReady()) {
            return ['status' => 'not_migrated'];
        }
        $r = ['collector' => self::collectorRow(CollectorState::query()->find(CollectorStateRepository::GLOBAL))];

        return $r + ['status' => $this->status($r, Carbon::now(), (int) config('kitchen.collector.coverage_max_lag_seconds'))];
    }

    /** @return array<string, mixed> */
    private static function collectorRow(?CollectorState $global): array
    {
        return [
            'last_success_at' => $global?->last_success_at?->format('Y-m-d H:i:s'),
            'last_activity_at' => $global?->last_activity_at?->format('Y-m-d H:i:s'),
            'consecutive_failures' => (int) ($global?->consecutive_failures ?? 0),
            'last_error_code' => $global?->last_error_code,
            'last_error_at' => $global?->last_error_at?->format('Y-m-d H:i:s'),
            'backoff_until' => $global?->backoff_until?->format('Y-m-d H:i:s'),
            'circuit_open_since' => $global?->circuit_open_since?->format('Y-m-d H:i:s'),
        ];
    }

    private function status(array $r, Carbon $now, int $maxLag): string
    {
        $c = $r['collector'];
        if ($c['last_success_at'] === null) {
            return 'never_run';
        }
        if ($c['circuit_open_since'] !== null) {
            return 'circuit_open';
        }
        if ($c['consecutive_failures'] > 0) {
            return 'failing';
        }
        if ($now->diffInSeconds(Carbon::parse($c['last_success_at']), true) > $maxLag) {
            // Phase 6E.4B: the scheduled collector switched off by configuration is a planned pause, not an outage
            return CoverageTracker::paused() ? 'paused' : 'stale';
        }

        return 'ok';
    }

    /** @return array<string, mixed> */
    private function probe(): array
    {
        $started = microtime(true);
        try {
            $db = $this->factory->connect();
            $this->guard->check($db);
            $src = new QuinosKitchenSource(new ReadOnlyQuery($db));
            $serverNow = $src->serverNow();
            $offset = $serverNow === null ? null : Carbon::parse($serverNow)->getTimestamp() - Carbon::now()->getTimestamp();

            return ['ok' => true, 'ms' => (int) round((microtime(true) - $started) * 1000), 'db_clock_offset_seconds' => $offset];
        } catch (SourceRefusedException $e) {
            return ['ok' => false, 'code' => $e->reason, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            $code = $this->classifier->classify($e);
            $this->factory->reset();

            return ['ok' => false, 'code' => $code, 'message' => $this->classifier->message($code)];
        }
    }
}
