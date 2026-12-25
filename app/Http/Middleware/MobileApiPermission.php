<?php

namespace App\Http\Middleware;

use App\Support\Http\ForbiddenReason;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 6E.3A: while the legacy mobile API is switched on, its data routes need at least the web Stock Counts
 * permission (config('mobile_api.minimum_permission')). A containment floor for D2, not the future permission model.
 */
class MobileApiPermission
{
    public function handle(Request $request, Closure $next): Response
    {
        $staff = app()->bound('currentStaffUser') ? app('currentStaffUser') : null;
        $permission = (string) config('mobile_api.minimum_permission', 'stock.counts.index');

        if ($staff === null || $permission === '' || ! $staff->hasAccess($permission)) {
            return response()->json(['message' => ForbiddenReason::GENERIC], 403);
        }

        return $next($request);
    }
}
