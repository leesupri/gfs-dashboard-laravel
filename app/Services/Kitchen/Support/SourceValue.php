<?php

namespace App\Services\Kitchen\Support;

/**
 * Normalises values read from Quinos before they are stored in the application database.
 *
 * Text: Quinos production tables are latin1. Bytes that are not valid UTF-8 are converted
 * from Windows-1252 (the latin1 superset MySQL actually uses), so a utf8mb4 column never
 * rejects them. Text that is already valid UTF-8 (the local utf8 copy) is kept byte for byte,
 * trailing spaces included: printer and terminal names are compared exactly.
 */
final class SourceValue
{
    public static function str(mixed $v, int $max = 255): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        if (! mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        }

        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
    }

    /** A Quinos datetime, or null when empty, zero or unparseable. */
    public static function dt(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = substr((string) $v, 0, 19);
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})$/', $s, $m) || (int) $m[1] < 1971
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return str_replace('T', ' ', $s);
    }

    /**
     * The calendar date of a Quinos DATE or DATETIME (Y-m-d), or null when empty, zero or unparseable. Only the date part
     * is kept, as the portal's sales reports read tbl_sales.date (DATE(date)); nothing is shifted or inferred.
     */
    public static function date(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = substr((string) $v, 0, 10);
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) || (int) $m[1] < 1971 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $s;
    }

    public static function int(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
    }

    /** A Quinos id; 0 and negatives mean "none". */
    public static function id(mixed $v): ?int
    {
        $i = self::int($v);

        return $i !== null && $i > 0 ? $i : null;
    }

    public static function float(mixed $v): ?float
    {
        return $v === null || $v === '' ? null : (float) $v;
    }

    /** Bit columns arrive as col+0 (0/1); SQLite fixtures send integers. */
    public static function bool(mixed $v): bool
    {
        return $v !== null && (int) $v !== 0;
    }

    public static function hash(array $values): string
    {
        return sha1(json_encode($values, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
