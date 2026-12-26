<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CashierShiftController;
use App\Http\Controllers\DailyCategoryController;
use App\Http\Controllers\DailyHourController;
use App\Http\Controllers\DailyItemCountController;
use App\Http\Controllers\NoSalesReceiptDetailController;
use App\Http\Controllers\OpeningDayController;
use App\Http\Controllers\UserPageLogController;
use App\Http\Controllers\WelcomeController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\ItemSalesController;
use App\Http\Controllers\noSalesController;
use App\Http\Controllers\SummarySalesController;
use App\Http\Controllers\VoidReportController;
use App\Http\Controllers\MarketListController;
use App\Http\Controllers\Reports\SalesConsumptionWarehouseController;
use App\Http\Controllers\Reports\SalesConsumptionDetailInvoiceController;
use App\Http\Controllers\Reports\RecipeReportController;
use App\Http\Controllers\Reports\RecipeBoardController;
use App\Http\Controllers\Reports\OrderBoardController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ProductionSummaryController;
use App\Http\Controllers\ProductionCardController;
use App\Http\Controllers\ProductionDetailController;
use App\Http\Controllers\PurchaseSummaryController;
use App\Http\Controllers\PurchaseDetailController;
use App\Http\Controllers\PurchaseDetailPartnerController;
use App\Http\Controllers\PhysicalStockCountSummaryController;
use App\Http\Controllers\TransferDetailController;
use App\Http\Controllers\SalesForecastController;
use App\Http\Controllers\WasteSummaryController;


use App\Http\Controllers\AuthController;
use App\Http\Controllers\StaffSettingController;
use App\Http\Controllers\SecuritySettingController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\TicketManagementController;
use App\Http\Controllers\PrintController;
use App\Http\Controllers\PrinterSettingController;
use App\Http\Controllers\CostAlertSettingController;
use App\Http\Controllers\ReportEmailController;
use App\Http\Controllers\ReportScheduleSettingController;
use App\Http\Controllers\StockCountController;

// ── Public ticket routes (no auth required) ──────────────────────────────────
// Phase 6E.3 K-2: never stored by the browser (no-store), so Back does not show a previous visitor's ticket.
Route::middleware('no.store')->group(function () {
    Route::get('/tickets/create', [TicketController::class, 'create'])->name('tickets.create');
    Route::post('/tickets', [TicketController::class, 'store'])->name('tickets.store');
    Route::get('/tickets/status', [TicketController::class, 'status'])->name('tickets.status');
    Route::post('/tickets/status', [TicketController::class, 'statusCheck'])->name('tickets.statusCheck');
    Route::post('/tickets/status/forget', [TicketController::class, 'forget'])->name('tickets.forget');
});

Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login.post'); // limits: config/auth.php login_throttle
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Phase 6E.3A: read-only check for the session guard (open tabs, back-forward cache). It never starts or saves the
// session, so asking does not keep an idle session alive, and it writes no page-visit row (SessionStatusController).
Route::get('/session/status', \App\Http\Controllers\SessionStatusController::class)
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \App\Http\Middleware\LogPageVisit::class,
    ])
    ->name('session.status');

// Phase 6E.3C: someone is using a signed-in page (tap, click, typing, scrolling); sent by the session guard at most
// every few minutes. The only effect is StaffAuth's activity time: polling never sends it (doc 33).
Route::post('/session/activity', \App\Http\Controllers\SessionActivityController::class)
    ->middleware('staff.auth')
    ->withoutMiddleware([\App\Http\Middleware\LogPageVisit::class])
    ->name('session.activity');

