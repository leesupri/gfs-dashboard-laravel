{{--
  Phase 6E.3A, shared workstations: a signed-in page must not stay readable after its session has ended.
  The page is checked (SessionStatusController, read-only) when it comes back from the back-forward cache, when its
  tab becomes visible, when another tab signs in or out, and every minute while it is visible. If the session ended,
  belongs to another sign-in, or no longer allows this page, the page is hidden at once and opened again from the
  server with a plain GET (location.replace), which shows the sign-in page or the 403 page. Forms are never sent
  again. A failed or slow check (network, over 5 seconds) changes nothing; the next check or navigation decides.

  Phase 6E.3C: a session ends after the lifetime without genuine activity; the page's own polling does not count.
  Someone using the page (tap, click, key, wheel) is reported to the server (POST session.activity), at most once
  every ACTIVE_EVERY_MS, so reading or working on one page keeps the session as a page load would. A report is
  never resent; one made after the session ended is refused (401) and the page is checked at once.
--}}
<style>
  html.gfs-session-checking body, html.gfs-session-ended body { visibility: hidden; }
</style>
<script>
(() => {
  const TAG = @json(session(\App\Http\Controllers\SessionStatusController::TAG));
  const ROUTE = @json(request()->route()?->getName());
  const STATUS = @json(route('session.status'));
  const ACTIVITY = @json(route('session.activity'));
  const CSRF = @json(csrf_token());
  // Five minutes, or a quarter of a shorter lifetime (a lifetime of 120 minutes gives five minutes).
  const ACTIVE_EVERY_MS = Math.min(300000, Math.max(10000, @json((int) config('session.lifetime')) * 15000));
  const EVERY_MS = 60000;
  const TIMEOUT_MS = 5000;
  const KEY = 'gfs:session';
  const root = document.documentElement;
  let busy = false, ended = false;

  const reopen = () => {
    if (ended) return;
    ended = true;
    root.classList.add('gfs-session-ended');
    location.replace(location.href);
  };

  async function check(hideWhileChecking) {
    if (ended || busy) return;
    busy = true;
    if (hideWhileChecking) root.classList.add('gfs-session-checking');
    try {
      const opts = { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } };
      if (typeof AbortSignal !== 'undefined' && AbortSignal.timeout) opts.signal = AbortSignal.timeout(TIMEOUT_MS);
      const r = await fetch(STATUS + '?route=' + encodeURIComponent(ROUTE || ''), opts);
      if (r.ok) {
        const s = await r.json();
        if (!s.signed_in || s.session !== TAG || s.allowed === false) reopen();
      }
    } catch (e) {
      // offline or a server failure: keep the page; the server still refuses any action from it
    } finally {
      busy = false;
      if (!ended) root.classList.remove('gfs-session-checking');
    }
  }

  addEventListener('pageshow', (e) => { if (e.persisted) check(true); });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') check(false); });
  addEventListener('storage', (e) => { if (e.key === KEY) check(false); });
  try { new BroadcastChannel('gfs-session').onmessage = () => check(false); } catch (e) {}
  setInterval(() => { if (document.visibilityState === 'visible') check(false); }, EVERY_MS);

  // Someone is using the page: report it (the page load itself already counted).
  let reported = Date.now();
  const active = () => {
    if (ended || !TAG || Date.now() - reported < ACTIVE_EVERY_MS) return;
    reported = Date.now();
    fetch(ACTIVITY, { method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': CSRF } })
      .then((r) => { if (!r.ok) check(false); })
      .catch(() => { /* offline: the next report or check decides */ });
  };
  ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach((t) => addEventListener(t, active, { capture: true, passive: true }));

  // Tell other tabs when this sign-in is new to them (a different account, or after a sign-out); same value, no event.
  try { if (TAG && localStorage.getItem(KEY) !== TAG) localStorage.setItem(KEY, TAG); } catch (e) {}
})();
</script>
