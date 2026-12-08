<?php

namespace Tests\Support;

use App\Services\Reports\Sources\DateRangeSource;

/** Test report: result depends on its parameters; counts calculations; can be told to fail. */
class FakeReportSource extends DateRangeSource
{
    public static int $calls = 0;
    public static bool $fail = false;
    public static int $version = 1;

    public static function reset(): void
    {
        self::$calls = 0;
        self::$fail = false;
        self::$version = 1;
    }

    public function compute(array $params): mixed
    {
        self::$calls++;
        if (self::$fail) {
            throw new \RuntimeException('Quinos unavailable (simulated)');
        }

        return ['range' => $params['from'] . '..' . $params['to'], 'total' => 1000 * self::$version, 'version' => self::$version];
    }
}