Route::middleware(['staff.auth', 'route.permission'])->group(function () {


    Route::get('/settings/staff', [StaffSettingController::class, 'index'])->name('settings.staff');
    Route::post('/settings/staff', [StaffSettingController::class, 'store'])->name('settings.staff.store');
    Route::put('/settings/staff/{staffUser}', [StaffSettingController::class, 'update'])->name('settings.staff.update');
    Route::delete('/settings/staff/{staffUser}', [StaffSettingController::class, 'destroy'])->name('settings.staff.destroy');

    Route::get('/settings/security', [SecuritySettingController::class, 'index'])->name('settings.security');
    Route::put('/settings/security/{staffUser}', [SecuritySettingController::class, 'update'])->name('settings.security.update');
    // Phase 6E.3A (D-RM05-3): read-only audit history, opened with the Security Settings permission
    Route::get('/settings/audit-history', [\App\Http\Controllers\AuditHistoryController::class, 'index'])->name('settings.auditHistory');
});
// Route::get('/', function () {
//     return view('dashboard', [
//         'title' => 'Dashboard',
//         'active' => 'dashboard',
//     ]);
// })->name('dashboard');
Route::redirect('/', '/welcome');
Route::middleware(['staff.auth', 'route.permission', 'restrict.today.report'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/item-sales', [ItemSalesController::class, 'index'])->name('itemSales.index');
    Route::get('/item-sales/export', [ItemSalesController::class, 'exportCsv'])->name('itemSales.export');
    Route::get('/no-sales', [NoSalesController::class, 'index'])->name('noSales.index');
    Route::get('/reports/void', [VoidReportController::class, 'index'])->name('reports.void');                       // Void Item
    Route::get('/reports/void/check', [VoidReportController::class, 'voidCheck'])->name('reports.voidCheck');
    Route::get('/reports/void/check-detail', [VoidReportController::class, 'voidCheckDetail'])->name('reports.voidCheckDetail');
    Route::get('/reports/void/payment', [VoidReportController::class, 'voidPayment'])->name('reports.voidPayment');
    Route::get('/reports/void/pre-order', [VoidReportController::class, 'preOrderVoid'])->name('reports.preOrderVoid');
    Route::get('/summary-sales', [SummarySalesController::class, 'index'])->name('summarySales.index');
    Route::get('/summary-sales/export', [SummarySalesController::class,'exportCsv'])->name('summarySales.export');
    Route::get('/no-sales/export', [NoSalesController::class, 'export'])->name('noSales.export');
    Route::get('/reports/consumption-warehouse', [SalesConsumptionWarehouseController::class, 'index'])->name('reports.consumptionWarehouse');
    Route::get('/reports/consumption-warehouse/export', [SalesConsumptionWarehouseController::class, 'export'])->name('reports.consumptionWarehouse.export');
    Route::get('/reports/consumption-detail-invoice', [SalesConsumptionDetailInvoiceController::class, 'index'])->name('reports.consumptionDetailInvoice');
    Route::get('/reports/consumption-detail-invoice/export', [SalesConsumptionDetailInvoiceController::class, 'export'])->name('reports.consumptionDetailInvoice.export');
    Route::get('/reports/recipe', [RecipeReportController::class, 'index'])->name('reports.recipe');
    Route::get('/reports/recipe/export', [RecipeReportController::class, 'export'])->name('reports.recipe.export');
    Route::get('/reports/recipe-board',        [RecipeBoardController::class, 'index'])->name('reports.recipe-board');
    Route::get('/reports/recipe-board/export', [RecipeBoardController::class, 'export'])->name('reports.recipe-board.export');
    Route::get('/reports/activity-log', [ReportController::class, 'activityLog'])->name('reports.activityLog');
    Route::get('/reports/market-list', [MarketListController::class, 'marketList'])->name('reports.marketList');
    Route::get('/reports/order-board', [OrderBoardController::class, 'index'])->name('reports.orderBoard');
    Route::get('/reports/production-summary', [ProductionSummaryController::class, 'index'])->name('reports.productionSummary');
    Route::get('/reports/production-card', [ProductionCardController::class, 'index'])->name('reports.productionCard.index');
    Route::get('/reports/production-detail', [ProductionDetailController::class, 'index'])->name('reports.productionDetail');
    Route::get('/reports/production-detail/export', [ProductionDetailController::class, 'export'])->name('reports.productionDetail.export');
    Route::get('/reports/purchase-summary', [PurchaseSummaryController::class, 'index'])->name('reports.purchaseSummary');
    Route::get('/reports/purchase-detail', [PurchaseDetailController::class, 'index'])->name('reports.purchaseDetail');
    Route::get('/reports/purchase-detail-partner', [PurchaseDetailPartnerController::class, 'index'])->name('reports.purchaseDetailPartner');
    Route::get('/reports/physical-stock-count-summary', [PhysicalStockCountSummaryController::class, 'index'])->name('reports.physicalStockCountSummary');
    Route::get('/reports/transfer-detail', [TransferDetailController::class, 'index'])->name('reports.transferDetail');
    Route::get('/reports/waste-summary', [WasteSummaryController::class, 'index'])->name('reports.wasteSummary');
    Route::get('/reports/sales-forecast', [SalesForecastController::class, 'index'])->name('reports.salesForecast');
    Route::get('/reports/cashier-shift', [CashierShiftController::class, 'index'])->name('reports.cashierShift');
    Route::get('/reports/opening-day', [OpeningDayController::class, 'index'])->name('reports.openingDay');
    Route::get('/reports/no-sales-receipt-detail', [NoSalesReceiptDetailController::class, 'index'])->name('reports.noSalesReceiptDetail');
    Route::get('/reports/daily-category',   [DailyCategoryController::class,  'index'])->name('reports.dailyCategory');
    Route::get('/reports/daily-hour',       [DailyHourController::class,      'index'])->name('reports.dailyHour');
    Route::get('/reports/daily-item-count', [DailyItemCountController::class, 'index'])->name('reports.dailyItemCount');
    Route::get('/sales', [SalesController::class, 'index'])->name('sales.index');
    Route::get('/sales/export', [SalesController::class, 'export'])->name('sales.export');
    
    // Invoice page: the receipt of one invoice (resources/views/sales/receipt.blade.php).
    Route::get('/sales/{invoiceId}', [SalesController::class, 'show'])->whereNumber('invoiceId')->name('sales.show');
    
    Route::get('/sales/{invoice_id}/receipt', [SalesController::class, 'receipt'])
        ->whereNumber('invoice_id')
        ->name('sales.receipt');
    Route::get('/reports/production-card/{id}', [ProductionCardController::class, 'show'])
        ->whereNumber('id')
        ->name('reports.productionCard.show');
    Route::get('/reports/production-card/{id}/export', [ProductionCardController::class, 'export'])
        ->whereNumber('id')
        ->name('reports.productionCard.export');
});

