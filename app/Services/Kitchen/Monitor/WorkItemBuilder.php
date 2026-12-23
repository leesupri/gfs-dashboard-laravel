<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Routing\StationMap;
use App\Services\Kitchen\Routing\StationResolver;
use App\Services\Kitchen\Sync\KitchenSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Places each collected kitchen line at its portal station(s) as work items
 * (workflow-and-statuses.md; station-routing.md, 4; phase3-implementation.md, 2-4).
 * Reads and writes the application database only.
 *
 * Station: the station text is resolved with the configuration in force at send time
 * (StationResolver). A line goes to every station whose `prepare` or `expo` assignment was IN
 * FORCE when it was sent. Anything uncertain (ambiguous or unknown text, printers with no
 * station in force, a mapping applied only later) goes to the unassigned queue (station_key 0)
 * for a supervisor; nothing is guessed. A work item keeps its station: a later mapping change
 * does not move it (station-routing.md, 4).
 *
 * Display eligibility (portal clock): Quinos `display` = created + prepTime on the sending
 * terminal's clock. The delay (display - created) is clock-independent, so eligibility is the
 * time the portal first observed the line plus that delay: never earlier than the truth by more
 * than one collector interval, so "overdue" is never claimed too early.
 *  - observed          first seen while kitchen lines were monitored continuously;
 *  - scheduled         as observed, with a preparation delay (eligible later than sent);
 *  - outside_coverage  first seen in the first cycle of a coverage period (collector start or
 *                      after a gap), or late, with a send time more than the tolerance earlier:
 *                      it may have waited unseen, so no threshold is applied;
 *  - unavailable       no send time recorded.
 *
 * Negative kitchen lines (Quinos' void send) are evidence, never work (workflow-and-statuses.md, 4.2).
 *
 * Workflow mode (Phase 5A): an item placed at a station records the station's setting at creation
 * (preparation or acknowledgement only). A later change of the setting applies to new work only.
 * Unassigned items record none: no station's workflow applies to them.
 */
final class WorkItemBuilder
{
    private ConfigTimeline $timeline;
    private ?StationResolver $resolver = null;
    /** @var list<CoveragePeriod>|null */
    private ?array $periods = null;

    public function __construct(private readonly int $tolerance = 120)
    {
        $this->timeline = new ConfigTimeline();
    }

    public static function tablesReady(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_work_items') && StationMap::tablesReady();
    }

    /** Is there a collected line without work items yet? (two cheap MAX queries) */
    public static function behind(): bool
    {
        $done = (int) WorkItem::query()->max('source_line_id');

        return SourceLine::query()->where('id', '>', $done)->where(fn ($q) => $q->where('quantity_sent', '>', 0)->orWhereNull('quantity_sent'))->exists();
    }

    /**
     * Create work items for kitchen lines collected since the last run. Idempotent: the unique key
     * (source_line_id, station_key) makes a repeated or concurrent run insert nothing twice.
     *
     * @return array{lines: int, created: int, unassigned: int}
     */
    public function sync(string $now, int $limit = 2000): array
    {
        $from = (int) WorkItem::query()->max('source_line_id');
        $lines = SourceLine::query()->where('id', '>', $from)->where(fn ($q) => $q->where('quantity_sent', '>', 0)->orWhereNull('quantity_sent'))
            ->orderBy('id')->limit($limit)->get();
        if ($lines->isEmpty()) {
            return ['lines' => 0, 'created' => 0, 'unassigned' => 0];
        }
        // Fresh per run: the collector process is long-running, and configuration, mapping and coverage change.
        $this->timeline = new ConfigTimeline();
        $this->resolver = new StationResolver($this->timeline, new StationMap());
        $this->periods = null;
        $expected = $this->expectedKds($lines->pluck('id')->all());
        $modes = WorkItem::modeReady() && Acknowledgement::phase4();
        $coordination = $modes && WorkItem::coordinationReady();
        $service = $coordination && WorkItem::serviceReady();
        $settings = $modes ? app(KitchenSettings::class) : null;
        $policy = [];
        $servicePolicy = [];
        $kinds = $coordination ? \App\Models\Kitchen\Station::query()->pluck('kind', 'id')->all() : [];
        $tracks = [];
        $rows = [];
        $unassigned = 0;
        foreach ($lines as $line) {
            [$eligible, $basis, $delay] = $this->timing($line);
            $base = ['source_line_id' => $line->id, 'source_order_id' => $line->source_order_id, 'eligible_at' => $eligible,
                'timing_basis' => $basis, 'prep_delay_seconds' => $delay, 'status' => 'pending', 'version' => 1, 'created_at' => $now, 'updated_at' => $now];
            foreach ($this->place($line, $expected[$line->id] ?? null) as $p) {
                if ($modes) {
                    $sid = (int) $p['station_key'];
                    $mode = $sid > 0 ? (($tracks[$sid] ??= $settings->tracksPreparation($sid)) ? WorkItem::MODE_PREPARATION : WorkItem::MODE_ACKNOWLEDGEMENT) : null;
                    $p += ['workflow_mode' => $mode, 'workflow_mode_basis' => $mode === null ? null : 'configured_at_creation'];
                }
                if ($coordination) {
                    $sid = (int) $p['station_key'];
                    $p += $sid > 0 ? ($policy[$sid] ??= self::coordinationAtCreation($settings, $sid, $kinds[$sid] ?? null))
                        : ['coord_role' => null, 'release_mode' => null, 'ack_completes' => null, 'coordination_basis' => null];
                }
                if ($service) {
                    $sid = (int) $p['station_key'];
                    $p += $sid > 0 ? ($servicePolicy[$sid] ??= self::serviceAtCreation($settings, $sid)) : ['service_mode' => null, 'service_basis' => null];
                }
                $rows[] = $base + $p;
                $unassigned += (int) ($p['station_key'] === WorkItem::UNASSIGNED);
            }
        }
        $created = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            $created += DB::connection((string) config('kitchen.app_connection'))->table('kitchen_work_items')->insertOrIgnore(array_map(
                static fn ($r) => ['printer_ids' => $r['printer_ids'] === null ? null : json_encode($r['printer_ids'])] + $r, $chunk));
        }

        return ['lines' => $lines->count(), 'created' => $created, 'unassigned' => $unassigned];
    }

    /**
     * Phase 6A: the Expo coordination policy in force for a station now (recorded on new work).
     * Expo and pass stations observe lines, they do not prepare them: their items never hold an order back.
     *
     * @return array{coord_role: string, release_mode: string, ack_completes: bool, coordination_basis: string}
     */
    public static function coordinationAtCreation(KitchenSettings $settings, int $stationId, ?string $kind): array
    {
        return ['coord_role' => in_array($kind, ['expo', 'pass'], true) ? WorkItem::ROLE_OBSERVER : WorkItem::ROLE_REQUIREMENT,
            'release_mode' => $settings->get('expo.release_independently', $stationId) === 1 ? WorkItem::RELEASE_INDEPENDENT : WorkItem::RELEASE_TOGETHER,
            'ack_completes' => $settings->get('expo.ack_completes_station', $stationId) === 1,
            'coordination_basis' => 'configured_at_creation'];
    }

    /**
     * Phase 6B: the service workflow in force for a station now (recorded on new work). Station setting
     * service.workflow: 1 full service (collected, then served), 2 direct service, 3 takeaway. Never
     * inferred from the station's name or kind.
     *
     * @return array{service_mode: string, service_basis: string}
     */
    public static function serviceAtCreation(KitchenSettings $settings, int $stationId): array
    {
        return ['service_mode' => \App\Services\Kitchen\Service\ServicePolicy::modeOfSetting($settings->get('service.workflow', $stationId)),
            'service_basis' => 'configured_at_creation'];
    }

    /** @return list<array<string, mixed>> one entry per station (or one unassigned entry) */
    private function place(SourceLine $line, ?array $expected): array
    {
        $r = $this->resolver->resolve($line->station_raw, $line->printer_name_raw, $line->source_created_at?->format('Y-m-d H:i:s'), $expected);
        $settled = in_array($r['status'], ['exact', 'resolved_by_item_routing', 'config_mismatch'], true);
        $uncertainNames = $r['basis'] !== 'snapshot_at_send' || $r['status'] === 'config_mismatch';
        $stations = [];
        $loose = [];
        if ($settled) {
            foreach ($r['printer_ids'] as $pid) {
                $here = array_filter($r['stations'], static fn ($s) => $s['printer_id'] === $pid && $s['basis'] === 'in_force'
                    && in_array($s['role'], ['prepare', 'expo'], true));
                $ignored = array_filter($r['stations'], static fn ($s) => $s['printer_id'] === $pid && $s['basis'] === 'in_force' && $s['role'] === 'ignore');
                foreach ($here as $s) {
                    $stations[$s['station_id']][] = $pid;
                }
                if ($here === [] && $ignored === []) {
                    $later = array_filter($r['stations'], static fn ($s) => $s['printer_id'] === $pid);
                    $loose[$pid] = $later === [] ? 'has no portal station' : 'was mapped to a station only after this line was sent';
                }
            }
        }

        $out = [];
        foreach ($stations as $sid => $pids) {
            $out[] = ['station_key' => (int) $sid, 'station_id' => (int) $sid, 'printer_ids' => array_values(array_unique($pids)), 'assignment' => 'mapped',
                'routing_status' => $r['status'], 'routing_class' => $r['class'],
                'routing_note' => $uncertainNames ? mb_substr('Printer names at send time are not confirmed by a configuration snapshot of that time.', 0, 255) : null];
        }
        if (! $settled || $loose !== []) {
            $note = ! $settled ? $r['summary'] : implode(' ', array_map(static fn ($pid, $why) => "Printer #{$pid} {$why} at send time.", array_keys($loose), $loose));
            $out[] = ['station_key' => WorkItem::UNASSIGNED, 'station_id' => null, 'printer_ids' => $settled ? array_keys($loose) : ($r['printer_ids'] ?: null),
                'assignment' => 'unassigned', 'routing_status' => $r['status'], 'routing_class' => $r['class'], 'routing_note' => mb_substr($note, 0, 255)];
        }
        if ($out === []) {
            // Every printer is mapped with role Ignore: deliberately no station. Kept unassigned-free but visible to supervisors.
            $out[] = ['station_key' => WorkItem::UNASSIGNED, 'station_id' => null, 'printer_ids' => $r['printer_ids'] ?: null, 'assignment' => 'ignored',
                'routing_status' => $r['status'], 'routing_class' => $r['class'], 'routing_note' => 'Every printer of this line is mapped with role Ignore.'];
        }

        return $out;
    }

    /** @return array{0: ?string, 1: string, 2: ?int} eligible_at, timing basis, preparation delay */
    private function timing(SourceLine $line): array
    {
        $seen = $line->first_seen_at;
        $created = $line->source_created_at;
        $delay = $created !== null && $line->source_display_at !== null ? max(0, (int) $created->diffInSeconds($line->source_display_at, false)) : null;
        $eligible = $seen?->copy()->addSeconds($delay ?? 0)->format('Y-m-d H:i:s');
        if ($created === null || $seen === null) {
            return [$eligible, 'unavailable', $delay];
        }
        $period = $this->periodAt($seen->format('Y-m-d H:i:s'));
        $firstCycle = $period === null || abs($period->covered_from->diffInSeconds($seen, false)) <= 1;
        if ($period === null || (($firstCycle || $line->observed_late) && abs($created->diffInSeconds($seen, false)) > $this->tolerance)) {
            return [$eligible, 'outside_coverage', $delay];
        }

        return [$eligible, $delay > 0 ? 'scheduled' : 'observed', $delay];
    }

    private function periodAt(string $at): ?CoveragePeriod
    {
        $this->periods ??= CoveragePeriod::query()->where('stream', KitchenSync::LINES)->orderBy('covered_from')->get()->all();
        $found = null;
        foreach ($this->periods as $p) {
            if ($p->covered_from->format('Y-m-d H:i:s') <= $at && ($p->covered_to === null || $p->covered_to->format('Y-m-d H:i:s') >= $at)) {
                $found = $p;
            }
        }

        return $found;
    }

    /** @return array<int, array{ids: list<int>, basis: string}> the linked sales line's Kitchen Display printers at send time */
    private function expectedKds(array $sourceLineIds): array
    {
        $links = LineLink::query()->whereIn('source_line_id', $sourceLineIds)->where('state', '!=', 'rejected')->where('link_kind', 'item')
            ->get(['source_line_id', 'sales_line_snapshot_id']);
        $sales = SalesLineSnapshot::query()->whereIn('id', $links->pluck('sales_line_snapshot_id')->unique())->get(['id', 'kds_printer_ids', 'routing_basis'])->keyBy('id');
        $out = [];
        foreach ($links as $l) {
            $s = $sales->get($l->sales_line_snapshot_id);
            if ($s !== null && $s->kds_printer_ids !== null) {
                $out[(int) $l->source_line_id] = ['ids' => array_map('intval', (array) $s->kds_printer_ids), 'basis' => (string) $s->routing_basis];
            }
        }

        return $out;
    }
}
