<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 6E.3A: the legacy stock count mobile API is closed unless config('mobile_api.enabled') is true
 * (config/mobile_api.php). Closed means 404 for every /api route, answered before authentication, rate limiting
 * or any database query.
 */
class MobileApiGate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('mobile_api.enabled')) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return $next($request);
    }
}
