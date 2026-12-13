<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * php artisan mail:graph-test. Every HTTP call is faked and stray requests are refused: nothing reaches
 * Microsoft and no e-mail is sent.
 */
class GraphMailTestCommandTest extends TestCase
{
    private const SECRET = 'TestOnly~ClientSecret_0123456789abcdef';
    private const TOKEN = 'eyJ0eXAi.test-access-token.signature';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'mail.default'       => 'smtp',
            'mail.from.address'  => 'noreply@example.test',
            'mail.mailers.graph' => ['transport' => 'graph', 'tenant_id' => 'tenant-id', 'client_id' => 'client-id', 'client_secret' => self::SECRET,
                'sender' => 'noreply@example.test', 'connect_timeout' => 10, 'timeout' => 30, 'cache_store' => 'array'],
        ]);
        Mail::purge('graph');
    }

    private function fake(int $graphStatus = 202): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => self::TOKEN, 'expires_in' => 3599]),
            'graph.microsoft.com/*'       => Http::response(null, $graphStatus, ['request-id' => 'req-789']),
        ]);
    }

    private function runCommand(array $options): array
    {
        $exit = Artisan::call('mail:graph-test', $options + ['--no-interaction' => true]);

        return [$exit, Artisan::output()];
    }

    private function graphRequests(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'graph.microsoft.com'))->count();
    }

    public function test_dry_run_contacts_nobody(): void
    {
        $this->fake();
        [$exit, $out] = $this->runCommand(['--dry-run' => true, '--to' => 'it@example.test']);

        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('Nothing was sent and Microsoft was not contacted', $out);
        $this->assertStringContainsString('GRAPH_MAIL_CLIENT_SECRET       set', $out);
        Http::assertNothingSent();
        $this->assertStringNotContainsString(self::SECRET, $out);
    }

    public function test_missing_settings_and_wrong_from_fail_without_network(): void
    {
        $this->fake();
        config(['mail.mailers.graph.client_secret' => null, 'mail.from.address' => 'other@example.test']);

        [$exit, $out] = $this->runCommand(['--dry-run' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('GRAPH_MAIL_CLIENT_SECRET is not set', $out);
        $this->assertStringContainsString('MAIL_FROM_ADDRESS must be the authorised sender', $out);
        Http::assertNothingSent();
    }

    public function test_check_token_gets_a_token_and_sends_no_email(): void
    {
        $this->fake();
        [$exit, $out] = $this->runCommand(['--check-token' => true, '--to' => 'it@example.test']);

        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('Step 1, access token: OK', $out);
        $this->assertStringContainsString('No e-mail sent yet', $out);
        $this->assertSame(0, $this->graphRequests());
        $this->assertStringNotContainsString(self::TOKEN, $out);
        $this->assertStringNotContainsString(self::SECRET, $out);
    }

    public function test_without_confirmation_nothing_is_sent(): void
    {
        $this->fake();
        [$exit, $out] = $this->runCommand(['--to' => 'it@example.test']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Not sent', $out);
        $this->assertSame(0, $this->graphRequests());
    }

    public function test_send_reports_accepted_for_processing_not_delivered(): void
    {
        $this->fake();
        [$exit, $out] = $this->runCommand(['--to' => 'it@example.test', '--yes' => true]);

        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('ACCEPTED for processing by Microsoft Graph (HTTP 202), request-id req-789', $out);
        $this->assertStringContainsString('Accepted is not delivered', $out);
        $this->assertStringNotContainsString('delivered.', strtolower($out));
        $this->assertSame(1, $this->graphRequests());
        Http::assertSent(fn (Request $r) => !str_contains($r->url(), 'graph.microsoft.com')
            || json_decode($r->body(), true)['message']['toRecipients'][0]['emailAddress']['address'] === 'it@example.test');
        $this->assertStringNotContainsString(self::TOKEN, $out);
        $this->assertStringNotContainsString(self::SECRET, $out);
        $this->assertSame('smtp', config('mail.default'), 'the default mailer is left as it is');
    }

    public function test_token_failure_is_reported_as_step_1(): void
    {
        Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client', 'error_description' => 'AADSTS7000215: Invalid client secret ' . self::SECRET], 401)]);

        [$exit, $out] = $this->runCommand(['--to' => 'it@example.test', '--yes' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Step 1, access token: FAILED', $out);
        $this->assertStringNotContainsString(self::SECRET, $out);
        $this->assertSame(0, $this->graphRequests());
    }

    public function test_refused_send_is_reported_as_such(): void
    {
        $this->fake(403);
        [$exit, $out] = $this->runCommand(['--to' => 'it@example.test', '--yes' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Step 2, send: NOT ACCEPTED', $out);
        $this->assertStringContainsString('Mail.Send', $out);
    }

    public function test_unknown_send_is_reported_as_such(): void
    {
        $this->fake(504);
        [$exit, $out] = $this->runCommand(['--to' => 'it@example.test', '--yes' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('OUTCOME UNKNOWN', $out);
        $this->assertStringContainsString('not resent automatically', $out);
    }
}
