{{--
  Ingredient table panel. Needs: $lines; optional $footLabel / $footValue / $footNote for the total row.
  Share = share of this recipe's batch cost; sub-recipe rows keep the share within the sub-recipe.
--}}
<div class="overflow-x-auto rounded-xl border bg-white" style="border-color:var(--card-border)">
  <table class="w-full min-w-[640px] text-xs" x-data="{ subs: {} }" style="color:var(--text-secondary)">
    <colgroup>
      <col>
      <col class="w-[11%]"><col class="w-[11%]"><col class="w-[12%]"><col class="w-[11%]"><col class="w-[9%]"><col class="w-[8%]">
    </colgroup>
    <thead>
      <tr class="text-[11px] font-medium" style="background:var(--content-bg); color:var(--text-muted)">
        <th class="py-2 pl-3 pr-3 text-left font-medium">Ingredient</th>
        <th class="px-3 py-2 text-right font-medium">Recipe qty</th>
        <th class="px-3 py-2 text-right font-medium">Inventory qty</th>
        <th class="px-3 py-2 text-right font-medium whitespace-nowrap">Cost / inv. unit</th>
        <th class="px-3 py-2 text-right font-medium">Line cost</th>
        <th class="px-3 py-2 text-right font-medium">Share</th>
        <th class="py-2 pl-3 pr-3 text-left font-medium">Source</th>
      </tr>
    </thead>
    <tbody>
      @include('reports.item-engineering._lines', ['lines' => $lines, 'level' => 0, 'key' => 'l', 'cond' => ''])
    </tbody>
    @isset($footLabel)
      <tfoot>
        <tr class="border-t-2 font-medium" style="border-color:var(--card-border); color:var(--text-primary); background:var(--content-bg)">
          <td class="py-2 pl-3 pr-3" colspan="4">{{ $footLabel }}</td>
          <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $footValue }}</td>
          <td class="py-2 pl-3 pr-3 text-left text-[11px] font-normal" colspan="2" style="color:var(--text-muted)">{{ $footNote ?? '' }}</td>
        </tr>
      </tfoot>
    @endisset
  </table>
</div>
