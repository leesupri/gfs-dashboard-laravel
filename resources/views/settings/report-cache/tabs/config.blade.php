{{--
  Configuration: effective limits (config/report_cache.php, clamped to the bounds shown),
  processing windows, environment switches and the safe prune. Limits are changed in the
  config file (reviewed, deployed), not here.
--}}
@php
  $limitHelp = [
      'max_payload_kb'         => 'Largest result stored. Bigger results are shown but not cached.',
      'max_entries'            => 'Entries kept per report; the oldest is removed when a new one is stored.',
      'budget_mb'              => 'All cached results together; the oldest are removed to make room.',
      'lock_seconds'           => 'Lease of the per-entry calculation lock.',
      'lock_wait_seconds'      => 'How long a visit waits for another visit calculating the same entry.',
      'warm_lock_seconds'      => 'Lease of the warming-run lock (one warming run at a time).',
      'max_query_seconds'      => 'A calculation is presumed still running this long unless Quinos shows its connection has ended.',
      'background_global_slots' => 'Background calculations at once in the whole installation (scheduled, stale refresh, manual, console). Extra work is skipped, never queued.',
      'background_light_slots' => 'Light reports calculated in the background at once (heavy: always one). Also bounded by the global limit.',
      'budget_lock_wait'       => 'How long a write waits for the budget check before giving up (shown live).',
      'manual_cooldown'        => 'Minimum time between manual refreshes of the same entry.',
      'stats_retention_days'   => 'Days of hit / miss counters kept.',
      'run_retention_days'     => 'Days of execution history kept.',
      'heartbeat_max_age'      => 'Scheduler heartbeat older than this is reported as expired (monitoring JSON: scheduler_expired).',
  ];
  $adaptiveHelp = [
      'samples'           => 'Most recent measured calculations used for the typical time (median).',
      'min_samples'       => 'Fewer measured calculations than this: the configured class is used unchanged.',
      'window_hours'      => 'Only calculations this recent are considered.',
      'moderate_ms'       => 'Typical time from which a report counts as moderate (background: heavy slot and windows).',
      'heavy_ms'          => 'Typical time from which a report counts as heavy.',
      'critical_ms'       => 'Typical time from which a report counts as critical: no background calculation while heavy reports may not run.',
      'failure_threshold' => 'Consecutive failed calculations that start a cooldown.',
      'failure_cooldown'  => 'No scheduled warming or stale refresh of that report for this long after the last failure.',
      'slow_factor'       => 'A calculation this many times slower than its report\'s typical time is a sign of a slow source.',
      'slow_ping_ms'      => 'SELECT 1 slower than this before three warming runs in a row is a sign of a slow source.',
      'slow_hold'         => 'Warming stays paused this long after the last sign of a slow source.',
      'recovery_seconds'  => 'Then only light reports are warmed, one per run, for this long.',
  ];
  $fmtLimit = fn ($v, $unit) => match ($unit) {
      'KB'  => $v >= 1024 ? rtrim(rtrim(number_format($v / 1024, 2), '0'), '.') . ' MB' : $v . ' KB',
      's'   => $mins((int) $v),
      default => number_format($v) . ' ' . $unit,
  };
  $env = [
      ['REPORT_CACHE_ENABLED', $o['enabled'] ? 'true' : 'false', 'Master switch; false = every report calculates live'],
      ['REPORT_CACHE_WARMING', $o['warming'] ? 'true' : 'false', 'Scheduled warming (also needs a report with warming on)'],
      ['REPORT_CACHE_STORE', $o['store'], 'Cache store (database driver on the app DB; no Redis needed)'],
      ['REPORT_CACHE_TIMEZONE', $tz, 'Business-date timezone'],
  ];
@endphp

