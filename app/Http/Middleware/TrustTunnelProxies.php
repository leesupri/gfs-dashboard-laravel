<?php

namespace App\Http\Middleware;

use App\Helpers\ClientIp;
use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

/**
 * Laravel's TrustProxies, limited to requests that arrived through the Cloudflare Tunnel listener.
 *
 * LAN and tunnel requests reach PHP from the same Docker gateway address, so an address list alone
 * would also trust a LAN browser's own X-Forwarded-* headers. Here the proxy list
 * (config/trustedproxy.php) is applied only when Nginx marked the request as tunnel traffic
 * (FastCGI variable GFS_ENTRY, which no client can set). Every other request is handled with no
 * trusted proxy at all: its scheme, host and client address are exactly what the connection says.
 */
class TrustTunnelProxies extends TrustProxies
{
    public function handle(Request $request, Closure $next)
    {
        $request::setTrustedProxies([], $this->getTrustedHeaderNames());

        if (ClientIp::viaTunnel($request)) {
            $this->setTrustedProxyIpAddresses($request);
        }

        return $next($request);
    }
}
