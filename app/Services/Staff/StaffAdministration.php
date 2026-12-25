<?php

namespace App\Services\Staff;

use App\Models\SecurityPermission;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Auth\StaffSession;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Phase 6E.3 RM-05: every change to a staff account or its permissions, in one place.
 *
 *  - Audit history: each change writes staff_audit_logs rows (actor, target, time, action, before/after, outcome)
 *    in the same transaction as the change, so a change and its record are kept or rolled back together. A refused
 *    change writes one "<action>.refused" row after the rollback. Never written: passwords, hashes, sessions,
 *    tokens; an email or a display name is recorded only as "changed", not its value.
 *  - Last administrators: a change that would leave no active account with Security Settings access
 *    (settings.security), or (Phase 6E.3A, D-RM05-1) no active account with Staff Settings access (settings.staff),
 *    is refused: removing that permission, deactivating, deleting, or replacing a permission set (a preset). The two
 *    may be held by different people (role separation is kept); each must keep at least one active holder. There
 *    is no super-administrator: access is only ever the permissions an account holds. It holds under simultaneous
 *    changes: each change first locks the rows that grant either permission and their accounts (SELECT ... FOR
 *    UPDATE on MySQL and MariaDB, one query in id order; SQLite allows one writer at a time), and counts again after
 *    writing, inside the same transaction, before it commits. When a permission already has no active holder, the
 *    rule does not block unrelated changes (a Security Settings holder can grant it again).
 *  - Self-lockout: an administrator cannot deactivate or delete their own account or remove their own
 *    settings.security access. There is no emergency account and no bypass: another administrator makes the change.
 *  - Passwords (Phase 6E.3A): an administrator reset is "staff.password_reset" (by administrator), a staff member's
 *    own change is "staff.password_changed" (by self); account creation is "staff.created", permission changes are
 *    "permissions.updated". Phase 6E.3B: either one writes a new hash, which ends the account's other sessions
 *    (StaffSession); a reset ends all of them, a self-service change all but the one that made it.
 *  - Permission replacement is atomic: the old set is deleted and the new one inserted in one transaction, so a
 *    failure keeps the previous permissions.
 */
final class StaffAdministration
{
    public const SECURITY = 'settings.security';

    public const STAFF = 'settings.staff';

    /** Permissions that must keep an active holder, with the refusal for each (checked in this order). */
    private const PROTECTED = [
        self::SECURITY => StaffChangeRefused::LAST_SECURITY_ADMIN,
        self::STAFF    => StaffChangeRefused::LAST_STAFF_ADMIN,
    ];

    /** Tries per change when the database reports a lock conflict (deadlock, lock wait timeout, SQLite busy). */
    private const ATTEMPTS = 3;

    /** Account fields recorded with their values (no personal text). */
    private const AUDITED = ['username', 'title', 'is_active', 'restrict_today_report'];

    /** Account fields recorded only as changed. */
    private const CHANGED_ONLY = ['name', 'email'];

    public function create(StaffUser $actor, array $data): StaffUser
    {
        return DB::transaction(function () use ($actor, $data) {
            $user = StaffUser::query()->create([
                'name'                  => $data['name'],
                'username'              => $data['username'],
                'email'                 => $data['email'] ?? null,
                'title'                 => $data['title'] ?? null,
                'password'              => Hash::make($data['password']),
                'is_active'             => (bool) ($data['is_active'] ?? true),
                'restrict_today_report' => (bool) ($data['restrict_today_report'] ?? false),
            ]);
            $this->audit($actor, $user, 'staff.created', ['after' => $this->snapshot($user)]);

            return $user;
        }, self::ATTEMPTS);
    }

    /** $data holds the validated account fields; a non-empty 'password' is an administrator password reset. */
    public function update(StaffUser $actor, StaffUser $target, array $data): StaffUser
    {
        $deactivating = $target->is_active && ! $data['is_active'];
        if ($deactivating && (int) $actor->id === (int) $target->id) {
            $this->refuse($actor, $target, 'staff.deactivated', StaffChangeRefused::SELF_DEACTIVATE);
        }

        try {
            return DB::transaction(function () use ($actor, $target, $data) {
                $before = $this->holders();
                $user = StaffUser::query()->lockForUpdate()->findOrFail($target->id);
                $old = $this->current($user);
                $wasActive = (bool) $user->is_active;

                $user->fill([
                    'name'                  => $data['name'],
                    'username'              => $data['username'],
                    'email'                 => $data['email'] ?? null,
                    'title'                 => $data['title'] ?? null,
                    'is_active'             => (bool) $data['is_active'],
                    'restrict_today_report' => (bool) $data['restrict_today_report'],
                ]);
                $changed = $this->changes($old, $this->current($user));
                $reset = ! empty($data['password']);
                if ($reset) {
                    $user->password = Hash::make($data['password']);
                }
                $user->save();

                if ($wasActive && ! $user->is_active) {
                    $this->assertAdminRemains($before);
                }

                $fields = array_diff(array_keys($changed['before']), ['is_active']);
                if ($fields !== []) {
                    $this->audit($actor, $user, 'staff.updated', $this->only($changed, $fields));
                }
                if ($wasActive !== (bool) $user->is_active) {
                    $this->audit($actor, $user, $user->is_active ? 'staff.activated' : 'staff.deactivated', $this->only($changed, ['is_active']));
                }
                if ($reset) {
                    $this->audit($actor, $user, 'staff.password_reset', ['by' => 'administrator']);
                }

                return $user;
            }, self::ATTEMPTS);
        } catch (StaffChangeRefused $e) {
            $this->refuse($actor, $target, 'staff.deactivated', $e->reason);
        }
    }