// Item Engineering: its sales period is optional, so it is not behind restrict.today.report;
// the controller applies the same rule when a period is chosen.
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    Route::get('/reports/item-engineering',        [\App\Http\Controllers\Reports\ItemEngineeringController::class, 'index'])->name('reports.itemEngineering');
    Route::get('/reports/item-engineering/export', [\App\Http\Controllers\Reports\ItemEngineeringController::class, 'export'])->name('reports.itemEngineering.export');
    Route::get('/reports/item-engineering/item/{id}', [\App\Http\Controllers\Reports\ItemEngineeringController::class, 'item'])->whereNumber('id')->name('reports.itemEngineering.item');
});

// Menu Engineering cost alerts (permissions: reports.menuCostAlerts[.create|.send|.manage], see CheckRoutePermission).
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    $mca = \App\Http\Controllers\Reports\MenuCostAlertController::class;
    Route::post('/reports/menu-cost-alerts/preview', [$mca, 'preview'])->middleware('staff.throttle:20,1')->name('reports.menuCostAlerts.preview');
    Route::post('/reports/menu-cost-alerts',         [$mca, 'store'])->middleware('staff.throttle:20,1')->name('reports.menuCostAlerts.store');
    Route::get('/reports/menu-cost-alerts',          [$mca, 'index'])->name('reports.menuCostAlerts');
    Route::get('/reports/menu-cost-alerts/{alert}',  [$mca, 'show'])->whereNumber('alert')->name('reports.menuCostAlerts.show');
    Route::get('/reports/menu-cost-alerts/{alert}/email', [$mca, 'email'])->whereNumber('alert')->name('reports.menuCostAlerts.email');
    Route::post('/reports/menu-cost-alerts/{alert}/send',   [$mca, 'send'])->whereNumber('alert')->middleware('staff.throttle:20,1')->name('reports.menuCostAlerts.sendAlert');
    Route::post('/reports/menu-cost-alerts/{alert}/retry',  [$mca, 'retry'])->whereNumber('alert')->middleware('staff.throttle:20,1')->name('reports.menuCostAlerts.retry');
    Route::post('/reports/menu-cost-alerts/{alert}/resend', [$mca, 'resend'])->whereNumber('alert')->middleware('staff.throttle:20,1')->name('reports.menuCostAlerts.resend');
    Route::post('/reports/menu-cost-alerts/{alert}/status', [$mca, 'status'])->whereNumber('alert')->name('reports.menuCostAlerts.status');
    Route::post('/reports/menu-cost-alerts/{alert}/assign', [$mca, 'assign'])->whereNumber('alert')->name('reports.menuCostAlerts.assign');

    // Settings → Menu Cost Alerts (settings.menuCostAlert; recipients: settings.menuCostAlert.recipients)
    $mcs = \App\Http\Controllers\MenuCostAlertSettingController::class;
    Route::get('/settings/menu-cost-alert',                    [$mcs, 'index'])->name('settings.menuCostAlert');
    Route::put('/settings/menu-cost-alert',                    [$mcs, 'update'])->name('settings.menuCostAlert.update');
    Route::post('/settings/menu-cost-alert/policies',          [$mcs, 'storePolicy'])->name('settings.menuCostAlert.policy.store');
    Route::delete('/settings/menu-cost-alert/policies/{policy}', [$mcs, 'destroyPolicy'])->whereNumber('policy')->name('settings.menuCostAlert.policy.destroy');
    Route::get('/settings/menu-cost-alert/recipients',         [$mcs, 'recipients'])->name('settings.menuCostAlert.recipients');
    Route::post('/settings/menu-cost-alert/recipients',        [$mcs, 'storeGroup'])->name('settings.menuCostAlert.recipients.store');
    Route::put('/settings/menu-cost-alert/recipients/{group}', [$mcs, 'updateGroup'])->whereNumber('group')->name('settings.menuCostAlert.recipients.update');
    Route::delete('/settings/menu-cost-alert/recipients/{group}', [$mcs, 'destroyGroup'])->whereNumber('group')->name('settings.menuCostAlert.recipients.destroy');
});

