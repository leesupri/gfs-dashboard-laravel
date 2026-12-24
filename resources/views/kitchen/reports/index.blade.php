@extends('layouts.app')

{{-- Kitchen Reports hub (Phase 6C.3, docs/kitchen-operations/phase6c3-implementation.md). One entry point for the twelve
     reports; a report the viewer may not open is shown with the permission it needs, never as a broken link. --}}
@php
  $icons = ['order-journey' => 'route', 'missing-records' => 'search', 'station-activity' => 'grid', 'item-preparation' => 'pot', 'acknowledgement' => 'activity',
    'preparation-time' => 'trend', 'coordination' => 'bag', 'collection-serving' => 'repeat', 'cancellations' => 'trash', 'recovery' => 'printer',
    'exceptions' => 'shields', 'coverage' => 'gauge'];
  $priority = array_filter($reports, fn ($r) => $r['priority']);
  $others = array_filter($reports, fn ($r) => ! $r['priority']);
@endphp

@section('content')
<div class="space-y-5" id="kitchen-reports-hub">
  <x-kitchen.page-head title="Kitchen Reports" icon="list" :back="route('kitchen.analytics', $selection)" back-label="Kitchen Analytics"
    subtitle="Detailed reports from the portal's own kitchen records, calculated by the Kitchen Analytics service. These pages do not query Quinos." />

  <div class="gfs-card flex flex-wrap items-center gap-x-4 gap-y-1.5 px-4 py-3 text-xs" style="color:var(--text-secondary)">
    <span>Scope: <strong>{{ $wholeKitchen ? 'All stations' : 'Your stations' }}</strong></span>
    <span>Bill, table and order detail: <strong>{{ $details ? 'available' : 'not available' }}</strong></span>
    <span style="color:var(--text-muted)">Reports open on the period last selected on Kitchen Analytics (at most 31 days).</span>
  </div>

  @foreach ([['Start here', $priority], ['All reports', $others]] as [$heading, $list])
    <section class="space-y-2" aria-labelledby="hub-{{ \Illuminate\Support\Str::slug($heading) }}">
      <h2 id="hub-{{ \Illuminate\Support\Str::slug($heading) }}" class="text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ $heading }}</h2>
      <ul class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 xl:grid-cols-3 min-[1920px]:grid-cols-4" role="list">
        @foreach ($list as $key => $r)
          <li class="min-w-0" data-report="{{ $key }}" data-blocked="{{ $r['blocked'] ? '1' : '0' }}">
            @if ($r['blocked'] === null)
              <a href="{{ route('kitchen.reports.show', $key) }}" @click="loading = true"
                class="gfs-card group flex h-full min-w-0 items-start gap-3 p-4 transition hover:-translate-y-px focus:outline-none focus-visible:ring-2 focus-visible:ring-green-400">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl {{ $r['priority'] ? 'bg-green-600' : 'bg-green-50 ring-1 ring-green-200' }}">
                  <x-nav-icon :name="$icons[$key] ?? 'list'" class="h-4 w-4 {{ $r['priority'] ? 'text-white' : 'text-green-700' }}" :plain="true" />
                </span>
                <span class="min-w-0">
                  <span class="block text-sm font-semibold group-hover:underline" style="color:var(--text-primary)">{{ $r['title'] }}</span>
                  <span class="mt-0.5 block text-xs leading-snug" style="color:var(--text-muted)">{{ $r['summary'] }}</span>
                </span>
              </a>
            @else
              <div class="gfs-card flex h-full min-w-0 items-start gap-3 p-4 opacity-70" aria-disabled="true">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-gray-100">
                  <x-nav-icon :name="$icons[$key] ?? 'list'" class="h-4 w-4 text-gray-500" :plain="true" />
                </span>
                <span class="min-w-0">
                  <span class="block text-sm font-semibold" style="color:var(--text-secondary)">{{ $r['title'] }}</span>
                  <span class="mt-0.5 block text-xs leading-snug" style="color:var(--text-muted)">{{ $r['summary'] }}</span>
                  <span class="mt-1.5 inline-flex items-center gap-1 rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-medium text-gray-600">
                    <svg class="h-3 w-3" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 2a4 4 0 00-4 4v2H5a2 2 0 00-2 2v6a2 2 0 002 2h10a2 2 0 002-2v-6a2 2 0 00-2-2h-1V6a4 4 0 00-4-4zm2 6V6a2 2 0 10-4 0v2h4z" clip-rule="evenodd"/></svg>
                    {{ $r['blocked'] }}
                  </span>
                </span>
              </div>
            @endif
          </li>
        @endforeach
      </ul>
    </section>
  @endforeach

  <p class="text-[11px]" style="color:var(--text-muted)">
    Every figure is read from the portal's kitchen records and calculated by the same service as the Kitchen Analytics dashboard, so a report and the dashboard agree for the same selection.
    Paper printing is never observable. Historical imports and observation-only stations never describe staff performance. Excel exports are not available yet.
  </p>
</div>
@endsection
