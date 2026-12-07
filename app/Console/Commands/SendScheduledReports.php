<?php

namespace App\Console\Commands;

use App\Models\ReportSchedule;
use App\Services\ReportMailer;
use Illuminate\Console\Command;

class SendScheduledReports extends Command
{
    protected $signature = 'reports:email-scheduled
                            {--id= : Only this schedule.}
                            {--by= : Staff name for "Send now" (shown in the email and the history).}
                            {--force : Send now even if off, not its day/time, or already sent today.}';

    protected $description = 'Email the scheduled report exports (Settings → Scheduled Report Emails) that are due.';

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
            if (!$force && !$schedule->isDue()) {
                continue;
            }
            $ran++;
            $failed = !$this->sendOne($schedule, $mailer) || $failed;
        }

        if ($ran === 0) {
            $this->info('No schedule is due right now.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function sendOne(ReportSchedule $schedule, ReportMailer $mailer): bool
    {
        $today      = now()->toDateString();
        $keys       = $schedule->reportKeys();
        $recipients = $schedule->recipientList();

        if (!$keys || !$recipients) {
            $this->warn("[{$schedule->name}] Nothing to send: choose at least one report and one recipient.");
            return false;
        }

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
            $schedule->update(array_filter([
                'last_sent_on' => $this->option('force') ? null : $today,
                'last_result'  => now()->format('d M Y H:i') . ' — Failed: ' . $e->getMessage(),
            ]));
            $this->error("[{$schedule->name}] Could not build reports: " . $e->getMessage());
            return false;
        }

        $summary = sprintf(
            '%s — %s to %s (%s – %s)%s',
            now()->format('d M Y H:i'),
            $result['sent'] ? 'Sent' : 'Failed',
            $result['sent'] ? implode(', ', $result['sent']) : implode(', ', $recipients),
            $from->format('d M'),
            $to->format('d M Y'),
            $result['failed'] ? '; failed for ' . implode(', ', array_keys($result['failed'])) : ''
        );

        // Only mark the day done if something went out, so a mail outage is retried on the next run.
        // "Send now" (--force) is an extra copy: it doesn't stop today's automatic send.
        $schedule->update(array_filter([
            'last_sent_on' => $result['sent'] && !$this->option('force') ? $today : null,
            'last_result'  => $summary,
        ]));

        $this->info("[{$schedule->name}] {$summary}");

        return (bool) $result['sent'];
    }
}
