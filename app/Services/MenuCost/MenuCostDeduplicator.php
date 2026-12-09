<?php

namespace App\Services\MenuCost;

use App\Models\MenuCostAlertEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Duplicate prevention for AUTOMATIC alerts.
 *
 * Fingerprint = item + reason + the threshold that applied + severity + price level + cost basis.
 * A new fingerprint (threshold crossed, severity up, different reason) is always new. For a known
 * fingerprint a new alert is allowed only when:
 *   - the issue had cleared and has now reappeared, or
 *   - the cost moved by at least significant_change_pct since the last alert AND the
 *     notification cooldown has passed.
 * Every claim is a single conditional INSERT / UPDATE on a unique fingerprint, so two scheduler
 * runs at the same time can never both claim the same event.
 */
class MenuCostDeduplicator
{
    public function __construct(private MenuCostSettings $settings)
    {
    }

    public static function fingerprint(int $itemId, string $reason, float $threshold, string $severity, int $priceLevel, string $basis): string
    {
        return sha1(implode('|', [$itemId, $reason, number_format($threshold, 2, '.', ''), $severity, $priceLevel, $basis]));
    }

    /** Try to claim an event. True = this caller may alert it; false = duplicate or claimed elsewhere. */
    public function claim(string $fingerprint, int $itemId, string $reason, string $severity, float $cost): bool
    {
        $db = DB::connection('mysql');
        $now = now();

        $event = MenuCostAlertEvent::where('fingerprint', $fingerprint)->first();
        if (!$event) {
            try {
                return $db->table('menu_cost_alert_events')->insertOrIgnore([
                    'fingerprint' => $fingerprint, 'item_id' => $itemId, 'reason' => $reason, 'severity' => $severity,
                    'cost' => round($cost, 4), 'last_notified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]) === 1;
            } catch (QueryException) {
                return false;
            }
        }

        // Reappeared after it had cleared.
        if ($event->cleared_at !== null) {
            return $db->table('menu_cost_alert_events')->where('id', $event->id)->whereNotNull('cleared_at')
                ->update(['cleared_at' => null, 'cost' => round($cost, 4), 'last_notified_at' => $now, 'updated_at' => $now]) === 1;
        }

        // Unchanged issue: never repeated. Changed significantly: once per cooldown.
        $previous = (float) $event->cost;
        $changed = $previous > 0
            ? abs($cost - $previous) / $previous * 100 >= (float) $this->settings->get('significant_change_pct')
            : $cost > 0;
        $cooled = $event->last_notified_at === null
            || $event->last_notified_at->lte($now->copy()->subHours((int) $this->settings->get('cooldown_hours')));
        if (!$changed || !$cooled) {
            return false;
        }

        return $db->table('menu_cost_alert_events')->where('id', $event->id)
            ->where('last_notified_at', $event->getRawOriginal('last_notified_at'))
            ->update(['cost' => round($cost, 4), 'last_notified_at' => $now, 'updated_at' => $now]) === 1;
    }

    /** Link claimed fingerprints to the alert that reported them. */
    public function attach(array $fingerprints, int $alertId): void
    {
        if ($fingerprints) {
            MenuCostAlertEvent::whereIn('fingerprint', $fingerprints)->update(['last_alert_id' => $alertId]);
        }
    }

    /**
     * Mark known issues of the evaluated items that were not seen in this run as cleared, so they
     * alert again if they reappear. @param array<int> $evaluatedItemIds items with a complete calculation
     */
    public function clearMissing(array $evaluatedItemIds, array $seenFingerprints): int
    {
        $cleared = 0;
        foreach (array_chunk($evaluatedItemIds, 500) as $ids) {
            $cleared += MenuCostAlertEvent::whereIn('item_id', $ids)->whereNull('cleared_at')
                ->when($seenFingerprints, fn ($q) => $q->whereNotIn('fingerprint', $seenFingerprints))
                ->update(['cleared_at' => now()]);
        }

        return $cleared;
    }
}
