<?php

namespace App\Services\Kitchen\Collector;

use App\Services\Kitchen\Clock\ClockEvidence;
use App\Services\Kitchen\Source\QuinosKitchenSource;

/**
 * State of one collector cycle: the source, the portal time of the cycle, what was read and
 * changed, and the bills whose matching must be recomputed.
 */
final class CycleContext
{
    /** @var array<string, int> rows read per stream / step */
    public array $rows = [];

    /** @var array<string, int> counters: new, late, changed, removed, moved, ... */
    public array $counts = [];

    /** @var array<int, true> bills touched in this cycle */
    public array $bills = [];

    /** @var array<string, true> streams still catching up (a full batch was read) */
    public array $backlog = [];

    /** @var array<string, true> streams initialised in this cycle (no clock samples yet) */
    public array $initialised = [];

    /** @var array<string, int> watermark per stream after this cycle */
    public array $watermarks = [];

    public bool $activity = false;

    public function __construct(
        public readonly QuinosKitchenSource $src,
        public readonly string $now,
        /** Portal time of the previous successful cycle, when it was close enough to be continuous. */
        public readonly ?string $previousCycleAt,
        public readonly ClockEvidence $clocks,
        /**
         * Phase 6C.2B (P1-2): rows whose source time is earlier than this were created while the collector was not
         * monitoring (outage catch-up, or history before monitoring began). Null: nothing is classed as catch-up.
         */
        public readonly ?string $catchUpBefore = null,
    ) {
    }

    /** Was a row with this source time (terminal clock) created before the current monitoring period? */
    public function catchUp(mixed $sourceAt): bool
    {
        if ($this->catchUpBefore === null || $sourceAt === null || $sourceAt === '') {
            return false;
        }

        return substr((string) $sourceAt, 0, 19) < $this->catchUpBefore;
    }

    public function read(string $step, int $n): void
    {
        $this->rows[$step] = ($this->rows[$step] ?? 0) + $n;
    }

    public function count(string $what, int $n = 1): void
    {
        if ($n !== 0) {
            $this->counts[$what] = ($this->counts[$what] ?? 0) + $n;
        }
    }

    public function touch(?int ...$bills): void
    {
        foreach ($bills as $b) {
            if ($b !== null && $b > 0) {
                $this->bills[$b] = true;
            }
        }
    }

    /** May rows newly read on this stream give clock samples? */
    public function samplesAllowed(string $stream, bool $previousBacklog): bool
    {
        return $this->previousCycleAt !== null && ! $previousBacklog
            && ! isset($this->initialised[$stream]) && ! isset($this->backlog[$stream]);
    }
}
