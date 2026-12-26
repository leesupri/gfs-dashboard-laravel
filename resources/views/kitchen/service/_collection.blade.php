{{--
  Pass collection board (phase6b-implementation.md, section 6). Rendered client-side from the collection feed:
  portal records only. $big: full-screen touch display. Every state has an icon and words, never colour alone.
--}}
@php
  $t = $big ? ['head' => 'text-xl sm:text-2xl', 'desc' => 'text-lg', 'meta' => 'text-sm', 'btn' => 'min-h-12 px-4 text-base', 'grid' => 'grid-cols-1 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 min-[2400px]:grid-cols-5 min-[3200px]:grid-cols-6']
            : ['head' => 'text-base sm:text-lg', 'desc' => 'text-base', 'meta' => 'text-xs', 'btn' => 'min-h-11 px-3 text-sm', 'grid' => 'grid-cols-1 md:grid-cols-2 xl:grid-cols-3 min-[1800px]:grid-cols-4 min-[2400px]:grid-cols-5 min-[3200px]:grid-cols-6'];
  $chip = 'inline-flex max-w-full items-center gap-1 rounded-lg px-2 py-0.5 text-xs font-medium ring-1 ring-inset';
  $tabs = [['all', 'All'], ['waiting', 'Waiting for collection'], ['in_hand', 'Collected, not served'], ['returned', 'Returned'], ['review', 'Review']];
@endphp

@include('kitchen.service._status')

<form class="flex flex-wrap items-center gap-2" @submit.prevent="apply()" role="search">
  <label for="kc-q" class="sr-only">Search by table, bill, order number or item</label>
  <input id="kc-q" type="search" x-model="filters.q" maxlength="80" placeholder="Table, bill, order no. or item"
    class="{{ $big ? 'min-h-12 text-base' : 'min-h-11 text-sm' }} w-full min-w-0 flex-1 basis-full rounded-xl border bg-white px-3 outline-none sm:max-w-xs sm:basis-auto focus:border-green-500 focus:ring-2 focus:ring-green-500/20"
    style="border-color:var(--card-border); color:var(--text-primary)">
  @if ($stations->count() > 1)
    <label for="kc-station" class="sr-only">Station</label>
    <select id="kc-station" x-model="filters.station" @change="apply()" class="{{ $big ? 'min-h-12 text-base' : 'min-h-11 text-sm' }} rounded-xl border bg-white px-3" style="border-color:var(--card-border); color:var(--text-primary)">
      <option value="">All stations</option>
      @foreach ($stations as $st)
        <option value="{{ $st->id }}">{{ $st->code }} · {{ $st->name }}</option>
      @endforeach
    </select>
  @endif
  <button type="submit" class="{{ $t['btn'] }} rounded-xl border bg-white font-medium" style="border-color:var(--card-border); color:var(--text-primary)">Search</button>
</form>
<div class="flex flex-wrap gap-2" role="group" aria-label="Show">
  @foreach ($tabs as [$key, $text])
    <button type="button" class="{{ $t['btn'] }} rounded-xl border font-medium" :class="filters.filter === '{{ $key }}' ? 'border-green-600 bg-green-50 text-green-800' : 'bg-white'"
      style="border-color:var(--card-border); color:var(--text-primary)" @click="setFilter('{{ $key }}')" :aria-pressed="filters.filter === '{{ $key }}'">{{ $text }}</button>
  @endforeach
</div>