Route::middleware(['staff.auth'])->group(function () {
    Route::get('/welcome', [WelcomeController::class, 'index'])->name('welcome');
    // Change-password is self-service — every authenticated user can change their own
    Route::get('/settings/change-password', [AuthController::class, 'showChangePassword'])->name('settings.changePassword');
    Route::post('/settings/change-password', [AuthController::class, 'changePassword'])
        ->middleware('staff.throttle:10,1')   // prevent brute-forcing current password
        ->name('settings.changePassword.update');
});

// Page activity log requires an explicit permission grant (admin-level data)
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    Route::get('/settings/page-logs', [UserPageLogController::class, 'index'])->name('settings.pageLog');
});

// ── Staff helpdesk / ticket management ───────────────────────────────────────
Route::middleware(['staff.auth', 'route.permission', 'no.store'])->group(function () {
    Route::get('/support/tickets', [TicketManagementController::class, 'index'])->name('support.tickets.index');
    Route::get('/support/tickets/{ticket}', [TicketManagementController::class, 'show'])->name('support.tickets.show');
    Route::post('/support/tickets/{ticket}/reply', [TicketManagementController::class, 'reply'])->name('support.tickets.reply');
    Route::patch('/support/tickets/{ticket}/status', [TicketManagementController::class, 'updateStatus'])->name('support.tickets.updateStatus');
    Route::patch('/support/tickets/{ticket}/assign', [TicketManagementController::class, 'assign'])->name('support.tickets.assign');
});

// ── Thermal print views ───────────────────────────────────────────────────────
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    Route::get('/print/receipt/{invoiceId}',  [PrintController::class, 'receipt'])->whereNumber('invoiceId')->name('print.receipt');
    Route::get('/print/item-sales',           [PrintController::class, 'itemSales'])->name('print.itemSales');
    Route::get('/print/summary-sales',        [PrintController::class, 'summarySales'])->name('print.summarySales');
    Route::get('/print/test/{station}',       [PrintController::class, 'testPrinter'])->name('print.test');
    Route::post('/print/cut/{station}',       [PrintController::class, 'sendCut'])->name('print.cut');
});

// ── Printer settings ──────────────────────────────────────────────────────────
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    Route::get('/settings/printer',                          [PrinterSettingController::class, 'index'])->name('settings.printer');
    Route::post('/settings/printer/stations',                [PrinterSettingController::class, 'store'])->name('settings.printer.store');
    Route::put('/settings/printer/stations/{station}',       [PrinterSettingController::class, 'update'])->name('settings.printer.update');
    Route::delete('/settings/printer/stations/{station}',    [PrinterSettingController::class, 'destroy'])->name('settings.printer.destroy');
    Route::post('/settings/printer/logo',                    [PrinterSettingController::class, 'uploadLogo'])->name('settings.printer.logo');
});

// ── Cost alert settings ───────────────────────────────────────────────────────
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    Route::get('/settings/cost-alert',          [CostAlertSettingController::class, 'index'])->name('settings.costAlert');
    Route::put('/settings/cost-alert',          [CostAlertSettingController::class, 'update'])->name('settings.costAlert.update');
    Route::post('/settings/cost-alert/test',    [CostAlertSettingController::class, 'sendTest'])->name('settings.costAlert.test');
    Route::post('/settings/cost-alert/run',     [CostAlertSettingController::class, 'runCheck'])->name('settings.costAlert.run');
});

// ── Email report exports ─────────────────────────────────────────────────────
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    Route::get('/reports/email',  [ReportEmailController::class, 'index'])->name('reports.email');
    Route::post('/reports/email', [ReportEmailController::class, 'send'])->middleware('staff.throttle:10,1')->name('reports.email.send');

    Route::get('/settings/report-schedule',                      [ReportScheduleSettingController::class, 'index'])->name('settings.reportSchedule');
    Route::get('/settings/report-schedule/create',               [ReportScheduleSettingController::class, 'create'])->name('settings.reportSchedule.create');
    Route::get('/settings/report-schedule/history',              [ReportScheduleSettingController::class, 'history'])->name('settings.reportSchedule.history');
    Route::post('/settings/report-schedule',                     [ReportScheduleSettingController::class, 'store'])->name('settings.reportSchedule.store');
    Route::get('/settings/report-schedule/{schedule}/edit',      [ReportScheduleSettingController::class, 'edit'])->whereNumber('schedule')->name('settings.reportSchedule.edit');
    Route::put('/settings/report-schedule/{schedule}',           [ReportScheduleSettingController::class, 'update'])->whereNumber('schedule')->name('settings.reportSchedule.update');
    Route::delete('/settings/report-schedule/{schedule}',        [ReportScheduleSettingController::class, 'destroy'])->whereNumber('schedule')->name('settings.reportSchedule.destroy');
    Route::patch('/settings/report-schedule/{schedule}/toggle',  [ReportScheduleSettingController::class, 'toggle'])->whereNumber('schedule')->name('settings.reportSchedule.toggle');
    Route::post('/settings/report-schedule/{schedule}/run',      [ReportScheduleSettingController::class, 'run'])->whereNumber('schedule')->middleware('staff.throttle:5,1')->name('settings.reportSchedule.run');
});

