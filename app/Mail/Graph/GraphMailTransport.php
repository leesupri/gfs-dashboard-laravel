<?php

namespace App\Mail\Graph;

use App\Services\Reports\SecretRedactor;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Laravel mail transport "graph": sends through Microsoft Graph sendMail as the one authorised mailbox,
 * using the app registration's existing Mail.Send application permission (limited to that mailbox by the
 * existing Exchange application RBAC scope). Selected with MAIL_MAILER=graph; SMTP stays available as
 * MAIL_MAILER=smtp and is never used as an automatic fallback.
 *
 * Outcomes:
 *  - HTTP 202: ACCEPTED for processing. Graph says this "doesn't indicate that the request processing has
 *    completed": it is not proof of delivery. The Graph request-id becomes the message id.
 *  - Not accepted, may succeed later (GraphMailException, retryable): 429 throttling, connection failures
 *    verified to have happened before the request was sent, token endpoint unavailable (Entra ID 429/5xx:
 *    only a token request, no message involved).
 *  - Not accepted, permanent (GraphMailPermanentException): sender not authorised, too large, 400,
 *    401 twice, 403 (permission / RBAC scope), 404 (mailbox), 413, configuration missing.
 *  - Outcome UNKNOWN (GraphMailOutcomeUnknownException): time-out or dropped connection after the request
 *    was sent, HTTP 500/502/503/504 from sendMail. Never retried here, and the delivery code never retries it
 *    automatically. 503 is included on purpose (release decision for v1.0.1): Microsoft says it may be
 *    repeated, but nothing guarantees the message was not taken in before the service answered 503.
 *
 * The only automatic repeat is one retry after a 401 with a fresh token: Graph rejected the request
 * before accepting anything. Nothing here logs credentials, tokens or message content.
 */
class GraphMailTransport extends AbstractTransport
{
    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    private GraphMessageBuilder $builder;

    public function __construct(private array $config, private GraphTokenProvider $tokens, private Http $http)
    {
        parent::__construct();
        $this->builder = new GraphMessageBuilder($config);
    }

    public function __toString(): string
    {
        return 'graph://' . ($this->config['sender'] ?? 'unconfigured');
    }

    protected function doSend(SentMessage $message): void
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $body = $this->builder->build($email, $message->getEnvelope());
        $url = self::GRAPH . '/users/' . rawurlencode($this->builder->sender()) . '/sendMail';

        $response = $this->post($url, $body, $this->tokens->token());
        if ($response->status() === 401) {
            // Token rejected before anything was accepted: one retry with a new token.
            $this->tokens->forget();
            $response = $this->post($url, $body, $this->tokens->token());
        }

        $requestId = $response->header('request-id') ?: $response->header('client-request-id');
        if ($response->status() === 202) {
            if ($requestId) {
                $message->setMessageId($requestId);
            }
            $message->appendDebug('Microsoft Graph: 202 Accepted (accepted for processing, not a delivery confirmation)'
                . ($requestId ? ', request-id ' . $requestId : '') . "\n");

            return;
        }

        throw $this->failure($response, $requestId);
    }

    private function post(string $url, #[\SensitiveParameter] string $body, #[\SensitiveParameter] string $token): Response
    {
        try {
            return $this->http->withToken($token)
                ->withHeaders(['client-request-id' => (string) Str::uuid(), 'return-client-request-id' => 'true'])
                ->connectTimeout((int) ($this->config['connect_timeout'] ?? 10))
                ->timeout((int) ($this->config['timeout'] ?? 30))
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (ConnectionException $e) {
            if (self::requestWasSent($e)) {
                throw new GraphMailOutcomeUnknownException('Outcome unknown: the connection to Microsoft Graph ended before it answered. '
                    . 'The e-mail may have been accepted; it is not resent automatically. Check with the recipient before sending it again.');
            }

            throw GraphMailException::make('Not sent: Microsoft Graph could not be reached (no connection). Try again later.', 'unavailable');
        }
    }

    /**
     * Did the request leave this server before the failure? cURL's pretransfer time is 0 when the
     * connection (DNS, TCP, TLS) failed first. Without that information the answer is "maybe": yes.
     */
    public static function requestWasSent(ConnectionException $e): bool
    {
        $previous = $e->getPrevious();
        // Guzzle ConnectException, or RequestException without a response: both carry cURL's context.
        if (!$previous instanceof ConnectException && !$previous instanceof RequestException) {
            return true;
        }
        $context = $previous->getHandlerContext();
        if (!array_key_exists('pretransfer_time', $context) && !array_key_exists('errno', $context)) {
            return true;
        }
        // 6: host not resolved, 7: could not connect, 35: TLS handshake failed: nothing was sent.
        if (in_array((int) ($context['errno'] ?? 0), [6, 7, 35], true)) {
            return false;
        }

        return (float) ($context['pretransfer_time'] ?? 1) > 0;
    }

    private function failure(Response $response, ?string $requestId): GraphMailException
    {
        $status = $response->status();
        $code = (string) $response->json('error.code');
        $detail = mb_substr(trim((string) $response->json('error.message')), 0, 200);
        $why = app(SecretRedactor::class)->redact(trim($code . ($detail !== '' ? ': ' . $detail : '')));
        $suffix = ' (HTTP ' . $status . ($why !== '' ? ', ' . $why : '') . ($requestId ? ', request-id ' . $requestId : '') . ')';
        $sender = $this->builder->sender();

        if (in_array($status, [500, 502, 503, 504], true)) {
            return new GraphMailOutcomeUnknownException('Outcome unknown: Microsoft Graph returned an error after receiving the e-mail' . $suffix
                . '. It may have been accepted; it is not resent automatically. Check with the recipient before sending it again.', $status);
        }

        return match (true) {
            $status === 429 => GraphMailException::make('Not sent: Microsoft Graph is throttling this mailbox' . $suffix . '. Try again later.',
                'throttled', $status, self::seconds($response->header('Retry-After'))),
            $status === 401 => GraphMailException::make('Not sent: Microsoft Graph rejected the access token' . $suffix
                . '. Check the app registration and its client secret.', 'auth', $status),
            $status === 403 => GraphMailException::make('Not sent: Microsoft Graph refused to send as ' . $sender . $suffix
                . '. Check that the app has the Mail.Send application permission (admin consent) and that the Exchange application '
                . 'RBAC scope includes this mailbox.', 'permission', $status),
            $status === 404 => GraphMailException::make('Not sent: the sending mailbox ' . $sender . ' was not found in Microsoft 365' . $suffix . '.',
                'mailbox', $status),
            $status === 413 => GraphMailException::make('Not sent: the e-mail is too large for Microsoft Graph' . $suffix
                . '. Send fewer reports per e-mail or a shorter period.', 'too_large', $status),
            default => GraphMailException::make('Not sent: Microsoft Graph rejected the e-mail' . $suffix . '.', 'invalid', $status),
        };
    }

    /** Retry-After as seconds: a number of seconds, or an HTTP date (RFC 9110). Null when absent or unreadable. */
    public static function seconds(?string $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return max(0, (int) $value);
        }
        $at = strtotime($value);

        return $at === false ? null : max(0, $at - now()->getTimestamp());
    }
}
