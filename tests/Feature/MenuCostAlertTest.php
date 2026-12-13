<?php

namespace Tests\Feature;

use App\Mail\Graph\GraphMailException;
use App\Mail\Graph\GraphMailOutcomeUnknownException;
use App\Mail\MenuCostAlertMail;
use App\Models\AppSetting;
use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertDelivery;
use App\Models\MenuCostAlertItem;
use App\Models\MenuCostPolicy;
use App\Models\MenuCostRecipientGroup;
use App\Models\MenuCostSnapshot;
use App\Models\SecurityPermission;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\MenuCost\Channels\AlertChannel;
use App\Services\MenuCost\MenuCostAlertDispatcher;
use App\Services\MenuCost\MenuCostAlertService;
use App\Services\MenuCost\MenuCostAutomation;
use App\Services\MenuCost\MenuCostDeduplicator;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use LogicException;
use RuntimeException;
use Tests\Support\IsolatedReportDatabases;
use Tests\Support\SeedsMenuEngineering;
use Tests\TestCase;

/**
 * Menu Engineering cost alerts on the SQLite stand-in for Quinos (SeedsMenuEngineering):
 *   Bread 201  Mains/Kitchen, Price 2 50 000, nested recipe (dough sub-recipe) → 1 675 per portion (3,35 %)
 *   Pie 202    Mains, an ingredient without conversion → incomplete (data issue)
 *   Soda 203   Drinks, Price 1 only (fallback), no recipe → data issue
 *   Loop 204   inactive, recipe loop → data issue
 * No real e-mail is sent (Mail::fake or a fake channel) and Quinos is only ever read.
 */
class MenuCostAlertTest extends TestCase
{
    use IsolatedReportDatabases, SeedsMenuEngineering;

