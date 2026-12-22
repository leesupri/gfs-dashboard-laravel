<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\KitchenSetting;
use App\Models\Kitchen\KitchenSettingChange;
use App\Models\Kitchen\Station;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\SettingBusy;
use App\Services\Kitchen\Monitor\SettingsWriteLock;
use App\Services\Kitchen\Monitor\StaleSetting;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * The settings write turn (phase5a-integration-acceptance.md, 14). The MySQL / MariaDB named lock itself is exercised by
 * the MariaDB concurrency harness; here a recording lock proves the order on every path: the turn is taken before the
 * transaction, checked inside it, and released on the same connection after the transaction has ended, also after a
 * refusal, an error, a rollback or an early return. A turn that is not granted writes nothing and releases nothing.
 */
class SettingsWriteLockTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    private StaffUser $supervisor;

    private RecordingWriteLock $lock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $this->hot = Station::query()->create(['code' => 'HOT', 'name' => 'Station HOT', 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $now]);
        $this->supervisor = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.configure'], 'Sari');
        $this->lock = new RecordingWriteLock;
        $this->app->instance(SettingsWriteLock::class, $this->lock);
    }

    private function set(string $key, ?int $value, ?int $station, ?int $expected): void
    {
        app(KitchenSettings::class)->set($this->supervisor, $key, $value, $station, 'Lock test', $expected);
    }

    /** acquire, holds (inside the transaction), release (after it), on one connection. */
    private function assertTurnTakenAndReleased(string $path): void
    {
        $this->assertSame(['acquire', 'holds', 'release'], array_column($this->lock->calls, 0), $path);
        [, $levelAtAcquire, $conn] = $this->lock->calls[0];
        $this->assertSame($levelAtAcquire + 1, $this->lock->calls[1][1], "$path: the turn is checked inside the transaction");
        $this->assertSame($levelAtAcquire, $this->lock->calls[2][1], "$path: released after the transaction ended");
        $this->assertSame([$conn, $conn, $conn], array_column($this->lock->calls, 2), "$path: one connection throughout");
        $this->lock->calls = [];
    }

    public function test_the_turn_is_released_after_success_refusal_rollback_error_and_early_return(): void
    {
        // Success.
        $this->set('monitor.track_preparation', 0, $this->hot->id, 1);
        $this->assertTurnTakenAndReleased('success');
        $this->assertSame(1, KitchenSettingChange::query()->count());

        // Early return: the same value again, then a reset where no row exists.
        $this->set('monitor.track_preparation', 0, $this->hot->id, 0);
        $this->assertTurnTakenAndReleased('same value');
        $this->set('monitor.prep_warning_seconds', null, $this->hot->id, null);
        $this->assertTurnTakenAndReleased('reset without a row');
        $this->assertSame(1, KitchenSettingChange::query()->count(), 'an early return records nothing');

        // Stale refusal.
        try {
            $this->set('monitor.track_preparation', 1, $this->hot->id, 1);
            $this->fail('stale change accepted');
        } catch (StaleSetting $e) {
            $this->assertNotInstanceOf(SettingBusy::class, $e);
        }
        $this->assertTurnTakenAndReleased('stale');

        // Validation inside the transaction (warning must stay below overdue): rolled back.
        try {
            $this->set('monitor.ack_warning_seconds', 900, $this->hot->id, null);
            $this->fail('warning above overdue accepted');
        } catch (InvalidArgumentException) {
        }
        $this->assertTurnTakenAndReleased('validation rollback');
        $this->assertFalse(KitchenSetting::query()->where('key', 'monitor.ack_warning_seconds')->exists(), 'the row written before the check was rolled back');

        // An error after the row was written, before the change record: rolled back, error passed on.
        KitchenSettingChange::creating(static fn () => throw new RuntimeException('injected'));
        try {
            $this->set('monitor.track_preparation', 1, $this->hot->id, 0);
            $this->fail('the injected error was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('injected', $e->getMessage());
        }
        KitchenSettingChange::flushEventListeners();
        $this->assertTurnTakenAndReleased('error rollback');
        $this->assertSame(0, app(KitchenSettings::class)->get('monitor.track_preparation', $this->hot->id), 'the update was rolled back');
        $this->assertSame(1, KitchenSettingChange::query()->count());

        // The same connection is reused for a later change, which succeeds.
        $this->set('monitor.track_preparation', 1, $this->hot->id, 0);
        $this->assertTurnTakenAndReleased('reuse');
        $this->assertSame(1, app(KitchenSettings::class)->get('monitor.track_preparation', $this->hot->id));
    }

    public function test_a_turn_that_is_not_granted_writes_nothing(): void
    {
        $this->lock->grant = false;   // GET_LOCK returned 0 (wait ran out) or NULL (error)
        try {
            $this->set('monitor.track_preparation', 0, $this->hot->id, 1);
            $this->fail('a change without the turn was accepted');
        } catch (SettingBusy $e) {
            $this->assertStringContainsString('is being saved', $e->getMessage());
        }
        $this->assertSame(['acquire'], array_column($this->lock->calls, 0), 'no transaction, nothing to release');
        $this->assertFalse(KitchenSetting::query()->exists());
        $this->assertSame(0, KitchenSettingChange::query()->count());

        // The turn lost inside the transaction (a re-opened connection): refused and rolled back, then released.
        $this->lock->grant = true;
        $this->lock->held = false;
        $this->lock->calls = [];
        try {
            $this->set('monitor.track_preparation', 0, $this->hot->id, 1);
            $this->fail('a change after the turn was lost was accepted');
        } catch (SettingBusy) {
        }
        $this->assertTurnTakenAndReleased('turn lost');
        $this->assertFalse(KitchenSetting::query()->exists());
        $this->assertSame(1, app(KitchenSettings::class)->get('monitor.track_preparation', $this->hot->id), 'refused changes leave no value behind');
    }

    public function test_lock_names_are_scoped_to_the_database_and_the_wait_is_bounded(): void
    {
        $app = SettingsWriteLock::name('db_gfs_dashboard');
        $disposable = SettingsWriteLock::name('gfs_kitchen_conc_disposable');
        $this->assertNotSame($app, $disposable);
        $this->assertStringEndsWith(':db_gfs_dashboard', $app);
        $long1 = str_repeat('a', 50) . '_one';
        $long2 = str_repeat('a', 50) . '_two';
        $this->assertLessThanOrEqual(64, strlen(SettingsWriteLock::name($long1)));
        $this->assertNotSame(SettingsWriteLock::name($long1), SettingsWriteLock::name($long2), 'long names keep a hash of the whole name');

        $real = new SettingsWriteLock;
        $this->assertSame(10, $real->seconds());
        config(['kitchen.monitor.settings_lock_seconds' => 0]);
        $this->assertSame(1, $real->seconds());
        config(['kitchen.monitor.settings_lock_seconds' => 3600]);
        $this->assertSame(30, $real->seconds());

        // SQLite admits one writer already: no named lock is taken there.
        $this->assertFalse($real->applies(DB::connection((string) config('kitchen.app_connection'))));
    }
}

/** Records each call with the transaction level and the connection object it ran on. */
final class RecordingWriteLock extends SettingsWriteLock
{
    /** @var list<array{0: string, 1: int, 2: int}> */
    public array $calls = [];

    public bool $grant = true;

    public bool $held = true;

    public function acquire(ConnectionInterface $db): bool
    {
        $this->calls[] = ['acquire', $db->transactionLevel(), spl_object_id($db)];

        return $this->grant;
    }

    public function holds(ConnectionInterface $db): bool
    {
        $this->calls[] = ['holds', $db->transactionLevel(), spl_object_id($db)];

        return $this->held;
    }

    public function release(ConnectionInterface $db): void
    {
        $this->calls[] = ['release', $db->transactionLevel(), spl_object_id($db)];
    }
}
