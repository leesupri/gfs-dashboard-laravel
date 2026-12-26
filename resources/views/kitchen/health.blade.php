@extends('layouts.app')

@php
  use App\Services\Kitchen\Health\KitchenStorage;
  use Illuminate\Support\Carbon;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $t = fn ($v) => $v ? Carbon::parse($v)->format('d M H:i:s') : '—';
  $tone = ['ok' => 'bg-green-500', 'warn' => 'bg-amber-500', 'bad' => 'bg-red-500', 'idle' => 'bg-gray-400'];
  $c = $r['collector'] ?? [];
  $runStyle = ['ok' => 'text-green-700', 'partial' => 'text-amber-700', 'failed' => 'text-red-700', 'refused' => 'text-red-700', 'backoff' => 'text-amber-700'];
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="System Health" icon="activity"
    subtitle="Collector performance, Quinos connection and monitoring coverage, as recorded in the application database. This page runs no Quinos query." />

  <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}">
      <div class="text-xs font-medium" style="color:var(--text-muted)">Collector status</div>
      <div class="mt-1 text-sm font-semibold" style="color:var(--text-primary)">{{ str_replace('_', ' ', ucfirst($r['status'])) }}</div>
      <div class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ ($c['consecutive_failures'] ?? 0) }} consecutive failure(s)</div>
    </div>
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}">
      <div class="text-xs font-medium" style="color:var(--text-muted)">Quinos connection</div>
      <div class="mt-1 flex items-center gap-2 text-sm font-semibold" style="color:var(--text-primary)"><span class="h-2.5 w-2.5 rounded-full {{ $tone[$connection['state']] }}" aria-hidden="true"></span>{{ $connection['label'] }}</div>
      <div class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ $connection['detail'] }}</div>
    </div>
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}">
      <div class="text-xs font-medium" style="color:var(--text-muted)">Last successful collection</div>
      <div class="mt-1 text-sm font-semibold" style="color:var(--text-primary)">{{ ($c['last_success_at'] ?? null) ? Carbon::parse($c['last_success_at'])->diffForHumans() : 'Never' }}</div>
      <div class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ $t($c['last_success_at'] ?? null) }} · last activity {{ $t($c['last_activity_at'] ?? null) }}</div>
    </div>
    <div class="{{ $card }} p-4" style="{{ $cardStyle }}">
      <div class="text-xs font-medium" style="color:var(--text-muted)">Last error</div>
      <div class="mt-1 font-mono text-sm font-semibold" style="color:var(--text-primary)">{{ $c['last_error_code'] ?? 'none' }}</div>
      <div class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ $t($c['last_error_at'] ?? null) }}@if ($c['circuit_open_since'] ?? null) · paused since {{ $t($c['circuit_open_since']) }}@endif</div>
    </div>
  </div>

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
    <x-kitchen.section title="Streams and coverage" class="lg:col-span-2" hint="Coverage ends when a stream goes {{ config('kitchen.collector.coverage_max_lag_seconds') }} s without a successful read.">
      <div class="-mx-4 overflow-x-auto sm:-mx-5">
        <table class="min-w-full text-sm">
          <thead><tr class="border-b text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
            <th class="px-4 py-2 text-left sm:px-5">Stream</th><th class="px-3 py-2 text-right">Watermark</th><th class="px-3 py-2 text-left">Last success</th><th class="px-4 py-2 text-left sm:px-5">State</th></tr></thead>
          <tbody>
            @foreach ($r['streams'] ?? [] as $name => $s)
              <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
                <td class="px-4 py-2 font-mono text-xs sm:px-5" style="color:var(--text-primary)">{{ $name }}</td>
                <td class="px-3 py-2 text-right font-mono text-xs tabular-nums" style="color:var(--text-secondary)">{{ $s['watermark'] ?? '—' }}</td>
                <td class="px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ $t($s['last_success_at']) }}@if ($s['seconds_since_success'] !== null) <span style="color:var(--text-muted)">({{ $s['seconds_since_success'] }} s ago)</span>@endif</td>
                <td class="px-4 py-2 text-xs sm:px-5" style="color:var(--text-secondary)">{{ $s['catching_up'] ? 'catching up' : (($s['seconds_since_success'] ?? PHP_INT_MAX) <= config('kitchen.collector.coverage_max_lag_seconds') ? 'monitoring' : 'not monitoring') }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      <h3 class="mt-4 text-xs font-semibold" style="color:var(--text-primary)">Coverage gaps that ended in the last 24 h</h3>
      <p class="mt-0.5 text-xs" style="color:var(--text-muted)">Each gap keeps its original start, even when it began more than a day ago. All interruptions are listed below.</p>
      @forelse ($r['coverage_gaps_24h'] ?? [] as $g)
        <div class="mt-1 flex flex-wrap items-center gap-2 text-xs" style="color:var(--text-secondary)"><x-kitchen.class-badge class="outside_coverage" /> {{ $g['stream'] }} · {{ $t($g['from']) }} – {{ $t($g['to']) }} · {{ \App\Services\Kitchen\Coverage\CoverageHistory::reasonLabel((string) ($g['reason'] ?? '')) }}</div>
      @empty
        <p class="mt-1 text-xs" style="color:var(--text-muted)">None.</p>
      @endforelse
      <h3 class="mt-4 text-xs font-semibold" style="color:var(--text-primary)">Recent coverage periods</h3>
      <ul class="mt-1 space-y-0.5 text-xs" style="color:var(--text-secondary)">
        @foreach ($periods as $p)
          <li><span class="font-mono">{{ $p->stream }}</span> · {{ $t($p->covered_from) }} – {{ $p->covered_to ? $t($p->covered_to) . ' (' . ($p->ended_reason ?? 'ended') . ')' : 'ongoing' }}</li>
        @endforeach
      </ul>
    </x-kitchen.section>

    <div class="space-y-5">
      <x-kitchen.section title="Feature flags">
        <dl class="space-y-1.5 text-sm">
          @foreach ($flags as $k => $on)
            <div class="flex justify-between gap-3"><dt style="color:var(--text-secondary)">{{ $k }}</dt><dd class="font-medium {{ $on ? 'text-amber-700' : '' }}" style="{{ $on ? '' : 'color:var(--text-muted)' }}">{{ $on ? 'On' : 'Off' }}</dd></div>
          @endforeach
        </dl>
      </x-kitchen.section>
      <x-kitchen.section title="Kitchen lines, last 24 h">
        @php $kl = $r['kitchen_lines_24h'] ?? ['routing' => [], 'matching' => [], 'observed_late' => 0]; @endphp
        <div class="space-y-1 text-xs" style="color:var(--text-secondary)">
          <div><span style="color:var(--text-muted)">Routing:</span> @forelse ($kl['routing'] as $k => $n){{ $k ?: 'none' }} {{ $n }}@if (! $loop->last), @endif @empty — @endforelse</div>
          <div><span style="color:var(--text-muted)">Matching:</span> @forelse ($kl['matching'] as $k => $n){{ $k ?: 'none' }} {{ $n }}@if (! $loop->last), @endif @empty — @endforelse</div>
          <div><span style="color:var(--text-muted)">Observed late:</span> {{ $kl['observed_late'] }}</div>
        </div>
      </x-kitchen.section>
      <x-kitchen.section title="Terminal clocks today" hint="Collector-bound offsets (terminal ahead of the portal).">
        @forelse ($r['terminal_clocks_today'] ?? [] as $tc)
          <div class="flex justify-between gap-2 text-xs" style="color:var(--text-secondary)"><span>{{ $tc['terminal'] }}</span><span class="tabular-nums">{{ $tc['offset_min'] ?? '?' }} … {{ $tc['offset_max'] ?? '?' }} s · {{ $tc['samples'] }} samples</span></div>
        @empty
          <p class="text-xs" style="color:var(--text-muted)">No samples today.</p>
        @endforelse
      </x-kitchen.section>
    </div>
  </div>

  {{-- Phase 6E.4B (Part B): every monitoring interruption, searchable. Read-only; coverage periods are never changed. --}}
  @php
    $gapState = ['current' => ['Current outage', 'bg-red-50 text-red-700 ring-red-200'], 'recovered' => ['Recovered', 'bg-gray-100 text-gray-700 ring-gray-300'],
      'paused' => ['Paused by configuration', 'bg-blue-50 text-blue-700 ring-blue-200'], 'paused_ended' => ['Pause ended', 'bg-blue-50 text-blue-700 ring-blue-200']];
    $dur = fn (int $s) => \App\Services\Kitchen\Exceptions\ExceptionRecorder::duration($s);
  @endphp
  <x-kitchen.section title="Monitoring interruptions" :count="$gaps['page']->total()" hint="Periods when the collector was not monitoring Quinos. Missing kitchen records cannot be assessed inside them.">
    <form method="get" class="mb-3 flex flex-wrap items-end gap-2 text-xs" aria-label="Search monitoring interruptions">
      <label class="flex flex-col gap-1" style="color:var(--text-muted)">From
        <input type="date" name="gap_from" value="{{ $gaps['from'] }}" class="min-h-11 sm:min-h-9 rounded-lg border px-2 py-1 text-sm" style="border-color:var(--card-border)">
      </label>
      <label class="flex flex-col gap-1" style="color:var(--text-muted)">To
        <input type="date" name="gap_to" value="{{ $gaps['to'] }}" class="min-h-11 sm:min-h-9 rounded-lg border px-2 py-1 text-sm" style="border-color:var(--card-border)">
      </label>
      <label class="flex flex-col gap-1" style="color:var(--text-muted)">State
        <select name="gap_state" class="min-h-11 sm:min-h-9 rounded-lg border px-2 py-1 text-sm" style="border-color:var(--card-border)">
          @foreach (['' => 'Any', 'current' => 'Current outage', 'recovered' => 'Recovered', 'paused' => 'Paused by configuration'] as $v => $l)
            <option value="{{ $v }}" @selected($gaps['state'] === $v)>{{ $l }}</option>
          @endforeach
        </select>
      </label>
      <label class="flex flex-col gap-1" style="color:var(--text-muted)">At least
        <select name="gap_min" class="min-h-11 sm:min-h-9 rounded-lg border px-2 py-1 text-sm" style="border-color:var(--card-border)">
          @foreach ($gaps['minutes'] as $m)
            <option value="{{ $m }}" @selected((string) $gaps['min'] === $m)>{{ $m === '0' ? 'Any length' : $dur((int) $m * 60) }}</option>
          @endforeach
        </select>
      </label>
      <button type="submit" class="inline-flex min-h-11 sm:min-h-9 items-center rounded-lg border px-3 py-1.5 text-sm font-medium hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Search</button>
    </form>
    @if ($gaps['rows'] === [])
      <p class="text-xs" style="color:var(--text-secondary)">No interruption from {{ \Illuminate\Support\Carbon::parse($gaps['from'])->format('d M Y') }} to {{ \Illuminate\Support\Carbon::parse($gaps['to'])->format('d M Y') }} matches. Widen the dates or choose any state.</p>
    @else
      <p class="mb-2 text-xs" style="color:var(--text-secondary)">{{ $gaps['page']->total() }} interruption(s), {{ $dur((int) $gaps['total_seconds']) }} in total, in the dates searched.</p>
      <ul class="divide-y" style="border-color:var(--card-border)">
        @foreach ($gaps['rows'] as $g)
          @php([$stateLabel, $stateClass] = $gapState[$g['state']] ?? [$g['state'], $gapState['recovered'][1]])
          <li class="py-2.5 text-xs" style="border-color:var(--card-border)">
            <div class="flex flex-wrap items-center gap-2">
              <span class="k-badge {{ $stateClass }}">{{ $stateLabel }}</span>
              <span class="font-medium tabular-nums" style="color:var(--text-primary)">{{ $t($g['from']) }} – {{ $g['to'] ? $t($g['to']) : 'not ended' }}</span>
              <span class="tabular-nums" style="color:var(--text-secondary)">{{ $dur((int) $g['seconds']) }}{{ $g['to'] === null ? ' so far' : '' }}</span>
              @if ($g['spans_midnight'])<span style="color:var(--text-muted)">spans midnight</span>@endif
              @if ($g['exception'])<a href="{{ route('kitchen.exceptions.show', $g['exception']->id) }}" class="inline-flex min-h-11 items-center px-1 underline sm:min-h-0 sm:px-0" style="color:var(--text-primary)">{{ $g['exception']->reference }}</a>@endif
            </div>
            <div class="mt-1" style="color:var(--text-secondary)">
              {{ implode(', ', array_map(fn ($x) => \App\Services\Kitchen\Coverage\CoverageHistory::reasonLabel($x), $g['reasons'])) }} · streams: {{ implode(', ', $g['streams']) }}
            </div>
            <div class="mt-0.5" style="color:var(--text-muted)">
              @if ($g['to'] === null)
                {{ $g['state'] === 'paused' ? 'A planned pause, not a failure. Nothing is being monitored until the collector is switched on again.' : 'Monitoring has not resumed. Absent kitchen records in this period cannot be assessed.' }}
              @else
                Collected afterwards by catch-up, not by live monitoring: {{ number_format($g['kitchen_lines']) }} kitchen record line(s) and {{ number_format($g['sales_lines']) }} sales line(s) from this period (by Quinos time, terminal clocks).
              @endif
            </div>
          </li>
        @endforeach
      </ul>
      @if ($gaps['page']->hasPages())<div class="mt-2">{{ $gaps['page']->links() }}</div>@endif
    @endif
  </x-kitchen.section>

  {{-- Phase 6D reliability (Part E): a diagnostic only. Nothing is changed on any terminal, in Windows or in Quinos. --}}
  <x-kitchen.section title="Terminal clocks compared" hint="From the order in which Quinos wrote its activity log. A diagnostic only: no clock, setting or Quinos time is changed.">
    <form method="get" class="mb-3 flex flex-wrap items-end gap-2 text-xs">
      <label class="flex flex-col gap-1" style="color:var(--text-muted)">Day
        <input type="date" name="clock_date" value="{{ $clocks['date'] ?? '' }}" class="rounded-lg border px-2 py-1 text-sm" style="border-color:var(--card-border)">
      </label>
      <button type="submit" class="rounded-lg border px-3 py-1.5 text-sm" style="border-color:var(--card-border); color:var(--text-primary)">Show</button>
    </form>
    @if ($clocks === null || ($clocks['terminals'] ?? []) === [])
      <p class="text-xs" style="color:var(--text-muted)">No activity rows stored for this day.</p>
    @else
      @php($clockLabels = ['measured' => 'Measured', 'bounded' => 'Bounded (range too wide to use)', 'one_sided' => 'One bound only', 'inconsistent' => 'Inconsistent (not used)', 'unknown' => 'Unknown', 'reference' => 'Reference'])
      <p class="mb-2 text-xs" style="color:var(--text-secondary)">Relative to <span class="font-mono">{{ $clocks['reference'] }}</span> (the terminal with most activity that day), from {{ number_format($clocks['events']) }} rows.
        A positive offset means the terminal's clock is ahead of it. Only <span class="font-medium">measured</span> offsets are used to place times on one clock (bursts and bill incidents); stored times are never changed, and durations still use the portal's own clock.</p>
      <div class="-mx-4 overflow-x-auto sm:-mx-5">
        <table class="min-w-full text-sm">
          <thead><tr class="border-b text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
            <th class="px-4 py-2 text-left sm:px-5">Terminal</th><th class="px-3 py-2 text-right">Offset</th><th class="px-3 py-2 text-right">Range</th><th class="px-3 py-2 text-right">Pairs</th><th class="px-3 py-2 text-right">Rows</th><th class="px-3 py-2 text-left">Confidence</th><th class="px-4 py-2 text-left sm:px-5">Collector bound vs portal</th></tr></thead>
          <tbody>
            @foreach ($clocks['terminals'] as $name => $tco)
              @php($cb = $clockBounds[$name] ?? null)
              <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
                <td class="px-4 py-2 font-mono text-xs sm:px-5" style="color:var(--text-primary)">{{ $name }}</td>
                <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-primary)">{{ $tco['offset'] === null ? '—' : sprintf('%+d s', $tco['offset']) }}</td>
                <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $tco['confidence'] === 'reference' ? '—' : (($tco['lo'] === null ? '?' : sprintf('%+d', $tco['lo'])) . ' … ' . ($tco['hi'] === null ? '?' : sprintf('%+d', $tco['hi'])) . ' s') }}</td>
                <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $tco['pairs_below'] }} / {{ $tco['pairs_above'] }}</td>
                <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ number_format($tco['events']) }}</td>
                <td class="px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ $clockLabels[$tco['confidence']] ?? $tco['confidence'] }}</td>
                <td class="px-4 py-2 text-xs tabular-nums sm:px-5" style="color:var(--text-muted)">{{ $cb === null ? 'no samples' : (($cb['min'] ?? '?') . ' … ' . ($cb['max'] ?? '?') . ' s · ' . $cb['samples'] . ' samples') }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </x-kitchen.section>

  <x-kitchen.section title="Collector runs" :count="$runs->total()" hint="Kept for 30 days.">
    <div class="-mx-4 overflow-x-auto sm:-mx-5">
      <table class="min-w-full text-sm">
        <thead><tr class="border-b text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
          <th class="px-4 py-2 text-left sm:px-5">Started</th><th class="px-3 py-2 text-left">Trigger</th><th class="px-3 py-2 text-left">Status</th><th class="px-3 py-2 text-right">Cycles</th><th class="px-3 py-2 text-right">Queries</th><th class="px-3 py-2 text-right">Duration</th><th class="px-4 py-2 text-left sm:px-5">Error</th></tr></thead>
        <tbody>
          @forelse ($runs as $run)
            <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
              <td class="whitespace-nowrap px-4 py-2 text-xs sm:px-5" style="color:var(--text-secondary)">{{ $t($run->started_at) }}</td>
              <td class="px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ $run->trigger }}</td>
              <td class="px-3 py-2 text-xs font-medium {{ $runStyle[$run->status] ?? '' }}" style="{{ isset($runStyle[$run->status]) ? '' : 'color:var(--text-secondary)' }}">{{ $run->status }}</td>
              <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $run->cycles }}{{ $run->failed_cycles ? ' (' . $run->failed_cycles . ' failed)' : '' }}</td>
              <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $run->queries }}</td>
              <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $run->duration_ms !== null ? number_format($run->duration_ms) . ' ms' : '—' }}</td>
              <td class="px-4 py-2 text-xs sm:px-5" style="color:var(--text-muted)">{{ $run->error_code ? $run->error_code . ': ' . $run->error_message : '' }}</td>
            </tr>
          @empty
            <tr><td colspan="7" class="px-5 py-4 text-center text-sm" style="color:var(--text-muted)">No collector runs recorded.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    @if ($runs->hasPages())<div class="mt-2">{{ $runs->links() }}</div>@endif
  </x-kitchen.section>

  <x-kitchen.section title="Snapshot storage" hint="Projected to the proposed {{ $storage['retention_days'] }}-day retention. {{ $storage['pruning'] }}">
    <p class="mb-2 text-sm" style="color:var(--text-primary)">
      {{ number_format($storage['totals']['rows']) }} rows{{ $storage['totals']['bytes'] !== null ? ', ' . KitchenStorage::bytes($storage['totals']['bytes']) : '' }} now ·
      @if ($storage['projection_ready'])
        about {{ number_format($storage['totals']['projected_rows']) }} rows{{ $storage['totals']['projected_bytes'] !== null ? ', ' . KitchenStorage::bytes($storage['totals']['projected_bytes']) : '' }} at {{ $storage['retention_days'] }} days
      @else
        <span style="color:var(--text-muted)">{{ $storage['projection_note'] }}</span>
      @endif
      @if ($storage['estimated'])<span class="text-xs" style="color:var(--text-muted)">(information_schema estimates)</span>@endif
    </p>
    <p class="mb-2 text-xs" style="color:var(--text-muted)">Retention is provisional ({{ $storage['retention_days'] }} days) and nothing is pruned. Whatever pruning is designed later keeps, regardless of age:
      {{ implode('; ', $storage['always_kept'] ?? []) }}.</p>
    <div class="-mx-4 overflow-x-auto sm:-mx-5">
      <table class="min-w-full text-sm">
        <thead><tr class="border-b text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
          <th class="px-4 py-2 text-left sm:px-5">Table</th><th class="px-3 py-2 text-right">Rows</th><th class="px-3 py-2 text-right">Size</th><th class="px-3 py-2 text-right" title="Shown from {{ number_format(\App\Services\Kitchen\Health\KitchenStorage::MIN_ROWS_FOR_BYTES_PER_ROW) }} rows; smaller tables are mostly page allocation.">Bytes/row</th><th class="px-3 py-2 text-right">Rows/day</th><th class="px-3 py-2 text-right">Rows at {{ $storage['retention_days'] }} d</th><th class="px-4 py-2 text-right sm:px-5">Size at {{ $storage['retention_days'] }} d</th></tr></thead>
        <tbody>
          @foreach ($storage['tables'] as $tb)
            <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
              <td class="px-4 py-1.5 font-mono text-xs sm:px-5" style="color:var(--text-primary)">{{ $tb['table'] }}</td>
              <td class="px-3 py-1.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ number_format($tb['rows']) }}</td>
              <td class="px-3 py-1.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ KitchenStorage::bytes($tb['bytes']) }}</td>
              <td class="px-3 py-1.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $tb['bytes_per_row'] !== null ? number_format($tb['bytes_per_row']) : '—' }}</td>
              <td class="px-3 py-1.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $tb['rows_per_day'] ?? '—' }}</td>
              <td class="px-3 py-1.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $tb['projected_rows'] !== null ? number_format($tb['projected_rows']) : '—' }}</td>
              <td class="px-4 py-1.5 text-right text-xs tabular-nums sm:px-5" style="color:var(--text-secondary)">{{ KitchenStorage::bytes($tb['projected_bytes']) }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </x-kitchen.section>
</div>
@endsection
