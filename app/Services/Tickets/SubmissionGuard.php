<?php

namespace App\Services\Tickets;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Phase 6E.3 K-1: one ticket per submitted form, however many times the form is sent.
 *
 * The form carries a random key (a UUID written into the page, field submission_key). The first request with a key
 * claims it with Cache::add, which only one request can win on an atomic cache store (database, redis, memcached,
 * array). A double click, a browser retry or a resent request with the same key finds the claim: it waits briefly
 * for the first request to finish, then answers with that ticket. It never creates a second ticket and never sends
 * a second mail. A failed first request releases the key, so the visitor can try again with the same form.
 *
 * The cache holds an HMAC of the key, the ticket number and an HMAC of the session id: no name, email or text.
 * A request without a valid key (an old cached form, a script) is handled as before: it always creates a ticket.
 */
final class SubmissionGuard
{
    public const FIELD = 'submission_key';

    /** How long a used key keeps answering with its ticket. */
    private const TTL_SECONDS = 7200;

    /** A claim older than this is treated as abandoned (the first request died before finishing). */
    private const PENDING_SECONDS = 120;

    public function key(Request $request): ?string
    {
        $key = $request->input(self::FIELD);

        return is_string($key) && Str::isUuid($key) ? strtolower($key) : null;
    }

    /** True when this request owns the key and should create the ticket. */
    public function claim(string $key): bool
    {
        return Cache::add($this->slot($key), ['state' => 'pending', 'at' => now()->getTimestamp()], self::PENDING_SECONDS);
    }

    /** The finished submission for this key, or null while it is pending or unknown. */
    public function completed(string $key): ?array
    {
        $entry = Cache::get($this->slot($key));

        return is_array($entry) && ($entry['state'] ?? null) === 'done' && is_string($entry['number'] ?? null) ? $entry : null;
    }

    public function known(string $key): bool
    {
        return Cache::has($this->slot($key));
    }

    /** Wait for a pending submission with this key to finish; the finished entry, or null on timeout or release. */
    public function wait(string $key): ?array
    {
        $deadline = microtime(true) + max(0, (int) config('tickets.duplicate_wait_ms', 5000)) / 1000;
        do {
            if (($done = $this->completed($key)) !== null) {
                return $done;
            }
            if (! $this->known($key)) {
                return null;   // released: the first request failed
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        return $this->completed($key);
    }

    public function complete(string $key, string $number, string $sessionId): void
    {
        Cache::put($this->slot($key), ['state' => 'done', 'number' => $number, 'owner' => $this->digest($sessionId)], self::TTL_SECONDS);
    }

    public function release(string $key): void
    {
        Cache::forget($this->slot($key));
    }

    /** True when the finished entry was created by this browser session. */
    public function ownedBy(array $entry, string $sessionId): bool
    {
        return is_string($entry['owner'] ?? null) && hash_equals($entry['owner'], $this->digest($sessionId));
    }

    private function slot(string $key): string
    {
        return 'tickets:submission:' . $this->digest($key);
    }

    private function digest(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
