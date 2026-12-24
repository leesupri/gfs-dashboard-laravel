<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsAccess;
use App\Services\Kitchen\Exports\InvestigationWorkbook;
use App\Services\Kitchen\Exports\KitchenWorkbook;
use App\Services\Kitchen\Exports\ReportWorkbook;
use App\Services\Kitchen\Exports\WorkbookTooLarge;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Reports\KitchenReports;
use App\Services\Kitchen\Reports\OrderJourney;
use App\Services\Kitchen\Reports\ReportRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Kitchen Reports Excel exports (Phase 6C.4, docs/kitchen-operations/phase6c4-implementation.md, Parts C-F). XLSX only,
 * application database only (no Quinos connection), the same services and figures as the pages.
 *
 * Every request is authorised again here, from the session's staff member, never from the link: Kitchen Analytics
 * (kitchen.analytics.view), the export permission (kitchen.analytics.export, which grants nothing on its own), the
 * report's own permissions, the station scope (a station outside it, typed into the URL, is refused) and, for the
 * per-bill workbook, the restricted details (kitchen.analytics.details). The checks run in the controller, not in the
 * route middleware, so that refused requests are audited too (staff_audit_logs: kitchen_reports.export and
 * kitchen_reports.export_refused).
 */
class ReportExportController extends KitchenController
{
    public const AUDIT_DONE = 'kitchen_reports.export';
    public const AUDIT_REFUSED = 'kitchen_reports.export_refused';

