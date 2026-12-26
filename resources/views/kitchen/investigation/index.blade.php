@extends('layouts.app')

@php
  use App\Services\Kitchen\Investigation\OrderSearch;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $from = $f['from'] ?? now()->startOfDay()->format('Y-m-d\TH:i');
  $to = $f['to'] ?? now()->format('Y-m-d\TH:i');
  $chip = 'inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Order Investigation" icon="search"
    subtitle="Everything the portal collected about a bill, its items and kitchen records, in one place. Searches read local snapshots only; the live Quinos lookup is disabled." />

  <form method="GET" class="{{ $card }} grid grid-cols-2 gap-3 p-4 sm:grid-cols-4 lg:grid-cols-6" style="{{ $cardStyle }}">
    <div class="col-span-2 grid grid-cols-5 gap-2 lg:col-span-2">
      <div class="col-span-3">
        <label for="oi-type" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Reference</label>
        <select id="oi-type" name="ref_type" class="{{ $field }}" style="{{ $fieldStyle }}">
          @foreach (OrderSearch::REF_TYPES as $k => $v)<option value="{{ $k }}" @selected(($f['ref_type'] ?? 'sales_id') === $k)>{{ $v }}</option>@endforeach
        </select>
      </div>
      <div class="col-span-2">
        <label for="oi-ref" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Number</label>
        <input id="oi-ref" name="ref" value="{{ $f['ref'] }}" inputmode="text" placeholder="185028" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>
    </div>
    <div>
      <label for="oi-table" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Table (current or original)</label>
      <input id="oi-table" name="table" value="{{ $f['table'] }}" placeholder="HALL A1" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div>
      <label for="oi-item" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Item description</label>
      <input id="oi-item" name="item" value="{{ $f['item'] }}" placeholder="Nasi Goreng" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div>
      <label for="oi-terminal" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">POS terminal</label>
      <input id="oi-terminal" name="terminal" value="{{ $f['terminal'] }}" list="oi-terminals" class="{{ $field }}" style="{{ $fieldStyle }}">
      <datalist id="oi-terminals">@foreach ($terminals as $t)<option value="{{ $t }}">@endforeach</datalist>
    </div>
    <div>
      <label for="oi-employee" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Employee</label>
      <input id="oi-employee" name="employee" value="{{ $f['employee'] }}" placeholder="{{ ($nameSearch ?? false) ? 'id, or sender name' : 'Quinos employee id' }}" class="{{ $field }}" style="{{ $fieldStyle }}">
      @error('employee')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
    </div>
    <div>
      <label for="oi-from" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">From</label>
      <input id="oi-from" type="datetime-local" name="from" value="{{ $from }}" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div>
      <label for="oi-to" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">To</label>
      <input id="oi-to" type="datetime-local" name="to" value="{{ $to }}" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <p class="col-span-2 self-end text-xs sm:col-span-2 lg:col-span-2" style="color:var(--text-muted)">A reference needs no dates. Text searches cover at most {{ config('kitchen.investigation.max_range_days') }} days.</p>
    <div class="col-span-2 flex items-end justify-end gap-2 sm:col-span-4 lg:col-span-2">
      <a href="{{ route('kitchen.investigation') }}" class="inline-flex items-center rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Clear</a>
      <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Search</button>
    </div>
  </form>

  @if ($result === null)
    <div class="{{ $card }} p-10 text-center" style="{{ $cardStyle }}">
      <p class="text-sm font-medium" style="color:var(--text-secondary)">Search by a bill, invoice, order or kitchen number, or by table, item, terminal or employee within a date range.</p>
      <p class="mt-1 text-xs" style="color:var(--text-muted)">Kitchen records Quinos has already removed are still found here when the collector observed them.</p>
    </div>
  @else
    @if ($result['truncated'])
      <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">More than {{ config('kitchen.investigation.max_candidate_bills') }} matching records: the list is incomplete. Narrow the date range or add a filter.</div>
    @endif
    @if ($result['results']->isEmpty())
      <div class="{{ $card }} p-10 text-center" style="{{ $cardStyle }}">
        <p class="text-sm font-medium" style="color:var(--text-secondary)">No bills in the local snapshots match this search.</p>
        <p class="mt-1 text-xs" style="color:var(--text-muted)">Records from before the collector started, or from a monitoring gap, are outside coverage and cannot be found here.</p>
      </div>
    @else
      <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead>
              <tr class="border-b text-xs font-medium" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
                <th class="px-4 py-2.5 text-left">Bill</th>
                <th class="px-3 py-2.5 text-left">Table</th>
                <th class="hidden px-3 py-2.5 text-left sm:table-cell">Opened</th>
                <th class="px-3 py-2.5 text-right">Lines</th>
                <th class="px-3 py-2.5 text-right">Kitchen orders</th>
                <th class="px-3 py-2.5 text-left">Flags</th>
              </tr>
            </thead>
            <tbody>
              @foreach ($result['results'] as $row)
                @php $b = $row['bill']; @endphp
                <tr class="border-b align-top transition-colors last:border-b-0 hover:bg-gray-50/60" style="border-color:var(--card-border)">
                  <td class="px-4 py-3">
                    <a href="{{ route('kitchen.investigation.show', $row['sales_id']) }}" class="font-mono text-sm font-semibold text-green-700 hover:underline">#{{ $row['sales_id'] }}</a>
                    @if ($b?->quinos_invoice_id)<div class="text-xs" style="color:var(--text-muted)">invoice {{ $b->quinos_invoice_id }}</div>@endif
                    @if (! $b)<div class="text-xs" style="color:var(--text-muted)">no bill snapshot</div>@endif
                  </td>
                  <td class="px-3 py-3" style="color:var(--text-primary)">{{ $b?->table_name ?? '—' }}
                    @if ($b && $b->table_name_first_seen && $b->table_name_first_seen !== $b->table_name)<div class="text-xs" style="color:var(--text-muted)">was {{ $b->table_name_first_seen }}</div>@endif
                  </td>
                  <td class="hidden whitespace-nowrap px-3 py-3 text-xs sm:table-cell" style="color:var(--text-secondary)">{{ $b?->source_opened_at?->format('d M H:i') ?? '—' }}<div class="text-xs" style="color:var(--text-muted)">{{ $b?->opening_terminal }}</div></td>
                  <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-secondary)">{{ $row['lines'] }}</td>
                  <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-secondary)">{{ $row['kitchen_orders'] }}</td>
                  <td class="px-3 py-3">
                    <div class="flex flex-wrap gap-1">
                      @if ($row['exceptions'])<span class="{{ $chip }} bg-amber-50 text-amber-700 ring-amber-200">{{ $row['exceptions'] }} exception(s)</span>@endif
                      @if ($row['incidents'])<span class="{{ $chip }} bg-blue-50 text-blue-700 ring-blue-200">{{ $row['incidents'] }} incident(s)</span>@endif
                      @if ($row['movements'])<span class="{{ $chip }} bg-indigo-50 text-indigo-700 ring-indigo-200">moved</span>@endif
                      @if ($row['voids'])<span class="{{ $chip }} bg-red-50 text-red-700 ring-red-200">voids</span>@endif
                      @if ($row['prints'])<span class="{{ $chip }} bg-gray-100 text-gray-700 ring-gray-300">print requests</span>@endif
                      @if ($b?->closed)<span class="{{ $chip }} bg-gray-100 text-gray-600 ring-gray-300">closed</span>@endif
                      @if ($b?->void_check)<span class="{{ $chip }} bg-red-50 text-red-700 ring-red-200">void check</span>@endif
                    </div>
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
      @if ($result['results']->hasPages())<div>{{ $result['results']->links() }}</div>@endif
    @endif
  @endif
</div>
@endsection
