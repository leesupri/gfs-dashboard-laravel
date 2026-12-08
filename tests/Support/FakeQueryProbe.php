<?php

namespace Tests\Support;

use App\Services\Reports\ReportQueryProbe;

/**
 * Stand-in for the Quinos connection probe: tests decide this process's connection id and
 * which connections Quinos would list as still open. Never touches a database.
 */
class FakeQueryProbe extends ReportQueryProbe
{
    /** Connection id this process reports (null = unknown, as on SQLite). */
    public ?int $conn = 100;

    /** @var array<int, bool> other connection ids => still open; ids not listed are closed */
    public array $open = [];

    /** When true, isAlive() cannot check (Quinos unreachable) and returns null. */
    public bool $unverifiable = false;

    public bool $quinosUp = true;

    public function connectionId(): ?int
    {
        return $this->conn;
    }

    public function isAlive(int $connectionId): ?bool
    {
        if ($this->unverifiable) {
            return null;
        }

        // This process's own connection is open, as on a real server.
        return $connectionId === $this->conn || ($this->open[$connectionId] ?? false);
    }

    public function ping(string $connection = 'reports_mysql'): array
    {
        $ok = $connection !== 'reports_mysql' || $this->quinosUp;

        return ['ok' => $ok, 'ms' => 1, 'error' => $ok ? null : 'QueryException 2002'];
    }
}
