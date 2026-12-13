<?php

namespace App\Services\MenuCost;

use App\Mail\Transport\MailFailureLog;
use App\Mail\MenuCostReminderMail;
use App\Models\MenuCostAlert;
use App\Models\MenuCostRecipientGroup;
use App\Models\StaffAuditLog;
use App\Services\Reports\ItemEngineeringReport;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheWarmer;
use App\Services\Reports\ReportQueryProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Automatic menu cost work, run by the scheduler (menu-cost:run). Everything is OFF by default,
 * and each part has its own switch (Settings → Menu Cost Alerts):
 *   auto_enabled        automatic detection (new flagged / new critical / cost increase)
 *   daily_digest, weekly_digest   scheduled digests
 *   snapshots_enabled   daily cost snapshots
 *   reminders_enabled   reminders of unresolved alerts
 *   auto_retry_enabled  automatic retries of failed deliveries (MenuCostAlertDispatcher)
 *   email_enabled       MASTER e-mail switch: while off, scheduled alerts are stored as drafts and
 *                       no e-mail of any kind (alert, retry, reminder) is handed to the mail server.
 *
 * One Menu Engineering calculation per due run (sales items, Price 2, average cost, the last
 * digest_period_days of sales), reused for snapshots, detections and digests. It goes through
 * the same protection as report-cache warming and never bypasses it:
 *   - processing windows: the calculation is "heavy", so it only runs where heavy work is allowed
 *     (pre-open, or after EOD when the after-EOD window requires a closed End of Day);
 *   - Quinos must answer a ping and not be in the slow state;
 *   - background admission: Quinos' process list must be readable and no long query of this
 *     account may be running;
 *   - the global background slot and the heavy slot (one background calculation at a time);
 *   - a cooldown after repeated failures.
 * When anything says no, nothing is calculated and the run is recorded as skipped.
 */
class MenuCostAutomation
{
    public const REPORT_KEY = 'menu-cost-alerts';

    /** Failures in a row before the automatic run pauses, and for how long (seconds). */
    private const FAILURE_LIMIT = 3;
    private const FAILURE_COOLDOWN = 3600;

    public function __construct(
        private MenuCostSettings $settings,
        private MenuCostAlertService $alerts,
        private MenuCostSnapshots $snapshots,
        private MenuCostDeduplicator $dedup,
        private MenuCostAlertDispatcher $dispatcher,
    ) {
    }

    /**
     * @param  bool  $force  run the due tasks now even before their time of day (still protected)
     * @return array{status: string, message: string, alerts: list<string>, snapshots: int}
     */
    public function run(?CarbonImmutable $now = null, bool $force = false, bool $dryRun = false): array
    {
        $now ??= CarbonImmutable::now(config('app.timezone'));
        $s = $this->settings->all();

        // Deliveries due for a retry need only the app database.
        if (!$dryRun) {
            $this->dispatcher->processDue();
        }

        if (!self::anythingOn($s)) {
            return $this->finish('disabled', 'Automatic detection, digests, snapshots and reminders are off.', record: false);
        }

        $lock = null;
        try {
            $lock = app(ReportCacheManager::class)->store()->lock('gfs:menu-cost:run', 3600);
            if (!$lock->get()) {
                return $this->finish('skipped', 'Another menu cost run is in progress.');
            }
        } catch (Throwable $e) {
            return $this->finish('skipped', 'Lock store unavailable: ' . class_basename($e));
        }

        try {
            return $this->runLocked($now, $s, $force, $dryRun);
        } finally {
            $lock->release();
        }
    }

