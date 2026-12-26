{{--
  Expo board (phase6a-implementation.md, section 6). Rendered client-side from the Expo feed: application
  database only, readiness derived from station progress. $big: Operational Expo Mode (large cards, touch);
  otherwise Supervisor Coordination Mode (compact, station breakdown).
  Every state is shown with an icon and words, never by colour alone.
--}}
@php
  // Phase 6E.4 (RM-19, RM-09): metadata 12 px, modifiers and instructions ('mod') 13 px, chips a compact 11 px; every
  // control at least 44 px. Display mode ($big) is unchanged apart from the 'mod' key.
  $t = $big ? ['head' => 'text-xl sm:text-2xl', 'desc' => 'text-lg', 'meta' => 'text-sm', 'mod' => 'text-base', 'chip' => 'text-xs', 'btn' => 'min-h-12 px-4 text-base', 'grid' => 'grid-cols-1 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 min-[2400px]:grid-cols-5 min-[3200px]:grid-cols-6']
            : ['head' => 'text-lg', 'desc' => 'text-sm', 'meta' => 'text-xs', 'mod' => 'text-[13px]', 'chip' => 'text-[11px]', 'btn' => 'min-h-11 px-3 text-sm', 'grid' => 'grid-cols-1 md:grid-cols-2 xl:grid-cols-3 min-[1800px]:grid-cols-4 min-[2400px]:grid-cols-5 min-[3200px]:grid-cols-6'];
  $stateTabs = [['', 'All'], ['ready', 'Ready'], ['partial', 'Partly ready'], ['preparing', 'Preparing'], ['waiting', 'Waiting'], ['scheduled', 'Scheduled'], ['review', 'Needs review']];
  $chip = 'inline-flex max-w-full items-center gap-1 rounded-lg px-2 py-0.5 font-medium ring-1 ring-inset';   // wraps inside the card: long labels never overflow
@endphp

{{-- Connection, collection and freshness: always above the cards --}}
<div class="space-y-2" aria-live="polite">
  <template x-if="error">
    <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800" role="alert">
      <strong>Connection problem.</strong> <span x-text="error"></span>
      <span class="opacity-80" x-text="lastOk ? 'Showing what was received at ' + fmtTime(new Date(lastOk).toISOString()) + ' — not current. Nothing below is new.' : 'Nothing received yet.'"></span>
      <button type="button" @click="poll(true)" class="ml-auto rounded-lg border border-red-300 bg-white px-2.5 py-1 text-xs font-medium text-red-800">Retry now</button>
    </div>
  </template>
  <template x-if="!error && loaded && isStale()">
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800" role="status">
      Not refreshed for <span x-text="fmtDuration(dataAge())"></span>. The groups below may be out of date.
    </div>
  </template>
  <template x-if="provisional">
    <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800" role="alert">
      <strong>Provisional.</strong>
      <span x-text="health && health.collector.last_success_at ? 'The last collection from Quinos was at ' + fmtTime(health.collector.last_success_at) + ' (' + fmtDuration(health.collector.age_seconds) + ' ago).' : 'No collection has succeeded yet.'"></span>
      Station progress below is current; new orders, cancellations and table moves made in Quinos since then are not shown yet. Check paper tickets.
    </div>
  </template>
</div>

<div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 {{ $t['meta'] }}" style="color:var(--text-muted)">
  <span class="inline-flex items-center gap-1.5">
    <span class="h-2.5 w-2.5 rounded-full" :class="error ? 'bg-red-500' : (notCurrent() ? 'bg-amber-500' : 'bg-green-500')" aria-hidden="true"></span>
    <span x-text="error ? 'Offline' : (notCurrent() ? 'Not current' : 'Live')"></span>
  </span>
  <span>Last refresh <span class="tabular-nums" x-text="lastOk ? fmtTime(new Date(lastOk).toISOString()) : '—'"></span></span>
  <span>Collection <span class="tabular-nums" x-text="health ? fmtTime(health.collector.last_success_at) : '—'"></span>
    <span x-show="health && health.collector.state !== 'live'" x-text="health ? '(' + health.collector.state + ')' : ''"></span></span>
  <span class="ml-auto">Refresh every <span x-text="refresh"></span> s · source: portal database</span>
