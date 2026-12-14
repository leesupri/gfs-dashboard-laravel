@extends('layouts.app')

@section('content')
@php
  $qty = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 3, ',', '.'), '0'), ',');
  $rp  = fn ($v) => $v === null ? '—' : number_format((float) $v, 0, ',', '.');
  $field = 'w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm transition focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100';
  $label = 'mb-1 block text-xs font-semibold uppercase tracking-wider';
  $base  = ['start' => $f->start, 'end' => $f->end];
  $grouped = collect($rows->items())->groupBy(fn ($r) => (string) ($r->category ?? ''));
  $costs = $f->costs;   // unit costs and values: Production Detail permission only
@endphp
<div x-data="{ filtersOpen: {{ request()->except('page') ? 'true' : 'false' }} }" class="space-y-6">

  {{-- Page header --}}
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h1 class="text-2xl font-bold" style="color:var(--text-primary)">{{ $title }}</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">Production lines by item and warehouse, with output and ingredient consumption kept apart</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
      <a href="{{ route('reports.productionSummary', $f->query(['export' => 'csv'])) }}"
         class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50"
         style="color:var(--text-primary)">
        <svg class="h-4 w-4 text-green-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
        </svg>
        Export Excel
      </a>
      <x-email-report-button report="productionSummary" />
      <button type="button" @click="filtersOpen = !filtersOpen"
        class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-medium text-white transition active:scale-95"
        :class="filtersOpen ? 'bg-green-700' : 'bg-green-600 hover:bg-green-700'" :aria-expanded="filtersOpen">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2a1 1 0 01-.293.707L13 13.414V19a1 1 0 01-.553.894l-4 2A1 1 0 017 21v-7.586L3.293 6.707A1 1 0 013 6V4z"/>
        </svg>
        <span x-text="filtersOpen ? 'Hide Filters' : 'Filters'">Filters</span>
      </button>
    </div>
  </div>

  @if($f->notice)
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" role="status">{{ $f->notice }}</div>
  @endif

  {{-- Filter panel --}}
  <div x-show="filtersOpen" x-cloak x-transition.opacity>
    <form method="GET" action="{{ route('reports.productionSummary') }}" class="gfs-card p-5">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div>
          <label for="f-start" class="{{ $label }}" style="color:var(--text-muted)">From</label>
          <input id="f-start" type="date" name="start" value="{{ $f->start }}" class="{{ $field }}">
        </div>
        <div>
          <label for="f-end" class="{{ $label }}" style="color:var(--text-muted)">To</label>
          <input id="f-end" type="date" name="end" value="{{ $f->end }}" class="{{ $field }}">
        </div>
        <div>
          <label for="f-warehouse" class="{{ $label }}" style="color:var(--text-muted)">Warehouse</label>
          <select id="f-warehouse" name="warehouse_id" class="{{ $field }}">
            <option value="">All warehouses</option>
            @foreach($options['warehouses'] as $w)
              <option value="{{ $w['id'] }}" @selected($f->warehouseId === (int) $w['id'])>{{ $w['name'] }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="f-show" class="{{ $label }}" style="color:var(--text-muted)">Lines</label>
          <select id="f-show" name="show" class="{{ $field }}">
            @foreach(\App\Services\Reports\Production\ProductionFilters::SHOW as $k => $v)
              <option value="{{ $k }}" @selected($f->show === $k)>{{ $v }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="f-department" class="{{ $label }}" style="color:var(--text-muted)">Department</label>
          <select id="f-department" name="department_id" class="{{ $field }}">
            <option value="">All departments</option>
            @foreach($options['departments'] as $d)
              <option value="{{ $d['id'] }}" @selected($f->departmentId === (int) $d['id'])>{{ $d['name'] }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="f-category" class="{{ $label }}" style="color:var(--text-muted)">Category</label>
          <select id="f-category" name="category_id" class="{{ $field }}">
            <option value="">All categories</option>
            @foreach(collect($options['categories'])->groupBy('department') as $dept => $cats)
              <optgroup label="{{ $dept ?: 'No department' }}">
                @foreach($cats as $c)
                  <option value="{{ $c['id'] }}" @selected($f->categoryId === (int) $c['id'])>{{ $c['name'] }}</option>
                @endforeach
              </optgroup>
            @endforeach
          </select>
        </div>
        <div class="sm:col-span-2">
          <label for="f-q" class="{{ $label }}" style="color:var(--text-muted)">Search</label>
          <input id="f-q" type="text" name="q" value="{{ $f->q }}" placeholder="Item, code, category, UOM or warehouse" class="{{ $field }}">
        </div>
      </div>
      @if($f->categoryText !== '' || $f->warehouseText !== '')
        {{-- Text filters from older links and scheduled e-mails keep working; shown so they can be removed. --}}
        <div class="mt-3 flex flex-wrap gap-2 text-xs" style="color:var(--text-secondary)">
          @if($f->categoryText !== '')
            <input type="hidden" name="category" value="{{ $f->categoryText }}">
            <span class="rounded-full bg-gray-100 px-2 py-1">Category contains “{{ $f->categoryText }}”</span>
          @endif
          @if($f->warehouseText !== '')
            <input type="hidden" name="warehouse" value="{{ $f->warehouseText }}">
            <span class="rounded-full bg-gray-100 px-2 py-1">Warehouse contains “{{ $f->warehouseText }}”</span>
          @endif
          <a href="{{ route('reports.productionSummary', collect($f->query())->except(['category', 'warehouse'])->all()) }}" class="underline">remove</a>
        </div>
      @endif
      <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-4">
        <div class="flex flex-wrap gap-2">
          <span class="text-xs font-medium" style="color:var(--text-muted)">Quick:</span>
          @foreach([
            ['Today',      ['start' => now()->toDateString(),                            'end' => now()->toDateString()]],
            ['Yesterday',  ['start' => now()->subDay()->toDateString(),                   'end' => now()->subDay()->toDateString()]],
            ['This Month', ['start' => now()->startOfMonth()->toDateString(),             'end' => now()->endOfMonth()->toDateString()]],
            ['Last Month', ['start' => now()->subMonthNoOverflow()->startOfMonth()->toDateString(), 'end' => now()->subMonthNoOverflow()->endOfMonth()->toDateString()]],
          ] as [$ql, $qp])
            <a href="{{ route('reports.productionSummary', $qp) }}"
              class="rounded-lg border border-gray-200 px-3 py-1 text-xs font-medium transition hover:border-green-400 hover:text-green-600"
              style="color:var(--text-secondary)">{{ $ql }}</a>
          @endforeach
        </div>
        <div class="flex items-center gap-2">
          <a href="{{ route('reports.productionSummary') }}"
            class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50"
            style="color:var(--text-secondary)">Reset</a>
          <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-green-700 active:scale-95">Apply</button>
        </div>
      </div>
    </form>
  </div>

  {{-- KPI strip --}}
  <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
    @foreach(array_filter([
      ['Period', \Carbon\Carbon::parse($f->start)->format('d M') . ' – ' . \Carbon\Carbon::parse($f->end)->format('d M Y'), null],
      ['Documents', number_format((int) $totals->documents, 0, ',', '.'), 'production documents'],
      ['Produced items', number_format((int) $totals->produced_items, 0, ',', '.'), 'distinct output items'],
      $costs ? ['Output value', 'Rp ' . $rp($totals->output_value), (int) $totals->output_incomplete_lines ? 'recorded · incomplete' : 'recorded by Quinos'] : ['Output lines', number_format((int) $totals->output_lines, 0, ',', '.'), 'products made'],
      $costs ? ['Ingredient cost', 'Rp ' . $rp($totals->input_cost), (int) $totals->ingredient_incomplete_lines ? 'estimate · incomplete' : 'estimate, current conversions'] : ['Ingredient lines', number_format((int) $totals->ingredient_lines, 0, ',', '.'), 'consumption lines'],
      ['Warnings', number_format((int) $totals->warning_lines, 0, ',', '.'), 'lines to check'],
    ]) as [$k, $v, $hint])
      <div class="gfs-card p-4">
        <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ $k }}</p>
        <p class="mt-1 text-base font-bold leading-tight tabular-nums" style="color:var(--text-primary)">{{ $v }}</p>
        @if($hint)<p class="mt-0.5 text-[11px]" style="color:var(--text-muted)">{{ $hint }}</p>@endif
      </div>
    @endforeach
  </div>

  {{-- Reconciliation and warehouse subtotals --}}
  <div class="grid grid-cols-1 gap-4 {{ $costs ? 'lg:grid-cols-2' : '' }}">
    @if($costs)
      @include('reports.partials.production-reconciliation', ['rec' => $reconciliation, 'status' => $recStatus,
        'scope' => 'Whole production documents in this period' . ($f->warehouseId || $f->warehouseText !== '' ? ' and warehouse' : '') . ': item, category, search and line filters do not apply here, so every product is compared with all of its ingredients.'])
    @endif
    <div class="gfs-card overflow-hidden">
      <h2 class="px-5 pt-5 text-sm font-bold" style="color:var(--text-primary)">By warehouse</h2>
      <div class="relative overflow-x-auto p-2">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="text-right text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">
              <th class="px-3 py-2 text-left">Warehouse</th><th class="px-3 py-2">Documents</th>
              @if($costs)<th class="px-3 py-2">Output value</th><th class="px-3 py-2">Ingredient cost</th>@endif
            </tr>
          </thead>
          <tbody>
            @forelse($warehouses as $w)
              <tr class="text-right tabular-nums" style="color:var(--text-primary)">
                <td class="px-3 py-1.5 text-left">{{ $w->warehouse ?: '(no warehouse)' }}</td>
                <td class="px-3 py-1.5">{{ number_format((int) $w->documents, 0, ',', '.') }}</td>
                @if($costs)
                  <td class="px-3 py-1.5">{{ $rp($w->output_value) }}</td>
                  <td class="px-3 py-1.5">{{ $rp($w->input_cost) }}</td>
                @endif
              </tr>
            @empty
              <tr><td colspan="{{ $costs ? 4 : 2 }}" class="px-3 py-3 text-center text-xs" style="color:var(--text-muted)">No production in this period.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </div>
  </div>

  {{-- Content --}}
  @if($rows->isEmpty())
    <div class="gfs-card flex flex-col items-center justify-center gap-3 py-20">
      <p class="text-sm font-medium" style="color:var(--text-muted)">No production data found for these filters.</p>
      <a href="{{ route('reports.productionSummary') }}" class="rounded-xl bg-green-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-green-700">Reset filters</a>
    </div>
  @else
    <p class="text-xs" style="color:var(--text-muted)">
      Quantities are in each item's inventory UOM (using its current conversion) and are never added across UOMs.
      <strong>Net</strong> = produced − consumed, the figure this report showed before.@if($costs) Values in Rp; output value as recorded, ingredient cost estimated at current conversions.@endif
      @if($canDetail) Select a row to open its lines in Production Detail. @endif
    </p>

    @foreach($grouped as $groupCategory => $items)
      @php $ct = $categoryTotals[$groupCategory] ?? null; @endphp
      <div class="gfs-card overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4" style="background:var(--content-bg); border-bottom:1px solid var(--card-border)">
          <div>
            <p class="text-sm font-bold" style="color:var(--text-primary)">{{ $groupCategory !== '' ? $groupCategory : 'Uncategorized' }}</p>
            <p class="text-xs" style="color:var(--text-muted)">{{ $items->count() }} row(s) on this page · category totals cover all pages</p>
          </div>
          @if($ct)
            <div class="flex flex-wrap items-center gap-2 text-xs tabular-nums" style="color:var(--text-secondary)">
              @foreach($ct['uoms'] as $uom => $q)
                <span class="rounded-full bg-green-50 px-2 py-0.5 text-green-800" title="Produced / consumed in {{ $uom ?: 'no UOM' }}">
                  {{ $uom ?: '—' }}:
                  @if($q['produced'] !== null) produced {{ $qty($q['produced']) }} @endif
                  @if($q['produced'] !== null && $q['consumed'] !== null) · @endif
                  @if($q['consumed'] !== null) consumed {{ $qty($q['consumed']) }} @endif
                  @if($q['produced'] === null && $q['consumed'] === null) no valid conversion @endif
                </span>
              @endforeach
              @if($costs)
                <span class="font-semibold" style="color:var(--text-primary)">Output {{ $ct['output_value'] === null ? '—' : 'Rp ' . $rp($ct['output_value']) }} · Ingredients {{ $ct['input_cost'] === null ? '—' : 'Rp ' . $rp($ct['input_cost']) }}</span>
              @endif
            </div>
          @endif
        </div>
        {{-- relative: the column's screen-reader label (sr-only, absolutely positioned) stays inside this
             scroller; without it the label sat at the far right of the wide table and widened the whole
             page on phones, which then zoomed out. --}}
        <div class="relative overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead>
              <tr class="text-right text-[10px] font-semibold uppercase tracking-wider" style="background:var(--content-bg); border-bottom:1px solid var(--card-border); color:var(--text-muted)">
                <th class="px-5 py-2.5 text-left">Item</th>
                <th class="px-3 py-2.5 text-left">Warehouse</th>
                <th class="px-3 py-2.5 text-left">UOM</th>
                <th class="px-3 py-2.5">Produced</th>
                <th class="px-3 py-2.5">Consumed</th>
                <th class="px-3 py-2.5">Net</th>
                <th class="px-3 py-2.5">Docs</th>
                @if($costs)
                  <th class="px-3 py-2.5">Output value</th>
                  <th class="px-3 py-2.5">Ingredient cost</th>
                @endif
                <th class="px-3 py-2.5 text-center"><span class="sr-only">Warnings</span>⚠</th>
              </tr>
            </thead>
            <tbody class="divide-y" style="border-color:var(--card-border)">
              @foreach($items as $row)
                @php
                  $link = $canDetail ? route('reports.productionDetail', array_filter($base + [
                      'warehouse_id' => $row->warehouse_id, 'q' => $row->item_code ?: $row->item_name,
                      'type' => $f->show !== 'all' ? $f->show : null, 'category_id' => $f->categoryId, 'department_id' => $f->departmentId,
                  ])) : null;
                @endphp
                <tr class="transition-colors hover:bg-gray-50/60 text-right tabular-nums">
                  <td class="px-5 py-2.5 text-left">
                    @if($link)
                      <a href="{{ $link }}" class="font-medium hover:underline" style="color:var(--text-primary)">{{ $row->item_name ?: '—' }}</a>
                    @else
                      <span class="font-medium" style="color:var(--text-primary)">{{ $row->item_name ?: '—' }}</span>
                    @endif
                    <span class="block font-mono text-[11px]" style="color:var(--text-muted)">{{ $row->item_code ?: '—' }}</span>
                  </td>
                  <td class="px-3 py-2.5 text-left text-xs" style="color:var(--text-secondary)">{{ $row->warehouse ?: '—' }}</td>
                  <td class="px-3 py-2.5 text-left"><span class="rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700">{{ $row->uom ?: '—' }}</span></td>
                  <td class="px-3 py-2.5" style="color:var(--text-primary)">{{ (int) $row->output_lines ? $qty($row->produced_qty) : '' }}</td>
                  <td class="px-3 py-2.5" style="color:var(--text-primary)">{{ (int) $row->ingredient_lines ? $qty($row->consumed_qty) : '' }}</td>
                  <td class="px-3 py-2.5 font-semibold" style="color:var(--text-primary)">{{ $qty($row->net_qty) }}</td>
                  <td class="px-3 py-2.5" style="color:var(--text-secondary)">{{ (int) $row->documents }}</td>
                  @if($costs)
                    <td class="px-3 py-2.5" style="color:var(--text-primary)">{{ (int) $row->output_lines ? $rp($row->output_value) : '' }}</td>
                    <td class="px-3 py-2.5" style="color:var(--text-primary)">{{ (int) $row->ingredient_lines ? $rp($row->input_cost) : '' }}</td>
                  @endif
                  <td class="px-3 py-2.5 text-center">
                    @if((int) $row->warning_lines > 0)
                      <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800"
                        title="{{ (int) $row->warning_lines }} line(s) with warnings{{ (int) $row->invalid_conversion_lines ? '; ' . (int) $row->invalid_conversion_lines . ' with an invalid conversion (quantity and cost not calculable)' : '' }}">{{ (int) $row->warning_lines }}</span>
                    @endif
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
    @endforeach

    @if($rows->hasPages())
      <div class="gfs-card px-5 py-4" style="background:var(--content-bg)">{{ $rows->links() }}</div>
    @endif
  @endif
</div>
@endsection
