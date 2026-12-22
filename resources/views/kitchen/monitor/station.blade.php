@extends('layouts.app')

@php
  $cfg = ['mode' => 'station', 'station' => $station->id, 'canAck' => $canAck, 'refresh' => $refresh, 'feedUrl' => $feedUrl, 'ackUrl' => $ackUrl,
    'phase4' => $phase4, 'progressUrl' => $progressUrl, 'correctUrl' => $correctUrl, 'receiptsUrl' => $receiptsUrl, 'historyUrl' => $historyUrl,
    'csrf' => csrf_token(), 'requestPrefix' => $requestPrefix, 'tz' => config('app.timezone')];
@endphp

@section('content')
<div class="space-y-4" x-data="kitchenMonitor(@js($cfg))">
  <x-kitchen.page-head :title="$station->code . ' · ' . $station->name" icon="grid" :back="$canAll ? route('kitchen.monitor') : null" back-label="All stations"
    subtitle="Station monitor. Items appear when Quinos shows them on a kitchen screen (send time plus preparation time)." />

  <div class="flex flex-wrap items-center gap-2">
    @if ($stations->count() > 1)
      <label for="km-station" class="sr-only">Station</label>
      <select id="km-station" onchange="if (this.value) window.location = this.value"
        class="min-h-11 rounded-xl border bg-white px-3 py-2 text-base" style="border-color:var(--card-border); color:var(--text-primary)">
        @foreach ($stations as $s)
          <option value="{{ route('kitchen.monitor.station', $s) }}" @selected($s->id === $station->id)>{{ $s->code }} · {{ $s->name }}</option>
        @endforeach
      </select>
    @endif
    <a href="{{ route('kitchen.monitor.station', ['station' => $station->id, 'display' => 1]) }}"
      class="ml-auto inline-flex min-h-11 items-center gap-2 rounded-xl bg-green-600 px-4 text-base font-semibold text-white shadow-sm hover:bg-green-700">
      Full-screen display
    </a>
  </div>

  @php($can = array_keys(array_filter($actions)))
  @if ($can === [])
    <p class="rounded-2xl border border-sky-200 bg-sky-50 px-4 py-2.5 text-sm text-sky-800">Display only: you can view this station but not change any order. Acknowledging, preparation and readiness each need their own permission.</p>
  @elseif (! $canAck)
    <p class="rounded-2xl border border-sky-200 bg-sky-50 px-4 py-2.5 text-sm text-sky-800">You can view this station. Acknowledging needs the kitchen.monitor.acknowledge permission.</p>
  @endif

  @include('kitchen.monitor._board', ['big' => true])
</div>
@endsection
