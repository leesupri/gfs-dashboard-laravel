@extends('layouts.app')

@php
  use App\Services\Kitchen\Routing\RoutingDiagnostics as RD;
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $yes = 'bg-green-50 text-green-700 ring-green-200';
  $no = 'bg-gray-100 text-gray-600 ring-gray-300';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Printer inventory" icon="printer"
    subtitle="Quinos printers as last observed. An inactive Kitchen Display printer still receives kitchen records: Quinos does not check the active flag on that path." />

  @include('kitchen.routing._nav', ['active' => 'printers'])

  <x-kitchen.section title="Printers" :count="count($rows)" hint="Items: active items with the printer in Printer 1-4 (Kitchen Display slots) and Printer 5-6 (paper only).">
    <div class="-mx-4 overflow-x-auto sm:-mx-5">
      <table class="min-w-full text-left text-sm">
        <thead><tr class="text-[11px] uppercase tracking-wide" style="color:var(--text-muted)">
          <th class="px-4 py-2 font-medium sm:px-5">Printer</th><th class="px-3 py-2 font-medium">Active</th><th class="px-3 py-2 font-medium">Kitchen Display</th>
          <th class="px-3 py-2 text-right font-medium">Items P1-4</th><th class="px-3 py-2 text-right font-medium">Items P5-6</th>
          <th class="px-3 py-2 font-medium">Terminals</th><th class="px-3 py-2 font-medium">Stations</th><th class="px-4 py-2 font-medium sm:px-5">Observed</th></tr></thead>
        <tbody class="divide-y" style="border-color:var(--card-border)">
          @foreach ($rows as $r)
            @php $p = $r['snapshot']; @endphp
            <tr class="align-top {{ $r['present'] ? '' : 'opacity-60' }}">
              <td class="px-4 py-2.5 sm:px-5">
                <a href="{{ route('kitchen.printers.show', $r['id']) }}" class="font-medium hover:underline" style="color:var(--text-primary)"><span class="font-mono">{{ RD::visible($p->name) }}</span></a>
                <div class="text-[11px]" style="color:var(--text-muted)">Quinos printer #{{ $r['id'] }}@if ($p->expo) · expo @endif @if (! $r['present']) · removed from Quinos @endif</div>
                @foreach ($r['hazards'] as $h)
                  <div class="mt-0.5 text-[11px] text-amber-700">{{ $h['type'] === 'substring' ? 'Name overlaps another printer name' : 'Name equals other names written together' }}</div>
                @endforeach
                @if ($p->name !== null && $p->name !== trim($p->name))<div class="mt-0.5 text-[11px] text-amber-700">Leading or trailing spaces (shown as ·)</div>@endif
              </td>
              <td class="px-3 py-2.5"><span class="{{ $chip }} {{ $p->active ? $yes : $no }}">{{ $p->active ? 'Active' : 'Inactive' }}</span></td>
              <td class="px-3 py-2.5"><span class="{{ $chip }} {{ $p->kitchen_display ? 'bg-blue-50 text-blue-700 ring-blue-200' : $no }}">{{ $p->kitchen_display ? 'Kitchen Display' : 'Paper only' }}</span>
                @if ($p->kitchen_display && ! $p->active)<div class="mt-1 text-[11px] text-amber-700">Inactive, still receives records</div>@endif</td>
              <td class="px-3 py-2.5 text-right tabular-nums" style="color:var(--text-primary)">{{ number_format($r['items_14']) }}</td>
              <td class="px-3 py-2.5 text-right tabular-nums" style="color:var(--text-primary)">{{ number_format($r['items_56']) }}@if ($p->kitchen_display && $r['items_56'])<div class="text-[11px] text-amber-700">ignored for KDS</div>@endif</td>
              <td class="px-3 py-2.5 text-xs" style="color:var(--text-secondary)">
                @forelse ($r['terminals'] as $t)<div><span class="font-mono">{{ RD::visible($t['terminal']) }}</span> <span style="color:var(--text-muted)">{{ $t['slot'] === 'checker' ? 'checker' : 'P' . $t['slot'] }}</span></div>
                @empty<span class="{{ $p->kitchen_display ? '' : 'text-amber-700' }}" @if ($p->kitchen_display) style="color:var(--text-muted)" @endif>{{ $p->kitchen_display ? 'None (not needed for KDS)' : 'On no terminal' }}</span>@endforelse
              </td>
              <td class="px-3 py-2.5 text-xs" style="color:var(--text-secondary)">
                @foreach ($r['stations'] as $e)<div><a href="{{ route('kitchen.stations.show', $e['station']->id) }}" class="hover:underline">{{ $e['station']->code }}</a> <span style="color:var(--text-muted)">{{ \App\Models\Kitchen\StationPrinter::ROLES[$e['role']][0] ?? $e['role'] }}</span></div>@endforeach
                @foreach ($r['draft_stations'] as $e)<div style="color:var(--text-muted)">{{ $e['station']->code }} (draft)</div>@endforeach
                @if (! $r['stations'] && ! $r['draft_stations'])<span class="{{ $p->kitchen_display ? 'text-amber-700' : '' }}" @if (! $p->kitchen_display) style="color:var(--text-muted)" @endif>{{ $p->kitchen_display ? 'Unmapped' : '—' }}</span>@endif
              </td>
              <td class="px-4 py-2.5 text-[11px] sm:px-5" style="color:var(--text-muted)">since {{ $p->observed_from?->format('d M Y H:i') }}@if ($p->observed_to)<br>until {{ $p->observed_to->format('d M Y H:i') }}@endif<br>{{ $r['versions'] }} version(s)</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </x-kitchen.section>
</div>
@endsection
