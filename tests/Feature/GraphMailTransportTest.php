<?php

namespace Tests\Feature;

use App\Mail\Graph\GraphMailException;
use App\Mail\Graph\GraphMailOutcomeUnknownException;
use App\Mail\Graph\GraphMailPermanentException;
use App\Mail\Graph\GraphMailTransport;
use App\Mail\Graph\GraphMessageBuilder;
use App\Mail\Graph\GraphTokenProvider;
use App\Mail\ReportExportMail;
use App\Mail\Transport\DeliveryOutcomeUnknown;
use App\Mail\Transport\PermanentDeliveryFailure;
use App\Services\Reports\SecretRedactor;
use Carbon\Carbon;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Microsoft Graph mail transport (MAIL_MAILER=graph). Every HTTP call is faked and stray requests are
 * refused, so neither Microsoft Entra ID nor Microsoft Graph is ever contacted and no e-mail is sent.
 */
class GraphMailTransportTest extends TestCase
{
    private const SENDER = 'noreply@example.test';
    private const SECRET = 'TestOnly~ClientSecret_0123456789abcdef';
    private const TOKEN = 'eyJ0eXAi.test-access-token.signature';
    private const TOKEN_URL = 'login.microsoftonline.com/*';
    private const GRAPH_URL = 'graph.microsoft.com/*';
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->useGraph();
    }

    /* ─────────────── helpers ─────────────── */

    private function useGraph(array $override = []): void
    {
        config([
            'mail.default'      => 'graph',
            'mail.from.address' => self::SENDER,
            'mail.from.name'    => 'GFS Portal',
            'mail.mailers.graph' => $override + [
                'transport'            => 'graph',
                'tenant_id'            => '00000000-1111-2222-3333-444444444444',
                'client_id'            => '55555555-6666-7777-8888-999999999999',
                'client_secret'        => self::SECRET,
                'sender'               => self::SENDER,
                'connect_timeout'      => 10,
                'timeout'              => 30,
                'save_to_sent_items'   => true,
                'max_request_bytes'    => 4000000,
                'max_attachment_bytes' => 3145728,
                'cache_store'          => 'array',
            ],
        ]);
        Mail::purge('graph');
    }

    private static function tokenResponse(string $token = self::TOKEN, int $expiresIn = 3599): array
    {
        return ['token_type' => 'Bearer', 'expires_in' => $expiresIn, 'access_token' => $token];
    }

    /** Token endpoint answers OK; Graph answers with $graph (a response, a sequence or a closure). */
    private function fake(mixed $graph = null, mixed $token = null): void
    {
        Http::fake([
            self::TOKEN_URL => $token ?? Http::response(self::tokenResponse()),
            self::GRAPH_URL => $graph ?? Http::response(null, 202, ['request-id' => 'req-123']),
        ]);
    }

    private function sendSimple(): ?\Illuminate\Mail\SentMessage
    {
        return Mail::html('<p>Hello</p>', fn ($m) => $m->to('finance@example.test')->subject('Simple'));
    }

    /** Runs $fn and returns the exception it throws (the test fails if none). */
    private function failure(Closure $fn): GraphMailException
    {
        try {
            $fn();
        } catch (GraphMailException $e) {
            return $e;
        }
        $this->fail('Expected a GraphMailException.');
    }

    /** @return list<Request> */
    private function graphRequests(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'graph.microsoft.com'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    /** @return list<Request> */
    private function tokenRequests(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'login.microsoftonline.com'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    private static function connectFailure(array $context): Closure
    {
        return fn (Request $request) => Create::rejectionFor(new ConnectException('cURL error', $request->toPsrRequest(), null, $context));
    }

    private function tokenKey(): string
    {
        $c = config('mail.mailers.graph');

        return 'gfs:graph-mail:token:' . hash('sha256', $c['tenant_id'] . '|' . $c['client_id'] . '|' . $c['client_secret']);
    }

    /* ─────────────── success ─────────────── */

    public function test_report_email_with_xlsx_attachment_is_sent_as_the_authorised_mailbox(): void
    {
        $this->fake();
        $xlsx = "PK\x03\x04" . random_bytes(20000);
        $mail = new ReportExportMail(['Production Summary'], [['name' => 'production_summary.xlsx', 'data' => $xlsx, 'mime' => self::XLSX]],
            Carbon::parse('2026-12-01'), Carbon::parse('2026-12-12'));

        $sent = Mail::to('finance@example.test')->send($mail);

        $this->assertInstanceOf(GraphMailTransport::class, Mail::mailer()->getSymfonyTransport());
        $this->assertSame('req-123', $sent->getMessageId(), 'the Graph request-id identifies the accepted message');
        $this->assertCount(1, $this->tokenRequests());
        [$request] = $this->graphRequests();

        $this->assertSame('POST', $request->method());
        $this->assertSame('https://graph.microsoft.com/v1.0/users/' . rawurlencode(self::SENDER) . '/sendMail', $request->url());
        $this->assertSame('Bearer ' . self::TOKEN, $request->header('Authorization')[0]);
        $this->assertNotEmpty($request->header('client-request-id')[0]);
        $json = json_decode($request->body(), true);
        $this->assertTrue($json['saveToSentItems']);
        $message = $json['message'];
        $this->assertSame($mail->envelope()->subject, $message['subject'], 'subject unchanged');
        $this->assertSame('HTML', $message['body']['contentType']);
        $this->assertStringContainsString('Production Summary', $message['body']['content'], 'the existing template is used');
        $this->assertSame(['address' => self::SENDER, 'name' => 'GFS Portal'], $message['from']['emailAddress']);
        $this->assertSame([['emailAddress' => ['address' => 'finance@example.test']]], $message['toRecipients']);
        $this->assertCount(1, $message['attachments']);
        $att = $message['attachments'][0];
        $this->assertSame('#microsoft.graph.fileAttachment', $att['@odata.type']);
        $this->assertSame('production_summary.xlsx', $att['name']);
        $this->assertSame(self::XLSX, $att['contentType']);
        $this->assertFalse($att['isInline']);
        $this->assertSame($xlsx, base64_decode($att['contentBytes'], true), 'attachment bytes unchanged, nothing truncated');
        $this->assertStringNotContainsString(self::SECRET, $request->body() . json_encode($request->headers()));
    }

    public function test_token_request_uses_client_credentials_with_the_default_scope_and_time_outs(): void
    {
        $this->fake();
        $this->sendSimple();

        [$token] = $this->tokenRequests();
        $this->assertSame('https://login.microsoftonline.com/00000000-1111-2222-3333-444444444444/oauth2/v2.0/token', $token->url());
        $this->assertSame('client_credentials', $token['grant_type']);
        $this->assertSame('https://graph.microsoft.com/.default', $token['scope']);
        $this->assertSame('55555555-6666-7777-8888-999999999999', $token['client_id']);
    }

    public function test_cc_bcc_reply_to_and_plain_text_are_mapped(): void
    {
        $this->fake();
        Mail::raw('Plain body', fn ($m) => $m->to('a@example.test', 'A')->cc('c@example.test')->bcc('b@example.test')
            ->replyTo('support@example.test')->subject('Mapped'));

        $message = json_decode($this->graphRequests()[0]->body(), true)['message'];
        $this->assertSame('Text', $message['body']['contentType']);
        $this->assertSame('Plain body', $message['body']['content']);
        $this->assertSame([['emailAddress' => ['address' => 'a@example.test', 'name' => 'A']]], $message['toRecipients']);
        $this->assertSame('c@example.test', $message['ccRecipients'][0]['emailAddress']['address']);
        $this->assertSame('b@example.test', $message['bccRecipients'][0]['emailAddress']['address']);
        $this->assertSame('support@example.test', $message['replyTo'][0]['emailAddress']['address']);
    }

    /* ─────────────── token cache ─────────────── */

    public function test_token_is_cached_encrypted_and_reused(): void
    {
        $this->fake();
        $this->sendSimple();
        $this->sendSimple();

        $this->assertCount(1, $this->tokenRequests(), 'one token for both e-mails');
        $this->assertCount(2, $this->graphRequests());

        $raw = cache()->store('array')->get($this->tokenKey());
        $this->assertIsString($raw);
        $this->assertStringNotContainsString(self::TOKEN, $raw, 'never stored in plain text');
        $this->assertStringNotContainsString(self::SECRET, $raw);
        $this->assertStringNotContainsString(self::SECRET, $this->tokenKey(), 'the key holds a hash, not the secret');
    }

    public function test_a_new_provider_instance_reuses_the_cached_token(): void
    {
        $this->fake();
        $cache = new Repository(new ArrayStore());
        $http = app(HttpFactory::class);
        $config = config('mail.mailers.graph');

        $this->assertSame(self::TOKEN, (new GraphTokenProvider($config, $cache, $http))->token());
        $this->assertSame(self::TOKEN, (new GraphTokenProvider($config, $cache, $http))->token());
        $this->assertCount(1, $this->tokenRequests());
        $this->assertTrue($cache->getStore()->lock($this->tokenKey() . ':refresh', 5)->get(), 'the refresh lock was released');
    }

    public function test_token_is_renewed_five_minutes_before_it_expires(): void
    {
        $this->fake(token: Http::sequence()
            ->push(self::tokenResponse('first-token', 600))
            ->push(self::tokenResponse('second-token', 3599)));

        $this->sendSimple();
        $this->travel(299)->seconds();
        $this->sendSimple();
        $this->assertCount(1, $this->tokenRequests(), 'still more than 5 minutes left');

        $this->travel(2)->seconds();
        $this->sendSimple();
        $this->assertCount(2, $this->tokenRequests(), 'renewed before expiry');
        $this->assertSame('Bearer second-token', $this->graphRequests()[2]->header('Authorization')[0]);
    }

    public function test_a_rotated_secret_does_not_reuse_the_old_token(): void
    {
        $this->fake(token: Http::sequence()->push(self::tokenResponse('old-token'))->push(self::tokenResponse('new-token')));
        $this->sendSimple();

        $this->useGraph(['client_secret' => 'TestOnly~RotatedSecret_9876543210']);
        $this->sendSimple();

        $this->assertCount(2, $this->tokenRequests());
        $this->assertSame('Bearer new-token', $this->graphRequests()[1]->header('Authorization')[0]);
    }

    public function test_a_rejected_token_is_renewed_once_and_the_message_sent(): void
    {
        $this->fake(
            graph: Http::sequence()->push(['error' => ['code' => 'InvalidAuthenticationToken']], 401)->push(null, 202, ['request-id' => 'req-2']),
            token: Http::sequence()->push(self::tokenResponse('stale-token'))->push(self::tokenResponse('fresh-token')),
        );

        $sent = $this->sendSimple();

        $this->assertSame('req-2', $sent->getMessageId());
        $requests = $this->graphRequests();
        $this->assertCount(2, $requests);
        $this->assertSame('Bearer stale-token', $requests[0]->header('Authorization')[0]);
        $this->assertSame('Bearer fresh-token', $requests[1]->header('Authorization')[0]);
    }

    public function test_a_second_401_is_a_permanent_authentication_failure(): void
    {
        $this->fake(graph: Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'Access token is empty.']], 401));

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertInstanceOf(PermanentDeliveryFailure::class, $e);
        $this->assertSame('auth', $e->kind);
        $this->assertCount(2, $this->graphRequests(), 'exactly one renewal, no loop');
    }

    /* ─────────────── Graph answers ─────────────── */

    public static function graphFailures(): array
    {
        return [
            '403 permission / RBAC scope' => [403, 'permission', 'permanent', 'Mail.Send'],
            '404 mailbox not found'       => [404, 'mailbox', 'permanent', 'not found'],
            '413 too large'               => [413, 'too_large', 'permanent', 'too large'],
            '400 bad request'             => [400, 'invalid', 'permanent', 'rejected'],
            '429 throttled'               => [429, 'throttled', 'retryable', 'throttling'],
            '503 unavailable (may have been taken in)' => [503, 'unknown', 'unknown', 'Outcome unknown'],
            '500 after receiving'         => [500, 'unknown', 'unknown', 'Outcome unknown'],
            '502 bad gateway'             => [502, 'unknown', 'unknown', 'Outcome unknown'],
            '504 gateway time-out'        => [504, 'unknown', 'unknown', 'Outcome unknown'],
        ];
    }

    #[DataProvider('graphFailures')]
    public function test_graph_errors_are_classified(int $status, string $kind, string $class, string $says): void
    {
        $this->fake(graph: Http::response(['error' => ['code' => 'SomeCode', 'message' => 'Detail from Graph']], $status,
            ['request-id' => 'req-x', 'Retry-After' => '7']));

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertSame($kind, $e->kind);
        $this->assertSame($status, $e->status);
        $this->assertStringContainsString($says, $e->getMessage());
        $this->assertStringContainsString('HTTP ' . $status, $e->getMessage());
        $this->assertStringContainsString('req-x', $e->getMessage(), 'request-id for Microsoft support');
        $this->assertCount(1, $this->graphRequests(), 'never repeated automatically');
        match ($class) {
            'permanent' => $this->assertInstanceOf(GraphMailPermanentException::class, $e),
            'unknown'   => $this->assertInstanceOf(DeliveryOutcomeUnknown::class, $e),
            'retryable' => $this->assertTrue($e->isRetryable() && !$e instanceof PermanentDeliveryFailure && !$e instanceof DeliveryOutcomeUnknown),
        };
        if ($status === 429) {
            $this->assertSame(7, $e->retryAfter);
        }
        if ($class === 'unknown') {
            $this->assertFalse($e->isRetryable());
            $this->assertStringContainsString('not resent automatically', $e->getMessage());
        }
    }

    public function test_a_failure_never_falls_back_to_another_mailer(): void
    {
        $this->fake(graph: Http::response(null, 429));
        config(['mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['graph', 'log']]]);

        $this->failure(fn () => $this->sendSimple());

        $this->assertSame('graph', config('mail.default'));
        $this->assertInstanceOf(GraphMailTransport::class, Mail::mailer()->getSymfonyTransport());
    }

    /* ─────────────── connection failures ─────────────── */

    public function test_no_connection_before_sending_is_retryable(): void
    {
        $this->fake(graph: self::connectFailure(['errno' => 7, 'pretransfer_time' => 0.0]));

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertSame('unavailable', $e->kind);
        $this->assertTrue($e->isRetryable());
        $this->assertNotInstanceOf(DeliveryOutcomeUnknown::class, $e);
    }

    public function test_time_out_after_the_request_was_sent_is_an_unknown_outcome(): void
    {
        $this->fake(graph: self::connectFailure(['errno' => 28, 'pretransfer_time' => 0.08]));

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertInstanceOf(GraphMailOutcomeUnknownException::class, $e);
        $this->assertCount(1, $this->graphRequests(), 'not retried: Graph may have accepted it');
    }

    public function test_a_connection_failure_without_details_is_treated_as_unknown(): void
    {
        $this->fake(graph: Http::failedConnection());

        $this->assertInstanceOf(DeliveryOutcomeUnknown::class, $this->failure(fn () => $this->sendSimple()));
    }

    public function test_token_endpoint_unreachable_is_retryable_and_sends_nothing(): void
    {
        $this->fake(token: self::connectFailure(['errno' => 6, 'pretransfer_time' => 0.0]));

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertSame('unavailable', $e->kind);
        $this->assertSame([], $this->graphRequests());
    }

    public static function tokenFailures(): array
    {
        return [
            'invalid secret' => [401, 'auth', false],
            'bad request'    => [400, 'auth', false],
            'throttled'      => [429, 'throttled', true],
            'server error'   => [500, 'unavailable', true],
            'unavailable'    => [503, 'unavailable', true],
        ];
    }

    #[DataProvider('tokenFailures')]
    public function test_token_endpoint_errors_are_classified_without_leaking_secrets(int $status, string $kind, bool $retryable): void
    {
        $this->fake(token: Http::response([
            'error'             => 'invalid_client',
            'error_description' => "AADSTS7000215: Invalid client secret provided: " . self::SECRET . "\r\nTrace ID: abc Correlation ID: def Timestamp: 2026-12-13",
        ], $status));

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertSame($kind, $e->kind);
        $this->assertSame($retryable, $e->isRetryable());
        $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        $this->assertStringNotContainsString('Trace ID', $e->getMessage());
        $this->assertStringContainsString('AADSTS7000215', $e->getMessage(), 'the Entra error code helps the administrator');
        $this->assertSame([], $this->graphRequests());
        if ($kind === 'auth') {
            $this->assertStringContainsString('GRAPH_MAIL_CLIENT_SECRET', $e->getMessage());
        }
    }

    public function test_graph_error_text_is_redacted(): void
    {
        $this->fake(graph: Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'denied for ' . self::SECRET]], 403));

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
        $this->assertStringContainsString(SecretRedactor::MASK, $e->getMessage());
    }

    /* ─────────────── checks before any request ─────────────── */

    public function test_only_the_authorised_sender_is_used(): void
    {
        $this->fake();
        config(['mail.from.address' => 'someone.else@example.test']);
        Mail::purge('graph');

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertSame('sender', $e->kind);
        $this->assertInstanceOf(PermanentDeliveryFailure::class, $e);
        Http::assertNothingSent();
    }

    public function test_a_different_from_on_one_message_is_refused(): void
    {
        $this->fake();

        $e = $this->failure(fn () => Mail::html('<p>x</p>', fn ($m) => $m->from('ceo@example.test')->to('a@example.test')->subject('x')));

        $this->assertSame('sender', $e->kind);
        Http::assertNothingSent();
    }

    public function test_an_attachment_of_3_mb_or_more_is_refused_with_a_reason_and_never_dropped(): void
    {
        $this->fake();
        $big = str_repeat('x', GraphMessageBuilder::MAX_ATTACHMENT_BYTES);

        $e = $this->failure(fn () => Mail::html('<p>x</p>', fn ($m) => $m->to('a@example.test')->subject('x')
            ->attachData($big, 'consumption_detail.xlsx', ['mime' => self::XLSX])));

        $this->assertSame('too_large', $e->kind);
        $this->assertInstanceOf(PermanentDeliveryFailure::class, $e);
        $this->assertStringContainsString('consumption_detail.xlsx', $e->getMessage());
        $this->assertStringContainsString('shorter period', $e->getMessage());
        Http::assertNothingSent();
    }

    public function test_attachments_just_under_the_limit_are_accepted_when_the_request_fits(): void
    {
        $this->fake();
        $data = str_repeat('y', 2_900_000);

        Mail::html('<p>x</p>', fn ($m) => $m->to('a@example.test')->subject('x')->attachData($data, 'ok.xlsx', ['mime' => self::XLSX]));

        $body = $this->graphRequests()[0]->body();
        $this->assertLessThanOrEqual(GraphMessageBuilder::MAX_REQUEST_BYTES, strlen($body));
        $this->assertSame($data, base64_decode(json_decode($body, true)['message']['attachments'][0]['contentBytes']));
    }

    public function test_a_request_over_the_size_limit_is_refused(): void
    {
        $this->fake();
        // Two attachments under 3 MB each, together over the 4 000 000 byte request limit.
        $data = str_repeat('z', 1_600_000);

        $e = $this->failure(fn () => Mail::html('<p>x</p>', fn ($m) => $m->to('a@example.test')->subject('x')
            ->attachData($data, 'a.xlsx', ['mime' => self::XLSX])->attachData($data, 'b.xlsx', ['mime' => self::XLSX])));

        $this->assertSame('too_large', $e->kind);
        $this->assertStringContainsString('4,0 MB', $e->getMessage());
        Http::assertNothingSent();
    }

    public function test_the_size_limits_can_be_lowered_but_not_raised(): void
    {
        $this->fake();
        $this->useGraph(['max_request_bytes' => 50_000_000, 'max_attachment_bytes' => 50_000_000]);
        $big = str_repeat('x', GraphMessageBuilder::MAX_ATTACHMENT_BYTES);
        $e = $this->failure(fn () => Mail::html('<p>x</p>', fn ($m) => $m->to('a@example.test')->subject('x')->attachData($big, 'a.xlsx')));
        $this->assertSame('too_large', $e->kind, 'a higher setting does not lift the Graph limit');

        $this->useGraph(['max_request_bytes' => 20_000]);
        $e = $this->failure(fn () => Mail::html('<p>x</p>', fn ($m) => $m->to('a@example.test')->subject('x')->attachData(str_repeat('x', 20_000), 'a.xlsx')));
        $this->assertSame('too_large', $e->kind);
        Http::assertNothingSent();
    }

    public function test_missing_configuration_names_the_settings_and_sends_nothing(): void
    {
        $this->fake();
        $this->useGraph(['tenant_id' => null, 'client_secret' => '']);

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertSame('config', $e->kind);
        $this->assertStringContainsString('GRAPH_MAIL_TENANT_ID', $e->getMessage());
        $this->assertStringContainsString('GRAPH_MAIL_CLIENT_SECRET', $e->getMessage());
        Http::assertNothingSent();
    }

    public function test_missing_sender_is_a_configuration_error(): void
    {
        $this->fake();
        $this->useGraph(['sender' => null]);

        $this->assertSame('config', $this->failure(fn () => $this->sendSimple())->kind);
        Http::assertNothingSent();
    }

    /* ─────────────── Reply-To and message compatibility ─────────────── */

    public function test_replies_go_to_the_support_mailbox_by_default(): void
    {
        $this->fake();
        config(['mail.default_reply_to' => ['address' => 'support@example.test', 'name' => null]]);

        $this->sendSimple();

        $message = json_decode($this->graphRequests()[0]->body(), true)['message'];
        $this->assertSame([['emailAddress' => ['address' => 'support@example.test']]], $message['replyTo']);
        $this->assertSame(self::SENDER, $message['from']['emailAddress']['address'], 'From stays the authorised sender');
        $this->assertStringContainsString('/users/' . rawurlencode(self::SENDER) . '/sendMail', $this->graphRequests()[0]->url(),
            'only the sender mailbox is used: no access to the support mailbox');
    }

    public function test_an_explicit_reply_to_wins_over_the_default(): void
    {
        $this->fake();
        config(['mail.default_reply_to' => ['address' => 'support@example.test', 'name' => null]]);

        Mail::html('<p>x</p>', fn ($m) => $m->to('a@example.test')->replyTo('owner@example.test', 'Owner')->subject('x'));

        $message = json_decode($this->graphRequests()[0]->body(), true)['message'];
        $this->assertSame([['emailAddress' => ['address' => 'owner@example.test', 'name' => 'Owner']]], $message['replyTo']);
    }

    public function test_the_default_reply_to_can_be_switched_off(): void
    {
        $this->fake();
        config(['mail.default_reply_to' => ['address' => '', 'name' => null]]);

        $this->sendSimple();

        $this->assertArrayNotHasKey('replyTo', json_decode($this->graphRequests()[0]->body(), true)['message']);
    }

    public function test_the_shipped_default_reply_to_is_the_support_mailbox(): void
    {
        $config = require config_path('mail.php');
        $this->assertArrayNotHasKey('reply_to', $config, 'Laravel would add it next to an explicit Reply-To');
        if (env('MAIL_REPLY_TO_ADDRESS') === null) {
            $this->assertSame('support@pimsgundaling.com', $config['default_reply_to']['address']);
        }
    }

    public function test_default_reply_to_applies_to_other_mailers_too(): void
    {
        config(['mail.default' => 'array', 'mail.default_reply_to' => ['address' => 'support@example.test', 'name' => 'Support']]);

        $sent = Mail::html('<p>x</p>', fn ($m) => $m->to('a@example.test')->subject('x'));

        $this->assertSame('support@example.test', $sent->getOriginalMessage()->getReplyTo()[0]->getAddress());
    }

    public function test_unicode_subject_names_and_filenames_are_kept(): void
    {
        $this->fake();
        config(['mail.from.name' => 'GFS Portal — Gundaling']);
        Mail::purge('graph');

        Mail::html('<p>Rp 12.500 · ✓</p>', fn ($m) => $m->to('a@example.test', 'Ibu Siti Nurhaliza Ñoño')->subject('Laporan — Biaya Menu ✓ 13 Des')
            ->attachData('PK data', 'Laporan Penjualan – Desember ✓.xlsx', ['mime' => self::XLSX]));

        $body = $this->graphRequests()[0]->body();
        $message = json_decode($body, true)['message'];
        $this->assertSame('Laporan — Biaya Menu ✓ 13 Des', $message['subject']);
        $this->assertSame('Ibu Siti Nurhaliza Ñoño', $message['toRecipients'][0]['emailAddress']['name']);
        $this->assertSame('GFS Portal — Gundaling', $message['from']['emailAddress']['name']);
        $this->assertSame('Laporan Penjualan – Desember ✓.xlsx', $message['attachments'][0]['name']);
        $this->assertStringContainsString('Rp 12.500 · ✓', $message['body']['content']);
        $this->assertStringContainsString('Biaya Menu ✓', $body, 'sent as UTF-8 JSON, not escaped or MIME-encoded');
    }

    public function test_html_with_plain_text_alternative_sends_the_html_body(): void
    {
        $this->fake();

        Mail::send(['html' => new \Illuminate\Support\HtmlString('<p><b>Rich</b> body</p>'), 'text' => new \Illuminate\Support\HtmlString('Plain body')], [],
            fn ($m) => $m->to('a@example.test')->subject('Both'));

        $message = json_decode($this->graphRequests()[0]->body(), true)['message'];
        $this->assertSame('HTML', $message['body']['contentType']);
        $this->assertStringContainsString('<b>Rich</b>', $message['body']['content']);
        $this->assertStringNotContainsString('Plain body', $message['body']['content']);
    }

    public function test_multiple_xlsx_and_other_attachments_keep_names_types_and_order(): void
    {
        $this->fake();
        $files = [
            ['summary_sales.xlsx', "PK\x03\x04" . random_bytes(5000), self::XLSX],
            ['item_sales.xlsx', "PK\x03\x04" . random_bytes(7000), self::XLSX],
            ['notes.pdf', '%PDF-1.4 x', 'application/pdf'],
        ];

        Mail::html('<p>x</p>', function ($m) use ($files) {
            $m->to('a@example.test')->subject('x');
            foreach ($files as [$name, $data, $mime]) {
                $m->attachData($data, $name, ['mime' => $mime]);
            }
        });

        $attachments = json_decode($this->graphRequests()[0]->body(), true)['message']['attachments'];
        $this->assertCount(3, $attachments, 'none dropped');
        foreach ($files as $i => [$name, $data, $mime]) {
            $this->assertSame($name, $attachments[$i]['name']);
            $this->assertSame($mime, $attachments[$i]['contentType']);
            $this->assertSame($data, base64_decode($attachments[$i]['contentBytes'], true));
        }
    }

    public function test_the_size_check_measures_the_exact_request_body_and_names_the_files(): void
    {
        $this->fake();
        $this->useGraph(['max_request_bytes' => 100_000]);
        $data = str_repeat('a', 38_000); // 2 × 50 668 base64 + envelope: over 100 000, raw only 76 000

        $e = $this->failure(fn () => Mail::html('<p>x</p>', fn ($m) => $m->to('a@example.test')->subject('x')
            ->attachData($data, 'a.xlsx')->attachData($data, 'b.xlsx')));

        $this->assertSame('too_large', $e->kind);
        $this->assertStringContainsString('a.xlsx 0,0 MB, b.xlsx 0,0 MB', $e->getMessage());
        $this->assertStringContainsString('base64', $e->getMessage());
        Http::assertNothingSent();
    }

    public function test_retry_after_is_exposed_to_the_delivery_code(): void
    {
        $this->fake(graph: Http::response(null, 429, ['Retry-After' => '120']));

        $e = $this->failure(fn () => $this->sendSimple());

        $this->assertInstanceOf(\App\Mail\Transport\RetryAfterHint::class, $e);
        $this->assertSame(120, $e->retryAfterSeconds());
        $this->assertNull(GraphMailException::make('x', 'permission', 403, 60)->retryAfterSeconds(), 'never for permanent failures');
    }

    public function test_retry_after_as_an_http_date_is_understood(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 01:00:00', 'UTC'));
        $this->fake(graph: Http::response(null, 429, ['Retry-After' => 'Sun, 13 Dec 2026 01:30:00 GMT']));

        $this->assertSame(1800, $this->failure(fn () => $this->sendSimple())->retryAfterSeconds());
        $this->assertNull(GraphMailTransport::seconds('not a date'));
        $this->assertSame(0, GraphMailTransport::seconds('Sun, 13 Dec 2026 00:00:00 GMT'), 'a past date means now, never negative');
    }

    public function test_the_token_and_body_never_appear_in_a_stack_trace(): void
    {
        $this->fake(graph: self::connectFailure(['errno' => 28, 'pretransfer_time' => 0.5]));

        $e = $this->failure(fn () => $this->sendSimple());

        $trace = $e->getTraceAsString() . print_r(array_map(fn ($f) => $f['args'] ?? null, $e->getTrace()), true);
        $this->assertStringNotContainsString(substr(self::TOKEN, 0, 10), $trace);
        $this->assertStringNotContainsString('{"message"', $trace);
        $this->assertNull($e->getPrevious(), 'the HTTP client exception (with headers) is not attached');
    }

    /* ─────────────── configuration ─────────────── */

    public function test_mail_config_can_be_cached(): void
    {
        $config = require config_path('mail.php');
        $closures = 0;
        array_walk_recursive($config, function ($v) use (&$closures) {
            $closures += $v instanceof Closure ? 1 : 0;
        });

        $this->assertSame(0, $closures, 'php artisan config:cache needs plain values');
        $this->assertSame('graph', $config['mailers']['graph']['transport']);
        $this->assertArrayHasKey('smtp', $config['mailers'], 'SMTP stays available as an alternative');
        $this->assertSame(3145728, $config['mailers']['graph']['max_attachment_bytes']);
    }

    public function test_the_client_secret_is_redacted_everywhere(): void
    {
        $this->assertStringNotContainsString(self::SECRET, app(SecretRedactor::class)->redact('value ' . self::SECRET . ' end'));
    }
}
