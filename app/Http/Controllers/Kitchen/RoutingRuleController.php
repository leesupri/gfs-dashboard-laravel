<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\CategorySnapshot;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\RoutingRule;
use App\Models\Kitchen\RoutingRuleEvent;
use App\Models\Kitchen\Station;
use App\Services\Kitchen\Routing\PrinterClassification;
use App\Services\Kitchen\Routing\RoutingDiagnostics;
use App\Services\Kitchen\Routing\RoutingRules;
use App\Services\Kitchen\Routing\RoutingRuleService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 6C.2C: portal routing rules (item and category overrides on top of the station printer mapping). Portal
 * configuration only: nothing here reads or changes Quinos. Viewing needs kitchen.stations.view or .manage; every
 * change needs kitchen.stations.manage (checked here and on the route).
 */
class RoutingRuleController extends KitchenController
{
    public function __construct(private readonly RoutingRuleService $service)
    {
    }

    public function index(Request $request, RoutingDiagnostics $diag)
    {
        $staff = $this->need(self::PERM_STATIONS, self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyRules('Routing rules')) {
            return $view;
        }
        $rules = RoutingRule::query()->with(['station:id,code,name,status', 'creator:id,name'])->orderByDesc('id')->get();
        $q = trim((string) $request->query('item_q', ''));
        $found = mb_strlen($q) >= 2 ? ItemRoutingSnapshot::query()->whereNull('observed_to')
            ->where(fn ($w) => ctype_digit($q) ? $w->where('quinos_item_id', (int) $q) : $w->where('name', 'like', '%' . addcslashes($q, '%_\\') . '%'))
            ->orderBy('name')->limit(20)->get(['quinos_item_id', 'name', 'category_id', 'is_modifier']) : collect();
        $printers = $diag->presentPrinters();

        return view('kitchen.routing-rules.index', [
            'title' => 'Routing rules',
            'draft' => $rules->filter(fn ($r) => $r->state === 'draft' || ($r->state === 'applied' && $r->end_pending))->values(),
            'inForce' => $rules->where('state', 'applied')->values(),
            'past' => $rules->whereIn('state', ['ended', 'discarded'])->values(),
            'events' => RoutingRuleEvent::query()->with('actor:id,name')->orderByDesc('id')->paginate(25, ['*'], 'events')->withQueryString(),
            'stations' => Station::query()->where('status', '!=', 'inactive')->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name', 'status']),
            'printers' => $printers, 'categories' => CategorySnapshot::currentNames(), 'found' => $found, 'itemQuery' => $q,
            'legacy' => array_intersect_key($printers, PrinterClassification::legacyIds()),
            'canManage' => $staff->hasAccess(self::PERM_STATIONS_MANAGE), 'actions' => RoutingRule::ACTIONS, 'freshness' => $diag->freshness(),
            'responsibilities' => RoutingRule::RESPONSIBILITIES, 'extended' => RoutingRules::responsibilityReady(),
            'orderTypes' => RoutingRules::responsibilityReady() ? \App\Models\Kitchen\SourceOrder::query()->whereNotNull('type')->distinct()->orderBy('type')->limit(20)->pluck('type')->all() : [],
        ]);
    }

