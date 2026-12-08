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
 *    entry after a response, manual refresh) needs TWO slots: one of the global background
 *    slots (background_global_slots, default 1: one background calculation at a time in the
 *    whole installation) and one slot of its weight (heavy: 1, light: background_light_slots).
 *    No free slot → the work is skipped, never queued, so it cannot pile up on Quinos.
 *
 * 2. In-flight markers. Every calculation records "{key}:running" with the Quinos connection
 *    id it uses and the Quinos server's start time. A lock lease can expire while a long query
 *    is still running, so a lock alone is never taken as proof that the previous query stopped.
 *
 * Liveness of a marker or slot holder (state()):
 *   running   – Quinos lists the connection (a reused id also looks like this: fail closed);
 *   ended     – Quinos answered and the connection is gone, or the server restarted since,
 *               or the record never got a connection id and is older than max_query_seconds;
 *   uncertain – Quinos could not be asked, or the id is unknown.
 * Background work treats "uncertain" as running (fails closed). Page requests treat it as running
 * for max_query_seconds.
 *
 * 3. Background admission (Phase 2.2, backgroundAdmission()). Records are kept for a day, but an
 *    expired or missing record is never taken as proof that a query stopped: before any
 *    background calculation starts, Quinos must answer SHOW PROCESSLIST, and no query of this
 *    account may have been running for busy_query_seconds or more. If Quinos or its process list
 *    cannot be reached, background work stays paused and resumes by itself once it can be.
 *
 * 4. Foreground heavy slots (Phase 2.2, acquireForeground()): cold page calculations of
 *    heavy/critical reports take one of foreground_heavy_slots, so a burst of visitors opening
 *    different uncached ranges cannot start an unlimited number of heavy queries at once.
 *
 * Reconnects: if this process's Quinos connection is re-established while it owns a marker or
 * slot (Laravel retries a query after a lost connection), the records are updated to the new
 * connection id (onReconnect(), wired in AppServiceProvider), so the retried query is not
 * mistaken for a finished one.
 *
 * Slot reclaim is atomic: a dead holder's lock row is deleted only if it still belongs to that
 * holder (owner token), so two processes can never both take over the same slot.
 */
class ReportCacheGate
{
    public const RUNNING   = 'running';
    public const ENDED     = 'ended';
    public const UNCERTAIN = 'uncertain';

    /** A server start time that moved by more than this means Quinos restarted. */
    private const RESTART_TOLERANCE = 120;

    /** Holder records and running markers are kept at least this long (seconds). */
    public const RECORD_TTL = 86400;

    /** Records written by this process: store key => true (updated on reconnect). */
    private array $owned = [];

    private ?string $refusal = null;

    public function __construct(
        private Repository $store,
        private ReportCacheKey $keys,
        private array $limits,
        private ReportQueryProbe $probe,
        private Closure $now,
        private ?ReportCacheTable $table = null,
    ) {
    }

    /**
     * Take a global background slot and a slot of the given weight ("light" or "heavy").
     * Returns a release callback, or null when no slot is free (see refusal()).
     */
    public function acquireSlot(string $weight, array $about): ?Closure
    {
        $this->refusal = null;

        $global = $this->firstFree('global', $this->limits['background_global_slots'], $about);
        if (!$global) {
            $this->refusal = 'Global background limit reached';
            return null;
        }

        $count = $weight === 'heavy' ? 1 : $this->limits['background_light_slots'];
        $own   = $this->firstFree($weight, $count, $about);
        if (!$own) {
            $global();
            $this->refusal = $weight === 'heavy' ? 'Another heavy report is being calculated' : 'All light background slots are busy';
            return null;
        }

        return function () use ($own, $global) {
            $own();
            $global();
        };
    }

    /**
     * Reason to hold back ALL background work right now, or null when Quinos can be verified and
     * is not busy with a long query of this account. Fails closed when it cannot be checked.
     */
    public function backgroundAdmission(): ?string
    {
        $min  = $this->limits['busy_query_seconds'];
        $busy = $this->probe->busyQueries($min);
        if ($busy === null) {
            return 'Quinos status cannot be verified (database or process list unavailable): background work paused';
        }
        if ($busy > 0) {
            return "Quinos is still running {$busy} earlier report quer" . ($busy === 1 ? 'y' : 'ies') . " (≥ {$min} s): background work paused";
        }

        return null;
    }

    /**
     * Take a foreground heavy slot for a cold page calculation. Returns a release callback, or
     * null when all foreground_heavy_slots are busy. Visitors of light reports never need one.
     */
    public function acquireForeground(array $about): ?Closure
    {
        return $this->firstFree('fg', $this->limits['foreground_heavy_slots'], $about);
    }

    /** Foreground heavy slots in use right now. */
    public function foregroundUsage(): array
    {
        return $this->usage('fg', $this->limits['foreground_heavy_slots']);
    }

    /** Why the last acquireSlot() returned null. */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /**
     * The in-flight marker of an entry with its liveness ("state"), or null when there is none
     * or it has verifiably ended (an ended marker is removed).
     */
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
        $state = $this->state($marker);
        if ($state === self::ENDED) {
            $this->forget($key . ':running');
            return null;
        }

