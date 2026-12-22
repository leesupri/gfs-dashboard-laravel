<?php

namespace App\Console\Commands;

use App\Services\Kitchen\Health\CollectorHealth;
use Illuminate\Console\Command;

class KitchenHealth extends Command
{
    protected $signature = 'kitchen:health
        {--probe : Also test the Quinos connection (same guards as the collector, then SELECT NOW())}
        {--json : Print the report as JSON}';

    protected $description = 'Kitchen collector health: flags, streams, failures, coverage gaps, recent runs';

    public function handle(CollectorHealth $health): int
    {
        $r = $health->report((bool) $this->option('probe'));
        if ($this->option('json')) {
            $this->line(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('Status: <info>' . $r['status'] . '</info>');
        $this->table(['Flag', 'Value'], collect($r['flags'])->map(fn ($v, $k) => [$k, is_bool($v) ? ($v ? 'yes' : 'no') : $v])->values()->all());
        if (isset($r['probe'])) {
            $p = $r['probe'];
            $this->line($p['ok'] ? "Probe: ok ({$p['ms']} ms, database clock offset {$p['db_clock_offset_seconds']} s)"
                : "Probe: failed ({$p['code']}) {$p['message']}");
        }
        if (! $r['tables_ready']) {
            $this->warn('The kitchen tables do not exist. Development: php artisan migrate --path=database/migrations/kitchen');

            return self::SUCCESS;
        }

        $this->table(['Collector', 'Value'], collect($r['collector'])->map(fn ($v, $k) => [$k, $v ?? '-'])->values()->all());
        $this->table(['Stream', 'Watermark', 'Last success', 'Seconds ago', 'Catching up'], collect($r['streams'])->map(fn ($s, $k) => [
            $k, $s['watermark'] ?? '-', $s['last_success_at'] ?? '-', $s['seconds_since_success'] ?? '-', $s['catching_up'] ? 'yes' : 'no',
        ])->values()->all());
        $this->line('Coverage gaps (24 h): ' . count($r['coverage_gaps_24h']));
        foreach ($r['coverage_gaps_24h'] as $g) {
            $this->line("  {$g['stream']}: {$g['from']} → {$g['to']} ({$g['reason']})");
        }
        $this->line('Kitchen lines (24 h): routing ' . json_encode($r['kitchen_lines_24h']['routing'])
            . ', matching ' . json_encode($r['kitchen_lines_24h']['matching']) . ', observed late ' . $r['kitchen_lines_24h']['observed_late']);
        if ($r['terminal_clocks_today'] !== []) {
            $this->table(['Terminal', 'Offset ≥ (s)', 'Offset ≤ (s, estimate)', 'Samples'], array_map(fn ($t) => [
                $t['terminal'], $t['offset_min'] ?? '-', $t['offset_max'] ?? '-', $t['samples']], $r['terminal_clocks_today']));
        }

        return self::SUCCESS;
    }
}
