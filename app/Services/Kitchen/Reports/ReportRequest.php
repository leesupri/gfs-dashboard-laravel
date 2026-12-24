<?php

namespace App\Services\Kitchen\Reports;

use App\Services\Kitchen\Analytics\AnalyticsQuery;

/**
 * One Kitchen Reports selection (Phase 6C.3, phase6c3-implementation.md, Part D), validated server-side.
 *
 * The period, date basis, stations and item filters are the Kitchen Analytics selection itself (AnalyticsQuery: at most
 * 31 Asia/Jakarta days, never in the future; send date or Quinos business date). The investigation filters narrow the
 * facts INSIDE the calculation (ReportContext::keep()), never the figures afterwards:
 *
 *  - bill, invoice, order, table           restricted details: honoured only with kitchen.analytics.details
 *                                          (ignored and reported otherwise, so they cannot be used to probe);
 *  - item (text), printer, terminal        any report viewer;
 *  - time_from / time_to (HH:MM)           the Quinos send time of day (WIB);
 *  - exception (reference)                 bills with that exception: needs kitchen.exceptions.view;
 *  - confidence                            the item's evidence: high, medium, low, unlinked;
 *  - coverage                              live (observed while monitoring) or historical (imported afterwards).
 *
 * A selection with errors calculates nothing.
 */
final class ReportRequest
{
    public const CONFIDENCE = ['high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'unlinked' => 'Not linked to a sale'];

    public const COVERAGE = ['live' => 'Live monitoring', 'historical' => 'Historical import'];

    public const PER_PAGE = [25, 50, 100];

    /** Filters that identify a bill, a table or a guest order (restricted details). */
    public const RESTRICTED = ['bill', 'invoice', 'order', 'table'];

    /** @param array<string, mixed> $filters  @param list<string> $errors  @param list<string> $ignored */
    private function __construct(
        public readonly AnalyticsQuery $query,
        public readonly array $filters,
        public readonly string $sort,
        public readonly string $dir,
        public readonly int $page,
        public readonly int $perPage,
        public readonly array $errors,
        public readonly array $ignored,
        public readonly bool $export = false,
    ) {
    }

    /**
     * Phase 6C.4: the same selection with every matching row on one page (the Excel export: all authorised rows, sorted
     * as on the page, never only the current page). Phase 6D: marked as an export, so a report keeps a large table's rows
     * on disk (RowSpool) and leaves out what the workbook does not hold (portal links).
     */
    public function forExport(): self
    {
        return new self($this->query, $this->filters, $this->sort, $this->dir, 1, PHP_INT_MAX, $this->errors, $this->ignored, true);
    }

    /** @param array<string, mixed> $in */
    public static function fromInput(array $in, bool $details, bool $exceptions, ?string $today = null): self
    {
        $query = AnalyticsQuery::fromInput($in, $today);
        $errors = [];
        $ignored = [];
        $f = [];
        foreach (['bill', 'invoice', 'printer'] as $k) {
            $v = self::scalar($in[$k] ?? null);
            if ($v === null) {
                continue;
            }
            if (! ctype_digit($v) || strlen($v) > 12) {
                $errors[] = ucfirst($k) . ' must be a number.';
                continue;
            }
            $f[$k] = (int) $v;
        }
        foreach (['order' => 40, 'table' => 60, 'item' => 80, 'terminal' => 60, 'exception' => 30] as $k => $max) {
            $v = self::scalar($in[$k] ?? null);
            if ($v === null) {
                continue;
            }
            if (mb_strlen($v) > $max) {
                $errors[] = ucfirst($k) . " is at most {$max} characters.";
                continue;
            }
            $f[$k] = $v;
        }
        foreach (['time_from', 'time_to'] as $k) {
            $v = self::scalar($in[$k] ?? null);
            if ($v === null) {
                continue;
            }
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                $errors[] = 'Times are HH:MM (24-hour, WIB).';
                continue;
            }
            $f[$k] = $v;
        }
        if (isset($f['time_from'], $f['time_to']) && $f['time_from'] > $f['time_to']) {
            $errors[] = 'The start time is after the end time (a range over midnight is two selections).';
        }
        foreach (['confidence' => self::CONFIDENCE, 'coverage' => self::COVERAGE] as $k => $allowed) {
            $v = self::scalar($in[$k] ?? null);
            if ($v === null) {
                continue;
            }
            if (! isset($allowed[$v])) {
                $errors[] = 'Unknown ' . $k . ' choice.';
                continue;
            }
            $f[$k] = $v;
        }
        if (! $details) {
            foreach (self::RESTRICTED as $k) {
                if (isset($f[$k])) {
                    unset($f[$k]);
                    $ignored[] = $k;
                }
            }
        }
        if (! $exceptions && isset($f['exception'])) {
            unset($f['exception']);
            $ignored[] = 'exception';
        }
        $sort = is_string($in['sort'] ?? null) && preg_match('/^[a-z0-9_]{1,40}$/', $in['sort']) ? $in['sort'] : '';
        $dir = ($in['dir'] ?? '') === 'asc' ? 'asc' : (($in['dir'] ?? '') === 'desc' ? 'desc' : '');
        $page = max(1, min(100000, (int) (is_scalar($in['page'] ?? null) ? $in['page'] : 1)));
        $per = (int) (is_scalar($in['per_page'] ?? null) ? $in['per_page'] : 25);

        return new self($query, $f, $sort, $dir, $page, in_array($per, self::PER_PAGE, true) ? $per : 25, [...$query->errors, ...$errors], $ignored);
    }

    public function valid(): bool
    {
        return $this->errors === [];
    }

    public function has(string $k): bool
    {
        return isset($this->filters[$k]);
    }

    /** Does a filter keep only some facts (so the whole-kitchen figures that describe no fact are not shown)? */
    public function restrictsFacts(): bool
    {
        return $this->filters !== [];
    }

    /** The query string reproducing this selection (period, filters; and the table state unless $table is false). */
    public function toQuery(bool $table = true, array $override = []): array
    {
        $q = $this->query->toQuery() + $this->filters;
        if ($table) {
            $q += array_filter(['sort' => $this->sort, 'dir' => $this->dir, 'per_page' => $this->perPage === 25 ? null : $this->perPage,
                'page' => $this->page > 1 ? $this->page : null]);
        }

        return array_filter(array_replace($q, $override), static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    private static function scalar(mixed $v): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }
}