</div>

{{-- Active board or Outstanding view (completed work past the display boundary, imported records). Neither is collection. --}}
<div class="flex flex-wrap items-center gap-2" role="group" aria-label="Board">
  <button type="button" class="{{ $t['btn'] }} rounded-xl border font-medium" :class="scope === 'active' ? 'border-green-600 bg-green-50 text-green-800' : 'bg-white'"
    style="border-color:var(--card-border); color:var(--text-primary)" @click="setScope('active')" :aria-pressed="scope === 'active'">Active board</button>
  <button type="button" class="{{ $t['btn'] }} rounded-xl border font-medium" :class="scope === 'outstanding' ? 'border-green-600 bg-green-50 text-green-800' : 'bg-white'"
    style="border-color:var(--card-border); color:var(--text-primary)" @click="setScope('outstanding')" :aria-pressed="scope === 'outstanding'">
    Outstanding <span class="ml-1 tabular-nums" x-text="scope === 'outstanding' ? total : outstandingCount()"></span>
  </button>
  <span x-show="scope === 'outstanding'" class="{{ $t['meta'] }}" style="color:var(--text-muted)">
    Ready work past the display boundary and records imported outside monitoring coverage, not yet collected. Work leaves this view only when its collection or service is recorded (Pass collection, Runner), never because of its age or payment.
  </span>
</div>

{{-- Filters: one row; the server filters, so counts stay for the whole Expo --}}
<form class="flex flex-wrap items-center gap-2" @submit.prevent="apply()" role="search">
  <label for="kx-q" class="sr-only">Search by table, bill, order number or item</label>
  <input id="kx-q" type="search" x-model="filters.q" maxlength="80" placeholder="Table, bill, order no. or item"
    class="{{ $big ? 'min-h-12 text-base' : 'text-sm' }} w-full min-w-0 flex-1 basis-full rounded-xl border bg-white px-3 py-2 outline-none sm:basis-auto focus:border-green-500 focus:ring-2 focus:ring-green-500/20 sm:max-w-xs"
    style="border-color:var(--card-border); color:var(--text-primary)">
  @if ($stations->count() > 1)
    <label for="kx-station" class="sr-only">Station</label>
    <select id="kx-station" x-model="filters.station" @change="apply()" class="{{ $big ? 'min-h-12 text-base' : 'text-sm' }} rounded-xl border bg-white px-3 py-2" style="border-color:var(--card-border); color:var(--text-primary)">
      <option value="">All stations</option>
      @foreach ($stations as $s)<option value="{{ $s->id }}">{{ $s->code }} · {{ $s->name }}</option>@endforeach
    </select>
  @endif
  @if (count($types) > 1)
    <label for="kx-type" class="sr-only">Order type</label>
    <select id="kx-type" x-model="filters.type" @change="apply()" class="{{ $big ? 'min-h-12 text-base' : 'text-sm' }} rounded-xl border bg-white px-3 py-2" style="border-color:var(--card-border); color:var(--text-primary)">
      <option value="">All order types</option>
      @foreach ($types as $ty)<option value="{{ $ty }}">{{ $ty }}</option>@endforeach
    </select>
  @endif
  <button type="submit" class="{{ $t['btn'] }} rounded-xl bg-green-600 font-medium text-white hover:bg-green-700">Search</button>
  <button type="button" x-show="filters.q || filters.station || filters.type || filters.state" @click="clear()" class="{{ $t['btn'] }} rounded-xl border bg-white" style="border-color:var(--card-border); color:var(--text-muted)">Clear</button>
  <div class="ml-auto flex items-center gap-1 {{ $t['meta'] }}" role="group" aria-label="Group by">
    <span style="color:var(--text-muted)">Group by</span>
    @foreach (['send' => 'Send', 'bill' => 'Bill', 'table' => 'Table'] as $k => $label)
      <button type="button" class="{{ $big ? 'min-h-12 px-3' : 'min-h-11 px-3' }} rounded-lg border" :class="groupBy === '{{ $k }}' ? 'border-green-600 bg-green-50 font-semibold text-green-800' : 'bg-white font-medium'"
        :style="groupBy === '{{ $k }}' ? '' : 'border-color:var(--card-border)'" @click="setGroupBy('{{ $k }}')" :aria-pressed="groupBy === '{{ $k }}'">{{ $label }}</button>
    @endforeach
  </div>
