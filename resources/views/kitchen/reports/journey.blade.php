@extends('layouts.app')

{{-- Order Journey of one bill (Phase 6C.3). Every stage as recorded, each kept apart: a sale is not a kitchen record, a
     kitchen record is not paper printed (never observable), a screen observation is not an acknowledgement. Restricted
     details: kitchen.analytics.details, at the stations in scope. --}}
@php
  $stateStyle = [
      'recorded' => ['Recorded', 'bg-green-50 text-green-800 ring-green-200'],
      'not_recorded' => ['Not recorded', 'bg-gray-100 text-gray-600 ring-gray-200'],
      'not_applicable' => ['Not applicable', 'bg-gray-50 text-gray-500 ring-gray-200'],
      'not_observable' => ['Not observable', 'bg-amber-50 text-amber-800 ring-amber-200'],
  ];
  $outcomes = ['completed' => ['Served', 'bg-green-50 text-green-800 ring-green-200'], 'outstanding' => ['Outstanding', 'bg-amber-50 text-amber-800 ring-amber-200'],
    'cancelled' => ['Cancelled', 'bg-gray-100 text-gray-600 ring-gray-200'], 'undetermined' => ['Not determinable', 'bg-gray-100 text-gray-600 ring-gray-200'],
    'empty' => ['No items', 'bg-gray-100 text-gray-600 ring-gray-200']];
  $tone = ['bad' => 'bg-red-50 text-red-700 ring-red-200', 'warn' => 'bg-amber-50 text-amber-800 ring-amber-200', 'idle' => 'bg-gray-100 text-gray-600 ring-gray-200'];
  $conf = ['high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'unlinked' => 'Not linked to a sale', 'unknown' => 'Unknown'];
  $badge = 'inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-[10px] font-medium ring-1';
  $links = $can['links'];
  $stageOrder = ['sale', 'kitchen_record', 'paper', 'routing'];
  $L = \App\Services\Kitchen\Reports\OrderJourney::STAGES;
@endphp

@section('content')
<div class="space-y-5" id="order-journey" data-bill="{{ $j['bill'] }}">
  <x-kitchen.page-head :title="'Order Journey · Bill ' . $j['bill']" icon="route" :back="$back" back-label="Order Journey report"
    subtitle="Every send and item of the bill, stage by stage, as the portal recorded it. This page does not query Quinos.">
    @if ($links['investigation'])
      <a href="{{ route('kitchen.investigation.show', $j['bill']) }}" class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)">Order Investigation</a>
    @endif
    @if ($canExport)
      <a href="{{ route('kitchen.reports.journey.export', [$j['bill']] + ($scope !== null && request()->query('stations') ? ['stations' => (array) request()->query('stations')] : [])) }}" data-export
        class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)" title="Excel investigation workbook of this bill (the sheets your permissions allow)">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v11m0 0l-4-4m4 4l4-4M5 19h14"/></svg>
        Export XLSX
      </a>
    @endif
  </x-kitchen.page-head>

  <div class="gfs-card grid grid-cols-2 gap-x-4 gap-y-2 px-4 py-3 text-xs sm:grid-cols-3 lg:grid-cols-6" style="color:var(--text-secondary)">
    @foreach ([['Table now', $j['table']], ['Invoice', $j['invoice']], ['Opened (WIB)', $j['opened_at']], ['Business date', $j['business_date'] ?? 'Not recorded'],
      ['Bill', $j['void'] ? 'Voided' : ($j['closed'] ? 'Closed' : 'Open')], ['Sends shown', count($j['sends'])]] as [$dt, $dd])
      <div class="min-w-0"><div class="font-medium" style="color:var(--text-muted)">{{ $dt }}</div><div class="break-words font-semibold" style="color:var(--text-primary)">{{ $dd ?? '—' }}</div></div>
    @endforeach
    @if ($calc)<div class="col-span-full tabular-nums" style="color:var(--text-muted)" data-calc>Calculated in {{ number_format($calc['calculation_ms']) }} ms · {{ $calc['queries'] }} queries</div>@endif
  </div>

  @if ($j['historical'])
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900" role="status" data-historical>
      <p class="font-semibold">Historical import</p>
      <p class="mt-0.5">Some sends were read from Quinos after the fact, not observed live. Their records show what Quinos stored; no screen showed them, no staff could act on them, and their times describe no staff performance.</p>
    </div>
  @endif
  @if (! $j['whole'])
    <p class="text-[11px]" style="color:var(--text-muted)">Showing your stations only. Sales lines without a kitchen record, exceptions and Quinos activity name no station: they are shown with every station in scope.</p>
  @endif
  @if ($j['truncated'])
    <p class="text-[11px] text-amber-800">The bill's sends span more than 31 days: only the first 31 days are shown.</p>
  @endif

  @foreach ($j['sends'] as $s)
    <x-kitchen.section :title="'Send ' . ($s['order_no'] ?: '#' . $s['quinos_order'])" :id="'send-' . $s['id']"
      :hint="'Sent ' . ($s['sent_at'] ?? 'time not recorded') . ' WIB · ' . ($s['observed_late'] ? 'historical import' : 'observed live')">
      <div class="mb-3 flex flex-wrap items-center gap-2 text-xs" style="color:var(--text-secondary)">
        <span>Table at send: <strong>{{ $s['table'] ?? '—' }}</strong></span>
        <span>Type: <strong>{{ $s['type'] ?? 'Not recorded' }}</strong></span>
        @if ($s['outcome'])<span class="{{ $badge }} {{ $outcomes[$s['outcome']][1] }}">{{ $outcomes[$s['outcome']][0] }}</span>@endif
        <span class="{{ $badge }} {{ $s['observed_late'] ? $tone['warn'] : 'bg-green-50 text-green-800 ring-green-200' }}">{{ $s['observed_late'] ? 'Historical import' : 'Live monitoring' }}</span>
      </div>
      @if ($s['items'] === [])
        <p class="text-xs" style="color:var(--text-muted)">No item of this send is visible{{ $s['outside_window'] ? ' (outside the period read)' : '' }}.</p>
      @endif
      <ol class="space-y-3" role="list">
        @foreach ($s['items'] as $it)
          <li class="rounded-xl border p-3" style="border-color:var(--card-border)" data-item="{{ $it['line_id'] }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
              <p class="min-w-0 text-sm font-semibold" style="color:var(--text-primary)">{{ $it['description'] }}
                <span class="ml-1 text-xs font-normal tabular-nums" style="color:var(--text-muted)">× {{ \App\Services\Kitchen\Monitor\Quantity::show($it['sent']) }}@if ($it['cancelled'] > 0) · {{ \App\Services\Kitchen\Monitor\Quantity::show($it['cancelled']) }} cancelled @endif</span></p>
              <span class="flex flex-wrap gap-1.5">
                <span class="{{ $badge }} {{ $it['confidence'] === 'high' ? 'bg-green-50 text-green-800 ring-green-200' : $tone['idle'] }}">Evidence: {{ $conf[$it['confidence']] ?? $it['confidence'] }}</span>
                @if ($it['visibility'] !== 'full')<span class="{{ $badge }} {{ $tone['warn'] }}">Partly in your scope</span>@endif
              </span>
            </div>
            @if ($it['modifiers'])<p class="mt-0.5 text-[11px]" style="color:var(--text-muted)">{{ $it['modifiers'] }}</p>@endif

            <dl class="mt-2 grid grid-cols-1 gap-x-4 gap-y-1.5 text-xs sm:grid-cols-2 xl:grid-cols-4">
              @foreach ($stageOrder as $k)
                @php $st = $it['stages'][$k]; @endphp
                <div class="min-w-0" data-stage="{{ $k }}" data-state="{{ $st['state'] }}">
                  <dt class="flex items-center gap-1.5 font-medium" style="color:var(--text-muted)">{{ $L[$k] }} <span class="{{ $badge }} {{ $stateStyle[$st['state']][1] }}">{{ $stateStyle[$st['state']][0] }}</span></dt>
                  <dd class="break-words" style="color:var(--text-secondary)">{{ $st['at'] ?? '' }}@if (! empty($st['at']) && ! empty($st['note'])) · @endif{{ $st['note'] ?? '' }}</dd>
                </div>
              @endforeach
            </dl>

            @if ($it['stations'] !== [])
              <div class="relative mt-3 -mx-3 overflow-x-auto px-3">
                <table class="w-full min-w-max text-left text-xs" style="color:var(--text-secondary)">
                  <thead><tr style="color:var(--text-muted)">
                    <th scope="col" class="py-1 pr-3 font-medium">{{ $L['expected'] }}</th><th scope="col" class="py-1 pr-3 font-medium">Workflow</th>
                    @foreach (['screen', 'acknowledged', 'started', 'ready'] as $k)<th scope="col" class="py-1 pr-3 font-medium">{{ $L[$k] }}</th>@endforeach
                  </tr></thead>
                  <tbody>
                    @foreach ($it['stations'] as $q)
                      <tr class="border-t align-top" style="border-color:var(--card-border)">
                        <td class="py-1.5 pr-3"><span class="font-medium" style="color:var(--text-primary)">{{ $q['station'] }}</span>
                          <span class="block text-[11px]" style="color:var(--text-muted)">{{ $q['assignment'] }}{{ $q['counted'] ? '' : ' · not counted' }}{{ $q['role'] ? ' · ' . $q['role'] : '' }}</span></td>
                        <td class="py-1.5 pr-3">{{ $q['mode'] }}</td>
                        @foreach (['screen', 'acknowledged', 'started', 'ready'] as $k)
                          @php $st = $q[$k]; @endphp
                          <td class="py-1.5 pr-3" data-stage="{{ $k }}" data-state="{{ $st['state'] }}">
                            <span class="{{ $badge }} {{ $stateStyle[$st['state']][1] }}">{{ $stateStyle[$st['state']][0] }}</span>
                            @if (! empty($st['at']))<span class="block tabular-nums">{{ $st['at'] }}</span>@endif
                            @if (! empty($st['note']))<span class="block max-w-[16rem] text-[11px]" style="color:var(--text-muted)">{{ $st['note'] }}</span>@endif
                          </td>
                        @endforeach
                      </tr>
                      @if ($q['timing_note'] || $q['cancel_notice'])
                        <tr><td colspan="6" class="pb-1.5 text-[11px]" style="color:var(--text-muted)">{{ $q['timing_note'] }}{{ $q['timing_note'] && $q['cancel_notice'] ? ' · ' : '' }}{{ $q['cancel_notice'] ? 'Cancellation notice: ' . str_replace('_', ' ', $q['cancel_notice']) : '' }}</td></tr>
                      @endif
                    @endforeach
                  </tbody>
                </table>
              </div>
            @else
              <p class="mt-2 text-[11px]" style="color:var(--text-muted)">{{ $L['expected'] }}: no station work recorded for this item.</p>
            @endif

            <dl class="mt-2 grid grid-cols-1 gap-x-4 gap-y-1.5 text-xs sm:grid-cols-2">
              @foreach (['collected', 'served'] as $k)
                @php $st = $it['stages'][$k]; @endphp
                <div class="min-w-0" data-stage="{{ $k }}" data-state="{{ $st['state'] }}">
                  <dt class="flex items-center gap-1.5 font-medium" style="color:var(--text-muted)">{{ $L[$k] }} <span class="{{ $badge }} {{ $stateStyle[$st['state']][1] }}">{{ $stateStyle[$st['state']][0] }}</span></dt>
                  <dd class="break-words" style="color:var(--text-secondary)">{{ $st['at'] ?? '' }}@if (! empty($st['at']) && ! empty($st['note'])) · @endif{{ $st['note'] ?? '' }}</dd>
                </div>
              @endforeach
            </dl>
          </li>
        @endforeach
      </ol>
    </x-kitchen.section>
  @endforeach

  @if ($j['whole'])
    <x-kitchen.section title="Sales lines without a kitchen record" id="unrecorded" :count="count($j['unrecorded'])"
      hint="Sold in Quinos, never seen as a kitchen record. Missing: system-detected; uncertain: inferred.">
      @if ($j['unrecorded'] === [])
        <p class="py-1 text-xs" style="color:var(--text-muted)">Every sales line of this bill has a kitchen record, or none was routed to the kitchen.</p>
      @else
        <div class="relative -mx-4 overflow-x-auto px-4 sm:-mx-5 sm:px-5">
          <table class="w-full min-w-max text-left text-xs" style="color:var(--text-secondary)">
            <thead><tr style="color:var(--text-muted)"><th class="py-1 pr-3 font-medium">Sold (WIB)</th><th class="py-1 pr-3 font-medium">Item</th><th class="py-1 pr-3 text-right font-medium">Qty</th>
              <th class="py-1 pr-3 font-medium">Expected printer</th><th class="py-1 pr-3 font-medium">POS</th><th class="py-1 pr-3 font-medium">State</th><th class="py-1 font-medium">Finding</th></tr></thead>
            <tbody>
              @foreach ($j['unrecorded'] as $u)
                <tr class="border-t align-top" style="border-color:var(--card-border)">
                  <td class="py-1.5 pr-3 tabular-nums">{{ $u['sold_at'] ?? '—' }}</td>
                  <td class="py-1.5 pr-3">{{ $u['description'] }}</td>
                  <td class="py-1.5 pr-3 text-right tabular-nums">{{ \App\Services\Kitchen\Monitor\Quantity::show($u['quantity']) }}@if ($u['void_quantity'] > 0) <span class="block text-[11px]" style="color:var(--text-muted)">{{ \App\Services\Kitchen\Monitor\Quantity::show($u['void_quantity']) }} void</span>@endif</td>
                  <td class="py-1.5 pr-3">{{ $u['expected'] }}</td>
                  <td class="py-1.5 pr-3">{{ $u['terminal'] ?? '—' }}</td>
                  <td class="py-1.5 pr-3"><span class="{{ $badge }} {{ $tone[$u['state']['tone']] ?? $tone['idle'] }}">{{ $u['state']['text'] }}</span></td>
                  <td class="py-1.5">
                    @forelse ($u['findings'] as $x)
                      @if ($links['exceptions'])<a href="{{ route('kitchen.exceptions.show', $x['id']) }}" class="block font-medium text-green-700 hover:underline">{{ $x['reference'] }}</a>@else<span class="block">{{ $x['reference'] }}</span>@endif
                      <span class="block text-[11px]" style="color:var(--text-muted)">{{ $x['title'] }} · {{ $x['status'] }}</span>
                    @empty<span style="color:var(--text-muted)">{{ $can['exceptions'] ? 'None' : 'Needs the Exception Centre' }}</span>@endforelse
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </x-kitchen.section>

    @if ($can['exceptions'])
      <x-kitchen.section title="Exceptions of this bill" id="exceptions" :count="count($j['exceptions'])">
        @if ($j['exceptions'] === [])
          <p class="py-1 text-xs" style="color:var(--text-muted)">No exception names this bill.</p>
        @else
          <ul class="divide-y text-xs" style="border-color:var(--card-border)" role="list">
            @foreach ($j['exceptions'] as $e)
              <li class="flex flex-wrap items-baseline justify-between gap-2 py-1.5" style="border-color:var(--card-border)">
                <span class="min-w-0">
                  @if ($links['exceptions'])<a href="{{ route('kitchen.exceptions.show', $e['id']) }}" class="font-medium text-green-700 hover:underline">{{ $e['reference'] }}</a>@else<span class="font-medium">{{ $e['reference'] }}</span>@endif
                  <span style="color:var(--text-secondary)">{{ $e['title'] }}</span>
                </span>
                <span class="flex flex-wrap gap-1.5" style="color:var(--text-muted)">{{ $e['origin'] }} · {{ $e['severity'] }} · {{ $e['status'] }} · {{ $e['first_observed_at'] }}</span>
              </li>
            @endforeach
          </ul>
        @endif
      </x-kitchen.section>
    @endif
  @endif

  <x-kitchen.section title="Reprints and recovery" id="reprints" hint="A reprint requested in Quinos is a Quinos staff action; a portal recovery is a request on the portal. Neither shows paper was printed.">
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <div class="min-w-0">
        <h3 class="text-xs font-semibold" style="color:var(--text-primary)">Reprint requested in Quinos</h3>
        @if (! $j['whole'])
          <p class="mt-1 text-xs" style="color:var(--text-muted)">Shown with every station in scope (Quinos activity names no station).</p>
        @elseif ($j['quinos_reprints'] === [])
          <p class="mt-1 text-xs" style="color:var(--text-muted)">No reprint was recorded in the Quinos activity log for this bill.</p>
        @else
          <ul class="mt-1 space-y-1 text-xs" style="color:var(--text-secondary)" role="list">
            @foreach ($j['quinos_reprints'] as $a)<li>{{ $a['what'] }} · {{ $a['at'] ?? 'time not recorded' }}{{ $a['terminal'] ? ' · POS ' . $a['terminal'] : '' }}{{ $a['observed_late'] ? ' · imported afterwards' : '' }}</li>@endforeach
          </ul>
        @endif
      </div>
      <div class="min-w-0">
        <h3 class="text-xs font-semibold" style="color:var(--text-primary)">Portal recovery</h3>
        @if (! $can['recovery'])
          <p class="mt-1 text-xs" style="color:var(--text-muted)">Needs the Recovery Centre (kitchen.recovery.view).</p>
        @elseif ($j['recovery'] === [])
          <p class="mt-1 text-xs" style="color:var(--text-muted)">No portal recovery was requested for these sends.</p>
        @else
          <ul class="mt-1 space-y-1 text-xs" style="color:var(--text-secondary)" role="list">
            @foreach ($j['recovery'] as $r)
              <li><a href="{{ route('kitchen.recovery.show', ['order' => $r['order'], 'station' => $r['station_key']]) }}" class="font-medium text-green-700 hover:underline">{{ $r['reference'] }}</a>
                · {{ $r['station'] }} · {{ $r['reason'] }} · {{ $r['status'] }} · requested {{ $r['requested_at'] }}
                · receipt {{ $r['receipt_reported_at'] ? 'reported ' . $r['receipt_reported_at'] . ' (staff statement)' : 'not reported' }} · paper: not observable</li>
            @endforeach
          </ul>
        @endif
      </div>
    </div>
  </x-kitchen.section>

  <p class="text-[11px]" style="color:var(--text-muted)">
    Stages are kept apart: a sale recorded is not a kitchen record; a kitchen record never proves paper was printed (not observable); a screen observation is not a staff action;
    observation-only stations record no acknowledgement, preparation or readiness. Times from historical imports are never used for timing figures.
  </p>
</div>
@endsection
