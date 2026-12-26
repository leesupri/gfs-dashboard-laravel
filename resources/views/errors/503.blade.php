{{--
  503: scheduled maintenance (php artisan down), in the look of layouts/error.

  Self-contained on purpose: no @vite (a missing or rebuilding build must not break it), no route(), no
  session, no database or Quinos query, no authentication, inline CSS and root-relative assets only, so it
  renders while the databases are down, on the LAN (http) and through Cloudflare (https), and when Laravel
  pre-renders it (php artisan down --render="errors::503"), when the page is served before Composer loads.

  Wording: maintenance when the application is down for maintenance or the page is being pre-rendered
  (no $exception); any other 503 gets a neutral "temporarily unavailable" message, never "maintenance".
  The report-preparing page (ReportBeingPreparedException) is a separate view and is not affected.
  Nothing internal is shown: no exception message, no bypass secret. Retry-After is set by Laravel.
--}}
@php
  $maintenance = !isset($exception);
  if (!$maintenance) {
      try {
          $maintenance = app()->isDownForMaintenance();
      } catch (\Throwable) {
          $maintenance = false;
      }
  }
  $brandName = config('brand.name', 'GFS Portal');
  $owner = config('brand.owner', 'Gundaling Farmstead');
@endphp
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <meta name="color-scheme" content="dark">
  <title>{{ $maintenance ? 'Scheduled Maintenance' : 'Service Unavailable' }} — {{ $brandName }}</title>
  @include('partials.favicon')
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  {{-- Google Fonts as in layouts/error; the system font stack is used when it cannot load. --}}
  <link href="https://fonts.googleapis.com/css2?family=Sora:wght@400;500;600;700;800&display=swap" rel="stylesheet"> {{-- noqa Web:S5725 --}}
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body { margin: 0; }
    body {
      font-family: 'Sora', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
      background: #192219; color: #fff; min-height: 100vh; display: flex; flex-direction: column;
      -webkit-font-smoothing: antialiased;
    }
    .fixed { position: fixed; pointer-events: none; }
    .dots { inset: 0; background-image: radial-gradient(circle, rgba(255,255,255,0.5) 1px, transparent 1px);
      background-size: 28px 28px; animation: sparkle 3s ease-in-out infinite; }
    .orb-1 { top: -80px; right: -80px; width: 320px; height: 320px; border-radius: 50%;
      background: radial-gradient(circle, rgba(168,195,142,0.12), transparent 70%); }
    .orb-2 { bottom: -60px; left: -60px; width: 240px; height: 240px; border-radius: 50%;
      background: radial-gradient(circle, rgba(168,195,142,0.08), transparent 70%); }

    header, main, footer { position: relative; z-index: 1; }
    header { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 16px 24px;
      border-bottom: 1px solid rgba(255,255,255,0.07); }
    .brand { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .brand img { height: 36px; width: auto; filter: brightness(0) invert(1); opacity: 0.9; }
    .brand span { font-size: 14px; font-weight: 600; color: rgba(255,255,255,0.75); white-space: nowrap; }
    .pill { border-radius: 999px; padding: 4px 12px; font-size: 12px; font-weight: 600; white-space: nowrap;
      background: rgba(168,195,142,0.15); color: #A8C38E; border: 1px solid rgba(168,195,142,0.3); }

    main { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center;
      padding: 40px 24px 48px; text-align: center; }
    .mascot { position: relative; width: 208px; margin: 0 auto 4px; }
    .mascot img { display: block; width: 100%; height: auto; filter: drop-shadow(0 20px 40px rgba(168,195,142,0.18)); }
    .float { animation: float 4s ease-in-out infinite; }
    .gear { position: absolute; color: #A8C38E; }
    .gear svg { display: block; }
    .gear-1 { right: -6px; top: -10px; width: 30px; animation: spin 6s linear infinite; }
    .gear-2 { left: -2px; top: 18px; width: 20px; opacity: 0.7; animation: spin 4s linear infinite reverse; }

    .code { font-weight: 800; line-height: 1; font-size: clamp(80px, 14vw, 150px); user-select: none;
      background: linear-gradient(135deg, #A8C38E 0%, #527C42 50%, #A8C38E 100%);
      -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; color: #A8C38E;
      animation: glowPulse 2.5s ease-in-out infinite; }
    h1 { margin: 8px 0 0; font-size: clamp(20px, 3.2vw, 26px); font-weight: 700; color: rgba(255,255,255,0.95); }
    .lead { margin: 10px 0 0; font-size: 16px; font-weight: 600; color: #A8C38E; }
    .text { margin: 12px auto 0; max-width: 30rem; font-size: 14px; line-height: 1.65; color: rgba(255,255,255,0.6); }
    .thanks { margin: 10px auto 0; max-width: 30rem; font-size: 14px; color: rgba(255,255,255,0.5); }
    .actions { margin-top: 32px; display: flex; flex-wrap: wrap; justify-content: center; gap: 12px; }
    .btn { display: inline-flex; align-items: center; gap: 8px; min-height: 44px; border-radius: 12px; padding: 10px 20px; border: 0;
      font: inherit; font-size: 14px; font-weight: 600; color: #fff; cursor: pointer; text-decoration: none;
      background: linear-gradient(135deg, #527C42, #30553A); box-shadow: 0 4px 20px rgba(168,195,142,0.3);
      transition: transform .15s ease; }
    .btn:hover { transform: translateY(-2px); }
    .btn:active { transform: scale(0.97); }
    .btn:focus-visible { outline: 2px solid #A8C38E; outline-offset: 3px; }
    .btn svg { width: 16px; height: 16px; }

    footer { padding: 16px 24px; text-align: center; font-size: 12px; line-height: 1.7; color: rgba(255,255,255,0.6);
      border-top: 1px solid rgba(255,255,255,0.07); }
    footer strong { color: rgba(255,255,255,0.8); font-weight: 600; }

    .up-1, .up-2, .up-3, .up-4 { animation: slideUp .5s cubic-bezier(0.16,1,0.3,1) both; }
    .up-2 { animation-delay: .1s; } .up-3 { animation-delay: .2s; } .up-4 { animation-delay: .3s; }

    @keyframes float { 0%, 100% { transform: translateY(0) rotate(0); } 25% { transform: translateY(-12px) rotate(-2deg); } 75% { transform: translateY(-6px) rotate(1.5deg); } }
    @keyframes spin { to { transform: rotate(360deg); } }
    @keyframes glowPulse { 0%, 100% { filter: drop-shadow(0 0 18px rgba(168,195,142,0.25)); } 50% { filter: drop-shadow(0 0 36px rgba(168,195,142,0.5)); } }
    @keyframes sparkle { 0%, 100% { opacity: 0.03; } 50% { opacity: 0.07; } }
    @keyframes slideUp { from { opacity: 0; transform: translateY(24px); } to { opacity: 1; transform: translateY(0); } }

    @media (max-width: 480px) {
      header { padding: 12px 16px; }
      .brand img { height: 30px; }
      .brand span { display: none; }
      .mascot { width: 168px; }
    }
    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { animation: none !important; transition: none !important; }
    }
  </style>
</head>
<body>
  <div class="fixed dots" aria-hidden="true"></div>
  <div class="fixed orb-1" aria-hidden="true"></div>
  <div class="fixed orb-2" aria-hidden="true"></div>

  <header>
    <div class="brand">
      <img src="/images/brand/62.png" alt="Gundaling Farmstead">
      <span>Gundaling Farmstead</span>
    </div>
    <span class="pill">{{ $brandName }}</span>
  </header>

  <main>
    <div class="mascot up-1" aria-hidden="true">
      <span class="gear gear-1"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M19.4 13a7.6 7.6 0 0 0 0-2l2.1-1.6-2-3.5-2.5 1a7.4 7.4 0 0 0-1.7-1L15 3.3h-4l-.4 2.6a7.4 7.4 0 0 0-1.7 1l-2.5-1-2 3.5L6.6 11a7.6 7.6 0 0 0 0 2l-2.1 1.6 2 3.5 2.5-1c.5.4 1.1.7 1.7 1l.4 2.6h4l.4-2.6c.6-.3 1.2-.6 1.7-1l2.5 1 2-3.5L19.4 13ZM13 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7Z" transform="translate(-1 0)"/></svg></span>
      <span class="gear gear-2"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M19.4 13a7.6 7.6 0 0 0 0-2l2.1-1.6-2-3.5-2.5 1a7.4 7.4 0 0 0-1.7-1L15 3.3h-4l-.4 2.6a7.4 7.4 0 0 0-1.7 1l-2.5-1-2 3.5L6.6 11a7.6 7.6 0 0 0 0 2l-2.1 1.6 2 3.5 2.5-1c.5.4 1.1.7 1.7 1l.4 2.6h4l.4-2.6c.6-.3 1.2-.6 1.7-1l2.5 1 2-3.5L19.4 13ZM13 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7Z" transform="translate(-1 0)"/></svg></span>
      <div class="float"><img src="/images/brand/53-480.png" alt="" width="480" height="480"></div>
    </div>

    <div class="code up-2">503</div>

    @if($maintenance)
      <h1 class="up-3">Scheduled Maintenance</h1>
      <p class="lead up-3">We'll be back shortly.</p>
      <p class="text up-3">GFS Portal is temporarily unavailable while we perform system maintenance and improvements.</p>
      <p class="thanks up-3">Thank you for your patience and understanding.</p>
    @else
      <h1 class="up-3">Service Temporarily Unavailable</h1>
      <p class="text up-3">GFS Portal cannot handle this request right now. Please try again in a few moments.</p>
    @endif

    <div class="actions up-4">
      <a class="btn" href="" onclick="location.reload(); return false;">
        <svg fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
        Try again
      </a>
    </div>
  </main>

  <footer>
    <strong>Gundaling Farmstead — Technical Support</strong><br>
    © {{ date('Y') }} {{ $owner }}. All rights reserved.
  </footer>
</body>
</html>
