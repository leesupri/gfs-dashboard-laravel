@extends('layouts.app')

@php
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Exception rules" icon="sliders" :back="route('kitchen.exceptions')" back-label="Exception Centre"
    subtitle="Items that are intentionally never prepared are skipped by the 'expected kitchen record not observed' check. Each rule is a supervisor decision, recorded with its reason." />

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
    <div class="space-y-5 lg:col-span-2">
      <x-kitchen.section title="No-preparation rules" :count="$rules->total()">
        @forelse ($rules as $r)
          <div class="flex flex-col gap-2 border-b py-2.5 first:pt-0 last:border-b-0 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
            <div>
              <div class="text-sm" style="color:var(--text-primary)"><span class="font-mono text-xs" style="color:var(--text-muted)">{{ $r->match_type === 'item_id' ? 'item id' : 'description starts with' }}</span> {{ $r->match_value }}</div>
              <div class="text-[11px]" style="color:var(--text-muted)">{{ $r->reason }} · {{ $r->creator->name ?? '—' }} · {{ $r->created_at?->format('d M Y') }}{{ $r->active ? '' : ' · deactivated ' . $r->deactivated_at?->format('d M Y') }}</div>
            </div>
            @if ($r->active)
              <form method="POST" action="{{ route('kitchen.rules.deactivate', $r->id) }}">@csrf
                <button class="rounded-xl border bg-white px-3 py-1.5 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Deactivate</button></form>
            @else
              <span class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] text-gray-600">inactive</span>
            @endif
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No rules yet. Every routed item is expected at its Kitchen Display.</p>
        @endforelse
        @if ($rules->hasPages())<div class="mt-2">{{ $rules->links() }}</div>@endif
      </x-kitchen.section>

      <form method="POST" action="{{ route('kitchen.rules.store') }}" class="{{ $card }} grid grid-cols-1 gap-3 p-5 sm:grid-cols-3" style="{{ $cardStyle }}">@csrf
        <div>
          <label for="kr-type" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Match</label>
          <select id="kr-type" name="match_type" class="{{ $field }}" style="{{ $fieldStyle }}">
            <option value="item_id">Quinos item id</option><option value="description_prefix">Description starts with</option>
          </select>
        </div>
        <div>
          <label for="kr-value" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Value</label>
          <input id="kr-value" name="match_value" required maxlength="120" value="{{ old('match_value') }}" class="{{ $field }}" style="{{ $fieldStyle }}">
        </div>
        <div>
          <label for="kr-reason" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
          <input id="kr-reason" name="reason" required minlength="5" maxlength="255" value="{{ old('reason') }}" class="{{ $field }}" style="{{ $fieldStyle }}">
        </div>
        <div class="flex justify-end sm:col-span-3"><button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Add rule</button></div>
      </form>
    </div>

    <x-kitchen.section title="Detection settings" hint="From config/kitchen.php; changed by deployment, not here.">
      <dl class="space-y-2 text-sm">
        @foreach ($settings as $k => $v)
          <div><dt class="text-[11px]" style="color:var(--text-muted)">{{ $k }}</dt><dd style="color:var(--text-primary)">{{ $v }}</dd></div>
        @endforeach
      </dl>
    </x-kitchen.section>
  </div>
</div>
@endsection
