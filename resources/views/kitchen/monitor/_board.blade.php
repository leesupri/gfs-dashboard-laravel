{{--
  Live Kitchen Monitor board (cards). Rendered client-side from the feed: application database only.
  $big: large type and touch targets (station and display views).
--}}
@php
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 font-medium ring-1 ring-inset';
  $chipWrap = 'inline-flex items-center gap-1 rounded-lg px-2 py-0.5 font-medium ring-1 ring-inset';   // long text: wraps inside a narrow card
  // Phase 6E.4 (RM-19, RM-09): item names lead (16 px), the table number is the card heading, modifiers, notes and void
  // warnings ('mod') read at 13 px, metadata 12 px, compact chips 11 px; every action, tab and link is at least 44 px.
  $t = $big ? ['desc' => 'text-lg sm:text-xl', 'head' => 'text-xl sm:text-2xl', 'meta' => 'text-sm', 'mod' => 'text-base', 'chip' => 'text-xs', 'btn' => 'min-h-12 px-5 text-base', 'tab' => 'min-h-12 px-4 text-base']
            : ['desc' => 'text-base', 'head' => 'text-lg', 'meta' => 'text-xs', 'mod' => 'text-[13px]', 'chip' => 'text-[11px]', 'btn' => 'min-h-11 px-3 text-sm', 'tab' => 'min-h-11 px-3 text-sm'];
  $lnk = $t['meta'] . ' inline-flex min-h-11 items-center underline';
  // Secondary action buttons (touch targets at least 48 px on station screens).
  $sbtn = $t['btn'] . ' shrink-0 rounded-xl border bg-white font-medium transition hover:bg-gray-50 active:scale-95 disabled:opacity-50';
  $statusTabs = [['active', 'Needs action'], ['waiting', 'Waiting'], ['preparing', 'In preparation'], ['ready', 'Ready'], ['cancel_notice', 'Cancellations'], ['all', 'All']];
@endphp

{{-- Health and connection: shown above the cards, never hidden --}}
<div class="space-y-2" aria-live="polite">
  {{-- Phase 6E.2 (RM-08): the screen's own connection, in plain language. A temporary failure keeps the last cards (marked
       not current); a confirmed sign-out or removed access hides them. --}}
  <template x-if="error && !confirmedLoss()">
    <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800" role="alert">
      <x-nav-icon name="alert" class="h-4 w-4 shrink-0" :plain="true" />
      <span><strong>Screen connection lost.</strong> <span x-text="error"></span></span>
      <span x-text="lastOk ? 'The orders below were received at ' + fmtTime(new Date(lastOk).toISOString()) + ' and are not current.' : 'No orders have been received yet.'"></span>
      <span class="tabular-nums" x-show="retryIn() !== null" x-text="'Trying again in ' + retryIn() + ' s.'"></span>
      <button type="button" @click="poll(true)" class="ml-auto min-h-11 rounded-lg border border-red-300 bg-white px-3 py-1 text-sm font-medium text-red-800 hover:bg-red-50">Retry now</button>
    </div>
  </template>
  <template x-if="confirmedLoss()">
    <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
      <x-nav-icon name="alert" class="h-4 w-4 shrink-0" :plain="true" />
      <span><strong x-text="errorKind === 'session' ? 'Session expired.' : 'Access denied.'"></strong> <span x-text="error"></span></span>
      <a x-show="errorKind === 'session'" href="{{ url('/login') }}" class="ml-auto inline-flex min-h-11 items-center rounded-lg border border-red-300 bg-white px-3 py-1 text-sm font-medium text-red-800 hover:bg-red-50">Sign in</a>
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
  <template x-if="coverageInterrupted()">
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800" role="status">
      <strong>Monitoring coverage interrupted.</strong> Collection is running again, but orders sent during the gap may be missing from this screen.
    </div>
  </template>
</div>

{{-- Status strip --}}
<div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 {{ $t['meta'] }}" style="color:var(--text-muted)">
  <span class="inline-flex items-center gap-1.5">
    <span class="h-2.5 w-2.5 rounded-full" :class="connectionTone()" aria-hidden="true"></span>
    <span class="font-medium" style="color:var(--text-primary)" x-text="connection()"></span>
  </span>
  <span x-show="stationModeLabel()" class="font-medium" style="color:var(--text-primary)" :title="stationModeHint()">
    Mode: <span x-text="stationModeLabel()"></span><span class="sr-only" x-text="'. ' + stationModeHint()"></span>
  </span>
  <span>Last refresh <span class="tabular-nums" x-text="lastOk ? fmtTime(new Date(lastOk).toISOString()) : '—'"></span></span>
  <span>Collection <span class="tabular-nums" x-text="health ? fmtTime(health.collector.last_success_at) : '—'"></span>
    <span x-show="health && health.collector.state !== 'live'" x-text="health ? '(' + health.collector.state + ')' : ''"></span></span>
  <span x-show="health">Coverage <span x-text="health && health.coverage.covered ? 'since ' + fmtTime(health.coverage.since) : 'interrupted'"></span></span>
  <span x-show="health && health.config.state !== 'fresh'" class="text-amber-700">Configuration evidence <span x-text="health ? health.config.state : ''"></span></span>
  <span class="ml-auto">Refresh every <span x-text="refresh"></span> s · <span x-text="'source: portal database'"></span></span>
