@extends('layouts.app')

{{--
  Runner page (phase6b-implementation.md, section 7). Mobile first (320-430 px): one column, large controls,
  the app's own navigation and safe areas. Portal records only: nothing is sent to Quinos or printed.
--}}
@php
  $btn = 'min-h-12 rounded-xl px-4 text-base font-semibold';
  $ghost = 'min-h-12 rounded-xl border bg-white px-3 text-sm font-medium';
  $chip = 'inline-flex max-w-full items-center gap-1 rounded-lg px-2 py-0.5 text-xs font-medium ring-1 ring-inset';
@endphp

@section('content')
<div class="mx-auto max-w-3xl space-y-4" x-data="kitchenService(@js($cfg))">
  <x-kitchen.page-head title="Runner" icon="repeat"
    subtitle="Food you collected, food awaiting delivery and what is ready. Every action is a portal record of what you did: nothing is inferred and Quinos is unchanged.">
    <a href="{{ route('kitchen.expo.collection') }}" class="inline-flex min-h-11 items-center sm:min-h-9 rounded-xl border bg-white px-3 text-sm" style="border-color:var(--card-border); color:var(--text-primary)">Pass collection</a>
  </x-kitchen.page-head>

  @include('kitchen.service._status')

  {{-- Never hide open deliveries silently (section 21.6): the oldest are loaded first, and the page says when the bound was reached --}}
  <template x-if="data && data.truncated">
    <div role="status" class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">More orders have food out for delivery than this page loads: the oldest are shown first. Open Pass collection with a station filter, or ask a supervisor, to see the rest.</div>
  </template>

  {{-- ── My collected items ─────────────────────────────────────────── --}}
  <section aria-labelledby="kr-mine" class="space-y-2">
    <h2 id="kr-mine" class="text-lg font-semibold" style="color:var(--text-primary)">
      My collected items <span class="tabular-nums text-sm font-normal" style="color:var(--text-muted)" x-text="data ? '(' + data.mine.length + ')' : ''"></span>
    </h2>
    <template x-if="data && data.mine.length === 0">
      <p class="rounded-2xl border bg-white px-4 py-4 text-sm" style="border-color:var(--card-border); color:var(--text-muted)">Nothing in your hands.</p>
    </template>
    <template x-for="i in (data ? data.mine : [])" :key="'m' + i.line">
      <article class="space-y-2 rounded-2xl border-2 p-3" :class="deliveryLevel(i) === 'overdue' ? 'border-red-500 bg-red-50 text-red-900' : (deliveryLevel(i) === 'waiting' ? 'border-amber-500 bg-amber-50 text-amber-900' : 'border-indigo-400 bg-indigo-50 text-indigo-900')">
        <div class="flex items-start gap-2">
          <div class="min-w-0 flex-1">
            <div class="text-xl font-bold" x-text="'Table ' + tableLabel(i.group)"></div>
            <div class="text-xs opacity-80" x-text="'Order ' + (i.group.send.order_no || i.group.send.quinos_kitchen_order_id) + ' · bill ' + i.group.bill.original + (i.group.type ? ' · ' + i.group.type : '')"></div>
          </div>
          <div class="text-right text-sm font-semibold tabular-nums" x-text="qty(i.my_quantity) + ' in hand'"></div>
        </div>
        <div class="text-base font-semibold" x-text="i.description"></div>
        <div x-show="i.modifiers.length" class="text-sm" x-text="i.modifiers.map((m) => '· ' + m).join(' ')"></div>
        <div x-show="i.instructions.length" class="text-sm font-medium italic" x-text="'“' + i.instructions.join('; ') + '”'"></div>
        <div class="flex flex-wrap gap-1">
          <span class="{{ $chip }} bg-white/60 ring-current/30" x-text="'Collected ' + fmtTime(i.collected_at) + ' · ' + minutes(i.collected_at) + ' min'"></span>
          <span class="{{ $chip }} bg-white/60 ring-current/30" x-text="i.service.mode_label"></span>
          <span x-show="i.destination_changed" class="{{ $chip }} bg-red-50 text-red-800 ring-red-300" x-text="'Collected for ' + i.table_at_collection + ': bill now at ' + tableLabel(i.group)"></span>
          <span x-show="i.group.bill.moved === 'uncertain'" class="{{ $chip }} bg-red-50 text-red-800 ring-red-300">! Bill movement uncertain: ask a supervisor</span>
          <span x-show="i.cancellation" class="{{ $chip }} bg-red-50 text-red-800 ring-red-300">✕ Cancellation recorded</span>
          <span x-show="i.problem" class="{{ $chip }} bg-amber-100 text-amber-900 ring-amber-300" x-text="i.problem ? 'Problem: ' + i.problem.kind : ''"></span>
        </div>
        <div x-show="i.service.cancel_after" class="text-sm font-semibold text-red-800">Cancelled after you collected it: return it to the pass.</div>
        <div class="grid grid-cols-2 gap-2">
          <button type="button" x-show="i.actions.serve" class="{{ $btn }} col-span-2 bg-green-600 text-white" @click="open('serve', i, { fromHolder: cfg.me.id })" x-text="'Served · ' + qty(i.my_quantity)"></button>
          <button type="button" x-show="i.actions.handover" class="{{ $btn }} col-span-2 bg-green-600 text-white" @click="open('handover', i, { fromHolder: cfg.me.id })" x-text="'Handed over · ' + qty(i.my_quantity)"></button>
          <button type="button" x-show="i.actions.return" class="{{ $ghost }}" style="border-color:var(--card-border); color:var(--text-primary)" @click="open('return', i, { fromHolder: cfg.me.id })">↩ Return to pass</button>
          <button type="button" x-show="i.actions.problem" class="{{ $ghost }}" style="border-color:var(--card-border); color:var(--text-primary)" @click="open('problem', i)">Report a problem</button>
        </div>
      </article>
    </template>
  </section>

  {{-- ── Awaiting delivery (collected by others) ─────────────────────── --}}
  <section aria-labelledby="kr-others" class="space-y-2">
    <h2 id="kr-others" class="text-lg font-semibold" style="color:var(--text-primary)">
      Awaiting delivery <span class="tabular-nums text-sm font-normal" style="color:var(--text-muted)" x-text="data ? '(' + data.others_count + ')' : ''"></span>
    </h2>
    <template x-if="data && !data.others_visible && data.others_count > 0">
      <p class="rounded-2xl border bg-white px-4 py-3 text-sm" style="border-color:var(--card-border); color:var(--text-muted)" x-text="data.others_count + ' item(s) collected by other people. Only staff allowed to see deliveries of others (or a supervisor) can see and serve them.'"></p>
    </template>
    <template x-if="data && data.others_visible && data.others.length === 0">
      <p class="rounded-2xl border bg-white px-4 py-3 text-sm" style="border-color:var(--card-border); color:var(--text-muted)">Nothing collected by others is waiting.</p>
    </template>
    <template x-for="i in (data ? data.others : [])" :key="'o' + i.line">
      <article class="space-y-2 rounded-2xl border-2 border-indigo-300 bg-white p-3" style="color:var(--text-primary)">
        <div class="flex items-start gap-2">
          <div class="min-w-0 flex-1">
            <div class="text-lg font-bold" x-text="'Table ' + tableLabel(i.group)"></div>
            <div class="text-base font-semibold" x-text="qty(i.others_quantity) + '× ' + i.description"></div>
            <div class="text-xs" style="color:var(--text-muted)" x-text="'Held by ' + i.holders.filter((h) => h.id !== cfg.me.id).map((h) => h.name + ' (' + qty(h.quantity) + ')').join(', ') + ' · collected ' + fmtTime(i.collected_at)"></div>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-2">
          <template x-for="h in i.holders.filter((h) => h.id !== cfg.me.id)" :key="'h' + i.line + '-' + h.id">
            <button type="button" x-show="i.actions.serve || i.actions.handover" class="{{ $btn }} col-span-2 bg-green-600 text-white"
              @click="open(i.actions.handover ? 'handover' : 'serve', i, { fromHolder: h.id })" x-text="(i.actions.handover ? 'Handed over' : 'Served') + ' (from ' + h.name + ')'"></button>
          </template>
          <button type="button" x-show="i.actions.return" class="{{ $ghost }}" style="border-color:var(--card-border)" @click="open('return', i)">↩ Return to pass</button>
        </div>
      </article>
    </template>
  </section>

  {{-- ── Ready for collection, per permitted station ─────────────────── --}}
  <section aria-labelledby="kr-ready" class="space-y-2">
    <h2 id="kr-ready" class="text-lg font-semibold" style="color:var(--text-primary)">Ready for collection</h2>
    <template x-if="data && data.ready.length === 0">
      <p class="rounded-2xl border bg-white px-4 py-3 text-sm" style="border-color:var(--card-border); color:var(--text-muted)">Nothing ready at your stations.</p>
    </template>
    <template x-for="st in (data ? data.ready : [])" :key="'s' + (st.station ? st.station.id : 0)">
      <div class="space-y-2">
        <h3 class="text-sm font-semibold uppercase tracking-wide" style="color:var(--text-muted)" x-text="(st.station ? st.station.code + ' · ' + st.station.name : 'No station') + ' (' + st.count + ')'"></h3>
        <template x-for="i in st.items" :key="'r' + (st.station ? st.station.id : 0) + '-' + i.line">
          <article class="flex items-center gap-2 rounded-2xl border-2 p-3" :class="waitLevel(i) === 'overdue' ? 'border-red-500 bg-red-50 text-red-900' : (waitLevel(i) === 'waiting' ? 'border-amber-500 bg-amber-50 text-amber-900' : 'border-green-600 bg-green-50 text-green-900')">
            <div class="min-w-0 flex-1">
              <div class="text-base font-bold" x-text="'Table ' + tableLabel(i.group) + ' · ' + qty(i.service.waiting) + '× ' + i.description"></div>
              <div class="text-xs opacity-80" x-text="'Ready ' + fmtTime(i.ready_since) + ' · ' + minutes(i.ready_since) + ' min' + (Number(i.service.not_ready) > 0 ? ' · ' + qty(i.service.not_ready) + ' not ready yet' : '')"></div>
              <div x-show="i.service.confirm || i.actions.provisional_only" class="text-xs font-medium" x-text="i.actions.provisional_only ? 'Collection stale: new collection blocked' : i.service.gate_label" :title="i.service.gate_label"></div>
            </div>
            <button type="button" x-show="i.actions.collect && !i.actions.provisional_only" class="{{ $btn }} shrink-0 bg-green-600 text-white" @click="open('collect', i)">Collect</button>
            <button type="button" x-show="i.actions.collect && i.actions.provisional_only" class="{{ $btn }} shrink-0 border border-amber-500 bg-white text-amber-900" @click="open('collect', i, { alreadyTaken: true })">Already taken…</button>
            <button type="button" x-show="i.actions.serve_direct" class="{{ $btn }} shrink-0 bg-green-700 text-white" @click="open('serve_direct', i)">Served directly</button>
          </article>
        </template>
        {{-- Phase 6D: never a silent cut: the oldest 60 per station are listed, the count above is every item. --}}
        <p x-show="st.count > st.items.length" role="status" class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
          x-text="'Showing the ' + st.items.length + ' longest waiting of ' + st.count + '. Pass collection lists every one, page by page.'"></p>
      </div>
    </template>
  </section>

  {{-- ── Returned to the pass (decisions need a supervisor) ──────────── --}}
  <section aria-labelledby="kr-returns" class="space-y-2" x-show="data && data.returns.length">
    <h2 id="kr-returns" class="text-lg font-semibold" style="color:var(--text-primary)">Returned to the pass</h2>
    <template x-for="i in (data ? data.returns : [])" :key="'t' + i.line">
      <article class="space-y-2 rounded-2xl border-2 border-amber-500 bg-amber-50 p-3 text-amber-900">
        <div class="text-base font-bold" x-text="'Table ' + tableLabel(i.group) + ' · ' + qty(i.service.return_pending) + '× ' + i.description"></div>
        <div class="text-xs">Not delivered again until confirmed at the pass.</div>
        <div class="grid grid-cols-2 gap-2" x-show="i.actions.release || i.actions.withdraw">
          <button type="button" x-show="i.actions.release" class="{{ $ghost }}" style="border-color:var(--card-border)" @click="open('release', i)">Fit to deliver</button>
          <button type="button" x-show="i.actions.withdraw" class="{{ $ghost }}" style="border-color:var(--card-border)" @click="open('withdraw', i)">Withdraw</button>
        </div>
      </article>
    </template>
  </section>

  {{-- ── Supervisor reviews ─────────────────────────────────────────── --}}
  <section aria-labelledby="kr-reviews" class="space-y-2" x-show="data && data.reviews.length">
    <h2 id="kr-reviews" class="text-lg font-semibold" style="color:var(--text-primary)">Service reviews</h2>
    <template x-for="i in (data ? data.reviews : [])" :key="'v' + i.line">
      <article class="space-y-2 rounded-2xl border-2 border-red-500 bg-red-50 p-3 text-red-900">
        <div class="text-base font-bold" x-text="'Table ' + tableLabel(i.group) + ' · ' + i.description"></div>
        <div class="text-sm" x-text="i.service.review_reason || (i.service.cancel_after ? 'Cancelled after ' + i.service.cancel_after + ' (' + qty(i.service.cancel_excess) + ' portion(s))' : (i.service.issues || []).join(' '))"></div>
        <div class="grid grid-cols-2 gap-2">
          <button type="button" x-show="i.actions.resolve" class="{{ $ghost }}" style="border-color:var(--card-border)" @click="open('resolve', i)">Resolve</button>
          <a x-show="i.group && i.group.bill && cfg.supervisor" :href="'{{ url('/kitchen/investigation/bills') }}/' + i.group.bill.original" class="{{ $ghost }} inline-flex items-center justify-center" style="border-color:var(--card-border)">Investigate</a>
        </div>
      </article>
    </template>
  </section>

  {{-- ── Recent history ─────────────────────────────────────────────── --}}
  <section aria-labelledby="kr-history" class="space-y-2">
    <h2 id="kr-history" class="text-lg font-semibold" style="color:var(--text-primary)">Recent history</h2>
    <ol class="divide-y rounded-2xl border bg-white" style="border-color:var(--card-border)">
      <template x-if="data && data.history.length === 0"><li class="px-4 py-3 text-sm" style="color:var(--text-muted)">No recent service actions.</li></template>
      <template x-for="h in (data ? data.history : [])" :key="'e' + h.id">
        <li class="flex items-start gap-3 px-4 py-2.5 text-sm" style="color:var(--text-primary)">
          <span class="w-12 shrink-0 tabular-nums" style="color:var(--text-muted)" x-text="fmtTime(h.at)"></span>
          <span class="min-w-0 flex-1">
            <span class="font-semibold" x-text="h.label"></span>
            <span x-text="(h.quantity !== null ? ' · ' + qty(h.quantity) + '× ' : ' · ') + (h.description || '') + (h.table ? ' · table ' + h.table : '')"></span>
            <span class="block text-xs" style="color:var(--text-muted)" x-text="(h.handler || '') + (h.actor && h.actor !== h.handler ? ' (recorded by ' + h.actor + ')' : '') + (h.reason ? ' — ' + h.reason : '')"></span>
          </span>
        </li>
      </template>
    </ol>
  </section>

  @include('kitchen.service._sheet')
</div>
@endsection
