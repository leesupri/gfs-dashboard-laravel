<?php

namespace App\Services\MenuCost;

use App\Jobs\DeliverMenuCostAlert;
use App\Mail\Transport\DeliveryOutcomeUnknown;
use App\Mail\Transport\PermanentDeliveryFailure;
use App\Mail\Transport\RetryAfterHint;
use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertDelivery;
use App\Services\MenuCost\Channels\AlertChannel;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\SecretRedactor;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Alert DELIVERY, separate from generation. One delivery row per alert, channel and recipient.
 *
 *  - Each delivery is claimed atomically (queued/failed → sending) before it is attempted, so two
 *    processes can never send the same recipient twice.
 *  - "accepted" = the channel accepted it (for e-mail: the mail server). Never shown as delivered.
 *  - MASTER SWITCH (Settings → Menu Cost Alerts → E-mail delivery, off by default): checked from
 *    the database right before every attempt. While it is off nothing is handed to the mail
 *    server; a queued delivery is closed as "not sent" (never sent later by surprise).
 *  - Failures are retried automatically only when "automatic retries" is on, up to
 *    max_delivery_attempts with a growing delay (by the scheduled menu-cost:run). An authorised
 *    manual retry never resends recipients that were already accepted.
 *  - A delivery stuck in "sending" (process died), or one the mail transport reports with an unknown
 *    outcome (DeliveryOutcomeUnknown, e.g. a Microsoft Graph time-out after sending), is marked failed
 *    with an UNKNOWN outcome: it is never resent automatically nor by "Retry failed" (it may have
 *    arrived); only an explicit, confirmed resend sends it again. Permanent failures
 *    (PermanentDeliveryFailure) are not retried automatically either.
 *  - Sending, retrying and resending one alert hold that alert's lock, so repeated clicks or two
 *    staff members cannot run them at the same time.
 */
class MenuCostAlertDispatcher
{
    public const SWITCHED_OFF = 'Not sent: e-mail delivery is switched off (Settings → Menu Cost Alerts).';
    public const UNKNOWN = 'Outcome unknown';

    /** @var array<string, AlertChannel>|null */
    private ?array $channels = null;

    public function __construct(private MenuCostSettings $settings)
    {
    }

    /** @param  array<string, AlertChannel>  $channels  replace the configured channels (tests) */
    public function useChannels(array $channels): void
    {
        $this->channels = $channels;
    }

    /** E-mail delivery switch, read from the database now. */
    public function emailEnabled(): bool
    {
        return $this->settings->emailEnabled();
    }

    /** This alert's send lock (send / retry / resend), or null when another one holds it. Release it after use. */
    public function lockAlert(MenuCostAlert $alert): ?Lock
    {
        $lock = app(ReportCacheManager::class)->store()->lock('gfs:menu-cost:alert:' . $alert->id, 300);

        return $lock->get() ? $lock : null;
    }

    /** Queue every recipient of the alert and deliver (now, or through the queue when configured). */
    public function send(MenuCostAlert $alert): MenuCostAlert
    {
        $this->queueRecipients($alert);
        $alert->forceFill(['send_count' => $alert->send_count + 1, 'last_sent_at' => now()])->save();

        return $this->deliverOrQueue($alert);
    }

    /**
     * Retry only failed recipients; accepted ones are never sent again, and neither are deliveries
     * with an unknown outcome (they may have arrived). @return int recipients retried
     */
    public function retryFailed(MenuCostAlert $alert): int
    {
        if (!$this->emailEnabled()) {
            return 0;
        }
        $cap = (int) config('menu_cost.max_manual_attempts', 10);
        $ids = $alert->deliveries()->where('status', 'failed')->where('attempts', '<', $cap)
            ->where(fn ($q) => $q->whereNull('last_error')->orWhere('last_error', 'not like', self::UNKNOWN . '%'))
            ->pluck('id')->all();
        foreach ($ids as $id) {
            $this->attempt($alert, $id, ['failed']);
        }
        $this->refreshStatus($alert);

        return count($ids);
    }

    /**
     * Send the alert again to every recipient (confirmed and audited by the caller).
     * @return int recipients queued
     */
    public function resend(MenuCostAlert $alert): int
    {
        $this->queueRecipients($alert);
        $count = $alert->deliveries()->whereIn('status', ['accepted', 'failed'])
            ->update(['status' => 'queued', 'next_attempt_at' => null, 'updated_at' => now()]);
        $alert->forceFill(['send_count' => $alert->send_count + 1, 'last_sent_at' => now()])->save();
        $this->deliverOrQueue($alert);

        return $count;
    }

