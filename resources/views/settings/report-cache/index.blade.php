@extends('layouts.app')

{{--
  Settings → Report Cache Management. Data: App\Services\Reports\ReportCacheMonitor
  (overview() + reports()). To show something new, add it there and render it here.
--}}

@php
  $tz    = config('report_cache.timezone', 'Asia/Jakarta');
  $staff = app('currentStaffUser');

  $kb = fn (?int $b) => $b === null ? '—' : ($b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : number_format($b / 1024, 1) . ' KB');
  $secs = fn (?int $ms) => $ms === null ? '—' : ($ms >= 1000 ? number_format($ms / 1000, 1) . ' s' : $ms . ' ms');
  $ago = function (?int $s) {
      if ($s === null) return '';
      if ($s < 60) return 'just now';
      if ($s < 3600) return floor($s / 60) . ' min ago';
      if ($s < 86400) return floor($s / 3600) . ' h ' . floor(($s % 3600) / 60) . ' min ago';
      return floor($s / 86400) . ' d ago';
  };
  $mins = fn (int $s) => $s >= 3600 ? rtrim(rtrim(number_format($s / 3600, 1), '0'), '.') . ' h' : round($s / 60) . ' min';

  // Status colours: the same three tones as the cache-status line on report pages.
  // Always paired with a word, never colour alone.
  $good = '#7FA36B'; $warn = '#C9A24A'; $bad = '#B85A43'; $off = 'var(--text-muted)';
  $entryTone = fn (array $e) => match (true) {
      (bool) $e['failure']          => [$bad,  'Refresh failed'],
      $e['state'] === 'fresh'       => [$good, 'Fresh'],
      $e['state'] === 'stale'       => [$warn, 'Stale'],
      $e['state'] === 'expired'     => [$off,  'Expired'],
      $e['state'] === 'disabled'    => [$off,  'Caching off'],
      default                       => [$off,  'Not cached'],
  };
  $runTone = fn (string $s) => match ($s) {
      'success'   => [$good, 'Success'],
      'failed'    => [$bad,  'Failed'],
      'too-large' => [$warn, 'Too large'],
      default     => [$off,  ucfirst($s)],
  };
  $triggerLabel = ['request' => 'Page visit', 'stale-refresh' => 'Background refresh', 'manual' => 'Manual refresh', 'schedule' => 'Scheduled warm', 'console' => 'Console'];

  $o = $overview;
@endphp

