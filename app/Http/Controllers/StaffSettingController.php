<?php

namespace App\Http\Controllers;

use App\Models\StaffUser;
use App\Services\Auth\StaffSession;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffChangeRefused;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffSettingController extends Controller
{
    public function index(Request $request)
{
    $search = trim((string) $request->get('search', ''));
    $status = trim((string) $request->get('status', 'all'));

    $staffUsers = \App\Models\StaffUser::query()
        ->when($search !== '', function ($query) use ($search) {
            $query->where(function ($sub) use ($search) {
                $sub->where('name', 'like', '%' . $search . '%')
                    ->orWhere('username', 'like', '%' . $search . '%')
                    ->orWhere('title', 'like', '%' . $search . '%');
            });
        })
        ->when($status === 'active', function ($query) {
            $query->where('is_active', true);
        })
        ->when($status === 'inactive', function ($query) {
            $query->where('is_active', false);
        })
        ->orderBy('name')
        ->get();

    $selectedStaff = null;

    if ($request->filled('staff')) {
        $selectedStaff = $staffUsers->firstWhere('id', (int) $request->get('staff'));

        if (!$selectedStaff) {
            $selectedStaff = \App\Models\StaffUser::find((int) $request->get('staff'));
        }
    }

    return view('settings.staff', [
        'title' => 'Staff Settings',
        'staffUsers' => $staffUsers,
        'selectedStaff' => $selectedStaff,
        'isCreateMode' => $request->boolean('new') || !$selectedStaff,
        'search' => $search,
        'status' => $status,
    ]);
}

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'                   => ['required', 'string', 'max:255'],
            'username'               => ['required', 'string', 'max:255', 'unique:staff_users,username'],
            'email'                  => ['nullable', 'email', 'max:150', 'unique:staff_users,email'],
            'title'                  => ['nullable', 'string', 'max:255'],
            'password'               => ['required', 'string', 'min:8', 'confirmed'],
            'is_active'              => ['nullable', 'boolean'],
            'restrict_today_report'  => ['nullable', 'boolean'],
        ]);

        // Phase 6E.3 RM-05: created and audited in one transaction (StaffAdministration).
        $this->admin()->create($this->actor(), [
            'name'                  => $validated['name'],
            'username'              => $validated['username'],
            'email'                 => $validated['email'] ?? null,
            'title'                 => $validated['title'] ?? null,
            'password'              => $validated['password'],
            'is_active'             => $request->boolean('is_active', true),
            'restrict_today_report' => $request->boolean('restrict_today_report'),
        ]);

        return redirect()
            ->route('settings.staff')
            ->with('success', 'Staff created successfully.');
    }

    public function update(Request $request, StaffUser $staffUser)
    {
        $validated = $request->validate([
            'name'                   => ['required', 'string', 'max:255'],
            'username'               => [
                'required', 'string', 'max:255',
                Rule::unique('staff_users', 'username')->ignore($staffUser->id),
            ],
            'email'                  => [
                'nullable', 'email', 'max:150',
                Rule::unique('staff_users', 'email')->ignore($staffUser->id),
            ],
            'title'                  => ['nullable', 'string', 'max:255'],
            'password'               => ['nullable', 'string', 'min:8', 'confirmed'],
            'is_active'              => ['nullable', 'boolean'],
            'restrict_today_report'  => ['nullable', 'boolean'],
        ]);

        // Phase 6E.3 RM-05: audited; refused for the actor's own account or the last security administrator.
        try {
            $updated = $this->admin()->update($this->actor(), $staffUser, [
                'name'                  => $validated['name'],
                'username'              => $validated['username'],
                'email'                 => $validated['email'] ?? null,
                'title'                 => $validated['title'] ?? null,
                'password'              => $validated['password'] ?? null,
                'is_active'             => $request->boolean('is_active'),
                'restrict_today_report' => $request->boolean('restrict_today_report'),
            ]);
        } catch (StaffChangeRefused $e) {
            return redirect()
                ->route('settings.staff', ['staff' => $staffUser->id])
                ->with('error', $e->getMessage());
        }

        // Phase 6E.3B: a password reset ends every session of the account (StaffSession). An administrator who reset
        // their own password here keeps this session (new id and fingerprint), as with Change Password.
        $reset = ! empty($validated['password']);
        $own = (int) $updated->id === (int) $this->actor()->id;
        if ($reset && $own) {
            StaffSession::refresh($request->session(), $updated);
        }
        $message = match (true) {
            $reset && $own => 'Staff updated. Your password was reset and your other devices have been signed out.',
            $reset         => 'Staff updated. The password was reset and this account has been signed out on every device.',
            default        => 'Staff updated successfully.',
        };

        return redirect()->route('settings.staff')->with('success', $message);
    }

    public function destroy(StaffUser $staffUser)
    {
        // Phase 6E.3 RM-05: audited; refused for the actor's own account, the last security administrator, or an
        // account that other records must keep (deactivate it instead).
        try {
            $this->admin()->delete($this->actor(), $staffUser);
        } catch (StaffChangeRefused $e) {
            return redirect()
                ->route('settings.staff')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('settings.staff')
            ->with('success', 'Staff deleted successfully.');
    }

    private function actor(): StaffUser
    {
        return app('currentStaffUser');
    }

    private function admin(): StaffAdministration
    {
        return app(StaffAdministration::class);
    }
}
