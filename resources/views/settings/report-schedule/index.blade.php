@extends('layouts.app')

@section('content')
@php
  $field    = 'w-full rounded-xl px-3 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-green-100';
  $fieldCss = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)';
  $selected = old('reports', $settings->reports);
  [$pFrom, $pTo] = \App\Services\ReportMailer::periodRange(old('period', $settings->period));
@endphp
<div class="mx-auto max-w-3xl space-y-6 px-4 py-6">

  <div>
    <h1 class="text-xl font-bold" style="color:var(--text-primary)">Scheduled Report Email</h1>
    <p class="mt-1 text-sm" style="color:var(--text-secondary)">Automatically email report exports every day.</p>
  </div>

  <form action="{{ route('settings.reportSchedule.update') }}" method="POST" class="gfs-card space-y-6 p-6"
    x-data="{ enabled: {{ old('enabled', $settings->enabled) ? 'true' : 'false' }} }">
    @csrf
    @method('PUT')

    @if($errors->any())
      <div class="rounded-xl bg-red-50 px-4 py-3 text-sm text-red-600">
        @foreach($errors->all() as $err)<div>{{ $err }}</div>@endforeach
      </div>
    @endif

    {{-- On / off toggle --}}
    <div class="flex items-center justify-between gap-4">
      <div>
        <p class="font-semibold" style="color:var(--text-primary)">Daily auto-send</p>
        <p class="text-xs" style="color:var(--text-secondary)" x-text="enabled ? 'On — reports are emailed every day.' : 'Off — nothing is sent automatically.'"></p>
      </div>
      <input type="hidden" name="enabled" :value="enabled ? 1 : 0">
      <button type="button" role="switch" :aria-checked="enabled" @click="enabled = !enabled"
        class="relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition"
        :class="enabled ? 'bg-green-600' : 'bg-gray-300'">
        <span class="inline-block h-5 w-5 rounded-full bg-white shadow transition"
          :class="enabled ? 'translate-x-6' : 'translate-x-1'"></span>
      </button>
    </div>

    {{-- Reports --}}
    <div class="border-t pt-5" style="border-color:var(--card-border)">
      <h2 class="mb-3 text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">Reports to send</h2>
      @include('reports.email._report-picker', [
        'allowed' => null, 'selected' => $selected, 'undatedHint' => 'Current data, period not used',
      ])
      <p class="mt-2 text-xs" style="color:var(--text-muted)">All selected reports go out together in one email with one attachment each.</p>
    </div>

    {{-- Recipients / time / period --}}
    <div class="space-y-4 border-t pt-5" style="border-color:var(--card-border)">
      <div>
        <label class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Send to</label>
        <input type="text" name="recipients" value="{{ old('recipients', $settings->recipients) }}"
          placeholder="manager@example.com, owner@example.com" class="{{ $field }}" style="{{ $fieldCss }}">
        <p class="mt-1 text-xs" style="color:var(--text-secondary)">Separate several addresses with commas.</p>
      </div>

      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
          <label class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Send time (daily)</label>
          <input type="time" name="time" value="{{ old('time', $settings->time) }}" required class="{{ $field }}" style="{{ $fieldCss }}">
          <p class="mt-1 text-xs" style="color:var(--text-secondary)">Sent once a day, within 5 minutes after this time.</p>
        </div>
        <div>
          <label class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Period</label>
          <select name="period" class="{{ $field }}" style="{{ $fieldCss }}">
            @foreach($periods as $pk => $pl)
              <option value="{{ $pk }}" @selected(old('period', $settings->period) === $pk)>{{ $pl }}</option>
            @endforeach
          </select>
          <p class="mt-1 text-xs" style="color:var(--text-secondary)">
            If sent today: {{ $pFrom->format('d M Y') }}{{ $pFrom->isSameDay($pTo) ? '' : ' – ' . $pTo->format('d M Y') }}
          </p>
        </div>
      </div>

      <div>
        <label class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Message (optional)</label>
        <textarea name="note" rows="2" maxlength="1000" class="{{ $field }}" style="{{ $fieldCss }}">{{ old('note', $settings->note) }}</textarea>
      </div>
    </div>

    <div class="flex justify-end border-t pt-4" style="border-color:var(--card-border)">
      <button type="submit"
        class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold text-white transition-all hover:-translate-y-0.5 active:scale-95"
        style="background:linear-gradient(135deg,#22c55e,#16a34a); box-shadow:0 4px 16px rgba(34,197,94,0.25)">
        Save Settings
      </button>
    </div>
  </form>

  {{-- Status + send now --}}
  <div class="gfs-card space-y-4 p-6">
    <h2 class="text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">Last send</h2>
    <p class="text-sm" style="color:var(--text-primary)">{{ $settings->lastResult ?: 'Not sent yet.' }}</p>

    <div class="border-t pt-4" style="border-color:var(--card-border)">
      <h3 class="mb-1 text-sm font-semibold" style="color:var(--text-primary)">Send Now</h3>
      <p class="mb-3 text-xs" style="color:var(--text-secondary)">
        Sends the saved reports to the saved recipients right now, even if auto-send is off or was already sent today.
        Save your changes first.
      </p>
      <form action="{{ route('settings.reportSchedule.run') }}" method="POST" x-data="{ sending: false }" @submit="sending = true">
        @csrf
        <button type="submit" :disabled="sending"
          class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-medium transition hover:opacity-80 disabled:opacity-60"
          style="background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)">
          <span x-text="sending ? 'Sending…' : 'Send Now'">Send Now</span>
        </button>
      </form>
    </div>

    <p class="border-t pt-4 text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
      Automatic sending needs the Laravel scheduler running on the server
      (<code>php artisan schedule:run</code> every minute), the same as the Cost Alert.
    </p>
  </div>
</div>
@endsection
