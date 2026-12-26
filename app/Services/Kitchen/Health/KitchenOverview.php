<?php

namespace App\Services\Kitchen\Health;

use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Services\Kitchen\Collector\KitchenCollector;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Monitor\KitchenSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Operations Overview (Phase 1A). Local snapshot data only: no Quinos query, no live probe.
 * "Quinos connection" is the state the collector last recorded, labelled as such.
 */
final class KitchenOverview
{
    public function __construct(private readonly CollectorHealth $health, private readonly KitchenSettings $settings)
    {
    }

    public static function tablesReady(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_exceptions');
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $now = Carbon::now();
        $today = $now->copy()->startOfDay()->format('Y-m-d H:i:s');
        $week = $now->copy()->subDays(7)->format('Y-m-d H:i:s');
        $month = $now->copy()->subDays(30)->format('Y-m-d H:i:s');
        $report = $this->health->report(false);

        $byStatus = ExceptionCase::query()->whereNull('merged_into_id')->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all();
        $closedWeek = ExceptionCase::query()->whereNull('merged_into_id')->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)->where('updated_at', '>=', $week)
            ->whereIn('status', ExceptionCatalogue::CLOSED)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all();
        $active = ExceptionCase::query()->whereNull('merged_into_id')->whereIn('status', ExceptionCatalogue::ACTIVE);

        $resolved = ExceptionCase::query()->where('status', 'resolved')->where('decided_at', '>=', $month)->limit(2000)
            ->get(['resolution_code', 'first_observed_at', 'decided_at']);
        $minutes = $resolved->map(fn ($e) => $e->decided_at && $e->first_observed_at ? $e->first_observed_at->diffInMinutes($e->decided_at, true) : null)
            ->filter(fn ($m) => $m !== null)->sort()->values();

