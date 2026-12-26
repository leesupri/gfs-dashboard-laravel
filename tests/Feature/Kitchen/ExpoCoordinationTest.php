<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\NoPreparationRule;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use App\Services\Kitchen\Expo\Coordination;
use App\Services\Kitchen\Expo\CoordinationChecker;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6A Expo coordination (phase6a-implementation.md): readiness derived from station work items,
 * one logical item per kitchen line however many stations it reaches, release groups (together,
 * independent, scheduled), acknowledgement-only stations, cancellations, bill movements, station scope,
 * coordination exceptions, and the rule that Expo reads the application database only.
 */
class ExpoCoordinationTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    private Station $bar;

    private StaffUser $expo;

    private StaffUser $cook;

    private StaffUser $barista;

    private StaffUser $admin;

    private const COOK = ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.prepare', 'kitchen.monitor.complete', 'kitchen.monitor.cancel_ack'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = $this->station('HOT', 1);
        $this->bar = $this->station('BAR', 2);
        $this->collect();
        $this->expo = $this->kitchenStaff(['kitchen.expo.supervise', 'kitchen.investigation.view', 'kitchen.exceptions.view'], 'Expo Sari');
        $this->admin = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.configure', 'kitchen.monitor.correct'], 'Admin');
        $this->cook = $this->staffAt($this->hot, self::COOK, 'Budi');
        $this->barista = $this->staffAt($this->bar, self::COOK, 'Dewi');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function station(string $code, int $printer, string $kind = 'preparation'): Station
    {
        $s = Station::query()->create(['code' => $code, 'name' => 'Station ' . $code, 'kind' => $kind, 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $this->now()]);
        StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $printer, 'quinos_printer_name' => 'x', 'role' => $kind === 'preparation' ? 'prepare' : 'expo',
            'state' => 'applied', 'valid_from' => $this->now(), 'created_by' => 1]);

        return $s;
    }

    private function staffAt(Station $s, array $permissions, string $name): StaffUser
    {
        $u = $this->kitchenStaff($permissions, $name);
        StationStaff::query()->create(['station_id' => $s->id, 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1]);

        return $u;
    }

    private function set(string $key, int $value, ?Station $s = null): void
    {
        app(KitchenSettings::class)->set($this->admin, $key, $value, $s?->id, 'Phase 6A test setting', null);
    }

    private function work(int $quinosLine): \Illuminate\Support\Collection
    {
        return WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLine)->value('id'))->orderBy('station_key')->get();
    }

    private function at(int $quinosLine, Station $s): WorkItem
    {
        return $this->work($quinosLine)->firstWhere('station_key', $s->id);
    }

    private function act(StaffUser $u, string $action, array $items, ?float $qty = null)
    {
        $body = ['action' => $action, 'via' => 'item', 'request_id' => 'test-' . uniqid(),
            'items' => array_map(fn (WorkItem $w) => ['id' => $w->id, 'version' => (int) $w->refresh()->version], $items)];
        if ($qty !== null) {
            $body['quantity'] = $qty;
        }

        return $this->actingAsStaff($u)->postJson(route('kitchen.monitor.progress'), $body);
    }

    private function ackOnly(StaffUser $u, array $items)
    {
        return $this->actingAsStaff($u)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => array_map(fn ($w) => $w->id, $items), 'via' => 'item', 'request_id' => 'test-' . uniqid()]);
    }

    private function feed(?StaffUser $u = null, array $params = []): array
    {
        return $this->actingAsStaff($u ?? $this->expo)->getJson(route('kitchen.expo.feed', $params))->assertOk()->json();
    }

    /** @return list<array<string, mixed>> groups of one send (Quinos kitchen order id) */
    private function sendGroups(int $kitchenOrder, ?StaffUser $u = null, array $params = []): array
    {
        return array_values(array_filter($this->feed($u, $params)['groups'], fn ($g) => $g['send']['quinos_kitchen_order_id'] === $kitchenOrder));
    }

    private function group(int $kitchenOrder, ?StaffUser $u = null): array
    {
        $g = $this->sendGroups($kitchenOrder, $u);
        $this->assertCount(1, $g, 'one coordination group for the send');

        return $g[0];
    }

    private function exceptions(string $code): \Illuminate\Support\Collection
    {
        return ExceptionCase::query()->where('code', $code)->get();
    }

    private function check(): array
    {
        $now = $this->now();
        app(AcknowledgementChecker::class)->run($now);
        app(WorkflowChecker::class)->run($now);

        return app(CoordinationChecker::class)->run($now);
    }

    /** Bill 6001: Nasi Goreng (2, HOT, paid modifier and instruction) and a shared Mixed Platter (HOT and BAR) in one send. */
    private function sharedOrder(): void
    {
        $this->bill(6001, 'Balkon B05');
        $this->salesLine(9601, 6001, 101, 'Nasi Goreng', 2, ['remark' => 'Tidak pedas']);
        $this->salesLine(9602, 6001, 201, 'Extra Telur', 2, ['parent_id' => 9601]);
        $this->salesLine(9603, 6001, 103, 'Mixed Platter', 1);
        $this->kitchenOrder(601, 6001, 'KITCHENBAR', ['tableName' => 'Balkon B05', 'orderNo' => 21]);
        $this->kitchenLine(701, 601, 'Nasi Goreng', 2, 'KITCHEN', ['modifiers' => 'Tanpa Bawang']);
        $this->kitchenLine(702, 601, 'Extra Telur', 2, 'KITCHEN', ['parent_id' => 701]);
        $this->kitchenLine(703, 601, 'Tidak pedas', 1);
        $this->kitchenLine(704, 601, 'Mixed Platter', 1, 'KITCHENBAR');
        $this->collect();
    }

    private function single(int $bill, int $salesLine, int $order, int $line, float $qty, int $item = 101, string $name = 'Nasi Goreng', string $station = 'KITCHEN', array $extra = []): void
    {
        $this->bill($bill, 'T' . $bill);
        $this->salesLine($salesLine, $bill, $item, $name, $qty);
        $this->kitchenOrder($order, $bill, $station, ['tableName' => 'T' . $bill]);
        $this->kitchenLine($line, $order, $name, $qty, $station, $extra);
        $this->collect();
    }

    /** The station screen's view of one work item (Live Kitchen Monitor feed). */
    private function stationItem(StaffUser $u, Station $s, int $workItemId): array
    {
        $items = collect($this->actingAsStaff($u)->getJson(route('kitchen.monitor.feed', ['station' => $s->id]))->assertOk()->json('cards'))
            ->flatMap(fn ($c) => collect($c['items'])->flatMap(fn ($i) => [$i, ...($i['children'] ?? [])]))->keyBy('work_item_id');
        $this->assertTrue($items->has($workItemId), 'work item on the station screen');

        return $items->get($workItemId);
    }

    /** Expo requirement of a work item, from the Expo feed (any scope). */
    private function expoRequirement(int $kitchenOrder, int $workItemId, array $params = []): array
    {
        foreach ($this->sendGroups($kitchenOrder, null, $params) as $g) {
            foreach ($g['items'] as $i) {
                foreach ($i['requirements'] as $r) {
                    if ($r['work_item_id'] === $workItemId) {
                        return $r + ['item_state' => $i['state'], 'group_state' => $g['state']];
                    }
                }
            }
        }
        $this->fail('requirement not on the Expo');
    }

    /** Collect every four minutes (inside the coverage limit) until the given minutes have passed. */
    private function advance(int $minutes): void
    {
        $left = $minutes * 60;
        while ($left > 0) {
            $step = min(240, $left);
            $this->collect($step);
            $left -= $step;
        }
    }

    private function missingRecordException(int $bill, string $subjectAt): ExceptionCase
    {
        $ex = ExceptionCase::query()->create(['reference' => 'pending', 'origin' => 'integrity_check', 'check_type' => 'transaction', 'code' => 'TXN_EXPECTED_NOT_OBSERVED',
            'severity' => 'error', 'fingerprint' => 'TXN_EXPECTED_NOT_OBSERVED|test:' . $bill, 'title' => 'Expected kitchen record not observed', 'status' => 'open',
            'quinos_sales_id' => $bill, 'subject_at' => $subjectAt, 'first_observed_at' => now(), 'last_observed_at' => now()]);
        $ex->forceFill(['reference' => \App\Services\Kitchen\Exceptions\ExceptionRecorder::reference($ex)])->save();

        return $ex;
    }

    // ── Readiness ────────────────────────────────────────────────────────────────────

    public function test_a_single_station_order_is_ready_for_collection_only_when_its_portions_are_ready(): void
    {
        $this->single(6010, 9610, 610, 710, 2);
        $g = $this->group(610);
        $this->assertSame(['waiting', 'together', 1], [$g['state'], $g['release']['mode'], $g['counts']['items']]);
        $w = $this->at(710, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->assertSame('preparing', $this->group(610)['state']);
        $this->act($this->cook, 'ready', [$w], 1)->assertOk();
        $g = $this->group(610);
        $this->assertSame(['partial', 1.0, 2.0], [$g['state'], (float) $g['items'][0]['ready_qty'], (float) $g['items'][0]['effective']], 'ready vs effective, not ready');
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $g = $this->group(610);
        $this->assertSame(['ready', 'Ready for collection'], [$g['state'], $g['label']]);
        $this->assertNotNull($g['done_at']);
    }

    public function test_one_logical_item_at_two_stations_is_counted_once_and_needs_both(): void
    {
        $this->sharedOrder();
        $g = $this->group(601);
        $this->assertSame(2, $g['counts']['items'], 'Nasi Goreng and Mixed Platter: modifier and instruction lines are not items');
        $platter = collect($g['items'])->firstWhere('description', 'Mixed Platter');
        $this->assertCount(2, $platter['requirements'], 'one logical item, two station requirements');
        $this->assertSame(1.0, (float) $platter['effective'], 'quantity counted once, not once per station');
        $nasi = collect($g['items'])->firstWhere('description', 'Nasi Goreng');
        $this->assertSame([['description' => 'Extra Telur', 'quantity' => 2, 'cancelled' => false]], $nasi['children']);
        $this->assertSame(['Tidak pedas'], $nasi['instructions']);

        $this->act($this->cook, 'ack_start', [$this->at(701, $this->hot), $this->at(704, $this->hot)])->assertOk();
        $this->act($this->cook, 'ready', [$this->at(701, $this->hot), $this->at(704, $this->hot)])->assertOk();
        $g = $this->group(601);
        $this->assertSame('partial', $g['state'], 'ready at HOT, still waiting at BAR');
        $this->assertSame('partial', collect($g['items'])->firstWhere('description', 'Mixed Platter')['state']);
        $this->assertSame(['HOT' => 'ready', 'BAR' => 'waiting'], collect($g['stations'])->mapWithKeys(fn ($s) => [$s['code'] => $s['state']])->only(['HOT', 'BAR'])->sortKeysDesc()->all());
        $this->act($this->barista, 'ack_start', [$this->at(704, $this->bar)])->assertOk();
        $this->act($this->barista, 'ready', [$this->at(704, $this->bar)])->assertOk();
        $this->assertSame('ready', $this->group(601)['state']);
    }

    public function test_partial_quantities_at_two_stations_use_the_lower_progress_never_a_sum(): void
    {
        $this->bill(6020, 'T20');
        $this->salesLine(9620, 6020, 103, 'Mixed Platter', 3);
        $this->kitchenOrder(620, 6020, 'KITCHENBAR');
        $this->kitchenLine(720, 620, 'Mixed Platter', 3, 'KITCHENBAR');
        $this->collect();
        $this->act($this->cook, 'ack_start', [$this->at(720, $this->hot)])->assertOk();
        $this->act($this->cook, 'ready', [$this->at(720, $this->hot)], 3)->assertOk();
        $this->act($this->barista, 'ack_start', [$this->at(720, $this->bar)])->assertOk();
        $this->act($this->barista, 'ready', [$this->at(720, $this->bar)], 1)->assertOk();
        $i = $this->group(620)['items'][0];
        $this->assertSame([1.0, 3.0, 'partial'], [(float) $i['ready_qty'], (float) $i['effective'], $i['state']], '1 of 3 complete platters (HOT 3, BAR 1): never 4');
    }

    public function test_decimal_and_whole_quantities_are_never_summed_across_items(): void
    {
        $this->bill(6025, 'T25');
        $this->salesLine(9625, 6025, 101, 'Nasi Goreng', 2);
        $this->salesLine(9626, 6025, 101, 'Ikan Bakar (kg)', 0.75);
        $this->kitchenOrder(625, 6025);
        $this->kitchenLine(725, 625, 'Nasi Goreng', 2);
        $this->kitchenLine(726, 625, 'Ikan Bakar (kg)', 0.75);
        $this->collect();
        $this->act($this->cook, 'ack_start', [$this->at(725, $this->hot), $this->at(726, $this->hot)])->assertOk();
        $this->act($this->cook, 'ready', [$this->at(726, $this->hot)])->assertOk();
        $g = $this->group(625);
        $this->assertSame(['items' => 2, 'ready' => 1], array_intersect_key($g['counts'], ['items' => 0, 'ready' => 0]), 'item counts, never a quantity total');
        $this->assertSame(0.75, (float) collect($g['items'])->firstWhere('description', 'Ikan Bakar (kg)')['ready_qty']);
        $this->assertArrayNotHasKey('quantity', $g['counts']);
    }

    // ── Coordination policies ────────────────────────────────────────────────────────

    public function test_independent_beverages_are_released_on_their_own_and_the_policy_is_kept_from_creation(): void
    {
        $this->set('expo.release_independently', 1, $this->bar);
        $this->bill(6030, 'T30');
        $this->salesLine(9630, 6030, 101, 'Nasi Goreng', 1);
        $this->salesLine(9631, 6030, 102, 'Es Teh', 2);
        $this->kitchenOrder(630, 6030, 'KITCHENBAR');
        $this->kitchenLine(730, 630, 'Nasi Goreng', 1, 'KITCHEN');
        $this->kitchenLine(731, 630, 'Es Teh', 2, 'BAR');
        $this->collect();
        $this->assertSame(['independent', 'configured_at_creation'], [$this->at(731, $this->bar)->release_mode, $this->at(731, $this->bar)->coordination_basis]);
        $groups = collect($this->sendGroups(630))->keyBy(fn ($g) => $g['release']['mode']);
        $this->assertSame(['independent', 'together'], $groups->keys()->sort()->values()->all());
        $this->act($this->barista, 'ack_start', [$this->at(731, $this->bar)])->assertOk();
        $this->act($this->barista, 'ready', [$this->at(731, $this->bar)])->assertOk();
        $groups = collect($this->sendGroups(630))->keyBy(fn ($g) => $g['release']['mode']);
        $this->assertSame(['ready', 'waiting'], [$groups['independent']['state'], $groups['together']['state']], 'drinks ready on their own; the food is not held or released by them');

        // A later change applies to new work only: existing items keep their recorded policy.
        $this->set('expo.release_independently', 0, $this->bar);
        $this->assertCount(2, $this->sendGroups(630), 'still two groups for the existing send');
        $this->assertFalse(collect($this->sendGroups(630))->flatMap(fn ($g) => $g['items'])->contains(fn ($i) => str_contains(implode(' ', $i['notes']), 'not recorded')));
    }

    public function test_a_scheduled_item_is_its_own_group_and_never_holds_or_delays_the_main_group(): void
    {
        $sent = Carbon::now()->addSeconds(10)->format('Y-m-d H:i:s');
        $this->bill(6040, 'T40');
        $this->salesLine(9640, 6040, 101, 'Nasi Goreng', 1);
        $this->salesLine(9641, 6040, 101, 'Es Krim', 1);
        $this->kitchenOrder(640, 6040);
        $this->kitchenLine(740, 640, 'Nasi Goreng', 1, 'KITCHEN', ['created' => $sent, 'display' => $sent]);
        $this->kitchenLine(741, 640, 'Es Krim', 1, 'KITCHEN', ['created' => $sent, 'display' => Carbon::parse($sent)->addMinutes(20)->format('Y-m-d H:i:s')]);
        $this->collect();
        $groups = collect($this->sendGroups(640))->keyBy(fn ($g) => $g['release']['mode']);
        $this->assertSame(['scheduled', 'waiting'], [$groups['scheduled']['state'], $groups['together']['state']]);
        $this->assertStringContainsString('20 min', $groups['scheduled']['release']['label']);
        $this->assertTrue(Carbon::parse($groups['scheduled']['eligible_at'])->gt(Carbon::parse($groups['together']['eligible_at'])->addMinutes(19)),
            'the delayed group counts its time from its own eligibility');
        $main = $this->at(740, $this->hot);
        $this->act($this->cook, 'ack_start', [$main])->assertOk();
        $this->act($this->cook, 'ready', [$main])->assertOk();
        $groups = collect($this->sendGroups(640))->keyBy(fn ($g) => $g['release']['mode']);
        $this->assertSame(['ready', 'scheduled'], [$groups['together']['state'], $groups['scheduled']['state']], 'the main group is ready; the dessert stays scheduled');
        $this->assertSame([], collect($this->feed(null, ['mode' => 'supervisor'])['attention']['longest_waiting'])->pluck('key')->filter(fn ($k) => str_contains($k, 'scheduled'))->all(), 'not listed as waiting');
    }

    public function test_an_additional_send_is_new_work_and_the_earlier_ready_send_keeps_its_history(): void
    {
        $this->single(6050, 9650, 650, 750, 1);
        $first = $this->at(750, $this->hot);
        $this->act($this->cook, 'ack_start', [$first])->assertOk();
        $this->act($this->cook, 'ready', [$first])->assertOk();
        $this->salesLine(9651, 6050, 101, 'Nasi Goreng', 1);
        $this->updateBill(6050, []);
        $this->kitchenOrder(651, 6050, 'KITCHEN', ['tableName' => 'T6050']);
        $this->kitchenLine(751, 651, 'Nasi Goreng', 1);
        $this->collect();
        $a = $this->group(650);
        $b = $this->group(651);
        $this->assertSame(['ready', 1, false], [$a['state'], $a['send']['seq'], $a['send']['additional']]);
        $this->assertSame(['waiting', 2, 2, true], [$b['state'], $b['send']['seq'], $b['send']['count'], $b['send']['additional']]);
        $this->assertSame([6050, 6050], [$a['bill']['original'], $b['bill']['original']], 'both tied to the bill, never merged into one group');
    }

    public function test_unrelated_bills_on_the_same_table_are_never_combined(): void
    {
        $this->bill(6060, 'T60');
        $this->bill(6061, 'T60');
        $this->salesLine(9660, 6060, 101, 'Nasi Goreng', 1);
        $this->salesLine(9661, 6061, 101, 'Nasi Goreng', 1);
        $this->kitchenOrder(660, 6060, 'KITCHEN', ['tableName' => 'T60']);
        $this->kitchenLine(760, 660, 'Nasi Goreng', 1);
        $this->kitchenOrder(661, 6061, 'KITCHEN', ['tableName' => 'T60']);
        $this->kitchenLine(761, 661, 'Nasi Goreng', 1);
        $this->collect();
        $this->assertSame([6060, 6061], [$this->group(660)['bill']['original'], $this->group(661)['bill']['original']]);
        $this->assertCount(2, $this->feed(null, ['q' => 'T60'])['groups']);
    }

    // ── Acknowledgement-only stations ────────────────────────────────────────────────

    public function test_an_acknowledgement_only_station_is_never_described_as_ready(): void
    {
        $this->set('monitor.track_preparation', 0, $this->bar);
        $this->bill(6070, 'T70');
        $this->salesLine(9670, 6070, 101, 'Nasi Goreng', 1);
        $this->salesLine(9671, 6070, 102, 'Es Teh', 1);
        $this->kitchenOrder(670, 6070, 'KITCHENBAR');
        $this->kitchenLine(770, 670, 'Nasi Goreng', 1, 'KITCHEN');
        $this->kitchenLine(771, 670, 'Es Teh', 1, 'BAR');
        $this->collect();
        $this->act($this->cook, 'ack_start', [$this->at(770, $this->hot)])->assertOk();
        $this->act($this->cook, 'ready', [$this->at(770, $this->hot)])->assertOk();
        $this->ackOnly($this->barista, [$this->at(771, $this->bar)])->assertOk();
        $g = $this->group(670);
        $this->assertSame(['check_at_pass', 'Ready at tracked stations', 1], [$g['state'], $g['label'], $g['counts']['not_tracked']]);
        $tea = collect($g['items'])->firstWhere('description', 'Es Teh');
        $this->assertSame('not_tracked', $tea['requirements'][0]['state']);
        $this->assertStringNotContainsString('Ready', $tea['requirements'][0]['label']);
        $this->assertNull($tea['ready_qty'], 'no ready quantity for an untracked station');
    }

    public function test_acknowledgement_completes_the_station_only_when_explicitly_configured(): void
    {
        $this->set('monitor.track_preparation', 0, $this->bar);
        $this->set('expo.ack_completes_station', 1, $this->bar);
        $this->single(6080, 9680, 680, 780, 1, 102, 'Es Teh', 'BAR');
        $w = $this->at(780, $this->bar);
        $this->assertTrue((bool) $w->ack_completes);
        $this->assertSame('waiting', $this->group(680)['state']);
        $this->ackOnly($this->barista, [$w])->assertOk();
        $g = $this->group(680);
        $this->assertSame('ready', $g['state']);
        $r = $g['items'][0]['requirements'][0];
        $this->assertSame('complete_ack', $r['state']);
        $this->assertStringContainsString('preparation not tracked', $r['label'], 'never described as food readiness');
        $this->assertSame(1, $g['counts']['ack_complete']);
    }

    // ── Cancellations ────────────────────────────────────────────────────────────────

    public function test_a_fully_cancelled_order_is_never_ready_for_collection(): void
    {
        $this->single(6090, 9690, 690, 790, 1);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9690)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => $this->now()]);
        $this->updateBill(6090, []);
        $this->collect();
        $g = $this->group(690);
        $this->assertSame(['all_excluded', 'Nothing to collect', 0, 1], [$g['state'], $g['label'], $g['counts']['items'], $g['counts']['excluded']]);
        $this->assertSame('cancelled', $g['items'][0]['exclusion']);
        $this->assertSame('automatic', $g['items'][0]['requirements'][0]['cancel']['notice'], 'evidence kept');
    }

    public function test_a_cancellation_after_readiness_holds_the_group_until_confirmed_then_counts_the_rest(): void
    {
        $this->single(6100, 9700, 700, 800, 3);
        $w = $this->at(800, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $this->assertSame('ready', $this->group(700)['state']);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9700)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => $this->now()]);
        $this->updateBill(6100, []);
        $this->collect();
        $g = $this->group(700);
        $this->assertSame(['cancellation_pending', true], [$g['state'], $g['flags']['cancel_pending']], 'a void after readiness is never silently absorbed');
        $this->act($this->cook, 'cancel_ack', [$w])->assertOk();
        $g = $this->group(700);
        $this->assertSame(['ready', 2.0, 2.0], [$g['state'], (float) $g['items'][0]['ready_qty'], (float) $g['items'][0]['effective']], 'two of the three still to collect');
        $this->assertCount(1, $this->feed()['groups'], 'not duplicated');
    }

    public function test_a_reduction_that_leaves_only_ready_portions_waits_for_the_station_to_confirm_then_reads_ready(): void
    {
        $this->single(6105, 9705, 705, 805, 2);
        $w = $this->at(805, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w], 1)->assertOk();
        $this->assertSame('partial', $this->group(705)['state']);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9705)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => $this->now()]);
        $this->updateBill(6105, []);
        $this->collect();
        if ($w->refresh()->cancel_notice === 'required') {
            $this->assertSame('cancellation_pending', $this->group(705)['state'], 'held until the station confirms');
            $this->act($this->cook, 'cancel_ack', [$w])->assertOk();
        }
        $w->refresh();
        $this->assertSame('preparing', $w->status, 'still open at the station: never closed silently');
        $g = $this->group(705);
        $r = $g['items'][0]['requirements'][0];
        $this->assertSame(['awaiting_confirmation', 'quantity_reached', 1.0, 1.0, null], [$g['state'], $r['state'], (float) $g['items'][0]['ready_qty'], (float) $g['items'][0]['effective'], $g['done_at']],
            'the required quantity is reached, but Ready for release waits for the station');
        $si = $this->stationItem($this->cook, $this->hot, $w->id);
        $this->assertSame(['quantity_reached', true, true, true], [$si['progress']['readiness']['phase'], $si['progress']['readiness']['confirmation_outstanding'],
            $si['actions']['ready'], $si['actions']['confirm_ready']], 'the station sees the same reading and is offered Confirm ready');
        $this->assertSame($si['progress']['readiness']['phase'], $r['readiness']['phase'], 'one readiness calculation');

        $keep = ['qty_started', 'qty_ready', 'cancel_notice', 'cancel_notice_qty', 'cancel_observed_at', 'cancel_ack_at', 'cancel_ack_by', 'first_ready_at', 'prep_started_at'];
        $evidence = array_map(static fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v, $w->only($keep));
        $events = \App\Models\Kitchen\WorkItemEvent::query()->where('work_item_id', $w->id)->orderBy('id')->get()->map->only(['id', 'event', 'quantity', 'details'])->all();
        $refused = $this->act($this->cook, 'ready', [$w], 1)->assertOk()->json('results.0.result');
        $this->assertSame('quantity_exceeds', $refused, 'no portion is manufactured beyond the required quantity');
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $w->refresh();
        $this->assertSame('ready', $w->status);
        $this->assertSame($evidence, array_map(static fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v, $w->only($keep)), 'preparation and cancellation evidence unchanged');
        $after = \App\Models\Kitchen\WorkItemEvent::query()->where('work_item_id', $w->id)->orderBy('id')->get();
        $this->assertSame($events, $after->take(count($events))->map->only(['id', 'event', 'quantity', 'details'])->all(), 'earlier events untouched (append-only)');
        $this->assertTrue((bool) ($after->last()->details['confirmed_after_reduction'] ?? false), 'the confirmation is its own recorded staff action');
        $g = $this->group(705);
        $this->assertSame(['ready', 'ready'], [$g['state'], $g['items'][0]['requirements'][0]['state']]);
        $this->assertNotNull($g['done_at']);
    }

    public function test_every_portion_ready_on_an_open_item_without_a_reduction_is_a_review_never_ready(): void
    {
        $this->single(6106, 9706, 706, 806, 2);
        $w = $this->at(806, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $w->refresh()->forceFill(['qty_ready' => 2])->save();   // a contradictory record: all portions ready, item still preparing
        $g = $this->group(706);
        $r = $g['items'][0]['requirements'][0];
        $this->assertSame(['needs_review', 'review'], [$g['state'], $r['state']]);
        $this->assertStringContainsString('still open with no quantity change', (string) $r['reason']);
        $this->assertSame('inconsistent', $this->stationItem($this->cook, $this->hot, $w->id)['progress']['readiness']['phase'], 'the station sees the same reading');
    }

    public function test_a_no_preparation_item_and_an_expo_station_line_do_not_count(): void
    {
        $pass = $this->station('PASS', 4, 'expo');
        $this->printer(4, 'PASS');
        $this->item(105, 'Kerupuk', [1]);
        $this->collect(160);
        $this->collect(160);
        NoPreparationRule::query()->create(['match_type' => 'item_id', 'match_value' => '105', 'effect' => 'exclude', 'reason' => 'Served from the counter', 'active' => true, 'created_by' => 1]);
        $this->bill(6110, 'T110');
        $this->salesLine(9710, 6110, 101, 'Nasi Goreng', 1);
        $this->salesLine(9711, 6110, 105, 'Kerupuk', 1);
        $this->kitchenOrder(710, 6110, 'KITCHENPASS');
        $this->kitchenLine(810, 710, 'Nasi Goreng', 1, 'KITCHENPASS');
        $this->kitchenLine(811, 710, 'Kerupuk', 1, 'KITCHEN');
        $this->collect();
        $this->assertSame('observer', $this->at(810, $pass)->coord_role);
        $g = $this->group(710);
        $this->assertSame(1, $g['counts']['items']);
        $this->assertSame('no_preparation', collect($g['items'])->firstWhere('description', 'Kerupuk')['exclusion']);
        $this->act($this->cook, 'ack_start', [$this->at(810, $this->hot)])->assertOk();
        $this->act($this->cook, 'ready', [$this->at(810, $this->hot)])->assertOk();
        $this->assertSame('ready', $this->group(710)['state'], 'the pass station sees the line; it does not hold the order back');
    }

    /**
     * Phase 6E.1 (RM-01) regression. Audit evidence (feed-expo.json, bill 186213): an observation-only line, not voided,
     * effective 1, read "Cancelled" with a strike-through on the Expo board because the item-level reason list had no
     * 'observation' entry and fell back to 'cancelled'. One send here mixes a live observation-only line, a preparation
     * line, a line voided at a preparation station, a line voided at the observation station and a shared line.
     */
    public function test_an_observation_only_line_is_never_presented_as_cancelled_in_a_mixed_order(): void
    {
        $this->item(106, 'Sate Ayam', [1]);
        $this->item(107, 'Jus Alpukat', [2]);
        $this->collect(160);
        $this->collect(160);
        $this->set('monitor.operating_mode', KitchenSettings::MODE_OBSERVATION, $this->bar);
        $this->bill(6120, 'T120');
        $this->salesLine(9720, 6120, 102, 'Es Teh', 1);          // BAR, observation only, live
        $this->salesLine(9721, 6120, 101, 'Nasi Goreng', 1);     // HOT, preparation required
        $this->salesLine(9722, 6120, 106, 'Sate Ayam', 1);       // HOT, voided below
        $this->salesLine(9723, 6120, 107, 'Jus Alpukat', 1);     // BAR, observation only, voided below
        $this->salesLine(9724, 6120, 103, 'Mixed Platter', 1);   // HOT (preparation) and BAR (observation)
        $this->kitchenOrder(720, 6120, 'KITCHENBAR', ['tableName' => 'T120']);
        $this->kitchenLine(820, 720, 'Es Teh', 1, 'BAR');
        $this->kitchenLine(821, 720, 'Nasi Goreng', 1, 'KITCHEN');
        $this->kitchenLine(822, 720, 'Sate Ayam', 1, 'KITCHEN');
        $this->kitchenLine(823, 720, 'Jus Alpukat', 1, 'BAR');
        $this->kitchenLine(824, 720, 'Mixed Platter', 1, 'KITCHENBAR');
        $this->collect();
        foreach ([9722, 9723] as $voided) {
            $this->quinos()->table('tbl_sales_lines')->where('id', $voided)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => $this->now()]);
        }
        $this->updateBill(6120, []);
        $this->collect();

        $this->assertSame(WorkItem::MODE_OBSERVATION, $this->at(820, $this->bar)->workflow_mode, 'BAR records observation only');
        $g = $this->group(720);
        $items = collect($g['items'])->keyBy('description');
        $read = fn (string $d) => [$items[$d]['state'], $items[$d]['exclusion']];
        $this->assertSame(['excluded', 'observation'], $read('Es Teh'), 'the defect: a live observation-only line was "cancelled"');
        $this->assertSame('Station in observation only (no workflow recorded)', $items['Es Teh']['requirements'][0]['label']);
        $this->assertSame(['excluded', 'cancelled'], $read('Sate Ayam'), 'a genuine cancellation at a preparation station still reads cancelled');
        $this->assertSame(['excluded', 'cancelled'], $read('Jus Alpukat'), 'a genuine cancellation at an observation station still reads cancelled');
        $this->assertSame('Cancelled', $items['Jus Alpukat']['requirements'][0]['label']);
        $this->assertSame(['waiting', null], $read('Nasi Goreng'));
        $this->assertSame(['waiting', null], $read('Mixed Platter'), 'the shared line waits for HOT only');
        $platter = collect($items['Mixed Platter']['requirements'])->keyBy(fn ($r) => $r['station']['code']);
        $this->assertSame(['waiting', 'excluded', 'observation'], [$platter['HOT']['state'], $platter['BAR']['state'], $platter['BAR']['exclusion']]);
        $this->assertSame(['waiting', 'Waiting', 2, 3, false], [$g['state'], $g['label'], $g['counts']['items'], $g['counts']['excluded'], $g['historical']]);

        // No new requirement: the observation station cannot acknowledge, and nothing at BAR holds the order back.
        $this->assertSame('observation_only', $this->ackOnly($this->barista, [$this->at(820, $this->bar)])->assertOk()->json('results.0.result'));
        $onScreen = $this->stationItem($this->barista, $this->bar, $this->at(820, $this->bar)->id);
        $this->assertNotSame('cancelled', $onScreen['progress']['readiness']['phase'], 'the station screen agrees: live, not cancelled');
        foreach ([821, 824] as $line) {
            $this->act($this->cook, 'ack_start', [$this->at($line, $this->hot)])->assertOk();
            $this->act($this->cook, 'ready', [$this->at($line, $this->hot)])->assertOk();
        }
        $g = $this->group(720);
        $this->assertSame(['ready', 'Ready for collection'], [$g['state'], $g['label']], 'readiness is decided by the preparation stations, as before');
        $this->assertSame('observation', collect($g['items'])->firstWhere('description', 'Es Teh')['exclusion']);
    }

    /** Phase 6E.1 (RM-01): a send with only observation-only lines is named as such, never "Nothing to collect" or cancelled. */
    public function test_an_all_observation_send_is_labelled_observation_only(): void
    {
        $this->set('monitor.operating_mode', KitchenSettings::MODE_OBSERVATION, $this->bar);
        $this->single(6121, 9725, 721, 825, 1, 102, 'Es Teh', 'BAR');
        $g = $this->group(721);
        $this->assertSame(['all_excluded', Coordination::OBSERVATION_GROUP_LABEL, 'observation'], [$g['state'], $g['label'], $g['items'][0]['exclusion']]);
        $this->assertSame('pending', $this->at(825, $this->bar)->status, 'nothing recorded for the station');
    }

    // ── Unknown routing, reviews and bill movements ──────────────────────────────────

    public function test_unknown_routing_keeps_the_group_in_review_and_raises_progress_unavailable(): void
    {
        $this->printer(9, 'GRILL');
        $this->item(108, 'Sate', [9]);
        $this->collect(160);
        $this->collect(160);
        $this->bill(6120, 'T120');
        $this->salesLine(9720, 6120, 101, 'Nasi Goreng', 1);
        $this->salesLine(9721, 6120, 108, 'Sate', 1);
        $this->kitchenOrder(720, 6120, 'KITCHENGRILL');
        $this->kitchenLine(820, 720, 'Nasi Goreng', 1, 'KITCHEN');
        $this->kitchenLine(821, 720, 'Sate', 1, 'GRILL');
        $this->collect();
        $this->act($this->cook, 'ack_start', [$this->at(820, $this->hot)])->assertOk();
        $this->act($this->cook, 'ready', [$this->at(820, $this->hot)])->assertOk();
        $g = $this->group(720);
        $this->assertSame('needs_review', $g['state'], 'never silently declared ready');
        $this->check();
        $this->assertCount(1, $this->exceptions('EXPO_PROGRESS_UNAVAILABLE'));
    }

    public function test_an_inactive_station_raises_progress_unavailable_and_it_clears_only_when_the_cause_is_gone(): void
    {
        $this->single(6130, 9730, 730, 830, 1);
        $this->hot->forceFill(['status' => 'inactive'])->save();
        $this->assertSame('needs_review', $this->group(730)['state']);
        $this->check();
        $ex = $this->exceptions('EXPO_PROGRESS_UNAVAILABLE')->sole();
        $this->assertNull($ex->condition_cleared_at);
        $this->hot->forceFill(['status' => 'active'])->save();
        $this->check();
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
    }

    public function test_ready_while_under_review_is_a_conflict_that_is_not_cleared_by_more_readiness(): void
    {
        $this->sharedOrder();
        $hot = $this->at(704, $this->hot);
        $this->act($this->cook, 'ack_start', [$hot])->assertOk();
        $this->act($this->cook, 'ready', [$hot])->assertOk();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9603)->update(['quantity' => 0.5]);   // quantity falls without a void: uncertain
        $this->updateBill(6001, []);
        $this->collect();
        $this->assertTrue((bool) $hot->refresh()->needs_review);
        $this->assertSame('needs_review', $this->group(601)['state']);
        $this->check();
        $ex = $this->exceptions('EXPO_READINESS_CONFLICT')->sole();
        $bar = $this->at(704, $this->bar);
        $this->act($this->barista, 'ack_start', [$bar])->assertOk();
        $this->act($this->barista, 'ready', [$bar])->assertOk();
        $this->check();
        $this->assertNull($ex->refresh()->condition_cleared_at, 'more readiness never clears it');
        $this->actingAsStaff($this->admin)->postJson(route('kitchen.monitor.correct'), ['id' => $hot->id, 'version' => (int) $hot->refresh()->version, 'status' => 'ready',
            'qty_started' => 0.5, 'qty_ready' => 0.5, 'resolve_review' => true, 'reason' => 'Half platter confirmed at the pass', 'request_id' => 'test-' . uniqid()])->assertOk();
        $bar->refresh();
        if ($bar->needs_review) {
            $this->actingAsStaff($this->admin)->postJson(route('kitchen.monitor.correct'), ['id' => $bar->id, 'version' => (int) $bar->version, 'status' => 'ready',
                'qty_started' => 0.5, 'qty_ready' => 0.5, 'resolve_review' => true, 'reason' => 'Half platter confirmed at the pass', 'request_id' => 'test-' . uniqid()])->assertOk();
        }
        $this->check();
        $this->assertNotNull($ex->refresh()->condition_cleared_at, 'cleared when the review is resolved');
    }

    public function test_a_reliable_transfer_shows_the_current_table_without_duplicating_portions(): void
    {
        $this->single(6140, 9740, 740, 840, 2);
        $w = $this->at(840, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w], 1)->assertOk();
        $this->bill(6141, 'Taman T2');
        $this->quinos()->table('tbl_sales_lines')->where('id', 9740)->update(['sales_id' => 6141]);
        $this->updateBill(6140, []);
        $this->collect();
        $this->collect();
        $g = $this->group(740);
        $this->assertSame([6140, 6141, 'reliable', 'T6140', 'Taman T2'], [$g['bill']['original'], $g['bill']['current'], $g['bill']['moved'], $g['table']['at_send'], $g['table']['now']]);
        $this->assertSame(1.0, (float) $g['items'][0]['ready_qty'], 'progress kept with the line');
        $this->assertCount(1, $this->feed()['groups'], 'one group: not shown again under the new bill');
    }

    public function test_an_uncertain_movement_stays_visible_for_review_and_progress_is_not_moved(): void
    {
        $this->single(6150, 9750, 750, 850, 2);
        $w = $this->at(850, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9750)->update(['quantity' => 1]);
        $this->updateBill(6150, []);
        $this->collect();
        $g = $this->group(750);
        $this->assertSame('needs_review', $g['state']);
        $this->assertSame(2.0, (float) $w->refresh()->qty_ready, 'completed progress never moved or reduced on a guess');
        $this->assertContains($g['key'], collect($this->feed(null, ['mode' => 'supervisor'])['attention']['unresolved'])->pluck('key')->all());
    }

    // ── Exception Centre ─────────────────────────────────────────────────────────────

    public function test_closed_bill_with_open_work_is_informational_off_by_default_waits_for_grace_and_never_auto_cleared(): void
    {
        $this->single(6160, 9760, 760, 860, 1);
        $this->updateBill(6160, ['closed' => 1]);
        $this->collect();
        $this->assertFalse($this->check()['closed_bill_check']);
        $this->assertCount(0, $this->exceptions('EXPO_COORDINATION_INCOMPLETE'));
        $this->set('expo.closed_bill_check', 1);
        $this->check();
        $this->assertCount(0, $this->exceptions('EXPO_COORDINATION_INCOMPLETE'), 'inside the grace period');
        $w = $this->at(860, $this->hot);
        $this->assertSame(['pending', null, 0.0], [$w->status, $w->ready_at, (float) $w->qty_ready], 'closure changes no work item');
        $this->assertSame('waiting', $this->group(760)['state'], 'payment is never readiness');
        $this->assertTrue($this->group(760)['bill']['closed']);
        $this->advance(16);
        $this->check();
        $ex = $this->exceptions('EXPO_COORDINATION_INCOMPLETE')->sole();
        $this->assertSame('info', $ex->severity, 'informational');
        $this->assertSame(['pending', null, 0.0], [$w->refresh()->status, $w->ready_at, (float) $w->qty_ready], 'still nothing marked ready, collected or served');
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $this->check();
        $this->assertSame(['open', null], [$ex->refresh()->status, $ex->condition_cleared_at], 'an order becoming ready never resolves it');
    }

    public function test_a_bill_first_seen_closed_when_collection_resumes_is_not_reported(): void
    {
        $this->set('expo.closed_bill_check', 1);
        $this->single(6161, 9761, 761, 861, 1);
        $this->tick(900);   // a collection gap: when the bill closed is unknown
        $this->updateBill(6161, ['closed' => 1]);
        $this->collect();
        $this->advance(20);
        $this->check();
        $this->assertCount(0, $this->exceptions('EXPO_COORDINATION_INCOMPLETE'), 'a closure first seen at the start of a coverage period is not reliable');
        $this->assertSame('waiting', $this->group(761)['state']);
    }

    // ── Security ─────────────────────────────────────────────────────────────────────

    public function test_permissions_are_enforced_on_every_page_and_the_feed(): void
    {
        $none = $this->kitchenStaff(['kitchen.monitor.all'], 'Monitor only');
        foreach ([route('kitchen.expo'), route('kitchen.expo', ['display' => 1]), route('kitchen.expo.coordination'), route('kitchen.expo.feed')] as $url) {
            $this->actingAsStaff($none)->get($url)->assertForbidden();
        }
        $viewer = $this->kitchenStaff(['kitchen.expo.view', 'kitchen.monitor.all'], 'Expo runner');
        $this->actingAsStaff($viewer)->get(route('kitchen.expo'))->assertOk();
        $this->actingAsStaff($viewer)->get(route('kitchen.expo', ['display' => 1]))->assertOk();
        $this->actingAsStaff($viewer)->get(route('kitchen.expo.coordination'))->assertForbidden();
        $this->actingAsStaff($viewer)->getJson(route('kitchen.expo.feed', ['mode' => 'supervisor']))->assertForbidden();
        $this->actingAsStaff($this->expo)->get(route('kitchen.expo.coordination'))->assertOk();
        $this->assertFalse(\App\Models\SecurityPermission::query()->where('staff_user_id', $this->cook->id)->where('route_name', 'like', 'kitchen.expo%')->exists(), 'nothing granted');
    }

    public function test_a_station_restricted_viewer_never_sees_another_stations_details_or_a_whole_order_ready(): void
    {
        $runner = $this->staffAt($this->bar, ['kitchen.expo.view'], 'Bar runner');
        $this->sharedOrder();
        $this->single(6170, 9770, 770, 870, 1);   // HOT only
        $this->act($this->barista, 'ack_start', [$this->at(704, $this->bar)])->assertOk();
        $this->act($this->barista, 'ready', [$this->at(704, $this->bar)])->assertOk();
        $json = json_encode($this->feed($runner));
        $this->assertStringNotContainsString('Nasi Goreng', $json, 'a HOT-only line is never shown');
        $this->assertStringNotContainsString('Station HOT', $json);
        $this->assertSame([], $this->sendGroups(770, $runner), 'a send with no station in scope is not shown');
        $g = $this->sendGroups(601, $runner)[0];
        $this->assertSame('restricted', $g['state'], 'BAR is ready, but the whole order cannot be judged from this view');
        $this->assertTrue($g['hidden_stations']);
        $this->assertSame(['BAR'], collect($g['stations'])->pluck('code')->all());
        $this->assertSame(1, $g['counts']['hidden']);
        $this->actingAsStaff($runner)->getJson(route('kitchen.expo.feed', ['station' => $this->hot->id]))->assertForbidden();
        $this->actingAsStaff($runner)->getJson(route('kitchen.expo.feed', ['mode' => 'supervisor']))->assertForbidden();
    }

    public function test_the_expo_reads_the_application_database_only_and_unchanged_polls_are_tiny(): void
    {
        $this->sharedOrder();
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = ($connections[$q->connectionName] ?? 0) + 1;
        });
        $this->actingAsStaff($this->expo)->get(route('kitchen.expo'))->assertOk();
        $this->actingAsStaff($this->expo)->get(route('kitchen.expo.coordination'))->assertOk();
        $first = $this->feed($this->expo, ['mode' => 'supervisor']);
        $again = $this->actingAsStaff($this->expo)->getJson(route('kitchen.expo.feed', ['mode' => 'supervisor', 'since' => $first['version']]))->assertOk();
        $this->assertTrue($again->json('unchanged'));
        $this->assertArrayNotHasKey('groups', $again->json());
        $this->assertLessThan(strlen(json_encode($first)) / 2, strlen($again->getContent()));
        app(CoordinationChecker::class)->run($this->now());
        $this->assertSame(['mysql'], array_keys($connections), 'Expo pages, feed and checks never query Quinos');
        $this->assertSame(0, \App\Models\UserPageLog::query()->where('route_name', 'kitchen.expo.feed')->count(), 'successful polls are not page-logged');
    }

    public function test_a_stale_collector_marks_the_feed_provisional_and_keeps_the_work_visible(): void
    {
        $this->single(6180, 9780, 780, 880, 1);
        $w = $this->at(880, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->tick(900);   // no collection for 15 minutes
        $feed = $this->feed();
        $this->assertTrue($feed['provisional']);
        $this->assertSame('stale', $feed['health']['collector']['state']);
        $this->assertSame('preparing', collect($feed['groups'])->firstWhere('send.quinos_kitchen_order_id', 780)['state'], 'station progress still shown');
        $this->assertSame([], $this->check()['by_code'], 'no false coordination exceptions during the outage');
    }

    public function test_readiness_is_deterministic(): void
    {
        $this->sharedOrder();
        $this->act($this->cook, 'ack_start', [$this->at(701, $this->hot)])->assertOk();
        $a = $this->feed();
        $b = $this->feed();
        $this->assertSame($a['version'], $b['version']);
        $this->assertSame($a['groups'], $b['groups']);
    }

    public function test_policy_not_recorded_on_older_work_follows_the_current_setting_and_says_so(): void
    {
        $this->single(6190, 9790, 790, 890, 1);
        $this->at(890, $this->hot)->forceFill(['coord_role' => null, 'release_mode' => null, 'ack_completes' => null, 'coordination_basis' => null])->save();
        $g = $this->group(790);
        $this->assertTrue($g['flags']['policy_not_recorded']);
        $this->assertStringContainsString('not recorded', implode(' ', $g['items'][0]['notes']));
    }

    // ── Phase 6A refinements: one readiness calculation for station and Expo ─────────

    public function test_station_and_expo_read_the_same_readiness_in_every_case(): void
    {
        $agree = function (int $order, WorkItem $w, StaffUser $u, Station $s, string $phase) {
            $si = $this->stationItem($u, $s, $w->id);
            $r = $this->expoRequirement($order, $w->id);
            $this->assertSame($phase, $si['progress']['readiness']['phase'], "station reading for order $order");
            $this->assertSame($phase, $r['readiness']['phase'] ?? null, "Expo reading for order $order");

            return [$si, $r];
        };
        $void = function (int $salesLine, int $bill, float $q) {
            $this->quinos()->table('tbl_sales_lines')->where('id', $salesLine)->update(['voidQuantity' => $q, 'voidReason' => 'Changed', 'voidTime' => $this->now()]);
            $this->updateBill($bill, []);
            $this->collect();
        };
        $confirmCancel = function (WorkItem $w, StaffUser $u) {
            if ($w->refresh()->cancel_notice === 'required') {
                $this->act($u, 'cancel_ack', [$w])->assertOk();
            }
        };

        // Partial cancellation, the rest still being prepared: 1 of 2 remaining.
        $this->single(6201, 9801, 901, 1001, 3);
        $a = $this->at(1001, $this->hot);
        $this->act($this->cook, 'ack_start', [$a])->assertOk();
        $this->act($this->cook, 'ready', [$a], 1)->assertOk();
        $void(9801, 6201, 1);
        $confirmCancel($a, $this->cook);
        [, $r] = $agree(901, $a, $this->cook, $this->hot, 'partial');
        $this->assertSame(['partial', 'partial'], [$r['state'], $r['group_state']]);

        // Full cancellation after preparation began: confirmation outstanding, then not counted; never closed silently.
        $this->single(6202, 9802, 902, 1002, 1);
        $b = $this->at(1002, $this->hot);
        $this->act($this->cook, 'ack_start', [$b])->assertOk();
        $void(9802, 6202, 1);
        [, $r] = $agree(902, $b, $this->cook, $this->hot, 'cancel_ack_outstanding');
        $this->assertSame('cancellation_pending', $r['group_state']);
        $this->act($this->cook, 'cancel_ack', [$b])->assertOk();
        [$si, $r] = $agree(902, $b, $this->cook, $this->hot, 'cancelled');
        $this->assertSame(['excluded', 'all_excluded', 'preparing', false], [$r['state'], $r['group_state'], $b->refresh()->status, $si['actions']['ready']],
            'the station record stays as staff left it; nothing is marked ready for them');

        // Partial completion, no cancellation.
        $this->single(6203, 9803, 903, 1003, 2);
        $c = $this->at(1003, $this->hot);
        $this->act($this->cook, 'ack_start', [$c])->assertOk();
        $this->act($this->cook, 'ready', [$c], 1)->assertOk();
        $agree(903, $c, $this->cook, $this->hot, 'partial');

        // A shared item at two stations: each station's own reading, the item waits for both.
        $this->bill(6204, 'T6204');
        $this->salesLine(9804, 6204, 103, 'Mixed Platter', 1);
        $this->kitchenOrder(904, 6204, 'KITCHENBAR');
        $this->kitchenLine(1004, 904, 'Mixed Platter', 1, 'KITCHENBAR');
        $this->collect();
        $dh = $this->at(1004, $this->hot);
        $db = $this->at(1004, $this->bar);
        $this->act($this->cook, 'ack_start', [$dh])->assertOk();
        $this->act($this->cook, 'ready', [$dh])->assertOk();
        $this->act($this->barista, 'ack_start', [$db])->assertOk();
        [, $r] = $agree(904, $dh, $this->cook, $this->hot, 'ready');
        $this->assertSame(['partial', 'partial'], [$r['item_state'], $r['group_state']]);
        $agree(904, $db, $this->barista, $this->bar, 'preparing');

        // More recorded ready than a reduced quantity requires: the excess is kept and shown, not counted.
        $this->single(6205, 9805, 905, 1005, 3);
        $e = $this->at(1005, $this->hot);
        $this->act($this->cook, 'ack_start', [$e])->assertOk();
        $this->act($this->cook, 'ready', [$e], 2)->assertOk();
        $void(9805, 6205, 2);
        $confirmCancel($e, $this->cook);
        [$si, $r] = $agree(905, $e, $this->cook, $this->hot, 'quantity_reached');
        $this->assertSame([1.0, 2.0, 1.0], [(float) $si['progress']['readiness']['required'], (float) $e->refresh()->qty_ready, (float) $r['readiness']['excess']]);
        $this->act($this->cook, 'ready', [$e])->assertOk();
        $agree(905, $e, $this->cook, $this->hot, 'ready');
        $this->assertSame(2.0, (float) $e->refresh()->qty_ready, 'the recorded quantity is evidence: never rewritten');

        // Acknowledgement-only station.
        $this->set('monitor.track_preparation', 0, $this->bar);
        $this->single(6206, 9806, 906, 1006, 1, 102, 'Es Teh', 'BAR');
        $f = $this->at(1006, $this->bar);
        $this->ackOnly($this->barista, [$f])->assertOk();
        [$si, $r] = $agree(906, $f, $this->barista, $this->bar, 'acknowledged_only');
        $this->assertSame(['not_tracked', 'check_at_pass', false], [$r['state'], $r['group_state'], $si['actions']['ready']]);

        // Existing work without a recorded workflow mode: follows the station's current setting in both views.
        $this->single(6207, 9807, 907, 1007, 1, 102, 'Es Teh', 'BAR');
        $g = $this->at(1007, $this->bar);
        $g->forceFill(['workflow_mode' => null])->save();
        $this->ackOnly($this->barista, [$g])->assertOk();
        $agree(907, $g, $this->barista, $this->bar, 'acknowledged_only');
        $this->set('monitor.track_preparation', 1, $this->bar);
        $agree(907, $g, $this->barista, $this->bar, 'acknowledged');
    }

    // ── Phase 6A refinements: ready order visibility ─────────────────────────────────

    public function test_a_ready_order_stays_on_the_board_past_ten_minutes_with_proposed_collection_timing_only(): void
    {
        $this->single(6210, 9810, 910, 1010, 1);
        $w = $this->at(1010, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $before = ExceptionCase::query()->count();
        $this->assertSame(['ready', 'ready', true], [$this->group(910)['state'], $this->group(910)['collection']['level'], $this->group(910)['collection']['proposed']]);
        $this->advance(6);
        $this->assertSame(['waiting', 'Waiting for collection'], [$this->group(910)['collection']['level'], $this->group(910)['collection']['label']]);
        $this->advance(6);
        $g = $this->group(910);
        $this->assertSame(['ready', 'overdue'], [$g['state'], $g['collection']['level']], 'still on the board after more than ten minutes');
        $this->check();
        $this->assertSame($before, ExceptionCase::query()->count(), 'no overdue exception until collection tracking is approved');
        $this->assertSame('ready', $w->refresh()->status, 'ageing changes nothing');
        $longest = $this->feed(null, ['mode' => 'supervisor'])['attention']['ready_longest'];
        $this->assertSame([$g['key'], 'overdue'], [$longest[0]['key'], $longest[0]['collection']['level']], 'listed as ready the longest, with no exception');
    }

    public function test_ready_work_past_the_display_boundary_moves_to_outstanding_and_is_never_dropped(): void
    {
        $this->set('expo.display_boundary_minutes', 15);
        $this->single(6211, 9811, 911, 1011, 1);
        $w = $this->at(1011, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $this->updateBill(6211, ['closed' => 1]);   // paid: still not collection
        $this->advance(20);
        $feed = $this->feed();
        $this->assertSame([], $this->sendGroups(911), 'past the boundary: off the main board');
        $this->assertSame(1, $feed['outstanding']['total'], 'and counted as outstanding');
        $out = $this->sendGroups(911, null, ['scope' => 'outstanding']);
        $this->assertCount(1, $out);
        $this->assertSame(['ready', 'overdue', true, false], [$out[0]['state'], $out[0]['collection']['level'], $out[0]['bill']['closed'], $out[0]['historical']]);
        $this->assertSame('ready', $w->refresh()->status);
        $this->actingAsStaff($this->expo)->getJson(route('kitchen.expo.feed', ['scope' => 'everything']))->assertUnprocessable();
    }

    public function test_an_imported_record_outside_coverage_is_never_live_overdue_work(): void
    {
        $this->single(6212, 9812, 912, 1012, 1);
        $w = $this->at(1012, $this->hot);
        $w->forceFill(['timing_basis' => 'outside_coverage'])->save();
        $order = \App\Models\Kitchen\SourceOrder::query()->find($w->source_order_id);
        $order->forceFill(['source_created_at' => $order->first_seen_at->copy()->subHours(3)])->save();
        $this->assertSame([], $this->sendGroups(912), 'not on the live board');
        $this->assertSame(1, $this->feed()['outstanding']['historical']);
        $g = $this->sendGroups(912, null, ['scope' => 'outstanding'])[0];
        $this->assertSame([true, null], [$g['historical'], $g['collection']]);
        $sup = $this->feed(null, ['mode' => 'supervisor', 'scope' => 'outstanding'])['attention'];
        $this->assertSame([], array_values(array_filter($sup['longest_waiting'], fn ($a) => $a['order_no'] === $g['send']['order_no'] && $a['key'] === $g['key'])), 'never listed as waiting');

        // A late line seen minutes after its send stays live (timing unknown, no threshold).
        $order->forceFill(['source_created_at' => $order->first_seen_at->copy()->subMinutes(5)])->save();
        $this->assertFalse($this->group(912)['historical']);
        // Once staff touch an imported record, it is live work again.
        $order->forceFill(['source_created_at' => $order->first_seen_at->copy()->subHours(3)])->save();
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->assertSame(['preparing', false], [$this->group(912)['state'], $this->group(912)['historical']]);
    }

    // ── Phase 6A refinements: coordination safety ────────────────────────────────────

    public function test_independent_portions_of_the_same_item_are_never_combined(): void
    {
        $this->bill(6220, 'T6220');
        $this->salesLine(9820, 6220, 101, 'Nasi Goreng', 1);
        $this->salesLine(9821, 6220, 101, 'Nasi Goreng', 1);
        $this->kitchenOrder(920, 6220);
        $this->kitchenLine(1020, 920, 'Nasi Goreng', 1);
        $this->kitchenLine(1021, 920, 'Nasi Goreng', 1);
        $this->collect();
        $this->act($this->cook, 'ack_start', [$this->at(1020, $this->hot), $this->at(1021, $this->hot)])->assertOk();
        $this->act($this->cook, 'ready', [$this->at(1020, $this->hot)])->assertOk();
        $g = $this->group(920);
        $this->assertSame(2, $g['counts']['items'], 'two logical items, not one of quantity 2');
        $this->assertSame(['ready', 'preparing'], collect($g['items'])->sortBy('quinos_line_id')->pluck('state')->values()->all());
        $this->assertSame('partial', $g['state']);
    }

    public function test_a_missing_kitchen_record_blocks_ready_until_the_exception_is_cleared(): void
    {
        $this->single(6221, 9822, 921, 1022, 1);
        $this->salesLine(9823, 6221, 101, 'Nasi Goreng Extra', 1);   // on the bill, never sent to the kitchen
        $this->collect();
        $w = $this->at(1022, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $this->assertSame('ready', $this->group(921)['state']);
        $ex = $this->missingRecordException(6221, $this->now());
        $g = $this->group(921);
        $this->assertSame(['needs_review', 1], [$g['state'], $g['flags']['missing_record']], 'a required kitchen record is missing: not complete');
        $this->assertStringContainsString($ex->refresh()->reference, (string) $g['review_reason']);
        $ex->forceFill(['condition_cleared_at' => $this->now()])->save();
        $this->assertSame('ready', $this->group(921)['state']);
    }

    public function test_a_stale_collector_never_shows_a_group_as_fully_ready(): void
    {
        $this->single(6222, 9824, 922, 1024, 1);
        $w = $this->at(1024, $this->hot);
        $this->act($this->cook, 'ack_start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $this->assertSame('ready', $this->group(922)['state']);
        $this->tick(900);
        $feed = $this->feed();
        $g = $this->group(922);
        $this->assertSame(['ready_unverified', 0, true], [$g['state'], $feed['counts']['ready'], $feed['provisional']]);
        $this->assertSame('ready', $w->refresh()->status, 'the station record is unchanged');
        $this->assertSame([922], array_map(fn ($x) => $x['send']['quinos_kitchen_order_id'], array_values(array_filter($this->feed(null, ['state' => 'ready'])['groups'],
            fn ($x) => $x['send']['quinos_kitchen_order_id'] === 922))), 'still listed under the Ready filter, as not verified');
    }

    public function test_the_expo_migration_refuses_to_roll_back_over_recorded_policies(): void
    {
        $this->single(6200, 9800, 800, 900, 1);
        try {
            $this->clearBusinessDates();   // Phase 6C.1A's two migrations are the newest: emptied, they roll back first, so this migration's own guard is tested
            Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 6, '--force' => true]);   // +1: the Phase 6C.2C routing-rule migration is the newest (empty here, it rolls back first); +1: the Phase 6E.4B.1 staff-observation migration is newer still (empty here, it rolls back first)
            $this->fail('rollback must be refused while recorded coordination policies exist');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
        $this->assertTrue(Schema::connection('mysql')->hasColumn('kitchen_work_items', 'coord_role'));
    }
}
