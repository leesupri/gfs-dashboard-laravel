@extends('layouts.app')

@php
  use App\Services\Kitchen\Routing\RoutingDiagnostics as RD;
  use App\Services\Kitchen\Routing\RoutingMatrix;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $respChip = ['preparation' => 'bg-green-50 text-green-700 ring-green-200', 'information' => 'bg-sky-50 text-sky-700 ring-sky-200'];
  $respShort = ['preparation' => 'Prepare', 'information' => 'Info'];
  $flagChip = ['conflict' => 'bg-red-50 text-red-700 ring-red-200', 'unassigned' => 'bg-amber-50 text-amber-800 ring-amber-200', 'legacy' => 'bg-gray-100 text-gray-700 ring-gray-300',
      'excluded' => 'bg-gray-100 text-gray-700 ring-gray-300', 'multi_station' => 'bg-violet-50 text-violet-700 ring-violet-200', 'multi_printer' => 'bg-violet-50 text-violet-700 ring-violet-200',
      'information' => 'bg-sky-50 text-sky-700 ring-sky-200', 'no_kds' => 'bg-gray-100 text-gray-700 ring-gray-300', 'with_parent' => 'bg-teal-50 text-teal-700 ring-teal-200'];
  $stations = $m['stations'];
  $query = fn (array $over) => route('kitchen.routing-matrix', array_filter(array_merge($f, $over), static fn ($v) => $v !== null && $v !== ''));
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Routing matrix" icon="route"
    subtitle="Menu items against portal stations: what a kitchen record of each item gives each station under the configuration {{ $m['mode'] === 'proposed' ? 'with the drafts applied' : 'in force now' }}. Quinos is never changed." />

  @include('kitchen.routing._nav', ['active' => 'matrix'])

  <p class="rounded-xl border bg-white px-4 py-2.5 text-xs" style="border-color:var(--card-border); color:var(--text-secondary)">
    Configured routing only: the item's Kitchen Display printers (Quinos Printer 1–4), the station printer mapping and the routing rules, decided exactly as new work is placed.
    It does not say where a record was actually sent (Order Investigation and Routing diagnostics show that), and a station that is expected to receive an item never makes a record of it.
    <span class="font-medium">Prepare</span>: the station prepares its part and Expo waits for it. <span class="font-medium">Info</span>: shown at the station only; never blocks Expo.
  </p>

  <form method="GET" action="{{ route('kitchen.routing-matrix') }}" class="{{ $card }} grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 lg:grid-cols-6" style="{{ $cardStyle }}" role="search">
    <div class="lg:col-span-2"><label for="mx-q" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Item name or Quinos id</label>
      <input id="mx-q" name="q" value="{{ $f['q'] ?? '' }}" maxlength="80" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
    <div><label for="mx-cat" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Category</label>
      <select id="mx-cat" name="category" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">All</option>
        @foreach ($categories as $id => $name)<option value="{{ $id }}" @selected((string) ($f['category'] ?? '') === (string) $id)>#{{ $id }} {{ $name }}</option>@endforeach</select></div>
    <div><label for="mx-printer" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Quinos printer</label>
      <select id="mx-printer" name="printer" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">All</option>
        @foreach ($printers as $id => $p)<option value="{{ $id }}" @selected((string) ($f['printer'] ?? '') === (string) $id)>#{{ $id }} {{ RD::visible($p->name) }}</option>@endforeach</select></div>
    <div><label for="mx-station" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Station</label>
      <select id="mx-station" name="station" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">All</option>
        @foreach ($allStations as $s)<option value="{{ $s->id }}" @selected((string) ($f['station'] ?? '') === (string) $s->id)>{{ $s->name }}</option>@endforeach</select></div>
    <div><label for="mx-flag" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Show only</label>
      <select id="mx-flag" name="flag" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">Every item</option>
        @foreach (RoutingMatrix::FLAGS as $k => $label)<option value="{{ $k }}" @selected(($f['flag'] ?? '') === $k)>{{ $label }} ({{ $m['counts'][$k] }})</option>@endforeach</select></div>
    <div class="flex flex-wrap items-center gap-4 sm:col-span-2 lg:col-span-6">
      <label class="inline-flex items-center gap-2 text-sm" style="color:var(--text-primary)"><input type="checkbox" name="modifiers" value="1" @checked($f['modifiers'] ?? false) class="rounded border-gray-300 text-green-600 focus:ring-green-500"> Include modifiers</label>
      <fieldset class="inline-flex items-center gap-3 text-sm" style="color:var(--text-primary)"><legend class="sr-only">Configuration</legend>
        <label class="inline-flex items-center gap-1.5"><input type="radio" name="mode" value="applied" @checked($m['mode'] === 'applied') class="border-gray-300 text-green-600 focus:ring-green-500"> In force now</label>
        <label class="inline-flex items-center gap-1.5"><input type="radio" name="mode" value="proposed" @checked($m['mode'] === 'proposed') class="border-gray-300 text-green-600 focus:ring-green-500"> With drafts applied</label>
      </fieldset>
      <div class="ml-auto flex gap-2">
        <a href="{{ route('kitchen.routing-matrix') }}" class="rounded-xl border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Reset</a>
        <button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Filter</button>
      </div>
    </div>
  </form>

  <p class="text-sm" style="color:var(--text-secondary)" role="status">{{ $m['total'] }} of {{ $m['items'] }} item(s){{ $m['pages'] > 1 ? ' · page ' . $m['page'] . ' of ' . $m['pages'] : '' }}.
    @if ($stations === [])<span class="font-medium">No portal station exists yet: every Kitchen Display printer is unassigned.</span>@endif</p>

  {{-- Desktop and tablet: the matrix. --}}
  {{-- Phase 6E.4: relative, so the screen-reader labels in the cells stay inside the scroll area (they widened the page by 38 px at 820 px). --}}
  <div class="{{ $card }} relative hidden overflow-x-auto md:block" style="{{ $cardStyle }}">
    <table class="min-w-full text-sm">
      <caption class="sr-only">Routing matrix: items in rows, stations in columns</caption>
      <thead>
        <tr class="text-left text-xs uppercase tracking-wide" style="color:var(--text-muted)">
          @if ($canManage)<th scope="col" class="w-8 px-3 py-2"><span class="sr-only">Select</span></th>@endif
          <th scope="col" class="sticky left-0 bg-white px-3 py-2">Item</th>
          <th scope="col" class="px-3 py-2">Quinos printers</th>
          @foreach ($stations as $s)<th scope="col" class="px-3 py-2 text-center">{{ $s->name }}<div class="font-mono normal-case">{{ $s->code }}{{ $s->status === 'draft' ? ' · draft' : '' }}</div></th>@endforeach
          <th scope="col" class="px-3 py-2">Review</th>
        </tr>
      </thead>
      <tbody>
        @forelse ($m['rows'] as $r)
          <tr class="border-t align-top" style="border-color:var(--card-border)">
            @if ($canManage)<td class="px-3 py-2"><input type="checkbox" name="items[]" value="{{ $r['item_id'] }}" form="mx-bulk" aria-label="Select {{ $r['name'] }}" class="rounded border-gray-300 text-green-600 focus:ring-green-500"></td>@endif
            <th scope="row" class="sticky left-0 bg-white px-3 py-2 text-left font-medium" style="color:var(--text-primary)">{{ $r['name'] }}
              <div class="text-xs font-normal" style="color:var(--text-muted)">#{{ $r['item_id'] }}{{ $r['category_id'] ? ' · ' . ($categories[$r['category_id']] ?? 'category #' . $r['category_id']) : '' }}{{ $r['is_modifier'] ? ' · modifier' : '' }}{{ $r['active'] ? '' : ' · inactive' }}</div></th>
            <td class="px-3 py-2 text-[12px]" style="color:var(--text-secondary)">
              @foreach ($r['slots'] as $sl)<div>P{{ $sl['slot'] }} #{{ $sl['id'] }} {{ RD::visible($sl['name'] ?? '?') }}{{ $sl['kds'] ? ' · KDS' : ' · paper' }}{{ $sl['legacy'] ? ' · legacy' : '' }}</div>@endforeach
              @if ($r['slots'] === [])<span style="color:var(--text-muted)">No printer</span>@endif
            </td>
            @foreach ($stations as $sid => $s)
              @php $c = $r['cells'][$sid] ?? null; @endphp
              <td class="px-3 py-2 text-center">
                @if ($c)<span class="{{ $chip }} {{ $respChip[$c['resp']] }}" title="{{ implode(', ', $c['via']) }}">{{ $respShort[$c['resp']] }}</span>
                  <div class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ implode(', ', $c['via']) }}</div>
                @else<span class="sr-only">nothing</span><span aria-hidden="true" style="color:var(--text-muted)">·</span>@endif
              </td>
            @endforeach
            <td class="px-3 py-2">
              <div class="flex flex-wrap gap-1">@foreach ($r['flags'] as $fl)<span class="{{ $chip }} {{ $flagChip[$fl] }}">{{ RoutingMatrix::FLAGS[$fl] }}</span>@endforeach</div>
              @foreach ($r['notes'] as $n)<div class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ $n }}</div>@endforeach
            </td>
          </tr>
        @empty
          <tr><td colspan="{{ 4 + count($stations) }}" class="px-3 py-6 text-center text-sm" style="color:var(--text-muted)">No item matches these filters.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>

  {{-- Mobile: one card per item instead of a squeezed matrix. --}}
  <div class="space-y-3 md:hidden">
    <h2 class="sr-only">Items</h2>
    @forelse ($m['rows'] as $r)
      <article class="{{ $card }} p-4" style="{{ $cardStyle }}">
        <div class="flex items-start gap-3">
          @if ($canManage)<input type="checkbox" name="items[]" value="{{ $r['item_id'] }}" form="mx-bulk" aria-label="Select {{ $r['name'] }}" class="mt-1 rounded border-gray-300 text-green-600 focus:ring-green-500">@endif
          <div class="min-w-0 flex-1">
            <h3 class="text-sm font-semibold" style="color:var(--text-primary)">{{ $r['name'] }}</h3>
            <p class="text-xs" style="color:var(--text-muted)">#{{ $r['item_id'] }}{{ $r['category_id'] ? ' · ' . ($categories[$r['category_id']] ?? 'category #' . $r['category_id']) : '' }}{{ $r['is_modifier'] ? ' · modifier' : '' }}</p>
            <p class="mt-1 text-[12px]" style="color:var(--text-secondary)">Printers: {{ $r['slots'] === [] ? 'none' : implode(', ', array_map(fn ($sl) => 'P' . $sl['slot'] . ' ' . RD::visible($sl['name'] ?? '#' . $sl['id']) . ($sl['kds'] ? ' (KDS)' : ''), $r['slots'])) }}</p>
            <ul class="mt-2 space-y-1">
              @forelse ($r['cells'] as $sid => $c)
                <li class="flex items-center justify-between gap-2 text-sm"><span style="color:var(--text-primary)">{{ $stations[$sid]->name ?? 'Station #' . $sid }}</span>
                  <span class="{{ $chip }} {{ $respChip[$c['resp']] }}">{{ $respShort[$c['resp']] }}</span></li>
              @empty
                <li class="text-sm" style="color:var(--text-muted)">No station.</li>
              @endforelse
            </ul>
            @if ($r['flags'])<div class="mt-2 flex flex-wrap gap-1">@foreach ($r['flags'] as $fl)<span class="{{ $chip }} {{ $flagChip[$fl] }}">{{ RoutingMatrix::FLAGS[$fl] }}</span>@endforeach</div>@endif
            @foreach ($r['notes'] as $n)<p class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ $n }}</p>@endforeach
          </div>
        </div>
      </article>
    @empty
      <p class="text-sm" style="color:var(--text-muted)">No item matches these filters.</p>
    @endforelse
  </div>

  @if ($m['pages'] > 1)
    <nav class="flex items-center justify-between text-sm" aria-label="Matrix pages">
      @if ($m['page'] > 1)<a href="{{ $query(['page' => $m['page'] - 1]) }}" class="rounded-xl border bg-white px-4 py-2 font-medium hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Previous</a>@else<span></span>@endif
      <span style="color:var(--text-muted)">Page {{ $m['page'] }} of {{ $m['pages'] }}</span>
      @if ($m['page'] < $m['pages'])<a href="{{ $query(['page' => $m['page'] + 1]) }}" class="rounded-xl border bg-white px-4 py-2 font-medium hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Next</a>@else<span></span>@endif
    </nav>
  @endif

  @if ($canManage)
    <form id="mx-bulk" method="POST" action="{{ route('kitchen.routing-matrix.draft') }}" class="{{ $card }} grid grid-cols-1 gap-3 p-5 sm:grid-cols-2 lg:grid-cols-4" style="{{ $cardStyle }}">@csrf
      <div class="sm:col-span-2 lg:col-span-4"><h2 class="text-sm font-semibold" style="color:var(--text-primary)">Draft a rule for the selected items</h2>
        <p class="text-xs" style="color:var(--text-muted)">One item rule per selected item, added to the draft only. Nothing changes until the draft is previewed (affected records, responsibilities, Expo impact, conflicts) and applied with a reason.</p></div>
      <div><label for="bx-action" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Action</label>
        <select id="bx-action" name="action" class="{{ $field }}" style="{{ $fieldStyle }}">
          <option value="add">Also route to station</option><option value="station">Route to station instead</option><option value="exclude">Exclude (no station work)</option>
          <option value="follow_parent">Follow parent (modifiers)</option><option value="instruction">Instruction with parent (modifiers)</option></select></div>
      <div><label for="bx-station" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Station</label>
        <select id="bx-station" name="station" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">—</option>
          @foreach ($allStations as $s)<option value="{{ $s->id }}">{{ $s->name }} ({{ $s->code }}){{ $s->status === 'draft' ? ' — draft station' : '' }}</option>@endforeach</select></div>
      <div><label for="bx-resp" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Responsibility</label>
        <select id="bx-resp" name="responsibility" class="{{ $field }} disabled:cursor-not-allowed disabled:opacity-60" style="{{ $fieldStyle }}" @disabled(! $extended)>
          @foreach ($responsibilities as $k => [$rl, $rh])<option value="{{ $k }}" title="{{ $rh }}">{{ $rl }}</option>@endforeach</select>
        @unless ($extended)<p class="mt-1 text-xs" style="color:var(--text-muted)">Information only needs the routing responsibility migration (2027_01_02_000001); until then every rule is preparation.</p>@endunless</div>
      <div><label for="bx-printer" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Printer</label>
        <select id="bx-printer" name="printer" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">Any printer of the line</option>
          @foreach ($printers as $id => $p)<option value="{{ $id }}">#{{ $id }} {{ RD::visible($p->name) }}</option>@endforeach</select></div>
      <div class="sm:col-span-2 lg:col-span-3"><label for="bx-reason" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
        <input id="bx-reason" name="reason" required minlength="5" maxlength="500" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
      <div class="flex items-end justify-end"><button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Add to draft</button></div>
    </form>
  @endif
</div>
@endsection
