@php
// Guarded: the view may be rendered more than once in one PHP process (scheduler, tests).
if (! function_exists('deptBadge')) {
function deptBadge($dept) {
    $d = strtoupper(trim($dept ?? ''));
    if (str_contains($d, 'BEVERAGE')) return ['label' => 'BEVERAGE', 'class' => 'bg-blue-100 text-blue-700'];
    if (str_contains($d, 'FOOD'))     return ['label' => 'FOOD',     'class' => 'bg-red-100 text-red-700'];
    if (str_contains($d, 'BAR'))      return ['label' => 'BAR',      'class' => 'bg-purple-100 text-purple-700'];
    return ['label' => $d ?: 'OTHER', 'class' => 'bg-gray-100 text-gray-600'];
}
}
if (! function_exists('obQty')) {
/** Recorded quantity: whole numbers as before, fractions (0,5 kg) kept instead of rounded away. */
function obQty($q) {
    return rtrim(rtrim(number_format((float) $q, 3, ',', '.'), '0'), ',');
}
}
@endphp

@extends('layouts.app')

@section('content')
{{-- Item-line cells styled once here instead of on every cell, so each
     row carries only its data (pages can hold many bills × many lines). --}}
<style>
  /* Item lines. Cells are styled here once instead of on every cell, and the
     layout follows the width of the bill card (container query), so it adapts
     to the sidebar being open, collapsed or off-canvas, from 2560px to phones:
       ≥ 1200px  full table, one line per item
       900–1199  same table, tighter; date/time and source may wrap
       < 900px   stacked rows: item + amount / qty × price · time / dept · category · user · source
     Column classes: t created · i item · q qty · u unit price · a amount ·
                     c category · d department · e user · s source
     Fixed table layout with widths set on the header cells: the columns
     depend only on the card width, so every invoice lines up the same. */
  .ob-wrap { container-type: inline-size; }
  .ob-lines { width: 100%; border-collapse: collapse; table-layout: fixed; }
  .ob-lines th.t { width: 8.5rem; }
  .ob-lines th.q { width: 3.5rem; }
  .ob-lines th.u { width: 8rem; }
  .ob-lines th.a { width: 8.5rem; }
  .ob-lines th.c { width: 12%; }
  .ob-lines th.d { width: 7.5rem; }
  .ob-lines th.e { width: 8%; }
  .ob-lines th.s { width: 11%; }
  /* th.i: no width, it takes the rest */
  .ob-lines th { padding: 0.75rem 1rem; font-size: 11px; font-weight: 600; letter-spacing: 0.025em; text-transform: uppercase; text-align: left; white-space: nowrap; color: var(--text-muted); }
  .ob-lines td { padding: 0.625rem 1rem; font-size: 0.75rem; line-height: 1rem; color: var(--text-secondary); vertical-align: top; }
  .ob-lines tbody tr:hover { background-color: color-mix(in oklab, var(--color-gray-50) 60%, transparent); }
  .ob-lines .q, .ob-lines .u, .ob-lines .a { text-align: right; }
  .ob-lines .t, .ob-lines .q, .ob-lines .u, .ob-lines .a, .ob-lines .d { white-space: nowrap; }
  .ob-lines td.i { font-size: 0.875rem; line-height: 1.25rem; font-weight: 500; color: var(--text-primary); overflow-wrap: anywhere; }
  .ob-lines td.c, .ob-lines td.e, .ob-lines td.s { overflow-wrap: anywhere; }
  .ob-lines td.q, .ob-lines td.u { font-size: 0.875rem; line-height: 1.25rem; }
  .ob-lines td.a { font-size: 0.875rem; line-height: 1.25rem; font-weight: 600; color: var(--text-primary); }
  .ob-lines .dept { display: inline-flex; align-items: center; border-radius: 9999px; padding: 0.125rem 0.625rem; font-size: 0.75rem; line-height: 1rem; font-weight: 500; }
  /* Modifier rows (tr.m): directly beneath their item, indented, smaller secondary text, no divider
     between an item and its modifiers (tr.j: a modifier follows). tr.m2: a modifier of a modifier. */
  .ob-lines tbody tr.j { border-bottom-width: 0; }
  .ob-lines tr.m td { padding-top: 0.125rem; }
  .ob-lines tr.m td.i { padding-left: 2.25rem; font-size: 0.8125rem; font-weight: 400; color: var(--text-secondary); }
  .ob-lines tr.m2 td.i { padding-left: 3.5rem; }
  .ob-lines tr.m td.q, .ob-lines tr.m td.u { font-size: 0.75rem; }
  .ob-lines tr.m td.a { font-size: 0.8125rem; font-weight: 500; color: var(--text-secondary); }
  .ob-lines .mk { margin-right: 0.25rem; color: var(--text-muted); }
  .ob-lines .note { display: block; font-size: 0.6875rem; font-weight: 400; color: var(--text-muted); }
  .ob-lines td.a .note { color: var(--color-red-500); }
  .ob-foot { padding: 0.5rem 1rem 0.625rem; font-size: 0.75rem; color: var(--text-muted); border-top: 1px solid var(--card-border); }

  @container (max-width: 1199px) {
    .ob-lines th, .ob-lines td { padding-left: 0.75rem; padding-right: 0.75rem; }
    .ob-lines th:first-child, .ob-lines td:first-child { padding-left: 1rem; }
    .ob-lines th:last-child, .ob-lines td:last-child { padding-right: 1rem; }
    .ob-lines th.t { width: 5.5rem; }   /* date over time */
    .ob-lines th.q { width: 3rem; }
    .ob-lines th.u { width: 7rem; }
    .ob-lines th.a { width: 7.5rem; }
    .ob-lines th.c { width: 12%; }
    .ob-lines th.d { width: 7rem; }
    .ob-lines th.e { width: 9%; }
    .ob-lines th.s { width: 11%; }
    .ob-lines td.t { white-space: normal; }
    .ob-lines td.u, .ob-lines td.a { font-size: 0.8125rem; }
  }

  @container (max-width: 899px) {
    .ob-lines, .ob-lines tbody { display: block; }
    .ob-lines thead { display: none; }
    .ob-lines tbody tr {
      display: flex; flex-wrap: wrap; align-items: baseline;
      column-gap: 0.5rem; row-gap: 0.25rem; padding: 0.75rem 1rem;
    }
    /* invisible full-width breaks between the three lines */
    .ob-lines tbody tr::before, .ob-lines tbody tr::after { content: ''; flex-basis: 100%; height: 0; }
    .ob-lines tbody td { padding: 0; min-width: 0; width: auto; }
    .ob-lines tbody td.i { order: 1; flex: 1 1 0; white-space: normal; }
    .ob-lines tbody td.a { order: 2; }
    .ob-lines tbody tr::before { order: 3; }
    .ob-lines tbody td.q { order: 4; font-size: 0.75rem; }
    .ob-lines tbody td.q::after { content: ' ×'; }
    .ob-lines tbody td.u { order: 5; font-size: 0.75rem; text-align: left; }
    .ob-lines tbody td.t { order: 6; white-space: nowrap; }
    .ob-lines tbody td.t::before { content: '· '; }
    .ob-lines tbody tr::after { order: 7; }
    .ob-lines tbody td.d { order: 8; }
    .ob-lines tbody td.c { order: 9; }
    .ob-lines tbody td.e { order: 10; }
    .ob-lines tbody td.s { order: 11; white-space: nowrap; }
    .ob-lines tbody td.c::before, .ob-lines tbody td.e::before, .ob-lines tbody td.s::before { content: '· '; }
    /* stacked modifier rows: the whole row steps in beneath its item */
    .ob-lines tbody tr.m { padding-top: 0.125rem; padding-left: 2.25rem; }
    .ob-lines tbody tr.m2 { padding-left: 3.5rem; }
    .ob-lines tbody tr.m td.i { padding-left: 0; padding-top: 0; }
    .ob-lines tbody tr.m td { padding-top: 0; }
  }