<div class="grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">

  <section class="gfs-card overflow-hidden" aria-labelledby="rc-limits">
    <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
      <h2 id="rc-limits" class="text-base font-bold" style="color:var(--text-primary)">Resource limits</h2>
      <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
        Effective values from config/report_cache.php. Any value outside its bounds is clamped, so a typo cannot remove a limit.
      </p>
    </div>
    <div class="overflow-x-auto">
      <table class="min-w-[640px] w-full text-sm">
        <thead>
          <tr class="text-left text-[10px] font-semibold uppercase tracking-wider whitespace-nowrap"
            style="background:var(--content-bg); border-bottom:2px solid var(--card-border); color:var(--text-muted)">
            <th class="px-4 py-3">Limit</th>
            <th class="px-4 py-3 w-28 text-right">Effective</th>
            <th class="px-4 py-3 w-28 text-right">Default</th>
            <th class="px-4 py-3 w-40 text-right">Allowed range</th>
          </tr>
        </thead>
        <tbody class="divide-y" style="border-color:var(--card-border)">
          @foreach($bounds as $name => [$default, $min, $max, $unit])
            <tr class="align-top">
              <td class="px-4 py-2.5">
                <p class="font-mono text-xs font-semibold" style="color:var(--text-primary)">{{ $name }}</p>
                <p class="mt-0.5 text-[11px] leading-snug" style="color:var(--text-muted)">{{ $limitHelp[$name] ?? '' }}</p>
              </td>
              <td class="px-4 py-2.5 text-right text-xs font-semibold tabular-nums" style="color:var(--text-primary)">
                {{ $fmtLimit($limits[$name] ?? $default, $unit) }}
                @if(($limits[$name] ?? $default) !== $default)
                  <span class="ml-1 inline-block h-1.5 w-1.5 rounded-full align-middle" style="background:{{ $warn }}" title="Differs from the default" aria-label="differs from default"></span>
                @endif
              </td>
              <td class="px-4 py-2.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $fmtLimit($default, $unit) }}</td>
              <td class="px-4 py-2.5 text-right text-xs tabular-nums whitespace-nowrap" style="color:var(--text-muted)">{{ $fmtLimit($min, $unit) }} – {{ $fmtLimit($max, $unit) }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </section>

  <section class="gfs-card overflow-hidden xl:col-span-2 xl:row-start-2" aria-labelledby="rc-adaptive">
    <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
      <h2 id="rc-adaptive" class="text-base font-bold" style="color:var(--text-primary)">
        Adaptive protection
        <span class="ml-2 align-middle text-[10px] font-semibold uppercase tracking-wider" style="color:{{ $adaptive['enabled'] ? $good : $off }}">{{ $adaptive['enabled'] ? 'On' : 'Off' }}</span>
      </h2>
      <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
        Background work only, never a visitor's page. Classes come from each report's own recent calculation times and only ever make a report more restrictive than configured.
        Set in config/report_cache.php "adaptive" (REPORT_CACHE_ADAPTIVE switches it off); clamped to the ranges shown.
      </p>
    </div>
    <div class="overflow-x-auto">
      <table class="min-w-[640px] w-full text-sm">
        <thead>
          <tr class="text-left text-[10px] font-semibold uppercase tracking-wider whitespace-nowrap"
            style="background:var(--content-bg); border-bottom:2px solid var(--card-border); color:var(--text-muted)">
            <th class="px-4 py-3">Setting</th>
            <th class="px-4 py-3 w-28 text-right">Effective</th>
            <th class="px-4 py-3 w-28 text-right">Default</th>
            <th class="px-4 py-3 w-40 text-right">Allowed range</th>
          </tr>
        </thead>
        <tbody class="divide-y" style="border-color:var(--card-border)">
          @foreach($adaptiveBounds as $name => [$default, $min, $max, $unit])
            <tr class="align-top">
              <td class="px-4 py-2.5">
                <p class="font-mono text-xs font-semibold" style="color:var(--text-primary)">{{ $name }}</p>
                <p class="mt-0.5 text-[11px] leading-snug" style="color:var(--text-muted)">{{ $adaptiveHelp[$name] ?? '' }}</p>
              </td>
              <td class="px-4 py-2.5 text-right text-xs font-semibold tabular-nums" style="color:var(--text-primary)">
                {{ $fmtLimit($adaptive[$name] ?? $default, $unit) }}
                @if(($adaptive[$name] ?? $default) !== $default)
                  <span class="ml-1 inline-block h-1.5 w-1.5 rounded-full align-middle" style="background:{{ $warn }}" title="Differs from the default" aria-label="differs from default"></span>
                @endif
              </td>
              <td class="px-4 py-2.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $fmtLimit($default, $unit) }}</td>
              <td class="px-4 py-2.5 text-right text-xs tabular-nums whitespace-nowrap" style="color:var(--text-muted)">{{ $fmtLimit($min, $unit) }} – {{ $fmtLimit($max, $unit) }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </section>

  <div class="space-y-4">
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-prune" x-data="{ open: false }">
      <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-prune" class="text-base font-bold" style="color:var(--text-primary)">Safe prune</h2>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
          Also runs nightly at 03:40 (reports:prune-cache). Removes only report-cache records; never live locks,
          running calculations, sessions or other cached data. There is no "clear everything".
        </p>
      </div>
      <div class="px-5 py-4">
        @if($prune === null)
          <p class="text-sm" style="color:var(--text-muted)">The prune preview is unavailable (cache store unreachable).</p>
        @else
          @php
            $rows = [
                'Expired records'                                  => $prune['expired_entries'],
                'Expired locks'                                    => $prune['expired_locks'],
                "Entries over {$prune['max_entries']} per report"  => count($prune['excess']),
                "Entries over the {$prune['budget_mb']} MB budget" => count($prune['over_budget']),
                'Meta records without an entry'                    => count($prune['orphan_meta']),
                "History older than {$prune['retention_days']} days" => $prune['old_runs'],
            ];
            $total = array_sum($rows);
          @endphp
          @if($prune['untracked'] ?? 0)
            <p class="mb-2 text-xs" style="color:var(--text-secondary)">
              {{ number_format($prune['untracked']) }} older entr{{ $prune['untracked'] === 1 ? 'y is' : 'ies are' }} not yet counted in the budget;
              pruning adds {{ $prune['untracked'] === 1 ? 'it' : 'them' }} (oldest-first for eviction) without removing anything else.
            </p>
          @endif
          <dl class="space-y-1.5 text-xs">
            @foreach($rows as $what => $n)
              <div class="flex items-center justify-between gap-3">
                <dt style="color:var(--text-secondary)">{{ $what }}</dt>
                <dd class="font-semibold tabular-nums" style="color:{{ $n ? 'var(--text-primary)' : 'var(--text-muted)' }}">{{ number_format($n) }}</dd>
              </div>
            @endforeach
          </dl>
          <form method="POST" action="{{ route('settings.reportCache.prune') }}" class="mt-4 flex items-center justify-between gap-3"
            onsubmit="return confirm('{{ $total ? "Remove the {$total} record(s) listed" : 'Count the older entries in the budget' }}?')">
            @csrf
            <p class="text-[11px]" style="color:var(--text-muted)">Preview measured now; recounted when you prune.</p>
            <button type="submit" class="{{ $btn }}" style="{{ $btnStyle }}" @disabled($total === 0 && !($prune['untracked'] ?? 0))>Prune now</button>
          </form>
        @endif
      </div>
    </section>

    <section class="gfs-card overflow-hidden" aria-labelledby="rc-windows">
      <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-windows" class="text-base font-bold" style="color:var(--text-primary)">Processing windows (WIB)</h2>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
          Apply to every warming run, forced or not. Heavy reports only warm where allowed. The only override is
          <code>reports:warm-cache --report=… --allow-peak</code> on the server, recorded in the audit log.
        </p>
      </div>
      <dl class="divide-y text-xs" style="border-color:var(--card-border)">
        @foreach(config('report_cache.windows', []) as $name => $w)
          <div class="flex items-center justify-between gap-3 px-5 py-2">
            <dt class="font-medium" style="color:var(--text-primary)">
              {{ ucfirst(str_replace('_', ' ', $name)) }}
              @if(in_array($name, $o['windows'], true))
                <span class="ml-1 rounded-full px-1.5 py-0.5 text-[10px] font-semibold" style="background:rgba(127,163,107,.18);color:var(--text-primary)">now</span>
              @endif
            </dt>
            <dd class="tabular-nums" style="color:var(--text-secondary)">
              {{ $w['from'] ?? '?' }}–{{ $w['to'] ?? '?' }} · {{ implode(', ', $w['allow'] ?? []) }}{{ !empty($w['requires_eod_closed']) ? ' · after EOD' : '' }}
            </dd>
          </div>
        @endforeach
      </dl>
    </section>

    <section class="gfs-card overflow-hidden" aria-labelledby="rc-env">
      <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-env" class="text-base font-bold" style="color:var(--text-primary)">Environment switches</h2>
      </div>
      <dl class="divide-y text-xs" style="border-color:var(--card-border)">
        @foreach($env as [$var, $val, $help])
          <div class="px-5 py-2">
            <div class="flex items-center justify-between gap-3">
              <dt class="font-mono font-semibold" style="color:var(--text-primary)">{{ $var }}</dt>
              <dd class="font-mono tabular-nums" style="color:var(--text-secondary)">{{ $val }}</dd>
            </div>
            <p class="mt-0.5 text-[11px]" style="color:var(--text-muted)">{{ $help }}</p>
          </div>
        @endforeach
      </dl>
    </section>
  </div>
</div>
