{{-- resources/views/partials/sidebar.blade.php
     One sidebar for every navigation layout: docked, overlay, push, reveal, icon rail,
     expanding and floating on desktop; the drawer or "More" sheet on phones. Layout and
     organisation come from the data-nav-* attributes of the root element (set before first paint by
     partials/navigation/prepaint) and resources/css/navigation.css; behaviour from the
     Alpine store in resources/js/navigation.js. Menu data: App\Services\Navigation\NavigationMenu. --}}
@php
  $navMenu     = \App\Services\Navigation\NavigationMenu::forRequest();
  $navGroups   = $navMenu->groups();
  $navSettings = $navMenu->settings();
  $activeGroup = $navMenu->activeGroupKey();
  $settingsActive = $navMenu->settingsActive();
@endphp

{{-- Backdrop for the modal states (phone drawer, desktop overlay and reveal) --}}
<div class="gfs-nav-backdrop gfs-scrim" @click="$store.nav.close(true)" aria-hidden="true"></div>

<aside id="gfs-sidebar" class="sidebar gfs-sidebar" aria-label="Sidebar"
  @mouseenter="$store.nav.hoverIn()" @mouseleave="$store.nav.hoverOut()"
  @focusin="$store.nav.focusIn($event)" @focusout="$store.nav.focusOut($event)">

  <div class="gfs-sb-head">
    <a href="{{ route('welcome') }}" class="gfs-sb-logo" data-tip="Home" @click="if ($store.nav.follow($event)) loading = true">
      <img src="{{ asset('images/brand/Logo_GUNDALING_full-color_tall_on-white.png') }}"
        alt="Gundaling Farmstead" width="1458" height="1667"
        class="h-8 w-auto opacity-0 scale-90 transition-all duration-500 ease-gfs"
        x-init="$nextTick(() => { $el.classList.remove('opacity-0','scale-90') })" />
    </a>
    <div class="gfs-sb-brand">
      <div class="text-sm font-semibold" style="color:var(--text-primary)">{{ config('brand.name') }}</div>
      <div class="truncate text-xs" style="color:var(--sidebar-text)">{{ $currentStaffUser->title ?? 'User' }}</div>
    </div>
    <button type="button" class="gfs-sb-btn gfs-sb-pin"
      @click="$store.nav.togglePin()"
      :aria-pressed="$store.nav.prefs.pinned ? 'true' : 'false'"
      :aria-label="$store.nav.prefs.pinned ? 'Unpin sidebar' : 'Pin sidebar open'"
      aria-pressed="false" aria-label="Pin sidebar open">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M9 4h6l-1 6 3 3H7l3-3-1-6Zm3 9v7"/>
      </svg>
    </button>
    <button type="button" class="gfs-sb-btn gfs-sb-close" @click="$store.nav.close(true)" aria-label="Close navigation">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/>
      </svg>
    </button>
  </div>

  <nav class="gfs-sb-nav{{ $activeGroup ? ' has-level' : '' }}" aria-label="Main navigation"
    data-active-group="{{ $activeGroup }}" data-settings-active="{{ $settingsActive ? '1' : '' }}"
    :class="{ 'has-level': $store.nav.level !== null, 'is-live': $store.nav.live }">
    @foreach($navGroups as $group)
      @include('partials.navigation.section', ['section' => $group])
    @endforeach
  </nav>

  <div class="gfs-sb-foot">
    @include('partials.navigation.section', ['section' => [
      'key' => 'settings', 'label' => 'Settings', 'icon' => 'settings',
      'items' => $navSettings, 'active' => $settingsActive,
    ]])

    <form method="POST" action="{{ route('logout') }}">
      @csrf
      <button type="submit" class="gfs-nav-item gfs-sb-logout" data-tip="Logout">
        <x-nav-icon name="logout" class="h-4 w-4 text-red-600" />
        <span class="gfs-nav-label">Logout</span>
      </button>
    </form>
  </div>

  {{-- Accordion: sections this staff member left expanded open before first paint (the store keeps them open). --}}
  <script>
    (function (aside) {
      var p = window.gfsNav && window.gfsNav.prefs;
      if (!p || p.org !== 'accordion') return;
      p.sections.forEach(function (key) {
        var section = aside.querySelector('[data-section="' + key + '"]');
        if (!section) return;
        section.classList.add('is-open');
        section.querySelector('.gfs-nav-group').setAttribute('aria-expanded', 'true');
      });
    })(document.currentScript.parentElement);
  </script>
</aside>
