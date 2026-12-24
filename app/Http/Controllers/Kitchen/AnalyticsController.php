<?php

namespace App\Http\Controllers\Kitchen;

use App\Services\Kitchen\Analytics\AckThresholds;
use App\Services\Kitchen\Analytics\AnalyticsAccess;
use App\Services\Kitchen\Analytics\AnalyticsDashboard;
use App\Services\Kitchen\Analytics\AnalyticsQuery;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Support\KitchenSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Kitchen Analytics dashboard (Phase 6C.2, phase6c2-implementation.md). Read-only, application database only: no
 * Quinos connection, no write, no cache. Calculated once per request by KitchenMetrics through AnalyticsDashboard;
 * refreshed only when the viewer asks (no polling). The route requires kitchen.analytics.view; the station scope and
 * every section permission are enforced here (AnalyticsAccess), so nothing outside them reaches the page.
 */
class AnalyticsController extends KitchenController
{
    private const SESSION_KEY = 'kitchen.analytics.query';

    /** The earlier-work view checks the sends of this many days before the live horizon (yesterday and today). */
    public const EARLIER_DAYS = 30;

    public function index(Request $request, AnalyticsDashboard $dashboard)
    {
        $staff = $this->need(AnalyticsAccess::PERM_VIEW);
        if ($view = $this->notReady('Kitchen Analytics')) {
            return $view;
        }
        $access = new AnalyticsAccess($staff);

        // The selection: the query string, or the one remembered from this session; Reset forgets it.
        $input = $request->query();
        $remembered = false;
        if ($request->boolean('reset')) {
            $request->session()->forget(self::SESSION_KEY);
            $input = [];
        } elseif ($input === [] && is_array($kept = $request->session()->get(self::SESSION_KEY))) {
            $input = $kept;
            $remembered = true;
        }
        $query = AnalyticsQuery::fromInput($input);
        if ($remembered && array_diff($query->stations, array_keys($access->stationOptions())) !== []) {
            // A remembered station no longer in scope (assignments changed): start again rather than refuse.
            $request->session()->forget(self::SESSION_KEY);
            $query = AnalyticsQuery::fromInput([]);
        }
        $scope = $access->scope($query->stations);   // 403 for a requested station outside the viewer's scope

        $vm = null;
        $metrics = null;
        if ($query->valid()) {
            $request->session()->put(self::SESSION_KEY, $query->toQuery());
            $connection = DB::connection((string) config('kitchen.app_connection'));
            $queries = 0;
            $connection->listen(function () use (&$queries) {
                $queries++;
            });
            $started = hrtime(true);
            $vm = $dashboard->build($query, $access, $scope);
            $metrics = ['calculation_ms' => (int) round((hrtime(true) - $started) / 1e6), 'queries' => $queries, 'calculated_at' => now()->format('Y-m-d H:i:s')];
        }

        return view('kitchen.analytics.index', [
            'title' => 'Kitchen Analytics',
            'query' => $query,
            'vm' => $vm,
            'calc' => $metrics,
            'options' => $query->valid() ? $dashboard->options($query, $scope) : ['order_types' => [], 'departments' => [], 'categories' => []],
            'stationOptions' => $access->stationOptions(),
            'wholeKitchen' => $access->wholeKitchen(),
            'access' => ['performance' => $access->performance(), 'diagnostics' => $access->diagnostics(), 'exceptions' => $access->exceptions($scope),
                'recovery' => $access->recovery(), 'coverage' => $access->coverage(), 'links' => $access->links()],
            'businessAvailable' => KitchenSchema::hasBusinessDate(),
        ]);
    }

    /**
     * Earlier unresolved work (acceptance refinement 4): the live horizon is yesterday and today, but work sent before it
     * is never cleared by that boundary. This view applies the SAME rules as the live position (outstandingWork(): L4-L7,
     * current thresholds) to the sends of the EARLIER_DAYS before the horizon, as of now, in the viewer's scope; and
     * counts the never-acknowledged station work of any age (L8). Calculated on request only.
     */
    public function earlier(Request $request, KitchenMetrics $metrics)
    {
        $staff = $this->need(AnalyticsAccess::PERM_VIEW);
        if ($view = $this->notReady('Earlier unresolved work')) {
            return $view;
        }
        $access = new AnalyticsAccess($staff);
        $requested = array_values(array_filter(array_map('intval', (array) $request->query('stations', [])), static fn ($id) => $id >= 0));
        $scope = $access->scope($requested);   // 403 outside the viewer's scope

        $now = Carbon::now(AnalyticsWindow::TIMEZONE);
        $horizon = $now->copy()->startOfDay()->subDay();
        $w = AnalyticsWindow::days($horizon->copy()->subDays(self::EARLIER_DAYS)->format('Y-m-d'), $horizon->copy()->subDay()->format('Y-m-d'),
            AnalyticsWindow::COHORT, $now->toIso8601String());
        $thresholds = new AckThresholds();
        $started = hrtime(true);
        $work = $scope === [] ? null : $metrics->outstandingWork($w, $scope, 50, $thresholds);
        $earlier = $metrics->earlierUnacknowledged($w->toString(), $scope);

        return view('kitchen.analytics.earlier', [
            'title' => 'Earlier unresolved work',
            'window' => $w,
            'work' => $work,
            'earlier' => $earlier,
            'scope' => $scope,
            'stationOptions' => $access->stationOptions(),
            'wholeKitchen' => $access->wholeKitchen(),
            'links' => $access->links(),
            'calculationMs' => (int) round((hrtime(true) - $started) / 1e6),
        ]);
    }
}