        return [
            'now' => $now->format('Y-m-d H:i:s'),
            'observed_today' => [
                'kitchen_orders' => SourceOrder::query()->where('source_created_at', '>=', $today)->count(),
                'kitchen_lines' => SourceLine::query()->where('source_created_at', '>=', $today)->count(),
                'sales_lines' => SalesLineSnapshot::query()->where('source_created_at', '>=', $today)->count(),
            ],
            'status_counts' => $byStatus,
            'closed_7d' => $closedWeek,
            'active_total' => (clone $active)->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)->count(),
            'unassigned' => (clone $active)->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)->whereNull('assigned_to')->count(),
            'by_code' => (clone $active)->selectRaw('code, COUNT(*) AS n')->groupBy('code')->orderByDesc('n')->pluck('n', 'code')->all(),
            'bursts' => (clone $active)->where('code', 'BURST')->orderByDesc('last_observed_at')->limit(3)->get(),
            'causes' => (clone $active)->where('code', 'ROUTING_CAUSE')->withCount('children')->orderByDesc('last_observed_at')->limit(3)->get(),
            'recurrence' => [
                'awaiting_review' => ExceptionCase::query()->whereNotNull('recurred_at')->where('recurrence_reviewed', false)->count(),
                'recurred_30d' => ExceptionCase::query()->where('recurred_at', '>=', $month)->count(),
                'recurrences_30d' => (int) ExceptionCase::query()->where('recurred_at', '>=', $month)->sum('recurrence_count'),
            ],
            'resolution' => [
                'resolved_30d' => $resolved->count(),
                'by_reason' => $resolved->countBy('resolution_code')->sortDesc()->all(),
                'median_minutes' => $minutes->isEmpty() ? null : (int) $minutes[intdiv($minutes->count(), 2)],
                'auto_cleared_30d' => ExceptionCase::query()->where('status', 'auto_cleared')->where('auto_cleared_at', '>=', $month)->count(),
                'rejected_30d' => ExceptionCase::query()->where('status', 'rejected')->where('decided_at', '>=', $month)->count(),
            ],
            'recent' => ExceptionCase::query()->whereNull('merged_into_id')->whereIn('status', ExceptionCatalogue::ACTIVE)->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)
                ->with('assignee:id,name')->orderByDesc('last_observed_at')->limit(8)->get(),
            'collector' => $report,
            'connection' => self::connection($report),
            'coverage' => $this->coverage($now, $report),
            'collected' => $this->collected(),
            'collector_enabled' => (bool) config('kitchen.collector.enabled'),
            'operating_mode' => $this->operatingModes(),
        ];
    }

    /**
     * Phase 6C.2G: what has been collected from Quinos, whatever the live coverage. Coverage is the share of TIME the
     * collector watched live; records from the rest of the time are read afterwards (observed late), not lost.
     *
     * @return array{kitchen_orders: int, kitchen_lines: int, first_at: ?string, last_at: ?string, observed_late_orders: int}
     */
    private function collected(): array
    {
        $range = SourceOrder::query()->selectRaw('COUNT(*) AS n, MIN(source_created_at) AS first_at, MAX(source_created_at) AS last_at')->first();

        return ['kitchen_orders' => (int) ($range->n ?? 0), 'kitchen_lines' => SourceLine::query()->count(),
            'first_at' => $range?->first_at !== null ? (string) $range->first_at : null, 'last_at' => $range?->last_at !== null ? (string) $range->last_at : null,
            'observed_late_orders' => SourceOrder::query()->where('observed_late', true)->count()];
    }

    /** @return array{system: array{value: int, source: string}, stations: array<int, int>, active_stations: int} mode => number of active stations */
    private function operatingModes(): array
    {
        $byMode = [];
        $ids = Station::query()->where('status', 'active')->pluck('id');
        foreach ($ids as $id) {
            $m = $this->settings->operatingMode((int) $id);
            $byMode[$m] = ($byMode[$m] ?? 0) + 1;
        }
        ksort($byMode);

        return ['system' => $this->settings->describeOperatingMode(null), 'stations' => $byMode, 'active_stations' => $ids->count()];
    }

    /** @return array{state: string, label: string, detail: string} as last recorded by the collector */
    public static function connection(array $report): array
    {
        $status = $report['status'] ?? 'not_migrated';
        $c = $report['collector'] ?? [];

        return match ($status) {
            'ok' => ['state' => 'ok', 'label' => 'Connected', 'detail' => 'As of the last successful collection.'],
            'stale' => ['state' => 'warn', 'label' => 'No recent collection', 'detail' => 'The collector has not succeeded within the coverage limit.'],
            'paused' => ['state' => 'idle', 'label' => 'Paused by configuration', 'detail' => 'The scheduled collector is switched off on purpose. Nothing is being monitored until it is switched on again.'],
            'failing' => ['state' => 'bad', 'label' => 'Failing', 'detail' => 'Last error: ' . ($c['last_error_code'] ?? 'unknown') . '.'],
            'circuit_open' => ['state' => 'bad', 'label' => 'Paused after failures', 'detail' => 'One probe a minute until Quinos answers again.'],
            'never_run' => ['state' => 'idle', 'label' => 'Not yet run', 'detail' => 'The collector has never completed a cycle.'],
            default => ['state' => 'idle', 'label' => 'Not migrated', 'detail' => 'The kitchen tables are not in this database.'],
        };
    }

    private function coverage(Carbon $now, array $report): array
    {
        $max = (int) config('kitchen.collector.coverage_max_lag_seconds');
        $since = $now->copy()->subDay();
        $streams = [];
        foreach (KitchenCollector::COVERAGE_STREAMS as $stream) {
            $state = $report['streams'][$stream] ?? null;
            $active = $state !== null && $state['seconds_since_success'] !== null && $state['seconds_since_success'] <= $max;
            $covered = 0;
            $last = CollectorState::query()->find($stream)?->last_success_at;
            foreach (CoveragePeriod::query()->where('stream', $stream)->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>=', $since->format('Y-m-d H:i:s')))->get() as $p) {
                $from = $p->covered_from->max($since);
                $to = ($p->covered_to ?? $last ?? $p->covered_from)->min($now);
                $covered += max(0, $to->getTimestamp() - $from->getTimestamp());
            }
            $streams[$stream] = ['active' => $active, 'percent_24h' => (int) min(100, round($covered / 864)), 'covered_seconds_24h' => (int) min(86400, $covered),
                'catching_up' => (bool) ($state['catching_up'] ?? false)];
        }
        $allActive = $streams !== [] && collect($streams)->every(fn ($s) => $s['active']);

        return ['active' => $allActive, 'streams' => $streams, 'gaps_24h' => count($report['coverage_gaps_24h'] ?? [])];
    }
}
