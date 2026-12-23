<?php

namespace Tests\Feature\Kitchen;

use App\Services\Kitchen\Service\ServiceTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Mockery;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * The contention policy of service actions (phase6b-implementation.md, 21.1): a SESSION lock wait set before each
 * attempt and restored on every path, never a global variable; and the classification that decides what is retried.
 */
class ServiceTransactionTest extends TestCase
{
    /** A MariaDB connection whose session statements are recorded. */
    private function mariadb(array &$log, int $original = 50, bool $restoreFails = false): Connection
    {
        $c = Mockery::mock(Connection::class);
        $c->shouldReceive('getDriverName')->andReturn('mariadb');
        $c->shouldReceive('selectOne')->with('SELECT @@SESSION.innodb_lock_wait_timeout AS w')->andReturnUsing(function () use (&$log, $original) {
            $log[] = 'read';

            return (object) ['w' => $original];
        });
        $c->shouldReceive('statement')->andReturnUsing(function (string $sql) use (&$log, $original, $restoreFails) {
            if ($restoreFails && str_ends_with($sql, '= ' . $original)) {
                throw new RuntimeException('server has gone away');
            }
            $log[] = $sql;

            return true;
        });

        return $c;
    }

    private function error(int $code, string $message, string $state = 'HY000'): QueryException
    {
        $p = new PDOException("SQLSTATE[$state]: $message");
        $p->errorInfo = [$state, $code, $message];

        return new QueryException('mysql', 'select 1', [], $p);
    }

    public function test_the_session_lock_wait_is_set_before_each_attempt_and_restored_after_success(): void
    {
        $log = [];
        $r = ServiceTransaction::withLockWait($this->mariadb($log), function (callable $apply) {
            $apply();
            $apply();   // a retry sets it again (a reconnect in between starts a new session)

            return 'ok';
        });
        $this->assertSame('ok', $r);
        $this->assertSame(['read', 'SET SESSION innodb_lock_wait_timeout = 2', 'SET SESSION innodb_lock_wait_timeout = 2',
            'SET SESSION innodb_lock_wait_timeout = 50'], $log);
        $this->assertSame([], array_filter($log, fn ($s) => stripos($s, 'GLOBAL') !== false), 'never a global variable');
    }

    public function test_the_session_lock_wait_is_restored_after_an_exception_and_a_lost_connection_does_not_mask_it(): void
    {
        $log = [];
        try {
            ServiceTransaction::withLockWait($this->mariadb($log, 37), function (callable $apply) {
                $apply();
                throw new RuntimeException('boom');
            });
            $this->fail('the exception must surface');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame(['read', 'SET SESSION innodb_lock_wait_timeout = 2', 'SET SESSION innodb_lock_wait_timeout = 37'], $log);

        // The restore itself fails (connection gone): the original error is what surfaces, never the restore error.
        $log = [];
        try {
            ServiceTransaction::withLockWait($this->mariadb($log, 37, true), function (callable $apply) {
                $apply();
                throw new RuntimeException('original');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('original', $e->getMessage());
        }
    }

    public function test_settings_are_clamped_and_other_drivers_are_left_alone(): void
    {
        config(['kitchen.service.lock_wait_seconds' => 0, 'kitchen.service.max_attempts' => 9, 'kitchen.service.contention_budget_seconds' => 999]);
        $this->assertSame(1, ServiceTransaction::lockWaitSeconds());
        $this->assertSame(3, ServiceTransaction::maxAttempts());
        $this->assertSame(30.0, ServiceTransaction::budgetSeconds());
        config(['kitchen.service.lock_wait_seconds' => 2, 'kitchen.service.max_attempts' => 2, 'kitchen.service.contention_budget_seconds' => 5]);
        $this->assertSame([2, 2, 5.0], [ServiceTransaction::lockWaitSeconds(), ServiceTransaction::maxAttempts(), ServiceTransaction::budgetSeconds()]);

        $c = Mockery::mock(Connection::class);
        $c->shouldReceive('getDriverName')->andReturn('sqlite');
        $c->shouldNotReceive('statement');
        $c->shouldNotReceive('selectOne');
        $this->assertSame(1, ServiceTransaction::withLockWait($c, fn (callable $apply) => $apply() ?? 1));
    }

    public function test_errors_are_classified_by_what_happened(): void
    {
        $this->assertSame('deadlock', ServiceTransaction::classify($this->error(1213, 'Deadlock found when trying to get lock; try restarting transaction', '40001')));
        $this->assertSame('lock_timeout', ServiceTransaction::classify($this->error(1205, 'Lock wait timeout exceeded; try restarting transaction')));
        $this->assertSame('lock_timeout', ServiceTransaction::classify($this->error(5, 'database is locked')));
        $this->assertSame('conflict', ServiceTransaction::classify($this->error(1062, 'Duplicate entry', '23000')));
        $this->assertSame('connection_lost', ServiceTransaction::classify($this->error(2006, 'MySQL server has gone away')));
        $this->assertSame('connection_lost', ServiceTransaction::classify($this->error(2013, 'Lost connection to MySQL server during query')));
        $this->assertSame('other', ServiceTransaction::classify($this->error(1146, "Table 'x' doesn't exist", '42S02')));
        $this->assertSame('other', ServiceTransaction::classify(new RuntimeException('not a database error')));
    }
}
