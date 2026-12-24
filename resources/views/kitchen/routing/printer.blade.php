@extends('layouts.app')

@php
  use App\Services\Kitchen\Routing\RoutingDiagnostics as RD;
  $p = $row['snapshot'];
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $flag = fn ($on, $label) => '<span class="' . $chip . ' ' . ($on ? 'bg-green-50 text-green-700 ring-green-200' : 'bg-gray-100 text-gray-600 ring-gray-300') . '">' . e($label) . ($on ? '' : ': no') . '</span>';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head :title="RD::visible($p->name)" icon="printer" :back="route('kitchen.printers')" back-label="Printer inventory"
    :subtitle="'Quinos printer #' . $printerId . ($row['present'] ? '' : ' · removed from Quinos ' . $p->observed_to?->format('d M Y H:i'))" />

  @include('kitchen.routing._nav', ['active' => 'printers'])

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
    <x-kitchen.section title="Current configuration">
      <div class="flex flex-wrap gap-1.5">{!! $flag($p->active, 'Active') !!} {!! $flag($p->kitchen_display, 'Kitchen Display') !!} {!! $flag($p->expo, 'Expo') !!} {!! $flag($p->order_no, 'Order number') !!}</div>
      <dl class="mt-3 space-y-1.5 text-sm">
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Exact name</dt><dd class="font-mono" style="color:var(--text-primary)">{{ RD::visible($p->name) }} <span class="text-[11px]" style="color:var(--text-muted)">({{ strlen((string) $p->name) }} characters)</span></dd></div>
        @if ($p->kitchen_station)<div><dt class="text-[11px]" style="color:var(--text-muted)">Quinos kitchen station</dt><dd style="color:var(--text-primary)">{{ $p->kitchen_station }}</dd></div>@endif
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Items</dt><dd style="color:var(--text-primary)">{{ number_format($row['items_14']) }} in Printer 1-4, {{ number_format($row['items_56']) }} in Printer 5-6</dd></div>
        <div><dt class="text-[11px]" style="color:var(--text-muted)">Observed</dt><dd style="color:var(--text-primary)">since {{ $p->observed_from?->format('d M Y H:i') }}</dd></div>
      </dl>
      @if ($p->kitchen_display && ! $p->active)<p class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800">Inactive, but Quinos still writes kitchen records for it: the Kitchen Display path does not check the active flag.</p>@endif
      @foreach ($row['hazards'] as $h)
        <p class="mt-2 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800">
          @if ($h['type'] === 'substring')"{{ RD::visible($printers[$h['printer']]->name ?? null) }}" is part of "{{ RD::visible($printers[$h['others'][0]]->name ?? null) }}". Station text is resolved by whole names, but a Quinos station screen matches by substring.
          @else"{{ RD::visible($printers[$h['printer']]->name ?? null) }}" equals {{ implode(' + ', array_map(fn ($id) => '"' . RD::visible($printers[$id]->name ?? null) . '"', $h['others'])) }}: records naming it stay ambiguous unless the item routing at send time settles them.@endif
        </p>
      @endforeach
    </x-kitchen.section>

    <x-kitchen.section title="Terminals" :count="count($row['terminals'])" hint="Paper tickets print here from these terminals.">
      @forelse ($row['terminals'] as $t)
        <div class="flex justify-between gap-2 py-1 text-sm"><span class="font-mono" style="color:var(--text-primary)">{{ RD::visible($t['terminal']) }}</span><span class="text-xs" style="color:var(--text-muted)">{{ $t['slot'] === 'checker' ? 'checker printer' : 'Printer ' . $t['slot'] }}</span></div>
      @empty
        <p class="text-sm" style="color:var(--text-muted)">{{ $p->kitchen_display ? 'On no terminal. Kitchen Display records do not need a terminal mapping.' : 'On no terminal: no paper ticket prints to this printer from any terminal.' }}</p>
      @endforelse
    </x-kitchen.section>

    <x-kitchen.section title="Station assignments" :count="$assignments->count()" hint="Portal configuration; Quinos is not changed.">
      @forelse ($assignments as $a)
        <div class="border-b py-2 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
          <a href="{{ route('kitchen.stations.show', $a->station_id) }}" class="text-sm font-medium hover:underline" style="color:var(--text-primary)">{{ $a->station->code ?? '#' . $a->station_id }} — {{ $a->station->name ?? '' }}</a>
          <div class="text-[11px]" style="color:var(--text-muted)">{{ \App\Models\Kitchen\StationPrinter::ROLES[$a->role][0] ?? $a->role }} ·
            @if ($a->state === 'draft') draft, not in force
            @else {{ $a->valid_from?->format('d M Y H:i') }} – {{ $a->valid_to?->format('d M Y H:i') ?? 'now' }}@if ($a->end_pending) · removal drafted @endif
            @endif</div>
        </div>
      @empty
        <p class="text-sm" style="color:var(--text-muted)">Not assigned to any station.</p>
      @endforelse
    </x-kitchen.section>
  </div>

  {{-- Phase 6C.2B: portal classification (no Quinos change). --}}
  <x-kitchen.section title="Portal classification" hint="How the portal treats records naming this printer when no station assignment covers it. Quinos and the printer are not changed.">
    <p class="text-sm" style="color:var(--text-primary)">
      @if ($classification === \App\Services\Kitchen\Routing\PrinterClassification::LEGACY)
        <span class="{{ $chip }} bg-gray-100 text-gray-700 ring-gray-300">Legacy printer</span>
        Records naming it, with no station assignment in force, create no station work and are shown as legacy routing. Missing kitchen records are still investigated.
      @else
        <span class="{{ $chip }} bg-white text-gray-700 ring-gray-300">Not classified</span>
        @if ($p->kitchen_display) An unmapped Kitchen Display printer: its records belong to no station and are reported as unmapped. @endif
      @endif
    </p>
    <p class="mt-1 text-[11px]" style="color:var(--text-muted)">Inactive is not legacy: Quinos ignores the active flag when it writes kitchen records. A printer kept for a future station (for example a future Gelato Bar) is not legacy either; give it a station in observation only instead.</p>
    @if ($canManage)
      <form method="POST" action="{{ route('kitchen.printers.classify', $printerId) }}" class="mt-3 flex flex-wrap items-end gap-2">@csrf
        <input type="hidden" name="expected" value="{{ $classification ?? 0 }}">
        <label class="w-56"><span class="sr-only">Classification</span>
          <select name="class" class="w-full rounded-xl border bg-white px-3 py-2 text-sm" style="border-color:var(--card-border); color:var(--text-primary)">
            <option value="0" @selected($classification === null)>Not classified</option>
            <option value="{{ \App\Services\Kitchen\Routing\PrinterClassification::LEGACY }}" @selected($classification === \App\Services\Kitchen\Routing\PrinterClassification::LEGACY)>Legacy printer</option>
          </select></label>
        <label class="min-w-48 flex-1"><span class="sr-only">Reason</span>
          <input name="reason" required minlength="5" maxlength="255" placeholder="Reason for the change" class="w-full rounded-xl border bg-white px-3 py-2 text-sm" style="border-color:var(--card-border); color:var(--text-primary)"></label>
        <button class="rounded-xl bg-green-600 px-3 py-2 text-sm font-medium text-white hover:bg-green-700">Save</button>
      </form>
    @endif
  </x-kitchen.section>

  <x-kitchen.section title="Configuration history" :count="count($history)" hint="Each version as observed by the collector. Before the first, the configuration is unknown.">
    <div class="-mx-4 overflow-x-auto sm:-mx-5">
      <table class="min-w-full text-left text-sm">
        <thead><tr class="text-[11px] uppercase tracking-wide" style="color:var(--text-muted)"><th class="px-4 py-2 font-medium sm:px-5">From</th><th class="px-3 py-2 font-medium">Until</th><th class="px-3 py-2 font-medium">Name</th><th class="px-3 py-2 font-medium">Active</th><th class="px-4 py-2 font-medium sm:px-5">Kitchen Display</th></tr></thead>
        <tbody class="divide-y" style="border-color:var(--card-border)">
          @foreach ($history as $h)
            <tr><td class="px-4 py-2 text-xs sm:px-5" style="color:var(--text-secondary)">{{ $h->observed_from?->format('d M Y H:i:s') }}</td><td class="px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ $h->observed_to?->format('d M Y H:i:s') ?? 'current' }}</td>
              <td class="px-3 py-2 font-mono text-xs" style="color:var(--text-primary)">{{ RD::visible($h->name) }}</td><td class="px-3 py-2 text-xs" style="color:var(--text-primary)">{{ $h->active ? 'yes' : 'no' }}</td><td class="px-4 py-2 text-xs sm:px-5" style="color:var(--text-primary)">{{ $h->kitchen_display ? 'yes' : 'no' }}</td></tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </x-kitchen.section>

  <x-kitchen.section title="Items using this printer" :count="number_format($items->total())" hint="Current item configuration, active and inactive.">
    @if ($items->isEmpty())
      <p class="text-sm" style="color:var(--text-muted)">No item has this printer in Printer 1-6.</p>
    @else
      <div class="-mx-4 overflow-x-auto sm:-mx-5">
        <table class="min-w-full text-left text-sm">
          <thead><tr class="text-[11px] uppercase tracking-wide" style="color:var(--text-muted)"><th class="px-4 py-2 font-medium sm:px-5">Item</th><th class="px-3 py-2 font-medium">Slot(s)</th><th class="px-4 py-2 font-medium sm:px-5">Effect</th></tr></thead>
          <tbody class="divide-y" style="border-color:var(--card-border)">
            @foreach ($items as $it)
              @php $slots = array_values(array_filter(range(1, 6), fn ($s) => (int) $it->{"printer{$s}_id"} === $printerId)); @endphp
              <tr><td class="px-4 py-2 sm:px-5"><a href="{{ route('kitchen.routing', ['q' => $it->quinos_item_id]) }}" class="hover:underline" style="color:var(--text-primary)">{{ $it->name }}</a>
                <span class="text-[11px]" style="color:var(--text-muted)">#{{ $it->quinos_item_id }}{{ $it->active ? '' : ' · inactive' }}{{ $it->is_modifier ? ' · modifier' : '' }}</span></td>
                <td class="px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ implode(', ', array_map(fn ($s) => 'P' . $s, $slots)) }}</td>
                <td class="px-4 py-2 text-xs sm:px-5" style="color:var(--text-secondary)">
                  @if ($p->kitchen_display && min($slots) <= 4) Kitchen Display record + paper where the terminal lists it
                  @elseif ($p->kitchen_display) Paper only (Printer 5-6 is ignored for Kitchen Display)
                  @else Paper only, where the terminal lists it @endif</td></tr>
            @endforeach
          </tbody>
        </table>
      </div>
      @if ($items->hasPages())<div class="mt-3">{{ $items->links() }}</div>@endif
    @endif
  </x-kitchen.section>
</div>
@endsection