// ── Smart Report Cache ───────────────────────────────────────────────────────
// Manual refresh of a cached report (permission: settings.reportCache, see CheckRoutePermission).
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    Route::post('/reports/cache/refresh', [\App\Http\Controllers\ReportCacheController::class, 'refresh'])
        ->middleware('throttle:report-cache')->name('reportCache.refresh');

    // Settings → Report Cache Management (monitoring; permission settings.reportCache)
    Route::get('/settings/report-cache', [\App\Http\Controllers\ReportCacheController::class, 'index'])->name('settings.reportCache');
    Route::post('/settings/report-cache/clear', [\App\Http\Controllers\ReportCacheController::class, 'clear'])
        ->middleware('throttle:report-cache')->name('settings.reportCache.clear');
    Route::post('/settings/report-cache/warming', [\App\Http\Controllers\ReportCacheController::class, 'warming'])
        ->middleware('throttle:report-cache')->name('settings.reportCache.warming');
    Route::post('/settings/report-cache/policy', [\App\Http\Controllers\ReportCacheController::class, 'policy'])
        ->middleware('throttle:report-cache')->name('settings.reportCache.policy');
    Route::post('/settings/report-cache/prune', [\App\Http\Controllers\ReportCacheController::class, 'prune'])
        ->middleware('throttle:report-cache-prune')->name('settings.reportCache.prune');
});

// ── Stock counts ──────────────────────────────────────────────────────────────
Route::middleware(['staff.auth', 'route.permission'])->group(function () {
    Route::get('/stock/counts',                  [StockCountController::class, 'index'])->name('stock.counts.index');
    Route::get('/stock/counts/{id}',             [StockCountController::class, 'show'])->name('stock.counts.show');
    Route::post('/stock/counts/{id}/approve',    [StockCountController::class, 'approve'])->name('stock.counts.approve');
    Route::post('/stock/counts/{id}/reject',     [StockCountController::class, 'reject'])->name('stock.counts.reject');
});



