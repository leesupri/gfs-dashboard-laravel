<?php

namespace App\Services\Tickets;

use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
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
 *
 * Phase 6E.3C Part C (doc 34): the claim alone was not enough. A request that died after committing its ticket but
 * before recording the key left only the 120 s claim, so a resend after that saved a second ticket; and a lost cache
 * forgot every key. Now, once the tickets table has the submission_key column (migration 2026_12_25_000001), the
 * key's HMAC is stored on the ticket in the same transaction, under a unique index: a saved form is found again at
 * any time, and a second insert with the same key cannot commit. The "ticket created" mails are claimed once with a
 * conditional update of notified_at, so a resend sends them only if they were never sent, and never twice. The cache
 * claim stays for what it does well: making simultaneous sends wait for the first. Until the migration is applied,
 * everything works as before (cache only).
 */
final class SubmissionGuard
{
    public const FIELD = 'submission_key';

    /** How long a used key keeps answering with its ticket. */
    private const TTL_SECONDS = 7200;

    /** A claim older than this is treated as abandoned (the first request died before finishing). */
    private const PENDING_SECONDS = 120;

    /** Is the durable record available (migration applied)? Read once per process. */
    private static ?bool $durable = null;

    public function durable(): bool
    {
        return self::$durable ??= Schema::hasColumn((new Ticket())->getTable(), 'submission_key')
            && Schema::hasColumn((new Ticket())->getTable(), 'notified_at');
    }

    /** For tests and after a migration in the same process. */
    public static function forgetSchema(): void
    {
        self::$durable = null;
    }

    /** What is stored on the ticket for this key (never the key itself). */
    public function fingerprint(string $key): string
    {
        return $this->digest($key);
    }

    /** The saved ticket for this key, if the form was already saved; null when not, or before the migration. */
    public function saved(string $key): ?Ticket
    {
        return $this->durable() ? Ticket::query()->where('submission_key', $this->digest($key))->first() : null;
    }

    /**
     * Claim the "ticket created" mails for this ticket. True for exactly one caller. Before the migration there is
     * nothing to claim, and the caller (the request that saved the ticket) sends them, as before.
     */
    public function claimNotification(Ticket $ticket): bool
    {
        if (! $this->durable()) {
            return true;
        }

        return Ticket::query()->whereKey($ticket->getKey())->whereNull('notified_at')->update(['notified_at' => now()]) === 1;
    }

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
