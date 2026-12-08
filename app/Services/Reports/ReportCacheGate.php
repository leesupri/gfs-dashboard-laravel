<?php

namespace App\Services\Reports;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Throwable;

/**
 * Concurrency guard for report calculations, shared by every container through the report
 * store (database locks on the app DB).
 *
 * 1. Background slots. Background work (scheduled/console warming, the refresh of a stale
 *    entry after a response, manual refresh) needs a slot: one for heavy reports, a small
 *    configurable number for light ones. No free slot → the work is skipped, never queued,
 *    so it cannot pile up on Quinos.
 *
 * 2. In-flight markers. Every calculation records "{key}:running" with the MySQL connection id
 *    it uses. A lock lease can expire while a long Quinos query is still running (MySQL 5.0
 *    cannot cancel it), so a lock alone is not proof that the previous query stopped. Before
 *    starting, a process checks the marker and asks Quinos whether that connection still exists.
 *    If that cannot be checked, the marker is trusted until max_query_seconds have passed.
 *
 * Slot leases are max_query_seconds long. A slot whose holder's connection is gone (crashed
 * process) is reclaimed at once; one whose holder may still be running is never taken over.
 * Holder records and markers are kept RECORD_FACTOR times longer than the lease, so when a
 * lease runs out while Quinos still shows the holder's connection, the slot stays busy.
 * Only when the connection cannot be checked does the lease (max_query_seconds) decide.
 */
class ReportCacheGate
{
    public function __construct(
        private Repository $store,
        private ReportCacheKey $keys,
        private array $limits,
        private ReportQueryProbe $probe,
        private Closure $now,
        private ?ReportCacheTable $table = null,
    ) {
    }

    /** Holder records and running markers outlive the lease by this factor (see above). */
    public const RECORD_FACTOR = 4;

    /**
     * Take a background slot for a report weight. Returns a release callback, or null when
     * every slot of that weight is busy.
     */
    public function acquireSlot(string $weight, array $about): ?Closure
    {
        $count = $weight === 'heavy' ? 1 : $this->limits['background_light_slots'];

        for ($n = 1; $n <= $count; $n++) {
            $name = $this->keys->slot($weight, $n);
            if ($release = $this->tryLock($name, $about)) {
                return $release;
            }
        }

        return null;
    }

    /** The live in-flight marker of an entry, or null. A dead marker is removed. */
    public function running(string $key): ?array
    {
        try {
            $marker = $this->store->get($key . ':running');
        } catch (Throwable) {
            return null;
        }
        if (!is_array($marker)) {
            return null;
        }
        if ($this->alive($marker)) {
            return $marker;
        }
        $this->forget($key . ':running');

        return null;
    }

    public function markRunning(string $key, array $about): array
    {
        $marker = $this->marker($about);
        try {
            $this->store->put($key . ':running', $marker, $this->recordTtl());
        } catch (Throwable) {
            // Best effort: the per-key lock still protects the normal case.
        }

        return $marker;
    }

    public function clearRunning(string $key): void
    {
        $this->forget($key . ':running');
    }

    /**
     * Calculations currently in progress anywhere (for the health page), newest first.
     *
     * @return list<array{report: ?string, trigger: ?string, weight: ?string, started: int, host: ?string, alive: bool}>
     */
    public function active(): array
    {
        if (!$this->table?->available()) {
            return [];
        }
        try {
            $rows = $this->table->liveRows(':running', ($this->now)()->getTimestamp(), $this->table->prefix());
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $m) {
            $out[] = [
                'report'  => $m['report'] ?? null,
                'trigger' => $m['trigger'] ?? null,
                'weight'  => $m['weight'] ?? null,
                'started' => (int) ($m['started'] ?? 0),
                'host'    => $m['host'] ?? null,
                'alive'   => $this->alive($m),
            ];
        }
        usort($out, fn ($a, $b) => $b['started'] <=> $a['started']);

        return $out;
    }

    /** True while the marker's calculation may still be running. */
    public function alive(array $marker): bool
    {
        if (!empty($marker['conn'])) {
            $alive = $this->probe->isAlive((int) $marker['conn']);
            if ($alive !== null) {
                return $alive;
            }
        }
        // Not verifiable: assume it is still running until max_query_seconds have passed.
        return ($this->now)()->getTimestamp() - (int) ($marker['started'] ?? 0) < $this->limits['max_query_seconds'];
    }

    private function tryLock(string $name, array $about): ?Closure
    {
        $lease = $this->limits['max_query_seconds'];

        try {
            $lock = $this->store->lock($name, $lease);
            $holder = $this->store->get($name . ':holder');
            if (!$lock->get()) {
                // Held. Reclaim it only when its holder's Quinos connection is verifiably gone.
                if (!is_array($holder) || empty($holder['conn']) || $this->probe->isAlive((int) $holder['conn']) !== false) {
                    return null;
                }
                $lock->forceRelease();
                if (!$lock->get()) {
                    return null;
                }
            } elseif (is_array($holder) && !empty($holder['conn']) && $this->probe->isAlive((int) $holder['conn']) === true) {
                // The lease expired, but the previous holder's query is still running on Quinos:
                // an expired lock is not proof that the work stopped. Keep the slot busy.
                $lock->release();
                return null;
            }
            $this->store->put($name . ':holder', $this->marker($about), $this->recordTtl());
        } catch (Throwable) {
            return null; // store unavailable: no background work
        }

        return function () use ($lock, $name) {
            try {
                $this->store->forget($name . ':holder');
                $lock->release();
            } catch (Throwable) {
            }
        };
    }

    private function recordTtl(): int
    {
        return $this->limits['max_query_seconds'] * self::RECORD_FACTOR;
    }

    private function marker(array $about): array
    {
        return $about + [
            'conn'    => $this->probe->connectionId(),
            'host'    => gethostname() ?: null,
            'pid'     => getmypid() ?: null,
            'started' => ($this->now)()->getTimestamp(),
        ];
    }

    private function forget(string $key): void
    {
        try {
            $this->store->forget($key);
        } catch (Throwable) {
        }
    }
}
