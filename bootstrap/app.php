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
        ]);

        // Terminable — runs after response is sent; logs every page visit + errors.
        $middleware->appendToGroup('web', \App\Http\Middleware\LogPageVisit::class);
    })

    ->withExceptions(function (Exceptions $exceptions): void {
        // Bind the current exception so LogPageVisit can capture the message.
        $exceptions->render(function (\Throwable $e) {
            app()->instance('current.page.exception', $e);
            return null; // continue with default Laravel error rendering
        });
    })->create();
