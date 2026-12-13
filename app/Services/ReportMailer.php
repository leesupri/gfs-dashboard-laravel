<?php

namespace App\Services;

use App\Http\Controllers\CashierShiftController;
use App\Http\Controllers\DailyCategoryController;
use App\Http\Controllers\DailyHourController;
use App\Http\Controllers\DailyItemCountController;
use App\Http\Controllers\ItemSalesController;
use App\Http\Controllers\MarketListController;
use App\Http\Controllers\NoSalesController;
use App\Http\Controllers\NoSalesReceiptDetailController;
use App\Http\Controllers\OpeningDayController;
use App\Http\Controllers\PhysicalStockCountSummaryController;
use App\Http\Controllers\ProductionSummaryController;
use App\Http\Controllers\PurchaseDetailController;
use App\Http\Controllers\PurchaseDetailPartnerController;
use App\Http\Controllers\PurchaseSummaryController;
use App\Http\Controllers\Reports\ItemEngineeringController;
use App\Http\Controllers\Reports\RecipeBoardController;
use App\Http\Controllers\Reports\RecipeReportController;
use App\Http\Controllers\Reports\SalesConsumptionDetailInvoiceController;
use App\Http\Controllers\Reports\SalesConsumptionWarehouseController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SummarySalesController;
use App\Http\Controllers\TransferDetailController;
use App\Http\Controllers\VoidReportController;
use App\Http\Controllers\WasteSummaryController;
use App\Mail\ReportExportMail;
use App\Mail\Transport\DeliveryOutcomeUnknown;
use App\Mail\Transport\PermanentDeliveryFailure;
use App\Mail\Transport\RetryAfterHint;
use App\Models\ReportEmailLog;
use App\Models\ReportSchedule;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds report export files (the same file the "Export" button downloads)
 * and emails them as attachments.
 */