@section('content')
<div class="space-y-6">

  {{-- Page header --}}
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h1 class="text-2xl font-bold" style="color:var(--text-primary)">Report Cache Management</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">
        Monitor cached reports, refresh or clear them, and review every calculation.
        <span style="color:var(--text-muted)">· {{ $o['now']->format('d M Y, H:i') }} WIB</span>
      </p>
    </div>
    <a href="{{ route('settings.reportCache', request()->query()) }}"
      class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-medium transition hover:opacity-80"
      style="background:var(--card-bg);color:var(--text-primary);border:1px solid var(--card-border)">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
      </svg>
      Reload
    </a>
  </div>

  @if(session('report_cache_notice'))
    <div class="gfs-card px-4 py-3 text-sm" style="color:var(--text-primary)">{{ session('report_cache_notice') }}</div>
  @endif

  @if(!$o['store_reachable'])
    <div class="gfs-card flex gap-3 px-4 py-3 text-sm" style="border-color:{{ $bad }}">
      <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full" style="background:{{ $bad }}" aria-hidden="true"></span>
      <div style="color:var(--text-primary)">
        <p class="font-semibold">Cache store unreachable</p>
        <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
          Reports are calculated live on every visit. If this is a new installation, run the report-cache migration
          (<code>php artisan migrate</code>, see docs/report-cache.md).
        </p>
      </div>
    </div>
  @endif

  {{-- ── System status ─────────────────────────────────────────────── --}}
  <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
    @php
      $warmState = !$o['warming'] ? [$off, 'Off', 'REPORT_CACHE_WARMING=false'] : ($o['paused'] ? [$warn, 'Paused', 'Pages are still cached when visited'] : [$good, 'On', 'Every 10 min inside processing windows']);
    @endphp

    <div class="gfs-card p-4">
      <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Caching</p>
      <p class="mt-1 flex items-center gap-2 text-lg font-bold" style="color:var(--text-primary)">
        <span class="h-2 w-2 rounded-full" style="background:{{ $o['enabled'] ? $good : $off }}" aria-hidden="true"></span>
        {{ $o['enabled'] ? 'On' : 'Off' }}
      </p>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
        {{ $o['enabled'] ? count($reports) . ' report(s) registered' : 'All reports calculate live (REPORT_CACHE_ENABLED=false)' }}
      </p>
    </div>

    <div class="gfs-card p-4">
      <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Scheduled warming</p>
      <div class="mt-1 flex items-center justify-between gap-2">
        <p class="flex items-center gap-2 text-lg font-bold" style="color:var(--text-primary)">
          <span class="h-2 w-2 rounded-full" style="background:{{ $warmState[0] }}" aria-hidden="true"></span>
          {{ $warmState[1] }}
        </p>
        @if($o['warming'] || $o['paused'])
        <form method="POST" action="{{ route('settings.reportCache.warming') }}">
          @csrf
          <input type="hidden" name="action" value="{{ $o['paused'] ? 'resume' : 'pause' }}">
          <button type="submit" class="rounded-lg px-2.5 py-1 text-xs font-medium transition hover:opacity-80"
            style="background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)">
            {{ $o['paused'] ? 'Resume' : 'Pause' }}
          </button>
        </form>
        @endif
      </div>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">{{ $warmState[2] }}</p>
    </div>

    <div class="gfs-card p-4">
      <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Cache store</p>
      <p class="mt-1 flex items-center gap-2 text-lg font-bold" style="color:var(--text-primary)">
        <span class="h-2 w-2 rounded-full" style="background:{{ $o['store_reachable'] ? $good : $bad }}" aria-hidden="true"></span>
        {{ $o['store_reachable'] ? 'Reachable' : 'Unreachable' }}
      </p>
      <p class="mt-0.5 text-xs tabular-nums" style="color:var(--text-secondary)">
        @if($o['storage'])
          {{ number_format($o['storage']['entries']) }} entries · {{ $kb($o['storage']['bytes']) }}
        @else
          Store "{{ $o['store'] }}"
        @endif
      </p>
    </div>

    <div class="gfs-card p-4">
      <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Processing window now</p>
      <p class="mt-1 text-lg font-bold" style="color:var(--text-primary)">
        {{ $o['windows'] ? implode(' + ', array_map(fn ($w) => str_replace('_', ' ', $w), $o['windows'])) : 'None' }}
      </p>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
        May warm: {{ $o['allowed_weights'] ? implode(', ', $o['allowed_weights']) . ' reports' : 'nothing' }}
      </p>
    </div>
  </div>

  {{-- ── Reports ───────────────────────────────────────────────────── --}}
  <div class="grid grid-cols-1 gap-4 2xl:grid-cols-2">
    @foreach($reports as $r)
      @php
        $p        = $r['policy'];
        $today    = $r['today'];
        $stored   = $o['storage']['by_report'][$p->key] ?? null;
        $canOpen  = $staff->hasAccess($p->permission);
        $runs24   = $r['runs_24h'];
        $okRuns   = $runs24['success'] ?? null;
      @endphp

      <section class="gfs-card overflow-hidden" aria-labelledby="rc-{{ $p->key }}">
        {{-- Card header --}}
        <div class="flex flex-wrap items-start justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
          <div>
            <h2 id="rc-{{ $p->key }}" class="text-base font-bold" style="color:var(--text-primary)">{{ $p->name }}</h2>
            <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
              <span class="font-mono">{{ $p->key }}</span> · {{ $p->strategy }}{{ $p->enabled ? '' : ' (off)' }} · {{ $p->weight }} ·
              warming {{ $p->warm['enabled'] ? 'every ' . $mins($p->warm['interval']) : 'off' }}
            </p>
          </div>
          @if($canOpen && \Illuminate\Support\Facades\Route::has($p->route))
            <a href="{{ route($p->route) }}" class="text-xs font-medium underline-offset-2 hover:underline" style="color:var(--text-secondary)">Open report →</a>
          @endif
        </div>

        <div class="space-y-5 px-5 py-4">
          {{-- Entries: today / yesterday --}}
          <div class="space-y-2">
            @foreach($r['entries'] as $label => $e)
              @php [$tone, $word] = $entryTone($e); @endphp
              <div class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl px-3 py-2.5" style="background:var(--content-bg)">
                <div class="min-w-[7rem]">
                  <p class="text-[10px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ ucfirst($label) }}</p>
                  <p class="flex items-center gap-1.5 text-sm font-semibold" style="color:var(--text-primary)">
                    <span class="h-2 w-2 rounded-full" style="background:{{ $tone }}" aria-hidden="true"></span>{{ $word }}
                  </p>
                </div>
                <div class="order-last w-full text-xs tabular-nums sm:order-none sm:w-auto sm:flex-1" style="color:var(--text-secondary)">
                  @if($e['computed_at'])
                    Calculated {{ $e['computed_at']->format('d M, H:i') }} ({{ $ago($e['age']) }})
                    · {{ $secs($e['duration_ms']) }} · {{ $kb($e['bytes']) }}
                  @else
                    Calculated on the next visit
                  @endif
                  <span style="color:var(--text-muted)">· fresh {{ $mins($e['window']['fresh']) }}, stale up to {{ $mins($e['window']['max_stale']) }}</span>
                  @if($e['failure'])
                    <p class="mt-0.5" style="color:{{ $bad }}">{{ $e['failure']['message'] ?? 'The last refresh failed' }}</p>
                  @endif
                </div>
                <div class="ml-auto flex items-center gap-1.5 sm:ml-0">
                  @if($canOpen && $o['enabled'] && $p->enabled)
                    <form method="POST" action="{{ route('reportCache.refresh') }}">
                      @csrf
                      <input type="hidden" name="report" value="{{ $p->key }}">
                      <input type="hidden" name="from" value="{{ $e['params']['from'] ?? '' }}">
                      <input type="hidden" name="to" value="{{ $e['params']['to'] ?? '' }}">
                      <button type="submit" class="rounded-lg px-2.5 py-1 text-xs font-medium transition hover:opacity-80"
                        style="background:var(--card-bg);color:var(--text-primary);border:1px solid var(--card-border)"
                        title="Recalculate now from Quinos">Refresh</button>
                    </form>
                  @endif
                  @if($e['computed_at'] || $e['failure'])
                    <form method="POST" action="{{ route('settings.reportCache.clear') }}">
                      @csrf
                      <input type="hidden" name="report" value="{{ $p->key }}">
                      <input type="hidden" name="scope" value="entry">
                      <input type="hidden" name="from" value="{{ $e['params']['from'] ?? '' }}">
                      <input type="hidden" name="to" value="{{ $e['params']['to'] ?? '' }}">
                      <button type="submit" class="rounded-lg px-2.5 py-1 text-xs font-medium transition hover:opacity-80"
                        style="color:var(--text-secondary)" title="Remove this entry; it is recalculated on the next visit">Clear</button>
                    </form>
                  @endif
                </div>
              </div>
            @endforeach
          </div>

          {{-- Today: share served from cache --}}
          <div>
            <div class="flex items-baseline justify-between gap-2">
              <p class="text-xs font-semibold" style="color:var(--text-primary)">Served from cache today</p>
              <p class="text-sm font-bold tabular-nums" style="color:var(--text-primary)">
                {{ $today['ratio'] === null ? '—' : round($today['ratio'] * 100) . '%' }}
              </p>
            </div>
            <div class="mt-1.5 h-2 overflow-hidden rounded-full" style="background:var(--content-bg)"
              role="meter" aria-label="Served from cache today" aria-valuemin="0" aria-valuemax="100"
              aria-valuenow="{{ $today['ratio'] === null ? 0 : round($today['ratio'] * 100) }}">
              <div class="h-full rounded-full" style="width:{{ $today['ratio'] === null ? 0 : round($today['ratio'] * 100) }}%;background:{{ $good }}"></div>
            </div>
            <p class="mt-1 text-xs tabular-nums" style="color:var(--text-muted)">
              @if($today['total'] === null)
                Counters unavailable
              @else
                {{ $today['hit'] }} fresh · {{ $today['stale'] }} stale · {{ $today['miss'] }} calculated
              @endif
            </p>
          </div>

          {{-- Last 7 days + last 24 h --}}
          <div class="grid grid-cols-1 gap-4 md:grid-cols-[1fr_auto] md:gap-6">
            <div class="overflow-x-auto">
              <table class="w-full text-xs tabular-nums">
                <caption class="sr-only">{{ $p->name }}: visits per day</caption>
                <thead>
                  <tr class="text-left text-[10px] font-semibold uppercase tracking-wider whitespace-nowrap" style="color:var(--text-muted);border-bottom:1px solid var(--card-border)">
                    <th class="py-1.5 pr-3 font-semibold">Day</th>
                    <th class="py-1.5 pr-3 text-right font-semibold">Fresh</th>
                    <th class="py-1.5 pr-3 text-right font-semibold">Stale</th>
                    <th class="py-1.5 pr-3 text-right font-semibold">Calculated</th>
                    <th class="py-1.5 text-right font-semibold">From cache</th>
                  </tr>
                </thead>
                <tbody>
                  @foreach(array_reverse($r['daily']) as $d)
                    <tr style="color:var(--text-secondary)">
                      <td class="py-1 pr-3 whitespace-nowrap">{{ \Carbon\Carbon::parse($d['date'])->format('D d M') }}</td>
                      <td class="py-1 pr-3 text-right">{{ $d['hit'] ?? '—' }}</td>
                      <td class="py-1 pr-3 text-right">{{ $d['stale'] ?? '—' }}</td>
                      <td class="py-1 pr-3 text-right">{{ $d['miss'] ?? '—' }}</td>
                      <td class="py-1 text-right font-medium" style="color:var(--text-primary)">{{ $d['ratio'] === null ? '—' : round($d['ratio'] * 100) . '%' }}</td>
                    </tr>
                  @endforeach
                </tbody>
              </table>
            </div>

            <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-xs md:w-56 md:grid-cols-1 md:border-l md:pl-5" style="border-color:var(--card-border)">
              <div>
                <dt style="color:var(--text-muted)">Calculations, last 24 h</dt>
                <dd class="font-semibold tabular-nums" style="color:var(--text-primary)">
                  {{ (int) ($okRuns->n ?? 0) }} ok
                  @if(($runs24['failed']->n ?? 0) > 0)
                    · <span style="color:{{ $bad }}">{{ (int) $runs24['failed']->n }} failed</span>
                  @endif
                </dd>
              </div>
              <div>
                <dt style="color:var(--text-muted)">Calc time avg / max</dt>
                <dd class="font-semibold tabular-nums" style="color:var(--text-primary)">
                  {{ $okRuns ? $secs((int) round($okRuns->avg_ms)) . ' / ' . $secs((int) $okRuns->max_ms) : '—' }}
                </dd>
              </div>
              <div>
                <dt style="color:var(--text-muted)">Stored entries</dt>
                <dd class="font-semibold tabular-nums" style="color:var(--text-primary)">
                  {{ $stored ? ($stored['entries'] ? $stored['entries'] . ' · ' . $kb($stored['bytes']) : 'None') : '—' }}
                </dd>
              </div>
              <div>
                <dt style="color:var(--text-muted)">Last failure</dt>
                <dd class="font-semibold" style="color:var(--text-primary)">
                  @if($r['last_failure'])
                    <span title="{{ $r['last_failure']->message }}">{{ $r['last_failure']->finished_at?->timezone($tz)->format('d M, H:i') }}</span>
                  @else
                    None
                  @endif
                </dd>
              </div>
            </dl>
          </div>

          @if($stored && $stored['entries'] > 0)
            <div class="flex flex-wrap items-center justify-between gap-2 border-t pt-3" style="border-color:var(--card-border)">
              <p class="text-xs" style="color:var(--text-muted)">Clearing removes every stored date range; each is recalculated on its next visit.</p>
              <form method="POST" action="{{ route('settings.reportCache.clear') }}"
                onsubmit="return confirm('Clear all {{ $stored['entries'] }} cached entries of {{ $p->name }}?')">
                @csrf
                <input type="hidden" name="report" value="{{ $p->key }}">
                <input type="hidden" name="scope" value="all">
                <button type="submit" class="rounded-lg px-2.5 py-1 text-xs font-medium transition hover:opacity-80"
                  style="color:{{ $bad }};border:1px solid var(--card-border)">Clear all entries</button>
              </form>
            </div>
          @endif
        </div>
      </section>
    @endforeach
  </div>

  {{-- ── Run history ───────────────────────────────────────────────── --}}
  <section class="gfs-card overflow-hidden" aria-labelledby="rc-history">
    <div class="flex flex-wrap items-end justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
      <div>
        <h2 id="rc-history" class="text-base font-bold" style="color:var(--text-primary)">Calculation history</h2>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
          Every calculation, skip and failure. Timings and sizes only. Kept {{ config('report_cache.limits.run_retention_days', 30) }} days.
        </p>
      </div>
      <form method="GET" action="{{ route('settings.reportCache') }}" class="flex flex-wrap items-center gap-2">
        @php $sel = 'rounded-lg px-2.5 py-1.5 text-xs outline-none'; $selStyle = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)'; @endphp
        <label class="sr-only" for="rc-f-report">Report</label>
        <select id="rc-f-report" name="report" class="{{ $sel }}" style="{{ $selStyle }}">
          <option value="">All reports</option>
          @foreach($reports as $r)
            <option value="{{ $r['policy']->key }}" @selected(($filters['report'] ?? '') === $r['policy']->key)>{{ $r['policy']->name }}</option>
          @endforeach
        </select>
        <label class="sr-only" for="rc-f-status">Status</label>
        <select id="rc-f-status" name="status" class="{{ $sel }}" style="{{ $selStyle }}">
          <option value="">All statuses</option>
          @foreach($statuses as $s)
            <option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ $runTone($s)[1] }}</option>
          @endforeach
        </select>
        <label class="sr-only" for="rc-f-trigger">Trigger</label>
        <select id="rc-f-trigger" name="trigger" class="{{ $sel }}" style="{{ $selStyle }}">
          <option value="">All triggers</option>
          @foreach($triggers as $t)
            <option value="{{ $t }}" @selected(($filters['trigger'] ?? '') === $t)>{{ $triggerLabel[$t] ?? $t }}</option>
          @endforeach
        </select>
        <button type="submit" class="rounded-lg bg-green-600 px-3 py-1.5 text-xs font-medium text-white transition hover:bg-green-700">Apply</button>
        @if(array_filter($filters))
          <a href="{{ route('settings.reportCache') }}" class="text-xs underline-offset-2 hover:underline" style="color:var(--text-secondary)">Reset</a>
        @endif
      </form>
    </div>

    @if($runs === null)
      <p class="px-5 py-10 text-center text-sm" style="color:var(--text-muted)">Run history is unavailable (the report-cache tables have not been migrated yet).</p>
    @elseif($runs->isEmpty())
      <p class="px-5 py-10 text-center text-sm" style="color:var(--text-muted)">No calculations recorded{{ array_filter($filters) ? ' for these filters' : ' yet' }}.</p>
    @else
      <div class="overflow-x-auto">
        <table class="min-w-[760px] w-full text-sm">
          <thead>
            <tr class="text-left text-[10px] font-semibold uppercase tracking-wider whitespace-nowrap"
              style="background:var(--content-bg); border-bottom:2px solid var(--card-border); color:var(--text-muted)">
              <th class="px-4 py-3 w-32">Finished</th>
              <th class="px-4 py-3">Report</th>
              <th class="px-4 py-3 w-28">Status</th>
              <th class="px-4 py-3 w-36">Trigger</th>
              <th class="px-4 py-3 w-40">Date range</th>
              <th class="px-4 py-3 w-20 text-right">Time</th>
              <th class="px-4 py-3 w-20 text-right">Size</th>
            </tr>
          </thead>
          <tbody class="divide-y" style="border-color:var(--card-border)">
            @foreach($runs as $run)
              @php
                [$tone, $word] = $runTone($run->status);
                $name = $reports ? (collect($reports)->first(fn ($x) => $x['policy']->key === $run->report_key)['policy']->name ?? $run->report_key) : $run->report_key;
                $at   = ($run->finished_at ?? $run->created_at)?->timezone($tz);
              @endphp
              <tr class="align-top">
                <td class="px-4 py-2.5 whitespace-nowrap">
                  <p class="text-xs font-medium tabular-nums" style="color:var(--text-primary)">{{ $at?->format('d/m/Y') }}</p>
                  <p class="text-[10px] tabular-nums" style="color:var(--text-muted)">{{ $at?->format('H:i:s') }} WIB</p>
                </td>
                <td class="px-4 py-2.5">
                  <p class="text-xs font-semibold" style="color:var(--text-primary)">{{ $name }}</p>
                  @if($run->message)
                    <p class="mt-0.5 text-[11px] leading-snug" style="color:{{ $run->status === 'failed' ? $bad : 'var(--text-muted)' }}">{{ $run->message }}</p>
                  @endif
                </td>
                <td class="px-4 py-2.5 whitespace-nowrap">
                  <p class="flex items-center gap-1.5 text-xs font-medium" style="color:var(--text-primary)">
                    <span class="h-1.5 w-1.5 rounded-full" style="background:{{ $tone }}" aria-hidden="true"></span>{{ $word }}
                  </p>
                </td>
                <td class="px-4 py-2.5 text-xs" style="color:var(--text-secondary)">
                  {{ $triggerLabel[$run->trigger] ?? $run->trigger }}
                  @if($run->staff_user_id)
                    <p class="text-[10px]" style="color:var(--text-muted)">{{ $staffNames[$run->staff_user_id] ?? 'Staff #' . $run->staff_user_id }}</p>
                  @endif
                </td>
                <td class="px-4 py-2.5 whitespace-nowrap text-xs tabular-nums" style="color:var(--text-secondary)">
                  @if($run->date_from)
                    {{ $run->date_from->format('d M Y') }}@if($run->date_to && !$run->date_to->equalTo($run->date_from)) – {{ $run->date_to->format('d M Y') }}@endif
                  @else
                    —
                  @endif
                </td>
                <td class="px-4 py-2.5 text-right text-xs tabular-nums" style="color:var(--text-primary)">{{ $secs($run->duration_ms) }}</td>
                <td class="px-4 py-2.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $kb($run->payload_bytes) }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      @if($runs->hasPages())
        <div class="border-t px-4 py-3" style="border-color:var(--card-border)">{{ $runs->links() }}</div>
      @endif
    @endif
  </section>

</div>
@endsection
