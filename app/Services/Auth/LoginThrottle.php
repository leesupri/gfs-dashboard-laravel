<?php

namespace App\Services\Auth;

use App\Helpers\ClientIp;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Normalizer;

/**
 * Failed staff-login counters, in layers (config auth.login_throttle):
 *
 *   user        normalised account name, from anywhere          (distributed guessing on one account)
 *   user+ip     account + verified visitor address              (only when the address is verified)
 *   ip          verified visitor address, any account name      (one source trying many accounts)
 *   source      the shared connecting address, any account name (when no visitor address is verifiable,
 *               e.g. LAN through the Docker gateway: a broader limit instead of a per-IP one)
 *
 * The same counters apply whether or not the account exists, so the responses never reveal which
 * names are valid. A successful login clears only that account's counters; the address counters keep
 * running, so logging in to one's own account cannot reset an attack from the same address.
 * Keys are hashed: no account name or address is stored in the cache key.
 *
 * Shared by every staff login path (web form and the JSON API), so one path cannot be used to get
 * around the other's limits.
 */
final class LoginThrottle
{
    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public static function normalize(string $username): string
    {
        $u = trim($username);
        if (class_exists(Normalizer::class)) {
            $u = Normalizer::normalize($u, Normalizer::FORM_KC) ?: $u;
        }

        return mb_strtolower($u, 'UTF-8');
    }

    /** @return list<array{key: string, max: int, account: bool}> */
    public function buckets(Request $request, string $username): array
    {
        $cfg = (array) config('auth.login_throttle');
        $user = self::normalize($username);
        $ip = ClientIp::verified($request);

        $buckets = [['key' => 'login:user:' . sha1($user), 'max' => (int) $cfg['per_username'], 'account' => true]];
        if ($ip !== null) {
            $buckets[] = ['key' => 'login:user-ip:' . sha1($user . '|' . $ip), 'max' => (int) $cfg['per_username_ip'], 'account' => true];
            $buckets[] = ['key' => 'login:ip:' . sha1($ip), 'max' => (int) $cfg['per_ip'], 'account' => false];
        } else {
            $source = (string) $request->server->get('REMOTE_ADDR', 'unknown');
            $buckets[] = ['key' => 'login:source:' . sha1($source), 'max' => (int) $cfg['per_shared_source'], 'account' => false];
        }

        return $buckets;
    }

    /** Seconds until another attempt is allowed (0 = allowed now). */
    public function availableIn(Request $request, string $username): int
    {
        $wait = 0;
        foreach ($this->buckets($request, $username) as $b) {
            if ($this->limiter->tooManyAttempts($b['key'], max(1, $b['max']))) {
                $wait = max($wait, $this->limiter->availableIn($b['key']));
            }
        }

        return $wait;
    }

    /** Which layers are exhausted (for the log only). */
    public function exhausted(Request $request, string $username): array
    {
        return array_values(array_map(
            fn ($b) => explode(':', $b['key'])[1],
            array_filter($this->buckets($request, $username), fn ($b) => $this->limiter->tooManyAttempts($b['key'], max(1, $b['max']))),
        ));
    }

    public function hit(Request $request, string $username): void
    {
        $decay = max(1, (int) config('auth.login_throttle.decay_seconds', 60));
        foreach ($this->buckets($request, $username) as $b) {
            $this->limiter->hit($b['key'], $decay);
        }
    }

    /** Log a refused attempt: account name, entry point, verified address and layers, never the password. */
    public function logRefusal(Request $request, string $username, int $wait, string $path): void
    {
        Log::warning('Staff login throttled', [
            'path'     => $path,
            'username' => self::normalize($username),
            'entry'    => ClientIp::entry($request),
            'ip'       => ClientIp::verified($request) ?? 'shared source',
            'layers'   => $this->exhausted($request, $username),
            'retry_in' => $wait,
        ]);
    }

    /**
     * A hash of a random secret with the current cost, checked when the account does not exist, so
     * the response time does not reveal whether a name is valid.
     */
    public static function dummyHash(): string
    {
        return Cache::rememberForever('auth:login-dummy-hash:' . config('hashing.driver'), fn () => Hash::make(Str::random(40)));
    }

    /** After a successful login: clear this account's counters only. */
    public function clearAccount(Request $request, string $username): void
    {
        foreach ($this->buckets($request, $username) as $b) {
            if ($b['account']) {
                $this->limiter->clear($b['key']);
            }
        }
    }
}
