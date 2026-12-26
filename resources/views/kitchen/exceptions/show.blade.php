@extends('layouts.app')

@php
  use App\Services\Kitchen\Exceptions\ExceptionCatalogue as Cat;
  use Illuminate\Support\Carbon;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $btn = 'inline-flex items-center justify-center gap-1.5 rounded-xl border bg-white px-3 py-1.5 text-sm font-medium transition hover:bg-gray-50 active:scale-95';
  $btnStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $primary = 'inline-flex items-center justify-center gap-1.5 rounded-xl bg-green-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $fmt = fn ($t) => $t ? Carbon::parse($t)->format('d M Y, H:i:s') : '—';
  $evOf = fn ($f) => ['class' => $f->evidence_class, 'source' => trim(($f->source_table ?? $f->source_kind) . ($f->source_id ? ' #' . $f->source_id : '')),
    'source_at' => $f->source_at, 'observed_at' => $f->observed_at, 'rule' => $f->rule_code ? $f->rule_code . '@' . $f->rule_version : null, 'note' => null, 'raw' => null];
  $allowed = collect(Cat::TRANSITIONS)->filter(fn ($t) => in_array($ex->status, $t[0], true));
  $closed = in_array($ex->status, Cat::CLOSED, true);
  $returnTo = $ex->isIncident() ? route('kitchen.incidents') : route('kitchen.exceptions');
@endphp

