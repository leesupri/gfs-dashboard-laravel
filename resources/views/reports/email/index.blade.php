@extends('layouts.app')

@section('content')
@php
  $field    = 'w-full rounded-xl px-3 py-2.5 text-sm outline-none transition focus:ring-2 focus:ring-green-100';
  $fieldCss = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)';
  $quick = [
    'Yesterday'  => [now()->subDay(), now()->subDay()],
    'Today'      => [now(), now()],
    'Last 7 days'=> [now()->subDays(7), now()->subDay()],
    'This Month' => [now()->startOfMonth(), now()],
    'Last Month' => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
  ];
@endphp
<div class="mx-auto max-w-3xl space-y-6 px-4 py-6"
  x-data="{ start: @js($start), end: @js($end), sending: false }">

  <div class="flex flex-wrap items-start justify-between gap-3">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--text-primary)">Email Reports</h1>
      <p class="mt-1 text-sm" style="color:var(--text-secondary)">Send one or more report exports as email attachments.</p>
    </div>
    @if(($currentStaffUser ?? null)?->hasAccess('settings.reportSchedule'))
      <a href="{{ route('settings.reportSchedule') }}"
        class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50"
        style="color:var(--text-primary)">
        Scheduled emails & history →
      </a>
    @endif
  </div>

  <form method="POST" action="{{ route('reports.email.send') }}" class="gfs-card space-y-6 p-6" @submit="sending = true">
    @csrf

    @if($errors->any())
      <div class="rounded-xl bg-red-50 px-4 py-3 text-sm text-red-600">
        @foreach($errors->all() as $err)<div>{{ $err }}</div>@endforeach
      </div>
    @endif

    {{-- Reports --}}
    <div>
      <h2 class="mb-3 text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">Reports</h2>
      @if(empty($allowed))
        <p class="text-sm" style="color:var(--text-muted)">You don't have access to any report that can be exported.</p>
      @else
        @include('reports.email._report-picker', [
          'allowed' => $allowed, 'selected' => $selected, 'undatedHint' => 'Current data, dates not used',
        ])
      @endif
    </div>

    {{-- Dates --}}
    <div>
      <h2 class="mb-3 text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">Period</h2>
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label for="email-start" class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">From</label>
          <input id="email-start" type="date" name="start" x-model="start" required class="{{ $field }}" style="{{ $fieldCss }}">
        </div>
        <div>
          <label for="email-end" class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">To</label>
          <input id="email-end" type="date" name="end" x-model="end" required class="{{ $field }}" style="{{ $fieldCss }}">
        </div>
      </div>
      <div class="mt-3 flex flex-wrap gap-2">
        @foreach($quick as $label => [$qs, $qe])
          <button type="button" @click="start = @js($qs->toDateString()); end = @js($qe->toDateString())"
            class="rounded-lg border border-gray-200 px-3 py-1 text-xs font-medium transition hover:border-green-400 hover:text-green-600"
            style="color:var(--text-secondary)">{{ $label }}</button>
        @endforeach
      </div>
    </div>

    {{-- Recipients --}}
    <div class="space-y-4">
      <div>
        <label for="email-recipients" class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Send to</label>
        <input id="email-recipients" type="text" name="recipients" value="{{ $recipients }}" required
          placeholder="manager@example.com, owner@example.com" class="{{ $field }}" style="{{ $fieldCss }}">
        <p class="mt-1 text-xs" style="color:var(--text-secondary)">Separate several addresses with commas. Up to 20.</p>
      </div>
      <div>
        <label for="email-note" class="mb-1 block text-xs font-semibold" style="color:var(--text-secondary)">Message (optional)</label>
        <textarea id="email-note" name="note" rows="3" maxlength="1000" class="{{ $field }}" style="{{ $fieldCss }}">{{ old('note') }}</textarea>
      </div>
    </div>

    <div class="flex justify-end border-t pt-4" style="border-color:var(--card-border)">
      <button type="submit" :disabled="sending" @disabled(empty($allowed))
        class="inline-flex items-center gap-2 rounded-xl px-5 py-2.5 text-sm font-semibold text-white transition-all hover:-translate-y-0.5 active:scale-95 disabled:opacity-60"
        style="background:linear-gradient(135deg,#527C42,#30553A); box-shadow:0 4px 16px rgba(168,195,142,0.25)">
        <span x-text="sending ? 'Sending…' : 'Send Email'">Send Email</span>
      </button>
    </div>
  </form>
</div>
@endsection
