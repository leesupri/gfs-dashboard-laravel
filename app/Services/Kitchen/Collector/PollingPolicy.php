<?php

namespace App\Services\Kitchen\Collector;

use Illuminate\Support\Carbon;

/**
 * Adaptive polling (docs/kitchen-operations/performance-and-safety.md, 2.3): a short interval
 * while orders are flowing, a longer one when idle, the longest outside trading hours, and
 * no wait at all while a stream is catching up on a backlog.
 */
final class PollingPolicy
{
    public function __construct(private readonly array $cfg)
    {
    }

    public function interval(Carbon $now, ?Carbon $lastActivity, bool $backlog): int
    {
        if ($backlog) {
            return 1;
        }
        if (! $this->tradingHours($now)) {
            return (int) $this->cfg['intervals']['off_hours'];
        }
        if ($lastActivity !== null && $now->diffInSeconds($lastActivity, true) <= (int) $this->cfg['idle_after_seconds']) {
            return (int) $this->cfg['intervals']['active'];
        }

        return (int) $this->cfg['intervals']['idle'];
    }

    public function tradingHours(Carbon $now): bool
    {
        $t = $now->format('H:i');
        $start = (string) $this->cfg['trading_hours']['start'];
        $end = (string) $this->cfg['trading_hours']['end'];

        return $start <= $end ? ($t >= $start && $t < $end) : ($t >= $start || $t < $end);
    }

    /** Exponential backoff after consecutive failures; with the circuit open, one probe per probe_seconds. */
    public function backoff(int $failures): array
    {
        $b = $this->cfg['backoff'];
        $open = $failures >= (int) $b['circuit_after_failures'];
        $delay = $open ? (int) $b['probe_seconds']
            : (int) min((int) $b['max_seconds'], (int) $b['initial_seconds'] * 2 ** max(0, $failures - 1));

        return ['seconds' => $delay, 'circuit_open' => $open];
    }
}
