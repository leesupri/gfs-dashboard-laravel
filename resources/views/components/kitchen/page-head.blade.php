@props(['title', 'subtitle' => null, 'icon' => 'alert', 'back' => null, 'backLabel' => null])
{{-- The page's own title: the header and the tab title fall back to it when the route has no entry in partials/header and the controller passes no $title. --}}
@section('page_title', $title)
<div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
  <div class="min-w-0">
    @if ($back)<a href="{{ $back }}" class="text-xs hover:underline" style="color:var(--text-muted)">← {{ $backLabel }}</a>@endif
    <div class="flex items-center gap-2.5 {{ $back ? 'mt-1' : '' }}">
      <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-green-600 shadow-sm">
        <x-nav-icon :name="$icon" class="h-4 w-4 text-white" :plain="true" />
      </div>
      <h1 class="text-lg font-semibold" style="color:var(--text-primary)">{{ $title }}</h1>
    </div>
    @if ($subtitle)<p class="mt-1 text-xs sm:ml-10.5" style="color:var(--text-muted)">{{ $subtitle }}</p>@endif
  </div>
  @if (trim($slot) !== '')<div class="flex flex-wrap items-center gap-2">{{ $slot }}</div>@endif
</div>
