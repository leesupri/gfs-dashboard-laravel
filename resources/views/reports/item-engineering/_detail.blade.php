{{-- Detail of one menu item, loaded when its row opens (ItemEngineeringController::item). --}}
@php use App\Services\Reports\ItemEngineeringReport as IE; @endphp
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
                   . ($withSales && $r['quinosCost'] !== null ? ' · Quinos cost at sale ' . $num($r['quinosCost'], 2) : ''), ' ·'),
  ])
@endif
@if (!empty($r['modifiers']))
  @include('reports.item-engineering._modifiers', ['r' => $r])
@endif

