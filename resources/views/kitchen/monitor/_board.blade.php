{{--
  Live Kitchen Monitor board (cards). Rendered client-side from the feed: application database only.
  $big: large type and touch targets (station and display views).
--}}
@php
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 font-medium ring-1 ring-inset';
  $t = $big ? ['desc' => 'text-lg sm:text-xl', 'head' => 'text-xl sm:text-2xl', 'meta' => 'text-sm', 'chip' => 'text-xs', 'btn' => 'min-h-12 px-5 text-base']
            : ['desc' => 'text-sm', 'head' => 'text-base', 'meta' => 'text-[11px]', 'chip' => 'text-[11px]', 'btn' => 'min-h-9 px-3 text-sm'];
@endphp

{{-- Health and connection: shown above the cards, never hidden --}}
<div class="space-y-2" aria-live="polite">
  <template x-if="error">
    <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800" role="alert">
      <x-nav-icon name="alert" class="h-4 w-4 shrink-0" :plain="true" />
      <span><strong>Connection problem.</strong> <span x-text="error"></span></span>
      <span class="opacity-80" x-text="lastOk ? 'Showing what was received at ' + fmtTime(new Date(lastOk).toISOString()) + ' — not current.' : 'Nothing received yet.'"></span>
      <button type="button" @click="poll(true)" class="ml-auto rounded-lg border border-red-300 bg-white px-2.5 py-1 text-xs font-medium text-red-800 hover:bg-red-50">Retry now</button>
    </div>
  </template>
  <template x-if="!error && loaded && isStale()">
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800" role="status">
      Not refreshed for <span x-text="fmtDuration(dataAge())"></span>. The cards below may be out of date.
    </div>
  </template>
  <template x-if="health && ['stale', 'unavailable'].includes(health.collector.state)">
    <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800" role="alert">
      <strong>Kitchen data is not current.</strong>
      <span x-text="health.collector.last_success_at ? 'The last successful collection from Quinos was at ' + fmtTime(health.collector.last_success_at) + ' (' + fmtDuration(health.collector.age_seconds) + ' ago).' : 'No collection has succeeded yet.'"></span>
      New orders do not appear until collection resumes. Use the paper tickets.
    </div>
  </template>
  <template x-if="health && health.collector.state === 'delayed'">
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800" role="status">
      Quinos link delayed: last collection <span x-text="fmtTime(health.collector.last_success_at)"></span>. New orders may appear late.
    </div>
  </template>
</div>

{{-- Status strip --}}
<div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 {{ $t['meta'] }}" style="color:var(--text-muted)">
  <span class="inline-flex items-center gap-1.5">
    <span class="h-2.5 w-2.5 rounded-full" :class="error ? 'bg-red-500' : (isStale() ? 'bg-amber-500' : 'bg-green-500')" aria-hidden="true"></span>
    <span x-text="error ? 'Offline' : (isStale() ? 'Not current' : 'Live')"></span>
  </span>
  <span>Last refresh <span class="tabular-nums" x-text="lastOk ? fmtTime(new Date(lastOk).toISOString()) : '—'"></span></span>
  <span>Collection <span class="tabular-nums" x-text="health ? fmtTime(health.collector.last_success_at) : '—'"></span>
    <span x-show="health && health.collector.state !== 'live'" x-text="health ? '(' + health.collector.state + ')' : ''"></span></span>
  <span x-show="health">Coverage <span x-text="health && health.coverage.covered ? 'since ' + fmtTime(health.coverage.since) : 'interrupted'"></span></span>
  <span x-show="health && health.config.state !== 'fresh'" class="text-amber-700">Configuration evidence <span x-text="health ? health.config.state : ''"></span></span>
  <span class="ml-auto">Refresh every <span x-text="refresh"></span> s · <span x-text="'source: portal database'"></span></span>
</div>

{{-- Counts --}}
<div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
  @foreach ([['waiting', 'Waiting (all)', ''], ['warning', 'Waiting long', 'text-amber-700'], ['overdue', 'Overdue', 'text-red-700'], ['untimed', 'Time unknown', ''], ['scheduled', 'Scheduled', 'text-sky-700'], ['acknowledged', 'Acknowledged', 'text-green-700']] as [$k, $label, $tone])
    <div class="rounded-2xl border bg-white px-3 py-2 shadow-sm" style="border-color:var(--card-border)">
      <div class="{{ $t['meta'] }}" style="color:var(--text-muted)">{{ $label }}</div>
      <div class="{{ $big ? 'text-2xl' : 'text-lg' }} font-semibold tabular-nums {{ $tone }}" style="{{ $tone ? '' : 'color:var(--text-primary)' }}" x-text="counts().{{ $k }}">0</div>
    </div>
  @endforeach
