@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-4xl space-y-6 px-4 py-6">

  <div class="flex flex-wrap items-start justify-between gap-3">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--text-primary)">Scheduled Report Emails</h1>
      <p class="mt-1 text-sm" style="color:var(--text-secondary)">
        Each schedule sends its own reports to its own people, e.g. a daily sales pack for the owner
        and a weekly purchasing pack for the purchasing team.
      </p>
    </div>
    <div class="flex items-center gap-2">
    <a href="{{ route('settings.reportSchedule.history') }}"
      class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50"
      style="color:var(--text-primary)">Send History</a>
    <a href="{{ route('settings.reportSchedule.create') }}"
      class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold text-white transition-all hover:-translate-y-0.5 active:scale-95"
      style="background:linear-gradient(135deg,#527C42,#30553A); box-shadow:0 4px 16px rgba(168,195,142,0.25)">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
      New Schedule
    </a>
    </div>
  </div>

  @forelse($schedules as $s)
    @php
      [$pFrom, $pTo] = $s->range();
      $keys = $s->reportKeys();
    @endphp
    <div class="gfs-card p-5 {{ $s->enabled ? '' : 'opacity-70' }}">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <div class="flex items-center gap-2">
            <h2 class="font-semibold" style="color:var(--text-primary)">{{ $s->name }}</h2>
            <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $s->enabled ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-500' }}">
              {{ $s->enabled ? 'ON' : 'OFF' }}
            </span>
          </div>
          <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">
            {{ $s->whenLabel() }} · {{ $periods[$s->period] ?? $s->period }}
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <form method="POST" action="{{ route('settings.reportSchedule.toggle', $s) }}">
            @csrf @method('PATCH')
            <button type="submit" role="switch" aria-checked="{{ $s->enabled ? 'true' : 'false' }}" title="Turn {{ $s->enabled ? 'off' : 'on' }}"
              class="relative inline-flex h-6 w-11 items-center rounded-full transition {{ $s->enabled ? 'bg-green-600' : 'bg-gray-300' }}">
              <span class="sr-only">Turn {{ $s->enabled ? 'off' : 'on' }}</span>
              <span class="inline-block h-4 w-4 rounded-full bg-white shadow transition {{ $s->enabled ? 'translate-x-6' : 'translate-x-1' }}"></span>
            </button>
          </form>
          <form method="POST" action="{{ route('settings.reportSchedule.run', $s) }}" x-data="{ sending: false }" @submit="sending = true">
            @csrf
            <button type="submit" :disabled="sending"
              class="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium transition hover:bg-gray-50 disabled:opacity-60"
              style="color:var(--text-primary)">
              <span x-text="sending ? 'Sending…' : 'Send now'">Send now</span>
            </button>
          </form>
          <a href="{{ route('settings.reportSchedule.history', ['schedule' => $s->id]) }}"
            class="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium transition hover:bg-gray-50"
            style="color:var(--text-primary)">History</a>
          <a href="{{ route('settings.reportSchedule.edit', $s) }}"
            class="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium transition hover:bg-gray-50"
            style="color:var(--text-primary)">Edit</a>
          <form method="POST" action="{{ route('settings.reportSchedule.destroy', $s) }}"
            onsubmit="return confirm(@js('Delete the schedule "' . $s->name . '"?'))">
            @csrf @method('DELETE')
            <button type="submit" class="rounded-xl border border-red-200 bg-white px-3 py-1.5 text-xs font-medium text-red-600 transition hover:bg-red-50">
              Delete
            </button>
          </form>
        </div>
      </div>

      <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
        <div>
          <dt class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Send to</dt>
          <dd class="mt-0.5 break-words" style="color:var(--text-primary)">{{ $s->recipients }}</dd>
        </div>
        <div>
          <dt class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Reports ({{ count($keys) }})</dt>
          <dd class="mt-1 flex flex-wrap gap-1">
            @foreach($keys as $k)
              <span class="rounded-md bg-slate-100 px-1.5 py-0.5 text-xs" style="color:var(--text-secondary)">{{ $reports[$k]['label'] }}</span>
            @endforeach
          </dd>
        </div>
        <div>
          <dt class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">If sent today, covers</dt>
          <dd class="mt-0.5" style="color:var(--text-primary)">
            {{ $pFrom->format('d M Y') }}{{ $pFrom->isSameDay($pTo) ? '' : ' – ' . $pTo->format('d M Y') }}
          </dd>
        </div>
      </dl>

      <p class="mt-3 border-t pt-3 text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
        Last run: {{ $s->last_result ?: 'not run yet' }}
        · Last 30 days: {{ $s->sent_30d }} accepted
        @if($s->failed_30d)
          · <span class="text-red-600">{{ $s->failed_30d }} failed</span>
        @endif
        @if($s->unknown_30d)
          · <span class="text-amber-800" title="The mail service may have accepted these: they are not resent automatically.">{{ $s->unknown_30d }} outcome unknown</span>
        @endif
      </p>
    </div>
  @empty
    <div class="gfs-card flex flex-col items-center gap-3 py-14 text-center">
      <p class="text-sm font-medium" style="color:var(--text-primary)">No scheduled emails yet.</p>
      <p class="max-w-md text-sm" style="color:var(--text-secondary)">
        Create one schedule per group of people, e.g. "Owner – Daily Sales" or "Purchasing – Weekly".
      </p>
      <a href="{{ route('settings.reportSchedule.create') }}"
        class="rounded-xl bg-green-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-green-700">New Schedule</a>
    </div>
  @endforelse

  <p class="text-xs" style="color:var(--text-muted)">
    Automatic sending needs the Laravel scheduler running on the server
    (<code>php artisan schedule:run</code> every minute), the same as the Cost Alert.
    "Send now" works without it.
  </p>
</div>
@endsection
