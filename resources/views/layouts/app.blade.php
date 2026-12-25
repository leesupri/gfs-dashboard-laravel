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
        <div class="shrink-0 bg-amber-400 py-0.5 text-center text-[11px] font-semibold tracking-wide text-black" role="status">SIMULATION — synthetic data only. Not Quinos, not the portal database.</div>
      @endisset
      {{-- Header --}}
      {{-- The partial is the page's <header> landmark; this wrapper only positions it. --}}
      <div class="app-header shrink-0">
        @include('partials.header')
      </div>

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
  <div
    id="toast-container"
    x-data="gfsToast()"
    class="pointer-events-none fixed right-4 top-4 z-[99999] flex flex-col gap-2"
    style="width:min(360px, calc(100vw - 2rem))"
    aria-live="polite"
    aria-atomic="false"
  >
    <template x-for="t in toasts" :key="t.id">
      <div
        x-show="t.visible"
        x-transition:enter="transition ease-gfs duration-300"
        x-transition:enter-start="opacity-0 translate-x-6 scale-95"
        x-transition:enter-end="opacity-100 translate-x-0 scale-100"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100 translate-x-0 scale-100"
        x-transition:leave-end="opacity-0 translate-x-6 scale-95"
        class="pointer-events-auto relative overflow-hidden rounded-2xl shadow-2xl"
        :class="t.bg"
        role="alert"
      >
        {{-- Progress bar --}}
        <div class="absolute bottom-0 left-0 h-[3px] rounded-full bg-white/25 transition-none"
          :style="`width:${t.pct}%; transition: width ${t.dur}ms linear;`"></div>

        <div class="flex items-start gap-3 p-4">
          {{-- Icon --}}
          <div class="mt-0.5 shrink-0" x-html="t.icon"></div>

          {{-- Text --}}
          <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold text-white leading-snug" x-text="t.title"></p>
            <template x-if="t.body">
              <p class="mt-0.5 text-xs leading-relaxed text-white/70" x-text="t.body"></p>
            </template>
          </div>

          {{-- Close --}}
          <button @click="dismiss(t.id)"
            class="shrink-0 rounded-lg p-0.5 text-white/60 transition hover:bg-white/15 hover:text-white"
            aria-label="Close notification">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
            </svg>
          </button>
        </div>
      </div>
    </template>
  </div>

  <script>
  function gfsToast() {
    const ICONS = {
      success: `<svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>`,
      error:   `<svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>`,
      warning: `<svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>`,
      info:    `<svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>`,
    };
    const BG = {
      success: 'bg-green-600',
      error:   'bg-red-600',
      warning: 'bg-amber-500',
      info:    'bg-blue-600',
    };
    const TITLES = { success: 'Success', error: 'Error', warning: 'Warning', info: 'Info' };

    return {
      toasts: [],
      _id: 0,

      // Alpine v3 calls init() automatically. Do not also call it from an x-init attribute: every toast would show twice.
      init() {
        if (window.__gfsToastReady) return;
        window.__gfsToastReady = true;

        // Expose window.toast API
        window.toast = {
          success: (msg, body, dur) => this.show('success', msg, body, dur),
          error:   (msg, body, dur) => this.show('error',   msg, body, dur),
          warning: (msg, body, dur) => this.show('warning', msg, body, dur),
          info:    (msg, body, dur) => this.show('info',    msg, body, dur),
          dismiss: (id)             => this.dismiss(id),
        };

        // Auto-fire Laravel flash messages
        try {
          const flashes = JSON.parse(document.getElementById('__flash__')?.textContent || '[]');
          flashes.forEach((f, i) => setTimeout(() => this.show(f.type, f.message), i * 120));
        } catch (_) {}
      },

      show(type, message, body = null, duration = 4500) {
        const id = ++this._id;

        // Determine title vs body: if message is short treat as title, else split
        const title = typeof message === 'string' && message.length <= 60
          ? message
          : TITLES[type];
        const bodyText = body || (message !== title ? message : null);

        const toast = {
          id,
          type,
          title,
          body:    bodyText,
          icon:    ICONS[type]  || ICONS.info,
          bg:      BG[type]     || BG.info,
          dur:     duration,
          pct:     100,
          visible: true,
          _timer:  null,
        };

        this.toasts.push(toast);

        // Kick off progress bar animation on next frame
        this.$nextTick(() => {
          requestAnimationFrame(() => {
            const t = this.toasts.find(x => x.id === id);
            if (t) t.pct = 0;
          });
        });

        // Auto-dismiss
        toast._timer = setTimeout(() => this.dismiss(id), duration);
        return id;
      },

      dismiss(id) {
        const t = this.toasts.find(x => x.id === id);
        if (!t) return;
        clearTimeout(t._timer);
        t.visible = false;
        setTimeout(() => { this.toasts = this.toasts.filter(x => x.id !== id); }, 250);
      },
    };
  }
  </script>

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
          class="rounded-xl bg-amber-500 px-5 py-2 text-sm font-semibold transition hover:bg-amber-600 active:scale-95"
          {{-- Fixed dark ink: bg-amber-500 keeps #C4953E in both themes. 5.48:1, 4.61:1 on hover. White was 2.72:1. --}}
          style="color:#1F2A1F"
        >
          Got it
        </button>
      </div>
    </div>
  </dialog>
  @endif

</body>
</html>