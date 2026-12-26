@props(['title', 'subtitle' => null, 'icon' => 'alert', 'back' => null, 'backLabel' => null])
{{-- The page's own title: the header and the tab title fall back to it when the route has no entry in partials/header and the controller passes no $title. --}}
@section('page_title', $title)
<div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
  <div class="min-w-0">
    {{-- Phase 6E.4: the back link keeps a 44 px hit area on touch widths (RM-09); the title follows the portal h1 scale
         (DESIGN.md: 20 px phone, 24 px from 640 px, semibold; RM-19). --}}
    @if ($back)<a href="{{ $back }}" class="inline-flex min-h-11 items-center text-xs hover:underline sm:min-h-6" style="color:var(--text-secondary)">← {{ $backLabel }}</a>@endif
    <div class="flex items-center gap-2.5 {{ $back ? 'sm:mt-1' : '' }}">
      <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-green-600 shadow-sm">
        <x-nav-icon :name="$icon" class="h-4 w-4 text-white" :plain="true" />
      </div>
      <h1 class="text-xl font-semibold [overflow-wrap:anywhere] sm:text-2xl" style="color:var(--text-primary)">{{ $title }}</h1>
    </div>
    @if ($subtitle)<p class="mt-1 text-xs sm:ml-10.5" style="color:var(--text-muted)">{{ $subtitle }}</p>@endif
  </div>
  @if (trim($slot) !== '')<div class="flex flex-wrap items-center gap-2">{{ $slot }}</div>@endif
</div>
