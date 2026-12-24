@extends('layouts.app')

@php
  use App\Services\Kitchen\Routing\RoutingDiagnostics as RD;
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $label = 'mb-1 block text-[11px] font-medium';
  $pname = fn ($id) => RD::visible($printers[$id]->name ?? null);
  $statusStyle = [
    'exact' => 'bg-green-50 text-green-700 ring-green-200', 'resolved_by_item_routing' => 'bg-blue-50 text-blue-700 ring-blue-200',
    'ambiguous' => 'bg-amber-50 text-amber-700 ring-amber-200', 'truncated' => 'bg-amber-50 text-amber-700 ring-amber-200',
    'config_mismatch' => 'bg-red-50 text-red-700 ring-red-200', 'unknown' => 'bg-red-50 text-red-700 ring-red-200', 'empty' => 'bg-gray-100 text-gray-600 ring-gray-300',
  ];
  $statusLabel = ['exact' => 'Exact', 'resolved_by_item_routing' => 'Settled by routing', 'ambiguous' => 'Ambiguous', 'truncated' => 'Truncated',
    'config_mismatch' => 'Not a KDS printer', 'unknown' => 'Unknown', 'empty' => 'Empty'];
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Routing diagnostics" icon="printer"
    subtitle="Expected routing from the local configuration snapshots. Kitchen Display routing (Printer 1-4 with Kitchen Display) and paper-ticket routing (Printer 1-6 on the terminal's Printer 1-10) are shown separately. Whether paper printed is not observable." />

  @include('kitchen.routing._nav', ['active' => $tab])

  @if ($tab === 'items')
    <form method="GET" class="rounded-2xl border bg-white p-4 shadow-sm" style="border-color:var(--card-border); box-shadow:var(--card-shadow)">
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4 2xl:grid-cols-7">
        <div class="sm:col-span-2 lg:col-span-1 2xl:col-span-2"><label for="rf-q" class="{{ $label }}" style="color:var(--text-muted)">Item id or name</label>
          <input id="rf-q" name="q" value="{{ $f['q'] }}" maxlength="120" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="e.g. 1042 or soup"></div>
        <div><label for="rf-cat" class="{{ $label }}" style="color:var(--text-muted)">Category id</label>
          <select id="rf-cat" name="category" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">Any</option>
            @foreach ($result['categories'] as $c)<option value="{{ $c }}" @selected($f['category'] === (string) $c)>#{{ $c }}</option>@endforeach</select></div>
        <div><label for="rf-dep" class="{{ $label }}" style="color:var(--text-muted)">Department (from sales)</label>
          <select id="rf-dep" name="department" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">Any</option>
            @foreach ($result['departments'] as $d)<option value="{{ $d }}" @selected($f['department'] === $d)>{{ $d }}</option>@endforeach</select></div>
        <div><label for="rf-pr" class="{{ $label }}" style="color:var(--text-muted)">Printer</label>
          <select id="rf-pr" name="printer" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">Any</option>
            @foreach ($printers as $id => $p)<option value="{{ $id }}" @selected($f['printer'] === (string) $id)>#{{ $id }} {{ RD::visible($p->name) }}{{ $p->observed_to ? ' (removed)' : '' }}</option>@endforeach</select></div>
        <div><label for="rf-term" class="{{ $label }}" style="color:var(--text-muted)">Prints paper on terminal</label>
          <select id="rf-term" name="terminal" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">Any</option>
            @foreach ($terminals as $name => $t)<option value="{{ $name }}" @selected($f['terminal'] === (string) $name)>{{ RD::visible((string) $name) }}</option>@endforeach</select></div>
        <div><label for="rf-st" class="{{ $label }}" style="color:var(--text-muted)">Station (applied)</label>
          <select id="rf-st" name="station" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">Any</option>
            @foreach ($stations as $s)<option value="{{ $s->id }}" @selected($f['station'] === (string) $s->id)>{{ $s->code }} — {{ $s->name }}</option>@endforeach</select></div>
      </div>
      <input type="hidden" name="issue" value="{{ $f['issue'] }}">
      <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
        <label class="inline-flex items-center gap-2 text-xs" style="color:var(--text-secondary)"><input type="checkbox" name="all" value="1" @checked($f['all']) class="rounded border-gray-300 text-green-600 focus:ring-green-500"> Include inactive and non-sales items</label>
        <div class="flex gap-2">
          <a href="{{ route('kitchen.routing') }}" class="rounded-xl border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Reset</a>
          <button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Search</button>
        </div>
      </div>
    </form>

    <div class="flex flex-wrap gap-2" aria-label="Filter by issue">
      @php $base = array_filter(array_merge($f, ['issue' => null, 'all' => $f['all'] ? 1 : null]), fn ($v) => $v !== null && $v !== ''); @endphp
      <a href="{{ route('kitchen.routing', $base) }}" class="{{ $chip }} {{ $f['issue'] === '' ? 'bg-green-600 text-white ring-green-600' : 'bg-white ring-gray-300' }}" @if ($f['issue'] !== '') style="color:var(--text-primary)" @endif>All items</a>
      @foreach ($issues as $key => [$il, $ih])
        <a href="{{ route('kitchen.routing', $base + ['issue' => $key]) }}" title="{{ $ih }}"
          class="{{ $chip }} {{ $f['issue'] === $key ? 'bg-green-600 text-white ring-green-600' : 'bg-white ring-gray-300' }}" @if ($f['issue'] !== $key) style="color:var(--text-primary)" @endif>
          {{ $il }} <span class="tabular-nums opacity-75">{{ number_format($result['counts'][$key]) }}</span></a>
      @endforeach
    </div>
    @if ($f['issue'] !== '')<p class="text-xs" style="color:var(--text-muted)">{{ $issues[$f['issue']][1] }}</p>@endif

    <x-kitchen.section title="Items" :count="number_format($page->total()) . ' of ' . number_format($result['total']) . ' in the configuration'"
      hint="Current configuration only. For routing at a past send time, open the bill in Order Investigation.">
      @if ($page->isEmpty())
        <p class="py-6 text-center text-sm" style="color:var(--text-muted)">No items match.</p>
      @else
        <div class="-mx-4 overflow-x-auto sm:-mx-5">
          <table class="min-w-full text-left text-sm">
            <thead><tr class="text-[11px] uppercase tracking-wide" style="color:var(--text-muted)">
              <th class="px-4 py-2 font-medium sm:px-5">Item</th><th class="px-3 py-2 font-medium">Printer slots</th>
              <th class="px-3 py-2 font-medium">Kitchen Display</th><th class="px-3 py-2 font-medium">Paper ticket</th>
              <th class="px-3 py-2 font-medium">Stations</th><th class="px-4 py-2 font-medium sm:px-5">Findings</th></tr></thead>
            <tbody class="divide-y" style="border-color:var(--card-border)">
              @foreach ($page as $r)
                @php $a = $r['analysis']; $it = $r['item']; @endphp
                <tr class="align-top">
                  <td class="px-4 py-2.5 sm:px-5">
                    <div class="font-medium" style="color:var(--text-primary)">{{ $it->name ?? '—' }}</div>
                    <div class="text-[11px]" style="color:var(--text-muted)">#{{ $r['id'] }} · category {{ $it->category_id ? '#' . $it->category_id : '—' }}@if ($r['department']) · {{ implode(', ', $r['department']) }}@elseif ($r['department_unavailable'] ?? false) · {{ \App\Services\Kitchen\Privacy\QuinosText::DEPARTMENT_UNAVAILABLE }}@endif
                      @if ($it->is_modifier) · modifier @endif @if (! $it->active) · inactive @endif @if (! $it->sales) · not for sale @endif</div>
                    @if ($r['excluded'])<div class="mt-0.5 text-[11px] text-green-700">No-preparation rule: {{ $r['excluded']->reason }}</div>@endif
                  </td>
                  <td class="px-3 py-2.5">
                    <div class="flex max-w-xs flex-wrap gap-1">
                      @forelse ($a['slots'] as $sl)
                        <span class="{{ $chip }} {{ ! $sl['known'] ? 'bg-red-50 text-red-700 ring-red-200' : ($sl['kds_route'] ? 'bg-blue-50 text-blue-700 ring-blue-200' : ($sl['kds_ignored'] ? 'bg-amber-50 text-amber-700 ring-amber-200' : 'bg-white ring-gray-300')) }}"
                          title="Printer {{ $sl['slot'] }}{{ $sl['kds'] ? ', Kitchen Display' : '' }}{{ $sl['known'] && ! $sl['active'] ? ', inactive' : '' }}{{ $sl['kds_ignored'] ? ' (ignored for Kitchen Display: slot 5-6)' : '' }}"
                          @if ($sl['known'] && ! $sl['kds_route'] && ! $sl['kds_ignored']) style="color:var(--text-primary)" @endif>
                          <span class="opacity-60">P{{ $sl['slot'] }}</span>{{ $sl['known'] ? RD::visible($sl['name']) : '#' . $sl['printer_id'] . ' unknown' }}@if ($sl['known'] && ! $sl['active'])<span class="opacity-70">· inactive</span>@endif</span>
                      @empty
                        <span class="text-xs" style="color:var(--text-muted)">No printer</span>
                      @endforelse
                    </div>
                  </td>
                  <td class="px-3 py-2.5 text-xs" style="color:var(--text-secondary)">
                    @if ($a['kds_printer_ids'])
                      {{ implode(' + ', array_map($pname, $a['kds_printer_ids'])) }}
                    @else
                      <span style="color:var(--text-muted)">No route</span>
                    @endif
                  </td>
                  <td class="px-3 py-2.5 text-xs" style="color:var(--text-secondary)">
                    @if ($a['slot_printer_ids'] === [])
                      <span style="color:var(--text-muted)">{{ $it->is_modifier ? 'Follows its parent' : 'No printer' }}</span>
                    @elseif ($r['paper_terminals'])
                      {{ count($r['paper_terminals']) }} terminal(s)<div class="text-[11px]" style="color:var(--text-muted)">{{ \Illuminate\Support\Str::limit(implode(', ', array_map([RD::class, 'visible'], $r['paper_terminals'])), 80) }}</div>
                    @else
                      <span style="color:var(--text-muted)">On no terminal</span>
                    @endif
                  </td>
                  <td class="px-3 py-2.5 text-xs" style="color:var(--text-secondary)">
                    @forelse ($r['stations'] as $s)<a href="{{ route('kitchen.stations.show', $s->id) }}" class="block whitespace-nowrap font-mono hover:underline">{{ $s->code }}</a>@empty<span style="color:var(--text-muted)">—</span>@endforelse
                    @foreach ($r['rules'] ?? [] as $rule)<a href="{{ route('kitchen.routing-rules') }}" class="block whitespace-nowrap text-[11px] hover:underline" style="color:var(--text-muted)"
                      title="{{ $rule->label() }}">rule #{{ $rule->id }}: {{ \App\Models\Kitchen\RoutingRule::ACTIONS[$rule->action][0] ?? $rule->action }}</a>@endforeach
                  </td>
                  <td class="px-4 py-2.5 sm:px-5">
                    <div class="flex max-w-xs flex-wrap gap-1">
                      @foreach ($r['issues'] as $i)
                        <span class="{{ $chip }} {{ in_array($i, ['unknown_printer', 'kds_slot56', 'unexpected_record'], true) ? 'bg-red-50 text-red-700 ring-red-200' : (in_array($i, ['no_printer', 'inactive_printer', 'no_terminal'], true) ? 'bg-amber-50 text-amber-700 ring-amber-200' : 'bg-gray-100 text-gray-700 ring-gray-300') }}" title="{{ $issues[$i][1] }}">{{ $issues[$i][0] }}{{ $i === 'unexpected_record' ? ' (' . $r['unexpected'] . ')' : '' }}</span>
                      @endforeach
                    </div>
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
        @if ($page->hasPages())<div class="mt-3">{{ $page->links() }}</div>@endif
      @endif
    </x-kitchen.section>
  @elseif ($tab === 'stations')
    <form method="GET" class="flex flex-col gap-2 sm:flex-row"><input type="hidden" name="tab" value="stations">
      <label for="rs-q" class="sr-only">Station text contains</label>
      <input id="rs-q" name="q" value="{{ $f['q'] }}" maxlength="120" class="{{ $field }} sm:max-w-sm" style="{{ $fieldStyle }}" placeholder="Station text contains…">
      <button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Search</button>
    </form>
    <x-kitchen.section title="Station text on kitchen records" :count="count($strings)"
      hint="Resolved with the printer names known at the most recent send. Without the item routing of each line, ambiguity is shown as it is.">
      @if ($strings === [])
        <p class="py-6 text-center text-sm" style="color:var(--text-muted)">No kitchen records collected yet.</p>
      @else
        <div class="-mx-4 overflow-x-auto sm:-mx-5">
          <table class="min-w-full text-left text-sm">
            <thead><tr class="text-[11px] uppercase tracking-wide" style="color:var(--text-muted)">
              <th class="px-4 py-2 font-medium sm:px-5">Text (exact)</th><th class="px-3 py-2 font-medium">Result</th><th class="px-3 py-2 font-medium">Printers / readings</th>
              <th class="px-3 py-2 font-medium">Stations</th><th class="px-3 py-2 text-right font-medium">Lines</th><th class="px-4 py-2 font-medium sm:px-5">Last seen</th></tr></thead>
            <tbody class="divide-y" style="border-color:var(--card-border)">
              @foreach ($strings as $s)
                @php $res = $s['resolution']; @endphp
                <tr class="align-top">
                  <td class="px-4 py-2.5 sm:px-5"><span class="break-all font-mono text-xs" style="color:var(--text-primary)">{{ RD::visible($res['raw']) }}</span>
                    @if ($res['field'] === 'printerName')<div class="text-[11px]" style="color:var(--text-muted)">from printerName (station empty)</div>@endif</td>
                  <td class="px-3 py-2.5"><span class="{{ $chip }} {{ $statusStyle[$res['status']] ?? $statusStyle['empty'] }}">{{ $statusLabel[$res['status']] ?? $res['status'] }}</span>
                    <div class="mt-1"><x-kitchen.class-badge :class="$res['class']" /></div></td>
                  <td class="px-3 py-2.5 text-xs" style="color:var(--text-secondary)">
                    @if ($res['printer_ids']){{ implode(' + ', array_map($pname, $res['printer_ids'])) }}
                    @elseif ($res['candidates'])@foreach ($res['candidates'] as $c)<div>or {{ $c['label'] }}</div>@endforeach
                    @elseif ($res['segments'])
                      <div class="flex flex-wrap gap-1">@foreach ($res['segments'] as $seg)<span class="{{ $chip }} {{ $seg['printer_id'] ? 'bg-white ring-gray-300' : 'bg-red-50 text-red-700 ring-red-200' }}" @if ($seg['printer_id']) style="color:var(--text-primary)" @endif>{{ RD::visible($seg['text']) }}{{ $seg['printer_id'] ? ' #' . $seg['printer_id'] : ' ?' }}</span>@endforeach</div>
                      <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">Hint only: parts that match a known name.</div>
                    @else —
                    @endif
                    <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">{{ $res['summary'] }}</div>
                  </td>
                  <td class="px-3 py-2.5 text-xs" style="color:var(--text-secondary)">
                    @forelse ($res['stations'] as $st)<div>{{ $st['code'] }} <span style="color:var(--text-muted)">({{ $st['basis'] === 'current_mapping' ? 'current mapping' : 'in force' }})</span></div>
                    @empty<span style="color:var(--text-muted)">{{ $res['printer_ids'] ? 'Unmapped' : '—' }}</span>@endforelse
                  </td>
                  <td class="px-3 py-2.5 text-right tabular-nums" style="color:var(--text-primary)">{{ number_format($s['lines']) }}</td>
                  <td class="px-4 py-2.5 text-xs sm:px-5" style="color:var(--text-muted)">{{ $s['last_at'] ? \Illuminate\Support\Carbon::parse($s['last_at'])->format('d M Y H:i') : '—' }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </x-kitchen.section>
  @else
    <div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
      <x-kitchen.section title="Terminal printer mappings" :count="count($mappings['configured'])" hint="Printer 1-10 decide which item printers print paper from that terminal.">
        @forelse ($mappings['configured'] as $name => $t)
          @php $ids = \App\Services\Kitchen\Routing\ItemRouting::terminalPrinterIds($t); @endphp
          <div class="border-b py-2.5 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
              <span class="font-mono text-sm" style="color:var(--text-primary)">{{ RD::visible((string) $name) }}</span>
              <span class="text-[11px]" style="color:var(--text-muted)">Quinos station #{{ $t->quinos_station_id }} · observed {{ $t->observed_from?->format('d M Y H:i') }}</span>
            </div>
            <div class="mt-1 flex flex-wrap gap-1">
              @foreach (range(1, 10) as $i)
                @if ($t->{"printer{$i}_id"} !== null)
                  @php $pid = (int) $t->{"printer{$i}_id"}; $known = isset($printers[$pid]) && $printers[$pid]->observed_to === null; @endphp
                  <span class="{{ $chip }} {{ $known ? 'bg-white ring-gray-300' : 'bg-red-50 text-red-700 ring-red-200' }}" @if ($known) style="color:var(--text-primary)" @endif><span class="opacity-60">P{{ $i }}</span>{{ $known ? $pname($pid) : '#' . $pid . ' unknown' }}</span>
                @endif
              @endforeach
              @if ($ids === [])<span class="text-xs" style="color:var(--text-muted)">No printers</span>@endif
            </div>
            <div class="mt-1 text-[11px]" style="color:var(--text-muted)">Checker printer: {{ $t->checker_printer_id ? $pname((int) $t->checker_printer_id) . ' (prints the whole order separately)' : 'none' }}
              @if ($t->connect_all_printer) · <span class="text-amber-700">connect-all-printers variant: paper routing not verified</span>@endif</div>
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No terminal configuration collected.</p>
        @endforelse
      </x-kitchen.section>
      <x-kitchen.section title="Terminals on sales lines" :count="count($mappings['seen'])" hint="tbl_sales_lines.createdAt is the terminal name; trailing spaces kept.">
        @forelse ($mappings['seen'] as $s)
          <div class="flex flex-wrap items-baseline justify-between gap-2 border-b py-2 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
            <div>
              <span class="font-mono text-sm" style="color:var(--text-primary)">{{ RD::visible($s['terminal']) }}</span>
              @if (! $s['configured'])
                <span class="{{ $chip }} ml-1 bg-amber-50 text-amber-700 ring-amber-200">Missing terminal mapping</span>
                <div class="text-[11px]" style="color:var(--text-muted)">{{ $s['trimmed_match'] !== null ? 'Differs only in spaces from configured "' . RD::visible($s['trimmed_match']) . '": names are compared exactly.' : 'No terminal configuration with this exact name: its paper printers are undetermined.' }}</div>
              @endif
            </div>
            <span class="text-xs tabular-nums" style="color:var(--text-muted)">{{ number_format($s['lines']) }} lines · last {{ $s['last_at'] ? \Illuminate\Support\Carbon::parse($s['last_at'])->format('d M H:i') : '—' }}</span>
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No sales lines collected.</p>
        @endforelse
      </x-kitchen.section>
    </div>
  @endif
</div>
@endsection
