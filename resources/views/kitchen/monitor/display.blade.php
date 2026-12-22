<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="robots" content="noindex">
  <title>{{ $station->code }} monitor — {{ config('brand.name') }}</title>
  @include('partials.favicon')
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <script>try { if (localStorage.getItem('gfs-theme') === 'dark') document.documentElement.classList.add('dark'); } catch (e) {}</script>
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
@php
  $cfg = ['mode' => 'display', 'station' => $station->id, 'canAck' => $canAck, 'refresh' => $refresh, 'feedUrl' => $feedUrl, 'ackUrl' => $ackUrl,
    'csrf' => csrf_token(), 'requestPrefix' => $requestPrefix, 'tz' => config('app.timezone')];
@endphp
{{-- Full-screen station display for kitchen tablets and wall monitors: no sidebar or header, large type. --}}
<body class="gfs-app min-h-screen" style="background:var(--content-bg)">
@isset($kitchenSimulation)
  <div class="shrink-0 bg-amber-400 py-0.5 text-center text-[11px] font-semibold tracking-wide text-black" role="status">SIMULATION — synthetic data only. Not Quinos, not the portal database.</div>
@endisset
<div class="mx-auto max-w-[2560px] space-y-3 px-3 py-3 sm:px-5" x-data="kitchenMonitor(@js($cfg))">
  <header class="flex flex-wrap items-center gap-3">
    <div class="min-w-0">
      <h1 class="text-2xl font-semibold sm:text-3xl" style="color:var(--text-primary)">{{ $station->code }} · {{ $station->name }}</h1>
      <p class="text-sm" style="color:var(--text-muted)">Live Kitchen Monitor · {{ $canAck ? 'acknowledging as' : 'viewing as' }} {{ app('currentStaffUser')->name }}</p>
    </div>
    <div class="ml-auto flex flex-wrap items-center gap-2">
      <span class="text-3xl font-semibold tabular-nums" style="color:var(--text-primary)" x-text="fmtTime(new Date(serverNow()).toISOString()).slice(0, 5)" aria-label="Time"></span>
      <label class="inline-flex min-h-12 items-center gap-2 rounded-xl border bg-white px-3 text-base" style="border-color:var(--card-border); color:var(--text-primary)">
        <input type="checkbox" x-model="showDone" class="h-5 w-5 rounded border-gray-300 text-green-600 focus:ring-green-500"> Acknowledged
      </label>
      <button type="button" class="min-h-12 rounded-xl border bg-white px-4 text-base font-medium" style="border-color:var(--card-border); color:var(--text-primary)"
        onclick="var d = document.documentElement.classList.toggle('dark'); try { localStorage.setItem('gfs-theme', d ? 'dark' : 'light'); } catch (e) {}">Light / dark</button>
      <button type="button" class="min-h-12 rounded-xl bg-green-600 px-4 text-base font-semibold text-white" @click="fullscreen()">Full screen</button>
      <a href="{{ route('kitchen.monitor.station', $station) }}" class="min-h-12 inline-flex items-center rounded-xl border bg-white px-4 text-base" style="border-color:var(--card-border); color:var(--text-muted)">Exit</a>
    </div>
  </header>

  @include('kitchen.monitor._board', ['big' => true])
</div>
</body>
</html>