    private function runLocked(CarbonImmutable $now, array $s, bool $force, bool $dryRun): array
    {
        $sent = [];

        // Reminders read the app database only, and are e-mails: they need the master switch.
        if ($s['reminders_enabled'] && !$dryRun && $this->settings->emailEnabled()) {
            $sent = array_merge($sent, $this->reminders($now, $s));
        }

        $tasks = $this->dueTasks($now, $s, $force);
        if ($tasks === []) {
            return $this->finish('idle', 'Nothing due.', $sent, record: $sent !== []);
        }

        $cool = (array) $this->settings->state('cooldown', []);
        if (!empty($cool['until']) && $now->getTimestamp() < (int) $cool['until']) {
            return $this->finish('skipped', 'Cooling down after repeated failures until ' . date('H:i', (int) $cool['until']) . '.', $sent);
        }

        if ($reason = $this->admission($now)) {
            return $this->finish('skipped', $reason, $sent);
        }

        $cache = app(ReportCacheManager::class);
        $release = $cache->gate()->acquireSlot('heavy', ['report' => self::REPORT_KEY, 'trigger' => 'schedule', 'weight' => 'heavy']);
        if (!$release) {
            return $this->finish('skipped', ($cache->gate()->refusal() ?? 'No background slot free') . '.', $sent);
        }

        try {
            $warmer = app(ReportCacheWarmer::class);
            $end = $warmer->eodClosed($now) ? $now : $now->subDay();
            $f = [
                'view' => 'menu', 'q' => '', 'dept' => '', 'category' => '', 'active' => 'yes', 'type' => 'sales',
                'price_level' => ItemEngineeringReport::DEFAULT_PRICE_LEVEL, 'basis' => 'average',
                'start' => $end->subDays($s['digest_period_days'] - 1)->toDateString(), 'end' => $end->toDateString(),
                'scope' => 'category', 'class' => '', 'flag' => '', 'target' => 35.0, 'cost_min' => null, 'cost_max' => null,
                'supplier' => '', 'sort' => 'name',
            ];
            $t0 = hrtime(true);
            $result = app(ItemEngineeringReport::class)->run($f);
            $ms = (int) ((hrtime(true) - $t0) / 1e6);
        } catch (Throwable $e) {
            $release();
            if (!$dryRun) {
                $this->failure($now); // a dry run never changes the scheduler's cooldown
            }

            return $this->finish('failed', 'Calculation failed: ' . class_basename($e) . '. Nothing was sent.', $sent);
        }
        $release();
        if (!$dryRun) {
            $this->settings->setState('cooldown', []);
        }

        $calculatedAt = CarbonImmutable::now(config('app.timezone'));
        $rows = $result['rows'];
        $evals = $this->alerts->evaluateRows($rows, $f['price_level'], $f['basis'], $now);
        $written = 0;

        if ($dryRun) {
            return $this->finish('dry-run', sprintf('Calculated %d items in %.1f s; nothing stored or sent.', $rows->count(), $ms / 1000), record: false);
        }

        if ($s['snapshots_enabled'] && in_array('snapshot', $tasks, true)) {
            $written = $this->snapshots->record($rows, $evals, $f['price_level'], $f['basis'], $calculatedAt);
            $this->snapshots->prune();
        }

        if (in_array('daily', $tasks, true) && self::detectionOn($s)
            && ($a = $this->detections($rows, $evals, $f, $result['period'], $calculatedAt, $s))) {
            $sent[] = $a;
        }
        if (in_array('daily', $tasks, true) && $s['daily_digest']
            && ($a = $this->digest($rows, $evals, $f, $result['period'], $calculatedAt, 'receives_daily', $s))) {
            $sent[] = $a;
        }
        if (in_array('weekly', $tasks, true) && $s['weekly_digest']
            && ($a = $this->digest($rows, $evals, $f, $result['period'], $calculatedAt, 'receives_weekly', $s))) {
            $sent[] = $a;
        }

        $today = $now->toDateString();
        if (in_array('daily', $tasks, true) || in_array('snapshot', $tasks, true)) {
            $this->settings->setState('last_daily', $today);
        }
        if (in_array('weekly', $tasks, true)) {
            $this->settings->setState('last_weekly', $now->format('o-\WW'));
        }

        return $this->finish('done', sprintf('Calculated %d items in %.1f s; %d snapshot(s) stored; %d alert(s).',
            $rows->count(), $ms / 1000, $written, count($sent)), $sent, snapshots: $written);
    }

