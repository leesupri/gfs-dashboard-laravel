<?php

namespace App\Console\Commands;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Phase 6E.3C Part B: remove expired rate-limit counters from the rate limiter's database store.
 *
 * Laravel's database store deletes an expired row only when that key is read again, and most limiter keys (an address
 * that came once, a form email, a staff member on leave) are never read again, so their rows would stay for good.
 * Only rows under the limiter store's own prefix and already expired are removed; nothing else in the cache table is
 * touched. Does nothing unless the limiter uses a database store (cache.limiter). Scheduled hourly in that case.
 */
class LimiterPrune extends Command
{
    protected $signature = 'portal:limiter-prune {--dry-run : count only}';

    protected $description = 'Remove expired rate-limit counters from the rate limiter\'s database store';

    public function handle(): int
    {
        $name = config('cache.limiter') ?: config('cache.default');
        $store = app('cache')->store($name)->getStore();
        if (! $store instanceof DatabaseStore) {
            $this->line("The rate limiter uses \"{$name}\", not a database store: nothing to prune.");

            return self::SUCCESS;
        }
        $prefix = $store->getPrefix();
        if ($prefix === '') {
            $this->error('Refused: the limiter store has no prefix of its own, so its rows cannot be told apart from other cache rows.');

            return self::FAILURE;
        }
        $query = $store->getConnection()->table((string) config("cache.stores.{$name}.table", 'cache'))
            ->where('key', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $prefix) . '%')
            ->where('expiration', '<=', Carbon::now()->getTimestamp());
        $count = $this->option('dry-run') ? $query->count() : $query->delete();
        $this->line(($this->option('dry-run') ? 'Would remove ' : 'Removed ') . $count . ' expired counter(s) from "' . $name . '".');

        return self::SUCCESS;
    }
}
