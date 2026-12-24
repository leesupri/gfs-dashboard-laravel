@extends('layouts.app')

{{-- One Kitchen Report (Phase 6C.3, docs/kitchen-operations/phase6c3-implementation.md). Every figure comes from
     KitchenMetrics through KitchenReports; a section the viewer may not see is not built, so its data never reaches the
     page. Unavailable values read "Not available", never zero. --}}
@php
  use App\Services\Kitchen\Analytics\AnalyticsQuery as Q;
  use App\Services\Kitchen\Analytics\AnalyticsWindow as W;
  use App\Services\Kitchen\Reports\ReportRequest as R;
  use Illuminate\Support\Carbon;

  $query = $req->query;
  $f = $req->filters;
  $periodLabel = Carbon::parse($query->from)->format('d M Y') . ($query->from === $query->to ? '' : ' – ' . Carbon::parse($query->to)->format('d M Y'));
  $selfUrl = route('kitchen.reports.show', [$report] + $req->toQuery());
  $field = 'w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm transition focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100';
  $label = 'mb-1 block text-xs font-semibold uppercase tracking-wider';
  $stationName = fn ($id) => $stationOptions[$id] ?? ($id === 0 ? 'Unassigned' : "Station {$id}");
  $dur = function ($s) {
      $s = (int) round($s);
      if ($s < 60) { return $s . ' s'; }
      if ($s < 3600) { return intdiv($s, 60) . ' min ' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT) . ' s'; }
      return intdiv($s, 3600) . ' h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . ' min';
  };
  $show = fn ($c) => $c['value'] === null ? null : match ($c['format']) {
      'pct' => rtrim(rtrim(number_format($c['value'] * 100, 1), '0'), '.') . '%',
      'dur' => $dur($c['value']),
      default => number_format((int) $c['value']),
  };
  $filterLabels = ['bill' => 'Bill', 'invoice' => 'Invoice', 'order' => 'Order', 'table' => 'Table', 'item' => 'Item', 'printer' => 'Printer', 'terminal' => 'POS terminal',
    'time_from' => 'From', 'time_to' => 'To', 'exception' => 'Exception', 'confidence' => 'Evidence confidence', 'coverage' => 'Monitoring'];
  $filterValue = fn ($k, $v) => match ($k) { 'printer' => $printers[$v] ?? "#{$v}", 'confidence' => R::CONFIDENCE[$v] ?? $v, 'coverage' => R::COVERAGE[$v] ?? $v, default => $v };
  $investigating = $f !== [];
  // The Kitchen Analytics item filters are kept as they are (set on the dashboard).
  $carried = array_intersect_key($query->toQuery(), array_flip(['stat', 'order_types', 'service_modes', 'departments', 'categories']));
  $cardTone = ['warn' => 'ring-1 ring-amber-200', 'bad' => 'ring-1 ring-red-200', 'ok' => ''];
@endphp

