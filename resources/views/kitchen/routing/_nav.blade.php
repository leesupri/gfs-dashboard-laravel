{{-- Routing pages: tabs and configuration evidence freshness. Expects $freshness; $active = items|stations|terminals|printers|rules|matrix. --}}
@php
  $tabLinks = [
    'items' => ['Items', route('kitchen.routing')],
    'stations' => ['Station text', route('kitchen.routing', ['tab' => 'stations'])],
    'terminals' => ['Terminals', route('kitchen.routing', ['tab' => 'terminals'])],
    'printers' => ['Printer inventory', route('kitchen.printers')],
    'rules' => ['Routing rules', route('kitchen.routing-rules')],
    'matrix' => ['Routing matrix', route('kitchen.routing-matrix')],
  ];
  $fs = $freshness['state'];
@endphp
<nav class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1" aria-label="Routing views">
  @foreach ($tabLinks as $key => [$label, $url])
    <a href="{{ $url }}" @if ($active === $key) aria-current="page" @endif
      class="inline-flex min-h-11 items-center whitespace-nowrap rounded-xl px-3 py-1.5 text-sm font-medium transition sm:min-h-9 {{ $active === $key ? 'bg-green-600 text-white shadow-sm' : 'border bg-white hover:bg-gray-50' }}"
      @if ($active !== $key) style="border-color:var(--card-border); color:var(--text-primary)" @endif>{{ $label }}</a>
  @endforeach
</nav>
<div role="status" class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border px-4 py-2.5 text-sm {{ $fs === 'fresh' ? 'bg-white' : 'border-amber-200 bg-amber-50 text-amber-800' }}"
  @if ($fs === 'fresh') style="border-color:var(--card-border); color:var(--text-secondary)" @endif>
  <x-nav-icon :name="$fs === 'fresh' ? 'activity' : 'alert'" class="h-4 w-4 shrink-0" :plain="true" />
  @if ($fs === 'unavailable')
    <span><span class="font-semibold">Configuration evidence unavailable.</span> The collector has never read the printer, item and terminal configuration. Nothing below can be confirmed.</span>
  @else
    <span><span class="font-semibold">{{ $fs === 'fresh' ? 'Configuration read' : 'Configuration evidence is stale:' }}</span>
      last read {{ \Illuminate\Support\Carbon::parse($freshness['last_success_at'])->format('d M Y H:i') }}
      ({{ \App\Services\Kitchen\Exceptions\ExceptionRecorder::duration((int) $freshness['age_seconds']) }} ago).
      @if ($fs !== 'fresh') Quinos may have changed since; this is the last observed configuration. @endif</span>
  @endif
  <span class="text-xs" style="color:var(--text-muted)">Local snapshots only. Quinos is never queried from this page.</span>
</div>
