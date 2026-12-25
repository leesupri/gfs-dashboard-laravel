<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffChangeRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.3 RM-05: staff and permission changes are audited (actor, target, time, action, safe before/after,
 * outcome; never a password, hash, session or token), never leave the portal without an active account holding
 * Security Settings access, never lock the acting administrator out, and replace a permission set atomically.
 * Synthetic accounts in an in-memory database only. Simultaneous changes from separate processes are checked by
 * the harness in docs/portal-quality-audit/21-staff-permission-safeguards.md.
 */
class StaffPermissionSafeguardsTest extends TestCase
{
    use IsolatedReportDatabases;

    private const PASSWORD = 'synthetic-pass-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
    }

    private function staff(string $username, array $routes = [], bool $active = true): StaffUser
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic ' . $username, 'username' => $username, 'email' => $username . '@example.test',
            'password' => Hash::make(self::PASSWORD), 'is_active' => $active]);
        foreach ($routes as $route) {
            SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user;
    }

    private function as(StaffUser $actor)
    {
        return $this->withSession(['staff_user_id' => $actor->id]);
    }

    private function updateStaff(StaffUser $actor, StaffUser $target, array $changes = []): TestResponse
    {
        return $this->as($actor)->put(route('settings.staff.update', $target), $changes + [
            'name' => $target->name, 'username' => $target->username, 'email' => $target->email, 'title' => $target->title,
            'is_active' => $target->is_active ? '1' : '0', 'restrict_today_report' => $target->restrict_today_report ? '1' : '0',
        ]);
    }

    private function setPermissions(StaffUser $actor, StaffUser $target, array $routes): TestResponse
    {
        return $this->as($actor)->put(route('settings.security.update', $target), ['routes' => $routes]);
    }

    /** The validated field set StaffAdministration::update() receives from the staff form. */
    private function fields(StaffUser $user, array $changes): array
    {
        $user = $user->fresh();

        return $changes + ['name' => $user->name, 'username' => $user->username, 'email' => $user->email, 'title' => $user->title,
            'is_active' => (bool) $user->is_active, 'restrict_today_report' => (bool) $user->restrict_today_report];
    }

    private function routes(StaffUser $user): array
    {
        return SecurityPermission::query()->where('staff_user_id', $user->id)->orderBy('route_name')->pluck('route_name')->all();
    }

    /** @return array<string, mixed> the decoded description of the latest audit row with this action */
    private function audit(string $action): array
    {
        $row = StaffAuditLog::query()->where('action', $action)->latest('id')->first();
        $this->assertNotNull($row, "audit row $action");

        return ['row' => $row] + (array) json_decode((string) $row->description, true);
    }

    private function assertNoSecretsInAudit(): void
    {
        $all = StaffAuditLog::query()->get()->map(fn ($r) => $r->action . ' ' . $r->description)->implode("\n");
        foreach ([self::PASSWORD, '$2y$', 'password_hash', 'remember_token', 'api_token', session()->getId(), '@example.test'] as $never) {
            $this->assertStringNotContainsString($never, $all);
        }
    }

    // ── Audit history ────────────────────────────────────────────────────────────

    public function test_creating_staff_is_audited_without_the_password(): void
    {
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);

        $this->as($admin)->post(route('settings.staff.store'), [
            'name' => 'New Person', 'username' => 'newperson', 'email' => 'new@example.test', 'title' => 'Cook',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'is_active' => '1',
        ])->assertRedirect(route('settings.staff'));

        $a = $this->audit('staff.created');
        $this->assertSame($admin->id, $a['row']->actor_staff_user_id);
        $this->assertSame(StaffUser::query()->where('username', 'newperson')->value('id'), $a['row']->target_staff_user_id);
        $this->assertNotNull($a['row']->created_at);
        $this->assertSame('done', $a['outcome']);
        $this->assertSame(['username' => 'newperson', 'title' => 'Cook', 'is_active' => true, 'restrict_today_report' => false, 'name' => 'set', 'email' => 'set'], $a['after']);
        $this->assertNoSecretsInAudit();
    }

    public function test_updates_record_safe_before_and_after_and_personal_text_only_as_changed(): void
    {
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $cook = $this->staff('cook');

        $this->updateStaff($admin, $cook, ['name' => 'Renamed Person', 'email' => 'other@example.test', 'username' => 'cook2', 'title' => 'Head Cook'])
            ->assertRedirect(route('settings.staff'));

        $a = $this->audit('staff.updated');
        $this->assertSame(['username' => 'cook', 'title' => null, 'name' => 'changed', 'email' => 'changed'], $a['before']);
        $this->assertSame(['username' => 'cook2', 'title' => 'Head Cook', 'name' => 'changed', 'email' => 'changed'], $a['after']);
        $this->assertStringNotContainsString('Renamed Person', $a['row']->description);
        $this->assertSame(0, StaffAuditLog::query()->where('action', 'staff.deactivated')->count(), 'no status change, no status row');
        $this->assertNoSecretsInAudit();
    }

    public function test_activation_deactivation_and_password_reset_are_audited(): void
    {
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $cook = $this->staff('cook');

        $this->updateStaff($admin, $cook, ['is_active' => '0']);
        $this->assertSame(['is_active' => true], $this->audit('staff.deactivated')['before']);
        $this->updateStaff($admin, $cook->fresh(), ['is_active' => '1']);
        $this->assertSame(['is_active' => true], $this->audit('staff.activated')['after']);

        $this->updateStaff($admin, $cook->fresh(), ['password' => 'another-pass-2', 'password_confirmation' => 'another-pass-2']);
        $reset = $this->audit('staff.password_reset');
        $this->assertSame($cook->id, $reset['row']->target_staff_user_id);
        $this->assertTrue(Hash::check('another-pass-2', $cook->fresh()->password));
        $this->assertStringNotContainsString('another-pass-2', StaffAuditLog::query()->pluck('description')->implode(' '));
        $this->assertNoSecretsInAudit();
    }

    public function test_deleting_staff_is_audited_with_the_username_after_the_account_is_gone(): void
    {
        DB::connection('mysql')->statement('PRAGMA foreign_keys = ON');   // as on MySQL: the log's target is nulled
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $cook = $this->staff('cook', ['dashboard', 'stock.counts.index']);

        $this->as($admin)->delete(route('settings.staff.destroy', $cook))->assertRedirect(route('settings.staff'))->assertSessionHas('success');

        $this->assertNull(StaffUser::query()->find($cook->id));
        $this->assertSame([], $this->routes($cook));
        $a = $this->audit('staff.deleted');
        $this->assertNull($a['row']->target_staff_user_id, 'the account row is gone; the log keeps its username');
        $this->assertSame('cook', $a['target']);
        $this->assertSame(['dashboard', 'stock.counts.index'], $a['before']['permissions']);
    }

    public function test_permission_changes_record_what_was_added_and_removed(): void
    {
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $cook = $this->staff('cook', ['dashboard', 'sales.index']);

        $this->setPermissions($admin, $cook, ['dashboard', 'stock.counts.index', 'not.a.permission'])->assertSessionHas('success', 'Security permissions updated successfully.');

        $this->assertSame(['dashboard', 'stock.counts.index'], $this->routes($cook));
        $a = $this->audit('permissions.updated');
        $this->assertSame(['stock.counts.index'], $a['added']);
        $this->assertSame(['sales.index'], $a['removed']);
        $this->assertSame($admin->id, $a['row']->actor_staff_user_id);
        $this->assertSame($cook->id, $a['row']->target_staff_user_id);

        $this->setPermissions($admin, $cook, ['stock.counts.index', 'dashboard'])->assertSessionHas('success', 'No permission changes to save.');
        $this->assertSame(1, StaffAuditLog::query()->where('action', 'permissions.updated')->count());
    }

    // ── Last security administrator ──────────────────────────────────────────────

    public function test_the_last_security_administrator_cannot_be_deactivated(): void
    {
        $only = $this->staff('only', ['settings.security']);
        $manager = $this->staff('manager', ['settings.staff']);

        $this->updateStaff($manager, $only, ['is_active' => '0'])->assertSessionHas('error', 'At least one active account must keep Security Settings access. Give that access to another active account first.');

        $this->assertTrue($only->fresh()->is_active);
        $refused = $this->audit('staff.deactivated.refused');
        $this->assertSame('refused', $refused['outcome']);
        $this->assertSame(StaffChangeRefused::LAST_SECURITY_ADMIN, $refused['reason']);
        $this->assertSame(0, StaffAuditLog::query()->where('action', 'staff.deactivated')->count(), 'the rolled-back change left no "done" row');
    }

    public function test_inactive_holders_do_not_count_and_a_sequence_of_changes_stops_at_the_last_one(): void
    {
        $a = $this->staff('a', ['settings.security']);
        $b = $this->staff('b', ['settings.security']);
        $this->staff('dormant', ['settings.security'], false);
        $manager = $this->staff('manager', ['settings.staff']);

        $this->updateStaff($manager, $a, ['is_active' => '0'])->assertSessionHas('success');
        $this->updateStaff($manager, $b, ['is_active' => '0'])->assertSessionHas('error');

        $this->assertFalse($a->fresh()->is_active);
        $this->assertTrue($b->fresh()->is_active);
    }

    public function test_the_last_security_administrator_cannot_be_deleted(): void
    {
        $only = $this->staff('only', ['settings.security']);
        $manager = $this->staff('manager', ['settings.staff']);

        $this->as($manager)->delete(route('settings.staff.destroy', $only))->assertSessionHas('error');

        $this->assertNotNull($only->fresh());
        $this->assertSame(['settings.security'], $this->routes($only), 'its permissions are back too');
        $this->assertSame(0, StaffAuditLog::query()->where('action', 'staff.deleted')->count());
        $this->assertSame(1, StaffAuditLog::query()->where('action', 'staff.deleted.refused')->count());
    }

    public function test_removing_the_final_permission_or_replacing_it_with_a_preset_is_refused(): void
    {
        $only = $this->staff('only', ['settings.security', 'dashboard']);
        $actor = $this->staff('script');   // a direct caller of the service (no web route lets a non-holder do this)
        $service = app(StaffAdministration::class);

        foreach ([['dashboard'], ['dashboard', 'sales.index', 'stock.counts.index'], []] as $preset) {
            try {
                $service->replacePermissions($actor, $only, $preset);
                $this->fail('expected a refusal');
            } catch (StaffChangeRefused $e) {
                $this->assertSame(StaffChangeRefused::LAST_SECURITY_ADMIN, $e->reason);
            }
            $this->assertSame(['dashboard', 'settings.security'], $this->routes($only));
        }
        $this->assertSame(0, StaffAuditLog::query()->where('action', 'permissions.updated')->count());
        $this->assertSame(3, StaffAuditLog::query()->where('action', 'permissions.updated.refused')->count());
    }

    public function test_another_holder_can_take_the_permission_away_while_one_remains(): void
    {
        $a = $this->staff('a', ['settings.security']);
        $b = $this->staff('b', ['settings.security', 'dashboard']);

        $this->setPermissions($a, $b, ['dashboard'])->assertSessionHas('success');
        $this->assertSame(['dashboard'], $this->routes($b));
    }

    public function test_the_rule_does_not_block_unrelated_changes_when_no_holder_exists(): void
    {
        $manager = $this->staff('manager', ['settings.staff']);
        $cook = $this->staff('cook');

        $this->updateStaff($manager, $cook, ['is_active' => '0'])->assertSessionHas('success');
        $this->assertSame([], app(StaffAdministration::class)->securityAdmins());
    }

    // ── Self-lockout ─────────────────────────────────────────────────────────────

    public function test_an_administrator_cannot_lock_themselves_out(): void
    {
        $me = $this->staff('me', ['settings.staff', 'settings.security', 'dashboard']);
        $this->staff('other', ['settings.security']);

        $this->updateStaff($me, $me, ['is_active' => '0'])->assertSessionHas('error', 'You cannot deactivate your own account. Ask another administrator.');
        $this->assertTrue($me->fresh()->is_active);

        $this->as($me)->delete(route('settings.staff.destroy', $me))->assertSessionHas('error', 'You cannot delete your own account.');
        $this->assertNotNull($me->fresh());

        $this->setPermissions($me, $me, ['settings.staff', 'dashboard'])->assertSessionHas('error', 'You cannot remove your own Security Settings access. Ask another administrator.');
        $this->assertSame(['dashboard', 'settings.security', 'settings.staff'], $this->routes($me));

        // Other changes to their own account and permissions still work.
        $this->setPermissions($me, $me, ['settings.staff', 'settings.security'])->assertSessionHas('success');
        $this->updateStaff($me, $me->fresh(), ['title' => 'Owner'])->assertSessionHas('success');
        $this->assertSame(3, StaffAuditLog::query()->where('action', 'like', '%.refused')->count());
    }

    // ── Atomic replacement ───────────────────────────────────────────────────────

    public function test_a_failed_replacement_keeps_the_previous_permissions_and_writes_no_audit(): void
    {
        $admin = $this->staff('admin', ['settings.security']);
        $cook = $this->staff('cook', ['dashboard', 'sales.index']);
        $n = 0;
        SecurityPermission::creating(function () use (&$n) {
            if (++$n === 2) {
                throw new \RuntimeException('database went away');
            }
        });

        try {
            app(StaffAdministration::class)->replacePermissions($admin, $cook, ['dashboard', 'stock.counts.index', 'reports.productionDetail']);
            $this->fail('expected the failure to surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('database went away', $e->getMessage());
        }

        $this->assertSame(['dashboard', 'sales.index'], $this->routes($cook));
        $this->assertSame(0, StaffAuditLog::query()->where('action', 'like', 'permissions.%')->count());
    }

    public function test_an_account_that_records_must_keep_is_not_deleted_and_the_reason_is_given(): void
    {
        DB::connection('mysql')->statement('PRAGMA foreign_keys = ON');
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $counter = $this->staff('counter', ['stock.counts.index']);
        DB::connection('mysql')->table('stock_counts')->insert(['warehouse_id' => 1, 'warehouse_name' => 'Synthetic', 'count_date' => '2026-12-01',
            'created_by' => $counter->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->as($admin)->delete(route('settings.staff.destroy', $counter))
            ->assertSessionHas('error', 'This account cannot be deleted because other records refer to it. Deactivate it instead.');

        $this->assertNotNull($counter->fresh());
        $this->assertSame(['stock.counts.index'], $this->routes($counter));
        $this->assertSame(StaffChangeRefused::REFERENCED, $this->audit('staff.deleted.refused')['reason']);
    }

    // ── Phase 6E.3A D-RM05-1: last staff administrator ──────────────────────────

    public function test_the_only_staff_settings_holder_cannot_lose_it_through_security_settings(): void
    {
        $security = $this->staff('security', ['settings.security']);
        $manager = $this->staff('manager', ['settings.staff', 'dashboard']);

        $this->setPermissions($security, $manager, ['dashboard'])
            ->assertSessionHas('error', 'At least one active account must keep Staff Settings access. Give that access to another active account first.');

        $this->assertSame(['dashboard', 'settings.staff'], $this->routes($manager));
        $refused = $this->audit('permissions.updated.refused');
        $this->assertSame(StaffChangeRefused::LAST_STAFF_ADMIN, $refused['reason']);
        $this->assertSame(0, StaffAuditLog::query()->where('action', 'permissions.updated')->count());
    }

    public function test_the_last_staff_administrator_is_protected_from_deactivation_deletion_and_presets(): void
    {
        $only = $this->staff('only', ['settings.staff', 'dashboard']);
        $this->staff('security', ['settings.security']);
        $actor = $this->staff('script');   // a direct caller of the service: the web routes already stop non-holders
        $service = app(StaffAdministration::class);

        $attempts = [
            'deactivate' => fn () => $service->update($actor, $only->fresh(), $this->fields($only, ['is_active' => false])),
            'delete'     => fn () => $service->delete($actor, $only->fresh()),
            'preset'     => fn () => $service->replacePermissions($actor, $only->fresh(), ['dashboard', 'sales.index']),
            'remove all' => fn () => $service->replacePermissions($actor, $only->fresh(), []),
        ];
        foreach ($attempts as $what => $attempt) {
            try {
                $attempt();
                $this->fail("$what: expected a refusal");
            } catch (StaffChangeRefused $e) {
                $this->assertSame(StaffChangeRefused::LAST_STAFF_ADMIN, $e->reason, $what);
            }
            $this->assertTrue($only->fresh()->is_active, $what);
            $this->assertSame(['dashboard', 'settings.staff'], $this->routes($only), $what);
        }
        $this->assertSame(0, StaffAuditLog::query()->where('action', 'not like', '%.refused')->count(), 'no "done" row for a refused change');
        $this->assertSame(4, StaffAuditLog::query()->where('action', 'like', '%.refused')->count());
    }

    public function test_staff_and_security_management_can_be_held_by_different_people(): void
    {
        $security = $this->staff('security', ['settings.security']);
        $manager = $this->staff('manager', ['settings.staff']);
        $cook = $this->staff('cook', ['dashboard']);

        // Each administrator does their own job ...
        $this->updateStaff($manager, $cook, ['title' => 'Cook'])->assertSessionHas('success');
        $this->setPermissions($security, $cook, ['dashboard', 'sales.index'])->assertSessionHas('success');
        // ... neither is forced to hold the other's permission, and neither can remove the other's sole access.
        $this->setPermissions($security, $manager, [])->assertSessionHas('error');
        $this->assertSame(['settings.staff'], $this->routes($manager));
        try {
            app(StaffAdministration::class)->update($manager, $security->fresh(), $this->fields($security, ['is_active' => false]));
            $this->fail('expected a refusal');
        } catch (StaffChangeRefused $e) {
            $this->assertSame(StaffChangeRefused::LAST_SECURITY_ADMIN, $e->reason);
        }
        $this->assertTrue($security->fresh()->is_active);

        // A handover works: give the access to someone else first, then take it away.
        $this->setPermissions($security, $cook, ['dashboard', 'sales.index', 'settings.staff'])->assertSessionHas('success');
        $this->setPermissions($security, $manager, [])->assertSessionHas('success');
        $this->assertSame([], $this->routes($manager));
        $this->assertSame([$cook->id], app(StaffAdministration::class)->staffAdmins());
    }

    public function test_inactive_staff_settings_holders_do_not_count(): void
    {
        $only = $this->staff('only', ['settings.staff']);
        $this->staff('dormant', ['settings.staff'], false);
        $security = $this->staff('security', ['settings.security']);

        $this->assertSame([$only->id], app(StaffAdministration::class)->staffAdmins());
        $this->setPermissions($security, $only, [])->assertSessionHas('error');
        $this->assertSame(['settings.staff'], $this->routes($only));
    }

    public function test_a_failure_part_way_through_a_deactivation_leaves_the_account_as_it_was(): void
    {
        $manager = $this->staff('manager', ['settings.staff', 'settings.security']);
        $cook = $this->staff('cook', ['settings.staff']);
        StaffAuditLog::creating(function () {
            throw new \RuntimeException('audit table unavailable');
        });

        try {
            app(StaffAdministration::class)->update($manager, $cook->fresh(), $this->fields($cook, ['is_active' => false]));
            $this->fail('expected the failure to surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('audit table unavailable', $e->getMessage());
        }

        $this->assertTrue($cook->fresh()->is_active, 'no change without its audit row');
        $this->assertSame(['settings.staff'], $this->routes($cook));
    }

    public function test_no_account_is_exempt_from_the_rules(): void
    {
        // There is no super-administrator: holding every permission gives no way round the last-holder rules.
        $everything = $this->staff('everything', ['settings.staff', 'settings.security', 'dashboard', 'sales.index', 'settings.pageLog']);
        $actor = $this->staff('script');

        try {
            app(StaffAdministration::class)->update($actor, $everything->fresh(), $this->fields($everything, ['is_active' => false]));
            $this->fail('expected a refusal');
        } catch (StaffChangeRefused $e) {
            $this->assertContains($e->reason, [StaffChangeRefused::LAST_SECURITY_ADMIN, StaffChangeRefused::LAST_STAFF_ADMIN]);
        }
        $source = file_get_contents(app_path('Services/Staff/StaffAdministration.php'));
        $this->assertDoesNotMatchRegularExpression("/username\S*\s*(===|==|!==|!=)\s*['\"]|where\(\s*'username'\s*,\s*'/", $source, 'no username is special-cased');
        $this->assertDoesNotMatchRegularExpression('/->id\s*===?\s*\d+/', $source, 'no staff id is special-cased');
    }

    // ── Phase 6E.3A D-RM05-2: self-service password change ─────────────────────

    private function changeOwnPassword(StaffUser $user, string $current, string $new): TestResponse
    {
        return $this->as($user)->post(route('settings.changePassword.update'), [
            'current_password' => $current, 'password' => $new, 'password_confirmation' => $new,
        ]);
    }

    public function test_a_self_service_password_change_is_audited_without_any_password_data(): void
    {
        $cook = $this->staff('cook', ['dashboard']);
        $oldHash = $cook->password;

        $this->changeOwnPassword($cook, self::PASSWORD, 'brand-new-pass-3')
            ->assertRedirect(route('settings.changePassword'))->assertSessionHas('success', 'Password changed. Other devices signed in to this account have been signed out.');

        $this->assertTrue(Hash::check('brand-new-pass-3', $cook->fresh()->password));
        $a = $this->audit('staff.password_changed');
        $this->assertSame($cook->id, $a['row']->actor_staff_user_id, 'actor: the account holder');
        $this->assertSame($cook->id, $a['row']->target_staff_user_id, 'target: the same account');
        $this->assertNotNull($a['row']->created_at);
        $this->assertSame(['outcome' => 'done', 'by' => 'self', 'target' => 'cook'], array_diff_key($a, ['row' => 1]));

        $all = StaffAuditLog::query()->get()->map(fn ($r) => $r->action . ' ' . $r->description)->implode("\n");
        foreach (['brand-new-pass-3', self::PASSWORD, $oldHash, (string) $cook->fresh()->password, '$2y$', 'current_password', 'token'] as $never) {
            $this->assertStringNotContainsString($never, $all);
        }
        $this->assertNoSecretsInAudit();
    }

    public function test_a_wrong_current_password_changes_nothing_and_writes_no_audit(): void
    {
        $cook = $this->staff('cook');

        $this->changeOwnPassword($cook, 'not-the-password', 'brand-new-pass-3')->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check(self::PASSWORD, $cook->fresh()->password));
        $this->assertSame(0, StaffAuditLog::query()->count());
    }

    public function test_self_service_changes_admin_resets_creation_and_permission_changes_are_told_apart(): void
    {
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $cook = $this->staff('cook');

        $this->changeOwnPassword($cook, self::PASSWORD, 'brand-new-pass-3');
        $this->updateStaff($admin, $cook->fresh(), ['password' => 'reset-pass-4', 'password_confirmation' => 'reset-pass-4']);
        $this->setPermissions($admin, $cook, ['dashboard']);

        $self = $this->audit('staff.password_changed');
        $reset = $this->audit('staff.password_reset');
        $this->assertSame('self', $self['by']);
        $this->assertSame('administrator', $reset['by']);
        $this->assertSame($admin->id, $reset['row']->actor_staff_user_id);
        $this->assertSame(['staff.password_changed', 'staff.password_reset', 'permissions.updated'],
            StaffAuditLog::query()->orderBy('id')->pluck('action')->all());
    }

    public function test_a_password_change_whose_audit_row_fails_is_not_saved(): void
    {
        $cook = $this->staff('cook');
        StaffAuditLog::creating(function () {
            throw new \RuntimeException('audit table unavailable');
        });

        $this->withoutExceptionHandling();
        try {
            $this->changeOwnPassword($cook, self::PASSWORD, 'brand-new-pass-3');
            $this->fail('expected the failure to surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('audit table unavailable', $e->getMessage());
        }

        $this->assertTrue(Hash::check(self::PASSWORD, $cook->fresh()->password), 'the old password still works');
        $this->assertSame(0, StaffAuditLog::query()->count());
    }

    // ── Permissions on the pages themselves ──────────────────────────────────────

    public function test_the_settings_pages_still_need_their_permissions(): void
    {
        $cook = $this->staff('cook', ['dashboard']);
        $target = $this->staff('target');

        $this->setPermissions($cook, $target, ['settings.security'])->assertForbidden();
        $this->updateStaff($cook, $target, ['is_active' => '0'])->assertForbidden();
        $this->as($cook)->delete(route('settings.staff.destroy', $target))->assertForbidden();
        $this->assertSame([], $this->routes($target));
        $this->assertTrue($target->fresh()->is_active);
        $this->assertSame(0, StaffAuditLog::query()->count());
    }
}
