@extends('layouts.app')

@php
  use App\Services\Reports\ItemEngineeringReport as IE;

  $isMenu    = $f['view'] === 'menu';
  $withSales = $isMenu && $period !== null;
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $label = 'block text-xs font-medium mb-1.5';
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $classStyle = [
    'star'      => 'bg-green-50 text-green-700 ring-green-200',
    'plowhorse' => 'bg-amber-50 text-amber-700 ring-amber-200',
    'puzzle'    => 'bg-blue-50 text-blue-700 ring-blue-200',
    'dog'       => 'bg-gray-100 text-gray-600 ring-gray-300',
  ];
  $classHelp = [
    'star'      => 'Popular and profitable: keep, protect quality and placement.',
    'plowhorse' => 'Popular, low contribution: review portion, recipe cost or price.',
    'puzzle'    => 'Profitable, not popular: promote, reposition or rename.',
    'dog'       => 'Neither: consider replacing or removing.',
  ];
  $flagLabels = IE::FLAGS + ['cycle' => 'Recipe loop', 'price_fallback' => 'price 1'];
  $yesterday = now()->subDay();
  $quick = [
    'Last 7 days'  => [$yesterday->copy()->subDays(6), $yesterday],
    'Last 30 days' => [$yesterday->copy()->subDays(29), $yesterday],
    'Last month'   => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
  ];
  $tabQuery = fn ($view) => array_filter(['view' => $view, 'q' => $f['q'], 'dept' => $f['dept'], 'category' => $f['category'], 'active' => $f['active'], 'basis' => $f['basis']], fn ($v) => $v !== '' && $v !== null);
  $filtersOpen = collect(request()->except(['page', 'view']))->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty();

  // Menu cost alerts (policy severity per row, selection and alert actions)
  $staffUser  = $currentStaffUser ?? null;
  $evals      = $alerting['evals'] ?? [];
  $alertsOn   = $isMenu && empty($alerting['unavailable']);
  $canAlert   = $alertsOn && $staffUser && $staffUser->hasAccess('reports.menuCostAlerts.create');
  $canHistory = $staffUser && $staffUser->hasAccess('reports.menuCostAlerts');
  $sevStyle = [
    'critical'   => 'bg-red-50 text-red-700 ring-red-200',
    'high'       => 'bg-orange-50 text-orange-700 ring-orange-200',
    'warning'    => 'bg-amber-50 text-amber-700 ring-amber-200',
    'data_issue' => 'bg-gray-100 text-gray-600 ring-gray-300',
  ];
  $alertBadge = [
    'open' => 'Open', 'acknowledged' => 'Acknowledged', 'under_review' => 'Under review', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed',
  ];
@endphp

