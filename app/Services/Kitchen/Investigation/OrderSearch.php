<?php

namespace App\Services\Kitchen\Investigation;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillRelation;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Order Investigation search (exception-management.md, 3.1). Reads the application database
 * only. A direct reference needs no date range; every text search needs one, of at most
 * kitchen.investigation.max_range_days. At most max_candidate_bills bills are collected, then
 * paged; the page says when the search should be narrowed.
 */
final class OrderSearch
{
    public const REF_TYPES = [
        'sales_id' => 'Sales ID (bill)', 'invoice' => 'Invoice number', 'order_no' => 'Order number',
        'kitchen_order' => 'Kitchen order ID', 'kitchen_line' => 'Kitchen line ID', 'sales_line' => 'Sales line ID',
        'exception' => 'Exception / incident ref',
    ];

    private const PRINT_EVENTS = ['reprint_order', 'reprint_receipt', 'print_checker', 'print_guest_check'];

    private int $max;
    private bool $truncated = false;

    public function __construct(private readonly array $cfg)
    {
        $this->max = (int) $cfg['max_candidate_bills'];
    }

    /**
     * @param array{ref_type?: ?string, ref?: ?string, table?: ?string, item?: ?string, terminal?: ?string, employee?: ?string, from?: ?string, to?: ?string} $f
     * @return array{results: LengthAwarePaginator, truncated: bool, range: array{from: ?string, to: ?string}, searched: bool}
     */
    public function search(array $f, int $page = 1): array
    {
        $f = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $f);
        $text = array_filter(['table' => $f['table'] ?? null, 'item' => $f['item'] ?? null, 'terminal' => $f['terminal'] ?? null, 'employee' => $f['employee'] ?? null],
            fn ($v) => $v !== null && $v !== '');
        $ref = ($f['ref'] ?? '') !== '' ? (string) $f['ref'] : null;
        // A direct reference needs no date range; anything else is bounded by one.
        $range = ($text === [] && $ref !== null) ? ['from' => null, 'to' => null] : $this->range($f['from'] ?? null, $f['to'] ?? null);

        $sets = [];
        if ($ref !== null) {
            $sets[] = $this->byReference((string) ($f['ref_type'] ?? 'sales_id'), $ref);
        }
        foreach ($text as $key => $value) {
            $sets[] = $this->{'by' . ucfirst($key)}((string) $value, $range);
        }
        if ($sets === []) {
            $sets[] = $this->limited(BillSnapshot::query()->whereBetween('source_opened_at', [$range['from'], $range['to']])->orderByDesc('source_opened_at'), 'quinos_sales_id');
        }
        $ids = array_shift($sets);
        foreach ($sets as $set) {
            $ids = $ids->intersect($set);
        }
        $ids = $ids->unique()->filter()->values();

        $opened = BillSnapshot::query()->whereIn('quinos_sales_id', $ids)->pluck('source_opened_at', 'quinos_sales_id');
        $ordered = $ids->sortByDesc(fn ($id) => (string) ($opened[$id] ?? ''))->values();
        $perPage = (int) $this->cfg['per_page'];
        $slice = $ordered->forPage($page, $perPage)->values();
        $paginator = new LengthAwarePaginator($this->rows($slice), $ordered->count(), $perPage, $page,
            ['path' => request()->url(), 'query' => request()->query()]);

