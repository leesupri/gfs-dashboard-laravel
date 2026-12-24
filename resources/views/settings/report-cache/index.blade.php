@extends('layouts.app')

{{--
  Settings → Report Cache Management (permission settings.reportCache).
  Tabs are separate requests (?tab=…), so only the open tab's data is loaded and the
  System Health checks run only when that tab is opened. Each tab is a partial in tabs/.
  Data: App\Http\Controllers\ReportCacheController::index → App\Services\Reports\ReportCacheMonitor,
  ReportCacheHealth, ReportCachePruner. To add something, extend those and render it in a tab.
  Every figure shown is measured or configured; nothing is estimated.
--}}

@php
  $tz    = config('report_cache.timezone', 'Asia/Jakarta');
  $staff = app('currentStaffUser');
  $o     = $overview;

  $kb = fn (?int $b) => $b === null ? '—' : ($b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : number_format($b / 1024, 1) . ' KB');
  $secs = fn (?int $ms) => $ms === null ? '—' : ($ms >= 1000 ? number_format($ms / 1000, 1) . ' s' : $ms . ' ms');
  $ago = function (?int $s) {
      if ($s === null) return '';
      if ($s < 60) return 'just now';
      if ($s < 3600) return floor($s / 60) . ' min ago';
      if ($s < 86400) return floor($s / 3600) . ' h ' . floor(($s % 3600) / 60) . ' min ago';
      return floor($s / 86400) . ' d ago';
  };
  $mins = fn (int $s) => $s >= 3600 ? rtrim(rtrim(number_format($s / 3600, 1), '0'), '.') . ' h' : ($s >= 60 ? round($s / 60) . ' min' : $s . ' s');

  // Status tones, the same three as the cache-status line on report pages.
  // Always paired with a word, never colour alone.
  $good = 'var(--gfs-status-good)'; $warn = 'var(--gfs-status-warn)'; $bad = 'var(--gfs-status-bad)'; $off = 'var(--text-muted)';
  $runTone = fn (string $s) => match ($s) {
      'success'     => [$good, 'Success'],
      'failed'      => [$bad,  'Failed'],
      'too-large'   => [$warn, 'Too large'],
      'over-budget' => [$warn, 'Over budget'],
      default       => [$off,  ucfirst($s)],
  };
  $triggerLabel = ['request' => 'Page visit', 'stale-refresh' => 'Background refresh', 'manual' => 'Manual refresh', 'schedule' => 'Scheduled warm', 'console' => 'Console'];

  // Shared control styles.
  $btn      = 'inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1 text-xs font-medium transition hover:opacity-80 disabled:opacity-40';
  $btnStyle = 'background:var(--card-bg);color:var(--text-primary);border:1px solid var(--card-border)';
  $field      = 'rounded-lg px-2.5 py-1.5 text-xs outline-none tabular-nums';
  $fieldStyle = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)';
  $label    = 'text-[10px] font-semibold uppercase tracking-wider';

  $tabLabels = [
      'overview' => 'Overview',
      'policies' => 'Report Policies',
      'entries'  => 'Cache Entries',
      'history'  => 'Execution History',
      'config'   => 'Configuration',
      'health'   => 'System Health',
  ];
  $tabIcons = [
      'overview' => 'M4 6a2 2 0 012-2h3a2 2 0 012 2v3a2 2 0 01-2 2H6a2 2 0 01-2-2V6zm9 0a2 2 0 012-2h3a2 2 0 012 2v3a2 2 0 01-2 2h-3a2 2 0 01-2-2V6zM4 15a2 2 0 012-2h3a2 2 0 012 2v3a2 2 0 01-2 2H6a2 2 0 01-2-2v-3zm9 0a2 2 0 012-2h3a2 2 0 012 2v3a2 2 0 01-2 2h-3a2 2 0 01-2-2v-3z',
      'policies' => 'M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4',
      'entries'  => 'M4 7v10c0 2 3.6 3.5 8 3.5s8-1.5 8-3.5V7M4 7c0 2 3.6 3.5 8 3.5S20 9 20 7M4 7c0-2 3.6-3.5 8-3.5S20 5 20 7m0 5c0 2-3.6 3.5-8 3.5S4 14 4 12',
      'history'  => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
      'config'   => 'M10.3 4.3c.4-1.8 3-1.8 3.4 0a1.7 1.7 0 002.6 1.1c1.5-.9 3.3.8 2.4 2.4a1.7 1.7 0 001 2.5c1.8.5 1.8 3 0 3.5a1.7 1.7 0 00-1 2.5c.9 1.6-.9 3.3-2.4 2.4a1.7 1.7 0 00-2.6 1.1c-.4 1.8-3 1.8-3.4 0a1.7 1.7 0 00-2.6-1.1c-1.5.9-3.3-.8-2.4-2.4a1.7 1.7 0 00-1-2.5c-1.8-.5-1.8-3 0-3.5a1.7 1.7 0 001-2.5c-.9-1.6.9-3.3 2.4-2.4a1.7 1.7 0 002.6-1.1zM15 12a3 3 0 11-6 0 3 3 0 016 0z',
      'health'   => 'M4.3 12.7A4.5 4.5 0 0112 6.6a4.5 4.5 0 017.7 6.1L12 20.5l-7.7-7.8zM3 12h4l2-3 3 6 2-3h7',
  ];
@endphp

@section('content')
<div class="space-y-5">

  {{-- Page header --}}
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h1 class="text-2xl font-bold" style="color:var(--text-primary)">Report Cache Management</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">
        Cached reports, their policies, entries, history and health.
        <span style="color:var(--text-muted)">· {{ $o['now']->format('d M Y, H:i') }} WIB</span>
      </p>
    </div>
    <a href="{{ route('settings.reportCache', request()->query()) }}" class="{{ $btn }} !px-3 !py-2 !text-sm" style="{{ $btnStyle }}">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
      </svg>
      Reload
    </a>
  </div>

  @if(session('report_cache_notice'))
    <div class="gfs-card px-4 py-3 text-sm" role="status" style="color:var(--text-primary)">{{ session('report_cache_notice') }}</div>
  @endif

  @if(!$o['store_reachable'])
    <div class="gfs-card flex gap-3 px-4 py-3 text-sm" role="alert" style="border-color:{{ $bad }}">
      <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full" style="background:{{ $bad }}" aria-hidden="true"></span>
      <div style="color:var(--text-primary)">
        <p class="font-semibold">Cache store unreachable</p>
        <p class="mt-0.5 text-xs" style="color:var(--text-secondary)">
          Reports are calculated live on every visit. If this is a new installation, run the report-cache migration
          (<code>php artisan migrate</code>, see docs/report-cache.md).
        </p>
      </div>
    </div>
  @endif

  {{-- Tabs --}}
  <nav class="gfs-tabs" aria-label="Report cache sections"
    x-data x-init="const a = $el.querySelector('[aria-current]'); if (a) $el.scrollLeft = a.offsetLeft - 16">
    @foreach($tabs as $t)
      <a href="{{ route('settings.reportCache', ['tab' => $t]) }}" class="gfs-tab" @if($tab === $t) aria-current="page" @endif>
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="{{ $tabIcons[$t] }}"/>
        </svg>
        {{ $tabLabels[$t] }}
      </a>
    @endforeach
  </nav>

  <div class="gfs-tab-panel" id="rc-panel">
    @include('settings.report-cache.tabs.' . $tab)
  </div>

</div>
@endsection