@section('content')
<div class="space-y-5">
  @if (session('kitchen_conflict'))
    <div role="alert" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800"><span class="font-semibold">Not saved.</span> {{ session('kitchen_conflict') }}</div>
  @endif

  <x-kitchen.page-head :title="$ex->reference" :icon="$ex->isIncident() ? 'clipboard' : 'alert'" :back="$returnTo" :back-label="$ex->isIncident() ? 'Incident Reports' : 'Exception Centre'">
    @if ($ex->quinos_sales_id && $can['investigate'])
      <a href="{{ route('kitchen.investigation.show', $ex->quinos_sales_id) }}" class="{{ $btn }}" style="{{ $btnStyle }}">Investigate bill {{ $ex->quinos_sales_id }} →</a>
    @endif
  </x-kitchen.page-head>

  <div class="-mt-2 space-y-2">
    <p class="text-base font-medium" style="color:var(--text-primary)">{{ $ex->title }}</p>
    <div class="flex flex-wrap items-center gap-1.5">
      <x-kitchen.severity :severity="$ex->severity" /><x-kitchen.status :status="$ex->status" /><x-kitchen.provisional :code="$ex->code" :status="$ex->status" />
      <span class="rounded-full bg-gray-100 px-2 py-0.5 font-mono text-[11px] text-gray-600">{{ $ex->code }}</span>
      <span class="text-xs" style="color:var(--text-muted)">{{ Cat::ORIGINS[$ex->origin] ?? $ex->origin }}</span>
    </div>
    @if (Cat::explanation($ex->code))<p class="text-xs" style="color:var(--text-muted)">{{ Cat::explanation($ex->code) }}</p>@endif
  </div>

  @if ($ex->recurred_at && ! $ex->recurrence_reviewed)
    <div class="flex flex-col gap-2 rounded-xl border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-700 sm:flex-row sm:items-center sm:justify-between">
      <span><span class="font-semibold">Recurred {{ $fmt($ex->recurred_at) }}</span> ({{ $ex->recurrence_count }}×). It was not reopened automatically; a supervisor decides.</span>
      @if ($can['decide'])
        <form method="POST" action="{{ route('kitchen.exceptions.recurrence', $ex->id) }}">@csrf<input type="hidden" name="version" value="{{ $ex->version }}">
          <button class="{{ $btn }}" style="{{ $btnStyle }}">Keep {{ Cat::STATUSES[$ex->status] }}, mark reviewed</button></form>
      @endif
    </div>
  @endif
  @if ($ex->condition_cleared_at && ! $closed)
    <div class="rounded-xl border border-teal-200 bg-teal-50 px-4 py-2.5 text-sm text-teal-700">The condition stopped holding {{ $fmt($ex->condition_cleared_at) }}. The status is kept because the exception is being worked.</div>
  @endif
  @if ($ex->status === 'auto_cleared')
    <div class="rounded-xl border border-teal-200 bg-teal-50 px-4 py-2.5 text-sm text-teal-700">Auto-cleared {{ $fmt($ex->auto_cleared_at) }}: the condition stopped holding before anyone acted. The delay stays visible in the history below.</div>
  @endif
  @if ($ex->parent)
    <div class="rounded-xl border border-blue-200 bg-blue-50 px-4 py-2.5 text-sm text-blue-700">Grouped under <a href="{{ route('kitchen.exceptions.show', $ex->parent->id) }}" class="font-semibold underline">{{ $ex->parent->reference }}</a> ({{ $ex->parent->title }}). A decision on the group does not change this exception.</div>
  @endif

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
    <div class="space-y-5 lg:col-span-2">

      {{-- Phase 6E.4B.1 (Part A): four separate facts. A closure changes only the last one. --}}
      <x-kitchen.section id="outcome" title="Investigation outcome" hint="Each fact has its own source. Closing an investigation never changes the technical finding.">
        <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
          @foreach ($outcomeFacts as $fact)
            <div>
              <dt class="text-xs" style="color:var(--text-muted)">{{ $fact['label'] }}</dt>
              <dd class="font-medium {{ $fact['tone'] === 'attention' ? 'text-amber-800' : '' }}" @if ($fact['tone'] !== 'attention') style="color:var(--text-primary)" @endif>{{ $fact['value'] }}</dd>
              <dd class="text-xs" style="color:var(--text-secondary)">{{ $fact['detail'] }}</dd>
            </div>
          @endforeach
        </dl>
      </x-kitchen.section>

      @if ($ex->isIncident())
        <x-kitchen.section title="Staff statement" hint="What the reporter said. It is the person's statement, not verified evidence.">
          <dl class="grid grid-cols-1 gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2">
            @foreach ([['Reported by', ($ex->reporter->name ?? '—') . ' · ' . $fmt($ex->reported_at)], ['Category', Cat::INCIDENT_CATEGORIES[$ex->incident_category] ?? $ex->incident_category],
              ['Incident time (estimate)', $fmt($ex->incident_from) . ' – ' . ($ex->incident_to ? $ex->incident_to->format('H:i') : '')], ['Bill / table', trim(($ex->incident_bill_ref ? 'bill ' . $ex->incident_bill_ref : '') . ' ' . ($ex->incident_table_ref ? 'table ' . $ex->incident_table_ref : '')) ?: '—'],
              ['Item', $ex->incident_item_ref ?? '—'], ['Station', $ex->station ?? '—']] as [$k, $v])
              <div><dt class="text-xs" style="color:var(--text-muted)">{{ $k }}</dt><dd style="color:var(--text-primary)">{{ $v }}</dd></div>
            @endforeach
          </dl>
          @foreach ($statements->where('finding_code', 'STAFF_STATEMENT') as $st)
            <blockquote class="mt-3 whitespace-pre-line rounded-xl border-l-4 border-green-500 bg-gray-50 px-4 py-3 text-sm" style="color:var(--text-primary)">{{ $st->summary }}</blockquote>
          @endforeach
        </x-kitchen.section>
      @endif

      <x-kitchen.section title="Technical findings" :count="$findings->count()" hint="Each finding names its evidence class, source and observation time.">
        @forelse ($findings as $fi)
          <div class="border-b py-2.5 first:pt-0 last:border-b-0 last:pb-0" style="border-color:var(--card-border)">
            <p class="text-sm" style="color:var(--text-primary)">{{ $fi->summary }}</p>
            <x-kitchen.evidence class="mt-1" :ev="$evOf($fi)" />
            @if ($fi->suggested_steps && $fi->suggested_steps !== $steps)
              <ul class="mt-1 space-y-0.5 text-xs" style="color:var(--text-secondary)">@foreach ($fi->suggested_steps as $step)<li>→ {{ $step }}</li>@endforeach</ul>
            @endif
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">{{ $ex->isIncident() ? 'No technical findings: a staff report is not evidence by itself. Accept suggested records below, or investigate the bill.' : 'No findings recorded.' }}</p>
        @endforelse
        @if ($superseded)<p class="mt-2 text-xs" style="color:var(--text-muted)">{{ $superseded }} earlier finding(s) superseded by newer observations are kept in the record.</p>@endif
      </x-kitchen.section>

      @if ($ex->quinos_sales_id || ($staffObs['rows'] ?? collect())->isNotEmpty())
        @include('kitchen.exceptions._staff-observations', ['obs' => $staffObs, 'action' => route('kitchen.exceptions.observe', $ex->id), 'fmt' => $fmt,
          'recoveryHref' => $recovery !== null && ($recovery['attempts']->isNotEmpty() || $recovery['sends']->isNotEmpty()) ? '#recovery' : null])
      @endif

      @if ($recovery !== null && ($recovery['attempts']->isNotEmpty() || $recovery['sends']->isNotEmpty()))
        <x-kitchen.section id="recovery" title="Recovery" :count="$recovery['attempts']->count()" hint="Recovery status is separate from this exception. Authorising or printing a recovery never resolves it; a supervisor resolves it with a reason.">
          @foreach ($recovery['attempts'] as $x)
            <div class="flex flex-wrap items-center justify-between gap-2 border-b py-1.5 text-sm last:border-b-0" style="border-color:var(--card-border)">
              <span><a class="font-mono underline" href="{{ route('kitchen.recovery.attempt', $x->id) }}">{{ $x->reference }}</a> <span class="text-xs" style="color:var(--text-muted)">{{ $x->recoveryCase?->station?->code }} · {{ \App\Services\Kitchen\Recovery\RecoveryService::METHODS[$x->method] ?? $x->method }}</span></span>
              @include('kitchen.recovery._status', ['status' => $x->status])
            </div>
          @endforeach
          @if ($recovery['sends']->isNotEmpty())
            <div class="mt-2 flex flex-wrap gap-1.5">
              @foreach ($recovery['sends'] as $s)
                <a class="rounded-full border px-3 py-1 text-xs hover:bg-gray-50" style="border-color:var(--card-border)" href="{{ route('kitchen.recovery.show', [$s['order']->id, $s['station_key'], 'exception' => $ex->id]) }}">Start a recovery: KO {{ $s['order']->quinos_kitchen_order_id }} · {{ $s['station'] }}</a>
              @endforeach
            </div>
          @endif
        </x-kitchen.section>
      @endif

      @if ($steps)
        <x-kitchen.section title="Suggested investigation steps" hint="Suggestions only; nothing is done automatically.">
          <ol class="list-decimal space-y-1 pl-5 text-sm" style="color:var(--text-primary)">@foreach ($steps as $step)<li>{{ $step }}</li>@endforeach</ol>
          @php $cause = $ex->details['cause'] ?? null; $count = $ex->details['item_count'] ?? null; @endphp
          @if ($can['stations'] && ($count || isset($cause['printers']) || isset($cause['category'])))
            <div class="mt-3 flex flex-wrap gap-2 text-xs">
              @if (isset($cause['category']))<a href="{{ route('kitchen.routing', ['category' => $cause['category'] ?: null]) }}" class="font-medium text-green-700 hover:underline">Routing diagnostics for category {{ $cause['category'] ?: '(none)' }}</a>@endif
              @foreach ((array) ($cause['printers'] ?? []) as $pid)<a href="{{ route('kitchen.printers.show', $pid) }}" class="font-medium text-green-700 hover:underline">Printer #{{ $pid }}</a>
                <a href="{{ route('kitchen.routing', ['printer' => $pid]) }}" class="font-medium text-green-700 hover:underline">Items on printer #{{ $pid }}</a>@endforeach
              @if (isset($cause['station']))<a href="{{ route('kitchen.stations.show', $cause['station']) }}" class="font-medium text-green-700 hover:underline">Station</a>@endif
            </div>
          @endif
          @if (($ex->details['cause_key'] ?? null) && $ex->code !== 'ROUTING_CAUSE')
            <p class="mt-2 text-xs" style="color:var(--text-muted)">Probable cause: {{ \App\Services\Kitchen\Exceptions\ExceptionRecorder::causeLabel($ex->details['cause_key']) }}.</p>
          @endif
        </x-kitchen.section>
      @endif

      @if ($ex->isIncident())
        <x-kitchen.section title="Suggested records" :count="$suggestions->where('state', 'suggested')->count() . ' pending'" hint="Found in local snapshots around the incident. Nothing is attached until a person accepts it.">
          @forelse ($suggestions as $sg)
            <div class="flex flex-col gap-2 border-b py-2.5 first:pt-0 last:border-b-0 last:pb-0 sm:flex-row sm:items-start sm:justify-between" style="border-color:var(--card-border)">
              <div class="min-w-0">
                <div class="text-sm" style="color:var(--text-primary)">{{ $sg->label }}</div>
                <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs" style="color:var(--text-muted)"><x-kitchen.class-badge :class="$sg->evidence_class" /> {{ $sg->reason }}</div>
                @if ($sg->state !== 'suggested')<div class="mt-0.5 text-xs" style="color:var(--text-muted)">{{ ucfirst($sg->state) }} by {{ $sg->decider->name ?? '—' }} · {{ $fmt($sg->decided_at) }}</div>@endif
              </div>
              @if ($sg->state === 'suggested' && $can['work'])
                <form method="POST" action="{{ route('kitchen.exceptions.suggestion', [$ex->id, $sg->id]) }}" class="flex shrink-0 gap-1.5">@csrf
                  <button name="decision" value="accept" class="{{ $btn }}" style="{{ $btnStyle }}">Link</button>
                  <button name="decision" value="reject" class="{{ $btn }}" style="{{ $btnStyle }}">Not related</button>
                </form>
              @elseif ($sg->state !== 'suggested')
                <span class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $sg->state === 'accepted' ? 'bg-green-50 text-green-700 ring-green-200' : 'bg-gray-100 text-gray-600 ring-gray-300' }}">{{ $sg->state === 'accepted' ? 'Linked' : 'Not related' }}</span>
              @endif
            </div>
          @empty
            <p class="text-sm" style="color:var(--text-muted)">No matching records were found in the local snapshots.</p>
          @endforelse
          @if ($statements->where('finding_code', 'STAFF_LINK')->isNotEmpty())
            <div class="mt-3 border-t pt-2 text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
              Links recorded by staff (their decision, not verified evidence):
              @foreach ($statements->where('finding_code', 'STAFF_LINK') as $st)<div style="color:var(--text-secondary)">· {{ $st->summary }} ({{ $fmt($st->observed_at) }})</div>@endforeach
            </div>
          @endif
        </x-kitchen.section>
      @endif

      @if ($linkChoices)
        <x-kitchen.section title="Kitchen match decision" hint="Kitchen line {{ $linkChoices['kitchen']->quinos_kitchen_order_line_id }}: {{ $linkChoices['kitchen']->description }}">
          <div class="-mx-4 overflow-x-auto sm:-mx-5">
            <table class="min-w-full text-sm">
              <thead><tr class="border-b text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
                <th class="px-4 py-2 text-left sm:px-5">Sales line</th><th class="px-3 py-2 text-left">Bill</th><th class="px-3 py-2 text-right">Δ time</th><th class="px-3 py-2 text-left">Current link</th><th class="px-4 py-2 text-right sm:px-5">Decision</th></tr></thead>
              <tbody>
                @foreach ($linkChoices['rows'] as $row)
                  <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
                    <td class="px-4 py-2 sm:px-5" style="color:var(--text-primary)">{{ $row['sales']->quinos_sales_line_id }} · {{ \App\Http\Controllers\Kitchen\ExceptionController::qty($row['sales']->quantity) }} × {{ $row['sales']->description }}</td>
                    <td class="px-3 py-2 font-mono text-xs" style="color:var(--text-secondary)">{{ $row['sales']->quinos_sales_id }}</td>
                    <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $row['delta'] === null ? '—' : $row['delta'] . ' s' }}</td>
                    <td class="px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ $row['link'] ? $row['link']->state . ' · pass ' . $row['link']->pass . ' · ' . $row['link']->confidence : 'candidate' }}</td>
                    <td class="px-4 py-2 text-right sm:px-5">
                      @if ($can['decide'] && ! $closed)
                        <form method="POST" action="{{ route('kitchen.exceptions.link', $ex->id) }}" class="inline-flex gap-1.5">@csrf
                          <input type="hidden" name="version" value="{{ $ex->version }}"><input type="hidden" name="source_line_id" value="{{ $linkChoices['kitchen']->id }}"><input type="hidden" name="sales_line_snapshot_id" value="{{ $row['sales']->id }}">
                          <button name="decision" value="confirmed" class="{{ $btn }}" style="{{ $btnStyle }}">Confirm</button>
                          @if ($row['link'])<button name="decision" value="rejected" class="{{ $btn }}" style="{{ $btnStyle }}">Reject</button>@endif
                        </form>
                      @else<span class="text-xs" style="color:var(--text-muted)">supervisor</span>@endif
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          <p class="mt-2 text-xs" style="color:var(--text-muted)">A decision is kept by the matcher and the bill is matched again from the local snapshots. It says nothing about paper tickets.</p>
        </x-kitchen.section>
      @endif

      @if (! empty($directPayment))
        {{-- Phase 6D reliability: accepted direct-payment practice (annotation; the finding stays open) --}}
        <x-kitchen.section title="{{ $directPayment['label'] }}" hint="{{ \App\Services\Kitchen\Exceptions\DirectPaymentPattern::HINT }}">
          <p class="text-sm" style="color:var(--text-primary)">{{ $directPayment['summary'] }}</p>
          @if ($directPayment['of'] > 1)<p class="mt-1 text-xs" style="color:var(--text-muted)">{{ $directPayment['findings'] }} of {{ $directPayment['of'] }} grouped findings match.</p>@endif
          <p class="mt-1 text-xs" style="color:var(--text-muted)">Evidence class: inferred. Nothing is resolved, excluded or re-coded by it.</p>
        </x-kitchen.section>
      @endif

      @php($xd = (array) ($ex->details ?? []))
      @if ($ex->code === 'BILL_INCIDENT' && ! empty($xd['lines']))
        {{-- Phase 6D reliability (P6): one bill incident, its items, the modifiers that follow them and the save batches --}}
        <x-kitchen.section title="Items in this incident" :count="(int) ($xd['items'] ?? 0)" hint="Times as stamped by the terminal; corrected only where its clock offset was measured.">
          <div class="-mx-4 overflow-x-auto sm:-mx-5">
            <table class="min-w-full text-sm">
              <thead><tr class="border-b text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
                <th class="px-4 py-2 text-left sm:px-5">Item</th><th class="px-3 py-2 text-right">Lines</th><th class="px-3 py-2 text-left">Finding</th><th class="px-3 py-2 text-left">Terminal</th><th class="px-3 py-2 text-left">Saved (terminal clock)</th><th class="px-4 py-2 text-left sm:px-5">Corrected</th></tr></thead>
              <tbody>
                @foreach ($xd['lines'] as $li)
                  <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
                    <td class="px-4 py-2 sm:px-5" style="color:var(--text-primary)"><a href="{{ route('kitchen.exceptions.show', $li['exception']) }}" class="hover:underline">{{ $li['description'] }}</a></td>
                    <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $li['lines'] }}</td>
                    <td class="px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ \App\Services\Kitchen\Exceptions\ExceptionCatalogue::title($li['code']) }}@if (($li['holds'] ?? true) === false)<span class="ml-1" style="color:var(--text-muted)">(no longer holds)</span>@endif</td>
                    <td class="px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ $li['terminal'] ?? '—' }}</td>
                    <td class="px-3 py-2 text-xs tabular-nums" style="color:var(--text-secondary)">{{ $li['source_at'] ?? '—' }}</td>
                    <td class="px-4 py-2 text-xs tabular-nums sm:px-5" style="color:var(--text-muted)">{{ $li['corrected_at'] ?? 'not corrected' }} · {{ str_replace('_', ' ', $li['confidence'] ?? 'unknown') }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          @if (! empty($xd['modifiers']))
            <div class="mt-3 text-xs" style="color:var(--text-secondary)">
              <div class="mb-1 font-medium" style="color:var(--text-primary)">Modifiers that follow these items ({{ count($xd['modifiers']) }})</div>
              @foreach ($xd['modifiers'] as $m)<div>· {{ $m['description'] }} × {{ \App\Http\Controllers\Kitchen\ExceptionController::qty($m['quantity'] ?? 1) }} <span style="color:var(--text-muted)">(sales line {{ $m['sales_line'] }}, of {{ $m['parent_sales_line'] }}{{ ! empty($m['routed_to_kds']) ? ', routed to Kitchen Display' : '' }})</span></div>@endforeach
            </div>
          @endif
          @if (! empty($xd['batches']))
            <div class="mt-3 text-xs" style="color:var(--text-secondary)">
              <div class="mb-1 font-medium" style="color:var(--text-primary)">Save batches ({{ count($xd['batches']) }})</div>
              @foreach ($xd['batches'] as $b)<div>· {{ $b['terminal'] ?? 'unknown terminal' }}: {{ $b['lines'] }} line(s), {{ $b['from'] }}{{ $b['to'] !== $b['from'] ? ' – ' . substr($b['to'], 11) : '' }}</div>@endforeach
            </div>
          @endif
        </x-kitchen.section>
      @elseif ($ex->code === 'COL_KITCHEN_STREAM_DELAYED' && ! empty($xd['waiting']))
        {{-- Phase 6E.4B (Part D/E): the item lines held while kitchen records arrive late; each is checked again automatically --}}
        <x-kitchen.section title="Awaiting verification" :count="(int) ($xd['items'] ?? count($xd['waiting']))" hint="Each line is checked again on every run. One still missing at its time is raised as its own finding.">
          <div class="-mx-4 overflow-x-auto sm:-mx-5">
            <table class="min-w-full text-sm">
              <thead><tr class="border-b text-xs" style="border-color:var(--card-border); color:var(--text-muted)">
                <th class="px-4 py-2 text-left sm:px-5">Bill</th><th class="px-3 py-2 text-left">Item</th><th class="px-3 py-2 text-right">Lines</th><th class="px-3 py-2 text-left">Sales line first seen</th><th class="px-4 py-2 text-left sm:px-5">Raised if still missing at</th></tr></thead>
              <tbody>
                @foreach ($xd['waiting'] as $w)
                  <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
                    <td class="px-4 py-2 tabular-nums sm:px-5" style="color:var(--text-primary)">@if ($can['investigate'])<a href="{{ route('kitchen.investigation.show', $w['bill']) }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">#{{ $w['bill'] }}</a>@else#{{ $w['bill'] }}@endif</td>
                    <td class="px-3 py-2" style="color:var(--text-primary)">{{ $w['item'] }}</td>
                    <td class="px-3 py-2 text-right text-xs tabular-nums" style="color:var(--text-secondary)">{{ $w['lines'] }}</td>
                    <td class="px-3 py-2 text-xs tabular-nums" style="color:var(--text-secondary)">{{ $w['first_seen_at'] }}</td>
                    <td class="px-4 py-2 text-xs tabular-nums sm:px-5" style="color:var(--text-secondary)">{{ $w['verify_by'] }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          @if (($xd['items'] ?? 0) > count($xd['waiting']))<p class="mt-2 text-xs" style="color:var(--text-muted)">The first {{ count($xd['waiting']) }} of {{ $xd['items'] }} are listed.</p>@endif
          <p class="mt-2 text-xs" style="color:var(--text-muted)">A late kitchen record is not a missing one, and silence alone does not show an outage. Paper printing is not observable.</p>
        </x-kitchen.section>
      @elseif ($ex->code === 'TXN_CHANGED_AFTER_CLOSE' && ! empty($xd['changes']))
        {{-- Phase 6E.4B (Part C/E): what changed on the bill after it was seen closed, at the time the portal first observed it --}}
        <x-kitchen.section title="Changes after closing" :count="count($xd['changes'])" hint="Times are when the portal first observed each change. Quinos does not record when it was made.">
          <ul class="space-y-1 text-sm" style="color:var(--text-primary)">
            @foreach ($xd['changes'] as $c)
              <li><span class="text-xs tabular-nums" style="color:var(--text-secondary)">{{ $c['at'] }}</span>
                · {{ $c['what'] === 'line' ? 'Line ' . $c['line'] . ' ' . trim((string) $c['item']) : 'Bill' }}: {{ str_replace('_', ' ', $c['field']) }} {{ $c['old'] ?? 'none' }} to {{ $c['new'] ?? 'none' }}</li>
            @endforeach
          </ul>
          <p class="mt-2 text-xs" style="color:var(--text-muted)">Seen closed at {{ $xd['closed_seen_at'] ?? 'an unknown time' }}{{ ! empty($xd['reopened']) ? '; the bill was reopened' : '' }}. Kitchen work already recorded is not changed.</p>
        </x-kitchen.section>
      @elseif (! empty($xd['modifiers']) && $ex->code !== 'BURST')
        <x-kitchen.section title="Modifiers that follow this item" :count="count($xd['modifiers'])" hint="They have no kitchen record of their own and are not raised separately.">
          <ul class="space-y-1 text-xs" style="color:var(--text-secondary)">
            @foreach ($xd['modifiers'] as $m)<li>· {{ $m['description'] }} × {{ \App\Http\Controllers\Kitchen\ExceptionController::qty($m['quantity'] ?? 1) }} <span style="color:var(--text-muted)">(sales line {{ $m['sales_line'] }}{{ ! empty($m['routed_to_kds']) ? ', routed to Kitchen Display' : '' }})</span></li>@endforeach
          </ul>
        </x-kitchen.section>
      @endif

      <x-kitchen.section title="Subjects" :count="$subjectCount">
        <ul class="space-y-1.5 text-sm">
          @foreach ($subjects as $sub)
            <li class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
              <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[11px] uppercase tracking-wide text-gray-600">{{ str_replace('_', ' ', $sub['type']) }}</span>
              @if ($sub['exception_id'])
                <a href="{{ route('kitchen.exceptions.show', $sub['exception_id']) }}" class="text-green-700 hover:underline">{{ $sub['label'] }}</a>
              @else
                <span style="color:var(--text-primary)">{{ $sub['label'] }}</span>
              @endif
              @if ($sub['role'] !== 'primary')<span class="text-xs" style="color:var(--text-muted)">{{ $sub['role'] }}</span>@endif
              @if ($sub['linked_by'] === 'staff')<span class="text-xs" style="color:var(--text-muted)">linked by staff</span>@endif
              @if ($sub['bill'] && $can['investigate'])<a href="{{ route('kitchen.investigation.show', $sub['bill']) }}" class="text-xs font-medium text-green-700 hover:underline">investigate</a>@endif
              @if ($can['stations'] && $sub['type'] === 'printer')<a href="{{ route('kitchen.printers.show', $sub['id']) }}" class="text-xs font-medium text-green-700 hover:underline">printer</a>@endif
              @if ($can['stations'] && $sub['type'] === 'station')<a href="{{ route('kitchen.stations.show', $sub['id']) }}" class="text-xs font-medium text-green-700 hover:underline">station</a>@endif
              @if ($can['stations'] && $sub['type'] === 'item')<a href="{{ route('kitchen.routing', ['q' => $sub['id'], 'all' => 1]) }}" class="text-xs font-medium text-green-700 hover:underline">routing</a>@endif
              @if ($sub['raw'] && $can['raw'])<a href="{{ route('kitchen.investigation.raw', ['type' => $sub['raw'][0], 'id' => $sub['raw'][1]]) }}" class="text-xs font-medium text-green-700 hover:underline">raw</a>@endif
            </li>
          @endforeach
          @if ($subjects === [])<li style="color:var(--text-muted)">None.</li>@endif
          @if ($subjectCount > count($subjects))<li class="text-xs" style="color:var(--text-muted)">… and {{ $subjectCount - count($subjects) }} more.</li>@endif
        </ul>
      </x-kitchen.section>

      @if ($children->total() > 0)
        <x-kitchen.section title="Grouped exceptions" :count="$children->total()" hint="Each keeps its own status. Resolving this group resolves none of them.">
          <ul class="divide-y text-sm" style="border-color:var(--card-border)">
            @foreach ($children as $ch)
              <li class="flex flex-wrap items-center justify-between gap-2 py-2" style="border-color:var(--card-border)">
                <a href="{{ route('kitchen.exceptions.show', $ch->id) }}" class="min-w-0 truncate hover:underline" style="color:var(--text-primary)"><span class="font-mono text-xs font-semibold text-green-700">{{ $ch->reference }}</span> {{ $ch->title }}</a>
                <x-kitchen.status :status="$ch->status" />
              </li>
            @endforeach
          </ul>
          @if ($children->hasPages())<div class="mt-2">{{ $children->links() }}</div>@endif
        </x-kitchen.section>
      @endif

      @if ($related->isNotEmpty())
        <x-kitchen.section title="Related exceptions" :count="$related->count()" hint="Same bill, or the same item on the same terminal within {{ config('kitchen.exceptions.related_window_minutes') }} min.">
          <ul class="divide-y text-sm" style="border-color:var(--card-border)">
            @foreach ($related as $r)
              <li class="flex flex-wrap items-center justify-between gap-2 py-2" style="border-color:var(--card-border)">
                <a href="{{ route('kitchen.exceptions.show', $r->id) }}" class="min-w-0 truncate hover:underline" style="color:var(--text-primary)"><span class="font-mono text-xs font-semibold text-green-700">{{ $r->reference }}</span> {{ $r->title }}</a>
                <x-kitchen.status :status="$r->status" />
              </li>
            @endforeach
          </ul>
        </x-kitchen.section>
      @endif

      <x-kitchen.section title="Investigation notes" :count="$notes->count()" hint="Append-only. A correction is a new note; the original stays visible.">
        @forelse ($notes as $note)
          <div id="note-{{ $note->id }}" class="border-b py-2.5 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
            <div class="text-xs" style="color:var(--text-muted)">#{{ $note->id }} · {{ $note->author->name ?? '—' }} · {{ $fmt($note->created_at) }}@if ($note->corrects_note_id) · corrects <a href="#note-{{ $note->corrects_note_id }}" class="underline">note #{{ $note->corrects_note_id }}</a>@endif</div>
            <p class="mt-0.5 whitespace-pre-line text-sm" style="color:var(--text-primary)">{{ $note->body }}</p>
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No notes yet.</p>
        @endforelse
        @if ($can['work'])
          <form method="POST" action="{{ route('kitchen.exceptions.note', $ex->id) }}" class="mt-3 space-y-2 border-t pt-3" style="border-color:var(--card-border)">@csrf
            <label for="kx-note" class="block text-xs font-medium" style="color:var(--text-muted)">Add a note</label>
            <textarea id="kx-note" name="body" rows="3" required maxlength="5000" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="What was checked, who was asked, what was found">{{ old('body') }}</textarea>
            <div class="flex flex-wrap items-center justify-between gap-2">
              @if ($notes->isNotEmpty())
                <select name="corrects_note_id" class="rounded-xl border bg-white px-3 py-1.5 text-xs" style="{{ $fieldStyle }}" aria-label="Corrects an earlier note">
                  <option value="">New note</option>
                  @foreach ($notes as $note)<option value="{{ $note->id }}">Corrects note #{{ $note->id }}</option>@endforeach
                </select>
              @else<span></span>@endif
              <button class="{{ $primary }}">Add note</button>
            </div>
          </form>
        @endif
      </x-kitchen.section>

      <x-kitchen.section title="Audit history" :count="$events->total()" hint="Every status change, assignment, note, decision and system observation.">
        <ol class="space-y-2 text-sm">
          @foreach ($events as $ev)
            <li class="flex gap-3">
              <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full {{ $ev->actor_type === 'staff' ? 'bg-green-500' : 'bg-gray-400' }}" aria-hidden="true"></span>
              <div class="min-w-0">
                <div style="color:var(--text-primary)"><span class="font-medium">{{ ucfirst(str_replace('_', ' ', $ev->event)) }}</span>@if ($ev->from_value || $ev->to_value) <span style="color:var(--text-secondary)">{{ $ev->from_value ? (Cat::STATUSES[$ev->from_value] ?? $ev->from_value) : '' }}{{ $ev->from_value && $ev->to_value ? ' → ' : '' }}{{ $ev->to_value ? (Cat::STATUSES[$ev->to_value] ?? $ev->to_value) : '' }}</span>@endif</div>
                @if ($ev->reason)<div class="text-xs" style="color:var(--text-secondary)">{{ $ev->reason }}</div>@endif
                <div class="text-xs" style="color:var(--text-muted)">{{ $ev->actor_type === 'staff' ? ($ev->actor->name ?? 'staff #' . $ev->actor_id) : 'System' }} · {{ $fmt($ev->created_at) }}</div>
              </div>
            </li>
          @endforeach
        </ol>
        @if ($events->hasPages())<div class="mt-3">{{ $events->links() }}</div>@endif
      </x-kitchen.section>
    </div>

    {{-- Side: facts and actions --}}
    <div class="space-y-5">
      <x-kitchen.section title="Details">
        <dl class="space-y-1.5 text-sm">
          @foreach (array_filter([
            'First observed' => $fmt($ex->first_observed_at), 'Last observed' => $fmt($ex->last_observed_at),
            'Observations' => number_format($ex->observation_count), 'Subject time' => $fmt($ex->subject_at),
            'Station' => $ex->station, 'Terminal' => $ex->terminal,
            'Assigned to' => $ex->assignee->name ?? 'Nobody',
            'Decided' => $ex->decided_at ? ($ex->decider->name ?? '—') . ' · ' . $fmt($ex->decided_at) : null,
            'Resolution' => $ex->resolution_code ? (Cat::RESOLUTION_REASONS[$ex->resolution_code] ?? ucfirst($ex->resolution_code)) : null,
            'Recurrences' => $ex->recurrence_count ? $ex->recurrence_count . ' (last ' . $fmt($ex->recurred_at) . ')' : null,
          ], fn ($v) => $v !== null && $v !== '') as $k => $v)
            <div class="flex justify-between gap-3"><dt style="color:var(--text-muted)">{{ $k }}</dt><dd class="text-right" style="color:var(--text-primary)">{{ $v }}</dd></div>
          @endforeach
        </dl>
        @if ($ex->resolution_note)<p class="mt-2 rounded-lg bg-gray-50 px-3 py-2 text-xs" style="color:var(--text-secondary)">{{ $ex->resolution_note }}</p>@endif
      </x-kitchen.section>

      @if ($can['work'] || $can['decide'])
        <x-kitchen.section title="Actions" hint="Version {{ $ex->version }}">
          <div class="space-y-4">
            @if ($can['work'] && ! $closed)
              <div class="flex flex-wrap gap-2">
                @if ((int) $ex->assigned_to !== (int) $currentStaffUser->id)
                  <form method="POST" action="{{ route('kitchen.exceptions.take', $ex->id) }}">@csrf<input type="hidden" name="version" value="{{ $ex->version }}"><button class="{{ $primary }}">Take{{ $ex->status === 'open' ? ' and investigate' : '' }}</button></form>
                @elseif ($ex->status === 'open')
                  <form method="POST" action="{{ route('kitchen.exceptions.status', $ex->id) }}">@csrf<input type="hidden" name="version" value="{{ $ex->version }}"><input type="hidden" name="status" value="investigating"><button class="{{ $primary }}">Start investigating</button></form>
                @endif
              </div>
              <form method="POST" action="{{ route('kitchen.exceptions.assign', $ex->id) }}" class="flex gap-2">@csrf
                <input type="hidden" name="version" value="{{ $ex->version }}">
                <select name="assigned_to" class="{{ $field }}" style="{{ $fieldStyle }}" aria-label="Assign to">
                  <option value="">Nobody</option>
                  @foreach ($staffOptions as $u)<option value="{{ $u->id }}" @selected((int) $ex->assigned_to === (int) $u->id)>{{ $u->name }}</option>@endforeach
                </select>
                <button class="{{ $btn }}" style="{{ $btnStyle }}">Assign</button>
              </form>
            @endif

            @if ($can['decide'])
              @foreach ($allowed as $to => [$from, $level, $needsReason])
                @continue($to === 'investigating')
                <form method="POST" action="{{ route('kitchen.exceptions.status', $ex->id) }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
                  <input type="hidden" name="version" value="{{ $ex->version }}"><input type="hidden" name="status" value="{{ $to }}">
                  @if (in_array($to, ['resolved', 'rejected'], true) && ($staffObs['ready'] ?? false))<input type="hidden" name="reports_seen" value="{{ $staffObs['latest'] }}">@endif
                  <div class="text-xs font-semibold" style="color:var(--text-primary)">{{ ['confirmed' => 'Confirm the problem is real', 'rejected' => 'Reject (not a problem)', 'resolved' => 'Resolve', 'open' => 'Reopen'][$to] }}</div>
                  @if ($to === 'resolved')
                    <select name="resolution_code" required class="{{ $field }}" style="{{ $fieldStyle }}" aria-label="Resolution reason" aria-describedby="kx-resolve-help">
                      <option value="">Resolution reason…</option>
                      @foreach (Cat::resolutionChoices() as $group => $reasons)
                        <optgroup label="{{ $group }}">@foreach ($reasons as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</optgroup>
                      @endforeach
                    </select>
                    <p id="kx-resolve-help" class="text-xs" style="color:var(--text-muted)">Inconclusive keeps the finding, its evidence and its count. It is not a recovery and not a rejection.</p>
                  @endif
                  @if ($to !== 'confirmed')
                    <textarea name="reason" rows="2" @if ($needsReason && $to !== 'resolved') required @endif maxlength="2000" class="{{ $field }}" style="{{ $fieldStyle }}"
                      placeholder="{{ $to === 'resolved' ? 'Note (required for Inconclusive, Recovered and Other)' : 'Reason (required)' }}" aria-label="Reason"></textarea>
                  @endif
                  <button class="{{ $to === 'open' ? $btn : $primary }}" @if ($to === 'open') style="{{ $btnStyle }}" @endif>{{ ['confirmed' => 'Confirm', 'rejected' => 'Reject', 'resolved' => 'Resolve', 'open' => 'Reopen'][$to] }}</button>
                </form>
              @endforeach
            @endif
            @if ($ex->children()->exists())<p class="text-xs" style="color:var(--text-muted)">Decisions here do not change the grouped exceptions.</p>@endif
          </div>
        </x-kitchen.section>
      @endif

      <x-kitchen.section title="Repeat detections" :count="number_format($ex->observation_count) . ' total'" hint="Recorded by the integrity check. A held condition is recorded at most every {{ (int) config('kitchen.exceptions.observation_interval_seconds') / 60 }} min.">
        <ul class="space-y-1 text-xs" style="color:var(--text-secondary)">
          @forelse ($observations as $o)
            <li class="flex justify-between gap-2"><span>{{ $fmt($o->observed_at) }}</span><span class="font-mono" style="color:var(--text-muted)">{{ $o->details ? 'details changed' : 'unchanged' }}</span></li>
          @empty
            <li style="color:var(--text-muted)">None (staff report).</li>
          @endforelse
        </ul>
      </x-kitchen.section>
    </div>
  </div>
</div>
@endsection
