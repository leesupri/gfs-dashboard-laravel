<?php

namespace App\Services\Kitchen\Analytics;

use App\Services\Kitchen\Support\KitchenSchema;
use Illuminate\Support\Carbon;

/**
 * The dashboard's selection, read from the query string and validated server-side (Phase 6C.2). Dates are
 * Asia/Jakarta calendar dates; a range is at most MAX_DAYS days and never in the future. The business-date basis is
 * offered only when the business date is recorded (KitchenSchema::hasBusinessDate()): a missing business date is
 * never replaced by the send date. A selection with errors computes nothing.
 */
final class AnalyticsQuery
{
    public const MAX_DAYS = 31;

    public const PRESETS = [
        'today' => 'Today', 'yesterday' => 'Yesterday', 'last_7' => 'Last 7 days', 'last_14' => 'Last 14 days', 'last_30' => 'Last 30 days',
        'this_month' => 'This month', 'previous_month' => 'Previous month', 'custom' => 'Custom range',
    ];

    public const STATS = ['avg' => 'Average', 'median' => 'Median', 'p90' => 'P90', 'p95' => 'P95'];

    /** @param list<string> $errors */
    private function __construct(
        public readonly string $preset,
        public readonly string $from,
        public readonly string $to,
        public readonly string $basis,
        public readonly array $stations,
        public readonly AnalyticsFilter $filter,
        public readonly string $stat,
        public readonly array $errors,
    ) {
    }

    /** @param array<string, mixed> $in the request's query parameters */
    public static function fromInput(array $in, ?string $today = null): self
    {
        $today ??= Carbon::now(AnalyticsWindow::TIMEZONE)->format('Y-m-d');
        $errors = [];
        $preset = is_string($in['preset'] ?? null) && isset(self::PRESETS[$in['preset']]) ? $in['preset'] : 'today';
        if ($preset === 'custom') {
            $from = self::date($in['from'] ?? null);
            $to = self::date($in['to'] ?? null);
            if ($from === null || $to === null) {
                $errors[] = 'Choose a start and an end date for the custom range.';
                $from ??= $today;
                $to ??= $today;
            } elseif ($from > $to) {
                $errors[] = 'The start date is after the end date.';
            } elseif ($to > $today) {
                $errors[] = 'The range cannot end in the future.';
            } elseif (self::days($from, $to) > self::MAX_DAYS) {
                $errors[] = 'A range can cover at most ' . self::MAX_DAYS . ' days (' . self::days($from, $to) . ' selected).';
            }
        } else {
            [$from, $to] = self::presetRange($preset, $today);
        }

        $basis = ($in['basis'] ?? '') === AnalyticsWindow::BUSINESS ? AnalyticsWindow::BUSINESS : AnalyticsWindow::COHORT;
        if ($basis === AnalyticsWindow::BUSINESS && ! KitchenSchema::hasBusinessDate()) {
            $errors[] = 'The Quinos business date is not recorded in this database yet (migration not applied): use the send date.';
        }

        $stations = array_values(array_unique(array_map('intval', array_filter(self::list($in['stations'] ?? []), fn ($v) => ctype_digit((string) $v)))));
        $modes = self::list($in['service_modes'] ?? []);
        $bad = array_diff($modes, AnalyticsFilter::SERVICE_MODES);
        if ($bad !== []) {
            $errors[] = 'Unknown service workflow.';
            $modes = array_values(array_intersect($modes, AnalyticsFilter::SERVICE_MODES));
        }
        $categories = array_values(array_unique(array_map('intval', array_filter(self::list($in['categories'] ?? []), fn ($v) => ctype_digit((string) $v)))));
        $filter = new AnalyticsFilter(
            orderTypes: self::list($in['order_types'] ?? []) ?: null,
            serviceModes: $modes ?: null,
            // P8: a value that is not a genuine department (a transfer remark, with an employee's name) is dropped, never echoed
            departments: array_values(array_filter(self::list($in['departments'] ?? []), fn ($d) => \App\Services\Kitchen\Privacy\QuinosText::genuineDepartment($d) !== null)) ?: null,
            categories: $categories ?: null,
        );
        $stat = is_string($in['stat'] ?? null) && isset(self::STATS[$in['stat']]) ? $in['stat'] : 'median';

        return new self($preset, $from, $to, $basis, $stations, $filter, $stat, $errors);
    }

    /** @return array{0: string, 1: string} */
    public static function presetRange(string $preset, string $today): array
    {
        $t = Carbon::parse($today, AnalyticsWindow::TIMEZONE);
        $back = fn (int $n) => [$t->copy()->subDays($n - 1)->format('Y-m-d'), $today];

        return match ($preset) {
            'yesterday' => [$t->copy()->subDay()->format('Y-m-d'), $t->copy()->subDay()->format('Y-m-d')],
            'last_7' => $back(7),
            'last_14' => $back(14),
            'last_30' => $back(30),
            'this_month' => [$t->copy()->startOfMonth()->format('Y-m-d'), $today],
            'previous_month' => [$t->copy()->startOfMonth()->subMonth()->format('Y-m-d'), $t->copy()->startOfMonth()->subDay()->format('Y-m-d')],
            default => [$today, $today],
        };
    }

    public function valid(): bool
    {
        return $this->errors === [];
    }

    public function dayCount(): int
    {
        return self::days($this->from, $this->to);
    }

    public function window(?string $asOf = null): AnalyticsWindow
    {
        return AnalyticsWindow::operationalDays($this->from, $this->to, $this->basis, $asOf);
    }

    /** The query string that reproduces this selection (for links, the refresh button and the remembered selection). */
    public function toQuery(): array
    {
        $q = ['preset' => $this->preset, 'basis' => $this->basis, 'stat' => $this->stat];
        if ($this->preset === 'custom') {
            $q += ['from' => $this->from, 'to' => $this->to];
        }
        foreach (['stations' => $this->stations, 'order_types' => $this->filter->orderTypes, 'service_modes' => $this->filter->serviceModes,
            'departments' => $this->filter->departments, 'categories' => $this->filter->categories] as $k => $v) {
            if ($v) {
                $q[$k] = array_values($v);
            }
        }

        return $q;
    }

    private static function days(string $from, string $to): int
    {
        return (int) Carbon::parse($from, AnalyticsWindow::TIMEZONE)->diffInDays(Carbon::parse($to, AnalyticsWindow::TIMEZONE)) + 1;
    }

    private static function date(mixed $v): ?string
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $v));

        return checkdate($m, $d, $y) ? $v : null;
    }

    /** @return list<string> */
    private static function list(mixed $v): array
    {
        $v = is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v]);
        $out = [];
        foreach ($v as $x) {
            if (is_scalar($x) && trim((string) $x) !== '' && mb_strlen((string) $x) <= 120) {
                $out[] = trim((string) $x);
            }
        }

        return array_values(array_unique($out));
    }
}
