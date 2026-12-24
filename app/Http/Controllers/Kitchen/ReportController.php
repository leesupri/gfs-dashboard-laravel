<?php

namespace App\Http\Controllers\Kitchen;

use App\Services\Kitchen\Analytics\AnalyticsAccess;
use App\Services\Kitchen\Reports\KitchenReports;
use App\Services\Kitchen\Reports\OrderJourney;
use App\Services\Kitchen\Reports\ReportRequest;
use App\Services\Kitchen\Support\KitchenSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Kitchen Reports (Phase 6C.3, phase6c3-implementation.md): one hub, twelve reports and the Order Journey of a bill.
 * Read-only, application database only (no Quinos connection, no write, no cache), calculated on request by
 * KitchenMetrics through KitchenReports. The routes require kitchen.analytics.view; each report's own permission, the
 * station scope (AnalyticsAccess, 403 outside it) and the restricted details (kitchen.analytics.details) are enforced
 * here on every request, so nothing outside them reaches the page.
 */
class ReportController extends KitchenController
{
    /** The Kitchen Analytics selection is shared: a report opens on the period last chosen on the dashboard. */
    private const SESSION_KEY = 'kitchen.analytics.query';

    public function index(Request $request)
    {
        $staff = $this->need(AnalyticsAccess::PERM_VIEW);
        if ($view = $this->notReady('Kitchen Reports')) {
            return $view;
        }
        $access = new AnalyticsAccess($staff);
        $reports = [];
        foreach (KitchenReports::REPORTS as $key => [$title, $summary]) {
            $reports[$key] = ['title' => $title, 'summary' => $summary, 'blocked' => KitchenReports::blocked($key, $access, $staff),
                'priority' => in_array($key, KitchenReports::PRIORITY, true)];
        }
        $kept = $request->session()->get(self::SESSION_KEY);

        return view('kitchen.reports.index', [
            'title' => 'Kitchen Reports',
            'reports' => $reports,
            'selection' => is_array($kept) ? $kept : [],
            'details' => $staff->hasAccess(KitchenReports::PERM_DETAILS),
            'wholeKitchen' => $access->wholeKitchen(),
        ]);
    }

    public function show(Request $request, string $report, KitchenReports $reports)
    {
        $staff = $this->need(AnalyticsAccess::PERM_VIEW);
        if (! isset(KitchenReports::REPORTS[$report])) {
            abort(404);
        }
        if ($view = $this->notReady(KitchenReports::REPORTS[$report][0])) {
            return $view;
        }
        $access = new AnalyticsAccess($staff);
        if (KitchenReports::blocked($report, $access, $staff) !== null) {
            abort(403);
        }
        $input = $request->query();
        if ($input === [] && is_array($kept = $request->session()->get(self::SESSION_KEY))) {
            $input = $kept;
        }
        $details = $staff->hasAccess(KitchenReports::PERM_DETAILS);
        $req = ReportRequest::fromInput($input, $details, $staff->hasAccess('kitchen.exceptions.view'));
        $stationOptions = $access->stationOptions();
        if ($input === ($kept ?? null) && array_diff($req->query->stations, array_keys($stationOptions)) !== []) {
            $req = ReportRequest::fromInput([], $details, $staff->hasAccess('kitchen.exceptions.view'));
        }
        $scope = $access->scope($req->query->stations);   // 403 for a requested station outside the viewer's scope

        $vm = null;
        $calc = null;
        if ($req->valid()) {
            $request->session()->put(self::SESSION_KEY, $req->query->toQuery());
            [$vm, $calc] = $this->measured(fn () => $reports->build($report, $req, $access, $staff, $scope));
        }

        return view('kitchen.reports.show', [
            'title' => KitchenReports::REPORTS[$report][0],
            'report' => $report,
            'summary' => KitchenReports::REPORTS[$report][1],
            'req' => $req,
            'vm' => $vm,
            'calc' => $calc,
            'stationOptions' => $stationOptions,
            'wholeKitchen' => $access->wholeKitchen(),
            'details' => $details,
            'canExport' => $staff->hasAccess(KitchenReports::PERM_EXPORT),
            'exceptionsFilter' => $staff->hasAccess('kitchen.exceptions.view') && $scope === null,
            'printers' => $this->printers(),
            'businessAvailable' => KitchenSchema::hasBusinessDate(),
        ]);
    }

    public function journey(Request $request, int $bill, OrderJourney $journey)
    {
        $staff = $this->need(KitchenReports::PERM_DETAILS);
        $this->need(AnalyticsAccess::PERM_VIEW);
        if ($view = $this->notReady('Order Journey')) {
            return $view;
        }
        $access = new AnalyticsAccess($staff);
        $requested = array_values(array_filter(array_map('intval', (array) $request->query('stations', [])), static fn ($id) => $id >= 0));
        $scope = $access->scope($requested);   // 403 outside the viewer's scope
        $can = ['performance' => $access->performance(), 'details' => true, 'exceptions' => $access->exceptions($scope), 'recovery' => $access->recovery(),
            'links' => $access->links(), 'whole' => $scope === null];
        [$vm, $calc] = $this->measured(fn () => $journey->build($bill, $scope, $can));
        if ($vm === null) {
            abort(404);
        }

        return view('kitchen.reports.journey', [
            'title' => 'Order Journey · Bill ' . $bill,
            'j' => $vm,
            'can' => $can,
            'calc' => $calc,
            'scope' => $scope,
            'canExport' => $staff->hasAccess(KitchenReports::PERM_EXPORT),
            'stationOptions' => $access->stationOptions(),
            'wholeKitchen' => $access->wholeKitchen(),
            'back' => url()->previous() !== url()->current() && str_contains(url()->previous(), '/kitchen/reports') ? url()->previous() : route('kitchen.reports.show', 'order-journey'),
        ]);
    }

    /** Run a calculation counting its application-database queries and time (shown on the page, as on the dashboard). */
    private function measured(callable $fn): array
    {
        $connection = DB::connection((string) config('kitchen.app_connection'));
        $queries = 0;
        $connection->listen(function () use (&$queries) {
            $queries++;
        });
        $started = hrtime(true);
        $out = $fn();

        return [$out, ['calculation_ms' => (int) round((hrtime(true) - $started) / 1e6), 'queries' => $queries, 'calculated_at' => now()->format('Y-m-d H:i:s')]];
    }

    /** @return array<int, string> printer id => name (the investigation filter's choices) */
    private function printers(): array
    {
        $out = [];
        foreach ((new \App\Services\Kitchen\Routing\ConfigTimeline())->currentPrinters() as $id => $p) {
            $out[(int) $id] = trim((string) ($p->name ?? '')) . ' #' . (int) $id;
        }
        ksort($out);

        return $out;
    }
}
