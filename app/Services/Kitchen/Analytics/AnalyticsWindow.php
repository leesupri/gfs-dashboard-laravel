<?php

namespace App\Services\Kitchen\Analytics;

use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The reporting period of a kitchen analytics calculation (analytics-architecture.md, section 4).
 *
 * All dates are Asia/Jakarta calendar dates. A window covers whole operational days: from $firstDate at the day start
 * up to (not including) the day after $lastDate at the day start. The day start is 00:00 unless a later calculation
 * is given another one explicitly; no business day cut-off is assumed (it is a business decision, not recorded).
 *
 * Three bases, never mixed in one figure:
 *  - cohort (send)      the sends whose Quinos send time (kitchen_source_orders.source_created_at) falls in the window;
 *                       everything that happens to them afterwards belongs to that cohort, even on a later day (an
 *                       order sent at 23:50 and served at 00:20 is a send-date-D order);
 *  - business           the sends whose bill AT SEND carries a Quinos business date (tbl_sales.date, as the portal's
 *                       sales reports read it) in the window, as recorded at asOf; a send whose bill has no recorded
 *                       business date is never placed on a date (counted and disclosed instead). The day start does
 *                       not apply: the date is Quinos's own;
 *  - activity           each event counted on its own timestamp (an acknowledgement, a readiness, a collection, a
 *                       service), whichever day the order was sent.
 *
 * A day start other than 00:00 makes a PORTAL OPERATIONAL DAY (for example 04:00 to 04:00), labelled as such and never
 * presented as the Quinos business date. The configured default (kitchen.analytics.operational_day_starts_at) is 00:00.
 *
 * $asOf freezes "now": outstanding work is judged at that moment, and nothing recorded after it is used.
 */
final class AnalyticsWindow
{
    public const TIMEZONE = 'Asia/Jakarta';

    public const COHORT = 'cohort';

    public const ACTIVITY = 'activity';

    public const BUSINESS = 'business';

    private function __construct(
        public readonly Carbon $from,
        public readonly Carbon $to,
        public readonly string $basis,
        public readonly Carbon $asOf,
        public readonly string $firstDate,
        public readonly string $lastDate,
        public readonly string $dayStartsAt,
    ) {
    }

    /** Whole days $firstDate..$lastDate (inclusive, Y-m-d, Asia/Jakarta). */
    public static function days(string $firstDate, string $lastDate, string $basis = self::COHORT, ?string $asOf = null, string $dayStartsAt = '00:00'): self
    {
        if (! in_array($basis, [self::COHORT, self::ACTIVITY, self::BUSINESS], true)) {
            throw new InvalidArgumentException("Unknown basis {$basis}.");
        }
        if ($basis === self::BUSINESS && $dayStartsAt !== '00:00') {
            throw new InvalidArgumentException('A business-date window uses the Quinos business date as recorded: no day start applies.');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $firstDate) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $lastDate) || $lastDate < $firstDate) {
            throw new InvalidArgumentException('A window needs two dates, the first not after the last.');
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $dayStartsAt)) {
            throw new InvalidArgumentException('The day start is HH:MM.');
        }
        $from = Carbon::parse("{$firstDate} {$dayStartsAt}:00", self::TIMEZONE);
        $to = Carbon::parse("{$lastDate} {$dayStartsAt}:00", self::TIMEZONE)->addDay();
        $now = $asOf !== null ? Carbon::parse($asOf, self::TIMEZONE) : Carbon::now(self::TIMEZONE);

        return new self($from, $to, $basis, $now, $firstDate, $lastDate, $dayStartsAt);
    }

    /** Whole days with the CONFIGURED operational day start (kitchen.analytics.operational_day_starts_at; 00:00 unless changed). */
    public static function operationalDays(string $firstDate, string $lastDate, string $basis = self::COHORT, ?string $asOf = null): self
    {
        $start = $basis === self::BUSINESS ? '00:00' : (string) config('kitchen.analytics.operational_day_starts_at', '00:00');

        return self::days($firstDate, $lastDate, $basis, $asOf, $start);
    }

    /** What a "day" means in this window, for every report heading and export (analytics-architecture.md, section 4). */
    public function dayDefinition(): string
    {
        return match (true) {
            $this->basis === self::BUSINESS => 'Quinos business date (tbl_sales.date of the bill at send, as recorded)',
            $this->dayStartsAt === '00:00' => 'calendar day (00:00-24:00 WIB)',
            default => "portal operational day ({$this->dayStartsAt}-{$this->dayStartsAt} WIB; portal-defined, not the Quinos business date)",
        };
    }

    /** Lower bound, inclusive, as stored (application timezone, Y-m-d H:i:s). */
    public function fromString(): string
    {
        return $this->from->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /** Upper bound, exclusive, as stored. */
    public function toString(): string
    {
        return $this->to->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    public function asOfString(): string
    {
        return $this->asOf->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    public function asOfTimestamp(): int
    {
        return $this->asOf->getTimestamp();
    }

    /** Is the stored timestamp inside the window? */
    public function contains(?string $at): bool
    {
        return $at !== null && $at >= $this->fromString() && $at < $this->toString();
    }

    /** The operational date (Y-m-d) of a stored timestamp: its Asia/Jakarta date, counted from the day start. */
    public function operationalDate(string $at): string
    {
        [$h, $m] = array_map('intval', explode(':', $this->dayStartsAt));

        return Carbon::parse($at, config('app.timezone'))->setTimezone(self::TIMEZONE)->subMinutes($h * 60 + $m)->format('Y-m-d');
    }

    /** Seconds of the window that have already happened at $asOf (0 for a window entirely in the future). */
    public function elapsedSeconds(): int
    {
        $end = min($this->to->getTimestamp(), $this->asOf->getTimestamp());

        return max(0, $end - $this->from->getTimestamp());
    }

    /** @return array<string, string> */
    public function describe(): array
    {
        return ['first_date' => $this->firstDate, 'last_date' => $this->lastDate, 'timezone' => self::TIMEZONE, 'day_starts_at' => $this->dayStartsAt,
            'basis' => $this->basis, 'from' => $this->fromString(), 'to_exclusive' => $this->toString(), 'as_of' => $this->asOfString(),
            'day_definition' => $this->dayDefinition()];
    }
}
