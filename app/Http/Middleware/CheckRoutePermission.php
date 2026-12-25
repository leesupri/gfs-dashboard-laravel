<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRoutePermission
{
    /** Route name => the permission that opens it. A route not listed needs the permission of its own name. */
    public const MAP = [
        // SALES
    'sales.receipt' => 'sales.index',
    'sales.show' => 'sales.index',
    'sales.export' => 'sales.index',

    // STAFF SETTINGS
    'settings.staff.store' => 'settings.staff',
    'settings.staff.update' => 'settings.staff',
    'settings.staff.destroy' => 'settings.staff',

    // SECURITY SETTINGS
    'settings.security.update' => 'settings.security',
    // Phase 6E.3A: staff audit history (staff, permission and module changes) is read by Security Settings holders
    'settings.auditHistory' => 'settings.security',

    // REPORTS — exports inherit the report's view permission
    'summarySales.export'                     => 'summarySales.index',
    'itemSales.export'                        => 'itemSales.index',
    'noSales.export'                          => 'noSales.index',
    'reports.consumptionDetailInvoice.export' => 'reports.consumptionDetailInvoice',
    'reports.consumptionWarehouse.export'     => 'reports.consumptionWarehouse',
    'reports.recipe.export'                   => 'reports.recipe',
    'reports.recipe-board.export'             => 'reports.recipe-board',
    'reports.itemEngineering.export'          => 'reports.itemEngineering',
    'reports.itemEngineering.item'            => 'reports.itemEngineering',
    // Production Detail (lines with recorded costs) has its own permission, which also shows production
    // costs on Summary and Card; a card's Excel file follows the card itself
    'reports.productionDetail.export'         => 'reports.productionDetail',
    'reports.productionCard.export'           => 'reports.productionCard.show',

    // MENU COST ALERTS — view / create / send / manage are separate permissions
    'reports.menuCostAlerts.show'      => 'reports.menuCostAlerts',
    'reports.menuCostAlerts.email'     => 'reports.menuCostAlerts',
    'reports.menuCostAlerts.preview'   => 'reports.menuCostAlerts.create',
    'reports.menuCostAlerts.store'     => 'reports.menuCostAlerts.create',
    'reports.menuCostAlerts.sendAlert' => 'reports.menuCostAlerts.send',
    'reports.menuCostAlerts.retry'     => 'reports.menuCostAlerts.send',
    'reports.menuCostAlerts.resend'    => 'reports.menuCostAlerts.send',
    'reports.menuCostAlerts.status'    => 'reports.menuCostAlerts.manage',
    'reports.menuCostAlerts.assign'    => 'reports.menuCostAlerts.manage',
    'settings.menuCostAlert.update'          => 'settings.menuCostAlert',
    'settings.menuCostAlert.policy.store'    => 'settings.menuCostAlert',
    'settings.menuCostAlert.policy.destroy'  => 'settings.menuCostAlert',
    'settings.menuCostAlert.recipients.store'   => 'settings.menuCostAlert.recipients',
    'settings.menuCostAlert.recipients.update'  => 'settings.menuCostAlert.recipients',
    'settings.menuCostAlert.recipients.destroy' => 'settings.menuCostAlert.recipients',

    // EMAIL REPORTS — each report is also checked against its own permission
    'reports.email.send'               => 'reports.email',
    'settings.reportSchedule.create'    => 'settings.reportSchedule',
    'settings.reportSchedule.history'   => 'settings.reportSchedule',
    'settings.reportSchedule.store'     => 'settings.reportSchedule',
    'settings.reportSchedule.edit'      => 'settings.reportSchedule',
    'settings.reportSchedule.update'    => 'settings.reportSchedule',
    'settings.reportSchedule.destroy'   => 'settings.reportSchedule',
    'settings.reportSchedule.toggle'    => 'settings.reportSchedule',
    'settings.reportSchedule.run'       => 'settings.reportSchedule',

    // SMART REPORT CACHE — refreshing a cached report needs cache-management permission
    'reportCache.refresh'               => 'settings.reportCache',
    'settings.reportCache.clear'        => 'settings.reportCache',
    'settings.reportCache.warming'      => 'settings.reportCache',
    'settings.reportCache.policy'       => 'settings.reportCache',
    'settings.reportCache.prune'        => 'settings.reportCache',

    // SUPPORT TICKETS — all sub-actions inherit index permission
    'support.tickets.show'         => 'support.tickets.index',
    'support.tickets.reply'        => 'support.tickets.index',
    'support.tickets.updateStatus' => 'support.tickets.index',
    'support.tickets.assign'       => 'support.tickets.index',

    // PRINTER SETTINGS — sub-actions inherit settings.printer
    'settings.printer.store'   => 'settings.printer',
    'settings.printer.update'  => 'settings.printer',
    'settings.printer.destroy' => 'settings.printer',
    'settings.printer.logo'    => 'settings.printer',

    // COST ALERT SETTINGS — sub-actions inherit settings.costAlert
    'settings.costAlert.update' => 'settings.costAlert',
    'settings.costAlert.test'   => 'settings.costAlert',
    'settings.costAlert.run'    => 'settings.costAlert',

    // PRINT VIEWS — inherit the underlying report permission
    'print.receipt'      => 'sales.index',
    'print.itemSales'    => 'itemSales.index',
    'print.summarySales' => 'summarySales.index',
    'print.test'         => 'settings.printer',
    'print.cut'          => 'settings.printer',

    // STOCK COUNTS
    'stock.counts.show'    => 'stock.counts.index',
    'stock.counts.approve' => 'stock.approve',
    'stock.counts.reject'  => 'stock.approve',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $staffUser = app('currentStaffUser');
        $routeNameToCheck = self::permissionFor($request->route()?->getName() ?? '');

        if (!$staffUser || !$staffUser->hasAccess($routeNameToCheck)) {
            abort(403, 'You do not have permission to access this page.');
        }

        return $next($request);
    }

    /** The permission a route needs (also used by the session status check, Phase 6E.3A). */
    public static function permissionFor(string $routeName): string
    {
        return self::MAP[$routeName] ?? $routeName;
    }
}
