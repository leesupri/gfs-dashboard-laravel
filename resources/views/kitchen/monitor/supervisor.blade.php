@extends('layouts.app')

@php
  $cfg = ['mode' => 'supervisor', 'station' => 'all', 'canAck' => false, 'refresh' => $refresh, 'feedUrl' => $feedUrl, 'ackUrl' => $ackUrl,
    'phase4' => $phase4, 'progressUrl' => $progressUrl, 'correctUrl' => $correctUrl, 'receiptsUrl' => $receiptsUrl, 'historyUrl' => $historyUrl,
    'csrf' => csrf_token(), 'requestPrefix' => $requestPrefix, 'tz' => config('app.timezone')];
  $tab = 'inline-flex min-h-11 sm:min-h-9 items-center gap-2 whitespace-nowrap rounded-xl border px-3 py-1.5 text-sm font-medium transition';
@endphp

@section('content')
<div class="space-y-4" x-data="kitchenMonitor(@js($cfg))">
  <x-kitchen.page-head title="Live Kitchen Monitor" icon="grid"
    subtitle="Supervisor view: every permitted station. Read from the portal's own snapshots; screens never query Quinos." />

  <div class="flex flex-wrap items-center gap-2">
    <form class="flex min-w-0 flex-1 items-center gap-2 sm:max-w-md" @submit.prevent="search()" role="search">
      <label for="km-q" class="sr-only">Search by bill, table, order, item or station</label>
      <input id="km-q" type="search" x-model="q" maxlength="80" placeholder="Bill, table, order no., item or station"
        class="w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
        style="border-color:var(--card-border); color:var(--text-primary)">
      <button type="submit" class="rounded-xl bg-green-600 px-3 py-2 text-sm font-medium text-white hover:bg-green-700">Search</button>
      <button type="button" x-show="q !== ''" @click="q = ''; search()" class="rounded-xl border px-3 py-2 text-sm" style="border-color:var(--card-border); color:var(--text-muted)">Clear</button>
    </form>
    @if ($canConfigure)
      <a href="{{ route('kitchen.monitor.settings') }}" class="ml-auto inline-flex min-h-11 items-center text-sm underline" style="color:var(--text-muted)">Monitor settings</a>
    @endif
  </div>

  {{-- Station tabs: counts and whether a station screen is polling --}}
  <nav class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1" aria-label="Stations">
    <button type="button" class="{{ $tab }}" :class="filter === 'all' ? 'border-green-600 bg-green-50 text-green-800' : 'bg-white'"
      style="border-color:var(--card-border); color:var(--text-primary)" @click="setFilter('all')" :aria-pressed="filter === 'all'">
      All stations
    </button>
    <template x-for="st in stations" :key="st.id">
      <button type="button" class="{{ $tab }}" :class="filter === String(st.id) ? 'border-green-600 bg-green-50 text-green-800' : 'bg-white'"
        style="border-color:var(--card-border); color:var(--text-primary)" @click="setFilter(String(st.id))" :aria-pressed="filter === String(st.id)">
        <span class="h-2 w-2 rounded-full" :class="screenOnline(st) ? 'bg-green-500' : 'bg-gray-300'" :title="screenOnline(st) ? 'A station screen is polling' : 'No station screen seen in the last minute'"></span>
        <span x-text="st.code"></span>
        <span class="tabular-nums text-xs" style="color:var(--text-muted)" x-text="st.counts.waiting ?? 0" title="Waiting items (whole station, before search)"></span>
        <span class="rounded-full bg-red-50 px-1.5 text-xs font-semibold tabular-nums text-red-700" x-show="st.counts.overdue" x-text="st.counts.overdue"></span>
      </button>
    </template>
    <button type="button" class="{{ $tab }}" :class="filter === 'unassigned' ? 'border-red-500 bg-red-50 text-red-800' : 'bg-white'"
      style="border-color:var(--card-border); color:var(--text-primary)" @click="setFilter('unassigned')" :aria-pressed="filter === 'unassigned'"
      title="Kitchen lines whose station cannot be determined from configuration in force at the time of sending">
      Not assigned
      <span class="tabular-nums text-xs" style="color:var(--text-muted)" x-show="unassigned" x-text="unassigned ? unassigned.counts.waiting : ''"></span>
    </button>
  </nav>

  @include('kitchen.monitor._board', ['big' => false])

  <div class="flex flex-wrap gap-3 text-xs" style="color:var(--text-muted)">
    @foreach ($stations as $s)
      <a href="{{ route('kitchen.monitor.station', $s) }}" class="inline-flex min-h-11 items-center underline sm:min-h-0">Open {{ $s->code }} station view</a>
    @endforeach
    <a href="{{ route('kitchen.exceptions', ['queue' => 'all', 'code' => 'WF_ACK_OVERDUE']) }}" class="inline-flex min-h-11 items-center underline sm:min-h-0">Overdue acknowledgement exceptions</a>
  </div>
</div>
@endsection