    private const SESSION_KEY = 'kitchen.analytics.query';

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function report(Request $request, string $report, ReportWorkbook $workbook)
    {
        $staff = $this->staff();
        $what = 'report ' . $report;
        if (! isset(KitchenReports::REPORTS[$report])) {
            $this->refuse($staff, $what, 'unknown report', 404);
        }
        $this->authorise($staff, $what, [AnalyticsAccess::PERM_VIEW, KitchenReports::PERM_EXPORT]);
        if ($view = $this->notReady(KitchenReports::REPORTS[$report][0])) {
            return $view;
        }
        $access = new AnalyticsAccess($staff);
        if (($why = KitchenReports::blocked($report, $access, $staff)) !== null) {
            $this->refuse($staff, $what, $why);
        }
        $input = $request->query();
        if ($input === [] && is_array($kept = $request->session()->get(self::SESSION_KEY))) {
            $input = $kept;
        }
        $details = $staff->hasAccess(KitchenReports::PERM_DETAILS);
        $req = ReportRequest::fromInput($input, $details, $staff->hasAccess(self::PERM_VIEW));
        $scope = $this->scope($access, $staff, $what, $req->query->stations);
        if (! $req->valid()) {
            $this->audit($staff, self::AUDIT_REFUSED, "Refused Excel export of {$what}: invalid selection (" . implode(' ', $req->errors) . ')');

            return redirect()->route('kitchen.reports.show', ['report' => $report] + $req->toQuery());
        }

        $started = hrtime(true);
        try {
            $out = $workbook->build($report, $req, $access, $staff, $scope, $access->stationOptions());

            return $this->download($staff, $out['book'], $out['filename'], $started,
                sprintf('Excel export of %s: %s to %s, %s basis, stations %s, filters %s, %d detail row(s)', $what, $req->query->from, $req->query->to,
                    $req->query->basis, $req->query->stations === [] ? ($scope === null ? 'all' : 'own') : implode(',', $req->query->stations),
                    json_encode($req->filters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $out['rows']));
        } catch (WorkbookTooLarge $e) {
            $this->audit($staff, self::AUDIT_REFUSED, "Refused Excel export of {$what}: too large for one request ({$e->describe()})");

            return redirect()->route('kitchen.reports.show', ['report' => $report] + $req->toQuery())
                ->with('error', 'This selection is too large to export in one file. Choose fewer days or stations, or add a filter. Nothing was exported.');
        }
    }

    public function bill(Request $request, int $bill, OrderJourney $journey, InvestigationWorkbook $workbook)
    {
        $staff = $this->staff();
        $what = 'bill ' . $bill . ' investigation';
        $this->authorise($staff, $what, [AnalyticsAccess::PERM_VIEW, KitchenReports::PERM_EXPORT, KitchenReports::PERM_DETAILS]);
        if ($view = $this->notReady('Order Journey')) {
            return $view;
        }
        $access = new AnalyticsAccess($staff);
        $requested = array_values(array_filter(array_map('intval', (array) $request->query('stations', [])), static fn ($id) => $id >= 0));
        $scope = $this->scope($access, $staff, $what, $requested);
        $can = ['performance' => $access->performance(), 'details' => true, 'exceptions' => $access->exceptions($scope), 'recovery' => $access->recovery(),
            'links' => false, 'whole' => $scope === null];
        $started = hrtime(true);
        $j = $journey->build($bill, $scope, $can);
        if ($j === null) {
            $this->refuse($staff, $what, 'no record of the bill visible to the viewer', 404);
        }
        $can['investigation'] = $scope === null && $staff->hasAccess(self::PERM_INVESTIGATE);
        $inv = $can['investigation'] ? app(OrderInvestigation::class)->build($bill, 1, true) : null;
        try {
            $out = $workbook->build($j, $inv, $can, $staff, $scope, $access->stationOptions());

            return $this->download($staff, $out['book'], $out['filename'], $started,
                sprintf('Excel export of %s: stations %s, sheets %s', $what, $scope === null ? 'all' : ($requested === [] ? 'own' : implode(',', $requested)), implode(', ', $out['sheets'])));
        } catch (WorkbookTooLarge $e) {
            $this->audit($staff, self::AUDIT_REFUSED, "Refused Excel export of {$what}: too large for one request ({$e->describe()})");

            return redirect()->route('kitchen.reports.journey', ['bill' => $bill] + ($requested === [] ? [] : ['stations' => $requested]))
                ->with('error', 'This bill is too large to export in one file. Nothing was exported.');
        }
    }

    // ── Authorisation and audit ─────────────────────────────────────────────────────────────

    /** Every listed permission (not any one of them), audited when one is missing. */
    private function authorise(StaffUser $staff, string $what, array $permissions): void
    {
        foreach ($permissions as $p) {
            if (! $staff->hasAccess($p)) {
                $this->refuse($staff, $what, 'missing permission ' . $p);
            }
        }
    }

    /** The viewer's station scope for the requested stations; a station outside it is refused and audited. */
    private function scope(AnalyticsAccess $access, StaffUser $staff, string $what, array $stations): ?array
    {
        try {
            return $access->scope($stations);
        } catch (HttpException $e) {
            $this->refuse($staff, $what, 'station outside the viewer\'s scope (' . implode(',', array_map('intval', $stations)) . ')', $e->getStatusCode());
        }
    }

    private function refuse(StaffUser $staff, string $what, string $why, int $status = 403): never
    {
        $this->audit($staff, self::AUDIT_REFUSED, "Refused Excel export of {$what}: {$why}");
        abort($status);
    }

    private function audit(StaffUser $staff, string $action, string $description): void
    {
        StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => $action, 'description' => mb_strimwidth($description, 0, 2000, '…')]);
    }

    /** Write the workbook to a private temporary file, audit the export, and send it (the file is deleted after sending). */
    private function download(StaffUser $staff, KitchenWorkbook $book, string $filename, int $started, string $description)
    {
        $path = tempnam(sys_get_temp_dir(), 'gfs-kx-');
        if ($path === false) {
            abort(500);
        }
        try {
            $book->save($path);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        clearstatcache(true, $path);
        $this->audit($staff, self::AUDIT_DONE, sprintf('%s; %s, %d bytes, %d ms', $description, $filename, (int) filesize($path), (int) round((hrtime(true) - $started) / 1e6)));

        return response()->download($path, $filename, ['Content-Type' => self::XLSX, 'Cache-Control' => 'no-store, private'])->deleteFileAfterSend(true);
    }
}
