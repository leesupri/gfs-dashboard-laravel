{{--
  Report Policies: per-report caching switch, freshness windows and scheduled warming.
  Changes are stored as overrides in app_settings (only differences from config/report_cache.php)
  and audited; "Reset" returns a report to the reviewed config. Source, permission, scope and
  weight are not editable here.
--}}
@php
  $human = "s => s >= 3600 ? (Math.round(s / 360) / 10) + ' h' : (s >= 60 ? Math.round(s / 60) + ' min' : s + ' s')";
@endphp

<div class="space-y-4">
  <div class="gfs-glass px-4 py-3 text-xs leading-relaxed" style="color:var(--text-secondary)">
    <p><strong style="color:var(--text-primary)">Current</strong> applies when the date range includes today (figures still changing);
      <strong style="color:var(--text-primary)">history</strong> when it is entirely in the past.
      Within <em>fresh</em> the cached result is served as is; up to <em>max stale</em> after that it is shown marked as stale
      while it is recalculated in the background; beyond that it is calculated on the visit.</p>
    <p class="mt-1">Scheduled warming also needs warming switched on for the system (Overview). Newly registered reports keep warming off until it is switched on here after review.</p>
  </div>

  <div class="grid grid-cols-1 gap-4 2xl:grid-cols-2">
    @foreach($policies as $key => $p)
      @php
        $d         = $defaults[$key] ?? null;
        $over      = $overrides[$key] ?? [];
        $cacheable = in_array($p->strategy, ['scheduled', 'on-demand'], true);
        $changed   = fn (string $path) => data_get($over, $path) !== null;
        $mark      = fn (string $path) => $changed($path) ? 'border-color:' . $warn : '';
        $num = [
            'current_fresh'     => [$p->current['fresh'],     $d?->current['fresh'],     60,  86400,  'current.fresh'],
            'current_max_stale' => [$p->current['max_stale'], $d?->current['max_stale'], 0,   172800, 'current.max_stale'],
            'history_fresh'     => [$p->history['fresh'],     $d?->history['fresh'],     60,  86400,  'history.fresh'],
            'history_max_stale' => [$p->history['max_stale'], $d?->history['max_stale'], 0,   172800, 'history.max_stale'],
        ];
      @endphp

      <section id="policy-{{ $key }}" class="gfs-card overflow-hidden scroll-mt-24"
        x-data="{ enabled: {{ $p->enabled ? 'true' : 'false' }}, warm: {{ $p->warm['enabled'] ? 'true' : 'false' }}, human: {{ $human }} }">
        <form method="POST" action="{{ route('settings.reportCache.policy') }}">
          @csrf
          <input type="hidden" name="report" value="{{ $key }}">

          <div class="flex flex-wrap items-start justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
            <div>
              <h2 class="text-base font-bold" style="color:var(--text-primary)">{{ $p->name }}</h2>
              <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
                <span class="font-mono">{{ $key }}</span> · {{ $p->strategy }} · @include('settings.report-cache.partials.class', ['c' => $classes[$key] ?? null, 'weight' => $p->weight]) · scope {{ $p->scope }} · permission <span class="font-mono">{{ $p->permission }}</span>
              </p>
              @if($over)
                <p class="mt-1 inline-flex items-center gap-1.5 text-[11px] font-medium" style="color:var(--text-secondary)">
                  <span class="h-1.5 w-1.5 rounded-full" style="background:{{ $warn }}" aria-hidden="true"></span>
                  Changed from the configured defaults (highlighted)
                </p>
              @endif
            </div>
            <label class="flex cursor-pointer select-none items-center gap-2 text-sm font-semibold" style="color:var(--text-primary)">
              {{-- Server-rendered state first, so the form is correct before (or without) Alpine. --}}
              <input type="checkbox" name="enabled" value="1" class="peer sr-only" x-model="enabled" @checked($p->enabled) @disabled(!$cacheable)>
              <span class="relative h-5 w-9 rounded-full transition-colors duration-300 ease-gfs peer-focus-visible:ring-2 peer-focus-visible:ring-green-600"
                style="background:{{ $p->enabled ? '#30553A' : 'var(--card-border)' }}"
                :style="{ background: enabled ? '#30553A' : 'var(--card-border)' }" aria-hidden="true">
                <span class="absolute left-0 top-0.5 h-4 w-4 rounded-full bg-white shadow transition-transform duration-300 ease-gfs"
                  style="transform:translateX({{ $p->enabled ? '1.125rem' : '0.125rem' }})"
                  :style="{ transform: enabled ? 'translateX(1.125rem)' : 'translateX(0.125rem)' }"></span>
              </span>
              <span x-text="enabled ? 'Caching on' : 'Caching off'">{{ $p->enabled ? 'Caching on' : 'Caching off' }}</span>
            </label>
          </div>

          <div class="space-y-4 px-5 py-4 transition-opacity duration-300" :class="enabled ? '' : 'opacity-60'">
            @unless($cacheable)
              <p class="text-xs" style="color:var(--text-muted)">Strategy "{{ $p->strategy }}" is never served from the cache; change it in config/report_cache.php after review.</p>
            @endunless

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
              @foreach(['current' => 'Current (includes today)', 'history' => 'History (past dates)'] as $w => $wLabel)
                <fieldset class="rounded-xl p-3" style="background:var(--content-bg)">
                  <legend class="sr-only">{{ $wLabel }}</legend>
                  <p class="{{ $label }}" style="color:var(--text-muted)">{{ $wLabel }}</p>
                  <div class="mt-2 grid grid-cols-2 gap-3">
                    @foreach(['fresh' => 'Fresh', 'max_stale' => 'Max stale'] as $f => $fLabel)
                      @php [$val, $def, $min, $max, $path] = $num["{$w}_{$f}"]; @endphp
                      <label class="block text-xs" style="color:var(--text-secondary)" x-data="{ v: {{ $val }} }">
                        {{ $fLabel }} <span style="color:var(--text-muted)">(seconds)</span>
                        <input type="number" name="{{ $w }}_{{ $f }}" min="{{ $min }}" max="{{ $max }}" step="1" required
                          x-model.number="v" value="{{ $val }}" class="{{ $field }} mt-1 w-full" style="{{ $fieldStyle }};{{ $mark($path) }}">
                        <span class="mt-0.5 block text-[11px] tabular-nums" style="color:var(--text-muted)">
                          = <span x-text="human(v)">{{ $mins($val) }}</span>@if($def !== null && $def !== $val) · default {{ $mins($def) }}@endif
                        </span>
                      </label>
                    @endforeach
                  </div>
                </fieldset>
              @endforeach
            </div>

            <div class="flex flex-wrap items-end gap-4 rounded-xl p-3" style="background:var(--content-bg)">
              <label class="flex cursor-pointer items-center gap-2 text-xs font-medium" style="color:var(--text-primary)">
                <input type="checkbox" name="warm_enabled" value="1" x-model="warm" class="h-4 w-4 rounded accent-green-700" @checked($p->warm['enabled']) @disabled(!$cacheable)>
                Scheduled warming
                @if($changed('warm.enabled'))<span class="h-1.5 w-1.5 rounded-full" style="background:{{ $warn }}" title="Changed from default" aria-label="changed"></span>@endif
              </label>
              <label class="text-xs" style="color:var(--text-secondary)" x-data="{ v: {{ $p->warm['interval'] }} }">
                Interval <span style="color:var(--text-muted)">(seconds, 300–86400)</span>
                <input type="number" name="warm_interval" min="300" max="86400" step="60" required x-model.number="v" value="{{ $p->warm['interval'] }}"
                  class="{{ $field }} mt-1 block w-32" style="{{ $fieldStyle }};{{ $mark('warm.interval') }}" :disabled="!warm">
                <span class="mt-0.5 block text-[11px]" style="color:var(--text-muted)">= <span x-text="human(v)">{{ $mins($p->warm['interval']) }}</span>
                  · targets {{ implode(', ', $p->warm['targets']) }}</span>
              </label>
              {{-- a disabled input is not submitted: keep the value when warming is off --}}
              <template x-if="!warm"><input type="hidden" name="warm_interval" value="{{ $p->warm['interval'] }}"></template>
            </div>
          </div>

          <div class="flex flex-wrap items-center justify-between gap-2 border-t px-5 py-3" style="border-color:var(--card-border)">
            <p class="text-[11px]" style="color:var(--text-muted)">Saved changes apply to the next visit and the next warming run; they are written to the audit log.</p>
            <div class="flex items-center gap-2">
              @if($over)
                <button type="submit" name="action" value="reset" class="{{ $btn }}" style="color:var(--text-secondary)" formnovalidate
                  onclick="return confirm('Reset {{ $p->name }} to the configured defaults?')">Reset to defaults</button>
              @endif
              <button type="submit" name="action" value="save" class="{{ $btn }} !text-white" style="background:#30553A;border:1px solid #30553A">Save policy</button>
            </div>
          </div>
        </form>
      </section>
    @endforeach
  </div>
</div>
