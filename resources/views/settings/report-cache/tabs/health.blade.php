{{--
  System Health: measured now when this tab is opened. Quinos is asked "SELECT 1" (and
  SHOW PROCESSLIST only while a calculation is recorded as running); no report table is read.
  The same figures are in `php artisan reports:cache-status --json` for Zabbix.
--}}
@php
  $h     = $health;
  $sched = $h['scheduler'];
  $age   = $sched['last_success_age'];
  // The scheduler runs something at least every 10 minutes (warming checks), so > 30 min without a
  // successful task means it is not running.
  $schedTone = $age === null ? [$off, 'No record yet'] : ($age <= 1800 ? [$good, 'Running'] : [$bad, 'Not seen for ' . $mins($age)]);
  $ping = fn (array $p) => $p['ok'] ? [$good, 'Connected'] : [$bad, 'Unreachable'];
  $alive = array_values(array_filter($h['active'], fn ($a) => $a['alive']));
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
          Last successful task {{ $ago($age) }}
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
        </p>
      </div>
    @endforeach

    <div class="gfs-card p-4">
      <p class="{{ $label }}" style="color:var(--text-muted)">Active calculations</p>
      <p class="mt-1 text-lg font-bold tabular-nums" style="color:var(--text-primary)">{{ count($alive) }}</p>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
        @forelse($alive as $a)
          <span class="block">{{ isset($policies[$a['report']]) ? $policies[$a['report']]->name : $a['report'] }} · {{ $triggerLabel[$a['trigger']] ?? $a['trigger'] }} · {{ $mins(max(0, $o['now']->getTimestamp() - $a['started'])) }}</span>
        @empty
          None running now
        @endforelse
      </p>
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
        @forelse($u['by_report'] as $rk => $r)
          <div>
            <div class="flex items-baseline justify-between gap-3 text-xs">
              <span style="color:var(--text-primary)">{{ isset($policies[$rk]) ? $policies[$rk]->name : $rk }}</span>
              <span class="tabular-nums" style="color:var(--text-secondary)">{{ $kb($r['bytes']) }} · {{ $r['entries'] }} entr{{ $r['entries'] === 1 ? 'y' : 'ies' }}</span>
            </div>
            <div class="gfs-meter mt-1 !h-1.5"><span style="width:{{ round(100 * $r['bytes'] / $maxReportBytes, 1) }}%;background:var(--gfs-primary-hover, #527C42)"></span></div>
          </div>
        @empty
          @if(empty($u['unavailable']))<p class="text-sm" style="color:var(--text-muted)">Nothing stored yet.</p>@endif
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

  <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
    {{-- Failures --}}
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-fail">
      <div class="flex items-baseline justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-h-fail" class="text-base font-bold" style="color:var(--text-primary)">Failed refreshes</h2>
        <p class="flex items-center gap-1.5 text-sm font-semibold tabular-nums" style="color:var(--text-primary)">
          <span class="h-2 w-2 rounded-full" style="background:{{ ($h['failed_24h'] ?? 0) ? $bad : $good }}" aria-hidden="true"></span>
          {{ $h['failed_24h'] ?? '—' }} in 24 h
        </p>
      </div>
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

    {{-- Zabbix --}}
    <section class="gfs-card overflow-hidden" aria-labelledby="rc-h-zbx">
      <div class="border-b px-5 py-4" style="border-color:var(--card-border)">
        <h2 id="rc-h-zbx" class="text-base font-bold" style="color:var(--text-primary)">Zabbix integration</h2>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
          The same checks as one JSON document: counts, timings and states only — no credentials, hosts, staff or report figures.
          Not configured automatically; see docs/report-cache.md.
        </p>
      </div>
      <div class="space-y-3 px-5 py-4 text-xs" style="color:var(--text-secondary)">
        <pre class="whitespace-pre-wrap break-all rounded-lg p-3 font-mono text-[11px] leading-relaxed" style="background:var(--content-bg);color:var(--text-primary)">UserParameter=gfs.reportcache.status,docker exec gfs_app php artisan reports:cache-status --json</pre>
        <p>Suggested dependent items (JSONPath) and triggers:</p>
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 font-mono text-[11px]">
          <dt style="color:var(--text-primary)">$.scheduler_last_success_age</dt><dd>&gt; 1800 s → scheduler stopped</dd>
          <dt style="color:var(--text-primary)">$.quinos_ok / $.app_db_ok</dt><dd>= 0 → connection lost</dd>
          <dt style="color:var(--text-primary)">$.failed_24h</dt><dd>&gt; 0 → review failures</dd>
          <dt style="color:var(--text-primary)">$.budget_used_pct</dt><dd>&gt; 90 → raise budget_mb or review</dd>
          <dt style="color:var(--text-primary)">$.active_refreshes</dt><dd>informational</dd>
          <dt style="color:var(--text-primary)">$.hit_ratio_today</dt><dd>informational</dd>
        </dl>
        <p class="text-[11px]" style="color:var(--text-muted)">Poll every 5 minutes or slower: each call pings both databases with SELECT 1.</p>
      </div>
    </section>
  </div>
</div>
