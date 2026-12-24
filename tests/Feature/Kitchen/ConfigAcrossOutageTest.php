<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 6D reliability (P7): a configuration read is not taken as proof of the routing a terminal used across a
 * monitoring outage. The last confirmed configuration, a Back Office save, the first observed new configuration,
 * kitchen-record evidence of the routing used and an unknown effective configuration are kept apart, and an
 * unestablished routing gives an uncertain classification instead of a confirmed missing record.
 *
 * Pattern from 24 Dec 2026 (anonymised): printer #17 was saved in Back Office at 21:44 on 23 Dec inside an outage, later
 * reads still showed its earlier Kitchen Display flag, and the change was first observed only after the next outage.
 */
class ConfigAcrossOutageTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
    }

    private function check(): array
    {
        return app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
    }

    private function pastGrace(): void
    {
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
    }

    /** @return list<string> */
    private function codes(int $bill): array
    {
        return ExceptionCase::query()->where('quinos_sales_id', $bill)->whereNull('condition_cleared_at')->pluck('code')->sort()->values()->all();
    }

    /** An outage of the collector: no read for an hour, with something happening half-way through. */
    private function outage(callable $during): void
    {
        $this->collect(60);
        $this->tick(1800);
        $during();
        $this->tick(1800);
        $this->collect(0);
    }

    private function save(int $id, string $label): void
    {
        $this->activity($id, 'SAVE / UPDATE: ' . $label, 0, 'BACKOFFICE');
    }

    /** A Gelato Cup on another bill that reached the GELATO Kitchen Display: what the terminal was routing with. */
    private function sentToGelato(int $bill, int $line, int $order): void
    {
        $this->bill($bill, 'HALL B' . $bill % 10);
        $this->salesLine($line, $bill, 105, 'Gelato Cup');
        $this->kitchenOrder($order, $bill, 'GELATO');
        $this->kitchenLine($order * 10, $order, 'Gelato Cup', 1, 'GELATO');
        $this->collect(30);
    }

    public function test_a_save_inside_an_outage_with_the_change_first_observed_after_a_later_outage_is_not_a_confirmed_missing_record(): void
    {
        $this->printer(4, 'GELATO', true);
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
        // Outage 1: GELATO is saved in Back Office, but the reads on both sides still show the Kitchen Display flag on.
        $this->outage(fn () => $this->save(7001, 'GELATO'));
        $this->collect(60);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->collect(0);
        $this->pastGrace();
        $this->check();
        $this->assertSame('snapshot_at_send', SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('routing_basis'));
        $this->assertSame(['TXN_EXPECTED_NOT_OBSERVED'], $this->codes(5001), 'no later change is known yet: the read applies');

        // Outage 2: the flag is first observed off at its end, with no save in between.
        $this->outage(fn () => $this->printer(4, 'GELATO', false));
        $this->check();
        $this->assertSame(['TXN_POSSIBLE_NOT_OBSERVED'], $this->codes(5001), 'routing at send time not established: uncertain, not a confirmed failure');
        $possible = ExceptionCase::query()->where('code', 'TXN_POSSIBLE_NOT_OBSERVED')->sole();
        $outage = $possible->details['configuration']['across_outage'];
        $this->assertSame(['saved_before_later_change'], array_column($outage, 'case'));
        $this->assertSame(['case', 'last_confirmed', 'saved', 'first_observed', 'routing_evidence', 'effective'], array_keys($outage[0]));
        $this->assertStringContainsString('A save is not proof that a terminal loaded it', $outage[0]['saved']);
        $this->assertStringStartsWith('First observed new configuration: no Kitchen Display printer', $outage[0]['first_observed']);
        $this->assertStringStartsWith('Unknown', $outage[0]['effective']);
        $finding = ExceptionFinding::query()->where('exception_id', $possible->id)->where('finding_code', 'CONFIG_ACROSS_OUTAGE')->sole();
        $this->assertSame('uncertain', $finding->evidence_class);
        // The earlier classification is kept, cleared with its reason; it is not hidden.
        $expected = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->sole();
        $this->assertNotNull($expected->condition_cleared_at);
        $this->assertGreaterThan(0, $expected->findings()->count());
    }

    public function test_a_kitchen_record_routed_the_earlier_way_after_the_save_keeps_the_send_routed_as_an_inference(): void
    {
        $this->printer(4, 'GELATO', true);
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
        $this->outage(fn () => $this->save(7001, 'GELATO'));
        // After the save, POS-1 sent a Gelato Cup to the GELATO Kitchen Display: it was still routing the earlier way.
        $this->sentToGelato(5000, 9000, 300);
        $this->collect(60);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->collect(0);
        $this->pastGrace();
        $this->outage(fn () => $this->printer(4, 'GELATO', false));
        $this->check();
        $this->assertSame(['TXN_PROBABLE_NOT_OBSERVED'], $this->codes(5001), 'the routing used is inferred from the terminal\'s own records');
        $probable = ExceptionCase::query()->where('code', 'TXN_PROBABLE_NOT_OBSERVED')->sole();
        $this->assertSame('inferred', ExceptionFinding::query()->where('exception_id', $probable->id)->where('finding_code', 'CONFIG_ACROSS_OUTAGE')->sole()->evidence_class);
        $this->assertStringStartsWith('Earlier configuration, inferred', $probable->details['configuration']['across_outage'][0]['effective']);
        $this->assertSame([], $this->codes(5000));
    }

    public function test_a_save_followed_by_a_logged_save_before_the_change_does_not_raise_the_outage_case(): void
    {
        $this->printer(4, 'GELATO', true);
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
        $this->outage(fn () => $this->save(7001, 'GELATO'));
        $this->collect(60);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->collect(0);
        $this->pastGrace();
        // The change is logged by its own save, long after the send: that save dates it.
        $this->outage(function () {
            $this->printer(4, 'GELATO', false);
            $this->save(7002, 'GELATO');
        });
        $this->check();
        $this->assertSame(['TXN_EXPECTED_NOT_OBSERVED'], $this->codes(5001));
        $this->assertArrayNotHasKey('across_outage', ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->sole()->details['configuration']);
    }

    public function test_a_change_first_observed_at_the_end_of_an_outage_keeps_the_last_confirmed_routing_as_a_cached_candidate(): void
    {
        $this->printer(4, 'GELATO', false);
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
        // GELATO's Kitchen Display flag is switched on and saved inside an outage; the change is first read at its end.
        $this->outage(function () {
            $this->printer(4, 'GELATO', true);
            $this->save(7001, 'GELATO');
        });
        $this->collect(300);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->collect(0);
        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_POSSIBLE_NOT_OBSERVED'], $this->codes(5001), 'POS-1 may still use the configuration it loaded before the change');
        $possible = ExceptionCase::query()->where('code', 'TXN_POSSIBLE_NOT_OBSERVED')->sole();
        $o = $possible->details['configuration']['across_outage'][0];
        $this->assertSame('change_after_outage', $o['case']);
        $this->assertStringStartsWith('Last confirmed configuration: read at', $o['last_confirmed']);
        $this->assertStringContainsString('no Kitchen Display printer', $o['last_confirmed']);
        $this->assertStringContainsString('Kitchen Display printer(s) #4', $o['first_observed']);
        $this->assertStringContainsString('saved at', $o['saved']);
        $candidates = (string) ExceptionFinding::query()->where('exception_id', $possible->id)->where('finding_code', 'ROUTING_AT_SEND_NOT_OBSERVED')->value('summary');
        $this->assertStringContainsString('last confirmed routing (read', $candidates);
    }

    public function test_after_the_terminal_shows_the_new_routing_the_send_is_confirmed_again(): void
    {
        $this->printer(4, 'GELATO', false);
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
        $this->outage(function () {
            $this->printer(4, 'GELATO', true);
            $this->save(7001, 'GELATO');
        });
        $this->collect(150);
        $this->sentToGelato(5000, 9000, 300);
        $this->collect(60);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->collect(0);
        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_EXPECTED_NOT_OBSERVED'], $this->codes(5001), 'POS-1 routed to GELATO after the change: the new routing was in use');
    }

    public function test_identical_reads_around_an_outage_with_two_saves_before_the_send_leave_the_effective_configuration_unknown(): void
    {
        $this->printer(4, 'GELATO', true);
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
        $this->collect(60);
        $this->tick(900);
        $this->save(7001, 'GELATO');
        $this->tick(300);
        $this->save(7002, 'GELATO');
        $this->tick(300);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->tick(2100);
        $this->collect(0);
        $this->pastGrace();
        $this->check();
        $this->assertSame('snapshot_bracketed', SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('routing_basis'));
        $this->assertSame(['TXN_POSSIBLE_NOT_OBSERVED'], $this->codes(5001));
        $o = ExceptionCase::query()->where('code', 'TXN_POSSIBLE_NOT_OBSERVED')->sole()->details['configuration']['across_outage'][0];
        $this->assertSame('resaved_inside_gap', $o['case']);
        $this->assertStringContainsString('saved 2 times inside the outage', $o['saved']);
    }

    public function test_identical_reads_around_an_outage_with_one_save_stay_confirmed(): void
    {
        $this->printer(4, 'GELATO', true);
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
        $this->collect(60);
        $this->tick(900);
        $this->save(7001, 'GELATO');
        $this->tick(600);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->tick(2100);
        $this->collect(0);
        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_EXPECTED_NOT_OBSERVED'], $this->codes(5001), 'one save between identical reads changed nothing the reads would show');
    }
}
