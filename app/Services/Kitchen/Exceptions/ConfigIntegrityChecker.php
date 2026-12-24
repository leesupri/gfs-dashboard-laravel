<?php

namespace App\Services\Kitchen\Exceptions;

use App\Services\Kitchen\Routing\PrinterClassification;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Services\Kitchen\Routing\NoPreparationPolicy;
use App\Models\Kitchen\PrinterSnapshot;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Routing\ItemRouting;
use App\Services\Kitchen\Routing\StationMap;
use App\Services\Kitchen\Routing\StationStringDecomposer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Configuration integrity (order-integrity.md, 2; station-routing.md, 5) over the CURRENT local
 * configuration snapshots and the APPLIED portal station mapping. It never reads Quinos.
 *
 * Grouping by probable cause: one exception per configuration cause (a printer, a station and
 * printer pair, a category), never one per item. The affected items are related subjects and are
 * listed in the details, so supervisors see a few causes instead of hundreds of items.
 *
 * Each run evaluates the whole configuration, so an exception that is not detected again has
 * stopped holding: an Open one moves to AutoCleared, a worked one keeps its status. Configuration
 * changes never change any transaction exception.
 */
final class ConfigIntegrityChecker
{
    public const CODES = ['ROUTING_NAME_SUBSTRING', 'ROUTING_NAME_CONCAT_COLLISION', 'ROUTING_NAME_WHITESPACE', 'ROUTING_DUPLICATE_NAME',
        'ROUTING_UNMAPPED_PRINTER', 'ROUTING_KDS_INACTIVE', 'CFG_NO_KDS_PRINTER', 'CFG_KDS_ONLY_SLOT_5_6', 'CFG_KDS_WRONG_STATION',
        'CFG_ONLY_INACTIVE_PRINTERS', 'CFG_NO_PRINTER_NOT_EXCLUDED', 'CFG_MODIFIER_OWN_ROUTING', 'CFG_SLOTS_FULL',
        'CFG_PRINTER_UNKNOWN_REF', 'CFG_PRINTER_NO_TERMINAL', 'CFG_SNAPSHOT_STALE', 'CFG_LEGACY_PRINTER_ROUTED'];

    private string $now;
    private ConfigTimeline $timeline;
    /** @var array<int, PrinterSnapshot> */
    private array $printers = [];
    /** @var array<string, array<string, mixed>> */
    private array $groups = [];
    /** @var array<int, ?string> item names seen in this evaluation */
    private array $names = [];

    public function __construct(private readonly ExceptionRecorder $recorder, private readonly array $cfg)
    {
    }