</style>
<div x-data="{ filtersOpen: {{ request()->except('page') ? 'true' : 'false' }} }" class="space-y-6">

  {{-- Header --}}
  <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
    <div>
      <h1 class="text-xl font-semibold" style="color:var(--text-primary)">{{ $title }}</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">Per-bill order board — station, category, table, source and closing info.</p>
    </div>
    <div class="flex items-center gap-2">
      <button type="button" @click="filtersOpen = !filtersOpen"
        class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-white transition active:scale-95"
        :class="filtersOpen ? 'bg-green-700' : 'bg-green-600 hover:bg-green-700'">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2a1 1 0 01-.293.707L13 13.414V19a1 1 0 01-.553.894l-4 2A1 1 0 017 21v-7.586L3.293 6.707A1 1 0 013 6V4z"/>
        </svg>
        <span x-text="filtersOpen ? 'Hide Filters' : 'Filters'"></span>
      </button>
    </div>
  </div>

  {{-- Filter panel --}}
  <div
    x-show="filtersOpen" x-cloak
    x-transition:enter="transition ease-gfs duration-200"
    x-transition:enter-start="opacity-0 -translate-y-2"
    x-transition:enter-end="opacity-100 translate-y-0"
    x-transition:leave="transition ease-in duration-150"
    x-transition:leave-start="opacity-100 translate-y-0"
    x-transition:leave-end="opacity-0 -translate-y-2"
  >
  <form method="GET" class="gfs-card p-5">
    <div class="grid grid-cols-1 gap-4 min-[420px]:grid-cols-2 sm:grid-cols-3 lg:grid-cols-4">

      <div>
        <label for="f-start" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Start</label>
        <input id="f-start" type="date" name="start" value="{{ $start }}"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
      </div>

      <div>
        <label for="f-end" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">End</label>
        <input id="f-end" type="date" name="end" value="{{ $end }}"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
      </div>

      <div>
        <label for="f-invoice" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Invoice #</label>
        <input id="f-invoice" type="text" name="invoice" value="{{ $invoice }}" placeholder="e.g. 10042"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
      </div>

      <div>
        <label for="f-table" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Table</label>
        <input id="f-table" type="text" name="table" value="{{ $table }}" placeholder="Table name"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
      </div>

      <div>
        <label for="f-station" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Station</label>
        <input id="f-station" type="text" name="station" value="{{ $station }}" placeholder="e.g. POS-01"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
      </div>

      <div>
        <label for="f-dept" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Department</label>
        <input id="f-dept" type="text" name="department" value="{{ $department }}" placeholder="e.g. FOOD"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
      </div>

      <div>
        <label for="f-cat" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Category</label>
        <input id="f-cat" type="text" name="category" value="{{ $category }}" placeholder="e.g. MAIN COURSE"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
      </div>

      <div>
        <label for="f-q" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Search</label>
        <input id="f-q" type="text" name="q" value="{{ $q }}" placeholder="Item, user, customer…"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
      </div>

      <div>
        <label for="f-per-page" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Bills per page</label>
        <select id="f-per-page" name="per_page"
          class="w-full rounded-lg border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
          style="border-color:var(--card-border); color:var(--text-primary)">
          @foreach($perPageOptions as $n)
            <option value="{{ $n }}" @selected($perPage === $n)>{{ $n }}</option>
          @endforeach
        </select>
      </div>

    </div>

    <div class="mt-4 flex items-center justify-end gap-2 border-t pt-4" style="border-color:var(--card-border)">
      <a href="{{ route('reports.orderBoard') }}"
        class="rounded-lg border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50"
        style="border-color:var(--card-border); color:var(--text-secondary)">Clear</a>
      <button type="submit"
        class="rounded-lg bg-green-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-green-700 active:scale-95">
        Apply
      </button>
    </div>
  </form>
  </div>

  {{-- Results --}}
  @if($byBill->isEmpty())
    <div class="gfs-card flex flex-col items-center justify-center gap-3 py-16 text-center">
      <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-gray-100">
        <svg class="h-6 w-6 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
          <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
        </svg>
      </div>
      <div>
        <p class="text-sm font-medium" style="color:var(--text-primary)">No orders found</p>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">Try adjusting your date range or filters.</p>
      </div>
    </div>
  @else
    {{-- Page summary --}}
    <div class="flex flex-wrap items-center justify-between gap-2 text-sm" style="color:var(--text-secondary)">
      <p>
        Showing bills <span class="font-semibold" style="color:var(--text-primary)">{{ number_format($bills->firstItem(), 0, ',', '.') }}–{{ number_format($bills->lastItem(), 0, ',', '.') }}</span>
        of <span class="font-semibold" style="color:var(--text-primary)">{{ number_format($bills->total(), 0, ',', '.') }}</span>
      </p>
      @if($bills->hasPages())
        <p class="text-xs" style="color:var(--text-muted)">Page {{ $bills->currentPage() }} of {{ $bills->lastPage() }}</p>
      @endif
    </div>

    <div class="space-y-5">
      @foreach($byBill as $bill)
        {{-- gfs-defer: the browser skips rendering bill cards until they scroll near view --}}
        <div class="gfs-card gfs-defer overflow-hidden">

          {{-- Bill header --}}
          <div class="px-4 py-4 sm:px-5" style="background:var(--content-bg); border-bottom:1px solid var(--card-border)">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">

              {{-- Left: identity + meta --}}
              <div class="min-w-0 space-y-3">

                {{-- Badges --}}
                <div class="flex flex-wrap items-center gap-2">
                  <span class="text-base font-semibold" style="color:var(--text-primary)">Invoice #{{ $bill->invoice_id ?? '—' }}</span>
                  @if($bill->salesType)
                    <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-600">
                      {{ $bill->salesType }}
                    </span>
                  @endif
                  <span class="inline-flex items-center gap-1 rounded-full bg-blue-50 px-2.5 py-0.5 text-xs font-medium text-blue-700">
                    <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                      <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M3 14h18m-9-4v8m-7 0h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                    </svg>
                    {{ $bill->tableName ?: 'No table' }}
                  </span>
                  <span class="rounded-full bg-green-50 px-2.5 py-0.5 text-xs font-medium text-green-700"
                    title="Item quantity {{ obQty($bill->lines->itemQuantity) }}@if($bill->lines->modifiers) · modifier quantity {{ obQty($bill->lines->modifierQuantity) }}@endif">
                    {{ $bill->lines->badge() }}
                  </span>
                </div>

                {{-- Meta key-value grid --}}
                @php
                  $meta = [
                    'Opened'        => $bill->date        ? \Carbon\Carbon::parse($bill->date)->format('d/m/Y H:i')        : '-',
                    'Order station' => $bill->order_station  ?: '-',
                    'Ordered by'    => $bill->ordered_by      ?: '-',
                    'Ordered at'    => $bill->ordered_at   ? \Carbon\Carbon::parse($bill->ordered_at)->format('d/m/Y H:i')  : '-',
                    'Closed by'     => $bill->closed_by       ?: '-',
                    'Closed at'     => $bill->closed_time  ? \Carbon\Carbon::parse($bill->closed_time)->format('d/m/Y H:i') : '-',
                    'Close station' => $bill->close_station   ?: '-',
                    'Customer'      => $bill->customer         ?: '-',
                  ];
                @endphp
                <div class="grid grid-cols-2 gap-x-8 gap-y-2 sm:grid-cols-3 xl:grid-cols-4">
                  @foreach($meta as $label => $value)
                    <div>
                      <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ $label }}</p>
                      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">{{ $value }}</p>
                    </div>
                  @endforeach
                </div>
              </div>

              {{-- Right: financial summary, as Quinos recorded the bill (tbl_sales), whatever the filters --}}
              @php
                $money = fn ($v) => 'Rp ' . number_format(round($v), 0, ',', '.');
                $parts = array_filter([
                  'Subtotal' => [$bill->subtotal, true],
                  'Discount' => [-$bill->discount, $bill->discount != 0],
                  'Service'  => [$bill->service, $bill->service != 0],
                  'Tax'      => [$bill->tax, $bill->tax != 0],
                  'Delivery' => [$bill->delivery, $bill->delivery != 0],
                  'Extra'    => [$bill->extra, $bill->extra != 0],
                  'Rounding' => [$bill->rounding, abs($bill->rounding) >= 0.5],
                ], fn ($p) => $p[1]);
              @endphp
              <div class="flex shrink-0 flex-col gap-2 lg:items-end lg:text-right">
                <div>
                  <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Bill Total</p>
                  <p class="mt-0.5 text-2xl font-semibold text-green-600">{{ $money($bill->total) }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 lg:justify-end">
                  @foreach($parts as $label => [$value])
                    <div class="lg:text-right">
                      <p class="text-[10px]" style="color:var(--text-muted)">{{ $label }}</p>
                      <p class="text-sm font-medium {{ $label === 'Discount' ? 'text-red-600' : '' }}" @if($label !== 'Discount') style="color:var(--text-secondary)" @endif>{{ $value < 0 ? '− ' . $money(-$value) : $money($value) }}</p>
                    </div>
                  @endforeach
                </div>
              </div>

            </div>
          </div>

          {{-- Items table --}}
          <div class="ob-wrap overflow-x-auto">
            <table class="ob-lines">
              <thead>
                <tr style="background:var(--content-bg); border-bottom:1px solid var(--card-border)">
                  <th class="t">Created</th>
                  <th class="i">Item</th>
                  <th class="q">Qty</th>
                  <th class="u">Unit Price</th>
                  <th class="a">Amount</th>
                  <th class="c">Category</th>
                  <th class="d">Department</th>
                  <th class="e">User</th>
                  <th class="s">Source</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                @forelse($bill->lines->rows as $line)
@php $dept = $line->item_exists ? deptBadge($line->department) : null; @endphp
<tr @class(['m' => $line->is_modifier, 'm2' => $line->depth > 1, 'j' => $line->joined])><td class="t">{{ $line->created ? \Carbon\Carbon::parse($line->created)->format('d/m/Y H:i') : '-' }}</td><td class="i">@if($line->is_modifier)<span class="mk" aria-hidden="true">↳</span><span class="sr-only">Modifier: </span>@endif{{ $line->description ?: '-' }}@if($line->orphan)<span class="note">{{ $line->orphan_reason === 'voided' ? 'Modifier · item voided' : 'Modifier · item not on this bill' }}</span>@endif @if(! $line->item_exists)<span class="note">Not in item master</span>@endif</td><td class="q">{{ obQty($line->qty) }}</td><td class="u">Rp {{ number_format((float)$line->unitPrice, 0, ',', '.') }}</td><td class="a">Rp {{ number_format($line->amount, 0, ',', '.') }}@if((float)$line->discountAmount != 0)<span class="note">− Rp {{ number_format((float)$line->discountAmount, 0, ',', '.') }} disc.</span>@endif</td><td class="c">{{ $line->category ?: '-' }}</td><td class="d">@if($dept)<span class="dept {{ $dept['class'] }}">{{ $dept['label'] }}</span>@else - @endif</td><td class="e">{{ $line->employee ?: '-' }}</td><td class="s">{{ $line->station ?: '-' }}</td></tr>
                @empty
<tr><td class="i" colspan="9" style="color:var(--text-muted)">No item lines to show.</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
          @php
            $arr = $bill->lines;
            $notes = [];
            if ($arr->isFiltered()) {
              $notes[] = 'Showing ' . $arr->shownMainItems . ' of ' . $arr->mainItems . ' ' . ($arr->mainItems === 1 ? 'item' : 'items')
                . ($arr->modifiers ? ' and ' . $arr->shownModifiers . ' of ' . $arr->modifiers . ' ' . ($arr->modifiers === 1 ? 'modifier' : 'modifiers') : '')
                . ' (filtered). Totals are for the whole bill.';
            }
            if ($arr->voidedLines) {
              $notes[] = $arr->voidedLines . ' voided ' . ($arr->voidedLines === 1 ? 'line' : 'lines') . ' not shown.';
            }
          @endphp
          @if($notes || abs($bill->lines_difference) >= 1)
            <div class="ob-foot">
              {{ implode(' ', $notes) }}
              @if(abs($bill->lines_difference) >= 1)
                <span class="text-red-600">Item lines differ from the recorded subtotal by Rp {{ number_format($bill->lines_difference, 0, ',', '.') }}.</span>
              @endif
            </div>
          @endif

        </div>
      @endforeach
    </div>

    {{-- Pagination --}}
    @if($bills->hasPages())
      <div class="gfs-card px-5 py-4">
        {{ $bills->onEachSide(1)->links() }}
      </div>
    @endif
  @endif

</div>
@endsection