class ReportMailer
{
    /**
     * Every report that has an export.
     * key => group (for the pickers), label, permission needed to view it, export controller action,
     *        and whether the export uses the start/end date range.
     * Optional: 'query' = fixed query params the export needs (pages exported via ?export=csv);
     *           'optionalDates' = undated by default, but the report page's own
     *           start/end filter (passed in $params) is kept when given.
     *
     * When a new report gets an "Export Excel" button, add it here and put
     * <x-email-report-button report="key" /> next to that button.
     */
    public const REPORTS = [
        // Sales
        'summarySales'              => ['group' => 'Sales', 'label' => 'Summary Sales',        'permission' => 'summarySales.index',           'action' => [SummarySalesController::class, 'exportCsv'], 'dated' => true],
        'sales'                     => ['group' => 'Sales', 'label' => 'Sales',                'permission' => 'sales.index',                  'action' => [SalesController::class, 'export'],           'dated' => true],
        'itemSales'                 => ['group' => 'Sales', 'label' => 'Item Sales',           'permission' => 'itemSales.index',              'action' => [ItemSalesController::class, 'exportCsv'],    'dated' => true],
        'noSales'                   => ['group' => 'Sales', 'label' => 'No Sales',             'permission' => 'noSales.index',                'action' => [NoSalesController::class, 'export'],         'dated' => true],
        'noSalesReceiptDetail'      => ['group' => 'Sales', 'label' => 'No Sales Receipt',     'permission' => 'reports.noSalesReceiptDetail', 'action' => [NoSalesReceiptDetailController::class, 'index'], 'dated' => true, 'query' => ['export' => 'csv']],
        'cashierShift'              => ['group' => 'Sales', 'label' => 'Cashier Shift',        'permission' => 'reports.cashierShift',         'action' => [CashierShiftController::class, 'index'],     'dated' => true, 'query' => ['export' => 'csv']],
        'openingDay'                => ['group' => 'Sales', 'label' => 'Opening Day',          'permission' => 'reports.openingDay',           'action' => [OpeningDayController::class, 'index'],       'dated' => true, 'query' => ['export' => 'csv']],

        // Void
        'voidItem'                  => ['group' => 'Void', 'label' => 'Void Item',             'permission' => 'reports.void',                 'action' => [VoidReportController::class, 'index'],           'dated' => true, 'query' => ['export' => 'csv']],
        'voidCheck'                 => ['group' => 'Void', 'label' => 'Void Check',            'permission' => 'reports.voidCheck',            'action' => [VoidReportController::class, 'voidCheck'],       'dated' => true, 'query' => ['export' => 'csv']],
        'voidCheckDetail'           => ['group' => 'Void', 'label' => 'Void Check Detail',     'permission' => 'reports.voidCheckDetail',      'action' => [VoidReportController::class, 'voidCheckDetail'], 'dated' => true, 'query' => ['export' => 'csv']],
        'voidPayment'               => ['group' => 'Void', 'label' => 'Void Payment',          'permission' => 'reports.voidPayment',          'action' => [VoidReportController::class, 'voidPayment'],     'dated' => true, 'query' => ['export' => 'csv']],
        'preOrderVoid'              => ['group' => 'Void', 'label' => 'Pre Order Void',        'permission' => 'reports.preOrderVoid',         'action' => [VoidReportController::class, 'preOrderVoid'],    'dated' => true, 'query' => ['export' => 'csv']],

        // Daily
        'dailyCategory'             => ['group' => 'Daily', 'label' => 'Daily Category',       'permission' => 'reports.dailyCategory',        'action' => [DailyCategoryController::class, 'index'],    'dated' => true, 'query' => ['export' => 'csv']],
        'dailyHour'                 => ['group' => 'Daily', 'label' => 'Daily Hour Sales',     'permission' => 'reports.dailyHour',            'action' => [DailyHourController::class, 'index'],        'dated' => true, 'query' => ['export' => 'csv']],
        'dailyItemCount'            => ['group' => 'Daily', 'label' => 'Daily Item Count',     'permission' => 'reports.dailyItemCount',       'action' => [DailyItemCountController::class, 'index'],   'dated' => true, 'query' => ['export' => 'csv']],

        // Purchasing & Inventory
        'purchaseSummary'           => ['group' => 'Purchasing & Inventory', 'label' => 'Purchase Summary',           'permission' => 'reports.purchaseSummary',           'action' => [PurchaseSummaryController::class, 'index'],           'dated' => true, 'query' => ['export' => 'csv']],
        'purchaseDetail'            => ['group' => 'Purchasing & Inventory', 'label' => 'Purchase Detail',            'permission' => 'reports.purchaseDetail',            'action' => [PurchaseDetailController::class, 'index'],            'dated' => true, 'query' => ['export' => 'csv']],
        'purchaseDetailPartner'     => ['group' => 'Purchasing & Inventory', 'label' => 'Purchase by Partner',        'permission' => 'reports.purchaseDetailPartner',     'action' => [PurchaseDetailPartnerController::class, 'index'],     'dated' => true, 'query' => ['export' => 'csv']],
        'consumptionWarehouse'      => ['group' => 'Purchasing & Inventory', 'label' => 'Consumption Warehouse',      'permission' => 'reports.consumptionWarehouse',      'action' => [SalesConsumptionWarehouseController::class, 'export'], 'dated' => true],
        'consumptionDetailInvoice'  => ['group' => 'Purchasing & Inventory', 'label' => 'Consumption Detail Invoice', 'permission' => 'reports.consumptionDetailInvoice',  'action' => [SalesConsumptionDetailInvoiceController::class, 'export'], 'dated' => true],
        'transferDetail'            => ['group' => 'Purchasing & Inventory', 'label' => 'Transfer Detail',            'permission' => 'reports.transferDetail',            'action' => [TransferDetailController::class, 'index'],            'dated' => true, 'query' => ['export' => 'csv']],
        'physicalStockCountSummary' => ['group' => 'Purchasing & Inventory', 'label' => 'Physical Stock Count',       'permission' => 'reports.physicalStockCountSummary', 'action' => [PhysicalStockCountSummaryController::class, 'index'], 'dated' => true, 'query' => ['export' => 'csv']],
        'wasteSummary'              => ['group' => 'Purchasing & Inventory', 'label' => 'Waste Summary',              'permission' => 'reports.wasteSummary',              'action' => [WasteSummaryController::class, 'index'],              'dated' => true, 'query' => ['export' => 'csv']],

        // Production & Menu
        'productionSummary'         => ['group' => 'Production & Menu', 'label' => 'Production Summary', 'permission' => 'reports.productionSummary', 'action' => [ProductionSummaryController::class, 'index'], 'dated' => true,  'query' => ['export' => 'csv']],
        'marketList'                => ['group' => 'Production & Menu', 'label' => 'Market List',        'permission' => 'reports.marketList',        'action' => [MarketListController::class, 'marketList'],  'dated' => false, 'query' => ['export' => 'csv'], 'optionalDates' => true],
        'recipe'                    => ['group' => 'Production & Menu', 'label' => 'Recipes Report',     'permission' => 'reports.recipe',            'action' => [RecipeReportController::class, 'export'],     'dated' => false],
        'recipeBoard'               => ['group' => 'Production & Menu', 'label' => 'Recipes Board',      'permission' => 'reports.recipe-board',      'action' => [RecipeBoardController::class, 'export'],      'dated' => false],
        'itemEngineering'           => ['group' => 'Production & Menu', 'label' => 'Item Engineering',   'permission' => 'reports.itemEngineering',   'action' => [ItemEngineeringController::class, 'export'],  'dated' => false, 'optionalDates' => true],
    ];

