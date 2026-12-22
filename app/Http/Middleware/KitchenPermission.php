<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kitchen Operations pages: the staff member needs at least one of the listed permissions
 * (granted by hand in Security Settings; none is ever granted automatically). Each controller
 * action checks its own permission again.
 */
class KitchenPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $staff = app()->bound('currentStaffUser') ? app('currentStaffUser') : null;
        foreach ($permissions as $permission) {
            if ($staff !== null && $staff->hasAccess($permission)) {
                return $next($request);
            }
        }
        abort(403, 'You do not have permission to access this page.');
    }
}
