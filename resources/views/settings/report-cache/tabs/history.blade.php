{{-- Execution History: report_cache_runs, filterable, with failure details. --}}
  <section class="gfs-card overflow-hidden" aria-labelledby="rc-history">
    <div class="flex flex-wrap items-end justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
      <div>
        <h2 id="rc-history" class="text-base font-bold" style="color:var(--text-primary)">Execution history</h2>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
          Every calculation, skip and failure with its trigger. Timings and sizes only — no report figures, SQL or parameters beyond the dates.
          Kept {{ $limits['run_retention_days'] }} days.
        </p>
      </div>
      <form method="GET" action="{{ route('settings.reportCache') }}" class="flex flex-wrap items-center gap-2">
        <input type="hidden" name="tab" value="history">
        @php $sel = $field; $selStyle = $fieldStyle; @endphp
        <label class="sr-only" for="rc-f-report">Report</label>
        <select id="rc-f-report" name="report" class="{{ $sel }}" style="{{ $selStyle }}">
          <option value="">All reports</option>
          @foreach($policies as $k => $p)
            <option value="{{ $k }}" @selected(($filters['report'] ?? '') === $k)>{{ $p->name }}</option>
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
        @if(array_filter(\Illuminate\Support\Arr::except($filters, ['tab'])))
          <a href="{{ route('settings.reportCache', ['tab' => 'history']) }}" class="text-xs underline-offset-2 hover:underline" style="color:var(--text-secondary)">Reset</a>
        @endif
      </form>
    </div>

    @if($runs === null)
      <p class="px-5 py-10 text-center text-sm" style="color:var(--text-muted)">Run history is unavailable (the report-cache tables have not been migrated yet).</p>
    @elseif($runs->isEmpty())
      <p class="px-5 py-10 text-center text-sm" style="color:var(--text-muted)">No calculations recorded{{ array_filter(\Illuminate\Support\Arr::except($filters, ['tab'])) ? ' for these filters' : ' yet' }}.</p>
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
                $name = isset($policies[$run->report_key]) ? $policies[$run->report_key]->name : $run->report_key;
                $at   = ($run->finished_at ?? $run->created_at)?->timezone($tz);
              @endphp
              <tr class="align-top">
                <td class="px-4 py-2.5 whitespace-nowrap">
                  <p class="text-xs font-medium tabular-nums" style="color:var(--text-primary)">{{ $at?->format('d/m/Y') }}</p>
                  <p class="text-[10px] tabular-nums" style="color:var(--text-muted)">{{ $at?->format('H:i:s') }} WIB</p>
                </td>
                <td class="px-4 py-2.5">
                  <p class="text-xs font-semibold" style="color:var(--text-primary)">{{ $name }}</p>
                  @if($run->message && $run->status === 'failed')
                    <details class="mt-0.5 text-[11px] leading-snug">
                      <summary class="cursor-pointer select-none" style="color:{{ $bad }}">{{ \Illuminate\Support\Str::limit($run->message, 90) }}</summary>
                      <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 rounded-lg p-2" style="background:var(--content-bg);color:var(--text-secondary)">
                        <dt style="color:var(--text-muted)">Error</dt><dd class="break-words">{{ $run->message }}</dd>
                        <dt style="color:var(--text-muted)">Started</dt><dd class="tabular-nums">{{ $run->started_at?->timezone($tz)->format('d M Y, H:i:s') ?? '—' }}</dd>
                        <dt style="color:var(--text-muted)">Filter scope</dt><dd class="font-mono">{{ $run->scope_hash ? substr($run->scope_hash, 0, 16) : '—' }}</dd>
                        <dt style="color:var(--text-muted)">Recovery</dt><dd>The previous cached result (if any) kept being served; the next visit or warming run retries.</dd>
                      </dl>
                    </details>
                  @elseif($run->message)
                    <p class="mt-0.5 text-[11px] leading-snug" style="color:var(--text-muted)">{{ $run->message }}</p>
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