    public const PERIODS = [
        'yesterday'  => 'Yesterday',
        'last7'      => 'Last 7 days (to yesterday)',
        'last_week'  => 'Last week (Mon – Sun)',
        'mtd'        => 'Month to date (to yesterday)',
        'last_month' => 'Last month',
    ];

    /** Report keys the given staff user is allowed to email. */
    public static function allowedFor($staffUser): array
    {
        return array_keys(array_filter(
            self::REPORTS,
            fn ($r) => $staffUser && $staffUser->hasAccess($r['permission'])
        ));
    }

    /** [from, to] for a scheduled period, relative to $today. */
    public static function periodRange(string $period, ?Carbon $today = null): array
    {
        $today     = ($today ?? now())->copy()->startOfDay();
        $yesterday = $today->copy()->subDay();

        return match ($period) {
            'last7'      => [$yesterday->copy()->subDays(6), $yesterday],
            'last_week'  => [$today->copy()->subWeek()->startOfWeek(Carbon::MONDAY), $today->copy()->subWeek()->endOfWeek(Carbon::SUNDAY)->startOfDay()],
            'mtd'        => [$yesterday->copy()->startOfMonth(), $yesterday],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            default      => [$yesterday, $yesterday],
        };
    }

    /** Parse "a@x.com, b@y.com; c@z.com" into a unique list (invalid entries returned separately). */
    public static function parseRecipients(?string $raw): array
    {
        $all = collect(preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($e) => strtolower(trim($e)))
            ->unique()
            ->values();

        return [
            $all->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->values()->all(),
            $all->reject(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->values()->all(),
        ];
    }

    /**
     * Run a report's export and return the file.
     *
     * @param  array  $params  extra query params (page filters). Dated reports get start/end from
     *                         $from/$to; undated reports get none, unless 'optionalDates' and given in $params.
     * @return array{name:string, data:string, mime:string}
     */
    public function build(string $key, Carbon $from, Carbon $to, array $params = []): array
    {
        $report = self::REPORTS[$key] ?? throw new \InvalidArgumentException("Unknown report [$key].");

        $params = collect($params)->except(['export', 'page']);
        if ($report['dated']) {
            $params = $params->merge(['start' => $from->toDateString(), 'end' => $to->toDateString()]);
        } elseif (empty($report['optionalDates'])) {
            $params = $params->except(['start', 'end']);
        }
        $query = $params->merge($report['query'] ?? [])->all();

        [$class, $method] = $report['action'];
        $request  = Request::create('/report-email/' . $key, 'GET', $query);
        // Through the container, like the router: exports whose action also takes services
        // (e.g. index(Request, ReportCacheManager) on the daily reports) get them injected.
        $response = app()->call([app($class), $method], ['request' => $request]);

        if (!$response instanceof Response || $response->getStatusCode() >= 400) {
            throw new \RuntimeException("Export for {$report['label']} failed.");
        }

        ob_start();
        try {
            $response->sendContent();
        } finally {
            $data = ob_get_clean();
        }

        $name = $this->filenameFrom($response, $key, $from, $to);
        $mime = $response->headers->get('Content-Type');
        if (!$mime || str_starts_with($mime, 'application/octet-stream')) {
            $mime = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
                'csv'   => 'text/csv',
                'xlsx'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                default => 'application/octet-stream',
            };
        }

        return ['name' => $name, 'data' => $data, 'mime' => $mime];
    }

