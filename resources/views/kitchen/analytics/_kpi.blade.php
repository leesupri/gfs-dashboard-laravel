{{-- One KPI card: value, metric id, accessible definition (a toggletip: button + live region), optional sub line. --}}
@php
  $tipId = 'kpi-def-' . $id;
  $stats = $stats ?? null;
@endphp
<div class="gfs-card flex min-w-0 flex-col gap-1 p-3.5" data-kpi="{{ $id }}" @if ($stats !== null) data-kpi-stats='@json($stats)' @endif
  x-data="{ tip: false }" @keydown.escape="tip = false" @click.outside="tip = false">
  <div class="flex items-start justify-between gap-2">
    <span class="min-w-0 text-[11px] font-medium leading-snug" style="color:var(--text-muted)">{{ $kpi['label'] }}</span>
    <button type="button" class="-m-1 shrink-0 rounded-full p-1 transition hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-green-400"
      @click="tip = !tip" @mouseenter="tip = true" @mouseleave="tip = false" :aria-expanded="tip.toString()" aria-controls="{{ $tipId }}"
      aria-label="Definition of {{ $kpi['label'] }}">
      <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" style="color:var(--text-muted)"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/></svg>
    </button>
  </div>
  @if (! empty($href))
    <a href="{{ $href }}" class="break-words text-xl font-semibold leading-tight tabular-nums hover:underline" style="color:var(--text-primary)" data-kpi-value>{{ $display }}</a>
  @else
    <div class="break-words text-xl font-semibold leading-tight tabular-nums" style="color:var(--text-primary)" data-kpi-value>{{ $display }}</div>
  @endif
  @if (! empty($sub) || ! empty($badge))
    <div class="flex flex-wrap items-center gap-1.5 text-[11px] leading-snug" style="color:var(--text-muted)">
      @if (! empty($badge))<span class="rounded-full bg-amber-50 px-1.5 py-px text-[10px] font-medium text-amber-800 ring-1 ring-amber-200">{{ $badge }}</span>@endif
      @if (! empty($sub))<span class="min-w-0 break-words">{{ $sub }}</span>@endif
    </div>
  @endif
  <div id="{{ $tipId }}" role="status" aria-live="polite">
    <p x-show="tip" x-cloak class="mt-1 rounded-lg bg-gray-50 px-2.5 py-2 text-[11px] leading-snug" style="color:var(--text-secondary)">
      {{ $kpi['definition'] }} <span class="whitespace-nowrap font-mono text-[10px]" style="color:var(--text-muted)">[{{ $kpi['metric'] }}]</span>
    </p>
  </div>
</div>