        return $marker + ['state' => $state, 'age' => ($this->now)()->getTimestamp() - (int) ($marker['started'] ?? 0)];
    }

    public function markRunning(string $key, array $about): array
    {
        $marker = $this->marker($about);
        try {
            $this->store->put($key . ':running', $marker, $this->recordTtl());
            $this->owned[$key . ':running'] = true;
        } catch (Throwable) {
            // Best effort: the per-key lock still protects the normal case.
        }

        return $marker;
    }

    public function clearRunning(string $key): void
    {
        unset($this->owned[$key . ':running']);
        $this->forget($key . ':running');
    }

    /**
     * Liveness of a marker or slot holder record. Never treats "could not check" or a
     * possibly reused connection id as finished.
     */
    public function state(array $record): string
    {
        $srv = $record['srv'] ?? null;
        if ($srv) {
            $now = $this->probe->serverStartedAt();
            if ($now !== null && abs($now - (int) $srv) > self::RESTART_TOLERANCE) {
                return self::ENDED; // Quinos restarted: every query of that time has ended
            }
        }
        if (empty($record['conn'])) {
            // No connection id was ever recorded: the connect hook (onReconnect) records it as soon
            // as this process connects, so after max_query_seconds no query of it can be running.
            $age = ($this->now)()->getTimestamp() - (int) ($record['started'] ?? 0);

            return $age > $this->limits['max_query_seconds'] ? self::ENDED : self::UNCERTAIN;
        }
        $alive = $this->probe->isAlive((int) $record['conn']);

        return $alive === null ? self::UNCERTAIN : ($alive ? self::RUNNING : self::ENDED);
    }

    /** True while the record's calculation may still be running (running or uncertain). */
    public function alive(array $record): bool
    {
        return $this->state($record) !== self::ENDED;
    }

    /**
     * This process's Quinos connection was (re-)established. If it owns markers or slots,
     * point them at the new connection id so a retried query is still recognised as running.
     */
    public function onReconnect(): void
    {
        if (!$this->owned) {
            return;
        }
        $this->probe->forgetProcessList();
        $conn = $this->probe->connectionId();
        foreach (array_keys($this->owned) as $recordKey) {
            try {
                $record = $this->store->get($recordKey);
                if (is_array($record)) {
                    $record['conn']        = $conn;
                    $record['reconnected'] = (int) ($record['reconnected'] ?? 0) + 1;
                    $this->store->put($recordKey, $record, $this->recordTtl());
                }
            } catch (Throwable) {
            }
        }
    }

    /**
     * Calculations currently in progress anywhere (for the health page), newest first.
     *
     * @return list<array{report: ?string, trigger: ?string, weight: ?string, started: int, host: ?string, alive: bool, state: string}>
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
            $state = $this->state($m);
            $out[] = [
                'report'  => $m['report'] ?? null,
                'trigger' => $m['trigger'] ?? null,
                'weight'  => $m['weight'] ?? null,
                'started' => (int) ($m['started'] ?? 0),
                'host'    => $m['host'] ?? null,
                'alive'   => $state !== self::ENDED,
                'state'   => $state,
            ];
        }
        usort($out, fn ($a, $b) => $b['started'] <=> $a['started']);

        return $out;
    }

    /** Global background slots in use right now (holders that are not verifiably ended). */
    public function globalUsage(): array
    {
        return $this->usage('global', $this->limits['background_global_slots']);
    }

    private function usage(string $kind, int $limit): array
    {
        $used = 0;
        for ($n = 1; $n <= $limit; $n++) {
            try {
                $holder = $this->store->get($this->keys->slot($kind, $n) . ':holder');
            } catch (Throwable) {
                $holder = null;
            }
            if (is_array($holder) && $this->state($holder) !== self::ENDED) {
                $used++;
            }
        }

        return ['used' => $used, 'limit' => $limit];
    }

    /**
     * Delete a slot's lock row only if it still belongs to $owner (atomic: a conditional
     * DELETE). Returns true when this call removed it.
     */
    public function reclaimIfOwner(string $name, string $owner): bool
    {
        if (!$this->table?->available() || $owner === '') {
            return false; // other drivers: wait for the lease instead
        }
        try {
            return $this->table->db()->table($this->table->lockTable())
                ->where('key', $this->table->raw($name))
                ->where('owner', $owner)
                ->delete() === 1;
        } catch (Throwable) {
            return false;
        }
    }

    private function firstFree(string $weight, int $count, array $about): ?Closure
    {
        for ($n = 1; $n <= $count; $n++) {
            if ($release = $this->tryLock($this->keys->slot($weight, $n), $about)) {
                return $release;
            }
        }

        return null;
    }

    private function tryLock(string $name, array $about): ?Closure
    {
        $lease = $this->limits['max_query_seconds'];

        try {
            $lock   = $this->store->lock($name, $lease);
            $holder = $this->store->get($name . ':holder');
            if (!$lock->get()) {
                // Held. Reclaim it only when its holder has verifiably ended, and only if the
                // lock still belongs to that holder.
                if (!is_array($holder) || $this->state($holder) !== self::ENDED
                    || !$this->reclaimIfOwner($name, (string) ($holder['owner'] ?? ''))
                    || !$lock->get()) {
                    return null;
                }
            } elseif (is_array($holder) && $this->state($holder) !== self::ENDED) {
                // The lease expired, but the previous holder may still be running on Quinos
                // (or that cannot be checked): an expired lock is not proof the work stopped.
                $lock->release();
                return null;
            }
            $this->store->put($name . ':holder', $this->marker($about) + ['owner' => $lock->owner()], $this->recordTtl());
            $this->owned[$name . ':holder'] = true;
        } catch (Throwable) {
            return null; // store unavailable: no background work
        }

        return function () use ($lock, $name) {
            unset($this->owned[$name . ':holder']);
            try {
                $this->store->forget($name . ':holder');
                $lock->release();
            } catch (Throwable) {
            }
        };
    }

    private function recordTtl(): int
    {
        return max(self::RECORD_TTL, $this->limits['max_query_seconds'] * 4);
    }

    private function marker(array $about): array
    {
        return $about + [
            'conn'    => $this->probe->connectionId(),
            'srv'     => $this->probe->serverStartedAt(),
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