</div>

{{-- Counts (items; modifiers and instructions follow their item and are not counted) --}}
{{-- Phase 6E.4: eight across only from 1024 px; a long one-word label ("Cancellations") breaks instead of widening the page. --}}
<div class="grid grid-cols-4 gap-2 lg:grid-cols-8">
  @foreach ([['waiting', 'Awaiting ack', ''], ['warning', 'Waiting long', 'text-amber-700'], ['overdue', 'Overdue', 'text-red-700'], ['scheduled', 'Scheduled', 'text-sky-700'],
    ['acknowledged', 'Acknowledged', 'text-green-700'], ['preparing', 'Preparing', 'text-indigo-700'], ['ready', 'Ready', 'text-green-800'], ['cancel_notice', 'Cancellations', 'text-red-700']] as [$k, $label, $tone])
    {{-- Phase 6E.2 (RM-08): a zero is muted (no colour, normal weight) so the tiles that need attention stand out --}}
    <div class="min-w-0 rounded-2xl border bg-white px-2 py-2 shadow-sm sm:px-3" style="border-color:var(--card-border)" x-data="{ get n() { return counts().{{ $k }}; } }">
      <div class="{{ $t['meta'] }} hyphens-auto [overflow-wrap:anywhere]" style="color:var(--text-muted)">{{ $label }}</div>
      <div class="{{ $big ? 'text-2xl' : 'text-lg' }} tabular-nums" :class="n > 0 ? 'font-semibold {{ $tone }}' : 'font-normal'"
        :style="n > 0 ? '{{ $tone ? '' : 'color:var(--text-primary)' }}' : 'color:var(--text-muted)'" x-text="n">0</div>
    </div>
  @endforeach
</div>

{{-- Status filter (cards are hidden, never deleted: ready and cancelled work stays in the station history) --}}
<div class="flex flex-wrap items-center gap-2" role="group" aria-label="Show cards">
  @foreach ($statusTabs as [$k, $label])
    {{-- Phase 6E.4: the selected tab shows its green border, text and weight (an inline colour used to hide them). --}}
    <button type="button" class="{{ $t['tab'] }} rounded-xl border transition"
      :class="status === '{{ $k }}' ? 'border-green-600 bg-green-50 font-semibold text-green-800' : 'bg-white font-medium'"
      :style="status === '{{ $k }}' ? '' : 'border-color:var(--card-border); color:var(--text-primary)'"
      @click="setStatus('{{ $k }}')" :aria-pressed="status === '{{ $k }}'">{{ $label }}
      @if ($k === 'cancel_notice')<span class="ml-1 rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white" x-show="counts().cancel_notice" x-text="counts().cancel_notice"></span>@endif
    </button>
  @endforeach
  <a x-show="cfgHistory" :href="cfgHistory" class="{{ $lnk }} ml-auto" style="color:var(--text-secondary)">Station history</a>
</div>

{{-- Phase 6D: never a silent cut. Every card is on a page; live work and the oldest first. --}}
<template x-if="pages > 1">
  <nav aria-label="Card pages" class="flex flex-wrap items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
    <span role="status">Cards <span class="tabular-nums" x-text="(page - 1) * perPage + 1"></span>–<span class="tabular-nums" x-text="(page - 1) * perPage + cards.length"></span> of <span class="tabular-nums" x-text="cardTotal"></span> (page <span class="tabular-nums" x-text="page"></span> of <span class="tabular-nums" x-text="pages"></span>). Live work and the oldest first.</span>
    <span class="ml-auto flex gap-2">
      <button type="button" class="min-h-[44px] rounded-lg border border-amber-300 bg-white px-3 font-medium disabled:opacity-40" :disabled="page <= 1" @click="goPage(page - 1)">Previous</button>
      <button type="button" class="min-h-[44px] rounded-lg border border-amber-300 bg-white px-3 font-medium disabled:opacity-40" :disabled="page >= pages" @click="goPage(page + 1)">Next</button>
    </span>
  </nav>
</template>

