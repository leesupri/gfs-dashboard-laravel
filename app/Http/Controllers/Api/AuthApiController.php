<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StaffUser;
use App\Services\Auth\LoginThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthApiController extends Controller
{
    public function login(Request $request, LoginThrottle $throttle): JsonResponse
    {
        $request->validate([
            'username' => 'required|string|max:255',
            'password' => 'required|string',
        ]);

        // Same failed-attempt counters as the web login (docs/https-cloudflare.md section 4), counted before the
        // password check (Phase 6E.3C, LoginThrottle::reserve). The API itself is unchanged and stays off by default.
        if ($wait = $throttle->reserve($request, $request->username)) {
            $throttle->logRefusal($request, $request->username, $wait, 'api');

            return response()->json(['message' => "Too many login attempts. Please try again in {$wait} seconds."], 429)
                ->header('Retry-After', (string) $wait);
        }

        $staffUser = StaffUser::where('username', $request->username)
            ->where('is_active', true)
            ->first();

        // Always one password check, so the response time does not reveal whether the name exists.
        $passwordOk = Hash::check($request->password, $staffUser?->password ?: LoginThrottle::dummyHash());

        if (! $staffUser || ! $passwordOk) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        $throttle->release($request, $request->username);

        $token = Str::random(64);
        $staffUser->update(['api_token' => $token]);

        return response()->json([
            'token' => $token,
            'staff_user' => [
                'id'    => $staffUser->id,
                'name'  => $staffUser->name,
                'title' => $staffUser->title,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $staffUser = app('currentStaffUser');
        $staffUser->update(['api_token' => null]);

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request): JsonResponse
    {
        $staffUser = app('currentStaffUser');

        return response()->json([
            'id'    => $staffUser->id,
            'name'  => $staffUser->name,
            'title' => $staffUser->title,
        ]);
    }
}
