{{--
  System Health: measured now when this tab is opened. Quinos is asked "SELECT 1",
  "SELECT VERSION()" (remembered for an hour) and SHOW PROCESSLIST / SHOW STATUS LIKE 'Uptime'
  only while a calculation is recorded as running; no report table is read. Every figure is a
  measurement or a count from the cache's own records; host RAM / CPU are not known here.
  The same figures are in `php artisan reports:cache-status --json` (generic JSON, no external service needed).
--}}
@php
  $h     = $health;
  $sched = $h['scheduler'];
  $age   = $sched['last_success_age'];
  // The scheduler runs something at least every 10 minutes (warming checks), so no successful task
  // within heartbeat_max_age means it is not running. "Not observed" is not the same as age 0.
  $schedTone = match ($sched['state']) {
      'ok'      => [$good, 'Running'],
      'expired' => [$bad, 'Not seen for ' . $mins($age)],
      default   => [$warn, 'Not observed yet'],
  };
  $ping = fn (array $p) => $p['ok'] ? [$good, 'Connected'] : [$bad, 'Unreachable'];
  $alive = array_values(array_filter($h['active'], fn ($a) => $a['alive']));
  $glob  = $h['global'];
  $src   = $h['source'];
  $prot  = $h['protection'];
  $srcTone = match ($prot['mode']) {
      'paused'     => [$bad, 'Paused: background work held'],
      'slow'       => [$bad, 'Slow: warming paused'],
      'recovering' => [$warn, 'Recovering: light reports only'],
      default      => [$good, 'Normal'],
  };
  $fg    = $h['foreground'];
  $rt    = $h['app'];
  $mem   = $h['php'];
  $opc   = $h['opcache'];
  $opcSet = $h['opcache_settings'] ?? null;
  $fpm   = $h['fpm'];
  $r24   = $h['runs_24h'];
  $st = $h['storage'];
  $u     = $h['usage'];
  $pct   = $u['budget'] ? min(100, round(100 * $u['bytes'] / $u['budget'], 1)) : 0;
  $maxReportBytes = max([1, ...array_column($u['by_report'], 'bytes')]);
  $hits  = $h['hits_today'];
@endphp