    /** Deliver every queued recipient of an alert (also the queued job's entry point). */
    public function deliverPending(MenuCostAlert $alert): MenuCostAlert
    {
        foreach ($alert->deliveries()->where('status', 'queued')->pluck('id') as $id) {
            $this->attempt($alert, (int) $id, ['queued']);
        }

        return $this->refreshStatus($alert);
    }

    /**
     * Scheduled work: due automatic retries, queued deliveries left behind, and stale "sending"
     * rows. Reads and writes the app database only. @return array{attempted: int, stale: int}
     */
    public function processDue(): array
    {
        $staleBefore = now()->subMinutes((int) config('menu_cost.stale_sending_minutes', 15));
        $stale = MenuCostAlertDelivery::where('status', 'sending')->where('last_attempt_at', '<', $staleBefore)->get();
        foreach ($stale as $d) {
            MenuCostAlertDelivery::whereKey($d->id)->where('status', 'sending')->update([
                'status' => 'failed', 'next_attempt_at' => null, 'updated_at' => now(),
                'last_error' => self::UNKNOWN . ': the sending process stopped. Not resent automatically; check with the recipient, then use Resend if needed.',
            ]);
        }

        // Automatic retries need both switches; queued leftovers are always processed (and closed
        // as "not sent" by attempt() while e-mail is off).
        $retry = $this->emailEnabled() && (bool) $this->settings->live('auto_retry_enabled');
        $max = (int) $this->settings->get('max_delivery_attempts');
        $due = MenuCostAlertDelivery::query()
            ->where(function ($q) use ($max, $retry) {
                $q->where(fn ($q) => $q->where('status', 'queued')->where('updated_at', '<', now()->subMinutes(2)));
                if ($retry) {
                    $q->orWhere(fn ($q) => $q->where('status', 'failed')->where('attempts', '<', $max)->whereNotNull('next_attempt_at')->where('next_attempt_at', '<=', now()));
                }
            })
            ->orderBy('id')->limit(200)->get(['id', 'alert_id', 'status']);

        $alerts = [];
        foreach ($due as $d) {
            $alert = $alerts[$d->alert_id] ??= MenuCostAlert::find($d->alert_id);
            if ($alert) {
                $this->attempt($alert, $d->id, [$d->status]);
            }
        }
        foreach ($alerts as $alert) {
            $alert && $this->refreshStatus($alert);
        }
        foreach ($stale->pluck('alert_id')->unique() as $id) {
            ($a = MenuCostAlert::find($id)) && $this->refreshStatus($a);
        }

        return ['attempted' => $due->count(), 'stale' => $stale->count()];
    }

