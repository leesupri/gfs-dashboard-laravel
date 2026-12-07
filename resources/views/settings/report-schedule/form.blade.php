@extends('layouts.app')

@section('content')
@php
  $field    = 'w-full rounded-xl px-3 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-green-100';
  $fieldCss = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)';
  $isNew    = !$schedule->exists;
  $freq     = old('frequency', $schedule->frequency);
  $weekday  = old('weekday',  $freq === 'weekly'  ? $schedule->day : 1);
  $monthday = old('monthday', $freq === 'monthly' ? $schedule->day : 1);
  $enabled  = (bool) old('enabled', $schedule->enabled);
  $selected = old('reports', $schedule->reports ?? []);
@endphp
<div class="mx-auto max-w-3xl space-y-6 px-4 py-6">

  <div>
    <a href="{{ route('settings.reportSchedule') }}" class="text-xs font-medium hover:text-green-600" style="color:var(--text-muted)">← All schedules</a>
    <h1 class="mt-1 text-xl font-bold" style="color:var(--text-primary)">{{ $isNew ? 'New Report Schedule' : 'Edit: ' . $schedule->name }}</h1>
  </div>

  <form method="POST"
    action="{{ $isNew ? route('settings.reportSchedule.store') : route('settings.reportSchedule.update', $schedule) }}"
    class="gfs-card space-y-6 p-6"
    x-data="{ enabled: @js($enabled), freq: @js($freq) }">
    @csrf
    @unless($isNew) @method('PUT') @endunless

    @if($errors->any())
      <div class="rounded-xl bg-red-50 px-4 py-3 text-sm text-red-600">
        @foreach($errors->all() as $err)<div>{{ $err }}</div>@endforeach
      </div>
    @endif

    {{-- Name + on/off --}}
    <div class="flex flex-wrap items-end gap-4">
      <label class="block min-w-0 flex-1">
        <span class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Schedule name</span>
        <input type="text" name="name" value="{{ old('name', $schedule->name) }}" required maxlength="100"
          placeholder="e.g. Owner – Daily Sales" class="{{ $field }}" style="{{ $fieldCss }}">
        <span class="mt-1 block text-xs" style="color:var(--text-muted)">Also used as the email subject.</span>
      </label>
      <div class="flex items-center gap-3 pb-6">
        <input type="hidden" name="enabled" :value="enabled ? 1 : 0">
        <button type="button" role="switch" :aria-checked="enabled" @click="enabled = !enabled"
          class="relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition"
          :class="enabled ? 'bg-green-600' : 'bg-gray-300'">
          <span class="sr-only">Turn schedule on or off</span>
          <span class="inline-block h-5 w-5 rounded-full bg-white shadow transition" :class="enabled ? 'translate-x-6' : 'translate-x-1'"></span>
        </button>
        <span class="text-sm font-medium" style="color:var(--text-primary)" x-text="enabled ? 'On' : 'Off'"></span>
      </div>
    </div>

    {{-- Recipients --}}
    <label class="block">
      <span class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Send to</span>
      <input type="text" name="recipients" value="{{ old('recipients', $schedule->recipients) }}" required
        placeholder="owner@example.com, manager@example.com" class="{{ $field }}" style="{{ $fieldCss }}">
      <span class="mt-1 block text-xs" style="color:var(--text-muted)">Separate several addresses with commas. Each person gets their own copy.</span>
    </label>

    {{-- When --}}
    <div class="border-t pt-5" style="border-color:var(--card-border)">
      <h2 class="mb-3 text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">When</h2>
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <label class="block">
          <span class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">How often</span>
          <select name="frequency" x-model="freq" class="{{ $field }}" style="{{ $fieldCss }}">
            @foreach($frequencies as $fk => $fl)
              <option value="{{ $fk }}" @selected($freq === $fk)>{{ $fl }}</option>
            @endforeach
          </select>
        </label>

        <label class="block" x-show="freq === 'weekly'" x-cloak>
          <span class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">On</span>
          <select name="weekday" :disabled="freq !== 'weekly'" class="{{ $field }}" style="{{ $fieldCss }}">
            @foreach($weekdays as $wn => $wl)
              <option value="{{ $wn }}" @selected((int) $weekday === $wn)>{{ $wl }}</option>
            @endforeach
          </select>
        </label>

        <label class="block" x-show="freq === 'monthly'" x-cloak>
          <span class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Day of month</span>
          <select name="monthday" :disabled="freq !== 'monthly'" class="{{ $field }}" style="{{ $fieldCss }}">
            @for($d = 1; $d <= 28; $d++)
              <option value="{{ $d }}" @selected((int) $monthday === $d)>{{ $d }}</option>
            @endfor
          </select>
        </label>

        <label class="block">
          <span class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">At</span>
          <input type="time" name="send_time" value="{{ old('send_time', $schedule->send_time) }}" required class="{{ $field }}" style="{{ $fieldCss }}">
        </label>
      </div>

      <label class="mt-4 block">
        <span class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Data period in the email</span>
        <select name="period" class="{{ $field }}" style="{{ $fieldCss }}">
          @foreach($periods as $pk => $pl)
            @php [$pf, $pt] = \App\Services\ReportMailer::periodRange($pk); @endphp
            <option value="{{ $pk }}" @selected(old('period', $schedule->period) === $pk)>
              {{ $pl }} — e.g. today: {{ $pf->format('d M') }}{{ $pf->isSameDay($pt) ? '' : ' – ' . $pt->format('d M') }}
            </option>
          @endforeach
        </select>
        <span class="mt-1 block text-xs" style="color:var(--text-muted)">
          Tip: daily → Yesterday · weekly on Monday → Last week · monthly on the 1st → Last month.
        </span>
      </label>
    </div>

    {{-- Reports --}}
    <div class="border-t pt-5" style="border-color:var(--card-border)">
      <h2 class="mb-3 text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">Reports</h2>
      @include('reports.email._report-picker', [
        'allowed' => null, 'selected' => $selected, 'undatedHint' => 'Current data, period not used',
      ])
      <p class="mt-2 text-xs" style="color:var(--text-muted)">All chosen reports go out in one email, one attachment each.</p>
    </div>

    {{-- Note --}}
    <label class="block border-t pt-5" style="border-color:var(--card-border)">
      <span class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Message in the email (optional)</span>
      <textarea name="note" rows="2" maxlength="1000" class="{{ $field }}" style="{{ $fieldCss }}">{{ old('note', $schedule->note) }}</textarea>
    </label>

    <div class="flex justify-end gap-2 border-t pt-4" style="border-color:var(--card-border)">
      <a href="{{ route('settings.reportSchedule') }}"
        class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50"
        style="color:var(--text-secondary)">Cancel</a>
      <button type="submit"
        class="inline-flex items-center gap-2 rounded-xl px-5 py-2 text-sm font-semibold text-white transition-all hover:-translate-y-0.5 active:scale-95"
        style="background:linear-gradient(135deg,#527C42,#30553A); box-shadow:0 4px 16px rgba(168,195,142,0.25)">
        {{ $isNew ? 'Create Schedule' : 'Save Schedule' }}
      </button>
    </div>
  </form>
</div>
@endsection
