{{-- Navigation appearance (user menu → Navigation appearance). Changes apply at once and are kept
     in this browser for the signed-in staff member only. Presentation only: what each staff member
     can open is still decided by their permissions on the server. --}}
@php
  $desktopLayouts = [
    'classic'   => ['Docked', 'Current layout. Beside the page; the menu button collapses it to icons.'],
    'overlay'   => ['Overlay', 'Hidden until opened, then slides over the page with a dimmed backdrop.'],
    'push'      => ['Push', 'Opens beside the page and narrows it; the menu button hides it.'],
    'reveal'    => ['Reveal', 'The page slides aside to reveal the menu underneath.'],
    'rail'      => ['Icon rail', 'Icons only. Names appear on hover and keyboard focus.'],
    'expanding' => ['Expanding', 'An icon rail that widens when you need it. Can be pinned open.'],
    'floating'  => ['Floating', 'A detached, rounded panel. Collapses to icons.'],
  ];
  $organisations = [
    'standard'  => ['Grouped', 'Current layout. The section of the open page is expanded.'],
    'accordion' => ['Accordion', 'Sections you expand stay expanded on the next page.'],
    'two-level' => ['Two-level', 'Choose a section first, then one of its pages.'],
  ];
  $mobileLayouts = [
    'drawer' => ['Drawer', 'Current layout. The menu button opens the full menu from the side.'],
    'bottom' => ['Bottom bar', 'Shortcuts along the bottom edge; More opens the rest.'],
    'pill'   => ['Floating pill', 'A compact floating bar of shortcuts; More opens the rest.'],
  ];
  // A small schematic of each desktop layout (menu, page, backdrop).
  $thumbs = [
    'classic'   => '<rect x="1" y="1" width="12" height="30" rx="2" class="gfs-th-nav"/><rect x="15" y="1" width="32" height="30" rx="2" class="gfs-th-page"/>',
    'overlay'   => '<rect x="1" y="1" width="46" height="30" rx="2" class="gfs-th-page"/><rect x="1" y="1" width="46" height="30" rx="2" class="gfs-th-dim"/><rect x="1" y="1" width="15" height="30" rx="2" class="gfs-th-nav"/>',
    'push'      => '<rect x="1" y="1" width="14" height="30" rx="2" class="gfs-th-nav"/><rect x="17" y="1" width="30" height="30" rx="2" class="gfs-th-page"/><path d="M21 16h6m-2-2 2 2-2 2" class="gfs-th-mark"/>',
    'reveal'    => '<rect x="1" y="1" width="15" height="30" rx="2" class="gfs-th-nav"/><rect x="14" y="3" width="33" height="27" rx="2" class="gfs-th-page gfs-th-lift"/>',
    'rail'      => '<rect x="1" y="1" width="6" height="30" rx="2" class="gfs-th-nav"/><rect x="9" y="1" width="38" height="30" rx="2" class="gfs-th-page"/>',
    'expanding' => '<rect x="9" y="1" width="38" height="30" rx="2" class="gfs-th-page"/><rect x="1" y="1" width="16" height="30" rx="2" class="gfs-th-nav gfs-th-lift"/><path d="M9 16h5m-2-2 2 2-2 2" class="gfs-th-mark"/>',
    'floating'  => '<rect x="3" y="3" width="11" height="26" rx="3.5" class="gfs-th-nav gfs-th-lift"/><rect x="16" y="1" width="31" height="30" rx="2" class="gfs-th-page"/>',
  ];
