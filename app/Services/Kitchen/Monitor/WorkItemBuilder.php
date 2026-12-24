<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Routing\RoutingRules;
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
 *
 * Routing rules (Phase 6C.2C, RoutingRules): a rule in force when the line was sent decides for the printers it
 * matches (item rule over category rule; a rule for one printer over a rule for any printer). Station: the line goes
 * to the rule's station. Exclude: no station work for that printer. Follow parent and instruction: the line joins the
 * stations its parent line was placed at. A rule needs evidence of the item (an item link of pass 1-2 or confirmed):
 * without it the printer mapping applies and nothing is guessed. The rule is recorded on the work item.
 *
 * Responsibility (Phase 6C.2F, phase6c2f-implementation.md Part C): each station placement is preparation required or
 * information only (printer role "information", or a rule with responsibility information). Information only is stored
 * as workflow_mode observation + coord_role observer with basis "information_only": shown at the station, never blocks
 * Expo, no overdue alert, no preparation progress. When one station gets a line by several routes, preparation wins and
 * there is still one work item. Conflicting rules leave the printer unresolved (unassigned, routing_status rule_conflict).
 */
final class WorkItemBuilder
{
    private ConfigTimeline $timeline;
    private ?StationResolver $resolver = null;
    /** @var list<CoveragePeriod>|null */
    private ?array $periods = null;
    private RoutingRules $rules;
    /** @var array<int, array{item: ?int, category: ?int, basis: string}> */
    private array $subjects = [];
    /** @var array<int, list<array{station_id: int, station_key: int, resp: ?string}>> stations of placed lines, keyed by Quinos kitchen line id */
    private array $placedByQuinos = [];
    /** @var array<int, ?string> Phase 6C.2F: Quinos order type by source order id, read only when a rule depends on it */
    private array $orderTypes = [];
    /** @var array<int, true>|null Phase 6C.3 Part A: legacy printer ids, read once per run (never once per line) */
    private ?array $legacyIds = null;

