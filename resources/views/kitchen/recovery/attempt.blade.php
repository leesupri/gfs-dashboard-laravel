@extends('layouts.app')

@php
  use App\Services\Kitchen\Monitor\Quantity as Q;
  use App\Services\Kitchen\Recovery\RecoveryService as R;
  use App\Models\Kitchen\RecoveryEvent as E;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $t = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d M H:i:s') : '—';
  $btn = 'min-h-11 rounded-xl px-4 py-2 text-sm font-semibold';
  $rid = fn () => 'ra-' . \Illuminate\Support\Str::uuid();
  $steps = $x->method === 'portal_ticket'
    ? ['requested', 'under_review', 'authorised', 'document_generated', 'handed_off', 'receipt_reported', 'closed']
    : ['requested', 'under_review', 'authorised', 'handed_off', 'receipt_reported', 'closed'];
  $reached = array_filter([
    'requested' => true, 'under_review' => $x->reviewed_at !== null, 'authorised' => $x->authorised_at !== null,
    'document_generated' => $x->document_generated_at !== null, 'handed_off' => $x->handed_off_at !== null,
    'receipt_reported' => $x->receipt_reported_at !== null, 'closed' => $x->closed_at !== null]);
  $classTone = ['system_observed' => 'bg-sky-50 text-sky-800 ring-sky-200', 'inferred' => 'bg-amber-50 text-amber-800 ring-amber-200',
    'human_reported' => 'bg-teal-50 text-teal-800 ring-teal-200', 'decision' => 'bg-gray-100 text-gray-700 ring-gray-300'];
  $handoffLate = $x->status === 'handed_off' && $x->handed_off_at && $x->handed_off_at->lt(now()->subMinutes($outcomeAfter));
  $form = fn (string $action) => route('kitchen.recovery.act', [$x->id, $action]);
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head :title="'Recovery ' . $x->reference" icon="printer" :back="route('kitchen.recovery.show', [$case->source_order_id, $case->station_key])" back-label="Send and station">
    @include('kitchen.recovery._status', ['status' => $x->status])
  </x-kitchen.page-head>

  @if (session('error'))<div role="alert" class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>@endif

  <ol class="flex flex-wrap gap-1.5 text-xs" aria-label="Recovery lifecycle">
    @foreach ($steps as $s)
      <li class="rounded-full px-2.5 py-1 ring-1 ring-inset {{ isset($reached[$s]) ? 'bg-green-50 text-green-800 ring-green-200' : 'bg-white text-gray-500 ring-gray-200' }}">{{ R::STATUSES[$s] }}</li>
    @endforeach
    @if (in_array($x->status, ['rejected', 'superseded', 'outcome_unknown'], true))<li class="rounded-full bg-red-50 px-2.5 py-1 text-red-700 ring-1 ring-inset ring-red-200">{{ R::STATUSES[$x->status] }}</li>@endif
  </ol>
  <p class="text-xs" style="color:var(--text-muted)">Recovery status is separate from kitchen acknowledgement, preparation progress, physical printing and exception or incident resolution. None of them changes another.</p>

  <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
    <section class="{{ $card }} space-y-1.5 p-4 text-sm lg:col-span-2" style="{{ $cardStyle }}" aria-label="Request">
      <div class="flex flex-wrap justify-between gap-2"><span class="font-medium">{{ R::METHODS[$x->method] }}{{ $x->is_repeat ? ' · REPEAT' : '' }}</span>
        <span class="text-xs" style="color:var(--text-muted)">Case {{ $case->reference }} · attempt {{ $x->sequence }} of {{ $case->attempt_count }}</span></div>
      <div><span style="color:var(--text-muted)">Station (destination = station at send):</span> {{ $case->station?->code ?? 'unassigned' }} · {{ $case->station?->name }}</div>
      <div><span style="color:var(--text-muted)">Original send:</span> kitchen order {{ $case->quinos_kitchen_order_id }}{{ $order?->order_no ? ' · #' . $order->order_no : '' }} · table {{ trim((string) $order?->table_name_at_send) ?: '—' }} · bill {{ $case->quinos_sales_id_at_send ?? '—' }}</div>
      <div><span style="color:var(--text-muted)">Reason:</span> {{ R::REASONS[$x->reason_code] ?? $x->reason_code }} — {{ $x->reason_text }}</div>
      <div><span style="color:var(--text-muted)">Requested:</span> {{ $x->requester?->name }} {{ $t($x->requested_at) }}</div>
      @if ($x->reviewed_at)<div><span style="color:var(--text-muted)">Reviewed:</span> {{ $x->reviewer?->name }} {{ $t($x->reviewed_at) }} — {{ $x->review_note }}</div>@endif
      @if ($x->authorised_at)<div><span style="color:var(--text-muted)">Authorised:</span> {{ $x->authoriser?->name }} {{ $t($x->authorised_at) }}</div>@endif
      @if ($x->handed_off_at)<div><span style="color:var(--text-muted)">Handed off:</span> {{ $t($x->handed_off_at) }} via {{ ['simulated' => 'simulated handoff (nothing sent to a printer)', 'browser_dialog' => 'browser print dialog', 'quinos_pos' => 'Quinos reprint at the POS (released by the portal)'][$x->handoff_channel] ?? $x->handoff_channel }}</div>@endif
      @if ($x->receipt_reported_at)<div><span style="color:var(--text-muted)">Physical receipt reported:</span> {{ \App\Services\Kitchen\Recovery\RecoveryDocument::name($x->receipt_reported_by) }} {{ $t($x->receipt_reported_at) }} — “{{ $x->receipt_statement }}”</div>@endif
      @if ($x->exception)<div><span style="color:var(--text-muted)">Linked:</span> @if ($can['exceptions'])<a class="underline" href="{{ route('kitchen.exceptions.show', $x->exception->id) }}">{{ $x->exception->reference }}</a>@else{{ $x->exception->reference }}@endif — {{ $x->exception->title }} <x-kitchen.status :status="$x->exception->status" /></div>@endif
      @if ($x->requires_review)
        <div class="mt-2 rounded-xl border border-indigo-200 bg-indigo-50 px-3 py-2 text-indigo-900"><strong>Review required:</strong>
          <ul class="list-disc pl-5">@foreach ($x->review_reasons ?? [] as $r)<li>{{ $r }}</li>@endforeach</ul></div>
      @endif
    </section>

    <section class="{{ $card }} space-y-2 p-4 text-sm" style="{{ $cardStyle }}" aria-label="Current evidence">
      <div class="font-medium">Current evidence</div>
      @if ($live === null)
        <p class="text-xs" style="color:var(--text-muted)">Not revalidated: this attempt is {{ mb_strtolower(R::STATUSES[$x->status]) }}.</p>
      @elseif ($liveMatches)
        <p class="text-green-700">Unchanged since {{ in_array($x->status, ['authorised', 'document_generated'], true) ? 'authorisation' : 'the request' }}. It is checked again at every step.</p>
      @else
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-red-800">
          Changed since {{ in_array($x->status, ['authorised', 'document_generated'], true) ? 'authorisation: the authorised ticket cannot be handed off and will be superseded at the next step' : 'the request: refresh the preview before authorisation' }}.
          @if (! $live['can_request'])<div class="mt-1 text-xs">{{ implode(' ', app(R::class)->blockTexts($live)) }}</div>@endif
        </div>
      @endif
      @if ($x->document && $x->method === 'portal_ticket')
        <div class="pt-1 text-xs">Frozen document:
          @foreach ([58, 80] as $w)<a class="underline" target="_blank" rel="noopener" href="{{ route('kitchen.recovery.document', [$x->id, 'width' => $w]) }}">{{ $w }} mm</a>@if (! $loop->last) · @endif @endforeach</div>
      @endif
      <p class="text-xs" style="color:var(--text-muted)">Physical printing is {{ $physical ? 'enabled for supervised use' : 'disabled: handoffs are simulated' }}.</p>
    </section>
  </div>

  <x-kitchen.section title="Lines as requested" :count="$x->lines->where('role', 'item')->count()" hint="Sent, active and recorded quantities as they were when requested. Never changed afterwards.">
    <div class="overflow-x-auto">
      <table class="min-w-full text-sm">
        <thead class="text-left text-xs" style="color:var(--text-muted)"><tr><th class="px-2 py-2 font-medium">Line</th><th class="px-2 py-2 text-right font-medium">Sent</th>
          <th class="px-2 py-2 text-right font-medium">Active</th><th class="px-2 py-2 text-right font-medium">Started</th><th class="px-2 py-2 text-right font-medium">Ready</th><th class="px-2 py-2 font-medium">Status then</th></tr></thead>
        <tbody>
          @foreach ($x->lines as $l)
            <tr class="border-t" style="border-color:var(--card-border)">
              <td class="px-2 py-1.5 {{ $l->role !== 'item' ? 'pl-6 text-xs' : 'font-medium' }}">{{ $l->role === 'instruction' ? '~ ' : ($l->role === 'modifier' ? '+ ' : '') }}{{ $l->description }}@if ($l->modifiers_text)<div class="text-xs font-normal" style="color:var(--text-muted)">- {{ $l->modifiers_text }}</div>@endif</td>
              <td class="px-2 py-1.5 text-right tabular-nums">{{ Q::show($l->quantity_sent) }}</td>
              <td class="px-2 py-1.5 text-right tabular-nums">{{ Q::show($l->quantity_active) }}</td>
              <td class="px-2 py-1.5 text-right tabular-nums">{{ $l->role === 'item' ? Q::show($l->qty_started) : '' }}</td>
              <td class="px-2 py-1.5 text-right tabular-nums">{{ $l->role === 'item' ? Q::show($l->qty_ready) : '' }}</td>
              <td class="px-2 py-1.5 text-xs">{{ $l->status_at_request }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </x-kitchen.section>

  {{-- Actions: each form names the version seen and a fresh request id; the server checks permission and scope again. --}}
  <x-kitchen.section title="Actions" hint="Only the actions your permissions allow at this step are shown.">
    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
      @if (in_array($x->status, ['requested', 'under_review'], true) && $can['request'] && ! $liveMatches && $live && $live['can_request'])
        <form method="POST" action="{{ $form('refresh') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}"><input type="hidden" name="preview_hash" value="{{ $live['hash'] }}">
          <div class="text-sm font-medium">Refresh the preview</div>
          <p class="text-xs" style="color:var(--text-muted)">Re-capture the evidence shown on the send page. If review is needed, it must be done again.</p>
          <a class="text-xs underline" href="{{ route('kitchen.recovery.show', [$case->source_order_id, $case->station_key, 'lines' => $x->lines->where('role', 'item')->pluck('work_item_id')->all(), 'method' => $x->method]) }}">Open the refreshed preview</a>
          <button class="{{ $btn }} border" style="border-color:var(--card-border)">Use the current evidence</button>
        </form>
      @endif
      @if ($x->status === 'requested' && $can['review'])
        <form method="POST" action="{{ $form('review') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
          <label for="ra-review" class="text-sm font-medium">Supervisor review</label>
          <textarea id="ra-review" name="note" required minlength="5" maxlength="500" rows="2" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="What you checked with the station (what is made, what is still needed)"></textarea>
          <button class="{{ $btn }} bg-blue-600 text-white hover:opacity-90">Record review</button>
        </form>
      @endif
      @if (in_array($x->status, ['requested', 'under_review'], true) && $can['authorise'])
        <form method="POST" action="{{ $form('authorise') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
          <div class="text-sm font-medium">Authorise</div>
          <p class="text-xs" style="color:var(--text-muted)">The evidence is revalidated now. The document is then frozen{{ $x->method === 'quinos_reprint' ? '' : ' for the station ' . ($case->station?->code ?? '') }}. You cannot authorise your own request.</p>
          @if ($x->is_repeat)<label class="flex items-start gap-2 text-sm"><input type="checkbox" name="confirm_repeat" value="1" class="mt-0.5 h-5 w-5"> <span>I authorise a <strong>repeat</strong> copy on purpose.</span></label>@endif
          <button class="{{ $btn }} bg-green-700 text-white hover:bg-green-700 disabled:cursor-not-allowed disabled:opacity-50" @disabled($x->requires_review && $x->status !== 'under_review')>Authorise</button>
          @if ($x->requires_review && $x->status !== 'under_review')<p class="text-xs text-indigo-700">Review first.</p>@endif
        </form>
      @endif
      @if (in_array($x->status, ['requested', 'under_review'], true) && ($can['review'] || $can['authorise']))
        <form method="POST" action="{{ $form('reject') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
          <label for="ra-reject" class="text-sm font-medium">Reject</label>
          <input id="ra-reject" name="note" required minlength="5" maxlength="500" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="Reason">
          <button class="{{ $btn }} border text-red-700" style="border-color:var(--card-border)">Reject</button>
        </form>
      @endif
      @if (in_array($x->status, ['authorised', 'document_generated'], true) && $x->method === 'portal_ticket' && $can['handoff'] && $inScope)
        <form method="POST" action="{{ $form('generate') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
          <div class="text-sm font-medium">Generate document</div>
          <div class="flex gap-3 text-sm">@foreach ([58, 80] as $w)<label class="flex items-center gap-1.5"><input type="radio" name="width" value="{{ $w }}" @checked(($x->paper_width ?? 80) === $w) class="h-5 w-5"> {{ $w }} mm</label>@endforeach</div>
          <button class="{{ $btn }} border" style="border-color:var(--card-border)">Generate from the frozen copy</button>
        </form>
      @endif
      @if ((($x->status === 'document_generated' && $x->method === 'portal_ticket') || ($x->status === 'authorised' && $x->method === 'quinos_reprint')) && $can['handoff'] && $inScope)
        <form method="POST" action="{{ $form('handoff') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
          @if ($x->method === 'portal_ticket')
            <div class="text-sm font-medium">Hand off ({{ $physical ? 'print dialog' : 'simulated' }})</div>
            <p class="text-xs" style="color:var(--text-muted)">{{ $physical ? 'Opens the document for a person to print from the station device. Never retried automatically.' : 'Physical printing is disabled: the handoff is recorded and nothing is sent to a printer.' }} Evidence is revalidated first.</p>
            <button class="{{ $btn }} bg-amber-500 text-white hover:bg-amber-600">{{ $physical ? 'Hand off for printing' : 'Record simulated handoff' }}</button>
          @else
            <label for="ra-release" class="text-sm font-medium">Release for Quinos reprint</label>
            <input id="ra-release" name="note" required minlength="5" maxlength="500" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="Who presses Reprint, at which POS terminal">
            <p class="text-xs" style="color:var(--text-muted)">The portal does not invoke Quinos. Evidence is revalidated first.</p>
            <button class="{{ $btn }} bg-amber-500 text-white hover:bg-amber-600">Release reprint</button>
          @endif
        </form>
      @endif
      @if ($x->method === 'quinos_reprint' && in_array($x->status, ['handed_off', 'outcome_unknown', 'receipt_reported'], true) && $x->quinos_activity_event_id === null && ($can['handoff'] || $can['review']) && $reprints->isNotEmpty())
        <form method="POST" action="{{ $form('link_activity') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
          <label for="ra-activity" class="text-sm font-medium">Link observed Quinos reprint request</label>
          <select id="ra-activity" name="activity_event_id" class="{{ $field }}" style="{{ $fieldStyle }}">@foreach ($reprints as $ev)<option value="{{ $ev->id }}">{{ $t($ev->source_at) }} · {{ $ev->terminal }} · {{ Q::show($ev->quantity) }} {{ \App\Services\Kitchen\Privacy\QuinosText::instance()->activityItem($ev->description_raw, $ev->event_type, $ev->item_description) }}</option>@endforeach</select>
          <button class="{{ $btn }} border" style="border-color:var(--card-border)">Link as system evidence</button>
        </form>
      @endif
      @if (in_array($x->status, ['handed_off', 'outcome_unknown'], true) && $can['confirm'] && $inScope)
        <form method="POST" action="{{ $form('receipt') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
          <label for="ra-receipt" class="text-sm font-medium">Report physical receipt</label>
          <textarea id="ra-receipt" name="note" required minlength="10" maxlength="500" rows="2" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="What you saw: which copy, received by whom, where"></textarea>
          <p class="text-xs" style="color:var(--text-muted)">Recorded with your name and the time, as a staff statement.</p>
          <button class="{{ $btn }} bg-blue-600 text-white hover:opacity-90">Report receipt</button>
        </form>
        @if ($x->status === 'handed_off')
          <form method="POST" action="{{ $form('outcome_unknown') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
            <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
            <label for="ra-unknown" class="text-sm font-medium">Outcome unknown</label>
            <input id="ra-unknown" name="note" maxlength="500" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="Optional: what is known">
            <p class="text-xs" style="color:var(--text-muted)">@if ($handoffLate)No receipt reported for {{ $outcomeAfter }}+ minutes. @endif Do not hand off again: request a repeat with a new reason if another copy is needed.</p>
            <button class="{{ $btn }} border" style="border-color:var(--card-border)">Mark outcome unknown</button>
          </form>
        @endif
      @endif
      @if (in_array($x->status, ['handed_off', 'outcome_unknown', 'receipt_reported', 'superseded'], true) && $can['review'])
        <form method="POST" action="{{ $form('close') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
          <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}">
          <label for="ra-close" class="text-sm font-medium">Close attempt</label>
          <input id="ra-close" name="note" required minlength="5" maxlength="500" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="Reason">
          <button class="{{ $btn }} border" style="border-color:var(--card-border)">Close</button>
        </form>
      @endif
      @if ($x->exception && $x->handed_off_at && $can['decide'] && in_array($x->exception->status, \App\Services\Kitchen\Exceptions\ExceptionCatalogue::ACTIVE, true))
        @php($blocker = \App\Services\Kitchen\Recovery\RecoveryService::recoveredBlocker($x))
        @if ($blocker)
          <div class="space-y-1 rounded-xl border p-3 text-sm" style="border-color:var(--card-border)">
            <div class="font-medium">Resolve {{ $x->exception->reference }} as recovered</div>
            <p class="text-xs" style="color:var(--text-muted)">Not possible yet: {{ $blocker }} A recovery never resolves an exception by itself.</p>
          </div>
        @else
          <form method="POST" action="{{ $form('resolve_exception') }}" class="space-y-2 rounded-xl border p-3" style="border-color:var(--card-border)">@csrf
            <input type="hidden" name="version" value="{{ $x->version }}"><input type="hidden" name="request_id" value="{{ $rid() }}"><input type="hidden" name="exception_version" value="{{ $x->exception->version }}">
            @php($soLatest = $x->exception->quinos_sales_id ? \App\Services\Kitchen\Exceptions\StaffObservations::latestId([(int) $x->exception->quinos_sales_id]) : 0)
            @if (\App\Services\Kitchen\Exceptions\StaffObservations::tablesReady())<input type="hidden" name="reports_seen" value="{{ $soLatest }}">@endif
            @if ($soLatest > 0)<p class="text-xs" style="color:var(--text-muted)">Staff have recorded observations for this bill. <a href="{{ route('kitchen.exceptions.show', $x->exception->id) }}#staff-observations" class="underline">Review them on {{ $x->exception->reference }}</a> before resolving.</p>@endif
            <label for="ra-resolve" class="text-sm font-medium">Resolve {{ $x->exception->reference }} as recovered</label>
            <input id="ra-resolve" name="note" required minlength="5" maxlength="500" class="{{ $field }}" style="{{ $fieldStyle }}" placeholder="How the kitchen recovered (who made it, when it was handed over)">
            <label class="flex items-start gap-2 text-xs"><input type="checkbox" name="confirm_recovered" value="1" required class="mt-0.5">
              <span>I checked with the station: the order was made and handed over. Receipt reported by {{ \App\Services\Kitchen\Recovery\RecoveryDocument::name($x->receipt_reported_by) ?? 'staff' }} at {{ $t($x->receipt_reported_at) }}.</span></label>
            <p class="text-xs" style="color:var(--text-muted)">Your confirmation is recorded as a staff statement. A recovery never resolves an exception by itself.</p>
            <button class="{{ $btn }} border" style="border-color:var(--card-border)">Resolve exception</button>
          </form>
        @endif
      @endif
    </div>
  </x-kitchen.section>

  <x-kitchen.section title="History" :count="$events->count()" hint="Append-only. Each entry says what kind of evidence it is.">
    <ol class="space-y-2">
      @foreach ($events as $ev)
        <li class="flex flex-wrap items-start gap-2 text-sm">
          <span class="w-28 shrink-0 tabular-nums text-xs" style="color:var(--text-muted)">{{ $t($ev->created_at) }}</span>
          <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $classTone[$ev->evidence_class] ?? '' }}">{{ E::CLASSES[$ev->evidence_class] ?? $ev->evidence_class }}</span>
          <div class="min-w-0 flex-1">
            <span class="font-medium">{{ str_replace('_', ' ', $ev->event) }}</span>
            @if ($ev->attempt_id && $ev->attempt_id !== $x->id)<span class="font-mono text-xs" style="color:var(--text-muted)">({{ $siblings->firstWhere('id', $ev->attempt_id)?->reference }})</span>@endif
            @if ($ev->to_status && $ev->from_status !== $ev->to_status)<span class="text-xs" style="color:var(--text-muted)">{{ $ev->from_status ? (\App\Services\Kitchen\Recovery\RecoveryService::STATUSES[$ev->from_status] ?? $ev->from_status) . ' → ' : '' }}{{ \App\Services\Kitchen\Recovery\RecoveryService::STATUSES[$ev->to_status] ?? $ev->to_status }}</span>@endif
            <span class="text-xs" style="color:var(--text-muted)">· {{ $ev->actor?->name ?? 'system' }}</span>
            @if ($ev->statement)<div class="text-xs" style="color:var(--text-secondary)">{{ $ev->statement }}</div>@endif
          </div>
        </li>
      @endforeach
    </ol>
  </x-kitchen.section>
</div>
@endsection
