<?php

namespace App\Services\Auth;

use App\Http\Controllers\SessionStatusController;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Phase 6E.3B: what makes a staff session valid, in one place (StaffAuth, the session status check, the sign-in page).
 *
 * Staff sign-in is the portal's own (the session holds staff_user_id), not a Laravel guard, so Laravel's
 * AuthenticateSession middleware cannot be used as it is. This follows the same mechanism: at sign-in the session
 * keeps a fingerprint of the account's current password hash (an HMAC with the application key, as Laravel does for
 * its own sessions; never the hash itself), and every request compares it with the account as it is now.
 *
 *  - A password change (self-service or an administrator reset) writes a new hash, so every session that still holds
 *    the old fingerprint is refused on its next request. The session that made a self-service change is given the
 *    new fingerprint under a new session id (refresh()), so it stays signed in; no other session does.
 *  - A deactivated or deleted account is refused (as before). A session that was open while the account was
 *    deactivated is also refused after the account is activated again: the deactivation is recorded in
 *    staff_audit_logs in the same transaction as the change, and a session signed in before that record is refused.
 *    The check reads the log only when the account changed after the session signed in (staff_users.updated_at),
 *    so an unchanged account costs no extra query.
 *  - A session without a fingerprint (one opened before this change) is refused: everyone signs in once after the
 *    release. There is no remember-me cookie and no other way back into a session.
 *
 * No migration and no change to the session configuration: the fingerprint lives in the session itself.
 *
 * Phase 6E.3C (session policy, doc 33): a session also ends after the configured lifetime (SESSION_LIFETIME, 120
 * minutes) without genuine activity, however many requests its open tabs keep sending on their own. Every staff
 * request renews the session store as before, but only a request a person caused moves the activity time:
 *  - passive: the Kitchen feeds and screen receipts, the Runner's outcome lookup, the session status check, and any
 *    request marked with the X-GFS-Background header by the portal's own scripts (the header can only make a
 *    request passive, never active);
 *  - genuine: everything else, including page loads, forms, Kitchen actions and the session guard's activity report
 *    (sent at most every few minutes when someone taps, clicks, types or scrolls on the page).
 * So a Monitor left open on a manager's PC, or several tabs polling, no longer keep the account signed in.
 */
final class StaffSession
{
    public const USER = 'staff_user_id';

    /** Session key of the password fingerprint. */
    public const CREDENTIAL = 'staff_credential';

    /** Session key of the sign-in time (Unix seconds): the start of the window checked for a deactivation. */
    public const SIGNED_IN_AT = 'staff_signed_in_at';

    /** Session key of the last genuine activity (Unix seconds). Phase 6E.3C. */
    public const LAST_ACTIVE = 'staff_last_active_at';

    /** Header the portal's own background requests carry. It can only make a request passive. */
    public const BACKGROUND_HEADER = 'X-GFS-Background';

    /** Routes that pages call on their own (polling, receipts, read-only lookups): never activity. */
    public const PASSIVE_ROUTES = [
        'session.status',
        'kitchen.monitor.feed',
        'kitchen.monitor.receipts',
        'kitchen.expo.feed',
        'kitchen.expo.collection.feed',
        'kitchen.service.feed',
        'kitchen.service.outcome',
    ];

    /** A sign-in: an empty session under a new id and CSRF token, holding the account, a new tag and its fingerprint. */
    public static function start(Session $session, StaffUser $user): void
    {
        $session->invalidate();
        $session->regenerateToken();
        $session->put(self::USER, $user->id);
        // Phase 6E.3A: a new tag per sign-in; open tabs of an earlier session see it change and reload (session guard).
        $session->put(SessionStatusController::TAG, Str::random(40));
        self::stamp($session, $user);
        self::touch($session);
    }

    /**
     * The session that changed its own password stays signed in: same contents and tag (its other tabs keep working)
     * under a new session id (the old id is destroyed), with the new fingerprint.
     */
    public static function refresh(Session $session, StaffUser $user): void
    {
        $session->migrate(true);
        self::stamp($session, $user);
    }

    /** The signed-in account with its permissions, or null when the session is not (or no longer) valid. */
    public static function user(Session $session): ?StaffUser
    {
        $id = $session->get(self::USER);
        if (! $id || self::idle($session)) {
            return null;
        }
        $user = StaffUser::query()->with('permissions')->find($id);

        return self::valid($session, $user) ? $user : null;
    }

    /** Does this session still belong to $user as the account is now? */
    public static function valid(Session $session, ?StaffUser $user): bool
    {
        if ($user === null || ! $user->is_active || (int) $session->get(self::USER) !== (int) $user->id) {
            return false;
        }
        $credential = $session->get(self::CREDENTIAL);
        if (! is_string($credential) || ! hash_equals(self::fingerprint($user), $credential)) {
            return false;
        }
        $since = $session->get(self::SIGNED_IN_AT);

        return is_int($since) && ! self::deactivatedSince($user, $since);
    }

    /** Has the session gone the configured lifetime without genuine activity? Phase 6E.3C. */
    public static function idle(Session $session): bool
    {
        $last = $session->get(self::LAST_ACTIVE, $session->get(self::SIGNED_IN_AT));
        if (! is_int($last)) {
            return true;
        }

        return Carbon::now()->getTimestamp() - $last >= self::idleSeconds();
    }

    /** The idle limit: the configured session lifetime (no separate setting). */
    public static function idleSeconds(): int
    {
        return max(1, (int) config('session.lifetime', 120)) * 60;
    }

    /** Record genuine activity now. */
    public static function touch(Session $session): void
    {
        $session->put(self::LAST_ACTIVE, Carbon::now()->getTimestamp());
    }

    /** Did the page send this request on its own (polling, receipts, status), rather than a person? */
    public static function passive(Request $request): bool
    {
        return $request->headers->get(self::BACKGROUND_HEADER) === '1'
            || in_array($request->route()?->getName(), self::PASSIVE_ROUTES, true);
    }

    /** HMAC of the account id and its current password hash. Changes whenever the password does. */
    public static function fingerprint(StaffUser $user): string
    {
        return hash_hmac('sha256', $user->id . '|' . (string) $user->getAttribute('password'), (string) config('app.key'));
    }

    private static function stamp(Session $session, StaffUser $user): void
    {
        $session->put(self::CREDENTIAL, self::fingerprint($user));
        $session->put(self::SIGNED_IN_AT, Carbon::now()->getTimestamp());
    }

    /**
     * Was the account deactivated at or after $since? Same second counts (fails closed). The account's updated_at is
     * set by every change (Eloquent save), including deactivation and activation, so an account unchanged since the
     * sign-in needs no lookup.
     */
    private static function deactivatedSince(StaffUser $user, int $since): bool
    {
        $updated = $user->updated_at?->getTimestamp();
        if ($updated !== null && $updated < $since) {
            return false;
        }

        return StaffAuditLog::query()
            ->where('target_staff_user_id', $user->id)
            ->where('action', 'staff.deactivated')
            ->where('created_at', '>=', Carbon::createFromTimestamp($since, date_default_timezone_get()))
            ->exists();
    }
}