    public function __construct(private readonly int $tolerance = 120)
    {
        $this->timeline = new ConfigTimeline();
        $this->rules = RoutingRules::none();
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
     * Create work items for kitchen lines collected since the last run.
     *
     * Phase 6C.2F: explicit insertion, never INSERT IGNORE. In one transaction (a savepoint inside the collector cycle):
     *  1. the builder lock (a locking read of the `work_items` collector-state row) serialises every builder (the
     *     collector cycle, the Monitor feed catching up, kitchen:check), so two never place the same lines at once;
     *  2. the (line, station) pairs that already exist for the batch are read with a locking read (the latest committed
     *     rows, whatever the transaction's snapshot), in bounded chunks, and those placements are left alone: existing
     *     work, its progress, settings, history and supervisor decisions are never touched;
     *  3. every new row is validated (WorkItemIntegrity) and inserted with a plain INSERT.
     * A row that fails validation, a database error or an unexpected unique-key conflict throws: the transaction (and the
     * collector cycle around it) rolls back and nothing is skipped silently. The unique key (source_line_id, station_key)
     * stays as the last safeguard. Idempotent: a repeated run finds the pairs and inserts nothing.
     *
     * @return array{lines: int, created: int, unassigned: int, existing: int}
     */
    public function sync(string $now, int $limit = 2000, ?KitchenSettings $settings = null): array
    {
        $db = DB::connection((string) config('kitchen.app_connection'));

        return $db->transaction(function () use ($db, $now, $limit, $settings) {
            $this->lockBuilder($db);

            return $this->syncLocked($db, $now, $limit, $settings);
        });
    }

    /** The collector-state row that serialises work-item builders across processes. */
    public const LOCK_STREAM = 'work_items';

    /** Rows per INSERT statement, and line ids per existence query. */
    public const INSERT_CHUNK = 200;

    public const EXISTING_CHUNK = 500;

    private function lockBuilder(\Illuminate\Database\ConnectionInterface $db): void
    {
        $read = fn () => $db->table('kitchen_collector_state')->where('stream', self::LOCK_STREAM)->lockForUpdate()->first(['stream']);
        if ($read() !== null) {
            return;
        }
        try {
            $stamp = Carbon::now()->format('Y-m-d H:i:s');
            $db->table('kitchen_collector_state')->insert(['stream' => self::LOCK_STREAM, 'consecutive_failures' => 0, 'created_at' => $stamp, 'updated_at' => $stamp]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // created by a concurrent builder a moment ago: wait for its lock below
        }
        $read();
    }

    /** @return array{lines: int, created: int, unassigned: int, existing: int} */
    private function syncLocked(\Illuminate\Database\ConnectionInterface $db, string $now, int $limit, ?KitchenSettings $snapshot): array
    {
        $from = (int) WorkItem::query()->max('source_line_id');
        $lines = SourceLine::query()->where('id', '>', $from)->where(fn ($q) => $q->where('quantity_sent', '>', 0)->orWhereNull('quantity_sent'))
            ->orderBy('id')->limit($limit)->get();
        if ($lines->isEmpty()) {
            return ['lines' => 0, 'created' => 0, 'unassigned' => 0, 'existing' => 0];
        }
        // Fresh per run: the collector process is long-running, and configuration, mapping and coverage change.
        $this->timeline = new ConfigTimeline();
        $this->resolver = new StationResolver($this->timeline, new StationMap());
        $this->periods = null;
        $this->legacyIds = null;
        $ruleColumn = RoutingRules::tablesReady();
        $this->prepareRules($lines, RoutingRules::load());
        $expected = $this->expectedKds($lines->pluck('id')->all());
        $modes = WorkItem::modeReady() && Acknowledgement::phase4();
        $coordination = $modes && WorkItem::coordinationReady();
        $service = $coordination && WorkItem::serviceReady();
        // Phase 6C.2G: the settings snapshot of the caller's cycle (the collector refreshes it at the start of each cycle;
        // kitchen:check passes the one its checkers use), or, from a standalone caller, a fresh read inside this run's
        // transaction. Never the container's instance as such: it caches its rows for its scope, which in the long-running
        // collector process is the whole run (~50 s), so a mode changed by staff would still be recorded on new work.
        $settings = $modes ? ($snapshot ?? new KitchenSettings()) : null;
        $policy = [];
        $servicePolicy = [];
        $kinds = $coordination ? \App\Models\Kitchen\Station::query()->pluck('kind', 'id')->all() : [];
        $tracks = [];
        $rows = [];
        $unassigned = 0;
        foreach ($lines as $line) {
            [$eligible, $basis, $delay] = $this->timing($line);
            $base = ['source_line_id' => (int) $line->id, 'source_order_id' => $line->source_order_id === null ? null : (int) $line->source_order_id, 'eligible_at' => $eligible,
                'timing_basis' => $basis, 'prep_delay_seconds' => $delay, 'status' => 'pending', 'version' => 1, 'created_at' => $now, 'updated_at' => $now];
            foreach ($this->place($line, $expected[$line->id] ?? null) as $p) {
                if (! $ruleColumn) {
                    unset($p['routing_rule_id']);   // the migration has not run: rules cannot exist, nothing is recorded
                }
                // Phase 6C.2F: information only is recorded with the existing columns: observation (no acknowledgement, no
                // preparation, no overdue alert) and observer (never holds back Expo, never counted as preparation work).
                $info = ($p['responsibility'] ?? null) === self::RESP_INFORMATION && (int) $p['station_key'] > 0;
                unset($p['responsibility']);
                if ($modes) {
                    $sid = (int) $p['station_key'];
                    // Phase 6C.2B: the station's operating mode (observation only, acknowledgement only or full workflow).
                    $mode = $sid > 0 ? ($tracks[$sid] ??= $settings->workflowMode($sid)) : null;
                    $p += $info ? ['workflow_mode' => WorkItem::MODE_OBSERVATION, 'workflow_mode_basis' => self::INFORMATION_BASIS]
                        : ['workflow_mode' => $mode, 'workflow_mode_basis' => $mode === null ? null : 'configured_at_creation'];
                }
                if ($coordination) {
                    $sid = (int) $p['station_key'];
                    $p += $sid > 0 ? ($policy[$sid] ??= self::coordinationAtCreation($settings, $sid, $kinds[$sid] ?? null, $settings->workflowMode($sid)))
                        : ['coord_role' => null, 'release_mode' => null, 'ack_completes' => null, 'coordination_basis' => null];
                    if ($info) {
                        $p['coord_role'] = WorkItem::ROLE_OBSERVER;
                        $p['coordination_basis'] = self::INFORMATION_BASIS;
                    }
                }
                if ($service) {
                    $sid = (int) $p['station_key'];
                    $p += $sid > 0 ? ($servicePolicy[$sid] ??= self::serviceAtCreation($settings, $sid)) : ['service_mode' => null, 'service_basis' => null];
                }
                $rows[] = $base + $p;
                $unassigned += (int) ($p['station_key'] === WorkItem::UNASSIGNED);
            }
        }
        // Phase 6C.2C: hold nothing between runs (the collector process is long-running).
        $this->placedByQuinos = [];
        $this->subjects = [];
        $this->rules = RoutingRules::none();
        $this->legacyIds = null;

        // Phase 6C.2F: the placements that already exist (latest committed rows, locking read) are kept as they are.
        $existing = [];
        foreach (array_chunk($lines->pluck('id')->all(), self::EXISTING_CHUNK) as $ids) {
            foreach ($db->table('kitchen_work_items')->whereIn('source_line_id', $ids)->lockForUpdate()->get(['source_line_id', 'station_key']) as $w) {
                $existing[$w->source_line_id . ':' . $w->station_key] = true;
            }
        }
        $new = [];
        $kept = 0;
        foreach ($rows as $r) {
            $key = $r['source_line_id'] . ':' . $r['station_key'];
            if (isset($existing[$key])) {
                $kept++;
                $unassigned -= (int) ($r['station_key'] === WorkItem::UNASSIGNED);
                continue;
            }
            if (isset($new[$key])) {
                throw new WorkItemIntegrityException("Two placements of kitchen line {$r['source_line_id']} at station key {$r['station_key']} in one run.");
            }
            $new[$key] = WorkItemIntegrity::row($r);
        }
        foreach (array_chunk(array_values($new), self::INSERT_CHUNK) as $chunk) {
            $db->table('kitchen_work_items')->insert($chunk);   // plain INSERT: any conflict or invalid value fails the transaction
        }

        return ['lines' => $lines->count(), 'created' => count($new), 'unassigned' => $unassigned, 'existing' => $kept];
    }

    /**
     * Phase 6C.2C, preview only: where these kitchen lines would be placed under the given rules, with the station
     * mapping in force when each was sent. Writes nothing.
     *
     * @param \Illuminate\Support\Collection<int, SourceLine> $lines in id order (parents before their modifier lines)
     * @return array<int, list<array<string, mixed>>> source line id => placements
     */
    public function simulate($lines, RoutingRules $rules): array
    {
        $this->timeline = new ConfigTimeline();
        $this->resolver = new StationResolver($this->timeline, new StationMap());
        $this->legacyIds = null;
        $this->prepareRules($lines, $rules);
        $expected = $this->expectedKds($lines->pluck('id')->all());
        $out = [];
        foreach ($lines as $line) {
            $out[$line->id] = $this->place($line, $expected[$line->id] ?? null);
        }
        $this->placedByQuinos = [];
        $this->subjects = [];
        $this->legacyIds = null;

        return $out;
    }

    /**
     * Phase 6A: the Expo coordination policy in force for a station now (recorded on new work).
     * Expo and pass stations observe lines, they do not prepare them: their items never hold an order back.
     *
     * @return array{coord_role: string, release_mode: string, ack_completes: bool, coordination_basis: string}
     */
    public static function coordinationAtCreation(KitchenSettings $settings, int $stationId, ?string $kind, ?string $mode = null): array
    {
        // A station in observation only (Phase 6C.2B) never holds back an Expo release: it records nothing staff confirm.
        return ['coord_role' => in_array($kind, ['expo', 'pass'], true) || $mode === WorkItem::MODE_OBSERVATION ? WorkItem::ROLE_OBSERVER : WorkItem::ROLE_REQUIREMENT,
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

    /** @return list<array<string, mixed>> one entry per station (or one unassigned entry), each with its responsibility */
    private function place(SourceLine $line, ?array $expected): array
    {
        $r = $this->resolver->resolve($line->station_raw, $line->printer_name_raw, $line->source_created_at?->format('Y-m-d H:i:s'), $expected);
        $settled = in_array($r['status'], ['exact', 'resolved_by_item_routing', 'config_mismatch'], true);
        $uncertainNames = ! \App\Services\Kitchen\Routing\ConfigObservation::confirmed($r['basis']) || $r['status'] === 'config_mismatch';
        $stations = [];   // station id => [pids, responsibility] from the printer mapping
        $loose = [];
        $legacy = [];
        // Phase 6C.2B: a printer classified legacy on the portal, with no station assignment in force, creates no station work.
        // Read once per run: every line of one run sees the same classification (the collector flushes the classification
        // cache at the start of each cycle, so a printer classified by staff applies from the next cycle).
        $legacyIds = $this->legacyIds ??= \App\Services\Kitchen\Routing\PrinterClassification::legacyIds();
        $sentAt = $line->source_created_at?->format('Y-m-d H:i:s');
        $subject = $this->subjects[$line->id] ?? null;
        $orderType = $line->source_order_id !== null ? ($this->orderTypes[(int) $line->source_order_id] ?? null) : null;
        $ruled = [];      // station id => [pids, rules by id, responsibility] from routing rules
        $excluded = [];   // printer id => rule
        $conflicts = [];  // printer id => why (Phase 6C.2F)
        $notes = [];
        if ($settled) {
            foreach ($r['printer_ids'] as $pid) {
                $matched = $subject !== null ? $this->rules->matchAll($subject['item'], $subject['category'], (int) $pid, $sentAt, $orderType) : [];
                $entries = array_values(array_filter($r['stations'], static fn ($s) => $s['printer_id'] === $pid));
                $d = self::decidePrinter($matched, $entries, isset($legacyIds[$pid]), fn ($rule) => $this->ruleTargets($line, $rule));
                if ($d['conflict'] !== null) {
                    $conflicts[$pid] = $d['conflict'];   // unresolved: a supervisor decides, nothing is guessed
                    continue;
                }
                if ($d['exclude'] !== null) {
                    $excluded[$pid] = $d['exclude'];
                    continue;
                }
                array_push($notes, ...$d['notes']);
                foreach ($d['ruled'] as $sid => $u) {
                    $ruled[$sid]['pids'][] = $pid;
                    $ruled[$sid]['rules'] = ($ruled[$sid]['rules'] ?? []) + $u['rules'];
                    $ruled[$sid]['resp'] = self::stronger($ruled[$sid]['resp'] ?? null, $u['resp']);
                }
                foreach ($d['mapped'] as $sid => $resp) {
                    $stations[$sid]['pids'][] = $pid;
                    $stations[$sid]['resp'] = self::stronger($stations[$sid]['resp'] ?? null, $resp);
                }
                if ($d['legacy']) {
                    $legacy[] = $pid;
                } elseif ($d['loose']) {
                    $loose[$pid] = $entries === [] ? 'has no portal station' : 'was mapped to a station only after this line was sent';
                }
            }
        }

        $out = [];
        foreach ($stations as $sid => $m) {
            if (isset($ruled[$sid])) {
                continue;   // the same station by a rule as well: one work item, recorded with the rule
            }
            $note = trim(($uncertainNames ? 'Printer names at send time are not confirmed by a configuration snapshot of that time. ' : '') . implode(' ', $notes));
            $out[] = ['station_key' => (int) $sid, 'station_id' => (int) $sid, 'printer_ids' => array_values(array_unique($m['pids'])), 'assignment' => 'mapped',
                'routing_status' => $r['status'], 'routing_class' => $r['class'], 'routing_note' => $note === '' ? null : mb_substr($note, 0, 255), 'routing_rule_id' => null,
                'responsibility' => $m['resp']];
        }
        foreach ($ruled as $sid => $u) {
            ksort($u['rules']);
            $rules = array_values($u['rules']);
            $pids = array_values(array_unique(array_merge($u['pids'], $stations[$sid]['pids'] ?? [])));
            $parent = array_filter($rules, static fn ($x) => in_array($x->action, ['follow_parent', 'instruction'], true)) !== [];
            $out[] = ['station_key' => (int) $sid, 'station_id' => (int) $sid, 'printer_ids' => $pids, 'assignment' => 'mapped',
                'routing_status' => $r['status'], 'routing_class' => $r['class'], 'routing_rule_id' => (int) $rules[0]->id,
                'routing_note' => mb_substr((count($rules) > 1 ? 'Routing rules #' : 'Routing rule #') . implode(', #', array_map(static fn ($x) => $x->id, $rules)) . ': '
                    . implode('; ', array_map(static fn ($x) => $x->label(), $rules)) . '.' . ($parent ? ' Placed with its parent line.' : ''), 0, 255),
                'responsibility' => self::stronger($u['resp'], $stations[$sid]['resp'] ?? null)];
        }
        if (! $settled || $loose !== [] || $conflicts !== []) {
            $note = ! $settled ? $r['summary'] : implode(' ', array_map(static fn ($pid, $why) => "Printer #{$pid} {$why} at send time.", array_keys($loose), $loose));
            $out[] = ['station_key' => WorkItem::UNASSIGNED, 'station_id' => null,
                'printer_ids' => $settled ? array_values(array_unique(array_merge(array_keys($loose), array_keys($conflicts)))) : ($r['printer_ids'] ?: null),
                'assignment' => 'unassigned', 'routing_status' => $conflicts !== [] ? 'rule_conflict' : $r['status'], 'routing_class' => $r['class'],
                'routing_note' => mb_substr(trim(implode(' ', $conflicts) . ' ' . $note . ' ' . implode(' ', $notes)), 0, 255), 'routing_rule_id' => null, 'responsibility' => null];
        }
        if ($out === [] && $excluded !== []) {
            // Phase 6C.2C: excluded by a routing rule (and any other printer ignored or legacy): deliberately no station.
            $rule = reset($excluded);
            $out[] = ['station_key' => WorkItem::UNASSIGNED, 'station_id' => null, 'printer_ids' => $r['printer_ids'] ?: null, 'assignment' => 'ignored',
                'routing_status' => $r['status'], 'routing_class' => $r['class'], 'routing_rule_id' => (int) $rule->id,
                'routing_note' => mb_substr('Excluded by routing rule #' . $rule->id . ': ' . $rule->label() . '.', 0, 255), 'responsibility' => null];
        }
        if ($out === []) {
            // Every printer is mapped with role Ignore, or classified legacy: deliberately no station. Kept unassigned-free but visible to supervisors.
            $out[] = ['station_key' => WorkItem::UNASSIGNED, 'station_id' => null, 'printer_ids' => $r['printer_ids'] ?: null, 'assignment' => 'ignored',
                'routing_status' => $r['status'], 'routing_class' => $r['class'], 'routing_note' => $legacy === []
                    ? 'Every printer of this line is mapped with role Ignore.'
                    : mb_substr('Legacy printer #' . implode(', #', $legacy) . ' (classified on the portal, no current station)'
                        . (count($legacy) < count($r['printer_ids']) ? '; the other printers are mapped with role Ignore.' : '.'), 0, 255), 'routing_rule_id' => null,
                'responsibility' => null];
        }
        $this->placedByQuinos[(int) $line->quinos_kitchen_order_line_id] = array_values(array_filter(array_map(
            static fn ($p) => $p['station_key'] > 0 ? ['station_id' => (int) $p['station_id'], 'station_key' => (int) $p['station_key'], 'resp' => $p['responsibility']] : null, $out)));

        return $out;
    }

    /**
     * Phase 6C.2F: what routing rules and the station printer mapping give ONE printer of a line. Shared by placement and
     * by the routing matrix (RoutingMatrix), so the matrix shows exactly what the builder would do: one routing engine.
     *
     * @param list<\App\Models\Kitchen\RoutingRule> $matched the rules at the best rank (RoutingRules::matchAll)
     * @param list<array{station_id: int, role: string, printer_id: int, basis: string}> $entries the printer's station assignments
     * @param callable(\App\Models\Kitchen\RoutingRule): (list<array{station_id: int, resp: string}>|string) $targets
     * @return array{conflict: ?string, exclude: ?\App\Models\Kitchen\RoutingRule, ruled: array<int, array{rules: array<int, \App\Models\Kitchen\RoutingRule>, resp: string}>,
     *               mapped: array<int, string>, notes: list<string>, legacy: bool, loose: bool, ignored: bool}
     */
    public static function decidePrinter(array $matched, array $entries, bool $legacy, callable $targets): array
    {
        $d = ['conflict' => null, 'exclude' => null, 'ruled' => [], 'mapped' => [], 'notes' => [], 'legacy' => false, 'loose' => false, 'ignored' => false];
        if ($matched !== []) {
            if (($why = RoutingRules::conflict($matched)) !== null) {
                $d['conflict'] = $why;

                return $d;
            }
            if ($matched[0]->action === 'exclude') {
                $d['exclude'] = $matched[0];

                return $d;
            }
            $applied = false;
            $replace = false;
            foreach ($matched as $rule) {
                $t = $targets($rule);
                if (! is_array($t)) {
                    $d['notes'][] = $t;   // the rule could not apply: the printer mapping decides, and the note says why
                    continue;
                }
                foreach ($t as $x) {
                    $d['ruled'][$x['station_id']]['rules'][$rule->id] = $rule;
                    $d['ruled'][$x['station_id']]['resp'] = self::stronger($d['ruled'][$x['station_id']]['resp'] ?? null, $x['resp']);
                }
                $applied = true;
                $replace = $replace || $rule->action !== 'add';
            }
            if ($applied && $replace) {
                return $d;   // the rules' stations replace this printer's mapping; "add" rules keep it
            }
        }
        $here = array_filter($entries, static fn ($s) => $s['basis'] === 'in_force' && in_array($s['role'], ['prepare', 'expo', 'information'], true));
        $ignored = array_filter($entries, static fn ($s) => $s['basis'] === 'in_force' && $s['role'] === 'ignore');
        foreach ($here as $s) {
            $d['mapped'][$s['station_id']] = self::stronger($d['mapped'][$s['station_id']] ?? null, $s['role'] === 'information' ? self::RESP_INFORMATION : self::RESP_PREPARATION);
        }
        if ($here === [] && $ignored === []) {
            $legacy ? $d['legacy'] = true : $d['loose'] = true;
        }
        $d['ignored'] = $here === [] && $ignored !== [];

        return $d;
    }

    /** Phase 6C.2F: a station's responsibility for a line. Preparation wins: one route that prepares makes the station prepare. */
    public const RESP_PREPARATION = 'preparation';

    public const RESP_INFORMATION = 'information';

    /** The workflow_mode_basis / coordination_basis of an information-only work item. */
    public const INFORMATION_BASIS = 'information_only';

    public static function stronger(?string $a, ?string $b): ?string
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return $a === self::RESP_PREPARATION || $b === self::RESP_PREPARATION ? self::RESP_PREPARATION : self::RESP_INFORMATION;
    }

    /**
     * Phase 6C.2C: load the rules once per run, the evidence-based subject of each line, and where the parents of
     * modifier lines were placed by earlier runs (a parent is normally in the same send, so usually in this run).
     *
     * @param \Illuminate\Support\Collection<int, SourceLine> $lines
     */
    private function prepareRules($lines, RoutingRules $rules): void
    {
        $this->rules = $rules;
        $this->placedByQuinos = [];
        $this->orderTypes = [];
        $this->subjects = $rules->isEmpty() ? [] : RoutingRules::subjects($lines, $this->timeline);
        if ($rules->isEmpty()) {
            return;
        }
        if ($rules->usesOrderType()) {
            // Phase 6C.2F: the order type recorded on the Quinos kitchen order (evidence, never inferred from the table name).
            $this->orderTypes = \App\Models\Kitchen\SourceOrder::query()->whereIn('id', $lines->pluck('source_order_id')->filter()->unique()->values())
                ->pluck('type', 'id')->map(fn ($t) => $t === null ? null : (string) $t)->all();
        }
        $inRun = $lines->pluck('quinos_kitchen_order_line_id')->map(fn ($v) => (int) $v)->flip();
        $parents = $lines->pluck('quinos_parent_line_id')->filter()->map(fn ($v) => (int) $v)->unique()->reject(fn ($q) => $inRun->has($q))->values();
        if ($parents->isEmpty()) {
            return;
        }
        $byId = SourceLine::query()->whereIn('quinos_kitchen_order_line_id', $parents)->pluck('quinos_kitchen_order_line_id', 'id');
        $basis = WorkItem::modeReady();
        foreach (WorkItem::query()->whereIn('source_line_id', $byId->keys())->where('station_key', '>', 0)
            ->get(array_merge(['source_line_id', 'station_id', 'station_key'], $basis ? ['workflow_mode_basis'] : [])) as $w) {
            $this->placedByQuinos[(int) $byId[$w->source_line_id]][] = ['station_id' => (int) $w->station_id, 'station_key' => (int) $w->station_key,
                'resp' => $basis && $w->workflow_mode_basis === self::INFORMATION_BASIS ? self::RESP_INFORMATION : self::RESP_PREPARATION];
        }
    }

    /**
     * Where a rule sends one printer of a line: stations with the responsibility each gets, 'exclude', or a note when it
     * cannot apply (then the printer mapping decides).
     *
     * @return list<array{station_id: int, resp: string}>|string
     */
    private function ruleTargets(SourceLine $line, \App\Models\Kitchen\RoutingRule $rule): array|string
    {
        if ($rule->action === 'exclude') {
            return 'exclude';
        }
        if (in_array($rule->action, \App\Models\Kitchen\RoutingRule::STATION_ACTIONS, true)) {
            $station = $this->resolver->map()->stations()[(int) $rule->station_id] ?? null;

            return $station !== null && $station->status === 'active' ? [['station_id' => (int) $station->id, 'resp' => $rule->givenResponsibility()]]
                : "Routing rule #{$rule->id} names a station that is not active; the printer mapping applied.";
        }
        $parent = $line->quinos_parent_line_id !== null ? ($this->placedByQuinos[(int) $line->quinos_parent_line_id] ?? []) : [];
        if ($parent === []) {
            return "Routing rule #{$rule->id} (" . ($rule->action === 'instruction' ? 'instruction' : 'follow parent') . ') found no parent line placed at a station; the printer mapping applied.';
        }
        $out = [];
        foreach ($parent as $p) {   // a modifier has the responsibility its parent has at each station
            $out[$p['station_id']] = ['station_id' => $p['station_id'], 'resp' => self::stronger($out[$p['station_id']]['resp'] ?? null, $p['resp'] ?? self::RESP_PREPARATION)];
        }

        return array_values($out);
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