    public function store(Request $request)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $data = $request->validate([
            'scope' => ['required', Rule::in(array_keys(RoutingRule::SCOPES))],
            'item' => ['nullable', 'required_if:scope,item', 'integer', 'min:1'],
            'category' => ['nullable', 'required_if:scope,category', 'integer', 'min:1'],
            'printer' => ['nullable', 'integer', 'min:1'],
            'action' => ['required', Rule::in(array_keys(RoutingRule::ACTIONS))],
            'station' => ['nullable', 'required_if:action,station,add', 'integer', 'min:1'],
            'responsibility' => ['nullable', Rule::in(array_keys(RoutingRule::RESPONSIBILITIES))],
            'order_type' => ['nullable', 'string', 'max:40'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $rule = $this->service->draft($data, $staff);

        return redirect()->route('kitchen.routing-rules')->with('success', "Added to the draft: {$rule->label()}. It has no effect until the draft is applied.");
    }

    public function remove(Request $request, int $rule)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $data = $request->validate(['version' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $r = $this->service->remove(RoutingRule::query()->findOrFail($rule), (int) $data['version'], $data['reason'], $staff);

        return back()->with('success', match (true) {
            $r->state === 'discarded' => 'Draft rule discarded.',
            $r->end_pending => 'Marked to end in the draft. It stays in force until the draft is applied.',
            default => 'The rule stays in force.',
        });
    }

    public function preview()
    {
        $this->need(self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyRules('Apply routing rules')) {
            return $view;
        }

        return view('kitchen.routing-rules.preview', ['title' => 'Apply routing rules', 'p' => $this->service->preview(), 'actions' => RoutingRule::ACTIONS]);
    }

    public function apply(Request $request)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $data = $request->validate(['hash' => ['required', 'string', 'size:40'], 'confirm' => ['accepted'],
            'reason' => ['required', 'string', 'min:5', 'max:500'], 'effective_from' => ['nullable', 'date']]);
        $r = $this->service->apply($data['hash'], $staff, $data['reason'], $data['effective_from'] ?? null);

        return redirect()->route('kitchen.routing-rules')->with('success', $r['summary'] . ' Quinos is unchanged.');
    }

    /** Phase 6C.2F: items x stations, as configured now (or with the drafts applied). Read-only. */
    public function matrix(Request $request, RoutingDiagnostics $diag, \App\Services\Kitchen\Routing\RoutingMatrix $matrix)
    {
        $staff = $this->need(self::PERM_STATIONS, self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyRules('Routing matrix')) {
            return $view;
        }
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:80'], 'category' => ['nullable', 'integer', 'min:1'], 'printer' => ['nullable', 'integer', 'min:1'],
            'station' => ['nullable', 'integer', 'min:1'], 'flag' => ['nullable', Rule::in(array_keys(\App\Services\Kitchen\Routing\RoutingMatrix::FLAGS))],
            'mode' => ['nullable', Rule::in(['applied', 'proposed'])], 'modifiers' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $m = $matrix->build($f + ['modifiers' => (bool) ($f['modifiers'] ?? false)]);

        return view('kitchen.routing-rules.matrix', [
            'title' => 'Routing matrix', 'm' => $m, 'f' => $f, 'freshness' => $diag->freshness(), 'printers' => $diag->presentPrinters(),
            'categories' => CategorySnapshot::currentNames(), 'canManage' => $staff->hasAccess(self::PERM_STATIONS_MANAGE),
            'allStations' => Station::query()->where('status', '!=', 'inactive')->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name', 'status']),
            'responsibilities' => RoutingRule::RESPONSIBILITIES, 'extended' => RoutingRules::responsibilityReady(),
        ]);
    }

    /** Phase 6C.2F: draft one item rule per selected item (all or nothing). Nothing applies until the draft is previewed and applied. */
    public function bulk(Request $request)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'], 'items.*' => ['integer', 'min:1'],
            'action' => ['required', Rule::in(array_keys(RoutingRule::ACTIONS))],
            'station' => ['nullable', 'required_if:action,station,add', 'integer', 'min:1'],
            'printer' => ['nullable', 'integer', 'min:1'],
            'responsibility' => ['nullable', Rule::in(array_keys(RoutingRule::RESPONSIBILITIES))],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $n = \Illuminate\Support\Facades\DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($data, $staff) {
            foreach (array_values(array_unique(array_map('intval', $data['items']))) as $i => $item) {
                $this->service->draft(['scope' => 'item', 'item' => $item, 'printer' => $data['printer'] ?? null, 'action' => $data['action'],
                    'station' => $data['station'] ?? null, 'responsibility' => $data['responsibility'] ?? null, 'reason' => $data['reason']], $staff);
            }

            return $i + 1;
        });

        return redirect()->route('kitchen.routing-rules.preview')->with('success', "{$n} item rule(s) added to the draft. Review the preview; nothing applies until you apply it.");
    }

    private function notReadyRules(string $title): ?View
    {
        return $this->notReady($title) ?? (RoutingRules::tablesReady() ? null : view('kitchen.not-migrated', ['title' => $title]));
    }
}
