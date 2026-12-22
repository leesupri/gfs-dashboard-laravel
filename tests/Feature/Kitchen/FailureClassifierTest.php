<?php

namespace Tests\Feature\Kitchen;

use App\Services\Kitchen\Collector\FailureClassifier;
use App\Services\Kitchen\Source\SourceRefusedException;
use Illuminate\Database\QueryException;
use PDOException;
use Tests\TestCase;

class FailureClassifierTest extends TestCase
{
    private function quinos(string $message, string $connection = 'kitchen_quinos'): QueryException
    {
        return new QueryException($connection, 'SELECT 1', [], new PDOException($message));
    }

    public function test_failures_map_to_short_codes(): void
    {
        $c = new FailureClassifier();
        config(['kitchen.app_connection' => 'mysql']);

        $this->assertSame('connection_refused', $c->classify($this->quinos('SQLSTATE[HY000] [2002] Connection refused')));
        $this->assertSame('connection_refused', $c->classify($this->quinos('SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it')));
        $this->assertSame('connection_timeout', $c->classify($this->quinos('SQLSTATE[HY000] [2002] Connection timed out')));
        $this->assertSame('host_unknown', $c->classify($this->quinos('SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo failed')));
        $this->assertSame('auth_failed', $c->classify($this->quinos("SQLSTATE[HY000] [1045] Access denied for user 'gfs_read'")));
        $this->assertSame('connection_lost', $c->classify($this->quinos('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')));
        $this->assertSame('query_error', $c->classify($this->quinos("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x'")));
        $this->assertSame('app_db_error', $c->classify($this->quinos('SQLSTATE[HY000]: General error: disk full', 'mysql')));
        $this->assertSame('source_refused', $c->classify(new SourceRefusedException('production_source_not_allowed', 'Refused')));
        $this->assertSame('internal_error', $c->classify(new \RuntimeException('boom')));
    }

    public function test_messages_never_carry_sql_hosts_or_credentials(): void
    {
        $c = new FailureClassifier();
        foreach (['connection_refused', 'auth_failed', 'query_error', 'app_db_error', 'whatever'] as $code) {
            $m = $c->message($code);
            $this->assertDoesNotMatchRegularExpression('/SELECT|gfs_read|127\.0\.0\.1|password|SQLSTATE/i', $m);
            $this->assertLessThanOrEqual(255, strlen($m));
        }
        $this->assertTrue(FailureClassifier::isConnectionFailure('connection_timeout'));
        $this->assertFalse(FailureClassifier::isConnectionFailure('query_error'));
    }
}
