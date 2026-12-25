<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — {{ config('brand.name') }}</title>
    @include('partials.favicon')
    <meta name="application-name" content="{{ config('brand.name') }}">
    <meta name="description" content="{{ config('brand.full_name') }} — {{ config('brand.description') }}">
    <meta name="author" content="{{ config('brand.owner') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        /* Inter font — clean, professional, dashboard-grade */
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600&display=swap');

        * { font-family: 'Inter', ui-sans-serif, system-ui, sans-serif; }

        /* Full-bleed background image */
        .bg-scene {
            background-image: url('{{ asset('images/brand/login-bg.jpeg') }}');
            /* ↑ Replace login-bg.jpg with your actual filename */
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
        }

        /* Frosted glass card. Phase 6E.2 (RM-12): the tint is dark forest at 72 % so white text stays above
           WCAG AA over the brightest part of the photo (measured backdrop #ADB8AB: labels 6.9:1, the faintest
           line 5.3:1). The cream tint at 13 % left the labels at 1.6:1. The blur still shows the photo. */
        .glass-card {
            background: rgba(24, 36, 26, 0.72);
            backdrop-filter: blur(14px) saturate(1.1);
            -webkit-backdrop-filter: blur(14px) saturate(1.1);
            border: 1px solid rgba(255, 253, 247, 0.22);
            box-shadow:
                0 10px 32px rgba(15, 29, 20, 0.30),
                inset 0 1px 0 rgba(255, 255, 255, 0.16);
            animation: gfs-page-enter 450ms cubic-bezier(0.22, 1, 0.36, 1) backwards;
        }
        @media (prefers-reduced-transparency: reduce) {
            .glass-card { background: rgba(32, 42, 32, 0.92); backdrop-filter: none; -webkit-backdrop-filter: none; }
        }

        /* Frosted input */
        .glass-input {
            background: rgba(255, 253, 247, 0.08);
            border: 1px solid rgba(255, 253, 247, 0.26);
            color: white;
            transition: background 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
        }
        .glass-input::placeholder { color: rgba(255,255,255,0.75); }
        .glass-input:focus {
            background: rgba(255, 253, 247, 0.12);
            border-color: rgba(168, 195, 142, 0.85);
            box-shadow: 0 0 0 3px rgba(168, 195, 142, 0.28);
            outline: none;
        }

        /* Login button */
        .btn-login {
            background: #30553A;
            color: #ffffff;
            font-weight: 600;
            letter-spacing: 0.01em;
            border: 1px solid rgba(168, 195, 142, 0.35);
            transition: background 0.18s ease, transform 0.18s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.2s ease;
            box-shadow: 0 1px 2px rgba(15, 29, 20, 0.25), 0 6px 18px rgba(15, 29, 20, 0.30);
        }
        .btn-login:hover {
            background: #527C42;
            box-shadow: 0 2px 4px rgba(15, 29, 20, 0.25), 0 10px 24px rgba(15, 29, 20, 0.32);
            transform: translateY(-1px);
        }
        .btn-login:active {
            transform: translateY(0) scale(0.98);
            box-shadow: 0 1px 4px rgba(15, 29, 20, 0.25);
        }
        .btn-login:focus-visible { outline: 2px solid #A8C38E; outline-offset: 2px; }

        /* Subtle gradient overlay on top of photo */
        .photo-overlay {
            background: linear-gradient(
                135deg,
                rgba(25, 34, 25, 0.66) 0%,
                rgba(48, 85, 58, 0.32) 50%,
                rgba(25, 34, 25, 0.60) 100%
            );
        }

        /* Label styling */
        .field-label {
            color: rgba(255, 255, 255, 0.85);
            font-size: 0.8125rem;
            font-weight: 500;
            letter-spacing: 0.02em;
        }

        /* Divider */
        .glass-divider {
            border-color: rgba(255, 255, 255, 0.15);
        }
    </style>
</head>

<body class="bg-scene min-h-screen">
@isset($kitchenSimulation)
  <div class="fixed inset-x-0 top-0 z-[1000] bg-amber-400 py-0.5 text-center text-[11px] font-semibold tracking-wide text-black" role="status">SIMULATION — synthetic data only. Not Quinos, not the portal database.</div>
@endisset

    {{-- Gradient overlay on photo --}}
    <div class="photo-overlay fixed inset-0"></div>

    {{-- Center the card --}}
    <main class="relative z-10 min-h-screen flex items-center justify-center px-4 py-12">
        <div class="glass-card w-full max-w-sm rounded-3xl px-8 py-10">

            {{-- Brand --}}
            <div class="text-center mb-8">
                <img
                    src="{{ asset('images/brand/Logo_GUNDALING_full-color_tall_on-white.png') }}"
                    alt="Gundaling Farmstead"
                    class="mx-auto h-25 w-auto mb-5 drop-shadow-lg"
                    
                >
                <h1 class="text-lg font-semibold text-white leading-tight">
                    {{ config('brand.name') }}
                </h1>
                <p class="text-xs text-white/80 mt-1 font-light tracking-wide">
                    {{ config('brand.description') }}
                </p>
                <p class="text-[11px] text-white/75 mt-1 font-light tracking-wide">
                    Staff access only
                </p>
            </div>

            {{-- Error alert --}}
            @if ($errors->any())
                <div id="login-error" role="alert" class="mb-5 rounded-xl px-4 py-3 text-sm text-red-200"
                     style="background: rgba(184,90,67,0.18); border: 1px solid rgba(184,90,67,0.30);">
                    <div class="flex items-center gap-2">
                        <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                  d="M12 9v3m0 4h.01M10.29 3.86L1.82 18a1.5 1.5 0 001.3 2.25h17.76a1.5 1.5 0 001.3-2.25L13.71 3.86a1.5 1.5 0 00-2.42 0z"/>
                        </svg>
                        {{ $errors->first() }}
                    </div>
                </div>
            @endif

            {{-- Form --}}
            <form method="POST" action="{{ route('login.post') }}" class="space-y-4">
                @csrf

                {{-- Username --}}
                <div>
                    <label for="login-username" class="field-label block mb-1.5">Username</label>
                    <div class="relative">
                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5">
                            <svg class="w-4 h-4 text-white/40" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                      d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"/>
                            </svg>
                        </div>
                        <input
                            type="text"
                            id="login-username"
                            name="username"
                            @if ($errors->any()) aria-invalid="true" aria-describedby="login-error" autofocus @endif
                            value="{{ old('username') }}"
                            autocomplete="username"
                            placeholder="Enter your username"
                            class="glass-input w-full rounded-xl pl-10 pr-4 py-3 text-sm"
                        >
                    </div>
                </div>

                {{-- Password --}}
                <div>
                    <label for="login-password" class="field-label block mb-1.5">Password</label>
                    <div class="relative">
                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5">
                            <svg class="w-4 h-4 text-white/40" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                      d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/>
                            </svg>
                        </div>
                        <input
                            type="password"
                            id="login-password"
                            name="password"
                            @if ($errors->any()) aria-describedby="login-error" @endif
                            autocomplete="current-password"
                            placeholder="Enter your password"
                            class="glass-input w-full rounded-xl pl-10 pr-4 py-3 text-sm"
                        >
                    </div>
                </div>

                {{-- Submit --}}
                <div class="pt-2">
                    <button type="submit" class="btn-login cursor-pointer w-full rounded-xl px-4 py-3 text-sm">
                        Sign in
                    </button>
                </div>
            </form>

            {{-- Support ticket link --}}
            <div class="mt-4 text-center">
                <a href="{{ route('tickets.create') }}" class="text-xs text-white/80 hover:text-white hover:underline transition">
                    🎫 Need help? Submit a Support Ticket
                </a>
            </div>

            {{-- Footer --}}
            <div class="mt-8 pt-6 glass-divider border-t text-center">
                <p class="text-xs text-white/75 font-light">
                    © {{ date('Y') }} {{ config('brand.owner') }}. All rights reserved.
                </p>
                <p class="mt-1 text-[11px] text-white/70 font-light">
                    {{ config('brand.attribution') }}
                </p>
            </div>

        </div>
    </main>

    {{-- Phase 6E.3A: this browser has no signed-in session now. Open portal tabs re-check theirs and close what they show
         (partials/session-guard). No visible change to this page. --}}
    <script>
      try { if (localStorage.getItem('gfs:session') !== 'signed-out') localStorage.setItem('gfs:session', 'signed-out'); } catch (e) {}
      try { new BroadcastChannel('gfs-session').postMessage('signed-out'); } catch (e) {}
    </script>

</body>
</html>