@endphp
<dialog id="gfs-nav-appearance" class="gfs-nav-dialog" aria-labelledby="gfs-nav-appearance-title"
  x-data @close="$store.nav.appearanceClosed()">
  <form method="dialog" class="gfs-nav-dialog-body" @change="$store.nav.changed($event)" @submit.prevent="$el.closest('dialog').close()">
    <div class="gfs-nav-dialog-head">{{-- a div, not a header: a header here would be a second banner landmark while the dialog is open --}}
      <div>
        <h2 id="gfs-nav-appearance-title" class="text-base font-bold" style="color:var(--text-primary)">Navigation appearance</h2>
        <p class="mt-0.5 text-xs" style="color:var(--text-muted)">Saved in this browser for your account. It changes how the menu looks, not what you can open.</p>
      </div>
      <button type="button" class="gfs-sb-btn" @click="$el.closest('dialog').close()" aria-label="Close">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
      </button>
    </div>

    <div class="gfs-nav-dialog-scroll">
      <fieldset class="gfs-nav-fieldset">
        <legend>Desktop layout <span class="gfs-nav-hint">768 px and wider</span></legend>
        <div class="gfs-nav-options gfs-nav-options--layouts">
          @foreach($desktopLayouts as $value => [$label, $desc])
            <label class="gfs-nav-option">
              <input type="radio" name="desktop" value="{{ $value }}" x-model="$store.nav.prefs.desktop">
              <svg class="gfs-nav-thumb" viewBox="0 0 48 32" aria-hidden="true">{!! $thumbs[$value] !!}</svg>
              <span class="gfs-nav-option-text"><span class="gfs-nav-option-label">{{ $label }}</span><span class="gfs-nav-option-desc">{{ $desc }}</span></span>
            </label>
          @endforeach
        </div>
      </fieldset>

      <fieldset class="gfs-nav-fieldset" x-show="$store.nav.prefs.desktop === 'expanding'">
        <legend>Expanding sidebar</legend>
        <div class="gfs-nav-options">
          <label class="gfs-nav-option gfs-nav-option--row">
            <input type="radio" name="expand" value="hover" x-model="$store.nav.prefs.expand">
            <span class="gfs-nav-option-text"><span class="gfs-nav-option-label">Expand on hover and keyboard focus</span><span class="gfs-nav-option-desc">Opens after a short pause, so passing the pointer over it does not.</span></span>
          </label>
          <label class="gfs-nav-option gfs-nav-option--row">
            <input type="radio" name="expand" value="click" x-model="$store.nav.prefs.expand">
            <span class="gfs-nav-option-text"><span class="gfs-nav-option-label">Expand with the menu button only</span><span class="gfs-nav-option-desc">Best on touch screens.</span></span>
          </label>
        </div>
        <label class="gfs-nav-check"><input type="checkbox" name="pinned" x-model="$store.nav.prefs.pinned"> Pin the sidebar open</label>
      </fieldset>

      <fieldset class="gfs-nav-fieldset" x-show="['classic', 'floating', 'push'].includes($store.nav.prefs.desktop)">
        <legend>Sidebar state</legend>
        <label class="gfs-nav-check"><input type="checkbox" name="collapsed" x-model="$store.nav.prefs.collapsed">
          <span x-text="$store.nav.prefs.desktop === 'push' ? 'Keep the sidebar hidden' : 'Collapse the sidebar to icons'">Collapse the sidebar to icons</span></label>
        <p class="gfs-nav-hint">The menu button in the header changes this too.</p>
      </fieldset>

      <fieldset class="gfs-nav-fieldset">
        <legend>Menu organisation</legend>
        <div class="gfs-nav-options">
          @foreach($organisations as $value => [$label, $desc])
            <label class="gfs-nav-option gfs-nav-option--row">
              <input type="radio" name="org" value="{{ $value }}" x-model="$store.nav.prefs.org">
              <span class="gfs-nav-option-text"><span class="gfs-nav-option-label">{{ $label }}</span><span class="gfs-nav-option-desc">{{ $desc }}</span></span>
            </label>
          @endforeach
        </div>
      </fieldset>

      <fieldset class="gfs-nav-fieldset">
        <legend>Phone layout <span class="gfs-nav-hint">narrower than 768 px</span></legend>
        <div class="gfs-nav-options">
          @foreach($mobileLayouts as $value => [$label, $desc])
            <label class="gfs-nav-option gfs-nav-option--row">
              <input type="radio" name="mobile" value="{{ $value }}" x-model="$store.nav.prefs.mobile">
              <span class="gfs-nav-option-text"><span class="gfs-nav-option-label">{{ $label }}</span><span class="gfs-nav-option-desc">{{ $desc }}</span></span>
            </label>
          @endforeach
        </div>
      </fieldset>

      <fieldset class="gfs-nav-fieldset">
        <legend>Motion</legend>
        <label class="gfs-nav-check"><input type="checkbox" name="motion" x-model="$store.nav.prefs.motion"> Smooth navigation animations</label>
        <p class="gfs-nav-hint">Your device's reduce-motion setting always turns them off.</p>
      </fieldset>
    </div>

    <footer class="gfs-nav-dialog-foot">
      <button type="button" class="gfs-nav-btn gfs-nav-btn--ghost" @click="$store.nav.reset()">Reset to default</button>
      <button type="submit" class="gfs-nav-btn gfs-nav-btn--primary">Done</button>
    </footer>
  </form>
</dialog>
