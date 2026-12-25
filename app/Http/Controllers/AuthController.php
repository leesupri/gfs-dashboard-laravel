<?php

namespace App\Http\Controllers;

use App\Models\StaffUser;
use App\Services\Auth\LoginThrottle;
use App\Services\Auth\StaffSession;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffChangeRefused;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function showLogin()
    {
        // Phase 6E.3B: only a session that is still valid skips the sign-in page (not one whose password changed).
        if (StaffSession::user(session()->driver()) !== null) {
            return redirect()->route('welcome');
        }

        return view('auth.login');
    }

    public function login(Request $request, LoginThrottle $throttle)
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        // Failed-attempt limits per account, per account + verified address, per address (or per
        // shared source on the LAN). Same answer whether or not the account exists.
        // Phase 6E.3C: counted before the password check, so simultaneous guesses cannot all pass (LoginThrottle).
        if ($wait = $throttle->reserve($request, $validated['username'])) {
            $throttle->logRefusal($request, $validated['username'], $wait, 'web');

            return back()->withErrors([
                'username' => "Too many login attempts. Please try again in {$wait} seconds.",
            ])->withInput($request->only('username'));
        }

        $user = StaffUser::where('username', $validated['username'])->first();

        // Always run one password check, so the response time does not reveal whether the name exists.
        $passwordOk = Hash::check($validated['password'], $user?->password ?: LoginThrottle::dummyHash());

        if (! $user || ! $user->is_active || ! $passwordOk) {
            // Already counted by reserve().
            return back()->withErrors([
                'username' => 'Invalid username or password.',
            ])->withInput($request->only('username'));
        }

        $throttle->release($request, $validated['username']);

        // Phase 6E.3 K-2: a sign-in starts an empty session under a new id and a new CSRF token. Nothing from
        // before it carries over: not a public visitor's ticket permissions (tickets.viewable), not another
        // account's filters when the account changes at a shared computer. The new id also prevents fixation.
        // Phase 6E.3A: a new session tag; Phase 6E.3B: the password fingerprint and sign-in time (StaffSession).
        StaffSession::start($request->session(), $user);

        return redirect()->route('welcome');
    }

    public function showChangePassword()
{
    return view('settings.change-password', [
        'title' => 'Change Password',
    ]);
}

public function changePassword(Request $request)
{
    $validated = $request->validate([
        'current_password' => ['required', 'string'],
        'password' => ['required', 'string', 'min:8', 'confirmed'],
    ]);

    // Phase 6E.3A (D-RM05-2): saved together with its audit row ("staff.password_changed", by self, no password data).
    // Phase 6E.3B: the current password and this session's fingerprint are checked again under the account's row
    // lock, so of two simultaneous changes only the first succeeds. Every other session of the account is then
    // refused (StaffSession); this one continues under a new session id.
    try {
        $user = app(StaffAdministration::class)->changeOwnPassword(
            app('currentStaffUser'),
            $validated['current_password'],
            $validated['password'],
            (string) $request->session()->get(StaffSession::CREDENTIAL),
        );
    } catch (StaffChangeRefused $e) {
        if ($e->reason === StaffChangeRefused::STALE_SESSION) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['username' => $e->getMessage()]);
        }

        return back()->withErrors(['current_password' => $e->getMessage()]);
    }

    StaffSession::refresh($request->session(), $user);

    return redirect()
        ->route('settings.changePassword')
        ->with('success', 'Password changed. Other devices signed in to this account have been signed out.');
}

    public function logout(Request $request)
    {
        // Clears everything the session held (staff id, ticket permissions, filters) under a new id and CSRF token.
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}