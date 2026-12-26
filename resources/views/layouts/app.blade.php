<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  @php
    // The tab title falls back to the page's own heading (<x-kitchen.page-head>) when no $title is passed.
    $tabTitle = ! empty($title) ? (string) $title
              : html_entity_decode(trim($__env->yieldContent('page_title')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  @endphp
  <title>{{ $tabTitle !== '' ? $tabTitle . ' — ' . config('brand.name') : config('brand.name') . ' — ' . config('brand.full_name') }}</title>
  <meta name="application-name" content="{{ config('brand.name') }}">
  <meta name="apple-mobile-web-app-title" content="{{ config('brand.name') }}">
  <meta name="description" content="{{ config('brand.full_name') }} — {{ config('brand.description') }}">
  <meta name="author" content="{{ config('brand.owner') }}">
  @include('partials.favicon')

  {{-- Sora: geometric, farmstead-premium. Pairs with the glassmorphism login. --}}
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700&display=swap" rel="stylesheet">

  {{-- Dark mode: applied before first paint so the page never flashes light. Toggle: header; logic: resources/js/theme.js --}}
  <script>try { if (localStorage.getItem('gfs-theme') === 'dark') document.documentElement.classList.add('dark'); } catch (e) {}</script>
  @include('partials.navigation.prepaint')

  @vite(['resources/css/app.css', 'resources/js/app.js'])

  {{-- Theme tokens, glass surfaces, shell and motion: resources/css/theme.css --}}
</head>

<body
  class="gfs-app"
  x-data="{ loading: false }"
  x-init="window.addEventListener('pageshow', () => loading = false)"
>

  {{-- ── Loading Overlay ────────────────────────────── --}}
  <div
    x-show="loading"
    x-transition:enter="transition ease-gfs duration-200"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-150"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    class="loading-overlay fixed inset-0 z-[999] flex items-center justify-center"
    style="display:none"
  >
    <div class="loading-card" role="status" aria-label="Loading {{ config('brand.name') }}">
      <img
        src="{{ asset('images/brand/62.png') }}"
        alt="Gundaling Farmstead"
        class="loading-logo"
        x-data="{ loaded: false }"
        @load="loaded = true"
        :class="{ 'opacity-0': !loaded }"
      >
      <div class="loading-dots">
        <span></span><span></span><span></span>
      </div>
    </div>
  </div>

  {{-- First Tab stop: jumps past the sidebar to the page content. --}}
  <a href="#main-content" class="gfs-skip-link">Skip to main content</a>

  {{-- ── App Shell ───────────────────────────────────── --}}
  <div class="gfs-shell flex h-screen overflow-hidden">

    @include('partials.sidebar')

    <div class="gfs-main-col flex min-w-0 flex-1 flex-col overflow-hidden">

      @isset($kitchenSimulation)
        <div class="shrink-0 bg-amber-400 py-0.5 text-center text-xs font-semibold tracking-wide text-black" role="status">SIMULATION — synthetic data only. Not Quinos, not the portal database.</div>
      @endisset
      {{-- Header --}}
      {{-- The partial is the page's <header> landmark; this wrapper only positions it. --}}
      <div class="app-header shrink-0">
        @include('partials.header')
      </div>
      {{-- Phase 6E.3C (Part D): below 1024px the notifications sit here, under the header, and this space grows to their
           height, so they push the page down instead of covering it (notifications.js reserveSpace). --}}
      <div class="gfs-toast-space shrink-0" aria-hidden="true"></div>

      {{-- Main --}}
      <main id="main-content" tabindex="-1" class="main-content page-animate min-h-0 flex-1 overflow-y-auto px-4 py-6 sm:px-6 lg:px-8">
        @yield('content')
      </main>

      {{-- Phone shortcut bar (bottom bar / floating pill): between the page and the footer --}}
      @include('partials.navigation.mobile-bar')

      {{-- Footer --}}
      <footer class="app-footer shrink-0">
        @include('partials.footer')
      </footer>

    </div>
  </div>

  {{-- ── Navigation: tooltip layer, appearance panel ── --}}
  <div id="gfs-nav-tip" class="gfs-tooltip gfs-nav-tip" aria-hidden="true"></div>
  @include('partials.navigation.appearance')

  {{-- ── Flash data for toast system ──────────────────── --}}
  @php
    $flashMessages = array_values(array_filter([
      session('success') ? ['type' => 'success', 'message' => session('success')] : null,
      session('error')   ? ['type' => 'error',   'message' => session('error')]   : null,
      session('warning') ? ['type' => 'warning', 'message' => session('warning')] : null,
      session('info')    ? ['type' => 'info',    'message' => session('info')]    : null,
      $errors->any()     ? ['type' => 'error',   'message' => $errors->first()]   : null,
    ]));
  @endphp
  <script id="__flash__" type="application/json">@json($flashMessages)</script>

  {{-- ── Global Toast Notification System ─────────────── --}}
  {{-- Phase 6E.3B (D-6E3A-10): resources/js/notifications.js. Success 4 s, information 6 s, warning 10 s, error until
       dismissed; paused while hovered or focused; at most three on screen (later ones wait); a repeat is not shown
       twice. Placed below the header row so its controls stay reachable. Errors are announced as alerts, the rest as
       status messages. Phase 6E.3C: below 1024px one at a time, full width under the header, with the page moved down
       by their height (theme.css .gfs-toast-space). Width and position: theme.css. --}}
  <div
    id="toast-container"
    x-data="gfsToast"
    class="gfs-toast-stack pointer-events-none fixed z-[99999] flex flex-col gap-2"
  >
    <template x-for="t in toasts" :key="t.id">
      <div
        x-show="t.visible"
        x-transition:enter="gfs-toast-enter"
        x-transition:enter-start="gfs-toast-from"
        x-transition:leave="gfs-toast-leave"
        x-transition:leave-end="gfs-toast-from"
        class="pointer-events-auto relative overflow-hidden rounded-2xl shadow-2xl"
        :class="bg(t)"
        :role="role(t)"
        :data-toast-type="t.type"
        @mouseenter="hold(t.id, 'hover', true)"
        @mouseleave="hold(t.id, 'hover', false)"
        @focusin="hold(t.id, 'focus', true)"
        @focusout="blurred(t.id, $event)"
        @keydown.escape.stop="dismiss(t.id)"
      >
        {{-- Time left (timed toasts only): stops while held; hidden when motion is reduced. --}}
        <template x-if="t.ms !== null">
          <template x-for="r in [t.restarts]" :key="r">
            <div class="gfs-toast-progress absolute bottom-0 left-0 h-[3px] w-full rounded-full bg-current opacity-30"
              :style="`animation-duration:${t.ms}ms; animation-play-state:${t.paused ? 'paused' : 'running'}`" aria-hidden="true"></div>
          </template>
        </template>

        <div class="flex items-start gap-3 p-4">
          <div class="mt-0.5 shrink-0" x-html="icon(t)"></div>

          <div class="min-w-0 flex-1">
            <p class="break-words text-sm font-semibold leading-snug" x-text="t.title"></p>
            <template x-if="t.body">
              {{-- Phase 6E.3: full ink, never faded (refusal reasons are read here). --}}
              <p class="mt-0.5 break-words text-xs leading-relaxed" x-text="t.body"></p>
            </template>
            <template x-if="t.ms === null">
              <p class="mt-1 text-xs font-medium">Stays until you close it.</p>
            </template>
          </div>

          {{-- Phase 6E.3A: full ink; 44px target, the negative margin keeps the layout. --}}
          <button type="button" @click="dismiss(t.id)"
            class="-m-3.5 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg transition hover:bg-black/10 active:bg-black/20 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-4px] focus-visible:outline-current"
            :aria-label="`Close notification: ${t.title}`">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
            </svg>
          </button>
        </div>
      </div>
    </template>

    {{-- Waiting notifications and closing all: only when there is more than one. --}}
    <div x-show="toastsWaiting.length > 0 || shown() > 1" x-cloak
      class="pointer-events-auto flex items-center justify-end gap-3 rounded-xl px-2 text-xs font-medium"
      style="background:var(--card-bg); color:var(--text-primary); box-shadow:var(--gfs-shadow-sm)">
      <span x-show="toastsWaiting.length > 0" role="status"
        x-text="toastsWaiting.length === 1 ? '1 more notification waiting' : `${toastsWaiting.length} more notifications waiting`"></span>
      <button type="button" @click="dismissAll()"
        class="min-h-11 rounded-lg px-3 font-semibold underline-offset-2 hover:underline">Close all</button>
    </div>
  </div>

  @include('partials.session-guard')

  @stack('scripts')

  {{-- ── Today-Restricted Modal ──────────────────────────── --}}
  @if(session('today_restricted'))
  <style>
    #today-restrict-dlg::backdrop { background: var(--gfs-scrim); backdrop-filter: blur(var(--gfs-blur-lg)); animation: gfs-dlg-fade var(--gfs-dur-modal-in) var(--gfs-ease); }
    #today-restrict-dlg[open] { animation: gfs-dlg-in var(--gfs-dur-modal-in) var(--gfs-ease); }
    @keyframes gfs-dlg-in { from { opacity: 0; transform: translate(-50%, calc(-50% + 10px)) scale(0.98); } }
    @keyframes gfs-dlg-fade { from { opacity: 0; } }
    @media (prefers-reduced-motion: reduce) { #today-restrict-dlg[open], #today-restrict-dlg::backdrop { animation: none; } }
    #today-restrict-dlg { border: none; padding: 0; border-radius: 1rem; box-shadow: var(--gfs-shadow-lg), 0 25px 50px -12px rgba(15,29,20,0.25); max-width: 24rem; width: calc(100% - 2rem); background: var(--card-bg); position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%); margin: 0; }
  </style>
  <dialog
    id="today-restrict-dlg"
    x-data
    x-init="$el.showModal()"
    aria-labelledby="today-restrict-title"
  >
    <div class="h-1.5 w-full bg-amber-400 rounded-t-2xl"></div>

    <div class="p-6">
      <div class="flex items-start gap-4">
        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-amber-100">
          <svg class="h-6 w-6 text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
          </svg>
        </div>
        <div>
          <h2 id="today-restrict-title" class="text-base font-bold" style="color:var(--text-primary)">
            Today's Report Not Yet Available
          </h2>
          <p class="mt-1.5 text-sm leading-relaxed" style="color:var(--text-secondary)">
            Today's data is only accessible after <span class="font-semibold" style="color:var(--text-primary)">end-of-day closing</span> has been completed in the POS system.
          </p>
          <p class="mt-2 text-sm" style="color:var(--text-secondary)">
            You can still review <span class="font-semibold" style="color:var(--text-primary)">yesterday</span> and all earlier dates using the date filter.
          </p>
        </div>
      </div>

      <div class="mt-5 flex justify-end">
        <button
          type="button"
          onclick="document.getElementById('today-restrict-dlg').close()"
          class="min-h-11 rounded-xl bg-amber-500 px-5 py-2 text-sm font-semibold transition hover:bg-amber-600 active:scale-95"
          {{-- --gfs-on-warning (#1F2A1F): bg-amber-500 keeps #C4953E in both themes. 5.48:1, 4.61:1 on hover. White was 2.72:1. --}}
          style="color:var(--gfs-on-warning)"
        >
          Got it
        </button>
      </div>
    </div>
  </dialog>
  @endif

</body>
</html>