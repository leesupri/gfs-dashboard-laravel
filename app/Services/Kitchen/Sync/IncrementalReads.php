<?php

namespace App\Services\Kitchen\Sync;

use App\Services\Kitchen\Collector\CycleContext;

/**
 * Primary-key incremental reads with a bounded look-back (docs/kitchen-operations/architecture.md, 4).
 *
 * New rows: id > watermark, one batch per cycle; a full batch marks the stream as catching up.
 * Missed rows: a row can become visible after a higher id was already read (its transaction
 * committed later). Every cycle re-reads (watermark - lookback, watermark] and keeps only ids
 * that are not stored yet; those are processed as observed late.
 */
trait IncrementalReads
{
    /** @return list<array<string, mixed>> */
    private function readNew(CycleContext $c, string $stream, int $batch, callable $after): array
    {
        $rows = $after($c->watermarks[$stream], $batch);
        $c->read($stream, count($rows));
        if (count($rows) >= $batch) {
            $c->backlog[$stream] = true;
        }
        if ($rows !== []) {
            $c->watermarks[$stream] = max($c->watermarks[$stream], ...array_map(fn ($r) => (int) $r['id'], $rows));
            $c->activity = true;
        }

        return $rows;
    }

    /**
     * @param callable(int, int): list<array<string, mixed>> $between
     * @param callable(list<int>): list<int> $known ids already stored locally
     * @return list<array<string, mixed>>
     */
    private function readMissed(CycleContext $c, string $stream, int $lookback, callable $between, callable $known): array
    {
        $to = $c->watermarks[$stream];
        $rows = $between(max(0, $to - $lookback), $to);
        $c->read($stream . '_reconcile', count($rows));
        if ($rows === []) {
            return [];
        }
        $have = array_flip($known(array_map(fn ($r) => (int) $r['id'], $rows)));

        return array_values(array_filter($rows, fn ($r) => ! isset($have[(int) $r['id']])));
    }
}
