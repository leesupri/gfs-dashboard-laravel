<?php

namespace App\Http\Controllers;

use App\Http\Middleware\CheckRoutePermission;
use App\Http\Middleware\PreventSensitiveCaching;
use App\Models\StaffUser;
use App\Services\Auth\StaffSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Route;

/**
 * Phase 6E.3A: is the page in this tab still allowed on screen? Asked by the session guard (partials/session-guard)
 * when a page comes back from the back-forward cache, when its tab becomes visible again, when another tab signs in
 * or out, and once a minute while it is visible.
 *
 * Read-only on purpose: the route runs without StartSession, so asking never extends the session (an idle session
 * still expires) and never writes a page-visit row. The session is read once from its store under the session
 * cookie and is never saved here.
 *
 * Answer: {"signed_in": bool, "session": tag|null, "allowed": bool|null}. "session" is a random value set at sign-in
 * (not the session id); "allowed" says whether the account may still open the route named in ?route= (null when the
 * route is unknown). Nothing else about the account is returned.
 */
class SessionStatusController extends Controller
{
    /** Session key of the sign-in tag. */
    public const TAG = 'staff_session_tag';

    public function __invoke(Request $request): JsonResponse
    {
        $session = $this->readSession($request);
        // Phase 6E.3B: the same rules as StaffAuth (account active, password fingerprint, no deactivation since sign-in).
        $user = $session !== null ? StaffSession::user($session) : null;
        if ($user === null) {
            return $this->answer(['signed_in' => false, 'session' => null, 'allowed' => false]);
        }

        $tag = $session->get(self::TAG);

        return $this->answer([
            'signed_in' => true,
            'session'   => is_string($tag) ? $tag : null,
            'allowed'   => $this->allowed($user, (string) $request->query('route', '')),
        ]);
    }

    /** The session under the request's cookie, read without starting the session middleware; null when none. */
    private function readSession(Request $request): ?Store
    {
        $name = (string) config('session.cookie');
        $id = $request->cookies->get($name);
        if (! is_string($id) || $id === '') {
            return null;
        }
        $handler = app('session')->driver()->getHandler();
        $serialization = (string) config('session.serialization', 'php');
        $store = config('session.encrypt')
            ? new EncryptedStore($name, $handler, app('encrypter'), $id, $serialization)
            : new Store($name, $handler, $id, $serialization);
        if ($store->getId() !== $id) {
            return null;   // not a valid session id: the store made up a new one
        }
        $store->start();   // reads the handler; an expired session reads as empty

        return $store;
    }

    /** May this account still open the named route? Same rules as route.permission and kitchen.permission. */
    private function allowed(StaffUser $user, string $routeName): ?bool
    {
        $route = $routeName !== '' ? Route::getRoutes()->getByName($routeName) : null;
        if ($route === null) {
            return null;
        }
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            if ($middleware === 'route.permission' && ! $user->hasAccess(CheckRoutePermission::permissionFor($routeName))) {
                return false;
            }
            if (str_starts_with($middleware, 'kitchen.permission:')) {
                $any = array_filter(explode(',', substr($middleware, strlen('kitchen.permission:'))));
                if (! collect($any)->contains(fn ($p) => $user->hasAccess($p))) {
                    return false;
                }
            }
        }

        return true;
    }

    private function answer(array $body): JsonResponse
    {
        /** @var JsonResponse */
        return PreventSensitiveCaching::apply(response()->json($body));
    }
}
