{{--
  Cache Entries: every stored result, newest first, from its meta record (no report data).
  Refresh recalculates one entry (needs the report's own permission; cooldown and background
  limits apply); Remove deletes one entry so it is recalculated on its next visit.
--}}
@php
  $stateTone = fn (string $s) => match ($s) {
      'fresh'   => [$good, 'Fresh'],
      'stale'   => [$warn, 'Stale'],
      'expired' => [$off,  'Expired'],
      default   => [$off,  ucfirst($s)],
  };
@endphp

<section class="gfs-card overflow-hidden" aria-labelledby="rc-entries">
  <div class="flex flex-wrap items-end justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
    <div>
      <h2 id="rc-entries" class="text-base font-bold" style="color:var(--text-primary)">Stored entries</h2>
      <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
        {{ number_format($entries->total()) }} entr{{ $entries->total() === 1 ? 'y' : 'ies' }}{{ !empty($filters['report']) ? ' of this report' : '' }}.
        Size, calculation time and age are measured when the entry was stored.
      </p>
    </div>
    <form method="GET" action="{{ route('settings.reportCache') }}" class="flex flex-wrap items-center gap-2">
      <input type="hidden" name="tab" value="entries">
      <label class="sr-only" for="rc-e-report">Report</label>
      <select id="rc-e-report" name="report" class="{{ $field }}" style="{{ $fieldStyle }}" onchange="this.form.submit()">
        <option value="">All reports</option>
        @foreach($policies as $k => $p)
          <option value="{{ $k }}" @selected(($filters['report'] ?? '') === $k)>{{ $p->name }}</option>
        @endforeach
      </select>
      <noscript><button type="submit" class="{{ $btn }}" style="{{ $btnStyle }}">Apply</button></noscript>
    </form>
  </div>

  @if($entries->isEmpty())
    <p class="px-5 py-10 text-center text-sm" style="color:var(--text-muted)">
      No stored entries{{ !empty($filters['report']) ? ' for this report' : '' }}. Entries appear after a report is visited or warmed.
    </p>
  @else
    <div class="overflow-x-auto">
      <table class="min-w-[880px] w-full text-sm">
        <thead>
          <tr class="text-left text-[10px] font-semibold uppercase tracking-wider whitespace-nowrap"
            style="background:var(--content-bg); border-bottom:2px solid var(--card-border); color:var(--text-muted)">
            <th class="px-4 py-3">Report</th>
            <th class="px-4 py-3">Filters</th>
            <th class="px-4 py-3 w-36">Calculated</th>
            <th class="px-4 py-3 w-24">State</th>
            <th class="px-4 py-3 w-20 text-right">Time</th>
            <th class="px-4 py-3 w-20 text-right">Size</th>
            <th class="px-4 py-3 w-28 text-right">Expires in</th>
            <th class="px-4 py-3 w-36 text-right"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody class="divide-y" style="border-color:var(--card-border)">
          @foreach($entries as $e)
            @php
              [$tone, $word] = $stateTone($e['state']);
              $policy  = $e['report'] && isset($policies[$e['report']]) ? $policies[$e['report']] : null;
              $extra   = array_diff_key($e['params'], ['from' => 1, 'to' => 1]);
              $canOpen = $policy && $staff->hasAccess($policy->permission);
            @endphp
            <tr class="align-top">
              <td class="px-4 py-2.5">
                <p class="text-xs font-semibold" style="color:var(--text-primary)">{{ $e['name'] }}</p>
                <p class="text-[10px]" style="color:var(--text-muted)">{{ $e['window'] === 'history' ? 'History window' : 'Current window' }}</p>
              </td>
              <td class="px-4 py-2.5 text-xs tabular-nums" style="color:var(--text-secondary)">
                @if(isset($e['params']['from']))
                  {{ $e['params']['from'] }}@if(($e['params']['to'] ?? $e['params']['from']) !== $e['params']['from']) – {{ $e['params']['to'] }}@endif
                @endif
                @foreach($extra as $k => $v)
                  @if($v !== null && $v !== '')
                    <span class="ml-1 inline-block rounded px-1.5 py-0.5 text-[10px]" style="background:var(--content-bg)">{{ $k }}: {{ \Illuminate\Support\Str::limit((string) $v, 30) }}</span>
                  @endif
                @endforeach
              </td>
              <td class="px-4 py-2.5 whitespace-nowrap">
                <p class="text-xs tabular-nums" style="color:var(--text-primary)">{{ $e['computed_at']?->format('d M, H:i:s') }}</p>
                <p class="text-[10px]" style="color:var(--text-muted)">{{ $ago($e['age']) }}</p>
              </td>
              <td class="px-4 py-2.5 whitespace-nowrap">
                <p class="flex items-center gap-1.5 text-xs font-medium" style="color:var(--text-primary)">
                  <span class="h-1.5 w-1.5 rounded-full" style="background:{{ $tone }}" aria-hidden="true"></span>{{ $word }}
                </p>
              </td>
              <td class="px-4 py-2.5 text-right text-xs tabular-nums" style="color:var(--text-primary)">{{ $secs($e['duration_ms']) }}</td>
              <td class="px-4 py-2.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $kb($e['bytes']) }}</td>
              <td class="px-4 py-2.5 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $e['expires'] !== null ? $mins(max(0, $e['expires'])) : '—' }}</td>
              <td class="px-4 py-2.5">
                <div class="flex items-center justify-end gap-1.5">
                  @if($canOpen && $policy->enabled && $o['enabled'] && isset($e['params']['from'], $e['params']['to']))
                    <form method="POST" action="{{ route('reportCache.refresh') }}">
                      @csrf
                      <input type="hidden" name="report" value="{{ $e['report'] }}">
                      <input type="hidden" name="from" value="{{ $e['params']['from'] }}">
                      <input type="hidden" name="to" value="{{ $e['params']['to'] }}">
                      @foreach($extra as $k => $v)
                        @if(is_scalar($v))<input type="hidden" name="filters[{{ $k }}]" value="{{ $v }}">@endif
                      @endforeach
                      <button type="submit" class="{{ $btn }}" style="{{ $btnStyle }}" title="Recalculate now from Quinos">Refresh</button>
                    </form>
                  @endif
                  @if($policy)
                    <form method="POST" action="{{ route('settings.reportCache.clear') }}">
                      @csrf
                      <input type="hidden" name="report" value="{{ $e['report'] }}">
                      <input type="hidden" name="scope" value="key">
                      <input type="hidden" name="key" value="{{ $e['key'] }}">
                      <input type="hidden" name="tab" value="entries">
                      <button type="submit" class="{{ $btn }}" style="color:var(--text-secondary)" title="Remove this entry; it is recalculated on its next visit">Remove</button>
                    </form>
                  @endif
                </div>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
    @if($entries->hasPages())
      <div class="border-t px-4 py-3" style="border-color:var(--card-border)">{{ $entries->links() }}</div>
    @endif
  @endif
</section>
