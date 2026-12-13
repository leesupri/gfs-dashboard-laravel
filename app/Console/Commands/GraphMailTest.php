<?php

namespace App\Console\Commands;

use App\Mail\Graph\GraphMailException;
use App\Mail\Graph\GraphMessageBuilder;
use App\Mail\Graph\GraphTokenProvider;
use App\Mail\Transport\DeliveryOutcomeUnknown;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Controlled check of Microsoft Graph mail (docs/microsoft-graph-mail.md), in three steps that are kept
 * apart: configuration (no network), access token (Entra ID only, no e-mail), then one test e-mail through
 * the Graph transport. HTTP 202 is reported as "accepted for processing", never as delivered. Prints no
 * credentials or tokens.
 */
class GraphMailTest extends Command
{
    protected $signature = 'mail:graph-test
                            {--to= : Address to send ONE test e-mail to (an authorised test address).}
                            {--dry-run : Check the configuration and build the message only: no network, nothing sent.}
                            {--check-token : Also get an access token from Microsoft Entra ID; still no e-mail.}
                            {--yes : Send without the confirmation question (for docker exec -T).}';

    protected $description = 'Check Microsoft Graph mail: configuration, access token, and (with --to) one test e-mail.';

    public function handle(Http $http): int
    {
        $config = (array) config('mail.mailers.graph', []);
        $to = trim((string) $this->option('to'));

        $this->line('<options=bold>Microsoft Graph mail check</>');
        if (!$this->configuration($config, $to)) {
            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->info('Dry run: configuration and message are valid. Nothing was sent and Microsoft was not contacted.');

            return self::SUCCESS;
        }

        // Step 1: access token (Entra ID only).
        $tokens = new GraphTokenProvider($config, app('cache')->store($config['cache_store'] ?? null), $http);
        try {
            $tokens->token();
        } catch (GraphMailException $e) {
            $this->error('Step 1, access token: FAILED. ' . $e->getMessage());

            return self::FAILURE;
        }
        $minutes = $tokens->expiresIn() !== null ? (int) floor($tokens->expiresIn() / 60) : null;
        $this->info('Step 1, access token: OK' . ($minutes !== null ? " (valid for about {$minutes} more minutes)" : ' (from the encrypted cache)') . '. No e-mail sent yet.');

        if ($to === '') {
            $this->line('No --to given: no test e-mail sent.' . ($this->option('check-token') ? '' : ' Add --to=address to send one.'));

            return self::SUCCESS;
        }
        if ($this->option('check-token')) {
            $this->line('--check-token: no test e-mail sent.');

            return self::SUCCESS;
        }
        if (!$this->option('yes') && !$this->confirm("Send ONE test e-mail from {$config['sender']} to {$to} through Microsoft Graph?", false)) {
            $this->warn('Not sent. (Non-interactive shells need --yes.)');

            return self::FAILURE;
        }

        // Step 2: one e-mail through the configured Graph transport.
        try {
            $sent = Mail::mailer('graph')->html($this->body(), fn ($m) => $m->to($to)->subject(config('brand.name') . ' — Microsoft Graph mail test'));
        } catch (DeliveryOutcomeUnknown $e) {
            $this->warn('Step 2, send: OUTCOME UNKNOWN. ' . $e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Step 2, send: NOT ACCEPTED. ' . ($e instanceof GraphMailException ? $e->getMessage() : class_basename($e)));

            return self::FAILURE;
        }

        $id = $sent?->getMessageId();
        $this->info('Step 2, send: ACCEPTED for processing by Microsoft Graph (HTTP 202)' . ($id ? ", request-id {$id}" : '') . '.');
        $this->line('Accepted is not delivered: check that it arrived in the inbox (or junk folder) of ' . $to
            . ', or look it up in the Exchange admin center message trace.');

        return self::SUCCESS;
    }

    /** Configuration checks without network; prints names and states, never secret values. */
    private function configuration(array $config, string $to): bool
    {
        $ok = true;
        $state = fn (string $key) => blank($config[$key] ?? null) ? '<fg=red>missing</>' : 'set';
        $from = strtolower(trim((string) config('mail.from.address')));
        $sender = strtolower(trim((string) ($config['sender'] ?? '')));

        $this->line('  MAIL_MAILER (default mailer)   ' . config('mail.default') . (config('mail.default') === 'graph' ? '' : '  <fg=yellow>(the application does not send through Graph yet; this test uses Graph directly)</>'));
        $this->line('  GRAPH_MAIL_TENANT_ID           ' . $state('tenant_id'));
        $this->line('  GRAPH_MAIL_CLIENT_ID           ' . $state('client_id'));
        $this->line('  GRAPH_MAIL_CLIENT_SECRET       ' . $state('client_secret'));
        $this->line('  GRAPH_MAIL_SENDER              ' . ($sender !== '' ? $sender : '<fg=red>missing</>'));
        $this->line('  MAIL_FROM_ADDRESS              ' . ($from !== '' ? $from : '<fg=red>missing</>'));
        $this->line('  Time-outs                      connect ' . (int) ($config['connect_timeout'] ?? 10) . ' s, response ' . (int) ($config['timeout'] ?? 30) . ' s');

        foreach (['tenant_id' => 'GRAPH_MAIL_TENANT_ID', 'client_id' => 'GRAPH_MAIL_CLIENT_ID', 'client_secret' => 'GRAPH_MAIL_CLIENT_SECRET'] as $key => $name) {
            if (blank($config[$key] ?? null)) {
                $this->error("{$name} is not set.");
                $ok = false;
            }
        }
        if ($sender === '' || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            $this->error('GRAPH_MAIL_SENDER is not a valid address.');
            $ok = false;
        } elseif ($from !== $sender) {
            $this->error('MAIL_FROM_ADDRESS must be the authorised sender (GRAPH_MAIL_SENDER): every e-mail would be refused.');
            $ok = false;
        }
        if ($to !== '' && !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error('--to is not a valid e-mail address.');
            $ok = false;
        }
        if ($ok) {
            // The same checks as a real send (sender, size), on the test message.
            try {
                $email = (new Email())->from(new Address($from, (string) config('mail.from.name')))->to($to !== '' ? $to : $sender)
                    ->subject('test')->html($this->body());
                (new GraphMessageBuilder($config))->build($email, new Envelope(new Address($from), [new Address($to !== '' ? $to : $sender)]));
            } catch (GraphMailException $e) {
                $this->error($e->getMessage());
                $ok = false;
            }
        }
        $this->line($ok ? '  Configuration: <fg=green>OK</>' : '  Configuration: <fg=red>FAILED</>');

        return $ok;
    }

    private function body(): string
    {
        return '<p>This is a test e-mail from ' . e(config('brand.name')) . ' sent through Microsoft Graph at ' . e(now()->format('d M Y H:i T'))
            . '.</p><p>No action is needed.</p>';
    }
}
