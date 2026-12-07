@props([
    'href',
    'label',
    'icon' => 'file',
    'active' => false,
])

{{-- Collapsed tooltip is position:fixed from the item's box, so the scrolling nav cannot clip it. --}}
<div class="relative group"
     x-data="{ tipX: 0, tipY: 0 }"
     @mouseenter="const r = $el.getBoundingClientRect(); tipX = r.right + 12; tipY = r.top + r.height / 2"
     @focusin="const r = $el.getBoundingClientRect(); tipX = r.right + 12; tipY = r.top + r.height / 2">
    <a href="{{ $href }}"
       @click="loading = true; mobileMenuOpen = false"
       :class="collapsed ? 'justify-center' : 'gap-3'"
       class="gfs-nav-link flex items-center rounded-xl px-3 py-2 text-sm font-medium
              {{ $active ? 'is-active' : 'hover:translate-x-0.5' }}"
       @if($active) aria-current="page" @endif
    >
        {{-- Active pill indicator --}}
        <span class="gfs-nav-pill absolute left-0 top-1/2 -translate-y-1/2 h-5 w-1 rounded-r transition-all duration-300 ease-gfs
                     {{ $active ? 'opacity-100' : 'opacity-0 group-hover:opacity-60' }}"
              style="background: var(--sidebar-pill)"></span>

        <x-nav-icon :name="$icon" :active="$active" />

        <span x-show="!collapsed" x-transition>
            {{ $label }}
        </span>
    </a>

    {{-- Tooltip when collapsed --}}
    <div x-show="collapsed"
         x-cloak
         :style="`left:${tipX}px; top:${tipY}px`"
         class="gfs-tooltip pointer-events-none fixed z-[9999] -translate-y-1/2
                whitespace-nowrap rounded-lg px-3 py-1.5 text-xs font-medium
                opacity-0 transition duration-200 group-hover:opacity-100 group-focus-within:opacity-100">
        {{ $label }}
    </div>
</div>
