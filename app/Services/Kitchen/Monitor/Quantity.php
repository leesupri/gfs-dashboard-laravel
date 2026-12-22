<?php

namespace App\Services\Kitchen\Monitor;

/**
 * Decimal-safe kitchen quantities. Quinos stores quantities as doubles (0.5 portions occur); the
 * portal stores decimal(12,3). Arithmetic and comparisons go through thousandths (integers), so
 * 0.1 + 0.2 is exactly 0.3 and "2 ready of 5" never drifts.
 */
final class Quantity
{
    public static function milli(float|int|string|null $q): int
    {
        return (int) round(((float) ($q ?? 0)) * 1000);
    }

    public static function of(float|int|string|null $q): float
    {
        return self::milli($q) / 1000;
    }

    public static function add(float|int|string|null $a, float|int|string|null $b): float
    {
        return (self::milli($a) + self::milli($b)) / 1000;
    }

    public static function sub(float|int|string|null $a, float|int|string|null $b): float
    {
        return (self::milli($a) - self::milli($b)) / 1000;
    }

    /** -1, 0, 1 */
    public static function cmp(float|int|string|null $a, float|int|string|null $b): int
    {
        return self::milli($a) <=> self::milli($b);
    }

    public static function valid(mixed $q): bool
    {
        return is_numeric($q) && (float) $q > 0 && abs(((float) $q) * 1000 - round(((float) $q) * 1000)) < 1e-6 && (float) $q < 1e9;
    }

    public static function show(float|int|string|null $q): string
    {
        $m = self::milli($q);

        return $m % 1000 === 0 ? (string) intdiv($m, 1000) : rtrim(rtrim(number_format($m / 1000, 3, '.', ''), '0'), '.');
    }
}
