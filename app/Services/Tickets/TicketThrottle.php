<?php

namespace App\Services\Tickets;

use App\Helpers\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits on the public ticket form and status lookup (Phase 6E.1, RM-03; config/tickets.php).
 *
 * Every key is an HMAC of the address, email or ticket number: no raw email or address is written to the
 * cache. The client address is the one TrustTunnelProxies accepted (ClientIp::verified); forwarded
 * headers are never read here. A request is counted with RateLimiter::hit (an atomic cache increment)
 * and refused when the count passes the limit, so two simultaneous requests cannot both take the last
 * place. Refused requests are counted too: a refusal does not reopen the window.
 */
final class TicketThrottle
{
    private const TEN_MINUTES = 600;

    private const HOUR = 3600;

    /** Same text whichever limit was reached: it never says whether an address or an email is known. */
    public static function message(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return 'Too many requests in a short time. Please wait about ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . ' and try again.';
    }

    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** Seconds to wait when the source has already used its submissions, before the form is validated; else null. */
    public function submissionBlocked(Request $request): ?int
    {
        return $this->blocked($this->submissionSource($request));
    }

    /** Count one valid submission (source and email); seconds to wait if any limit is passed, else null. */
    public function attemptSubmission(Request $request, string $email): ?int
    {
        $limits = $this->submissionSource($request);
        $limits[] = ['tickets:submit:email:' . $this->digest(self::normaliseEmail($email)), $this->cfg('per_email_10min'), self::TEN_MINUTES];

        return $this->hit($limits);
    }

    /** Count a refused submission (honeypot) against its source only. */
    public function countRejectedSubmission(Request $request): void
    {
        $this->hit($this->submissionSource($request));
    }

    public function lookupBlocked(Request $request): ?int
    {
        return $this->blocked($this->lookupSource($request));
    }

    /** Count one lookup (source and ticket number); seconds to wait if any limit is passed, else null. */
    public function attemptLookup(Request $request, string $number): ?int
    {
        $limits = $this->lookupSource($request);
        $limits[] = ['tickets:lookup:ticket:' . $this->digest(strtoupper(trim($number))), $this->cfg('lookups_per_ticket_10min'), self::TEN_MINUTES];

        return $this->hit($limits);
    }

    public function countRejectedLookup(Request $request): void
    {
        $this->hit($this->lookupSource($request));
    }

    /** @return list<array{0: string, 1: int, 2: int}> [key, max, decay seconds] */
    private function submissionSource(Request $request): array
    {
        [$id, $shared] = $this->source($request);

        return $shared
            ? [['tickets:submit:src10:' . $id, $this->cfg('per_shared_source_10min'), self::TEN_MINUTES], ['tickets:submit:src60:' . $id, $this->cfg('per_shared_source_hour'), self::HOUR]]
            : [['tickets:submit:ip10:' . $id, $this->cfg('per_ip_10min'), self::TEN_MINUTES], ['tickets:submit:ip60:' . $id, $this->cfg('per_ip_hour'), self::HOUR]];
    }

    /** @return list<array{0: string, 1: int, 2: int}> */
    private function lookupSource(Request $request): array
    {
        [$id, $shared] = $this->source($request);

        return $shared
            ? [['tickets:lookup:src10:' . $id, $this->cfg('lookups_per_shared_source_10min'), self::TEN_MINUTES]]
            : [['tickets:lookup:ip10:' . $id, $this->cfg('lookups_per_ip_10min'), self::TEN_MINUTES]];
    }

    /** @return array{0: string, 1: bool} [digest of the address, shared source] */
    private function source(Request $request): array
    {
        $ip = ClientIp::verified($request);

        return $ip !== null ? [$this->digest($ip), false] : [$this->digest((string) $request->server('REMOTE_ADDR')), true];
    }

    /** @param list<array{0: string, 1: int, 2: int}> $limits */
    private function blocked(array $limits): ?int
    {
        $wait = null;
        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait ?? 0, RateLimiter::availableIn($key));
            }
        }

        return $wait === null ? null : max(1, $wait);
    }

    /** @param list<array{0: string, 1: int, 2: int}> $limits */
    private function hit(array $limits): ?int
    {
        $wait = null;
        foreach ($limits as [$key, $max, $decay]) {
            if (RateLimiter::hit($key, $decay) > $max) {
                $wait = max($wait ?? 0, RateLimiter::availableIn($key));
            }
        }

        return $wait === null ? null : max(1, $wait);
    }

    private function cfg(string $name): int
    {
        return max(1, (int) config('tickets.throttle.' . $name));
    }

    private function digest(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
