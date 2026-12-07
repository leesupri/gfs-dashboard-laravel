<?php

namespace App\Console\Commands;

use App\Services\ReportMailer;
use App\Services\ReportSchedule;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendScheduledReports extends Command
{
    protected $signature = 'reports:email-scheduled
                            {--force : Send now even if disabled, before the send time, or already sent today.}';

    protected $description = 'Email the scheduled report exports (Settings → Scheduled Report Email) once a day.';

    public function handle(ReportMailer $mailer): int
    {
        $s     = ReportSchedule::get();
        $force = (bool) $this->option('force');
        $today = now()->toDateString();

        if (!$force) {
            if (!$s->enabled) {
                $this->info('Scheduled report email is turned off.');
                return self::SUCCESS;
            }
            if (now()->format('H:i') < $s->time) {
                $this->info("Not yet time to send (scheduled {$s->time}).");
                return self::SUCCESS;
            }
            if ($s->lastSent === $today) {
                $this->info("Already sent today ({$today}).");
                return self::SUCCESS;
            }
        }

        [$recipients] = ReportMailer::parseRecipients($s->recipients);
        if (!$s->reports || !$recipients) {
            $this->warn('Nothing to send: choose at least one report and one recipient.');
            return self::FAILURE;
        }

        [$from, $to] = ReportMailer::periodRange($s->period);
        $from = $from->copy()->startOfDay();
        $to   = $to->copy()->endOfDay();

        try {
            $result = $mailer->send($s->reports, $from, $to, $recipients, $s->note ?: null);
        } catch (\Throwable $e) {
            report($e);
            ReportSchedule::markSent($today, 'Failed: ' . $e->getMessage());
            $this->error('Could not build reports: ' . $e->getMessage());
            return self::FAILURE;
        }

        $summary = sprintf(
            '%s (%s – %s): sent to %s%s',
            now()->format('d M Y H:i'),
            $from->format('d M'),
            $to->format('d M Y'),
            $result['sent'] ? implode(', ', $result['sent']) : 'nobody',
            $result['failed'] ? '; failed: ' . implode(', ', array_keys($result['failed'])) : ''
        );

        // Mark the day done only if at least one email went out, so a mail outage is retried next run.
        if ($result['sent']) {
            ReportSchedule::markSent($today, $summary);
        } else {
            ReportSchedule::markSent($s->lastSent ?? '', 'Failed ' . $summary);
        }

        $this->info($summary);

        return $result['sent'] ? self::SUCCESS : self::FAILURE;
    }
}
