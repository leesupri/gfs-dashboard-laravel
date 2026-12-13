<?php

namespace App\Mail\Graph;

use App\Services\Reports\SecretRedactor;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Microsoft Entra ID access tokens for Microsoft Graph (OAuth 2.0 client credentials, scope
 * https://graph.microsoft.com/.default), for the app registration that holds the Mail.Send application
 * permission. No other permission is requested: the scope is the permissions already granted.
 *
 *  - Cached in the application cache, ENCRYPTED with APP_KEY, until 5 minutes before it expires
 *    (tokens last about an hour), so the token endpoint is called about once an hour.
 *  - One refresh at a time: a process that finds no valid token takes a short lock, checks the cache
 *    again, and only then asks Entra ID; others wait for its result instead of refreshing too.
 *  - The cache key carries a hash of tenant, client and secret: a rotated secret starts a new token.
 *  - Tokens and the secret are never logged, returned in messages or written unencrypted.
 */
class GraphTokenProvider
{
    public const AUTHORITY = 'https://login.microsoftonline.com';
    public const SCOPE = 'https://graph.microsoft.com/.default';

    /** Renew this many seconds before expiry. */
    public const EARLY_RENEWAL = 300;

    private ?array $memo = null;

    public function __construct(private array $config, private Cache $cache, private Http $http)
    {
    }

    /** A valid access token (cached or new). @throws GraphMailException when none can be obtained */
    public function token(): string
    {
        $this->assertConfigured();
        if ($this->memo && $this->memo['expires_at'] - self::EARLY_RENEWAL > now()->getTimestamp()) {
            return $this->memo['token'];
        }
        if ($cached = $this->cached()) {
            return $cached;
        }

        $store = $this->cache->getStore();
        if (!$store instanceof LockProvider) {
            return $this->fetch();
        }
        $lock = $store->lock($this->key() . ':refresh', 30);
        try {
            // Waits up to 15 s for another process's refresh; then uses its token.
            $lock->block(15);
        } catch (Throwable) {
            return $this->cached() ?? $this->fetch();
        }
        try {
            return $this->cached() ?? $this->fetch();
        } finally {
            $lock->release();
        }
    }

    /** Drop the cached token (after Graph rejected it with 401). */
    public function forget(): void
    {
        $this->memo = null;
        $this->cache->forget($this->key());
    }

    /** Seconds until the current token expires (for the test command), or null. */
    public function expiresIn(): ?int
    {
        return $this->memo ? max(0, $this->memo['expires_at'] - now()->getTimestamp()) : null;
    }

    private function cached(): ?string
    {
        $raw = $this->cache->get($this->key());
        if (!is_string($raw)) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($raw), true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->cache->forget($this->key());

            return null;
        }
        if (!is_array($data) || !is_string($data['token'] ?? null) || ($data['expires_at'] ?? 0) - self::EARLY_RENEWAL <= now()->getTimestamp()) {
            return null;
        }
        $this->memo = $data;

        return $data['token'];
    }

    private function fetch(): string
    {
        $url = self::AUTHORITY . '/' . rawurlencode((string) $this->config['tenant_id']) . '/oauth2/v2.0/token';
        try {
            $response = $this->http->asForm()->acceptJson()
                ->connectTimeout((int) ($this->config['connect_timeout'] ?? 10))
                ->timeout((int) ($this->config['timeout'] ?? 30))
                ->post($url, [
                    'grant_type'    => 'client_credentials',
                    'client_id'     => (string) $this->config['client_id'],
                    'client_secret' => (string) $this->config['client_secret'],
                    'scope'         => self::SCOPE,
                ]);
        } catch (ConnectionException) {
            // Only a token request: no message was sent.
            throw GraphMailException::make('Not sent: Microsoft Entra ID (sign-in for Microsoft Graph) could not be reached. Try again later.', 'unavailable');
        }

        $status = $response->status();
        $token = $response->json('access_token');
        if ($status === 200 && is_string($token) && $token !== '') {
            $expiresIn = max(60, (int) ($response->json('expires_in') ?? 3599));
            $this->memo = ['token' => $token, 'expires_at' => now()->getTimestamp() + $expiresIn];
            $this->cache->put($this->key(), Crypt::encryptString(json_encode($this->memo)), max(1, $expiresIn - self::EARLY_RENEWAL));

            return $token;
        }

        $error = $this->describe((string) $response->json('error'), (string) $response->json('error_description'));
        if ($status === 429 || $status >= 500) {
            throw GraphMailException::make("Not sent: Microsoft Entra ID is busy or unavailable (HTTP {$status}{$error}). Try again later.",
                $status === 429 ? 'throttled' : 'unavailable', $status, $this->retryAfter($response->header('Retry-After')));
        }

        throw GraphMailException::make("Not sent: Microsoft Graph sign-in was refused (HTTP {$status}{$error}). Check GRAPH_MAIL_TENANT_ID, "
            . 'GRAPH_MAIL_CLIENT_ID and GRAPH_MAIL_CLIENT_SECRET (an expired client secret is the usual cause).', 'auth', $status);
    }

    /** ", invalid_client: AADSTS7000215 …" without trace ids, timestamps or anything secret. */
    private function describe(string $error, string $description): string
    {
        $first = trim((string) strtok($description, "\r\n"));
        $first = preg_replace('/\s*(Trace ID|Correlation ID|Timestamp):.*$/i', '', $first) ?? '';
        $text = trim($error . ($first !== '' ? ': ' . mb_substr($first, 0, 160) : ''));

        return $text === '' ? '' : ', ' . app(SecretRedactor::class)->redact($text);
    }

    private function retryAfter(?string $value): ?int
    {
        return GraphMailTransport::seconds($value);
    }

    private function assertConfigured(): void
    {
        $missing = array_keys(array_filter([
            'GRAPH_MAIL_TENANT_ID'     => blank($this->config['tenant_id'] ?? null),
            'GRAPH_MAIL_CLIENT_ID'     => blank($this->config['client_id'] ?? null),
            'GRAPH_MAIL_CLIENT_SECRET' => blank($this->config['client_secret'] ?? null),
        ]));
        if ($missing) {
            throw GraphMailException::make('Not sent: Microsoft Graph mail is not configured (' . implode(', ', $missing) . ' missing).', 'config');
        }
    }

    private function key(): string
    {
        return 'gfs:graph-mail:token:' . hash('sha256', $this->config['tenant_id'] . '|' . $this->config['client_id'] . '|' . $this->config['client_secret']);
    }
}
