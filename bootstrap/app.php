<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // HTTPS behind the Cloudflare Tunnel. Nginx has two entry points (docker/nginx/default.conf):
        // LAN :8090, which strips every forwarding header, and the tunnel origin 127.0.0.1:8091, which
        // marks its requests (FastCGI GFS_ENTRY=cloudflare-tunnel, unforgeable by a browser) and passes
        // the Cloudflare visitor address. X-Forwarded-Proto and X-Forwarded-For are trusted only on
        // marked requests from TRUSTED_PROXIES (config/trustedproxy.php); Host, port and prefix never.
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, \App\Http\Middleware\TrustTunnelProxies::class);
        $middleware->trustProxies(headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO | \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR);

        // Optional Host allow-list (TRUSTED_HOSTS, exact names; empty = off). Laravel applies it
        // outside APP_ENV=local only.
        $middleware->trustHosts(
            at: fn () => array_map(fn ($h) => '^' . preg_quote($h) . '$', config('app.trusted_hosts', [])),
            subdomains: false,
        );

        // Session and XSRF cookies are Secure on HTTPS requests and plain on LAN HTTP requests
        // (unless SESSION_SECURE_COOKIE is set explicitly).
        $middleware->prependToGroup('web', \App\Http\Middleware\MatchCookieSecurityToScheme::class);

        $middleware->alias([
            'staff.auth'             => \App\Http\Middleware\StaffAuth::class,
            'route.permission'       => \App\Http\Middleware\CheckRoutePermission::class,
            'staff.api.auth'         => \App\Http\Middleware\StaffApiAuth::class,
            'restrict.today.report'  => \App\Http\Middleware\RestrictTodayReport::class,
            'kitchen.permission'     => \App\Http\Middleware\KitchenPermission::class,
            'no.store'               => \App\Http\Middleware\PreventSensitiveCaching::class,
            'mobile.api'             => \App\Http\Middleware\MobileApiGate::class,
            'mobile.api.permission'  => \App\Http\Middleware\MobileApiPermission::class,
            // Phase 6E.3C: every route limit counts first and decides on the count (AtomicThrottle), so requests
            // arriving together cannot pass a limit; plain per-minute staff limits are per staff member and route
            // (StaffThrottle). Both are sorted after StaffAuth like every ThrottleRequests subclass.
            'throttle'               => \App\Http\Middleware\AtomicThrottle::class,
            'staff.throttle'         => \App\Http\Middleware\StaffThrottle::class,
        ]);

        // Phase 6E.3A: the closed mobile API answers before any rate limiter. Laravel sorts throttle middleware ahead of
        // unprioritised middleware, so without this the 'login' limiter (shared with the web sign-in, per address or
        // shared LAN source) would still count requests to the closed API.
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\MobileApiGate::class);
        // Phase 6E.3B: staff sign-in is checked before any rate limiter and before route model binding. Otherwise an
        // expired or signed-out session was counted against a route's limit (plain throttle:N,1 limits are keyed by
        // address, one counter for everyone behind the LAN source), could be answered 429 instead of "sign in", and a
        // missing record answered 404 before the session was checked.
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\StaffAuth::class);

        // Terminable — runs after response is sent; logs every page visit + errors.
        $middleware->appendToGroup('web', \App\Http\Middleware\LogPageVisit::class);
    })

    ->withExceptions(function (Exceptions $exceptions): void {
        // Bind the current exception so LogPageVisit can capture the message.
        $exceptions->render(function (\Throwable $e) {
            app()->instance('current.page.exception', $e);
            return null; // continue with default Laravel error rendering
        });

        // Phase 6E.3 K-3: a JSON 403 carries an approved reason (App\Support\Http\ForbiddenReason) or the generic
        // sentence, never another message and never debug detail. Status and headers are kept. The branded HTML
        // page applies the same list (errors/gfs-portal.blade.php).
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, \Illuminate\Http\Request $request) {
            if ($e->getStatusCode() !== 403 || ! $request->expectsJson()) {
                return null;
            }

            return response()->json(['message' => \App\Support\Http\ForbiddenReason::forJson($e->getMessage())], 403, $e->getHeaders());
        });
    })->create();
