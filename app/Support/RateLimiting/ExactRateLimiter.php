<?php

namespace App\Support\RateLimiting;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RateLimiter;

/**
 * Laravel's rate limiter with an exact counter on the database cache store (Phase 6E.3C, MariaDB acceptance).
 *
 * RateLimiter::increment() creates the counter with add($key, 0), increments it, and then, when its own add() did not
 * create the row but the increment returned 1, overwrites the counter with put($key, 1). That last step is meant for
 * a key that expired between the two calls. On the database store it misfires under concurrency: process A's add()
 * creates the row, process B's add() finds it (so B did not add), B increments first and sees 1, A increments to 2,
 * and B's put() sets the counter back to 1. A's request is no longer counted, and the next requests are let through
 * again. Measured on MariaDB 10.5 (InnoDB): 793 of 800 hits counted, 65 requests passed a limit of 50, and 17 per
 * account passed a limit of 10. SQLite serialises every write, so the self-test never showed it.
 *
 * On the database store the overwrite is never needed: an expired row is removed by add()'s own get(), so add() then
 * creates it again and reports that it did, and increment() on a missing row returns false instead of 1. So here the
 * counter is only ever incremented (in one transaction with SELECT ... FOR UPDATE), and a row that disappeared between
 * add() and increment() is created and counted again. Other stores keep Laravel's behaviour unchanged.
 */
class ExactRateLimiter extends RateLimiter
{
    /** A new limiter on the same store, with the named limits the given one already holds. */
    public static function from(RateLimiter $base): self
    {
        if ($base instanceof self) {
            return $base;
        }
        $exact = new self($base->cache);
        $exact->limiters = $base->limiters;

        return $exact;
    }

    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        if (! $this->cache->getStore() instanceof DatabaseStore) {
            return parent::increment($key, $decaySeconds, $amount);
        }

        $key = $this->cleanRateLimiterKey($key);
        $this->cache->add($key . ':timer', $this->availableAt($decaySeconds), $decaySeconds);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->withoutSerializationOrCompression(fn () => $this->cache->add($key, 0, $decaySeconds));
            $hits = $this->cache->increment($key, $amount);
            if ($hits !== false) {
                return (int) $hits;
            }
        }

        // The row kept disappearing (expired and removed three times in a row): count the request as over any limit
        // rather than as a first attempt, so the request is refused instead of allowed.
        return PHP_INT_MAX;
    }
}
