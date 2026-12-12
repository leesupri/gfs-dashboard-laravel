<?php

namespace App\Services\Reports\Production;

use App\Http\Middleware\RestrictTodayReport;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Filters shared by Production Summary, Production Card and Production Detail, read from the query string.
 * Unknown or malformed values are ignored, never passed to SQL. Every report is bounded by a date range of
 * at most MAX_DAYS days; a single production document (doc) can be opened from any date.
 *
 * Today's figures: staff with restrict_today_report may not see today until the day is closed
 * (RestrictTodayReport::isRestricted, the application's one rule for this). For them the range ends
 * yesterday AND $lockedFrom (today 00:00) bounds every query server-side, so a document ID, a drill-down
 * link, a manipulated URL or an export can never return a production dated today or later.
 *
 * Costs: unit costs, values and reconciliation are shown only to staff with COSTS_PERMISSION ($costs);
 * the production reports showed no costs before, so other staff keep the quantity-only view.
 */
final class ProductionFilters
{
    public const MAX_DAYS = 366;

    /** Production Detail and every production cost / value (never assigned automatically). */
    public const COSTS_PERMISSION = 'reports.productionDetail';

    public const QUALITY = ['' => 'All lines', 'any' => 'Any warning'] + ProductionLine::FLAGS;

    public const SHOW = ['all' => 'Output and ingredients', 'output' => 'Output only', 'ingredient' => 'Ingredients only'];

    public function __construct(
        public readonly string $start,
        public readonly string $end,
        public readonly ?int $doc = null,
        public readonly ?int $warehouseId = null,
        public readonly ?int $categoryId = null,
        public readonly ?int $departmentId = null,
        public readonly string $warehouseText = '',
        public readonly string $categoryText = '',
        public readonly string $q = '',
        public readonly string $product = '',
        public readonly string $type = '',
        public readonly string $quality = '',
        public readonly string $savedBy = '',
        public readonly string $show = 'all',
        public readonly string $view = 'grouped',
        public readonly ?string $notice = null,
        public readonly ?string $lockedFrom = null,
        public readonly bool $broadSearch = false,
        public readonly bool $costs = false,
    ) {
    }

    /** Today 00:00 when the signed-in staff member may not see today yet, else null. */
    public static function lockedFromForCurrentUser(): ?string
    {
        $staff = self::currentStaff();
        $today = now()->toDateString();

        return RestrictTodayReport::isRestricted($staff, $today, $today) ? $today . ' 00:00:00' : null;
    }

    /** May the signed-in staff member see production costs? (Console runs, e.g. scheduled e-mails: no.) */
    public static function costsForCurrentUser(): bool
    {
        $staff = self::currentStaff();

        return $staff !== null && $staff->hasAccess(self::COSTS_PERMISSION);
    }

    private static function currentStaff(): ?object
    {
        return app()->has('currentStaffUser') ? app('currentStaffUser') : null;
    }

    /**
     * @param int  $defaultDays  default range ending today: 1 = today only
     * @param bool $broadSearch  q also matches category, UOM and warehouse (Production Summary, as before)
     */
    public static function fromRequest(Request $request, int $defaultDays = 1, bool $broadSearch = false): self
    {
        $today = now()->toDateString();
        $start = self::date($request->query('start')) ?? now()->subDays(max(0, $defaultDays - 1))->toDateString();
        $end = self::date($request->query('end')) ?? $today;
        if ($end < $start) {
            [$start, $end] = [$end, $start];
        }
        $notice = null;
        $lockedFrom = self::lockedFromForCurrentUser();
        if ($lockedFrom !== null && $end >= $today) {
            $yesterday = now()->subDay()->toDateString();
            $end = $yesterday;
            $start = min($start, $yesterday);
            $notice = 'Today\'s production is not available until the day is closed, so the period ends yesterday.';
        }
        $limit = Carbon::parse($start)->addDays(self::MAX_DAYS - 1)->toDateString();
        if ($end > $limit) {
            $end = $limit;
            $notice = ($notice ? $notice . ' ' : '') . 'The date range was limited to ' . self::MAX_DAYS . ' days, ending ' . Carbon::parse($end)->format('d M Y')
                . '. Choose a later start date to see more recent production.';
        }

        $text = fn (string $key) => mb_substr(trim((string) $request->query($key, '')), 0, 100);
        $pick = fn (string $key, array $allowed, string $default) =>
            array_key_exists($v = (string) $request->query($key, ''), $allowed) ? $v : $default;

        return new self(
            start: $start,
            end: $end,
            doc: self::id($request->query('doc')),
            warehouseId: self::id($request->query('warehouse_id')),
            categoryId: self::id($request->query('category_id')),
            departmentId: self::id($request->query('department_id')),
            warehouseText: $text('warehouse'),
            categoryText: $text('category'),
            q: $text('q'),
            product: $text('product'),
            type: $pick('type', ['' => 1] + ProductionLine::TYPES, ''),
            quality: $pick('quality', self::QUALITY, ''),
            savedBy: $text('saved_by'),
            show: $pick('show', self::SHOW, 'all'),
            view: $pick('view', ['grouped' => 1, 'flat' => 1], 'grouped'),
            notice: $notice,
            lockedFrom: $lockedFrom,
            broadSearch: $broadSearch,
            costs: self::costsForCurrentUser(),
        );
    }

    /** The same filters for whole documents only (date, document, warehouse, saved by, today lock). */
    public function documentsOnly(): self
    {
        return new self(start: $this->start, end: $this->end, doc: $this->doc, warehouseId: $this->warehouseId,
            warehouseText: $this->warehouseText, savedBy: $this->savedBy, lockedFrom: $this->lockedFrom, costs: $this->costs);
    }

    public function from(): Carbon
    {
        return Carbon::parse($this->start)->startOfDay();
    }

    public function to(): Carbon
    {
        return Carbon::parse($this->end)->endOfDay();
    }

    /** Non-empty filters as query parameters, for pagination, exports and drill-down links. */
    public function query(array $merge = []): array
    {
        return array_filter([
            'start'         => $this->start,
            'end'           => $this->end,
            'doc'           => $this->doc,
            'warehouse_id'  => $this->warehouseId,
            'category_id'   => $this->categoryId,
            'department_id' => $this->departmentId,
            'warehouse'     => $this->warehouseText,
            'category'      => $this->categoryText,
            'q'             => $this->q,
            'product'       => $this->product,
            'type'          => $this->type,
            'quality'       => $this->quality,
            'saved_by'      => $this->savedBy,
            'show'          => $this->show === 'all' ? null : $this->show,
            'view'          => $this->view === 'grouped' ? null : $this->view,
        ], fn ($v) => $v !== null && $v !== '') + array_filter($merge, fn ($v) => $v !== null);
    }

    /** True when a filter narrows the lines below whole documents (so input and output no longer pair up). */
    public function narrowsLines(): bool
    {
        return $this->categoryId || $this->departmentId || $this->categoryText !== '' || $this->q !== ''
            || $this->product !== '' || $this->type !== '' || $this->quality !== '' || $this->show !== 'all';
    }

    private static function date(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        try {
            $d = Carbon::createFromFormat('!Y-m-d', $v);
        } catch (\Throwable) {
            return null;
        }

        return $d && $d->format('Y-m-d') === $v ? $v : null;
    }

    private static function id(mixed $v): ?int
    {
        return is_string($v) && ctype_digit($v) && strlen($v) <= 18 && (int) $v > 0 ? (int) $v : null;
    }
}
