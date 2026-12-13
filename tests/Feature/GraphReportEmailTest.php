<?php

namespace Tests\Feature;

use App\Models\ReportEmailLog;
use App\Models\ReportSchedule;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\ReportMailer;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Console\Commands\SendScheduledReports;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Scheduled and on-demand report e-mails through Microsoft Graph: what is recorded and whether the
 * schedule tries again. Report files are stand-ins (no Quinos query) and every HTTP call is faked.
 */
class GraphReportEmailTest extends TestCase
{
    use IsolatedReportDatabases;

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse('2026-12-13 08:00:00', 'Asia/Jakarta'));
        config([
            'mail.default'       => 'graph',
            'mail.from.address'  => 'noreply@example.test',
            'mail.mailers.graph' => ['transport' => 'graph', 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 'TestOnly~Secret_0123456789',
                'sender' => 'noreply@example.test', 'cache_store' => 'array'],
        ]);
        Mail::purge('graph');
        Http::preventStrayRequests();
        $this->app->instance(ReportMailer::class, new StubReportMailer());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function graph(mixed $response): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3599]),
            'graph.microsoft.com/*'       => $response,
        ]);
    }

    private function schedule(): ReportSchedule
    {
        return ReportSchedule::create([
            'name' => 'Daily sales', 'enabled' => true, 'reports' => ['summarySales'], 'recipients' => 'fin@example.test',
            'frequency' => 'daily', 'day' => null, 'send_time' => '07:00', 'period' => 'yesterday',
        ]);
    }

    private function runSchedules(ReportSchedule $s): ReportSchedule
    {
        $this->artisan('reports:email-scheduled')->run();

        return $s->fresh();
    }

    public function test_accepted_is_logged_as_sent_and_the_day_is_done(): void
    {
        $this->graph(Http::response(null, 202, ['request-id' => 'req-1']));
        $s = $this->runSchedules($this->schedule());

        $this->assertSame('sent', ReportEmailLog::sole()->status);
        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString());
        $this->assertStringContainsString('Accepted (', $s->last_result);
        $this->assertStringContainsString('accepted by the mail service for fin@example.test', $s->last_result);
        $this->assertStringNotContainsStringIgnoringCase('delivered', $s->last_result);
        $attachment = json_decode(Http::recorded()[1][0]->body(), true)['message']['attachments'][0];
        $this->assertSame('summary_sales.xlsx', $attachment['name']);
        $this->assertSame(StubReportMailer::DATA, base64_decode($attachment['contentBytes']));
    }

    public function test_unknown_outcome_is_logged_and_never_sent_again_automatically(): void
    {
        $this->graph(Http::response(null, 504));
        $s = $this->runSchedules($this->schedule());

        $log = ReportEmailLog::sole();
        $this->assertSame('unknown', $log->status);
        $this->assertStringStartsWith('Outcome unknown', $log->error);
        $this->assertSame('2026-12-13', $s->last_sent_on?->toDateString(), 'the day is settled: no second copy');
        $this->assertStringContainsString('outcome unknown for fin@example.test', $s->last_result);

        Carbon::setTestNow(now()->addMinutes(5));
        $this->runSchedules($s);
        $this->assertSame(1, ReportEmailLog::count(), 'not resent on the next run');
    }

    public function test_permanent_failure_settles_the_day_with_its_reason(): void
    {
        $this->graph(Http::response(['error' => ['code' => 'ErrorAccessDenied']], 403));
        $s = $this->runSchedules($this->schedule());

        $this->assertSame('failed', ReportEmailLog::sole()->status);
        $this->assertSame('2026-12-13', $s->last_sent_on?->toDateString(), 'it would fail again every 5 minutes');
        $this->assertStringContainsString('Mail.Send', $s->last_result);
    }

    public function test_temporary_failure_is_retried_after_the_backoff(): void
    {
        $this->graph(Http::sequence()->push(null, 429)->push(null, 202));
        $s = $this->runSchedules($this->schedule());

        $this->assertNull($s->last_sent_on, 'nothing accepted: tried again');
        $this->assertStringContainsString('Not accepted', $s->last_result);
        $this->assertStringContainsString('retry at 08:15, attempt 2 of 3', $s->last_result);

        Carbon::setTestNow(now()->addMinutes(5));
        $this->runSchedules($s);
        $this->assertSame(1, ReportEmailLog::count(), 'waits for the backoff, not every 5 minutes');

        Carbon::setTestNow(now()->addMinutes(10));
        $s = $this->runSchedules($s);
        $this->assertSame(['failed', 'sent'], ReportEmailLog::orderBy('id')->pluck('status')->all());
        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString());
        $this->assertNull(Cache::get(\App\Console\Commands\SendScheduledReports::retryKey($s)));
    }

    /** Graph answers per recipient: $plan['a@…'] = [status of 1st attempt, status of 2nd, …]. */
    private function graphPerRecipient(array $plan, array $headers = []): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3599]),
            'graph.microsoft.com/*'       => function (Request $r) use (&$plan, $headers) {
                $to = json_decode($r->body(), true)['message']['toRecipients'][0]['emailAddress']['address'];
                $status = array_shift($plan[$to]) ?? 202;

                return Http::response(null, $status, $headers);
            },
        ]);
    }

    private function sentTo(string $email): int
    {
        return ReportEmailLog::where('recipient', $email)->count();
    }

    public function test_partial_failure_retries_only_the_failed_recipient(): void
    {
        $this->graphPerRecipient(['ok@example.test' => [202], 'busy@example.test' => [429, 202]]);
        $s = $this->schedule();
        $s->update(['recipients' => 'ok@example.test, busy@example.test']);

        $s = $this->runSchedules($s);
        $this->assertNull($s->last_sent_on, 'one recipient still waits for its retry');
        $this->assertStringContainsString('Partly accepted', $s->last_result);
        $this->assertStringContainsString('failed for busy@example.test (temporary: retry at 08:15', $s->last_result);

        Carbon::setTestNow(now()->addMinutes(15));
        $s = $this->runSchedules($s);
        $this->assertSame(1, $this->sentTo('ok@example.test'), 'never e-mailed twice');
        $this->assertSame(2, $this->sentTo('busy@example.test'));
        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString());

        Carbon::setTestNow(now()->addHour());
        $this->runSchedules($s);
        $this->assertSame(3, ReportEmailLog::count(), 'finished for the day');
    }

    public function test_unknown_and_permanent_recipients_are_not_in_the_retry(): void
    {
        $this->graphPerRecipient(['u@example.test' => [504], 'p@example.test' => [403], 't@example.test' => [429, 202]]);
        $s = $this->schedule();
        $s->update(['recipients' => 'u@example.test, p@example.test, t@example.test']);

        $s = $this->runSchedules($s);
        $this->assertStringContainsString('outcome unknown for u@example.test', $s->last_result);
        $this->assertStringContainsString('failed for p@example.test (not retried automatically)', $s->last_result);

        Carbon::setTestNow(now()->addMinutes(15));
        $this->runSchedules($s);
        $this->assertSame([1, 1, 2], [$this->sentTo('u@example.test'), $this->sentTo('p@example.test'), $this->sentTo('t@example.test')]);
    }

    public function test_temporary_failures_stop_after_three_attempts(): void
    {
        $this->graph(Http::response(null, 429));
        $s = $this->schedule();

        for ($i = 0; $i < 30; $i++) {
            $s = $this->runSchedules($s);
            Carbon::setTestNow(now()->addMinutes(5));
        }

        $this->assertSame(\App\Console\Commands\SendScheduledReports::MAX_ATTEMPTS, ReportEmailLog::count());
        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString());
        $this->assertStringContainsString('no retries left today (3 of 3 attempts)', $s->last_result);
        $this->assertSame(['failed'], ReportEmailLog::distinct()->pluck('status')->all(), 'stays visible as failed');
    }

    public function test_retry_after_is_respected(): void
    {
        $this->graphPerRecipient(['fin@example.test' => [429, 202]], ['Retry-After' => '3600']);
        $s = $this->runSchedules($this->schedule());
        $this->assertStringContainsString('retry at 09:00', $s->last_result, 'one hour, not the 15-minute backoff');

        Carbon::setTestNow(now()->addMinutes(55));
        $this->runSchedules($s);
        $this->assertSame(1, ReportEmailLog::count());

        Carbon::setTestNow(now()->addMinutes(5));
        $this->runSchedules($s);
        $this->assertSame(2, ReportEmailLog::count());
    }

    public function test_send_now_takes_settled_recipients_off_the_retry_list(): void
    {
        $this->graphPerRecipient(['fin@example.test' => [429, 202]]);
        $s = $this->runSchedules($this->schedule());
        $this->assertNotNull(Cache::get(\App\Console\Commands\SendScheduledReports::retryKey($s)));

        $this->artisan('reports:email-scheduled', ['--id' => $s->id, '--force' => true])->run();
        $this->assertNull(Cache::get(\App\Console\Commands\SendScheduledReports::retryKey($s)));
        $this->assertSame('2026-12-13', $s->fresh()->last_sent_on->toDateString());

        Carbon::setTestNow(now()->addMinutes(20));
        $this->runSchedules($s);
        $this->assertSame(2, ReportEmailLog::count(), 'the automatic retry does not send a third copy');
    }

    public function test_graph_503_is_an_unknown_outcome_and_not_retried(): void
    {
        $this->graph(Http::response(null, 503, ['Retry-After' => '60']));
        $s = $this->runSchedules($this->schedule());

        $this->assertSame('unknown', ReportEmailLog::sole()->status);
        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString());
        Carbon::setTestNow(now()->addHour());
        $this->runSchedules($s);
        $this->assertSame(1, ReportEmailLog::count());
    }

    public function test_a_long_retry_after_is_never_shortened(): void
    {
        $this->graphPerRecipient(['fin@example.test' => [429, 202]], ['Retry-After' => (string) (10 * 3600)]);
        $s = $this->runSchedules($this->schedule());

        $this->assertStringContainsString('retry at 18:00', $s->last_result, 'ten hours, as asked');
        Carbon::setTestNow(Carbon::parse('2026-12-13 17:55:00', 'Asia/Jakarta'));
        $this->runSchedules($s);
        $this->assertSame(1, ReportEmailLog::count());
        Carbon::setTestNow(Carbon::parse('2026-12-13 18:00:00', 'Asia/Jakarta'));
        $this->runSchedules($s);
        $this->assertSame(2, ReportEmailLog::count());
    }

    public function test_a_retry_after_beyond_midnight_stops_the_retry_instead_of_shortening_it(): void
    {
        $this->graphPerRecipient(['fin@example.test' => [429, 202]], ['Retry-After' => (string) (20 * 3600)]);
        $s = $this->runSchedules($this->schedule());

        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString(), 'finished for today');
        $this->assertStringContainsString('not retried: the mail service asked to wait until 14 Dec 04:00', $s->last_result);
        $this->assertNull(Cache::get(SendScheduledReports::retryKey($s)));
        Carbon::setTestNow(now()->addHours(10));
        $this->runSchedules($s);
        $this->assertSame(1, ReportEmailLog::count());
    }

    public function test_a_schedule_being_sent_is_not_sent_again_at_the_same_time(): void
    {
        $this->graph(Http::response(null, 202));
        $s = $this->schedule();
        $lock = Cache::lock(SendScheduledReports::lockKey($s), 60);
        $this->assertTrue($lock->get());

        $this->artisan('reports:email-scheduled')->expectsOutputToContain('being sent by another process')->assertSuccessful();
        $this->artisan('reports:email-scheduled', ['--id' => $s->id, '--force' => true])->assertFailed();
        $this->assertSame(0, ReportEmailLog::count());
        $this->assertNull($s->fresh()->last_sent_on, 'still due');

        $lock->release();
        $this->runSchedules($s);
        $this->assertSame(1, ReportEmailLog::count());
        $this->assertTrue(Cache::lock(SendScheduledReports::lockKey($s), 60)->get(), 'released after the send');
    }

    public function test_the_scheduler_never_overlaps_the_command(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'reports:email-scheduled'));

        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_missing_retry_state_fails_safe_without_resending(): void
    {
        $this->graphPerRecipient(['ok@example.test' => [202], 'busy@example.test' => [429, 202]]);
        $s = $this->schedule();
        $s->update(['recipients' => 'ok@example.test, busy@example.test']);
        $s = $this->runSchedules($s);
        $this->assertNull($s->last_sent_on);

        Cache::forget(SendScheduledReports::retryKey($s)); // cache emptied
        Carbon::setTestNow(now()->addMinutes(20));
        $s = $this->runSchedules($s);

        $this->assertSame(2, ReportEmailLog::count(), 'nobody e-mailed again, not even the accepted recipient');
        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString());
        $this->assertStringContainsString('retry information is missing', $s->last_result);
        $this->assertStringContainsString('use Send now if needed', $s->last_result);
    }

    public function test_send_now_earlier_today_does_not_block_the_automatic_send(): void
    {
        $this->graph(Http::response(null, 202));
        $s = $this->schedule();
        $this->artisan('reports:email-scheduled', ['--id' => $s->id, '--force' => true, '--by' => 'Fin'])->run();
        $this->assertNull($s->fresh()->last_sent_on);

        $s = $this->runSchedules($s);
        $this->assertSame(2, ReportEmailLog::count(), 'the daily automatic send still goes out');
        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString());
    }

    public function test_retry_state_survives_a_restart_on_the_database_cache(): void
    {
        config(['cache.default' => 'database']);
        Cache::forgetDriver('database');
        $this->graphPerRecipient(['fin@example.test' => [429, 202]]);
        $s = $this->runSchedules($this->schedule());
        $this->assertTrue(DB::table('cache')->where('key', 'like', '%report-schedule:' . $s->id . ':2026-12-13:retry')->exists(),
            'stored in the app database, not in process memory');

        // Container restart: no in-process state left.
        Cache::forgetDriver('database');
        app()->forgetInstance('cache.store');
        Carbon::setTestNow(now()->addMinutes(15));
        $s = $this->runSchedules($s);

        $this->assertSame(['failed', 'sent'], ReportEmailLog::orderBy('id')->pluck('status')->all());
        $this->assertSame('2026-12-13', $s->last_sent_on->toDateString());
        $this->assertFalse(DB::table('cache_locks')->exists(), 'the per-schedule lock was released');
    }

    public function test_send_now_reports_unknown_outcome_without_claiming_delivery(): void
    {
        $this->graph(Http::response(null, 502));
        $user = StaffUser::create(['name' => 'Fin', 'username' => 'fin' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => 'reports.email', 'can_view' => true]);
        SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => 'summarySales.index', 'can_view' => true]);

        $response = $this->withSession(['staff_user_id' => $user->id])->post(route('reports.email.send'), [
            'reports' => ['summarySales'], 'recipients' => 'fin@example.test', 'start' => '2026-12-12', 'end' => '2026-12-12',
        ]);

        $response->assertRedirect();
        $response->assertSessionMissing('success');
        $this->assertStringContainsString('Outcome unknown for: fin@example.test', (string) session('error'));
        $this->assertStringContainsString('check with them before sending it again', (string) session('error'));
        $this->assertSame('unknown', ReportEmailLog::sole()->status);
    }

    public function test_history_shows_unknown_outcomes_and_says_sent_is_not_delivered(): void
    {
        $this->graph(Http::response(null, 504));
        $this->runSchedules($this->schedule());
        $user = StaffUser::create(['name' => 'Admin', 'username' => 'adm' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => 'settings.reportSchedule', 'can_view' => true]);
        SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => 'settings.reportSchedule.history', 'can_view' => true]);

        $this->withSession(['staff_user_id' => $user->id])->get(route('settings.reportSchedule.history', ['status' => 'unknown']))
            ->assertOk()->assertSee('Outcome unknown')->assertSee('not that it reached the inbox', false);
        $this->withSession(['staff_user_id' => $user->id])->get(route('settings.reportSchedule'))
            ->assertOk()->assertSee('1 outcome unknown');
    }
}

/** Builds no real report: one small stand-in XLSX file, so no Quinos query runs. */
class StubReportMailer extends ReportMailer
{
    public const DATA = "PK\x03\x04 stand-in workbook";

    public function build(string $key, Carbon $from, Carbon $to, array $params = []): array
    {
        return ['name' => 'summary_sales.xlsx', 'data' => self::DATA, 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
    }
}
