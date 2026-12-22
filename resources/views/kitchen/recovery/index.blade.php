@extends('layouts.app')

@php
  use App\Services\Kitchen\Recovery\RecoveryService as R;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $t = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d M H:i') : '—';
  $queueTitles = ['review' => ['Awaiting review or authorisation', 'Requested or under review. Supervisor authorisation is required before anything is printed.'],
    'handoff' => ['Authorised, not handed off', 'The document is frozen. Revalidated again before handoff.'],
    'outcome' => ['Handed off, outcome not reported', 'A handoff (or a released Quinos reprint) is not evidence that paper came out. Staff report what they saw.']];
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Recovery Centre" icon="printer"
    subtitle="Recover a lost or unreadable kitchen ticket for one send at one station: a Quinos reprint recorded by staff, or a portal recovery ticket marked REPRINT / DUPLICATE. Every request needs supervisor authorisation. Nothing here changes Quinos, creates an order or changes preparation progress." />

  <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
    <strong>Physical printing is {{ config('kitchen.recovery.physical_printing') ? 'enabled for supervised use' : 'disabled' }}.</strong>
    {{ config('kitchen.recovery.physical_printing') ? 'A person opens the browser print dialog; the server never sends anything to a printer.' : 'Recovery documents are rendered and handoffs are simulated: nothing is sent to any printer.' }}
    A recovery never needs an incident: start from a send below, from Order Investigation or from an exception.
  </div>

  <form method="GET" class="{{ $card }} grid grid-cols-2 gap-3 p-4 sm:grid-cols-4 lg:grid-cols-7" style="{{ $cardStyle }}" aria-label="Find a send">
    @foreach (['bill' => ['Bill', 'number'], 'invoice' => ['Invoice', 'number'], 'table' => ['Table', 'text'], 'order_no' => ['Order no.', 'number'], 'reference' => ['Recovery ref.', 'text']] as $k => [$label, $type])
      <div>
        <label for="rc-{{ $k }}" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">{{ $label }}</label>
        <input id="rc-{{ $k }}" name="{{ $k }}" type="{{ $type }}" value="{{ $filters[$k] ?? '' }}" class="{{ $field }}" style="{{ $fieldStyle }}" @if ($k === 'reference') placeholder="RCV-000001" @endif>
      </div>
    @endforeach
    <div>
      <label for="rc-station" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Station</label>
      <select id="rc-station" name="station" class="{{ $field }}" style="{{ $fieldStyle }}">
        <option value="">Any</option>
        @foreach ($stations as $s)<option value="{{ $s->id }}" @selected(($filters['station'] ?? null) == $s->id)>{{ $s->code }} · {{ $s->name }}</option>@endforeach
      </select>
    </div>
    <div class="flex items-end"><button class="w-full rounded-xl bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-800">Find</button></div>
    <p class="col-span-full text-[11px]" style="color:var(--text-muted)">Table, order number and station searches cover the last {{ (int) config('kitchen.recovery.search_days') }} days. A bill search also finds sends whose lines were transferred to that bill.</p>
  </form>

  @if ($results !== null)
    <x-kitchen.section title="Sends found" :count="count($results)" hint="One row per send and station. Open a row to see its evidence and request a recovery.">
      @if ($results === [])
        <p class="text-sm" style="color:var(--text-muted)">No collected kitchen send matches.</p>
      @else
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="text-left text-xs" style="color:var(--text-muted)"><tr>
              <th class="px-3 py-2 font-medium">Sent (Quinos)</th><th class="px-3 py-2 font-medium">Table · order</th><th class="px-3 py-2 font-medium">Bill</th>
              <th class="px-3 py-2 font-medium">Station</th><th class="px-3 py-2 font-medium">Lines</th><th class="px-3 py-2 font-medium">Recovery</th><th></th></tr></thead>
            <tbody>
              @foreach ($results as $r)
                <tr class="border-t" style="border-color:var(--card-border)">
                  <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $t($r['order']->source_created_at) }}</td>
                  <td class="px-3 py-2">{{ trim((string) $r['order']->table_name_at_send) ?: 'No table' }} @if ($r['order']->order_no)<span class="font-mono text-xs" style="color:var(--text-muted)">#{{ $r['order']->order_no }}</span>@endif
                    <div class="text-[11px]" style="color:var(--text-muted)">kitchen order {{ $r['order']->quinos_kitchen_order_id }}@if ($r['order']->quinos_invoice_id) · inv {{ $r['order']->quinos_invoice_id }}@endif</div></td>
                  <td class="px-3 py-2 tabular-nums">{{ $r['order']->quinos_sales_id_at_send ?? '—' }}</td>
                  <td class="px-3 py-2">{{ $r['station'] }}</td>
                  <td class="px-3 py-2 tabular-nums">{{ $r['lines'] }}</td>
                  <td class="px-3 py-2">@if ($r['latest'])<span class="font-mono text-xs">{{ $r['latest']->reference }}</span> @include('kitchen.recovery._status', ['status' => $r['latest']->status])@else<span style="color:var(--text-muted)">none</span>@endif</td>
                  <td class="px-3 py-2 text-right"><a class="whitespace-nowrap rounded-lg border px-3 py-1.5 text-xs font-medium hover:bg-gray-50" style="border-color:var(--card-border)" href="{{ route('kitchen.recovery.show', [$r['order']->id, $r['station_key']]) }}">Open</a></td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </x-kitchen.section>
  @endif

  <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
    @foreach ($queues as $q => $rows)
      <x-kitchen.section :title="$queueTitles[$q][0]" :count="$rows->count()" :hint="$queueTitles[$q][1]">
        <ul class="divide-y" style="border-color:var(--card-border)">
          @forelse ($rows as $x)
            <li class="flex items-start justify-between gap-2 py-2">
              <div class="min-w-0">
                <a class="font-mono text-sm font-medium underline" href="{{ route('kitchen.recovery.attempt', $x->id) }}">{{ $x->reference }}</a>
                <div class="text-xs" style="color:var(--text-muted)">{{ $x->recoveryCase?->station?->code ?? 'station' }} · {{ R::METHODS[$x->method] ?? $x->method }}{{ $x->is_repeat ? ' · repeat' : '' }}{{ $x->requires_review ? ' · review needed' : '' }}</div>
                <div class="text-[11px]" style="color:var(--text-muted)">{{ $x->requester?->name }} · {{ $t($x->requested_at) }}</div>
              </div>
              @include('kitchen.recovery._status', ['status' => $x->status])
            </li>
          @empty
            <li class="py-2 text-sm" style="color:var(--text-muted)">Nothing waiting.</li>
          @endforelse
        </ul>
      </x-kitchen.section>
    @endforeach
  </div>

  <x-kitchen.section title="Recent recovery attempts" :count="$recent->total()">
    <div class="overflow-x-auto">
      <table class="min-w-full text-sm">
        <thead class="text-left text-xs" style="color:var(--text-muted)"><tr><th class="px-3 py-2 font-medium">Reference</th><th class="px-3 py-2 font-medium">Station</th>
          <th class="px-3 py-2 font-medium">Method</th><th class="px-3 py-2 font-medium">Reason</th><th class="px-3 py-2 font-medium">Requested</th><th class="px-3 py-2 font-medium">Status</th></tr></thead>
        <tbody>
          @forelse ($recent as $x)
            <tr class="border-t" style="border-color:var(--card-border)">
              <td class="px-3 py-2"><a class="font-mono underline" href="{{ route('kitchen.recovery.attempt', $x->id) }}">{{ $x->reference }}</a></td>
              <td class="px-3 py-2">{{ $x->recoveryCase?->station?->code ?? '—' }}</td>
              <td class="px-3 py-2 text-xs">{{ R::METHODS[$x->method] ?? $x->method }}</td>
              <td class="px-3 py-2 text-xs">{{ R::REASONS[$x->reason_code] ?? $x->reason_code }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-xs">{{ $x->requester?->name }} · {{ $t($x->requested_at) }}</td>
              <td class="px-3 py-2">@include('kitchen.recovery._status', ['status' => $x->status])</td>
            </tr>
          @empty
            <tr><td colspan="6" class="px-3 py-3" style="color:var(--text-muted)">No recovery requested yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <div class="mt-3">{{ $recent->links() }}</div>
  </x-kitchen.section>
</div>
@endsection
