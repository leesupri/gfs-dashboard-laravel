<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Exceptions\IncidentService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Incident Reports: staff record what they saw (exception-management.md, 8). A reporter without
 * Exception Centre access sees only their own reports.
 */
class IncidentController extends KitchenController
{
    public function index(Request $request)
    {
        $staff = $this->need(self::PERM_REPORT, self::PERM_VIEW);
        if ($view = $this->notReady('Incident Reports')) {
            return $view;
        }
        $f = $request->validate(['status' => ['nullable', Rule::in(array_keys(ExceptionCatalogue::STATUSES))],
            'category' => ['nullable', Rule::in(array_keys(ExceptionCatalogue::INCIDENT_CATEGORIES))], 'mine' => ['nullable', 'in:1']]);
        $f += ['status' => null, 'category' => null, 'mine' => null];
        $all = $staff->hasAccess(self::PERM_VIEW);
        $list = ExceptionCase::query()->where('origin', 'manual')->whereNull('merged_into_id')
            ->when(! $all || $f['mine'], fn ($q) => $q->where('reported_by', $staff->id))
            ->when($f['status'], fn ($q) => $q->where('status', $f['status']))
            ->when($f['category'], fn ($q) => $q->where('incident_category', $f['category']))
            ->with(['reporter:id,name', 'assignee:id,name'])->withCount(['suggestions as pending_suggestions' => fn ($q) => $q->where('state', 'suggested')])
            ->orderByDesc('reported_at')->orderByDesc('id')->paginate(25)->withQueryString();

        return view('kitchen.incidents.index', ['list' => $list, 'f' => $f, 'all' => $all, 'canReport' => $staff->hasAccess(self::PERM_REPORT)]);
    }

    public function create()
    {
        $this->need(self::PERM_REPORT);
        if ($view = $this->notReady('Report an incident')) {
            return $view;
        }
        $stations = SourceLine::query()->where('first_seen_at', '>=', Carbon::now()->subDays(30)->format('Y-m-d H:i:s'))
            ->whereNotNull('station_raw')->distinct()->orderBy('station_raw')->limit(40)->pluck('station_raw');

        return view('kitchen.incidents.create', ['stations' => $stations,
            'defaultFrom' => Carbon::now()->subMinutes(30)->format('Y-m-d\TH:i'), 'defaultTo' => Carbon::now()->format('Y-m-d\TH:i')]);
    }

    public function store(Request $request, IncidentService $incidents)
    {
        $staff = $this->need(self::PERM_REPORT);
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(ExceptionCatalogue::INCIDENT_CATEGORIES))],
            'incident_from' => ['required', 'date', 'before_or_equal:' . Carbon::now()->addMinutes(5)->format('Y-m-d H:i:s')],
            'incident_to' => ['required', 'date', 'after_or_equal:incident_from', 'before_or_equal:' . Carbon::now()->addMinutes(5)->format('Y-m-d H:i:s')],
            'bill_ref' => ['nullable', 'string', 'max:60'],
            'table_ref' => ['nullable', 'string', 'max:60'],
            'item_ref' => ['nullable', 'string', 'max:120'],
            'station' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        if (Carbon::parse($data['incident_from'])->diffInHours(Carbon::parse($data['incident_to']), true) > 24) {
            return back()->withInput()->withErrors(['incident_to' => 'The incident window is at most 24 hours.']);
        }
        $data['incident_from'] = Carbon::parse($data['incident_from'])->format('Y-m-d H:i:s');
        $data['incident_to'] = Carbon::parse($data['incident_to'])->format('Y-m-d H:i:s');
        $ex = $incidents->report($data, $staff);

        return redirect()->route('kitchen.exceptions.show', $ex->id)
            ->with('success', $ex->reference . ' recorded. Suggested records are listed below; nothing is attached until someone accepts it.');
    }
}
