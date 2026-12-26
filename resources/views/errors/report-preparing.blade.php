@extends('layouts.error')

{{--
  503 page for ReportBeingPreparedException. Retries by itself at most count($schedule) times,
  with growing intervals (sessionStorage, per URL, forgotten after 10 minutes), then only on
  "Check now". Works without JavaScript through the manual button / reload.
--}}
@section('content')

  {{-- Phase 6E.4 (RM-17): portal tokens on the light public frame; the mascot stands still (no loop). --}}
  <div class="slide-up-1 relative mx-auto mb-2 w-40 sm:w-48">
    <img src="{{ asset('images/brand/53-480.png') }}" alt="" width="480" height="480" class="h-auto w-full">
  </div>

  <h1 class="slide-up-2 mt-2 text-xl font-semibold sm:text-2xl" style="color:var(--text-primary)">
    @if($reason === 'busy')
      {{ $reportName }} will start shortly
    @else
      {{ $reportName }} is being prepared
    @endif
  </h1>

  <p class="slide-up-3 mx-auto mt-3 max-w-md text-sm leading-relaxed" style="color:var(--text-secondary)">
    @if($reason === 'busy')
      Several large reports are being calculated right now.<br>
      To keep the point-of-sale database fast, only a few run at the same time.
    @else
      These figures are being calculated right now for another request.<br>
      To keep the point-of-sale database fast, they are not calculated twice at the same time.
    @endif
  </p>

  <p id="gfs-retry-auto" class="slide-up-3 mt-3 text-sm" style="color:var(--text-secondary)" role="status" aria-live="polite">
    Checking again in <span id="gfs-countdown" class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $retryAfter }}</span> s
    <span id="gfs-attempt"></span>
  </p>
  <p id="gfs-retry-manual" class="slide-up-3 mt-3 hidden text-sm" style="color:var(--text-secondary)" role="status">
    Still not ready. Use “Check now” when you are ready; it will not keep reloading on its own.
  </p>

  <div class="slide-up-4 mt-8 flex flex-wrap justify-center gap-3 print:hidden">
    <button type="button" id="gfs-check-now"
      class="inline-flex min-h-11 items-center gap-2 rounded-xl bg-green-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-green-700">
      Check now
    </button>
    <a href="{{ route('welcome') }}"
       class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-gray-300 bg-white px-5 py-2.5 text-sm font-medium transition hover:bg-gray-50"
       style="color:var(--text-primary)">
      Back to portal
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
