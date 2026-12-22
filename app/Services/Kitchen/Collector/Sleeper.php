<?php

namespace App\Services\Kitchen\Collector;

/** Waits between collector cycles; tests replace it to advance a fake clock instead. */
interface Sleeper
{
    public function sleep(int $seconds): void;
}
