<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\NoPreparationRule;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Services\Kitchen\Exceptions\ConfigIntegrityChecker;
use App\Services\Kitchen\Exceptions\ExceptionWorkflow;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Routing\ItemRouting;
use App\Services\Kitchen\Routing\RoutingDiagnostics;
use App\Services\Kitchen\Routing\StationMap;
use App\Services\Kitchen\Routing\StationResolver;
use Illuminate\Support\Carbon;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 2 station resolution, routing analysis and routing exceptions, on the local snapshots only:
 * exact names (never unrestricted substrings), several printers in one station string, overlapping
 * and concatenated names, unknown text kept, missing and inactive printers, routing at send time
 * versus today's configuration, paper versus Kitchen Display routing, and grouping by cause.
 */
class StationRoutingTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function resolver(): StationResolver
    {
        return new StationResolver(new ConfigTimeline(), new StationMap());
    }

    /** Re-read the Quinos configuration (the slow cycle runs every 300 s). */
    private function reloadConfig(): void
    {
        $this->collect(301);
    }

    private function station(string $code, array $printers): Station
    {
        $s = Station::query()->create(['code' => $code, 'name' => 'Station ' . $code, 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $this->now()]);
        foreach ($printers as $pid => $role) {
            StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $pid, 'quinos_printer_name' => 'x', 'role' => $role,
                'state' => 'applied', 'valid_from' => $this->now(), 'created_by' => 1]);
        }

        return $s;
    }

    private function config(): array
    {
        return app(ConfigIntegrityChecker::class)->run($this->now());
    }

    private function codes(): array
    {
        return ExceptionCase::query()->whereNull('condition_cleared_at')->orderBy('code')->pluck('code')->all();
    }

    // ── Resolution ───────────────────────────────────────────────────────────────────

    public function test_single_and_multiple_printer_station_strings_resolve_to_their_stations(): void
    {
        $this->station('HOT', [1 => 'prepare']);
        $this->station('DRINKS', [2 => 'prepare']);

        $one = $this->resolver()->resolve('KITCHEN', null, $this->now());
        $this->assertSame(['exact', [1], 'inferred'], [$one['status'], $one['printer_ids'], $one['class']]);
        $this->assertSame(['HOT'], array_column($one['stations'], 'code'));
        $this->assertSame('in_force', $one['stations'][0]['basis']);

        $two = $this->resolver()->resolve('KITCHENBAR', null, $this->now());
        $this->assertSame(['exact', [1, 2]], [$two['status'], $two['printer_ids']]);
        $this->assertEqualsCanonicalizing(['HOT', 'DRINKS'], array_column($two['stations'], 'code'));

        $fallback = $this->resolver()->resolve('', 'BAR', $this->now());
        $this->assertSame(['printerName', 'exact', [2]], [$fallback['field'], $fallback['status'], $fallback['printer_ids']]);
    }

    public function test_names_match_whole_and_exact_never_by_substring_and_unknown_text_is_kept(): void
    {
        $this->printer(4, 'KITCHEN GRILL');
        $this->reloadConfig();

        $r = $this->resolver()->resolve('KITCHEN GRILL', null, $this->now());
        $this->assertSame(['exact', [4]], [$r['status'], $r['printer_ids']], 'the shorter overlapping name is not matched inside the longer one');

        $u = $this->resolver()->resolve('KITCHEN 2', null, $this->now());
        $this->assertSame(['unknown', [], 'KITCHEN 2'], [$u['status'], $u['printer_ids'], $u['raw']], 'unknown text is preserved, nothing guessed');
        $this->assertSame('uncertain', $u['class']);
        $this->assertNotSame([], $u['segments']);

        $this->assertSame('unknown', $this->resolver()->resolve('kitchen', null, $this->now())['status'], 'case-sensitive');
        $this->assertSame('unknown', $this->resolver()->resolve('KITCHEN ', null, $this->now())['status'], 'trailing space kept');

        $this->config();
        $this->assertContains('ROUTING_NAME_SUBSTRING', $this->codes(), 'an overlapping Kitchen Display name is reported');
    }

    public function test_ambiguous_concatenation_is_never_guessed_and_only_send_time_routing_settles_it(): void
    {
        $this->printer(4, 'Bar');
        $this->printer(5, 'Grill');
        $this->printer(6, 'BarGrill');
        $this->item(105, 'Sate', [6]);
        $this->reloadConfig();

        $r = $this->resolver()->resolve('BarGrill', null, $this->now());
        $this->assertSame(['ambiguous', []], [$r['status'], $r['printer_ids']]);
        $this->assertEqualsCanonicalizing([[4, 5], [6]], array_column($r['candidates'], 'ids'));

        $settled = $this->resolver()->resolve('BarGrill', null, $this->now(), ['ids' => [6], 'basis' => 'snapshot_at_send']);
        $this->assertSame(['resolved_by_item_routing', [6], 'inferred'], [$settled['status'], $settled['printer_ids'], $settled['class']]);

        $hint = $this->resolver()->resolve('BarGrill', null, $this->now(), ['ids' => [6], 'basis' => 'current_config']);
        $this->assertSame(['ambiguous', []], [$hint['status'], $hint['printer_ids']], "today's routing never settles a historical ambiguity");
        $this->assertStringContainsString('does not settle', $hint['summary']);

        $this->config();
        $this->assertContains('ROUTING_NAME_CONCAT_COLLISION', $this->codes());
    }

    public function test_historical_configuration_is_used_and_today_is_never_confirmed_history(): void
    {
        $before = $this->now();
        $this->resolver()->resolve('KITCHEN', null, $before);
        $this->printer(1, 'HOT LINE');   // renamed in Quinos later
        $this->reloadConfig();
        $after = $this->now();

        $then = $this->resolver()->resolve('KITCHEN', null, $before);
        $this->assertSame(['exact', [1], 'snapshot_at_send'], [$then['status'], $then['printer_ids'], $then['basis']], 'names in force at send time');
        $this->assertSame('unknown', $this->resolver()->resolve('KITCHEN', null, $after)['status']);

        $early = $this->resolver()->resolve('KITCHEN', null, '2026-12-01 08:00:00');   // before monitoring began
        $this->assertSame(['current_config', 'uncertain'], [$early['basis'], $early['class']]);
        $this->assertStringContainsString('observed after the send', $early['summary']);

        // A station assignment made later is labelled as the current mapping, never as in force then.
        $this->station('HOT', [1 => 'prepare']);
        $late = $this->resolver()->resolve('KITCHEN', null, $before);
        $this->assertSame('current_mapping', $late['stations'][0]['basis']);
    }

    // ── Routing analysis ─────────────────────────────────────────────────────────────

    public function test_paper_and_kitchen_display_routing_are_separate(): void
    {
        $this->printer(7, 'DESSERT KDS');    // Kitchen Display printer on no terminal
        $this->item(106, 'Es Krim', [7]);
        $this->quinos()->table('tbl_stations')->where('id', 1)->update(['printer2_id' => 3]);
        $this->reloadConfig();
        $t = new ConfigTimeline();
        $routing = new ItemRouting($t);
        $term = $t->currentTerminals()['POS-1'];

        $paperOnly = $routing->analyse($t->itemAt(104, null)[0], null);
        $this->assertSame([], $paperOnly['kds_printer_ids']);
        $this->assertSame(['routed', [3]], array_values(array_intersect_key(ItemRouting::paperFor($paperOnly['slot_printer_ids'], $term), array_flip(['state', 'printer_ids']))));

        $kdsOnly = $routing->analyse($t->itemAt(106, null)[0], null);
        $this->assertSame([7], $kdsOnly['kds_printer_ids']);
        $this->assertSame('none', ItemRouting::paperFor($kdsOnly['slot_printer_ids'], $term)['state']);

        $rows = collect((new RoutingDiagnostics(config('kitchen')))->items([])['rows'])->keyBy('id');
        $this->assertContains('no_kds', $rows[104]['issues'], 'paper-only: no Kitchen Display route');
        $this->assertNotContains('no_printer', $rows[104]['issues'], 'a missing KDS route is not a missing ticket route');
        $this->assertNotContains('no_terminal', $rows[106]['issues'], 'a KDS printer needs no terminal mapping');
        $this->assertSame([], $rows[106]['paper_terminals']);
    }

    public function test_printer_1_4_versus_1_6_and_inactive_kitchen_display_printers(): void
    {
        $this->item(107, 'Slot Six', [3, null, null, null, null, 1]);   // KDS printer only in Printer 6
        $this->printer(8, 'OLD KDS', true, false);                     // inactive Kitchen Display
        $this->item(108, 'Old Route', [8]);
        $this->reloadConfig();
        $t = new ConfigTimeline();
        $a = (new ItemRouting($t))->analyse($t->itemAt(107, null)[0], null);
        $this->assertSame([[], [1]], [$a['kds_printer_ids'], $a['kds_slot56_ids']], 'Printer 5-6 never route to a Kitchen Display');

        $b = (new ItemRouting($t))->analyse($t->itemAt(108, null)[0], null);
        $this->assertSame([8], $b['kds_printer_ids'], 'an inactive Kitchen Display printer still receives records');

        $this->config();
        $codes = $this->codes();
        foreach (['CFG_KDS_ONLY_SLOT_5_6', 'ROUTING_KDS_INACTIVE', 'CFG_ONLY_INACTIVE_PRINTERS', 'ROUTING_UNMAPPED_PRINTER'] as $c) {
            $this->assertContains($c, $codes);
        }
    }

    public function test_missing_printer_references_and_terminal_mappings_are_reported(): void
    {
        $this->item(109, 'Ghost', [99]);
        $this->printer(9, 'PASTRY PAPER', false);
        $this->item(110, 'Croissant', [9]);
        $this->reloadConfig();
        $this->config();
        $codes = $this->codes();
        $this->assertContains('CFG_PRINTER_UNKNOWN_REF', $codes);
        $this->assertContains('CFG_PRINTER_NO_TERMINAL', $codes);
        $ex = ExceptionCase::query()->where('fingerprint', 'CFG_PRINTER_NO_TERMINAL|printer:9')->sole();
        $this->assertSame([110], $ex->details['items']);
        $this->assertSame('printer:9', $ex->details['cause_key']);

        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 1, ['createdAt' => 'POS-9']);
        $this->bill(5001);
        $this->collect();
        $seen = collect((new RoutingDiagnostics(config('kitchen')))->terminalMappings()['seen'])->keyBy('terminal');
        $this->assertFalse($seen['POS-9']['configured'], 'a sales line terminal without a terminal snapshot is a missing mapping');
    }

    public function test_no_preparation_rules_exclude_items_from_routing_findings(): void
    {
        $this->item(111, 'Service Charge', []);
        $this->reloadConfig();
        $this->config();
        $this->assertContains('CFG_NO_PRINTER_NOT_EXCLUDED', $this->codes());

        NoPreparationRule::query()->create(['match_type' => 'item_id', 'match_value' => '111', 'reason' => 'Not a dish', 'active' => true, 'created_by' => 1]);
        $r = $this->config();
        $this->assertSame(1, $r['excluded_items']);
        $this->assertSame('auto_cleared', ExceptionCase::query()->where('code', 'CFG_NO_PRINTER_NOT_EXCLUDED')->sole()->status);
        $row = collect((new RoutingDiagnostics(config('kitchen')))->items(['q' => '111'])['rows'])->sole();
        $this->assertNotNull($row['excluded']);
        $this->assertSame([], $row['issues']);
    }

    // ── Configuration exceptions: grouping, repetition, decisions ────────────────────

    public function test_one_exception_per_cause_repeated_runs_add_no_duplicates(): void
    {
        foreach (range(120, 129) as $id) {
            $this->item($id, "No Printer {$id}", []);
        }
        $this->reloadConfig();
        $first = $this->config();
        $count = ExceptionCase::query()->count();
        $this->assertSame(1, ExceptionCase::query()->where('code', 'CFG_NO_PRINTER_NOT_EXCLUDED')->count(), 'ten items, one category: one exception');
        $ex = ExceptionCase::query()->where('code', 'CFG_NO_PRINTER_NOT_EXCLUDED')->sole();
        $this->assertSame(10, $ex->details['item_count']);
        $this->assertSame(10, $ex->subjects()->where('subject_type', 'item')->where('role', 'related')->count());

        $second = $this->config();
        $this->assertSame([0, $first['detections']], [$second['created'], $second['observed']]);
        $this->assertSame($count, ExceptionCase::query()->count());

        foreach ($ex->findings()->whereNull('superseded_by_id')->get() as $f) {
            $this->assertNotNull($f->evidence_class);
            $this->assertNotNull($f->observed_at);
            $this->assertNotNull($f->source_table ?? $f->rule_code);
            $this->assertNotEmpty($f->suggested_steps, 'every finding carries investigation steps');
        }
    }

    public function test_related_configuration_exceptions_are_grouped_under_one_cause_without_changing_them(): void
    {
        $this->printer(8, 'OLD KDS', true, false);   // inactive and unmapped: two exceptions, one printer
        $this->reloadConfig();
        $this->config();
        $parent = ExceptionCase::query()->where('fingerprint', 'ROUTING_CAUSE|' . sha1('printer:8'))->sole();
        $children = ExceptionCase::query()->where('parent_exception_id', $parent->id)->pluck('code')->sort()->values()->all();
        $this->assertSame(['ROUTING_KDS_INACTIVE', 'ROUTING_UNMAPPED_PRINTER'], $children);
        $this->assertSame(['open'], ExceptionCase::query()->where('parent_exception_id', $parent->id)->pluck('status')->unique()->values()->all());
    }

    public function test_supervisor_decisions_survive_configuration_changes_and_unrelated_exceptions_are_untouched(): void
    {
        // An unrelated transaction exception.
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run($this->now());
        $txn = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->sole();

        $this->printer(8, 'OLD KDS', true, false);
        $this->reloadConfig();
        $this->config();
        $boss = $this->kitchenStaff(self::KITCHEN_ALL, 'Boss');
        $flow = app(ExceptionWorkflow::class);
        $ex = ExceptionCase::query()->where('code', 'ROUTING_KDS_INACTIVE')->sole();
        $ex = $flow->transition($ex->id, $ex->version, 'investigating', $boss);
        $flow->transition($ex->id, $ex->version, 'resolved', $boss, 'Kept on purpose', 'not_required');

        $this->station('PASTRY', [8 => 'prepare']);   // station configuration changes
        $this->printer(8, 'OLD KDS', true, true);      // and Quinos re-activates the printer
        $this->reloadConfig();
        $this->config();
        app(IntegrityChecker::class)->run($this->now());

        $ex->refresh();
        $this->assertSame('resolved', $ex->status, 'a supervisor decision is never changed by a configuration run');
        $this->assertNotNull($ex->condition_cleared_at);
        $this->assertSame('auto_cleared', ExceptionCase::query()->where('fingerprint', 'ROUTING_UNMAPPED_PRINTER|printer:8')->sole()->status, 'an Open one clears');
        $this->assertSame('open', $txn->refresh()->status, 'station configuration never resolves transaction exceptions');
    }

    // ── TXN_ROUTING_UNCERTAIN ────────────────────────────────────────────────────────

    public function test_a_configuration_change_near_the_send_makes_routing_uncertain_not_missing(): void
    {
        // The configuration is read every 300 s (last at setUp + 10 s). Send at +260 s, change the item at
        // once; the next read at +320 s observes the change 60 s after the send, inside the 120 s window.
        $this->collect(250);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->item(101, 'Nasi Goreng', [3]);
        $this->collect(60);
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run($this->now());

        $this->assertSame(0, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->count(), 'not reported as a missing record');
        $ex = ExceptionCase::query()->where('code', 'TXN_ROUTING_UNCERTAIN')->sole();
        $this->assertSame('config_changed_near_send', $ex->details['reason']);
        $this->assertSame('info', $ex->severity);
        $this->assertStringStartsWith('config_change:item:101@', $ex->details['cause_key']);
        $this->assertSame(['confirmed', 'confirmed', 'uncertain', 'unavailable'], $ex->findings()->orderBy('id')->pluck('evidence_class')->all());
    }

    public function test_kitchen_records_not_explained_by_routing_are_reported_and_grouped_by_item(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 104, 'Air Mineral');   // paper only at send time
        $this->salesLine(9002, 5001, 104, 'Air Mineral');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Air Mineral');
        $this->kitchenLine(402, 301, 'Air Mineral');
        $this->collect();
        app(IntegrityChecker::class)->run($this->now());

        $ex = ExceptionCase::query()->where('code', 'TXN_ROUTING_UNCERTAIN')->get();
        $this->assertCount(2, $ex);
        $this->assertSame(['record_without_route'], $ex->pluck('details.reason')->unique()->values()->all());
        $this->assertSame(['item_routing:item:104'], $ex->pluck('details.cause_key')->unique()->values()->all());
        $parent = ExceptionCase::query()->where('code', 'ROUTING_CAUSE')->sole();
        $this->assertSame(2, ExceptionCase::query()->where('parent_exception_id', $parent->id)->count());

        $again = app(IntegrityChecker::class)->run($this->now());
        $this->assertSame(0, $again['created'], 'no duplicate on repeated detection');
        $this->assertSame(2, ExceptionCase::query()->where('code', 'TXN_ROUTING_UNCERTAIN')->count());
    }

    public function test_a_record_at_another_station_than_its_routing_is_reported(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');   // routed to KITCHEN
        $this->kitchenOrder(301, 5001, 'BAR');
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'BAR');
        $this->collect();
        app(IntegrityChecker::class)->run($this->now());

        $ex = ExceptionCase::query()->where('code', 'TXN_ROUTING_UNCERTAIN')->sole();
        $this->assertSame('station_differs', $ex->details['reason']);
        $this->assertSame(['KITCHEN', 'BAR'], [$ex->details['expected_kds'], $ex->details['observed_printers']]);
    }

    // ── Order Investigation ──────────────────────────────────────────────────────────

    public function test_investigation_shows_send_time_and_current_routing_separately_and_paper_is_not_observable(): void
    {
        $this->station('HOT', [1 => 'prepare']);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        $this->item(101, 'Nasi Goreng', [2]);   // routing changes after the send
        $this->collect(400);

        $row = collect(app(OrderInvestigation::class)->build(5001)['routing'])->first(fn ($r) => $r['line']->quinos_sales_line_id === 9001);
        $this->assertSame([1], $row['expected_kds_ids']);
        $this->assertSame('snapshot_at_send', $row['send_basis']);
        $this->assertSame([2], $row['current']['kds_ids'], 'current configuration shown separately');
        $this->assertSame('exact', $row['observed'][0]['resolution']['status']);
        $this->assertSame(['HOT'], array_column($row['observed'][0]['resolution']['stations'], 'code'));
        $this->assertSame('unavailable', $row['paper']['class']);
        $this->assertStringContainsString('Not observable', $row['paper']['note']);
        $this->assertNotEmpty(array_filter($row['discrepancies'], fn ($d) => str_contains($d['text'], 'changed since the send')));
    }

    public function test_quinos_configuration_is_never_written(): void
    {
        $before = [
            $this->quinos()->table('tbl_printers')->orderBy('id')->get()->toJson(),
            $this->quinos()->table('tbl_items')->orderBy('id')->get(['id', 'name', 'printer1_id', 'printer2_id'])->toJson(),
            $this->quinos()->table('tbl_stations')->orderBy('id')->get()->toJson(),
        ];
        $s = $this->station('HOT', [1 => 'prepare']);
        $this->config();
        app(IntegrityChecker::class)->run($this->now());
        $this->assertSame($before, [
            $this->quinos()->table('tbl_printers')->orderBy('id')->get()->toJson(),
            $this->quinos()->table('tbl_items')->orderBy('id')->get(['id', 'name', 'printer1_id', 'printer2_id'])->toJson(),
            $this->quinos()->table('tbl_stations')->orderBy('id')->get()->toJson(),
        ]);
        $this->assertSame(1, StationPrinter::query()->where('station_id', $s->id)->count());
    }
}