</div>

<template x-if="truncated">
  <p class="text-xs text-amber-700">Showing the oldest <span x-text="cards.length"></span> of <span x-text="cardTotal"></span> cards. Filter by station or search to see the rest.</p>
</template>

{{-- Cards --}}
<div class="grid grid-cols-1 gap-3 {{ $big ? 'md:grid-cols-2 xl:grid-cols-3 min-[137.5rem]:grid-cols-4' : 'md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 min-[137.5rem]:grid-cols-5' }}"
  :class="notCurrent() ? 'opacity-60 saturate-50' : ''">
  <template x-for="card in visibleCards()" :key="card.key">
    <article class="flex min-w-0 flex-col rounded-2xl border bg-white shadow-sm transition"
      :class="{
        'border-red-400 ring-2 ring-red-400/60': cardState(card) === 'overdue',
        'border-amber-400 ring-2 ring-amber-300/60': cardState(card) === 'warning',
        'border-dashed opacity-80': cardState(card) === 'scheduled',
        'opacity-70': ['acknowledged', 'cancelled'].includes(cardState(card)),
      }" style="border-color:var(--card-border)" :aria-label="'Order ' + (card.order ? (card.order.table || '') : '') + ', ' + stateLabel(cardState(card))">
      <header class="flex items-start justify-between gap-2 border-b px-4 py-3" style="border-color:var(--card-border)">
        <div class="min-w-0">
          <div class="flex flex-wrap items-baseline gap-x-2">
            <h3 class="{{ $t['head'] }} font-semibold" style="color:var(--text-primary)" x-text="card.order && card.order.table ? card.order.table.trim() : 'No table'"></h3>
            <span class="{{ $t['meta'] }} font-mono" style="color:var(--text-muted)" x-show="card.order && card.order.order_no" x-text="'#' + (card.order ? card.order.order_no : '')"></span>
            <span class="{{ $t['meta'] }} text-amber-700" x-show="card.order && card.order.table_now && card.order.table_now.trim() !== (card.order.table || '').trim()"
              x-text="card.order ? 'now ' + (card.order.table_now || '').trim() : ''"></span>
          </div>
          <div class="{{ $t['meta'] }} mt-0.5" style="color:var(--text-muted)">
            <span x-text="card.order ? 'Bill ' + card.order.bill : 'Bill unknown'"></span>
            <template x-if="card.order && card.order.send_count > 1">
              <span class="ml-1 font-medium text-sky-700" x-text="'· send ' + card.order.send_seq + ' of ' + card.order.send_count + (card.order.send_seq > 1 ? ' (additional order)' : '')"></span>
            </template>
            <span x-show="card.order && card.order.type" x-text="card.order ? '· ' + card.order.type : ''"></span>
          </div>
          @if (! $big)
            <div class="mt-1" x-show="card.station || card.unassigned">
              <span class="{{ $chip }} {{ $t['chip'] }}" :class="card.unassigned ? 'bg-red-50 text-red-700 ring-red-200' : 'bg-white ring-gray-300'"
                x-text="card.unassigned ? 'Not assigned to a station' : (card.station.code + ' · ' + card.station.name)"></span>
            </div>
          @endif
        </div>
        <div class="shrink-0 text-right">
          <span class="{{ $chip }} {{ $t['chip'] }}" :class="{
              'bg-red-50 text-red-700 ring-red-300': cardState(card) === 'overdue',
              'bg-amber-50 text-amber-800 ring-amber-300': cardState(card) === 'warning',
              'bg-green-50 text-green-700 ring-green-200': ['normal', 'acknowledged'].includes(cardState(card)),
              'bg-sky-50 text-sky-700 ring-sky-200': cardState(card) === 'scheduled',
              'bg-gray-100 text-gray-700 ring-gray-300': ['untimed', 'cancelled'].includes(cardState(card)),
            }" x-text="stateLabel(cardState(card))"></span>
          <div class="{{ $big ? 'text-2xl' : 'text-base' }} mt-1 font-semibold tabular-nums" style="color:var(--text-primary)"
            x-show="['normal', 'warning', 'overdue'].includes(cardState(card))" x-text="fmtDuration(cardElapsed(card))"></div>
        </div>
      </header>

      <div class="{{ $t['meta'] }} flex flex-wrap gap-x-3 gap-y-0.5 px-4 pt-2" style="color:var(--text-muted)">
        <span>Sent <span class="tabular-nums" x-text="card.order ? fmtTime(card.order.sent_at) : '—'"></span> <span class="opacity-70">(terminal clock)</span></span>
        <span>Display <span class="tabular-nums" x-text="fmtTime(card.eligible_at)"></span></span>
      </div>

      <ul class="flex-1 space-y-2 px-4 py-3">
        <template x-for="item in card.items" :key="item.work_item_id">
          <li class="rounded-xl" :class="liveState(item, card) === 'cancelled' ? 'opacity-70' : ''">
            <div class="flex items-start gap-2">
              <div class="min-w-0 flex-1">
                <div class="{{ $t['desc'] }} font-medium leading-snug" style="color:var(--text-primary)">
                  <span class="tabular-nums font-semibold" :class="item.void.state === 'partial' ? 'text-amber-700' : ''"
                    x-text="item.void.state === 'partial' ? qty(item.quantity_sent) + ' → ' + qty(item.quantity_effective) : qty(item.quantity_sent)"></span>
                  <span>×</span>
                  <span :class="['full', 'bill_void'].includes(item.void.state) ? 'line-through' : ''" x-text="item.description"></span>
                </div>
                <template x-if="['full', 'bill_void'].includes(item.void.state)">
                  <div class="{{ $t['chip'] }} mt-0.5 font-semibold text-red-700" x-text="(item.state === 'acknowledged' || item.ack) ? 'VOID: STOP — voided after acknowledgement' : (item.void.state === 'bill_void' ? 'VOID — whole bill voided in Quinos' : 'VOID — do not prepare')"></div>
                </template>
                <template x-if="item.void.state === 'partial'">
                  <div class="{{ $t['chip'] }} mt-0.5 font-semibold text-amber-700" x-text="'QTY CHANGED ' + qty(item.quantity_sent) + ' → ' + qty(item.quantity_effective) + ' (voided in Quinos)'"></div>
                </template>
                <template x-if="item.modifiers.length">
                  <ul class="{{ $t['meta'] }} mt-0.5 space-y-0.5" style="color:var(--text-primary)">
                    <template x-for="(m, mi) in item.modifiers" :key="mi"><li class="pl-3" x-text="'· ' + m"></li></template>
                  </ul>
                </template>
                <template x-for="child in item.children" :key="child.work_item_id">
                  <div class="{{ $t['meta'] }} mt-0.5 pl-3" style="color:var(--text-primary)">
                    <span x-text="'+ ' + qty(child.quantity_sent) + ' × ' + child.description" :class="['full', 'bill_void'].includes(child.void.state) ? 'line-through' : ''"></span>
                    <span class="opacity-60">(own kitchen line)</span>
                  </div>
                </template>
                <template x-for="ins in item.instructions" :key="ins.work_item_id">
                  <div class="{{ $t['meta'] }} mt-0.5 pl-3 italic text-sky-800" x-text="'Note: ' + ins.description"></div>
                </template>
                <div class="mt-1 flex flex-wrap gap-1">
                  <template x-if="item.kind === 'instruction'"><span class="{{ $chip }} {{ $t['chip'] }} bg-sky-50 text-sky-700 ring-sky-200">instruction</span></template>
                  <template x-if="item.routing.uncertain"><span class="{{ $chip }} {{ $t['chip'] }} bg-amber-50 text-amber-800 ring-amber-200" :title="item.routing.note || ''"
                    x-text="'Routing uncertain' + (item.routing.status && item.routing.status !== 'exact' ? ' · ' + item.routing.status : '')"></span></template>
                  <template x-if="item.timing_basis === 'outside_coverage'"><span class="{{ $chip }} {{ $t['chip'] }} bg-gray-100 text-gray-700 ring-gray-300">sent while monitoring was interrupted</span></template>
                  <template x-if="item.timing_basis === 'scheduled' && liveState(item, card) === 'scheduled'"><span class="{{ $chip }} {{ $t['chip'] }} bg-sky-50 text-sky-700 ring-sky-200"
                    x-text="'shows in ' + fmtDuration(-elapsed(item)) + ' (Quinos preparation time)'"></span></template>
                  <template x-if="item.void.state === 'unavailable'"><span class="{{ $chip }} {{ $t['chip'] }} bg-gray-100 text-gray-600 ring-gray-300" title="No sales-line link: voids cannot be detected">voids not visible</span></template>
                  <template x-if="item.quinos_completed_at"><span class="{{ $chip }} {{ $t['chip'] }} bg-gray-100 text-gray-700 ring-gray-300" x-text="'bumped on a Quinos screen ' + fmtTime(item.quinos_completed_at)"></span></template>
                </div>
                <template x-if="item.ack">
                  <div class="{{ $t['meta'] }} mt-1 text-green-700" x-text="'✓ Acknowledged by ' + (item.ack.mine ? 'you' : item.ack.by) + ' at ' + fmtTime(item.ack.at)"></div>
                </template>
              </div>
              <template x-if="canAck && item.ackable && card.ackable_ids.length > 1">
                <button type="button" class="{{ $t['btn'] }} shrink-0 rounded-xl border bg-white font-medium transition hover:bg-gray-50 active:scale-95 disabled:opacity-50"
                  style="border-color:var(--card-border); color:var(--text-primary)" :disabled="!!pending[item.work_item_id]"
                  @click="ack([item.work_item_id], 'item', 'i' + item.work_item_id)" :aria-label="'Acknowledge ' + item.description">
                  <span x-text="pending[item.work_item_id] ? 'Saving…' : 'Ack'"></span>
                </button>
              </template>
            </div>
          </li>
        </template>
      </ul>

      <footer class="flex flex-wrap items-center gap-2 border-t px-4 py-3" style="border-color:var(--card-border)"
        x-show="(canAck && card.ackable_ids.length) || card.links.investigation || card.links.exceptions || (card.order && card.order.void_sends.length)">
        <template x-if="card.order && card.order.void_sends.length">
          <span class="{{ $t['meta'] }} w-full text-red-700" x-text="'Void send(s) on this bill: ' + card.order.void_sends.map(v => qty(v.quantity) + ' × ' + v.description).join(', ')"></span>
        </template>
        <template x-if="canAck && card.ackable_ids.length">
          <button type="button" class="{{ $t['btn'] }} rounded-xl bg-green-600 font-semibold text-white shadow-sm transition hover:bg-green-700 active:scale-95 disabled:opacity-50"
            :disabled="card.ackable_ids.every(id => pending[id])" @click="ack(card.ackable_ids, 'order', 'c' + card.key)">
            <span x-text="card.ackable_ids.every(id => pending[id]) ? 'Saving…' : (card.ackable_ids.length > 1 ? 'Acknowledge order (' + card.ackable_ids.length + ')' : 'Acknowledge')"></span>
          </button>
        </template>
        <a x-show="card.links.investigation" :href="card.links.investigation" class="{{ $t['meta'] }} ml-auto underline" style="color:var(--text-muted)">Investigate bill</a>
        <a x-show="card.links.exceptions" :href="card.links.exceptions" class="{{ $t['meta'] }} underline" style="color:var(--text-muted)">Exceptions</a>
      </footer>
    </article>
  </template>
