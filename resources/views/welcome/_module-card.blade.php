{{-- One Welcome module card. $href, $label, $desc, $iconClass; the icon is either $iconPath (24 px outline path) or $navIcon (an x-nav-icon name). --}}
<a
  href="{{ $href }}"
  @click="loading = true"
  class="group flex items-start gap-4 rounded-2xl border bg-white p-4 transition-all duration-150
         hover:-translate-y-0.5 hover:shadow-md"
  style="border-color:var(--card-border); box-shadow:var(--card-shadow)"
>
  <div class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl transition-colors duration-150 {{ $iconClass }}">
    @isset($navIcon)
      <x-nav-icon :name="$navIcon" plain class="h-4 w-4" />
    @else
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
        <path stroke-linecap="round" stroke-linejoin="round" d="{{ $iconPath }}"/>
      </svg>
    @endisset
  </div>
  <div class="min-w-0 flex-1">
    {{-- The title wraps to at most two lines (never cut to one); the full text stays in the link's accessible name. --}}
    <div class="flex items-start justify-between gap-2">
      <p class="gfs-module-title text-sm font-semibold leading-snug line-clamp-2 wrap-break-word transition-colors duration-150 group-hover:text-green-700"
         style="color:var(--text-primary)">
        {{ $label }}
      </p>
      <svg class="mt-0.5 h-3.5 w-3.5 shrink-0 opacity-0 transition-all duration-150 group-hover:opacity-100 group-hover:translate-x-0.5"
           style="color:var(--text-muted)"
           fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
      </svg>
    </div>
    <p class="mt-1 text-xs leading-relaxed" style="color:var(--text-muted)">
      {{ $desc }}
    </p>
  </div>
</a>
