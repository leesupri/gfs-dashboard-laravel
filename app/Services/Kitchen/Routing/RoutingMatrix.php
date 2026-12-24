<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\RoutingRule;
use App\Models\Kitchen\Station;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use Illuminate\Support\Carbon;

/**
 * Phase 6C.2F Part E (phase6c2f-implementation.md): the routing matrix. Rows are Quinos menu items as last observed,
 * columns are the portal's stations (whatever exists: nothing is hard-coded), each cell what a kitchen record of the item
 * would give that station NOW: preparation, information only, or nothing. Computed with the builder's own per-printer
 * decision (WorkItemBuilder::decidePrinter), so the matrix and the placement can never disagree.
 *
 * Configured routing only: the item's Quinos printer slots, the station printer mapping and the routing rules. It says
 * nothing about where records were actually sent (Routing diagnostics and Order Investigation show that), and a rule
 * that expects a printer never makes a record of it. Application database only; nothing here reads or writes Quinos.
 *
 * Modes: applied (in force now) and proposed (station and rule drafts as if applied).
 */
final class RoutingMatrix
{
    public const FLAGS = [
        'multi_station' => 'Two or more stations', 'multi_printer' => 'Two or more Kitchen Display printers', 'unassigned' => 'Unassigned printer',
        'conflict' => 'Conflicting rules', 'legacy' => 'Legacy printer', 'excluded' => 'Excluded', 'information' => 'Information-only route',
        'no_kds' => 'No Kitchen Display printer', 'with_parent' => 'Placed with parent line',
    ];

    public const PER_PAGE = 50;