        return ['results' => $paginator, 'truncated' => $this->truncated, 'range' => $range, 'searched' => true];
    }

    /**
     * Phase 6E.2 (Part E): the quick "Find bill" box. Exact matches only, never a partial or LIKE match:
     * a bill number with a local snapshot, an invoice number, a kitchen order number, or an exception reference
     * (KEX-/KIN-, only when $exceptions is allowed). Unlike the reference search it adds no related bills, so one
     * match means one bill. Every interpretation that matches is returned, so a number that is both a bill and an
     * order number of another bill is shown as a choice, never guessed.
     *
     * @return array{candidates: list<array{sales_id: int, via: list<string>}>, truncated: bool}|null null: not a reference this box accepts
     */
    public function find(string $ref, bool $exceptions): ?array
    {
        $ref = trim($ref);
        $via = [];
        $add = function (iterable $ids, string $label) use (&$via) {
            foreach ($ids as $id) {
                if ((int) $id > 0 && ! in_array($label, $via[(int) $id] ?? [], true)) {
                    $via[(int) $id][] = $label;
                }
            }
        };
        if (preg_match('/^K(EX|IN)-?0*(\d{1,9})$/i', $ref, $m)) {
            $ex = $exceptions ? ExceptionCase::query()->whereKey((int) $m[2])->first(['id', 'quinos_sales_id']) : null;
            if ($ex !== null) {
                $add(collect([$ex->quinos_sales_id])->merge(ExceptionSubject::query()->where('exception_id', $ex->id)
                    ->where('subject_type', 'bill')->pluck('subject_id')), 'Exception reference');
            }
        } elseif (preg_match('/^\d{1,12}$/', $ref)) {
            $n = (int) $ref;
            $add(BillSnapshot::query()->where('quinos_sales_id', $n)->pluck('quinos_sales_id'), 'Bill number');
            $add(BillSnapshot::query()->where('quinos_invoice_id', $n)->pluck('quinos_sales_id')
                ->merge(SourceOrder::query()->where('quinos_invoice_id', $n)->distinct()->pluck('quinos_sales_id_at_send')), 'Invoice number');
            $add($this->limited(SourceOrder::query()->where('order_no', $n)->orderByDesc('id'), 'quinos_sales_id_at_send'), 'Order number');
        } else {
            return null;
        }
        $candidates = [];
        foreach ($via as $id => $labels) {
            $candidates[] = ['sales_id' => $id, 'via' => $labels];
        }

        return ['candidates' => array_slice($candidates, 0, $this->max), 'truncated' => $this->truncated || count($candidates) > $this->max];
    }

    /**
     * One summary row per bill, as the search results show them.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function describe(array $ids): array
    {
        return $this->rows(collect($ids));
    }

    /** @return array{from: string, to: string} */
    public function range(?string $from, ?string $to): array
    {
        try {
            $f = $from ? Carbon::parse($from) : Carbon::today();
            $t = $to ? Carbon::parse($to) : Carbon::now();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['from' => 'Enter valid dates.']);
        }
        if ($to && strlen($to) <= 10) {
            $t = $t->endOfDay();
        }
        if ($t->lt($f)) {
            throw ValidationException::withMessages(['to' => 'The end of the range is before its start.']);
        }
        if ($f->diffInDays($t, true) > (int) $this->cfg['max_range_days']) {
            throw ValidationException::withMessages(['from' => 'Searches cover at most ' . $this->cfg['max_range_days'] . ' days. Narrow the date range or search by a reference.']);
        }

        return ['from' => $f->format('Y-m-d H:i:s'), 'to' => $t->format('Y-m-d H:i:s')];
    }

    // ── Sources of bill ids ──────────────────────────────────────────────────────────

    private function byReference(string $type, string $ref): Collection
    {
        if ($type === 'exception') {
            $id = (int) preg_replace('/^K(EX|IN)-0*/i', '', $ref);
            $ex = ExceptionCase::query()->find($id);
            if ($ex === null) {
                return collect();
            }

            return collect([$ex->quinos_sales_id])->merge(ExceptionSubject::query()->where('exception_id', $ex->id)
                ->where('subject_type', 'bill')->pluck('subject_id'))->filter()->map(fn ($v) => (int) $v);
        }
        if (! ctype_digit($ref)) {
            throw ValidationException::withMessages(['ref' => 'This reference is a number.']);
        }
        $n = (int) $ref;

        return match ($type) {
            'sales_id' => collect([$n])
                ->merge(SalesLineSnapshot::query()->where('quinos_sales_id_first_seen', $n)->distinct()->limit($this->max)->pluck('quinos_sales_id'))
                ->merge(BillRelation::query()->where('from_quinos_sales_id', $n)->pluck('to_quinos_sales_id'))
                ->merge(BillRelation::query()->where('to_quinos_sales_id', $n)->pluck('from_quinos_sales_id'))
                ->filter()->map(fn ($v) => (int) $v),   // the bill itself is listed even without local records
            'invoice' => BillSnapshot::query()->where('quinos_invoice_id', $n)->pluck('quinos_sales_id')
                ->merge(SourceOrder::query()->where('quinos_invoice_id', $n)->pluck('quinos_sales_id_at_send')),
            'order_no' => $this->limited(SourceOrder::query()->where('order_no', $n)->orderByDesc('id'), 'quinos_sales_id_at_send'),
            'kitchen_order' => SourceOrder::query()->where('quinos_kitchen_order_id', $n)->pluck('quinos_sales_id_at_send'),
            'kitchen_line' => SourceOrder::query()->whereIn('id', SourceLine::query()->where('quinos_kitchen_order_line_id', $n)->select('source_order_id'))
                ->pluck('quinos_sales_id_at_send'),
            'sales_line' => SalesLineSnapshot::query()->where('quinos_sales_line_id', $n)->get(['quinos_sales_id', 'quinos_sales_id_first_seen'])
                ->flatMap(fn ($s) => [$s->quinos_sales_id, $s->quinos_sales_id_first_seen]),
            default => throw ValidationException::withMessages(['ref_type' => 'Choose a reference type.']),
        };
    }

    private function byTable(string $table, array $r): Collection
    {
        $t = mb_strtolower($table);

        return $this->limited(BillSnapshot::query()->whereBetween('source_opened_at', [$r['from'], $r['to']])
            ->where(fn ($q) => $q->whereRaw('LOWER(table_name) = ?', [$t])->orWhereRaw('LOWER(table_name_first_seen) = ?', [$t])), 'quinos_sales_id')
            ->merge(BillSnapshot::query()->whereIn('id', BillHistory::query()->select('bill_snapshot_id')->where('field', 'table_name')
                ->whereBetween('observed_at', [$r['from'], $r['to']])
                ->where(fn ($q) => $q->whereRaw('LOWER(new_value) = ?', [$t])->orWhereRaw('LOWER(old_value) = ?', [$t])))
                ->limit($this->max)->pluck('quinos_sales_id'))
            ->merge($this->limited(SourceOrder::query()->whereBetween('source_created_at', [$r['from'], $r['to']])
                ->whereRaw('LOWER(table_name_at_send) = ?', [$t]), 'quinos_sales_id_at_send'));
    }

    private function byItem(string $item, array $r): Collection
    {
        $like = self::like($item);
        $sales = SalesLineSnapshot::query()->whereBetween('source_created_at', [$r['from'], $r['to']])->where('description', 'like', $like)
            ->limit($this->max + 1)->get(['quinos_sales_id', 'quinos_sales_id_first_seen']);
        $this->truncated = $this->truncated || $sales->count() > $this->max;

        return $sales->flatMap(fn ($s) => [$s->quinos_sales_id, $s->quinos_sales_id_first_seen])
            ->merge(SourceOrder::query()->whereIn('id', SourceLine::query()->select('source_order_id')
                ->whereBetween('source_created_at', [$r['from'], $r['to']])->where('description', 'like', $like)->limit($this->max))
                ->pluck('quinos_sales_id_at_send'));
    }

    private function byTerminal(string $terminal, array $r): Collection
    {
        return $this->limited(SalesLineSnapshot::query()->whereBetween('source_created_at', [$r['from'], $r['to']])->where('terminal', $terminal), 'quinos_sales_id')
            ->merge($this->limited(BillSnapshot::query()->whereBetween('source_opened_at', [$r['from'], $r['to']])->where('opening_terminal', $terminal), 'quinos_sales_id'));
    }

    private function byEmployee(string $employee, array $r): Collection
    {
        if (ctype_digit($employee)) {
            return $this->limited(SalesLineSnapshot::query()->whereBetween('source_created_at', [$r['from'], $r['to']])
                ->where('quinos_employee_id', (int) $employee), 'quinos_sales_id');
        }

        return SourceOrder::query()->whereIn('id', SourceLine::query()->select('source_order_id')
            ->whereBetween('source_created_at', [$r['from'], $r['to']])->where('sent_by', 'like', self::like($employee))->limit($this->max))
            ->pluck('quinos_sales_id_at_send');
    }

    private function limited($query, string $column): Collection
    {
        $ids = $query->distinct()->limit($this->max + 1)->pluck($column);
        if ($ids->count() > $this->max) {
            $this->truncated = true;

            return $ids->take($this->max);
        }

        return $ids;
    }

    private static function like(string $v): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v) . '%';
    }

    // ── Result rows (one per bill, for the page only) ────────────────────────────────

    /** @param Collection<int, int> $ids */
    private function rows(Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return [];
        }
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $ids)->get()->keyBy('quinos_sales_id');
        $lines = SalesLineSnapshot::query()->whereIn('quinos_sales_id', $ids)->selectRaw('quinos_sales_id, COUNT(*) AS n, SUM(CASE WHEN void_quantity > 0 OR quantity < 0 THEN 1 ELSE 0 END) AS voids')
            ->groupBy('quinos_sales_id')->get()->keyBy('quinos_sales_id');
        $orders = SourceOrder::query()->whereIn('quinos_sales_id_at_send', $ids)->selectRaw('quinos_sales_id_at_send AS b, COUNT(*) AS n')
            ->groupBy('quinos_sales_id_at_send')->pluck('n', 'b');
        $exceptions = ExceptionCase::query()->whereIn('quinos_sales_id', $ids)->whereNull('merged_into_id')
            ->selectRaw("quinos_sales_id AS b, SUM(CASE WHEN origin = 'manual' THEN 1 ELSE 0 END) AS incidents, SUM(CASE WHEN origin <> 'manual' AND status IN ('open','investigating','confirmed') THEN 1 ELSE 0 END) AS active")
            ->groupBy('quinos_sales_id')->get()->keyBy('b');
        $moves = BillRelation::query()->whereIn('from_quinos_sales_id', $ids)->pluck('from_quinos_sales_id')
            ->merge(BillRelation::query()->whereIn('to_quinos_sales_id', $ids)->pluck('to_quinos_sales_id'))->countBy();
        $prints = ActivityEvent::query()->whereIn('quinos_sales_id', $ids)->whereIn('event_type', self::PRINT_EVENTS)
            ->selectRaw('quinos_sales_id AS b, COUNT(*) AS n')->groupBy('quinos_sales_id')->pluck('n', 'b');

        return $ids->map(function ($id) use ($bills, $lines, $orders, $exceptions, $moves, $prints) {
            $b = $bills->get($id);

            return [
                'sales_id' => (int) $id, 'bill' => $b,
                'lines' => (int) ($lines[$id]->n ?? 0), 'voids' => (int) ($lines[$id]->voids ?? 0),
                'kitchen_orders' => (int) ($orders[$id] ?? 0), 'exceptions' => (int) ($exceptions[$id]->active ?? 0),
                'incidents' => (int) ($exceptions[$id]->incidents ?? 0), 'movements' => (int) ($moves[$id] ?? 0), 'prints' => (int) ($prints[$id] ?? 0),
            ];
        })->all();
    }
}
