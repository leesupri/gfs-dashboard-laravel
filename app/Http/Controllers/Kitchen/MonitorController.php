<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\KitchenSettingChange;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationEvent;
use App\Models\Kitchen\StationStaff;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\Acknowledgement;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\StaleSetting;
use App\Services\Kitchen\Monitor\StationAccess;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Live Kitchen Monitor (phase3-implementation.md). Every page and endpoint reads and writes the
 * application database only: polling never reaches Quinos, and acknowledgement never writes it.
 * Station access is enforced here for pages, the feed and acknowledgement alike.
 */
class MonitorController extends KitchenController
{
    private function access(): StationAccess
    {
        return new StationAccess($this->staff());
    }

    private function notReadyMonitor(string $title)
    {
        if ($view = $this->notReady($title)) {
            return $view;
        }

        return WorkItemBuilder::tablesReady() && KitchenSettings::tablesReady() ? null : view('kitchen.not-migrated', ['title' => $title]);
    }

    /** Supervisor view: every station, counts, search, links into investigation and exceptions. */
    public function index()
    {
        $access = $this->access();
        if (! $access->all()) {
            abort_unless($access->anyView(), 403);
            $first = $access->stationIds()[0] ?? null;
            if ($first !== null) {
                return redirect()->route('kitchen.monitor.station', $first);
            }

            return view('kitchen.monitor.none');
        }
        if ($view = $this->notReadyMonitor('Live Kitchen Monitor')) {
            return $view;
        }

        return view('kitchen.monitor.supervisor', $this->pageData($access, null));
    }

    /** Station view: large cards and acknowledgement, optionally full screen (?display=1). */
    public function station(Request $request, int $station)
    {
        $access = $this->access();
        abort_unless($access->anyView(), 403);
        if ($view = $this->notReadyMonitor('Station monitor')) {
            return $view;
        }
        $s = Station::query()->findOrFail($station);
        abort_unless($access->canView($s->id), 403);
        $data = $this->pageData($access, $s);

        return view($request->boolean('display') ? 'kitchen.monitor.display' : 'kitchen.monitor.station', $data);
    }

