<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RestrictTodayReport;
use App\Models\ReportCacheRun;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheMonitor;
use App\Services\Reports\ReportCacheWarmer;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Report Cache Management (permission: settings.reportCache, see CheckRoutePermission):
 * the monitoring page, clearing entries, pausing scheduled warming, and the manual
 * "Refresh" used on cached report pages (which also needs the report's own permission).
 */
class ReportCacheController extends Controller
{
    private const RUN_STATUSES = ['success', 'failed', 'skipped', 'too-large'];
    private const RUN_TRIGGERS = ['request', 'stale-refresh', 'manual', 'schedule', 'console'];

    /** Settings → Report Cache Management (monitoring page). Read-only. */
    public function index(Request $request, ReportCacheMonitor $monitor)
    {
        $filters = $request->validate([
            'report'  => ['nullable', 'string', 'max:60'],
            'status'  => ['nullable', Rule::in(self::RUN_STATUSES)],
            'trigger' => ['nullable', Rule::in(self::RUN_TRIGGERS)],
        ]);

        $runs = null;
        try {
            $runs = ReportCacheRun::query()
                ->when($filters['report'] ?? null, fn ($q, $v) => $q->where('report_key', $v))
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when($filters['trigger'] ?? null, fn ($q, $v) => $q->where('trigger', $v))
                ->latest('id')
                ->paginate(25)
                ->withQueryString();
            $staffNames = StaffUser::whereIn('id', $runs->pluck('staff_user_id')->filter()->unique())->pluck('name', 'id');
        } catch (Throwable) {
            $staffNames = collect(); // tables not migrated yet: the page explains it
        }

        return view('settings.report-cache.index', [
            'overview'   => $monitor->overview(),
            'reports'    => $monitor->reports(7),
            'runs'       => $runs,
            'staffNames' => $staffNames,
            'filters'    => $filters,
            'statuses'   => self::RUN_STATUSES,
            'triggers'   => self::RUN_TRIGGERS,
        ]);
    }

    /** Remove one entry (today / yesterday) or every entry of a report. Audited. */
    public function clear(Request $request, ReportCacheManager $cache)
    {
        $data = $request->validate([
            'report' => ['required', 'string', Rule::in(array_keys($cache->registry()->all()))],
            'scope'  => ['required', Rule::in(['entry', 'all'])],
            'from'   => ['required_if:scope,entry', 'nullable', 'date_format:Y-m-d'],
            'to'     => ['required_if:scope,entry', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $policy = $cache->registry()->get($data['report']);

        if ($data['scope'] === 'all') {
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

        return redirect()->route('settings.reportCache')->with('success', $notice);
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
        $cooldown = (int) config('report_cache.limits.manual_cooldown', 60);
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
            $notice = $result ? 'Figures recalculated.' : 'These figures are already being recalculated — reload in a moment.';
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
}
