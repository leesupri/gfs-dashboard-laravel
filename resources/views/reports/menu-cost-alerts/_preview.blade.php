{{-- Cost alert preview (modal body). $p = MenuCostAlertService::payload(); rendered from the calculation just made. --}}
@php
  use App\Models\MenuCostAlert;
  use App\Services\MenuCost\MenuCostAlertService as Svc;
  use App\Services\MenuCost\MenuCostEvaluator as Ev;
  $sevStyle = [
    'critical'   => 'bg-red-50 text-red-700 ring-red-200',
    'high'       => 'bg-orange-50 text-orange-700 ring-orange-200',
    'warning'    => 'bg-amber-50 text-amber-700 ring-amber-200',
    'data_issue' => 'bg-gray-100 text-gray-600 ring-gray-300',
    'ok'         => 'bg-green-50 text-green-700 ring-green-200',
  ];
  $s = $p['summary'];
  $at = \Carbon\Carbon::parse($p['calculated_at'])->timezone(config('app.timezone'));
  $withSales = $p['period'] !== null;
@endphp
<div class="space-y-3 text-sm">
  <div class="grid grid-cols-1 gap-x-4 gap-y-1 text-xs sm:grid-cols-2" style="color:var(--text-secondary)">
    <div><span style="color:var(--text-muted)">Reporting period:</span>
      {{ $withSales ? \Carbon\Carbon::parse($p['period'][0])->format('d M Y') . ' – ' . \Carbon\Carbon::parse($p['period'][1])->format('d M Y') : 'none (costs only, no quantities)' }}</div>
    <div><span style="color:var(--text-muted)">Recipe costing calculated:</span> {{ $at->format('d M Y, H:i') }} WIB</div>
    <div><span style="color:var(--text-muted)">Price:</span> Price {{ $p['price_level'] }}; Price 1 where it is missing (marked)</div>
    <div><span style="color:var(--text-muted)">Overall severity:</span>
      <span class="ml-1 inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $sevStyle[$p['severity']] }}">{{ MenuCostAlert::SEVERITIES[$p['severity']] }}</span></div>
  </div>

  <div class="flex flex-wrap gap-2 text-xs">
    @foreach ([['Items', $s['items']], ['Critical', $s['critical']], ['High', $s['high']], ['Warning', $s['warning']], ['Data issues', $s['data_issue']], ['Avg cost %', $pct($s['avg_cost_pct'])]] as [$l, $v])
      <span class="rounded-lg border px-2.5 py-1" style="border-color:var(--card-border)"><span style="color:var(--text-muted)">{{ $l }}</span> <strong style="color:var(--text-primary)">{{ $v }}</strong></span>
    @endforeach
  </div>

  <p class="sm:hidden text-[10px]" style="color:var(--text-muted)">Swipe the table sideways to see all columns.</p>
  <div class="overflow-x-auto rounded-xl border" style="border-color:var(--card-border)">
    <table class="min-w-full text-xs">
      <thead>
        <tr class="border-b text-[10px] font-medium uppercase tracking-wide" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
          <th class="px-3 py-2 text-left min-w-[10rem]">Item</th>
          <th class="px-2 py-2 text-right">Price</th>
          <th class="px-2 py-2 text-right whitespace-nowrap">Recipe cost</th>
          <th class="px-2 py-2 text-right">Cost %</th>
          <th class="px-2 py-2 text-right">{{ $withSales ? 'Contrib. / unit' : 'Margin' }}</th>
          @if ($withSales)<th class="px-2 py-2 text-right">Qty</th>@endif
          <th class="px-2 py-2 text-left">Alert thresholds</th>
          <th class="px-3 py-2 text-left">Why</th>
        </tr>
      </thead>
      <tbody>
        @foreach ($p['items'] as $i)
          <tr class="border-b last:border-b-0 align-top" style="border-color:var(--card-border)">
            <td class="px-3 py-2">
              <div class="font-medium" style="color:var(--text-primary)">{{ $i['item_name'] }}</div>
              <div class="text-[11px]" style="color:var(--text-muted)"><span class="font-mono">{{ $i['item_code'] }}</span> · {{ $i['category'] ?: 'No category' }}@if($i['class']) · {{ Svc::classLabel($i['class']) }}@endif</div>
              <span class="mt-1 inline-flex rounded-full px-1.5 text-[10px] font-medium ring-1 ring-inset {{ $sevStyle[$i['severity']] }}">{{ MenuCostAlert::SEVERITIES[$i['severity']] }}</span>
            </td>
            <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap" style="color:var(--text-primary)">
              {{ $num($i['price']) }}
              <div class="text-[10px] {{ $i['price_source'] === 'price1_fallback' ? 'text-amber-600' : '' }}" @if($i['price_source'] !== 'price1_fallback') style="color:var(--text-muted)" @endif>{{ $i['price_source'] === 'price1_fallback' ? 'Price 1 fallback' : 'Price ' . substr($i['price_source'], 5) }}</div>
            </td>
            <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap" style="color:var(--text-primary)">
              {{ Svc::costText($i['cost'], $i['complete']) }}
              <div class="text-[10px] {{ $i['complete'] ? '' : 'text-amber-600' }}" @if($i['complete']) style="color:var(--text-muted)" @endif>{{ Svc::costSourceShort($i['cost_source'] ?? null) }}</div>
              @if (!empty($i['previous']['cost_change_pct']))
                <div class="text-[10px] {{ $i['previous']['cost_change_pct'] > 0 ? 'text-red-600' : 'text-green-700' }}">{{ $i['previous']['cost_change_pct'] > 0 ? '+' : '' }}{{ $pct($i['previous']['cost_change_pct']) }}</div>
              @endif
            </td>
            <td class="px-2 py-2 text-right tabular-nums font-medium {{ $i['severity'] === 'critical' ? 'text-red-600' : '' }}" @if($i['severity'] !== 'critical') style="color:var(--text-primary)" @endif>{{ $i['complete'] ? $pct($i['cost_pct']) : '—' }}</td>
            <td class="px-2 py-2 text-right tabular-nums {{ $i['complete'] && ($withSales ? $i['cm_unit'] : $i['margin']) < 0 ? 'text-red-600' : '' }}">{{ $i['complete'] ? $num($withSales && $i['cm_unit'] !== null ? $i['cm_unit'] : $i['margin']) : '—' }}</td>
            @if ($withSales)<td class="px-2 py-2 text-right tabular-nums" style="color:var(--text-primary)">{{ $num($i['qty'], 0) }}</td>@endif
            <td class="px-2 py-2 whitespace-nowrap text-[11px]" style="color:var(--text-secondary)" title="Warning: {{ $i['thresholds']['source']['warning'] }} · High: {{ $i['thresholds']['source']['high'] }}">
              {{ Svc::thresholdLabel($i['thresholds']) }}
              <div class="text-[10px]" style="color:var(--text-muted)">{{ \Illuminate\Support\Str::limit($i['thresholds']['source']['warning'], 22) }}</div>
            </td>
            <td class="px-3 py-2 text-[11px]" style="color:var(--text-secondary)">
              {{ collect($i['reasons'])->reject(fn ($r) => $r === 'negative_margin')->map(fn ($r) => Ev::reasonLabel($r))->implode('; ') ?: 'Below alert thresholds' }}
              @if (!$i['complete'] && ($evidence = Ev::evidence($i)))
                <ul class="mt-1 space-y-0.5 text-[10px]" style="color:var(--text-muted)">
                  @foreach (array_slice($evidence, 0, 3) as $e)<li class="break-words">{{ Ev::evidenceText($e, '') }}</li>@endforeach
                  @if (count($evidence) > 3)<li>and {{ count($evidence) - 3 }} more</li>@endif
                </ul>
              @endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
  <p class="text-[11px] leading-snug" style="color:var(--text-muted)">
    Recipe cost is the current calculated recipe cost (at the time above), not the actual historical cost of past sales.
    {{ $withSales ? 'Contribution / unit = average net sold price in the period − current recipe cost.' : 'Margin = price − current recipe cost.' }}
    Incomplete calculations are data issues, not zero-cost items.
  </p>
</div>
