@extends('layouts.app')

@php
  use App\Services\Kitchen\Exceptions\ExceptionCatalogue as Cat;
  use Illuminate\Support\Carbon;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $n = fn ($v) => number_format((int) $v);
  $c = $s['status_counts'];
  $col = $s['collector']['collector'] ?? [];
  $last = $col['last_success_at'] ?? null;
  $tone = ['ok' => 'bg-green-500', 'warn' => 'bg-amber-500', 'bad' => 'bg-red-500', 'idle' => 'bg-gray-400'];
  $lines = $s['coverage']['streams']['kitchen_lines'] ?? null;
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Operations Overview" icon="gauge"
    subtitle="Kitchen exceptions and monitoring health, from the portal's local snapshots. This page does not query Quinos.">
    @if ($currentStaffUser->hasAccess('kitchen.incidents.create'))
      <a href="{{ route('kitchen.incidents.create') }}" class="inline-flex items-center gap-2 rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Report an incident</a>
    @endif
  </x-kitchen.page-head>

  @include('kitchen.investigation._find')

  {{-- Headline counts --}}
  <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-6">
    @foreach ([
      ['Orders observed today', $s['observed_today']['kitchen_orders'], $s['observed_today']['kitchen_lines'] . ' kitchen lines', null],
      ['Open exceptions', $c['open'] ?? 0, $s['unassigned'] . ' unassigned', 'open'],
      ['Investigating', $c['investigating'] ?? 0, null, 'investigating'],
      ['Confirmed', $c['confirmed'] ?? 0, 'awaiting resolution', 'confirmed'],
      ['Resolved', $s['closed_7d']['resolved'] ?? 0, 'last 7 days', 'closed'],
      ['Auto-cleared', $s['closed_7d']['auto_cleared'] ?? 0, 'last 7 days', 'auto_cleared'],
    ] as [$label, $value, $sub, $queue])
      @php $tag = $queue ? 'a' : 'div'; @endphp
      <{{ $tag }} @if ($queue) href="{{ route('kitchen.exceptions', ['queue' => $queue]) }}" @endif class="{{ $card }} p-3.5 {{ $queue ? 'transition hover:shadow-md' : '' }}" style="{{ $cardStyle }}">
        <div class="text-[11px] font-medium" style="color:var(--text-muted)">{{ $label }}</div>
        <div class="mt-1 text-xl font-semibold tabular-nums" style="color:var(--text-primary)">{{ $n($value) }}</div>
        @if ($sub)<div class="text-[11px]" style="color:var(--text-muted)">{{ $sub }}</div>@endif
      </{{ $tag }}>
    @endforeach
  </div>

  {{-- Monitoring status (Phase 6C.2G): five separate facts, so "live coverage" is never read as a share of orders --}}
  @php
    $dur = function (int $sec): string {
        if ($sec < 60) { return $sec . ' s'; }
        $h = intdiv($sec, 3600); $m = intdiv($sec % 3600, 60);
        return $h > 0 ? $h . ' h' . ($m > 0 ? ' ' . $m . ' min' : '') : $m . ' min';
    };
    $got = $s['collected'];
    $modes = $s['operating_mode'];
    $modeLabel = \App\Services\Kitchen\Monitor\KitchenSettings::MODE_LABELS;
    $modeHead = count($modes['stations']) === 1 ? $modeLabel[array_key_first($modes['stations'])] : (count($modes['stations']) > 1 ? 'Mixed' : $modeLabel[$modes['system']['value']]);
    $livePct = $lines['percent_24h'] ?? 0;
    $day = fn ($v) => $v ? Carbon::parse($v)->format('d M Y') : null;
  @endphp
  <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}" data-overview-card="connection">
      <div class="text-[11px] font-medium" style="color:var(--text-muted)">Quinos connection</div>
      <div class="mt-1 flex items-center gap-2 text-sm font-semibold" style="color:var(--text-primary)">
        <span class="h-2.5 w-2.5 rounded-full {{ $tone[$s['connection']['state']] }}" aria-hidden="true"></span>{{ $s['connection']['label'] }}
      </div>
      <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">{{ $s['connection']['detail'] }} Recorded by the collector; no live check.</div>
    </div>
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}" data-overview-card="collector">
      <div class="text-[11px] font-medium" style="color:var(--text-muted)">Last successful collection</div>
      <div class="mt-1 text-sm font-semibold" style="color:var(--text-primary)">{{ $last ? Carbon::parse($last)->diffForHumans(['parts' => 2]) : 'Never' }}</div>
      <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">
        {{ $last ? Carbon::parse($last)->format('d M Y, H:i:s') . ' WIB.' : 'The collector has not completed a cycle.' }}
        {{ $s['collector_enabled'] ? 'Automatic collection is switched on.' : 'Automatic collection is switched off here, so nothing new arrives until it runs.' }}@if (($col['consecutive_failures'] ?? 0) > 0) {{ $col['consecutive_failures'] }} failure(s) since.@endif
      </div>
    </div>
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}" data-overview-card="live-coverage">
      <div class="text-[11px] font-medium" style="color:var(--text-muted)">Live monitoring coverage</div>
      <div class="mt-1 flex items-center gap-2 text-sm font-semibold" style="color:var(--text-primary)">
        <span class="h-2.5 w-2.5 rounded-full {{ $s['coverage']['active'] ? 'bg-green-500' : 'bg-amber-500' }}" aria-hidden="true"></span>{{ $s['coverage']['active'] ? 'Watching live' : 'Not watching live' }}
      </div>
      <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">
        Kitchen lines watched live {{ $livePct }}% of the last 24 h ({{ $dur($lines['covered_seconds_24h'] ?? 0) }}) · {{ $s['coverage']['gaps_24h'] }} gap(s).
        A share of time, not of orders.
      </div>
    </div>
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}" data-overview-card="collected">
      <div class="text-[11px] font-medium" style="color:var(--text-muted)">Kitchen data collected</div>
      <div class="mt-1 text-sm font-semibold tabular-nums" style="color:var(--text-primary)">{{ $n($got['kitchen_orders']) }} kitchen orders</div>
      <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">
        {{ $n($got['kitchen_lines']) }} kitchen lines{{ $got['first_at'] ? ', sent ' . $day($got['first_at']) . ' – ' . $day($got['last_at']) : '' }}.
        @if ($got['observed_late_orders'] > 0){{ $n($got['observed_late_orders']) }} order(s) were read from Quinos afterwards, not while watching live.@endif
        @if ($currentStaffUser->hasAccess('kitchen.analytics.view'))<a href="{{ route('kitchen.analytics') }}" class="font-medium text-green-700 hover:underline">Gaps by period in Analytics</a>@endif
      </div>
    </div>
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}" data-overview-card="operating-mode">
      <div class="text-[11px] font-medium" style="color:var(--text-muted)">Operating mode</div>
      <div class="mt-1 text-sm font-semibold" style="color:var(--text-primary)">{{ $modeHead }}</div>
      <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">
        @if ($modes['active_stations'] === 0)
          No active station. New stations start in {{ strtolower($modeLabel[$modes['system']['value']]) }}.
        @else
          {{ $modes['active_stations'] }} active station(s): {{ collect($modes['stations'])->map(fn ($c, $m) => $c . ' ' . strtolower($modeLabel[$m]))->implode(', ') }}.
        @endif
      </div>
    </div>
    <a href="{{ route('kitchen.exceptions', ['queue' => 'recurred']) }}" class="{{ $card }} p-4 transition hover:shadow-md" style="{{ $cardStyle }}">
      <div class="text-[11px] font-medium" style="color:var(--text-muted)">Recurred, awaiting review</div>
      <div class="mt-1 text-sm font-semibold tabular-nums" style="color:var(--text-primary)">{{ $n($s['recurrence']['awaiting_review']) }}</div>
      <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">@if ($s['recurrence']['recurred_30d'] > 0){{ $n($s['recurrence']['recurred_30d']) }} exception(s) recurred in 30 days, {{ $n($s['recurrence']['recurrences_30d']) }} time(s) in all @else No recurrence in the last 30 days @endif</div>
    </a>
  </div>
  @if ($livePct < 100 && $got['kitchen_orders'] > 0)
    <p class="rounded-xl border bg-white px-4 py-2.5 text-xs" style="border-color:var(--card-border);color:var(--text-secondary)" data-coverage-explainer>
      <span class="font-semibold" style="color:var(--text-primary)">What {{ $livePct }}% live coverage means.</span>
      It is the share of the last 24 hours in which the portal watched Quinos as orders happened. It is not the share of orders collected.
      When the portal is not watching, Quinos keeps the records and the collector reads them on its next run. They are kept, investigated and counted in Analytics.
      What cannot be done afterwards is raising an alert at the time, or staff acknowledging the order on the portal while it is live.
    </p>
  @endif

  @foreach ($s['bursts'] as $b)
    <a href="{{ route('kitchen.exceptions.show', $b->id) }}" class="flex flex-wrap items-center gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-700 hover:underline">
      <x-nav-icon name="alert" class="h-4 w-4" :plain="true" /><span class="font-semibold">{{ $b->reference }}</span>{{ $b->title }}. Usually a collector, Quinos or configuration problem.
    </a>
  @endforeach
  @foreach ($s['causes'] ?? [] as $c)
    <a href="{{ route('kitchen.exceptions.show', $c->id) }}" class="flex flex-wrap items-center gap-2 rounded-xl border bg-white px-4 py-2.5 text-sm hover:underline" style="border-color:var(--card-border);color:var(--text-primary)">
      <x-nav-icon name="alert" class="h-4 w-4" :plain="true" /><span class="font-semibold">{{ $c->reference }}</span>{{ $c->title }}. One configuration cause; review the grouped exceptions together.
    </a>
  @endforeach

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
    <x-kitchen.section title="Recent exceptions" class="lg:col-span-2" :count="$s['active_total'] . ' active'">
      @if ($s['recent']->isEmpty())
        <p class="py-6 text-center text-sm" style="color:var(--text-muted)">No active exceptions.</p>
      @else
        <ul class="-my-1 divide-y" style="border-color:var(--card-border)">
          @foreach ($s['recent'] as $e)
            <li class="py-2.5" style="border-color:var(--card-border)">
              <a href="{{ route('kitchen.exceptions.show', $e->id) }}" class="group flex flex-col gap-1 sm:flex-row sm:items-center sm:gap-3">
                <span class="font-mono text-xs font-semibold text-green-700 group-hover:underline">{{ $e->reference }}</span>
                <span class="min-w-0 flex-1 truncate text-sm" style="color:var(--text-primary)">
                  @if ($e->quinos_sales_id)<span class="font-mono text-xs" style="color:var(--text-muted)">#{{ $e->quinos_sales_id }}</span> @endif{{ $e->title }}
                </span>
                <span class="flex flex-wrap items-center gap-1.5">
                  <x-kitchen.severity :severity="$e->severity" /><x-kitchen.status :status="$e->status" />
                  <span class="text-[11px]" style="color:var(--text-muted)">{{ $e->last_observed_at->diffForHumans() }}</span>
                </span>
              </a>
            </li>
          @endforeach
        </ul>
        <div class="mt-3 text-right"><a href="{{ route('kitchen.exceptions') }}" class="text-xs font-medium text-green-700 hover:underline">Exception Centre →</a></div>
      @endif
    </x-kitchen.section>

    <div class="space-y-5">
      <x-kitchen.section title="Active by type">
        @forelse ($s['by_code'] as $code => $count)
          <a href="{{ route('kitchen.exceptions', ['code' => $code]) }}" class="flex items-center justify-between gap-3 py-1 text-sm hover:underline" style="color:var(--text-secondary)">
            <span class="truncate">{{ Cat::title($code) }}</span><span class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $n($count) }}</span>
          </a>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">None.</p>
        @endforelse
      </x-kitchen.section>

      <x-kitchen.section title="Resolution, last 30 days">
        <dl class="grid grid-cols-2 gap-y-1.5 text-sm">
          <dt style="color:var(--text-muted)">Resolved</dt><dd class="text-right font-semibold tabular-nums" style="color:var(--text-primary)">{{ $n($s['resolution']['resolved_30d']) }}</dd>
          <dt style="color:var(--text-muted)">Median time to resolve</dt><dd class="text-right tabular-nums" style="color:var(--text-primary)">{{ $s['resolution']['median_minutes'] === null ? '—' : \App\Services\Kitchen\Exceptions\ExceptionRecorder::duration($s['resolution']['median_minutes'] * 60) }}</dd>
          <dt style="color:var(--text-muted)">Auto-cleared</dt><dd class="text-right tabular-nums" style="color:var(--text-primary)">{{ $n($s['resolution']['auto_cleared_30d']) }}</dd>
          <dt style="color:var(--text-muted)">Rejected</dt><dd class="text-right tabular-nums" style="color:var(--text-primary)">{{ $n($s['resolution']['rejected_30d']) }}</dd>
        </dl>
        @if ($s['resolution']['by_reason'])
          <div class="mt-3 border-t pt-2" style="border-color:var(--card-border)">
            @foreach (array_slice($s['resolution']['by_reason'], 0, 6, true) as $reason => $count)
              <div class="flex justify-between gap-3 py-0.5 text-xs" style="color:var(--text-secondary)"><span>{{ Cat::RESOLUTION_REASONS[$reason] ?? $reason }}</span><span class="tabular-nums">{{ $n($count) }}</span></div>
            @endforeach
          </div>
        @endif
      </x-kitchen.section>
    </div>
  </div>
</div>
@endsection
