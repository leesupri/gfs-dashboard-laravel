<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Staff\AuditHistory;
use App\Services\Staff\StaffAdministration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.3A (D-RM05-3): Settings, Audit History. Read-only view of staff_audit_logs, opened with the Security
 * Settings permission. Shows safe values only: no password, hash, token, email address or raw stored JSON.
 * Synthetic accounts in an in-memory database only.
 */
class AuditHistoryTest extends TestCase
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
        $user = StaffUser::query()->create(['name' => 'Synthetic ' . ucfirst($username), 'username' => $username, 'email' => $username . '@example.test',
            'password' => Hash::make(self::PASSWORD), 'is_active' => $active]);
        foreach ($routes as $route) {
            SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user;
    }

    private function history(StaffUser $viewer, array $query = []): TestResponse
    {
        return $this->withSession(['staff_user_id' => $viewer->id])->get(route('settings.auditHistory', $query));
    }

    private function plainRow(string $action, string $text, ?StaffUser $actor = null, ?string $at = null): void
    {
        DB::connection('mysql')->table('staff_audit_logs')->insert(['actor_staff_user_id' => $actor?->id, 'target_staff_user_id' => null,
            'action' => $action, 'description' => $text, 'created_at' => $at ?? now(), 'updated_at' => $at ?? now()]);
    }

    /** Some real history, written by the same service the settings pages use. */
    private function someHistory(StaffUser $admin): StaffUser
    {
        $service = app(StaffAdministration::class);
        $cook = $service->create($admin, ['name' => 'Synthetic Cook', 'username' => 'cook', 'email' => 'cook@example.test', 'title' => 'Cook',
            'password' => 'cook-pass-2', 'is_active' => true, 'restrict_today_report' => false]);
        $service->replacePermissions($admin, $cook, ['dashboard', 'sales.index']);
        $service->update($admin, $cook->fresh(), ['name' => 'Renamed Cook', 'username' => 'cook', 'email' => 'cook2@example.test', 'title' => 'Head Cook',
            'is_active' => true, 'restrict_today_report' => false, 'password' => 'reset-pass-3']);
        $cook = $cook->fresh();
        $service->changeOwnPassword($cook, 'reset-pass-3', 'own-pass-4', \App\Services\Auth\StaffSession::fingerprint($cook));

        return $cook;
    }

    // ── Access ───────────────────────────────────────────────────────────────────

    public function test_it_opens_with_the_security_settings_permission_only(): void
    {
        $security = $this->staff('security', ['settings.security']);
        $manager = $this->staff('manager', ['settings.staff', 'settings.pageLog']);
        $cook = $this->staff('cook', ['dashboard']);

        $this->history($security)->assertOk()->assertSee('Audit History');
        $this->history($manager)->assertForbidden();
        $this->history($cook)->assertForbidden();
        $this->assertFalse($this->history($cook)->isRedirect(), 'refused, not bounced to a page that could show it');
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in(): void
    {
        $this->get(route('settings.auditHistory'))->assertRedirect(route('login'));
    }

    public function test_an_inactive_account_cannot_open_it(): void
    {
        $dormant = $this->staff('dormant', ['settings.security'], false);
        $this->history($dormant)->assertRedirect(route('login'));
    }

    public function test_it_offers_no_way_to_change_delete_or_export_entries(): void
    {
        $methods = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'settings/audit-history')) {
                $methods = array_merge($methods, $route->methods());
            }
        }
        sort($methods);
        $this->assertSame(['GET', 'HEAD'], $methods);

        $security = $this->staff('security', ['settings.security']);
        $this->withSession(['staff_user_id' => $security->id])->post('/settings/audit-history')->assertStatus(405);
        $this->withSession(['staff_user_id' => $security->id])->delete('/settings/audit-history')->assertStatus(405);
        $html = $this->history($security)->getContent();
        $welcome = $this->withSession(['staff_user_id' => $security->id])->get(route('welcome'))->getContent();
        $this->assertStringNotContainsString('Export', $html);
        $this->assertSame(substr_count(strtolower($welcome), 'method="post"'), substr_count(strtolower($html), 'method="post"'),
            'no POST form beyond those every page has (sign-out in the header)');
    }

    // ── What is shown ────────────────────────────────────────────────────────────

    public function test_entries_show_who_what_and_safe_before_and_after_values(): void
    {
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $this->someHistory($admin);

        $html = $this->history($admin)->assertOk()->getContent();

        foreach (['Account created', 'Permissions changed', 'Account details changed', 'Password reset by an administrator',
            'Password changed by the account holder', 'Synthetic Admin (admin)', 'Renamed Cook (cook)', 'Permissions added', 'dashboard, sales.index',
            'Changed (value not recorded)', 'Cook → Head Cook', 'The account holder', 'An administrator'] as $seen) {
            $this->assertStringContainsString(e($seen), $html, $seen);
        }
    }

    public function test_no_password_hash_token_email_or_raw_record_reaches_the_page(): void
    {
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $cook = $this->someHistory($admin);
        $this->plainRow('menu_cost_alert.recipients', 'Recipients changed to owner@example.test, chef@example.test', $admin);
        $this->plainRow('report_cache.clear', 'Cleared with key ' . str_repeat('aB3', 16), $admin);

        $html = $this->history($admin)->getContent();

        foreach (['cook-pass-2', 'reset-pass-3', 'own-pass-4', self::PASSWORD, '$2y$', (string) $cook->fresh()->password,
            '@example.test', str_repeat('aB3', 16), '"outcome":"done"', '&quot;outcome&quot;:', '"by":"self"', 'remember_token', 'api_token'] as $i => $never) {
            $this->assertStringNotContainsString($never, $html, "forbidden value #$i");
        }
        $this->assertStringContainsString('Recipients changed to [email hidden], [email hidden]', $html);
        $this->assertStringContainsString('Cleared with key [hidden]', $html);
    }

    public function test_refused_attempts_are_shown_with_their_reason(): void
    {
        $security = $this->staff('security', ['settings.security']);
        $manager = $this->staff('manager', ['settings.staff']);
        $this->withSession(['staff_user_id' => $security->id])->put(route('settings.security.update', $manager), ['routes' => []]);

        $html = $this->history($security)->getContent();
        $this->assertStringContainsString('Refused', $html);
        $this->assertStringContainsString('At least one active account must keep Staff Settings access.', $html);
    }

    public function test_a_deleted_account_and_a_console_action_are_labelled(): void
    {
        DB::connection('mysql')->statement('PRAGMA foreign_keys = ON');
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $gone = $this->staff('gone');
        app(StaffAdministration::class)->delete($admin, $gone);
        $this->plainRow('report_cache.prune', 'Pruned 3 entries');   // no actor: a scheduled or console action

        $html = $this->history($admin)->getContent();
        $this->assertStringContainsString('Account deleted', $html);
        $this->assertStringContainsString('gone', $html);
        $this->assertStringContainsString('Pruned 3 entries', $html);
    }

    // ── Filters ──────────────────────────────────────────────────────────────────

    public function test_filters_narrow_the_entries(): void
    {
        $admin = $this->staff('admin', ['settings.staff', 'settings.security']);
        $other = $this->staff('other', ['settings.security']);
        $cook = $this->someHistory($admin);
        app(StaffAdministration::class)->replacePermissions($other, $cook->fresh(), ['dashboard']);
        $this->plainRow('stock_count.approve', 'Approved stock count 7', $admin);
        $history = app(AuditHistory::class);
        $count = fn (array $f) => count($history->search($history->filters(request()->duplicate($f)))->items());

        // someHistory writes five rows: created, permissions.updated, updated + password_reset, password_changed.
        $this->assertSame(7, $count([]));
        $this->assertSame(1, $count(['actor' => $other->id]));
        $this->assertSame(6, $count(['target' => $cook->id]));
        $this->assertSame(2, $count(['event' => 'permissions.updated']));
        $this->assertSame(1, $count(['module' => 'stock']));
        $this->assertSame(4, $count(['module' => 'staff']));
        $this->assertSame(7, $count(['outcome' => 'done']));
        $this->assertSame(0, $count(['outcome' => 'refused']));
        $this->assertSame(1, $count(['q' => 'stock count 7']));
        $this->assertSame(1, $count(['q' => 'Synthetic Other']), 'found by the name of who made the change');
    }

    public function test_the_date_range_is_inclusive_and_defaults_to_the_last_seven_days(): void
    {
        $admin = $this->staff('admin', ['settings.security']);
        $this->plainRow('report_cache.clear', 'Old entry', $admin, now()->subDays(30)->toDateTimeString());
        $this->plainRow('report_cache.clear', 'Recent entry', $admin, now()->subDays(2)->toDateTimeString());

        $html = $this->history($admin)->getContent();
        $this->assertStringContainsString('Recent entry', $html);
        $this->assertStringNotContainsString('Old entry', $html);

        $day = now()->subDays(30)->toDateString();
        $html = $this->history($admin, ['from' => $day, 'to' => $day])->getContent();
        $this->assertStringContainsString('Old entry', $html);
        $this->assertStringNotContainsString('Recent entry', $html);
    }

    public function test_invalid_filter_values_are_ignored_not_trusted(): void
    {
        $admin = $this->staff('admin', ['settings.security']);
        $this->plainRow('report_cache.clear', 'Recent entry', $admin);

        $f = app(AuditHistory::class)->filters(request()->duplicate(['from' => '2026-02-30', 'to' => 'tomorrow', 'actor' => '1 OR 1=1',
            'target' => ['x'], 'event' => 'staff.anything', 'module' => 'secrets', 'outcome' => 'maybe', 'q' => str_repeat('x', 300)]));

        $this->assertNull($f['actor']);
        $this->assertNull($f['target']);
        $this->assertSame('', $f['event']);
        $this->assertSame('', $f['module']);
        $this->assertSame('', $f['outcome']);
        $this->assertSame(100, mb_strlen($f['q']));
        $this->assertSame(now()->toDateString(), $f['to']);
        $this->history($admin, ['from' => '2026-02-30', 'actor' => '1 OR 1=1', 'q' => "%' OR 1=1 --"])->assertOk()->assertSee('No audit entries match these filters.');
    }

    public function test_like_wildcards_in_a_search_are_taken_literally(): void
    {
        $admin = $this->staff('admin', ['settings.security']);
        $this->plainRow('report_cache.clear', 'Cleared 50% of entries', $admin);
        $this->plainRow('report_cache.clear', 'Cleared everything', $admin);
        $history = app(AuditHistory::class);

        $this->assertCount(1, $history->search($history->filters(request()->duplicate(['q' => '50%'])))->items());
        $this->assertCount(1, $history->search($history->filters(request()->duplicate(['q' => '%'])))->items(), 'only the row with a real %');
        $this->assertCount(0, $history->search($history->filters(request()->duplicate(['q' => 'Cleared_'])))->items(), '_ is not "any character"');
    }

    public function test_a_search_cannot_confirm_a_hidden_email_address(): void
    {
        $admin = $this->staff('admin', ['settings.security']);
        $this->plainRow('menu_cost_alert.recipients', 'Recipients changed to owner@example.test', $admin);
        $history = app(AuditHistory::class);
        $count = fn (string $q) => count($history->search($history->filters(request()->duplicate(['q' => $q])))->items());

        $this->assertSame(0, $count('owner@example.test'));
        $this->assertSame(0, $count('owner'));
        $this->assertSame(1, $count('menu_cost_alert'), 'the row itself is still found by its event');
        $this->assertSame(1, $count('Synthetic Admin'), 'and by who made the change');
    }

    // ── Paging and links ─────────────────────────────────────────────────────────

    public function test_entries_are_paged_newest_first(): void
    {
        $admin = $this->staff('admin', ['settings.security']);
        for ($i = 1; $i <= AuditHistory::PER_PAGE + 3; $i++) {
            $this->plainRow('report_cache.refresh', sprintf('Refresh number %03d', $i), $admin);
        }

        $first = $this->history($admin)->getContent();
        $this->assertStringContainsString('Refresh number 053', $first);
        $this->assertStringNotContainsString('Refresh number 003', $first);
        $this->assertStringContainsString('Older entries', $first);

        $second = $this->history($admin, ['page' => 2])->getContent();
        $this->assertStringContainsString('Refresh number 003', $second);
        $this->assertStringContainsString('Refresh number 001', $second);
        $this->assertStringContainsString('Newer entries', $second);
    }

    public function test_the_menu_welcome_and_security_page_link_to_it_only_for_its_holders(): void
    {
        $security = $this->staff('security', ['settings.security']);
        $cook = $this->staff('cook', ['dashboard']);
        $url = route('settings.auditHistory');

        $this->assertStringContainsString($url, $this->withSession(['staff_user_id' => $security->id])->get(route('welcome'))->getContent());
        $this->assertStringNotContainsString($url, $this->withSession(['staff_user_id' => $cook->id])->get(route('welcome'))->getContent());

        $page = $this->withSession(['staff_user_id' => $security->id])->get(route('settings.security', ['staff' => $cook->id]))->getContent();
        $this->assertStringContainsString('audit history', $page);
        $this->assertStringContainsString(e($url . '?target=' . $cook->id), $page, "the selected account's own history");
    }

    public function test_the_page_holds_no_email_address_of_any_staff_account(): void
    {
        $security = $this->staff('security', ['settings.security']);
        $this->staff('cook');

        $html = $this->history($security)->getContent();
        $this->assertStringNotContainsString('@example.test', $html, 'the staff filter lists names and usernames only');
        $this->assertStringContainsString('Synthetic Cook (cook)', $html);
    }
}
