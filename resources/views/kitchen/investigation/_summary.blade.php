{{-- Phase 6E.2 (RM-07): Order Investigation summary. Presenter: App\Services\Kitchen\Investigation\InvestigationSummary.
     A mark and a word carry each state, so colour is never the only signal. --}}
@php
  $state = $summary['state'];
  $mark = ['investigate' => '!', 'practice' => '◆', 'not_assessable' => '○', 'clear' => '●'][$state];
  $ink = ['investigate' => 'var(--gfs-status-warn)', 'practice' => 'var(--text-primary)', 'not_assessable' => 'var(--text-secondary)', 'clear' => 'var(--gfs-status-good)'][$state];
  $toneInk = ['attention' => 'var(--gfs-status-warn)', 'practice' => 'var(--text-primary)', 'muted' => 'var(--text-secondary)', 'plain' => 'var(--text-primary)'];
@endphp
<section id="summary" aria-labelledby="summary-heading" data-summary-state="{{ $state }}"
  class="rounded-2xl border bg-white p-4 shadow-sm sm:p-5" style="border-color:var(--card-border); box-shadow:var(--card-shadow)">
  <div class="flex flex-wrap items-start gap-x-3 gap-y-1">
    <span aria-hidden="true" class="mt-0.5 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full border text-sm font-bold" style="border-color:currentColor; color:{{ $ink }}">{{ $mark }}</span>
    <div class="min-w-0 flex-1">
      <p class="text-xs font-medium" style="color:var(--text-muted)">Investigation summary</p>
      <h2 id="summary-heading" class="text-lg font-semibold leading-snug" style="color:{{ $ink }}">{{ $summary['headline'] }}</h2>
      <p class="mt-1 text-sm" style="color:var(--text-primary)">{{ $summary['detail'] }}</p>
    </div>
  </div>
  <dl class="mt-4 grid grid-cols-1 gap-x-6 gap-y-3 border-t pt-4 sm:grid-cols-2 xl:grid-cols-3" style="border-color:var(--card-border)">
    @foreach ($summary['facts'] as $f)
      <div class="min-w-0" data-fact="{{ $f['key'] }}">
        <dt class="text-xs font-medium" style="color:var(--text-muted)">
          @if ($f['href'])<a href="{{ $f['href'] }}" class="inline-flex min-h-11 items-center hover:underline focus-visible:underline sm:min-h-0">{{ $f['label'] }}</a>@else{{ $f['label'] }}@endif
        </dt>
        <dd class="text-sm font-medium" style="color:{{ $toneInk[$f['tone']] ?? $toneInk['plain'] }}">{{ $f['value'] }}</dd>
        @if ($f['note'])<dd class="text-xs" style="color:var(--text-secondary)">{{ $f['note'] }}</dd>@endif
      </div>
    @endforeach
  </dl>
</section>
