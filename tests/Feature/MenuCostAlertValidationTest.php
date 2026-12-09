<?php

namespace Tests\Feature;

use App\Http\Controllers\Reports\MenuCostAlertController;
use App\Jobs\DeliverMenuCostAlert;
use App\Mail\MenuCostAlertMail;
use App\Mail\MenuCostReminderMail;
use App\Models\AppSetting;
use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertDelivery;
use App\Models\MenuCostPolicy;
use App\Models\MenuCostRecipientGroup;
use App\Models\MenuCostSnapshot;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\MenuCost\MenuCostAlertDispatcher;
use App\Services\MenuCost\MenuCostAlertService;
use App\Services\MenuCost\MenuCostAutomation;
use App\Services\MenuCost\MenuCostEvaluator;
use App\Services\MenuCost\MenuCostSettings;
use App\Services\MenuCost\MenuCostSnapshots;
use App\Services\Reports\ItemEngineeringReport;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportQueryProbe;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\IsolatedReportDatabases;
use Tests\Support\SeedsMenuEngineering;
use Tests\TestCase;

/**
 * Final validation of the menu cost alerts: boundary classification, cost sources, the master
 * e-mail switch and its separate controls, duplicate-send protection, uncertain outcomes, the
 * migration (up, down, guard) and the scheduler's protections. Same SQLite stand-in for Quinos as
 * MenuCostAlertTest. No real e-mail is sent (Mail::fake) and Quinos is only read.
 */
class MenuCostAlertValidationTest extends TestCase
{
    use IsolatedReportDatabases, SeedsMenuEngineering;