{{-- Cards (Phase 6E.4: a section heading for screen readers, so the card headings are not a skipped level) --}}
<h2 class="sr-only">Orders</h2>
<div class="grid grid-cols-1 gap-3 {{ $big ? 'md:grid-cols-2 xl:grid-cols-3 min-[137.5rem]:grid-cols-4' : 'md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 min-[137.5rem]:grid-cols-5' }}"
  :class="notCurrent() ? 'opacity-60 saturate-50' : ''">
  <template x-for="card in visibleCards()" :key="card.key">
    <article class="flex min-w-0 flex-col rounded-2xl border bg-white shadow-sm transition"
      :class="{
        'border-red-600 ring-4 ring-red-500/70': cardState(card) === 'cancel_notice',
        'border-red-400 ring-2 ring-red-400/60': cardState(card) === 'overdue',
        'border-amber-400 ring-2 ring-amber-300/60': cardState(card) === 'warning',
        'border-dashed opacity-80': cardState(card) === 'scheduled',
        'border-green-500 ring-2 ring-green-400/50': cardState(card) === 'ready',
        'opacity-70': cardState(card) === 'cancelled' || (cardState(card) === 'acknowledged' && !tracks(card)),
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
              <span class="ml-1 font-medium text-sky-700" x-text="'· send ' + card.order.send_seq + ' of ' + card.order.send_count + (card.order.send_seq > 1 ? ' (additional order)' : '')"
                :title="'Other sends on this bill: ' + card.order.other_sends.map(o => (o.order_no ? '#' + o.order_no : 'kitchen order ' + o.quinos_kitchen_order_id) + ' ' + fmtTime(o.sent_at)).join(', ')"></span>
            </template>
            <span x-show="card.order && card.order.type" x-text="card.order ? '· ' + card.order.type : ''"></span>
          </div>
          @if (! $big)
            <div class="mt-1" x-show="card.station || card.unassigned">
              <span class="{{ $chip }} {{ $t['chip'] }}" :class="card.unassigned ? 'bg-red-50 text-red-700 ring-red-200' : 'bg-white ring-gray-300'"
                x-text="card.unassigned ? 'Not assigned to a station' : (card.station.code + ' · ' + card.station.name)"></span>
            </div>
          @endif
          <template x-if="!card.unassigned && card.items.length && card.items[0].observation_only">
            <span class="{{ $chip }} {{ $t['chip'] }} mt-1 bg-gray-50 text-gray-700 ring-gray-300" title="This station is in observation only: the portal shows what Quinos sent and still investigates missing records, but nothing is acknowledged or prepared here and no waiting time is raised.">Observation only</span>
          </template>
          <template x-if="phase4 && !card.unassigned && card.items.length && card.items[0].progress && !card.items[0].progress.tracking && !card.items[0].observation_only">
            <span class="{{ $chip }} {{ $t['chip'] }} mt-1 bg-gray-50 text-gray-700 ring-gray-300" title="These items record acknowledgement only: the station's workflow when they were created (Monitor settings apply to new work). Preparation and readiness are not tracked.">Acknowledgement only</span>
          </template>
          <template x-if="workflowNote(card)">
            <span class="{{ $chip }} {{ $t['chip'] }} mt-1 bg-white text-gray-700 ring-gray-300" title="Each item keeps the workflow mode it was created with. A change of the station setting applies to new work only." x-text="workflowNote(card)"></span>
          </template>
        </div>
        <div class="shrink-0 text-right">
          <span class="{{ $chip }} {{ $t['chip'] }}" :class="{
              'bg-red-50 text-red-700 ring-red-300': cardState(card) === 'overdue',
              'bg-amber-50 text-amber-800 ring-amber-300': cardState(card) === 'warning',
              'bg-green-50 text-green-700 ring-green-200': ['normal', 'acknowledged'].includes(cardState(card)),
              'bg-sky-50 text-sky-700 ring-sky-200': cardState(card) === 'scheduled',
              'bg-gray-100 text-gray-700 ring-gray-300': ['untimed', 'cancelled'].includes(cardState(card)),
              'bg-red-600 text-white ring-red-700': cardState(card) === 'cancel_notice',
              'bg-indigo-50 text-indigo-700 ring-indigo-200': cardState(card) === 'preparing',
              'bg-green-600 text-white ring-green-700': cardState(card) === 'ready',
            }" x-text="stateLabel(cardState(card))"></span>
          <div class="{{ $t['meta'] }} mt-1 tabular-nums" style="color:var(--text-muted)" x-show="phase4 && tracks(card) && card.readiness && card.readiness.required > 1"
            x-text="card.readiness ? card.readiness.ready + ' of ' + card.readiness.required + ' items ready' : ''"></div>
          <div class="{{ $big ? 'text-2xl' : 'text-base' }} mt-1 font-semibold tabular-nums" style="color:var(--text-primary)"
            x-show="['normal', 'warning', 'overdue'].includes(cardState(card))" x-text="fmtDuration(cardElapsed(card))"></div>
        </div>
      </header>

      <div class="{{ $t['meta'] }} flex flex-wrap gap-x-3 gap-y-0.5 px-4 pt-2" style="color:var(--text-muted)">
        <span>Sent <span class="tabular-nums" x-text="card.order ? fmtTime(card.order.sent_at) : '—'"></span> <span class="opacity-70">(terminal clock)</span></span>
        <span>Display <span class="tabular-nums" x-text="fmtTime(card.eligible_at)"></span> <span class="opacity-70">(portal)</span></span>
        <template x-if="card.order && card.order.other_sends.length">
          <span x-text="'Other sends: ' + card.order.other_sends.map(o => o.order_no ? '#' + o.order_no : 'k' + o.quinos_kitchen_order_id).join(', ')"></span>
        </template>
      </div>

      <ul class="flex-1 space-y-2 px-4 py-3">
        <template x-for="item in card.items" :key="item.work_item_id">
          <li class="rounded-xl" :class="{ 'opacity-70': liveState(item, card) === 'cancelled', 'bg-red-50 p-2 ring-2 ring-red-500': liveState(item, card) === 'cancel_notice' }">
            <template x-if="item.cancel && item.cancel.notice === 'required'">
              <div class="mb-2 flex flex-wrap items-center gap-2 rounded-lg bg-red-600 px-3 py-2 text-white" role="alert">
                <div class="min-w-48 flex-1">
                  <div class="{{ $big ? 'text-lg' : 'text-sm' }} font-bold uppercase tracking-wide" x-text="(item.quantity_effective === 0 || ['full', 'bill_void'].includes(item.void.state)) ? 'Cancelled in Quinos — stop' : 'Quantity reduced in Quinos — now ' + qty(item.progress ? item.progress.active : item.quantity_effective)"></div>
                  <div class="{{ $t['meta'] }} opacity-90" x-text="'Seen by the portal ' + fmtTime(item.cancel.observed_at) + (item.progress && item.progress.started > 0 ? ' · ' + qty(item.progress.started) + ' already started, ' + qty(item.progress.ready) + ' ready (kept on record)' : '') + '. Not yet confirmed at this station.'"></div>
                </div>
                <template x-if="item.actions.cancel_ack">
                  <button type="button" class="{{ $t['btn'] }} shrink-0 rounded-xl bg-white font-bold text-red-700 shadow active:scale-95 disabled:opacity-50" :disabled="!!pending[item.work_item_id]"
                    @click="act('cancel_ack', [item], 'item', 'n' + item.work_item_id)" x-text="pending[item.work_item_id] ? 'Saving…' : 'Confirm cancellation'"></button>
                </template>
              </div>
            </template>
            <div class="flex items-start gap-2">
              <div class="min-w-0 flex-1">
                <div class="{{ $t['desc'] }} font-medium leading-snug" style="color:var(--text-primary)">
                  <span class="tabular-nums font-semibold" :class="item.void.state === 'partial' ? 'text-amber-700' : ''"
                    x-text="item.void.state === 'partial' ? qty(item.quantity_sent) + ' → ' + qty(item.quantity_effective) : qty(item.quantity_sent)"></span>
                  <span>×</span>
                  <span :class="['full', 'bill_void'].includes(item.void.state) ? 'line-through' : ''" x-text="item.description"></span>
                </div>
                <template x-if="item.information_only">
                  <div class="{{ $t['meta'] }} mt-0.5 font-semibold" style="color:var(--text-muted)" title="Routed here for information only: another station prepares it. Nothing is acknowledged or prepared here and Expo does not wait for this station.">For information: prepared at another station</div>
                </template>
                <template x-if="['full', 'bill_void'].includes(item.void.state)">
                  <div class="{{ $t['mod'] }} mt-0.5 font-semibold text-red-700" x-text="item.cancel && item.cancel.notice === 'acknowledged' ? 'VOID — cancellation confirmed by ' + item.cancel.ack_by + ' at ' + fmtTime(item.cancel.ack_at) : ((item.state === 'acknowledged' || item.ack) ? 'VOID: STOP — voided after acknowledgement' : (item.void.state === 'bill_void' ? 'VOID — whole bill voided in Quinos' : 'VOID — do not prepare'))"></div>
                </template>
                <template x-if="item.void.state === 'partial'">
                  <div class="{{ $t['mod'] }} mt-0.5 font-semibold text-amber-700" x-text="'QTY CHANGED ' + qty(item.quantity_sent) + ' → ' + qty(item.quantity_effective) + ' (voided in Quinos)'"></div>
                </template>
                <template x-if="item.modifiers.length">
                  <ul class="{{ $t['mod'] }} mt-0.5 space-y-0.5" style="color:var(--text-primary)">
                    <template x-for="(m, mi) in item.modifiers" :key="mi"><li class="pl-3" x-text="'· ' + m"></li></template>
                  </ul>
                </template>
                <template x-for="child in item.children" :key="child.work_item_id">
                  <div class="{{ $t['mod'] }} mt-0.5 pl-3" style="color:var(--text-primary)">
                    <span x-text="'+ ' + qty(child.quantity_sent) + ' × ' + child.description" :class="['full', 'bill_void'].includes(child.void.state) ? 'line-through' : ''"></span>
                    <span class="opacity-60">(own kitchen line)</span>
                  </div>
                </template>
                <template x-for="ins in item.instructions" :key="ins.work_item_id">
                  <div class="{{ $t['mod'] }} mt-0.5 pl-3 italic text-sky-800" x-text="'Note: ' + ins.description"></div>
                </template>
                <div class="mt-1 flex flex-wrap gap-1">
                  <template x-if="item.kind === 'instruction'"><span class="{{ $chip }} {{ $t['chip'] }} bg-sky-50 text-sky-700 ring-sky-200">instruction</span></template>
                  <template x-if="item.routing.uncertain"><span class="{{ $chip }} {{ $t['chip'] }} bg-amber-50 text-amber-800 ring-amber-200" :title="item.routing.note || ''"
                    x-text="'Routing uncertain' + (item.routing.status && item.routing.status !== 'exact' ? ' · ' + item.routing.status : '')"></span></template>
                  <template x-if="item.timing_basis === 'outside_coverage'"><span class="{{ $chipWrap }} {{ $t['chip'] }} bg-gray-100 text-gray-700 ring-gray-300">sent while monitoring was interrupted</span></template>
                  <template x-if="item.timing_basis === 'scheduled' && liveState(item, card) === 'scheduled'"><span class="{{ $chip }} {{ $t['chip'] }} bg-sky-50 text-sky-700 ring-sky-200"
                    x-text="'shows in ' + fmtDuration(-elapsed(item)) + ' (Quinos preparation time)'"></span></template>
                  <template x-if="item.weak_link"><span class="{{ $chip }} {{ $t['chip'] }} bg-gray-100 text-gray-600 ring-gray-300" title="Matched to its sales line only by table and time: voids cannot be attributed with certainty">weak sales-line match</span></template>
                  <template x-if="item.void.state === 'unavailable'"><span class="{{ $chip }} {{ $t['chip'] }} bg-gray-100 text-gray-600 ring-gray-300" title="No sales-line link: voids cannot be detected">voids not visible</span></template>
                  <template x-if="item.quinos_completed_at"><span class="{{ $chip }} {{ $t['chip'] }} bg-gray-100 text-gray-700 ring-gray-300" x-text="'bumped on a Quinos screen ' + fmtTime(item.quinos_completed_at)"></span></template>
                </div>
                <template x-if="item.moved">
                  <div class="mt-1"><span class="{{ $chip }} {{ $t['chip'] }}" :class="item.moved.state === 'reliable' ? 'bg-sky-50 text-sky-800 ring-sky-200' : 'bg-amber-50 text-amber-800 ring-amber-300'"
                    :title="item.moved.note || ''" x-text="item.moved.state === 'reliable' ? 'Moved to bill ' + item.moved.bill + (item.moved.table ? ' (' + item.moved.table.trim() + ')' : '') + ' — progress kept' : 'Bill movement uncertain — supervisor review'"></span></div>
                </template>
                <template x-if="item.review">
                  <div class="{{ $t['meta'] }} mt-1 rounded-lg bg-amber-50 px-2 py-1 text-amber-900 ring-1 ring-amber-200" x-text="'Pending supervisor review: ' + (item.review.reason || 'source changed')"></div>
                </template>
                <template x-if="item.ack">
                  <div class="{{ $t['meta'] }} mt-1 text-green-700" x-text="'✓ Acknowledged by ' + (item.ack.mine ? 'you' : item.ack.by) + ' at ' + fmtTime(item.ack.at)"></div>
                </template>
                <template x-if="item.progress && item.progress.tracking && (item.progress.started > 0 || item.progress.ready > 0)">
                  <div class="mt-1">
                    <div class="{{ $t['meta'] }} font-medium tabular-nums" style="color:var(--text-primary)" x-text="progressText(item)"></div>
                    {{-- Phase 6A refinement: the shared readiness (the Expo shows the same) when quantity and status differ --}}
                    <template x-if="item.progress.readiness && ['quantity_reached', 'inconsistent', 'more_required'].includes(item.progress.readiness.phase)">
                      <div class="{{ $t['meta'] }} mt-0.5 rounded-lg px-2 py-1 ring-1" :class="item.progress.readiness.phase === 'quantity_reached' ? 'bg-green-50 text-green-900 ring-green-200' : 'bg-amber-50 text-amber-900 ring-amber-200'"
                        x-text="item.progress.readiness.label + (item.progress.readiness.phase === 'quantity_reached' ? ': tap Confirm ready when the remaining portions are at the pass.' : '')"></div>
                    </template>
                    <div class="mt-1 flex h-2 overflow-hidden rounded-full bg-gray-200" x-show="item.progress.active > 0" aria-hidden="true">
                      <div class="bg-green-600" :style="'width:' + Math.min(100, 100 * item.progress.ready / item.progress.active) + '%'"></div>
                      <div class="ml-0.5 bg-indigo-400" :style="'width:' + Math.min(100, 100 * item.progress.preparing / item.progress.active) + '%'"></div>
                    </div>
                    <div class="{{ $t['meta'] }} mt-0.5" style="color:var(--text-muted)">
                      <span x-show="item.progress.prep_started_at" x-text="'Started ' + fmtTime(item.progress.prep_started_at) + (item.progress.prep_started_by ? ' by ' + item.progress.prep_started_by : '')"></span>
                      <span x-show="item.state === 'preparing'" class="tabular-nums" x-text="'· ' + fmtDuration(prepElapsed(item))"></span>
                      <span x-show="item.progress.ready_at" x-text="'· Ready ' + fmtTime(item.progress.ready_at) + (item.progress.ready_by ? ' by ' + item.progress.ready_by : '')"></span>
                    </div>
                    <template x-if="prepLate(item, card)">
                      <span class="{{ $chip }} {{ $t['chip'] }} mt-1" :class="prepLate(item, card) === 'prep_overdue' ? 'bg-red-50 text-red-700 ring-red-300' : 'bg-amber-50 text-amber-800 ring-amber-300'"
                        x-text="prepLate(item, card) === 'prep_overdue' ? 'Preparation over the approved time' : 'Preparation taking long'"></span>
                    </template>
                  </div>
                </template>
                {{-- Item actions (shown only when the server says this member may take them here) --}}
                <div class="mt-2 flex flex-wrap gap-2" x-show="item.actions && (item.actions.ack_start || item.actions.start || item.actions.ready || item.actions.correct)">
                  <template x-if="item.actions.ack_start">
                    <button type="button" class="{{ $sbtn }}" style="border-color:var(--card-border); color:var(--text-primary)" :disabled="!!pending[item.work_item_id]"
                      @click="act('ack_start', [item], 'item', 'as' + item.work_item_id)" :aria-label="'Acknowledge and start ' + item.description">Ack + start</button>
                  </template>
                  <template x-if="item.actions.start && remaining(item, 'start') > 1">
                    <button type="button" class="{{ $sbtn }}" style="border-color:var(--card-border); color:var(--text-primary)" :disabled="!!pending[item.work_item_id]"
                      @click="act('start', [item], 'item', 's1-' + item.work_item_id + '-' + item.version, 1)">Start 1</button>
                  </template>
                  <template x-if="item.actions.start">
                    <button type="button" class="{{ $sbtn }} border-indigo-300 text-indigo-800" :disabled="!!pending[item.work_item_id]"
                      @click="act('start', [item], 'item', 's' + item.work_item_id + '-' + item.version)" x-text="remaining(item, 'start') > 1 ? 'Start all ' + qty(remaining(item, 'start')) : 'Start'"></button>
                  </template>
                  <template x-if="item.actions.ready && remaining(item, 'ready') > 1">
                    <button type="button" class="{{ $sbtn }}" style="border-color:var(--card-border); color:var(--text-primary)" :disabled="!!pending[item.work_item_id]"
                      @click="act('ready', [item], 'item', 'r1-' + item.work_item_id + '-' + item.version, 1)">Ready 1</button>
                  </template>
                  <template x-if="item.actions.ready">
                    <button type="button" class="{{ $t['btn'] }} shrink-0 rounded-xl bg-green-600 font-semibold text-white transition hover:bg-green-700 active:scale-95 disabled:opacity-50"
                      :disabled="!!pending[item.work_item_id]" @click="act('ready', [item], 'item', 'r' + item.work_item_id + '-' + item.version)"
                      :aria-label="item.actions.confirm_ready ? 'Confirm ready: ' + item.description + ' (the required quantity is already recorded ready)' : null"
                      x-text="item.actions.confirm_ready ? 'Confirm ready' : (remaining(item, 'ready') > 1 ? 'All ready (' + qty(remaining(item, 'ready')) + ')' : 'Ready')"></button>
                  </template>
                  <template x-if="item.actions.correct">
                    <button type="button" class="{{ $sbtn }} text-amber-800" style="border-color:var(--card-border)" @click="openCorrection(item, card)">Correct…</button>
                  </template>
                </div>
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
        x-show="(canAck && card.ackable_ids.length) || (card.action_ids && (card.action_ids.start.length > 1 || card.action_ids.ready.length > 1)) || card.links.investigation || card.links.exceptions || card.links.recovery || (card.order && card.order.void_sends.length)">
        <template x-if="card.order && card.order.void_sends.length">
          <span class="{{ $t['meta'] }} w-full text-red-700" x-text="'Void send(s) on this bill: ' + card.order.void_sends.map(v => qty(v.quantity) + ' × ' + v.description).join(', ')"></span>
        </template>
        <template x-if="canAck && card.ackable_ids.length">
          <button type="button" class="{{ $t['btn'] }} rounded-xl bg-green-600 font-semibold text-white shadow-sm transition hover:bg-green-700 active:scale-95 disabled:opacity-50"
            :disabled="card.ackable_ids.every(id => pending[id])" @click="ack(card.ackable_ids, 'order', 'c' + card.key)">
            <span x-text="card.ackable_ids.every(id => pending[id]) ? 'Saving…' : (card.ackable_ids.length > 1 ? 'Acknowledge order (' + card.ackable_ids.length + ')' : 'Acknowledge')"></span>
          </button>
        </template>
        <template x-if="card.action_ids && card.action_ids.start.length > 1">
          <button type="button" class="{{ $t['btn'] }} rounded-xl border border-indigo-300 bg-white font-semibold text-indigo-800 transition active:scale-95 disabled:opacity-50"
            :disabled="card.action_ids.start.every(id => pending[id])" @click="cardAct(card, 'start', 'cs')" x-text="'Start order (' + card.action_ids.start.length + ')'"></button>
        </template>
        <template x-if="card.action_ids && card.action_ids.ready.length > 1">
          <button type="button" class="{{ $t['btn'] }} rounded-xl bg-green-700 font-semibold text-white transition active:scale-95 disabled:opacity-50"
            :disabled="card.action_ids.ready.every(id => pending[id])" @click="cardAct(card, 'ready', 'cr')" x-text="'Order ready (' + card.action_ids.ready.length + ')'"></button>
        </template>
        {{-- Phase 5A: recovery state (read-only) and the Recovery Centre page of this send. Requests and every decision stay there. --}}
        <template x-if="card.recovery">
          <a :href="card.recovery.latest.url" class="{{ $chip }} {{ $t['chip'] }} w-full justify-start whitespace-normal sm:w-auto"
            :class="card.recovery.attention ? 'bg-amber-50 text-amber-900 ring-amber-300' : 'bg-white text-gray-700 ring-gray-300'"
            :title="card.recovery.attempts.map(a => a.reference + ': ' + a.label).join('\n')"
            x-text="'Recovery: ' + recoveryText(card.recovery)"></a>
        </template>
        <a x-show="card.links.recovery" :href="card.links.recovery" class="{{ $lnk }} ml-auto" style="color:var(--text-secondary)"
          title="Open the Recovery Centre for this send. A request there needs supervisor authorisation before anything is printed.">Recovery</a>
        <a x-show="card.links.investigation" :href="card.links.investigation" class="{{ $lnk }}" :class="card.links.recovery ? '' : 'ml-auto'" style="color:var(--text-secondary)">Investigate bill</a>
        <a x-show="card.links.exceptions" :href="card.links.exceptions" class="{{ $lnk }}" style="color:var(--text-secondary)">Exceptions</a>
      </footer>
    </article>
  </template>
