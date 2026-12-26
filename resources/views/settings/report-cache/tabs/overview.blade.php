{{-- Overview: system status tiles and one card per registered report (today / yesterday). --}}
@php
  $entryTone = fn (array $e) => match (true) {
      (bool) $e['failure']          => [$bad,  'Refresh failed'],
      $e['state'] === 'fresh'       => [$good, 'Fresh'],
      $e['state'] === 'stale'       => [$warn, 'Stale'],
      $e['state'] === 'expired'     => [$off,  'Expired'],
      $e['state'] === 'disabled'    => [$off,  'Caching off'],
      default                       => [$off,  'Not cached'],
  };
@endphp
<div class="space-y-6">
  {{-- ── System status ─────────────────────────────────────────────── --}}
  <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
    @php
      $warmState = !$o['warming'] ? [$off, 'Off', 'REPORT_CACHE_WARMING=false'] : ($o['paused'] ? [$warn, 'Paused', 'Pages are still cached when visited'] : [$good, 'On', 'Every 10 min inside processing windows']);
      $warmCount = collect($policies)->filter(fn ($p) => $p->enabled && $p->warm['enabled'])->count();
    @endphp

    <div class="gfs-card p-4">
      <p class="text-[11px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Caching</p>
      <p class="mt-1 flex items-center gap-2 text-lg font-bold" style="color:var(--text-primary)">
        <span class="h-2 w-2 rounded-full" style="background:{{ $o['enabled'] ? $good : $off }}" aria-hidden="true"></span>
        {{ $o['enabled'] ? 'On' : 'Off' }}
      </p>
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
        {{ $o['enabled'] ? collect($policies)->where('enabled', true)->count() . ' of ' . count($policies) . ' registered report(s) cached' : 'All reports calculate live (REPORT_CACHE_ENABLED=false)' }}
      </p>
    </div>

    <div class="gfs-card p-4">
      <p class="text-[11px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Scheduled warming</p>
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
      <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">{{ $warmState[2] }} · {{ $warmCount }} report(s) scheduled</p>
    </div>

    @php
      $st  = $o['storage'];
      $pct = $st && $st['budget'] ? min(100, round(100 * $st['bytes'] / $st['budget'], 1)) : null;
      $budgetTone = $pct === null ? $off : ($pct >= 90 ? $bad : ($pct >= 70 ? $warn : $good));
    @endphp
    <div class="gfs-card p-4">
      <p class="text-[11px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Cache budget</p>
      <p class="mt-1 flex items-baseline gap-2 text-lg font-bold tabular-nums" style="color:var(--text-primary)">
        @if($st)
          {{ $kb($st['bytes']) }} <span class="text-xs font-medium" style="color:var(--text-muted)">of {{ $kb($st['budget']) }}</span>
        @else
          <span class="flex items-center gap-2"><span class="h-2 w-2 rounded-full" style="background:{{ $o['store_reachable'] ? $off : $bad }}" aria-hidden="true"></span>{{ $o['store_reachable'] ? 'Not measurable' : 'Unreachable' }}</span>
        @endif
      </p>
      @if($st)
        <div class="gfs-meter mt-2" role="meter" aria-label="Cache budget used" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}">
          <span style="width:{{ $pct }}%;background:{{ $budgetTone }}"></span>
        </div>
        <p class="mt-1 text-xs tabular-nums" style="color:var(--text-secondary)">
          {{ $pct }}% used · {{ number_format($st['entries']) }} entries
          @if($st['unaccounted'] ?? 0) · <span title="Stored before size accounting; counted in the budget at the next prune">{{ $st['unaccounted'] }} not yet counted</span>@endif
        </p>
      @endif
    </div>

    <div class="gfs-card p-4">
      <p class="text-[11px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Processing window now</p>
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
              <span class="font-mono">{{ $p->key }}</span> · {{ $p->strategy }}{{ $p->enabled ? '' : ' (off)' }} · @include('settings.report-cache.partials.class', ['c' => $classes[$p->key] ?? null, 'weight' => $p->weight]) ·
              warming {{ $p->warm['enabled'] ? 'every ' . $mins($p->warm['interval']) : 'off' }}
              · <a href="{{ route('settings.reportCache', ['tab' => 'policies']) }}#policy-{{ $p->key }}" class="underline-offset-2 hover:underline">policy</a>
            </p>
          </div>
          @if($canOpen && \Illuminate\Support\Facades\Route::has($p->route))
            <a href="{{ route($p->route) }}" class="inline-flex min-h-11 items-center text-xs font-medium underline-offset-2 hover:underline sm:min-h-0" style="color:var(--text-secondary)">Open report →</a>
          @endif
        </div>

        <div class="space-y-5 px-5 py-4">
          {{-- Entries: today / yesterday --}}
          <div class="space-y-2">
            @foreach($r['entries'] as $label => $e)
              @php [$tone, $word] = $entryTone($e); @endphp
              <div class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl px-3 py-2.5" style="background:var(--content-bg)">
                <div class="min-w-[7rem]">
                  <p class="text-[11px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ ucfirst($label) }}</p>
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
                      <input type="hidden" name="tab" value="overview">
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
                  <tr class="text-left text-[11px] font-semibold uppercase tracking-wider whitespace-nowrap" style="color:var(--text-muted);border-bottom:1px solid var(--card-border)">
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
                <dt style="color:var(--text-muted)">Last successful calculation</dt>
                <dd class="font-semibold tabular-nums" style="color:var(--text-primary)">
                  {{ $r['last_success'] ? $r['last_success']->finished_at?->timezone($tz)->format('d M, H:i') : 'None yet' }}
                </dd>
              </div>
              <div>
                <dt style="color:var(--text-muted)">Last failure</dt>
                <dd class="font-semibold" style="color:var(--text-primary)">
                  @if($r['last_failure'])
                    <a href="{{ route('settings.reportCache', ['tab' => 'history', 'report' => $p->key, 'status' => 'failed']) }}" class="underline-offset-2 hover:underline" title="{{ $r['last_failure']->message }}">{{ $r['last_failure']->finished_at?->timezone($tz)->format('d M, H:i') }}</a>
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
                <input type="hidden" name="tab" value="overview">
                <button type="submit" class="rounded-lg px-2.5 py-1 text-xs font-medium transition hover:opacity-80"
                  style="color:{{ $bad }};border:1px solid var(--card-border)">Clear all entries</button>
              </form>
            </div>
          @endif
        </div>
      </section>
    @endforeach
  </div>
</div>