@section('content')
<div x-data="{ filtersOpen: {{ $filtersOpen ? 'true' : 'false' }} }" class="space-y-5">

  {{-- ── Page header ── --}}
  <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
    <div>
      <div class="flex items-center gap-2.5">
        <div class="flex h-8 w-8 items-center justify-center rounded-xl bg-green-600 shadow-sm">
          <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
          </svg>
        </div>
        <h1 class="text-lg font-semibold" style="color:var(--text-primary)">Item Engineering</h1>
      </div>
      <p class="mt-1 ml-10.5 text-xs" style="color:var(--text-muted)">
        {{ $isMenu ? 'Recipe cost, price, cost % and margin per item; menu engineering from sales of a period' : 'Purchased items: purchase units, conversions, prices and purchase history' }}
      </p>
    </div>

    <div class="flex flex-wrap items-center gap-2">
      <a href="{{ route('reports.itemEngineering.export', request()->except('page')) }}"
        class="inline-flex items-center gap-2 rounded-xl border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50 active:scale-95"
        style="border-color:var(--card-border); color:var(--text-secondary); box-shadow:var(--card-shadow)">
        <svg class="w-4 h-4 text-green-600" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3"/>
        </svg>
        Export Excel
      </a>
      <x-email-report-button report="itemEngineering" />
      <button type="button" @click="filtersOpen = !filtersOpen"
        class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium text-white transition active:scale-95"
        :class="filtersOpen ? 'bg-green-700' : 'bg-green-600 hover:bg-green-700'">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2a1 1 0 01-.293.707L13 13.414V19a1 1 0 01-.553.894l-4 2A1 1 0 017 21v-7.586L3.293 6.707A1 1 0 013 6V4z"/>
        </svg>
        <span x-text="filtersOpen ? 'Hide Filters' : 'Filters'"></span>
      </button>
    </div>
  </div>

  {{-- ── View tabs ── --}}
  <div class="inline-flex rounded-xl border bg-white p-1" style="{{ $cardStyle }}" role="tablist">
    @foreach (IE::VIEWS as $key => $viewLabel)
      <a href="{{ route('reports.itemEngineering', $tabQuery($key)) }}" role="tab" aria-selected="{{ $f['view'] === $key ? 'true' : 'false' }}"
        class="rounded-lg px-4 py-1.5 text-sm font-medium transition {{ $f['view'] === $key ? 'bg-green-600 text-white shadow-sm' : 'hover:bg-gray-50' }}"
        @if($f['view'] !== $key) style="color:var(--text-secondary)" @endif>{{ $viewLabel }}</a>
    @endforeach
  </div>

  @if ($clamped)
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
      Today's sales are not available to you until the day is closed; the period ends yesterday.
    </div>
  @endif

  {{-- ── Filters ── --}}
  <div x-show="filtersOpen" x-cloak
    x-transition:enter="transition ease-gfs duration-200" x-transition:enter-start="opacity-0 -translate-y-2" x-transition:enter-end="opacity-100 translate-y-0"
    x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100 translate-y-0" x-transition:leave-end="opacity-0 -translate-y-2">
  <form method="GET" class="{{ $card }} p-5" style="{{ $cardStyle }}">
    <input type="hidden" name="view" value="{{ $f['view'] }}">
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">

      <div class="col-span-2 sm:col-span-3 lg:col-span-2">
        <label for="ie-q" class="{{ $label }}" style="color:var(--text-muted)">Search</label>
        <input id="ie-q" type="text" name="q" value="{{ $f['q'] }}" placeholder="Code, item, category…" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>

      <div>
        <label for="ie-dept" class="{{ $label }}" style="color:var(--text-muted)">Department</label>
        <select id="ie-dept" name="dept" class="{{ $field }}" style="{{ $fieldStyle }}">
          <option value="">All departments</option>
          @foreach ($departments as $d)
            <option value="{{ $d->id }}" @selected($f['dept'] === (string) $d->id)>{{ $d->name }}</option>
          @endforeach
        </select>
      </div>

      <div>
        <label for="ie-cat" class="{{ $label }}" style="color:var(--text-muted)">Category</label>
        <select id="ie-cat" name="category" class="{{ $field }}" style="{{ $fieldStyle }}">
          <option value="">All categories</option>
          @foreach ($categories->groupBy(fn ($c) => $c->department ?: 'No department') as $deptName => $cats)
            <optgroup label="{{ $deptName }}">
              @foreach ($cats as $c)
                <option value="{{ $c->id }}" @selected($f['category'] === (string) $c->id)>{{ $c->name }}</option>
              @endforeach
            </optgroup>
          @endforeach
        </select>
      </div>

      <div>
        <label for="ie-active" class="{{ $label }}" style="color:var(--text-muted)">Active</label>
        <select id="ie-active" name="active" class="{{ $field }}" style="{{ $fieldStyle }}">
          <option value="">All</option>
          <option value="yes" @selected($f['active'] === 'yes')>Active</option>
          <option value="no" @selected($f['active'] === 'no')>Inactive</option>
        </select>
      </div>

      <div>
        <label for="ie-basis" class="{{ $label }}" style="color:var(--text-muted)">Cost basis</label>
        <select id="ie-basis" name="basis" class="{{ $field }}" style="{{ $fieldStyle }}">
          @foreach (IE::BASES as $k => $v)
            <option value="{{ $k }}" @selected($f['basis'] === $k)>{{ $v }}</option>
          @endforeach
        </select>
      </div>

      @if ($isMenu)
        <div>
          <label for="ie-type" class="{{ $label }}" style="color:var(--text-muted)">Items</label>
          <select id="ie-type" name="type" class="{{ $field }}" style="{{ $fieldStyle }}">
            @foreach (IE::TYPES as $k => $v)
              <option value="{{ $k }}" @selected($f['type'] === $k)>{{ $v }}</option>
            @endforeach
          </select>
        </div>

        <div>
          <label for="ie-level" class="{{ $label }}" style="color:var(--text-muted)">Price level</label>
          <select id="ie-level" name="price_level" class="{{ $field }}" style="{{ $fieldStyle }}">
            @for ($i = 1; $i <= 6; $i++)
              <option value="{{ $i }}" @selected($f['price_level'] === $i)>Price {{ $i }}</option>
            @endfor
          </select>
        </div>

        <div>
          <label for="ie-target" class="{{ $label }}" style="color:var(--text-muted)">Cost % target</label>
          <input id="ie-target" type="number" step="0.5" min="1" max="99" name="target" value="{{ $f['target'] + 0 }}" class="{{ $field }}" style="{{ $fieldStyle }}">
        </div>

        <div>
          <label class="{{ $label }}" style="color:var(--text-muted)">Cost % from / to</label>
          <div class="flex gap-1.5">
            <input type="number" step="0.1" name="cost_min" value="{{ $f['cost_min'] }}" placeholder="min" aria-label="Minimum cost %" class="{{ $field }}" style="{{ $fieldStyle }}">
            <input type="number" step="0.1" name="cost_max" value="{{ $f['cost_max'] }}" placeholder="max" aria-label="Maximum cost %" class="{{ $field }}" style="{{ $fieldStyle }}">
          </div>
        </div>

        <div>
          <label for="ie-flag" class="{{ $label }}" style="color:var(--text-muted)">Check</label>
          <select id="ie-flag" name="flag" class="{{ $field }}" style="{{ $fieldStyle }}">
            <option value="">Everything</option>
            @foreach (IE::FLAGS as $k => $v)
              <option value="{{ $k }}" @selected($f['flag'] === $k)>{{ $v }}</option>
            @endforeach
          </select>
        </div>

        @if ($alertsOn)
          <div>
            <label for="ie-cost-alert" class="{{ $label }}" style="color:var(--text-muted)">Cost alert</label>
            <select id="ie-cost-alert" name="cost_alert" class="{{ $field }}" style="{{ $fieldStyle }}">
              <option value="">All items</option>
              @foreach (\App\Services\MenuCost\MenuCostPage::FILTERS as $k => $v)
                @if ($k !== 'increased' || $alerting['hasHistory'] || $alertFilter === 'increased')
                  <option value="{{ $k }}" @selected($alertFilter === $k)>{{ $v }}</option>
                @endif
              @endforeach
            </select>
          </div>
        @endif

        <div>
          <label for="ie-class" class="{{ $label }}" style="color:var(--text-muted)">Class</label>
          <select id="ie-class" name="class" class="{{ $field }}" style="{{ $fieldStyle }}">
            <option value="">All classes</option>
            @foreach (IE::CLASSES as $k => $v)
              <option value="{{ $k }}" @selected($f['class'] === $k)>{{ $v }}</option>
            @endforeach
          </select>
        </div>
      @else
        <div>
          <label for="ie-supplier" class="{{ $label }}" style="color:var(--text-muted)">Supplier (in window)</label>
          <select id="ie-supplier" name="supplier" class="{{ $field }}" style="{{ $fieldStyle }}">
            <option value="">All suppliers</option>
            @foreach ($suppliers as $s)
              <option value="{{ $s->id }}" @selected($f['supplier'] === (string) $s->id)>{{ $s->name }}</option>
            @endforeach
          </select>
        </div>
      @endif

      <div>
        <label for="ie-start" class="{{ $label }}" style="color:var(--text-muted)">{{ $isMenu ? 'Sales from' : 'Purchases from' }}</label>
        <input id="ie-start" type="date" name="start" value="{{ $f['start'] }}" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>
      <div>
        <label for="ie-end" class="{{ $label }}" style="color:var(--text-muted)">{{ $isMenu ? 'Sales to' : 'Purchases to' }}</label>
        <input id="ie-end" type="date" name="end" value="{{ $f['end'] }}" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>

      @if ($isMenu)
        <div>
          <label for="ie-scope" class="{{ $label }}" style="color:var(--text-muted)">Classify within</label>
          <select id="ie-scope" name="scope" class="{{ $field }}" style="{{ $fieldStyle }}">
            <option value="category" @selected($f['scope'] === 'category')>Each category</option>
            <option value="all" @selected($f['scope'] === 'all')>All listed items</option>
          </select>
        </div>
      @endif

      <div>
        <label for="ie-sort" class="{{ $label }}" style="color:var(--text-muted)">Sort</label>
        <select id="ie-sort" name="sort" class="{{ $field }}" style="{{ $fieldStyle }}">
          @foreach (IE::SORTS[$f['view']] as $k => $v)
            <option value="{{ $k }}" @selected($f['sort'] === $k)>{{ $v }}</option>
          @endforeach
        </select>
      </div>
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-2 border-t pt-4" style="border-color:var(--card-border)">
      <span class="text-xs" style="color:var(--text-muted)">{{ $isMenu ? 'Sales period:' : 'Purchase window:' }}</span>
      @foreach ($quick as $qLabel => [$qFrom, $qTo])
        <a href="{{ route('reports.itemEngineering', array_merge(request()->except(['page', 'start', 'end']), ['start' => $qFrom->toDateString(), 'end' => $qTo->toDateString()])) }}"
          class="rounded-lg border px-2.5 py-1 text-xs transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">{{ $qLabel }}</a>
      @endforeach
      @if ($isMenu && $period)
        <a href="{{ route('reports.itemEngineering', request()->except(['page', 'start', 'end', 'class'])) }}"
          class="rounded-lg border px-2.5 py-1 text-xs transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">No sales figures</a>
      @endif
      <div class="flex gap-2 ml-auto">
        <a href="{{ route('reports.itemEngineering', ['view' => $f['view']]) }}" class="rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Clear</a>
        <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white transition hover:bg-green-700 active:scale-95 shadow-sm">Apply filters</button>
      </div>
    </div>
  </form>
  </div>

  {{-- ── Summary ── --}}
  <div class="flex flex-wrap gap-2.5">
    @php
      $pills = $isMenu
        ? array_filter([
            ['Items', $num($summary['items'])],
            ['Avg cost %', $pct($summary['avgCostPct'])],
            ['Avg margin', $num($summary['avgMargin'])],
            $withSales ? ['Qty sold', $num($summary['qty'])] : null,
            $withSales ? ['Net sales', $num($summary['net'])] : null,
            $withSales ? ['Sold cost %', $pct($summary['weightedCostPct'])] : null,
            $withSales ? ['Total contribution', $num($summary['cmTotal'])] : null,
            ['Above target', $num($summary['overTarget']), 'text-red-600'],
            ['Missing cost', $num($summary['missingCost']), 'text-amber-600'],
            ['No recipe', $num($summary['noRecipe'])],
            ['Cost not verified', $num($summary['unverified']), $summary['unverified'] ? 'text-amber-600' : null],
          ])
        : [
            ['Items', $num($summary['items'])],
            ['Purchased in window', $num($summary['purchased'])],
            ['Spend', $num($summary['spend'])],
            ['Price up > 5%', $num($summary['increases']), 'text-red-600'],
            ['No price', $num($summary['noPrice']), 'text-amber-600'],
            ['Not used in a recipe', $num($summary['unused'])],
          ];
    @endphp
    @foreach ($pills as $p)
      <div class="flex items-center gap-2 rounded-xl border bg-white px-4 py-2.5 shadow-sm" style="{{ $cardStyle }}">
        <span class="text-xs" style="color:var(--text-muted)">{{ $p[0] }}</span>
        <span class="text-sm font-semibold {{ $p[2] ?? '' }}" @unless(isset($p[2])) style="color:var(--text-primary)" @endunless>{{ $p[1] }}</span>
      </div>
    @endforeach
  </div>

  @if ($alertsOn && !empty($alerting['cards']))
    @php
      $c = $alerting['cards'];
      $alertLink = fn ($k) => route('reports.itemEngineering', array_merge(request()->except(['page', 'cost_alert']), $alertFilter === $k ? [] : ['cost_alert' => $k]));
      $cards = [
        ['Sales items', $num($c['sales_items']), null, null, 'Sales items in these results'],
        ['At/above alert threshold', $num($c['above_target']), $c['above_target'] ? 'text-amber-600' : null, $alertLink('high'), 'Cost % at or above the alert warning threshold of each item (not the Cost % target filter). Click: high cost or worse'],
        ['Negative margin', $num($c['negative']), $c['negative'] ? 'text-red-600' : null, $alertLink('critical'), 'Current recipe cost above the selling price'],
        ['Missing cost data', $num($c['missing_data']), $c['missing_data'] ? 'text-gray-600' : null, $alertLink('missing_cost'), 'Incomplete calculations (data issues): never treated as zero cost'],
        ['Cost increased', $c['increased'] === null ? 'No history' : $num($c['increased']), $c['increased'] ? 'text-red-600' : null, $c['increased'] === null ? null : $alertLink('increased'), $c['increased'] === null ? 'Appears once verified cost snapshots exist' : 'Recipe cost up by the increase threshold or more since the last verified snapshot'],
        ['Unresolved alerts', $num($c['unresolved']), $c['unresolved'] ? 'text-amber-600' : null, $canHistory ? route('reports.menuCostAlerts', ['workflow' => 'unresolved']) : null, 'Sent alerts not yet resolved or dismissed (all items)'],
      ];
    @endphp
    <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 xl:grid-cols-6" aria-label="Cost alert summary">
      @foreach ($cards as [$cl, $cv, $cc, $ch, $ct])
        @if ($ch)
          <a href="{{ $ch }}" title="{{ $ct }}" class="{{ $card }} block p-3.5 transition hover:shadow-md" style="{{ $cardStyle }}">
        @else
          <div title="{{ $ct }}" class="{{ $card }} p-3.5" style="{{ $cardStyle }}">
        @endif
            <div class="text-[11px] font-medium" style="color:var(--text-muted)">{{ $cl }}</div>
            <div class="mt-1 text-lg font-semibold tabular-nums {{ $cc }}" @unless($cc) style="color:var(--text-primary)" @endunless>{{ $cv }}</div>
        @if ($ch)
          </a>
        @else
          </div>
        @endif
      @endforeach
    </div>
    @php $th = $alerting['thresholds'] ?? null; @endphp
    @if ($th)
      <p class="text-xs" style="color:var(--text-muted)">
        <strong style="color:var(--text-secondary)">Two different limits:</strong>
        the <em>Cost % target</em> filter ({{ $pct($f['target']) }}) only colours the cost % column and the "Above target" count;
        cost alert severity uses the alert thresholds — warning from {{ $pct($th['warning']) }}, high from {{ $pct($th['high']) }}, critical when recipe cost is above the selling price
        (department, category or item thresholds may differ; hover a badge to see which applies).
      </p>
    @endif
  @endif

  <p class="text-xs" style="color:var(--text-muted)">
    {{ $notes['Cost basis'] }}.
    @if ($isMenu)
      {{ $notes['Price'] }}; {{ $notes['Cost per portion'] }}
      @if ($withSales) Sales {{ $period[0]->format('d M Y') }} – {{ $period[1]->format('d M Y') }}. @else Choose a sales period for quantities and menu engineering. @endif
    @else
      Purchases {{ $window[0]->format('d M Y') }} – {{ $window[1]->format('d M Y') }}. {{ $notes['Prices'] }}
    @endif
  </p>

  {{-- ── Menu engineering matrix ── --}}
  @if ($withSales)
    <div class="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
      @foreach (IE::CLASSES as $k => $v)
        <a href="{{ route('reports.itemEngineering', array_merge(request()->except(['page', 'class']), $f['class'] === $k ? [] : ['class' => $k])) }}"
          class="{{ $card }} p-4 transition hover:shadow-md {{ $f['class'] === $k ? 'ring-2 ring-green-500' : '' }}" style="{{ $cardStyle }}">
          <div class="flex items-center justify-between">
            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ $classStyle[$k] }}">{{ $v }}</span>
            <span class="text-lg font-semibold" style="color:var(--text-primary)">{{ $summary['classes'][$k] }}</span>
          </div>
          <p class="mt-2 text-[11px] leading-snug" style="color:var(--text-muted)">{{ $classHelp[$k] }}</p>
        </a>
      @endforeach
    </div>
  @endif

  {{-- ── Table ── --}}
  @if ($rows->isEmpty())
    <div class="{{ $card }} p-14 text-center" style="{{ $cardStyle }}">
      <p class="text-sm font-medium" style="color:var(--text-secondary)">No items match your filters.</p>
      <p class="mt-1 text-xs" style="color:var(--text-muted)">Try adjusting or clearing your filter criteria.</p>
    </div>
  @elseif ($isMenu)
    @if ($canAlert)
      @include('reports.item-engineering._alert-modal', [
        'pageIds'    => $rows->getCollection()->pluck('id')->values()->all(),
        'flaggedIds' => $alerting['flagged'],
      ])
    @endif
    <div @if ($canAlert) x-data="gfsCostAlerts(window.gfsCostAlertConfig)" @endif class="space-y-3">
    @if ($canAlert)
      @include('reports.item-engineering._alert-toolbar')
    @endif
    <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="border-b text-[11px] font-medium" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
              @if ($canAlert)
                <th class="w-10 pl-4 pr-1 py-2.5 text-left">
                  <input type="checkbox" class="h-4 w-4 rounded border-gray-300 text-green-600 focus:ring-green-500" aria-label="Select all items on this page"
                    :checked="pageAllSelected()" @change="$event.target.checked ? selectPage() : clearPage()">
                </th>
              @endif
              <th class="px-4 py-2.5 text-left min-w-[11rem]">Item</th>
              <th class="px-3 py-2.5 text-right">Price {{ $f['price_level'] }}</th>
              <th class="px-3 py-2.5 text-right whitespace-nowrap">Cost / portion</th>
              <th class="px-3 py-2.5 text-right">Cost %</th>
              <th class="px-3 py-2.5 text-right">Margin</th>
              @if ($withSales)
                <th class="px-3 py-2.5 text-right">Qty sold</th>
                <th class="px-3 py-2.5 text-right">Net sales</th>
                <th class="px-3 py-2.5 text-right whitespace-nowrap">Contrib. / unit</th>
                <th class="px-3 py-2.5 text-right whitespace-nowrap">Total contrib.</th>
                <th class="px-3 py-2.5 text-right">Mix</th>
                <th class="px-3 py-2.5 text-left">Class</th>
              @endif
              @if ($canAlert)
                <th class="relative px-3 py-2.5 text-right"><span class="sr-only">Alert</span></th>
              @endif
            </tr>
          </thead>
          @foreach ($rows as $r)
            <tbody x-data="{ open: false, state: 'idle', html: '',
                url: '{{ route('reports.itemEngineering.item', ['id' => $r['id']] + request()->except('page')) }}',
                load() {
                  if (this.state !== 'idle') return;
                  this.state = 'loading';
                  fetch(this.url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' } })
                    .then(res => (res.ok && !res.redirected) ? res.text() : Promise.reject())
                    .then(h => { this.html = h; this.state = 'done'; })
                    .catch(() => { this.state = 'error'; });
                } }" class="border-b last:border-b-0" style="border-color:var(--card-border); {{ $r['active'] ? '' : 'opacity:0.6' }}">
              <tr class="cursor-pointer transition-colors hover:bg-gray-50/60" @click="open = !open; if (open) load()" :class="open ? 'bg-gray-50/70' : ''">
                @if ($canAlert)
                  <td class="w-10 pl-4 pr-1 py-3 align-top" @click.stop>
                    <input type="checkbox" class="mt-0.5 h-4 w-4 rounded border-gray-300 text-green-600 focus:ring-green-500" aria-label="Select {{ $r['name'] }}"
                      :checked="isSelected({{ $r['id'] }})" @change="toggle({{ $r['id'] }})">
                  </td>
                @endif
                <td class="px-4 py-3">
                  <div class="flex items-start gap-2">
                    <svg :class="open ? 'rotate-90 text-green-600' : 'text-gray-400'" class="mt-0.5 h-3 w-3 shrink-0 transition-transform duration-200" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
                      <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
                    </svg>
                    <div class="min-w-0">
                      <div class="font-medium" style="color:var(--text-primary)">{{ $r['name'] }}</div>
                      <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px]" style="color:var(--text-muted)">
                        <span class="font-mono">{{ $r['code'] }}</span>
                        <span>·</span><span>{{ $r['category'] ?: 'No category' }}</span>
                        @if ($r['production'] != 1)<span>· yield {{ $qty($r['production']) }} {{ $r['uom'] }}</span>@endif
                        @if (!empty($r['modifiers']))<span class="rounded-full bg-blue-50 px-1.5 text-[10px] text-blue-700 ring-1 ring-inset ring-blue-200">{{ count($r['modifiers']) }} modifier {{ \Illuminate\Support\Str::plural('group', count($r['modifiers'])) }}</span>@endif
                        @unless ($r['active'])<span class="rounded-full bg-gray-100 px-1.5 text-[10px] text-gray-500">inactive</span>@endunless
                        @foreach ($r['flags'] as $fl)
                          @if ($fl !== 'over_target')
                            <span class="rounded-full px-1.5 text-[10px] ring-1 ring-inset {{ in_array($fl, ['missing_cost', 'over_price', 'cycle']) ? 'bg-amber-50 text-amber-700 ring-amber-200' : 'bg-gray-50 text-gray-500 ring-gray-200' }}">{{ $flagLabels[$fl] ?? $fl }}</span>
                          @endif
                        @endforeach
                        @php $ev = $evals[$r['id']] ?? null; $la = $latestAlerts[$r['id']] ?? null; @endphp
                        @if ($ev && $ev['severity'] !== 'ok')
                          <span class="rounded-full px-1.5 text-[10px] font-medium ring-1 ring-inset {{ $sevStyle[$ev['severity']] }}"
                            title="Alert thresholds: warning {{ $pct($ev['thresholds']['warning']) }} ({{ $ev['thresholds']['source']['warning'] }}), high {{ $pct($ev['thresholds']['high']) }} ({{ $ev['thresholds']['source']['high'] }}). Cost source: {{ \App\Services\MenuCost\MenuCostEvaluator::costSourceLabel($ev['cost_source'] ?? null) }}">{{ \App\Models\MenuCostAlert::SEVERITIES[$ev['severity']] }}</span>
                        @endif
                        @if ($ev && in_array('cost_increase', $ev['reasons'], true))
                          <span class="rounded-full bg-red-50 px-1.5 text-[10px] text-red-700 ring-1 ring-inset ring-red-200">cost +{{ $pct($ev['change']['cost_change_pct'] ?? null) }}</span>
                        @endif
                        @if ($la)
                          @if ($canHistory)
                            <a href="{{ route('reports.menuCostAlerts.show', $la['id']) }}" @click.stop class="rounded-full px-1.5 text-[10px] ring-1 ring-inset {{ $la['unresolved'] ? 'bg-blue-50 text-blue-700 ring-blue-200' : 'bg-gray-50 text-gray-500 ring-gray-200' }} hover:underline">{{ $la['reference'] }} · {{ $alertBadge[$la['workflow']] ?? $la['workflow'] }}</a>
                          @else
                            <span class="rounded-full px-1.5 text-[10px] ring-1 ring-inset {{ $la['unresolved'] ? 'bg-blue-50 text-blue-700 ring-blue-200' : 'bg-gray-50 text-gray-500 ring-gray-200' }}">alert {{ $alertBadge[$la['workflow']] ?? $la['workflow'] }}</span>
                          @endif
                        @endif
                      </div>
                    </div>
                  </div>
                </td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $num($r['price']) }}</td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">
                  {{ $num($r['cost'], $r['cost'] < 100 ? 2 : 0) }}
                  @if (($r['costStatus'] ?? '') === 'partial')
                    <div class="whitespace-nowrap text-[10px] font-normal text-amber-700" title="Incomplete recipe ({{ $r['issueCount'] }} {{ \Illuminate\Support\Str::plural('issue', $r['issueCount']) }}): the cost of the parts that could be costed, a lower bound. Not a verified cost. Open the row for the causes.">partial · not verified</div>
                  @endif
                  @if (($r['costSource'] ?? 'recipe') !== 'recipe')
                    <div class="whitespace-nowrap text-[10px] font-normal" style="color:var(--text-muted)" title="No recipe: this is the item's own cost, shown for reference. It is not a verified recipe cost.">{{ ['average' => 'avg cost', 'purchase' => 'purchase price', 'last' => 'last purchase', 'none' => 'no cost'][$r['costSource']] ?? $r['costSource'] }}</div>
                  @endif
                </td>
                <td class="px-3 py-3 text-right tabular-nums font-medium {{ $r['costPct'] === null ? '' : ($r['costPct'] > $f['target'] ? 'text-red-600' : 'text-green-700') }}">
                  {{ $pct($r['costPct']) }}
                  @if ($r['costPct'] === null && ($r['indicativeCostPct'] ?? null) !== null)
                    <div class="whitespace-nowrap text-[10px] font-normal" style="color:var(--text-muted)"
                      title="{{ $r['costStatus'] === 'partial' ? 'Partial recipe cost ÷ price: the real cost % is at least this. Not a verified result.' : 'Reference cost (no recipe) ÷ price. Not a verified result.' }}">{{ $r['costStatus'] === 'partial' ? '≥ ' . $pct($r['indicativeCostPct']) . ' partial' : $pct($r['indicativeCostPct']) . ' ref.' }}</div>
                  @endif
                </td>
                <td class="px-3 py-3 text-right tabular-nums {{ $r['margin'] < 0 ? 'text-red-600' : '' }}" @if($r['margin'] >= 0) style="color:var(--text-primary)" @endif>{{ $num($r['margin']) }}</td>
                @if ($withSales)
                  <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $qty($r['qty']) }}</td>
                  <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $num($r['net']) }}</td>
                  <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $num($r['cmUnit']) }}</td>
                  <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $num($r['cmTotal']) }}</td>
                  <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-muted)">{{ $r['mix'] === null ? '—' : $pct($r['mix'] * 100) }}</td>
                  <td class="px-3 py-3">
                    @if ($r['class'])
                      <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $classStyle[$r['class']] }}">{{ IE::CLASSES[$r['class']] }}</span>
                    @else
                      <span class="text-xs" style="color:var(--text-muted)">—</span>
                    @endif
                  </td>
                @endif
                @if ($canAlert)
                  <td class="px-3 py-3 text-right align-top" @click.stop>
                    <button type="button" @click="openAlert([{{ $r['id'] }}])" title="Send a cost alert for {{ $r['name'] }}"
                      class="inline-flex items-center gap-1 rounded-lg border px-2 py-1 text-[11px] font-medium transition hover:bg-gray-50 active:scale-95"
                      style="border-color:var(--card-border); color:var(--text-secondary)">
                      <svg class="h-3.5 w-3.5 text-amber-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                      Alert
                    </button>
                  </td>
                @endif
              </tr>
              <tr x-show="open" style="display:none">
                <td colspan="{{ ($withSales ? 11 : 5) + ($canAlert ? 2 : 0) }}" class="px-4 pb-5 pt-1" style="background:var(--content-bg)">
                  <div x-show="state === 'loading'" class="flex items-center gap-2 py-4 text-xs" style="color:var(--text-muted)">
                    <span class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-green-600 border-t-transparent" aria-hidden="true"></span> Loading recipe and modifiers…
                  </div>
                  <div x-show="state === 'error'" class="py-3 text-xs text-red-600" style="display:none">
                    Could not load the detail. <button type="button" class="underline" @click="state = 'idle'; load()">Try again</button> or reload the page.
                  </div>
                  <div x-html="html"></div>
                </td>
              </tr>
            </tbody>
          @endforeach
        </table>
      </div>
    </div>
    </div>
  @else
    <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="border-b text-[11px] font-medium" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
              <th class="px-4 py-2.5 text-left min-w-[11rem]">Item</th>
              <th class="px-3 py-2.5 text-left">Purchase unit</th>
              <th class="px-3 py-2.5 text-right whitespace-nowrap">Purchase / inv. unit</th>
              <th class="px-3 py-2.5 text-right whitespace-nowrap">Average cost</th>
              <th class="px-3 py-2.5 text-right whitespace-nowrap">Cost / recipe unit</th>
              <th class="px-3 py-2.5 text-right">Purchases</th>
              <th class="px-3 py-2.5 text-right">Spend</th>
              <th class="px-3 py-2.5 text-right whitespace-nowrap">Min – max / inv. unit</th>
              <th class="px-3 py-2.5 text-left">Last purchase</th>
              <th class="px-3 py-2.5 text-right">Change</th>
              <th class="px-3 py-2.5 text-right">Used in</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($rows as $r)
              <tr class="border-b last:border-b-0" style="border-color:var(--card-border); {{ $r['active'] ? '' : 'opacity:0.6' }}">
                <td class="px-4 py-3">
                  <div class="font-medium" style="color:var(--text-primary)">{{ $r['name'] }}</div>
                  <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">
                    <span class="font-mono">{{ $r['code'] }}</span> · {{ $r['category'] ?: 'No category' }}
                    @if ($r['stocked']) · stocked @endif
                    @if ($r['sales']) · sold @endif
                  </div>
                </td>
                <td class="px-3 py-3 whitespace-nowrap text-xs" style="color:var(--text-secondary)">
                  {{ $num($r['purchasePrice'], 2) }} / {{ $r['purchaseUom'] ?: '—' }}
                  <div class="text-[11px]" style="color:var(--text-muted)">1 {{ $r['purchaseUom'] ?: '?' }} = {{ $qty($r['purchaseToInv']) }} {{ $r['uom'] }}@if($r['invToRecipe'] > 0 && $r['recipeUom']) · 1 {{ $r['uom'] }} = {{ $qty($r['invToRecipe']) }} {{ $r['recipeUom'] }}@endif</div>
                </td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $r['purchaseUnit'] > 0 ? $num($r['purchaseUnit'], 2) : '—' }}</td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">
                  {{ $r['averageCost'] > 0 ? $num($r['averageCost'], 2) : '—' }}
                  @if ($r['avgVsPurchase'] !== null && abs($r['avgVsPurchase']) >= 10)
                    <div class="text-[11px] {{ $r['avgVsPurchase'] > 0 ? 'text-red-600' : 'text-green-700' }}">{{ $r['avgVsPurchase'] > 0 ? '+' : '' }}{{ $pct($r['avgVsPurchase']) }} vs purchase</div>
                  @endif
                </td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $r['recipeUnitCost'] === null ? '—' : $num($r['recipeUnitCost'], 4) }} <span class="text-[11px]" style="color:var(--text-muted)">{{ $r['recipeUom'] }}</span></td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $r['purchases'] ?: '—' }}</td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $r['spend'] > 0 ? $num($r['spend']) : '—' }}</td>
                <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap text-xs" style="color:var(--text-secondary)">{{ $r['minPrice'] === null ? '—' : $num($r['minPrice'], 2) . ' – ' . $num($r['maxPrice'], 2) }}</td>
                <td class="px-3 py-3 text-xs" style="color:var(--text-secondary)">
                  @if ($r['lastDate'])
                    {{ \Carbon\Carbon::parse($r['lastDate'])->format('d M Y') }} · {{ $num($r['lastPrice'], 2) }} / {{ $r['lastUom'] }}
                    <div class="text-[11px]" style="color:var(--text-muted)">{{ $r['lastSupplier'] ?: 'No supplier' }}{{ $r['suppliers'] > 1 ? ' (+' . ($r['suppliers'] - 1) . ' more)' : '' }}</div>
                  @else
                    <span style="color:var(--text-muted)">None in window</span>
                  @endif
                </td>
                <td class="px-3 py-3 text-right tabular-nums text-xs {{ $r['change'] === null ? '' : ($r['change'] > 0 ? 'text-red-600' : ($r['change'] < 0 ? 'text-green-700' : '')) }}">
                  {{ $r['change'] === null ? '—' : ($r['change'] > 0 ? '+' : '') . $pct($r['change']) }}
                </td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-primary)">{{ $r['usedIn'] ?: '—' }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
  @endif

  {{-- ── Pagination ── --}}
  @if ($rows->hasPages())
    <div class="flex items-center justify-between gap-3 rounded-xl border bg-white px-4 py-3 shadow-sm" style="{{ $cardStyle }}">
      <span class="text-xs" style="color:var(--text-muted)">Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }} &nbsp;·&nbsp; {{ $rows->total() }} items</span>
      <div class="flex items-center gap-1">
        @if ($rows->onFirstPage())
          <span class="rounded-lg border px-3 py-1.5 text-xs cursor-not-allowed" style="border-color:var(--card-border); color:var(--text-muted)">← Prev</span>
        @else
          <a href="{{ $rows->previousPageUrl() }}" class="rounded-lg border px-3 py-1.5 text-xs transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">← Prev</a>
        @endif
        @foreach ($rows->getUrlRange(max(1, $rows->currentPage() - 2), min($rows->lastPage(), $rows->currentPage() + 2)) as $page => $url)
          @if ($page == $rows->currentPage())
            <span class="rounded-lg bg-gray-900 px-3 py-1.5 text-xs font-medium text-white">{{ $page }}</span>
          @else
            <a href="{{ $url }}" class="rounded-lg border px-3 py-1.5 text-xs transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">{{ $page }}</a>
          @endif
        @endforeach
        @if ($rows->hasMorePages())
          <a href="{{ $rows->nextPageUrl() }}" class="rounded-lg border px-3 py-1.5 text-xs transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Next →</a>
        @else
          <span class="rounded-lg border px-3 py-1.5 text-xs cursor-not-allowed" style="border-color:var(--card-border); color:var(--text-muted)">Next →</span>
        @endif
      </div>
    </div>
  @endif

</div>
@endsection
