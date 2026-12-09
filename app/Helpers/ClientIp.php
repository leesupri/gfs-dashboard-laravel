<?php

namespace App\Helpers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Which entry point a request used, and whether its client address identifies one visitor.
 *
 *  - Tunnel (GFS_ENTRY=cloudflare-tunnel from Nginx, connecting address in TRUSTED_PROXIES):
 *    $request->ip() is the visitor address Cloudflare reported (CF-Connecting-IP). Verified.
 *  - LAN through Docker Desktop: every browser appears as the gfs_network gateway, so the address
 *    names no single person. Not verified: rate limits must not key on it alone.
 *  - Direct connection (no Docker NAT in between, e.g. php artisan serve): REMOTE_ADDR is the peer.
 *
 * "Shared" addresses (the Docker gateway range and the configured proxies) are never treated as a
 * visitor, whatever the entry point. Headers such as CF-Connecting-IP, X-Real-IP or True-Client-IP
 * are never read here: only the address that TrustTunnelProxies accepted.
 */
final class ClientIp
{
    /** FastCGI variable set by docker/nginx/default.conf on every request (not a header). */
    public const ENTRY_PARAM = 'GFS_ENTRY';

    public static function viaTunnel(Request $request): bool
    {
        $marker = (string) config('trustedproxy.tunnel_entry');

        return $marker !== '' && $request->server->get(self::ENTRY_PARAM) === $marker;
    }

    /** Entry point name for logs: tunnel, lan or direct. */
    public static function entry(Request $request): string
    {
        return self::viaTunnel($request) ? 'tunnel' : ($request->server->get(self::ENTRY_PARAM) === 'lan' ? 'lan' : 'direct');
    }

    /** The client address when it identifies one visitor, else null (shared gateway or unknown). */
    public static function verified(Request $request): ?string
    {
        $ip = (string) $request->ip();

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return IpUtils::checkIp($ip, self::sharedSources()) ? null : $ip;
    }

    /** Addresses that stand for many users: configured shared sources plus the trusted proxies. */
    public static function sharedSources(): array
    {
        $list = static fn ($v) => is_array($v) ? $v : array_map('trim', explode(',', (string) $v));
        $proxies = config('trustedproxy.proxies');

        return array_values(array_filter(array_merge(
            $list(config('auth.login_throttle.shared_sources', '')),
            in_array($proxies, [null, '*', '**'], true) ? [] : $list($proxies),
        ), fn ($v) => $v !== '' && $v !== 'REMOTE_ADDR'));
    }
}
