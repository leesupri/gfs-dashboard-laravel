@extends('layouts.app')

{{-- Kitchen Analytics dashboard (Phase 6C.2, docs/kitchen-operations/phase6c2-implementation.md). Every figure comes from
     KitchenMetrics through AnalyticsDashboard; a section the viewer may not see is not rendered and its data is not sent. --}}
@php
  use App\Services\Kitchen\Analytics\AnalyticsDashboard as D;
  use App\Services\Kitchen\Analytics\AnalyticsFilter as F;
  use App\Services\Kitchen\Analytics\AnalyticsQuery as Q;
  use App\Services\Kitchen\Analytics\AnalyticsWindow as W;
  use Illuminate\Support\Carbon;

  $n = fn ($v) => $v === null ? '—' : number_format((int) $v);
  $pct = fn ($r) => $r === null ? '—' : rtrim(rtrim(number_format($r * 100, 1), '0'), '.') . '%';
  $dur = function ($s) {
      if ($s === null) { return '—'; }
      $s = (int) round($s);
      if ($s < 60) { return $s . ' s'; }
      if ($s < 3600) { return intdiv($s, 60) . ' min ' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT) . ' s'; }
      return intdiv($s, 3600) . ' h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . ' min';
  };
  $age = fn ($s) => $s === null ? '—' : ($s < 3600 ? intdiv($s, 60) . ' min' : intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min');
  $at = fn ($t) => $t === null ? '—' : Carbon::parse($t, config('app.timezone'))->setTimezone(W::TIMEZONE)->format('d M H:i');
  $modeLabel = ['full' => 'Full service', 'direct' => 'Direct', 'takeaway' => 'Takeaway', F::NOT_RECORDED => 'Not recorded'];
  $typeLabel = fn ($t) => $t === F::NOT_RECORDED ? 'Not recorded' : $t;
  $streamLabel = ['activity_logs' => 'Quinos activity', 'kitchen_orders' => 'Kitchen orders', 'kitchen_lines' => 'Kitchen lines', 'sales_lines' => 'Sales lines', 'bills' => 'Bills', 'config' => 'Configuration'];
  $stationName = fn ($id) => $vm['station_names'][$id]['name'] ?? ($stationOptions[$id] ?? ($id === 0 ? 'Unassigned' : "Station {$id}"));
  $links = $access['links'];
  $stat = $query->stat;
  $f = $query->filter;
  $filtersActive = $query->stations !== [] || ! $f->isEmpty();
  $periodLabel = Carbon::parse($query->from)->format('d M Y') . ($query->from === $query->to ? '' : ' – ' . Carbon::parse($query->to)->format('d M Y'));
  $selfUrl = route('kitchen.analytics', $query->toQuery());
  $tone = ['ok' => 'bg-green-500', 'warn' => 'bg-amber-500', 'bad' => 'bg-red-500', 'idle' => 'bg-gray-400'];
  $field = 'w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm transition focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100';
  $label = 'mb-1 block text-xs font-semibold uppercase tracking-wider';
  $chip = 'inline-flex max-w-full items-center gap-1.5 rounded-lg border border-gray-200 px-2.5 py-1 text-xs';
  $empty = $vm['quality']['empty_states'] ?? [];
@endphp

@section('content')
<div x-data="{ filtersOpen: {{ $query->valid() ? 'false' : 'true' }}, preset: @js($query->preset) }" class="space-y-5" id="kitchen-analytics">

  <x-kitchen.page-head title="Kitchen Analytics" icon="chart"
    subtitle="Preparation, service and operational performance, from the portal's own records. This page does not query Quinos.">
    <a href="{{ route('kitchen.reports') }}" @click="loading = true" data-reports-link
      class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)">
      <x-nav-icon name="list" class="h-4 w-4" :plain="true" />
      Detailed reports
    </a>
    <a href="{{ $selfUrl }}" @click="loading = true"
      class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h5M20 20v-5h-5M5.6 15a7 7 0 0011.8 2.4M18.4 9A7 7 0 006.6 6.6"/></svg>
      Refresh
    </a>
    <button type="button" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen.toString()" aria-controls="analytics-filters"
      class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-medium text-white transition active:scale-95"
      :class="filtersOpen ? 'bg-green-700' : 'bg-green-600 hover:bg-green-700'">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2a1 1 0 01-.293.707L13 13.414V19a1 1 0 01-.553.894l-4 2A1 1 0 017 21v-7.586L3.293 6.707A1 1 0 013 6V4z"/></svg>
      <span x-text="filtersOpen ? 'Hide filters' : 'Filters'">Filters</span>
    </button>
  </x-kitchen.page-head>

  {{-- Active selection --}}
  <div class="gfs-card flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-xs" style="color:var(--text-secondary)" aria-label="Active selection">
    <span class="font-semibold" style="color:var(--text-primary)">{{ $periodLabel }}</span>
    <span class="rounded-full bg-green-100 px-2 py-0.5 text-[10px] font-semibold text-green-700">{{ Q::PRESETS[$query->preset] }} · {{ $query->dayCount() }} day{{ $query->dayCount() > 1 ? 's' : '' }}</span>
    <span>Date basis: <strong>{{ $query->basis === W::BUSINESS ? 'Quinos business date' : 'Kitchen send time' }}</strong></span>
    <span>Stations: <strong>{{ $query->stations === [] ? ($wholeKitchen ? 'All stations' : 'My stations (' . count($stationOptions) . ')') : implode(', ', array_map($stationName, $query->stations)) }}</strong></span>
    @foreach ([['Order type', array_map($typeLabel, $f->orderTypes ?? [])], ['Workflow', array_map(fn ($m) => $modeLabel[$m] ?? $m, $f->serviceModes ?? [])],
      ['Department', $f->departments ?? []], ['Category', array_map(fn ($c) => $options['categories'][$c] ?? "Category {$c}", $f->categories ?? [])]] as [$fl, $fv])
      @if ($fv !== [])<span>{{ $fl }}: <strong>{{ implode(', ', $fv) }}</strong></span>@endif
    @endforeach
    @if ($vm && $vm['window']['provisional'])
      <span class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 ring-1 ring-amber-200" title="The period includes the current day: figures change as orders are completed.">Provisional: period still open</span>
    @endif
    @if ($calc)
      <span class="ml-auto tabular-nums" style="color:var(--text-muted)">Calculated {{ $at($calc['calculated_at']) }} in {{ number_format($calc['calculation_ms']) }} ms · {{ $calc['queries'] }} queries</span>
    @endif
  </div>

  {{-- Filters --}}
  <div id="analytics-filters" x-show="filtersOpen" x-cloak
    x-transition:enter="transition ease-gfs duration-200" x-transition:enter-start="opacity-0 -translate-y-2" x-transition:enter-end="opacity-100 translate-y-0"
    x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100 translate-y-0" x-transition:leave-end="opacity-0 -translate-y-2">
    <form method="GET" action="{{ route('kitchen.analytics') }}" class="gfs-card p-4 sm:p-5">
      <input type="hidden" name="stat" value="{{ $stat }}" data-analytics-stat-input>
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div>
          <label for="an-preset" class="{{ $label }}" style="color:var(--text-muted)">Period</label>
          <select id="an-preset" name="preset" x-model="preset" class="{{ $field }}">
            @foreach (Q::PRESETS as $k => $v)<option value="{{ $k }}" @selected($query->preset === $k)>{{ $v }}</option>@endforeach
          </select>
        </div>
        <div x-show="preset === 'custom'" x-cloak>
          <label for="an-from" class="{{ $label }}" style="color:var(--text-muted)">From</label>
          <input id="an-from" type="date" name="from" value="{{ $query->from }}" max="{{ now(W::TIMEZONE)->format('Y-m-d') }}" class="{{ $field }}" :disabled="preset !== 'custom'">
        </div>
        <div x-show="preset === 'custom'" x-cloak>
          <label for="an-to" class="{{ $label }}" style="color:var(--text-muted)">To</label>
          <input id="an-to" type="date" name="to" value="{{ $query->to }}" max="{{ now(W::TIMEZONE)->format('Y-m-d') }}" class="{{ $field }}" :disabled="preset !== 'custom'">
          <p class="mt-1 text-[11px]" style="color:var(--text-muted)">At most {{ Q::MAX_DAYS }} days (Asia/Jakarta dates).</p>
        </div>
        <fieldset>
          <legend class="{{ $label }}" style="color:var(--text-muted)">Date basis</legend>
          <div class="space-y-1.5 text-sm" style="color:var(--text-secondary)">
            <label class="flex items-start gap-2"><input type="radio" name="basis" value="{{ W::COHORT }}" @checked($query->basis === W::COHORT) class="mt-0.5 border-gray-300 text-green-600 focus:ring-green-500">
              <span>Kitchen send time <span class="block text-[11px]" style="color:var(--text-muted)">Sends by their Quinos send time, calendar day WIB.</span></span></label>
            <label class="flex items-start gap-2 {{ $businessAvailable ? '' : 'opacity-60' }}"><input type="radio" name="basis" value="{{ W::BUSINESS }}" @checked($query->basis === W::BUSINESS) @disabled(! $businessAvailable) class="mt-0.5 border-gray-300 text-green-600 focus:ring-green-500">
              <span>Quinos business date <span class="block text-[11px]" style="color:var(--text-muted)">{{ $businessAvailable ? 'The business date of the bill at send, as recorded; sends without one are disclosed.' : 'Unavailable: the business date is not recorded in this database (migration not applied).' }}</span></span></label>
          </div>
        </fieldset>
      </div>

      <div class="mt-4 grid grid-cols-1 gap-4 border-t pt-4 sm:grid-cols-2 xl:grid-cols-4" style="border-color:var(--card-border)">
        @foreach ([
          ['stations', 'Stations', $stationOptions, $query->stations, $wholeKitchen ? 'None selected: all stations.' : 'None selected: all your stations.'],
          ['order_types', 'Order type', collect($options['order_types'])->mapWithKeys(fn ($t) => [$t => $typeLabel($t)])->all(), $f->orderTypes ?? [], 'As Quinos recorded it on the send.'],
          ['service_modes', 'Service workflow', $modeLabel, $f->serviceModes ?? [], 'The workflow recorded for each item.'],
          ['departments', 'Department', collect($options['departments'])->mapWithKeys(fn ($d) => [$d => $d])->all(), $f->departments ?? [], 'Linked items only.'],
          ['categories', 'Category', $options['categories'], $f->categories ?? [], 'Category in force at send; linked items only.'],
        ] as [$name, $legend, $choices, $selected, $hint])
          <fieldset class="min-w-0">
            <legend class="{{ $label }}" style="color:var(--text-muted)">{{ $legend }}</legend>
            @if ($choices === [])
              <p class="text-xs" style="color:var(--text-muted)">{{ $name === 'stations' ? 'No station is assigned to you.' : 'None recorded in this period.' }}</p>
            @else
              <div class="max-h-36 space-y-1 overflow-y-auto pr-1 text-sm" style="color:var(--text-secondary)">
                @foreach ($choices as $value => $text)
                  <label class="flex min-w-0 items-center gap-2"><input type="checkbox" name="{{ $name }}[]" value="{{ $value }}" @checked(in_array((string) $value, array_map('strval', $selected), true)) class="rounded border-gray-300 text-green-600 focus:ring-green-500"><span class="truncate" title="{{ $text }}">{{ $text }}</span></label>
                @endforeach
              </div>
            @endif
            <p class="mt-1 text-[11px]" style="color:var(--text-muted)">{{ $hint }}</p>
          </fieldset>
        @endforeach
      </div>

      <div class="mt-4 flex flex-wrap items-center justify-end gap-2 border-t pt-4" style="border-color:var(--card-border)">
        <a href="{{ route('kitchen.analytics', ['reset' => 1]) }}" @click="loading = true"
          class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)">Reset</a>
        <button type="submit" @click="loading = true" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-green-700 active:scale-95">Apply</button>
      </div>
    </form>
  </div>

  @if (! $query->valid())
    <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
      <p class="font-semibold">Nothing was calculated: the selection needs a change.</p>
      <ul class="mt-1 list-disc pl-5">@foreach ($query->errors as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
  @else
  @php
    $k = $vm['kpis'];
    $live = $vm['attention'];
    $dq = $vm['quality'];
    $payload = [
        'stat' => $stat,
        'stats' => Q::STATS,
        'hourly' => $vm['hourly'],
        'daily' => $vm['daily'],
        'days' => $query->dayCount(),
        'stations' => collect($vm['stations'])->map(fn ($s, $id) => ['id' => $id, 'name' => $stationName($id), 'colour' => D::stationColour($id)] + $s)->values()->all(),
        'journey' => $vm['journey'],
        'distribution' => $vm['collection_distribution'],
        'oversight' => isset($vm['oversight']) ? ['by_day' => $vm['oversight']['by_day'],
            'q14' => collect($vm['oversight']['Q14']['by_code'])->map(fn ($c, $code) => ['code' => $code] + $c)->values()->all()] : null,
        'recovery' => isset($vm['recovery']) ? collect($vm['recovery']['A8'])->map(fn ($r, $id) => ['id' => $id, 'name' => $stationName($id), 'colour' => D::stationColour($id)] + $r)->values()->all() : null,
        'coverage' => isset($vm['coverage']) ? collect($vm['coverage']['Q10']['by_stream'])->map(fn ($c, $s) => ['stream' => $streamLabel[$s] ?? $s] + $c)->values()->all() : null,
    ];
  @endphp

  {{-- Empty and degraded states --}}
  @foreach ([
    'no_stations' => ['No stations in your analytics scope', 'You are not assigned to an active station. Ask a supervisor to assign you to a station, or to grant all-station analytics.'],
    'no_orders' => ['No matching kitchen orders', 'Nothing was sent to the kitchen in this period with the selected filters. Figures below are empty, not zero performance.'],
    'collector_unavailable' => ['Collector unavailable', 'The collector has not completed a cycle in this database, so there is no kitchen evidence to analyse.'],
    'stale_evidence' => ['Kitchen evidence is not current', 'The latest collection is older than expected. Figures for the most recent minutes, and the live position, may be incomplete.'],
    'no_coverage' => ['Not watched live in this period', 'The portal was not watching Quinos as orders happened. Kitchen records were read from Quinos afterwards'
        . ($dq['sends_observed_late'] > 0 ? ' (' . $n($dq['sends_observed_late']) . ' send(s) collected late)' : '') . ' and are counted below; anything changed or removed in Quinos before it was read cannot be seen, no alert was raised at the time, and staff could not acknowledge on the portal.'],
    'incomplete_coverage' => ['Live monitoring was interrupted', 'For part of the period the portal was not watching Quinos as orders happened. Records from those gaps were read afterwards'
        . ($dq['sends_observed_late'] > 0 ? ' (' . $n($dq['sends_observed_late']) . ' send(s) collected late)' : '') . ' and are counted; no alert was raised at the time, and missing times are never counted as zero.'],
    'insufficient_timing' => ['Insufficient timing evidence', 'Orders exist, but no acknowledgement, preparation, collection or service time could be measured. Durations are shown as unavailable, never as zero.'],
    'missing_timestamps' => ['Some timestamps are missing', 'Some steps have no recorded time. They are left out of the durations (never counted as zero); see Data quality for the count.'],
    'missing_business_dates' => ['Business dates unavailable for some sends', 'They are not placed on any business date (never moved to the send date). See Data quality for the count.'],
  ] as $key => [$head, $text])
    @if (in_array($key, $empty, true))
      <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status" data-empty-state="{{ $key }}">
        <p class="font-semibold">{{ $head }}</p><p class="mt-0.5 text-xs">{{ $text }}</p>
      </div>
    @endif
  @endforeach

  {{-- KPIs --}}
  @php
    $kpiGroups = ['volume' => 'Volume (selected period)', 'timing' => 'Timing (selected period)', 'quality' => 'Quality'];
    $kpiQuality = array_filter($k, fn ($x) => $x['group'] === 'quality');
  @endphp
  <section aria-labelledby="kpi-volume" class="space-y-2">
    <h2 id="kpi-volume" class="text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ $kpiGroups['volume'] }}</h2>
    <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-5">
      @foreach (array_filter($k, fn ($x) => $x['group'] === 'volume') as $id => $kpi)
        @include('kitchen.analytics._kpi', ['id' => $id, 'kpi' => $kpi, 'display' => $n($kpi['value']), 'sub' => match ($id) {
          'orders' => $n($k['sends']['value']) . ' sends',
          'items' => 'customer-facing lines',
          'completed', 'outstanding' => 'as of now',
          default => null,
        }])
      @endforeach
    </div>
  </section>

  @if ($access['performance'])
    <section aria-labelledby="kpi-timing" class="space-y-2">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="kpi-timing" class="text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ $kpiGroups['timing'] }}</h2>
        <fieldset class="gfs-tabs gfs-tabs-sm" data-analytics-stat-control>
          <legend class="sr-only">Statistic shown for durations</legend>
          @foreach (Q::STATS as $sk => $sl)
            <button type="button" class="gfs-tab" data-stat="{{ $sk }}" aria-pressed="{{ $stat === $sk ? 'true' : 'false' }}">{{ $sl }}</button>
          @endforeach
        </fieldset>
      </div>
      <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-5">
        @foreach (array_filter($k, fn ($x) => $x['group'] === 'timing' && $x['format'] === 'duration') as $id => $kpi)
          @include('kitchen.analytics._kpi', ['id' => $id, 'kpi' => $kpi, 'display' => $dur($kpi[$stat]), 'stats' => array_intersect_key($kpi, Q::STATS),
            'sub' => $n($kpi['n']) . ' measured · ' . $n($kpi['excluded'] + $kpi['outstanding']) . ' not measurable'])
        @endforeach
        @php $q1 = $k['ack_on_time']; @endphp
        @include('kitchen.analytics._kpi', ['id' => 'ack_on_time', 'kpi' => $q1, 'display' => $pct($q1['value']),
          'sub' => $n($q1['numerator']) . ' of ' . $n($q1['denominator']) . ($q1['within_warning'] !== null ? ' · ' . $n($q1['within_warning']) . ' before warning' : '')])
      </div>
      <p class="text-[11px]" style="color:var(--text-muted)">Percentiles use the nearest-rank method on the period's own samples; they are never averaged across days or stations. A time that could not be observed is left out (never counted as zero).
        Acknowledgement thresholds: {{ $vm['thresholds']['history'] ? 'those in force at each station at the time (setting history; defaults ' . $vm['thresholds']['defaults']['warning'] . ' s warning, ' . $vm['thresholds']['defaults']['overdue'] . ' s overdue from the current configuration)' : 'reference target ' . $vm['thresholds']['defaults']['warning'] . ' s / ' . $vm['thresholds']['defaults']['overdue'] . ' s (no setting history available)' }}{{ count($vm['thresholds']['changes']) ? ' · ' . count($vm['thresholds']['changes']) . ' recorded change(s)' : '' }}.</p>
    </section>
  @endif

  <section aria-labelledby="kpi-quality" class="space-y-2">
    <h2 id="kpi-quality" class="text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ $kpiGroups['quality'] }}</h2>
    <div class="grid grid-cols-2 gap-2.5 xl:grid-cols-4">
      @php $cr = $k['completion_rate']; @endphp
      @include('kitchen.analytics._kpi', ['id' => 'completion_rate', 'kpi' => $cr, 'display' => $pct($cr['value']),
        'sub' => $n($cr['numerator']) . ' of ' . $n($cr['denominator']) . ($cr['undetermined'] ? ' · ' . $n($cr['undetermined']) . ' not determinable' : ''),
        'badge' => $vm['window']['provisional'] || $cr['undetermined'] > 0 ? 'Provisional' : null])
      @include('kitchen.analytics._kpi', ['id' => 'recovery', 'kpi' => $k['recovery'], 'display' => $k['recovery']['value'] === null ? 'Unavailable' : $n($k['recovery']['value']),
        'sub' => $k['recovery']['value'] === null ? 'needs Recovery Centre access' : ($vm['scope'] !== null ? 'requests at your stations for the period\'s sends' : 'requests for the period\'s sends')])
      @include('kitchen.analytics._kpi', ['id' => 'cancellations', 'kpi' => $k['cancellations'], 'display' => $n($k['cancellations']['value']),
        'sub' => $pct($k['cancellations']['rate']) . ' of items · ' . $n($k['cancellations']['partly']) . ' partly'])
      @include('kitchen.analytics._kpi', ['id' => 'open_exceptions', 'kpi' => ['metric' => 'L1', 'label' => 'Open exceptions (now)',
        'definition' => 'Exceptions currently open, investigating or confirmed (not merged, not group records), as on the Operations Overview. A current figure, not limited to the selected period.'],
        'display' => $live['L1_open_exceptions'] === null ? 'Unavailable' : $n($live['L1_open_exceptions']),
        'sub' => $live['L1_open_exceptions'] !== null ? 'current, all stations' : (! $links['exceptions'] ? 'needs Exception Centre access' : ($wholeKitchen ? 'whole kitchen only: choose no station' : 'whole-kitchen figure, not in a station view')),
        'href' => $live['L1_open_exceptions'] !== null && $links['exceptions'] ? route('kitchen.exceptions') : null])
    </div>
  </section>

  {{-- Charts --}}
  <div class="grid grid-cols-1 gap-5 xl:grid-cols-2" data-analytics-charts>
    @include('kitchen.analytics._chart', ['id' => 'anHourly', 'heading' => 'Orders by hour',
      'note' => ($query->dayCount() > 1 ? 'All ' . $query->dayCount() . ' days added up, ' : '') . 'distinct orders by WIB send hour, from the first to the last active hour (empty hours kept).'
        . ($vm['hourly']['without_send_time'] ? ' ' . $n($vm['hourly']['without_send_time']) . ' send(s) without a send time are not shown.' : ''),
      'emptyText' => $vm['hourly']['hours'] === [] ? 'No kitchen orders in this period.' : null, 'class' => 'xl:col-span-2'])
    @if ($vm['daily'])
      @include('kitchen.analytics._chart', ['id' => 'anDaily', 'heading' => 'Daily activity', 'note' => 'Distinct orders and kitchen sends per day (' . ($query->basis === W::BUSINESS ? 'business date' : 'send date') . ').'])
      @include('kitchen.analytics._chart', ['id' => 'anCompletion', 'heading' => 'Service completion trend', 'note' => 'Completed sends out of completed plus outstanding, per day, as of now. Days without sends have no rate.'])
    @endif
    @include('kitchen.analytics._chart', ['id' => 'anWorkload', 'heading' => 'Workload by station', 'note' => 'Station requirements (one per station that had to act on an item). Not added up into a customer total.',
      'emptyText' => $vm['stations'] === [] ? 'No station work in this period.' : null])
    @if ($access['performance'])
      @include('kitchen.analytics._chart', ['id' => 'anPrep', 'heading' => 'Preparation performance by station', 'note' => 'Preparation start to fully ready, per station, with the selected statistic.', 'statDriven' => true,
        'emptyText' => collect($vm['stations'])->every(fn ($s) => ($s['prep']['n'] ?? 0) === 0) ? 'No preparation time could be measured in this period.' : null])
      @include('kitchen.analytics._chart', ['id' => 'anJourney', 'heading' => 'Journey stage durations', 'note' => 'Each stage is measured on its own items; stages are not added up into a total.', 'statDriven' => true,
        'emptyText' => collect($vm['journey'])->every(fn ($j) => $j['n'] === 0) ? 'No stage could be measured in this period.' : null])
      @include('kitchen.analytics._chart', ['id' => 'anCollectDist', 'heading' => 'Collection waiting distribution', 'note' => 'Items by time from fully ready at the pass to fully collected (' . $n($vm['collection_distribution']['n']) . ' measured, ' . $n($vm['collection_distribution']['excluded'] + $vm['collection_distribution']['outstanding']) . ' not measurable).',
        'emptyText' => $vm['collection_distribution']['n'] === 0 ? 'No collection wait could be measured in this period.' : null])
    @endif
    @isset($vm['oversight'])
      @include('kitchen.analytics._chart', ['id' => 'anMissing', 'heading' => 'Missing-ticket incidents', 'note' => 'System-detected bills with missing kitchen records, and staff-reported incidents, per day. Separate evidence, never added. Whole kitchen; order and item filters do not apply.'])
      @include('kitchen.analytics._chart', ['id' => 'anExceptions', 'heading' => 'Exception breakdown', 'note' => 'Exceptions first observed in the period, by type (whole kitchen). The tooltip shows how many were active at the end of the period (rebuilt from the status events, when they are verified complete) and how many are active now.',
        'emptyText' => $vm['oversight']['Q14']['total'] === 0 ? 'No exception was first observed in this period.' : null])
    @endisset
    @isset($vm['recovery'])
      @include('kitchen.analytics._chart', ['id' => 'anRecovery', 'heading' => 'Recovery requests by station', 'note' => 'Recovery attempts requested in the period, by the station of the send. A request is not evidence that a printer failed.',
        'emptyText' => $vm['recovery']['A8'] === [] ? 'No recovery was requested in this period.' : null])
    @endisset
    @isset($vm['coverage'])
      @include('kitchen.analytics._chart', ['id' => 'anCoverage', 'heading' => 'Live monitoring coverage', 'note' => 'Share of the elapsed period the portal watched each stream live. A share of time, not of orders: records from unwatched time are read afterwards (Data quality: sends observed late).',
        'emptyText' => $vm['coverage']['Q10']['by_stream'] === [] ? 'No stream was monitored in this period.' : null])
    @endisset
  </div>

  {{-- Management attention: the CURRENT position, separate from the selected period --}}
  <section class="rounded-2xl border-2 border-dashed bg-white p-4 shadow-sm sm:p-5" style="border-color:var(--card-border)" aria-labelledby="attention-head">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
      <h2 id="attention-head" class="flex items-center gap-2 text-sm font-semibold" style="color:var(--text-primary)">
        <span class="rounded-full bg-blue-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-blue-700">Live now</span> Management attention
      </h2>
      <p class="text-[11px]" style="color:var(--text-muted)">Not part of the selected period: sends of yesterday and today, as of {{ $at($live['as_of']) }}. Filters other than stations do not apply.</p>
    </div>
    <div class="mt-3 grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-6">
      @foreach ([
        ['Awaiting acknowledgement', $live['L4_awaiting_acknowledgement']['requirements'], $n($live['L4_awaiting_acknowledgement']['orders']) . ' orders · ' . $n($live['L4_awaiting_acknowledgement']['warning']) . ' warning · ' . $n($live['L4_awaiting_acknowledgement']['overdue']) . ' overdue', 'L4'],
        ['Ready, awaiting collection', $live['L5_ready_awaiting_collection']['items'], $n($live['L5_ready_awaiting_collection']['orders']) . ' orders · oldest ' . $at($live['L5_ready_awaiting_collection']['oldest_ready_at']), 'L5'],
        ['Collected, awaiting service', $live['L6_collected_awaiting_service']['items'], $n($live['L6_collected_awaiting_service']['orders']) . ' orders · oldest ' . $at($live['L6_collected_awaiting_service']['oldest_collected_at']), 'L6'],
        ['Outstanding orders', $live['L7_longest_outstanding']['count'], 'sends not fully served', 'L7'],
        ['Unresolved incidents', $live['L2_unresolved_incidents']['count'] ?? null, $live['L2_unresolved_incidents'] === null ? 'not available in this view' : 'staff-reported, active', 'L2'],
        ['Recovery outcome unknown', $live['L3_recovery_outcome_unknown']['count'] ?? null, $live['L3_recovery_outcome_unknown'] === null ? 'needs Recovery Centre access' : 'whether the copy arrived is not known', 'L3'],
      ] as [$al, $av, $as, $aid])
        <div class="rounded-xl border px-3 py-2.5" style="border-color:var(--card-border)" data-live="{{ $aid }}">
          <div class="text-[11px] font-medium" style="color:var(--text-muted)">{{ $al }}</div>
          <div class="mt-0.5 text-lg font-semibold tabular-nums" style="color:var(--text-primary)">{{ $av === null ? 'Unavailable' : $n($av) }}</div>
          <div class="text-[11px]" style="color:var(--text-muted)">{{ $as }}</div>
        </div>
      @endforeach
    </div>
    @php $earlier = $live['earlier']; @endphp
    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl px-3 py-2 text-xs {{ $earlier['requirements'] > 0 ? 'bg-amber-50 text-amber-900' : '' }}" style="{{ $earlier['requirements'] > 0 ? '' : 'color:var(--text-secondary)' }}" data-live="L8">
      <span>
        <strong class="tabular-nums">{{ $n($earlier['requirements']) }}</strong> station requirement(s) sent before yesterday are still not acknowledged{{ $earlier['requirements'] > 0 ? ' (' . $n($earlier['sends']) . ' sends, oldest ' . $at($earlier['oldest_eligible_at']) . ')' : '' }}.
        Older unresolved work is never cleared by the date boundary.
      </span>
      <a class="font-medium text-green-700 hover:underline" href="{{ route('kitchen.analytics.earlier', array_filter(['stations' => $query->stations ?: null])) }}">Earlier unresolved work</a>
    </div>

    <div class="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-2">
      <div class="min-w-0">
        <h3 class="text-xs font-semibold" style="color:var(--text-primary)">Longest outstanding orders</h3>
        @if ($live['L7_longest_outstanding']['oldest'] === [])
          <p class="mt-1 text-xs" style="color:var(--text-muted)">No outstanding order in your scope.</p>
        @else
          <div class="mt-1 overflow-x-auto">
            <table class="w-full text-left text-xs" style="color:var(--text-secondary)">
              <thead><tr style="color:var(--text-muted)"><th class="py-1 pr-2 font-medium">Order</th><th class="py-1 pr-2 font-medium">Table</th><th class="py-1 pr-2 font-medium">Waiting</th><th class="py-1 font-medium">Stage</th></tr></thead>
              <tbody>
                @foreach ($live['L7_longest_outstanding']['oldest'] as $o)
                  <tr class="border-t" style="border-color:var(--card-border)">
                    <td class="py-1.5 pr-2 tabular-nums">
                      @if ($links['investigation'] && $o['quinos_sales_id'])<a class="font-medium text-green-700 hover:underline" href="{{ route('kitchen.investigation.show', $o['quinos_sales_id']) }}">{{ $o['order_no'] ?: 'Bill ' . $o['quinos_sales_id'] }}</a>
                      @else{{ $o['order_no'] ?: 'Bill ' . $o['quinos_sales_id'] }}@endif
                    </td>
                    <td class="py-1.5 pr-2">{{ $o['table'] ?: '—' }}</td>
                    <td class="py-1.5 pr-2 tabular-nums">{{ $age($o['age_seconds']) }}</td>
                    <td class="py-1.5">{{ $o['stage'] }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        @endif
      </div>
      <div class="min-w-0 space-y-4">
        @if ($live['L2_unresolved_incidents'] !== null)
          <div>
            <h3 class="text-xs font-semibold" style="color:var(--text-primary)">Unresolved incidents</h3>
            @forelse ($live['L2_unresolved_incidents']['oldest'] as $e)
              <div class="mt-1 flex flex-wrap items-baseline justify-between gap-2 text-xs" style="color:var(--text-secondary)">
                <a class="font-medium text-green-700 hover:underline" href="{{ route('kitchen.exceptions.show', $e['id']) }}">{{ $e['reference'] ?: 'Incident ' . $e['id'] }}</a>
                <span>{{ str_replace('_', ' ', (string) $e['category']) }} · reported {{ $at($e['reported_at']) }}</span>
              </div>
            @empty
              <p class="mt-1 text-xs" style="color:var(--text-muted)">None.</p>
            @endforelse
          </div>
        @endif
        @if ($live['L3_recovery_outcome_unknown'] !== null)
          <div>
            <h3 class="text-xs font-semibold" style="color:var(--text-primary)">Recovery attempts with unknown outcome</h3>
            @forelse ($live['L3_recovery_outcome_unknown']['oldest'] as $r)
              <div class="mt-1 flex flex-wrap items-baseline justify-between gap-2 text-xs" style="color:var(--text-secondary)">
                <a class="font-medium text-green-700 hover:underline" href="{{ route('kitchen.recovery.attempt', $r['id']) }}">{{ $r['reference'] }}</a>
                <span>{{ $stationName($r['station_key']) }} · requested {{ $at($r['requested_at']) }}</span>
              </div>
            @empty
              <p class="mt-1 text-xs" style="color:var(--text-muted)">None.</p>
            @endforelse
          </div>
        @endif
        <div>
          <h3 class="text-xs font-semibold" style="color:var(--text-primary)">Monitoring</h3>
          <p class="mt-1 flex items-center gap-2 text-xs" style="color:var(--text-secondary)">
            <span class="h-2.5 w-2.5 rounded-full {{ $tone[$vm['collector']['state']] ?? 'bg-gray-400' }}" aria-hidden="true"></span>
            {{ $vm['collector']['label'] }}@if ($access['coverage']) · last successful collection {{ $at($vm['collector']['last_success_at']) }}@endif
          </p>
          <p class="mt-0.5 text-[11px]" style="color:var(--text-muted)" data-coverage-state="{{ $vm['coverage_state'] }}">Live coverage in the selected period: {{ ['complete' => 'complete', 'incomplete' => 'incomplete (interrupted)', 'none' => 'none', 'not_started' => 'not started yet'][$vm['coverage_state']] }}</p>
          @isset($vm['coverage'])
            @php $gaps = collect($vm['coverage']['Q10b'])->flatMap(fn ($g, $s) => collect($g)->map(fn ($x) => $x + ['stream' => $s]))->sortByDesc('seconds')->take(5); @endphp
            @foreach ($gaps as $g)
              <p class="mt-0.5 text-[11px]" style="color:var(--text-muted)">Interruption: {{ $streamLabel[$g['stream']] ?? $g['stream'] }} {{ $at($g['from']) }} – {{ $at($g['to']) }} ({{ $age($g['seconds']) }})</p>
            @endforeach
          @endisset
        </div>
      </div>
    </div>
  </section>

  {{-- Data quality --}}
  <x-kitchen.section title="Data quality" hint="What the evidence for this period can and cannot support.">
    <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-xs sm:grid-cols-2 xl:grid-cols-3" style="color:var(--text-secondary)">
      @php
        $rows = [
          ['Collector', $vm['collector']['label'] . ($access['coverage'] ? ' · last successful collection ' . $at($vm['collector']['last_success_at']) : '')],
          ['Live monitoring coverage', ['complete' => 'Complete', 'incomplete' => 'Incomplete: live monitoring was interrupted', 'none' => 'None: not watched live', 'not_started' => 'Not started yet'][$dq['coverage_state']]
            . (($vm['coverage']['Q10']['by_stream']['kitchen_lines']['rate'] ?? null) !== null ? ' · kitchen lines watched live ' . round($vm['coverage']['Q10']['by_stream']['kitchen_lines']['rate'] * 100, 1) . '% of the period (a share of time, not of orders)' : '')],
          ['Kitchen data collected', $n($vm['figures']['volume']['V2_sends']) . ' send(s) in the period, ' . $n($dq['sends_observed_late']) . ' of them read from Quinos afterwards (not watched live)'],
          ['Missing timestamps', $n($dq['missing_timestamps']) . ' (left out of durations, never zero)'],
          ['Period', $periodLabel . ' · ' . $vm['window']['day_definition']],
          ['Period status', $dq['provisional'] ? 'Open: includes today, figures still changing' : 'Closed'],
          ['Sends not determinable', $n($dq['undetermined_sends']) . ' (no recorded workflow, or items outside your stations)'],
          ['Sends without customer items', $n($dq['sends_without_items'])],
          ['Items partly outside your stations', $n($dq['partly_visible_items'])],
          ['Sends observed late', $n($dq['sends_observed_late']) . ' (read after the collector resumed; collected, not missing)'],
        ];
        if ($dq['unassigned_work_items'] !== null) { $rows[] = ['Unassigned station records', $n($dq['unassigned_work_items'])]; }
        if ($dq['sends_without_send_time'] !== null) { $rows[] = ['Sends without a send time', $n($dq['sends_without_send_time'])]; }
        if ($dq['sends_without_business_date'] !== null) { $rows[] = ['Sends without a business date', $n($dq['sends_without_business_date']) . ' (not placed on any date)']; }
        $rows[] = ['Excluded historical records', $n($dq['excluded_historical']) . ' pending requirement(s) outside monitoring coverage, never alerted'];
        if ($dq['interruptions'] !== null) {
          $perStream = collect($vm['coverage']['Q10b'] ?? [])->map(fn ($g) => array_sum(array_column($g, 'seconds')))->filter();
          $rows[] = ['Live monitoring interruptions', $n($dq['interruptions']['count']) . ' across ' . $perStream->count() . ' stream(s)'
            . ($perStream->isNotEmpty() ? ', up to ' . $age($perStream->max()) . ' per stream (time not watched live, not missing records)' : '')];
        }
        foreach ($dq['timing'] as $t => $tm) {
          $rows[] = ["Timing {$t}: valid / missing", $n($tm['n']) . ' / ' . $n($tm['excluded'] + $tm['outstanding'])
            . (isset($tm['excluded_by_reason']) && $tm['excluded_by_reason'] !== [] ? ' (' . collect($tm['excluded_by_reason'])->map(fn ($c, $r) => str_replace('_', ' ', $r) . ' ' . $c)->implode(', ') . ')' : '')];
        }
        if ($dq['checks'] !== null) {
          $rows[] = ['Reconciliation checks (R1 / R2 / R3)', implode(' / ', array_map($n, array_values($dq['checks'])))];
          $rows[] = ['High-confidence matching (Q11)', $pct($dq['matching']['rate']) . ' of ' . $n($dq['matching']['denominator']) . ' items'];
        }
      @endphp
      @foreach ($rows as [$dt, $dd])
        <div class="min-w-0"><dt class="font-medium" style="color:var(--text-muted)">{{ $dt }}</dt><dd class="break-words">{{ $dd }}</dd></div>
      @endforeach
    </dl>
    @unless ($access['performance'])
      <p class="mt-3 text-[11px]" style="color:var(--text-muted)">Timing figures need the analytics performance permission.</p>
    @endunless
  </x-kitchen.section>

  <script type="application/json" id="kitchen-analytics-data">@json($payload)</script>
  @endif
</div>
@endsection

@if ($query->valid())
@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
@endpush
@endif