    /** Tasks due now: snapshot, daily, weekly. */
    public function dueTasks(CarbonImmutable $now, array $s, bool $force = false): array
    {
        $tasks = [];
        $today = $now->toDateString();
        $dailyDue = $this->settings->state('last_daily') !== $today && ($force || $now->format('H:i') >= $s['daily_time']);
        if ($dailyDue && $s['require_eod'] && !$force && !app(ReportCacheWarmer::class)->eodClosed($now)) {
            $dailyDue = false; // waits for End of Day; tried again on the next run
        }
        if ($dailyDue) {
            if ($s['snapshots_enabled']) {
                $tasks[] = 'snapshot';
            }
            if ($s['daily_digest'] || self::detectionOn($s)) {
                $tasks[] = 'daily';
            }
        }
        if ($s['weekly_digest']
            && (int) $now->isoWeekday() === (int) $s['weekly_day']
            && $this->settings->state('last_weekly') !== $now->format('o-\WW')
            && ($force || $now->format('H:i') >= $s['weekly_time'])) {
            $tasks[] = 'weekly';
        }

        return $tasks;
    }

    /** Reason to hold back the calculation now, or null. Same checks as report-cache warming. */
    public function admission(CarbonImmutable $now): ?string
    {
        $warmer = app(ReportCacheWarmer::class);
        if (!in_array('heavy', $warmer->allowedWeights($now), true)) {
            return 'Outside the processing windows for heavy work (operating hours, or End of Day not closed yet).';
        }
        $ping = app(ReportQueryProbe::class)->ping('reports_mysql');
        if (!$ping['ok']) {
            return 'Quinos database unreachable.';
        }
        $cache = app(ReportCacheManager::class);
        $adaptive = $cache->adaptive();
        $adaptive->recordPing($ping['ms']);
        if ($adaptive->sourceState()['state'] === 'slow') {
            return 'Quinos is responding slowly: automatic work paused.';
        }
        if ($reason = $cache->gate()->backgroundAdmission()) {
            return $reason . '.';
        }

        return null;
    }

    /** One consolidated alert of newly flagged, newly critical and increased items (deduplicated). */
    private function detections(Collection $rows, array $evals, array $f, ?array $period, CarbonImmutable $at, array $s): ?string
    {
        $claimed = [];
        $fingerprints = [];
        $seen = [];
        $evaluated = [];

        foreach ($rows as $r) {
            $e = $evals[$r['id']];
            if (!$e['complete']) {
                continue;
            }
            $evaluated[] = (int) $r['id'];
            $events = [];
            if ($s['notify_new_critical'] && $e['severity'] === 'critical') {
                $events[] = ['critical', 0.0];
            }
            if ($s['notify_new_flagged'] && in_array($e['severity'], ['warning', 'high'], true)) {
                $events[] = [$e['severity'], $e['thresholds'][$e['severity'] === 'high' ? 'high' : 'warning']];
            }
            if ($s['notify_cost_increase'] && in_array('cost_increase', $e['reasons'], true)) {
                $events[] = ['cost_increase', $e['thresholds']['increase']];
            }
            foreach ($events as [$reason, $threshold]) {
                $fp = MenuCostDeduplicator::fingerprint((int) $r['id'], $reason, (float) $threshold, $e['severity'], $f['price_level'], $f['basis']);
                $seen[] = $fp;
                if ($this->dedup->claim($fp, (int) $r['id'], $reason, $e['severity'], (float) $r['cost'])) {
                    $claimed[$r['id']] = $r;
                    $fingerprints[] = $fp;
                }
            }
        }
        $this->dedup->clearMissing($evaluated, $seen);

        if ($claimed === []) {
            return null;
        }
        $recipients = MenuCostAlertService::recipientSnapshot(MenuCostRecipientGroup::where('active', true)->where('receives_daily', true)->get());
        $payload = $this->alerts->payload(collect(array_values($claimed)), $evals, $f, $period, $at);
        $alert = $this->alerts->create($payload, 'detection', 'schedule', null, $recipients, null);
        $this->dedup->attach($fingerprints, $alert->id);
        $this->audit($alert, 'Created by the schedule (new cost issues)');

        return $this->deliver($alert, $recipients);
    }