</form>

<div class="flex flex-wrap items-center gap-2" role="group" aria-label="Show groups">
  @foreach ($stateTabs as [$k, $label])
    <button type="button" class="{{ $t['btn'] }} rounded-xl border" :class="filters.state === '{{ $k }}' ? 'border-green-600 bg-green-50 font-semibold text-green-800' : 'bg-white font-medium'"
      :style="filters.state === '{{ $k }}' ? '' : 'border-color:var(--card-border); color:var(--text-primary)'" @click="filters.state = '{{ $k }}'; apply()" :aria-pressed="filters.state === '{{ $k }}'">
      {{ $label }}
      @if ($k === 'ready')<span class="ml-1 tabular-nums" x-text="(counts.ready || 0) + (counts.ready_unverified || 0)"></span>@endif
      @if ($k === 'partial')<span class="ml-1 tabular-nums" x-text="(counts.partial || 0) + (counts.check_at_pass || 0) + (counts.awaiting_confirmation || 0)"></span>@endif
      @if ($k === 'review')<span class="ml-1 rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white" x-show="(counts.needs_review || 0) + (counts.cancellation_pending || 0)" x-text="(counts.needs_review || 0) + (counts.cancellation_pending || 0)"></span>@endif
    </button>
  @endforeach
</div>

<template x-if="loaded && groups.length === 0">
  <div class="rounded-2xl border bg-white px-4 py-8 text-center {{ $t['desc'] }}" style="border-color:var(--card-border); color:var(--text-muted)">
    <span x-text="scope === 'outstanding' ? 'No outstanding work past the display boundary' : 'Nothing on the Expo'"></span><span x-show="filters.q || filters.station || filters.type || filters.state"> for this filter</span>.
  </div>
