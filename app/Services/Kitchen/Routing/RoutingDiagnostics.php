<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\TerminalSnapshot;
use App\Services\Kitchen\Exceptions\ConfigIntegrityChecker;
use Illuminate\Support\Carbon;

/**
 * Routing diagnostics over the LOCAL configuration snapshots (station-routing.md, 5). Read-only;
 * no Quinos connection. Kitchen Display routing (Printer 1-4 with kitchenDisplay) and paper-ticket
 * routing (Printer 1-6 on the sending terminal's Printer 1-10) are always shown separately: a
 * missing Kitchen Display route is never a missing paper route.
 */
final class RoutingDiagnostics
{
    /** Item issues, in display order: [label, help]. */
    public const ISSUES = [
        'no_printer' => ['No ticket route', 'Active sales item with no printer in Printer 1-6, not a modifier, and no no-preparation rule: no kitchen ticket is expected from it.'],
        'no_kds' => ['No Kitchen Display route', 'It prints paper but has no Kitchen Display printer in Printer 1-4, so it produces no kitchen record. This is not a missing paper route.'],
        'kds_slot56' => ['Kitchen Display only in Printer 5-6', 'Quinos reads Kitchen Display printers from Printer 1-4 only.'],
        'unknown_printer' => ['Unknown printer', 'A slot holds a printer id that is not in the printer configuration.'],
        'inactive_printer' => ['Inactive printer referenced', 'A slot holds an inactive printer. Quinos still writes kitchen records for an inactive Kitchen Display printer; paper behaviour is not verified.'],
        'no_terminal' => ['Printer on no terminal', 'A paper printer in its slots is in no terminal\'s Printer 1-10, so no ticket prints to it.'],
        'modifier_route' => ['Modifier with own Kitchen Display route', 'Produces its own kitchen line instead of appearing with its parent.'],
        'slots_full' => ['Printer 1-4 full', 'No Kitchen Display printer can be added without replacing one.'],
        'unexpected_record' => ['Kitchen record despite routing', 'The last check found kitchen records that the routing at send time does not explain (TXN_ROUTING_UNCERTAIN).'],
    ];

    private ConfigTimeline $timeline;
    private ItemRouting $routing;
    private StationMap $map;

    public function __construct(private readonly array $cfg)
    {
        $this->timeline = new ConfigTimeline();
        $this->routing = new ItemRouting($this->timeline);
        $this->map = new StationMap();
    }

    public function timeline(): ConfigTimeline
    {
        return $this->timeline;
    }

    public function map(): StationMap
    {
        return $this->map;
    }

    public function freshness(): array
    {
        return $this->timeline->freshness((int) $this->cfg['routing']['stale_after_seconds'], Carbon::now()->format('Y-m-d H:i:s'));
    }

    /** @return array<int, PrinterSnapshot> printers present in the latest configuration read */
    public function presentPrinters(): array
    {
        return array_filter($this->timeline->currentPrinters(), static fn ($p) => $p->observed_to === null);
    }

    /** @return array<string, TerminalSnapshot> */
    public function terminals(): array
    {
        return $this->timeline->currentTerminals();
    }

    // ── Printers ─────────────────────────────────────────────────────────────────────

    /**
     * Printer inventory: one row per printer ever observed (removed printers last).
     *
     * @return list<array<string, mixed>>
     */
    public function printers(): array
    {
        $items = ItemRoutingSnapshot::query()->whereNull('observed_to')->where('active', true)->get();
        $counts = [];
        foreach ($items as $it) {
            foreach (range(1, 6) as $slot) {
                $pid = $it->{"printer{$slot}_id"};
                if ($pid !== null) {
                    $counts[(int) $pid][$slot <= 4 ? 'slot14' : 'slot56'] = ($counts[(int) $pid][$slot <= 4 ? 'slot14' : 'slot56'] ?? 0) + 1;
                }
            }
        }
        $terminals = $this->terminalUse();
        $mapping = $this->map->mapping();
        $drafts = $this->map->mapping(null, 'proposed');
        $hazards = [];
        foreach (ConfigIntegrityChecker::nameHazards($this->presentPrinters()) as $h) {
            $hazards[$h['printer']][] = $h;
            foreach ($h['others'] as $o) {
                $hazards[$o][] = $h;
            }
        }

        $rows = [];
        foreach ($this->timeline->printerHistories() as $id => $history) {
            $p = end($history);
            $rows[] = ['id' => (int) $id, 'snapshot' => $p, 'present' => $p->observed_to === null, 'versions' => count($history),
                'items_14' => $counts[$id]['slot14'] ?? 0, 'items_56' => $counts[$id]['slot56'] ?? 0,
                'terminals' => $terminals[$id] ?? [], 'stations' => $mapping[$id] ?? [],
                'draft_stations' => array_values(array_filter($drafts[$id] ?? [], static fn ($e) => $e['assignment']->state === 'draft')),
                'hazards' => $hazards[$id] ?? []];
        }
        usort($rows, static fn ($a, $b) => [! $a['present'], $a['id']] <=> [! $b['present'], $b['id']]);

        return $rows;
    }

