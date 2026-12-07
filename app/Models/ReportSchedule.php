<?php

namespace App\Models;

use App\Services\ReportMailer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One scheduled report email: who gets which reports, how often, for which period.
 */
class ReportSchedule extends Model
{
    public const FREQUENCIES = [
        'daily'   => 'Every day',
        'weekly'  => 'Every week',
        'monthly' => 'Every month',
    ];

    public const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    protected $fillable = [
        'name', 'enabled', 'reports', 'recipients', 'frequency', 'day',
        'send_time', 'period', 'note', 'last_sent_on', 'last_result',
    ];

    protected $casts = [
        'enabled'      => 'boolean',
        'reports'      => 'array',
        'day'          => 'integer',
        'last_sent_on' => 'date',
    ];

    public function logs(): HasMany
    {
        return $this->hasMany(ReportEmailLog::class);
    }

    /** Report keys that still exist (a removed report is skipped, not an error). */
    public function reportKeys(): array
    {
        return array_values(array_intersect($this->reports ?? [], array_keys(ReportMailer::REPORTS)));
    }

    public function recipientList(): array
    {
        return ReportMailer::parseRecipients($this->recipients)[0];
    }

    /** Should it be sent at $now? Once per day, at/after send_time, on the right day. */
    public function isDue(?Carbon $now = null): bool
    {
        $now = $now ?? now();

        if (!$this->enabled || $now->format('H:i') < $this->send_time) {
            return false;
        }
        if ($this->last_sent_on && $this->last_sent_on->isSameDay($now)) {
            return false;
        }

        return match ($this->frequency) {
            'weekly'  => $now->dayOfWeekIso === (int) $this->day,
            'monthly' => $now->day === (int) $this->day,
            default   => true,
        };
    }

    /** [from, to] covered by the email if sent on $today. */
    public function range(?Carbon $today = null): array
    {
        [$from, $to] = ReportMailer::periodRange($this->period, $today);

        return [$from->copy()->startOfDay(), $to->copy()->endOfDay()];
    }

    /** e.g. "Every Monday at 07:00" */
    public function whenLabel(): string
    {
        return match ($this->frequency) {
            'weekly'  => 'Every ' . (self::WEEKDAYS[$this->day] ?? '?'),
            'monthly' => 'Monthly on day ' . $this->day,
            default   => 'Every day',
        } . ' at ' . $this->send_time;
    }
}
