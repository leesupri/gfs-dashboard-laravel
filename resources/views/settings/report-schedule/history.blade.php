@extends('layouts.app')

@section('content')
@php
  $field = 'w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm transition focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100';
  $label = 'mb-1 block text-xs font-semibold uppercase tracking-wider';
  $fmtSize = fn ($b) => $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : number_format(max(1, $b / 1024)) . ' KB';
@endphp
<div class="space-y-6">

  <div class="flex flex-wrap items-start justify-between gap-3">
    <div>
      <a href="{{ route('settings.reportSchedule') }}" class="text-xs font-medium hover:text-green-600" style="color:var(--text-muted)">← Scheduled Report Emails</a>
      <h1 class="mt-1 text-2xl font-bold" style="color:var(--text-primary)">Report Email History</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">Every report email sent, one line per recipient. Kept for one year. "Accepted" means the mail service accepted it, not that it reached the inbox; "Outcome unknown" needs checking with the recipient; "Failed" was not sent.</p>
    </div>
  </div>

  {{-- Filters --}}
  <form method="GET" action="{{ route('settings.reportSchedule.history') }}" class="gfs-card p-5">
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
      <label class="block">
        <span class="{{ $label }}" style="color:var(--text-muted)">Schedule</span>
        <select name="schedule" class="{{ $field }}">
          <option value="">All</option>
          <option value="manual" @selected($filters['schedule'] === 'manual')>Manual sends (Email button / page)</option>
          @foreach($schedules as $sc)
            <option value="{{ $sc->id }}" @selected($filters['schedule'] === (string) $sc->id)>{{ $sc->name }}</option>
          @endforeach
        </select>
      </label>
      <label class="block">
        <span class="{{ $label }}" style="color:var(--text-muted)">Status</span>
        <select name="status" class="{{ $field }}">
          <option value="">All</option>
          <option value="sent" @selected($filters['status'] === 'sent')>Accepted</option>
          <option value="failed" @selected($filters['status'] === 'failed')>Failed</option>
          <option value="unknown" @selected($filters['status'] === 'unknown')>Outcome unknown</option>
        </select>
      </label>
      <label class="block">
        <span class="{{ $label }}" style="color:var(--text-muted)">From</span>
        <input type="date" name="start" value="{{ $filters['start'] }}" class="{{ $field }}">
      </label>
      <label class="block">
        <span class="{{ $label }}" style="color:var(--text-muted)">To</span>
        <input type="date" name="end" value="{{ $filters['end'] }}" class="{{ $field }}">
      </label>
      <label class="block">
        <span class="{{ $label }}" style="color:var(--text-muted)">Recipient</span>
        <input type="text" name="q" value="{{ $filters['q'] }}" placeholder="email contains…" class="{{ $field }}">
      </label>
    </div>
    <div class="mt-4 flex justify-end gap-2 border-t border-gray-100 pt-4">
      <a href="{{ route('settings.reportSchedule.history') }}"
        class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50"
        style="color:var(--text-secondary)">Reset</a>
      <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-green-700">Apply</button>
    </div>
  </form>

  {{-- Table --}}
  <div class="gfs-card overflow-hidden">
    @if($logs->isEmpty())
      <p class="py-16 text-center text-sm" style="color:var(--text-muted)">No report emails for these filters.</p>
    @else
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="text-left text-[10px] font-semibold uppercase tracking-wider"
              style="background:var(--content-bg); border-bottom:2px solid var(--card-border); color:var(--text-muted)">
              <th class="px-4 py-3">Time</th>
              <th class="px-4 py-3">Schedule</th>
              <th class="px-4 py-3">Recipient</th>
              <th class="px-4 py-3">Reports</th>
              <th class="px-4 py-3">Period</th>
              <th class="px-4 py-3">Status</th>
            </tr>
          </thead>
          <tbody class="divide-y" style="border-color:var(--card-border)">
            @foreach($logs as $log)
              <tr class="align-top transition-colors hover:bg-gray-50/60">
                <td class="whitespace-nowrap px-4 py-3">
                  <p class="font-medium tabular-nums" style="color:var(--text-primary)">{{ $log->created_at->format('d M Y') }}</p>
                  <p class="text-xs tabular-nums" style="color:var(--text-muted)">{{ $log->created_at->format('H:i') }}</p>
                </td>
                <td class="px-4 py-3">
                  @if($log->source === 'schedule')
                    @if($log->schedule)
                      <a href="{{ route('settings.reportSchedule.history', ['schedule' => $log->report_schedule_id] + request()->except(['schedule', 'page'])) }}"
                        class="font-medium hover:text-green-600" style="color:var(--text-primary)">{{ $log->schedule_name }}</a>
                    @else
                      <span class="font-medium" style="color:var(--text-primary)">{{ $log->schedule_name }}</span>
                      <span class="text-xs" style="color:var(--text-muted)">(deleted)</span>
                    @endif
                    <p class="text-xs" style="color:var(--text-muted)">{{ $log->sent_by ?: 'Automatic' }}</p>
                  @else
                    <span class="font-medium" style="color:var(--text-primary)">Manual</span>
                    <p class="text-xs" style="color:var(--text-muted)">by {{ $log->sent_by ?: '—' }}</p>
                  @endif
                </td>
                <td class="px-4 py-3 break-all" style="color:var(--text-primary)">{{ $log->recipient }}</td>
                <td class="px-4 py-3">
                  <div class="flex max-w-xs flex-wrap gap-1">
                    @foreach($log->reports ?? [] as $i => $rl)
                      @php $att = $log->attachments[$i] ?? null; @endphp
                      <span class="rounded-md bg-slate-100 px-1.5 py-0.5 text-xs" style="color:var(--text-secondary)"
                        @if($att) title="{{ $att['name'] }} · {{ $fmtSize($att['size']) }}" @endif>{{ $rl }}</span>
                    @endforeach
                  </div>
                </td>
                <td class="whitespace-nowrap px-4 py-3 text-xs" style="color:var(--text-secondary)">
                  @if($log->period_from)
                    {{ $log->period_from->format('d M Y') }}@unless($log->period_from->equalTo($log->period_to))<br>– {{ $log->period_to->format('d M Y') }}@endunless
                  @else
                    Current data
                  @endif
                </td>
                <td class="px-4 py-3">
                  @if($log->status === 'sent')
                    <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-700" title="Accepted by the mail service. Not a confirmation that it reached the inbox.">Accepted</span>
                  @elseif($log->status === 'unknown')
                    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">Outcome unknown</span>
                    <p class="mt-1 max-w-xs text-xs text-amber-800">{{ \Illuminate\Support\Str::limit($log->error, 160) }}</p>
                  @else
                    <span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-600">Failed</span>
                    <p class="mt-1 max-w-xs text-xs text-red-600">{{ \Illuminate\Support\Str::limit($log->error, 160) }}</p>
                  @endif
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      @if($logs->hasPages())
        <div class="border-t px-5 py-4" style="border-color:var(--card-border); background:var(--content-bg)">
          {{ $logs->links() }}
        </div>
      @endif
    @endif
  </div>
</div>
@endsection