    /** JSON feed for the screens. Local database only; repeated polls with an unchanged version get a tiny reply. */
    public function feed(Request $request, MonitorFeed $feed): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->anyView(), 403);
        abort_unless(WorkItemBuilder::tablesReady(), 503);
        $data = $request->validate(['station' => ['required', 'string', 'max:20'], 'q' => ['nullable', 'string', 'max:80'],
            'since' => ['nullable', 'string', 'max:40'], 'screen' => ['nullable', 'boolean']]);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        if ($data['station'] === 'all' || $data['station'] === 'unassigned') {
            abort_unless($access->all(), 403);
            $ids = $access->stationIds();
            $opt = ['unassigned' => true, 'station' => $data['station'] === 'unassigned' ? 0 : null];
        } else {
            abort_unless(ctype_digit($data['station']) && $access->canView((int) $data['station']), 403);
            $ids = [(int) $data['station']];
            $opt = ['unassigned' => false];
            if ($request->boolean('screen')) {
                MonitorFeed::screenPolled((int) $data['station'], $now);
            }
        }

        // Lines the collector stored but did not place yet (for example before this phase was migrated).
        if (WorkItemBuilder::behind()) {
            Cache::lock('kitchen.monitor.sync', 15)->get(fn () => (new WorkItemBuilder((int) config('kitchen.monitor.timing_tolerance_seconds', 120)))->sync($now));
        }

        $staff = $this->staff();
        $result = $feed->build($ids, $opt + [
            'q' => $access->all() ? ($data['q'] ?? null) : null,
            'viewer_id' => $staff->id,
            'ack_station_ids' => array_values(array_filter($ids, fn ($id) => $access->canAcknowledgeAt($id))),
            'links' => ['investigation' => $staff->hasAccess(self::PERM_INVESTIGATE), 'exceptions' => $staff->hasAccess(self::PERM_VIEW)],
        ], $now);

        $headers = ['Cache-Control' => 'no-store, private', 'X-Kitchen-Source' => 'application-database'];
        if (($data['since'] ?? null) !== null && hash_equals($result['version'], (string) $data['since'])) {
            return response()->json(['unchanged' => true, 'version' => $result['version'], 'server_time' => $result['server_time'],
                'health' => $result['health'], 'settings' => $result['settings'], 'stations' => $result['stations']], 200, $headers);
        }

        return response()->json($result, 200, $headers);
    }

    public function acknowledge(Request $request, Acknowledgement $ack): JsonResponse
    {
        $access = $this->access();
        abort_unless($access->canAcknowledge(), 403);
        abort_unless(WorkItemBuilder::tablesReady(), 503);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['integer', 'min:1'],
            'request_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'via' => ['required', Rule::in(['item', 'order'])],
            'version' => ['nullable', 'string', 'max:40'],
        ]);
        $r = $ack->acknowledge($this->staff(), $access, $data['ids'], $data['request_id'], $data['via'], $data['version'] ?? null, Carbon::now()->format('Y-m-d H:i:s'));
        $refused = array_filter($r['results'], fn ($x) => $x['result'] === 'not_permitted');

        return response()->json($r, $refused !== [] && $r['acknowledged'] === 0 ? 403 : 200, ['Cache-Control' => 'no-store']);
    }

    // ── Monitoring configuration ─────────────────────────────────────────────────────

    public function settings(KitchenSettings $settings)
    {
        $access = $this->access();
        abort_unless($access->canConfigure(), 403);
        if ($view = $this->notReadyMonitor('Monitor settings')) {
            return $view;
        }
        $stations = Station::query()->orderBy('sort_order')->orderBy('name')->get();
        $staff = StationStaff::query()->with('staff:id,name,username')->where('active', true)->get()->groupBy('station_id');

        return view('kitchen.monitor.settings', [
            'definitions' => KitchenSettings::DEFINITIONS,
            'system' => collect(KitchenSettings::DEFINITIONS)->map(fn ($d, $k) => $settings->describe($k))->all(),
            'stations' => $stations,
            'stationValues' => $stations->mapWithKeys(fn ($s) => [$s->id => [
                'monitor.ack_warning_seconds' => $settings->describe('monitor.ack_warning_seconds', $s->id),
                'monitor.ack_overdue_seconds' => $settings->describe('monitor.ack_overdue_seconds', $s->id)]])->all(),
            'staff' => $staff,
            'candidates' => StaffUser::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'username'])
                ->filter(fn ($u) => $u->hasAccess(StationAccess::PERM_STATION))->values(),
            'changes' => KitchenSettingChange::query()->with('actor:id,name')->orderByDesc('id')->limit(30)->get(),
        ]);
    }

    public function updateSetting(Request $request, KitchenSettings $settings)
    {
        $staff = $this->staff();
        abort_unless($this->access()->canConfigure(), 403);
        $data = $request->validate([
            'key' => ['required', Rule::in(array_keys(KitchenSettings::DEFINITIONS))],
            'station_id' => ['nullable', 'integer', Rule::exists((string) config('kitchen.app_connection') . '.kitchen_stations', 'id')],
            'value' => ['nullable', 'integer'],
            'reset' => ['nullable', 'boolean'],
            'expected' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        try {
            $settings->set($staff, $data['key'], $request->boolean('reset') ? null : ($data['value'] ?? null), $data['station_id'] ?? null,
                $data['reason'], $data['expected'] ?? null);
        } catch (StaleSetting|InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Setting saved. Screens pick it up on their next refresh; the next check run uses it.');
    }

    public function assignStaff(Request $request, int $station)
    {
        $actor = $this->staff();
        abort_unless($this->access()->canConfigure(), 403);
        $s = Station::query()->findOrFail($station);
        $data = $request->validate(['staff_user_id' => ['required', 'integer', 'exists:staff_users,id']]);
        $user = StaffUser::query()->findOrFail($data['staff_user_id']);
        if (StationStaff::query()->where('station_id', $s->id)->where('staff_user_id', $user->id)->where('active', true)->exists()) {
            return back()->with('error', "{$user->name} is already assigned to {$s->name}.");
        }
        StationStaff::query()->create(['station_id' => $s->id, 'staff_user_id' => $user->id, 'active' => true, 'assigned_by' => $actor->id]);
        $this->stationEvent($s, $actor, 'staff_assigned', "{$user->name} assigned to the station view.", ['staff_user_id' => $user->id]);

        return back()->with('success', "{$user->name} can now open {$s->name} on the monitor"
            . ($user->hasAccess(StationAccess::PERM_STATION) ? '.' : ' once granted kitchen.monitor.station.'));
    }

    public function removeStaff(Request $request, int $station, int $assignment)
    {
        $actor = $this->staff();
        abort_unless($this->access()->canConfigure(), 403);
        $s = Station::query()->findOrFail($station);
        $row = StationStaff::query()->where('station_id', $s->id)->where('active', true)->findOrFail($assignment);
        $row->forceFill(['active' => false, 'removed_by' => $actor->id, 'removed_at' => Carbon::now()->format('Y-m-d H:i:s')])->save();
        $name = StaffUser::query()->whereKey($row->staff_user_id)->value('name');
        $this->stationEvent($s, $actor, 'staff_removed', "{$name} removed from the station view.", ['staff_user_id' => $row->staff_user_id]);

        return back()->with('success', "{$name} removed from {$s->name}.");
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function pageData(StationAccess $access, ?Station $station): array
    {
        $ids = $access->stationIds();

        return [
            'station' => $station,
            'stations' => Station::query()->whereIn('id', $ids)->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name']),
            'canAck' => $station !== null ? $access->canAcknowledgeAt($station->id) : false,
            'canAll' => $access->all(),
            'canConfigure' => $access->canConfigure(),
            'feedUrl' => route('kitchen.monitor.feed'),
            'ackUrl' => route('kitchen.monitor.acknowledge'),
            'refresh' => app(KitchenSettings::class)->get('monitor.refresh_seconds'),
            'requestPrefix' => Str::random(6),
        ];
    }

    private function stationEvent(Station $s, StaffUser $actor, string $event, string $summary, array $details): void
    {
        StationEvent::query()->create(['station_id' => $s->id, 'event' => $event, 'summary' => mb_substr($summary, 0, 500), 'details' => $details,
            'actor_id' => $actor->id, 'created_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_station.' . $event,
            'description' => mb_substr("Station {$s->code}: {$summary}", 0, 500)]);
    }
}
