@extends('layouts.app')

@php
  $cfg = ['mode' => 'operational', 'refresh' => $refresh, 'feedUrl' => $feedUrl, 'tz' => config('app.timezone')];
@endphp

@section('content')
<div class="space-y-4" x-data="kitchenExpo(@js($cfg))">
  <x-kitchen.page-head title="Expo Display" icon="bag"
    subtitle="Order coordination across stations, derived from station progress. Read from the portal's own records; the Expo never queries Quinos and records nothing.">
    <a href="{{ route('kitchen.expo', ['display' => 1]) }}" class="inline-flex min-h-11 items-center sm:min-h-9 rounded-xl bg-green-600 px-3 text-sm font-medium text-white hover:bg-green-700">Full-screen display</a>
    @if ($canSupervise)
      <a href="{{ route('kitchen.expo.coordination') }}" class="inline-flex min-h-11 items-center sm:min-h-9 rounded-xl border bg-white px-3 text-sm" style="border-color:var(--card-border); color:var(--text-primary)">Supervisor coordination</a>
    @endif
  </x-kitchen.page-head>
  @unless ($allStations)
    <p class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
      Your view: {{ $stations->pluck('code')->implode(', ') ?: 'no station assigned' }}. Orders that also need other stations are shown as a partial view and are never declared ready here.
    </p>
  @endunless

  @include('kitchen.expo._board', ['big' => true])
</div>
@endsection