    /**
     * Phase 6E.3A (D-RM05-2): a staff member changes their own password (Change Password). The new hash and its audit
     * row are written in one transaction. The row records who, when and "by self", never a password, a hash, a token
     * or a session id.
     *
     * Phase 6E.3B: the current password and the session's fingerprint ($credential, StaffSession::CREDENTIAL) are
     * checked under the account's row lock. Two simultaneous changes from two sessions of one account wait for each
     * other; the second finds the password already changed and is refused (STALE_SESSION), so it cannot overwrite
     * the first. A wrong current password changes nothing (WRONG_PASSWORD; not audited, as before).
     */
    public function changeOwnPassword(StaffUser $user, string $currentPassword, string $newPassword, string $credential): StaffUser
    {
        return DB::transaction(function () use ($user, $currentPassword, $newPassword, $credential) {
            $locked = StaffUser::query()->lockForUpdate()->findOrFail($user->id);
            if (! hash_equals(StaffSession::fingerprint($locked), $credential)) {
                throw new StaffChangeRefused(StaffChangeRefused::STALE_SESSION);
            }
            if (! Hash::check($currentPassword, (string) $locked->password)) {
                throw new StaffChangeRefused(StaffChangeRefused::WRONG_PASSWORD);
            }
            $locked->password = Hash::make($newPassword);
            $locked->save();
            $this->audit($locked, $locked, 'staff.password_changed', ['by' => 'self']);

            return $locked;
        }, self::ATTEMPTS);
    }

    public function delete(StaffUser $actor, StaffUser $target): void
    {
        if ((int) $actor->id === (int) $target->id) {
            $this->refuse($actor, $target, 'staff.deleted', StaffChangeRefused::SELF_DELETE);
        }

        $username = (string) $target->username;
        try {
            DB::transaction(function () use ($actor, $target) {
                $before = $this->holders();
                $user = StaffUser::query()->lockForUpdate()->findOrFail($target->id);
                $permissions = $user->permissions()->pluck('route_name')->sort()->values()->all();

                // Written first: once the account is gone, the log keeps its username (target_staff_user_id is nulled).
                $this->audit($actor, $user, 'staff.deleted', ['before' => $this->snapshot($user) + ['permissions' => $permissions]]);
                $user->permissions()->delete();
                $user->delete();

                $this->assertAdminRemains($before);
            }, self::ATTEMPTS);
        } catch (StaffChangeRefused $e) {
            $this->refuse($actor, $target, 'staff.deleted', $e->reason);
        } catch (QueryException $e) {
            // A stock count or another record that must keep its author refers to the account (restrict on delete,
            // SQLSTATE 23000). Any other database failure is not hidden.
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
            $this->refuse($actor, $target, 'staff.deleted', StaffChangeRefused::REFERENCED, ['username' => $username]);
        }
    }

    /**
     * Replace a staff member's permissions with $routes (already limited to valid permission names).
     *
     * @return array{added: list<string>, removed: list<string>}
     */
    public function replacePermissions(StaffUser $actor, StaffUser $target, array $routes): array
    {
        $routes = array_values(array_unique(array_map('strval', $routes)));
        sort($routes);

        try {
            return DB::transaction(function () use ($actor, $target, $routes) {
                $before = $this->holders();
                $user = StaffUser::query()->lockForUpdate()->findOrFail($target->id);
                $current = SecurityPermission::query()->where('staff_user_id', $user->id)->where('can_view', true)
                    ->lockForUpdate()->pluck('route_name')->map(fn ($r) => (string) $r)->sort()->values()->all();

                $added = array_values(array_diff($routes, $current));
                $removed = array_values(array_diff($current, $routes));
                if ($added === [] && $removed === []) {
                    return ['added' => [], 'removed' => []];
                }
                if (in_array(self::SECURITY, $removed, true) && (int) $actor->id === (int) $user->id) {
                    throw new StaffChangeRefused(StaffChangeRefused::SELF_SECURITY);
                }

                SecurityPermission::query()->where('staff_user_id', $user->id)->delete();
                foreach ($routes as $route) {
                    SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
                }

                $this->assertAdminRemains($before);
                $this->audit($actor, $user, 'permissions.updated', ['added' => $added, 'removed' => $removed, 'count' => count($routes)]);

                return ['added' => $added, 'removed' => $removed];
            }, self::ATTEMPTS);
        } catch (StaffChangeRefused $e) {
            $this->refuse($actor, $target, 'permissions.updated', $e->reason);
        }
    }

