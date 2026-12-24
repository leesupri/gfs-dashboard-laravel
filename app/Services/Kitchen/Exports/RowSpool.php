<?php

namespace App\Services\Kitchen\Exports;

use ArrayAccess;
use Countable;
use Generator;
use IteratorAggregate;
use LogicException;

/**
 * The rows of a large report table, kept on disk while an export is built (Phase 6D Part B). A report appends its rows
 * exactly as it does for the page ($rows[] = [...]); each row is serialised to a private temporary stream (php://temp:
 * memory first, then an anonymous temporary file the system removes when it is closed), and only its offset stays in
 * memory. Reading gives the very same arrays back, in the order set by sortBy().
 *
 * The number of rows is the export's safety measure, not the calendar: a spool refuses to grow past its limit
 * (WorkbookTooLarge), before the workbook is written.
 */
final class RowSpool implements ArrayAccess, Countable, IteratorAggregate
{
    /** @var resource */
    private $stream;

    /** @var list<int> start of each row in the stream */
    private array $offsets = [];

    private int $end = 0;

    /** @var list<int>|null row indexes in reading order (null: as appended) */
    private ?array $order = null;

    public function __construct(private readonly int $maxRows = PHP_INT_MAX)
    {
        $stream = fopen('php://temp/maxmemory:262144', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('The export could not be prepared.');
        }
        $this->stream = $stream;
    }

    public function add(array $row): void
    {
        if (count($this->offsets) >= $this->maxRows) {
            throw new WorkbookTooLarge('rows', count($this->offsets) + 1, $this->maxRows);
        }
        $s = serialize($row);
        fseek($this->stream, $this->end);
        if (fwrite($this->stream, $s) !== strlen($s)) {
            throw new \RuntimeException('The export could not be prepared.');
        }
        $this->offsets[] = $this->end;
        $this->end += strlen($s);
        $this->order = null;
    }

    public function count(): int
    {
        return count($this->offsets);
    }

    /** The row at this position of the reading order. */
    public function get(int $position): array
    {
        $i = $this->order === null ? $position : ($this->order[$position] ?? null);
        if ($i === null || ! isset($this->offsets[$i])) {
            throw new \OutOfRangeException('No such row.');
        }

        return $this->read($i);
    }

    /**
     * Set the reading order: $key gives each row's sort value, $compare compares two values (as usort).
     *
     * @param callable(array): mixed $key
     * @param callable(mixed, mixed): int $compare
     */
    public function sortBy(callable $key, callable $compare): void
    {
        $keys = [];
        for ($i = 0, $n = count($this->offsets); $i < $n; $i++) {
            $keys[$i] = $key($this->read($i));
        }
        uasort($keys, $compare);   // stable (PHP 8): equal values keep the order the rows were added in
        $this->order = array_keys($keys);
    }

    public function getIterator(): Generator
    {
        $n = count($this->offsets);
        for ($p = 0; $p < $n; $p++) {
            yield $p => $this->read($this->order === null ? $p : $this->order[$p]);
        }
    }

    private function read(int $i): array
    {
        $len = ($this->offsets[$i + 1] ?? $this->end) - $this->offsets[$i];
        fseek($this->stream, $this->offsets[$i]);
        $s = $len > 0 ? fread($this->stream, $len) : '';
        $row = $s === false ? false : unserialize($s, ['allowed_classes' => false]);
        if (! is_array($row)) {
            throw new \RuntimeException('The export could not be read back.');
        }

        return $row;
    }

    // ── ArrayAccess: append ($rows[] = ...) and read by position ────────────────────────────

    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && $offset >= 0 && $offset < count($this->offsets);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->get((int) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset !== null || ! is_array($value)) {
            throw new LogicException('Rows are appended only.');
        }
        $this->add($value);
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Rows are appended only.');
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
