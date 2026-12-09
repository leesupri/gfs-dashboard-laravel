{{--
  Rows of an ingredient table; sub-recipe rows toggle their own (scaled) ingredients, any depth.
  Needs: $lines, $level (0 = top), $key (unique path), $cond (Alpine expression that must be true
  for these rows to show, '' at the top), and the page's $num / $pct / $qty formatters.
  The enclosing <table> holds x-data="{ subs: {} }".
--}}
@foreach ($lines as $n => $l)
  @php
    $k = $key . '-' . $n;
    $kids = $l['children'] ?? [];
    $hidden = $cond !== '';
  @endphp
  <tr class="border-t transition-colors hover:bg-gray-50/70 {{ $level ? 'bg-violet-50/30' : '' }}"
      style="border-color:var(--card-border){{ $hidden ? '; display:none' : '' }}"
      @if ($hidden) x-show="{{ $cond }}" @endif>
    <td class="py-2 pr-3" style="padding-left: {{ 12 + $level * 22 }}px">
      <div class="flex items-start gap-1.5">
        @if ($kids)
          <button type="button" @click="subs['{{ $k }}'] = !subs['{{ $k }}']" :aria-expanded="subs['{{ $k }}'] ? 'true' : 'false'"
            class="mt-px flex h-4 w-4 shrink-0 items-center justify-center rounded text-violet-600 transition hover:bg-violet-100"
            aria-label="Show ingredients of {{ $l['name'] }}">
            <svg :class="subs['{{ $k }}'] ? 'rotate-90' : ''" class="h-3 w-3 transition-transform duration-200" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
          </button>
        @elseif ($level)
          <span class="mt-px w-4 shrink-0 text-center text-[10px]" style="color:var(--text-muted)" aria-hidden="true">↳</span>
        @else
          <span class="w-4 shrink-0" aria-hidden="true"></span>
        @endif
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-1">
            <span class="{{ $level ? '' : 'font-medium' }}" style="color:var(--text-primary)">{{ $l['name'] }}</span>
            @if ($l['subRecipe'])
              <span class="rounded-full bg-violet-50 px-1.5 text-[10px] text-violet-700 ring-1 ring-inset ring-violet-200">sub-recipe{{ $kids ? ' · ' . count($kids) : '' }}</span>
            @endif
            @foreach ($l['flags'] as $lf)
              <span class="rounded-full bg-amber-50 px-1.5 text-[10px] text-amber-700 ring-1 ring-inset ring-amber-200">{{ ['no_conversion' => 'no conversion', 'no_cost' => 'no cost', 'cycle' => 'loop', 'unknown_item' => 'unknown', 'incomplete_sub' => 'sub-recipe incomplete', 'invalid_qty' => 'invalid qty', 'depth_limit' => 'too deep'][$lf] ?? $lf }}</span>
            @endforeach
          </div>
          <div class="font-mono text-[10px]" style="color:var(--text-muted)">{{ $l['code'] }}</div>
          @if ($kids && $l['source'] !== 'recipe' && $l['subRecipeUnit'] !== null)
            <div class="text-[10px]" style="color:var(--text-muted)">Its recipe costs {{ $num($l['subRecipeUnit'], 2) }} / {{ $l['uom'] }}; this line uses the {{ strtolower($l['source']) }} cost.</div>
          @endif
        </div>
      </div>
    </td>
    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $qty($l['qty']) }} <span style="color:var(--text-muted)">{{ $l['recipeUom'] }}</span></td>
    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{!! $l['invQty'] === null ? '<span class="text-amber-600">—</span>' : e($qty($l['invQty'])) . ' <span style="color:var(--text-muted)">' . e($l['uom']) . '</span>' !!}</td>
    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $num($l['unitCost'], 2) }}</td>
    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums font-medium" style="color:var(--text-primary)">{{ $num($l['cost'], 2) }}</td>
    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">
      @if ($l['share'] === null)
        —
      @else
        {{ $pct($l['share'] * 100) }}
        <div class="ml-auto mt-1 h-1 w-14 overflow-hidden rounded-full bg-gray-100" aria-hidden="true">
          <div class="h-1 rounded-full {{ $level ? 'bg-violet-400' : 'bg-green-500' }}" style="width: {{ min(100, max(2, round($l['share'] * 100))) }}%"></div>
        </div>
      @endif
    </td>
    <td class="whitespace-nowrap py-2 pl-3 pr-3" style="color:var(--text-muted)">{{ $l['source'] === 'none' ? '—' : ucfirst($l['source']) }}</td>
  </tr>
  @if ($kids)
    @include('reports.item-engineering._lines', [
      'lines' => $kids, 'level' => $level + 1, 'key' => $k,
      'cond'  => ($cond !== '' ? $cond . ' && ' : '') . "subs['" . $k . "']",
    ])
  @endif
@endforeach
