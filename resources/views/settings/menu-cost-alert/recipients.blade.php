@extends('layouts.app')

@php
  $input = 'w-full rounded-xl px-3 py-2 text-sm outline-none transition focus:ring-2 focus:ring-green-100';
  $inputStyle = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)';
  $checkbox = 'h-4 w-4 rounded border-gray-300 text-green-600 focus:ring-green-500';
@endphp

@section('content')
<div class="mx-auto max-w-4xl space-y-6 px-4 py-6">
  <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--text-primary)">Menu Cost Alert Recipients</h1>
      <p class="mt-1 text-sm" style="color:var(--text-secondary)">Senders can only choose these groups; they never type addresses. A group without addresses is not offered.</p>
    </div>
    @if (($currentStaffUser ?? null)?->hasAccess('settings.menuCostAlert'))
      <a href="{{ route('settings.menuCostAlert') }}" class="text-sm font-medium text-green-700 hover:underline">← Thresholds and schedule</a>
    @endif
  </div>

  @foreach (['success' => 'border-green-200 bg-green-50 text-green-800', 'error' => 'border-red-200 bg-red-50 text-red-700'] as $k => $cls)
    @if (session($k))<div class="rounded-xl border px-4 py-2.5 text-sm {{ $cls }}">{{ session($k) }}</div>@endif
  @endforeach
  @if ($errors->any())
    <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-700">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
  @endif

  @foreach ($groups as $g)
    <form method="POST" action="{{ route('settings.menuCostAlert.recipients.update', $g) }}" class="gfs-card space-y-3 p-5">
      @csrf @method('PUT')
      <div class="flex flex-wrap items-center justify-between gap-2">
        @if ($g->custom)
          <input type="text" name="name" value="{{ $g->name }}" maxlength="100" required class="{{ $input }} max-w-xs font-semibold" style="{{ $inputStyle }}" aria-label="Group name">
        @else
          <input type="hidden" name="name" value="{{ $g->name }}">
          <h2 class="font-semibold" style="color:var(--text-primary)">{{ $g->name }}</h2>
        @endif
        <span class="text-xs" style="color:var(--text-muted)">{{ count($g->addresses()) }} address(es){{ $g->active ? '' : ' · inactive' }}</span>
      </div>
      <textarea name="emails" rows="2" placeholder="name@example.com, other@example.com" class="{{ $input }}" style="{{ $inputStyle }}" aria-label="Addresses of {{ $g->name }}">{{ implode(', ', $g->addresses()) }}</textarea>
      <div class="flex flex-wrap items-center gap-4 text-sm" style="color:var(--text-primary)">
        <label class="flex items-center gap-2"><input type="checkbox" name="active" value="1" @checked($g->active) class="{{ $checkbox }}"> Active</label>
        <label class="flex items-center gap-2" title="Daily digest, cost change detections and reminders"><input type="checkbox" name="receives_daily" value="1" @checked($g->receives_daily) class="{{ $checkbox }}"> Automatic daily</label>
        <label class="flex items-center gap-2" title="Weekly management digest"><input type="checkbox" name="receives_weekly" value="1" @checked($g->receives_weekly) class="{{ $checkbox }}"> Automatic weekly</label>
        <div class="ml-auto flex items-center gap-3">
          <button type="submit" class="rounded-xl border px-4 py-1.5 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Save</button>
        </div>
      </div>
    </form>
    @if ($g->custom)
      <form method="POST" action="{{ route('settings.menuCostAlert.recipients.destroy', $g) }}" class="-mt-4 flex justify-end px-2" onsubmit="return confirm('Remove group {{ e($g->name) }}?')">
        @csrf @method('DELETE')
        <button type="submit" class="text-xs text-red-600 hover:underline">Remove {{ $g->name }}</button>
      </form>
    @endif
  @endforeach

  <form method="POST" action="{{ route('settings.menuCostAlert.recipients.store') }}" class="gfs-card space-y-3 p-5">
    @csrf
    <h2 class="text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">Add a custom group</h2>
    <input type="text" name="name" value="{{ old('name') }}" maxlength="100" required placeholder="Group name" aria-label="New group name" class="{{ $input }}" style="{{ $inputStyle }}">
    <textarea name="emails" rows="2" placeholder="Addresses, separated by commas" aria-label="Addresses of the new group" class="{{ $input }}" style="{{ $inputStyle }}">{{ old('emails') }}</textarea>
    <div class="flex flex-wrap items-center gap-4 text-sm" style="color:var(--text-primary)">
      <label class="flex items-center gap-2"><input type="checkbox" name="active" value="1" checked class="{{ $checkbox }}"> Active</label>
      <label class="flex items-center gap-2"><input type="checkbox" name="receives_daily" value="1" class="{{ $checkbox }}"> Automatic daily</label>
      <label class="flex items-center gap-2"><input type="checkbox" name="receives_weekly" value="1" class="{{ $checkbox }}"> Automatic weekly</label>
      <button type="submit" class="ml-auto rounded-xl px-4 py-1.5 text-sm font-semibold text-white transition active:scale-95" style="background:linear-gradient(135deg,#527C42,#30553A)">Add group</button>
    </div>
  </form>

  <p class="text-xs" style="color:var(--text-muted)">Every change is recorded in the audit log (counts only, not the addresses).</p>
</div>
@endsection
