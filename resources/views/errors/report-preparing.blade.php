-- Active: 1767537137339@@127.0.0.1@3306@gfs_portal_security_disposable
@extends('layouts.error')

{{--
  503 page for ReportBeingPreparedException. Retries by itself at most count($schedule) times,
  with growing intervals (sessionStorage, per URL, forgotten after 10 minutes), then only on
  "Check now". Works without JavaScript through the manual button / reload.
--}}
@section('content')

  <div class="slide-up-1 relative mx-auto mb-2 w-56">
    <div class="mascot-float">
      <img src="{{ asset('images/brand/53-480.png') }}"
           alt=""
           class="w-full drop-shadow-2xl">
    </div>
  </div>

  <h1 class="slide-up-2 mt-2 text-xl font-bold sm:text-2xl" style="color:rgba(255,255,255,0.95)">
    @if($reason === 'busy')
      {{ $reportName }} will start shortly
    @else
      {{ $reportName }} is being prepared
    @endif
  </h1>

  <p class="slide-up-3 mx-auto mt-3 max-w-sm text-sm leading-relaxed" style="color:rgba(255,255,255,0.6)">
    @if($reason === 'busy')
      Several large reports are being calculated right now.<br>
      To keep the point-of-sale database fast, only a few run at the same time.
    @else
      These figures are being calculated right now for another request.<br>
      To keep the point-of-sale database fast, they are not calculated twice at the same time.
    @endif
  </p>

  <p id="gfs-retry-auto" class="slide-up-3 mt-3 text-xs" style="color:rgba(255,255,255,0.55)" role="status" aria-live="polite">
    Checking again in <span id="gfs-countdown" style="color:#A8C38E; font-weight:700">{{ $retryAfter }}</span>s
    <span id="gfs-attempt"></span>
  </p>
  <p id="gfs-retry-manual" class="slide-up-3 mt-3 hidden text-xs" style="color:rgba(255,255,255,0.55)" role="status">
    Still not ready. Use “Check now” when you are ready; it will not keep reloading on its own.
  </p>

  <div class="slide-up-4 mt-8 flex flex-wrap justify-center gap-3">
    <button type="button" id="gfs-check-now"
      class="inline-flex items-center gap-2 rounded-xl px-5 py-2.5 text-sm font-semibold text-white transition-all hover:-translate-y-0.5 active:scale-95"
      style="background:linear-gradient(135deg,#527C42,#30553A)">
      Check now
    </button>
    <a href="{{ route('welcome') }}"
       class="inline-flex items-center gap-2 rounded-xl px-5 py-2.5 text-sm font-medium transition-all hover:-translate-y-0.5 active:scale-95"
       style="background:rgba(255,255,255,0.08); color:rgba(255,255,255,0.75); border:1px solid rgba(255,255,255,0.15)">
      Back to Home
    </a>
  </div>

  <script>
    (function () {
      var schedule = @json(array_values($schedule));
      var key = 'gfs-rc-retry:' + location.pathname + location.search;
      var state = { n: 0, at: Date.now() };
      try {
        var saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        if (saved && Date.now() - saved.at < 10 * 60 * 1000) state = saved; // forget after 10 min
      } catch (e) {}

      function reload(manual) {
        try {
          sessionStorage.setItem(key, JSON.stringify({ n: manual ? 0 : state.n + 1, at: Date.now() }));
        } catch (e) {}
        location.reload();
      }
      document.getElementById('gfs-check-now').addEventListener('click', function () { reload(true); });

      if (state.n >= schedule.length) { // automatic retries used up
        document.getElementById('gfs-retry-auto').classList.add('hidden');
        document.getElementById('gfs-retry-manual').classList.remove('hidden');
        return;
      }
      var n = schedule[state.n];
      var el = document.getElementById('gfs-countdown');
      el.textContent = n;
      document.getElementById('gfs-attempt').textContent = '(automatic check ' + (state.n + 1) + ' of ' + schedule.length + ')';
      var timer = setInterval(function () {
        n--;
        el.textContent = Math.max(n, 0);
        if (n <= 0) { clearInterval(timer); reload(false); }
      }, 1000);
    })();
  </script>

@endsection