</template>
{{-- Phase 6D: never a silent cut. Every group is on a page, in the board's order. --}}
<template x-if="pages > 1">
  <nav aria-label="Group pages" class="flex flex-wrap items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
    <span role="status">Groups <span class="tabular-nums" x-text="(page - 1) * perPage + 1"></span>–<span class="tabular-nums" x-text="(page - 1) * perPage + groups.length"></span> of <span class="tabular-nums" x-text="total"></span> (page <span class="tabular-nums" x-text="page"></span> of <span class="tabular-nums" x-text="pages"></span>).</span>
    <span class="ml-auto flex gap-2">
      <button type="button" class="min-h-[44px] rounded-lg border border-amber-300 bg-white px-3 font-medium disabled:opacity-40" :disabled="page <= 1" @click="goPage(page - 1)">Previous</button>
      <button type="button" class="min-h-[44px] rounded-lg border border-amber-300 bg-white px-3 font-medium disabled:opacity-40" :disabled="page >= pages" @click="goPage(page + 1)">Next</button>
    </span>
  </nav>
</template>

<template x-for="sec in sections()" :key="sec.key">
  <section class="space-y-2">
    <h2 x-show="sec.title" class="{{ $t['head'] }} font-semibold" style="color:var(--text-primary)" x-text="sec.title"></h2>
    <div class="grid gap-3 {{ $t['grid'] }}">
      <template x-for="g in sec.groups" :key="g.key">
        <article class="flex flex-col gap-2 rounded-2xl border-2 p-3 shadow-sm" :class="tone(g.state) + (newlyReady[g.key] ? ' ring-4 ring-green-400/60' : '')"
          :aria-label="g.label + ', table ' + tableLabel(g) + ', order ' + (g.send.order_no ?? g.send.quinos_kitchen_order_id)">
          {{-- Header: state in words and icon, table, order and send --}}
          <header class="flex flex-wrap items-start gap-x-3 gap-y-1">
            <div class="min-w-[10rem] flex-1">
              <div class="flex flex-wrap items-baseline gap-x-2">
                <span class="{{ $t['head'] }} font-bold" x-text="tableLabel(g)"></span>
                <span class="{{ $t['meta'] }} whitespace-nowrap font-medium">Order <span x-text="g.send.order_no ?? g.send.quinos_kitchen_order_id"></span></span>
                <span class="{{ $t['meta'] }} whitespace-nowrap" x-text="'Bill ' + g.bill.original + (g.bill.current && g.bill.current !== g.bill.original ? ' → ' + g.bill.current : '')"></span>
              </div>
              <div class="{{ $t['meta'] }} flex flex-wrap gap-x-2 opacity-90">
                <span class="whitespace-nowrap" x-text="g.type || '—'"></span>
                <span class="whitespace-nowrap" x-show="g.pax" x-text="g.pax + ' guests'"></span>
                <span x-show="g.customer" x-text="g.customer"></span>
                <span class="whitespace-nowrap" x-text="'Send ' + (g.send.seq ?? '?') + ' of ' + g.send.count"></span>
              </div>
            </div>
            <div class="ml-auto text-right">
              <div class="{{ $big ? 'text-lg' : 'text-sm' }} inline-flex items-center gap-1.5 font-bold">
                <span aria-hidden="true" x-text="groupIcon(g.state)"></span><span x-text="g.label"></span>
              </div>
              <div class="{{ $t['meta'] }} tabular-nums">
                <template x-if="g.historical"><span>Imported outside coverage · time unknown</span></template>
                <template x-if="!g.historical && g.state === 'scheduled'"><span x-text="'Due in ' + fmtDuration(until(g.eligible_at))"></span></template>
                <template x-if="!g.historical && ['ready', 'ready_unverified'].includes(g.state)"><span x-text="(newlyReady[g.key] ? 'Just ready · ' : 'Ready since ') + fmtTime(g.done_at)"></span></template>
                <template x-if="!g.historical && !['scheduled', 'ready', 'ready_unverified'].includes(g.state)"><span x-text="g.eligible_at ? fmtDuration(elapsed(g.eligible_at)) + ' since sent to stations' : 'Time unknown'"></span></template>
              </div>
            </div>
          </header>

          {{-- Indicators: additional order, release, cancellation, review, policy, investigation, recovery --}}
          <div class="flex flex-wrap gap-1 {{ $t['chip'] }}">
            {{-- Collection timing: visual only (proposed thresholds); never a collection confirmation, never an exception --}}
            <span x-show="collectionLevel(g) === 'waiting'" class="{{ $chip }} bg-amber-100 text-amber-900 ring-amber-300"
              x-text="'◷ Waiting for collection · ' + Math.floor(elapsed(g.collection?.since) / 60) + ' min'"></span>
            <span x-show="collectionLevel(g) === 'overdue'" class="{{ $chip }} bg-red-600 text-white ring-red-600"
              x-text="'⚠ Collection overdue · ' + Math.floor(elapsed(g.collection?.since) / 60) + ' min'"></span>
            {{-- Phase 6B: recorded collection and service (staff actions only; never inferred) --}}
            <span x-show="g.service && g.service.label" class="{{ $chip }} bg-white/60 ring-current/30"
              x-text="g.service ? (g.service.label === 'Served' ? '✓✓ ' : '⇢ ') + g.service.label + (g.service.label === 'Partially collected' ? ' · ' + g.service.dispatched_items + ' of ' + g.service.items + ' item(s) left the pass' : '') : ''"></span>
            <span x-show="g.historical" class="{{ $chip }} bg-white/60 ring-current/30">Imported outside coverage: not live work</span>
            <span x-show="g.flags.missing_record" class="{{ $chip }} bg-red-50 text-red-800 ring-red-300">! Kitchen record missing for a line on this bill</span>
            <span x-show="g.bill.closed" class="{{ $chip }} bg-white/60 ring-current/30">Bill closed in Quinos — not a collection confirmation</span>
            <span x-show="g.send.additional" class="{{ $chip }} bg-white/60 ring-current/30">+ Additional order</span>
            <span x-show="g.release.mode !== 'together'" class="{{ $chip }} bg-white/60 ring-current/30" x-text="g.release.label"></span>
            <span x-show="g.flags.cancel_pending" class="{{ $chip }} bg-red-600 text-white ring-red-600">✕ Cancellation to confirm at the station</span>
            <span x-show="g.flags.cancellation && !g.flags.cancel_pending" class="{{ $chip }} bg-white/60 ring-current/30">Cancellation recorded</span>
            <span x-show="g.bill.moved === 'reliable'" class="{{ $chip }} bg-white/60 ring-current/30" x-text="'Moved from ' + (g.table.at_send || 'bill ' + g.bill.original)"></span>
            <span x-show="g.bill.moved === 'uncertain'" class="{{ $chip }} bg-red-50 text-red-800 ring-red-300">! Bill movement uncertain</span>
            <span x-show="g.hidden_stations" class="{{ $chip }} bg-amber-100 text-amber-900 ring-amber-300">◐ Includes stations outside your view: whole order not judged</span>
            <span x-show="g.counts.not_tracked" class="{{ $chip }} bg-white/60 ring-current/30" x-text="g.counts.not_tracked + ' not tracked: check at the pass'"></span>
            <span x-show="g.flags.policy_not_recorded" class="{{ $chip }} bg-white/60 ring-current/30">Policy not recorded</span>
            <a x-show="g.flags.open_exceptions && g.links.exceptions" :href="g.links.exceptions" class="{{ $chip }} bg-white/60 underline ring-current/30" x-text="g.flags.open_exceptions + ' open exception(s)'"></a>
            <span x-show="g.flags.open_exceptions && !g.links.exceptions" class="{{ $chip }} bg-white/60 ring-current/30" x-text="g.flags.open_exceptions + ' open exception(s)'"></span>
            <span x-show="g.recovery" class="{{ $chip }} bg-white/60 ring-current/30">Recovery recorded</span>
            <span x-show="provisional" class="{{ $chip }} bg-amber-100 text-amber-900 ring-amber-300">Provisional</span>
          </div>

          @unless ($big)
            {{-- Supervisor: station breakdown --}}
            <div class="flex flex-wrap gap-1 {{ $t['chip'] }}">
              <template x-for="s in g.stations" :key="s.id">
                <span class="{{ $chip }} bg-white/60 ring-current/20" :class="reqTone(s.state)">
                  <span aria-hidden="true" x-text="reqIcon(s.state)"></span>
                  <span x-text="s.code + ' ' + s.ready + '/' + s.items"></span>
                  <span class="sr-only" x-text="s.state"></span>
                  <span x-show="s.mode === 'acknowledgement'" class="opacity-75" x-text="s.ack_completes ? '(ack completes)' : '(ack only)'"></span>
                </span>
              </template>
            </div>
          @endunless

          {{-- Items: one line per logical item (counted once), its stations, modifiers and instructions --}}
          <ul class="divide-y divide-current/10">
            <template x-for="i in g.items" :key="i.source_line_id">
              <li class="py-1.5" :class="i.state === 'excluded' && !isObservation(i) ? 'opacity-60' : ''">
                <div class="flex items-start gap-2">
                  <span class="{{ $t['desc'] }} w-5 shrink-0 text-center font-bold" aria-hidden="true" x-text="i.state === 'excluded' ? '–' : (i.state === 'ready' ? '✓' : (i.state === 'review' || i.state === 'cancel_pending' ? '!' : '•'))"></span>
                  <div class="min-w-0 flex-1">
                    <div class="{{ $t['desc'] }} font-semibold" :class="i.state === 'excluded' && i.exclusion === 'cancelled' ? 'line-through' : ''">
                      <span class="tabular-nums" x-text="qty(i.quantity_sent) + '×'"></span> <span x-text="i.description"></span>
                    </div>
                    <div x-show="i.modifiers.length || i.children.length" class="{{ $t['mod'] }}">
                      <template x-for="m in i.modifiers"><span class="mr-2" x-text="'· ' + m"></span></template>
                      <template x-for="c in i.children"><span class="mr-2" :class="c.cancelled ? 'line-through' : ''" x-text="'+ ' + qty(c.quantity) + '× ' + c.description"></span></template>
                    </div>
                    <div x-show="i.instructions.length" class="{{ $t['mod'] }} font-medium italic" x-text="'“' + i.instructions.join('; ') + '”'"></div>
                    <div class="{{ $t['meta'] }} flex flex-wrap gap-x-3">
                      <template x-for="r in i.requirements" :key="r.work_item_id">
                        <span :class="reqTone(r.state)">
                          <span aria-hidden="true" x-text="reqIcon(r.state)"></span>
                          <span x-text="(r.station ? r.station.code : 'No station') + ': ' + r.label"></span>
                          <span x-show="r.state === 'partial'" class="tabular-nums" x-text="'(' + qty(r.ready) + ' of ' + qty(r.active) + ')'"></span>
                        </span>
                      </template>
                      <span x-show="i.hidden_stations" class="text-amber-800">◐ also at a station outside your view</span>
                    </div>
                    <template x-for="r in i.requirements.filter((x) => x.reason)" :key="'why' + r.work_item_id">
                      <div class="{{ $t['meta'] }} text-red-800" x-text="r.reason"></div>
                    </template>
                    <template x-for="n in i.notes"><div class="{{ $t['meta'] }} opacity-80" x-text="n"></div></template>
                  </div>
                  <span class="{{ $t['meta'] }} shrink-0 text-right font-semibold tabular-nums" x-text="i.state === 'excluded' ? exclusionText(i) : progressText(i)"></span>
                </div>
              </li>
            </template>
          </ul>
          <div x-show="g.review_reason" class="{{ $t['meta'] }} font-medium text-red-800" x-text="g.review_reason"></div>
          {{-- Phase 6B refinement: why the send is held, with the blocking exception(s) where the viewer may open them --}}
          <div x-show="(g.missing || []).length" class="{{ $t['meta'] }} flex flex-wrap gap-x-3 text-red-800">
            <span>Blocking:</span>
            <template x-for="m in (g.missing || [])" :key="m.reference">
              <span>
                <a x-show="m.url" :href="m.url" class="font-semibold underline" x-text="m.reference + ' (kitchen record missing)'"></a>
                <span x-show="!m.url" class="font-semibold" x-text="m.reference + ' (kitchen record missing; ask a supervisor)'"></span>
              </span>
            </template>
          </div>
          <div x-show="g.state === 'awaiting_confirmation'" class="{{ $t['meta'] }} text-green-900">Every required portion is recorded ready; the station has not confirmed Ready yet. Not released until it does.</div>
          <div x-show="g.counts.hidden" class="{{ $t['meta'] }} text-amber-800" x-text="g.counts.hidden + ' more item(s) at stations outside your view'"></div>

          <footer class="mt-auto flex flex-wrap items-center gap-x-3 gap-y-1 {{ $t['meta'] }}">
            <span x-text="g.counts.ready + ' of ' + g.counts.items + ' item(s) ready' + (g.counts.excluded ? ' · ' + g.counts.excluded + ' not counted' : '')"></span>
            <a x-show="g.links.investigation" :href="g.links.investigation" class="ml-auto inline-flex min-h-11 items-center underline">Order Investigation</a>
          </footer>
        </article>
      </template>
    </div>
  </section>
</template>
