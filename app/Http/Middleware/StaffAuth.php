<?php

namespace App\Http\Middleware;

use App\Http\Controllers\SessionStatusController;
use App\Services\Auth\StaffSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class StaffAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $staffUserId = session('staff_user_id');

        if (! $staffUserId) {
            return self::signedOut($request);
        }

        // Phase 6E.3B: the account must still exist, be active, and match the session's password fingerprint (a
        // password change or reset ends every other session; a deactivation ends it even after reactivation).
        $staffUser = StaffSession::user($request->session());

        if (! $staffUser) {
            // Phase 6E.3 K-2: an account that was removed or deactivated loses the whole session, as on sign-out.
            // Phase 6E.3C: so does a session idle for the lifetime (polling does not count as activity).
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return self::signedOut($request);
        }

        // Phase 6E.3C: only a request a person caused counts as activity; background requests keep the session store
        // but not the account signed in.
        if (! StaffSession::passive($request)) {
            StaffSession::touch($request->session());
        }

        app()->instance('currentStaffUser', $staffUser);
        view()->share('currentStaffUser', $staffUser);

        // Phase 6E.3A: the session's tag lets open tabs notice a sign-out or another account's sign-in (session
        // guard, partials/session-guard). Set at sign-in; a session from before this change gets one here.
        if (! is_string($request->session()->get(SessionStatusController::TAG))) {
            $request->session()->put(SessionStatusController::TAG, Str::random(40));
        }

        // Phase 6E.3A: nothing a signed-in staff member sees is kept in the browser cache or the back-forward cache.
        return PreventSensitiveCaching::apply($next($request));
    }

    /**
     * Phase 6E.3C: a page goes to the sign-in page; a script (Accept: application/json) gets 401, so a Kitchen action
     * sent after the session ended is reported as not saved instead of following the redirect to the sign-in page
     * (which answers 200 and looked like a success). Nothing is resent by either.
     */
    private static function signedOut(Request $request): Response
    {
        if ($request->expectsJson()) {
            return PreventSensitiveCaching::apply(response()->json([
                'message'   => 'Your session has ended. Sign in again. Nothing was saved.',
                'signed_in' => false,
            ], 401));
        }

        return redirect()->route('login');
    }
}