</div>

<template x-if="loaded && visibleCards().length === 0">
  <div class="rounded-2xl border bg-white px-4 py-10 text-center shadow-sm" style="border-color:var(--card-border)">
    <p class="{{ $big ? 'text-lg' : 'text-sm' }} font-medium" style="color:var(--text-primary)" x-text="emptyText()">No orders waiting.</p>
    <p class="mt-1 {{ $big ? 'text-base' : 'text-sm' }}" style="color:var(--text-secondary)" x-text="emptyHint()"></p>
  </div>
</template>
<template x-if="!loaded && !error">
  <p class="py-10 text-center text-sm" style="color:var(--text-muted)">Loading…</p>
</template>

{{-- Supervisor correction (kitchen.monitor.correct): the earlier state stays in the history; a stale form is refused --}}
<template x-if="correction">
  <div class="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-3 sm:items-center" role="dialog" aria-modal="true" aria-labelledby="km-corr-title" @keydown.escape.window="correction = null">
    <form class="w-full max-w-lg space-y-3 rounded-2xl bg-white p-5 shadow-xl" @submit.prevent="submitCorrection()">
      <div>
        <h2 id="km-corr-title" class="text-lg font-semibold" style="color:var(--text-primary)">Correct preparation progress</h2>
        <p class="text-sm" style="color:var(--text-muted)" x-text="qty(correction.item.quantity_sent) + ' × ' + correction.item.description + ' · active ' + qty(correction.active) + ' · now ' + correction.item.status + ' (' + qty(correction.item.progress ? correction.item.progress.ready : 0) + ' ready of ' + qty(correction.item.progress ? correction.item.progress.started : 0) + ' started)'"></p>
      </div>
      <label class="block text-sm font-medium" style="color:var(--text-primary)">Status
        <select x-model="correction.status" class="mt-1 block min-h-11 w-full rounded-xl border px-3" style="border-color:var(--card-border)">
          <option value="acknowledged">Acknowledged (nothing started)</option>
          <option value="preparing">Preparing</option>
          <option value="ready">Ready</option>
        </select>
      </label>
      <div class="grid grid-cols-2 gap-3">
        <label class="block text-sm font-medium" style="color:var(--text-primary)">Started
          <input type="number" min="0" step="0.001" x-model="correction.qty_started" class="mt-1 block min-h-11 w-full rounded-xl border px-3" style="border-color:var(--card-border)">
        </label>
        <label class="block text-sm font-medium" style="color:var(--text-primary)">Ready
          <input type="number" min="0" step="0.001" x-model="correction.qty_ready" class="mt-1 block min-h-11 w-full rounded-xl border px-3" style="border-color:var(--card-border)">
        </label>
      </div>
      <template x-if="correction.item.review">
        <label class="flex items-start gap-2 text-sm" style="color:var(--text-primary)">
          <input type="checkbox" x-model="correction.resolve_review" class="mt-0.5 h-5 w-5 rounded border-gray-300">
          <span>Resolve the supervisor review (<span x-text="correction.item.review.reason || 'source changed'"></span>)</span>
        </label>
      </template>
      <label class="block text-sm font-medium" style="color:var(--text-primary)">Reason (required)
        <input type="text" x-model="correction.reason" maxlength="255" required minlength="5" class="mt-1 block min-h-11 w-full rounded-xl border px-3" style="border-color:var(--card-border)"
          placeholder="What happened and why the record is changed">
      </label>
      <p class="text-sm text-red-700" x-show="correction.error" x-text="correction.error" role="alert"></p>
      <p class="text-xs" style="color:var(--text-muted)">Acknowledgement is never undone. The original events stay; this adds a correction event with your name and reason.</p>
      <div class="flex justify-end gap-2">
        <button type="button" class="min-h-11 rounded-xl border px-4" style="border-color:var(--card-border); color:var(--text-muted)" @click="correction = null">Cancel</button>
        <button type="submit" class="min-h-11 rounded-xl bg-amber-600 px-4 font-semibold text-white disabled:opacity-50" :disabled="correction.saving" x-text="correction.saving ? 'Saving…' : 'Save correction'"></button>
      </div>
    </form>
  </div>