    /** @return array<int, list<array{terminal: string, slot: int|string}>> printer id => terminals listing it */
    public function terminalUse(): array
    {
        $out = [];
        foreach ($this->terminals() as $name => $t) {
            foreach (range(1, 10) as $i) {
                if ($t->{"printer{$i}_id"} !== null) {
                    $out[(int) $t->{"printer{$i}_id"}][] = ['terminal' => (string) $name, 'slot' => $i];
                }
            }
            if ($t->checker_printer_id !== null) {
                $out[(int) $t->checker_printer_id][] = ['terminal' => (string) $name, 'slot' => 'checker'];
            }
        }

        return $out;
    }

    // ── Items ────────────────────────────────────────────────────────────────────────

    /**
     * Item routing rows for the current configuration, filtered.
     *
     * @param array{q?: ?string, category?: ?string, department?: ?string, printer?: ?string, terminal?: ?string, station?: ?string, issue?: ?string, all?: bool} $f
     * @return array{rows: list<array<string, mixed>>, counts: array<string, int>, departments: list<string>, categories: list<int>, total: int}
     */
    public function items(array $f): array
    {
        $rules = NoPreparationPolicy::load();
        $terminals = $this->terminals();
        $connectAll = array_filter($terminals, static fn ($t) => $t->connect_all_printer) !== [];
        $onTerminal = $this->terminalUse();
        $mapping = $this->map->mapping();
        $departments = $this->departments();
        $unexpected = $this->unexpectedRecordItems();
        // Phase 6C.2C: the routing rules in force now (item over category, a printer over any printer).
        $routingRules = RoutingRules::load();
        $nowAt = \Illuminate\Support\Carbon::now()->format('Y-m-d H:i:s');
        $stationsById = $this->map->stations();

        $rows = [];
        $counts = array_fill_keys(array_keys(self::ISSUES), 0);
        // Terminal Printer 1-10 sets, once (paper: item Printer 1-6 on the terminal; connect-all terminals are undetermined, never routed).
        $termSets = [];
        foreach ($terminals as $name => $t) {
            if (! $t->connect_all_printer) {
                $termSets[(string) $name] = array_flip(ItemRouting::terminalPrinterIds($t));
            }
        }
        $total = ItemRoutingSnapshot::query()->whereNull('observed_to')->count();
        $items = ItemRoutingSnapshot::query()->whereNull('observed_to')
            ->when(! ($f['all'] ?? false), fn ($q) => $q->where('active', true)->where('sales', true))->orderBy('quinos_item_id')->get();
        foreach ($items as $item) {
            $id = (int) $item->quinos_item_id;
            $a = $this->routing->analyse($item, null);
            $excluded = $rules->excludedBy($id, $item->category_id === null ? null : (int) $item->category_id, $item->name);
            $paperTerminals = [];
            foreach ($termSets as $name => $set) {
                foreach ($a['slot_printer_ids'] as $pid) {
                    if (isset($set[$pid])) {
                        $paperTerminals[] = $name;
                        break;
                    }
                }
            }
            $stations = [];
            $applied = [];
            foreach ($a['slot_printer_ids'] as $pid) {
                $rule = in_array($pid, $a['kds_printer_ids'], true)
                    ? $routingRules->match($id, $item->category_id === null ? null : (int) $item->category_id, (int) $pid, $nowAt) : null;
                if ($rule !== null) {
                    $applied[$rule->id] = $rule;
                    if ($rule->action !== 'station') {
                        continue;   // excluded, or placed with its parent line
                    }
                    $st = $stationsById[(int) $rule->station_id] ?? null;
                    if ($st !== null && $st->status === 'active') {
                        $stations[$st->id] = $st;
                        continue;
                    }
                    // the rule's station is not active: the printer mapping applies, as in WorkItemBuilder
                }
                foreach ($mapping[$pid] ?? [] as $e) {
                    $stations[$e['station']->id] = $e['station'];
                }
            }
            $issues = [];
            if ($excluded === null) {
                if ($a['slot_printer_ids'] === [] && ! $item->is_modifier) {
                    $issues[] = 'no_printer';
                }
                if ($a['slot_printer_ids'] !== [] && $a['kds_printer_ids'] === []) {
                    $issues[] = 'no_kds';
                }
                if ($a['kds_printer_ids'] === [] && $a['kds_slot56_ids'] !== []) {
                    $issues[] = 'kds_slot56';
                }
                if ($a['unknown_printer_ids'] !== []) {
                    $issues[] = 'unknown_printer';
                }
                if ($a['inactive_printer_ids'] !== []) {
                    $issues[] = 'inactive_printer';
                }
                if (! $connectAll && array_filter($a['slots'], static fn ($s) => $s['known'] && ! $s['kds'] && ! isset($onTerminal[$s['printer_id']])) !== []) {
                    $issues[] = 'no_terminal';
                }
                if ($item->is_modifier && $a['kds_printer_ids'] !== []) {
                    $issues[] = 'modifier_route';
                }
                if ($a['slots_1_4_full']) {
                    $issues[] = 'slots_full';
                }
            }
            if (isset($unexpected[$id])) {
                $issues[] = 'unexpected_record';
            }
            $row = ['item' => $item, 'id' => $id, 'analysis' => $a, 'excluded' => $excluded, 'paper_terminals' => $paperTerminals,
                'stations' => array_values($stations), 'rules' => array_values($applied), 'department' => $departments[$id] ?? [],
                'department_unavailable' => ($departments[$id] ?? []) === [] && isset($this->unavailable[$id]), 'issues' => $issues,
                'unexpected' => $unexpected[$id] ?? 0];
            if (! $this->matches($row, $f)) {
                continue;
            }
            foreach ($issues as $i) {
                $counts[$i]++;
            }
            if (($f['issue'] ?? '') !== '' && ! in_array($f['issue'], $issues, true)) {
                continue;
            }
            $rows[] = $row;
        }

        $allDepartments = array_values(array_unique(array_merge(...array_values($departments ?: [[]]))));
        sort($allDepartments);
        $categories = $items->pluck('category_id')->filter()->unique()->sort()->values()->all();

        return ['rows' => $rows, 'counts' => $counts, 'departments' => $allDepartments, 'categories' => $categories, 'total' => $total];
    }

