{{-- One chart card. The canvas is drawn by resources/js/pages/kitchen-analytics.js from the page's JSON payload; with
     no data the card says so instead of drawing an empty axis. --}}
<div class="gfs-card min-w-0 p-4 sm:p-5 {{ $class ?? '' }}" data-chart-card="{{ $id }}">
  <div class="mb-3">
    <h2 class="text-sm font-semibold" style="color:var(--text-primary)">{{ $heading }}
      @if (! empty($statDriven))<span class="ml-1 text-[11px] font-normal" style="color:var(--text-muted)" data-stat-label></span>@endif
    </h2>
    <p class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ $note }}</p>
  </div>
  @if (! empty($emptyText))
    <p class="flex h-24 items-center justify-center rounded-xl bg-gray-50 px-3 text-center text-xs" style="color:var(--text-muted)" data-chart-empty>{{ $emptyText }}</p>
  @else
    <div class="relative h-65">
      <canvas id="{{ $id }}" role="img" aria-label="{{ $heading }}"></canvas>
    </div>
  @endif
</div>