@section('content')
<div x-data="{ filtersOpen: {{ ! $req->valid() || $investigating ? 'true' : 'false' }}, preset: @js($query->preset) }" class="space-y-5" id="kitchen-report" data-report="{{ $report }}">

  <x-kitchen.page-head :title="$title" icon="list" :subtitle="$summary" :back="route('kitchen.reports')" back-label="Kitchen Reports">
    @if ($canExport && $vm)
      {{-- Phase 6C.4: every matching row you may see, as an Excel workbook (authorised again on the request). --}}
      <a href="{{ route('kitchen.reports.export', [$report] + $req->toQuery()) }}" data-export
        class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)" title="Excel workbook of this selection: every matching row you may see, with its summary, data quality and definitions">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v11m0 0l-4-4m4 4l4-4M5 19h14"/></svg>
        Export XLSX
      </a>
    @endif
    <a href="{{ $selfUrl }}" @click="loading = true"
      class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h5M20 20v-5h-5M5.6 15a7 7 0 0011.8 2.4M18.4 9A7 7 0 006.6 6.6"/></svg>
      Refresh
    </a>
    <button type="button" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen.toString()" aria-controls="report-filters"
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
    @foreach ($f as $k => $v)<span>{{ $filterLabels[$k] ?? $k }}: <strong>{{ $filterValue($k, $v) }}</strong></span>@endforeach
    @if ($vm && $vm['window']['provisional'])
      <span class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 ring-1 ring-amber-200" title="The period includes the current day: figures change as orders are completed.">Provisional: period still open</span>
    @endif
    @if ($calc)
      <span class="ml-auto tabular-nums" style="color:var(--text-muted)" data-calc>Calculated {{ Carbon::parse($calc['calculated_at'], config('app.timezone'))->setTimezone(W::TIMEZONE)->format('d M H:i') }} in {{ number_format($calc['calculation_ms']) }} ms · {{ $calc['queries'] }} queries</span>
    @endif
  </div>

  {{-- Filters: the period and stations (shared with Kitchen Analytics) and the investigation filters --}}
  <div id="report-filters" x-show="filtersOpen" x-cloak
    x-transition:enter="transition ease-gfs duration-200" x-transition:enter-start="opacity-0 -translate-y-2" x-transition:enter-end="opacity-100 translate-y-0">
    <form method="GET" action="{{ route('kitchen.reports.show', $report) }}" class="gfs-card p-4 sm:p-5">
      @foreach ($carried as $k => $v)
        @foreach ((array) $v as $one)<input type="hidden" name="{{ is_array($v) ? $k . '[]' : $k }}" value="{{ $one }}">@endforeach
      @endforeach
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div>
          <label for="rp-preset" class="{{ $label }}" style="color:var(--text-muted)">Period</label>
          <select id="rp-preset" name="preset" x-model="preset" class="{{ $field }}">
            @foreach (Q::PRESETS as $k => $v)<option value="{{ $k }}" @selected($query->preset === $k)>{{ $v }}</option>@endforeach
          </select>
        </div>
        <div x-show="preset === 'custom'" x-cloak>
          <label for="rp-from" class="{{ $label }}" style="color:var(--text-muted)">From</label>
          <input id="rp-from" type="date" name="from" value="{{ $query->from }}" max="{{ now(W::TIMEZONE)->format('Y-m-d') }}" class="{{ $field }}" :disabled="preset !== 'custom'">
        </div>
        <div x-show="preset === 'custom'" x-cloak>
          <label for="rp-to" class="{{ $label }}" style="color:var(--text-muted)">To</label>
          <input id="rp-to" type="date" name="to" value="{{ $query->to }}" max="{{ now(W::TIMEZONE)->format('Y-m-d') }}" class="{{ $field }}" :disabled="preset !== 'custom'">
          <p class="mt-1 text-[11px]" style="color:var(--text-muted)">At most {{ Q::MAX_DAYS }} days (Asia/Jakarta dates).</p>
        </div>
        <fieldset>
          <legend class="{{ $label }}" style="color:var(--text-muted)">Date basis</legend>
          <div class="space-y-1.5 text-sm" style="color:var(--text-secondary)">
            <label class="flex items-start gap-2"><input type="radio" name="basis" value="{{ W::COHORT }}" @checked($query->basis === W::COHORT) class="mt-0.5 border-gray-300 text-green-600 focus:ring-green-500">
              <span>Kitchen send time</span></label>
            <label class="flex items-start gap-2 {{ $businessAvailable ? '' : 'opacity-60' }}"><input type="radio" name="basis" value="{{ W::BUSINESS }}" @checked($query->basis === W::BUSINESS) @disabled(! $businessAvailable) class="mt-0.5 border-gray-300 text-green-600 focus:ring-green-500">
              <span>Quinos business date <span class="block text-[11px]" style="color:var(--text-muted)">{{ $businessAvailable ? 'Sends without one are disclosed, never moved.' : 'Not recorded in this database.' }}</span></span></label>
          </div>
        </fieldset>
        <fieldset class="min-w-0">
          <legend class="{{ $label }}" style="color:var(--text-muted)">Stations</legend>
          @if ($stationOptions === [])
            <p class="text-xs" style="color:var(--text-muted)">No station is assigned to you.</p>
          @else
            <div class="max-h-36 space-y-1 overflow-y-auto pr-1 text-sm" style="color:var(--text-secondary)">
              @foreach ($stationOptions as $value => $text)
                <label class="flex min-w-0 items-center gap-2"><input type="checkbox" name="stations[]" value="{{ $value }}" @checked(in_array((int) $value, $query->stations, true)) class="rounded border-gray-300 text-green-600 focus:ring-green-500"><span class="truncate" title="{{ $text }}">{{ $text }}</span></label>
              @endforeach
            </div>
          @endif
          <p class="mt-1 text-[11px]" style="color:var(--text-muted)">{{ $wholeKitchen ? 'None selected: all stations.' : 'None selected: all your stations.' }}</p>
        </fieldset>
      </div>

      <fieldset class="mt-4 border-t pt-4" style="border-color:var(--card-border)">
        <legend class="sr-only">Investigation filters</legend>
        <p class="{{ $label }}" style="color:var(--text-muted)">Investigate</p>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 min-[1920px]:grid-cols-6">
          @if ($details)
            @foreach (['bill' => ['Bill ID', 'numeric'], 'invoice' => ['Invoice number', 'numeric'], 'order' => ['Order number', 'text'], 'table' => ['Table', 'text']] as $k => [$l, $mode])
              <div><label for="rp-{{ $k }}" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">{{ $l }}</label>
                <input id="rp-{{ $k }}" name="{{ $k }}" value="{{ $f[$k] ?? '' }}" inputmode="{{ $mode }}" autocomplete="off" class="{{ $field }}"></div>
            @endforeach
          @endif
          <div><label for="rp-item" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">Item</label>
            <input id="rp-item" name="item" value="{{ $f['item'] ?? '' }}" autocomplete="off" placeholder="Part of the item name" class="{{ $field }}"></div>
          <div><label for="rp-printer" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">Printer</label>
            <select id="rp-printer" name="printer" class="{{ $field }}"><option value="">Any printer</option>
              @foreach ($printers as $id => $name)<option value="{{ $id }}" @selected(($f['printer'] ?? null) === $id)>{{ $name }}</option>@endforeach
            </select></div>
          <div><label for="rp-terminal" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">POS terminal</label>
            <input id="rp-terminal" name="terminal" value="{{ $f['terminal'] ?? '' }}" autocomplete="off" class="{{ $field }}"></div>
          <div class="grid grid-cols-2 gap-2">
            <div><label for="rp-tf" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">From (WIB)</label>
              <input id="rp-tf" type="time" name="time_from" value="{{ $f['time_from'] ?? '' }}" class="{{ $field }}"></div>
            <div><label for="rp-tt" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">To (WIB)</label>
              <input id="rp-tt" type="time" name="time_to" value="{{ $f['time_to'] ?? '' }}" class="{{ $field }}"></div>
          </div>
          @if ($exceptionsFilter)
            <div><label for="rp-exception" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">Exception reference</label>
              <input id="rp-exception" name="exception" value="{{ $f['exception'] ?? '' }}" autocomplete="off" class="{{ $field }}"></div>
          @endif
          <div><label for="rp-confidence" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">Evidence confidence</label>
            <select id="rp-confidence" name="confidence" class="{{ $field }}"><option value="">Any</option>
              @foreach (R::CONFIDENCE as $k => $l)<option value="{{ $k }}" @selected(($f['confidence'] ?? null) === $k)>{{ $l }}</option>@endforeach
            </select></div>
          <div><label for="rp-coverage" class="mb-1 block text-xs font-medium" style="color:var(--text-secondary)">Monitoring coverage</label>
            <select id="rp-coverage" name="coverage" class="{{ $field }}"><option value="">Live and historical</option>
              @foreach (R::COVERAGE as $k => $l)<option value="{{ $k }}" @selected(($f['coverage'] ?? null) === $k)>{{ $l }}</option>@endforeach
            </select></div>
        </div>
        @unless ($details)
          <p class="mt-2 text-[11px]" style="color:var(--text-muted)">Bill, invoice, order and table filters need restricted report details (kitchen.analytics.details).</p>
        @endunless
      </fieldset>

      <div class="mt-4 flex flex-wrap items-center justify-end gap-2 border-t pt-4" style="border-color:var(--card-border)">
        <a href="{{ route('kitchen.reports.show', [$report] + $query->toQuery()) }}" @click="loading = true"
          class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="color:var(--text-secondary)">Clear investigation</a>
        <button type="submit" @click="loading = true" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-green-700 active:scale-95">Apply</button>
      </div>
    </form>
  </div>

  @if ($req->ignored !== [])
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900" role="status" data-ignored>
      Not applied (needs a permission you do not have): {{ implode(', ', array_map(fn ($k) => $filterLabels[$k] ?? $k, $req->ignored)) }}.
    </div>
  @endif

  @if (! $req->valid())
    <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
      <p class="font-semibold">Nothing was calculated: the selection needs a change.</p>
      <ul class="mt-1 list-disc pl-5">@foreach ($req->errors as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
  @else
    {{-- Summary cards --}}
    @if ($vm['cards'] !== [])
      <section aria-label="Summary" class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-4 min-[1920px]:grid-cols-6">
        @foreach ($vm['cards'] as $c)
          @php $value = $show($c); @endphp
          <div class="gfs-card flex min-w-0 flex-col gap-1 p-3.5 {{ $cardTone[$c['tone'] ?? 'ok'] ?? '' }}" data-card="{{ $c['id'] }}">
            <div class="flex items-start justify-between gap-2">
              <span class="min-w-0 text-[11px] font-medium leading-snug" style="color:var(--text-muted)">{{ $c['label'] }}</span>
              <span class="shrink-0 font-mono text-[10px]" style="color:var(--text-muted)">{{ $c['id'] }}</span>
            </div>
            @if ($value === null)
              <div class="text-base font-semibold leading-tight" style="color:var(--text-muted)" data-card-value="unavailable">Not available</div>
            @else
              <div class="break-words text-xl font-semibold leading-tight tabular-nums" style="color:var(--text-primary)" data-card-value>{{ $value }}</div>
            @endif
            @if (! empty($c['sub']))<div class="text-[11px] leading-snug" style="color:var(--text-muted)">{{ $c['sub'] }}</div>@endif
          </div>
        @endforeach
      </section>
    @endif

    {{-- Tables: the main one first (server-side sort and pages), then the breakdowns --}}
    <div class="grid grid-cols-1 gap-4 min-[2400px]:grid-cols-2">
      @foreach ($vm['tables'] as $t)
        <div class="min-w-0 {{ ! empty($t['main']) ? 'min-[2400px]:col-span-2' : '' }}">
          @include('kitchen.reports._table', ['t' => $t])
          @if (! empty($t['main']) && ($t['pages'] ?? 1) >= 1 && $t['rows'] !== [])
            <form method="GET" action="{{ route('kitchen.reports.show', $report) }}#table-{{ $t['id'] }}" class="mt-2 flex items-center justify-end gap-2 text-xs" style="color:var(--text-muted)">
              @foreach ($req->toQuery(true, ['per_page' => null, 'page' => null]) as $k => $v)
                @foreach ((array) $v as $one)<input type="hidden" name="{{ is_array($v) ? $k . '[]' : $k }}" value="{{ $one }}">@endforeach
              @endforeach
              <label for="rp-per-{{ $t['id'] }}">Rows per page</label>
              <select id="rp-per-{{ $t['id'] }}" name="per_page" onchange="this.form.submit()" class="rounded-lg border border-gray-200 bg-white px-2 py-1 text-xs">
                @foreach (R::PER_PAGE as $p)<option value="{{ $p }}" @selected($req->perPage === $p)>{{ $p }}</option>@endforeach
              </select>
              <noscript><button type="submit" class="rounded-lg border border-gray-200 px-2 py-1">Apply</button></noscript>
            </form>
          @endif
        </div>
      @endforeach
    </div>

    @if ($vm['hidden'] !== [])
      <div class="rounded-2xl border px-4 py-3 text-xs" style="border-color:var(--card-border); color:var(--text-muted)" data-hidden-sections>
        <p class="font-semibold" style="color:var(--text-secondary)">Not shown with your permissions</p>
        <ul class="mt-1 list-disc pl-5">@foreach ($vm['hidden'] as $h)<li>{{ $h }}</li>@endforeach</ul>
      </div>
    @endif

    <x-kitchen.section title="How to read this report" id="report-notes">
      <ul class="list-disc space-y-1 pl-5 text-xs" style="color:var(--text-secondary)">
        @foreach (array_unique($vm['notes']) as $n)<li>{{ $n }}</li>@endforeach
        <li>Unavailable values read “Not available”: a timing without trustworthy evidence is excluded, never counted as zero.</li>
        <li>Figures are calculated by the Kitchen Analytics service from the portal's records ({{ $vm['window']['day_definition'] }}). This page does not query Quinos.</li>
      </ul>
    </x-kitchen.section>
  @endif
</div>
@endsection
