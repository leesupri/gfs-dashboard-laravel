<?php

namespace App\Http\Controllers;

use App\Models\StaffUser;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffChangeRefused;
use Illuminate\Http\Request;

class SecuritySettingController extends Controller
{
    private array $availableRoutes = [
        'welcome' => 'Welcome Page',
        'dashboard' => 'Dashboard',
        'sales.index' => 'Sales',
        'sales.receipt' => 'Sales receipt',
        'itemSales.index' => 'Item Sales',
        'noSales.index' => 'No Sales',
        'summarySales.index' => 'Summary Sales',
        'reports.void' => 'Void Item Report',
        'reports.voidCheck' => 'Void Check Report',
        'reports.voidCheckDetail' => 'Void Check Detail Report',
        'reports.voidPayment' => 'Void Payment Report',
        'reports.preOrderVoid' => 'Pre Order Void Report',
        'reports.consumptionDetailInvoice' => 'Consumption DI',
        'reports.consumptionWarehouse' => 'Consumption WH',
        'reports.recipe' => 'Recipes Report',
        'reports.recipe-board' => 'Recipes Board',
        'reports.itemEngineering' => 'Item Engineering (cost, margin, menu engineering, purchasing)',
        'reports.menuCostAlerts'        => 'Menu Cost Alerts — view alert history',
        'reports.menuCostAlerts.create' => 'Menu Cost Alerts — create alerts (preview, save drafts)',
        'reports.menuCostAlerts.send'   => 'Menu Cost Alerts — send, retry and resend',
        'reports.menuCostAlerts.manage' => 'Menu Cost Alerts — acknowledge, review, resolve, dismiss, assign',
        'reports.orderBoard' => 'Order Board',
        'reports.activityLog' => 'Activity Logs',
        'reports.marketList' => 'Market List',
        'reports.productionSummary' => 'Production Summary',
        'reports.productionCard.index' => 'Production Card',
        'reports.productionCard.show' => 'Production Card Show',
        'reports.productionDetail' => 'Production Detail and production costs (lines, recorded unit costs, values and reconciliation on Summary, Card and their Excel files)',
        'reports.purchaseSummary' => 'Purchase Summary',
        'reports.purchaseDetail' => 'Purchase Detail',
        'reports.purchaseDetailPartner' => 'Purchase Detail by Partner',
        'reports.physicalStockCountSummary' => 'Physical Stock Count Summary',
        'reports.transferDetail' => 'Transfer Detail',
        'reports.wasteSummary' => 'Waste Summary Report',
        'reports.salesForecast' => 'Sales Forecast',
        'reports.cashierShift'  => 'Cashier Shift Report',
        'reports.openingDay'          => 'Opening Day Report',
        'reports.noSalesReceiptDetail'=> 'No Sales Receipt Detail',
        'reports.dailyCategory'       => 'Daily Category Sales',
        'reports.dailyHour'           => 'Daily Hour Sales',
        'reports.dailyItemCount'      => 'Daily Item Count',
        'reports.email'               => 'Email Reports (send Excel by email)',
        'stock.counts.index' => 'Stock Counts',
        'stock.approve'      => 'Stock Counts — Approve / Reject',
        'settings.staff'    => 'Staff Settings',
        'settings.security' => 'Security Settings',
        'settings.pageLog'  => 'Page Activity Log',
        'settings.printer'  => 'Printer Settings',
        'settings.costAlert'=> 'Cost Alert Settings',
        'settings.reportSchedule' => 'Scheduled Report Emails',
        'settings.reportCache' => 'Report Cache Management (monitor, refresh and clear cached reports)',
        'settings.menuCostAlert' => 'Menu Cost Alert Settings (thresholds, automatic alerts)',
        'settings.menuCostAlert.recipients' => 'Menu Cost Alert Recipients (recipient groups and addresses)',
        'log-viewer.index'  => 'Log Viewer',
        'support.tickets.index' => 'Support Tickets',
        // Kitchen Operations (Phase 1A). Local snapshots only; nothing here reaches Quinos or a printer.
        'kitchen.exceptions.view'   => 'Kitchen — Operations Overview and Exception Centre (view)',
        'kitchen.exceptions.work'   => 'Kitchen — assign, take and investigate exceptions and incidents, add notes',
        'kitchen.exceptions.decide' => 'Kitchen — supervisor decisions (confirm, reject, resolve, reopen, kitchen matches)',
        'kitchen.exceptions.rules'  => 'Kitchen — manage exception rules (no-preparation items)',
        'kitchen.investigation.view' => 'Kitchen — Order Investigation',
        'kitchen.investigation.raw'  => 'Kitchen — raw snapshot evidence',
        'kitchen.incidents.create'  => 'Kitchen — report incidents',
        'kitchen.health.view'       => 'Kitchen — collector System Health',
        // Kitchen Operations (Phase 2). Portal configuration only: it never changes Quinos or a printer.
        'kitchen.stations.view'     => 'Kitchen — Stations, Printer inventory and Routing diagnostics (view)',
        'kitchen.stations.manage'   => 'Kitchen — manage stations and draft/apply printer assignments (portal only, never Quinos)',
        'kitchen.monitor.station'   => 'Kitchen — Live Kitchen Monitor: view the stations assigned to this user (station view)',
        'kitchen.monitor.all'       => 'Kitchen — Live Kitchen Monitor: view all stations (supervisor view, unassigned queue)',
        'kitchen.monitor.acknowledge' => 'Kitchen — acknowledge orders at viewable stations (portal record only, never Quinos)',
        'kitchen.monitor.prepare' => 'Kitchen — start preparation at viewable stations (portal record only, never Quinos)',
        'kitchen.monitor.complete' => 'Kitchen — mark portions or items ready at viewable stations (portal record only, never Quinos)',
        'kitchen.monitor.cancel_ack' => 'Kitchen — confirm cancellation notices at viewable stations',
        'kitchen.monitor.correct' => 'Kitchen — supervisor: reopen or correct preparation progress, resolve source reviews (reason required)',
        'kitchen.monitor.configure' => 'Kitchen — monitoring configuration (thresholds, refresh, station staff)',
        'kitchen.expo.view'          => 'Kitchen — Expo Display: order coordination for the stations in this user\'s scope (assigned stations; all with kitchen.monitor.all)',
        'kitchen.expo.supervise'     => 'Kitchen — Expo supervisor coordination: every station, station breakdown, delayed and unresolved work',
        'kitchen.service.view'       => 'Kitchen — collection and runner: view eligible collection work at the stations in scope (display only on its own)',
        'kitchen.service.collect'    => 'Kitchen — collect ready food from the pass (portal record only, never Quinos)',
        'kitchen.service.serve'      => 'Kitchen — confirm food served (and direct service where the item\'s workflow is direct)',
        'kitchen.service.handover'   => 'Kitchen — confirm a takeaway handover',
        'kitchen.service.return'     => 'Kitchen — return food to the pass; report a delivery problem, an incorrect delivery or a guest complaint',
        'kitchen.service.history'    => 'Kitchen — service history of the stations in scope (everyone\'s collection and service actions)',
        'kitchen.service.view_all'   => 'Kitchen — see and act on food collected by other people',
        'kitchen.service.correct'    => 'Kitchen — supervisor: correct service records, decide on returns, resolve service reviews, record on behalf of staff (reason required)',
        'kitchen.service.shared_screen' => 'Kitchen — this sign-in is a shared pass screen: every action must name the staff member handling the food, chosen from staff assigned to the station (recorded as selected, not verified)',
        'kitchen.service.direct_override' => 'Kitchen — supervisor override: direct service of a full-service or takeaway item (off unless enabled in configuration; reason required, audited)',
        'kitchen.recovery.view'      => 'Kitchen — Recovery Centre: view recovery cases, attempts and documents',
        'kitchen.recovery.request'   => 'Kitchen — request a recovery (Quinos reprint record or portal recovery ticket) at stations in scope',
        'kitchen.recovery.review'    => 'Kitchen — supervisor: review recovery requests (partial preparation, repeats), reject and close',
        'kitchen.recovery.authorise' => 'Kitchen — supervisor: authorise recovery requests (never one you requested yourself)',
        'kitchen.recovery.handoff'   => 'Kitchen — generate recovery documents and hand them off (simulated while physical printing is disabled)',
        'kitchen.recovery.confirm'   => 'Kitchen — report recovery outcomes (physical receipt statement or outcome unknown)',
        'kitchen.recovery.override'  => 'Kitchen — supervisor: request a recovery copy inside the two-minute cooldown (reason required, audited; still needs authorisation by someone else)',
        'kitchen.analytics.view'        => 'Kitchen — Analytics dashboard: volumes, completion and cancellations at the stations in scope (all stations with kitchen.analytics.allStations, otherwise the stations the user is assigned to)',
        'kitchen.analytics.performance' => 'Kitchen — Analytics: preparation and service timings (average, median, P90, P95) by station and journey stage',
        'kitchen.analytics.diagnostics' => 'Kitchen — Analytics: data quality detail (exclusions by reason, reconciliation checks, timing evidence)',
        'kitchen.analytics.allStations' => 'Kitchen — Analytics: every station in analytics (whole-kitchen figures). Analytics only: no station action, monitor, investigation, recovery or export access',
        'kitchen.analytics.details'     => 'Kitchen — Reports: restricted row-level details (bill, invoice, order number and table rows, the Order Journey of a bill) at the stations in scope. Never granted by default',
        'kitchen.analytics.export'      => 'Kitchen — Reports: download Kitchen Reports and the per-bill investigation workbook as Excel files. Grants no report, station or detail by itself: each export also needs Analytics view and the report\'s own permissions. Never granted by default',
        'print.receipt'      => 'Print — Receipt',
        'print.itemSales'    => 'Print — Item Sales',
        'print.summarySales' => 'Print — Summary Sales',
        'print.test'         => 'Print — Test Printer',
    ];

