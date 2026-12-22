@extends('layouts.app')

@php
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $statusStyle = ['active' => 'bg-green-50 text-green-700 ring-green-200', 'draft' => 'bg-amber-50 text-amber-700 ring-amber-200', 'inactive' => 'bg-gray-100 text-gray-600 ring-gray-300'];
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Stations" icon="layers"
    subtitle="Portal preparation stations and the Quinos printers that feed them. This configuration lives in the dashboard only: it never changes Quinos, its printers or its routing." />

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
    <x-kitchen.section title="Stations" :count="$stations->count()" class="{{ $canManage ? 'lg:col-span-2' : 'lg:col-span-3' }}"
      hint="Printer assignments take effect only when a draft is applied; earlier kitchen records keep the assignment in force when they were sent.">
      @forelse ($stations as $s)
        <a href="{{ route('kitchen.stations.show', $s->id) }}" class="flex flex-col gap-2 border-b py-3 first:pt-0 last:border-b-0 hover:opacity-80 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-mono text-xs font-semibold" style="color:var(--text-muted)">{{ $s->code }}</span>
              <span class="text-sm font-medium" style="color:var(--text-primary)">{{ $s->name }}</span>
              <span class="{{ $chip }} {{ $statusStyle[$s->status] ?? $statusStyle['inactive'] }}">{{ \App\Models\Kitchen\Station::STATUSES[$s->status] ?? $s->status }}</span>
              <span class="text-[11px]" style="color:var(--text-muted)">{{ $kinds[$s->kind] ?? $s->kind }}</span>
            </div>
            @if ($s->description)<p class="mt-0.5 truncate text-xs" style="color:var(--text-muted)">{{ $s->description }}</p>@endif
            <div class="mt-1 flex flex-wrap gap-1">
              @foreach ($applied[$s->id] ?? [] as $a)
                <span class="{{ $chip }} bg-white ring-gray-300" style="color:var(--text-primary)"><span class="font-mono">{{ \App\Services\Kitchen\Routing\RoutingDiagnostics::visible($a->quinos_printer_name) }}</span><span class="opacity-60">#{{ $a->quinos_printer_id }} · {{ \App\Models\Kitchen\StationPrinter::ROLES[$a->role][0] ?? $a->role }}</span></span>
              @endforeach
            </div>
          </div>
          <div class="shrink-0 text-right text-xs" style="color:var(--text-muted)">
            {{ $s->in_force_count }} in force @if ($s->draft_count)<span class="ml-1 {{ $chip }} bg-amber-50 text-amber-700 ring-amber-200">{{ $s->draft_count }} draft change(s)</span>@endif
          </div>
        </a>
      @empty
        <div class="py-6 text-center text-sm" style="color:var(--text-muted)">
          <p>No stations yet.</p>
          <p class="mt-1 text-xs">Station names are not built in: they are configured here once the kitchen confirms them. Until then, kitchen records are shown by their Quinos printer.</p>
        </div>
      @endforelse
    </x-kitchen.section>

    @if ($canManage)
      <form method="POST" action="{{ route('kitchen.stations.store') }}" class="{{ $card }} space-y-3 p-5" style="{{ $cardStyle }}">@csrf
        <h2 class="text-sm font-semibold" style="color:var(--text-primary)">New station</h2>
        <p class="text-[11px]" style="color:var(--text-muted)">Created as a draft. It is published when its first draft is applied.</p>
        <div><label for="ns-code" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Code</label>
          <input id="ns-code" name="code" required maxlength="40" pattern="[A-Z0-9][A-Z0-9_\-]*" value="{{ old('code') }}" class="{{ $field }} font-mono uppercase" style="{{ $fieldStyle }}" placeholder="e.g. HOT-1">
          <p class="mt-1 text-[11px]" style="color:var(--text-muted)">Capital letters, digits, - and _. Fixed once published.</p></div>
        <div><label for="ns-name" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Name</label>
          <input id="ns-name" name="name" required minlength="2" maxlength="120" value="{{ old('name') }}" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
        <div><label for="ns-desc" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Description</label>
          <textarea id="ns-desc" name="description" rows="2" maxlength="500" class="{{ $field }}" style="{{ $fieldStyle }}">{{ old('description') }}</textarea></div>
        <div class="grid grid-cols-2 gap-3">
          <div><label for="ns-kind" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Kind</label>
            <select id="ns-kind" name="kind" class="{{ $field }}" style="{{ $fieldStyle }}">@foreach ($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select></div>
          <div><label for="ns-sort" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Sort order</label>
            <input id="ns-sort" name="sort_order" type="number" min="0" max="9999" value="{{ old('sort_order', 0) }}" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
        </div>
        <div class="flex justify-end"><button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Create draft station</button></div>
      </form>
    @endif
  </div>
</div>
@endsection
