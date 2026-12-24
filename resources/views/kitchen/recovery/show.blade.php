@extends('layouts.app')

@php
  use App\Services\Kitchen\Monitor\Quantity as Q;
  use App\Services\Kitchen\Recovery\RecoveryService as R;
  use App\Services\Kitchen\Exceptions\ExceptionCatalogue as Cat;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $t = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d M H:i:s') : '—';
  $station = $a['station'];
  $statusText = ['pending' => 'Awaiting acknowledgement', 'acknowledged' => 'Acknowledged', 'preparing' => 'Preparing', 'ready' => 'Ready'];
  $delivered = $attempts->filter(fn ($x) => $x->authorised_at !== null && $x->status !== 'superseded');
  $active = $attempts->whereIn('status', R::ACTIVE);
  $chosen = collect($a['items'])->filter(fn ($i) => $i['selected']);
  $overlapDelivered = $delivered->filter(fn ($x) => $x->lines->where('role', 'item')->pluck('work_item_id')->intersect($chosen->keys())->isNotEmpty());
  // Phase 5A: the two-minute cooldown after the last copy of overlapping lines (enforced again in RecoveryService).
  $cooldownLast = $overlapDelivered->map(fn ($x) => ($x->handed_off_at ?? $x->authorised_at)?->format('Y-m-d H:i:s'))->filter()->max();
  $cooldownLeft = $cooldownLast ? max(0, (int) config('kitchen.recovery.cooldown_seconds', 120) - (int) \Illuminate\Support\Carbon::parse($cooldownLast)->diffInSeconds(now(), false)) : 0;
  $requestId = 'rq-' . \Illuminate\Support\Str::uuid();
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head :title="'Recovery · ' . ($station?->code ?? 'Unassigned') . ' · kitchen order ' . $order->quinos_kitchen_order_id" icon="printer"
    :back="route('kitchen.recovery')" back-label="Recovery Centre"
    subtitle="One send at one station. Original quantities, the effective quantity now and the recorded preparation are shown separately. A recovery never changes Quinos or the preparation record.">
    @if ($can['investigate'] && $order->quinos_sales_id_at_send)
      <a href="{{ route('kitchen.investigation.show', $order->quinos_sales_id_at_send) }}" class="rounded-xl border px-3 py-2 text-sm hover:bg-gray-50" style="border-color:var(--card-border)">Order Investigation</a>
    @endif
  </x-kitchen.page-head>

  @if (session('error'))<div role="alert" class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>@endif

  {{-- The send --}}
  <section class="{{ $card }} grid grid-cols-2 gap-x-6 gap-y-2 p-4 text-sm sm:grid-cols-4" style="{{ $cardStyle }}" aria-label="Original send">
    <div><div class="text-xs" style="color:var(--text-muted)">Table at send</div><div class="font-medium">{{ trim((string) $order->table_name_at_send) ?: '—' }}</div></div>
    <div><div class="text-xs" style="color:var(--text-muted)">Order no. · pax</div><div class="font-medium">{{ $order->order_no ?? '—' }} · {{ $order->pax ?? '—' }} {{ $order->type }}</div></div>
    <div><div class="text-xs" style="color:var(--text-muted)">Bill at send · invoice</div><div class="font-medium tabular-nums">{{ $order->quinos_sales_id_at_send ?? '—' }} · {{ $order->quinos_invoice_id ?? '—' }}</div></div>
    <div><div class="text-xs" style="color:var(--text-muted)">Sent (Quinos terminal clock)</div><div class="font-medium tabular-nums">{{ $t($order->source_created_at) }}</div></div>
    <div class="col-span-2"><div class="text-xs" style="color:var(--text-muted)">Send events on this bill</div>
      <div class="flex flex-wrap gap-1.5">@foreach ($sends as $i => $s)
        <span class="{{ $chip }} {{ $s->id === $order->id ? 'bg-sky-50 text-sky-800 ring-sky-200' : 'bg-white text-gray-600 ring-gray-300' }}">send {{ $i + 1 }}: KO {{ $s->quinos_kitchen_order_id }}{{ $s->order_no ? ' #' . $s->order_no : '' }} · {{ $s->source_created_at?->format('H:i:s') }}</span>
      @endforeach</div></div>
    <div class="col-span-2"><div class="text-xs" style="color:var(--text-muted)">Station (routing at send time)</div>
      <div class="font-medium">{{ $station ? $station->code . ' · ' . $station->name : 'Not assigned to a station' }} @if ($station && $station->status !== 'active')<span class="{{ $chip }} bg-red-50 text-red-700 ring-red-200">{{ $station->status }}</span>@endif</div>
      @if ($otherStations->isNotEmpty())
        <div class="text-xs" style="color:var(--text-muted)">Also sent to: @foreach ($otherStations as $sk)<a class="underline" href="{{ route('kitchen.recovery.show', [$order->id, $sk]) }}">{{ $sk ? ($stationNames[$sk] ?? '#' . $sk) : 'unassigned' }}</a>@if (! $loop->last), @endif @endforeach (separate recovery per station)</div>
      @endif
    </div>
  </section>

  @if ($a['send_blocks'] !== [])
    <div role="alert" class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
      <strong>Recovery is blocked for this send:</strong>
      <ul class="mt-1 list-disc pl-5">@foreach ($a['send_blocks'] as $b)<li>{{ $b }}</li>@endforeach</ul>
    </div>
  @endif

  {{-- Lines and selection (GET: preview) --}}
  <form method="GET" action="{{ route('kitchen.recovery.show', [$order->id, $stationKey]) }}">
    <x-kitchen.section title="Lines at this station" :count="count($a['items'])" hint="Select the lines to recover, then preview. Modifiers and instructions go with their item and are never counted as portions.">
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead class="text-left text-xs" style="color:var(--text-muted)"><tr>
            <th class="px-2 py-2"><span class="sr-only">Select</span></th><th class="px-2 py-2 font-medium">Item</th>
            <th class="px-2 py-2 font-medium text-right">Sent</th><th class="px-2 py-2 font-medium text-right">Active now</th>
            <th class="px-2 py-2 font-medium">Recorded at the station</th><th class="px-2 py-2 font-medium">Cancellation · transfer</th>
            <th class="px-2 py-2 font-medium">Routing</th><th class="px-2 py-2 font-medium">Recovery</th></tr></thead>
          <tbody>
            @forelse ($a['items'] as $id => $i)
              @php $ok = $i['blocks'] === [] && $a['send_blocks'] === []; @endphp
              <tr class="border-t align-top" style="border-color:var(--card-border)">
                <td class="px-2 py-2"><input type="checkbox" name="lines[]" value="{{ $id }}" @checked($i['selected']) @disabled(! $ok) aria-label="Select {{ $i['description'] }}" class="h-5 w-5"></td>
                <td class="px-2 py-2">
                  <div class="font-medium">{{ $i['description'] }}</div>
                  @foreach ($i['modifiers'] as $m)<div class="text-xs" style="color:var(--text-muted)">- {{ $m }}</div>@endforeach
                  @foreach ($i['followers'] as $f)<div class="text-xs" style="color:var(--text-muted)">{{ $f['role'] === 'instruction' ? '~ ' . $f['description'] : '+ ' . Q::show($f['quantity_active']) . ' × ' . $f['description'] }}</div>@endforeach
                </td>
                <td class="px-2 py-2 text-right tabular-nums">{{ Q::show($i['quantity_sent']) }}</td>
                <td class="px-2 py-2 text-right tabular-nums {{ Q::cmp($i['quantity_active'], $i['quantity_sent']) < 0 ? 'font-semibold text-red-700' : '' }}">{{ Q::show($i['quantity_active']) }}</td>
                <td class="px-2 py-2 text-xs">
                  <div>{{ $statusText[$i['status']] ?? $i['status'] }} · {{ Q::show($i['qty_started']) }} started · {{ Q::show($i['qty_ready']) }} ready</div>
                  @if ($i['acknowledged'])<div style="color:var(--text-muted)">ack {{ $i['acknowledged']['by'] }} {{ $t($i['acknowledged']['at']) }}</div>@endif
                  @if ($i['prep_started'])<div style="color:var(--text-muted)">started {{ $i['prep_started']['by'] }} {{ $t($i['prep_started']['at']) }}</div>@endif
                  @if ($i['ready'])<div style="color:var(--text-muted)">ready {{ $i['ready']['by'] }} {{ $t($i['ready']['at']) }}</div>@endif
                </td>
                <td class="px-2 py-2 text-xs">
                  @if ($i['void'] && ($i['void']['state'] ?? 'none') !== 'none')<div class="text-red-700">{{ ['partial' => 'Partly voided in Quinos (' . Q::show($i['void']['voided'] ?? 0) . ' voided)', 'full' => 'Voided in Quinos', 'bill_void' => 'Whole bill voided', 'unavailable' => 'Voids cannot be seen (no sales-line link)'][$i['void']['state']] ?? $i['void']['state'] }}{{ ! empty($i['void']['reason']) ? ' (' . $i['void']['reason'] . ')' : '' }}</div>@endif
                  @if ($i['cancel'])<div>notice {{ $i['cancel']['notice'] }}{{ $i['cancel']['ack_at'] ? ', confirmed ' . $t($i['cancel']['ack_at']) : '' }}</div>@endif
                  @if (in_array($i['moved']['state'] ?? 'none', ['reliable', 'uncertain', 'weak'], true))<div class="{{ ($i['moved']['state'] ?? '') === 'reliable' ? 'text-sky-700' : 'text-amber-700' }}">{{ $i['moved']['note'] }}</div>@endif
                  @if (! $i['void'] || (($i['void']['state'] ?? 'none') === 'none' && ! $i['cancel'] && ($i['moved']['state'] ?? 'none') === 'none'))<span style="color:var(--text-muted)">none observed</span>@endif
                </td>
                <td class="px-2 py-2 text-xs">
                  <div>at send: {{ $station?->code ?? 'unassigned' }} ({{ $i['routing']['status'] ?? '—' }})</div>
                  <div style="color:var(--text-muted)">now: {{ $i['routing']['current_stations'] ? implode(', ', $i['routing']['current_stations']) : 'no prepare mapping' }}</div>
                  @if ($i['routing']['note'])<div class="text-amber-700">{{ $i['routing']['note'] }}</div>@endif
                </td>
                <td class="px-2 py-2 text-xs">
                  @foreach ($i['blocks'] as $b)<div class="text-red-700">Blocked: {{ $b }}</div>@endforeach
                  @foreach ($i['reviews'] as $r)<div class="text-indigo-700">Review: {{ $r }}</div>@endforeach
                  @if ($i['blocks'] === [] && $i['reviews'] === [])<span class="text-green-700">Eligible</span>@endif
                </td>
              </tr>
            @empty
              <tr><td colspan="8" class="px-2 py-3" style="color:var(--text-muted)">No lines at this station.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <div class="mt-3 flex flex-wrap items-center gap-2">
        <label class="text-xs" for="rc-method" style="color:var(--text-muted)">Method</label>
        <select id="rc-method" name="method" class="{{ $field }} w-auto" style="{{ $fieldStyle }}">
          @foreach (R::METHODS as $k => $v)<option value="{{ $k }}" @selected(request('method', R::PREFERRED_METHOD) === $k)>{{ $v }}</option>@endforeach
        </select>
        <button class="min-h-11 rounded-xl border px-4 py-2 text-sm font-medium hover:bg-gray-50" style="border-color:var(--card-border)">Preview selected lines</button>
        <span class="text-xs" style="color:var(--text-muted)">A preview reads the current evidence; a request is checked against it again.</span>
      </div>
    </x-kitchen.section>
  </form>

  {{-- Preview and request --}}
  @if ($preview)
    <x-kitchen.section title="Preview and request" hint="The request is accepted only if the evidence is unchanged since this preview.">
      <div class="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
        <div class="space-y-3 text-sm">
          @if (! $a['can_request'])
            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-red-800">Not possible: {{ implode(' ', $service->blockTexts($a)) }}</div>
          @endif
          @if ($a['requires_review'])
            <div class="rounded-xl border border-indigo-200 bg-indigo-50 px-3 py-2 text-indigo-900"><strong>Supervisor review required before authorisation.</strong>
              <ul class="list-disc pl-5">@foreach ($a['review_reasons'] as $r)<li>{{ $r }}</li>@endforeach</ul></div>
          @endif
          @if ($active->isNotEmpty())
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-amber-900">In progress for this send: {{ $active->pluck('reference')->implode(', ') }}. Overlapping lines are refused.</div>
          @endif
          @if ($overlapDelivered->isNotEmpty())
            <div role="alert" class="rounded-xl border border-orange-300 bg-orange-50 px-3 py-2 text-orange-900"><strong>Already recovered:</strong>
              {{ collect($overlapDelivered)->map(fn ($d) => $d->reference . ' (' . R::STATUSES[$d->status] . ', ' . ($d->handed_off_at ? 'handed off ' . $t($d->handed_off_at) : 'authorised ' . $t($d->authorised_at)) . ')')->implode(', ') }}.
              A repeat needs a new reason and explicit authorisation.</div>
            @if ($cooldownLeft > 0)
              <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-red-800"><strong>Two-minute cooldown:</strong> the last copy was {{ $t($cooldownLast) }}.
                Another copy is possible in {{ $cooldownLeft }} s{{ $can['override'] ? ', or sooner with a cooldown override and its own reason (audited).' : '. Only a supervisor with the cooldown override permission can request one sooner.' }}
                Nothing is retried automatically.</div>
            @endif
          @endif

          @if ($can['request'] && $inScope && $a['can_request'])
            <form method="POST" action="{{ route('kitchen.recovery.store', [$order->id, $stationKey]) }}" class="space-y-3">@csrf
              @foreach ($a['selected'] as $id)<input type="hidden" name="lines[]" value="{{ $id }}">@endforeach
              <input type="hidden" name="preview_hash" value="{{ $a['hash'] }}"><input type="hidden" name="request_id" value="{{ $requestId }}">
              <input type="hidden" name="method" value="{{ request('method', R::PREFERRED_METHOD) }}">
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div><label for="rc-reason" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
                  <select id="rc-reason" name="reason_code" required class="{{ $field }}" style="{{ $fieldStyle }}">@foreach (R::REASONS as $k => $v)<option value="{{ $k }}" @selected(old('reason_code') === $k)>{{ $v }}</option>@endforeach</select></div>
                <div><label for="rc-exception" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Link exception or incident (optional)</label>
                  <select id="rc-exception" name="exception_id" class="{{ $field }}" style="{{ $fieldStyle }}"><option value="">None — not needed to request a recovery</option>
                    @foreach ($exceptions as $e)<option value="{{ $e->id }}" @selected((string) old('exception_id', $linkException) === (string) $e->id)>{{ $e->reference }} · {{ mb_strimwidth($e->title, 0, 60, '…') }}</option>@endforeach</select></div>
              </div>
              <div><label for="rc-text" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">What happened (who reported it, what is missing)</label>
                <textarea id="rc-text" name="reason_text" required minlength="5" maxlength="500" rows="3" class="{{ $field }}" style="{{ $fieldStyle }}">{{ old('reason_text') }}</textarea></div>
              @if ($overlapDelivered->isNotEmpty())
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="repeat" value="1" class="mt-0.5 h-5 w-5"> <span>I request a <strong>repeat</strong> recovery on purpose. My reason above is new and explains why the earlier copy did not resolve it.</span></label>
                @if ($cooldownLeft > 0 && $can['override'])
                  <div class="space-y-2 rounded-xl border border-red-200 p-3">
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="override_cooldown" value="1" class="mt-0.5 h-5 w-5"> <span>I <strong>override the two-minute cooldown</strong> as a supervisor. This is recorded in the audit log; another supervisor still authorises the copy.</span></label>
                    <div><label for="rc-override" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Reason for the override (at least 10 characters)</label>
                      <input id="rc-override" name="override_reason" minlength="10" maxlength="255" class="{{ $field }}" style="{{ $fieldStyle }}" value="{{ old('override_reason') }}"></div>
                  </div>
                @endif
              @endif
              <button class="min-h-11 rounded-xl bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-800">Request recovery</button>
              <p class="text-[11px]" style="color:var(--text-muted)">The request goes to a supervisor. Nothing is printed until it is authorised, and the evidence is checked again then.</p>
            </form>
          @elseif (! $can['request'])
            <p class="text-xs" style="color:var(--text-muted)">You can view this send but not request a recovery.</p>
          @elseif (! $inScope)
            <p class="text-xs" style="color:var(--text-muted)">You can request recoveries only for stations you work at.</p>
          @endif
        </div>
        <div>
          @if (request('method', R::PREFERRED_METHOD) === 'portal_ticket')
            <div class="mb-2 flex gap-2 text-xs">
              @foreach ([58, 80] as $w)<a class="underline" target="_blank" rel="noopener" href="{{ route('kitchen.recovery.preview', [$order->id, $stationKey, 'lines' => $a['selected'], 'width' => $w]) }}">{{ $w }} mm preview</a>@endforeach
            </div>
            <iframe title="Recovery ticket preview (80 mm)" src="{{ route('kitchen.recovery.preview', [$order->id, $stationKey, 'lines' => $a['selected'], 'width' => 80]) }}"
              class="w-full rounded-xl border bg-gray-100" style="height:34rem;border-color:var(--card-border)"></iframe>
          @else
            <div class="rounded-xl border px-3 py-2 text-sm" style="border-color:var(--card-border)">
              <strong>Quinos native reprint.</strong> After authorisation, a staff member presses Reprint for these lines on the POS (Quinos prints its own <code>*** REPRINT ***</code> copy to the normal printers).
              The portal records the request and who released it; it never invokes Quinos. A collected Quinos "Reprint order" entry can then be linked as system evidence. Neither proves that paper came out.
            </div>
          @endif
        </div>
      </div>
    </x-kitchen.section>
  @endif

  {{-- History --}}
  <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
    <x-kitchen.section title="Recovery attempts for this send and station" :count="$attempts->count()" :hint="$case ? 'Case ' . $case->reference : 'No recovery case yet'">
      <ul class="divide-y" style="border-color:var(--card-border)">
        @forelse ($attempts as $x)
          <li class="flex flex-wrap items-start justify-between gap-2 py-2 text-sm">
            <div><a class="font-mono font-medium underline" href="{{ route('kitchen.recovery.attempt', $x->id) }}">{{ $x->reference }}</a>
              <span class="text-xs" style="color:var(--text-muted)">{{ R::METHODS[$x->method] }}{{ $x->is_repeat ? ' · repeat' : '' }}</span>
              <div class="text-xs" style="color:var(--text-muted)">{{ R::REASONS[$x->reason_code] ?? $x->reason_code }} · {{ $x->requester?->name }} {{ $t($x->requested_at) }}{{ $x->authoriser ? ' · authorised by ' . $x->authoriser->name : '' }}</div></div>
            @include('kitchen.recovery._status', ['status' => $x->status])
          </li>
        @empty
          <li class="py-2 text-sm" style="color:var(--text-muted)">None.</li>
        @endforelse
      </ul>
    </x-kitchen.section>
    <x-kitchen.section title="Related exceptions and incidents" :count="$exceptions->count()" hint="Recovery status is separate: a recovery never resolves an exception by itself.">
      <ul class="divide-y" style="border-color:var(--card-border)">
        @forelse ($exceptions as $e)
          <li class="py-2 text-sm">
            @if ($can['exceptions'])<a class="font-mono underline" href="{{ route('kitchen.exceptions.show', $e->id) }}">{{ $e->reference }}</a>@else<span class="font-mono">{{ $e->reference }}</span>@endif
            <x-kitchen.status :status="$e->status" /> <span class="font-mono text-[11px]" style="color:var(--text-muted)">{{ $e->code }}</span>
            <div class="text-xs" style="color:var(--text-muted)">{{ $e->title }}</div>
          </li>
        @empty
          <li class="py-2 text-sm" style="color:var(--text-muted)">None.</li>
        @endforelse
      </ul>
      @if ($reprints->isNotEmpty())
        <div class="mt-3 text-xs"><div class="font-medium">Quinos reprint requests observed for this bill</div>
          @foreach ($reprints as $ev)<div style="color:var(--text-muted)">{{ $t($ev->source_at) }} · {{ $ev->terminal ?? 'terminal ?' }} · Reprint order {{ Q::show($ev->quantity) }} {{ \App\Services\Kitchen\Privacy\QuinosText::instance()->activityItem($ev->description_raw, $ev->event_type, $ev->item_description) }}</div>@endforeach
          <div class="mt-1" style="color:var(--text-muted)">A Quinos reprint request is not evidence that paper came out.</div></div>
      @endif
    </x-kitchen.section>
  </div>
</div>
@endsection
