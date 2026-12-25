<?php

namespace App\Console\Commands;

use App\Support\Http\ProxyConfigurationCheck;
use Illuminate\Console\Command;

/**
 * Phase 6E.3A (Part F): report overly broad or missing trusted-proxy settings. Read-only: it changes nothing and is
 * never run at start-up. Exit code 1 when a check fails, so a deployment script may stop on it if the owner wants.
 */
class ProxyCheck extends Command
{
    protected $signature = 'portal:proxy-check {--json : One JSON document instead of the table}';

    protected $description = 'Review the trusted proxy, shared source, cache and session settings (read-only)';

    public function handle(ProxyConfigurationCheck $check): int
    {
        $results = $check->run();
        $worst = ProxyConfigurationCheck::worst($results);

        if ($this->option('json')) {
            $this->line(json_encode(['result' => $worst, 'checks' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->table(['Check', 'Result', 'Finding', 'Advice'], array_map(
                fn ($r) => [$r['check'], strtoupper($r['level']), $r['finding'], $r['advice']], $results));
            $this->line('Overall: ' . strtoupper($worst) . '. Nothing was changed.');
        }

        return $worst === ProxyConfigurationCheck::FAIL ? self::FAILURE : self::SUCCESS;
    }
}