    private function matches(array $row, array $f): bool
    {
        $item = $row['item'];
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '' && ! (ctype_digit($q) ? (string) $row['id'] === $q : stripos((string) $item->name, $q) !== false)) {
            return false;
        }
        if (($f['category'] ?? '') !== '' && (string) $item->category_id !== (string) $f['category']) {
            return false;
        }
        if (($f['department'] ?? '') !== '' && ! in_array($f['department'], $row['department'], true)) {
            return false;
        }
        if (($f['printer'] ?? '') !== '' && ! in_array((int) $f['printer'], $row['analysis']['slot_printer_ids'], true)) {
            return false;
        }
        if (($f['terminal'] ?? '') !== '' && ! in_array($f['terminal'], $row['paper_terminals'], true)) {
            return false;
        }
        if (($f['station'] ?? '') !== '' && ! in_array((int) $f['station'], array_map(static fn ($s) => (int) $s->id, $row['stations']), true)) {
            return false;
        }

        return true;
    }

    /**
     * Item id => genuine departments recorded on its sales lines (departments exist only there). Phase 6D reliability (P8):
     * a transfer remark Quinos wrote into the column is not a department and is never listed; the item's
     * unavailableDepartment() is then true.
     *
     * @return array<int, list<string>>
     */
    public function departments(): array
    {
        $out = [];
        $this->unavailable = [];
        foreach (SalesLineSnapshot::query()->whereNotNull('quinos_item_id')->whereNotNull('department')->where('department', '!=', '')
            ->select('quinos_item_id', 'department')->distinct()->get() as $r) {
            $d = \App\Services\Kitchen\Privacy\QuinosText::department($r->department);
            if ($d['status'] === 'recorded') {
                if (! in_array($d['department'], $out[(int) $r->quinos_item_id] ?? [], true)) {
                    $out[(int) $r->quinos_item_id][] = $d['department'];
                }
            } elseif ($d['status'] === 'unavailable') {
                $this->unavailable[(int) $r->quinos_item_id] = true;
            }
        }

        return $out;
    }

    /** @var array<int, true> item ids with a sales line whose department column held something that is not a department */
    private array $unavailable = [];

    /** @return array<int, int> item id => kitchen records not explained by the routing at send time (from the last check run) */
    private function unexpectedRecordItems(): array
    {
        $ids = ExceptionCase::query()->where('code', 'TXN_ROUTING_UNCERTAIN')->whereNull('merged_into_id')
            ->where('fingerprint', 'like', 'TXN_ROUTING_UNCERTAIN|source_line:%')->pluck('id');
        if ($ids->isEmpty()) {
            return [];
        }

        return ExceptionSubject::query()->whereIn('exception_id', $ids)->where('subject_type', 'item')
            ->selectRaw('subject_id, COUNT(*) AS n')->groupBy('subject_id')->pluck('n', 'subject_id')->map(fn ($n) => (int) $n)->all();
    }

    // ── Station strings ──────────────────────────────────────────────────────────────

    /**
     * Every station text seen on kitchen records, resolved with the printer names known at its most
     * recent send. The resolver is used without item routing here, so ambiguity is shown as it is.
     *
     * @return list<array<string, mixed>>
     */
    public function stationStrings(?string $q = null): array
    {
        $resolver = new StationResolver($this->timeline, $this->map);
        $rows = [];
        $query = SourceLine::query()->selectRaw('station_raw, printer_name_raw, COUNT(*) AS n, MIN(source_created_at) AS first_at, MAX(source_created_at) AS last_at')
            ->groupBy('station_raw', 'printer_name_raw')->orderByDesc('n');
        foreach ($query->limit(500)->get() as $r) {
            $res = $resolver->resolve($r->station_raw, $r->printer_name_raw, $r->last_at ? Carbon::parse($r->last_at)->format('Y-m-d H:i:s') : null);
            if ($q !== null && $q !== '' && stripos($res['raw'], $q) === false) {
                continue;
            }
            $rows[] = ['station_raw' => $r->station_raw, 'printer_name_raw' => $r->printer_name_raw, 'lines' => (int) $r->n,
                'first_at' => $r->first_at, 'last_at' => $r->last_at, 'resolution' => $res];
        }

        return $rows;
    }

    // ── Terminals ────────────────────────────────────────────────────────────────────

    /**
     * Terminal names on sales lines compared with the terminal configuration. A sales line terminal
     * with no configuration snapshot has no known paper printers.
     *
     * @return array{configured: array<string, TerminalSnapshot>, seen: list<array{terminal: string, lines: int, last_at: ?string, configured: bool, trimmed_match: ?string}>}
     */
    public function terminalMappings(): array
    {
        $configured = $this->terminals();
        $seen = [];
        foreach (SalesLineSnapshot::query()->whereNotNull('terminal')->selectRaw('terminal, COUNT(*) AS n, MAX(source_created_at) AS last_at')
            ->groupBy('terminal')->orderByDesc('n')->limit(200)->get() as $r) {
            $name = (string) $r->terminal;
            $trimmed = null;
            if (! isset($configured[$name])) {
                foreach (array_keys($configured) as $c) {
                    if (trim((string) $c) === trim($name)) {
                        $trimmed = (string) $c;
                    }
                }
            }
            $seen[] = ['terminal' => $name, 'lines' => (int) $r->n, 'last_at' => $r->last_at, 'configured' => isset($configured[$name]), 'trimmed_match' => $trimmed];
        }

        return ['configured' => $configured, 'seen' => $seen];
    }

    /** Visible form of a name: leading and trailing spaces shown as ·. */
    public static function visible(?string $name): string
    {
        if ($name === null || $name === '') {
            return '—';
        }
        preg_match('/^( *)(.*?)( *)$/s', $name, $m);

        return str_repeat('·', strlen($m[1])) . $m[2] . str_repeat('·', strlen($m[3]));
    }

    /** @param array<int, PrinterSnapshot> $printers */
    public static function names(array $ids, array $printers): string
    {
        return $ids === [] ? '—' : implode(', ', array_map(static fn ($id) => self::visible($printers[$id]->name ?? null) . ' (#' . $id . ')', $ids));
    }
}