    /** Detect, record and clear. */
    public function run(string $now): array
    {
        $runId = 'config-' . Carbon::parse($now)->format('YmdHis');
        $eval = $this->evaluate($now);

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($eval, $now, $runId) {
            $results = ['created' => 0, 'observed' => 0, 'recurred' => 0];
            foreach ($eval['detections'] as $d) {
                $results[$this->recorder->observe($d, $now, $runId)]++;
            }
            $cleared = 0;
            $codes = $eval['evidence'] === 'available' ? self::CODES : ['CFG_SNAPSHOT_STALE'];
            $open = ExceptionCase::query()->whereIn('code', $codes)->whereNull('condition_cleared_at')->whereNull('merged_into_id')
                ->whereNotIn('fingerprint', array_keys($eval['detections']) ?: [''])->get();
            foreach ($open as $ex) {
                $this->recorder->conditionCleared($ex, $now, $ex->code === 'CFG_SNAPSHOT_STALE'
                    ? 'The configuration was read again.' : 'The current configuration no longer shows this condition.');
                $cleared++;
            }

            $since = Carbon::parse($now)->subDays(1)->format('Y-m-d H:i:s');
            $grouped = $this->recorder->groupByCause(self::CODES, $since, $now, $runId);

            return ['run' => $runId, 'evidence' => $eval['evidence'], 'detections' => count($eval['detections'])] + $results
                + ['cleared' => $cleared, 'grouped_by_cause' => $grouped, 'items_checked' => $eval['items_checked'], 'excluded_items' => $eval['excluded_items']];
        });
    }

    /**
     * Evaluate without writing. $mode 'proposed' applies the drafts of station $draftStationId (preview only).
     *
     * @return array{detections: array<string, array<string, mixed>>, evidence: string, items_checked: int, excluded_items: int, freshness: array}
     */
    public function evaluate(string $now, string $mode = 'applied', ?int $draftStationId = null): array
    {
        $this->now = $now;
        $this->timeline = new ConfigTimeline();
        $this->groups = [];
        $this->names = [];
        $detections = [];

        $fresh = $this->timeline->freshness((int) $this->cfg['routing']['stale_after_seconds'], $now);
        if ($fresh['state'] !== 'fresh') {
            $detections['CFG_SNAPSHOT_STALE'] = $this->stale($fresh);
        }
        $this->printers = [];
        foreach ($this->timeline->printerHistories() as $id => $h) {
            $last = end($h);
            if ($last->observed_to === null) {
                $this->printers[(int) $id] = $last;
            }
        }
        if ($this->printers === []) {
            return ['detections' => $detections, 'evidence' => 'unavailable', 'items_checked' => 0, 'excluded_items' => 0, 'freshness' => $fresh];
        }

        $mapping = (new StationMap())->mapping($now, $mode, $draftStationId);
        $this->printerChecks($mapping);
        [$checked, $excluded] = $this->itemChecks($mapping);

        foreach ($this->groups as $fp => $g) {
            $detections[$fp] = $this->detection($fp, $g);
        }

        return ['detections' => $detections, 'evidence' => 'available', 'items_checked' => $checked, 'excluded_items' => $excluded, 'freshness' => $fresh];
    }

    // ── Printers ─────────────────────────────────────────────────────────────────────

    private function printerChecks(array $mapping): void
    {
        $byName = [];
        foreach ($this->printers as $id => $p) {
            if ((string) $p->name !== '') {
                $byName[(string) $p->name][] = $id;
            }
        }
        foreach ($byName as $name => $ids) {
            if (count($ids) > 1) {
                $this->add('ROUTING_DUPLICATE_NAME', 'ROUTING_DUPLICATE_NAME|name:' . sha1($name), ['printers' => $ids, 'name' => $name]);
            }
        }

        // Name hazards matter for Kitchen Display records (station text) and Quinos station screens:
        // raised when at least one printer involved is a Kitchen Display printer; all are listed on the diagnostics page.
        foreach (self::nameHazards($this->printers) as $h) {
            $involved = array_merge([$h['printer']], $h['others']);
            if (! array_filter($involved, fn ($id) => $this->printers[$id]->kitchen_display)) {
                continue;
            }
            $key = $h['type'] === 'substring' ? 'ROUTING_NAME_SUBSTRING|printers:' . implode(',', [min($involved), max($involved)])
                : 'ROUTING_NAME_CONCAT_COLLISION|printer:' . $h['printer'];
            $this->add($h['type'] === 'substring' ? 'ROUTING_NAME_SUBSTRING' : 'ROUTING_NAME_CONCAT_COLLISION', $key,
                ['printers' => $involved, 'printer' => $h['printer'], 'others' => $h['others']]);
        }

        foreach ($this->printers as $id => $p) {
            $name = (string) $p->name;
            if ($name !== '' && $name !== trim($name)) {
                $this->add('ROUTING_NAME_WHITESPACE', 'ROUTING_NAME_WHITESPACE|printer:' . $id, ['printers' => [$id]]);
            }
            if ($p->kitchen_display && ! $p->active) {
                $this->add('ROUTING_KDS_INACTIVE', 'ROUTING_KDS_INACTIVE|printer:' . $id, ['printers' => [$id]]);
            }
            // Phase 6C.2B: a printer classified legacy on the portal is expected to have no station (CFG_LEGACY_PRINTER_ROUTED, per item).
            if ($p->kitchen_display && ($mapping[$id] ?? []) === [] && ! PrinterClassification::isLegacy((int) $id)) {
                $this->add('ROUTING_UNMAPPED_PRINTER', 'ROUTING_UNMAPPED_PRINTER|printer:' . $id, ['printers' => [$id]]);
            }
        }
    }

    /**
     * Name hazards among printers: a name contained in another, or equal to other names written together.
     *
     * @param array<int, PrinterSnapshot> $printers
     * @return list<array{type: string, printer: int, others: list<int>}>
     */
    public static function nameHazards(array $printers): array
    {
        $out = [];
        $named = array_filter($printers, static fn ($p) => (string) $p->name !== '');
        foreach ($named as $a => $pa) {
            foreach ($named as $b => $pb) {
                // printer $a's whole name occurs inside the longer name of printer $b
                if ($a !== $b && $pa->name !== $pb->name && str_contains((string) $pb->name, (string) $pa->name)) {
                    $out[] = ['type' => 'substring', 'printer' => (int) $a, 'others' => [(int) $b]];
                }
            }
        }
        $decomposer = new StationStringDecomposer();
        foreach ($named as $id => $p) {
            $others = [];
            foreach ($named as $oid => $o) {
                if ($oid !== $id) {
                    $others[] = ['id' => $oid, 'name' => $o->name, 'kds' => true];
                }
            }
            $d = $decomposer->decompose((string) $p->name, $others);
            $tilings = $d['printer_ids'] !== [] ? [$d['printer_ids']] : $d['candidates'];
            foreach ($tilings as $t) {
                if (count($t) >= 2) {
                    $out[] = ['type' => 'concat', 'printer' => (int) $id, 'others' => array_values(array_map('intval', $t))];
                    break;
                }
            }
        }

        return $out;
    }

    // ── Items ────────────────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: int} items checked, items excluded by a no-preparation rule */
    private function itemChecks(array $mapping): array
    {
        $rules = NoPreparationPolicy::load();
        $routing = new ItemRouting($this->timeline);
        $terminals = $this->timeline->currentTerminals();
        $onTerminal = [];
        $connectAll = false;
        foreach ($terminals as $t) {
            $connectAll = $connectAll || $t->connect_all_printer;
            foreach (ItemRouting::terminalPrinterIds($t) as $pid) {
                $onTerminal[$pid] = true;
            }
        }
        $checked = $excluded = 0;
        ItemRoutingSnapshot::query()->whereNull('observed_to')->where('active', true)->where('sales', true)->orderBy('quinos_item_id')
            ->chunk(1000, function ($items) use (&$checked, &$excluded, $rules, $routing, $mapping, $onTerminal, $connectAll) {
                foreach ($items as $item) {
                    $this->names[(int) $item->quinos_item_id] = $item->name;
                    if ($rules->excluded((int) $item->quinos_item_id, $item->category_id === null ? null : (int) $item->category_id, $item->name)) {
                        $excluded++;
                        continue;
                    }
                    $checked++;
                    $this->itemCheck($item, $routing->analyse($item, null), $mapping, $onTerminal, $connectAll);
                }
            });

        return [$checked, $excluded];
    }

    private function itemCheck(ItemRoutingSnapshot $item, array $a, array $mapping, array $onTerminal, bool $connectAll): void
    {
        $id = (int) $item->quinos_item_id;
        foreach ($a['unknown_printer_ids'] as $pid) {
            $this->add('CFG_PRINTER_UNKNOWN_REF', 'CFG_PRINTER_UNKNOWN_REF|printer:' . $pid, ['printers' => [$pid]], $id);
        }
        if ($a['slot_printer_ids'] === []) {
            if (! $item->is_modifier) {   // a modifier without printers follows its parent
                $cat = $item->category_id === null ? 0 : (int) $item->category_id;
                $this->add('CFG_NO_PRINTER_NOT_EXCLUDED', 'CFG_NO_PRINTER_NOT_EXCLUDED|category:' . $cat, ['category' => $cat], $id);
            }

            return;
        }
        foreach ($a['kds_printer_ids'] as $pid) {
            if (($mapping[$pid] ?? []) === [] && PrinterClassification::isLegacy((int) $pid)) {
                $this->add('CFG_LEGACY_PRINTER_ROUTED', 'CFG_LEGACY_PRINTER_ROUTED|printer:' . $pid, ['printers' => [(int) $pid]], $id);
            }
        }
        if ($a['kds_printer_ids'] === [] && $a['kds_slot56_ids'] !== []) {
            $this->add('CFG_KDS_ONLY_SLOT_5_6', 'CFG_KDS_ONLY_SLOT_5_6|printer:' . $a['kds_slot56_ids'][0], ['printers' => [$a['kds_slot56_ids'][0]]], $id);
        }
        $known = array_values(array_diff($a['slot_printer_ids'], $a['unknown_printer_ids']));
        if ($known !== [] && $a['unknown_printer_ids'] === [] && count($a['inactive_printer_ids']) === count($known)) {
            $set = $known;
            sort($set);
            $this->add('CFG_ONLY_INACTIVE_PRINTERS', 'CFG_ONLY_INACTIVE_PRINTERS|printers:' . implode(',', $set), ['printers' => $set], $id);
        }
        if (! $connectAll) {
            foreach ($a['slots'] as $s) {
                if ($s['known'] && ! $s['kds'] && ! isset($onTerminal[$s['printer_id']])) {
                    $this->add('CFG_PRINTER_NO_TERMINAL', 'CFG_PRINTER_NO_TERMINAL|printer:' . $s['printer_id'], ['printers' => [$s['printer_id']]], $id);
                }
            }
        }
        if ($item->is_modifier && $a['kds_printer_ids'] !== []) {
            $this->add('CFG_MODIFIER_OWN_ROUTING', 'CFG_MODIFIER_OWN_ROUTING|printer:' . $a['kds_printer_ids'][0], ['printers' => [$a['kds_printer_ids'][0]]], $id);
        }
        if ($a['slots_1_4_full']) {
            $this->add('CFG_SLOTS_FULL', 'CFG_SLOTS_FULL', [], $id);
        }

        // Station expectations: only through the applied (or, in a preview, proposed) portal mapping.
        $kdsStations = [];
        foreach ($a['kds_printer_ids'] as $k) {
            foreach ($mapping[$k] ?? [] as $e) {
                if ($e['role'] === 'prepare') {
                    $kdsStations[$e['station']->id] = $k;
                }
            }
        }
        foreach ($a['slots'] as $s) {
            foreach ($mapping[$s['printer_id']] ?? [] as $e) {
                if ($e['role'] !== 'paper_expectation' || isset($kdsStations[$e['station']->id])) {
                    continue;
                }
                $sid = $e['station']->id;
                if ($a['kds_printer_ids'] === []) {
                    $this->add('CFG_NO_KDS_PRINTER', "CFG_NO_KDS_PRINTER|station:{$sid}|printer:{$s['printer_id']}",
                        ['station' => $sid, 'station_name' => $e['station']->name, 'printers' => [$s['printer_id']]], $id);
                } elseif ($kdsStations !== []) {
                    $other = array_values($kdsStations)[0];
                    $this->add('CFG_KDS_WRONG_STATION', "CFG_KDS_WRONG_STATION|station:{$sid}|printer:{$other}",
                        ['station' => $sid, 'station_name' => $e['station']->name, 'printers' => [$other], 'paper_printer' => $s['printer_id']], $id);
                }
            }
        }
    }

    // ── Building detections ──────────────────────────────────────────────────────────

    private function add(string $code, string $fp, array $meta, ?int $itemId = null): void
    {
        $this->groups[$fp] ??= ['code' => $code, 'meta' => $meta, 'items' => []];
        if ($itemId !== null) {
            $this->groups[$fp]['items'][$itemId] = true;
        }
    }

    private function detection(string $fp, array $g): array
    {
        $code = $g['code'];
        $meta = $g['meta'];
        $items = array_keys($g['items']);
        sort($items);
        $max = (int) $this->cfg['routing']['max_detail_items'];
        $printerIds = $meta['printers'] ?? [];
        $pname = fn (int $id) => '"' . ($this->printers[$id]->name ?? ('printer ' . $id)) . '" (#' . $id . ')';
        $plist = implode(', ', array_map($pname, $printerIds));
        $n = count($items);
        $itemNames = $this->itemNames(array_slice($items, 0, 5));
        $sample = $itemNames === [] ? '' : ' For example: ' . implode(', ', $itemNames) . ($n > 5 ? ', …' : '') . '.';

        [$title, $conclusion] = match ($code) {
            'ROUTING_DUPLICATE_NAME' => ["Printers {$plist} share one name", 'Kitchen records name printers, not ids, so these printers cannot be told apart.'],
            'ROUTING_NAME_SUBSTRING' => ["Printer name {$pname($meta['printers'][0])} is part of {$pname($meta['printers'][1])}",
                'A Quinos station screen for the shorter name would also show records of the longer one. Station text is resolved by whole names only.'],
            'ROUTING_NAME_CONCAT_COLLISION' => ["Printer {$pname($meta['printer'])} equals " . implode(' + ', array_map($pname, $meta['others'])),
                'A kitchen record naming this printer reads the same as a record sent to the other printers together. Such records stay ambiguous unless the item routing at send time settles them.'],
            'ROUTING_NAME_WHITESPACE' => ["Printer {$pname($printerIds[0])} has leading or trailing spaces", 'Names are compared exactly; the spaces are part of the name.'],
            'ROUTING_KDS_INACTIVE' => ["Kitchen Display printer {$pname($printerIds[0])} is inactive",
                'Quinos does not check the active flag when it writes kitchen records, so this printer still receives them.'],
            'ROUTING_UNMAPPED_PRINTER' => ["Kitchen Display printer {$pname($printerIds[0])} has no portal station",
                'No applied station assignment covers this printer, so its kitchen records belong to no station.'],
            'CFG_PRINTER_UNKNOWN_REF' => ["{$n} item(s) use printer #{$printerIds[0]}, which is not in the printer configuration",
                'The printer id is not in any current printer snapshot.' . $sample],
            'CFG_NO_PRINTER_NOT_EXCLUDED' => ["{$n} active item(s) with no printer in " . ($meta['category'] ? 'category #' . $meta['category'] : 'no category'),
                'Active sales items with no printer in Printer 1-6, no no-preparation rule, and not modifiers.' . $sample],
            'CFG_KDS_ONLY_SLOT_5_6' => ["{$n} item(s) have Kitchen Display printer {$plist} only in Printer 5-6",
                'Quinos reads Kitchen Display printers from Printer 1-4 only, so these items produce no kitchen record.' . $sample],
            'CFG_ONLY_INACTIVE_PRINTERS' => ["{$n} item(s) use only inactive printer(s) {$plist}",
                'Every printer in these items\' slots is inactive. Inactive is not proof that Kitchen Display routing is off: Quinos does not check the active flag when it writes kitchen records.' . $sample],
            'CFG_LEGACY_PRINTER_ROUTED' => ["{$n} item(s) still route to legacy printer {$plist}",
                'The printer is classified legacy on the portal and has no station, but it is a Kitchen Display printer in these items\' Printer 1-4, so Quinos still writes kitchen records for it. Those records create no station work; a missing record is still investigated.' . $sample],
            'CFG_PRINTER_NO_TERMINAL' => ["{$n} item(s) print to {$plist}, which no POS terminal lists",
                'The printer is in no terminal\'s Printer 1-10, so no item ticket is printed to it from any terminal.' . $sample],
            'CFG_MODIFIER_OWN_ROUTING' => ["{$n} modifier(s) route to Kitchen Display printer {$plist}",
                'These modifiers produce their own kitchen line instead of appearing in the parent\'s modifiers.' . $sample],
            'CFG_SLOTS_FULL' => ["{$n} item(s) have Printer 1-4 all used", 'No Kitchen Display printer can be added to these items without replacing one.' . $sample],
            'CFG_NO_KDS_PRINTER' => ["{$n} item(s) expected at {$meta['station_name']} have no Kitchen Display route",
                "Paper printer {$plist} is mapped to {$meta['station_name']} as a paper expectation, but no Printer 1-4 slot holds a Kitchen Display printer mapped to that station. No kitchen record can appear for these items." . $sample],
            'CFG_KDS_WRONG_STATION' => ["{$n} item(s) expected at {$meta['station_name']} reach Kitchen Display printer {$plist}",
                "The items are expected at {$meta['station_name']} through paper printer {$pname($meta['paper_printer'])}, but their Kitchen Display printer is mapped to another station." . $sample],
            default => [$code, ''],
        };

        $findings = [];
        foreach ($printerIds as $pid) {
            $p = $this->printers[$pid] ?? null;
            if ($p !== null) {
                $findings[] = ['finding_code' => 'PRINTER_CONFIG', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                    'summary' => sprintf('Printer #%d "%s": active %d, Kitchen Display %d, expo %d (configuration snapshot).', $pid, $p->name, $p->active, $p->kitchen_display, $p->expo),
                    'source_table' => 'kitchen_printer_snapshots', 'source_id' => $p->id, 'observed_at' => $p->observed_from->format('Y-m-d H:i:s'),
                    'suggested_steps' => ['Open the printer in Printer inventory to see its items, terminals and history.']];
            }
        }
        if ($items !== []) {
            $findings[] = ['finding_code' => 'ITEMS_AFFECTED', 'evidence_class' => 'confirmed', 'source_kind' => 'quinos_snapshot',
                'summary' => "{$n} active sales item(s) in the current item configuration: " . implode(', ', $this->itemNames(array_slice($items, 0, 12))) . ($n > 12 ? ', …' : '') . '.',
                'source_table' => 'kitchen_item_routing_snapshots', 'observed_at' => $this->now,
                'suggested_steps' => ['Open Routing diagnostics filtered to this cause to see every item and its slots.']];
        }
        // Inactive printers and unknown printer ids: what Quinos does with them was not verified, so the conclusion is uncertain.
        $unverified = in_array($code, ['CFG_ONLY_INACTIVE_PRINTERS', 'CFG_PRINTER_UNKNOWN_REF'], true);
        $findings[] = ['finding_code' => $code, 'evidence_class' => $unverified ? 'uncertain' : 'inferred', 'source_kind' => 'rule', 'summary' => $conclusion,
            'source_table' => 'kitchen_item_routing_snapshots', 'rule_code' => $code, 'rule_version' => 1, 'observed_at' => $this->now];
        if ($code === 'CFG_ONLY_INACTIVE_PRINTERS') {
            $findings[] = ['finding_code' => 'PAPER_INACTIVE_UNVERIFIED', 'evidence_class' => 'unavailable', 'source_kind' => 'rule',
                'summary' => 'Whether Quinos still prints paper to an inactive printer was not verified. This is not reported as a missing paper route.',
                'rule_code' => 'PAPER_INACTIVE_UNVERIFIED', 'rule_version' => 1, 'observed_at' => $this->now,
                'suggested_steps' => ['Ask the kitchen whether tickets still arrive from these printers.']];
        }
        if ($code === 'CFG_PRINTER_UNKNOWN_REF') {
            $findings[] = ['finding_code' => 'UNKNOWN_PRINTER_UNVERIFIED', 'evidence_class' => 'unavailable', 'source_kind' => 'rule',
                'summary' => 'What Quinos does with a printer id that has no printer row (paper or Kitchen Display) was not verified. It is reported as unverified configuration, not as a missing route.',
                'rule_code' => 'UNKNOWN_PRINTER_UNVERIFIED', 'rule_version' => 1, 'observed_at' => $this->now,
                'suggested_steps' => ['Ask the Quinos administrator whether the printer was deleted or renumbered.']];
        }

        $subjects = [];
        foreach ($printerIds as $pid) {
            $subjects[] = ['type' => 'printer', 'id' => (int) $pid];
        }
        if (isset($meta['station'])) {
            $subjects[] = ['type' => 'station', 'id' => (int) $meta['station']];
        }
        if (isset($meta['category'])) {
            $subjects[] = ['type' => 'category', 'id' => (int) $meta['category']];
        }
        // Items are related subjects: the cause is the subject, so items joining or leaving never count as a recurrence.
        foreach ($items as $i) {
            $subjects[] = ['type' => 'item', 'id' => $i, 'role' => 'related'];
        }

        return ['code' => $code, 'fingerprint' => $fp, 'title' => mb_substr($title, 0, 250), 'subject_at' => null,
            'station' => $meta['station_name'] ?? ($printerIds !== [] ? (string) ($this->printers[$printerIds[0]]->name ?? null) : null),
            'subjects' => $subjects,
            'details' => array_filter(['cause' => $meta, 'cause_key' => self::causeKey($code, $meta), 'item_count' => $n, 'items' => array_slice($items, 0, $max)],
                static fn ($v) => $v !== [] && $v !== null),
            'findings' => $findings];
    }

    /** The probable configuration cause shared by exceptions of different codes (grouped under ROUTING_CAUSE). */
    public static function causeKey(string $code, array $meta): ?string
    {
        $printers = $meta['printers'] ?? [];

        return match (true) {
            $code === 'CFG_NO_PRINTER_NOT_EXCLUDED' => 'rule:no_printer',
            $code === 'ROUTING_DUPLICATE_NAME' => 'name:' . sha1((string) ($meta['name'] ?? '')),
            isset($meta['station']) => 'station:' . $meta['station'],
            $code === 'ROUTING_NAME_CONCAT_COLLISION' => 'printer:' . $meta['printer'],
            count($printers) === 1 => 'printer:' . $printers[0],
            count($printers) > 1 => 'printers:' . implode(',', $printers),
            default => null,
        };
    }

    private function stale(array $fresh): array
    {
        $summary = $fresh['last_success_at'] === null
            ? 'The printer, item and terminal configuration has never been read by the collector.'
            : 'The configuration was last read at ' . $fresh['last_success_at'] . ' (' . ExceptionRecorder::duration((int) $fresh['age_seconds']) . ' ago).';

        return ['code' => 'CFG_SNAPSHOT_STALE', 'fingerprint' => 'CFG_SNAPSHOT_STALE', 'origin' => 'collector',
            'title' => $fresh['last_success_at'] === null ? 'Configuration never read' : 'Configuration last read ' . Carbon::parse($fresh['last_success_at'])->format('d M H:i'),
            'subject_at' => $fresh['last_success_at'], 'details' => ['last_success_at' => $fresh['last_success_at']],
            'findings' => [['finding_code' => 'CONFIG_EVIDENCE_AGE', 'evidence_class' => $fresh['last_success_at'] === null ? 'unavailable' : 'outside_coverage',
                'source_kind' => 'portal_record', 'summary' => $summary . ' Routing checks use the last snapshot, which may no longer match Quinos.',
                'source_table' => 'kitchen_collector_state', 'observed_at' => $this->now]]];
    }

    /** @return list<string> */
    private function itemNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return array_map(fn ($id) => ($this->names[$id] ?? 'item') . ' (#' . $id . ')', $ids);
    }
}
