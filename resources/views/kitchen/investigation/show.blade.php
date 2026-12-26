@extends('layouts.app')

@php
  use App\Services\Kitchen\Exceptions\ExceptionCatalogue as Cat;
  use App\Services\Kitchen\Investigation\OrderInvestigation as OI;
  use Illuminate\Support\Carbon;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $t = fn ($v) => $v ? Carbon::parse($v)->format('d M H:i:s') : '—';
  $q = fn ($v) => OI::qty($v);
  $raw = $can['raw'];
  // Phase 6D reliability (P8): Quinos text that can carry an employee name is shown sanitised; the stored text stays in the raw evidence
  $qt = \App\Services\Kitchen\Privacy\QuinosText::instance();
  $th = 'px-3 py-2 text-left text-xs font-medium';
  $td = 'px-3 py-2 align-top';
  $sections = ['summary' => 'Summary', 'identity' => 'Bill identity', 'items' => 'Sales items', 'routing' => 'Station routing', 'kitchen' => 'Kitchen records', 'prints' => 'Print activity',
    'recovery' => 'Recovery', 'movements' => 'Bill movements', 'cancellations' => 'Cancellations', 'timeline' => 'Timeline', 'findings' => 'Findings', 'incidents' => 'Exceptions & incidents', 'staff-observations' => 'Staff observations'];
  // Phase 6E.2 (RM-07, Part D): the accepted direct-payment annotation, by Quinos sales line and by exception
  $dpLines = $summary['direct_payment_lines'] ?? [];
  $dpEx = $summary['direct_payment'] ?? [];
  $dpNote = fn () => '<span class="k-badge bg-blue-50 text-blue-700 ring-blue-200" title="' . e(\App\Services\Kitchen\Exceptions\DirectPaymentPattern::HINT) . '"><span aria-hidden="true">◆</span>' . e(\App\Services\Kitchen\Exceptions\DirectPaymentPattern::LABEL) . '</span>';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head :title="'Bill #' . $salesId" icon="search" :back="route('kitchen.investigation')" back-label="Order Investigation"
    :subtitle="$d ? 'Local snapshots only, assembled ' . $t($d['generated_at']) . '. Bills linked by recorded movements or matched kitchen records are included: ' . implode(', ', $d['bill_ids']) . '.' : null">
    @if ($d && $can['export'])
      <a href="{{ route('kitchen.reports.journey.export', $salesId) }}" data-export
        class="inline-flex items-center gap-1.5 rounded-xl border bg-white px-3 py-1.5 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)"
        title="Excel investigation workbook of this bill (the sheets your permissions allow)">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v11m0 0l-4-4m4 4l4-4M5 19h14"/></svg>
        Export XLSX
      </a>
    @endif
    @if ($can['report'])
      <a href="{{ route('kitchen.incidents.create', ['bill_ref' => $salesId]) }}" class="inline-flex items-center rounded-xl border bg-white px-3 py-1.5 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Report an incident</a>
    @endif
  </x-kitchen.page-head>

  @if ($d === null)
    <div class="{{ $card }} p-10 text-center" style="{{ $cardStyle }}">
      <x-kitchen.class-badge class="outside_coverage" />
      <p class="mt-3 text-sm font-medium" style="color:var(--text-primary)">The portal holds no snapshot of bill {{ $salesId }}.</p>
      <p class="mt-1 text-xs" style="color:var(--text-muted)">It was not observed by the collector (before it started, or during a monitoring gap), so its kitchen records cannot be assessed here.
        The live Quinos lookup is {{ $liveLookup ? 'available' : 'disabled' }}.</p>
    </div>
  @else
    {{-- Phase 6E.2 (RM-07): the conclusion first; coverage, the time span and paper printing are facts in it. --}}
    @include('kitchen.investigation._summary', ['summary' => $summary])

    <nav class="-mx-1 flex gap-1.5 overflow-x-auto px-1 pb-1" aria-label="Sections">
      @foreach ($sections as $id => $label)
        <a href="#{{ $id }}" class="shrink-0 rounded-full border bg-white px-3 py-1 text-xs font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">{{ $label }}</a>
      @endforeach
    </nav>

    {{-- A. Bill identity --}}
    <x-kitchen.section id="identity" title="Bill identity" :count="count($d['identity'])" hint="Original and current bills: where the lines started and where they are now.">
      <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
        @foreach ($d['identity'] as $idn)
          @php $b = $idn['bill']; @endphp
          <div class="rounded-xl border p-3" style="border-color:var(--card-border)">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <a href="{{ route('kitchen.investigation.show', $idn['sales_id']) }}" class="font-mono text-sm font-semibold {{ $idn['role'] === 'requested' ? '' : 'text-green-700 hover:underline' }}" style="{{ $idn['role'] === 'requested' ? 'color:var(--text-primary)' : '' }}">#{{ $idn['sales_id'] }}</a>
              <span class="text-xs" style="color:var(--text-muted)">{{ $idn['role'] === 'requested' ? 'This bill' : 'Linked bill' }}</span>
            </div>
            @if ($b)
              <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                <dt style="color:var(--text-muted)">Table now</dt><dd style="color:var(--text-primary)">{{ $b->table_name ?? '—' }}</dd>
                <dt style="color:var(--text-muted)">Table history</dt><dd style="color:var(--text-primary)">{{ implode(' → ', $idn['tables']) ?: '—' }}</dd>
                <dt style="color:var(--text-muted)">Invoice</dt><dd style="color:var(--text-primary)">{{ $b->quinos_invoice_id ?? '—' }}</dd>
                <dt style="color:var(--text-muted)">Type · pax</dt><dd style="color:var(--text-primary)">{{ $b->type ?? '—' }} · {{ $b->pax ?? '—' }}</dd>
                <dt style="color:var(--text-muted)">Opened</dt><dd style="color:var(--text-primary)">{{ $t($b->source_opened_at) }} · {{ $b->opening_terminal ?? '—' }}</dd>
                <dt style="color:var(--text-muted)">Status</dt><dd style="color:var(--text-primary)">{{ $b->void_check ? 'Void-checked' : ($b->closed ? 'Closed' : 'Open') }}{{ $b->presence === 'removed' ? ' · removed from Quinos' : '' }}</dd>
              </dl>
            @endif
            @if ($idn['original'])<p class="mt-2 text-xs text-indigo-700">{{ $idn['original'] }}.</p>@endif
            @if ($idn['current'])<p class="mt-2 text-xs text-indigo-700">{{ $idn['current'] }}.</p>@endif
            <x-kitchen.evidence class="mt-2" :ev="$idn['evidence']" :raw="$raw" />
          </div>
        @endforeach
      </div>
    </x-kitchen.section>

    {{-- B. Sales items --}}
    <x-kitchen.section id="items" title="Sales items" :count="$d['line_count']" hint="Quantities, modifiers, instructions and voids as observed.">
      @if ($d['lines_truncated'])<p class="mb-2 text-xs text-amber-700">Showing the first {{ config('kitchen.investigation.max_lines') }} of {{ $d['line_count'] }} lines.</p>@endif
      <div class="-mx-4 overflow-x-auto sm:-mx-5">
        <table class="min-w-full text-sm">
          <thead><tr class="border-b" style="border-color:var(--card-border); color:var(--text-muted)">
            <th class="{{ $th }} pl-4 sm:pl-5">Line</th><th class="{{ $th }}">Item</th><th class="{{ $th }} text-right">Qty</th><th class="{{ $th }} text-right">Void</th><th class="{{ $th }} text-right">Effective</th><th class="{{ $th }}">Created</th><th class="{{ $th }} pr-4 sm:pr-5">Bill</th></tr></thead>
          <tbody>
            @forelse ($d['items'] as $it)
              @foreach (array_merge([$it], $it['children']) as $i => $row)
                @php $s = $row['line']; @endphp
                <tr class="{{ $i === 0 ? 'border-t' : '' }}" style="border-color:var(--card-border)">
                  <td class="{{ $td }} pl-4 font-mono text-xs sm:pl-5" style="color:var(--text-secondary)">{{ $s->quinos_sales_line_id }}</td>
                  <td class="{{ $td }}" style="color:var(--text-primary)">
                    <span class="{{ $i > 0 ? 'pl-4' : 'font-medium' }}">{{ $i > 0 ? '↳ ' : '' }}{{ $s->description }}</span>
                    <span class="ml-1 text-xs" style="color:var(--text-muted)">{{ $row['type'] }}</span>
                    @if ($s->remark)<div class="text-xs" style="color:var(--text-muted)">remark: {{ $s->remark }}</div>@endif
                    @if ($s->ar_remark)@php $rk = $qt->remark($s->ar_remark); @endphp<div class="text-xs" style="color:var(--text-muted)">{{ $rk['text'] }}@if ($rk['withheld'] && $raw) · <a href="{{ route('kitchen.investigation.raw', ['type' => 'sales_line', 'id' => $s->id]) }}" class="underline">raw evidence</a>@endif</div>@endif
                    @if ($s->presence === 'removed')<div class="text-xs text-red-700">removed from Quinos · local copy</div>@endif
                    <x-kitchen.evidence class="mt-1" :ev="$row['evidence']" :raw="$raw" :compact="true" />
                    @if (isset($dpLines[(int) $s->quinos_sales_line_id]))<div class="mt-1">{!! $dpNote() !!}</div>@endif
                  </td>
                  <td class="{{ $td }} text-right tabular-nums" style="color:var(--text-primary)">{{ $q($s->quantity) }}</td>
                  <td class="{{ $td }} text-right tabular-nums {{ $row['void'] ? 'text-red-700' : '' }}" style="{{ $row['void'] ? '' : 'color:var(--text-muted)' }}">{{ (float) $s->void_quantity > 0 ? $q($s->void_quantity) . ' ' . $row['void'] : '—' }}</td>
                  <td class="{{ $td }} text-right tabular-nums" style="color:var(--text-primary)">{{ $q($row['effective']) }}</td>
                  <td class="{{ $td }} whitespace-nowrap text-xs" style="color:var(--text-secondary)">{{ $t($s->source_created_at) }}<div class="text-xs" style="color:var(--text-muted)">{{ $s->terminal ?? '—' }} · emp {{ $s->quinos_employee_id ?? '—' }}</div></td>
                  <td class="{{ $td }} pr-4 font-mono text-xs sm:pr-5" style="color:var(--text-secondary)">{{ $s->quinos_sales_id }}@if ($row['moved'])<div class="text-xs text-indigo-700">from {{ $s->quinos_sales_id_first_seen }}</div>@endif</td>
                </tr>
              @endforeach
            @empty
              <tr><td colspan="7" class="px-5 py-4 text-center text-sm" style="color:var(--text-muted)">No sales lines observed.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </x-kitchen.section>

    {{-- C. Station routing --}}
    <x-kitchen.section id="routing" title="Station routing" :count="count($d['routing'])" hint="Routing at send time from the configuration snapshots in force then; the current configuration is shown separately. Physical paper printing is not observable.">
      @php
        $rchip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
        $resStyle = ['exact' => 'bg-green-50 text-green-700 ring-green-200', 'resolved_by_item_routing' => 'bg-blue-50 text-blue-700 ring-blue-200',
          'ambiguous' => 'bg-amber-50 text-amber-700 ring-amber-200', 'truncated' => 'bg-amber-50 text-amber-700 ring-amber-200',
          'config_mismatch' => 'bg-red-50 text-red-700 ring-red-200', 'unknown' => 'bg-red-50 text-red-700 ring-red-200', 'empty' => 'bg-gray-100 text-gray-600 ring-gray-300'];
        $vis = fn ($n) => \App\Services\Kitchen\Routing\RoutingDiagnostics::visible($n);
      @endphp
      <div class="space-y-3">
        @forelse ($d['routing'] as $r)
          <div class="rounded-xl border p-3" style="border-color:var(--card-border)">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
              <div class="text-sm font-medium" style="color:var(--text-primary)"><span class="font-mono text-xs" style="color:var(--text-muted)">{{ $r['line']->quinos_sales_line_id }}</span> {{ $r['line']->description }}</div>
              <div class="text-xs" style="color:var(--text-muted)">sent {{ $r['line']->source_created_at?->format('d M H:i:s') ?? '—' }} · terminal <span class="font-mono">{{ $vis($r['line']->terminal) }}</span></div>
            </div>
            <div class="mt-2 grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-4">
              <div>
                <div class="text-xs font-medium" style="color:var(--text-muted)">Expected Kitchen Display (at send)</div>
                <div class="text-sm" style="color:var(--text-primary)">{{ $r['send_basis'] === 'snapshot_at_send' ? ($r['expected_kds_ids'] ? $r['expected_kds'] : 'No Kitchen Display route') : 'Unknown at send time' }}</div>
                @if ($r['stations'])
                  <div class="mt-0.5 text-xs" style="color:var(--text-secondary)">Station: @foreach ($r['stations'] as $st){{ $st['code'] }}{{ $st['basis'] === 'current_mapping' ? ' (current mapping, made after the send)' : '' }}@if (! $loop->last), @endif @endforeach</div>
                @elseif ($r['expected_kds_ids'])
                  <div class="mt-0.5 text-xs" style="color:var(--text-muted)">No portal station for this printer.</div>
                @endif
                <x-kitchen.evidence class="mt-1" :ev="$r['expected_evidence']" :raw="$raw" />
              </div>
              <div>
                <div class="text-xs font-medium" style="color:var(--text-muted)">Expected paper ticket (at send)</div>
                <div class="text-sm" style="color:var(--text-primary)">{{ $r['expected_paper'] }}</div>
                @if ($r['paper_route']['checker_printer_id'])<div class="text-xs" style="color:var(--text-muted)">Checker printer #{{ $r['paper_route']['checker_printer_id'] }} prints the order separately.</div>@endif
                <x-kitchen.evidence class="mt-1" :ev="$r['paper_evidence']" />
                {{-- Phase 6E.2: the same "not observable" evidence on every row is one plain line; the finding PAPER_NOT_OBSERVABLE@1 carries its evidence. --}}
                <p class="mt-1 text-xs" style="color:var(--text-secondary)">Paper ticket: not observable.</p>
              </div>
              <div>
                <div class="text-xs font-medium" style="color:var(--text-muted)">Observed kitchen records</div>
                @forelse ($r['observed'] as $o)
                  <div class="text-sm" style="color:var(--text-primary)"><span class="font-mono">"{{ $vis($o['kitchen']->station_raw) }}"</span> · line {{ $o['kitchen']->quinos_kitchen_order_line_id }}</div>
                  @if ($o['resolution'])
                    <div class="mt-0.5 flex flex-wrap items-center gap-1 text-xs" style="color:var(--text-secondary)">
                      <span class="{{ $rchip }} {{ $resStyle[$o['resolution']['status']] ?? $resStyle['empty'] }}">{{ str_replace('_', ' ', $o['resolution']['status']) }}</span>
                      @foreach ($o['resolution']['stations'] as $st)<span>→ {{ $st['code'] }}{{ $st['basis'] === 'current_mapping' ? ' (current mapping)' : '' }}</span>@endforeach
                    </div>
                    <x-kitchen.evidence class="mt-1" :ev="$o['resolution_evidence']" />
                  @endif
                  <x-kitchen.evidence class="mt-1" :ev="$o['evidence']" :raw="$raw" :compact="true" />
                @empty
                  <div class="text-sm" style="color:var(--text-muted)">None linked</div>
                @endforelse
              </div>
              <div>
                <div class="text-xs font-medium" style="color:var(--text-muted)">Current configuration (not historical)</div>
                @if ($r['current'])
                  <div class="text-sm" style="color:var(--text-primary)">Kitchen Display: {{ $r['current']['kds_ids'] ? $r['current']['kds'] : 'none' }}</div>
                  <div class="text-sm" style="color:var(--text-primary)">Paper: {{ $r['current']['paper'] }}</div>
                  <div class="text-xs" style="color:var(--text-muted)">Item routing observed since {{ $r['current']['observed_from'] ? \Illuminate\Support\Carbon::parse($r['current']['observed_from'])->format('d M Y H:i') : '—' }}</div>
                @else
                  <div class="text-sm" style="color:var(--text-muted)">Item not in the configuration snapshots.</div>
                @endif
              </div>
            </div>
            @if ($r['discrepancies'])
              <ul class="mt-2 space-y-1 border-t pt-2" style="border-color:var(--card-border)">
                @foreach ($r['discrepancies'] as $dsc)
                  <li class="flex flex-wrap items-start gap-2 text-xs" style="color:var(--text-secondary)"><x-kitchen.class-badge :class="$dsc['class']" /><span class="min-w-0 flex-1">{{ $dsc['text'] }}</span></li>
                @endforeach
              </ul>
            @endif
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No item lines.</p>
        @endforelse
      </div>
    </x-kitchen.section>

    {{-- D. Kitchen records --}}
    <x-kitchen.section id="kitchen" title="Kitchen records" :count="count($d['kitchen'])" hint="Every observed kitchen order for these bills, linked or not. A kitchen record is not proof that a paper ticket printed.">
      <div class="space-y-3">
        @forelse ($d['kitchen'] as $k)
          @php $o = $k['order']; @endphp
          <div class="rounded-xl border p-3" style="border-color:var(--card-border)">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="text-sm font-medium" style="color:var(--text-primary)">Kitchen order {{ $o->quinos_kitchen_order_id }} <span class="font-normal" style="color:var(--text-muted)">· order no. {{ filled($o->order_no) ? $o->order_no : '—' }} · bill {{ $o->quinos_sales_id_at_send }} · table {{ filled($o->table_name_at_send) ? $o->table_name_at_send : '—' }}</span></div>
              <div class="flex flex-wrap gap-1 text-xs">
                @if ($o->source_bumped)<span class="rounded-full bg-gray-100 px-2 py-0.5 text-gray-700">bumped {{ $t($o->source_bumped_at) }}</span>@endif
                @if ($o->presence === 'removed')<span class="rounded-full bg-red-50 px-2 py-0.5 text-red-700 ring-1 ring-inset ring-red-200">removed from Quinos</span>@endif
                @if ($o->observed_late)<span class="rounded-full bg-amber-50 px-2 py-0.5 text-amber-700">observed late</span>@endif
              </div>
            </div>
            <x-kitchen.evidence class="mt-1" :ev="$k['evidence']" :raw="$raw" />
            <ul class="mt-2 space-y-2">
              @foreach ($k['lines'] as $kl)
                @php $line = $kl['kitchen']; @endphp
                <li class="rounded-lg bg-gray-50 px-3 py-2">
                  <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                    <span style="color:var(--text-primary)"><span class="font-mono text-xs" style="color:var(--text-muted)">{{ $line->quinos_kitchen_order_line_id }}</span> {{ $q($line->quantity_sent) }} × {{ $line->description }}</span>
                    <span class="text-xs" style="color:var(--text-muted)">"{{ $line->station_raw }}" · routing {{ $line->routing_status ?? '—' }} · match {{ $line->match_status ?? '—' }}</span>
                  </div>
                  @if ($line->modifiers_raw)<div class="text-xs" style="color:var(--text-muted)">modifiers: {{ $line->modifiers_raw }}</div>@endif
                  <div class="text-xs" style="color:var(--text-muted)">display {{ $t($line->source_display_at) }} · completed {{ $t($line->source_completed_at) }}</div>
                  @foreach ($kl['links'] as $lk)
                    <div class="mt-0.5 text-xs" style="color:var(--text-secondary)">↔ sales line {{ $lk['sales']?->quinos_sales_line_id ?? 'snapshot #' . $lk['link']->sales_line_snapshot_id }}@if ($lk['sales'] && (int) $lk['sales']->quinos_sales_id !== (int) $o->quinos_sales_id_at_send) <span class="font-medium" style="color:var(--text-primary)">(now on bill {{ $lk['sales']->quinos_sales_id }})</span>@endif · {{ $lk['link']->link_kind }} · pass {{ $lk['link']->pass }} · {{ $lk['link']->confidence }}{{ $lk['link']->interchangeable ? ' · interchangeable' : '' }}{{ $lk['link']->quantity_matches ? '' : ' · quantity differs' }} · {{ $lk['link']->state }}{{ $lk['link']->time_delta_seconds !== null ? ' · Δ ' . $lk['link']->time_delta_seconds . ' s' : '' }}</div>
                  @endforeach
                  @if ($line->match_status === 'ambiguous')<div class="mt-0.5 text-xs text-amber-700">Candidates: {{ implode(', ', (array) $line->match_candidates) }}</div>@endif
                  <x-kitchen.evidence class="mt-1" :ev="$kl['evidence']" :raw="$raw" :compact="true" />
                  @if (! empty($kl['service']))
                    @php $sv = $kl['service']; $sl = $sv['line']; @endphp
                    <div class="mt-1 rounded-md border px-2 py-1 text-xs" style="border-color:var(--card-border); color:var(--text-secondary)">
                      <span class="font-medium" style="color:var(--text-primary)">Collection and service:</span>
                      @if ($sl)
                        {{ \App\Services\Kitchen\Service\ServicePolicy::LABELS[$sl->service_mode] ?? $sl->service_mode }} ({{ str_replace('_', ' ', $sl->service_basis) }}, workflow v{{ $sl->workflow_version }})
                        · collected {{ $q($sl->qty_collected) }} · served {{ $q($sl->qty_served + $sl->qty_direct) }}{{ $sl->qty_direct > 0 ? ' (' . $q($sl->qty_direct) . ' directly)' : '' }}
                        @if ($sl->qty_returned > 0) · returned {{ $q($sl->qty_returned) }} (fit again {{ $q($sl->qty_released) }}, withdrawn {{ $q($sl->qty_withdrawn) }})@endif
                        @if ($sl->needs_review) · <span class="text-amber-700">supervisor review: {{ $sl->review_reason }}</span>@endif
                      @else
                        no collection or service recorded
                      @endif
                      <div class="mt-0.5 flex flex-wrap gap-x-3">
                        @foreach ($sv['durations'] as $label => $dur)
                          <span>{{ $label }}: <span class="tabular-nums" style="color:var(--text-primary)">{{ $dur['seconds'] === null ? $dur['note'] : (intdiv($dur['seconds'], 60) . ' min ' . str_pad((string) ($dur['seconds'] % 60), 2, '0', STR_PAD_LEFT) . ' s') }}</span>@if ($dur['seconds'] !== null && $dur['note']) <span style="color:var(--text-muted)">({{ $dur['note'] }})</span>@endif</span>
                        @endforeach
                      </div>
                      @foreach ($sv['events'] as $se)
                        <div class="pl-3" style="color:var(--text-muted)">{{ $t($se->created_at) }} · {{ \App\Models\Kitchen\ServiceEvent::LABELS[$se->event] ?? $se->event }}{{ $se->quantity !== null ? ' ' . $q($se->quantity) : '' }} · {{ $se->handler?->name ?? 'staff #' . $se->handler_staff_id }} ({{ \App\Models\Kitchen\ServiceEvent::BASIS_LABELS[$se->handler_basis] ?? $se->handler_basis }}){{ $se->actor && (int) $se->actor_staff_id !== (int) $se->handler_staff_id ? ' · recorded by ' . $se->actor->name : '' }} · table {{ $se->table_at_action ?? '—' }}{{ $se->table_at_send && $se->table_at_send !== $se->table_at_action ? ' (at send ' . $se->table_at_send . ')' : '' }}{{ $se->reason ? ' · reason: ' . $se->reason : '' }} · request {{ \Illuminate\Support\Str::limit((string) $se->request_id, 14, '…') }}</div>
                      @endforeach
                    </div>
                  @endif
                  @foreach ($kl['monitor'] ?? [] as $mw)
                    @php $w = $mw['work']; @endphp
                    <div class="mt-1 rounded-md border px-2 py-1 text-xs" style="border-color:var(--card-border); color:var(--text-secondary)">
                      <span class="font-medium" style="color:var(--text-primary)">Monitor:</span>
                      {{ $w->station ? $w->station->code . ' · ' . $w->station->name : ($w->assignment === 'ignored' ? 'ignored printer role' : 'not assigned to a station') }}
                      · display eligible {{ $t($w->eligible_at) }} ({{ str_replace('_', ' ', $w->timing_basis) }}{{ $w->prep_delay_seconds ? ', +' . $w->prep_delay_seconds . ' s preparation time' : '' }})
                      @if ($w->routing_note) · <span class="text-amber-700">{{ $w->routing_note }}</span>@endif
                      · @if ($w->status !== 'pending')<span class="font-medium text-green-700">acknowledged {{ $t($w->acknowledged_at) }} by {{ $w->acknowledger?->name ?? 'staff #' . $w->acknowledged_by }}</span>@else <span>not acknowledged</span>@endif
                      @if (in_array($w->status, ['preparing', 'ready'], true)) · <span class="font-medium" style="color:var(--text-primary)">{{ $w->status }}: {{ \App\Services\Kitchen\Monitor\Quantity::show($w->qty_ready) }} ready of {{ \App\Services\Kitchen\Monitor\Quantity::show($w->qty_started) }} started</span>
                        · started {{ $t($w->prep_started_at) }}@if ($w->ready_at) · ready {{ $t($w->ready_at) }}@endif @endif
                      @if ($w->cancel_notice) · <span class="text-red-700">cancellation {{ $w->cancel_notice === 'acknowledged' ? 'confirmed ' . $t($w->cancel_ack_at) : ($w->cancel_notice === 'required' ? 'NOT confirmed' : 'before work began') }}</span>@endif
                      @if ($w->needs_review) · <span class="text-amber-700">pending supervisor review: {{ $w->review_reason }}</span>@endif
                      @foreach ($mw['events'] as $we)
                        <div class="pl-3" style="color:var(--text-muted)">{{ $t($we->created_at) }} · {{ str_replace('_', ' ', $we->event) }}{{ $we->quantity !== null ? ' ' . \App\Services\Kitchen\Monitor\Quantity::show($we->quantity) : '' }}{{ ($we->from_status ?? null) && ($we->to_status ?? null) && $we->from_status !== $we->to_status ? ' · ' . $we->from_status . ' → ' . $we->to_status : '' }} · {{ ($we->actor_type ?? 'staff') === 'system' ? 'observed from Quinos' : ($we->actor?->name ?? 'staff #' . $we->actor_id) }}{{ $we->reason ? ' · reason: ' . $we->reason : '' }} · request {{ \Illuminate\Support\Str::limit((string) $we->request_id, 14, '…') }}{{ ($we->details['via'] ?? null) ? ' · via ' . $we->details['via'] : '' }}</div>
                      @endforeach
                      <x-kitchen.evidence class="mt-0.5" :ev="$mw['evidence']" :raw="$raw" :compact="true" />
                    </div>
                  @endforeach
                </li>
              @endforeach
            </ul>
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No kitchen records observed for these bills.</p>
        @endforelse
      </div>
    </x-kitchen.section>

    {{-- E. Print activity --}}
    <x-kitchen.section id="prints" title="Print activity" :count="count($d['prints'])" hint="Print and reprint requests recorded by Quinos. The physical result is not observable.">
      @forelse ($d['prints'] as $p)
        <div class="border-b py-2 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
          <div class="text-sm" style="color:var(--text-primary)">{{ $p['label'] }} <span class="text-xs" style="color:var(--text-muted)">{{ $qt->activityText($p['event']->description_raw, $p['event']->event_type) }}</span></div>
          <x-kitchen.evidence class="mt-1" :ev="$p['evidence']" :raw="$raw" />
        </div>
      @empty
        <p class="text-sm" style="color:var(--text-muted)">No print or reprint requests recorded for these bills.</p>
      @endforelse
    </x-kitchen.section>

    {{-- E2. Recovery (Phase 5): separate from acknowledgement, preparation, printing and incident resolution. --}}
    @if ($recovery !== null)
      <x-kitchen.section id="recovery" title="Recovery" :count="$recovery['attempts']->count()" hint="Recovery requests for these sends. A recovery status never says that paper came out, that food was made, or that an exception is resolved.">
        @if ($can['recovery'])
          <div class="mb-3 flex flex-wrap gap-1.5">
            @foreach ($recovery['sends'] as $s)
              <a href="{{ route('kitchen.recovery.show', [$s['order']->id, $s['station_key']]) }}" class="rounded-full border px-3 py-1 text-xs hover:bg-gray-50" style="border-color:var(--card-border)">
                Recover: KO {{ $s['order']->quinos_kitchen_order_id }}{{ $s['order']->order_no ? ' #' . $s['order']->order_no : '' }} · {{ $s['station'] }}{{ $s['case'] ? ' · ' . $s['case']->reference : '' }}</a>
            @endforeach
          </div>
        @endif
        @forelse ($recovery['attempts'] as $x)
          <div class="flex flex-wrap items-start justify-between gap-2 border-b py-2 first:pt-0 last:border-b-0 text-sm" style="border-color:var(--card-border)">
            <div>
              @if ($can['recovery'])<a class="font-mono underline" href="{{ route('kitchen.recovery.attempt', $x->id) }}">{{ $x->reference }}</a>@else<span class="font-mono">{{ $x->reference }}</span>@endif
              <span class="text-xs" style="color:var(--text-muted)">{{ \App\Services\Kitchen\Recovery\RecoveryService::METHODS[$x->method] ?? $x->method }}{{ $x->is_repeat ? ' · repeat' : '' }}</span>
              <div class="text-xs" style="color:var(--text-muted)">KO {{ $recovery['cases'][$x->case_id]?->quinos_kitchen_order_id }} · requested by {{ $x->requester?->name }} {{ $t($x->requested_at) }}{{ $x->authoriser ? ' · authorised by ' . $x->authoriser->name : '' }}{{ $x->receipt_reported_at ? ' · physical receipt reported (staff statement)' : '' }}</div>
            </div>
            @include('kitchen.recovery._status', ['status' => $x->status])
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No recovery requested for these bills.</p>
        @endforelse
      </x-kitchen.section>
    @endif

    {{-- F. Bill movements --}}
    <x-kitchen.section id="movements" title="Bill movements" :count="count($d['movements'])" hint="Transfers, merges, splits and table changes. Movements Quinos did not record are marked Uncertain.">
      @forelse ($d['movements'] as $m)
        <div class="border-b py-2 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
          <div class="text-sm" style="color:var(--text-primary)"><span class="font-medium">{{ $m['kind'] }}</span>:
            {{ $m['from'] ? 'bill ' . $m['from'] : '' }}{{ $m['from_table'] ? ' (table ' . $m['from_table'] . ')' : '' }} → {{ $m['to'] ? 'bill ' . $m['to'] : '' }}{{ $m['to_table'] ? ' (table ' . $m['to_table'] . ')' : '' }}
            @if ($m['line'])<span class="text-xs" style="color:var(--text-muted)">· line {{ $m['line']->quinos_sales_line_id }} {{ $m['line']->description }}</span>@endif
          </div>
          @if ($m['description'] ?? null)<div class="text-xs" style="color:var(--text-muted)">{{ $m['description'] }}</div>@endif
          <x-kitchen.evidence class="mt-1" :ev="$m['evidence']" :raw="$raw" />
        </div>
      @empty
        <p class="text-sm" style="color:var(--text-muted)">No movements recorded.</p>
      @endforelse
    </x-kitchen.section>

    {{-- G. Cancellation history --}}
    <x-kitchen.section id="cancellations" title="Cancellation history" :count="count($d['cancellations'])" hint="Partial and full voids, void lines and void checks.">
      @forelse ($d['cancellations'] as $c)
        <div class="border-b py-2 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
          <div class="text-sm" style="color:var(--text-primary)"><span class="font-medium">{{ $c['kind'] }}</span>
            @if ($c['line']) · line {{ $c['line']->quinos_sales_line_id }} {{ $c['line']->description }}@endif
            @if ($c['quantity'] !== null) · {{ $q($c['quantity']) }}@endif
            @if ($c['reason'])<span class="text-xs" style="color:var(--text-muted)"> · {{ $c['reason'] }}</span>@endif
          </div>
          <x-kitchen.evidence class="mt-1" :ev="$c['evidence']" :raw="$raw" />
        </div>
      @empty
        <p class="text-sm" style="color:var(--text-muted)">No cancellations recorded.</p>
      @endforelse
    </x-kitchen.section>

    {{-- H. Evidence timeline --}}
    <x-kitchen.section id="timeline" title="Evidence timeline" :count="$d['timeline']->total()" hint="Ordered by source time (corrected by a known terminal clock offset), or by observation time where Quinos records no time.">
      <ol class="space-y-2.5">
        @foreach ($d['timeline'] as $e)
          <li class="flex gap-3">
            <div class="w-28 shrink-0 text-right text-xs tabular-nums" style="color:var(--text-muted)">
              {{ $e['est']->format('d M H:i:s') }}
              <div>{{ $e['time_kind'] === 'source' ? ($e['corrected'] ? 'est. (clock corrected)' : 'source time') : 'observed at/before' }}</div>
            </div>
            <div class="min-w-0 flex-1 border-l pl-3" style="border-color:var(--card-border)">
              <div class="text-sm" style="color:var(--text-primary)">{{ $e['label'] }}</div>
              <div class="flex flex-wrap gap-x-2 text-xs" style="color:var(--text-muted)">
                @if ($e['terminal'])<span>{{ $e['terminal'] }}</span>@endif
                @if ($e['corrected'])<span>recorded {{ $e['at']->format('H:i:s') }}</span>@endif
                @if ($e['order_uncertain'])<span class="text-amber-700">order against the neighbouring event is uncertain (different terminal clocks)</span>@endif
              </div>
              <x-kitchen.evidence class="mt-0.5" :ev="$e['evidence']" :raw="$raw" :compact="true" />
            </div>
          </li>
        @endforeach
      </ol>
      @if ($d['timeline']->hasPages())<div class="mt-3">{{ $d['timeline']->fragment('timeline')->links() }}</div>@endif
    </x-kitchen.section>

    {{-- I. Findings --}}
    <x-kitchen.section id="findings" title="Investigation findings" :count="count($d['findings'])" hint="Each with its evidence class, source and observation time. Inferred and Uncertain findings name their rule.">
      <div class="mb-3 flex flex-wrap gap-1.5">
        @foreach (Cat::EVIDENCE_CLASSES as $k => [$label, $help])<span class="inline-flex items-center gap-1 text-xs" style="color:var(--text-muted)"><x-kitchen.class-badge :class="$k" /> {{ $help }}</span>@endforeach
      </div>
      @foreach ($d['findings'] as $fi)
        <div class="border-b py-2 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
          <p class="text-sm" style="color:var(--text-primary)">{{ $fi['summary'] }}</p>
          <x-kitchen.evidence class="mt-1" :ev="$fi" />
          @php $fl = $fi['line_id'] ?? null; @endphp
          @if ($fl !== null && in_array($fi['kind'] ?? '', ['expected_missing', 'probable_missing'], true) && isset($dpLines[(int) ($summary['snapshot_lines'][$fl] ?? 0)]))<div class="mt-1">{!! $dpNote() !!}</div>@endif
        </div>
      @endforeach
    </x-kitchen.section>

    {{-- J. Related exceptions and incidents --}}
    <x-kitchen.section id="incidents" title="Exceptions and incidents" :count="count($d['exceptions'])" hint="Staff reports are statements; system exceptions come from the integrity checks.">
      @forelse ($d['exceptions'] as $row)
        @php $e = $row['exception']; @endphp
        <div class="flex flex-col gap-1 border-b py-2 first:pt-0 last:border-b-0 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
          <div class="min-w-0">
            @if ($can['exceptions'])
              <a href="{{ route('kitchen.exceptions.show', $e->id) }}" class="font-mono text-xs font-semibold text-green-700 hover:underline">{{ $e->reference }}</a>
            @else
              <span class="font-mono text-xs font-semibold" style="color:var(--text-secondary)">{{ $e->reference }}</span>
            @endif
            <span class="text-sm" style="color:var(--text-primary)">{{ $e->title }}</span>
            <div class="text-xs" style="color:var(--text-muted)">{{ $row['incident'] ? 'Staff report by ' . ($e->reporter->name ?? '—') : (Cat::ORIGINS[$e->origin] ?? $e->origin) }}
              · {{ $e->notes_count }} note(s){{ $e->assignee ? ' · → ' . $e->assignee->name : '' }}{{ $e->decided_at ? ' · decided by ' . ($e->decider->name ?? '—') . ' ' . $t($e->decided_at) : '' }}{{ $e->resolution_code ? ' · ' . (Cat::RESOLUTION_REASONS[$e->resolution_code] ?? $e->resolution_code) : '' }}</div>
            @php $dpKids = $e->code === 'BILL_INCIDENT' ? ($summary['direct_payment_parents'][$e->id] ?? 0) : 0; @endphp
            @if (isset($dpEx[$e->id]) || $dpKids > 0)<div class="mt-1 flex flex-wrap items-center gap-2">{!! $dpNote() !!}@if ($dpKids > 0)<span class="text-xs" style="color:var(--text-secondary)">{{ $dpKids }} grouped finding(s) match; they stay open</span>@endif</div>@endif
          </div>
          <div class="flex shrink-0 gap-1.5"><x-kitchen.severity :severity="$e->severity" /><x-kitchen.status :status="$e->status" /></div>
        </div>
      @empty
        <p class="text-sm" style="color:var(--text-muted)">No exceptions or incidents for these bills.</p>
      @endforelse
    </x-kitchen.section>

    {{-- K. Staff observations (Phase 6E.4B.1): statements, listed apart from the evidence above --}}
    @if ($staffObs !== null)
      @include('kitchen.exceptions._staff-observations', ['obs' => $staffObs, 'action' => route('kitchen.investigation.observe', $salesId), 'fmt' => fn ($v) => $v ? Carbon::parse($v)->format('d M Y, H:i:s') : 'time unknown',
        'recoveryHref' => $recovery !== null ? '#recovery' : null])
    @endif
  @endif
</div>
@endsection
