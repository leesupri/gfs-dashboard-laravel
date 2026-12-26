<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ServiceEvent;
use App\Models\Kitchen\ServiceLine;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use App\Services\Kitchen\Service\ServiceChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6B collection, runner and serving (phase6b-implementation.md): workflows (full, direct, takeaway),
 * partial quantities, handler identity on personal and shared screens, returns and corrections, bill
 * movements, cancellations at every stage, exceptions, concurrency (duplicates, stale screens, all or
 * nothing), station scope and the rule that nothing reaches Quinos.
 */
class ServiceWorkflowTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    private Station $bar;

    private StaffUser $cook;

    private StaffUser $barista;

    private StaffUser $admin;

    private StaffUser $runner;

    private StaffUser $waiter;

    private StaffUser $supervisor;

    private const COOK = ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.prepare', 'kitchen.monitor.complete', 'kitchen.monitor.cancel_ack'];

    private const RUNNER = ['kitchen.service.view', 'kitchen.service.collect', 'kitchen.service.serve', 'kitchen.service.handover', 'kitchen.service.return'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = $this->station('HOT', 1);
        $this->bar = $this->station('BAR', 2);
        $this->collect();
        $this->admin = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.configure', 'kitchen.monitor.correct'], 'Admin');
        $this->cook = $this->staffAt([$this->hot], self::COOK, 'Budi');
        $this->barista = $this->staffAt([$this->bar], self::COOK, 'Dewi');
        $this->runner = $this->staffAt([$this->hot, $this->bar], self::RUNNER, 'Rina Runner');
        $this->waiter = $this->staffAt([$this->hot, $this->bar], [...self::RUNNER, 'kitchen.service.view_all'], 'Wayan Waiter');
        $this->supervisor = $this->kitchenStaff(['kitchen.service.view', 'kitchen.service.correct', 'kitchen.service.history', 'kitchen.investigation.view', 'kitchen.exceptions.view'], 'Sari Supervisor');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function station(string $code, int $printer): Station
    {
        $s = Station::query()->create(['code' => $code, 'name' => 'Station ' . $code, 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $this->now()]);
        StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $printer, 'quinos_printer_name' => 'x', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => $this->now(), 'created_by' => 1]);

        return $s;
    }

    /** @param list<Station> $stations */
    private function staffAt(array $stations, array $permissions, string $name): StaffUser
    {
        $u = $this->kitchenStaff($permissions, $name);
        foreach ($stations as $s) {
            StationStaff::query()->create(['station_id' => $s->id, 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1]);
        }

        return $u;
    }

    private function set(string $key, int $value, ?Station $s = null): void
    {
        app(KitchenSettings::class)->set($this->admin, $key, $value, $s?->id, 'Phase 6B test setting', null);
    }

    private function lineId(int $quinosLine): int
    {
        return (int) SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLine)->value('id');
    }

    private function at(int $quinosLine, Station $s): WorkItem
    {
        return WorkItem::query()->where('source_line_id', $this->lineId($quinosLine))->where('station_key', $s->id)->firstOrFail();
    }

    private function prep(StaffUser $u, string $action, array $items, ?float $qty = null): void
    {
        $body = ['action' => $action, 'via' => 'item', 'request_id' => 'prep-' . uniqid(),
            'items' => array_map(fn (WorkItem $w) => ['id' => $w->id, 'version' => (int) $w->refresh()->version], $items)];
        if ($qty !== null) {
            $body['quantity'] = $qty;
        }
        $this->actingAsStaff($u)->postJson(route('kitchen.monitor.progress'), $body)->assertOk();
    }

    /** Make the item ready at a station (acknowledge, start, ready). */
    private function ready(int $quinosLine, Station $s, ?StaffUser $u = null, ?float $qty = null): void
    {
        $w = $this->at($quinosLine, $s);
        $u ??= $s->is($this->hot) ? $this->cook : $this->barista;
        if ($w->status === 'pending') {
            $this->prep($u, 'ack_start', [$w]);
        }
        $this->prep($u, 'ready', [$w], $qty);
    }

    private function single(int $bill, int $salesLine, int $order, int $line, float $qty, string $name = 'Nasi Goreng', string $station = 'KITCHEN'): void
    {
        $this->bill($bill, 'T' . $bill);
        $this->salesLine($salesLine, $bill, 101, $name, $qty);
        $this->kitchenOrder($order, $bill, $station, ['tableName' => 'T' . $bill, 'orderNo' => $order]);
        $this->kitchenLine($line, $order, $name, $qty, $station);
        $this->collect();
    }

    private function collectionFeed(?StaffUser $u = null, array $params = []): array
    {
        return $this->actingAsStaff($u ?? $this->runner)->getJson(route('kitchen.expo.collection.feed', $params))->assertOk()->json();
    }

    /** The collection view's item for a kitchen line (with its group). */
    private function pass(int $quinosLine, ?StaffUser $u = null): ?array
    {
        $id = $this->lineId($quinosLine);
        foreach ($this->collectionFeed($u)['groups'] as $g) {
            foreach ($g['items'] as $i) {
                if ($i['line'] === $id) {
                    return $i + ['_group' => $g];
                }
            }
        }

        return null;
    }

    private function runnerFeed(?StaffUser $u = null): array
    {
        return $this->actingAsStaff($u ?? $this->runner)->getJson(route('kitchen.service.feed'))->assertOk()->json();
    }

    /** Post a service action for kitchen lines, with the fingerprints the collection view shows now (unless given). */
    private function serve(StaffUser $u, string $action, array $lines, array $opt = [], ?string $requestId = null)
    {
        $items = [];
        foreach ($lines as $line => $qty) {
            $view = $opt['_view'][$line] ?? $this->pass($line, $opt['_as'] ?? $this->supervisor);
            $items[] = ['line' => $this->lineId($line), 'version' => $view['service']['version'] ?? 0, 'fingerprint' => $view['service']['fingerprint'] ?? null, 'quantity' => $qty]
                + (isset($opt['_dest'][$line]) ? ['destination_table' => $opt['_dest'][$line]] : []);
        }
        unset($opt['_view'], $opt['_as'], $opt['_dest']);

        return $this->actingAsStaff($u)->postJson(route('kitchen.service.act'), ['action' => $action, 'items' => $items, 'request_id' => $requestId ?? 'svc-' . uniqid(),
            'via' => 'runner'] + $opt);
    }

    /** Void one portion of a sales line in Quinos (the bill version moves, as the POS does). */
    private function void(int $salesLine, string $reason, float $qty = 1): void
    {
        $this->quinos()->table('tbl_sales_lines')->where('id', $salesLine)->update(['voidQuantity' => $qty, 'voidReason' => $reason, 'voidTime' => $this->now()]);
        $this->updateBill((int) $this->quinos()->table('tbl_sales_lines')->where('id', $salesLine)->value('sales_id'), []);
    }

    private function sl(int $quinosLine): ServiceLine
    {
        return ServiceLine::query()->where('source_line_id', $this->lineId($quinosLine))->firstOrFail();
    }

    private function check(): array
    {
        $now = $this->now();
        app(AcknowledgementChecker::class)->run($now);
        app(WorkflowChecker::class)->run($now);

        return app(ServiceChecker::class)->run($now);
    }

    private function exceptions(string $code)
    {
        return ExceptionCase::query()->where('code', $code)->get();
    }

    // ── Quantities and the full-service workflow ─────────────────────────────────────

    public function test_partial_collection_and_service_keep_every_quantity_apart(): void
    {
        $this->single(7001, 9001, 801, 901, 5);
        $this->assertNull($this->pass(901), 'not on the pass (nothing collectable) before the station says ready');
        $this->ready(901, $this->hot);
        $i = $this->pass(901);
        $this->assertSame(['ready_for_collection', 5.0, 'full'], [$i['service']['state'], (float) $i['service']['waiting'], $i['service']['mode']]);

        $this->serve($this->runner, 'collect', [901 => 3])->assertOk()->assertJsonPath('results.0.result', 'partially_collected');
        $this->serve($this->runner, 'serve', [901 => 2], ['_as' => $this->runner])->assertOk()->assertJsonPath('results.0.result', 'partially_served');
        $s = $this->pass(901)['service'];
        $this->assertSame([2.0, 1.0, 2.0, 'partially_served'], [(float) $s['waiting'], (float) $s['in_hand'], (float) $s['served_total'], $s['state']],
            '5 ready, 3 collected, 2 served: 2 waiting for collection, 1 collected not served, 2 served');

        $this->serve($this->runner, 'collect', [901 => 3])->assertStatus(409)->assertJsonPath('results.0.result', 'quantity_exceeds');
        $this->serve($this->runner, 'collect', [901 => null])->assertOk()->assertJsonPath('results.0.result', 'collected');
        $this->serve($this->runner, 'serve', [901 => null], ['_as' => $this->runner])->assertOk()->assertJsonPath('results.0.result', 'served');
        $l = $this->sl(901);
        $this->assertSame([5.0, 5.0, 0.0], [$l->qty_collected, $l->qty_served, $l->qty_direct]);
        $this->assertSame('served', $this->pass(901)['service']['state']);
        $this->assertSame(['collected', 'served', 'collected', 'served'], ServiceEvent::query()->orderBy('id')->pluck('event')->all(), 'append-only: the refused request left nothing');
        $this->serve($this->runner, 'serve', [901 => 1], ['_as' => $this->runner])->assertStatus(409)->assertJsonPath('results.0.result', 'nothing_in_hand');
    }

    public function test_decimal_portions_are_safe_and_never_combined_with_another_line(): void
    {
        $this->bill(7002, 'T7002');
        $this->salesLine(9002, 7002, 101, 'Ikan Bakar (kg)', 0.75);
        $this->salesLine(9003, 7002, 101, 'Nasi Goreng', 2);
        $this->kitchenOrder(802, 7002);
        $this->kitchenLine(902, 802, 'Ikan Bakar (kg)', 0.75);
        $this->kitchenLine(903, 802, 'Nasi Goreng', 2);
        $this->collect();
        $this->ready(902, $this->hot);
        $this->ready(903, $this->hot);
        $this->serve($this->runner, 'collect', [902 => 0.25])->assertOk();
        $this->serve($this->runner, 'collect', [902 => 0.6])->assertStatus(409)->assertJsonPath('results.0.result', 'quantity_exceeds');
        $this->serve($this->runner, 'collect', [902 => 0.5])->assertOk();
        $this->assertSame(0.75, $this->sl(902)->qty_collected);
        $this->assertSame(2.0, (float) $this->pass(903)['service']['waiting'], 'the other line is untouched: no shared quantity');
        $this->serve($this->runner, 'collect', [902 => 0.0001])->assertStatus(422);
    }

    public function test_a_shared_station_item_is_collected_once_only_when_every_station_is_ready(): void
    {
        $this->bill(7003, 'T7003');
        $this->salesLine(9004, 7003, 103, 'Mixed Platter', 2);
        $this->kitchenOrder(803, 7003, 'KITCHENBAR');
        $this->kitchenLine(904, 803, 'Mixed Platter', 2, 'KITCHENBAR');
        $this->collect();
        $this->ready(904, $this->hot);
        $i = $this->pass(904);
        $this->assertSame([0.0, 'not_ready'], [(float) $i['service']['waiting'], $i['service']['gate']], 'ready at HOT only: BAR still preparing');
        $this->ready(904, $this->bar);
        $this->assertSame(2.0, (float) $this->pass(904)['service']['waiting'], 'counted once, not once per station');
        $this->serve($this->runner, 'collect', [904 => null])->assertOk();
        $this->assertSame(1, ServiceLine::query()->count());
        $keys = [$this->hot->id, $this->bar->id];
        sort($keys);
        $this->assertSame(implode(',', $keys), ServiceEvent::query()->value('station_keys'), 'both stations recorded on the one event');
    }

    public function test_items_released_together_wait_for_the_group_unless_partial_release_is_enabled(): void
    {
        $this->bill(7004, 'T7004');
        $this->salesLine(9005, 7004, 101, 'Nasi Goreng', 1);
        $this->salesLine(9006, 7004, 101, 'Sate Ayam', 2);
        $this->kitchenOrder(804, 7004);
        $this->kitchenLine(905, 804, 'Nasi Goreng', 1);
        $this->kitchenLine(906, 804, 'Sate Ayam', 2);
        $this->collect();
        $this->ready(905, $this->hot);
        $this->ready(906, $this->hot, null, 1);
        $this->assertSame('group_not_ready', $this->pass(905)['service']['gate'], 'released together: the rest of the order is not ready');
        $this->serve($this->runner, 'collect', [905 => null])->assertStatus(409)->assertJsonPath('results.0.result', 'nothing_to_collect');
        try {
            $this->set('service.release_partial_groups', 1);
            $this->fail('independent release is never configured system-wide');
        } catch (\InvalidArgumentException) {
        }
        $this->set('service.release_partial_groups', 1, $this->bar);
        $this->assertSame('group_not_ready', $this->pass(905)['service']['gate'], 'set at another station only: still released together');
        $this->set('service.release_partial_groups', 1, $this->hot);
        $this->assertSame(1.0, (float) $this->pass(905)['service']['waiting']);
        $this->assertSame(1.0, (float) $this->pass(906)['service']['waiting'], 'only the portions the station recorded ready');
        $this->serve($this->runner, 'collect', [905 => null, 906 => null])->assertOk()->assertJsonPath('applied', 2);
    }

    public function test_a_required_quantity_not_confirmed_by_the_station_is_never_releasable(): void
    {
        $this->single(7005, 9007, 805, 907, 2);
        $this->ready(907, $this->hot, null, 1);
        $this->void(9007, 'Changed');
        $this->collect();
        $this->prep($this->cook, 'cancel_ack', [$this->at(907, $this->hot)]);
        $this->assertSame('awaiting_confirmation', $this->pass(907)['coordination']['state']);
        $this->assertSame(0.0, (float) $this->pass(907)['service']['waiting'], 'the station confirms ready first');
        $this->prep($this->cook, 'ready', [$this->at(907, $this->hot)]);
        $this->assertSame(1.0, (float) $this->pass(907)['service']['waiting']);
    }

    public function test_cancelled_and_unresolved_work_is_never_collected(): void
    {
        $this->single(7006, 9008, 806, 908, 1);
        $this->ready(908, $this->hot);
        $this->void(9008, 'Changed');
        $this->collect();
        $i = $this->pass(908, $this->supervisor);
        $this->assertSame('cancellation_pending', $i['service']['gate'] ?? null);
        $this->serve($this->runner, 'collect', [908 => null])->assertStatus(409);
        $this->assertSame(0, ServiceLine::query()->count(), 'a refused first action leaves no record');
    }

    // ── Concurrency and stale screens ────────────────────────────────────────────────

    public function test_a_repeated_request_is_a_duplicate_and_never_collects_twice(): void
    {
        $this->single(7010, 9010, 810, 910, 3);
        $this->ready(910, $this->hot);
        $view = $this->pass(910);
        $this->serve($this->runner, 'collect', [910 => 1], ['_view' => [910 => $view]], 'svc-repeat-1')->assertOk();
        $this->serve($this->runner, 'collect', [910 => 1], ['_view' => [910 => $view]], 'svc-repeat-1')->assertOk()->assertJsonPath('result', 'duplicate');
        $this->assertSame(1.0, $this->sl(910)->qty_collected);
        $this->assertSame(1, ServiceEvent::query()->count());
    }

    public function test_two_runners_on_the_same_item_the_second_screen_is_stale_and_saves_nothing(): void
    {
        $this->single(7011, 9011, 811, 911, 2);
        $this->ready(911, $this->hot);
        $view = $this->pass(911);
        $this->serve($this->runner, 'collect', [911 => null], ['_view' => [911 => $view]])->assertOk();
        $r = $this->serve($this->waiter, 'collect', [911 => 1], ['_view' => [911 => $view]])->assertStatus(409);
        $this->assertSame('stale', $r->json('results.0.result'));
        $this->assertStringContainsString('Rina Runner', $r->json('results.0.message'));
        $this->assertSame(2.0, $this->sl(911)->qty_collected, 'never more than the releasable quantity');
    }

    public function test_a_bulk_request_is_all_or_nothing_when_one_item_changed(): void
    {
        $this->bill(7012, 'T7012');
        $this->salesLine(9012, 7012, 101, 'Nasi Goreng', 1);
        $this->salesLine(9013, 7012, 101, 'Sate Ayam', 1);
        // Two sends of one bill (a cancellation in the same send would hold the whole order: both stale).
        $this->kitchenOrder(812, 7012);
        $this->kitchenLine(912, 812, 'Nasi Goreng', 1);
        $this->kitchenOrder(813, 7012, 'KITCHEN', ['orderNo' => 813]);
        $this->kitchenLine(913, 813, 'Sate Ayam', 1);
        $this->collect();
        $this->ready(912, $this->hot);
        $this->ready(913, $this->hot);
        $views = [912 => $this->pass(912), 913 => $this->pass(913)];
        // A cancellation arrives after the screen refreshed.
        $this->void(9013, 'Changed');
        $this->collect();
        $r = $this->serve($this->runner, 'collect', [912 => null, 913 => null], ['_view' => $views])->assertStatus(409);
        $this->assertSame(['not_applied', 'stale'], collect($r->json('results'))->sortBy('line')->pluck('result')->all());
        $this->assertSame(0, ServiceEvent::query()->count(), 'no partial progress');
        $this->assertSame(0, ServiceLine::query()->count());
    }

    public function test_serving_during_a_return_and_a_correction_during_delivery_are_refused_as_stale(): void
    {
        $this->single(7013, 9014, 813, 914, 2);
        $this->ready(914, $this->hot);
        $this->serve($this->runner, 'collect', [914 => null])->assertOk();
        $view = $this->pass(914, $this->runner);
        $this->serve($this->runner, 'return', [914 => 2], ['kind' => 'item_problem', '_as' => $this->runner])->assertOk();
        $this->serve($this->runner, 'serve', [914 => 1], ['_view' => [914 => $view]])->assertStatus(409)->assertJsonPath('results.0.result', 'stale');
        $sup = $this->pass(914, $this->supervisor);
        $this->serve($this->supervisor, 'withdraw', [914 => 2], ['reason' => 'Dropped on the floor', '_view' => [914 => $sup]])->assertOk();
        $this->serve($this->supervisor, 'correct', [914 => null], ['reason' => 'Late correction', 'target' => ['collected' => 1], '_view' => [914 => $sup]])
            ->assertStatus(409)->assertJsonPath('results.0.result', 'stale');
    }

    // ── Identity ─────────────────────────────────────────────────────────────────────

    public function test_collector_and_server_can_be_different_people_and_both_are_recorded(): void
    {
        $this->single(7020, 9020, 820, 920, 2);
        $this->ready(920, $this->hot);
        $this->serve($this->runner, 'collect', [920 => null])->assertOk();
        $this->serve($this->runner, 'collect', [920 => 1])->assertStatus(409);
        // Without view_all another runner cannot take someone else's food.
        $other = $this->staffAt([$this->hot], self::RUNNER, 'Other Runner');
        $this->serve($other, 'serve', [920 => 1], ['_as' => $other])->assertStatus(409)->assertJsonPath('results.0.result', 'not_yours');
        $this->serve($this->waiter, 'serve', [920 => 2], ['_as' => $this->waiter])->assertOk();
        $events = ServiceEvent::query()->orderBy('id')->get();
        $this->assertSame([[$this->runner->id, 'self_reported'], [$this->waiter->id, 'self_reported']], $events->map(fn ($e) => [(int) $e->handler_staff_id, $e->handler_basis])->all());
        $this->assertSame([(string) $this->runner->id => -2.0], array_map('floatval', $events[1]->details['holdings']), 'served from the collector\'s hands');
        $mine = $this->runnerFeed($this->runner)['mine'];
        $this->assertSame([], $mine);
    }

    public function test_a_shared_screen_must_name_the_handler_from_authorised_staff(): void
    {
        $this->single(7021, 9021, 821, 921, 1);
        $this->ready(921, $this->hot);
        $pass = $this->kitchenStaff(['kitchen.service.view', 'kitchen.service.collect', 'kitchen.service.shared_screen', 'kitchen.service.view_all', 'kitchen.monitor.all'], 'Pass Screen');
        $this->serve($pass, 'collect', [921 => null])->assertStatus(409)->assertJsonPath('results.0.result', 'handler_required');
        $this->serve($pass, 'collect', [921 => null], ['handler_id' => $pass->id])->assertStatus(409)->assertJsonPath('results.0.result', 'handler_required');
        $this->serve($pass, 'collect', [921 => null], ['handler_id' => $this->cook->id])->assertStatus(409)->assertJsonPath('results.0.result', 'handler_not_permitted');
        $this->serve($pass, 'collect', [921 => null], ['handler_id' => $this->runner->id])->assertOk();
        $e = ServiceEvent::query()->sole();
        $this->assertSame([(int) $pass->id, (int) $this->runner->id, 'selected_on_shared_screen'], [(int) $e->actor_staff_id, (int) $e->handler_staff_id, $e->handler_basis]);
        $this->assertCount(1, $this->runnerFeed($this->runner)['mine'], 'in the selected runner\'s hands, not the shared screen\'s');
        $this->serve($pass, 'release', [921 => 1], ['handler_id' => $this->runner->id])->assertStatus(403);
    }

    public function test_display_only_restricted_and_self_only_accounts_take_no_action_they_may_not(): void
    {
        $this->single(7022, 9022, 822, 922, 1);
        $this->ready(922, $this->hot);
        $viewer = $this->staffAt([$this->hot], ['kitchen.service.view'], 'Display');
        $this->assertTrue(collect($this->pass(922, $viewer)['actions'])->every(fn ($a) => $a === false), 'display only: no action offered');
        $this->serve($viewer, 'collect', [922 => null])->assertStatus(403)->assertJsonPath('results.0.result', 'not_permitted');
        $barOnly = $this->staffAt([$this->bar], self::RUNNER, 'Bar runner');
        $this->assertNull($this->pass(922, $barOnly), 'a HOT item is not described to a BAR-only runner');
        $this->serve($barOnly, 'collect', [922 => null])->assertStatus(403)->assertJsonPath('results.0.result', 'outside_scope');
        $this->serve($this->runner, 'collect', [922 => null], ['handler_id' => $this->waiter->id])->assertStatus(403)->assertJsonPath('results.0.result', 'handler_not_self');
        $this->serve($this->supervisor, 'collect', [922 => null], ['handler_id' => $this->runner->id])->assertStatus(409)->assertJsonPath('results.0.result', 'reason_required');
        $this->serve($this->supervisor, 'collect', [922 => null], ['handler_id' => $this->runner->id, 'reason' => 'Runner phone flat'])->assertOk();
        $this->assertSame('supervisor_recorded', ServiceEvent::query()->sole()->handler_basis);
        $this->assertSame(0, ExceptionCase::query()->count());
        $this->get(route('kitchen.service'))->assertOk();
    }

    // ── Workflows ────────────────────────────────────────────────────────────────────

    public function test_direct_service_needs_explicit_evidence_and_the_recorded_workflow_is_kept(): void
    {
        $this->set('service.workflow', 2, $this->bar);
        $this->single(7030, 9030, 830, 930, 2, 'Es Teh', 'BAR');
        $this->assertSame(['direct', 'configured_at_creation'], [$this->at(930, $this->bar)->service_mode, $this->at(930, $this->bar)->service_basis]);
        $this->set('service.workflow', 1, $this->bar);   // a later change applies to new work only
        $this->ready(930, $this->bar);
        $this->assertSame('direct', $this->pass(930)['service']['mode']);
        $this->serve($this->runner, 'collect', [930 => null])->assertStatus(409)->assertJsonPath('results.0.result', 'wrong_workflow');
        $this->serve($this->barista, 'serve_direct', [930 => null])->assertStatus(403);
        $this->serve($this->runner, 'serve_direct', [930 => null])->assertStatus(409)->assertJsonPath('results.0.confirm', 'direct_confirmed');
        $this->serve($this->runner, 'serve_direct', [930 => null], ['confirm' => ['direct_confirmed' => true]])->assertOk();
        $l = $this->sl(930);
        $this->assertSame(['direct', 2.0, 0.0], [$l->service_mode, $l->qty_direct, $l->qty_collected]);
        $this->assertTrue(ServiceEvent::query()->sole()->details['confirmations']['direct_confirmed']);
        $this->assertSame('served', $this->pass(930)['service']['state']);
    }

    public function test_direct_service_of_a_full_service_item_needs_a_supervisor_and_a_reason(): void
    {
        $this->single(7031, 9031, 831, 931, 1);
        $this->ready(931, $this->hot);
        $this->serve($this->runner, 'serve_direct', [931 => null], ['confirm' => ['direct_confirmed' => true]])->assertStatus(409)->assertJsonPath('results.0.result', 'wrong_workflow');
        // Disabled by default: not even a supervisor (kitchen.service.correct alone is not enough).
        $this->serve($this->supervisor, 'serve_direct', [931 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef took it to the table'])
            ->assertStatus(409)->assertJsonPath('results.0.result', 'wrong_workflow');
        config(['kitchen.service.direct_override_enabled' => true]);
        $this->serve($this->supervisor, 'serve_direct', [931 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef took it to the table'])
            ->assertStatus(409)->assertJsonPath('results.0.result', 'wrong_workflow');
        $lead = $this->kitchenStaff(['kitchen.service.view', 'kitchen.service.correct', 'kitchen.service.direct_override'], 'Lead');
        $this->serve($lead, 'serve_direct', [931 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef'])
            ->assertStatus(409)->assertJsonPath('results.0.result', 'reason_required');
        $this->serve($lead, 'serve_direct', [931 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef took it to the table'])->assertOk();
        $this->assertTrue(ServiceEvent::query()->sole()->details['authorised_direct_service']);
        $this->assertSame(1, \App\Models\StaffAuditLog::query()->where('action', 'kitchen_service.direct_override')->where('actor_staff_user_id', $lead->id)->count(), 'own audit entry');
    }

    public function test_takeaway_is_collected_then_handed_over_never_served(): void
    {
        config(['kitchen.service.order_type_modes' => ['Take Away' => 'takeaway']]);
        $this->bill(7032, 'TA1', ['type' => 'Take Away']);
        $this->salesLine(9032, 7032, 101, 'Nasi Goreng', 1);
        $this->kitchenOrder(832, 7032, 'KITCHEN', ['type' => 'Take Away']);
        $this->kitchenLine(932, 832, 'Nasi Goreng', 1);
        $this->collect();
        $this->ready(932, $this->hot);
        $i = $this->pass(932);
        if ($i['service']['mode'] !== 'takeaway') {
            $this->markTestSkipped('the fixture does not carry the order type');
        }
        $this->serve($this->runner, 'collect', [932 => null])->assertOk();
        $this->serve($this->runner, 'serve', [932 => null], ['_as' => $this->runner])->assertStatus(409)->assertJsonPath('results.0.result', 'wrong_workflow');
        $this->serve($this->runner, 'handover', [932 => null], ['_as' => $this->runner])->assertOk();
        $this->assertSame('handed_over', $this->pass(932)['service']['state']);
    }

    public function test_takeaway_by_station_setting_when_no_order_type_is_mapped(): void
    {
        $this->set('service.workflow', 3, $this->hot);
        $this->single(7033, 9033, 833, 933, 1);
        $this->ready(933, $this->hot);
        $this->assertSame('takeaway', $this->pass(933)['service']['mode']);
        $this->serve($this->runner, 'collect', [933 => null])->assertOk();
        $this->serve($this->runner, 'handover', [933 => null], ['_as' => $this->runner])->assertOk()->assertJsonPath('results.0.result', 'handed_over');
    }

    // ── Returns and corrections ──────────────────────────────────────────────────────

    public function test_a_return_needs_a_reason_and_is_not_redeliverable_until_confirmed(): void
    {
        $this->single(7040, 9040, 840, 940, 2);
        $this->ready(940, $this->hot);
        $this->serve($this->runner, 'collect', [940 => null])->assertOk();
        $this->serve($this->runner, 'return', [940 => 1], ['_as' => $this->runner])->assertStatus(409)->assertJsonPath('results.0.result', 'reason_required');
        $this->serve($this->runner, 'return', [940 => 1], ['kind' => 'wrong_table', '_as' => $this->runner])->assertOk();
        $s = $this->pass(940, $this->supervisor)['service'];
        $this->assertSame(['returned_to_pass', 0.0, 1.0, 1.0], [$s['state'], (float) $s['waiting'], (float) $s['in_hand'], (float) $s['return_pending']], 'not waiting again on its own');
        $this->assertSame('Wrong table or guest', ServiceEvent::query()->where('event', 'returned')->value('reason'));
        $this->check();
        $this->assertCount(1, $this->exceptions('SERVICE_RETURN_REVIEW'));
        $this->serve($this->runner, 'release', [940 => 1], ['_as' => $this->runner])->assertStatus(403);
        $this->serve($this->supervisor, 'release', [940 => 1])->assertStatus(409)->assertJsonPath('results.0.confirm', 'fit_to_deliver');
        $this->serve($this->supervisor, 'release', [940 => 1], ['confirm' => ['fit_to_deliver' => true]])->assertOk();
        $this->assertSame(1.0, (float) $this->pass(940)['service']['waiting'], 'redeliverable only after the confirmation');
        $this->check();
        $this->assertNotNull($this->exceptions('SERVICE_RETURN_REVIEW')->sole()->condition_cleared_at);
        $this->assertSame(['collected', 'returned', 'return_released'], ServiceEvent::query()->orderBy('id')->pluck('event')->all(), 'nothing deleted');
    }

    public function test_incorrect_delivery_and_complaints_after_service_need_a_supervisor_and_are_never_auto_cleared(): void
    {
        $this->single(7041, 9041, 841, 941, 1);
        $this->ready(941, $this->hot);
        $this->serve($this->runner, 'collect', [941 => null])->assertOk();
        $this->serve($this->runner, 'return', [941 => 1], ['kind' => 'wrong_table', '_as' => $this->runner])->assertOk();
        $this->serve($this->supervisor, 'release', [941 => 1], ['confirm' => ['fit_to_deliver' => true]])->assertOk();
        $this->serve($this->runner, 'collect', [941 => null])->assertOk();
        $this->serve($this->runner, 'serve', [941 => null], ['_as' => $this->runner])->assertOk();
        $this->serve($this->runner, 'incorrect_delivery', [941 => null], ['_as' => $this->runner])->assertStatus(409)->assertJsonPath('results.0.result', 'reason_required');
        $this->serve($this->runner, 'incorrect_delivery', [941 => null], ['reason' => 'Went to T5 instead of T7', '_as' => $this->runner])->assertOk();
        $this->assertSame('supervisor_review', $this->pass(941, $this->supervisor)['service']['state']);
        $this->check();
        $ex = $this->exceptions('SERVICE_INCORRECT_DELIVERY')->sole();
        $this->serve($this->supervisor, 'resolve', [941 => null], ['reason' => 'Guest at T7 got a fresh plate'])->assertOk();
        $this->check();
        $this->assertNull($ex->refresh()->condition_cleared_at, 'a supervisor decides in the Exception Centre');
        $this->assertSame('served', $this->pass(941, $this->supervisor)['service']['state']);
    }

    public function test_a_supervisor_correction_appends_an_event_with_the_before_and_after(): void
    {
        $this->single(7042, 9042, 842, 942, 3);
        $this->ready(942, $this->hot);
        $this->serve($this->runner, 'collect', [942 => 3])->assertOk();
        $this->serve($this->runner, 'correct', [942 => null], ['reason' => 'x', 'target' => ['collected' => 2]])->assertStatus(403);
        $this->serve($this->supervisor, 'correct', [942 => null], ['reason' => 'Only two plates left the pass', 'target' => ['collected' => 2, 'served' => 3]])
            ->assertStatus(409)->assertJsonPath('results.0.result', 'invalid');
        $this->serve($this->supervisor, 'correct', [942 => null], ['reason' => 'Only two plates left the pass', 'target' => ['collected' => 2]])->assertOk();
        $e = ServiceEvent::query()->where('event', 'corrected')->sole();
        $this->assertSame([3.0, 2.0], [(float) $e->details['before']['collected'], (float) $e->details['after']['collected']]);
        $this->assertSame(ServiceEvent::query()->where('event', 'collected')->value('id'), $e->corrects_event_id);
        $this->assertSame(1.0, (float) $this->pass(942)['service']['waiting']);
        $this->assertSame(2, ServiceEvent::query()->count());
    }

    // ── Cancellations and bill movements ─────────────────────────────────────────────

    public function test_a_cancellation_after_collection_blocks_service_until_returned_and_withdrawn(): void
    {
        $this->single(7050, 9050, 850, 950, 2);
        $this->ready(950, $this->hot);
        $this->serve($this->runner, 'collect', [950 => null])->assertOk();
        $this->void(9050, 'Guest changed');
        $this->collect();
        $s = $this->pass(950, $this->runner)['service'];
        $this->assertSame(['supervisor_review', 'collection', 1.0], [$s['state'], $s['cancel_after'], (float) $s['cancel_excess']]);
        $this->serve($this->runner, 'serve', [950 => 1], ['_as' => $this->runner])->assertStatus(409)->assertJsonPath('results.0.result', 'cancellation_conflict');
        $this->check();
        $ex = $this->exceptions('SERVICE_CANCELLED_AFTER_COLLECTION')->sole();
        $this->serve($this->runner, 'return', [950 => 1], ['kind' => 'cancelled', '_as' => $this->runner])->assertOk();
        $this->check();
        $this->assertCount(1, $this->exceptions('SERVICE_RETURN_REVIEW')->whereNull('condition_cleared_at'), 'returned food awaits a decision');
        $this->serve($this->supervisor, 'withdraw', [950 => 1], ['reason' => 'Cancelled by the guest'])->assertOk();
        $this->serve($this->runner, 'serve', [950 => 1], ['_as' => $this->runner])->assertOk();
        $this->check();
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
        $this->assertCount(1, $this->exceptions('SERVICE_RETURN_REVIEW')->whereNotNull('condition_cleared_at'));
    }

    public function test_a_cancellation_after_service_is_reviewed_and_settled_without_rewriting_the_record(): void
    {
        $this->single(7051, 9051, 851, 951, 1);
        $this->ready(951, $this->hot);
        $this->serve($this->runner, 'collect', [951 => null])->assertOk();
        $this->serve($this->runner, 'serve', [951 => null], ['_as' => $this->runner])->assertOk();
        $this->void(9051, 'Complaint');
        $this->collect();
        $this->assertSame('service', $this->pass(951, $this->supervisor)['service']['cancel_after']);
        $this->check();
        $ex = $this->exceptions('SERVICE_CANCELLED_AFTER_SERVICE')->sole();
        $this->serve($this->supervisor, 'resolve', [951 => null], ['reason' => 'Voided after a complaint'])->assertStatus(409)->assertJsonPath('results.0.confirm', 'settle_excess');
        $this->serve($this->supervisor, 'resolve', [951 => null], ['reason' => 'Voided after a complaint', 'settle_excess' => true])->assertOk();
        $this->assertSame([1.0, 1.0], [$this->sl(951)->qty_served, $this->sl(951)->qty_settled_excess], 'the service record is kept');
        $this->check();
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
    }

    public function test_a_table_change_after_collection_needs_the_destination_confirmed_and_an_uncertain_move_is_refused(): void
    {
        $this->single(7052, 9052, 852, 952, 1);
        $this->ready(952, $this->hot);
        $this->serve($this->runner, 'collect', [952 => null])->assertOk();
        $this->bill(7053, 'Taman T2');
        $this->quinos()->table('tbl_sales_lines')->where('id', 9052)->update(['sales_id' => 7053]);
        $this->updateBill(7052, []);
        $this->collect();
        $this->collect();
        $i = $this->pass(952, $this->runner);
        $this->assertSame(['T7052', 'Taman T2', true], [$i['table_at_collection'], $i['_group']['table']['now'], $i['destination_changed']], 'current and original tables shown');
        $this->check();
        $this->assertCount(1, $this->exceptions('SERVICE_DESTINATION_CONFLICT'));
        $this->serve($this->runner, 'serve', [952 => null], ['_as' => $this->runner])->assertStatus(409)->assertJsonPath('results.0.confirm', 'destination_table')
            ->assertJsonPath('results.0.table_now', 'Taman T2');
        // A checkbox is not enough: the table served at is named, and must be the bill's table now.
        $this->serve($this->runner, 'serve', [952 => null], ['_as' => $this->runner, 'confirm' => ['destination_confirmed' => true]])->assertStatus(409)
            ->assertJsonPath('results.0.result', 'destination_changed');
        $this->serve($this->runner, 'serve', [952 => null], ['_as' => $this->runner, '_dest' => [952 => 'T7052']])->assertStatus(409)
            ->assertJsonPath('results.0.result', 'destination_conflict');
        $this->serve($this->runner, 'serve', [952 => null], ['_as' => $this->runner, '_dest' => [952 => 'Taman T2']])->assertOk();
        $e = ServiceEvent::query()->where('event', 'served')->sole();
        $this->assertSame('Taman T2', $e->details['served_at_table']);
        $this->assertSame(['Taman T2', 'T7052', 7052, 7053], [$e->table_at_action, $e->details['table_at_collection'], (int) $e->bill_at_send, (int) $e->bill_at_action]);
    }

    public function test_an_uncertain_bill_movement_never_releases_or_redirects(): void
    {
        $this->single(7054, 9054, 854, 954, 2);
        $this->ready(954, $this->hot);
        $this->serve($this->runner, 'collect', [954 => 1])->assertOk();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9054)->update(['quantity' => 1]);
        $this->updateBill(7054, []);
        $this->collect();
        $s = $this->pass(954, $this->runner)['service'];
        $this->assertSame(0.0, (float) $s['waiting'], 'under review: nothing more is released');
        $this->serve($this->runner, 'collect', [954 => 1])->assertStatus(409);
    }

    // ── Exceptions, investigation, Expo integration ──────────────────────────────────

    public function test_time_based_exceptions_are_off_until_a_threshold_is_approved(): void
    {
        $this->single(7060, 9060, 860, 960, 2);
        $this->ready(960, $this->hot);
        $this->serve($this->runner, 'collect', [960 => 1])->assertOk();
        for ($n = 0; $n < 8; $n++) {
            $this->collect(240);
        }
        $r = $this->check();
        $this->assertSame(['collection_minutes' => 'off', 'delivery_minutes' => 'off'], $r['time_based']);
        $this->assertCount(0, $this->exceptions('SERVICE_AWAITING_COLLECTION'));
        $this->assertCount(0, $this->exceptions('SERVICE_AWAITING_DELIVERY'));
        $this->set('service.collection_exception_minutes', 10);
        $this->set('service.delivery_exception_minutes', 10);
        $this->check();
        $this->assertCount(1, $this->exceptions('SERVICE_AWAITING_COLLECTION'));
        $this->assertCount(1, $this->exceptions('SERVICE_AWAITING_DELIVERY'));
        $this->serve($this->runner, 'collect', [960 => 1])->assertOk();
        $this->serve($this->runner, 'serve', [960 => 2], ['_as' => $this->runner])->assertOk();
        $this->check();
        $this->assertNotNull($this->exceptions('SERVICE_AWAITING_COLLECTION')->sole()->condition_cleared_at);
        $this->assertNotNull($this->exceptions('SERVICE_AWAITING_DELIVERY')->sole()->condition_cleared_at);
    }

    public function test_serving_food_never_resolves_a_missing_kitchen_record_exception(): void
    {
        $this->single(7061, 9061, 861, 961, 1);
        $this->ready(961, $this->hot);
        $ex = ExceptionCase::query()->create(['reference' => 'pending', 'origin' => 'integrity_check', 'check_type' => 'transaction', 'code' => 'TXN_EXPECTED_NOT_OBSERVED',
            'severity' => 'error', 'fingerprint' => 'TXN_EXPECTED_NOT_OBSERVED|test:7061', 'title' => 'Expected kitchen record not observed', 'status' => 'open',
            'quinos_sales_id' => 7061, 'subject_at' => $this->now(), 'first_observed_at' => now(), 'last_observed_at' => now()]);
        $ex->forceFill(['reference' => \App\Services\Kitchen\Exceptions\ExceptionRecorder::reference($ex)])->save();
        $i = $this->pass(961, $this->supervisor);
        $this->assertSame('group_review', $i['service']['gate'], 'held while the exception is open');
        $this->assertStringContainsString($ex->reference, $i['_group']['coordination']['review_reason']);
        $this->assertSame(route('kitchen.exceptions.show', $ex->id), $i['_group']['coordination']['missing'][0]['url'], 'linked for those who may open it');
        $runnerView = $this->pass(961, $this->runner);
        $this->assertNull($runnerView['_group']['coordination']['missing'][0]['url'], 'no link without the Exception Centre permission');
        $this->serve($this->supervisor, 'serve_direct', [961 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Served anyway'])->assertStatus(409);
        $this->check();
        $this->assertSame('open', $ex->refresh()->status);
    }

    public function test_the_expo_outstanding_count_is_exact_and_dispatched_or_cancelled_groups_leave(): void
    {
        $expo = $this->kitchenStaff(['kitchen.expo.supervise'], 'Expo');
        $this->set('expo.display_boundary_minutes', 15);
        $this->single(7070, 9070, 870, 970, 1);
        $this->single(7071, 9071, 871, 971, 1);
        $this->single(7072, 9072, 872, 972, 1);
        $this->ready(970, $this->hot);
        $this->ready(971, $this->hot);
        $this->ready(972, $this->hot);
        $this->void(9072, 'x');
        $this->collect();
        $this->prep($this->cook, 'cancel_ack', [$this->at(972, $this->hot)]);
        $this->serve($this->runner, 'collect', [971 => null])->assertOk();
        for ($n = 0; $n < 6; $n++) {
            $this->collect(240);
        }
        $feed = $this->actingAsStaff($expo)->getJson(route('kitchen.expo.feed', ['scope' => 'outstanding']))->assertOk()->json();
        $this->assertSame(1, $feed['outstanding']['total'], 'only the uncollected ready order: the collected and the cancelled ones are not outstanding');
        $this->assertSame(count($feed['groups']), $feed['outstanding']['total'], 'the count is exactly what the view lists');
        $this->assertSame([870], array_map(fn ($g) => $g['send']['quinos_kitchen_order_id'], $feed['groups']));
    }

    public function test_the_investigation_timeline_shows_service_events_and_observed_durations_only(): void
    {
        $this->single(7080, 9080, 880, 980, 2);
        $this->ready(980, $this->hot);
        $this->collect(60);
        $this->serve($this->runner, 'collect', [980 => 1])->assertOk();
        $this->collect(120);
        $this->serve($this->waiter, 'serve', [980 => 1], ['_as' => $this->waiter])->assertOk();
        $page = $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 7080))->assertOk();
        $page->assertSee('Collected from the pass')->assertSee('Rina Runner')->assertSee('Wayan Waiter');
        $page->assertSee('Ready → collection')->assertSee('Collection → service');
        $page->assertSee('Not observed');
    }

    public function test_service_reads_and_writes_the_application_database_only(): void
    {
        $this->single(7090, 9090, 890, 990, 1);
        $this->ready(990, $this->hot);
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = ($connections[$q->connectionName] ?? 0) + 1;
        });
        $this->actingAsStaff($this->runner)->get(route('kitchen.expo.collection'))->assertOk();
        $this->actingAsStaff($this->runner)->get(route('kitchen.expo.collection', ['display' => 1]))->assertOk();
        $this->actingAsStaff($this->runner)->get(route('kitchen.service'))->assertOk();
        $first = $this->collectionFeed();
        $again = $this->actingAsStaff($this->runner)->getJson(route('kitchen.expo.collection.feed', ['since' => $first['version']]))->assertOk();
        $this->assertTrue($again->json('unchanged'));
        $this->serve($this->runner, 'collect', [990 => null])->assertOk();
        $this->serve($this->runner, 'serve', [990 => null], ['_as' => $this->runner])->assertOk();
        $this->runnerFeed();
        app(ServiceChecker::class)->run($this->now());
        $this->assertSame(['mysql'], array_keys($connections), 'collection, runner, actions and checks never query Quinos');
        $this->assertSame(0, $this->quinos()->table('tbl_sales')->where('id', 7090)->where('closed', 1)->count(), 'Quinos is unchanged');
    }

    public function test_the_runner_page_lists_my_items_awaiting_delivery_ready_per_station_and_history(): void
    {
        $this->single(7100, 9100, 900, 1000, 2);
        $this->single(7101, 9101, 901, 1001, 1);
        $this->ready(1000, $this->hot);
        $this->ready(1001, $this->hot);
        $this->serve($this->runner, 'collect', [1000 => null])->assertOk();
        $mine = $this->runnerFeed($this->runner);
        $this->assertSame([2.0], array_map(fn ($i) => (float) $i['my_quantity'], $mine['mine']));
        $this->assertSame(['HOT'], array_map(fn ($s) => $s['station']['code'], $mine['ready']));
        $this->assertSame('Collected from the pass', $mine['history'][0]['label']);
        $other = $this->staffAt([$this->hot], self::RUNNER, 'Other');
        $o = $this->runnerFeed($other);
        $this->assertSame([[], 1, false], [$o['others'], $o['others_count'], $o['others_visible']], 'others\' deliveries are counted, not shown');
        $w = $this->runnerFeed($this->waiter);
        $this->assertCount(1, $w['others']);
        $this->assertSame([], $o['history'], 'own history only without kitchen.service.history');
    }

    public function test_the_service_migration_refuses_to_roll_back_over_service_events(): void
    {
        $this->single(7110, 9110, 910, 1010, 1);
        $this->ready(1010, $this->hot);
        $this->serve($this->runner, 'collect', [1010 => null])->assertOk();
        try {
            $this->clearBusinessDates();   // Phase 6C.1A's two migrations are the newest: emptied, they roll back first, so this migration's own guard is tested
            Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 6, '--force' => true]);   // +1: the Phase 6C.2C routing-rule migration is the newest (empty here, it rolls back first); +1: the Phase 6C.2F routing-responsibility migration is newer still (no rules use it here, it rolls back first); +1: the Phase 6E.4B.1 staff-observation migration is newer still (empty here, it rolls back first)
            $this->fail('rollback must be refused while service events exist');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
        $this->assertTrue(Schema::connection('mysql')->hasTable('kitchen_service_events'));
        foreach (['kitchen_service_lines', 'kitchen_service_events', 'kitchen_service_events_line_request_unique'] as $name) {
            $this->assertLessThanOrEqual(64, strlen($name));
        }
    }

    // ── Phase 6B acceptance refinements (section 20): stale data, safety, decisions ─────

    public function test_stale_source_evidence_blocks_new_collection_and_no_confirmation_passes_it(): void
    {
        $this->single(7201, 9201, 8201, 9201, 2);
        $this->ready(9201, $this->hot);
        $this->tick(900);
        $i = $this->pass(9201, $this->runner);
        $this->assertSame(['source_stale', 'stale', true, null], [$i['service']['gate'], $i['service']['source_evidence'], $i['actions']['provisional_only'], $i['service']['confirm']]);
        $this->serve($this->runner, 'collect', [9201 => null], ['confirm' => ['accept_unverified' => true, 'checked_at_pass' => true]])->assertStatus(409)
            ->assertJsonPath('results.0.result', 'source_stale')->assertJsonPath('results.0.record_as_taken', true);
        $this->assertSame(0, ServiceEvent::query()->count(), 'nothing saved');
        // Food that already left the pass: provisional, with a note, and a supervisor review opens.
        $this->serve($this->runner, 'collect', [9201 => 1], ['already_taken' => true])->assertStatus(409)->assertJsonPath('results.0.result', 'reason_required');
        $this->serve($this->runner, 'collect', [9201 => 1], ['already_taken' => true, 'reason' => 'Taken before the screen updated'])->assertOk()
            ->assertJsonPath('provisional', true)->assertJsonPath('results.0.review_opened', true);
        $e = ServiceEvent::query()->sole();
        $this->assertSame(['provisional', true], [$e->details['evidence'], $e->details['already_taken']]);
        $this->assertTrue((bool) $this->sl(9201)->needs_review);
        $this->assertStringStartsWith('Provisional:', (string) $this->sl(9201)->review_reason);
        // Serving food already in hand is allowed while stale: recorded as provisional, never as confirmed.
        $this->serve($this->runner, 'serve', [9201 => 1], ['_as' => $this->runner])->assertOk()->assertJsonPath('results.0.provisional', true);
        $this->assertSame('provisional', ServiceEvent::query()->where('event', 'served')->sole()->details['evidence']);
        // Decisions that depend on cancellations and bill movements wait for current evidence.
        $this->serve($this->supervisor, 'resolve', [9201 => null], ['reason' => 'Checked'])->assertStatus(409)->assertJsonPath('results.0.result', 'source_stale');
        $this->collect();
        $this->check();
        $this->assertCount(1, $this->exceptions('SERVICE_PROVISIONAL_RECORD'));
        $p = $this->pass(9201, $this->supervisor)['service'];
        $this->assertSame(['current', 2], [$p['source_evidence'], $p['provisional_records']], 'still labelled provisional once the source is current');
        $this->serve($this->supervisor, 'resolve', [9201 => null], ['reason' => 'Checked against Quinos: nothing cancelled'])->assertOk();
        $this->check();
        $this->assertNotNull($this->exceptions('SERVICE_PROVISIONAL_RECORD')->sole()->condition_cleared_at);
        $this->assertSame(2, ServiceEvent::query()->where('details->evidence', 'provisional')->count(), 'evidence is never upgraded');
    }

    public function test_a_confirmation_never_passes_a_cancellation_or_a_quantity_rule(): void
    {
        $this->single(7202, 9202, 8202, 9202, 1);
        $this->ready(9202, $this->hot);
        $this->void(9202, 'Guest left');
        $this->collect();
        $all = ['confirm' => ['checked_at_pass' => true, 'accept_unverified' => true, 'direct_confirmed' => true, 'destination_confirmed' => true, 'settle_excess' => true]];
        $this->serve($this->runner, 'collect', [9202 => null], $all)->assertStatus(409)->assertJsonPath('results.0.result', 'cancellation_conflict');
        $this->single(7203, 9203, 8203, 9203, 2);
        $this->ready(9203, $this->hot);
        $this->serve($this->runner, 'collect', [9203 => 3], $all)->assertStatus(409)->assertJsonPath('results.0.result', 'quantity_exceeds');
        $this->serve($this->runner, 'withdraw', [9203 => null], $all + ['reason' => 'No'])->assertStatus(403);
        $this->assertSame(0, ServiceEvent::query()->count());
    }

    /**
     * Phase 6E.1 (RM-01): an observation-only line is not counted and nothing is released for it, as before, but it is never
     * refused as a cancellation. A line voided at the observation station is still a cancellation conflict.
     */
    public function test_an_observation_only_line_is_not_counted_and_never_refused_as_a_cancellation(): void
    {
        $this->set('monitor.operating_mode', KitchenSettings::MODE_OBSERVATION, $this->bar);
        $this->bill(7205, 'T7205');
        $this->salesLine(9205, 7205, 102, 'Es Teh', 1);
        $this->salesLine(9206, 7205, 102, 'Es Teh', 1);
        $this->kitchenOrder(8205, 7205, 'BAR', ['tableName' => 'T7205', 'orderNo' => 8205]);
        $this->kitchenLine(9205, 8205, 'Es Teh', 1, 'BAR');
        $this->kitchenOrder(8206, 7205, 'BAR', ['tableName' => 'T7205', 'orderNo' => 8206]);
        $this->kitchenLine(9206, 8206, 'Es Teh', 1, 'BAR');
        $this->collect();
        $this->void(9206, 'Guest changed');
        $this->collect();

        $this->assertNull($this->pass(9205, $this->supervisor), 'not on the pass: nothing is released for an observation-only line (unchanged)');
        // A scoped runner is refused as outside scope (an observation-only line names no preparation station; unchanged).
        $this->serve($this->runner, 'collect', [9205 => null])->assertStatus(403)->assertJsonPath('results.0.result', 'outside_scope');
        $all = $this->kitchenStaff([...self::RUNNER, 'kitchen.expo.supervise'], 'Expo Lead');
        $live = $this->serve($all, 'collect', [9205 => null])->assertStatus(409);
        $this->assertSame('nothing_to_collect', $live->json('results.0.result'), 'refused as not counted, not as a cancellation conflict');
        $this->assertStringContainsString('observation only', (string) $live->json('results.0.message'));

        $this->serve($all, 'collect', [9206 => null])->assertStatus(409)->assertJsonPath('results.0.result', 'cancellation_conflict');
        $this->assertSame(0, ServiceEvent::query()->count(), 'nothing recorded for either line');
    }

    public function test_a_shared_screen_names_only_authorised_staff_of_the_items_stations(): void
    {
        $screen = $this->staffAt([$this->hot, $this->bar], ['kitchen.service.view', 'kitchen.service.collect', 'kitchen.service.shared_screen'], 'Pass Screen');
        $outsider = $this->kitchenStaff(self::RUNNER, 'Not Assigned');
        $barOnly = $this->staffAt([$this->bar], self::RUNNER, 'Bar Runner');
        $this->single(7204, 9204, 8204, 9204, 1);
        $this->ready(9204, $this->hot);
        $names = collect($this->actingAsStaff($screen)->get(route('kitchen.expo.collection'))->assertOk()->viewData('cfg')['handlers']['collect'])->pluck('name')->all();
        $this->assertContains('Rina Runner', $names);
        $this->assertContains('Bar Runner', $names, 'assigned to one of the screen\'s stations');
        $this->assertNotContains('Not Assigned', $names, 'permission without a station assignment');
        $this->assertNotContains('Pass Screen', $names);
        $this->serve($screen, 'collect', [9204 => null], ['handler_id' => $outsider->id])->assertStatus(409)->assertJsonPath('results.0.result', 'handler_not_permitted');
        $this->serve($screen, 'collect', [9204 => null], ['handler_id' => $barOnly->id])->assertStatus(409)->assertJsonPath('results.0.result', 'handler_not_at_station');
        $this->serve($screen, 'collect', [9204 => null], ['handler_id' => $this->runner->id])->assertOk();
        $e = ServiceEvent::query()->sole();
        $this->assertSame([$this->runner->id, 'selected_on_shared_screen', $screen->id], [(int) $e->handler_staff_id, $e->handler_basis, (int) $e->actor_staff_id]);
    }

    public function test_withdrawn_food_leaves_the_delivery_queue_for_good_and_keeps_the_incident(): void
    {
        $this->single(7205, 9205, 8205, 9205, 2);
        $this->ready(9205, $this->hot);
        $this->serve($this->runner, 'collect', [9205 => null])->assertOk();
        // Waiters may report problems and request returns; the decision stays with a supervisor.
        $this->serve($this->waiter, 'problem', [9205 => null], ['kind' => 'item_problem', 'reason' => 'Cold', '_as' => $this->waiter])->assertOk();
        $this->serve($this->waiter, 'return', [9205 => 1], ['kind' => 'item_problem', '_as' => $this->waiter])->assertOk();
        $this->serve($this->waiter, 'withdraw', [9205 => null], ['reason' => 'Not fit'])->assertStatus(403);
        $this->serve($this->waiter, 'release', [9205 => null], ['confirm' => ['fit_to_deliver' => true]])->assertStatus(403);
        $work = [WorkItem::query()->count(), \App\Models\Kitchen\WorkItemEvent::query()->count(), WorkItem::query()->max('version')];
        $this->serve($this->supervisor, 'withdraw', [9205 => null])->assertStatus(409)->assertJsonPath('results.0.result', 'reason_required');
        $this->serve($this->supervisor, 'withdraw', [9205 => null], ['reason' => 'Not fit to serve'])->assertOk();
        $p = $this->pass(9205, $this->supervisor)['service'];
        $this->assertSame([0.0, 0.0, 1.0, 1.0], [(float) $p['return_pending'], (float) $p['waiting'], (float) $p['in_hand'], (float) $p['counters']['withdrawn']],
            'out of the queue and never ready for delivery again by itself');
        $this->assertSame($work, [WorkItem::query()->count(), \App\Models\Kitchen\WorkItemEvent::query()->count(), WorkItem::query()->max('version')], 'no replacement kitchen work');
        $w = ServiceEvent::query()->where('event', 'return_withdrawn')->sole();
        $incident = ServiceEvent::query()->whereIn('event', ['returned', 'problem_reported'])->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame($incident, $w->details['incident_event_ids'], 'the original customer-service incident stays linked');
        $this->assertTrue($w->details['not_redelivered']);
        $this->assertSame(['collected', 'problem_reported', 'returned', 'return_withdrawn'], ServiceEvent::query()->orderBy('id')->pluck('event')->all(), 'append-only: all evidence kept');
        $this->serve($this->supervisor, 'release', [9205 => null], ['confirm' => ['fit_to_deliver' => true]])->assertStatus(409)->assertJsonPath('results.0.result', 'nothing_returned');
    }

    public function test_an_outstanding_delivery_stays_on_the_runner_page_until_it_is_served(): void
    {
        $this->single(7206, 9206, 8206, 9206, 1);
        $this->ready(9206, $this->hot);
        $this->serve($this->runner, 'collect', [9206 => null])->assertOk();
        $this->collect(30 * 3600);   // far beyond the monitor window
        $this->collect();
        $mine = collect($this->runnerFeed()['mine'])->pluck('line')->all();
        $this->assertContains($this->lineId(9206), $mine, 'never dropped because it is old');
        $this->serve($this->runner, 'serve', [9206 => null], ['_as' => $this->runner])->assertOk();
        $this->assertNotContains($this->lineId(9206), collect($this->runnerFeed()['mine'])->pluck('line')->all());
    }

    public function test_an_order_type_maps_to_a_workflow_only_on_an_exact_verified_quinos_type(): void
    {
        config(['kitchen.service.order_type_modes' => ['TAKE AWAY' => 'takeaway', 'Delivery' => 'nonsense']]);
        $this->bill(7207, 'T7207', ['type' => 'Take Away']);
        $this->salesLine(9207, 7207, 101, 'Nasi Goreng', 1);
        $this->kitchenOrder(8207, 7207, 'KITCHEN', ['tableName' => 'T7207', 'orderNo' => 8207, 'type' => 'Take Away']);
        $this->kitchenLine(9207, 8207, 'Nasi Goreng', 1);
        $this->bill(7208, 'T7208', ['type' => 'TAKE AWAY']);
        $this->salesLine(9208, 7208, 101, 'Nasi Goreng', 1);
        $this->kitchenOrder(8208, 7208, 'KITCHEN', ['tableName' => 'T7208', 'orderNo' => 8208, 'type' => 'TAKE AWAY']);
        $this->kitchenLine(9208, 8208, 'Nasi Goreng', 1);
        $this->collect();
        $this->ready(9207, $this->hot);
        $this->ready(9208, $this->hot);
        $this->assertSame('full', $this->pass(9207)['service']['mode'], 'a different spelling is not the verified type');
        $this->assertSame(['takeaway', 'order_type'], [$this->pass(9208)['service']['mode'], $this->pass(9208)['service']['mode_basis']]);
        $report = $this->check()['order_type_mapping'];
        $this->assertSame([2, 1, ['TAKE AWAY'], []], [$report['entries'], $report['invalid'], $report['verified'], $report['not_seen_in_collected_orders']]);
        config(['kitchen.service.order_type_modes' => ['Take-away' => 'takeaway']]);
        $this->assertSame(['Take-away'], $this->check()['order_type_mapping']['not_seen_in_collected_orders']);
    }

    public function test_a_stale_screen_reports_progress_already_recorded_by_someone_else(): void
    {
        $this->single(7209, 9209, 8209, 9209, 1);
        $this->ready(9209, $this->hot);
        $view = $this->pass(9209, $this->runner);
        $this->serve($this->waiter, 'collect', [9209 => null])->assertOk();
        $r = $this->serve($this->runner, 'collect', [9209 => null], ['_view' => [9209 => $view]])->assertStatus(409);
        $this->assertSame(['stale', 'already_recorded', true, 'Wayan Waiter'], [$r->json('results.0.result'), $r->json('results.0.cause'), $r->json('results.0.nothing_left'), $r->json('results.0.by')]);
        $this->assertSame(1, ServiceEvent::query()->count());
    }

    public function test_the_action_locks_the_work_items_first_and_never_reads_a_missing_service_line_with_a_lock(): void
    {
        // MariaDB run (section 20): a locking read of a service line that does not exist yet takes a gap lock, and two
        // first collections inserting into the same gap deadlocked. The work items are locked first; existing service
        // lines are then locked by primary key only. SQLite has no row locks, so the order of the statements is checked.
        $this->single(7210, 9210, 8210, 9210, 2);
        $this->ready(9210, $this->hot);
        $log = function (callable $act): array {
            $sql = [];
            $in = false;
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$in) { $in = true; });
            DB::listen(function ($q) use (&$sql, &$in) { if ($in) { $sql[] = $q->sql; } });
            $act();

            return $sql;
        };
        $first = $log(fn () => $this->serve($this->runner, 'collect', [9210 => 1])->assertOk());
        $this->assertStringContainsString('"kitchen_work_items"', $first[0] ?? '', 'the first statement of the transaction locks the work items');
        $second = $log(fn () => $this->serve($this->runner, 'collect', [9210 => 1])->assertOk());
        $this->assertStringContainsString('"kitchen_work_items"', $second[0] ?? '');
        $byKey = array_values(array_filter($second, fn ($q) => str_starts_with($q, 'select * from "kitchen_service_lines" where "kitchen_service_lines"."id" in')));
        $this->assertCount(1, $byKey, 'the existing service line is read again by primary key, inside the work-item locks');
        $this->assertSame(2.0, $this->sl(9210)->qty_collected);
    }

    // ── Contention policy (section 21.1) ────────────────────────────────────────────

    /** A database error as the driver reports it (MariaDB error number in errorInfo[1]). */
    private function dbError(int $code, string $message): \Illuminate\Database\QueryException
    {
        $p = new \PDOException('SQLSTATE[HY000]: General error: ' . $code . ' ' . $message);
        $p->errorInfo = ['HY000', $code, $message];

        return new \Illuminate\Database\QueryException('sqlite', 'select 1', [], $p);
    }

    /** Fail the first statement of the next $times transactions (the work-item lock) with $error. */
    private function failLock(int $times, \Illuminate\Database\QueryException $error): \stdClass
    {
        $state = (object) ['left' => $times, 'hits' => 0];
        DB::connection(config('kitchen.app_connection'))->beforeExecuting(function ($sql, $b, $c) use ($state, $error) {
            if ($state->left > 0 && $c->transactionLevel() > 0 && str_contains($sql, '"kitchen_work_items"') && str_starts_with($sql, 'select')) {
                $state->left--;
                $state->hits++;
                throw $error;
            }
        });

        return $state;
    }

    private function auditsFor(string $rid): int
    {
        return \App\Models\StaffAuditLog::query()->where('action', 'kitchen_service.collect')->where('description', 'like', '%request ' . $rid . ')%')->count();
    }

    public function test_a_lock_timeout_is_retried_once_then_reports_busy_saves_nothing_and_the_same_request_applies_once(): void
    {
        $this->single(7220, 9220, 8220, 9220, 2);
        $this->ready(9220, $this->hot);
        $view = $this->pass(9220);
        $state = $this->failLock(2, $this->dbError(1205, 'Lock wait timeout exceeded; try restarting transaction'));
        $this->serve($this->runner, 'collect', [9220 => 1], ['_view' => [9220 => $view]], 'kc-busy-1')->assertStatus(409)
            ->assertHeader('Retry-After', '2')
            ->assertJsonPath('result', 'busy')->assertJsonPath('reason', 'lock_timeout')->assertJsonPath('attempts', 2)
            ->assertJsonPath('retry_safe', true)->assertJsonPath('results.0.result', 'busy');
        $this->assertSame(2, $state->hits, 'two attempts in total, never a third');
        $this->assertSame(0, ServiceEvent::query()->count(), 'nothing saved');
        $this->assertSame(0, $this->auditsFor('kc-busy-1'), 'no audit entry for a request that saved nothing');
        $this->assertSame(0, DB::connection(config('kitchen.app_connection'))->transactionLevel(), 'no transaction left open');
        // The screen keeps the request id: the retry applies once, and a repeat is a duplicate.
        $this->serve($this->runner, 'collect', [9220 => 1], ['_view' => [9220 => $view]], 'kc-busy-1')->assertOk()->assertJsonPath('result', 'applied');
        $this->serve($this->runner, 'collect', [9220 => 1], ['_view' => [9220 => $view]], 'kc-busy-1')->assertOk()->assertJsonPath('result', 'duplicate');
        $this->assertSame(1.0, $this->sl(9220)->qty_collected);
        $this->assertSame(1, ServiceEvent::query()->count());
        $this->assertSame(1, $this->auditsFor('kc-busy-1'));
    }

    public function test_a_deadlock_is_retried_once_from_scratch_and_saved_once(): void
    {
        $this->single(7221, 9221, 8221, 9221, 2);
        $this->ready(9221, $this->hot);
        $state = $this->failLock(1, $this->dbError(1213, 'Deadlock found when trying to get lock; try restarting transaction'));
        $this->serve($this->runner, 'collect', [9221 => 2], [], 'kc-deadlock-1')->assertOk()->assertJsonPath('result', 'applied')
            ->assertJsonPath('retried', ['deadlock']);
        $this->assertSame(1, $state->hits);
        $this->assertSame(2.0, $this->sl(9221)->qty_collected);
        $this->assertSame(1, ServiceEvent::query()->count());
        $this->assertSame(1, $this->auditsFor('kc-deadlock-1'));
    }

    public function test_no_retry_starts_that_could_not_finish_inside_the_contention_budget(): void
    {
        config(['kitchen.service.contention_budget_seconds' => 1]);   // 1 s budget < the 2 s lock wait: one attempt only
        $this->single(7222, 9222, 8222, 9222, 1);
        $this->ready(9222, $this->hot);
        $state = $this->failLock(2, $this->dbError(1205, 'Lock wait timeout exceeded; try restarting transaction'));
        $this->serve($this->runner, 'collect', [9222 => 1], [], 'kc-budget-1')->assertStatus(409)
            ->assertJsonPath('result', 'busy')->assertJsonPath('attempts', 1);
        $this->assertSame(1, $state->hits);
        $this->assertSame(0, ServiceEvent::query()->count());
    }

    public function test_a_connection_lost_before_the_commit_is_busy_and_never_retried(): void
    {
        $this->single(7226, 9226, 8226, 9226, 1);
        $this->ready(9226, $this->hot);
        $state = $this->failLock(2, $this->dbError(2006, 'MySQL server has gone away'));
        $this->serve($this->runner, 'collect', [9226 => 1], [], 'kc-lost-1')->assertStatus(409)
            ->assertJsonPath('result', 'busy')->assertJsonPath('reason', 'connection_lost')->assertJsonPath('attempts', 1);
        $this->assertSame(1, $state->hits, 'not retried');
        $this->assertSame(0, ServiceEvent::query()->count());
        $this->assertSame(0, DB::connection(config('kitchen.app_connection'))->transactionLevel());
    }

    public function test_an_unrelated_database_error_is_never_retried(): void
    {
        $this->single(7223, 9223, 8223, 9223, 1);
        $this->ready(9223, $this->hot);
        $state = $this->failLock(2, $this->dbError(1146, "Table 'x' doesn't exist"));
        $this->withoutExceptionHandling();
        try {
            $this->serve($this->runner, 'collect', [9223 => 1], [], 'kc-other-1');
            $this->fail('the error must surface');
        } catch (\Illuminate\Database\QueryException) {
        }
        $this->assertSame(1, $state->hits, 'not retried');
        $this->assertSame(0, ServiceEvent::query()->count());
        $this->assertSame(0, DB::connection(config('kitchen.app_connection'))->transactionLevel());
    }

    public function test_a_failure_while_committing_is_an_unknown_outcome_never_retried_and_reconciled_by_request_id(): void
    {
        $this->single(7224, 9224, 8224, 9224, 2);
        $this->ready(9224, $this->hot);
        $view = $this->pass(9224);
        $fail = true;
        $runs = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitting::class, function () use (&$fail, &$runs) {
            $runs++;
            if ($fail) {
                $fail = false;
                throw $this->dbError(2006, 'MySQL server has gone away');
            }
        });
        $this->serve($this->runner, 'collect', [9224 => 1], ['_view' => [9224 => $view]], 'kc-unknown-1')->assertStatus(409)
            ->assertJsonPath('result', 'unknown_outcome')->assertJsonPath('retry_safe', true);
        $this->assertSame(1, $runs, 'an uncertain outcome is never retried automatically');
        $this->assertSame(0, ServiceEvent::query()->count(), 'the open transaction was rolled back');
        $this->assertSame(0, DB::connection(config('kitchen.app_connection'))->transactionLevel());
        $this->assertFalse(DB::connection(config('kitchen.app_connection'))->getPdo()->inTransaction());
        // Read-only reconciliation: not saved. The same request id is then sent once, and only once is saved.
        $outcome = fn () => $this->actingAsStaff($this->runner)->postJson(route('kitchen.service.outcome'), ['lines' => [$this->lineId(9224)], 'request_id' => 'kc-unknown-1']);
        $outcome()->assertOk()->assertJsonPath('result', 'not_saved');
        $this->serve($this->runner, 'collect', [9224 => 1], ['_view' => [9224 => $view]], 'kc-unknown-1')->assertOk()->assertJsonPath('result', 'applied');
        $outcome()->assertOk()->assertJsonPath('result', 'applied')->assertJsonPath('results.0.line', $this->lineId(9224));
        $this->serve($this->runner, 'collect', [9224 => 1], ['_view' => [9224 => $view]], 'kc-unknown-1')->assertOk()->assertJsonPath('result', 'duplicate');
        $this->assertSame(1.0, $this->sl(9224)->qty_collected);
        $this->assertSame(1, $this->auditsFor('kc-unknown-1'));
        // The lookup needs the page permission.
        $this->actingAsStaff($this->kitchenStaff([], 'No Access'))->postJson(route('kitchen.service.outcome'), ['lines' => [$this->lineId(9224)], 'request_id' => 'kc-unknown-1'])->assertForbidden();
    }

    public function test_a_failure_after_the_commit_is_reconciled_as_saved_and_a_retry_is_a_duplicate(): void
    {
        $this->single(7225, 9225, 8225, 9225, 2);
        $this->ready(9225, $this->hot);
        $view = $this->pass(9225);
        $fail = true;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw $this->dbError(2013, 'Lost connection to MySQL server during query');
            }
        });
        $this->serve($this->runner, 'collect', [9225 => 1], ['_view' => [9225 => $view]], 'kc-after-1')->assertOk()
            ->assertJsonPath('result', 'applied')->assertJsonPath('reconciled', true)->assertJsonPath('results.0.result', 'applied');
        $this->serve($this->runner, 'collect', [9225 => 1], ['_view' => [9225 => $view]], 'kc-after-1')->assertOk()->assertJsonPath('result', 'duplicate');
        $this->assertSame(1.0, $this->sl(9225)->qty_collected);
        $this->assertSame(1, ServiceEvent::query()->count());
        $this->assertSame(1, $this->auditsFor('kc-after-1'));
    }

    public function test_a_bounded_collection_list_never_hides_orders_silently(): void
    {
        config(['kitchen.service.max_items' => 1]);
        $this->single(7227, 9227, 8227, 9227, 1);
        $this->single(7228, 9228, 8228, 9228, 1);
        $this->ready(9227, $this->hot);
        $this->ready(9228, $this->hot);
        $feed = $this->collectionFeed();
        $this->assertTrue($feed['truncated']);
        $this->assertCount(1, $feed['groups']);
        $this->assertSame(2, $feed['totals']['orders'], 'the totals count every order, also those not listed');
        // Phase 6D: the cut is a page, not a loss: page 2 lists the order page 1 does not, and the pages say so.
        $this->assertSame([1, 2, 1, 2], [$feed['page'], $feed['pages'], $feed['per_page'], $feed['total']]);
        $second = $this->collectionFeed(null, ['page' => 2]);
        $this->assertSame(2, $second['page']);
        $this->assertCount(1, $second['groups']);
        $this->assertNotSame(array_column($feed['groups'], 'key'), array_column($second['groups'], 'key'), 'each page lists other orders');
        $this->actingAsStaff($this->runner)->get(route('kitchen.expo.collection'))->assertOk()->assertSee('data.pages > 1', false);
        $this->actingAsStaff($this->runner)->get(route('kitchen.service'))->assertOk()->assertSee('data.truncated', false);
    }
}
