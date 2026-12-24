<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Services\Kitchen\Monitor\StaleSetting;
use App\Services\Kitchen\Routing\PrinterClassification;
use App\Services\Kitchen\Routing\RoutingDiagnostics;
use App\Services\Kitchen\Routing\StationMap;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * Printer inventory and routing diagnostics (Phase 2) from the local configuration snapshots.
 * No Quinos connection; nothing here changes configuration.
 */
class RoutingController extends KitchenController
{
    public const TABS = ['items' => 'Items', 'stations' => 'Station text', 'terminals' => 'Terminals'];

    public function index(Request $request, RoutingDiagnostics $diag)
    {
        $this->need(self::PERM_STATIONS, self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyRouting('Routing diagnostics')) {
            return $view;
        }
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'items';
        $f = [
            'q' => mb_substr(trim((string) $request->query('q')), 0, 120),
            'category' => preg_replace('/\D/', '', (string) $request->query('category')),
            // P8: only a genuine department is a filter value (never echoed otherwise)
            'department' => (string) \App\Services\Kitchen\Privacy\QuinosText::genuineDepartment(mb_substr((string) $request->query('department'), 0, 120)),
            'printer' => preg_replace('/\D/', '', (string) $request->query('printer')),
            'terminal' => mb_substr((string) $request->query('terminal'), 0, 120),
            'station' => preg_replace('/\D/', '', (string) $request->query('station')),
            'issue' => array_key_exists((string) $request->query('issue'), RoutingDiagnostics::ISSUES) ? (string) $request->query('issue') : '',
            'all' => $request->boolean('all'),
        ];
        $data = ['tab' => $tab, 'f' => $f, 'freshness' => $diag->freshness(), 'printers' => $diag->timeline()->currentPrinters(),
            'terminals' => $diag->terminals(), 'stations' => Station::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name', 'status'])];

        if ($tab === 'items') {
            $r = $diag->items($f);
            $per = (int) config('kitchen.routing.per_page');
            $page = max(1, (int) $request->query('page', 1));
            $data += ['result' => $r, 'page' => new LengthAwarePaginator(array_slice($r['rows'], ($page - 1) * $per, $per), count($r['rows']), $per, $page,
                ['path' => $request->url(), 'query' => $request->query()])];
        } elseif ($tab === 'stations') {
            $data['strings'] = $diag->stationStrings($f['q']);
        } else {
            $data['mappings'] = $diag->terminalMappings();
        }

        $title = $tab === 'items' ? 'Routing diagnostics' : 'Routing diagnostics: ' . self::TABS[$tab];

        return view('kitchen.routing.index', $data + ['title' => $title, 'issues' => RoutingDiagnostics::ISSUES, 'tabs' => self::TABS]);
    }

    public function printers(RoutingDiagnostics $diag)
    {
        $this->need(self::PERM_STATIONS, self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyRouting('Printer inventory')) {
            return $view;
        }

        return view('kitchen.routing.printers', ['title' => 'Printer inventory', 'rows' => $diag->printers(), 'freshness' => $diag->freshness(), 'tabs' => self::TABS]);
    }

    public function printer(Request $request, int $printerId, RoutingDiagnostics $diag)
    {
        $this->need(self::PERM_STATIONS, self::PERM_STATIONS_MANAGE);
        if ($view = $this->notReadyRouting('Printer')) {
            return $view;
        }
        $history = $diag->timeline()->printerHistories()[$printerId] ?? null;
        abort_if($history === null, 404);
        $row = collect($diag->printers())->firstWhere('id', $printerId);
        $name = trim((string) ($row['snapshot']->name ?? ''));
        $items = ItemRoutingSnapshot::query()->whereNull('observed_to')->where(function ($q) use ($printerId) {
            foreach (range(1, 6) as $slot) {
                $q->orWhere("printer{$slot}_id", $printerId);
            }
        })->orderBy('name')->paginate((int) config('kitchen.routing.per_page'))->withQueryString();

        return view('kitchen.routing.printer', ['title' => 'Printer #' . $printerId . ($name === '' ? '' : ' · ' . $name), 'row' => $row, 'history' => array_reverse($history), 'items' => $items, 'printerId' => $printerId,
            'printers' => $diag->timeline()->currentPrinters(), 'freshness' => $diag->freshness(),
            'assignments' => StationPrinter::query()->where('quinos_printer_id', $printerId)->whereIn('state', ['draft', 'applied', 'ended'])
                ->with('station:id,code,name,status')->orderByDesc('id')->get(),
            'classification' => PrinterClassification::all()[$printerId] ?? null,
            'canManage' => $this->staff()->hasAccess(self::PERM_STATIONS_MANAGE)]);
    }

    /** Phase 6C.2B: classify a printer on the portal (legacy, or not classified). Audited; Quinos unchanged. */
    public function classify(Request $request, int $printerId, RoutingDiagnostics $diag, PrinterClassification $classes)
    {
        $staff = $this->need(self::PERM_STATIONS_MANAGE);
        abort_if(($diag->timeline()->printerHistories()[$printerId] ?? null) === null, 404);
        $data = $request->validate(['class' => ['required', 'integer', Rule::in([0, PrinterClassification::LEGACY])],
            'reason' => ['required', 'string', 'min:5', 'max:255'], 'expected' => ['nullable', 'integer']]);
        try {
            $classes->set($staff, $printerId, (int) $data['class'] === 0 ? null : (int) $data['class'], $data['reason'], isset($data['expected']) ? (int) $data['expected'] : null);
        } catch (StaleSetting|\InvalidArgumentException $e) {
            return back()->withErrors(['class' => $e->getMessage()]);
        }

        return back()->with('success', 'Printer classification saved. It applies to kitchen records processed from now on; Quinos is unchanged.');
    }

    private function notReadyRouting(string $title)
    {
        return $this->notReady($title) ?? (StationMap::tablesReady() ? null : view('kitchen.not-migrated', ['title' => $title]));
    }
}