    private const TODAY = '2026-10-31';
    private const PERIOD = ['start' => '2026-10-01', 'end' => '2026-10-30'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta'));
        $this->seedQuinos();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ─────────────── helpers ─────────────── */

    private function staff(array $routes): StaffUser
    {
        $user = StaffUser::create(['name' => 'Staff ' . uniqid(), 'username' => 'u' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        foreach ($routes as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    private function sender(): StaffUser
    {
        return $this->staff(['reports.itemEngineering', 'reports.menuCostAlerts', 'reports.menuCostAlerts.create', 'reports.menuCostAlerts.send', 'reports.menuCostAlerts.manage']);
    }

    private function as(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }

    private function group(string $key, array $emails, array $extra = []): MenuCostRecipientGroup
    {
        $g = MenuCostRecipientGroup::where('key', $key)->firstOrFail();
        $g->fill(['emails' => $emails] + $extra)->save();

        return $g;
    }

    private function setPrice2(int $id, float $price): void
    {
        DB::connection('reports_mysql')->table('tbl_items')->where('id', $id)->update(['price2' => $price]);
    }

    private function rows(array $query = []): array
    {
        $f = ItemEngineeringReport::filters(Request::create('/', 'GET', $query + self::PERIOD));
        $result = app(ItemEngineeringReport::class)->run($f);

        return [$f, $result, $result['rows']->keyBy('code')];
    }

    private function evaluate(string $code, array $query = []): array
    {
        [$f, , $rows] = $this->rows($query);
        $r = $rows[$code];

        return app(MenuCostAlertService::class)->evaluateRows([$r], $f['price_level'], $f['basis'])[$r['id']];
    }

    /** POST preview then store; returns the store response. */
    private function createAlert(StaffUser $user, array $ids, string $action = 'send', array $groups = [], ?string $notes = null)
    {
        $preview = $this->as($user)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => $ids, 'query' => self::PERIOD]);
        $preview->assertOk();

        return $this->as($user)->postJson(route('reports.menuCostAlerts.store'), [
            'token' => $preview->json('token'), 'action' => $action, 'groups' => $groups, 'notes' => $notes, 'confirm' => $action === 'send',
        ]);
    }

    private function quinosStatements(callable $fn): array
    {
        $sql = [];
        DB::connection('reports_mysql')->listen(function ($q) use (&$sql) {
            if ($q->connectionName === 'reports_mysql') {
                $sql[] = strtolower(ltrim($q->sql));
            }
        });
        $fn();

        return $sql;
    }

    private function enable(array $settings): void
    {
        app(MenuCostSettings::class)->save($settings);
    }

    private function closeEod(string $date): void
    {
        DB::connection('reports_mysql')->table('tbl_daily_procedures')->insert(['date' => $date, 'closedBy_id' => 1]);
    }

    /** Switch the master e-mail switch on (off by default), optionally with automatic retries. */
    private function emailOn(bool $retries = false): void
    {
        $this->enable(['email_enabled' => true, 'auto_retry_enabled' => $retries]);
    }

    private function automation(): MenuCostAutomation
    {
        $this->app->forgetInstance(MenuCostSettings::class);

        return app(MenuCostAutomation::class);
    }

    /* ─────────────── calculations and severity ─────────────── */

    public function test_price_2_is_used_and_price_1_fallback_is_marked(): void
    {
        $bread = $this->evaluate('M-BREAD');
        $soda = $this->evaluate('D-SODA');

        $this->assertSame('price2', $bread['price_source']);
        $this->assertSame('price1_fallback', $soda['price_source']);
        $this->assertContains('price1_fallback', $soda['reasons']);
    }

    public function test_nested_recipe_cost_is_preserved_and_snapshotted_per_ingredient(): void
    {
        [, , $rows] = $this->rows();
        $bread = $rows['M-BREAD'];

        $this->assertEqualsWithDelta(1675.0, $bread['cost'], 0.001, 'dough sub-recipe 11 000/kg × 0.5 + flour 1 200, ÷ yield 4');
        $ing = collect(MenuCostEvaluator::ingredients($bread))->keyBy('code');
        $this->assertEqualsWithDelta(1375.0, $ing['P-DOUGH']['cost'], 0.001);
        $this->assertEqualsWithDelta(300.0, $ing['R-FLOUR']['cost'], 0.001);
        $this->assertSame('ok', $this->evaluate('M-BREAD')['severity'], '3,35 % is under the 45 % default');
    }

    public function test_missing_costs_and_recipes_are_data_issues_not_zero_cost(): void
    {
        $pie = $this->evaluate('M-PIE');
        $soda = $this->evaluate('D-SODA');
        $loop = $this->evaluate('M-LOOP');

        $this->assertSame('data_issue', $pie['severity']);
        $this->assertFalse($pie['complete']);
        $this->assertContains('missing_cost', $pie['reasons']);
        $this->assertSame('data_issue', $soda['severity']);
        $this->assertContains('missing_recipe', $soda['reasons']);
        $this->assertContains('recipe_loop', $loop['reasons']);

        // The stored snapshot of an incomplete item is never a verified cost.
        [$f, , $rows] = $this->rows();
        $payload = app(MenuCostAlertService::class)->payload(collect([$rows['M-PIE']]), [$rows['M-PIE']['id'] => $pie], $f, null, now());
        $this->assertFalse($payload['items'][0]['complete']);
        $this->assertSame('data_issue', $payload['severity']);
    }

    public function test_severity_bands_and_negative_margin(): void
    {
        $this->setPrice2(201, 3000);   // 1 675 / 3 000 = 55,8 %
        $this->assertSame('warning', $this->evaluate('M-BREAD')['severity']);

        $this->setPrice2(201, 2500);   // 67 %
        $this->assertSame('high', $this->evaluate('M-BREAD')['severity']);

        $this->setPrice2(201, 1500);   // cost above price
        $e = $this->evaluate('M-BREAD');
        $this->assertSame('critical', $e['severity']);
        $this->assertContains('negative_margin', $e['reasons']);
        $this->assertContains('cost_above_price', $e['reasons']);
    }

    public function test_threshold_precedence_item_over_category_over_department_over_global(): void
    {
        MenuCostPolicy::create(['scope' => 'department', 'scope_id' => 1, 'scope_name' => 'Kitchen', 'warning_pct' => 30]);
        MenuCostPolicy::create(['scope' => 'category', 'scope_id' => 10, 'scope_name' => 'Mains', 'warning_pct' => 40, 'high_pct' => 50]);
        MenuCostPolicy::create(['scope' => 'item', 'scope_id' => 201, 'scope_name' => 'Bread', 'high_pct' => 55]);
        $ev = app(MenuCostEvaluator::class);
        $ev->reset();

        $bread = $ev->thresholds(201, 10, 1);
        $this->assertSame([40.0, 55.0, 10.0], [$bread['warning'], $bread['high'], $bread['increase']]);
        $this->assertSame('Category: Mains', $bread['source']['warning']);
        $this->assertSame('Item: Bread', $bread['source']['high']);
        $this->assertSame('Global default', $bread['source']['increase']);

        $pie = $ev->thresholds(202, 10, 1);
        $this->assertSame([40.0, 50.0], [$pie['warning'], $pie['high']], 'category, no item policy');

        $soda = $ev->thresholds(203, 11, 1);
        $this->assertSame([30.0, 60.0], [$soda['warning'], $soda['high']], 'department warning, global high');
        $this->assertSame('Department: Kitchen', $soda['source']['warning']);
    }

    /* ─────────────── manual alerts ─────────────── */

    public function test_single_item_alert_preview_and_send(): void
    {
        $this->emailOn();
        Mail::fake();
        $user = $this->sender();
        $g = $this->group('finance', ['fin1@example.test', 'fin2@example.test']);

        $preview = $this->as($user)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => [201], 'query' => self::PERIOD]);
        $preview->assertOk()->assertJsonPath('type', 'single')->assertJsonPath('canSend', true);
        $this->assertStringContainsString('Bread', $preview->json('html'));
        $this->assertStringContainsString('Price 2', $preview->json('html'));
        $this->assertStringContainsString('Menu cost alert · Bread', $preview->json('subject'));
        // A sender sees the addresses, so the confirmation can list the final recipients.
        $this->assertSame([['id' => $g->id, 'name' => 'Finance / Accounting', 'count' => 2, 'emails' => ['fin1@example.test', 'fin2@example.test']]], $preview->json('groups'));

        $store = $this->as($user)->postJson(route('reports.menuCostAlerts.store'), [
            'token' => $preview->json('token'), 'action' => 'send', 'groups' => [$g->id], 'notes' => 'Please check', 'confirm' => true,
        ]);
        $store->assertOk()->assertJsonPath('status', 'sent');

        $alert = MenuCostAlert::firstOrFail();
        $this->assertSame('single', $alert->type);
        $this->assertMatchesRegularExpression('/^MCA-\d{6}-\d{5}$/', $alert->reference);
        $this->assertSame('sent', $alert->delivery_status);
        $this->assertSame('open', $alert->workflow_status, 'notification and investigation statuses are separate');
        $this->assertSame(2, $alert->deliveries()->where('status', 'accepted')->count());
        $this->assertSame('2026-10-01', $alert->period_from->toDateString());
        $item = $alert->items()->firstOrFail();
        $this->assertSame('M-BREAD', $item->item_code);
        $this->assertEqualsWithDelta(1675.0, $item->cost, 0.001);
        $this->assertEqualsWithDelta(30.0, $item->qty, 0.001);
        Mail::assertSent(MenuCostAlertMail::class, 2);
        Mail::assertSent(MenuCostAlertMail::class, fn ($m) => $m->hasTo('fin1@example.test') && $m->alert->is($alert));
        $this->assertSame(['menu_cost_alert.create', 'menu_cost_alert.send'], StaffAuditLog::orderBy('id')->pluck('action')->all());
    }

    public function test_batch_alert_sends_one_consolidated_email_per_recipient(): void
    {
        $this->emailOn();
        Mail::fake();
        $user = $this->sender();
        $g = $this->group('kitchen', ['chef@example.test']);

        $this->createAlert($user, [201, 202, 203], 'send', [$g->id])->assertOk();

        $alert = MenuCostAlert::firstOrFail();
        $this->assertSame('batch', $alert->type);
        $this->assertSame(3, $alert->item_count);
        $this->assertSame('data_issue', $alert->severity);
        $this->assertSame(3, $alert->items()->count());
        $this->assertSame(1, $alert->summary['fallback']);
        Mail::assertSent(MenuCostAlertMail::class, 1);
    }

    public function test_draft_then_send_from_the_alert_page(): void
    {
        $this->emailOn();
        Mail::fake();
        $user = $this->sender();
        $g = $this->group('purchasing', ['buyer@example.test']);

        $this->createAlert($user, [201], 'draft')->assertOk();
        $alert = MenuCostAlert::firstOrFail();
        $this->assertSame('draft', $alert->delivery_status);
        Mail::assertNothingSent();

        $this->as($user)->post(route('reports.menuCostAlerts.sendAlert', $alert), ['groups' => [$g->id]])->assertSessionHasErrors('confirm');
        $this->as($user)->post(route('reports.menuCostAlerts.sendAlert', $alert), ['groups' => [$g->id], 'confirm' => 1])->assertRedirect();
        $this->assertSame('sent', $alert->fresh()->delivery_status);
        Mail::assertSent(MenuCostAlertMail::class, 1);
    }

    public function test_email_renders_from_the_stored_snapshot_without_querying_quinos(): void
    {
        Mail::fake();
        $user = $this->sender();
        $this->createAlert($user, [201, 203], 'draft', [], 'Check flour supplier')->assertOk();
        $alert = MenuCostAlert::firstOrFail();

        $this->setPrice2(201, 99999); // later Quinos change must not alter the alert
        $html = '';
        $sql = $this->quinosStatements(function () use ($user, $alert, &$html) {
            $html = $this->as($user)->get(route('reports.menuCostAlerts.email', $alert))->assertOk()->getContent();
        });

        $this->assertSame([], $sql, 'rendering the e-mail reads no Quinos table');
        $this->assertStringContainsString($alert->reference, $html);
        $this->assertStringContainsString('50.000', $html, 'Indonesian number format, stored price');
        $this->assertStringNotContainsString('99.999', $html);
        $this->assertStringContainsString('Price 1 fallback', $html);
        $this->assertStringContainsString('WIB', $html);
        $this->assertStringContainsString('Check flour supplier', $html);
        $this->assertStringContainsString('current calculated recipe cost', $html);
        $this->assertStringNotContainsString('display:flex', $html, 'table layout for Outlook');

        $this->expectException(LogicException::class);
        $alert->items()->first()->update(['price' => 1]);
    }

    public function test_failed_delivery_is_recorded_and_retry_skips_accepted_recipients(): void
    {
        $this->emailOn(retries: true);
        $user = $this->sender();
        $g = $this->group('finance', ['ok@example.test', 'bad@example.test']);
        $channel = new FakeAlertChannel(['bad@example.test']);
        $dispatcher = app(MenuCostAlertDispatcher::class);
        $dispatcher->useChannels(['mail' => $channel]);
        $this->app->instance(MenuCostAlertDispatcher::class, $dispatcher);

        $this->createAlert($user, [201], 'send', [$g->id])->assertOk()->assertJsonPath('status', 'partial');
        $alert = MenuCostAlert::firstOrFail();
        $bad = MenuCostAlertDelivery::where('recipient', 'bad@example.test')->firstOrFail();
        $this->assertSame('failed', $bad->status);
        $this->assertStringContainsString('RuntimeException', $bad->last_error);
        $this->assertNotNull($bad->next_attempt_at, 'automatic retry scheduled');
        $this->assertNotSame('sent', $alert->delivery_status, 'a failure is never shown as sent');

        $channel->failing = [];
        $this->as($user)->post(route('reports.menuCostAlerts.retry', $alert))->assertRedirect();

        $this->assertSame('sent', $alert->fresh()->delivery_status);
        $this->assertSame(['ok@example.test' => 1, 'bad@example.test' => 2], $channel->calls, 'the accepted recipient was not sent again');
        $this->assertSame('menu_cost_alert.retry', StaffAuditLog::latest('id')->value('action'));
    }

    public function test_automatic_delivery_retries_are_bounded(): void
    {
        $this->emailOn(retries: true);
        $user = $this->sender();
        $g = $this->group('finance', ['bad@example.test']);
        $channel = new FakeAlertChannel(['bad@example.test']);
        $dispatcher = app(MenuCostAlertDispatcher::class);
        $dispatcher->useChannels(['mail' => $channel]);
        $this->app->instance(MenuCostAlertDispatcher::class, $dispatcher);

        $this->createAlert($user, [201], 'send', [$g->id])->assertOk()->assertJsonPath('status', 'failed');
        for ($h = 1; $h <= 6; $h++) {
            Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta')->addHours($h));
            $dispatcher->processDue();
        }

        $d = MenuCostAlertDelivery::firstOrFail();
        $this->assertSame(3, $d->attempts, 'default max_delivery_attempts');
        $this->assertNull($d->next_attempt_at);
        $this->assertSame('failed', MenuCostAlert::first()->delivery_status);
    }

    /** A channel failure of the given kind, with automatic retries on; returns the delivery and the channel. */
    private function failWith(\Throwable $e): array
    {
        $this->emailOn(retries: true);
        $user = $this->sender();
        $g = $this->group('finance', ['fin@example.test']);
        $channel = new FakeAlertChannel(['fin@example.test'], $e);
        $dispatcher = app(MenuCostAlertDispatcher::class);
        $dispatcher->useChannels(['mail' => $channel]);
        $this->app->instance(MenuCostAlertDispatcher::class, $dispatcher);
        $this->createAlert($user, [201], 'send', [$g->id])->assertOk();

        return [MenuCostAlertDelivery::firstOrFail(), $channel, $dispatcher];
    }

    public function test_unknown_mail_outcome_is_never_retried(): void
    {
        [$d, $channel, $dispatcher] = $this->failWith(new GraphMailOutcomeUnknownException('Outcome unknown: Microsoft Graph returned an error (HTTP 504).', 504));

        $this->assertSame('failed', $d->status);
        $this->assertStringStartsWith(MenuCostAlertDispatcher::UNKNOWN, $d->last_error);
        $this->assertNull($d->next_attempt_at, 'no automatic retry although retries are on');
        for ($h = 1; $h <= 3; $h++) {
            Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta')->addHours($h));
            $dispatcher->processDue();
        }
        $this->assertSame(0, $dispatcher->retryFailed(MenuCostAlert::first()), '"Retry failed" skips it too');
        $this->assertSame(['fin@example.test' => 1], $channel->calls);
    }

    public function test_permanent_mail_failure_is_not_retried_automatically(): void
    {
        [$d, $channel] = $this->failWith(GraphMailException::make('Not sent: the attachment is 5,2 MB.', 'too_large', 413));

        $this->assertSame('failed', $d->status);
        $this->assertStringStartsWith('GraphMailPermanentException: Not sent', $d->last_error);
        $this->assertNull($d->next_attempt_at);
        $this->assertSame(['fin@example.test' => 1], $channel->calls);
    }

    public function test_retryable_mail_failure_is_retried_automatically(): void
    {
        [$d] = $this->failWith(GraphMailException::make('Not sent: Microsoft Graph is throttling this mailbox.', 'throttled', 429));

        $this->assertStringStartsWith('GraphMailException: Not sent', $d->last_error);
        $this->assertNotNull($d->next_attempt_at);
    }

    public function test_automatic_retry_waits_for_retry_after(): void
    {
        [$d] = $this->failWith(new GraphMailException('Not sent: throttled.', 'throttled', 429, 3600));

        $this->assertEqualsWithDelta(now()->addHour()->getTimestamp(), $d->next_attempt_at->getTimestamp(), 2, 'one hour, not 5 minutes');
        $this->assertSame(300, MenuCostAlertDispatcher::retryDelay(1, new RuntimeException('x')));
        $this->assertSame(86400, MenuCostAlertDispatcher::retryDelay(1, new GraphMailException('x', 'throttled', 429, 86400)));
        $this->assertNull(MenuCostAlertDispatcher::retryDelay(1, new GraphMailException('x', 'throttled', 429, 86401)), 'never shortened');
    }

    public function test_retry_after_beyond_the_window_stops_automatic_retries(): void
    {
        [$d] = $this->failWith(new GraphMailException('Not sent: throttled.', 'throttled', 429, 2 * 86400));

        $this->assertSame('failed', $d->status);
        $this->assertNull($d->next_attempt_at, 'not retried earlier than asked');
        $this->assertStringStartsWith('Retry-After beyond 24 h, not retried automatically', $d->last_error);
        $this->assertSame(1, app(MenuCostAlertDispatcher::class)->retryFailed(MenuCostAlert::first()), '"Retry failed" is still possible');
    }

    public function test_graph_503_on_send_is_an_unknown_outcome_for_alerts(): void
    {
        [$d] = $this->failWith(new GraphMailOutcomeUnknownException('Outcome unknown: Microsoft Graph returned an error (HTTP 503).', 503));

        $this->assertStringStartsWith(MenuCostAlertDispatcher::UNKNOWN, $d->last_error);
        $this->assertNull($d->next_attempt_at);
    }

    public function test_alert_mail_through_microsoft_graph(): void
    {
        $this->emailOn(retries: true);
        $user = $this->sender();
        $g = $this->group('finance', ['fin@example.test']);
        config([
            'mail.default' => 'graph', 'mail.from.address' => 'noreply@example.test',
            'mail.mailers.graph' => ['transport' => 'graph', 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 'TestOnly~Secret_0123456789',
                'sender' => 'noreply@example.test', 'cache_store' => 'array'],
        ]);
        Mail::purge('graph');
        Http::preventStrayRequests();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3599]),
            'graph.microsoft.com/*'       => Http::sequence()->push(null, 504)->push(null, 202),
        ]);

        $this->createAlert($user, [201], 'send', [$g->id])->assertOk();
        $d = MenuCostAlertDelivery::firstOrFail();
        $this->assertStringStartsWith(MenuCostAlertDispatcher::UNKNOWN, $d->last_error);
        $this->assertStringNotContainsString('TestOnly~Secret', $d->last_error);
        $this->assertNull($d->next_attempt_at);

        // Only a confirmed resend sends it again; then Graph accepts it.
        $this->as($user)->post(route('reports.menuCostAlerts.resend', MenuCostAlert::first()), ['confirm' => 1])->assertRedirect();
        $this->assertSame('accepted', $d->fresh()->status);
        Http::assertSentCount(3); // token, 504, 202
    }

    public function test_resend_needs_confirmation_and_is_audited(): void
    {
        $this->emailOn();
        Mail::fake();
        $user = $this->sender();
        $g = $this->group('finance', ['fin@example.test']);
        $this->createAlert($user, [201], 'send', [$g->id])->assertOk();
        $alert = MenuCostAlert::firstOrFail();

        $this->as($user)->post(route('reports.menuCostAlerts.resend', $alert))->assertSessionHasErrors('confirm');
        Mail::assertSent(MenuCostAlertMail::class, 1);

        $this->as($user)->post(route('reports.menuCostAlerts.resend', $alert), ['confirm' => 1])->assertRedirect();
        Mail::assertSent(MenuCostAlertMail::class, 2);
        $this->assertSame(2, $alert->fresh()->send_count);
        $this->assertSame('menu_cost_alert.resend', StaffAuditLog::latest('id')->value('action'));
    }

    public function test_recipients_are_limited_to_authorised_groups(): void
    {
        $this->emailOn();
        Mail::fake();
        $user = $this->sender();
        $active = $this->group('finance', ['fin@example.test']);
        $inactive = $this->group('bar', ['bar@example.test'], ['active' => false]);
        $empty = MenuCostRecipientGroup::where('key', 'kitchen')->firstOrFail();

        foreach ([[$inactive->id], [$empty->id], [999]] as $groups) {
            $this->createAlert($user, [201], 'send', $groups)->assertStatus(422);
        }
        $this->createAlert($user, [201], 'send', [])->assertStatus(422);

        // A raw address in the request is ignored: only group addresses are used.
        $preview = $this->as($user)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => [201], 'query' => self::PERIOD]);
        $this->as($user)->postJson(route('reports.menuCostAlerts.store'), [
            'token' => $preview->json('token'), 'action' => 'send', 'groups' => [$active->id], 'confirm' => true,
            'emails' => ['attacker@example.test'], 'recipients' => ['attacker@example.test'],
        ])->assertOk();
        Mail::assertSent(MenuCostAlertMail::class, 1);
        Mail::assertNotSent(MenuCostAlertMail::class, fn ($m) => $m->hasTo('attacker@example.test'));
        $this->assertSame(0, MenuCostAlert::where('delivery_status', 'draft')->count());
    }

    public function test_preview_token_belongs_to_its_creator_and_send_needs_its_permission(): void
    {
        Mail::fake();
        $owner = $this->sender();
        $other = $this->sender();
        $creator = $this->staff(['reports.itemEngineering', 'reports.menuCostAlerts.create']);
        $g = $this->group('finance', ['fin@example.test']);

        $token = $this->as($owner)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => [201], 'query' => self::PERIOD])->json('token');
        $this->as($other)->postJson(route('reports.menuCostAlerts.store'), ['token' => $token, 'action' => 'draft'])->assertStatus(422);

        $preview = $this->as($creator)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => [201], 'query' => self::PERIOD]);
        $preview->assertOk()->assertJsonPath('canSend', false);
        $this->as($creator)->postJson(route('reports.menuCostAlerts.store'), [
            'token' => $preview->json('token'), 'action' => 'send', 'groups' => [$g->id], 'confirm' => true,
        ])->assertForbidden();
        $this->as($creator)->postJson(route('reports.menuCostAlerts.store'), ['token' => $preview->json('token'), 'action' => 'draft'])->assertOk();
        Mail::assertNothingSent();
    }

    public function test_permissions_protect_pages_and_actions(): void
    {
        Mail::fake();
        $sender = $this->sender();
        $this->createAlert($sender, [201], 'draft')->assertOk();
        $alert = MenuCostAlert::firstOrFail();

        $reportOnly = $this->staff(['reports.itemEngineering']);
        $this->as($reportOnly)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => [201]])->assertForbidden();
        $this->as($reportOnly)->get(route('reports.menuCostAlerts'))->assertForbidden();
        $this->as($reportOnly)->get(route('reports.menuCostAlerts.show', $alert))->assertForbidden();
        $this->as($reportOnly)->get(route('settings.menuCostAlert'))->assertForbidden();
        $this->as($reportOnly)->get(route('settings.menuCostAlert.recipients'))->assertForbidden();

        $viewer = $this->staff(['reports.menuCostAlerts']);
        $this->as($viewer)->get(route('reports.menuCostAlerts'))->assertOk()->assertSee($alert->reference);
        $this->as($viewer)->get(route('reports.menuCostAlerts.show', $alert))->assertOk()->assertSee('Bread')->assertDontSee('Save status');
        $this->as($viewer)->post(route('reports.menuCostAlerts.sendAlert', $alert), ['confirm' => 1])->assertForbidden();
        $this->as($viewer)->post(route('reports.menuCostAlerts.retry', $alert))->assertForbidden();
        $this->as($viewer)->post(route('reports.menuCostAlerts.status', $alert), ['status' => 'acknowledged'])->assertForbidden();
        $this->as($viewer)->post(route('reports.menuCostAlerts.assign', $alert), ['staff_id' => $viewer->id])->assertForbidden();

        $recipientsOnly = $this->staff(['settings.menuCostAlert.recipients']);
        $this->as($recipientsOnly)->get(route('settings.menuCostAlert.recipients'))->assertOk();
        $this->as($recipientsOnly)->get(route('settings.menuCostAlert'))->assertForbidden();
        $this->as($recipientsOnly)->put(route('settings.menuCostAlert.update'), [])->assertForbidden();

        $this->flushSession();
        $this->get(route('reports.menuCostAlerts'))->assertRedirect(); // not signed in
    }

    public function test_new_permissions_are_listed_but_never_granted_automatically(): void
    {
        $this->assertSame(0, SecurityPermission::where('route_name', 'like', '%menuCost%')->count());

        $admin = $this->staff(['settings.security']);
        $listed = $this->as($admin)->get(route('settings.security', ['staff' => $admin->id]))->assertOk()->viewData('availableRoutes');
        foreach (['reports.menuCostAlerts', 'reports.menuCostAlerts.create', 'reports.menuCostAlerts.send', 'reports.menuCostAlerts.manage', 'settings.menuCostAlert', 'settings.menuCostAlert.recipients'] as $key) {
            $this->assertArrayHasKey($key, $listed);
        }
        $this->assertSame(0, SecurityPermission::where('route_name', 'like', '%menuCost%')->count(), 'opening the page grants nothing');
    }

    public function test_acknowledge_review_resolve_and_reopen(): void
    {
        Mail::fake();
        $user = $this->sender();
        $this->createAlert($user, [201], 'draft')->assertOk();
        $alert = MenuCostAlert::firstOrFail();
        $go = fn (array $data) => $this->as($user)->post(route('reports.menuCostAlerts.status', $alert), $data);

        $go(['status' => 'acknowledged'])->assertRedirect();
        $alert->refresh();
        $this->assertSame('acknowledged', $alert->workflow_status);
        $this->assertSame($user->id, $alert->acknowledged_by);
        $this->assertNotNull($alert->acknowledged_at);

        $go(['status' => 'acknowledged'])->assertSessionHas('error');
        $go(['status' => 'under_review'])->assertRedirect();
        $go(['status' => 'resolved'])->assertSessionHasErrors('notes');
        $go(['status' => 'resolved', 'notes' => 'Portion reduced to 180 g'])->assertRedirect();
        $alert->refresh();
        $this->assertSame('resolved', $alert->workflow_status);
        $this->assertSame('Portion reduced to 180 g', $alert->resolution_notes);
        $this->assertSame($user->id, $alert->resolved_by);

        $go(['status' => 'open'])->assertRedirect();
        $this->assertSame('open', $alert->fresh()->workflow_status);
        $go(['status' => 'dismissed', 'notes' => 'Seasonal item'])->assertRedirect();
        $this->assertSame('dismissed', $alert->fresh()->workflow_status);

        $this->as($user)->post(route('reports.menuCostAlerts.assign', $alert), ['staff_id' => $user->id])->assertRedirect();
        $this->assertSame($user->id, $alert->fresh()->assigned_staff_id);

        $actions = StaffAuditLog::where('action', 'like', 'menu_cost_alert.%')->pluck('action')->all();
        foreach (['acknowledge', 'review', 'resolve', 'reopen', 'dismiss', 'assign'] as $a) {
            $this->assertContains('menu_cost_alert.' . $a, $actions);
        }
        $this->as($user)->get(route('reports.menuCostAlerts.show', $alert))->assertOk()->assertSee('Portion reduced to 180 g')->assertSee('Seasonal item');
    }

    /* ─────────────── Menu Engineering page ─────────────── */

    public function test_page_shows_cards_selection_and_alert_filters(): void
    {
        $user = $this->sender();
        $page = $this->as($user)->get(route('reports.itemEngineering', self::PERIOD))->assertOk();
        $page->assertSee('Batch cost alert')->assertSee('Select all flagged')->assertSee('Missing cost data')
            ->assertSee('Unresolved alerts')->assertSee('Data issue');

        $filtered = $this->as($user)->get(route('reports.itemEngineering', self::PERIOD + ['cost_alert' => 'missing_recipe']))->assertOk();
        $filtered->assertSee('Soda')->assertDontSee('M-BREAD');

        $fallback = $this->as($user)->get(route('reports.itemEngineering', self::PERIOD + ['cost_alert' => 'price_fallback']))->assertOk();
        $fallback->assertSee('Soda')->assertDontSee('M-PIE');

        $this->setPrice2(201, 1500);
        $critical = $this->as($user)->get(route('reports.itemEngineering', self::PERIOD + ['cost_alert' => 'critical']))->assertOk();
        $critical->assertSee('M-BREAD')->assertDontSee('D-SODA');

        // Without the create permission: badges and cards, but no selection or send controls.
        $reader = $this->staff(['reports.itemEngineering']);
        $this->as($reader)->get(route('reports.itemEngineering', self::PERIOD))->assertOk()
            ->assertSee('Missing cost data')->assertDontSee('Batch cost alert');
    }

    public function test_purchasing_view_and_export_still_work(): void
    {
        $user = $this->sender();
        $this->as($user)->get(route('reports.itemEngineering', ['view' => 'purchasing']))->assertOk()->assertSee('Flour')->assertDontSee('Batch cost alert');
        $this->as($user)->get(route('reports.itemEngineering.export', self::PERIOD))->assertOk();
        $this->as($user)->get(route('reports.itemEngineering.export', self::PERIOD + ['cost_alert' => 'missing_recipe']))->assertOk();
    }

    /* ─────────────── snapshots and cost increases ─────────────── */

    public function test_snapshots_are_deduplicated_and_detect_cost_increases(): void
    {
        $snapshots = app(MenuCostSnapshots::class);
        $service = app(MenuCostAlertService::class);
        $record = function () use ($snapshots, $service) {
            [$f, , $rows] = $this->rows();
            $evals = $service->evaluateRows($rows->values(), $f['price_level'], $f['basis']);

            return $snapshots->record($rows->values(), $evals, $f['price_level'], $f['basis'], now());
        };

        Carbon::setTestNow(Carbon::parse('2026-10-30 22:00:00', 'Asia/Jakarta'));
        $first = $record();
        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, $record(), 'unchanged state is not stored again');
        $this->assertFalse(MenuCostSnapshot::where('item_code', 'M-PIE')->value('complete'), 'incomplete stored as such');

        // Flour 12 000 → 15 000: dough 12 500/kg, bread (6 250 + 1 500) ÷ 4 = 1 937,5 (+15,7 %)
        DB::connection('reports_mysql')->table('tbl_items')->where('id', 101)->update(['averageCost' => 15000]);
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta'));
        $bread = $this->evaluate('M-BREAD');

        $this->assertContains('cost_increase', $bread['reasons']);
        $this->assertEqualsWithDelta(15.67, $bread['change']['cost_change_pct'], 0.01);
        $this->assertSame(['Dough', 'Flour'], array_column($bread['change']['ingredients'], 'name'), 'cost drivers, largest first');
        $this->assertNull($this->evaluate('M-PIE')['change'], 'incomplete calculations are never compared');

        $user = $this->sender();
        $page = $this->as($user)->get(route('reports.itemEngineering', self::PERIOD + ['cost_alert' => 'increased']))->assertOk();
        $page->assertSee('M-BREAD')->assertDontSee('M-PIE')->assertSee('cost +15,7%');
        $this->assertGreaterThan(0, $record(), 'a changed state is stored');
    }

    public function test_snapshot_retention_limits_age_and_count(): void
    {
        $this->enable(['snapshot_retention_days' => 30, 'snapshot_max_per_item' => 5]);
        $this->app->forgetInstance(MenuCostSettings::class);
        $row = ['item_code' => 'X', 'item_name' => 'X', 'price_level' => 2, 'cost_basis' => 'average', 'price' => 1, 'price_source' => 'price2',
            'cost' => 1, 'complete' => true, 'state_hash' => 'h', 'created_at' => now()];
        $db = DB::connection('mysql')->table('menu_cost_snapshots');
        $db->insert($row + ['item_id' => 1, 'calculated_at' => now()->subDays(40)]);
        for ($d = 0; $d < 8; $d++) {
            $db->insert($row + ['item_id' => 2, 'calculated_at' => now()->subDays($d)]);
        }

        $removed = app(MenuCostSnapshots::class)->prune();

        $this->assertSame(4, $removed);
        $this->assertSame(0, MenuCostSnapshot::where('item_id', 1)->count());
        $this->assertSame(5, MenuCostSnapshot::where('item_id', 2)->count());
        $this->assertSame(now()->toDateString(), Carbon::parse(MenuCostSnapshot::where('item_id', 2)->max('calculated_at'))->toDateString(), 'the newest are kept');
    }

    /* ─────────────── duplicate prevention ─────────────── */

    public function test_duplicate_prevention_is_atomic_and_allows_real_changes(): void
    {
        $d = app(MenuCostDeduplicator::class);
        $fp = MenuCostDeduplicator::fingerprint(201, 'high', 60, 'high', 2, 'average');

        $this->assertTrue($d->claim($fp, 201, 'high', 'high', 1000));
        $this->assertFalse($d->claim($fp, 201, 'high', 'high', 1000), 'a second (concurrent) run cannot claim the same event');
        $this->assertFalse($d->claim($fp, 201, 'high', 'high', 1020), 'small change, unchanged issue');

        Carbon::setTestNow(now()->addHours(2));
        $this->assertFalse($d->claim($fp, 201, 'high', 'high', 1200), 'significant change but still in the cooldown');
        Carbon::setTestNow(now()->addHours(25));
        $this->assertTrue($d->claim($fp, 201, 'high', 'high', 1200), 'significant change after the cooldown');

        $d->clearMissing([201], []);
        $this->assertTrue($d->claim($fp, 201, 'high', 'high', 1200), 'a resolved issue that reappears');

        $critical = MenuCostDeduplicator::fingerprint(201, 'critical', 0, 'critical', 2, 'average');
        $this->assertNotSame($fp, $critical, 'more severe = new fingerprint');
        $this->assertNotSame($fp, MenuCostDeduplicator::fingerprint(201, 'high', 55, 'high', 2, 'average'), 'another threshold = new fingerprint');
    }

    /* ─────────────── scheduled alerts and protections ─────────────── */

    public function test_automatic_work_is_off_by_default_and_reads_nothing(): void
    {
        $this->assertFalse(app(MenuCostSettings::class)->get('auto_enabled'));
        $this->assertFalse(app(MenuCostSettings::class)->get('snapshots_enabled'));

        $result = null;
        $sql = $this->quinosStatements(function () use (&$result) {
            $result = $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'), force: true);
        });

        $this->assertSame('disabled', $result['status']);
        $this->assertSame([], $sql);
        $this->assertSame(0, MenuCostAlert::count());
    }

    public function test_scheduled_run_is_held_back_in_operating_hours(): void
    {
        $this->enable(['auto_enabled' => true, 'daily_digest' => true, 'require_eod' => false]);
        $this->closeEod(self::TODAY);

        $result = $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 10:00', 'Asia/Jakarta'), force: true);

        $this->assertSame('skipped', $result['status']);
        $this->assertStringContainsString('processing windows', $result['message']);
        $this->assertSame(0, MenuCostAlert::count());
    }

    public function test_scheduled_run_respects_quinos_and_background_protection(): void
    {
        $this->enable(['auto_enabled' => true, 'daily_digest' => true]);
        $this->closeEod(self::TODAY);
        $at = CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta');
        $probe = app(ReportQueryProbe::class);

        $probe->busy = 1;
        $this->assertStringContainsString('still running', $this->automation()->run($at)['message']);
        $probe->busy = 0;

        $probe->unverifiable = true;
        $this->assertStringContainsString('cannot be verified', $this->automation()->run($at)['message']);
        $probe->unverifiable = false;

        $probe->quinosUp = false;
        $this->assertStringContainsString('unreachable', $this->automation()->run($at)['message']);
        $probe->quinosUp = true;

        $release = app(ReportCacheManager::class)->gate()->acquireSlot('heavy', ['report' => 'other', 'trigger' => 'schedule', 'weight' => 'heavy']);
        $this->assertNotNull($release);
        $result = $this->automation()->run($at);
        $this->assertSame('skipped', $result['status']);
        $this->assertStringContainsString('background limit', $result['message']);
        $release();

        $this->assertSame(0, MenuCostAlert::count());
    }

    public function test_concurrent_scheduled_runs_do_not_overlap(): void
    {
        $this->enable(['auto_enabled' => true, 'daily_digest' => true]);
        $this->closeEod(self::TODAY);
        $lock = app(ReportCacheManager::class)->store()->lock('gfs:menu-cost:run', 3600);
        $this->assertTrue($lock->get());

        $result = $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'));

        $this->assertSame('skipped', $result['status']);
        $this->assertStringContainsString('Another menu cost run', $result['message']);
        $lock->release();
    }

    public function test_scheduled_digest_and_detection_with_duplicate_prevention(): void
    {
        $this->emailOn();
        Mail::fake();
        $this->setPrice2(201, 2500); // bread 67 % → high
        $this->group('management', ['gm@example.test'], ['receives_daily' => true]);
        $this->enable(['auto_enabled' => true, 'snapshots_enabled' => true, 'daily_digest' => true, 'notify_new_flagged' => true]);
        $this->closeEod(self::TODAY);
        $this->closeEod('2026-11-01');

        $day1 = $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'));
        $this->assertSame('done', $day1['status'], $day1['message']);
        $this->assertSame(['detection', 'digest'], MenuCostAlert::orderBy('id')->pluck('type')->all());
        $detection = MenuCostAlert::where('type', 'detection')->firstOrFail();
        $this->assertSame('schedule', $detection->source);
        $this->assertSame('System', $detection->sender_name);
        $this->assertSame(['M-BREAD'], $detection->items()->pluck('item_code')->all());
        $this->assertSame('sent', $detection->delivery_status);
        $this->assertGreaterThan(0, MenuCostSnapshot::count());
        Mail::assertSent(MenuCostAlertMail::class, 2);

        $again = $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 22:00', 'Asia/Jakarta'));
        $this->assertSame('idle', $again['status'], 'the daily task runs once a day');

        $day2 = $this->automation()->run(CarbonImmutable::parse('2026-11-01 21:00', 'Asia/Jakarta'));
        $this->assertSame('done', $day2['status']);
        $this->assertSame(1, MenuCostAlert::where('type', 'detection')->count(), 'an unchanged issue is not alerted again');
        $this->assertSame(2, MenuCostAlert::where('type', 'digest')->count(), 'the digest itself is daily');
    }

    public function test_dry_run_calculates_but_stores_and_sends_nothing(): void
    {
        Mail::fake();
        $this->setPrice2(201, 1500);
        $this->group('management', ['gm@example.test'], ['receives_daily' => true]);
        $this->enable(['auto_enabled' => true, 'snapshots_enabled' => true, 'daily_digest' => true, 'notify_new_critical' => true]);
        $this->closeEod(self::TODAY);
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 21:00:00', 'Asia/Jakarta')); // inside the after-EOD window
        $this->app->forgetInstance(MenuCostSettings::class);

        $this->artisan('menu-cost:run', ['--dry-run' => true, '--force' => true])
            ->expectsOutputToContain('DRY-RUN: Calculated 3 items')
            ->assertSuccessful();

        $this->assertSame(0, MenuCostAlert::count());
        $this->assertSame(0, MenuCostSnapshot::count());
        $this->assertSame(0, DB::connection('mysql')->table('menu_cost_alert_events')->count());
        Mail::assertNothingSent();
    }

    public function test_scheduled_alerts_without_recipients_are_stored_but_not_sent(): void
    {
        Mail::fake();
        $this->setPrice2(201, 1500);
        $this->enable(['auto_enabled' => true, 'notify_new_critical' => true]);
        $this->closeEod(self::TODAY);

        $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'));

        $alert = MenuCostAlert::firstOrFail();
        $this->assertSame('critical', $alert->severity);
        $this->assertSame('draft', $alert->delivery_status);
        Mail::assertNothingSent();
    }

    public function test_quinos_is_only_read_during_the_whole_flow(): void
    {
        $this->emailOn();
        Mail::fake();
        $this->setPrice2(201, 2500);
        $user = $this->sender();
        $g = $this->group('finance', ['fin@example.test'], ['receives_daily' => true]);
        $this->enable(['auto_enabled' => true, 'snapshots_enabled' => true, 'daily_digest' => true, 'notify_new_flagged' => true]);
        $this->closeEod(self::TODAY);

        $sql = $this->quinosStatements(function () use ($user, $g) {
            $this->as($user)->get(route('reports.itemEngineering', self::PERIOD))->assertOk();
            $this->createAlert($user, [201, 202], 'send', [$g->id])->assertOk();
            $alert = MenuCostAlert::firstOrFail();
            $this->as($user)->post(route('reports.menuCostAlerts.status', $alert), ['status' => 'acknowledged']);
            $this->as($user)->get(route('reports.menuCostAlerts.show', $alert))->assertOk();
            $this->automation()->run(CarbonImmutable::parse(self::TODAY . ' 21:00', 'Asia/Jakarta'));
        });

        $this->assertNotEmpty($sql);
        foreach ($sql as $statement) {
            $this->assertMatchesRegularExpression('/^(select|show)\b/', $statement, 'only reads on Quinos');
        }
        $this->assertSame(0, DB::connection('reports_mysql')->table('sqlite_master')->where('name', 'like', 'menu_cost%')->count(), 'no alert table in Quinos');
    }

    /* ─────────────── settings ─────────────── */

    public function test_settings_are_validated_and_audited(): void
    {
        $admin = $this->staff(['settings.menuCostAlert', 'settings.menuCostAlert.recipients']);
        $base = ['warning_pct' => 45, 'high_pct' => 60, 'increase_pct' => 10, 'daily_time' => '21:00', 'weekly_day' => 1, 'weekly_time' => '07:00',
            'reminder_days' => 3, 'digest_period_days' => 7, 'digest_max_items' => 100, 'cooldown_hours' => 24, 'significant_change_pct' => 5,
            'max_delivery_attempts' => 3, 'snapshot_retention_days' => 180, 'snapshot_max_per_item' => 60];

        $this->as($admin)->get(route('settings.menuCostAlert'))->assertOk()->assertSee('E-mail delivery (master switch)')->assertSee('Automatic detection')->assertSee('Report target');
        $this->as($admin)->put(route('settings.menuCostAlert.update'), ['high_pct' => 40] + $base)->assertSessionHasErrors('high_pct');
        $this->as($admin)->put(route('settings.menuCostAlert.update'), ['daily_time' => '25:00'] + $base)->assertSessionHasErrors('daily_time');
        $this->as($admin)->put(route('settings.menuCostAlert.update'), ['warning_pct' => 40] + $base)->assertSessionHasNoErrors();
        $this->assertSame('40', AppSetting::get('menu_cost.warning_pct'));
        $this->assertSame('0', AppSetting::get('menu_cost.auto_enabled'), 'unticked stays off');
        $this->assertSame('menu_cost_alert.policy', StaffAuditLog::latest('id')->value('action'));

        $policy = fn (array $d) => $this->as($admin)->post(route('settings.menuCostAlert.policy.store'), $d);
        $policy(['scope' => 'category', 'category_id' => 10])->assertSessionHasErrors('warning_pct');
        $policy(['scope' => 'category', 'category_id' => 10, 'warning_pct' => 50, 'high_pct' => 40])->assertSessionHasErrors('high_pct');
        $policy(['scope' => 'item', 'item_code' => 'NOPE', 'warning_pct' => 30])->assertSessionHasErrors('item_code');
        $policy(['scope' => 'item', 'item_code' => 'M-BREAD', 'warning_pct' => 30])->assertSessionHasNoErrors();
        $this->assertSame('Bread (M-BREAD)', MenuCostPolicy::where('scope', 'item')->value('scope_name'));

        $finance = MenuCostRecipientGroup::where('key', 'finance')->firstOrFail();
        $this->as($admin)->put(route('settings.menuCostAlert.recipients.update', $finance), ['name' => 'x', 'emails' => 'not-an-address'])->assertSessionHasErrors('emails');
        $this->as($admin)->put(route('settings.menuCostAlert.recipients.update', $finance), ['name' => 'x', 'emails' => 'A@Example.test, b@example.test', 'active' => 1])->assertSessionHasNoErrors();
        $finance->refresh();
        $this->assertSame(['a@example.test', 'b@example.test'], $finance->addresses());
        $this->assertSame('Finance / Accounting', $finance->name, 'standard groups keep their names');
        $log = StaffAuditLog::latest('id')->first();
        $this->assertSame('menu_cost_alert.recipients', $log->action);
        $this->assertStringNotContainsString('example.test', $log->description, 'audit records counts, not addresses');

        $this->as($admin)->delete(route('settings.menuCostAlert.recipients.destroy', $finance))->assertSessionHas('error');
    }

    public function test_default_recipient_groups_have_no_invented_addresses(): void
    {
        $groups = MenuCostRecipientGroup::orderBy('id')->get();
        $this->assertSame(['finance', 'purchasing', 'kitchen', 'bar', 'store', 'management'], $groups->pluck('key')->all());
        foreach ($groups as $g) {
            $this->assertSame([], $g->addresses());
            $this->assertFalse($g->receives_daily);
        }
        $this->assertCount(0, MenuCostRecipientGroup::sendable());
    }

    public function test_daily_cost_alert_schedule_is_unchanged_and_independent(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => [$e->command, $e->expression]);
        $daily = $events->first(fn ($e) => str_contains((string) $e[0], 'cost:check-daily'));
        $menu = $events->first(fn ($e) => str_contains((string) $e[0], 'menu-cost:run'));

        $this->assertNotNull($daily, 'Daily Cost Alert still scheduled');
        $this->assertSame('*/30 * * * *', $daily[1], 'unchanged from before this feature');
        $this->assertSame('3-53/10 * * * *', $menu[1]);
        $this->assertNull(\Illuminate\Support\Facades\Cache::get('cost_alert_sent_' . self::TODAY));
    }
}

/** Test channel: records calls and fails for chosen recipients. Never sends anything. */
class FakeAlertChannel implements AlertChannel
{
    /** @var array<string, int> */
    public array $calls = [];

    public function __construct(public array $failing = [], public ?\Throwable $exception = null)
    {
    }

    public function key(): string
    {
        return 'mail';
    }

    public function deliver(MenuCostAlert $alert, MenuCostAlertDelivery $delivery): void
    {
        $this->calls[$delivery->recipient] = ($this->calls[$delivery->recipient] ?? 0) + 1;
        if (in_array($delivery->recipient, $this->failing, true)) {
            throw $this->exception ?? new RuntimeException('550 mailbox unavailable');
        }
    }
}
