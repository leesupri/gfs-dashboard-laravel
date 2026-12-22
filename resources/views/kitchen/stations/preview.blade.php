@extends('layouts.app')

@php
  use App\Services\Kitchen\Routing\RoutingDiagnostics as RD;
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $empty = $p['adds']->isEmpty() && $p['ends']->isEmpty() && ! $p['publishes'];
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head :title="'Apply draft: ' . $station->name" icon="layers" :back="route('kitchen.stations.show', $station->id)" :back-label="$station->code"
    subtitle="Review what changes in this dashboard. Quinos, its printers and its item routing are not changed." />

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
    <x-kitchen.section title="Assignments" :count="$p['adds']->count() + $p['ends']->count()">
      @foreach ($p['adds'] as $a)
        <div class="py-1 text-sm"><span class="{{ $chip }} bg-green-50 text-green-700 ring-green-200">In force from now</span>
          <span class="ml-1 font-mono" style="color:var(--text-primary)">{{ RD::visible($a->quinos_printer_name) }}</span> <span class="text-[11px]" style="color:var(--text-muted)">#{{ $a->quinos_printer_id }} · {{ $roles[$a->role][0] ?? $a->role }}</span></div>
      @endforeach
      @foreach ($p['ends'] as $a)
        <div class="py-1 text-sm"><span class="{{ $chip }} bg-red-50 text-red-700 ring-red-200">Ends now</span>
          <span class="ml-1 font-mono" style="color:var(--text-primary)">{{ RD::visible($a->quinos_printer_name) }}</span> <span class="text-[11px]" style="color:var(--text-muted)">#{{ $a->quinos_printer_id }} · {{ $roles[$a->role][0] ?? $a->role }} · in force since {{ $a->valid_from?->format('d M Y H:i') }}</span></div>
      @endforeach
      @if ($p['publishes'])<p class="mt-2 text-sm" style="color:var(--text-secondary)">The station is published (status Active).</p>@endif
      @if ($empty)<p class="text-sm" style="color:var(--text-muted)">There is nothing to apply.</p>@endif
      <p class="mt-3 text-[11px]" style="color:var(--text-muted)">Kitchen records sent before now keep the assignments in force when they were sent.</p>
    </x-kitchen.section>

    <x-kitchen.section title="Expected effect on configuration findings" hint="Station-dependent checks only, evaluated on the current snapshots.">
      @if ($p['resolved'] === [] && $p['raised'] === [])
        <p class="text-sm" style="color:var(--text-muted)">No station-dependent configuration finding changes.</p>
      @endif
      @foreach ($p['resolved'] as $d)
        <div class="py-1 text-sm"><span class="{{ $chip }} bg-green-50 text-green-700 ring-green-200">No longer holds</span> <span style="color:var(--text-primary)">{{ $d['title'] }}</span></div>
      @endforeach
      @foreach ($p['raised'] as $d)
        <div class="py-1 text-sm"><span class="{{ $chip }} bg-amber-50 text-amber-700 ring-amber-200">New</span> <span style="color:var(--text-primary)">{{ $d['title'] }}</span></div>
      @endforeach
      <p class="mt-3 text-[11px]" style="color:var(--text-muted)">Applying changes no exception. The next check run re-evaluates configuration exceptions on their own conditions; transaction exceptions and supervisor decisions are never changed by station configuration.</p>
    </x-kitchen.section>
  </div>

  @if ($p['warnings'])
    <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800" role="alert">
      <p class="font-semibold">Check before applying</p>
      <ul class="mt-1 list-disc space-y-1 pl-5">@foreach ($p['warnings'] as $w)<li>{{ $w }}</li>@endforeach</ul>
    </div>
  @endif

  @unless ($empty)
    <form method="POST" action="{{ route('kitchen.stations.apply', $station->id) }}" class="flex flex-col gap-3 rounded-2xl border bg-white p-5 shadow-sm sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border); box-shadow:var(--card-shadow)">@csrf
      <input type="hidden" name="version" value="{{ $station->version }}"><input type="hidden" name="hash" value="{{ $p['hash'] }}">
      <label class="inline-flex items-start gap-2 text-sm" style="color:var(--text-primary)"><input type="checkbox" name="confirm" value="1" required class="mt-0.5 rounded border-gray-300 text-green-600 focus:ring-green-500">
        I reviewed these changes. They apply in this dashboard from now and do not change Quinos.</label>
      <div class="flex gap-2">
        <a href="{{ route('kitchen.stations.show', $station->id) }}" class="rounded-xl border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Back</a>
        <button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Apply draft</button>
      </div>
    </form>
  @endunless
</div>
@endsection
