{{-- Phone shortcut bar (bottom bar or floating pill, chosen in Navigation appearance). Home and
     a few permitted pages; everything else, Settings included, is under "More", which opens the
     sidebar as a sheet. Hidden (display:none) on wider screens and in the drawer layout. --}}
@php
  $navMenu   = \App\Services\Navigation\NavigationMenu::forRequest();
  $shortcuts = $navMenu->shortcuts();
@endphp
<nav class="gfs-mobile-bar" aria-label="Shortcuts">
  <ul class="gfs-mb-list">
    @foreach($shortcuts as $shortcut)
      <li>
        <a href="{{ $shortcut['href'] }}"
           class="gfs-mb-link{{ $shortcut['active'] ? ' is-active' : '' }}"
           @if($shortcut['active']) aria-current="page" @endif
           @if($shortcut['short'] !== $shortcut['label']) aria-label="{{ $shortcut['label'] }}" title="{{ $shortcut['label'] }}" @endif
           @click="if ($store.nav.follow($event)) loading = true">
          <span class="gfs-mb-icon"><x-nav-icon :name="$shortcut['bar_icon']" plain /></span>
          <span class="gfs-mb-text">{{ $shortcut['short'] }}</span>
        </a>
      </li>
    @endforeach
    <li>
      <button type="button" class="gfs-mb-link{{ $navMenu->activeInMore() ? ' is-active' : '' }}"
        aria-controls="gfs-sidebar" aria-expanded="false"
        :aria-expanded="$store.nav.open ? 'true' : 'false'"
        @click="$store.nav.toggle($el)">
        <span class="gfs-mb-icon"><x-nav-icon name="dots" plain class="h-6 w-6" /></span>
        <span class="gfs-mb-text">More</span>
      </button>
    </li>
  </ul>
</nav>