    /**
     * Build the selected reports and email them.
     *
     * "sent" = the mail service ACCEPTED the message (SMTP server, or Microsoft Graph HTTP 202), not that it
     * reached the inbox. "unknown" = the outcome is unknown (e.g. a Graph time-out after sending: it may have
     * been accepted); it is logged as such and never resent automatically. "permanent" lists the failed
     * recipients whose failure will repeat unchanged (message too large, sender or permission refused).
     *
     * @return array{sent: string[], failed: array<string,string>, unknown: array<string,string>, permanent: string[]}
     */
    public function send(
        array $keys,
        Carbon $from,
        Carbon $to,
        array $recipients,
        ?string $note = null,
        array $params = [],
        ?string $sentBy = null,
        ?string $title = null,
        ?ReportSchedule $schedule = null,
    ): array {
        // Large exports (e.g. a month of Consumption Detail Invoice) take ~30s each.
        @set_time_limit(300);

        $labels = array_map(fn ($k) => self::REPORTS[$k]['label'] ?? $k, $keys);
        $dated  = collect($keys)->contains(fn ($k) => self::REPORTS[$k]['dated'] ?? false);
        $log    = [
            'report_schedule_id' => $schedule?->id,
            'source'             => $schedule ? 'schedule' : 'manual',
            'schedule_name'      => $schedule?->name,
            'sent_by'            => $sentBy,
            'reports'            => $labels,
            'period_from'        => $dated ? $from->toDateString() : null,
            'period_to'          => $dated ? $to->toDateString() : null,
        ];

        try {
            $files = [];
            foreach ($keys as $key) {
                $files[] = $this->build($key, $from, $to, $params);
            }
        } catch (\Throwable $e) {
            foreach ($recipients as $email) {
                $this->log($log + ['recipient' => $email, 'status' => 'failed', 'error' => 'Could not create report: ' . $e->getMessage()]);
            }
            throw $e;
        }

        $attachments = array_map(fn ($f) => ['name' => $f['name'], 'size' => strlen($f['data'])], $files);

        $result = ['sent' => [], 'failed' => [], 'unknown' => [], 'permanent' => [], 'retry_after' => []];
        foreach ($recipients as $email) {
            $mail = new ReportExportMail(
                labels:     $labels,
                files:      $files,
                periodFrom: $dated ? $from : null,
                periodTo:   $dated ? $to : null,
                note:       $note,
                sentBy:     $sentBy,
                title:      $title,
            );
            $entry = $log + ['recipient' => $email, 'subject' => $mail->envelope()->subject, 'attachments' => $attachments];

            try {
                Mail::to($email)->send($mail);
                $result['sent'][] = $email;
                $this->log($entry + ['status' => 'sent']);
            } catch (\Throwable $e) {
                $unknown = $e instanceof DeliveryOutcomeUnknown;
                Log::error($unknown ? 'Report email outcome unknown' : 'Report email failed', ['to' => $email, 'reports' => $keys, 'error' => $e->getMessage()]);
                $result[$unknown ? 'unknown' : 'failed'][$email] = $e->getMessage();
                if ($e instanceof PermanentDeliveryFailure) {
                    $result['permanent'][] = $email;
                } elseif ($e instanceof RetryAfterHint && $e->retryAfterSeconds() !== null) {
                    $result['retry_after'][$email] = $e->retryAfterSeconds();
                }
                $this->log($entry + ['status' => $unknown ? 'unknown' : 'failed', 'error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    /** History row; never lets a logging problem stop the email itself. */
    private function log(array $row): void
    {
        try {
            ReportEmailLog::create($row);
        } catch (\Throwable $e) {
            Log::warning('Could not write report email log', ['error' => $e->getMessage()]);
        }
    }

    private function filenameFrom(Response $response, string $key, Carbon $from, Carbon $to): string
    {
        $disposition = (string) $response->headers->get('Content-Disposition');
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', $disposition, $m)) {
            return rawurldecode($m[1]);
        }

        return $key . '_' . $from->format('Ymd') . '_' . $to->format('Ymd') . '.xlsx';
    }
}