    /** Overall notification status from the deliveries. */
    public function refreshStatus(MenuCostAlert $alert): MenuCostAlert
    {
        $counts = $alert->deliveries()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all();
        $total = array_sum($counts);
        $accepted = (int) ($counts['accepted'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);

        $status = match (true) {
            $total === 0                    => 'draft',
            $accepted === $total            => 'sent',
            $failed + $accepted === $total  => $accepted > 0 ? 'partial' : 'failed',
            default                         => 'queued',
        };
        if ($alert->delivery_status !== $status) {
            $alert->forceFill(['delivery_status' => $status])->save();
        }

        return $alert;
    }

    /** Create a queued delivery for each recipient that has none yet. */
    private function queueRecipients(MenuCostAlert $alert): void
    {
        $now = now();
        $seen = [];
        foreach ((array) $alert->recipients as $group) {
            foreach ((array) ($group['emails'] ?? []) as $email) {
                $email = strtolower(trim((string) $email));
                if (isset($seen[$email]) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $seen[$email] = true;
                foreach (array_keys($this->channels()) as $channel) {
                    DB::connection('mysql')->table('menu_cost_alert_deliveries')->insertOrIgnore([
                        'alert_id' => $alert->id, 'channel' => $channel, 'recipient' => mb_substr($email, 0, 190),
                        'group_name' => mb_substr((string) ($group['name'] ?? ''), 0, 100), 'status' => 'queued',
                        'attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
        $this->refreshStatus($alert);
    }

    private function deliverOrQueue(MenuCostAlert $alert): MenuCostAlert
    {
        if (config('menu_cost.queue') && config('queue.default') !== 'sync') {
            DeliverMenuCostAlert::dispatch($alert->id);

            return $this->refreshStatus($alert);
        }

        return $this->deliverPending($alert);
    }

    /** Claim one delivery (from the given statuses) and attempt it. */
    private function attempt(MenuCostAlert $alert, int $deliveryId, array $from): void
    {
        if (!$this->emailEnabled()) {
            // Master switch off: hand nothing to the mail server. A queued delivery is closed as not
            // sent (no automatic retry later); a failed one is left as it is.
            MenuCostAlertDelivery::whereKey($deliveryId)->where('status', 'queued')->update([
                'status' => 'failed', 'next_attempt_at' => null, 'last_error' => self::SWITCHED_OFF, 'updated_at' => now(),
            ]);

            return;
        }
        $claimed = MenuCostAlertDelivery::whereKey($deliveryId)->whereIn('status', $from)
            ->update(['status' => 'sending', 'last_attempt_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return; // another process has it, or it changed meanwhile
        }
        $delivery = MenuCostAlertDelivery::find($deliveryId);
        $channel = $this->channels()[$delivery->channel] ?? null;
        $attempts = $delivery->attempts + 1;

        try {
            if (!$channel) {
                throw new \RuntimeException("Channel [{$delivery->channel}] is not configured.");
            }
            $channel->deliver($alert, $delivery);
            $delivery->forceFill([
                'status' => 'accepted', 'attempts' => $attempts, 'accepted_at' => now(),
                'last_error' => null, 'next_attempt_at' => null,
            ])->save();
        } catch (Throwable $e) {
            $max = (int) $this->settings->get('max_delivery_attempts');
            $autoRetry = (bool) $this->settings->get('auto_retry_enabled');
            $error = app(SecretRedactor::class)->redact($e->getMessage());
            $delay = null;
            if ($e instanceof DeliveryOutcomeUnknown) {
                // The mail service may have accepted it (e.g. Microsoft Graph time-out after sending): recorded
                // like a stale "sending" row, so neither automatic retries nor "Retry failed" send it again.
                $error = str_starts_with($error, self::UNKNOWN) ? $error : self::UNKNOWN . ': ' . $error;
                $retry = false;
            } else {
                $error = class_basename($e) . ': ' . $error;
                // Permanent failures (too large, sender or permission refused) fail the same way again.
                $retry = $autoRetry && $attempts < $max && !$e instanceof PermanentDeliveryFailure;
                $delay = $retry ? self::retryDelay($attempts, $e) : null;
                if ($retry && $delay === null) {
                    // Retry-After asks for longer than the automatic retry window: stop rather than retry early.
                    $retry = false;
                    $error = 'Retry-After beyond 24 h, not retried automatically (use "Retry failed" later). ' . $error;
                }
            }
            $delivery->forceFill([
                'status'          => 'failed',
                'attempts'        => $attempts,
                'last_error'      => mb_substr($error, 0, 250),
                'next_attempt_at' => $retry ? now()->addSeconds($delay) : null,
            ])->save();
        }
    }

    /** Automatic retries are planned at most this far ahead. */
    public const RETRY_WINDOW_SECONDS = 86400;

    /**
     * Seconds until the next automatic attempt: 5, 10, 20 … minutes, or longer when the mail service
     * asked for it (Retry-After). Never earlier than asked: when the requested delay is beyond the
     * retry window, null (no automatic retry) instead of a shorter delay.
     */
    public static function retryDelay(int $attempts, Throwable $e): ?int
    {
        $backoff = 300 * 2 ** max(0, $attempts - 1);
        $asked = $e instanceof RetryAfterHint ? (int) $e->retryAfterSeconds() : 0;
        $delay = max($backoff, $asked);

        return $delay > self::RETRY_WINDOW_SECONDS ? null : $delay;
    }

    /** @return array<string, AlertChannel> */
    private function channels(): array
    {
        if ($this->channels === null) {
            $this->channels = [];
            foreach ((array) config('menu_cost.channels', []) as $key => $class) {
                $this->channels[$key] = app($class);
            }
        }

        return $this->channels;
    }
}
