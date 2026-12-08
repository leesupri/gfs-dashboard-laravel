{{--
  Smart Report Cache status line. $meta comes from ReportCacheResult::meta();
  null (caching off for this report) renders nothing, so the page looks exactly as before.
--}}
@props(['meta' => null])

@if($meta)
  @php
    $at       = $meta['computedAt'];
    $when     = $at ? $at->format('d M Y, H:i') . ' ' . $at->format('T') : '—';
    $mins     = $meta['interval'] ? max(1, (int) round($meta['interval'] / 60)) : null;
    $every    = $mins ? ($mins >= 60 && $mins % 60 === 0 ? ($mins / 60) . ' h' : $mins . ' min') : null;
    $state    = $meta['state'];
    $tone     = match ($state) {
        'stale'  => ['dot' => '#C9A24A', 'text' => 'var(--text-secondary)'],
        'failed' => ['dot' => '#B85A43', 'text' => '#B85A43'],
        default  => ['dot' => '#7FA36B', 'text' => 'var(--text-muted)'],
    };
    $staff      = app()->bound('currentStaffUser') ? app('currentStaffUser') : null;
    $canRefresh = $staff && $staff->hasAccess('settings.reportCache');
  @endphp

  <div {{ $attributes->merge(['class' => 'flex flex-wrap items-center gap-x-2 gap-y-1 text-xs']) }}
       style="color:{{ $tone['text'] }}" data-report-cache="{{ $state }}">
    <span class="inline-block h-1.5 w-1.5 shrink-0 rounded-full {{ $state === 'stale' && $meta['refreshing'] ? 'animate-pulse' : '' }}"
          style="background:{{ $tone['dot'] }}" aria-hidden="true"></span>

    @switch($state)
      @case('computed')
        <span>Calculated just now · {{ $when }}@if($every) · cached for {{ $every }}@endif</span>
        @break
      @case('fresh')
        <span>Cached data · last refreshed {{ $when }}@if($every) · refreshes every {{ $every }}@endif</span>
        @break
      @case('stale')
        <span>Stale data from {{ $when }} · refreshing in the background — reload in a moment for the latest figures</span>
        @break
      @case('failed')
        <span>Refresh failed — showing data from {{ $when }}. These figures may be out of date.</span>
        @break
    @endswitch

    @if($canRefresh)
      <form method="POST" action="{{ route('reportCache.refresh') }}" class="inline">
        @csrf
        <input type="hidden" name="report" value="{{ $meta['report'] }}">
        <input type="hidden" name="from" value="{{ $meta['params']['from'] ?? '' }}">
        <input type="hidden" name="to" value="{{ $meta['params']['to'] ?? '' }}">
        @foreach(\Illuminate\Support\Arr::except($meta['params'] ?? [], ['from', 'to']) as $name => $value)
          <input type="hidden" name="filters[{{ $name }}]" value="{{ $value }}">
        @endforeach
        <button type="submit"
          class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 font-medium underline-offset-2 transition hover:underline"
          style="color:var(--text-secondary)" title="Recalculate these figures now">
          <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
          </svg>
          Refresh
        </button>
      </form>
    @endif
  </div>

  @if(session('report_cache_notice'))
    <p class="mt-1 text-xs" style="color:var(--text-secondary)">{{ session('report_cache_notice') }}</p>
  @endif
@endif
