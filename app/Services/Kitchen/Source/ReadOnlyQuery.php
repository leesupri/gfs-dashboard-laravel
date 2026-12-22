<?php

namespace App\Services\Kitchen\Source;

use Illuminate\Database\ConnectionInterface;
use LogicException;

/**
 * The only way the kitchen collector talks to Quinos. Every statement must be a single
 * SELECT (or SHOW, for the grant check), with explicit columns, and never touch the
 * columns that must not be read (employee PIN and cards, item images).
 */
final class ReadOnlyQuery
{
    private int $queries = 0;

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function select(string $sql, array $bindings = []): array
    {
        self::assertReadOnly($sql);
        $this->queries++;

        return array_map(static fn ($row) => (array) $row, $this->db->select($sql, $bindings));
    }

    public static function assertReadOnly(string $sql): void
    {
        $s = trim($sql);
        if (! preg_match('/^(SELECT|SHOW)\s/i', $s)) {
            throw new LogicException('Kitchen source: only SELECT or SHOW statements may be sent to Quinos.');
        }
        if (str_contains($s, ';')) {
            throw new LogicException('Kitchen source: one statement per query.');
        }
        if (preg_match('/\b(INTO\s+(OUT|DUMP)FILE|FOR\s+UPDATE|LOCK\s+IN\s+SHARE\s+MODE|SLEEP\s*\(|BENCHMARK\s*\(|GET_LOCK\s*\()/i', $s)) {
            throw new LogicException('Kitchen source: statement form not allowed.');
        }
        if (preg_match('/^SELECT\s+(\w+\.)?\*|,\s*(\w+\.)?\*\s*(,|FROM)/i', $s)) {
            throw new LogicException('Kitchen source: list columns explicitly (no SELECT *).');
        }
        if (preg_match('/\b(pin|loginCard|attendanceCard|image)\b/i', $s)) {
            throw new LogicException('Kitchen source: statement names a column that must never be read.');
        }
    }

    public function count(): int
    {
        return $this->queries;
    }

    public function connection(): ConnectionInterface
    {
        return $this->db;
    }
}
