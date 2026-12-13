<?php

namespace App\Console\Commands;

use App\Models\ReportEmailLog;
use App\Models\ReportSchedule;
use App\Services\ReportMailer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Due schedules, every 5 minutes. Each recipient gets its own e-mail, and every recipient ends in one of:
 *  - accepted by the mail service (not proof of delivery),
 *  - outcome unknown (the mail service may have accepted it: never sent again automatically),
 *  - failed permanently (too large, sender or permission refused: never retried automatically),
 *  - failed temporarily (throttled, unavailable, no connection): retried, ONLY for those recipients, at
 *    most MAX_ATTEMPTS times a day in total, 15 then 30 minutes apart, or later when the mail service
 *    asked for it (Retry-After, never shortened: a retry that would fall after midnight is not made).
 *    Recipients that already have an outcome are not e-mailed again automatically.
 * When nothing is left to retry the schedule is finished for the day (last_sent_on). Finished means
 * "attempted", not "delivered": the summary (last_result) and the history list each recipient's outcome.
 *
 * Retry state lives in the application cache (the database store in production), so it survives
 * container restarts. A per-schedule cache lock keeps two sends of one schedule from overlapping. If the
 * state is missing after today's automatic send already ran (cache emptied), nobody is e-mailed again:
 * the day is closed and "Last run" says so. This avoids duplicate sends; it is not an exactly-once guarantee.
 */
class SendScheduledReports extends Command
{
    protected $signature = 'reports:email-scheduled
                            {--id= : Only this schedule.}
                            {--by= : Staff name for "Send now" (shown in the email and the history).}
                            {--force : Send now even if off, not its day/time, or already sent today.}';

    protected $description = 'Email the scheduled report exports (Settings → Scheduled Report Emails) that are due.';

    /** Automatic attempts per schedule per day, the first one included. */
    public const MAX_ATTEMPTS = 3;

    /** Minutes before the 2nd and 3rd attempt (unless Retry-After asks for longer). */
    public const BACKOFF_MINUTES = [15, 30];