    /** Ids of the active accounts with settings.security (locked as holders() locks them). @return list<int> */
    public function securityAdmins(): array
    {
        return $this->holders()[self::SECURITY];
    }

    /** Ids of the active accounts with settings.staff (locked as holders() locks them). @return list<int> */
    public function staffAdmins(): array
    {
        return $this->holders()[self::STAFF];
    }

    /**
     * The active holders of each protected permission, read with row locks (MySQL, MariaDB) so that simultaneous
     * changes to those accounts wait for each other. One query per table, in id order, so two changes always take
     * the locks in the same order.
     *
     * @return array<string, list<int>> permission => active account ids
     */
    public function holders(): array
    {
        $rows = SecurityPermission::query()->whereIn('route_name', array_keys(self::PROTECTED))->where('can_view', true)
            ->orderBy('id')->lockForUpdate()->get(['staff_user_id', 'route_name']);
        $active = $rows->isEmpty() ? [] : StaffUser::query()->whereIn('id', $rows->pluck('staff_user_id')->unique()->all())
            ->where('is_active', true)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $out = [];
        foreach (array_keys(self::PROTECTED) as $permission) {
            $ids = $rows->where('route_name', $permission)->pluck('staff_user_id')->map(fn ($id) => (int) $id)->all();
            $out[$permission] = array_values(array_intersect($active, $ids));
        }

        return $out;
    }

    /** Refuse (and roll back) when the change took the last active holder of a protected permission away. */
    private function assertAdminRemains(array $before): void
    {
        $after = $this->holders();
        foreach (self::PROTECTED as $permission => $reason) {
            if (($before[$permission] ?? []) !== [] && $after[$permission] === []) {
                throw new StaffChangeRefused($reason);
            }
        }
    }

    /** Record the refusal (outside the rolled-back transaction) and throw it to the caller. */
    private function refuse(StaffUser $actor, StaffUser $target, string $action, string $reason, array $extra = []): never
    {
        $this->audit($actor, StaffUser::query()->find($target->id), $action . '.refused', ['outcome' => 'refused', 'reason' => $reason] + $extra);

        throw new StaffChangeRefused($reason);
    }

    private function audit(StaffUser $actor, ?StaffUser $target, string $action, array $detail): void
    {
        StaffAuditLog::query()->create([
            'actor_staff_user_id'  => $actor->id,
            'target_staff_user_id' => $target?->id,
            'action'               => $action,
            'description'          => json_encode(array_merge(['outcome' => 'done'], $detail) + ($target ? ['target' => (string) $target->username] : []),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ]);
    }

    /** The account as the audit may show it: identifiers and switches with values, personal text as "set" or "not set". */
    private function snapshot(StaffUser $user): array
    {
        $out = $this->audited($user);
        foreach (self::CHANGED_ONLY as $field) {
            $out[$field] = trim((string) $user->getAttribute($field)) === '' ? 'not set' : 'set';
        }

        return $out;
    }

    /** All compared fields with their values: held in memory to find changes, never written as such. */
    private function current(StaffUser $user): array
    {
        $out = $this->audited($user);
        foreach (self::CHANGED_ONLY as $field) {
            $out[$field] = $user->getAttribute($field) === null ? null : (string) $user->getAttribute($field);
        }

        return $out;
    }

    private function audited(StaffUser $user): array
    {
        $out = [];
        foreach (self::AUDITED as $field) {
            $value = $user->getAttribute($field);
            $out[$field] = in_array($field, ['is_active', 'restrict_today_report'], true) ? (bool) $value : ($value === null ? null : (string) $value);
        }

        return $out;
    }

    /** @return array{before: array, after: array} the fields that differ; personal text shown as "changed" */
    private function changes(array $old, array $new): array
    {
        $before = $after = [];
        foreach ($new as $field => $value) {
            if (($old[$field] ?? null) === $value) {
                continue;
            }
            $hidden = in_array($field, self::CHANGED_ONLY, true);
            $before[$field] = $hidden ? 'changed' : ($old[$field] ?? null);
            $after[$field] = $hidden ? 'changed' : $value;
        }

        return ['before' => $before, 'after' => $after];
    }

    private function only(array $changed, array $fields): array
    {
        $keep = array_flip($fields);

        return ['before' => array_intersect_key($changed['before'], $keep), 'after' => array_intersect_key($changed['after'], $keep)];
    }
}