<div class="space-y-4">
  {{-- Status tiles --}}
  <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
    @php [$t, $w] = $schedTone; @endphp
    <div class="gfs-card p-4">
      <p class="{{ $label }}" style="color:var(--text-muted)">Scheduler</p>
      <p class="mt-1 flex items-center gap-2 text-lg font-bold" style="color:var(--text-primary)">
        <span class="h-2 w-2 rounded-full" style="background:{{ $t }}" aria-hidden="true"></span>{{ $w }}
      </p>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
        @if($sched['last_success'])
          Last successful task {{ $ago($age) }} · expires after {{ $mins($sched['max_age']) }}
          <span class="block truncate font-mono text-[10px]" style="color:var(--text-muted)" title="{{ $sched['last_success']['command'] }}">{{ $sched['last_success']['command'] }}</span>
        @else
          Recorded after the next scheduled task finishes.
        @endif
        @if($sched['last_run'] && ($sched['last_run']['exit'] ?? 0) !== 0)
          <span class="block" style="color:{{ $bad }}">Last task exited with code {{ $sched['last_run']['exit'] }}</span>
        @endif
      </p>
    </div>

    @foreach(['quinos' => 'Quinos database', 'app_db' => 'App database'] as $k => $name)
      @php [$t, $w] = $ping($h[$k]); @endphp
      <div class="gfs-card p-4">
        <p class="{{ $label }}" style="color:var(--text-muted)">{{ $name }}</p>
        <p class="mt-1 flex items-center gap-2 text-lg font-bold" style="color:var(--text-primary)">
          <span class="h-2 w-2 rounded-full" style="background:{{ $t }}" aria-hidden="true"></span>{{ $w }}
        </p>
        <p class="mt-0.5 text-xs tabular-nums" style="color:var(--text-secondary)">
          {{ $h[$k]['ok'] ? 'SELECT 1 in ' . $h[$k]['ms'] . ' ms' : ($h[$k]['error'] ?? 'Connection failed') }}
          @if($k === 'quinos')
            <span class="block" style="color:var(--text-muted)">Version: {{ $h['quinos_version'] ?? 'unknown' }}</span>
          @endif
        </p>
      </div>
    @endforeach

    <div class="gfs-card p-4">
      <p class="{{ $label }}" style="color:var(--text-muted)">Active calculations</p>
      <p class="mt-1 text-lg font-bold tabular-nums" style="color:var(--text-primary)">
        {{ count($alive) }}
        <span class="text-xs font-medium" style="color:var(--text-muted)">· background {{ $glob['used'] ?? '—' }} of {{ $glob['limit'] }}@if($glob['used'] !== null && $glob['used'] >= $glob['limit']) (limit reached)@endif</span>
      </p>
      <p class="text-xs tabular-nums" style="color:var(--text-muted)">Foreground heavy slots: {{ $fg['used'] ?? '—' }} of {{ $fg['limit'] }}</p>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
        @forelse($alive as $a)
          <span class="block">{{ isset($policies[$a['report']]) ? $policies[$a['report']]->name : $a['report'] }} · {{ $triggerLabel[$a['trigger']] ?? $a['trigger'] }} · {{ $mins(max(0, $o['now']->getTimestamp() - $a['started'])) }}@if($a['state'] === 'uncertain') · <span title="Quinos could not confirm the connection; treated as running">unconfirmed</span>@endif</span>
        @empty
          None running now
        @endforelse
      </p>
    </div>
  </div>

  {{-- Protection state --}}
  <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
    @php [$t, $w] = $srcTone; @endphp
    <div class="gfs-card p-4">
      <p class="{{ $label }}" style="color:var(--text-muted)">Protection mode</p>
      <p class="mt-1 flex items-center gap-2 text-lg font-bold" style="color:var(--text-primary)">
        <span class="h-2 w-2 rounded-full" style="background:{{ $t }}" aria-hidden="true"></span>{{ $w }}
      </p>
      <p class="mt-0.5 text-xs tabular-nums" style="color:var(--text-secondary)">
        @if($prot['mode'] === 'paused')
          <span class="block" style="color:var(--text-primary)">{{ $prot['reason'] }}</span>
          <span class="block" style="color:var(--text-muted)">Resumes by itself once Quinos can be verified. Pages still work.</span>
        @endif
        @if($h['cooldowns'])
          <span class="block" style="color:{{ $bad }}">{{ $h['cooldowns'] }} report{{ $h['cooldowns'] === 1 ? '' : 's' }} cooling down after failures</span>
        @endif
        @if($src['pings'])
          Warming pings: {{ implode(', ', array_map(fn ($ms) => $ms . ' ms', array_slice($src['pings'], -3))) }}
        @else
          No warming ping recorded yet.
        @endif
        @if($src['last_slow'])
          <span class="block" style="color:var(--text-muted)">Last slow sign {{ $ago($o['now']->getTimestamp() - $src['last_slow']) }}</span>
        @endif
        @if($src['reason'])
          <span class="block" style="color:var(--text-muted)">{{ $src['reason'] }}</span>
        @endif
      </p>
    </div>

    <div class="gfs-card p-4">
      <p class="{{ $label }}" style="color:var(--text-muted)">Processing window now</p>
      <p class="mt-1 text-lg font-bold" style="color:var(--text-primary)">{{ $h['allowed_weights'] ? implode(' + ', $h['allowed_weights']) : 'None' }}</p>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
        Report weights that may warm now{{ $o['windows'] ? ' (' . implode(', ', array_map(fn ($w) => str_replace('_', ' ', $w), $o['windows'])) . ')' : '' }}.
        Critical reports: {{ in_array('heavy', $h['allowed_weights'], true) ? 'allowed' : 'not in the background now' }}.
      </p>
    </div>

    <div class="gfs-card p-4">
      <p class="{{ $label }}" style="color:var(--text-muted)">Skipped warming today</p>
      <p class="mt-1 text-lg font-bold tabular-nums" style="color:var(--text-primary)">{{ $h['skipped_warming_today'] ?? '—' }}</p>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
        Scheduled items held back by protection or busy capacity.
        <span class="block tabular-nums" style="color:var(--text-muted)">{{ $h['skipped_24h'] ?? '—' }} skipped calculations of any kind in 24 h</span>
      </p>
    </div>

    <div class="gfs-card p-4">
      <p class="{{ $label }}" style="color:var(--text-muted)">Hit / miss today</p>
      <p class="mt-1 text-lg font-bold tabular-nums" style="color:var(--text-primary)">
        {{ $hits['ratio'] === null ? '—' : round($hits['ratio'] * 100) . '%' }}
        <span class="text-xs font-medium" style="color:var(--text-muted)">/ {{ $hits['miss_ratio'] === null ? '—' : round($hits['miss_ratio'] * 100) . '%' }} miss</span>
      </p>
      <p class="mt-0.5 text-xs tabular-nums" style="color:var(--text-secondary)">{{ $hits['hit'] + $hits['stale'] }} from cache · {{ $hits['miss'] }} calculated</p>
    </div>
  </div>

  <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
    {{-- Budget usage --}}
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-budget">
      <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
        <div class="flex items-baseline justify-between gap-3">
          <h2 id="rc-h-budget" class="text-base font-bold" style="color:var(--text-primary)">Payload usage</h2>
          <p class="text-sm font-bold tabular-nums" style="color:var(--text-primary)">{{ $kb($u['bytes']) }} <span class="text-xs font-medium" style="color:var(--text-muted)">of {{ $kb($u['budget']) }} · {{ $pct }}%</span></p>
        </div>
        <div class="gfs-meter mt-2" role="meter" aria-label="Cache budget used" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}">
          <span style="width:{{ $pct }}%;background:{{ $pct >= 90 ? $bad : ($pct >= 70 ? $warn : $good) }}"></span>
        </div>
      </div>
      <div class="space-y-2.5 px-5 py-4">
        @if(!empty($u['unavailable']))
          <p class="text-sm" style="color:{{ $bad }}">Usage cannot be measured: the cache store is unreachable.</p>
        @endif
        @if($st)
          <dl class="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 border-b pb-3 text-xs tabular-nums" style="border-color:var(--card-border)">
            <dt style="color:var(--text-secondary)">Cached results (counted in the budget)</dt>
            <dd class="text-right" style="color:var(--text-primary)">{{ $kb($st['tracked_bytes']) }} · {{ $st['tracked_entries'] }}</dd>
            <dt style="color:var(--text-secondary)">Older results adopted into the budget</dt>
            <dd class="text-right" style="color:var(--text-primary)">{{ $kb($st['legacy_bytes']) }} · {{ $st['legacy_entries'] }}</dd>
            <dt style="color:var(--text-secondary)">Older results not yet counted <span style="color:var(--text-muted)">(next prune)</span></dt>
            <dd class="text-right" style="color:{{ $st['untracked_entries'] ? $warn : 'var(--text-primary)' }}">{{ $kb($st['untracked_bytes']) }} · {{ $st['untracked_entries'] }}</dd>
            <dt style="color:var(--text-secondary)">Bookkeeping records (meta, markers, counters)</dt>
            <dd class="text-right" style="color:var(--text-primary)">{{ $kb($st['overhead_bytes']) }} · {{ $st['overhead_rows'] }}</dd>
            <dt style="color:var(--text-secondary)">report_cache table on disk <span style="color:var(--text-muted)">(as the app DB reports it)</span></dt>
            <dd class="text-right" style="color:var(--text-primary)">{{ $st['table_bytes'] === null ? 'not measurable' : $kb($st['table_bytes']) }}</dd>
          </dl>
          <p class="text-[11px]" style="color:var(--text-muted)">Sizes of stored values in the report cache table, not the memory or disk use of the server.</p>
        @endif
        @forelse($u['by_report'] as $rk => $r)
          <div>
            <div class="flex items-baseline justify-between gap-3 text-xs">
              <span style="color:var(--text-primary)">{{ isset($policies[$rk]) ? $policies[$rk]->name : $rk }}</span>
              <span class="tabular-nums" style="color:var(--text-secondary)">{{ $kb($r['bytes']) }} · {{ $r['entries'] }} entr{{ $r['entries'] === 1 ? 'y' : 'ies' }}</span>
            </div>
            <div class="gfs-meter mt-1 !h-1.5"><span style="width:{{ round(100 * $r['bytes'] / $maxReportBytes, 1) }}%;background:var(--gfs-primary-hover, #527C42)"></span></div>
          </div>
        @empty
          @if(empty($u['unavailable']))<p class="text-sm" style="color:var(--text-muted)">No entries counted in the budget yet.</p>@endif
        @endforelse
      </div>
    </section>

    {{-- Hit rate + durations --}}
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-perf">
      <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
        <div class="flex items-baseline justify-between gap-3">
          <h2 id="rc-h-perf" class="text-base font-bold" style="color:var(--text-primary)">Served from cache today</h2>
          <p class="text-sm font-bold tabular-nums" style="color:var(--text-primary)">{{ $hits['ratio'] === null ? '—' : round($hits['ratio'] * 100) . '%' }}</p>
        </div>
        <p class="mt-0.5 text-xs tabular-nums" style="color:var(--text-muted)">{{ $hits['hit'] }} fresh · {{ $hits['stale'] }} stale · {{ $hits['miss'] }} calculated, all cached reports</p>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-xs tabular-nums">
          <caption class="sr-only">Successful calculations in the last 24 hours</caption>
          <thead>
            <tr class="text-left text-[10px] font-semibold uppercase tracking-wider whitespace-nowrap" style="color:var(--text-muted);background:var(--content-bg);border-bottom:2px solid var(--card-border)">
              <th class="px-4 py-2.5">Report · last 24 h</th>
              <th class="px-4 py-2.5 text-right">Calculations</th>
              <th class="px-4 py-2.5 text-right">Avg</th>
              <th class="px-4 py-2.5 text-right">Max</th>
            </tr>
          </thead>
          <tbody class="divide-y" style="border-color:var(--card-border)">
            @forelse($h['timings'] as $rk => $t)
              <tr>
                <td class="px-4 py-2" style="color:var(--text-primary)">{{ isset($policies[$rk]) ? $policies[$rk]->name : $rk }}</td>
                <td class="px-4 py-2 text-right" style="color:var(--text-secondary)">{{ (int) $t->n }}</td>
                <td class="px-4 py-2 text-right" style="color:var(--text-primary)">{{ $secs((int) round($t->avg_ms)) }}</td>
                <td class="px-4 py-2 text-right" style="color:var(--text-secondary)">{{ $secs((int) $t->max_ms) }}</td>
              </tr>
            @empty
              <tr><td colspan="4" class="px-4 py-6 text-center" style="color:var(--text-muted)">No calculations in the last 24 hours.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>
  </div>

  {{-- Application and PHP: measured in THIS request's PHP process; nothing about the host --}}
  <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-app">
    <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
      <h2 id="rc-h-app" class="text-base font-bold" style="color:var(--text-primary)">Application and PHP</h2>
      <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
        Measured inside the PHP-FPM worker that served this page. Host RAM, CPU and other containers are not measured here;
        use <span class="font-mono">docker stats --no-stream</span> on the host for those.
      </p>
    </div>
    <dl class="grid grid-cols-1 gap-x-6 gap-y-3 px-5 py-4 text-xs sm:grid-cols-2 xl:grid-cols-4">
      <div>
        <dt class="{{ $label }}" style="color:var(--text-muted)">Application</dt>
        <dd class="mt-1 space-y-0.5 tabular-nums" style="color:var(--text-primary)">
          <span class="block font-semibold">{{ config('brand.name') }} v{{ ltrim(config('app.version'), 'vV') }}</span>
          <span class="block">Laravel {{ $rt['laravel'] }} · PHP {{ $rt['php'] }}</span>
          <span class="block">{{ $rt['environment'] }} · {{ $rt['timezone'] }}</span>
          <span class="block" style="color:{{ $rt['debug'] && $rt['environment'] === 'production' ? $bad : 'var(--text-secondary)' }}">Debug {{ $rt['debug'] ? 'on' : 'off' }}{{ $rt['debug'] && $rt['environment'] === 'production' ? ' (turn off in production)' : '' }}</span>
          <span class="block" style="color:var(--text-secondary)">{{ $rt['maintenance'] ? 'Maintenance mode' : 'Serving' }} · config {{ $rt['config_cached'] ? 'cached' : 'not cached' }} · routes {{ ($rt['routes_cached'] ?? false) ? 'cached' : 'not cached' }}</span>
        </dd>
      </div>
      <div>
        <dt class="{{ $label }}" style="color:var(--text-muted)">PHP memory · this request</dt>
        <dd class="mt-1 space-y-0.5 tabular-nums" style="color:var(--text-primary)">
          <span class="block">{{ $kb($mem['current']) }} now · {{ $kb($mem['peak']) }} peak</span>
          <span class="block" style="color:var(--text-secondary)">Limit per worker: {{ $mem['limit_text'] }}</span>
          <span class="block" style="color:var(--text-muted)">Scope: {{ $mem['scope'] }}</span>
        </dd>
      </div>
      <div>
        <dt class="{{ $label }}" style="color:var(--text-muted)">OPcache · shared by the pool</dt>
        <dd class="mt-1 space-y-0.5 tabular-nums" style="color:var(--text-primary)">
          @if($opc)
            <span class="block">{{ $kb($opc['used']) }} used of {{ $kb($opc['configured']) }}</span>
            <span class="block" style="color:var(--text-secondary)">{{ number_format($opc['scripts']) }} scripts cached</span>
          @else
            <span class="block" style="color:var(--text-muted)">Not available in this process</span>
          @endif
          @if($opcSet)
            @php($fileChecksBad = $opcSet['validate_timestamps'] && $rt['environment'] === 'production')
            <span class="block" style="color:{{ $fileChecksBad ? $bad : 'var(--text-secondary)' }}"
                  title="opcache.validate_timestamps (docker/php/opcache.ini)">File checks {{ $opcSet['validate_timestamps'] ? 'on (every ' . $opcSet['revalidate_freq'] . ' s)' : 'off · code changes need a PHP-FPM restart' }}{{ $fileChecksBad ? ' (turn off in production)' : '' }}</span>
          @endif
        </dd>
      </div>
      <div>
        <dt class="{{ $label }}" style="color:var(--text-muted)">PHP-FPM pool · configured</dt>
        <dd class="mt-1 space-y-0.5 tabular-nums" style="color:var(--text-primary)">
          @if($fpm && $fpm['max_children'])
            <span class="block">{{ $fpm['max_children'] }} workers max ({{ $fpm['pm'] ?? '?' }})</span>
            @if($fpm['worst_case'])
              <span class="block" style="color:var(--text-secondary)" title="Configured limits multiplied, not a measurement">Limit-based ceiling: {{ $kb($fpm['worst_case']['normal_worst_case']) }}; {{ $kb($fpm['worst_case']['exports_worst_case']) }} if every worker ran an Excel export</span>
            @endif
          @else
            <span class="block" style="color:var(--text-muted)">Pool configuration not readable here</span>
          @endif
        </dd>
      </div>
    </dl>
  </section>

  <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
    {{-- Adaptive classification --}}
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-class">
      <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-h-class" class="text-base font-bold" style="color:var(--text-primary)">Report classification</h2>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">Median of recent measured calculations. Effective = the stricter of configured and measured; background work only.</p>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-xs tabular-nums">
          <caption class="sr-only">Configured and effective report classes</caption>
          <thead>
            <tr class="text-left text-[10px] font-semibold uppercase tracking-wider whitespace-nowrap" style="color:var(--text-muted);background:var(--content-bg);border-bottom:2px solid var(--card-border)">
              <th class="px-4 py-2.5">Report</th>
              <th class="px-4 py-2.5">Configured</th>
              <th class="px-4 py-2.5">Effective</th>
              <th class="px-4 py-2.5 text-right">Typical</th>
              <th class="px-4 py-2.5 text-right">Samples</th>
            </tr>
          </thead>
          <tbody class="divide-y" style="border-color:var(--card-border)">
            @forelse($h['adaptive'] as $rk => $c)
              <tr>
                <td class="px-4 py-2" style="color:var(--text-primary)">{{ isset($policies[$rk]) ? $policies[$rk]->name : $rk }}</td>
                <td class="px-4 py-2" style="color:var(--text-secondary)">{{ $c['configured'] }}</td>
                <td class="px-4 py-2 font-semibold" style="color:var(--text-primary)">
                  @if($c['elevated'])<span class="mr-1 inline-block h-1.5 w-1.5 rounded-full align-middle" style="background:{{ $warn }}" aria-hidden="true"></span>@endif{{ $c['effective'] }}
                  @if($c['cooldown'])<span class="block text-[10px] font-normal" style="color:{{ $bad }}">cooling down until {{ date('H:i', $c['cooldown']['until']) }}</span>@endif
                </td>
                <td class="px-4 py-2 text-right" style="color:var(--text-primary)">{{ $secs($c['typical_ms']) }}</td>
                <td class="px-4 py-2 text-right" style="color:var(--text-secondary)">{{ $c['samples'] }}</td>
              </tr>
            @empty
              <tr><td colspan="5" class="px-4 py-6 text-center" style="color:var(--text-muted)">Classification unavailable.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>

    {{-- Slow calculations --}}
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-slow">
      <div class="flex items-baseline justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-h-slow" class="text-base font-bold" style="color:var(--text-primary)">Slow calculations</h2>
        <p class="text-xs" style="color:var(--text-muted)">≥ {{ $secs($h['slow_threshold_ms']) }} · last 24 h</p>
      </div>
      <ul class="divide-y text-xs" style="border-color:var(--card-border)">
        @forelse($h['slow_24h'] as $run)
          <li class="flex items-baseline justify-between gap-3 px-5 py-2.5">
            <span style="color:var(--text-primary)">{{ isset($policies[$run->report_key]) ? $policies[$run->report_key]->name : $run->report_key }}
              <span style="color:var(--text-muted)">· {{ $triggerLabel[$run->trigger] ?? $run->trigger }} · {{ $run->status }}</span></span>
            <span class="tabular-nums" style="color:var(--text-secondary)">{{ $secs((int) $run->duration_ms) }} · {{ $run->finished_at?->timezone($tz)->format('H:i') }}</span>
          </li>
        @empty
          <li class="px-5 py-6 text-center" style="color:var(--text-muted)">No calculation took that long.</li>
        @endforelse
      </ul>
    </section>
  </div>

  <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
    {{-- Failures --}}
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-fail">
      <div class="flex items-baseline justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-h-fail" class="text-base font-bold" style="color:var(--text-primary)">Failed refreshes</h2>
        <p class="flex items-center gap-1.5 text-sm font-semibold tabular-nums" style="color:var(--text-primary)">
          <span class="h-2 w-2 rounded-full" style="background:{{ ($h['failed_24h'] ?? 0) ? $bad : $good }}" aria-hidden="true"></span>
          {{ $h['failed_24h'] ?? '—' }} in 24 h
          @if($r24['failure_rate'] !== null)<span class="text-xs font-medium" style="color:var(--text-muted)">· {{ round($r24['failure_rate'] * 100) }}% of calculations</span>@endif
        </p>
      </div>
      <p class="border-b px-5 py-2.5 text-xs" style="border-color:var(--card-border);color:var(--text-secondary)">
        Last successful refresh:
        @if($h['last_success'])
          {{ isset($policies[$h['last_success']->report_key]) ? $policies[$h['last_success']->report_key]->name : $h['last_success']->report_key }}
          · {{ $h['last_success']->finished_at?->timezone($tz)->format('d M, H:i') }} · {{ $secs((int) $h['last_success']->duration_ms) }}
        @else
          none recorded
        @endif
      </p>
      <ul class="divide-y text-xs" style="border-color:var(--card-border)">
        @forelse($h['failures'] as $f)
          <li class="px-5 py-2.5">
            <div class="flex items-baseline justify-between gap-3">
              <span class="font-semibold" style="color:var(--text-primary)">{{ isset($policies[$f->report_key]) ? $policies[$f->report_key]->name : $f->report_key }}</span>
              <span class="tabular-nums" style="color:var(--text-muted)">{{ $f->finished_at?->timezone($tz)->format('d M, H:i') }} · {{ $triggerLabel[$f->trigger] ?? $f->trigger }}</span>
            </div>
            <p class="mt-0.5 break-words" style="color:{{ $bad }}">{{ $f->message }}</p>
          </li>
        @empty
          <li class="px-5 py-6 text-center" style="color:var(--text-muted)">No failed refreshes recorded.</li>
        @endforelse
      </ul>
      @if(count($h['failures']))
        <div class="border-t px-5 py-2.5 text-xs" style="border-color:var(--card-border)">
          <a href="{{ route('settings.reportCache', ['tab' => 'history', 'status' => 'failed']) }}" class="underline-offset-2 hover:underline" style="color:var(--text-secondary)">All failures in Execution History →</a>
        </div>
      @endif
    </section>

    {{-- JSON health output --}}
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-json">
      <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-h-json" class="text-base font-bold" style="color:var(--text-primary)">JSON health output</h2>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
          The same checks as one JSON document: counts, timings and states only — no credentials, hosts, staff or report figures.
          No external monitoring service is needed: this page and the command below are enough. See docs/report-cache.md, section 4c.
        </p>
      </div>
      <div class="space-y-3 px-5 py-4 text-xs" style="color:var(--text-secondary)">
        <p>Run on the Docker host (or without <span class="font-mono">docker compose exec -T gfs_app</span> outside Docker):</p>
        <pre class="whitespace-pre-wrap break-all rounded-lg p-3 font-mono text-[11px] leading-relaxed" style="background:var(--content-bg);color:var(--text-primary)">docker compose exec -T gfs_app php artisan reports:cache-status --json</pre>
        <p>When to act:</p>
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 font-mono text-[11px]">
          <dt style="color:var(--text-primary)">scheduler_seen</dt><dd>= 0 → scheduler never observed</dd>
          <dt style="color:var(--text-primary)">scheduler_expired</dt><dd>= 1 → heartbeat older than {{ $mins($sched['max_age']) }}</dd>
          <dt style="color:var(--text-primary)">db_unavailable</dt><dd>= 1 → Quinos unreachable</dd>
          <dt style="color:var(--text-primary)">app_db_ok</dt><dd>= 0 → app database lost</dd>
          <dt style="color:var(--text-primary)">source_slow</dt><dd>= 1 → Quinos slow, warming paused</dd>
          <dt style="color:var(--text-primary)">background_paused</dt><dd>= 1 for 30 min → Quinos not verifiable / busy</dd>
          <dt style="color:var(--text-primary)">failure_rate_24h</dt><dd>&gt; 0.2 → high failure rate</dd>
          <dt style="color:var(--text-primary)">cooldown_reports</dt><dd>&gt; 0 for 2 h → extended cooldown</dd>
          <dt style="color:var(--text-primary)">warming_paused</dt><dd>= 1 → paused (manual or slow source)</dd>
          <dt style="color:var(--text-primary)">background_limit_reached</dt><dd>informational; act only if sustained</dd>
          <dt style="color:var(--text-primary)">failed_24h</dt><dd>&gt; 0 → review failures</dd>
          <dt style="color:var(--text-primary)">budget_used_pct</dt><dd>&gt; 90 → raise budget_mb or review</dd>
        </dl>
        <p class="text-[11px]" style="color:var(--text-muted)">Check every 5 minutes or slower: each call pings both databases with SELECT 1.</p>
      </div>
    </section>
  </div>
</div>
