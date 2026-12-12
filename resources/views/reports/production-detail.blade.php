@extends('layouts.app')

@section('content')
@use('App\Services\Reports\Production\ProductionLine')
@use('App\Services\Reports\Production\ProductionFilters')
@php
  $qty = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
  $rp  = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', '.');
  $field = 'w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm transition focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100';
  $label = 'mb-1 block text-xs font-semibold uppercase tracking-wider';
  $btn = 'inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50';
  $grouped = $f->view === 'grouped';
  $lastDoc = null;
@endphp
<div x-data="{ filtersOpen: true, loading: false }" class="space-y-6">

  <div class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h1 class="text-2xl font-bold" style="color:var(--text-primary)">Production Detail</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)"><span class="font-semibold">Production History</span>: completed production recorded in Quinos, line by line, with the unit costs recorded at the time. Quinos has no production orders, so there is no pending list.</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
      <a href="{{ route('reports.productionDetail.export', $f->query()) }}" class="{{ $btn }}" style="color:var(--text-primary)">Export Excel</a>
      <button type="button" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen"
        class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-medium text-white transition active:scale-95"
        :class="filtersOpen ? 'bg-green-700' : 'bg-green-600 hover:bg-green-700'">
        <span x-text="filtersOpen ? 'Hide Filters' : 'Filters'">Filters</span>
      </button>
    </div>
  </div>

  @if($f->notice)
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" role="status">{{ $f->notice }}</div>
  @endif
  @if(session('export_error'))
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" role="alert">{{ session('export_error') }}</div>
  @endif

  <div x-show="filtersOpen" x-cloak>
    <form method="GET" action="{{ route('reports.productionDetail') }}" class="gfs-card p-5" @submit="loading = true">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div>
          <label for="d-start" class="{{ $label }}" style="color:var(--text-muted)">From</label>
          <input id="d-start" type="date" name="start" value="{{ $f->start }}" class="{{ $field }}">
        </div>
        <div>
          <label for="d-end" class="{{ $label }}" style="color:var(--text-muted)">To</label>
          <input id="d-end" type="date" name="end" value="{{ $f->end }}" class="{{ $field }}">
        </div>
        <div>
          <label for="d-doc" class="{{ $label }}" style="color:var(--text-muted)">Production document ID</label>
          <input id="d-doc" type="text" inputmode="numeric" name="doc" value="{{ $f->doc }}" placeholder="Any date when filled" class="{{ $field }}">
        </div>
        <div>
          <label for="d-type" class="{{ $label }}" style="color:var(--text-muted)">Line type</label>
          <select id="d-type" name="type" class="{{ $field }}">
            <option value="">Output and ingredients</option>
            @foreach(ProductionLine::TYPES as $k => $v)
              <option value="{{ $k }}" @selected($f->type === $k)>{{ $v }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="d-q" class="{{ $label }}" style="color:var(--text-muted)">Item code or name</label>
          <input id="d-q" type="text" name="q" value="{{ $f->q }}" placeholder="Any line's item" class="{{ $field }}">
        </div>
        <div>
          <label for="d-product" class="{{ $label }}" style="color:var(--text-muted)">Produced product</label>
          <input id="d-product" type="text" name="product" value="{{ $f->product }}" placeholder="Product code or name" class="{{ $field }}">
        </div>
        <div>
          <label for="d-warehouse" class="{{ $label }}" style="color:var(--text-muted)">Warehouse</label>
          <select id="d-warehouse" name="warehouse_id" class="{{ $field }}">
            <option value="">All warehouses</option>
            @foreach($options['warehouses'] as $w)
              <option value="{{ $w['id'] }}" @selected($f->warehouseId === (int) $w['id'])>{{ $w['name'] }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="d-saved" class="{{ $label }}" style="color:var(--text-muted)">Saved by</label>
          <select id="d-saved" name="saved_by" class="{{ $field }}">
            <option value="">Anyone</option>
            @foreach($options['savedBy'] as $s)
              <option value="{{ $s }}" @selected($f->savedBy === $s)>{{ $s }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="d-department" class="{{ $label }}" style="color:var(--text-muted)">Department</label>
          <select id="d-department" name="department_id" class="{{ $field }}">
            <option value="">All departments</option>
            @foreach($options['departments'] as $d)
              <option value="{{ $d['id'] }}" @selected($f->departmentId === (int) $d['id'])>{{ $d['name'] }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="d-category" class="{{ $label }}" style="color:var(--text-muted)">Category</label>
          <select id="d-category" name="category_id" class="{{ $field }}">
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
        <div>
          <label for="d-quality" class="{{ $label }}" style="color:var(--text-muted)">Data quality</label>
          <select id="d-quality" name="quality" class="{{ $field }}">
            @foreach(ProductionFilters::QUALITY as $k => $v)
              <option value="{{ $k }}" @selected($f->quality === $k)>{{ $v }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="d-view" class="{{ $label }}" style="color:var(--text-muted)">Display</label>
          <select id="d-view" name="view" class="{{ $field }}">
            <option value="grouped" @selected($grouped)>Grouped by document</option>
            <option value="flat" @selected(!$grouped)>Flat line list</option>
          </select>
        </div>
      </div>
      <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-4">
        <p class="text-xs" style="color:var(--text-muted)">Last 7 days unless you choose dates; up to {{ ProductionFilters::MAX_DAYS }} days at a time. A document ID opens that document from any date.</p>
        <div class="flex items-center gap-2">
          <a href="{{ route('reports.productionDetail') }}" class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)">Reset</a>
          <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-green-700 active:scale-95" :disabled="loading">
            <span x-show="!loading">Apply</span><span x-show="loading" x-cloak>Loading…</span>
          </button>
        </div>
      </div>
    </form>
  </div>

  <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
    @foreach([
      ['Lines', number_format((int) $totals->line_count, 0, ',', '.'), (int) $totals->output_lines . ' output · ' . (int) $totals->ingredient_lines . ' ingredient', false],
      ['Documents', number_format((int) $totals->documents, 0, ',', '.'), $f->doc ? 'document #' . $f->doc : \Carbon\Carbon::parse($f->start)->format('d M') . ' – ' . \Carbon\Carbon::parse($f->end)->format('d M Y'), false],
      ['Output value', 'Rp ' . $rp($totals->output_value), (int) $totals->output_incomplete_lines ? 'recorded · incomplete' : 'recorded', (int) $totals->output_incomplete_lines > 0],
      ['Ingredient cost', 'Rp ' . $rp($totals->input_cost), (int) $totals->ingredient_incomplete_lines ? 'estimate · incomplete' : 'estimate: current conversions', (int) $totals->ingredient_incomplete_lines > 0],
      ['Not costed', number_format((int) $totals->uncosted_lines + (int) $totals->missing_cost_lines, 0, ',', '.'),
        number_format((int) $totals->uncosted_lines, 0, ',', '.') . ' invalid conversion · ' . number_format((int) $totals->missing_cost_lines, 0, ',', '.') . ' no recorded cost', false],
      ['Warnings', number_format((int) $totals->warning_lines, 0, ',', '.'), 'lines to check', false],
    ] as [$k, $v, $hint, $warn])
      <div class="gfs-card p-4">
        <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ $k }}</p>
        <p class="mt-1 text-base font-bold leading-tight tabular-nums" style="color:var(--text-primary)">{{ $v }}</p>
        <p class="mt-0.5 text-[11px] {{ !empty($warn) ? 'font-semibold text-amber-700' : '' }}" style="{{ !empty($warn) ? '' : 'color:var(--text-muted)' }}">{{ $hint }}</p>
      </div>
    @endforeach
  </div>

  <p class="-mt-2 text-xs" style="color:var(--text-muted)">The KPI totals cover the filtered lines. Estimated cost lines (ingredient cost at today's conversion): {{ number_format((int) $totals->estimated_lines, 0, ',', '.') }}.</p>

  @include('reports.partials.production-reconciliation', ['rec' => $reconciliation, 'status' => $recStatus,
    'scope' => ($f->doc ? 'Whole production document #' . $f->doc : 'Whole production documents in this period' . ($f->warehouseId || $f->warehouseText !== '' || $f->savedBy !== '' ? ' (warehouse and saved-by filters apply)' : ''))
      . ': item, product, type, category and warning filters do not apply here, so every product is compared with all of its ingredients.'])

  <div class="gfs-card overflow-hidden" :class="loading ? 'opacity-60' : ''">
    @if($lines->isEmpty())
      <div class="flex flex-col items-center justify-center gap-3 py-20 text-center">
        <p class="text-sm font-medium" style="color:var(--text-muted)">No production lines match these filters.</p>
        <a href="{{ route('reports.productionDetail') }}" class="rounded-xl bg-green-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-green-700">Reset filters</a>
      </div>
    @else
      <p class="px-5 pt-4 text-xs" style="color:var(--text-muted)">
        Stored quantities are in the item's recipe UOM, consumption negative, as Quinos keeps them. Output unit cost is per recipe unit; ingredient unit cost per inventory unit.
        Ingredient extended cost = consumed recipe quantity ÷ current conversion × recorded unit cost (an estimate if the conversion changed); “—” means it cannot be calculated.
      </p>
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="text-right text-[10px] font-semibold uppercase tracking-wider" style="background:var(--content-bg); border-bottom:1px solid var(--card-border); color:var(--text-muted)">
              @unless($grouped)<th class="px-3 py-2.5 text-left">Date</th><th class="px-3 py-2.5 text-left">Document</th>@endunless
              <th class="px-3 py-2.5 text-left">Type</th>
              <th class="px-3 py-2.5 text-left">Item</th>
              <th class="px-3 py-2.5 text-left">Product</th>
              <th class="px-3 py-2.5">Stored qty</th>
              <th class="px-3 py-2.5 text-left">Recipe UOM</th>
              <th class="px-3 py-2.5">Produced / consumed</th>
              <th class="px-3 py-2.5">Inventory qty</th>
              <th class="px-3 py-2.5">Unit cost</th>
              <th class="px-3 py-2.5">Extended</th>
              @unless($grouped)<th class="px-3 py-2.5 text-left">Warehouse</th><th class="px-3 py-2.5 text-left">Saved by</th>@endunless
            </tr>
          </thead>
          <tbody class="divide-y" style="border-color:var(--card-border)">
            @foreach($lines as $line)
              @php $r = $line['row']; $e = $line['eval']; $isOut = $e['type'] === ProductionLine::OUTPUT; @endphp
              @if($grouped && $lastDoc !== $r->production_id)
                @php $lastDoc = $r->production_id; @endphp
                <tr style="background:var(--content-bg)">
                  <td colspan="9" class="px-3 py-2 text-xs" style="color:var(--text-secondary)">
                    <a href="{{ route('reports.productionCard.show', $r->production_id) }}" class="font-mono font-semibold hover:underline" style="color:var(--text-primary)">#{{ $r->production_id }}</a>
                    · {{ \Carbon\Carbon::parse($r->date)->format('d/m/Y H:i') }} · {{ $r->warehouse ?: '—' }} · saved by {{ $r->saved_by ?: '—' }}
                    @if($r->notes) · {{ \Illuminate\Support\Str::limit($r->notes, 80) }} @endif
                  </td>
                </tr>
              @endif
              <tr class="text-right tabular-nums {{ $isOut ? 'font-semibold' : '' }}">
                @unless($grouped)
                  <td class="whitespace-nowrap px-3 py-2 text-left text-xs" style="color:var(--text-secondary)">{{ \Carbon\Carbon::parse($r->date)->format('d/m/Y H:i') }}</td>
                  <td class="px-3 py-2 text-left"><a href="{{ route('reports.productionCard.show', $r->production_id) }}" class="font-mono text-xs hover:underline" style="color:var(--text-primary)">#{{ $r->production_id }}</a></td>
                @endunless
                <td class="px-3 py-2 text-left">
                  <span class="rounded-full px-2 py-0.5 text-[11px] font-medium {{ $isOut ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' }}">{{ $isOut ? 'Output' : 'Ingredient' }}</span>
                </td>
                <td class="px-3 py-2 text-left {{ $isOut ? '' : 'pl-6' }}">
                  <span style="color:var(--text-primary)">{{ $r->item_name ?? 'Item not found' }}</span>
                  <span class="block font-mono text-[11px] font-normal" style="color:var(--text-muted)">{{ $r->item_code ?? '—' }}{{ $r->category ? ' · ' . $r->category : '' }}</span>
                  @foreach(ProductionLine::flagLabels($e['flags']) as $flag)
                    <span class="mt-0.5 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800">{{ $flag }}</span>
                  @endforeach
                </td>
                <td class="px-3 py-2 text-left text-xs font-normal" style="color:var(--text-secondary)">{{ $isOut ? '—' : ($r->product_name ?? '—') }}</td>
                <td class="px-3 py-2 font-normal" style="color:var(--text-secondary)">{{ $qty($e['quantity']) }}</td>
                <td class="px-3 py-2 text-left font-normal" style="color:var(--text-secondary)">{{ $r->recipe_uom ?: '—' }}</td>
                <td class="px-3 py-2" style="color:var(--text-primary)">{{ $qty($e['readable']) }}</td>
                <td class="px-3 py-2 font-normal" style="color:var(--text-primary)">{{ $qty($e['inventory_quantity']) }} <span class="text-xs" style="color:var(--text-muted)">{{ $r->uom }}</span></td>
                <td class="px-3 py-2 font-normal" style="color:var(--text-primary)">{{ $rp($e['unit_cost']) }}<span class="block text-[10px]" style="color:var(--text-muted)">{{ $e['cost_basis'] }}</span></td>
                <td class="px-3 py-2" style="color:var(--text-primary)">{{ $rp($e['extended']) }}<span class="block text-[10px] font-normal" style="color:var(--text-muted)">{{ $e['extended'] === null ? 'not calculable' : ($e['estimated'] ? 'estimate' : 'recorded') }}</span></td>
                @unless($grouped)
                  <td class="px-3 py-2 text-left text-xs font-normal" style="color:var(--text-secondary)">{{ $r->warehouse ?: '—' }}</td>
                  <td class="px-3 py-2 text-left text-xs font-normal" style="color:var(--text-secondary)">{{ $r->saved_by ?: '—' }}</td>
                @endunless
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      @if($paginator->hasPages())
        <div class="border-t px-5 py-4" style="border-color:var(--card-border); background:var(--content-bg)">{{ $paginator->links() }}</div>
      @endif
    @endif
  </div>
</div>
@endsection