</div>

<template x-if="loaded && visibleCards().length === 0">
  <div class="rounded-2xl border bg-white px-4 py-10 text-center shadow-sm" style="border-color:var(--card-border)">
    <p class="{{ $big ? 'text-lg' : 'text-sm' }} font-medium" style="color:var(--text-primary)">No orders waiting.</p>
    <p class="mt-1 text-xs" style="color:var(--text-muted)" x-text="notCurrent() ? 'But the data is not current: check the banner above.' : 'New orders appear here within seconds of being collected from Quinos.'"></p>
  </div>
</template>
<template x-if="!loaded && !error">
  <p class="py-10 text-center text-sm" style="color:var(--text-muted)">Loading…</p>
</template>

{{-- Notices (acknowledgement conflicts and failures) --}}
<div class="pointer-events-none fixed inset-x-0 bottom-4 z-50 flex flex-col items-center gap-2 px-4" aria-live="assertive">
  <template x-for="n in notices" :key="n.id">
    <div class="pointer-events-auto max-w-md rounded-xl px-4 py-2 text-sm shadow-lg"
      :class="n.type === 'error' ? 'bg-red-600 text-white' : 'bg-green-600 text-white'" x-text="n.text"></div>
  </template>
</div>

<p class="text-[11px]" style="color:var(--text-muted)">
  Acknowledgement is recorded in the portal only. It does not change Quinos, does not bump or complete anything, and is not proof that a paper ticket printed.
  Paper tickets remain the production system.
</p>
