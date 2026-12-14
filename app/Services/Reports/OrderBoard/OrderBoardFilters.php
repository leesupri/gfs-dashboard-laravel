<?php

namespace App\Services\Reports\OrderBoard;

use Illuminate\Http\Request;

/** The Order Board's query-string filters (unchanged names and defaults: today, no filter). */
final class OrderBoardFilters
{
    public function __construct(
        public readonly string $start,
        public readonly string $end,
        public readonly string $invoice = '',
        public readonly string $table = '',
        public readonly string $station = '',
        public readonly string $department = '',
        public readonly string $category = '',
        public readonly string $q = '',
    ) {}

    public static function fromRequest(Request $request): self
    {
        $text = fn (string $key) => trim((string) $request->query($key, ''));

        return new self(
            start: (string) $request->query('start', now()->toDateString()),
            end: (string) $request->query('end', now()->toDateString()),
            invoice: $text('invoice'),
            table: $text('table'),
            station: $text('station'),
            department: $text('department'),
            category: $text('category'),
            q: $text('q'),
        );
    }

    /** Filters that pick lines rather than whole bills: they decide which lines a card shows. */
    public function hasLineFilter(): bool
    {
        return $this->station !== '' || $this->department !== '' || $this->category !== '' || $this->q !== '';
    }
}
