<?php

namespace App\Http\Controllers;

use App\Models\StaffUser;
use App\Services\Auth\LoginThrottle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (session()->has('staff_user_id')) {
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
        if ($wait = $throttle->availableIn($request, $validated['username'])) {
            $throttle->logRefusal($request, $validated['username'], $wait, 'web');

            return back()->withErrors([
                'username' => "Too many login attempts. Please try again in {$wait} seconds.",
            ])->withInput($request->only('username'));
        }

        $user = StaffUser::where('username', $validated['username'])->first();

        // Always run one password check, so the response time does not reveal whether the name exists.
        $passwordOk = Hash::check($validated['password'], $user?->password ?: LoginThrottle::dummyHash());

        if (! $user || ! $user->is_active || ! $passwordOk) {
            $throttle->hit($request, $validated['username']);

            return back()->withErrors([
                'username' => 'Invalid username or password.',
            ])->withInput($request->only('username'));
        }

        $throttle->clearAccount($request, $validated['username']);

        session([
            'staff_user_id' => $user->id,
        ]);

        $request->session()->regenerate();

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

    $staffUser = \App\Models\StaffUser::findOrFail(session('staff_user_id'));

    if (!\Illuminate\Support\Facades\Hash::check($validated['current_password'], $staffUser->password)) {
        return back()->withErrors([
            'current_password' => 'Current password is incorrect.',
        ]);
    }

    $staffUser->password = \Illuminate\Support\Facades\Hash::make($validated['password']);
    $staffUser->save();

    return redirect()
        ->route('settings.changePassword')
        ->with('success', 'Password changed successfully.');
}

    public function logout(Request $request)
    {
        $request->session()->forget('staff_user_id');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}