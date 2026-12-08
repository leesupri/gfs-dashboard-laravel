<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RestrictTodayReport;
use App\Models\ReportCacheRun;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Reports\ReportCacheHealth;
use App\Services\Reports\ReportCacheLimits;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheMonitor;
use App\Services\Reports\ReportCacheOverrides;
use App\Services\Reports\ReportCachePolicy;
use App\Services\Reports\ReportCachePruner;
use App\Services\Reports\ReportCacheWarmer;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Report Cache Management (permission: settings.reportCache, see CheckRoutePermission):
 * the tabbed monitoring page, per-report policies, clearing single entries, safe pruning,
 * pausing scheduled warming, and the manual "Refresh" used on cached report pages (which
 * also needs the report's own permission). Every change is validated, rate limited
 * (routes) and written to the staff audit log. There is deliberately no "clear all".
 */
class ReportCacheController extends Controller
{
    private const RUN_STATUSES = ['success', 'failed', 'skipped', 'too-large', 'over-budget'];
    private const RUN_TRIGGERS = ['request', 'stale-refresh', 'manual', 'schedule', 'console'];
    public const TABS          = ['overview', 'policies', 'entries', 'history', 'config', 'health'];

    /** Settings → Report Cache Management. Read-only; only the open tab's data is loaded. */
    public function index(Request $request, ReportCacheMonitor $monitor, ReportCacheManager $cache)
    {
        $filters = $request->validate([
            'tab'     => ['nullable', Rule::in(self::TABS)],
            'report'  => ['nullable', 'string', 'max:60'],
            'status'  => ['nullable', Rule::in(self::RUN_STATUSES)],
            'trigger' => ['nullable', Rule::in(self::RUN_TRIGGERS)],
            'epage'   => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $tab  = $filters['tab'] ?? 'overview';
        $view = [
            'tab'      => $tab,
            'tabs'     => self::TABS,
            'overview' => $monitor->overview(),
            'filters'  => $filters,
            'statuses' => self::RUN_STATUSES,
            'triggers' => self::RUN_TRIGGERS,
            'policies' => $cache->registry()->all(),
            'limits'   => $cache->limits(),
        ];

        switch ($tab) {
            case 'overview':
                $view['reports'] = $monitor->reports(7);
                $view['classes'] = $this->safe(fn () => $cache->adaptive()->all()) ?? [];
                break;

            case 'policies':
                $view['defaults']  = $this->defaultPolicies();
                $view['overrides'] = ReportCacheOverrides::load();
                $view['classes']   = $this->safe(fn () => $cache->adaptive()->all()) ?? [];
                break;

            case 'entries':
                $view['entries'] = $monitor->entries($filters['report'] ?? null, (int) ($filters['epage'] ?? 1))->withQueryString();
                break;

            case 'history':
                [$view['runs'], $view['staffNames']] = $this->runs($filters);
                break;

            case 'config':
                $view['bounds']         = ReportCacheLimits::BOUNDS;
                $view['adaptive']       = $cache->adaptive()->config();
                $view['adaptiveBounds'] = ReportCacheLimits::ADAPTIVE;
                $view['prune']  = $this->safe(fn () => app(ReportCachePruner::class)->plan());
                break;

            case 'health':
                $view['health'] = app(ReportCacheHealth::class)->snapshot();
                break;
        }

        return view('settings.report-cache.index', $view);
    }

    /**
     * Change one report's cache policy (enable/disable, freshness, warming interval) or reset
     * it to the reviewed config. Stored as overrides in app_settings; only the differences from
     * config/report_cache.php are kept. Bounds match ReportCachePolicy. Audited.
     */
    public function policy(Request $request, ReportCacheManager $cache)
    {
        $keys = array_keys($cache->registry()->all());
        $data = $request->validate([
            'report'            => ['required', 'string', Rule::in($keys)],
            'action'            => ['required', Rule::in(['save', 'reset'])],
            'enabled'           => ['sometimes', 'boolean'],
            'current_fresh'     => ['required_if:action,save', 'integer', 'min:60', 'max:86400'],
            'current_max_stale' => ['required_if:action,save', 'integer', 'min:0', 'max:172800'],
            'history_fresh'     => ['required_if:action,save', 'integer', 'min:60', 'max:86400'],
            'history_max_stale' => ['required_if:action,save', 'integer', 'min:0', 'max:172800'],
            'warm_enabled'      => ['sometimes', 'boolean'],
            'warm_interval'     => ['required_if:action,save', 'integer', 'min:300', 'max:86400'],
        ]);
        $key     = $data['report'];
        $default = $this->defaultPolicies()[$key];
        $before  = $cache->registry()->get($key);

        try {
            if ($data['action'] === 'reset') {
                ReportCacheOverrides::reset($key);
                $change = 'reset to the configured defaults';
            } else {
                $wanted = [
                    'enabled' => $request->boolean('enabled'),
                    'current' => ['fresh' => (int) $data['current_fresh'], 'max_stale' => (int) $data['current_max_stale']],
                    'history' => ['fresh' => (int) $data['history_fresh'], 'max_stale' => (int) $data['history_max_stale']],
                    'warm'    => ['enabled' => $request->boolean('warm_enabled'), 'interval' => (int) $data['warm_interval']],
                ];
                ReportCacheOverrides::save($key, $this->diff($wanted, $default));
                $change = $this->describe($before, $wanted);
            }
        } catch (Throwable) {
            return $this->back('policies')->with('error', 'Could not save the policy.');
        }

        StaffAuditLog::create([
            'actor_staff_user_id' => app('currentStaffUser')->id,
            'action'              => 'report_cache.policy',
            'description'         => "Report cache policy of {$before->name}: {$change}",
        ]);

        return $this->back('policies')->with('success', "{$before->name}: policy {$change}.");
    }

    /** Safe prune (expired records, entries over the limits, old history). Audited. */
    public function prune(ReportCachePruner $pruner)
    {
        try {
            $done = $pruner->run();
        } catch (Throwable) {
            return $this->back('config')->with('error', 'Pruning failed; nothing else was changed.');
        }
        $summary = sprintf(
            '%d expired record(s), %d expired lock(s), %d entr(ies) over the limits, %d orphaned meta record(s), %d old history row(s); %d legacy entr(ies) now counted in the budget',
            $done['expired_entries'], $done['expired_locks'], $done['excess'] + $done['over_budget'], $done['orphan_meta'], $done['old_runs'], $done['untracked'],
        );

        StaffAuditLog::create([
            'actor_staff_user_id' => app('currentStaffUser')->id,
            'action'              => 'report_cache.prune',
            'description'         => "Pruned the report cache: {$summary}",
        ]);

        return $this->back('config')->with('success', "Removed {$summary}." . ($done['busy'] ? ' Limit checks were skipped because a cache write was in progress.' : ''));
    }

    /** Remove one entry (today / yesterday) or every entry of a report. Audited. */
    public function clear(Request $request, ReportCacheManager $cache)
    {
        $data = $request->validate([
            'report' => ['required', 'string', Rule::in(array_keys($cache->registry()->all()))],
            'scope'  => ['required', Rule::in(['entry', 'key', 'all'])],
            'from'   => ['required_if:scope,entry', 'nullable', 'date_format:Y-m-d'],
            'to'     => ['required_if:scope,entry', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'key'    => ['required_if:scope,key', 'nullable', 'string', 'max:200'],
            'tab'    => ['nullable', Rule::in(self::TABS)],
        ]);
        $policy = $cache->registry()->get($data['report']);

        if ($data['scope'] === 'key') {
            // One entry of the Cache Entries tab; forgetKey() only accepts a data key of this report.
            $ok      = $cache->forgetKey($policy->key, (string) $data['key']);
            $notice  = $ok ? "Removed one cached entry of {$policy->name}." : 'There was no such cached entry.';
            $summary = "{$policy->name} entry " . substr(hash('sha256', (string) $data['key']), 0, 12);
        } elseif ($data['scope'] === 'all') {
            $n       = $cache->forgetReport($policy->key);
            $notice  = $n === null ? 'The report cache is unavailable; nothing was cleared.' : "Cleared {$n} cached record(s) of {$policy->name}.";
            $summary = "all entries of {$policy->name}";
        } else {
            $ok      = $cache->forget($policy->key, ['from' => $data['from'], 'to' => $data['to']]);
            $notice  = $ok ? "Cleared the cached {$policy->name} for {$data['from']}." : 'There was no cached entry to clear.';
            $summary = "{$policy->name} ({$data['from']} to {$data['to']})";
        }

        StaffAuditLog::create([
            'actor_staff_user_id' => app('currentStaffUser')->id,
            'action'              => 'report_cache.clear',
            'description'         => "Cleared cached {$summary}: {$notice}",
        ]);

        return $this->back($data['tab'] ?? 'overview')->with('success', $notice);
    }

    /** Pause / resume scheduled warming (same flag as `reports:cache-pause`). Audited. */
    public function warming(Request $request, ReportCacheWarmer $warmer)
    {
        $pause = $request->validate(['action' => ['required', Rule::in(['pause', 'resume'])]])['action'] === 'pause';

        try {
            $warmer->setPaused($pause);
        } catch (Throwable) {
            return redirect()->route('settings.reportCache')->with('error', 'Could not change the warming setting.');
        }

        StaffAuditLog::create([
            'actor_staff_user_id' => app('currentStaffUser')->id,
            'action'              => $pause ? 'report_cache.pause' : 'report_cache.resume',
            'description'         => $pause ? 'Paused scheduled report cache warming' : 'Resumed scheduled report cache warming',
        ]);

        return redirect()->route('settings.reportCache')
            ->with('success', $pause ? 'Scheduled warming paused. Pages are still cached when visited.' : 'Scheduled warming resumed.');
    }


    public function refresh(Request $request, ReportCacheManager $cache)
    {
        $data = $request->validate([
            'report' => ['required', 'string', Rule::in(array_keys($cache->registry()->all()))],
            'from'   => ['required', 'date_format:Y-m-d'],
            'to'     => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            // Other filters of the entry (e.g. category, search, page). The report's own
            // normalize() keeps only the keys it knows, so nothing else reaches the query.
            'filters'   => ['sometimes', 'array', 'max:10'],
            'filters.*' => ['nullable', 'string', 'max:100'],
        ]);

        $staff  = app('currentStaffUser');
        $policy = $cache->registry()->get($data['report']);

        if (!$staff->hasAccess($policy->permission)
            || RestrictTodayReport::isRestricted($staff, $data['from'], $data['to'])) {
            abort(403, 'You do not have permission to refresh this report.');
        }

        $params = ['from' => $data['from'], 'to' => $data['to']] + array_map('strval', array_filter($data['filters'] ?? [], 'is_scalar'));

        // Cooldown per report + filter scope, shared by all staff.
        $cooldown = $cache->limits()['manual_cooldown'];
        $coolKey  = $cache->keys()->make($policy, $cache->registry()->source($policy->key)->normalize($params), $staff->id) . ':cooldown';
        try {
            if (!$cache->store()->add($coolKey, 1, $cooldown)) {
                return back()->with('report_cache_notice', "These figures were refreshed less than {$cooldown} seconds ago.");
            }
        } catch (Throwable) {
            return back()->with('report_cache_notice', 'The report cache is unavailable right now; figures are calculated live.');
        }

        try {
            $result = $cache->refresh($policy->key, $params, 'manual', $staff->id, wait: true);
            $notice = $result
                ? 'Figures recalculated.'
                : 'Not recalculated now: ' . $this->reasonText($cache->lastSkipReason() ?? 'these figures are already being recalculated') . '. Try again in a moment.';
        } catch (Throwable) {
            $notice = 'Refresh failed. The previously cached figures are still shown and the failure was recorded.';
        }

        StaffAuditLog::create([
            'actor_staff_user_id' => $staff->id,
            'action'              => 'report_cache.refresh',
            'description'         => "Refreshed cached {$policy->name} ({$data['from']} to {$data['to']}): {$notice}",
        ]);

        return back()->with('report_cache_notice', $notice);
    }

    /* ───────────────────────────── helpers ───────────────────────────── */

    private function back(string $tab)
    {
        return redirect()->route('settings.reportCache', ['tab' => $tab]);
    }

    /** @return array{0: ?\Illuminate\Contracts\Pagination\LengthAwarePaginator, 1: \Illuminate\Support\Collection} */
    private function runs(array $filters): array
    {
        try {
            $runs = ReportCacheRun::query()
                ->when($filters['report'] ?? null, fn ($q, $v) => $q->where('report_key', $v))
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when($filters['trigger'] ?? null, fn ($q, $v) => $q->where('trigger', $v))
                ->latest('id')
                ->paginate(25)
                ->withQueryString();

            return [$runs, StaffUser::whereIn('id', $runs->pluck('staff_user_id')->filter()->unique())->pluck('name', 'id')];
        } catch (Throwable) {
            return [null, collect()]; // tables not migrated yet: the page explains it
        }
    }

    /** Policies exactly as config/report_cache.php defines them, before any override. */
    private function defaultPolicies(): array
    {
        $out = [];
        foreach ((array) config('report_cache.reports', []) as $key => $c) {
            try {
                $out[$key] = ReportCachePolicy::fromConfig((string) $key, (array) $c);
            } catch (Throwable) {
            }
        }

        return $out;
    }

    /** Only the values that differ from the configured default. */
    private function diff(array $wanted, ReportCachePolicy $d): array
    {
        $out = [];
        if ($wanted['enabled'] !== $d->enabled) {
            $out['enabled'] = $wanted['enabled'];
        }
        foreach (['current', 'history'] as $w) {
            foreach (['fresh', 'max_stale'] as $f) {
                if ($wanted[$w][$f] !== $d->{$w}[$f]) {
                    $out[$w][$f] = $wanted[$w][$f];
                }
            }
        }
        foreach (['enabled', 'interval'] as $f) {
            if ($wanted['warm'][$f] !== $d->warm[$f]) {
                $out['warm'][$f] = $wanted['warm'][$f];
            }
        }

        return $out;
    }

    private function describe(ReportCachePolicy $p, array $w): string
    {
        $changes = [];
        $fmt     = fn ($v) => is_bool($v) ? ($v ? 'on' : 'off') : $v . ' s';
        $pairs   = [
            'caching'           => [$p->enabled, $w['enabled']],
            'current fresh'     => [$p->current['fresh'], $w['current']['fresh']],
            'current max stale' => [$p->current['max_stale'], $w['current']['max_stale']],
            'history fresh'     => [$p->history['fresh'], $w['history']['fresh']],
            'history max stale' => [$p->history['max_stale'], $w['history']['max_stale']],
            'warming'           => [$p->warm['enabled'], $w['warm']['enabled']],
            'warming interval'  => [$p->warm['interval'], $w['warm']['interval']],
        ];
        foreach ($pairs as $label => [$old, $new]) {
            if ($old !== $new) {
                $changes[] = "{$label} {$fmt($old)} → {$fmt($new)}";
            }
        }

        return $changes ? 'changed ' . implode(', ', $changes) : 'saved without changes';
    }

    private function safe(callable $fn, mixed $fallback = null): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return $fallback;
        }
    }

    /** A skip reason as part of a sentence ("Quinos …" keeps its capital). */
    private function reasonText(string $reason): string
    {
        $reason = rtrim($reason, '.');

        return str_starts_with($reason, 'Quinos') ? $reason : lcfirst($reason);
    }
}