{{-- Totals: portions, per state (never a sum across different items' units in one number per item) --}}
<div class="flex flex-wrap gap-x-5 gap-y-1 {{ $t['meta'] }}" style="color:var(--text-primary)" x-show="data">
  <span><strong class="tabular-nums" x-text="data ? data.totals.orders : 0"></strong> order(s)</span>
  <span>✓ <strong class="tabular-nums" x-text="data ? qty(data.totals.waiting) : 0"></strong> portion(s) waiting for collection</span>
  <span>⇢ <strong class="tabular-nums" x-text="data ? qty(data.totals.in_hand) : 0"></strong> collected, not served</span>
  <span x-show="data && Number(data.totals.returned) > 0">↩ <strong class="tabular-nums" x-text="data ? qty(data.totals.returned) : 0"></strong> returned</span>
  <span x-show="data && data.totals.review > 0" class="text-red-800">! <strong x-text="data ? data.totals.review : 0"></strong> under review</span>
  <span class="opacity-80">Waiting and overdue colours use the configured thresholds (visual only, no exception).</span>
</div>

{{-- Never hide orders silently: the list is bounded, the totals above count every order (section 21.6) --}}
<template x-if="data && data.pages > 1">
  <nav aria-label="Order pages" class="flex flex-wrap items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
    <span role="status">Orders <span class="tabular-nums" x-text="(data.page - 1) * data.per_page + 1"></span>–<span class="tabular-nums" x-text="(data.page - 1) * data.per_page + data.groups.length"></span> of <span class="tabular-nums" x-text="data.total"></span> (page <span class="tabular-nums" x-text="data.page"></span> of <span class="tabular-nums" x-text="data.pages"></span>): under review, returned and the longest waiting first. The totals above count every order.</span>
    <span class="ml-auto flex gap-2">
      <button type="button" class="min-h-[44px] rounded-lg border border-amber-300 bg-white px-3 font-medium disabled:opacity-40" :disabled="data.page <= 1" @click="goPage(data.page - 1)">Previous</button>
      <button type="button" class="min-h-[44px] rounded-lg border border-amber-300 bg-white px-3 font-medium disabled:opacity-40" :disabled="data.page >= data.pages" @click="goPage(data.page + 1)">Next</button>
    </span>
  </nav>
</template>
<template x-if="data && data.open_service_bound">
  <div role="status" class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">More than <span class="tabular-nums" x-text="data.open_service_bound"></span> orders have portions in hand or under review: the oldest <span class="tabular-nums" x-text="data.open_service_bound"></span> are loaded. Complete or resolve them to bring the rest in.</div>
</template>

<template x-if="loaded && groups().length === 0">
  <div class="rounded-2xl border bg-white px-4 py-8 text-center {{ $t['desc'] }}" style="border-color:var(--card-border); color:var(--text-muted)">Nothing waiting at the pass.</div>
</template>

<div class="grid gap-3 {{ $t['grid'] }}" :class="selectedItems().length ? 'pb-24' : ''">
  <template x-for="g in groups()" :key="g.key">
    <article class="flex min-w-0 flex-col gap-2 rounded-2xl border-2 p-3" :class="stateTone(g.service.state)">
      <header class="flex flex-wrap items-start gap-x-3 gap-y-1">
        <div class="min-w-0">
          <div class="{{ $t['head'] }} font-bold" x-text="'Table ' + tableLabel(g)"></div>
          <div class="{{ $t['meta'] }} opacity-80" x-text="'Order ' + (g.send.order_no || g.send.quinos_kitchen_order_id) + (g.send.count > 1 ? ' · send ' + g.send.seq + ' of ' + g.send.count : '') + ' · bill ' + g.bill.original + (g.bill.current && g.bill.current !== g.bill.original ? ' → ' + g.bill.current : '') + (g.type ? ' · ' + g.type : '')"></div>
        </div>
        <div class="ml-auto text-right">
          <div class="{{ $t['meta'] }} font-semibold"><span aria-hidden="true" x-text="stateIcon(g.service.state)"></span> <span x-text="g.service.label"></span></div>
          <div x-show="g.coordination.label !== g.service.label" class="{{ $t['meta'] }} opacity-80" x-text="g.coordination.label"></div>
        </div>
      </header>

      <div class="flex flex-wrap gap-1">
        <span x-show="g.ready_since && Number(g.service.waiting) > 0" class="{{ $chip }} bg-white/60 ring-current/30" x-text="'Ready ' + fmtTime(g.ready_since) + ' · waiting ' + minutes(g.ready_since) + ' min'"></span>
        <span x-show="g.send.count > 1 && g.send.seq > 1" class="{{ $chip }} bg-white/60 ring-current/30">+ Additional order</span>
        <span x-show="g.coordination.release && g.coordination.release.mode !== 'together'" class="{{ $chip }} bg-white/60 ring-current/30" x-text="g.coordination.release.label"></span>
        <span x-show="g.flags.cancellation" class="{{ $chip }} bg-red-50 text-red-800 ring-red-300">✕ Cancellation recorded</span>
        <span x-show="g.bill.moved === 'reliable'" class="{{ $chip }} bg-white/60 ring-current/30" x-text="'Moved from ' + (g.table.at_send || 'bill ' + g.bill.original)"></span>
        <span x-show="g.bill.moved === 'uncertain'" class="{{ $chip }} bg-red-50 text-red-800 ring-red-300">! Bill movement uncertain: nothing is redirected</span>
        <span x-show="g.hidden_items" class="{{ $chip }} bg-amber-100 text-amber-900 ring-amber-300" x-text="'◐ ' + g.hidden_items + ' item(s) at stations outside your view'"></span>
        <span x-show="g.historical" class="{{ $chip }} bg-white/60 ring-current/30">Imported outside coverage</span>
      </div>
      <div x-show="g.coordination.review_reason" class="{{ $t['meta'] }} font-medium text-red-800" x-text="g.coordination.review_reason"></div>
      <div x-show="(g.coordination.missing || []).length" class="{{ $t['meta'] }} flex flex-wrap gap-x-3 text-red-800">
        <span>Blocking:</span>
        <template x-for="m in (g.coordination.missing || [])" :key="m.reference">
          <span><a x-show="m.url" :href="m.url" class="font-semibold underline" x-text="m.reference"></a><span x-show="!m.url" class="font-semibold" x-text="m.reference + ' (ask a supervisor)'"></span></span>
        </template>
      </div>

      <ul class="divide-y divide-current/10">
        <template x-for="i in g.items" :key="i.line">
          <li class="py-2" :class="i.service.state === 'cancelled' ? 'opacity-60' : ''">
            <div class="flex items-start gap-2">
              <button type="button" x-show="selectable(i)" @click="toggle(i)" :aria-pressed="isSelected(i)" :aria-label="'Select ' + i.description"
                class="mt-0.5 flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-xl border-2 bg-white text-lg font-bold"
                :class="isSelected(i) ? 'border-green-600 text-green-700' : 'border-gray-300 text-transparent'"><span x-text="isSelected(i) ? '✓' : ''"></span></button>
              <span x-show="!selectable(i)" class="mt-1 w-11 shrink-0 text-center {{ $t['desc'] }}" aria-hidden="true" x-text="stateIcon(i.service.state)"></span>
              <div class="min-w-0 flex-1">
                <div class="{{ $t['desc'] }} font-semibold" :class="i.service.state === 'cancelled' ? 'line-through' : ''">
                  <span class="tabular-nums" x-text="(Number(i.effective) < Number(i.quantity_sent) ? qty(i.effective) + ' of ' + qty(i.quantity_sent) : qty(i.effective)) + '×'"></span> <span x-text="i.description"></span>
                </div>
                <div x-show="i.modifiers.length || i.children.length" class="{{ $t['meta'] }}">
                  <template x-for="m in i.modifiers"><span class="mr-2" x-text="'· ' + m"></span></template>
                  <template x-for="c in i.children"><span class="mr-2" :class="c.cancelled ? 'line-through' : ''" x-text="'+ ' + qty(c.quantity) + '× ' + c.description"></span></template>
                </div>
                <div x-show="i.instructions.length" class="{{ $t['meta'] }} font-medium italic" x-text="'“' + i.instructions.join('; ') + '”'"></div>
                <div class="{{ $t['meta'] }} flex flex-wrap gap-x-3 opacity-90">
                  <template x-for="s in i.stations" :key="(s.id || 0) + s.state"><span x-text="(s.code || 'No station') + ': ' + s.label"></span></template>
                  <span x-text="i.service.mode_label"></span>
                </div>
                {{-- Progress: served, in hand, waiting, not ready (portions of this item only) --}}
                <div class="mt-1 flex h-2.5 w-full overflow-hidden rounded-full bg-white/60 ring-1 ring-inset ring-current/20" aria-hidden="true">
                  <div class="bg-green-700" :style="'width:' + (100 * Number(i.service.served_total) / Math.max(Number(i.effective), 0.001)) + '%'"></div>
                  <div class="bg-indigo-500" :style="'width:' + (100 * Number(i.service.in_hand) / Math.max(Number(i.effective), 0.001)) + '%'"></div>
                  <div class="bg-green-400" :style="'width:' + (100 * Number(i.service.waiting) / Math.max(Number(i.effective), 0.001)) + '%'"></div>
                </div>
                <div class="{{ $t['meta'] }} mt-0.5 flex flex-wrap gap-x-3 tabular-nums">
                  <span x-show="Number(i.service.waiting) > 0" x-text="'✓ ' + qty(i.service.waiting) + ' waiting'"></span>
                  <span x-show="Number(i.service.in_hand) > 0" x-text="'⇢ ' + qty(i.service.in_hand) + ' collected' + (i.holders.length ? ' (' + i.holders.map((h) => h.name + ' ' + qty(h.quantity)).join(', ') + ')' : '')"></span>
                  <span x-show="Number(i.service.served_total) > 0" x-text="'✓✓ ' + qty(i.service.served_total) + ' served'"></span>
                  <span x-show="Number(i.service.return_pending) > 0" class="font-semibold" x-text="'↩ ' + qty(i.service.return_pending) + ' returned, awaiting decision'"></span>
                  <span x-show="Number(i.service.not_ready) > 0" x-text="'… ' + qty(i.service.not_ready) + ' not ready'"></span>
                </div>
                <div x-show="waitLevel(i) === 'waiting'" class="{{ $t['meta'] }} font-semibold text-amber-800" x-text="'◷ Waiting for collection · ' + minutes(i.ready_since) + ' min'"></div>
                <div x-show="waitLevel(i) === 'overdue'" class="{{ $t['meta'] }} font-semibold text-red-800" x-text="'⚠ Collection overdue · ' + minutes(i.ready_since) + ' min'"></div>
                <div x-show="i.service.gate_label && Number(i.service.waiting) <= 0 && i.service.state === 'not_ready'" class="{{ $t['meta'] }} opacity-80" x-text="i.service.gate_label"></div>
                <div x-show="i.service.confirm || i.actions.provisional_only" class="{{ $t['meta'] }} font-medium text-amber-800" x-text="i.actions.provisional_only ? 'Collection stale: new collection blocked (food already taken can be recorded as provisional)' : 'Needs confirmation: ' + i.service.gate_label" :title="i.service.gate_label"></div>
                <div x-show="Number(i.service.provisional_records) > 0" class="{{ $t['meta'] }} font-medium text-amber-800" x-text="'◌ ' + i.service.provisional_records + ' provisional record(s): made while collection was stale, not verified'"></div>
                <div x-show="i.service.cancel_after" class="{{ $t['meta'] }} font-semibold text-red-800" x-text="'✕ Cancelled after ' + (i.service.cancel_after === 'service' ? 'service' : 'collection') + ' (' + qty(i.service.cancel_excess) + '): a supervisor decides'"></div>
                <div x-show="i.service.review_reason" class="{{ $t['meta'] }} font-medium text-red-800" x-text="i.service.review_reason"></div>
                <div x-show="i.destination_changed" class="{{ $t['meta'] }} font-medium text-red-800" x-text="'Collected for table ' + i.table_at_collection + '; now ' + tableLabel(g)"></div>
                <div x-show="i.problem" class="{{ $t['meta'] }} font-medium text-amber-800" x-text="i.problem ? 'Problem reported: ' + i.problem.kind : ''"></div>
              </div>
            </div>
            {{-- Actions on their own row under the item: the description keeps the card's full width --}}
            <div class="mt-2 flex flex-wrap gap-2 pl-[3.25rem]" x-show="i.actions.collect || i.actions.serve_direct || i.actions.release || i.actions.withdraw || i.actions.resolve">
                <button type="button" x-show="i.actions.collect && !i.actions.provisional_only" class="{{ $t['btn'] }} rounded-xl bg-green-600 font-semibold text-white" @click="open('collect', { ...i, group: g })">Collect</button>
                <button type="button" x-show="i.actions.collect && i.actions.provisional_only" class="{{ $t['btn'] }} rounded-xl border border-amber-500 bg-white font-medium text-amber-900" @click="open('collect', { ...i, group: g }, { alreadyTaken: true })">Already taken…</button>
                <button type="button" x-show="i.actions.serve_direct" class="{{ $t['btn'] }} rounded-xl border bg-white font-medium" style="border-color:var(--card-border)" @click="open('serve_direct', { ...i, group: g })">Served directly</button>
                <button type="button" x-show="i.actions.release" class="{{ $t['btn'] }} rounded-xl border bg-white font-medium" style="border-color:var(--card-border)" @click="open('release', { ...i, group: g })">Fit to deliver</button>
                <button type="button" x-show="i.actions.withdraw" class="{{ $t['btn'] }} rounded-xl border bg-white font-medium" style="border-color:var(--card-border)" @click="open('withdraw', { ...i, group: g })">Withdraw</button>
                <button type="button" x-show="i.actions.resolve" class="{{ $t['btn'] }} rounded-xl border bg-white font-medium" style="border-color:var(--card-border)" @click="open('resolve', { ...i, group: g })">Resolve</button>
            </div>
          </li>
        </template>
      </ul>
      <footer class="mt-auto flex flex-wrap items-center gap-2 {{ $t['meta'] }}">
        <button type="button" x-show="g.items.filter((i) => selectable(i)).length > 1" class="{{ $t['btn'] }} rounded-xl bg-green-700 font-semibold text-white"
          @click="open('collect', g.items.filter((i) => selectable(i)).map((i) => ({ ...i, group: g })))"
          x-text="'Collect all releasable (' + g.items.filter((i) => selectable(i)).length + ')'"></button>
        <span x-text="g.service.items + ' item(s)' + (Number(g.service.not_ready) > 0 ? ' · ' + qty(g.service.not_ready) + ' portion(s) still at the stations' : '')"></span>
        <a x-show="g.links.investigation" :href="g.links.investigation" class="ml-auto inline-flex min-h-11 items-center underline">Order Investigation</a>
      </footer>
    </article>
  </template>
</div>

{{-- Selection bar: a confirmation summary opens before anything is saved --}}
<div x-show="selectedItems().length" class="fixed inset-x-0 bottom-0 z-[60] border-t bg-white px-3 py-2 shadow-lg" style="border-color:var(--card-border); padding-bottom:max(0.5rem, var(--gfs-safe-b, 0px))">
  <div class="mx-auto flex max-w-5xl flex-wrap items-center gap-2">
    <span class="{{ $t['desc'] }} font-semibold" style="color:var(--text-primary)" x-text="selectedItems().length + ' item(s) selected'"></span>
    <button type="button" class="{{ $t['btn'] }} ml-auto rounded-xl border bg-white" style="border-color:var(--card-border); color:var(--text-primary)" @click="clearSelection()">Clear</button>
    <button type="button" class="{{ $t['btn'] }} rounded-xl bg-green-600 font-semibold text-white" @click="open('collect', selectedItems())">Collect selected</button>
  </div>
</div>

@include('kitchen.service._sheet')
