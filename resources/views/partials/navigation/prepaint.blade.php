{{-- Navigation preferences, applied before first paint (like dark mode) so the chosen layout never
     flashes the default one. Stored per staff member and device in localStorage; anything unknown,
     malformed or from another version falls back to the defaults (the production layout).
     Allowed values: App\Services\Navigation\NavigationMenu::PREFERENCES. Behaviour: resources/js/navigation.js --}}
@php $navMenu = \App\Services\Navigation\NavigationMenu::forRequest(); @endphp
<script>
(function () {
  var S = @json(\App\Services\Navigation\NavigationMenu::PREFERENCES), KEY = @json($navMenu->storageKey());
  var root = document.documentElement, wide = window.matchMedia('(min-width: 768px)');
  function clean(raw) {
    var d = S.defaults, p = {}, k;
    raw = raw && typeof raw === 'object' && raw.v === S.version ? raw : {};
    for (k in S.options) p[k] = S.options[k].indexOf(raw[k]) >= 0 ? raw[k] : d[k];
    ['collapsed', 'pinned', 'motion'].forEach(function (b) { p[b] = typeof raw[b] === 'boolean' ? raw[b] : d[b]; });
    p.sections = Array.isArray(raw.sections)
      ? raw.sections.filter(function (s) { return typeof s === 'string' && /^[a-z-]{1,32}$/.test(s); }).slice(0, 20)
      : [];
    return p;
  }
  // Icon-only sidebar: the rail, an unpinned expanding sidebar, or a collapsed docked/floating one.
  function compact(p) {
    return p.desktop === 'rail' || (p.desktop === 'expanding' && !p.pinned)
      || ((p.desktop === 'classic' || p.desktop === 'floating') && p.collapsed);
  }
  function apply(p, peek) {
    ['desktop', 'org', 'mobile', 'expand'].forEach(function (k) { root.setAttribute('data-nav-' + k, p[k]); });
    root.toggleAttribute('data-nav-collapsed', p.collapsed);
    root.toggleAttribute('data-nav-pinned', p.pinned);
    root.toggleAttribute('data-nav-still', !p.motion);
    root.toggleAttribute('data-nav-compact', compact(p));
    root.toggleAttribute('data-nav-icons', compact(p) && wide.matches && !peek);
  }
  var prefs;
  try { prefs = clean(JSON.parse(localStorage.getItem(KEY))); } catch (e) { prefs = clean(null); }
  apply(prefs, false);
  window.gfsNav = { key: KEY, version: S.version, options: S.options, prefs: prefs, clean: clean, apply: apply, wide: wide };
})();
</script>