    private const TODAY = '2026-10-31';
    private const PERIOD = ['start' => '2026-10-01', 'end' => '2026-10-30'];
    private const MIGRATION = 'database/migrations/2026_12_09_000001_create_menu_cost_alert_tables.php';
    private const COST_MIGRATION = 'database/migrations/2026_12_09_000002_add_cost_source_to_menu_cost_tables.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta'));
        $this->seedQuinos();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ─────────────── helpers ─────────────── */

    private function sender(): StaffUser
    {
        $user = StaffUser::create(['name' => 'Staff ' . uniqid(), 'username' => 'u' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        foreach (['reports.itemEngineering', 'reports.menuCostAlerts', 'reports.menuCostAlerts.create', 'reports.menuCostAlerts.send', 'reports.menuCostAlerts.manage'] as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    private function as(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }

    private function settings(array $values): void
    {
        app(MenuCostSettings::class)->save($values);
    }

    private function group(string $key, array $emails, array $extra = []): MenuCostRecipientGroup
    {
        $g = MenuCostRecipientGroup::where('key', $key)->firstOrFail();
        $g->fill(['emails' => $emails] + $extra)->save();

        return $g;
    }

    private function previewToken(StaffUser $user, array $ids): string
    {
        return $this->as($user)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => $ids, 'query' => self::PERIOD])->assertOk()->json('token');
    }

    private function draft(StaffUser $user, array $ids, ?MenuCostRecipientGroup $g = null): MenuCostAlert
    {
        $ref = $this->as($user)->postJson(route('reports.menuCostAlerts.store'), [
            'token' => $this->previewToken($user, $ids), 'action' => 'draft', 'groups' => $g ? [$g->id] : [],
        ])->assertOk()->json('reference');

        return MenuCostAlert::where('reference', $ref)->firstOrFail();
    }

    /** Evaluate a synthetic report row (only the fields the evaluator reads). */
    private function evalRow(float $price, float $cost, array $flags = [], array $extra = []): array
    {
        $row = $extra + ['id' => 9001, 'category_id' => 10, 'department_id' => 1, 'flags' => $flags, 'price' => $price, 'cost' => $cost,
            'costPct' => $price > 0 ? $cost / $price * 100 : null, 'margin' => $price - $cost, 'costSource' => 'recipe'];
        $ev = app(MenuCostEvaluator::class);
        $ev->reset();

        return $ev->evaluate($row, 2);
    }

    private function automation(): MenuCostAutomation
    {
        return app(MenuCostAutomation::class);
    }

    private function closeEod(string $date): void
    {
        DB::connection('reports_mysql')->table('tbl_daily_procedures')->insert(['date' => $date, 'closedBy_id' => 1]);
    }

    /* ─────────────── 4. threshold boundaries ─────────────── */

    public function test_severity_is_consistent_at_exact_boundaries(): void
    {
        $sev = fn (float $cost, float $price = 10000) => $this->evalRow($price, $cost)['severity'];

        $this->assertSame('ok', $sev(4494), '44,94 % → shown 44,9 % → below 45 %');
        $this->assertSame('warning', $sev(4496), '44,96 % → shown 45,0 % → warning, as displayed');
        $this->assertSame('warning', $sev(4500), 'exactly 45 % is "at or above"');
        $this->assertSame('warning', $sev(5994), '59,94 % → 59,9 %');
        $this->assertSame('high', $sev(5995), '59,95 % → 60,0 %');
        $this->assertSame('high', $sev(6000), 'exactly 60 %');
        $this->assertSame('high', $sev(10000), 'cost equal to price: margin 0, not negative');
        $this->assertSame('high', $sev(10000.004), 'rounding noise is not a negative margin');
        $this->assertSame('critical', $sev(10000.01), 'cost exceeds price');
        // Floating point: 0,29 × 100 = 28,999… must still count as 29 % against a 29 % threshold.
        MenuCostPolicy::create(['scope' => 'category', 'scope_id' => 10, 'scope_name' => 'Mains', 'warning_pct' => 29]);
        $this->assertSame('warning', $this->evalRow(100, 29, [], ['costPct' => 0.29 * 100, 'margin' => 71])['severity']);
    }

    public function test_policy_thresholds_with_one_decimal_and_precedence(): void
    {
        MenuCostPolicy::create(['scope' => 'department', 'scope_id' => 1, 'scope_name' => 'Kitchen', 'warning_pct' => 40]);
        MenuCostPolicy::create(['scope' => 'item', 'scope_id' => 9001, 'scope_name' => 'Test', 'warning_pct' => 45.5]);

        $this->assertSame('ok', $this->evalRow(10000, 4540)['severity'], 'item 45,5 % beats department 40 %');
        $this->assertSame('warning', $this->evalRow(10000, 4550)['severity']);
        $this->assertSame('Item: Test', $this->evalRow(10000, 4550)['thresholds']['source']['warning']);
        $this->assertSame('high', $this->evalRow(10000, 6000)['severity'], 'high still from the global default');
    }

    public function test_thresholds_accept_one_decimal_only(): void
    {
        $admin = StaffUser::create(['name' => 'Admin', 'username' => 'adm', 'password' => bcrypt('x'), 'is_active' => true]);
        SecurityPermission::create(['staff_user_id' => $admin->id, 'route_name' => 'settings.menuCostAlert', 'can_view' => true]);
        $base = ['warning_pct' => 45, 'high_pct' => 60, 'increase_pct' => 10, 'daily_time' => '21:00', 'weekly_day' => 1, 'weekly_time' => '07:00',
            'reminder_days' => 3, 'digest_period_days' => 7, 'digest_max_items' => 100, 'cooldown_hours' => 24, 'significant_change_pct' => 5,
            'max_delivery_attempts' => 3, 'snapshot_retention_days' => 180, 'snapshot_max_per_item' => 60];

        $this->as($admin)->put(route('settings.menuCostAlert.update'), ['warning_pct' => 45.25] + $base)->assertSessionHasErrors('warning_pct');
        $this->as($admin)->put(route('settings.menuCostAlert.update'), ['warning_pct' => 45.5] + $base)->assertSessionHasNoErrors();
        $this->assertSame(45.5, app(MenuCostSettings::class)->get('warning_pct'));
        $this->as($admin)->post(route('settings.menuCostAlert.policy.store'), ['scope' => 'category', 'category_id' => 10, 'high_pct' => 55.55])
            ->assertSessionHasErrors('high_pct');
    }

    public function test_report_target_and_alert_thresholds_are_explained_and_independent(): void
    {
        $user = $this->sender();
        $this->as($user)->get(route('reports.itemEngineering', self::PERIOD + ['target' => 2]))->assertOk()
            ->assertSee('Two different limits')
            ->assertSee('Cost % target</em> filter (2,0%)', false)
            ->assertSee('warning from 45,0%')
            ->assertSee('At/above alert threshold');

        // The report target changes the "over target" flag only, never alert severity.
        $low = collect(app(ItemEngineeringReport::class)->run(ItemEngineeringReport::filters(Request::create('/', 'GET', self::PERIOD + ['target' => 2]))) ['rows'])->keyBy('code');
        $this->assertContains('over_target', $low['M-BREAD']['flags'], '3,35 % > 2 % target');
        $ev = app(MenuCostAlertService::class)->evaluateRows([$low['M-BREAD']], 2, 'average');
        $this->assertSame('ok', $ev[201]['severity'], 'severity uses the 45 % alert threshold');
    }

    /* ─────────────── 3. cost sources ─────────────── */

    public function test_cost_source_is_classified_and_never_silently_used(): void
    {
        $this->assertSame('unknown', $this->evalRow(10000, 0, ['no_recipe', 'missing_cost'], ['costSource' => 'none'])['cost_source']);
        $this->assertSame('purchase_price', $this->evalRow(10000, 2000, ['no_recipe'], ['costSource' => 'purchase'])['cost_source']);
        $this->assertSame('last_purchase', $this->evalRow(10000, 2000, ['no_recipe'], ['costSource' => 'last'])['cost_source']);
        $avg = $this->evalRow(10000, 3000, ['no_recipe'], ['costSource' => 'average']);
        $this->assertSame('inventory_average', $avg['cost_source']);
        $this->assertSame('data_issue', $avg['severity'], 'a reference cost is not a verified cost');
        $this->assertFalse($avg['complete']);
        $this->assertSame('recipe_incomplete', $this->evalRow(10000, 1000, ['missing_cost'])['cost_source']);
        $this->assertSame('recipe', $this->evalRow(10000, 1000)['cost_source']);
    }

    public function test_cost_source_is_stored_with_alerts_and_snapshots_and_shown(): void
    {
        $user = $this->sender();
        $alert = $this->draft($user, [201, 202, 203]);
        $items = $alert->items()->get()->keyBy('item_code');
        $this->assertSame('recipe', $items['M-BREAD']->cost_source);
        $this->assertSame('recipe_incomplete', $items['M-PIE']->cost_source);
        $this->assertSame('inventory_average', $items['D-SODA']->cost_source);
        $this->assertEqualsWithDelta(3000.0, $items['D-SODA']->cost, 0.001, 'reference cost kept, marked incomplete');
        $this->assertFalse($items['D-SODA']->complete);

        $html = $this->as($user)->get(route('reports.menuCostAlerts.email', $alert))->assertOk()->getContent();
        $this->assertStringContainsString('3.000*', $html);
        $this->assertStringContainsString('avg cost · reference', $html);
        $this->assertStringContainsString('recipe cost', $html);
        $this->assertStringContainsString('Alert warning 45% · high 60%', $html);
        $this->as($user)->get(route('reports.menuCostAlerts.show', $alert))->assertOk()->assertSee('avg cost · reference')->assertSee('Alert thresholds');
        $this->as($user)->get(route('reports.itemEngineering', self::PERIOD))->assertOk()->assertSee('avg cost');

        $f = ItemEngineeringReport::filters(Request::create('/', 'GET', self::PERIOD));
        $rows = app(ItemEngineeringReport::class)->run($f)['rows'];
        $evals = app(MenuCostAlertService::class)->evaluateRows($rows, 2, 'average');
        app(MenuCostSnapshots::class)->record($rows, $evals, 2, 'average', now());
        $this->assertSame('inventory_average', MenuCostSnapshot::where('item_code', 'D-SODA')->value('cost_source'));
        $this->assertSame('recipe', MenuCostSnapshot::where('item_code', 'M-BREAD')->value('cost_source'));
    }

    public function test_emails_identify_sources_and_never_call_an_alert_level_a_target(): void
    {
        $user = $this->sender();
        $alert = $this->draft($user, [201, 202, 203]);
        $html = $this->as($user)->get(route('reports.menuCostAlerts.email', $alert))->assertOk()->getContent();
        foreach ([$alert->reference, 'Price used', 'Recipe costing calculated', 'Reporting period', 'not the actual historical cost', 'Warning'] as $s) {
            $this->assertStringContainsString($s, $html);
        }
        $this->assertStringNotContainsString('Above target', $html, 'the 35 % report target is not an alert level');
        $this->assertStringNotContainsString('Within target', $html);
        $this->assertSame(6, substr_count($html, '<td width="33%"'), 'KPIs are two rows of three so they fit a phone');
        $this->assertStringNotContainsString('target', MenuCostAlert::SEVERITIES['warning'] . MenuCostAlert::SEVERITIES['ok']);

        $reminder = (new \App\Mail\MenuCostReminderMail(collect([$alert])))->render();
        $this->assertStringContainsString($alert->reference, $reminder);
        $this->assertStringContainsString('not the actual historical cost', $reminder);
    }

    /* ─────────────── 5. master e-mail switch ─────────────── */

    public function test_email_delivery_is_off_by_default_and_blocks_manual_sends(): void
    {
        $user = $this->sender();
        $g = $this->group('finance', ['fin@example.test']);
        $this->assertFalse(app(MenuCostSettings::class)->get('email_enabled'));
        $this->assertFalse(app(MenuCostSettings::class)->get('auto_retry_enabled'));

        $preview = $this->as($user)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => [201], 'query' => self::PERIOD]);
        $preview->assertOk()->assertJsonPath('emailEnabled', false);
        $this->as($user)->postJson(route('reports.menuCostAlerts.store'), ['token' => $preview->json('token'), 'action' => 'send', 'groups' => [$g->id], 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'switched off'));
        $this->assertSame(0, MenuCostAlert::count(), 'nothing stored by a refused send');

        // Drafts still work, and a draft cannot be sent, retried or resent while it is off.
        $alert = $this->draft($user, [201], $g);
        $this->as($user)->post(route('reports.menuCostAlerts.sendAlert', $alert), ['confirm' => 1])->assertSessionHas('error', MenuCostAlertController::EMAIL_OFF);
        $this->assertSame('draft', $alert->fresh()->delivery_status);
        $this->as($user)->get(route('reports.menuCostAlerts.show', $alert))->assertOk()->assertSee('E-mail delivery is switched off');
        Mail::assertNothingSent();
        $this->assertSame(0, MenuCostAlertDelivery::count());
    }

    public function test_switching_email_off_stops_retries_resends_and_queued_deliveries(): void
    {
        $user = $this->sender();
        $g = $this->group('finance', ['a@example.test', 'b@example.test']);
        $this->settings(['email_enabled' => true]);
        $alert = $this->draft($user, [201], $g);

        // Queued delivery (queue configured): the switch is turned off before the job runs.
        config(['menu_cost.queue' => true, 'queue.default' => 'database']);
        Queue::fake();
        $this->as($user)->post(route('reports.menuCostAlerts.sendAlert', $alert), ['confirm' => 1])->assertRedirect();
        Queue::assertPushed(DeliverMenuCostAlert::class);
        $this->assertSame('queued', $alert->fresh()->delivery_status);
        $this->settings(['email_enabled' => false]);
        (new DeliverMenuCostAlert($alert->id))->handle(app(MenuCostAlertDispatcher::class));

        Mail::assertNothingSent();
        $this->assertSame(2, MenuCostAlertDelivery::where('last_error', MenuCostAlertDispatcher::SWITCHED_OFF)->count());
        $this->assertNull(MenuCostAlertDelivery::whereNotNull('next_attempt_at')->first(), 'never retried by surprise');
        $this->assertSame('failed', $alert->fresh()->delivery_status);

        $this->as($user)->post(route('reports.menuCostAlerts.retry', $alert))->assertSessionHas('error', MenuCostAlertController::EMAIL_OFF);
        $this->as($user)->post(route('reports.menuCostAlerts.resend', $alert), ['confirm' => 1])->assertSessionHas('error', MenuCostAlertController::EMAIL_OFF);
        Mail::assertNothingSent();

        // Back on: an authorised manual retry sends them.
        config(['menu_cost.queue' => false]);
        $this->settings(['email_enabled' => true]);
        $this->as($user)->post(route('reports.menuCostAlerts.retry', $alert))->assertRedirect();
        Mail::assertSent(MenuCostAlertMail::class, 2);
        $this->assertSame('sent', $alert->fresh()->delivery_status);
    }

    public function test_automatic_retries_have_their_own_switch_and_need_email(): void
    {
        $alert = MenuCostAlert::create(['type' => 'single', 'source' => 'manual', 'severity' => 'high', 'subject' => 's', 'item_count' => 0,
            'delivery_status' => 'failed', 'workflow_status' => 'open', 'recipients' => []]);
        $due = fn () => MenuCostAlertDelivery::create(['alert_id' => $alert->id, 'channel' => 'mail', 'recipient' => uniqid() . '@example.test',
            'status' => 'failed', 'attempts' => 1, 'next_attempt_at' => now()->subMinute()]);
        $d = $due();
        $dispatcher = app(MenuCostAlertDispatcher::class);

        $this->settings(['email_enabled' => true, 'auto_retry_enabled' => false]);
        $this->assertSame(0, $dispatcher->processDue()['attempted'], 'retries off');
        $this->settings(['email_enabled' => false, 'auto_retry_enabled' => true]);
        $this->assertSame(0, $dispatcher->processDue()['attempted'], 'e-mail off');
        $this->assertSame('failed', $d->fresh()->status);
        Mail::assertNothingSent();

        $this->settings(['email_enabled' => true, 'auto_retry_enabled' => true]);
        $this->assertSame(1, $dispatcher->processDue()['attempted']);
        $this->assertSame('accepted', $d->fresh()->status);
        Mail::assertSent(MenuCostAlertMail::class, 1);
    }

    public function test_scheduled_alerts_and_reminders_send_nothing_while_email_is_off(): void
    {
        DB::connection('reports_mysql')->table('tbl_items')->where('id', 201)->update(['price2' => 1500]);
        $this->group('management', ['gm@example.test'], ['receives_daily' => true]);
        $this->settings(['daily_digest' => true, 'reminders_enabled' => true, 'reminder_days' => 1]);
        $old = MenuCostAlert::create(['type' => 'single', 'source' => 'manual', 'severity' => 'high', 'subject' => 's', 'item_count' => 0,
            'delivery_status' => 'sent', 'workflow_status' => 'open', 'recipients' => []]);
        $old->forceFill(['created_at' => now()->subDays(5)])->save();
        $this->closeEod(self::TODAY);

        $result = $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'));

        $this->assertSame('done', $result['status'], $result['message']);
        $digest = MenuCostAlert::where('type', 'digest')->firstOrFail();
        $this->assertSame('draft', $digest->delivery_status, 'kept as a draft, sendable later');
        $this->assertStringContainsString('draft: e-mail delivery off', implode(' ', $result['alerts']));
        $this->assertNull($old->fresh()->last_reminded_at, 'no reminder');
        Mail::assertNothingSent();
        Mail::assertNotSent(MenuCostReminderMail::class);
    }

    public function test_digests_snapshots_and_reminders_have_independent_switches(): void
    {
        $this->assertFalse(MenuCostAutomation::anythingOn(app(MenuCostSettings::class)->all()));
        foreach (['auto_enabled', 'daily_digest', 'weekly_digest', 'snapshots_enabled', 'reminders_enabled'] as $key) {
            $this->settings([$key => true]);
            $this->assertTrue(MenuCostAutomation::anythingOn(app(MenuCostSettings::class)->all()), $key);
            $this->settings([$key => false]);
        }
        // Daily digest without automatic detection: digest only, no detection alert.
        $this->settings(['daily_digest' => true, 'notify_new_critical' => true]);
        DB::connection('reports_mysql')->table('tbl_items')->where('id', 201)->update(['price2' => 1500]);
        $this->closeEod(self::TODAY);
        $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'));
        $this->assertSame(['digest'], MenuCostAlert::pluck('type')->all());
        $this->assertSame(0, MenuCostSnapshot::count(), 'snapshots off');
    }

    /* ─────────────── duplicate sends and uncertain outcomes ─────────────── */

    public function test_a_preview_is_saved_once_even_with_repeated_clicks(): void
    {
        $user = $this->sender();
        $g = $this->group('finance', ['fin@example.test']);
        $this->settings(['email_enabled' => true]);
        $token = $this->previewToken($user, [201]);
        $send = ['token' => $token, 'action' => 'send', 'groups' => [$g->id], 'confirm' => true];

        $first = $this->as($user)->postJson(route('reports.menuCostAlerts.store'), $send)->assertOk();
        $this->as($user)->postJson(route('reports.menuCostAlerts.store'), $send)->assertStatus(409)
            ->assertJsonPath('reference', $first->json('reference'));

        // A request arriving while the first still holds the token's lock is refused as well.
        $lock = app(ReportCacheManager::class)->store()->lock('gfs:menu-cost:preview:' . ($t2 = $this->previewToken($user, [201])), 120);
        $this->assertTrue($lock->get());
        $this->as($user)->postJson(route('reports.menuCostAlerts.store'), ['token' => $t2] + $send)->assertStatus(409);
        $lock->release();

        $this->assertSame(1, MenuCostAlert::count());
        Mail::assertSent(MenuCostAlertMail::class, 1);
    }

    public function test_one_alert_is_never_sent_by_two_requests_at_once(): void
    {
        $user = $this->sender();
        $g = $this->group('finance', ['fin@example.test']);
        $this->settings(['email_enabled' => true]);
        $alert = $this->draft($user, [201], $g);
        $lock = app(MenuCostAlertDispatcher::class)->lockAlert($alert);
        $this->assertNotNull($lock);

        $this->as($user)->post(route('reports.menuCostAlerts.sendAlert', $alert), ['confirm' => 1])->assertSessionHas('error');
        Mail::assertNothingSent();
        $lock->release();

        $this->as($user)->post(route('reports.menuCostAlerts.sendAlert', $alert), ['confirm' => 1])->assertSessionHas('success');
        $this->as($user)->post(route('reports.menuCostAlerts.sendAlert', $alert), ['confirm' => 1])->assertSessionHas('error'); // already sent
        Mail::assertSent(MenuCostAlertMail::class, 1);
        $this->assertSame(1, $alert->fresh()->send_count);
    }

    public function test_unknown_outcomes_are_never_retried_automatically_or_by_retry_failed(): void
    {
        $user = $this->sender();
        $g = $this->group('finance', ['fin@example.test']);
        $this->settings(['email_enabled' => true, 'auto_retry_enabled' => true]);
        $alert = $this->draft($user, [201], $g);
        $d = MenuCostAlertDelivery::create(['alert_id' => $alert->id, 'channel' => 'mail', 'recipient' => 'fin@example.test',
            'status' => 'sending', 'attempts' => 0, 'last_attempt_at' => now()->subMinutes(20)]);
        $alert->forceFill(['delivery_status' => 'queued', 'send_count' => 1])->save();
        $dispatcher = app(MenuCostAlertDispatcher::class);

        $dispatcher->processDue();
        $this->assertSame('failed', $d->fresh()->status);
        $this->assertStringStartsWith(MenuCostAlertDispatcher::UNKNOWN, $d->fresh()->last_error);
        $this->assertNull($d->fresh()->next_attempt_at);
        $dispatcher->processDue();
        $this->assertSame(0, $dispatcher->retryFailed($alert->fresh()));
        Mail::assertNothingSent();
        $this->as($user)->get(route('reports.menuCostAlerts.show', $alert))->assertSee('outcome(s) unknown');

        // Only an explicit, confirmed resend sends it again.
        $this->as($user)->post(route('reports.menuCostAlerts.resend', $alert), ['confirm' => 1])->assertRedirect();
        Mail::assertSent(MenuCostAlertMail::class, 1);
    }

    /* ─────────────── 7. migration ─────────────── */

    public function test_migration_runs_down_and_up_cleanly(): void
    {
        $migration = require base_path(self::MIGRATION);
        $costSource = require base_path(self::COST_MIGRATION);
        $tables = ['menu_cost_policies', 'menu_cost_recipient_groups', 'menu_cost_alerts', 'menu_cost_alert_items',
            'menu_cost_alert_deliveries', 'menu_cost_snapshots', 'menu_cost_alert_events'];
        $schema = Schema::connection('mysql');

        $costSource->down();
        $this->assertFalse($schema->hasColumn('menu_cost_alert_items', 'cost_source'), 'down removes only the column');
        $this->assertTrue($schema->hasTable('menu_cost_alert_items'));
        $migration->down();
        $costSource->down(); // tables already gone: still safe
        foreach ($tables as $t) {
            $this->assertFalse($schema->hasTable($t), "$t dropped");
        }
        $this->assertTrue($schema->hasTable('staff_users'), 'nothing else touched');
        $this->assertTrue($schema->hasTable('app_settings'));

        $migration->up();
        foreach ($tables as $t) {
            $this->assertTrue($schema->hasTable($t), "$t created");
        }
        // The first migration alone is the schema a development database already has (no cost_source);
        // the second adds the column there, and running it again changes nothing.
        $this->assertFalse($schema->hasColumn('menu_cost_snapshots', 'cost_source'));
        $costSource->up();
        $costSource->up();
        $this->assertTrue($schema->hasColumns('menu_cost_alert_items', ['cost_source', 'price_source', 'complete', 'ingredients']));
        $this->assertTrue($schema->hasColumns('menu_cost_snapshots', ['cost_source', 'state_hash', 'calculated_at']));
        $this->assertSame(['bar', 'finance', 'kitchen', 'management', 'purchasing', 'store'],
            MenuCostRecipientGroup::orderBy('key')->pluck('key')->all());
        $this->assertSame(0, MenuCostRecipientGroup::get()->sum(fn ($g) => count($g->addresses())));

        $indexes = collect($schema->getIndexes('menu_cost_alert_deliveries'))->keyBy('name');
        $this->assertTrue($indexes['menu_cost_alert_deliveries_alert_id_channel_recipient_unique']['unique']);
        $this->assertTrue(collect($schema->getIndexes('menu_cost_alert_events'))->firstWhere('name', 'menu_cost_alert_events_fingerprint_unique')['unique']);
        $this->assertTrue(collect($schema->getIndexes('menu_cost_alerts'))->firstWhere('name', 'menu_cost_alerts_reference_unique')['unique']);
        $this->assertNotNull(collect($schema->getIndexes('menu_cost_snapshots'))->firstWhere('name', 'menu_cost_snapshots_lookup'));
        $fks = collect($schema->getForeignKeys('menu_cost_alert_items'));
        $this->assertSame('menu_cost_alerts', $fks->firstWhere('columns', ['alert_id'])['foreign_table']);
        $this->assertSame('cascade', strtolower($fks->firstWhere('columns', ['alert_id'])['on_delete']));
    }

    public function test_migration_refuses_anything_that_could_be_quinos(): void
    {
        foreach ([self::MIGRATION, self::COST_MIGRATION] as $file) {
            $this->assertMigrationRefusesQuinos(require base_path($file));
        }
        $this->assertTrue(Schema::connection('mysql')->hasTable('menu_cost_alerts'), 'the refusals changed nothing');
        $this->assertTrue(Schema::connection('mysql')->hasColumn('menu_cost_alert_items', 'cost_source'));
        $this->assertFalse(Schema::connection('reports_mysql')->hasTable('menu_cost_alerts'));
    }

    private function assertMigrationRefusesQuinos(object $migration): void
    {
        $app = config('database.connections.mysql');
        $quinos = config('database.connections.reports_mysql');
        $refused = function (callable $setup) use ($migration, $app, $quinos) {
            $setup();
            try {
                $migration->up();
                $this->fail('migration was not refused');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('refused', $e->getMessage());
            } finally {
                config(['database.connections.mysql' => $app, 'database.connections.reports_mysql' => $quinos]);
                DB::setDefaultConnection('mysql');
            }
        };

        $refused(fn () => config(['database.connections.mysql.database' => 'db_gundaling']));
        $refused(fn () => config(['database.connections.mysql.database' => 'DB_Gundaling ']));
        $refused(fn () => config(['database.connections.mysql.database' => 'shared_db', 'database.connections.reports_mysql.database' => 'shared_db',
            'database.connections.mysql.host' => 'localhost', 'database.connections.reports_mysql.host' => '127.0.0.1']));
        $refused(fn () => DB::setDefaultConnection('reports_mysql'));
        $refused(fn () => $migration->down());
    }

    /* ─────────────── 8. scheduler protections ─────────────── */

    public function test_scheduler_pauses_when_quinos_is_slow(): void
    {
        $this->settings(['daily_digest' => true]);
        $this->closeEod(self::TODAY);
        // Two slow pings already recorded (e.g. by report-cache warming); this run's ping is the third.
        $adaptive = app(ReportCacheManager::class)->adaptive();
        $adaptive->recordPing(999999);
        $adaptive->recordPing(999999);
        app(ReportQueryProbe::class)->pingMs = 999999;

        $result = $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'));

        $this->assertSame('skipped', $result['status']);
        $this->assertStringContainsString('responding slowly', $result['message']);
        $this->assertSame(0, MenuCostAlert::count());
    }

    public function test_repeated_calculation_failures_cool_down_and_dry_runs_change_nothing(): void
    {
        $this->settings(['daily_digest' => true, 'snapshots_enabled' => true]);
        $this->closeEod(self::TODAY);
        $at = CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta');
        $this->app->instance(ItemEngineeringReport::class, new class extends ItemEngineeringReport {
            public function run(array $f): array
            {
                throw new RuntimeException('simulated Quinos failure');
            }
        });

        // A failing dry run never counts towards the cooldown.
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('failed', $this->automation()->run($at, dryRun: true)['status']);
        }
        $this->assertSame([], (array) app(MenuCostSettings::class)->state('cooldown', []));

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('failed', $this->automation()->run($at)['status']);
        }
        $result = $this->automation()->run($at);
        $this->assertSame('skipped', $result['status']);
        $this->assertStringContainsString('Cooling down', $result['message']);
        $this->assertSame(0, MenuCostAlert::count());
        $this->assertSame(0, MenuCostSnapshot::count());
        $this->assertNull(AppSetting::get('menu_cost.state.last_daily'), 'the daily task is still due');
    }

    public function test_dry_run_keeps_markers_snapshots_events_and_deliveries_untouched(): void
    {
        $this->settings(['email_enabled' => true, 'auto_retry_enabled' => true, 'daily_digest' => true, 'snapshots_enabled' => true,
            'auto_enabled' => true, 'notify_new_critical' => true]);
        DB::connection('reports_mysql')->table('tbl_items')->where('id', 201)->update(['price2' => 1500]);
        $this->group('management', ['gm@example.test'], ['receives_daily' => true]);
        $this->closeEod(self::TODAY);
        $alert = MenuCostAlert::create(['type' => 'single', 'source' => 'manual', 'severity' => 'high', 'subject' => 's', 'item_count' => 0,
            'delivery_status' => 'failed', 'workflow_status' => 'open', 'recipients' => []]);
        $d = MenuCostAlertDelivery::create(['alert_id' => $alert->id, 'channel' => 'mail', 'recipient' => 'x@example.test',
            'status' => 'failed', 'attempts' => 1, 'next_attempt_at' => now()->subMinute()]);
        $settingsBefore = AppSetting::where('key', 'like', 'menu_cost.%')->orderBy('key')->pluck('value', 'key')->all();

        $result = $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'), dryRun: true);

        $this->assertSame('dry-run', $result['status'], $result['message']);
        $this->assertSame($settingsBefore, AppSetting::where('key', 'like', 'menu_cost.%')->orderBy('key')->pluck('value', 'key')->all());
        $this->assertSame(1, MenuCostAlert::count());
        $this->assertSame(0, MenuCostSnapshot::count());
        $this->assertSame(0, DB::connection('mysql')->table('menu_cost_alert_events')->count());
        $this->assertSame('failed', $d->fresh()->status, 'no retry in a dry run');
        Mail::assertNothingSent();
    }

    public function test_concurrent_runs_cannot_claim_the_same_retry_twice(): void
    {
        $this->settings(['email_enabled' => true, 'auto_retry_enabled' => true]);
        $alert = MenuCostAlert::create(['type' => 'single', 'source' => 'manual', 'severity' => 'high', 'subject' => 's', 'item_count' => 0,
            'delivery_status' => 'failed', 'workflow_status' => 'open', 'recipients' => []]);
        $d = MenuCostAlertDelivery::create(['alert_id' => $alert->id, 'channel' => 'mail', 'recipient' => 'x@example.test',
            'status' => 'failed', 'attempts' => 1, 'next_attempt_at' => now()->subMinute()]);
        // Another process claimed it a moment ago (status "sending"): this run must not touch it.
        MenuCostAlertDelivery::whereKey($d->id)->update(['status' => 'sending', 'last_attempt_at' => now()]);

        app(MenuCostAlertDispatcher::class)->processDue();
        app(MenuCostAlertDispatcher::class)->retryFailed($alert);

        Mail::assertNothingSent();
        $this->assertSame('sending', $d->fresh()->status);
    }
}
