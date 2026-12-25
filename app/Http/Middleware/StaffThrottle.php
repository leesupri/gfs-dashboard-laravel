<?php

namespace App\Http\Middleware;

/**
 * Phase 6E.3C Part B: a plain per-minute limit (staff.throttle:N,1) counted per staff member and per route.
 *
 * Laravel's plain throttle:N,1 keys on the address alone when there is no Laravel user (the portal's staff sign-in is
 * its own), and with no route in the key: every plain limit shared one counter per address, so everyone behind the
 * office LAN or the tunnel shared one allowance across all those routes, and one person's burst on one page refused
 * colleagues on another. Here the counter is the signed-in staff member's on this route; nothing public can reach it
 * (StaffAuth runs first, doc 30), and it cannot reach the public limits (sign-in, tickets), which keep their own keys.
 * Without a signed-in member (not expected behind staff.auth) it falls back to Laravel's address key. Counted first,
 * decided on the count (AtomicThrottle).
 */
class StaffThrottle extends AtomicThrottle
{
    protected function resolveRequestSignature($request)
    {
        $staff = app()->bound('currentStaffUser') ? app('currentStaffUser') : null;
        if ($staff !== null) {
            return sha1('staff|' . $staff->getKey() . '|' . ($request->route()?->getName() ?? $request->path()));
        }

        return parent::resolveRequestSignature($request);
    }
}