    /**
     * @param array{q?: ?string, category?: ?int, printer?: ?int, station?: ?int, flag?: ?string, mode?: ?string, modifiers?: bool, page?: int} $f
     * @return array{stations: array<int, Station>, rows: list<array<string, mixed>>, total: int, page: int, pages: int, counts: array<string, int>, mode: string}
     */
    public function build(array $f): array
    {
        $mode = ($f['mode'] ?? 'applied') === 'proposed' ? 'proposed' : 'applied';
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $map = new StationMap();
        $all = $map->stations();
        $stations = array_filter($all, static fn (Station $s) => $s->status !== 'inactive');
        $mapping = $map->mapping($now, $mode);
        $rules = RoutingRules::tablesReady() ? RoutingRules::load($mode) : RoutingRules::none();
        $printers = (new ConfigTimeline())->currentPrinters();
        $legacyIds = PrinterClassification::legacyIds();

        $q = trim((string) ($f['q'] ?? ''));
        $items = ItemRoutingSnapshot::query()->whereNull('observed_to')
            ->when(! ($f['modifiers'] ?? false), fn ($w) => $w->where('is_modifier', false))
            ->when($q !== '', fn ($w) => ctype_digit($q) ? $w->where('quinos_item_id', (int) $q) : $w->where('name', 'like', '%' . addcslashes($q, '%_\\') . '%'))
            ->when(! empty($f['category']), fn ($w) => $w->where('category_id', (int) $f['category']))
            ->when(! empty($f['printer']), fn ($w) => $w->where(fn ($o) => array_map(fn ($i) => $o->orWhere("printer{$i}_id", (int) $f['printer']), range(1, 6))))
            ->orderBy('name')->orderBy('quinos_item_id')->get();

        $rows = [];
        $counts = array_fill_keys(array_keys(self::FLAGS), 0);
        foreach ($items as $it) {
            $row = $this->row($it, $mapping, $rules, $printers, $legacyIds, $now);
            foreach ($row['flags'] as $flag) {
                $counts[$flag]++;
            }
            if (! empty($f['station']) && ! isset($row['cells'][(int) $f['station']])) {
                continue;
            }
            if (! empty($f['flag']) && ! in_array($f['flag'], $row['flags'], true)) {
                continue;
            }
            $rows[] = $row;
        }
        foreach ($rows as $row) {
            foreach (array_keys($row['cells']) as $sid) {
                if (! isset($stations[$sid]) && isset($all[$sid])) {
                    $stations[$sid] = $all[$sid];   // an inactive station still named by the configuration is shown, never hidden
                }
            }
        }
        $total = count($rows);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) ($f['page'] ?? 1)), $pages);

        return ['stations' => $stations, 'rows' => array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE), 'total' => $total, 'page' => $page,
            'pages' => $pages, 'counts' => $counts, 'mode' => $mode, 'items' => $items->count()];
    }

    /** One item: its Quinos printers, and what each station gets from it. */
    public function row(ItemRoutingSnapshot $it, array $mapping, RoutingRules $rules, array $printers, array $legacyIds, string $now): array
    {
        $slots = [];
        foreach (range(1, 6) as $i) {
            $pid = $it->{"printer{$i}_id"};
            if ($pid !== null) {
                $p = $printers[(int) $pid] ?? null;
                $slots[] = ['slot' => $i, 'id' => (int) $pid, 'name' => $p?->name, 'kds' => $i <= 4 && (bool) $p?->kitchen_display, 'legacy' => isset($legacyIds[(int) $pid])];
            }
        }
        $kds = array_values(array_unique(array_column(array_filter($slots, static fn ($s) => $s['kds']), 'id')));
        $cells = [];
        $flags = [];
        $notes = [];
        foreach ($kds as $pid) {
            $entries = array_map(static fn ($e) => ['station_id' => (int) $e['station']->id, 'role' => $e['role'], 'printer_id' => $pid, 'basis' => 'in_force'], $mapping[$pid] ?? []);
            $matched = $rules->matchAll((int) $it->quinos_item_id, $it->category_id !== null ? (int) $it->category_id : null, $pid, $now);
            $withParent = false;   // Phase 6C.2G: a follow-parent or instruction rule places the line with its parent, not "unassigned"
            $d = WorkItemBuilder::decidePrinter($matched, $entries, isset($legacyIds[$pid]), static function (RoutingRule $r) use (&$withParent): array|string {
                if (in_array($r->action, RoutingRule::STATION_ACTIONS, true)) {
                    return $r->station?->status === 'active' || $r->state === 'draft' ? [['station_id' => (int) $r->station_id, 'resp' => $r->givenResponsibility()]]
                        : "Rule #{$r->id} names a station that is not active.";
                }
                $withParent = true;

                return 'Rule #' . $r->id . ' (' . ($r->action === 'instruction' ? 'instruction' : 'follow parent') . '): placed with its parent line.';
            });
            if ($d['conflict'] !== null) {
                $flags[] = 'conflict';
                $notes[] = $d['conflict'];
                continue;
            }
            if ($d['exclude'] !== null) {
                $flags[] = 'excluded';
                $notes[] = 'Printer #' . $pid . ': excluded by rule #' . $d['exclude']->id . '.';
                continue;
            }
            array_push($notes, ...$d['notes']);
            foreach ($d['ruled'] as $sid => $u) {
                $cells[$sid] = ['resp' => WorkItemBuilder::stronger($cells[$sid]['resp'] ?? null, $u['resp']),
                    'via' => array_values(array_unique(array_merge($cells[$sid]['via'] ?? [], array_map(static fn ($r) => 'rule #' . $r->id, $u['rules']))))];
            }
            foreach ($d['mapped'] as $sid => $resp) {
                $cells[$sid] = ['resp' => WorkItemBuilder::stronger($cells[$sid]['resp'] ?? null, $resp),
                    'via' => array_values(array_unique(array_merge($cells[$sid]['via'] ?? [], ['printer #' . $pid])))];
            }
            if ($d['legacy']) {
                $flags[] = 'legacy';
            } elseif ($d['loose'] && $withParent && (bool) $it->is_modifier) {   // a non-modifier has no parent line: the printer mapping applies
                $flags[] = 'with_parent';
            } elseif ($d['loose']) {
                $flags[] = 'unassigned';
                $notes[] = 'Printer #' . $pid . ' has no portal station.';
            }
        }
        if (count($cells) >= 2) {
            $flags[] = 'multi_station';
        }
        if (count($kds) >= 2) {
            $flags[] = 'multi_printer';
        }
        if ($kds === []) {
            $flags[] = 'no_kds';
        }
        if (in_array(WorkItemBuilder::RESP_INFORMATION, array_column($cells, 'resp'), true)) {
            $flags[] = 'information';
        }
        foreach ($slots as $s) {
            if ($s['legacy']) {
                $flags[] = 'legacy';
            }
        }
        ksort($cells);

        return ['item_id' => (int) $it->quinos_item_id, 'name' => $it->name, 'category_id' => $it->category_id !== null ? (int) $it->category_id : null,
            'is_modifier' => (bool) $it->is_modifier, 'active' => (bool) $it->active, 'slots' => $slots, 'kds' => $kds, 'cells' => $cells,
            'flags' => array_values(array_unique($flags)), 'notes' => array_values(array_unique($notes))];
    }
}
