@extends('layouts.app')

{{-- Earlier unresolved work (Phase 6C.2 acceptance refinement 4). The live horizon of the dashboard is yesterday and today;
     work sent before it is listed here with the same rules (KitchenMetrics::outstandingWork), never cleared by the date
     boundary. Current position, in the viewer's analytics scope. --}}
@php
  use App\Services\Kitchen\Analytics\AnalyticsWindow as W;
  use Illuminate\Support\Carbon;

  $n = fn ($v) => $v === null ? '—' : number_format((int) $v);
  $age = fn ($s) => $s === null ? '—' : ($s < 3600 ? intdiv($s, 60) . ' min' : ($s < 172800 ? intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min' : intdiv($s, 86400) . ' days'));
  $at = fn ($t) => $t === null ? '—' : Carbon::parse($t, config('app.timezone'))->setTimezone(W::TIMEZONE)->format('d M H:i');
  $day = fn ($d) => Carbon::parse($d, W::TIMEZONE)->format('j M Y');
@endphp

@section('content')
<div class="space-y-5" id="kitchen-analytics-earlier">
  <x-kitchen.page-head title="Earlier unresolved work" icon="chart"
    subtitle="Work sent before yesterday that is still not finished, as of now. The live attention on the dashboard covers yesterday and today only.">
    <a href="{{ route('kitchen.analytics') }}" class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)">Back to Kitchen Analytics</a>
  </x-kitchen.page-head>

  <div class="gfs-card flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-xs" style="color:var(--text-secondary)" aria-label="Selection">
    <span class="font-semibold" style="color:var(--text-primary)">Sends of {{ $day($window->firstDate) }} – {{ $day($window->lastDate) }}</span>
    <span>Stations: <strong>{{ $scope === null ? 'All stations' : ($scope === [] ? 'None in your scope' : implode(', ', array_map(fn ($id) => $stationOptions[$id] ?? "Station {$id}", $scope))) }}</strong></span>
    <span class="rounded-full bg-blue-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-blue-700">Current position</span>
    <span class="ml-auto tabular-nums" style="color:var(--text-muted)">Calculated in {{ number_format($calculationMs) }} ms</span>
  </div>

  <div class="rounded-2xl border px-4 py-3 text-sm {{ $earlier['requirements'] > 0 ? 'border-amber-200 bg-amber-50 text-amber-900' : '' }}" style="{{ $earlier['requirements'] > 0 ? '' : 'border-color:var(--card-border);color:var(--text-secondary)' }}" data-earlier="L8">
    <p class="font-semibold">{{ $n($earlier['requirements']) }} station requirement(s) sent before yesterday are still not acknowledged</p>
    <p class="mt-0.5 text-xs">Any age, {{ $n($earlier['sends']) }} send(s){{ $earlier['oldest_eligible_at'] ? ', oldest eligible ' . $at($earlier['oldest_eligible_at']) : '' }}.
      {{ $earlier['not_observed'] > 0 ? $n($earlier['not_observed']) . ' more pending record(s) fell outside monitoring coverage and are not alerted.' : '' }}</p>
  </div>

  @if ($work === null)
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status" data-empty-state="no_stations">
      <p class="font-semibold">No stations in your analytics scope</p>
    </div>
  @else
    <section class="grid grid-cols-2 gap-2.5 sm:grid-cols-4" aria-label="Earlier unresolved work">
      @foreach ([
        ['Awaiting acknowledgement', $work['L4_awaiting_acknowledgement']['requirements'], $n($work['L4_awaiting_acknowledgement']['orders']) . ' orders', 'L4'],
        ['Ready, awaiting collection', $work['L5_ready_awaiting_collection']['items'], $n($work['L5_ready_awaiting_collection']['orders']) . ' orders', 'L5'],
        ['Collected, awaiting service', $work['L6_collected_awaiting_service']['items'], $n($work['L6_collected_awaiting_service']['orders']) . ' orders', 'L6'],
        ['Outstanding orders', $work['L7_longest_outstanding']['count'], 'sends not fully served', 'L7'],
      ] as [$label, $value, $sub, $id])
        <div class="gfs-card px-3 py-2.5" data-live="{{ $id }}">
          <div class="text-[11px] font-medium" style="color:var(--text-muted)">{{ $label }}</div>
          <div class="mt-0.5 text-lg font-semibold tabular-nums" style="color:var(--text-primary)">{{ $n($value) }}</div>
          <div class="text-[11px]" style="color:var(--text-muted)">{{ $sub }}</div>
        </div>
      @endforeach
    </section>

    <x-kitchen.section title="Oldest outstanding orders" hint="Up to 50, oldest first. Same rules as the live attention on the dashboard.">
      @if ($work['L7_longest_outstanding']['oldest'] === [])
        <p class="text-xs" style="color:var(--text-muted)">No outstanding order in your scope between {{ $day($window->firstDate) }} and {{ $day($window->lastDate) }}.</p>
      @else
        <div class="overflow-x-auto">
          <table class="w-full text-left text-xs" style="color:var(--text-secondary)">
            <thead><tr style="color:var(--text-muted)"><th class="py-1 pr-2 font-medium">Order</th><th class="py-1 pr-2 font-medium">Table</th><th class="py-1 pr-2 font-medium">Sent</th><th class="py-1 pr-2 font-medium">Waiting</th><th class="py-1 font-medium">Stage</th></tr></thead>
            <tbody>
              @foreach ($work['L7_longest_outstanding']['oldest'] as $o)
                <tr class="border-t" style="border-color:var(--card-border)">
                  <td class="py-1.5 pr-2 tabular-nums">
                    @if ($links['investigation'] && $o['quinos_sales_id'])<a class="font-medium text-green-700 hover:underline" href="{{ route('kitchen.investigation.show', $o['quinos_sales_id']) }}">{{ $o['order_no'] ?: 'Bill ' . $o['quinos_sales_id'] }}</a>
                    @else{{ $o['order_no'] ?: 'Bill ' . $o['quinos_sales_id'] }}@endif
                  </td>
                  <td class="py-1.5 pr-2">{{ $o['table'] ?: '—' }}</td>
                  <td class="py-1.5 pr-2 tabular-nums">{{ $at($o['send_at'] ?? $o['first_seen_at']) }}</td>
                  <td class="py-1.5 pr-2 tabular-nums">{{ $age($o['age_seconds']) }}</td>
                  <td class="py-1.5">{{ $o['stage'] }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </x-kitchen.section>
  @endif

  <p class="text-[11px]" style="color:var(--text-muted)">
    Sends before {{ $day($window->firstDate) }} are not checked here for collection and service; their never-acknowledged station work is counted above.
    {{ $links['investigation'] ? 'Use Order Investigation for an older bill.' : '' }} Nothing is closed or hidden by this view: it only reads.
  </p>
</div>
@endsection
