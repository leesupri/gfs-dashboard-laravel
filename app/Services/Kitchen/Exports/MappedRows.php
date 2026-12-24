<?php

namespace App\Services\Kitchen\Exports;

use Countable;
use Generator;
use IteratorAggregate;

/**
 * Report rows converted to workbook rows one at a time, as they are read (Phase 6D Part B): a RowSpool's rows are never
 * all held in memory, in either form. Can be read more than once (the workbook plans, then writes).
 */
final class MappedRows implements Countable, IteratorAggregate
{
    /** @param callable(array): list<mixed> $map */
    public function __construct(private readonly RowSpool $rows, private readonly mixed $map)
    {
    }

    public function count(): int
    {
        return count($this->rows);
    }

    public function getIterator(): Generator
    {
        foreach ($this->rows as $i => $row) {
            yield $i => ($this->map)($row);
        }
    }
}
