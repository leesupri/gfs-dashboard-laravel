<?php

namespace App\Support\Http;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Phase 6E.3A (Part F): a read-only review of the settings that decide who a visitor is behind the proxies
 * (docs/portal-quality-audit/23-proxy-verification-checklist.md). It reports; it never changes configuration and
 * never stops the application from starting. Run with `php artisan portal:proxy-check`.
 *
 * Levels: ok, warn (works, but less precise or worth a look), fail (unsafe or ineffective; fix before relying on
 * the rate limits). Only configuration values are read: no request, no network, no database.
 */
final class ProxyConfigurationCheck
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /** @return list<array{check: string, level: string, finding: string, advice: string}> */
    public function run(): array
    {
        return array_merge(
            $this->proxies(),
            $this->marker(),
            $this->sharedSources(),
            $this->store('Cache store', (string) config('cache.default'), 'the duplicate-form guard and the Kitchen feed changes'),
            // Phase 6E.3C: the limiter may count in its own store (cache.limiter); the driver of that store is what matters.
            $this->store('Rate limiter store', (string) config('cache.stores.' . (config('cache.limiter') ?: config('cache.default')) . '.driver', config('cache.limiter') ?: config('cache.default')), 'the rate limits (sign-in, tickets, staff and Kitchen)'),
            $this->session((string) config('session.driver')),
        );
    }

    public static function worst(array $results): string
    {
        $levels = array_column($results, 'level');

        return in_array(self::FAIL, $levels, true) ? self::FAIL : (in_array(self::WARN, $levels, true) ? self::WARN : self::OK);
    }

    private function proxies(): array
    {
        $raw = config('trustedproxy.proxies');
        $check = 'Trusted proxies (TRUSTED_PROXIES)';
        if ($raw === null) {
            return [$this->row($check, self::WARN, 'No proxy is trusted.',
                'Safe: tunnel visitors all count as the Docker gateway, so they share the broader shared-source limits. Set the gfs_network gateway address (default 172.19.0.1) to limit each visitor by their own address.')];
        }
        $list = is_array($raw) ? $raw : array_map('trim', explode(',', (string) $raw));
        if (array_intersect($list, ['*', '**']) !== []) {
            return [$this->row($check, self::FAIL, 'Every connecting address is trusted on tunnel requests ("*").',
                'Set the exact gfs_network gateway address. The tunnel marker still keeps LAN browsers out, but any process that reaches the tunnel listener could then choose its own visitor address.')];
        }
        $out = [];
        foreach ($list as $entry) {
            $out[] = $this->address($check, $entry, 'proxy');
        }

        return $out === [] ? [$this->row($check, self::WARN, 'The list is empty.', 'Set the gfs_network gateway address.')] : $out;
    }

    private function marker(): array
    {
        $marker = (string) config('trustedproxy.tunnel_entry');
        $check = 'Tunnel marker (TRUSTED_TUNNEL_ENTRY)';

        return [$marker === ''
            ? $this->row($check, self::WARN, 'No marker: no request is treated as tunnel traffic.',
                'Safe but imprecise: forwarded headers are never trusted and every tunnel visitor is the gateway. Use the value Nginx sets on the tunnel listener (cloudflare-tunnel).')
            : $this->row($check, self::OK, 'Forwarded headers are trusted only on requests Nginx marks with this value.',
                'The value must match docker/nginx/default.conf on the tunnel listener only, never on the LAN listener.')];
    }

    private function sharedSources(): array
    {
        $raw = (string) config('auth.login_throttle.shared_sources', '');
        $check = 'Shared sources (LOGIN_SHARED_SOURCES)';
        $list = array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== '' && $v !== 'REMOTE_ADDR'));
        if ($list === []) {
            return [$this->row($check, self::WARN, 'No shared source: LAN staff behind the Docker gateway look like one visitor.',
                'They would share one visitor\'s login and ticket limits and could block each other. Keep the Docker range (default 172.16.0.0/12).')];
        }
        $out = [];
        foreach ($list as $entry) {
            $out[] = $this->address($check, $entry, 'shared');
        }

        return $out;
    }

    private function address(string $check, string $entry, string $kind): array
    {
        [$ip, $bits] = array_pad(explode('/', $entry, 2), 2, null);
        $v6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || ($bits !== null && (! ctype_digit($bits) || (int) $bits > ($v6 ? 128 : 32)))) {
            return $this->row($check, self::FAIL, "\"{$entry}\" is not an IP address or range.", 'Use IP addresses or CIDR ranges, comma-separated.');
        }
        $prefix = $bits === null ? ($v6 ? 128 : 32) : (int) $bits;
        if ($prefix === 0) {
            return $this->row($check, self::FAIL, "\"{$entry}\" covers every address.", $kind === 'proxy'
                ? 'Trust only the gfs_network gateway address.'
                : 'Every visitor would count as shared, so no per-visitor limit would ever apply. Use the Docker range only.');
        }
        $private = IpUtils::isPrivateIp($ip);
        if (! $private) {
            return $this->row($check, self::WARN, "\"{$entry}\" is a public address.", $kind === 'proxy'
                ? 'The Docker gateway is a private address. A public proxy address is unusual here; check it.'
                : 'Shared sources are normally the private Docker range; public visitors listed here lose their own limits.');
        }
        if ($kind === 'proxy' && $prefix < ($v6 ? 120 : 24)) {
            return $this->row($check, self::WARN, "\"{$entry}\" is a wide range for a proxy.", 'The gateway is one address: prefer it alone (for example 172.19.0.1).');
        }

        return $this->row($check, self::OK, "\"{$entry}\" is a private " . ($bits === null ? 'address' : 'range') . '.',
            $kind === 'proxy' ? 'Recheck after the Docker network is recreated (the gateway can change).' : 'Requests from here share the broader limits; the per-email and per-account limits still apply.');
    }

    private function store(string $check, string $driver, string $what): array
    {
        return [match ($driver) {
            'database', 'redis', 'memcached', 'dynamodb' => $this->row($check, self::OK, "\"{$driver}\" is shared by every PHP process.", "Counters for {$what} are atomic across processes."),
            'file' => $this->row($check, self::WARN, '"file" is not atomic across processes.', "Simultaneous requests can slip past {$what}. Prefer database."),
            'array', 'null' => $this->row($check, self::FAIL, "\"{$driver}\" keeps nothing between requests.", "{$what} would not work. Use database."),
            default => $this->row($check, self::WARN, "\"{$driver}\" was not reviewed.", 'Check that it is shared and atomic across processes.'),
        }];
    }

    private function session(string $driver): array
    {
        $check = 'Session driver';

        return [match ($driver) {
            'database', 'redis', 'memcached', 'dynamodb', 'file' => $this->row($check, self::OK, "\"{$driver}\" keeps sessions on the server.",
                'Sign-out and deactivation end the session on the server; the session guard reads it without extending it.'),
            'cookie' => $this->row($check, self::WARN, '"cookie" keeps the session in the browser.', 'Prefer database, so a sign-out cannot be undone by an old cookie.'),
            'array' => $this->row($check, self::FAIL, '"array" keeps nothing between requests.', 'Nobody could stay signed in. Use database.'),
            default => $this->row($check, self::WARN, "\"{$driver}\" was not reviewed.", 'Check that sessions are kept on the server.'),
        }];
    }

    private function row(string $check, string $level, string $finding, string $advice): array
    {
        return ['check' => $check, 'level' => $level, 'finding' => $finding, 'advice' => $advice];
    }
}
