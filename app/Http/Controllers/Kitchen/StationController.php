<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationEvent;
use App\Models\Kitchen\StationPrinter;
use App\Services\Kitchen\Routing\RoutingDiagnostics;
use App\Services\Kitchen\Routing\StationMap;
use App\Services\Kitchen\Routing\StationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Station Management (Phase 2): portal stations and their Quinos printer assignments. Portal
 * configuration only: nothing here reads or changes Quinos. Station names come from the people who
 * configure them; none are built in.
 */
class StationController extends KitchenController
{
    public function __construct(private readonly StationService $service)
    {
    }

    public function index(Request $request)
    {
        $staff = $this->need(self::PERM_STATIONS, self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyStations('Stations')) {
            return $view;
        }
        $stations = Station::query()->withCount([
            'assignments as in_force_count' => fn ($q) => $q->where('state', 'applied'),
            'assignments as draft_count' => fn ($q) => $q->where(fn ($q) => $q->where('state', 'draft')->orWhere('end_pending', true)),
        ])->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END")->orderBy('sort_order')->orderBy('name')->get();
        $applied = StationPrinter::query()->where('state', 'applied')->with('station:id,code,name')->get()->groupBy('station_id');

        return view('kitchen.stations.index', ['stations' => $stations, 'applied' => $applied, 'canManage' => $staff->hasAccess(self::PERM_STATIONS_MANAGE),
            'kinds' => Station::KINDS]);
    }

    public function store(Request $request)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $s = $this->service->create($this->validated($request), $staff);

        return redirect()->route('kitchen.stations.show', $s->id)->with('success', "Station {$s->code} created as a draft. Assign printers, then apply to publish it.");
    }

    public function show(Request $request, int $station, RoutingDiagnostics $diag)
    {
        $staff = $this->need(self::PERM_STATIONS, self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyStations('Station')) {
            return $view;
        }
        $s = Station::query()->with(['creator:id,name'])->findOrFail($station);
        $rows = StationPrinter::query()->where('station_id', $s->id)->with('creator:id,name')->orderByRaw("CASE state WHEN 'draft' THEN 0 WHEN 'applied' THEN 1 WHEN 'ended' THEN 2 ELSE 3 END")
            ->orderByDesc('id')->get();
        $printers = $diag->timeline()->currentPrinters();

        return view('kitchen.stations.show', [
            'station' => $s, 'rows' => $rows, 'printers' => $printers, 'present' => $diag->presentPrinters(),
            'events' => StationEvent::query()->where('station_id', $s->id)->with('actor:id,name')->orderByDesc('id')->paginate(25, ['*'], 'events')->withQueryString(),
            'canManage' => $staff->hasAccess(self::PERM_STATIONS_MANAGE), 'kinds' => Station::KINDS, 'roles' => StationPrinter::ROLES,
            'hasDraft' => $rows->contains(fn ($r) => $r->state === 'draft' || ($r->state === 'applied' && $r->end_pending)),
        ]);
    }

    public function update(Request $request, int $station)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $s = Station::query()->findOrFail($station);
        $this->service->update($s, $this->validated($request, $s), (int) $request->input('version'), $staff);

        return back()->with('success', 'Station details saved. Printer assignments are not affected.');
    }

    public function status(Request $request, int $station)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'inactive'])], 'reason' => ['required', 'string', 'min:5', 'max:255'],
            'version' => ['required', 'integer']]);
        $s = $this->service->setStatus(Station::query()->findOrFail($station), $data['status'], (int) $data['version'], $data['reason'], $staff);

        return back()->with('success', $s->status === 'active' ? 'Station active.' : 'Station inactive: its assignments ended now. Earlier kitchen records keep them.');
    }

    public function addPrinter(Request $request, int $station)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $data = $request->validate(['printer' => ['required', 'integer', 'min:1'], 'role' => ['required', Rule::in(array_keys(StationPrinter::ROLES))],
            'note' => ['nullable', 'string', 'max:255'], 'version' => ['required', 'integer']]);
        $this->service->addPrinter(Station::query()->findOrFail($station), (int) $data['printer'], $data['role'], $data['note'] ?? null, (int) $data['version'], $staff);

        return back()->with('success', 'Added to the draft. It has no effect until the draft is applied.');
    }

    public function removePrinter(Request $request, int $station, int $assignment)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $s = Station::query()->findOrFail($station);
        $row = StationPrinter::query()->where('station_id', $s->id)->findOrFail($assignment);
        $this->service->removePrinter($s, $row, (int) $request->input('version'), $staff);

        return back()->with('success', $row->state === 'draft' ? 'Draft assignment discarded.' : 'Marked for removal in the draft. It stays in force until the draft is applied.');
    }

    public function discard(Request $request, int $station)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $n = $this->service->discardDrafts(Station::query()->findOrFail($station), (int) $request->input('version'), $staff);

        return back()->with('success', $n ? 'Draft discarded.' : 'There was no draft.');
    }

    public function preview(int $station)
    {
        $this->need(self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyStations('Apply station draft')) {
            return $view;
        }
        $s = Station::query()->findOrFail($station);

        return view('kitchen.stations.preview', ['station' => $s, 'p' => $this->service->preview($s), 'roles' => StationPrinter::ROLES]);
    }

    public function apply(Request $request, int $station)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $data = $request->validate(['version' => ['required', 'integer'], 'hash' => ['required', 'string', 'size:40'], 'confirm' => ['accepted']]);
        $r = $this->service->apply(Station::query()->findOrFail($station), (int) $data['version'], $data['hash'], $staff);

        return redirect()->route('kitchen.stations.show', $station)->with('success', $r['summary']
            . ' Quinos is unchanged. Configuration exceptions are re-evaluated by the next check run; no other exception is changed.');
    }

    private function validated(Request $request, ?Station $s = null): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', Rule::unique((string) config('kitchen.app_connection') . '.kitchen_stations', 'code')->ignore($s?->id)],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'kind' => ['required', Rule::in(array_keys(Station::KINDS))],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], ['code.regex' => 'Use capital letters, digits, - and _ (for example HOT-1).']);
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);

        return $data;
    }

    protected function notReadyStations(string $title): ?View
    {
        return $this->notReady($title) ?? (StationMap::tablesReady() ? null : view('kitchen.not-migrated', ['title' => $title]));
    }
}
