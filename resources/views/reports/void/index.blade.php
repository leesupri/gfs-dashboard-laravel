@extends('layouts.app')

{{-- Shared page for the five void reports (VoidReportController). --}}
@section('content')
@php
  $route   = $report['route'];
  $fmt     = function ($v, $f) {
      return match ($f) {
          'money'    => number_format((float) $v, 0, ',', '.'),
          'qty'      => rtrim(rtrim(number_format((float) $v, 2, '.', ','), '0'), '.'),
          'datetime' => $v ? \Carbon\Carbon::parse($v)->format('d M H:i') : '—',
          default    => ($v === null || $v === '') ? '—' : $v,
      };
  };
  $isNum   = fn ($c) => in_array($c[2] ?? null, ['money', 'qty'], true);
  $keep    = array_filter(['start' => $filters['start'], 'end' => $filters['end'], 'q' => $filters['q'] ?: null]);
  $openAll = $report['count'] <= 150;
  $hasFilters = request()->hasAny(['start', 'end', 'q', 'group']);
@endphp

<div x-data="{ filtersOpen: {{ $hasFilters ? 'true' : 'false' }}, all: {{ $openAll ? 'true' : 'false' }} }" class="space-y-6">

  {{-- Header --}}
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div class="min-w-0">
      <h1 class="text-2xl font-bold" style="color:var(--text-primary)">{{ $report['title'] }}</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">
        {{ \Carbon\Carbon::parse($filters['start'])->format('d M Y') }}@if($filters['start'] !== $filters['end']) — {{ \Carbon\Carbon::parse($filters['end'])->format('d M Y') }}@endif
        · {{ $report['description'] }}
      </p>
    </div>
    <div class="flex items-center gap-2">
      <a href="{{ route($route, array_merge(request()->query(), ['export' => 'csv'])) }}"
         class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50"
         style="color:var(--text-primary)">
        <svg class="h-4 w-4 text-green-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
        </svg>
        Export Excel
      </a>
      <x-email-report-button :report="$report['emailKey']" />
      <button type="button" @click="filtersOpen = !filtersOpen"
        class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-medium text-white transition active:scale-95"
        :class="filtersOpen ? 'bg-green-700' : 'bg-green-600 hover:bg-green-700'">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2a1 1 0 01-.293.707L13 13.414V19a1 1 0 01-.553.894l-4 2A1 1 0 017 21v-7.586L3.293 6.707A1 1 0 013 6V4z"/>
        </svg>
        <span x-text="filtersOpen ? 'Hide Filters' : 'Filters'"></span>
      </button>
    </div>
  </div>

  {{-- Tabs: the other void reports, keeping the dates --}}
  <nav class="flex gap-1 overflow-x-auto rounded-xl border border-gray-200 bg-white p-1" aria-label="Void reports">
    @foreach($tabs as $tabRoute => [$tabLabel])
      @if($currentStaffUser?->hasAccess($tabRoute))
        <a href="{{ route($tabRoute, array_intersect_key($keep, ['start' => 1, 'end' => 1])) }}"
           @class([
             'whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium transition',
             'bg-green-600 text-white' => $tabRoute === $route,
             'hover:bg-gray-50' => $tabRoute !== $route,
           ])
           @if($tabRoute !== $route) style="color:var(--text-secondary)" @endif
           @if($tabRoute === $route) aria-current="page" @endif>{{ $tabLabel }}</a>
      @endif
    @endforeach
  </nav>

  {{-- Filters --}}
  <div x-show="filtersOpen" x-cloak
    x-transition:enter="transition ease-out duration-200"
    x-transition:enter-start="opacity-0 -translate-y-2"
    x-transition:enter-end="opacity-100 translate-y-0">
    <form method="GET" action="{{ route($route) }}" class="gfs-card p-5">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <label class="block">
          <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">From</span>
          <input type="date" name="start" value="{{ $filters['start'] }}"
            class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100">
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">To</span>
          <input type="date" name="end" value="{{ $filters['end'] }}"
            class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100">
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Group by</span>
          <select name="group" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100">
            @foreach($report['groupBy'] as $gk => $gl)
              <option value="{{ $gk }}" @selected($report['group'] === $gk)>{{ $gl }}</option>
            @endforeach
          </select>
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Search</span>
          <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Item, staff, reason, bill…"
            class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100">
        </label>
      </div>
      <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-4">
        <div class="flex flex-wrap gap-2">
          <span class="text-xs font-medium" style="color:var(--text-muted)">Quick:</span>
          @foreach([
            ['Today',      now()->toDateString(),                            now()->toDateString()],
            ['Yesterday',  now()->subDay()->toDateString(),                  now()->subDay()->toDateString()],
            ['This Month', now()->startOfMonth()->toDateString(),            now()->toDateString()],
            ['Last Month', now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
          ] as [$ql, $qs, $qe])
            <a href="{{ route($route, ['start' => $qs, 'end' => $qe, 'group' => $report['group']]) }}"
              class="rounded-lg border border-gray-200 px-3 py-1 text-xs font-medium transition hover:border-green-400 hover:text-green-600"
              style="color:var(--text-secondary)">{{ $ql }}</a>
          @endforeach
        </div>
        <div class="flex items-center gap-2">
          <a href="{{ route($route) }}" class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50"
            style="color:var(--text-secondary)">Clear</a>
          <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-green-700 active:scale-95">Apply</button>
        </div>
      </div>
    </form>
  </div>

  {{-- KPIs --}}
  <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
    @foreach($report['kpis'] as $i => [$kl, $kv, $kf])
      <div class="gfs-card p-4" @if($i === 0) style="background:var(--sidebar-bg)" @endif>
        <p class="text-[11px] font-semibold uppercase tracking-wider" style="color:{{ $i === 0 ? 'rgba(255,255,255,0.6)' : 'var(--text-muted)' }}">{{ $kl }}</p>
        <p class="mt-1 text-2xl font-bold tabular-nums {{ $i === 0 ? 'text-white' : ($kf === 'money' ? 'text-red-500' : '') }}"
           @if($i !== 0 && $kf !== 'money') style="color:var(--text-primary)" @endif>{{ $fmt($kv, $kf) }}</p>
      </div>
    @endforeach
  </div>

  {{-- Groups --}}
  <div class="gfs-card overflow-hidden">
    <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-5 py-3">
      <p class="text-sm" style="color:var(--text-secondary)">
        {{ number_format($report['count']) }} row(s)
        @if($report['group'] !== 'none') in {{ $report['groups']->count() }} group(s) by {{ strtolower($report['groupBy'][$report['group']]) }}@endif
        @if($filters['q']) · matching “{{ $filters['q'] }}”@endif
      </p>
      @if($report['group'] !== 'none' && $report['groups']->count() > 1)
        <button type="button" class="text-xs font-medium hover:text-green-600" style="color:var(--text-secondary)"
          @click="all = !all; $root.querySelectorAll('details[data-group]').forEach(d => d.open = all)"
          x-text="all ? 'Collapse all' : 'Expand all'">{{ $openAll ? 'Collapse all' : 'Expand all' }}</button>
      @endif
    </div>

    @forelse($report['groups'] as $g)
      <details data-group class="group border-b border-gray-100 last:border-b-0" @if($openAll || $report['group'] === 'none') open @endif>
        @if($report['group'] !== 'none')
          <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-3 hover:bg-gray-50/60">
            <span class="flex min-w-0 items-center gap-2">
              <svg class="h-3.5 w-3.5 shrink-0 transition group-open:rotate-90" style="color:var(--text-muted)" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
              <span class="min-w-0">
                <span class="text-sm font-semibold" style="color:var(--text-primary)">{{ $g['title'] }}</span>
                <span class="text-xs" style="color:var(--text-muted)">· {{ $g['rows']->count() }}</span>
                @if($g['meta'])<span class="block truncate text-xs" style="color:var(--text-muted)">{{ $g['meta'] }}</span>@endif
              </span>
            </span>
            <span class="flex shrink-0 gap-4 text-sm font-semibold tabular-nums">
              @foreach($report['columns'] as $c)
                @if(array_key_exists($c[0], $g['totals']))
                  <span class="{{ ($c[2] ?? '') === 'money' ? 'text-red-500' : '' }}" @if(($c[2] ?? '') !== 'money') style="color:var(--text-secondary)" @endif>{{ $fmt($g['totals'][$c[0]], $c[2] ?? null) }}</span>
                @endif
              @endforeach
            </span>
          </summary>
        @endif
        <div class="overflow-x-auto {{ $report['group'] !== 'none' ? 'px-5 pb-3' : '' }}">
          <table class="w-full text-xs">
            <thead>
              <tr class="text-left text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">
                @foreach($report['columns'] as $c)
                  <th class="py-1.5 pr-3 {{ $report['group'] === 'none' && $loop->first ? 'pl-5' : '' }} {{ $isNum($c) ? 'text-right' : '' }}">{{ $c[1] }}</th>
                @endforeach
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-50">
              @foreach($g['rows'] as $r)
                <tr class="hover:bg-gray-50/60">
                  @foreach($report['columns'] as $c)
                    <td class="py-1.5 pr-3 {{ $report['group'] === 'none' && $loop->first ? 'pl-5' : '' }} {{ $isNum($c) ? 'text-right tabular-nums' : '' }}"
                        style="color:var({{ $loop->index === 0 || $isNum($c) ? '--text-primary' : '--text-secondary' }})">{{ $fmt($r->{$c[0]} ?? null, $c[2] ?? null) }}</td>
                  @endforeach
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </details>
    @empty
      <p class="py-12 text-center text-sm" style="color:var(--text-muted)">No voids in this period.</p>
    @endforelse

    @if($report['count'] && $report['totals'])
      <div class="flex flex-wrap items-center justify-end gap-6 border-t border-gray-100 px-5 py-3" style="background:var(--content-bg)">
        <span class="text-sm font-semibold" style="color:var(--text-secondary)">Grand total</span>
        @foreach($report['columns'] as $c)
          @if(array_key_exists($c[0], $report['totals']))
            <span class="text-sm" style="color:var(--text-muted)">{{ $c[1] }}
              <span class="ml-1 font-bold tabular-nums {{ ($c[2] ?? '') === 'money' ? 'text-red-500' : '' }}" @if(($c[2] ?? '') !== 'money') style="color:var(--text-primary)" @endif>{{ $fmt($report['totals'][$c[0]], $c[2] ?? null) }}</span></span>
          @endif
        @endforeach
      </div>
    @endif
  </div>
</div>
@endsection