    private function digest(Collection $rows, array $evals, array $f, ?array $period, CarbonImmutable $at, string $groupFlag, array $s): ?string
    {
        $flagged = $rows->filter(fn ($r) => in_array($evals[$r['id']]['severity'], ['critical', 'high', 'warning', 'data_issue'], true));
        if ($flagged->isEmpty()) {
            return null;
        }
        $payload = $this->alerts->payload($flagged, $evals, $f, $period, $at);
        $payload['summary']['total_items'] = $rows->count();
        $payload['summary']['listed'] = min(count($payload['items']), $s['digest_max_items']);
        $payload['items'] = array_slice($payload['items'], 0, $s['digest_max_items']);

        $recipients = MenuCostAlertService::recipientSnapshot(MenuCostRecipientGroup::where('active', true)->where($groupFlag, true)->get());
        $alert = $this->alerts->create($payload, 'digest', 'schedule', null, $recipients, null);
        $this->audit($alert, $groupFlag === 'receives_weekly' ? 'Weekly digest created by the schedule' : 'Daily digest created by the schedule');

        return $this->deliver($alert, $recipients);
    }

    /** Reminder of unresolved alerts older than reminder_days, at most once a day. */
    private function reminders(CarbonImmutable $now, array $s): array
    {
        if ($this->settings->state('last_reminder') === $now->toDateString() || $now->format('H:i') < $s['daily_time']) {
            return [];
        }
        $open = MenuCostAlert::whereIn('workflow_status', MenuCostAlert::UNRESOLVED)
            ->where('delivery_status', '!=', 'draft')
            ->where('created_at', '<=', $now->subDays($s['reminder_days']))
            ->orderBy('created_at')->limit(50)->get();
        $this->settings->setState('last_reminder', $now->toDateString());
        if ($open->isEmpty()) {
            return [];
        }
        $emails = MenuCostRecipientGroup::where('active', true)->where('receives_daily', true)->get()
            ->flatMap(fn ($g) => $g->addresses())->unique()->values();
        $accepted = 0;
        foreach ($emails as $email) {
            try {
                Mail::to($email)->send(new MenuCostReminderMail($open));
                $accepted++;
            } catch (Throwable $e) {
                // Reminders are informational and sent once a day (never retried); the alerts themselves
                // keep their own status. Logged so a failure stays visible.
                MailFailureLog::record('Menu cost reminder e-mail', $e, ['to' => $email]);
            }
        }
        MenuCostAlert::whereIn('id', $open->pluck('id'))->update(['last_reminded_at' => now()]);

        return $accepted > 0 ? ['reminder: ' . $open->count() . ' unresolved'] : [];
    }

    /** Send a scheduled alert when e-mail is on and it has recipients; otherwise it stays a draft. */
    private function deliver(MenuCostAlert $alert, array $recipients): string
    {
        if ($recipients === []) {
            return $alert->reference . ' (draft: no recipient group)';
        }
        if (!$this->settings->emailEnabled()) {
            return $alert->reference . ' (draft: e-mail delivery off)';
        }
        $this->dispatcher->send($alert);

        return $alert->reference;
    }

    /** Is any automatic part switched on? (Otherwise the run touches nothing but due deliveries.) */
    public static function anythingOn(array $s): bool
    {
        return $s['auto_enabled'] || $s['snapshots_enabled'] || $s['daily_digest'] || $s['weekly_digest'] || $s['reminders_enabled'];
    }

    private static function detectionOn(array $s): bool
    {
        return $s['auto_enabled'] && ($s['notify_new_flagged'] || $s['notify_new_critical'] || $s['notify_cost_increase']);
    }

    private function failure(CarbonImmutable $now): void
    {
        $state = (array) $this->settings->state('cooldown', []);
        $failures = (int) ($state['failures'] ?? 0) + 1;
        $this->settings->setState('cooldown', [
            'failures' => $failures,
            'until'    => $failures >= self::FAILURE_LIMIT ? $now->getTimestamp() + self::FAILURE_COOLDOWN : null,
        ]);
    }

    private function audit(MenuCostAlert $alert, string $what): void
    {
        StaffAuditLog::create([
            'actor_staff_user_id' => null,
            'action'              => 'menu_cost_alert.create',
            'description'         => "{$alert->reference}: {$what}; {$alert->item_count} item(s), severity {$alert->severity}.",
        ]);
    }

    private function finish(string $status, string $message, array $alerts = [], bool $record = true, int $snapshots = 0): array
    {
        $out = ['status' => $status, 'message' => $message, 'alerts' => $alerts, 'snapshots' => $snapshots];
        if ($record) {
            try {
                $this->settings->setState('last_run', $out + ['at' => now()->toIso8601String()]);
            } catch (Throwable) {
            }
        }

        return $out;
    }
}
