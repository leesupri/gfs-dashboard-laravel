@php
  $routeTitleMap = [
    'welcome'                              => 'Home',
    'dashboard'                            => 'Dashboard',
    'sales.index'                          => 'Sales',
    'itemSales.index'                      => 'Item Sales',
    'noSales.index'                        => 'No Sales',
    'summarySales.index'                   => 'Summary Sales',
    'reports.void'                         => 'Void Item',
    'reports.voidCheck'                    => 'Void Check',
    'reports.voidCheckDetail'              => 'Void Check Detail',
    'reports.voidPayment'                  => 'Void Payment',
    'reports.preOrderVoid'                 => 'Pre Order Void',
    'reports.orderBoard'                   => 'Order Board',
    'reports.activityLog'                  => 'Activity Log',
    'reports.consumptionDetailInvoice'     => 'Consumption by Invoice',
    'reports.consumptionWarehouse'         => 'Consumption by Warehouse',
    'reports.recipe'                       => 'Recipe Report',
    'reports.recipe-board'                 => 'Recipes Board',
    'reports.itemEngineering'              => 'Item Engineering',
    'reports.menuCostAlerts'               => 'Menu Cost Alerts',
    'reports.menuCostAlerts.show'          => 'Menu Cost Alert',
    'reports.marketList'                   => 'Market List',
    'reports.productionSummary'            => 'Production Summary',
    'reports.productionCard.index'         => 'Production Cards',
    'reports.productionCard.show'          => 'Production Card Detail',
    'reports.productionDetail'             => 'Production Detail',
    'reports.purchaseSummary'              => 'Purchase Summary',
    'reports.purchaseDetail'               => 'Purchase Detail',
    'reports.purchaseDetailPartner'        => 'Purchase by Partner',
    'reports.physicalStockCountSummary'    => 'Physical Stock Count',
    'reports.transferDetail'               => 'Transfer Detail',
    'reports.wasteSummary'                 => 'Waste Summary',
    'reports.salesForecast'                => 'Sales Forecast',
    'reports.cashierShift'                 => 'Cashier Shift Report',
    'reports.openingDay'                   => 'Opening Day Report',
    'reports.noSalesReceiptDetail'         => 'No Sales Receipt Detail',
    'reports.dailyCategory'                => 'Daily Category Sales',
    'reports.dailyHour'                    => 'Daily Hour Sales',
    'reports.dailyItemCount'               => 'Daily Item Count',
    'reports.email'                        => 'Email Reports',
    'stock.counts.index'                   => 'Stock Counts',
    'stock.counts.show'                    => 'Stock Count Detail',
    'support.tickets.index'                => 'Support Tickets',
    'support.tickets.show'                 => 'Ticket Detail',
    'settings.staff'                       => 'Staff Settings',
    'settings.security'                    => 'Security & Permissions',
    'settings.auditHistory'                => 'Audit History',
    'settings.changePassword'              => 'Change Password',
    'settings.pageLog'                     => 'Page Activity Log',
    'settings.printer'                     => 'Printer Settings',
    'settings.costAlert'                   => 'Cost Alert Settings',
    'settings.reportCache'                 => 'Report Cache Management',
    'settings.menuCostAlert'               => 'Menu Cost Alert Settings',
    'settings.menuCostAlert.recipients'    => 'Menu Cost Alert Recipients',
    'settings.reportSchedule'              => 'Scheduled Report Emails',
    'settings.reportSchedule.create'       => 'New Report Schedule',
    'settings.reportSchedule.edit'         => 'Edit Report Schedule',
    'settings.reportSchedule.history'      => 'Report Email History',
    'log-viewer.index'                     => 'Log Viewer',
    'kitchen.overview'                     => 'Operations Overview',
    'kitchen.analytics'                    => 'Kitchen Analytics',
    'kitchen.analytics.earlier'            => 'Earlier unresolved work',
    'kitchen.exceptions'                   => 'Exception Centre',
    'kitchen.exceptions.show'              => 'Exception Detail',
    'kitchen.rules'                        => 'Exception Rules',
    'kitchen.rules.preview'                => 'Category Rule Preview',
    'kitchen.monitor'                      => 'Live Kitchen Monitor',
    'kitchen.monitor.station'              => 'Station Monitor',
    'kitchen.monitor.settings'             => 'Monitor Settings',
    'kitchen.investigation'                => 'Order Investigation',
    'kitchen.investigation.show'           => 'Bill Investigation',
    'kitchen.investigation.raw'            => 'Raw Evidence',
    'kitchen.incidents'                    => 'Incident Reports',
    'kitchen.incidents.create'             => 'Report an Incident',
    'kitchen.health'                       => 'System Health',
    'kitchen.stations'                     => 'Stations',
    'kitchen.stations.show'                => 'Station',
    'kitchen.stations.preview'             => 'Apply Station Draft',
    'kitchen.printers'                     => 'Printer Inventory',
    'kitchen.printers.show'                => 'Printer',
    'kitchen.routing'                      => 'Routing Diagnostics',
    'kitchen.routing-rules'                => 'Routing Rules',
    'kitchen.routing-rules.preview'        => 'Apply Routing Rules',
    'kitchen.routing-matrix'               => 'Routing Matrix',
  ];

  $routeName  = request()->route()?->getName() ?? '';
  // Fallback: the controller's $title, then the page's own heading (set by <x-kitchen.page-head>).
  $ownTitle   = ! empty($title) ? (string) $title
              : html_entity_decode(trim($__env->yieldContent('page_title')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $pageTitle  = $routeTitleMap[$routeName] ?? ($ownTitle !== '' ? $ownTitle : config('brand.name'));
@endphp

<header
  x-data="{
    userOpen: false,
    dropdownTop: 0,
    dropdownRight: 0,
    clock: '',
    toggleUserMenu(btn) {
      if (this.userOpen) { this.userOpen = false; return; }
      const rect = btn.getBoundingClientRect();
      this.dropdownTop   = rect.bottom + 8;
      this.dropdownRight = window.innerWidth - rect.right;
      this.userOpen = true;
    },
    initClock() {
      const tick = () => {
        const now = new Date().toLocaleString('en-GB', {
          timeZone: 'Asia/Jakarta',
          weekday: 'short',
          day:     '2-digit',
          month:   'short',
          year:    'numeric',
          hour:    '2-digit',
          minute:  '2-digit',
          second:  '2-digit',
          hour12: false,
        });
        this.clock = now;
      };
      tick();
      setInterval(tick, 1000);
    }
  }"
  x-init="
    $nextTick(() => { $el.classList.remove('opacity-0','-translate-y-2') });
    initClock();
  "
  class="relative flex items-center justify-between gap-2 px-3 py-2 sm:gap-4 sm:px-6 sm:py-3 opacity-0 -translate-y-2 transition-all duration-500"
  aria-label="App header"
>

  {{-- Left: menu toggle + page title --}}
  <div class="flex min-w-0 items-center gap-2 sm:gap-3">

    {{-- Menu button: opens, collapses or hides the sidebar, depending on the navigation layout (resources/js/navigation.js) --}}
    <button
      type="button"
      aria-label="Toggle navigation"
      aria-controls="gfs-sidebar"
      :aria-expanded="$store.nav.expanded() ? 'true' : 'false'"
      @click="$store.nav.toggle($el)"
      class="gfs-nav-toggle h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-gray-200 bg-white transition lg:h-9 lg:w-9 hover:bg-gray-50 active:scale-95"
    >
      <svg class="h-4 w-4 transition-transform duration-200" :class="$store.nav.rotated() ? 'rotate-90' : ''" aria-hidden="true"
        fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
      </svg>
    </button>

    {{-- Brand + page title --}}
    {{-- Phase 6E.4 (RM-19): the brand line is a compact label (11 px, DESIGN.md minimum for compact labels); 12 px
         uppercase does not fit beside two 44 px buttons at 320 px. --}}
    <div class="min-w-0 leading-tight [overflow-wrap:anywhere]">
      <p class="text-[11px] font-semibold uppercase tracking-wider" style="color:var(--text-muted)">
        Gundaling Farmstead
      </p>
      <p class="text-sm font-bold" style="color:var(--text-primary)">{{ $pageTitle }}</p>
    </div>
  </div>

  {{-- Right: clock + user menu --}}
  <div class="flex shrink-0 items-center gap-2 sm:gap-3">

    {{-- Light / dark mode --}}
    <button
      type="button"
      x-data="{ dark: document.documentElement.classList.contains('dark') }"
      @gfs-theme-change.window="dark = $event.detail.dark"
      @click="window.gfsTheme && window.gfsTheme.toggle()"
      :aria-pressed="dark ? 'true' : 'false'"
      :aria-label="dark ? 'Switch to light mode' : 'Switch to dark mode'"
      :title="dark ? 'Light mode' : 'Dark mode'"
      aria-label="Switch to dark mode"
      class="inline-flex h-11 w-11 items-center justify-center rounded-xl border border-gray-200 bg-white transition hover:bg-gray-50 active:scale-95 lg:h-9 lg:w-9"
      style="color:var(--text-secondary)"
    >
      <svg x-show="!dark" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0 1 18 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 0 0 3 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 0 0 9.002-5.998Z"/>
      </svg>
      <svg x-show="dark" x-cloak class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386-1.591 1.591M21 12h-2.25m-.386 6.364-1.591-1.591M12 18.75V21m-4.773-4.227-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0Z"/>
      </svg>
    </button>

    {{-- Live clock --}}
    <div class="hidden text-right lg:block">
      <p class="text-xs tabular-nums font-semibold leading-tight" style="color:var(--text-primary)" x-text="clock"></p>
      <p class="text-xs leading-tight" style="color:var(--text-muted)">WIB · Asia/Jakarta</p>
    </div>

    {{-- Divider --}}
    <div class="hidden h-7 w-px lg:block" style="background:var(--card-border)"></div>

    {{-- User avatar + dropdown --}}
    <div class="relative">
      <button
        type="button"
        @click="toggleUserMenu($el)"
        class="flex items-center gap-2.5 rounded-xl px-2 py-1.5 transition hover:bg-gray-100 active:scale-95"
        aria-label="User menu"
      >
        {{-- Name + title (sm+) --}}
        <div class="hidden text-right sm:block">
          <p class="text-xs font-semibold leading-tight" style="color:var(--text-primary)">
            {{ $currentStaffUser->name ?? 'Staff' }}
          </p>
          <p class="text-xs leading-tight" style="color:var(--text-muted)">
            {{ $currentStaffUser->title ?? 'User' }}
          </p>
        </div>

        {{-- Avatar --}}
        <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-bold text-white"
          style="background:var(--sidebar-bg)">
          {{ strtoupper(substr($currentStaffUser->name ?? 'S', 0, 1)) }}
        </div>

        {{-- Chevron --}}
        <svg class="h-3.5 w-3.5 transition-transform duration-150"
          :class="userOpen ? 'rotate-180' : ''"
          fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"
          style="color:var(--text-muted)">
          <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5"/>
        </svg>
      </button>

      {{-- Dropdown panel — position: fixed so it escapes every overflow/transform parent --}}
      <template x-teleport="body">
        <div
          x-show="userOpen"
          x-cloak
          x-transition:enter="transition ease-gfs duration-200"
          x-transition:enter-start="opacity-0 translate-y-1 scale-95"
          x-transition:enter-end="opacity-100 translate-y-0 scale-100"
          x-transition:leave="transition ease-in duration-150"
          x-transition:leave-start="opacity-100 translate-y-0 scale-100"
          x-transition:leave-end="opacity-0 translate-y-1 scale-95"
          :style="`position:fixed; top:${dropdownTop}px; right:${dropdownRight}px; z-index:99999; border-color:var(--card-border); box-shadow:var(--card-shadow), 0 20px 40px rgba(0,0,0,0.12);`"
          class="w-56 overflow-hidden rounded-2xl border bg-white shadow-xl"
          @click.outside="userOpen = false"
        >
        {{-- User info header --}}
        <div class="border-b px-4 py-3" style="border-color:var(--card-border); background:var(--content-bg)">
          <p class="text-sm font-bold leading-tight" style="color:var(--text-primary)">
            {{ $currentStaffUser->name ?? 'Staff' }}
          </p>
          <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
            {{ $currentStaffUser->title ?? 'User' }}
          </p>
        </div>

        {{-- Menu items --}}
        <div class="p-1.5 space-y-0.5">
          <a href="{{ route('welcome') }}"
            @click="userOpen = false"
            class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm transition hover:bg-gray-50"
            style="color:var(--text-secondary)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
              <path stroke-linecap="round" stroke-linejoin="round" d="M3 9.75L12 4.5l9 5.25v9.75a1.5 1.5 0 01-1.5 1.5h-3.75v-6h-6v6H4.5A1.5 1.5 0 013 19.5V9.75z"/>
            </svg>
            Home
          </a>

          <a href="{{ route('settings.changePassword') }}"
            @click="userOpen = false"
            class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm transition hover:bg-gray-50"
            style="color:var(--text-secondary)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/>
            </svg>
            Change Password
          </a>

          <button type="button"
            @click="userOpen = false; $store.nav.openAppearance()"
            class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm transition hover:bg-gray-50"
            style="color:var(--text-secondary)">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h9m4 0h3M4 12h3m4 0h9M4 18h11m4 0h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/>
            </svg>
            Navigation appearance
          </button>

          @if(($currentStaffUser ?? null)?->hasAccess('settings.pageLog'))
            <a href="{{ route('settings.pageLog') }}"
              @click="userOpen = false"
              class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm transition hover:bg-gray-50"
              style="color:var(--text-secondary)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/>
              </svg>
              Activity Log
            </a>
          @endif

          {{-- Divider --}}
          <div class="my-1 h-px" style="background:var(--card-border)"></div>

          {{-- Submit a ticket — always visible to any logged-in user --}}
          <a href="{{ route('tickets.create') }}"
            @click="userOpen = false"
            target="_blank"
            class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition hover:bg-indigo-50"
            style="color:#6366f1">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 00-2 2v3a2 2 0 110 4v3a2 2 0 002 2h14a2 2 0 002-2v-3a2 2 0 110-4V7a2 2 0 00-2-2H5z"/>
            </svg>
            Submit a Support Ticket
          </a>

          @if(($currentStaffUser ?? null)?->hasAccess('support.tickets.index'))
            <a href="{{ route('support.tickets.index') }}"
              @click="userOpen = false"
              class="flex items-center justify-between gap-3 rounded-xl px-3 py-2.5 text-sm transition hover:bg-gray-50"
              style="color:var(--text-secondary)">
              <span class="flex items-center gap-3">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                </svg>
                Manage Tickets
              </span>
              @php
                $openCount = \App\Models\Ticket::where('status','open')->count();
              @endphp
              @if($openCount > 0)
                <span class="rounded-full px-2 py-0.5 text-[11px] font-bold tabular-nums text-white"
                  style="background:var(--gfs-primary)">{{ $openCount }}</span>
              @endif
            </a>
          @endif
        </div>

        {{-- Logout --}}
        <div class="border-t p-1.5" style="border-color:var(--card-border)">
          <form method="POST" action="{{ route('logout') }}" aria-label="Log out">
            @csrf
            <button type="submit"
              class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-red-600 transition hover:bg-red-50">
              <svg class="h-4 w-4 text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-7.5A2.25 2.25 0 003.75 5.25v13.5A2.25 2.25 0 006 21h7.5a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75"/>
              </svg>
              Log Out
            </button>
          </form>
        </div>

        </div>
      </template>
    </div>

  </div>

</header>
