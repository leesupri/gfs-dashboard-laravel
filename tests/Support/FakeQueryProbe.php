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

    /** The error ping() reports while Quinos is down (the real probe's format: class, code, MySQL number). */
    public string $pingError = 'QueryException 2002';

    /** Quinos server start time (null = unknown). Change it to simulate a restart. */
    public ?int $srv = null;

    public ?string $serverVersion = '10.5.6-MariaDB';

    /** Milliseconds ping() reports. */
    public int $pingMs = 1;

    public int $pings = 0;

    /** Queries of this account running ≥ busy_query_seconds (simulated); ignored when unverifiable. */
    public int $busy = 0;

    /** @var list<string>|null privileges SHOW GRANTS would report */
    public ?array $grantList = ['USAGE', 'SELECT'];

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

    public function openConnectionIds(): ?array
    {
        if ($this->unverifiable || !$this->quinosUp) {
            return null;
        }

        return array_values(array_unique(array_merge(
            $this->conn ? [$this->conn] : [],
            array_keys(array_filter($this->open)),
        )));
    }

    public function forgetProcessList(): void
    {
    }

    public function threads(): ?array
    {
        $ids = $this->openConnectionIds();

        return $ids === null ? null : array_fill_keys($ids, ['user' => 'gfs_read', 'command' => 'Sleep', 'time' => 0]);
    }

    public function busyQueries(int $minSeconds): ?int
    {
        return $this->unverifiable || !$this->quinosUp ? null : $this->busy;
    }

    public function grants(): ?array
    {
        return $this->quinosUp ? $this->grantList : null;
    }

    /** @var array<string, string>|null what charsets() reports */
    public ?array $charsetList = ['character_set_connection' => 'utf8mb4', 'character_set_server' => 'latin1', 'database_default' => 'latin1'];

    public function charsets(): ?array
    {
        return $this->quinosUp ? $this->charsetList : null;
    }

    public function serverStartedAt(): ?int
    {
        return $this->unverifiable ? null : $this->srv;
    }

    public function version(string $connection = 'reports_mysql'): ?string
    {
        return $this->quinosUp ? $this->serverVersion : null;
    }

    public function ping(string $connection = 'reports_mysql'): array
    {
        $this->pings++;
        $ok = $connection !== 'reports_mysql' || $this->quinosUp;

        return ['ok' => $ok, 'ms' => $this->pingMs, 'error' => $ok ? null : $this->pingError];
    }
}
