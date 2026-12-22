@extends('layouts.app')

@php
  use App\Services\Kitchen\Monitor\Quantity as Q;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $t = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('H:i:s') : '—';
  // Same format as the live screens (kitchen-monitor.js fmtDuration).
  $dur = fn ($s) => match (true) {
      $s === null => '—',
      $s < 0 => 'before',
      $s < 60 => $s . 's',
      $s < 3600 => intdiv($s, 60) . 'm ' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT) . 's',
      default => intdiv($s, 3600) . 'h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm',
  };
  $statusLabel = ['pending' => 'Awaiting ack', 'acknowledged' => 'Acknowledged', 'preparing' => 'Preparing', 'ready' => 'Ready'];
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Station history" icon="grid" :back="route('kitchen.monitor')" back-label="Live monitor"
    subtitle="Ready, cancelled and in-progress work by day. Cards hidden from the live screens are listed here; nothing is deleted. Portal-observed times are shown apart from Quinos terminal times." />

  <form method="GET" class="{{ $card }} grid grid-cols-2 gap-3 p-4 sm:grid-cols-5" style="{{ $cardStyle }}">
    <div>
      <label for="kh-station" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Station</label>
      <select id="kh-station" name="station" class="{{ $field }}" style="{{ $fieldStyle }}">
        @if ($stations->count() > 1)<option value="">All my stations</option>@endif
        @foreach ($stations as $s)<option value="{{ $s->id }}" @selected($stationId === $s->id)>{{ $s->code }} · {{ $s->name }}</option>@endforeach
      </select>
    </div>
    <div>
      <label for="kh-date" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Day (display eligibility)</label>
      <input id="kh-date" type="date" name="date" value="{{ $date }}" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div>
      <label for="kh-status" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Show</label>
      <select id="kh-status" name="status" class="{{ $field }}" style="{{ $fieldStyle }}">
        @foreach (['ready' => 'Ready', 'preparing' => 'Preparing', 'cancelled' => 'Cancelled after sending', 'review' => 'Pending supervisor review'] + ($canRecovery ? ['recovery' => 'With a recovery attempt'] : []) + ['all' => 'All acknowledged'] as $k => $v)
          <option value="{{ $k }}" @selected($status === $k)>{{ $v }}</option>
        @endforeach
      </select>
    </div>
    <div>
      <label for="kh-q" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Item</label>
      <input id="kh-q" name="q" value="{{ $q }}" maxlength="80" placeholder="Item name" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div class="flex items-end">
      <button type="submit" class="w-full rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-700">Show</button>
    </div>
  </form>

  <div class="{{ $card }} overflow-x-auto" style="{{ $cardStyle }}">
    <table class="min-w-full text-sm">
      <caption class="sr-only">Station work items</caption>
      <thead class="text-left text-xs" style="color:var(--text-muted)">
        <tr class="border-b" style="border-color:var(--card-border)">
          <th scope="col" class="px-3 py-2 font-medium">Order</th>
          <th scope="col" class="px-3 py-2 font-medium">Item</th>
          <th scope="col" class="px-3 py-2 font-medium">Status</th>
          <th scope="col" class="px-3 py-2 font-medium" title="Quinos terminal clock">Sent (Quinos)</th>
          <th scope="col" class="px-3 py-2 font-medium" title="Portal clock">Display</th>
          <th scope="col" class="px-3 py-2 font-medium" title="First station screen that received it (not an acknowledgement)">Screen</th>
          <th scope="col" class="px-3 py-2 font-medium">Acknowledged</th>
          <th scope="col" class="px-3 py-2 font-medium">Started</th>
          <th scope="col" class="px-3 py-2 font-medium">Ready</th>
          <th scope="col" class="px-3 py-2 font-medium text-right">Ack wait</th>
          <th scope="col" class="px-3 py-2 font-medium text-right">Preparation</th>
          <th scope="col" class="px-3 py-2 font-medium text-right">Total</th>
          <th scope="col" class="px-3 py-2 font-medium">Cancellation</th>
          @if ($canRecovery)<th scope="col" class="px-3 py-2 font-medium" title="Recovery attempts for this item (Recovery Centre). Nothing here prints or requests anything.">Recovery</th>@endif
        </tr>
      </thead>
      <tbody>
        @forelse ($rows as $r)
          @php($w = $r['w'])
          <tr class="border-b align-top" style="border-color:var(--card-border); color:var(--text-primary)">
            <td class="whitespace-nowrap px-3 py-2">
              <div class="font-medium">{{ $r['order']?->table_name_at_send ? trim($r['order']->table_name_at_send) : 'No table' }} @if ($r['order']?->order_no)<span class="font-mono text-xs" style="color:var(--text-muted)">#{{ $r['order']->order_no }}</span>@endif</div>
              <div class="text-xs" style="color:var(--text-muted)">
                @if ($r['order']?->quinos_sales_id_at_send)
                  @if ($canInvestigate)<a class="underline" href="{{ route('kitchen.investigation.show', $r['order']->quinos_sales_id_at_send) }}">Bill {{ $r['order']->quinos_sales_id_at_send }}</a>@else Bill {{ $r['order']->quinos_sales_id_at_send }}@endif
                @endif
                @if (in_array($r['evidence']['moved']['state'] ?? 'none', ['reliable', 'uncertain'], true)) · <span class="{{ $r['evidence']['moved']['state'] === 'reliable' ? 'text-sky-700' : 'text-amber-700' }}">{{ $r['evidence']['moved']['state'] === 'reliable' ? 'moved to bill ' . $r['evidence']['moved']['bill'] : 'movement uncertain' }}</span>@endif
              </div>
            </td>
            <td class="px-3 py-2">
              <div>{{ Q::show($r['line']?->quantity_sent) }} × {{ $r['line']?->description }}</div>
              <div class="text-xs tabular-nums" style="color:var(--text-muted)">active {{ Q::show($r['evidence']['active'] ?? null) }} · started {{ Q::show($w->qty_started) }} · ready {{ Q::show($w->qty_ready) }}</div>
              @if ($w->needs_review)<div class="text-xs text-amber-700">Review: {{ $w->review_reason }}</div>@endif
            </td>
            <td class="whitespace-nowrap px-3 py-2">
              @if (isset($r['evidence']['active']) && (float) $r['evidence']['active'] <= 0)
                <div class="font-medium text-red-700">Cancelled</div>
                <div class="text-xs" style="color:var(--text-muted)">recorded: {{ strtolower($statusLabel[$w->status] ?? $w->status) }}</div>
              @else
                {{ $statusLabel[$w->status] ?? $w->status }}
              @endif
            </td>
            <td class="whitespace-nowrap px-3 py-2 tabular-nums" style="color:var(--text-muted)">{{ $t($r['line']?->source_created_at) }}</td>
            <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $t($w->eligible_at) }}<div class="text-xs" style="color:var(--text-muted)">{{ $w->timing_basis }}</div></td>
            <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $t($w->screen_seen_at) }}</td>
            <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $t($w->acknowledged_at) }}<div class="text-xs" style="color:var(--text-muted)">{{ $r['names']['ack'] }}</div></td>
            <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $t($w->prep_started_at) }}<div class="text-xs" style="color:var(--text-muted)">{{ $r['names']['start'] }}</div></td>
            <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $t($w->ready_at) }}
              @if ($w->first_ready_at && (! $w->ready_at || $w->first_ready_at->ne($w->ready_at)))<div class="text-xs" style="color:var(--text-muted)">first portion {{ $t($w->first_ready_at) }}</div>@endif
              <div class="text-xs" style="color:var(--text-muted)">{{ $r['names']['ready'] }}</div></td>
            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $dur($r['ack_wait']) }}</td>
            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $dur($r['prep']) }}</td>
            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $dur($r['total']) }}</td>
            <td class="px-3 py-2 text-xs">
              @if ($w->cancel_observed_at)
                <div class="text-red-700">Observed {{ $t($w->cancel_observed_at) }} · {{ Q::show($w->cancel_notice_qty) }} active</div>
                <div style="color:var(--text-muted)">{{ match ($w->cancel_notice) { 'acknowledged' => 'confirmed ' . $t($w->cancel_ack_at) . ' by ' . $r['names']['cancel'], 'required' => 'NOT confirmed', 'automatic' => 'before work began', default => '—' } }}</div>
              @else
                <span style="color:var(--text-muted)">—</span>
              @endif
            </td>
            @if ($canRecovery)
              <td class="px-3 py-2 text-xs">
                @forelse ($r['recovery'] as $a)
                  <div><a class="underline whitespace-nowrap" href="{{ $a['url'] }}">{{ $a['reference'] }}</a> <span @class(['text-amber-800' => in_array($a['group'], ['pending', 'authorised', 'outcome_unknown'], true)])>{{ $a['label'] }}</span></div>
                @empty
                  <span style="color:var(--text-muted)">—</span>
                @endforelse
                @if ($r['recovery_url'])<a class="underline whitespace-nowrap" style="color:var(--text-muted)" href="{{ $r['recovery_url'] }}">Recovery Centre</a>@endif
              </td>
            @endif
          </tr>
        @empty
          <tr><td colspan="{{ $canRecovery ? 14 : 13 }}" class="px-3 py-8 text-center" style="color:var(--text-muted)">Nothing for this day and filter.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
  {{ $page->links() }}

  <p class="text-xs" style="color:var(--text-muted)">
    Ack wait = acknowledgement − display eligibility; Preparation = ready − preparation start; Total = ready − display eligibility. All three use the portal clock.
    "Sent (Quinos)" is the POS terminal clock and is never mixed into these durations. A screen receipt is not an acknowledgement, and nothing here is proof that a ticket printed.
  </p>
</div>
@endsection