// ── Kitchen Operations, Phase 1A (docs/kitchen-operations/exception-management.md) ──
// Application database only: no page opens a Quinos connection. Each route names the
// permissions that may open it (any one); each action checks its own permission again.
// Permissions are granted by hand in Security Settings, never automatically.
Route::middleware(['staff.auth'])->prefix('kitchen')->name('kitchen.')->group(function () {
    $v = 'kitchen.permission:kitchen.exceptions.view';
    Route::get('/', [App\Http\Controllers\Kitchen\OverviewController::class, 'index'])->middleware($v)->name('overview');

    $ex = App\Http\Controllers\Kitchen\ExceptionController::class;
    Route::get('/exceptions', [$ex, 'index'])->middleware($v)->name('exceptions');
    Route::get('/exceptions/{exception}', [$ex, 'show'])->whereNumber('exception')
        ->middleware('kitchen.permission:kitchen.exceptions.view,kitchen.incidents.create')->name('exceptions.show');
    $work = 'kitchen.permission:kitchen.exceptions.work,kitchen.exceptions.decide';
    Route::post('/exceptions/{exception}/status', [$ex, 'status'])->whereNumber('exception')->middleware($work)->name('exceptions.status');
    Route::post('/exceptions/{exception}/assign', [$ex, 'assign'])->whereNumber('exception')->middleware($work)->name('exceptions.assign');
    Route::post('/exceptions/{exception}/take', [$ex, 'take'])->whereNumber('exception')->middleware($work)->name('exceptions.take');
    Route::post('/exceptions/{exception}/notes', [$ex, 'note'])->whereNumber('exception')->middleware($work)->name('exceptions.note');
    Route::post('/exceptions/{exception}/suggestions/{suggestion}', [$ex, 'suggestion'])->whereNumber(['exception', 'suggestion'])
        ->middleware($work)->name('exceptions.suggestion');
    // Phase 6E.4B.1: staff observations (work, or the incident's own reporter; the controller checks which)
    Route::post('/exceptions/{exception}/observations', [$ex, 'observe'])->whereNumber('exception')
        ->middleware(['kitchen.permission:kitchen.exceptions.work,kitchen.incidents.create', 'staff.throttle:30,1'])->name('exceptions.observe');
    $decide = 'kitchen.permission:kitchen.exceptions.decide';
    Route::post('/exceptions/{exception}/recurrence', [$ex, 'recurrence'])->whereNumber('exception')->middleware($decide)->name('exceptions.recurrence');
    Route::post('/exceptions/{exception}/link', [$ex, 'link'])->whereNumber('exception')->middleware($decide)->name('exceptions.link');

    $inv = App\Http\Controllers\Kitchen\InvestigationController::class;
    Route::get('/investigation', [$inv, 'index'])->middleware('kitchen.permission:kitchen.investigation.view')->name('investigation');
    // Phase 6E.2 (Part E): the "Find bill" box on the Overview and the Exception Centre, exact references only
    Route::get('/investigation/find', [$inv, 'find'])->middleware(['kitchen.permission:kitchen.investigation.view', 'staff.throttle:60,1'])->name('investigation.find');
    Route::get('/investigation/bills/{salesId}', [$inv, 'show'])->whereNumber('salesId')
        ->middleware('kitchen.permission:kitchen.investigation.view')->name('investigation.show');
    Route::post('/investigation/bills/{salesId}/observations', [$inv, 'observe'])->whereNumber('salesId')
        ->middleware(['kitchen.permission:kitchen.exceptions.work', 'staff.throttle:30,1'])->name('investigation.observe');
    Route::get('/investigation/raw/{type}/{id}', [$inv, 'raw'])->whereNumber('id')
        ->where('type', '[a-z_]+')->middleware('kitchen.permission:kitchen.investigation.raw')->name('investigation.raw');

    $inc = App\Http\Controllers\Kitchen\IncidentController::class;
    Route::get('/incidents', [$inc, 'index'])->middleware('kitchen.permission:kitchen.incidents.create,kitchen.exceptions.view')->name('incidents');
    Route::get('/incidents/new', [$inc, 'create'])->middleware('kitchen.permission:kitchen.incidents.create')->name('incidents.create');
    Route::post('/incidents', [$inc, 'store'])->middleware(['kitchen.permission:kitchen.incidents.create', 'staff.throttle:20,1'])->name('incidents.store');

    Route::get('/health', [App\Http\Controllers\Kitchen\HealthController::class, 'index'])
        ->middleware('kitchen.permission:kitchen.health.view')->name('health');

    $rules = App\Http\Controllers\Kitchen\RuleController::class;
    Route::get('/rules', [$rules, 'index'])->middleware('kitchen.permission:kitchen.exceptions.rules')->name('rules');
    Route::post('/rules', [$rules, 'store'])->middleware('kitchen.permission:kitchen.exceptions.rules')->name('rules.store');
    Route::get('/rules/category-preview', [$rules, 'preview'])->middleware('kitchen.permission:kitchen.exceptions.rules')->name('rules.preview');
    Route::post('/rules/{rule}/deactivate', [$rules, 'deactivate'])->whereNumber('rule')
        ->middleware('kitchen.permission:kitchen.exceptions.rules')->name('rules.deactivate');

    // Phase 2 (docs/kitchen-operations/phase2-implementation.md): portal station configuration and routing
    // diagnostics. Local snapshots only; drafts and applied assignments never change Quinos.
    $sv = 'kitchen.permission:kitchen.stations.view,kitchen.stations.manage';
    $sm = 'kitchen.permission:kitchen.stations.manage';
    $st = App\Http\Controllers\Kitchen\StationController::class;
    Route::get('/stations', [$st, 'index'])->middleware($sv)->name('stations');
    Route::post('/stations', [$st, 'store'])->middleware([$sm, 'staff.throttle:30,1'])->name('stations.store');
    Route::get('/stations/{station}', [$st, 'show'])->whereNumber('station')->middleware($sv)->name('stations.show');
    Route::post('/stations/{station}', [$st, 'update'])->whereNumber('station')->middleware($sm)->name('stations.update');
    Route::post('/stations/{station}/status', [$st, 'status'])->whereNumber('station')->middleware($sm)->name('stations.status');
    Route::post('/stations/{station}/printers', [$st, 'addPrinter'])->whereNumber('station')->middleware($sm)->name('stations.printers.store');
    Route::post('/stations/{station}/printers/{assignment}/remove', [$st, 'removePrinter'])->whereNumber(['station', 'assignment'])
        ->middleware($sm)->name('stations.printers.remove');
    Route::post('/stations/{station}/discard', [$st, 'discard'])->whereNumber('station')->middleware($sm)->name('stations.discard');
    Route::get('/stations/{station}/apply', [$st, 'preview'])->whereNumber('station')->middleware($sm)->name('stations.preview');
    Route::post('/stations/{station}/apply', [$st, 'apply'])->whereNumber('station')->middleware($sm)->name('stations.apply');

    $rt = App\Http\Controllers\Kitchen\RoutingController::class;
    Route::get('/routing', [$rt, 'index'])->middleware($sv)->name('routing');
    Route::get('/printers', [$rt, 'printers'])->middleware($sv)->name('printers');
    Route::get('/printers/{printerId}', [$rt, 'printer'])->whereNumber('printerId')->middleware($sv)->name('printers.show');
    Route::post('/printers/{printerId}/classification', [$rt, 'classify'])->whereNumber('printerId')->middleware([$sm, 'staff.throttle:30,1'])->name('printers.classify');

    // Phase 6C.2C (docs/kitchen-operations/phase6c2c-implementation.md, Part 3): portal routing rules. Never Quinos.
    $rr = App\Http\Controllers\Kitchen\RoutingRuleController::class;
    Route::get('/routing-rules', [$rr, 'index'])->middleware($sv)->name('routing-rules');
    Route::post('/routing-rules', [$rr, 'store'])->middleware([$sm, 'staff.throttle:30,1'])->name('routing-rules.store');
    Route::post('/routing-rules/{rule}/remove', [$rr, 'remove'])->whereNumber('rule')->middleware($sm)->name('routing-rules.remove');
    Route::get('/routing-rules/apply', [$rr, 'preview'])->middleware($sm)->name('routing-rules.preview');
    Route::post('/routing-rules/apply', [$rr, 'apply'])->middleware($sm)->name('routing-rules.apply');
    // Phase 6C.2F (phase6c2f-implementation.md, Part E): routing matrix, items x stations; bulk selection drafts rules only.
    Route::get('/routing-matrix', [$rr, 'matrix'])->middleware($sv)->name('routing-matrix');
    Route::post('/routing-matrix/draft', [$rr, 'bulk'])->middleware([$sm, 'staff.throttle:30,1'])->name('routing-matrix.draft');

    // Phase 3 (docs/kitchen-operations/phase3-implementation.md): Live Kitchen Monitor and station acknowledgement.
    // Application database only: polling never reaches Quinos and acknowledgement never writes it. Station access
    // is checked again in the controller for every page, feed and acknowledgement.
    $mv = 'kitchen.permission:kitchen.monitor.station,kitchen.monitor.all';
    $mc = 'kitchen.permission:kitchen.monitor.configure';
    $mo = App\Http\Controllers\Kitchen\MonitorController::class;
    Route::get('/monitor', [$mo, 'index'])->middleware($mv)->name('monitor');
    Route::get('/monitor/feed', [$mo, 'feed'])->middleware([$mv, 'throttle:kitchen-monitor-feed'])->name('monitor.feed');
    Route::post('/monitor/acknowledge', [$mo, 'acknowledge'])->middleware(['kitchen.permission:kitchen.monitor.acknowledge', 'throttle:kitchen-monitor-ack'])->name('monitor.acknowledge');
    // Phase 4: preparation progress, supervisor corrections, screen receipts and history (permissions checked per station in the controller).
    Route::post('/monitor/progress', [$mo, 'progress'])->middleware([$mv, 'throttle:kitchen-monitor-action'])->name('monitor.progress');
    Route::post('/monitor/correct', [$mo, 'correct'])->middleware(['kitchen.permission:kitchen.monitor.correct', 'throttle:kitchen-monitor-action'])->name('monitor.correct');
    Route::post('/monitor/receipts', [$mo, 'receipts'])->middleware([$mv, 'throttle:kitchen-monitor-receipts'])->name('monitor.receipts');
    Route::get('/monitor/history', [$mo, 'history'])->middleware($mv)->name('monitor.history');
    Route::get('/monitor/stations/{station}', [$mo, 'station'])->whereNumber('station')->middleware($mv)->name('monitor.station');
    Route::get('/monitor/settings', [$mo, 'settings'])->middleware($mc)->name('monitor.settings');
    Route::post('/monitor/settings', [$mo, 'updateSetting'])->middleware($mc)->name('monitor.settings.update');
    Route::post('/monitor/stations/{station}/staff', [$mo, 'assignStaff'])->whereNumber('station')->middleware($mc)->name('monitor.staff.store');
    Route::post('/monitor/stations/{station}/staff/{assignment}/remove', [$mo, 'removeStaff'])->whereNumber(['station', 'assignment'])
        ->middleware($mc)->name('monitor.staff.remove');

    // Phase 6A (docs/kitchen-operations/phase6a-implementation.md): Expo Display and multi-station coordination.
    // Derived from station progress in the application database: no Quinos query, nothing written. Station scope is
    // applied again in ExpoFeed for every page and feed (ExpoAccess).
    $xv = 'kitchen.permission:kitchen.expo.view,kitchen.expo.supervise';
    $xc = App\Http\Controllers\Kitchen\ExpoController::class;
    Route::get('/expo', [$xc, 'index'])->middleware($xv)->name('expo');
    Route::get('/expo/coordination', [$xc, 'coordination'])->middleware('kitchen.permission:kitchen.expo.supervise')->name('expo.coordination');
    Route::get('/expo/feed', [$xc, 'feed'])->middleware([$xv, 'throttle:kitchen-expo-feed'])->name('expo.feed');

    // Phase 6B (docs/kitchen-operations/phase6b-implementation.md): collection, runner and serving. Portal records only:
    // nothing is written to Quinos or printed. Every action checks its permission, the handler and station scope again
    // (ServiceAccess, ServiceActions); one request is one all-or-nothing transaction.
    $sv6 = 'kitchen.permission:kitchen.service.view,kitchen.service.correct';
    $svc = App\Http\Controllers\Kitchen\ServiceController::class;
    Route::get('/expo/collection', [$svc, 'collection'])->middleware($sv6)->name('expo.collection');
    Route::get('/expo/collection/feed', [$svc, 'collectionFeed'])->middleware([$sv6, 'throttle:kitchen-service-feed'])->name('expo.collection.feed');
    Route::get('/service', [$svc, 'runner'])->middleware($sv6)->name('service');
    Route::get('/service/feed', [$svc, 'runnerFeed'])->middleware([$sv6, 'throttle:kitchen-service-feed'])->name('service.feed');
    Route::post('/service/actions', [$svc, 'act'])->middleware([$sv6, 'throttle:kitchen-service-action'])->name('service.act');
    Route::post('/service/actions/outcome', [$svc, 'outcome'])->middleware([$sv6, 'throttle:kitchen-service-feed'])->name('service.outcome');

    // Phase 5 (docs/kitchen-operations/phase5-implementation.md): Recovery Management Centre. Application database
    // only: no route invokes Quinos or sends anything to a printer. Each action checks its own permission and
    // station scope again (RecoveryService); kitchen.recovery.view opens the pages.
    $rv = 'kitchen.permission:kitchen.recovery.view';
    $rc = App\Http\Controllers\Kitchen\RecoveryController::class;
    Route::get('/recovery', [$rc, 'index'])->middleware($rv)->name('recovery');
    Route::get('/recovery/orders/{order}/stations/{station}', [$rc, 'show'])->whereNumber(['order', 'station'])->middleware($rv)->name('recovery.show');
    Route::get('/recovery/orders/{order}/stations/{station}/preview', [$rc, 'preview'])->whereNumber(['order', 'station'])->middleware($rv)->name('recovery.preview');
    Route::post('/recovery/orders/{order}/stations/{station}', [$rc, 'store'])->whereNumber(['order', 'station'])
        ->middleware(['kitchen.permission:kitchen.recovery.request', 'throttle:kitchen-recovery'])->name('recovery.store');
    Route::get('/recovery/attempts/{attempt}', [$rc, 'attempt'])->whereNumber('attempt')->middleware($rv)->name('recovery.attempt');
    Route::get('/recovery/attempts/{attempt}/document', [$rc, 'document'])->whereNumber('attempt')->middleware($rv)->name('recovery.document');
    Route::post('/recovery/attempts/{attempt}/{action}', [$rc, 'act'])->whereNumber('attempt')->where('action', '[a-z_]+')
        ->middleware([$rv, 'throttle:kitchen-recovery'])->name('recovery.act');

    // Phase 6C.2 (docs/kitchen-operations/phase6c2-implementation.md): Kitchen Analytics dashboard. Read-only, application
    // database only; the station scope and the section permissions are enforced again in the controller.
    Route::get('/analytics', [\App\Http\Controllers\Kitchen\AnalyticsController::class, 'index'])
        ->middleware(['kitchen.permission:kitchen.analytics.view', 'throttle:kitchen-analytics'])->name('analytics');
    Route::get('/analytics/earlier', [\App\Http\Controllers\Kitchen\AnalyticsController::class, 'earlier'])
        ->middleware(['kitchen.permission:kitchen.analytics.view', 'throttle:kitchen-analytics'])->name('analytics.earlier');

    // Phase 6C.3 (docs/kitchen-operations/phase6c3-implementation.md): Kitchen Reports. Read-only, application database
    // only; every report's own permission, the station scope and the restricted details are enforced in the controller.
    Route::get('/reports', [\App\Http\Controllers\Kitchen\ReportController::class, 'index'])
        ->middleware(['kitchen.permission:kitchen.analytics.view', 'throttle:kitchen-analytics'])->name('reports');
    // Phase 6C.4 (docs/kitchen-operations/phase6c4-implementation.md): XLSX exports. Every permission, the station scope
    // and the report's own access are checked in the controller (so refused requests are audited too).
    Route::get('/reports/journey/{bill}/export', [\App\Http\Controllers\Kitchen\ReportExportController::class, 'bill'])->whereNumber('bill')
        ->middleware(['throttle:kitchen-export'])->name('reports.journey.export');
    Route::get('/reports/{report}/export', [\App\Http\Controllers\Kitchen\ReportExportController::class, 'report'])->where('report', '[a-z-]+')
        ->middleware(['throttle:kitchen-export'])->name('reports.export');
    Route::get('/reports/journey/{bill}', [\App\Http\Controllers\Kitchen\ReportController::class, 'journey'])->whereNumber('bill')
        ->middleware(['kitchen.permission:kitchen.analytics.view', 'throttle:kitchen-analytics'])->name('reports.journey');
    Route::get('/reports/{report}', [\App\Http\Controllers\Kitchen\ReportController::class, 'show'])->where('report', '[a-z-]+')
        ->middleware(['kitchen.permission:kitchen.analytics.view', 'throttle:kitchen-analytics'])->name('reports.show');
});
