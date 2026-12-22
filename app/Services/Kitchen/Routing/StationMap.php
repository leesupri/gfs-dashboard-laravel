<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Portal printer → station assignments (station-routing.md, 4), from the application database.
 *
 *   applied   the assignments in force at a time (or now)
 *   proposed  what would be in force if the drafts of one station ($draftStationId, or every
 *             station) were applied now: its applied rows not marked for removal plus its draft rows;
 *             other stations as applied. Used for previews only; checks never use drafts.
 */
final class StationMap
{
    /** @var list<StationPrinter>|null */
    private ?array $rows = null;

    /** @var array<int, Station>|null */
    private ?array $stations = null;

    /** The Phase 2 migrations (2026_12_24_*) have been run. */
    public static function tablesReady(): bool
    {
        $schema = Schema::connection((string) config('kitchen.app_connection'));

        return $schema->hasTable('kitchen_stations') && $schema->hasColumn('kitchen_exception_findings', 'suggested_steps');
    }

    /** @return list<StationPrinter> */
    public function rows(): array
    {
        if ($this->rows === null) {
            $this->rows = StationPrinter::query()->whereIn('state', ['draft', 'applied', 'ended'])->orderBy('id')->get()->all();
        }

        return $this->rows;
    }

    /** @return array<int, Station> */
    public function stations(): array
    {
        if ($this->stations === null) {
            $this->stations = Station::query()->orderBy('sort_order')->orderBy('name')->get()->keyBy('id')->all();
        }

        return $this->stations;
    }

    public function hasAny(): bool
    {
        return array_filter($this->rows(), static fn ($r) => $r->state !== 'draft') !== [];
    }

    /**
     * @return array<int, list<array{station: Station, role: string, assignment: StationPrinter}>> keyed by Quinos printer id
     */
    public function mapping(?string $at = null, string $mode = 'applied', ?int $draftStationId = null): array
    {
        $at ??= Carbon::now()->format('Y-m-d H:i:s');
        $out = [];
        foreach ($this->rows() as $r) {
            $use = $mode === 'proposed' && ($draftStationId === null || (int) $r->station_id === $draftStationId)
                ? ($r->state === 'draft' || ($r->state === 'applied' && $r->valid_to === null && ! $r->end_pending))
                : $r->inForceAt($at);
            $station = $this->stations()[$r->station_id] ?? null;
            if ($use && $station !== null) {
                $out[(int) $r->quinos_printer_id][] = ['station' => $station, 'role' => $r->role, 'assignment' => $r];
            }
        }

        return $out;
    }

    /**
     * Stations for a printer at a time. When no assignment was in force then, the current one is
     * returned with basis current_mapping: the mapping was made after the send and is labelled so.
     *
     * @return array{entries: list<array{station: Station, role: string, assignment: StationPrinter}>, basis: string}
     */
    public function forPrinter(int $printerId, ?string $at): array
    {
        if ($at !== null) {
            $then = $this->mapping($at)[$printerId] ?? [];
            if ($then !== []) {
                return ['entries' => $then, 'basis' => 'in_force'];
            }
        }
        $now = $this->mapping()[$printerId] ?? [];

        return ['entries' => $now, 'basis' => $now === [] ? 'unmapped' : ($at === null ? 'in_force' : 'current_mapping')];
    }
}