    public function index(Request $request)
{
    $search = trim((string) $request->get('search', ''));
    $status = trim((string) $request->get('status', 'all'));

    $staffUsers = \App\Models\StaffUser::with('permissions')
        ->when($search !== '', function ($query) use ($search) {
            $query->where(function ($sub) use ($search) {
                $sub->where('name', 'like', '%' . $search . '%')
                    ->orWhere('username', 'like', '%' . $search . '%')
                    ->orWhere('title', 'like', '%' . $search . '%');
            });
        })
        ->when($status === 'active', function ($query) {
            $query->where('is_active', true);
        })
        ->when($status === 'inactive', function ($query) {
            $query->where('is_active', false);
        })
        ->orderBy('name')
        ->get();

    $selectedStaff = null;

    if ($request->filled('staff')) {
        $selectedStaff = $staffUsers->firstWhere('id', (int) $request->get('staff'));

        if (!$selectedStaff) {
            $selectedStaff = \App\Models\StaffUser::with('permissions')->find((int) $request->get('staff'));
        }
    }

    return view('settings.security', [
        'title' => 'Security Settings',
        'staffUsers' => $staffUsers,
        'selectedStaff' => $selectedStaff,
        'availableRoutes' => $this->availableRoutes,
        'search' => $search,
        'status' => $status,
    ]);
}

    public function update(Request $request, StaffUser $staffUser)
    {
        $selectedRoutes = $request->input('routes', []);
        $selectedRoutes = is_array($selectedRoutes) ? $selectedRoutes : [];

        $validRoutes = array_keys($this->availableRoutes);

        $selectedRoutes = array_values(array_intersect($selectedRoutes, $validRoutes));

        // Phase 6E.3 RM-05: replaced in one transaction with its audit record (added and removed permissions);
        // refused when it would remove the actor's own Security Settings access or the last active one.
        try {
            $result = app(StaffAdministration::class)->replacePermissions(app('currentStaffUser'), $staffUser, $selectedRoutes);
        } catch (StaffChangeRefused $e) {
            return redirect()
                ->route('settings.security', ['staff' => $staffUser->id])
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('settings.security')
            ->with('success', $result['added'] === [] && $result['removed'] === []
                ? 'No permission changes to save.'
                : 'Security permissions updated successfully.');
    }
}
