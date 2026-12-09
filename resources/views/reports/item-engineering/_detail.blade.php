{{-- Detail of one menu item, loaded when its row opens (ItemEngineeringController::item). --}}
@php use App\Services\Reports\ItemEngineeringReport as IE; @endphp
@if (!empty($r['issues']))
  {{-- Kept within the visible width (and in view while the wide table scrolls sideways); 16rem = the desktop sidebar. --}}
  <style>.ie-issues{max-width:calc(100vw - 3rem)}@media (min-width:768px){.ie-issues{max-width:calc(100vw - 21rem)}}</style>
  <div class="ie-issues sticky left-0 mb-3 rounded-xl border border-amber-200 bg-amber-50/60 px-3 py-2.5 text-xs" style="color:var(--text-secondary)" role="note">
    <p class="font-semibold text-amber-800">Cost not verified: {{ $r['issueCount'] }} {{ \Illuminate\Support\Str::plural('issue', $r['issueCount']) }}</p>
    <p class="mt-0.5 text-[11px]" style="color:var(--text-muted)">The cost below is partial (a lower bound), so this item has no cost %, margin, contribution or class.</p>
    <ul class="mt-1.5 space-y-1">
      @foreach ($r['issues'] as $is)
        <li class="break-words">
          <span style="color:var(--text-primary)">{{ $r['name'] }}@foreach ($is['path'] as $p) › {{ $p }}@endforeach</span>:
          <strong>{{ $is['item_name'] }}</strong>@if ($is['item_code'] !== '') <span class="font-mono text-[10px]">({{ $is['item_code'] }})</span>@endif
          — {{ IE::ISSUES[$is['type']][0] ?? $is['type'] }}
          <span class="text-[10px]" style="color:var(--text-muted)">· suggested: {{ IE::ISSUES[$is['type']][1] ?? '' }}</span>
        </li>
      @endforeach
      @if ($r['issueCount'] > count($r['issues']))
        <li class="text-[11px]" style="color:var(--text-muted)">… and {{ $r['issueCount'] - count($r['issues']) }} more</li>
      @endif
    </ul>
  </div>
@endif
@if (empty($r['lines']))
  <p class="py-3 text-xs" style="color:var(--text-muted)">
    No recipe in Quinos. Cost is the item's own {{ $r['costSource'] === 'none' ? 'cost, which is missing' : strtolower(IE::BASES[$r['costSource']] ?? $r['costSource']) }}.
  </p>
@else
  <div class="mb-2 flex flex-wrap items-baseline gap-x-2">
    <h3 class="text-xs font-semibold" style="color:var(--text-primary)">Recipe</h3>
    <span class="text-[11px]" style="color:var(--text-muted)">{{ count($r['lines']) }} {{ \Illuminate\Support\Str::plural('ingredient', count($r['lines'])) }}@if (collect($r['lines'])->contains(fn ($l) => !empty($l['children']))) · open a sub-recipe to see its ingredients @endif</span>
  </div>
  @include('reports.item-engineering._ingredients', [
    'lines'     => $r['lines'],
    'footLabel' => 'Recipe total' . ($r['production'] != 1 ? ' (yield ' . $qty($r['production']) . ' ' . $r['uom'] . ')' : ''),
    'footValue' => $num($r['batchCost'], 2),
    'footNote'  => trim(($r['production'] != 1 ? 'per portion ' . $num($r['cost'], 2) : '')
                   . ($withSales && $r['quinosCost'] !== null ? ' · Quinos cost at sale ' . $num($r['quinosCost'], 2) : '')
                   . (($r['costStatus'] ?? '') === 'partial' ? ' · partial, not verified' : ''), ' ·'),
  ])
@endif
@if (!empty($r['modifiers']))
  @include('reports.item-engineering._modifiers', ['r' => $r])
@endif

