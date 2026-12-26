<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ ($title ?? 'Oops!') . ' — ' . config('brand.name') }}</title>
  <meta name="application-name" content="{{ config('brand.name') }}">
  <meta name="apple-mobile-web-app-title" content="{{ config('brand.name') }}">
  <meta name="description" content="{{ config('brand.full_name') }} — {{ config('brand.description') }}">
  <meta name="author" content="{{ config('brand.owner') }}">
  @include('partials.favicon')
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  {{-- Google Fonts — SRI omitted intentionally; same as app.blade.php --}}
  <link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700&display=swap" rel="stylesheet"> {{-- noqa Web:S5725 --}}

  {{-- Phase 6E.4 (RM-17): the public pages (support tickets, "report preparing") follow the portal theme of this browser,
       applied before the first paint as in layouts/app. The colours are the portal tokens, so dark mode is the same remap. --}}
  <script>try { if (localStorage.getItem('gfs-theme') === 'dark') document.documentElement.classList.add('dark'); } catch (e) {}</script>

  @vite(['resources/css/app.css', 'resources/js/app.js'])

  <style>
    /* One entrance, under a second, only when the visitor allows motion. Nothing loops (DESIGN.md, Motion). */
    @keyframes gfs-public-up { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }
    @media (prefers-reduced-motion: no-preference) {
      .slide-up-1, .slide-up-2, .slide-up-3, .slide-up-4 { animation: gfs-public-up 400ms cubic-bezier(0.22, 1, 0.36, 1) backwards; }
      .slide-up-2 { animation-delay: 60ms; }
      .slide-up-3 { animation-delay: 120ms; }
      .slide-up-4 { animation-delay: 180ms; }
    }
  </style>
</head>

<body class="gfs-app flex min-h-screen flex-col">

  <header class="app-header flex items-center justify-between gap-3 px-4 py-3 sm:px-6">
    <a href="{{ route('welcome') }}" class="flex min-h-11 min-w-0 items-center gap-3 rounded-xl">
      <img src="{{ asset('images/brand/Logo_GUNDALING_full-color_tall_on-white.png') }}" alt="Gundaling Farmstead"
        width="1458" height="1667" class="h-9 w-auto shrink-0">
      <span class="min-w-0">
        <span class="block truncate text-sm font-semibold" style="color:var(--text-primary)">{{ config('brand.name') }}</span>
        <span class="block truncate text-xs" style="color:var(--text-muted)">{{ config('brand.full_name') }}</span>
      </span>
    </a>
  </header>

  <main id="main-content" class="relative flex flex-1 flex-col items-center justify-center px-4 py-8 text-center sm:px-6 sm:py-12">
    @yield('content')
  </main>

  <footer class="app-footer px-4 py-4 text-center text-xs" style="color:var(--text-muted)">
    © {{ date('Y') }} {{ config('brand.owner') }}. All rights reserved.
  </footer>

</body>
</html>
