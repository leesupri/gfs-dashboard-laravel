{{--
  Modifier pages of a menu item. Needs: $r (menu row), $withSales, and the page's formatters.
  Each option expands to its own ingredients.
--}}
@php
  $groups = $r['modifiers'];
  $pages = count(array_filter($groups, fn ($g) => $g['name'] !== 'Other add-ons chosen'));
@endphp
<div class="mt-4">
  <div class="mb-2 flex flex-wrap items-baseline gap-x-2 gap-y-1">
    <h3 class="text-xs font-semibold" style="color:var(--text-primary)">Modifiers</h3>
    <span class="text-[11px]" style="color:var(--text-muted)">{{ $pages }} {{ \Illuminate\Support\Str::plural('page', $pages) }}</span>
    @if ($withSales && $r['modCost'] !== null)
      <span class="text-[11px]" style="color:var(--text-muted)">
        · options chosen add on average <span class="font-medium" style="color:var(--text-primary)">{{ $num($r['modCost'], 0) }}</span> per portion
        @if ($r['costPctWithMods'] !== null)
          → cost % incl. modifiers <span class="font-medium {{ $r['costPctWithMods'] > $f['target'] ? 'text-red-600' : 'text-green-700' }}">{{ $pct($r['costPctWithMods']) }}</span>
        @endif
      </span>
    @endif
  </div>

  <div class="grid gap-3 xl:grid-cols-2">
    @foreach ($groups as $g)
      <div class="overflow-hidden rounded-xl border bg-white" style="border-color:var(--card-border)">
        <div class="flex flex-wrap items-center gap-2 border-b px-3 py-2" style="border-color:var(--card-border); background:var(--content-bg)">
          <span class="text-xs font-semibold" style="color:var(--text-primary)">{{ $g['name'] }}</span>
          @if ($g['name'] !== 'Other add-ons chosen')
            <span class="rounded-full px-1.5 text-[10px] font-medium ring-1 ring-inset {{ $g['forced'] ? 'bg-amber-50 text-amber-700 ring-amber-200' : 'bg-gray-50 text-gray-500 ring-gray-200' }}">{{ $g['forced'] ? 'Forced' : 'Optional' }}</span>
          @else
            <span class="rounded-full bg-gray-50 px-1.5 text-[10px] text-gray-500 ring-1 ring-inset ring-gray-200">not on its pages</span>
          @endif
          @unless ($g['active'])<span class="rounded-full bg-gray-100 px-1.5 text-[10px] text-gray-500">inactive page</span>@endunless
          <span class="ml-auto text-[11px] tabular-nums" style="color:var(--text-muted)">
            {{ count($g['options']) }} {{ \Illuminate\Support\Str::plural('option', count($g['options'])) }}
            @if ($g['minCost'] !== null) · cost {{ $num($g['minCost'], 0) }}@if ($g['maxCost'] != $g['minCost'])–{{ $num($g['maxCost'], 0) }}@endif @endif
            @if ($withSales) · chosen {{ $qty($g['sold']) }}× @endif
          </span>
        </div>

        <table class="w-full text-xs" x-data="{ opts: {} }" style="color:var(--text-secondary)">
          <thead>
            <tr class="text-[11px]" style="color:var(--text-muted)">
              <th class="py-1.5 pl-3 pr-2 text-left font-medium">Option</th>
              <th class="px-2 py-1.5 text-right font-medium">Price</th>
              <th class="px-2 py-1.5 text-right font-medium">Cost</th>
              <th class="px-2 py-1.5 text-right font-medium">Cost %</th>
              @if ($withSales)<th class="py-1.5 pl-2 pr-3 text-right font-medium">Chosen</th>@endif
            </tr>
          </thead>
          <tbody>
            @forelse ($g['options'] as $oi => $o)
              <tr class="border-t transition-colors hover:bg-gray-50/70 {{ $o['lines'] ? 'cursor-pointer' : '' }}" style="border-color:var(--card-border){{ $o['active'] ? '' : '; opacity:0.55' }}"
                  @if ($o['lines']) @click="opts[{{ $oi }}] = !opts[{{ $oi }}]" @endif>
                <td class="py-1.5 pl-3 pr-2">
                  <div class="flex items-start gap-1.5">
                    @if ($o['lines'])
                      <svg :class="opts[{{ $oi }}] ? 'rotate-90 text-green-600' : 'text-gray-400'" class="mt-0.5 h-3 w-3 shrink-0 transition-transform duration-200" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    @else
                      <span class="w-3 shrink-0" aria-hidden="true"></span>
                    @endif
                    <div class="min-w-0">
                      <span style="color:var(--text-primary)">{{ $o['name'] }}</span>
                      <span class="ml-1 font-mono text-[10px]" style="color:var(--text-muted)">{{ $o['code'] }}</span>
                      <div class="flex flex-wrap gap-1">
                        @unless ($o['active'])<span class="rounded-full bg-gray-100 px-1.5 text-[10px] text-gray-500">inactive</span>@endunless
                        @if ($o['lines'])<span class="text-[10px]" style="color:var(--text-muted)">{{ count($o['lines']) }} ingredients</span>
                        @elseif ($o['source'] !== 'none')<span class="text-[10px]" style="color:var(--text-muted)">no recipe · {{ strtolower(\App\Services\Reports\ItemEngineeringReport::BASES[$o['source']] ?? $o['source']) }}</span>@endif
                        @if ($o['missing'])<span class="rounded-full bg-amber-50 px-1.5 text-[10px] text-amber-700 ring-1 ring-inset ring-amber-200">missing cost</span>@endif
                        @if ($o['priceFallback'])<span class="rounded-full bg-gray-50 px-1.5 text-[10px] text-gray-500 ring-1 ring-inset ring-gray-200">price 1</span>@endif
                        @if ($o['nested'])<span class="rounded-full bg-blue-50 px-1.5 text-[10px] text-blue-700 ring-1 ring-inset ring-blue-200">+ {{ implode(', ', $o['nested']) }}</span>@endif
                      </div>
                    </div>
                  </div>
                </td>
                <td class="whitespace-nowrap px-2 py-1.5 text-right tabular-nums">{{ $o['price'] > 0 ? $num($o['price']) : 'free' }}</td>
                <td class="whitespace-nowrap px-2 py-1.5 text-right tabular-nums font-medium" style="color:var(--text-primary)">{{ $num($o['cost'], $o['cost'] < 100 ? 2 : 0) }}</td>
                <td class="whitespace-nowrap px-2 py-1.5 text-right tabular-nums {{ $o['costPct'] !== null && $o['costPct'] > $f['target'] ? 'text-red-600' : '' }}">{{ $pct($o['costPct']) }}</td>
                @if ($withSales)<td class="whitespace-nowrap py-1.5 pl-2 pr-3 text-right tabular-nums">{{ $o['sold'] ? $qty($o['sold']) . '×' : '—' }}</td>@endif
              </tr>
              @if ($o['lines'])
                <tr x-show="opts[{{ $oi }}]" style="display:none">
                  <td colspan="{{ $withSales ? 5 : 4 }}" class="px-3 pb-3 pt-1" style="background:var(--content-bg)">
                    @include('reports.item-engineering._ingredients', [
                      'lines' => $o['lines'], 'footLabel' => 'Cost per ' . ($o['name'] ?: 'option'), 'footValue' => $num($o['cost'], 2), 'footNote' => null,
                    ])
                  </td>
                </tr>
              @endif
            @empty
              <tr class="border-t" style="border-color:var(--card-border)"><td colspan="{{ $withSales ? 5 : 4 }}" class="px-3 py-2" style="color:var(--text-muted)">No items on this page.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    @endforeach
  </div>
</div>
