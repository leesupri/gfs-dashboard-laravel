<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportCacheMonitor;
use Illuminate\Console\Command;

/**
 * Same data as Settings → Report Cache Management (ReportCacheMonitor). Calculates nothing.
 * --json prints flat counters as one generic JSON document, for a person or any script
 * (`docker compose exec -T gfs_app php artisan reports:cache-status --json`). No external
 * monitoring service is required.
 */
class ReportCacheStatus extends Command
{
    protected $signature = 'reports:cache-status {--json : Machine-readable counters for monitoring}';

    protected $description = 'Show report cache policies and the current state of today\'s entries';

    public function handle(ReportCacheMonitor $monitor): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($monitor->metrics(), JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }

        $o = $monitor->overview();

        $this->line(sprintf(
            'Cache: <info>%s</info> · scheduled warming: <info>%s</info>%s · store "%s": %s%s · now %s',
            $o['enabled'] ? 'on' : 'OFF',
            $o['warming'] ? 'on' : 'off',
            $o['paused'] ? ' (<comment>paused</comment>)' : '',
            $o['store'],
            $o['store_reachable'] ? '<info>reachable</info>' : '<error>UNREACHABLE</error>',
            $o['storage'] ? " ({$o['storage']['entries']} entries, " . round($o['storage']['bytes'] / 1024, 1) . ' KB)' : '',
            $o['now']->format('Y-m-d H:i T'),
        ));
        $this->line('Weights allowed to warm now: ' . (implode(', ', $o['allowed_weights']) ?: 'none'));

        $rows = [];
        foreach ($monitor->reports(1) as $r) {
            $p     = $r['policy'];
            $state = $r['entries']['today'];
            $s     = $r['today'];
            $last  = $r['last_run'];

            $rows[] = [
                $p->name . "\n" . $p->key,
                $p->strategy . ($p->enabled ? '' : ' (off)') . "\n" . $p->weight,
                ($p->warm['enabled'] ? 'every ' . round($p->warm['interval'] / 60) . ' min' : 'off') . "\n" . implode('+', $p->warm['targets']),
                round($p->current['fresh'] / 60) . ' / ' . round($p->current['max_stale'] / 60) . " min\n"
                    . round($p->history['fresh'] / 3600, 1) . ' / ' . round($p->history['max_stale'] / 3600, 1) . ' h',
                $state['state'] . ($state['age'] !== null ? ' (' . round($state['age'] / 60) . ' min)' : '')
                    . ($state['failure'] ? "\nlast refresh FAILED" : ''),
                $state['bytes'] !== null ? round($state['bytes'] / 1024, 1) . ' KB' : '—',
                $state['duration_ms'] !== null ? round($state['duration_ms'] / 1000, 2) . ' s' : '—',
                $s['total'] === null ? 'unavailable'
                    : "{$s['hit']}/{$s['stale']}/{$s['miss']}" . ($s['ratio'] !== null ? "\n" . round($s['ratio'] * 100) . '% from cache' : ''),
                $last ? "{$last->status} {$last->trigger}\n" . $last->finished_at?->format('m-d H:i') : '—',
            ];
        }

        $this->table(
            ['Report', 'Strategy', 'Warming', "Fresh/stale\ntoday | history", "Today's entry", 'Size', 'Calc time', "Today hit/stale/miss", 'Last run'],
            $rows,
        );

        return self::SUCCESS;
    }
}
