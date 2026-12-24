<?php

namespace App\Services\Kitchen\Exports;

use RuntimeException;

/**
 * The workbook is too large for one request: refused, never cut short and never offered partly written.
 *  - rows:   a table holds more rows than kitchen.exports.max_rows (the row volume, not the number of days);
 *  - cells:  more cells than the optional kitchen.exports.max_cells ceiling;
 *  - memory: the request's own memory limit (never raised) was about to be reached while the file was written.
 */
final class WorkbookTooLarge extends RuntimeException
{
    public function __construct(public readonly string $measure, public readonly int $size, public readonly int $limit)
    {
        parent::__construct(match ($measure) {
            'rows' => "The workbook would hold more than {$limit} rows in one table ({$size}).",
            'cells' => "The workbook would hold {$size} cells; at most {$limit} are allowed.",
            default => "The workbook needs more memory than this request may use ({$size} bytes in use, limit {$limit}).",
        } . ' Choose a shorter period or fewer stations, or add a filter.');
    }

    /** For the audit: what was measured, the size and the limit. */
    public function describe(): string
    {
        return "{$this->measure} {$this->size}, limit {$this->limit}";
    }
}
