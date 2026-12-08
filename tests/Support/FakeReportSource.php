<?php

namespace Tests\Support;

use App\Services\Reports\Sources\DateRangeSource;

/** Test report: result depends on its parameters; counts calculations; can be told to fail. */
class FakeReportSource extends DateRangeSource
{
    public static int $calls = 0;
    public static bool $fail = false;
    public static int $version = 1;
    /** Size of filler added to the result, in KB (payload-limit and budget tests). */
    public static int $padKb = 0;
    /** Called at the start of compute() (concurrency tests: act while a calculation runs). */
    public static ?\Closure $during = null;

    public static function reset(): void
    {
        self::$calls = 0;
        self::$fail = false;
        self::$version = 1;
        self::$padKb = 0;
        self::$during = null;
    }

    public function compute(array $params): mixed
    {
        self::$calls++;
        if (self::$during) {
            (self::$during)($params);
        }
        if (self::$fail) {
            throw new \RuntimeException('Quinos unavailable (simulated)');
        }

        $result = ['range' => $params['from'] . '..' . $params['to'], 'total' => 1000 * self::$version, 'version' => self::$version];

        return self::$padKb ? $result + ['pad' => str_repeat('x', self::$padKb * 1024)] : $result;
    }
}