</template>

{{-- Notices (conflicts and failures). Phase 6E.3B: resources/js/notifications.js. Information closes after 6 s, an
     error stays until closed; hovering or focusing one pauses it; at most three (one below 1024 px), later ones wait. --}}
<div class="pointer-events-none fixed inset-x-0 bottom-4 z-50 flex flex-col items-center gap-2 px-4">
  <template x-for="n in notices" :key="n.id">
    <div x-show="n.visible" class="pointer-events-auto flex w-full max-w-md items-start gap-2 rounded-xl py-1 pl-4 pr-1 text-sm shadow-lg"
      :class="n.type === 'error' ? 'bg-red-600 text-white' : 'bg-blue-600 text-white'"
      :role="n.type === 'error' ? 'alert' : 'status'" :data-notice-type="n.type"
      @mouseenter="holdNotice(n.id, 'hover', true)" @mouseleave="holdNotice(n.id, 'hover', false)"
      @focusin="holdNotice(n.id, 'focus', true)" @focusout="noticeBlurred(n.id, $event)" @keydown.escape.stop="dismissNotice(n.id)">
      <p class="min-w-0 flex-1 break-words py-2" x-text="n.title"></p>
      <button type="button" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg hover:bg-black/10 active:bg-black/20"
        @click="dismissNotice(n.id)" :aria-label="`Close notice: ${n.title}`">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
      </button>
    </div>
  </template>
  <p x-show="noticesWaiting.length > 0" x-cloak class="pointer-events-auto rounded-lg px-3 py-1 text-xs font-medium shadow"
    style="background:var(--card-bg); color:var(--text-primary)" role="status"
    x-text="noticesWaiting.length === 1 ? '1 more notice waiting' : `${noticesWaiting.length} more notices waiting`"></p>
</div>

<p class="text-xs" style="color:var(--text-muted)">
  Acknowledgement, preparation and readiness are recorded in the portal only. They do not change Quinos, do not bump or complete anything there, and recording any of them is not proof that a paper ticket printed.
  A screen receiving an order is not an acknowledgement. Paper tickets remain the production system.
</p>
