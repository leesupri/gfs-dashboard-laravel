<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * One installation is reached two ways: over HTTPS through the Cloudflare Tunnel and over plain
 * HTTP on the LAN (port 8090). A fixed SESSION_SECURE_COOKIE=true would break LAN login (browsers
 * drop Secure cookies on HTTP); false would send the session cookie without the Secure flag on
 * HTTPS. While SESSION_SECURE_COOKIE is unset (config session.secure_auto), the session and
 * XSRF-TOKEN cookies get the Secure flag exactly when this request is HTTPS. The scheme comes from
 * TrustProxies (global middleware, already run), so a forged X-Forwarded-Proto has no effect.
 */
class MatchCookieSecurityToScheme
{
    public function handle(Request $request, Closure $next)
    {
        if (config('session.secure_auto')) {
            config(['session.secure' => $request->isSecure()]);
        }

        return $next($request);
    }
}
