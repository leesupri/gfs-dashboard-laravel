{{--
  Phase 6E.3A, shared workstations: a signed-in page must not stay readable after its session has ended.
  The page is checked (SessionStatusController, read-only) when it comes back from the back-forward cache, when its
  tab becomes visible, when another tab signs in or out, and every minute while it is visible. If the session ended,
  belongs to another sign-in, or no longer allows this page, the page is hidden at once and opened again from the
  server with a plain GET (location.replace), which shows the sign-in page or the 403 page. Forms are never sent
  again. A failed or slow check (network, over 5 seconds) changes nothing; the next check or navigation decides.
--}}
<style>
  html.gfs-session-checking body, html.gfs-session-ended body { visibility: hidden; }
</style>
<script>
(() => {
  const TAG = @json(session(\App\Http\Controllers\SessionStatusController::TAG));
  const ROUTE = @json(request()->route()?->getName());
  const STATUS = @json(route('session.status'));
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

  // Tell other tabs when this sign-in is new to them (a different account, or after a sign-out); same value, no event.
  try { if (TAG && localStorage.getItem(KEY) !== TAG) localStorage.setItem(KEY, TAG); } catch (e) {}
})();
</script>
