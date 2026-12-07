<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RestrictTodayReport
{
    public function handle(Request $request, Closure $next): Response
    {
        $staffUser = app()->has('currentStaffUser') ? app('currentStaffUser') : null;
        $today     = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $start     = (string) ($request->get('start') ?? $today);
        $end       = (string) ($request->get('end')   ?? $today);

        if (!self::isRestricted($staffUser, $start, $end)) {
            return $next($request);
        }

        // Clamp date range to yesterday so the user can still filter other dates
        $params        = $request->query();
        $params['end'] = $yesterday;
        if ($start >= $today) {
            $params['start'] = $yesterday;
        }

        return redirect($request->url() . '?' . http_build_query($params))
            ->with('today_restricted', true);
    }

    /**
     * True when this staff user may not see today's figures yet
     * (flag set, range includes today, and today's EOD is not closed).
     */
    public static function isRestricted($staffUser, string $start, string $end): bool
    {
        $today = now()->toDateString();

        // Short-circuit: only query the DB when the flag is set and today is in range
        return $staffUser
            && $staffUser->restrict_today_report
            && $start <= $today
            && $end >= $today
            && !DB::connection('reports_mysql')
                ->table('tbl_daily_procedures')
                ->whereDate('date', $today)
                ->whereNotNull('closedBy_id')
                ->exists();
    }
}
