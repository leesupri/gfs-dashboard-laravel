@extends('layouts.app')

@section('content')
@use('App\Services\Reports\Production\ProductionLine')
@php
  $qty = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
  $rp  = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', '.');
  // Without the cost permission, cost flags and cost checks are neither shown nor counted.
  $flagsShown = fn (array $flags) => $costs ? $flags : array_values(array_diff($flags, ['zero_cost', 'negative_cost']));
  $checksShown = fn (array $checks) => $costs ? $checks : array_values(array_filter($checks, fn ($c) => !str_contains($c, 'cost') && !str_contains($c, 'value')));
  $warningCount = collect($products)->sum(fn ($p) => count($checksShown($p['checks']))
      + collect($p['ingredients'])->sum(fn ($i) => count($flagsShown($i['eval']['flags'])))
      + ($p['line'] ? count($flagsShown($p['line']['eval']['flags'])) : 0));
  // Costs, values and reconciliation: Production Detail permission only (the card showed none before).
  $toneOf = fn ($st) => in_array($st, ['incomplete', 'differs'], true) ? 'text-amber-800' : 'text-green-800';
@endphp
<div class="space-y-6 production-card">

  {{-- Page header --}}
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h1 class="text-2xl font-bold" style="color:var(--text-primary)">Production Card</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">
        Production #{{ $header->id }} · {{ $header->date ? \Carbon\Carbon::parse($header->date)->format('d M Y') : '—' }}
      </p>
    </div>
    <div class="flex flex-wrap items-center gap-2 print:hidden">
      <a href="{{ route('reports.productionCard.index', request()->query()) }}"
        class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50"
        style="color:var(--text-secondary)">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
        </svg>
        Back to List
      </a>
      @if($costs)
        <a href="{{ route('reports.productionDetail', ['doc' => $header->id]) }}"
          class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50"
          style="color:var(--text-secondary)">
          Lines in Production Detail
        </a>
      @endif
      <a href="{{ route('reports.productionCard.export', $header->id) }}"
        class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50"
        style="color:var(--text-primary)">
        <svg class="h-4 w-4 text-green-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
        </svg>
        Export Excel
      </a>
      <button type="button" onclick="window.print()"
        class="inline-flex items-center gap-1.5 rounded-xl bg-green-600 px-3 py-2 text-sm font-medium text-white transition hover:bg-green-700 active:scale-95">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/>
        </svg>
        Print
      </button>
    </div>
  </div>

  {{-- Production header card --}}
  <div class="gfs-card overflow-hidden">
    <div class="grid grid-cols-2 gap-0 sm:grid-cols-4" style="background:var(--sidebar-bg)">
      <div class="border-r px-5 py-4" style="border-color:rgba(255,255,255,0.08)">
        <p class="text-[10px] font-semibold uppercase tracking-wider text-green-400/70">Production No.</p>
        <p class="mt-1 font-mono text-lg font-bold text-white">#{{ $header->id }}</p>
      </div>
      <div class="border-r px-5 py-4" style="border-color:rgba(255,255,255,0.08)">
        <p class="text-[10px] font-semibold uppercase tracking-wider text-green-400/70">Date</p>
        <p class="mt-1 text-sm font-bold text-white">{{ $header->date ? \Carbon\Carbon::parse($header->date)->format('d M Y') : '—' }}</p>
        @if($header->date)
          <p class="text-xs tabular-nums" style="color:rgba(255,255,255,0.45)">{{ \Carbon\Carbon::parse($header->date)->format('H:i') }}</p>
        @endif
      </div>
      <div class="border-r px-5 py-4" style="border-color:rgba(255,255,255,0.08)">
        <p class="text-[10px] font-semibold uppercase tracking-wider text-green-400/70">Warehouse</p>
        <p class="mt-1 text-sm font-bold text-white">{{ $header->warehouse ?: '—' }}</p>
      </div>
      <div class="px-5 py-4">
        <p class="text-[10px] font-semibold uppercase tracking-wider text-green-400/70">Saved By</p>
        <p class="mt-1 text-sm font-semibold text-white">{{ $header->savedBy ?: '—' }}</p>
      </div>
    </div>

    <div class="grid grid-cols-2 gap-3 border-b px-5 py-3 text-sm sm:grid-cols-4" style="border-color:var(--card-border); background:var(--content-bg)">
      <div><p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Products</p><p class="font-semibold" style="color:var(--text-primary)">{{ count($products) }}</p></div>
      @if($costs)
        <div><p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Output value (recorded)</p><p class="font-semibold tabular-nums" style="color:var(--text-primary)">Rp {{ $rp($outputValue) }}</p>@unless($status['outputComplete'])<p class="text-[11px] font-semibold text-amber-700">incomplete</p>@endunless</div>
        <div><p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Ingredient cost (current conversions)</p><p class="font-semibold tabular-nums" style="color:var(--text-primary)">Rp {{ $rp($ingredientCost) }}</p><p class="text-[11px] {{ $status['ingredientComplete'] ? '' : 'font-semibold text-amber-700' }}" style="{{ $status['ingredientComplete'] ? 'color:var(--text-muted)' : '' }}">{{ $status['ingredientComplete'] ? 'estimate' : 'incomplete estimate' }}@if($uncosted) · {{ $uncosted }} not costed @endif @if($missingCost) · {{ $missingCost }} without recorded cost @endif</p></div>
      @else
        <div><p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Ingredient lines</p><p class="font-semibold" style="color:var(--text-primary)">{{ collect($products)->sum(fn ($p) => count($p['ingredients'])) }}</p></div>
        <div><p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Saved</p><p class="font-semibold" style="color:var(--text-primary)">{{ $header->date ? \Carbon\Carbon::parse($header->date)->format('d M Y H:i') : '—' }}</p></div>
      @endif
      <div><p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Warnings</p><p class="font-semibold" style="color:var(--text-primary)">{{ $warningCount }}</p></div>
    </div>

    @if($costs)
      <div class="border-b px-5 py-2 text-xs {{ $toneOf($status['status']) }}" style="border-color:var(--card-border)" role="status">
        <strong>Reconciliation:</strong> {{ $status['message'] }}
        @if($status['status'] !== 'incomplete' && $status['difference'] !== null) Difference Rp {{ $rp($status['difference']) }}. @endif
      </div>
    @endif
    <div class="px-5 py-3 text-xs leading-relaxed" style="color:var(--text-secondary)">
      Quantities are as Quinos stores them, in each item's <strong>recipe UOM</strong>; ingredient consumption is stored negative and shown here as a positive “consumed” quantity.
      @if($costs)
        Output unit cost is per recipe unit; ingredient unit cost is per inventory unit, both as recorded at the time.
        Inventory quantities and ingredient cost use each item's <strong>current</strong> conversion (Quinos stores none with the transaction), so they are estimates if a conversion has changed since.
      @else
        Inventory quantities use each item's <strong>current</strong> conversion (Quinos stores none with the transaction).
      @endif
      Report: {{ now()->format('d M Y · H:i') }}.
    </div>

    @if($header->notes)
      <div class="border-t px-5 py-3 text-sm" style="border-color:var(--card-border); color:var(--text-primary)">
        <span class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Notes</span>
        <p>{{ $header->notes }}</p>
      </div>
    @endif
  </div>

  @forelse($products as $p)
    @php $out = $p['line']; @endphp
    <div class="gfs-card overflow-hidden">
      {{-- Output (finished product) line --}}
      <div class="flex flex-wrap items-start justify-between gap-3 px-5 py-4" style="background:var(--content-bg); border-bottom:1px solid var(--card-border)">
        @if($out)
          <div>
            <p class="text-[10px] font-semibold uppercase tracking-wider text-green-700">Output · finished product</p>
            <p class="text-base font-bold" style="color:var(--text-primary)">{{ $out['row']->name ?? 'Item not found' }}</p>
            <p class="font-mono text-xs" style="color:var(--text-muted)">{{ $out['row']->code ?? '—' }} · {{ $out['row']->category ?? '—' }}</p>
            @if($out['row']->description)<p class="mt-1 text-xs" style="color:var(--text-secondary)">{{ $out['row']->description }}</p>@endif
          </div>
          <dl class="grid grid-cols-2 gap-x-6 gap-y-1 text-right text-sm tabular-nums sm:grid-cols-4">
            <div><dt class="text-[10px] uppercase" style="color:var(--text-muted)">Produced</dt><dd class="font-semibold" style="color:var(--text-primary)">{{ $qty($out['eval']['quantity']) }} {{ $out['row']->recipe_uom }}</dd></div>
            <div><dt class="text-[10px] uppercase" style="color:var(--text-muted)">Inventory qty</dt><dd style="color:var(--text-primary)">{{ $qty($out['eval']['inventory_quantity']) }} {{ $out['row']->uom }}</dd></div>
            @if($costs)
              <div><dt class="text-[10px] uppercase" style="color:var(--text-muted)">Unit cost / recipe unit</dt><dd style="color:var(--text-primary)">{{ $rp($out['eval']['unit_cost']) }}</dd></div>
              <div><dt class="text-[10px] uppercase" style="color:var(--text-muted)">Output value</dt><dd class="font-semibold" style="color:var(--text-primary)">{{ $rp($out['eval']['extended']) }}</dd></div>
            @endif
          </dl>
        @else
          <p class="text-sm font-semibold text-amber-800">Ingredient lines without a product line in this document</p>
        @endif
      </div>

      @php
        $checks = array_merge($checksShown($p['checks']),
            $out ? ProductionLine::flagLabels($flagsShown($out['eval']['flags'])) : []);
      @endphp
      @if($checks)
        <ul class="border-b px-5 py-2 text-xs text-amber-800" style="border-color:var(--card-border)">
          @foreach($checks as $c)<li>⚠ {{ $c }}</li>@endforeach
        </ul>
      @endif

      {{-- Ingredient lines --}}
      @if($p['ingredients'])
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead>
              <tr class="text-right text-[10px] font-semibold uppercase tracking-wider" style="border-bottom:1px solid var(--card-border); color:var(--text-muted)">
                <th class="px-5 py-2 text-left">Ingredient</th>
                <th class="px-3 py-2">Stored qty</th>
                <th class="px-3 py-2">Consumed</th>
                <th class="px-3 py-2 text-left">Recipe UOM</th>
                <th class="px-3 py-2">Inventory qty</th>
                @if($costs)
                  <th class="px-3 py-2">Unit cost / inv. unit</th>
                  <th class="px-3 py-2">Extended cost</th>
                @endif
              </tr>
            </thead>
            <tbody class="divide-y" style="border-color:var(--card-border)">
              @foreach($p['ingredients'] as $ing)
                @php $r = $ing['row']; $e = $ing['eval']; @endphp
                <tr class="text-right tabular-nums">
                  <td class="px-5 py-2 text-left">
                    <span class="font-medium" style="color:var(--text-primary)">{{ $r->name ?? 'Item not found' }}</span>
                    <span class="block font-mono text-[11px]" style="color:var(--text-muted)">{{ $r->code ?? '—' }} · {{ $r->category ?? '—' }}</span>
                    @foreach(ProductionLine::flagLabels($flagsShown($e['flags'])) as $flag)
                      <span class="mt-0.5 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800">{{ $flag }}</span>
                    @endforeach
                  </td>
                  <td class="px-3 py-2" style="color:var(--text-secondary)">{{ $qty($e['quantity']) }}</td>
                  <td class="px-3 py-2 font-semibold" style="color:var(--text-primary)">{{ $qty($e['readable']) }}</td>
                  <td class="px-3 py-2 text-left" style="color:var(--text-secondary)">{{ $r->recipe_uom ?: '—' }}</td>
                  <td class="px-3 py-2" style="color:var(--text-primary)">{{ $qty($e['inventory_quantity']) }} <span class="text-xs" style="color:var(--text-muted)">{{ $r->uom }}</span></td>
                  @if($costs)
                    <td class="px-3 py-2" style="color:var(--text-primary)">{{ $rp($e['unit_cost']) }}</td>
                    <td class="px-3 py-2" style="color:var(--text-primary)" title="{{ $e['extended'] === null ? 'Not calculable: invalid conversion' : 'Estimate: current conversion' }}">{{ $rp($e['extended']) }}</td>
                  @endif
                </tr>
              @endforeach
            </tbody>
            @if($costs)
              <tfoot>
                <tr class="text-right text-sm tabular-nums" style="border-top:1px solid var(--card-border)">
                  <td colspan="6" class="px-5 py-2 text-left text-xs font-semibold {{ $toneOf($p['status']['status']) }}">
                    Ingredient cost{{ $p['status']['ingredientComplete'] ? '' : ' (incomplete)' }}
                    @if($p['difference'] !== null)
                      · difference from output value: Rp {{ $rp($p['difference']) }}
                    @elseif($p['status']['status'] === 'incomplete')
                      · not comparable with the output value
                    @endif
                  </td>
                  <td class="px-3 py-2 font-bold" style="color:var(--text-primary)">{{ $rp($p['ingredient_cost']) }}</td>
                </tr>
              </tfoot>
            @endif
          </table>
        </div>
      @endif
    </div>
  @empty
    <div class="gfs-card py-12 text-center text-sm" style="color:var(--text-muted)">This production document has no lines.</div>
  @endforelse
</div>
@endsection