    public function handle(ReportMailer $mailer): int
    {
        $schedules = ReportSchedule::query()
            ->when($this->option('id'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        if ($this->option('id') && $schedules->isEmpty()) {
            $this->error('Schedule not found.');
            return self::FAILURE;
        }

        $force  = (bool) $this->option('force');
        $failed = false;
        $ran    = 0;

        foreach ($schedules as $schedule) {
            if (!$force && (!$schedule->isDue() || $this->waitingForRetry($schedule))) {
                continue;
            }
            // One send per schedule at a time (scheduler run, retry, "Send now"), across containers:
            // the lock lives in the shared database cache. Checked again once it is held.
            $lock = Cache::lock(self::lockKey($schedule), self::LOCK_SECONDS);
            if (!$lock->get()) {
                $this->warn("[{$schedule->name}] Skipped: this schedule is being sent by another process right now.");
                $failed = $failed || $force;
                continue;
            }
            try {
                $schedule->refresh();
                if (!$force && (!$schedule->isDue() || $this->waitingForRetry($schedule))) {
                    continue;
                }
                $ran++;
                $failed = !$this->sendOne($schedule, $mailer) || $failed;
            } finally {
                $lock->release();
            }
        }

        if ($ran === 0) {
            $this->info('No schedule is due right now.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Longest a send may hold the schedule's lock (a crashed process frees it after this). */
    public const LOCK_SECONDS = 1800;

    public static function lockKey(ReportSchedule $schedule): string
    {
        return 'report-schedule:' . $schedule->id . ':sending';
    }

    /** Cache key of today's retry state: ['attempt' => n, 'pending' => [emails], 'retry_at' => unix time]. */
    public static function retryKey(ReportSchedule $schedule, ?string $day = null): string
    {
        return 'report-schedule:' . $schedule->id . ':' . ($day ?? now()->toDateString()) . ':retry';
    }

    /** Did an automatic (not "Send now") send of this schedule already write history rows today? */
    private function automaticSendRanToday(ReportSchedule $schedule): bool
    {
        return ReportEmailLog::where('report_schedule_id', $schedule->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->where(fn ($q) => $q->whereNull('sent_by')->orWhere('sent_by', 'not like', '%(Send now)'))
            ->exists();
    }

    private function waitingForRetry(ReportSchedule $schedule): bool
    {
        $state = Cache::get(self::retryKey($schedule));

        return is_array($state) && now()->getTimestamp() < (int) ($state['retry_at'] ?? 0);
    }

    private function sendOne(ReportSchedule $schedule, ReportMailer $mailer): bool
    {
        $today      = now()->toDateString();
        $force      = (bool) $this->option('force');
        $keys       = $schedule->reportKeys();
        $recipients = $schedule->recipientList();
        $retryKey   = self::retryKey($schedule, $today);
        $state      = Cache::get($retryKey);
        $state      = is_array($state) ? $state : null;

        if (!$keys || !$recipients) {
            $this->warn("[{$schedule->name}] Nothing to send: choose at least one report and one recipient.");
            return false;
        }

        // Fail safe: an automatic send already ran today but its retry state is gone (cache emptied or
        // lost). Which recipients were accepted is then unknown here, so nobody is e-mailed again.
        if (!$state && !$force && $this->automaticSendRanToday($schedule)) {
            $schedule->update([
                'last_sent_on' => $today,
                'last_result'  => now()->format('d M Y H:i') . ' — Not sent again: today\'s automatic send already ran, but its retry '
                    . 'information is missing (application cache emptied). Recipients with a temporary failure were not retried. '
                    . 'Check the history and use Send now if needed.',
            ]);
            $this->warn("[{$schedule->name}] Retry information missing after today's send: not sent again (see history).");
            return false;
        }

        // An automatic retry goes only to the recipients whose earlier attempt failed temporarily
        // (and who are still on the list). "Send now" (--force) always sends to everyone.
        if ($state && !$force) {
            $recipients = array_values(array_intersect($recipients, (array) $state['pending']));
            if (!$recipients) {
                Cache::forget($retryKey);
                $schedule->update(['last_sent_on' => $today]);
                return true;
            }
        }
        $attempt = $force ? 1 : (int) ($state['attempt'] ?? 0) + 1;

        [$from, $to] = $schedule->range();

        try {
            $by     = $this->option('by');
            $result = $mailer->send(
                $keys, $from, $to, $recipients,
                note:     $schedule->note ?: null,
                sentBy:   $by ? $by . ' (Send now)' : null,
                title:    $schedule->name,
                schedule: $schedule,
            );
        } catch (\Throwable $e) {
            report($e);
            // Marked as done for today so a broken report doesn't retry every 5 minutes; "Send now" retries.
            Cache::forget($retryKey);
            $schedule->update(array_filter([
                'last_sent_on' => $force ? null : $today,
                'last_result'  => now()->format('d M Y H:i') . ' — Failed: ' . $e->getMessage(),
            ]));
            $this->error("[{$schedule->name}] Could not build reports: " . $e->getMessage());
            return false;
        }

        $sent      = $result['sent'];
        $unknown   = $result['unknown'] ?? [];
        $failed    = $result['failed'];
        $permanent = $result['permanent'] ?? [];
        $temporary = array_values(array_diff(array_keys($failed), $permanent));

        $retryAt = null;
        $beyondWindow = null;
        if ($force) {
            $this->settleRetryListAfterSendNow($schedule, $state, array_merge($sent, array_keys($unknown), $permanent));
        } elseif ($temporary && $attempt < self::MAX_ATTEMPTS) {
            // Never earlier than Retry-After. A retry that would fall after today is not shortened: it is
            // not made (today's retry window ends at midnight).
            $asked = max([0, ...array_values(array_intersect_key($result['retry_after'] ?? [], array_flip($temporary)))]);
            $next = now()->addSeconds(max(self::BACKOFF_MINUTES[$attempt - 1] * 60, (int) $asked));
            if ($next->greaterThan(now()->endOfDay())) {
                $beyondWindow = $next;
                Cache::forget($retryKey);
            } else {
                $retryAt = $next;
                Cache::put($retryKey, ['attempt' => $attempt, 'pending' => $temporary, 'retry_at' => $retryAt->getTimestamp()], now()->endOfDay());
            }
        } else {
            Cache::forget($retryKey);
        }

        $summary = $this->summary($result, compact('recipients', 'temporary', 'from', 'to', 'attempt', 'retryAt', 'beyondWindow', 'force'));

        // Not finished while a temporary failure waits for its retry; otherwise finished for today.
        // "Send now" (--force) is an extra copy: it doesn't stop or replace today's automatic send.
        $schedule->update(array_filter([
            'last_sent_on' => !$force && !$retryAt ? $today : null,
            'last_result'  => $summary,
        ]));

        $this->info("[{$schedule->name}] {$summary}");

        return $sent && !$failed && !$unknown;
    }

    /** "Send now" is an extra copy: recipients it settled are taken off today's automatic retry list. */
    private function settleRetryListAfterSendNow(ReportSchedule $schedule, ?array $state, array $settled): void
    {
        if (!$state) {
            return;
        }
        $key = self::retryKey($schedule);
        $pending = array_values(array_diff((array) $state['pending'], $settled));
        if ($pending) {
            Cache::put($key, ['pending' => $pending] + $state, now()->endOfDay());
            return;
        }
        Cache::forget($key);
        $schedule->update(['last_sent_on' => now()->toDateString()]);
    }

    /**
     * One line per run, e.g. "13 Dec 2026 07:00 — Partly accepted (12 Dec – 12 Dec 2026): accepted by the
     * mail service for a@…; failed for b@… (temporary: retry at 07:15, attempt 2 of 3): …".
     */
    private function summary(array $result, array $run): string
    {
        ['recipients' => $recipients, 'temporary' => $temporary, 'from' => $from, 'to' => $to,
            'attempt' => $attempt, 'retryAt' => $retryAt, 'beyondWindow' => $beyondWindow, 'force' => $force] = $run;
        $sent = $result['sent'];
        $unknown = $result['unknown'] ?? [];
        $failed = $result['failed'];
        $permanent = $result['permanent'] ?? [];
        $headline = match (true) {
            $sent && !$failed && !$unknown => 'Accepted',
            (bool) $sent                   => 'Partly accepted',
            $unknown && !$failed           => 'Outcome unknown',
            default                        => 'Not accepted',
        };
        $parts = [];
        if ($sent) {
            $parts[] = 'accepted by the mail service for ' . implode(', ', $sent);
        }
        if ($unknown) {
            $parts[] = 'outcome unknown for ' . implode(', ', array_keys($unknown)) . ' (may have arrived; not resent automatically: check with them)';
        }
        if ($permanent) {
            $parts[] = 'failed for ' . implode(', ', $permanent) . ' (not retried automatically): ' . mb_substr((string) $failed[$permanent[0]], 0, 300);
        }
        if ($temporary) {
            $next = match (true) {
                $force          => 'not retried automatically (Send now)',
                $retryAt !== null => 'retry at ' . $retryAt->format('H:i') . ', attempt ' . ($attempt + 1) . ' of ' . self::MAX_ATTEMPTS,
                $beyondWindow !== null => 'not retried: the mail service asked to wait until ' . $beyondWindow->format('d M H:i')
                    . ', after today\'s retry window; use Send now later',
                default         => 'no retries left today (' . $attempt . ' of ' . self::MAX_ATTEMPTS . ' attempts)',
            };
            $parts[] = 'failed for ' . implode(', ', $temporary) . ' (temporary: ' . $next . '): ' . mb_substr((string) $failed[$temporary[0]], 0, 300);
        }

        return sprintf('%s — %s (%s – %s): %s', now()->format('d M Y H:i'), $headline, $from->format('d M'), $to->format('d M Y'),
            $parts ? implode('; ', $parts) : 'nothing sent to ' . implode(', ', $recipients));
    }
}
