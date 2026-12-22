<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\ExceptionCase;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use Illuminate\Support\Carbon;

/**
 * Rolling grouping of station alerts under MONITOR_CAUSE (phase4-implementation.md, 1.2). Replaces the
 * fixed clock hour of Phase 3: an alert joins the group of another alert at the same station whose
 * time is within the window (default 15 minutes) of its own, so a burst at 11:58-12:03 is one group.
 * Keys are stable: an exception that exists keeps the key it was given.
 */
final class StationCause
{
    /** Codes whose probable common cause is the station (an unwatched or disconnected screen). */
    public const CODES = ['WF_ACK_OVERDUE', 'WF_PREP_OVERDUE', 'WF_CANCEL_NOTICE_UNACKNOWLEDGED'];

    /**
     * Set details.cause_key (and details.cluster_at) on each detection.
     *
     * @param array<string, array<string, mixed>> $detections fingerprint => detection with details.station_id and details.cluster_at
     */
    public static function assign(array &$detections, int $windowMinutes, string $since): void
    {
        if ($detections === []) {
            return;
        }
        $window = max(1, $windowMinutes) * 60;
        $existing = ExceptionCase::query()->whereIn('code', self::CODES)->whereNull('merged_into_id')
            ->where(fn ($q) => $q->where('last_observed_at', '>=', $since)->orWhereIn('status', ExceptionCatalogue::ACTIVE))
            ->get(['fingerprint', 'details']);
        $points = [];
        $keyOf = [];
        foreach ($existing as $ex) {
            $d = $ex->details ?? [];
            $key = $d['cause_key'] ?? null;
            $at = $d['cluster_at'] ?? $d['eligible_at'] ?? null;
            if ($key === null || ! isset($d['station_id'])) {
                continue;
            }
            $keyOf[$ex->fingerprint] = $key;
            if ($at !== null && str_starts_with($key, 'station_cause:')) {
                $points[(int) $d['station_id']][] = [Carbon::parse($at)->getTimestamp(), $key];
            }
        }
        $new = [];
        foreach ($detections as $fp => $d) {
            if (isset($keyOf[$fp])) {
                $detections[$fp]['details']['cause_key'] = $keyOf[$fp];
                continue;
            }
            $new[$fp] = Carbon::parse($d['details']['cluster_at'])->getTimestamp();
        }
        asort($new);
        foreach ($new as $fp => $t) {
            $sid = (int) $detections[$fp]['details']['station_id'];
            $best = null;
            foreach ($points[$sid] ?? [] as [$pt, $key]) {
                $gap = abs($pt - $t);
                if ($gap <= $window && ($best === null || $gap < $best[0])) {
                    $best = [$gap, $key];
                }
            }
            $key = $best[1] ?? ('station_cause:' . $sid . ':' . Carbon::createFromTimestamp($t, (string) config('app.timezone'))->format('YmdHis'));
            $detections[$fp]['details']['cause_key'] = $key;
            $points[$sid][] = [$t, $key];
        }
    }
}
