<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 6E.3 K-2: pages that show a person's ticket (or the staff helpdesk) are never stored by the browser or a
 * proxy. With "no-store" the Back button after signing out or after "Forget this ticket" asks the server again
 * instead of showing the stored page, so the next person at a shared computer does not see it. Laravel's default
 * ("no-cache, private") still lets a browser keep the page in its history cache.
 */
class PreventSensitiveCaching
{
    public function handle(Request $request, Closure $next): Response
    {
        return self::apply($next($request));
    }

    /**
     * Phase 6E.3A: also applied by StaffAuth to every signed-in staff response (pages, feeds, exports, refusals), so
     * no staff page stays in the browser's history cache after sign-out. Static assets are served by Nginx from
     * public/ and never pass through here; server-side report caching is unaffected.
     */
    public static function apply(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
