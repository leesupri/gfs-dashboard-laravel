@extends('layouts.app')

@php
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $empty = $p['adds']->isEmpty() && $p['ends']->isEmpty();
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Apply routing rules" icon="route" :back="route('kitchen.routing-rules')" back-label="Routing rules"
    subtitle="Review what changes in this dashboard. Quinos, its printers and its item routing are not changed." />

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
    <x-kitchen.section title="Rules" :count="$p['adds']->count() + $p['ends']->count()">
      @foreach ($p['adds'] as $a)
        <div class="py-1 text-sm"><span class="{{ $chip }} bg-green-50 text-green-700 ring-green-200">In force when applied</span>
          <span class="ml-1" style="color:var(--text-primary)">{{ $a->label() }}</span> <span class="text-[11px]" style="color:var(--text-muted)">#{{ $a->id }} · {{ $a->reason }}</span></div>
      @endforeach
      @foreach ($p['ends'] as $a)
        <div class="py-1 text-sm"><span class="{{ $chip }} bg-red-50 text-red-700 ring-red-200">Ends when applied</span>
          <span class="ml-1" style="color:var(--text-primary)">{{ $a->label() }}</span> <span class="text-[11px]" style="color:var(--text-muted)">#{{ $a->id }} · in force since {{ $a->valid_from?->format('d M Y H:i') }}</span></div>
      @endforeach
      @if ($empty)<p class="text-sm" style="color:var(--text-muted)">There is nothing to apply.</p>@endif
      <p class="mt-3 text-[11px]" style="color:var(--text-muted)">Kitchen records sent before now keep the rules in force when they were sent, and work already created keeps its station.</p>
    </x-kitchen.section>

    <x-kitchen.section title="What would have moved" :hint="'Kitchen records of the last ' . $p['window']['days'] . ' days (' . $p['window']['lines'] . ($p['window']['truncated'] ? ', the first ones only' : '') . '), placed as if the draft had been in force.'">
      @forelse ($p['moves'] as $m)
        <div class="border-b py-2 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
          <div class="text-sm" style="color:var(--text-primary)"><span class="font-medium">{{ $m['lines'] }}</span> record(s): {{ $m['from'] }} → <span class="font-medium">{{ $m['to'] }}</span></div>
          <ul class="mt-0.5 text-[11px]" style="color:var(--text-muted)">
            @foreach ($m['examples'] as $x)<li>{{ $x['description'] }} · {{ $x['sent_at'] }} · kitchen line {{ $x['kitchen_line'] }}</li>@endforeach
          </ul>
        </div>
      @empty
        <p class="text-sm" style="color:var(--text-muted)">No recent kitchen record would be placed differently.</p>
      @endforelse
      <p class="mt-3 text-[11px]" style="color:var(--text-muted)">A preview only: nothing was written. Records not linked to a sales line are never moved by a rule.</p>
    </x-kitchen.section>
  </div>

  @php $im = $p['impact'] ?? null; @endphp
  @if ($im)
    <x-kitchen.section title="Impact" :hint="'Of the ' . $p['window']['lines'] . ' kitchen records of the last ' . $p['window']['days'] . ' days, as if the draft had been in force. Nothing is written by the preview.'">
      <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Records placed differently</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $im['lines'] }}</dd></div>
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Expo would wait for other stations</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $im['expo_changed'] }}</dd></div>
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Unassigned before → after</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $im['unassigned_before'] }} → {{ $im['unassigned_after'] }}</dd></div>
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Excluded by rule before → after</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $im['excluded_before'] }} → {{ $im['excluded_after'] }}</dd></div>
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Unresolved by a rule conflict</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $im['conflicts'] }}</dd></div>
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Open exceptions on these records</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $im['open_exceptions'] }} <span class="text-[11px] font-normal" style="color:var(--text-muted)">(kept as recorded)</span></dd></div>
      </dl>
      @if ($im['responsibilities_added'] || $im['responsibilities_removed'])
        <div class="mt-3 grid grid-cols-1 gap-3 text-[12px] sm:grid-cols-2" style="color:var(--text-primary)">
          <div><p class="font-medium">New responsibilities</p><ul class="mt-1 space-y-0.5">@forelse ($im['responsibilities_added'] as $k => $n)<li>{{ $k }} · {{ $n }} record(s)</li>@empty<li style="color:var(--text-muted)">None</li>@endforelse</ul></div>
          <div><p class="font-medium">Removed responsibilities</p><ul class="mt-1 space-y-0.5">@forelse ($im['responsibilities_removed'] as $k => $n)<li>{{ $k }} · {{ $n }} record(s)</li>@empty<li style="color:var(--text-muted)">None</li>@endforelse</ul></div>
        </div>
      @endif
    </x-kitchen.section>
  @endif

  @if (! empty($p['conflicts']))
    <div class="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
      <p class="font-semibold">Conflicting rules: the draft cannot be applied</p>
      <ul class="mt-1 list-disc space-y-1 pl-5">@foreach ($p['conflicts'] as $c)<li>{{ $c }}</li>@endforeach</ul>
    </div>
  @endif

  @if ($p['warnings'])
    <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800" role="alert">
      <p class="font-semibold">Check before applying</p>
      <ul class="mt-1 list-disc space-y-1 pl-5">@foreach ($p['warnings'] as $w)<li>{{ $w }}</li>@endforeach</ul>
    </div>
  @endif

  @unless ($empty || ! empty($p['conflicts']))
    <form method="POST" action="{{ route('kitchen.routing-rules.apply') }}" class="flex flex-col gap-3 rounded-2xl border bg-white p-5 shadow-sm sm:flex-row sm:flex-wrap sm:items-end sm:justify-between" style="border-color:var(--card-border); box-shadow:var(--card-shadow)">@csrf
      <input type="hidden" name="hash" value="{{ $p['hash'] }}">
      <div class="grid w-full grid-cols-1 gap-3 sm:grid-cols-2">
        <div><label for="ra-reason" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
          <input id="ra-reason" name="reason" required minlength="5" maxlength="500" value="{{ old('reason') }}" class="w-full rounded-xl border px-3 py-2 text-sm" style="border-color:var(--card-border)"></div>
        <div><label for="ra-from" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">In force from (optional, now or later)</label>
          <input id="ra-from" name="effective_from" type="datetime-local" value="{{ old('effective_from') }}" class="w-full rounded-xl border px-3 py-2 text-sm" style="border-color:var(--card-border)"></div>
      </div>
      <label class="inline-flex items-start gap-2 text-sm" style="color:var(--text-primary)"><input type="checkbox" name="confirm" value="1" required class="mt-0.5 rounded border-gray-300 text-green-600 focus:ring-green-500">
        I reviewed these changes. They apply in this dashboard from the time above (or now) and do not change Quinos.</label>
      <div class="flex gap-2">
        <a href="{{ route('kitchen.routing-rules') }}" class="rounded-xl border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Back</a>
        <button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Apply draft</button>
      </div>
    </form>
  @endunless
</div>
@endsection
