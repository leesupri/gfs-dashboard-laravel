@extends('layouts.app')

@php
  $cfg = ['mode' => 'supervisor', 'refresh' => $refresh, 'feedUrl' => $feedUrl, 'tz' => config('app.timezone')];
  $list = [['longest_waiting', 'Longest waiting', 'Open groups by time since they reached the stations (no threshold: none is approved).'],
    ['ready_longest', 'Ready the longest', 'Time since every station was ready. Collection is not recorded yet: this is not proof of anything (proposed thresholds, no exception).'],
    ['pending_cancellations', 'Cancellations to confirm', 'A station has not confirmed a cancellation that arrived after work began.'],
    ['delayed', 'Scheduled', 'Delayed on purpose by the Quinos preparation time; released on their own.'],
    ['unresolved', 'Unresolved', 'Reviews, uncertain bill movements, partial views and open exceptions.']];
@endphp

@section('content')
<div class="space-y-4" x-data="kitchenExpo(@js($cfg))">
  <x-kitchen.page-head title="Expo coordination" icon="bag"
    subtitle="Supervisor view: every station, station breakdown, delayed and unresolved work. Derived from station progress; read from the portal's own records only.">
    <a href="{{ route('kitchen.expo') }}" class="inline-flex min-h-9 items-center rounded-xl border bg-white px-3 text-sm" style="border-color:var(--card-border); color:var(--text-primary)">Operational Expo</a>
    @if ($canMonitor)
      <a href="{{ route('kitchen.monitor') }}" class="inline-flex min-h-9 items-center rounded-xl border bg-white px-3 text-sm" style="border-color:var(--card-border); color:var(--text-primary)">Live Kitchen Monitor</a>
    @endif
    @if ($canConfigure)
      <a href="{{ route('kitchen.monitor.settings') }}" class="text-sm underline" style="color:var(--text-muted)">Expo settings</a>
    @endif
  </x-kitchen.page-head>

  {{-- Attention lists --}}
  <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
    @foreach ($list as [$k, $heading, $help])
      <section class="rounded-2xl border bg-white p-3 shadow-sm" style="border-color:var(--card-border)">
        <h2 class="text-sm font-semibold" style="color:var(--text-primary)">{{ $heading }} <span class="tabular-nums" style="color:var(--text-muted)" x-text="attention ? attention.{{ $k }}.length : 0"></span></h2>
        <p class="text-[11px]" style="color:var(--text-muted)">{{ $help }}</p>
        <ul class="mt-2 space-y-1 text-xs">
          <template x-for="a in (attention ? attention.{{ $k }}.slice(0, 6) : [])" :key="a.key">
            <li class="flex items-center gap-2" style="color:var(--text-primary)">
              <span aria-hidden="true" x-text="groupIcon(a.state)"></span>
              <span class="min-w-0 flex-1 truncate" x-text="(a.table || '—') + ' · order ' + (a.order_no ?? '?') + ' · ' + a.label"></span>
              <span class="tabular-nums" style="color:var(--text-muted)" x-text="'{{ $k }}' === 'delayed' ? 'in ' + fmtDuration(until(a.eligible_at)) : ('{{ $k }}' === 'ready_longest' && a.collection ? fmtDuration(elapsed(a.collection.since)) : fmtDuration(elapsed(a.eligible_at)))"></span>
              <a x-show="a.links.investigation" :href="a.links.investigation" class="underline" style="color:var(--text-muted)">Inv.</a>
            </li>
          </template>
          <li x-show="attention && attention.{{ $k }}.length === 0" style="color:var(--text-muted)">None.</li>
        </ul>
      </section>
    @endforeach
  </div>

  <div class="grid grid-cols-3 gap-2 sm:grid-cols-6 xl:grid-cols-12">
    @foreach ([['ready', 'Ready'], ['ready_unverified', 'Ready, not verified'], ['awaiting_confirmation', 'Station to confirm'], ['partial', 'Partly ready'], ['check_at_pass', 'Check at pass'], ['preparing', 'Preparing'], ['waiting', 'Waiting'], ['scheduled', 'Scheduled'],
      ['needs_review', 'Needs review'], ['cancellation_pending', 'Cancel to confirm'], ['restricted', 'Partial view'], ['all_excluded', 'Nothing to collect']] as [$k, $label])
      <div class="rounded-2xl border bg-white px-3 py-2 shadow-sm" style="border-color:var(--card-border)">
        <div class="text-[11px]" style="color:var(--text-muted)">{{ $label }}</div>
        <div class="text-lg font-semibold tabular-nums" style="color:var(--text-primary)" x-text="counts.{{ $k }} || 0">0</div>
      </div>
    @endforeach
  </div>

  @include('kitchen.expo._board', ['big' => false])

  <div class="flex flex-wrap gap-3 text-xs" style="color:var(--text-muted)">
    <a href="{{ route('kitchen.exceptions', ['queue' => 'all', 'code' => 'EXPO_PROGRESS_UNAVAILABLE']) }}" class="underline">Progress unavailable</a>
    <a href="{{ route('kitchen.exceptions', ['queue' => 'all', 'code' => 'EXPO_READINESS_CONFLICT']) }}" class="underline">Readiness conflicts</a>
    <a href="{{ route('kitchen.exceptions', ['queue' => 'all', 'code' => 'WF_CANCEL_NOTICE_UNACKNOWLEDGED']) }}" class="underline">Unconfirmed cancellations</a>
    <a href="{{ route('kitchen.exceptions', ['queue' => 'all', 'code' => 'WF_VOID_AFTER_PREP_START']) }}" class="underline">Cancelled after preparation</a>
  </div>
</div>
@endsection
