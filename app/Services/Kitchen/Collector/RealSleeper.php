<?php

namespace App\Services\Kitchen\Collector;

final class RealSleeper implements Sleeper
{
    public function sleep(int $seconds): void
    {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }
}
