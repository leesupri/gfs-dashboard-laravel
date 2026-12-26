{{-- Connection, collection and freshness (Phase 6B): always above the work. --}}
<div class="space-y-2" aria-live="polite">
  <template x-if="error">
    <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800" role="alert">
      <strong>Connection problem.</strong> <span x-text="error"></span>
      <span class="opacity-80" x-text="lastOk ? 'Showing what was received at ' + fmtTime(new Date(lastOk).toISOString()) + ' — not current.' : 'Nothing received yet.'"></span>
      <button type="button" @click="poll(true)" class="ml-auto min-h-11 rounded-lg border border-red-300 bg-white px-3 text-sm font-medium text-red-800">Retry now</button>
    </div>
  </template>
  <template x-if="!error && loaded && isStale()">
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800" role="status">
      Not refreshed for <span x-text="fmtDuration(dataAge())"></span>. What is shown may be out of date; every action is checked again when saved.
    </div>
  </template>
  <template x-if="data && data.provisional">
    <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800" role="alert">
      <strong>Provisional.</strong>
      <span x-text="data.health && data.health.collector.last_success_at ? 'The last collection from Quinos was at ' + fmtTime(data.health.collector.last_success_at) + '.' : 'No collection has succeeded yet.'"></span>
      Cancellations and table moves made in Quinos since then are not known: new collection is blocked. Food already taken can be recorded as provisional (a supervisor reviews it); serving food already in hand is recorded as provisional.
    </div>
  </template>
  <template x-if="toast">
    <div class="rounded-2xl border border-green-200 bg-green-50 px-4 py-2.5 text-sm font-medium text-green-900" role="status" x-text="toast.text"></div>
  </template>
</div>
<div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs" style="color:var(--text-muted)">
  <span class="inline-flex items-center gap-1.5">
    <span class="h-2.5 w-2.5 rounded-full" :class="error ? 'bg-red-500' : (notCurrent() ? 'bg-amber-500' : 'bg-green-500')" aria-hidden="true"></span>
    <span x-text="error ? 'Offline' : (notCurrent() ? 'Not current' : 'Live')"></span>
  </span>
  <span>Last refresh <span class="tabular-nums" x-text="lastOk ? fmtTime(new Date(lastOk).toISOString()) : '—'"></span></span>
  <span>Collection <span class="tabular-nums" x-text="data && data.health ? fmtTime(data.health.collector.last_success_at) : '—'"></span></span>
  <span x-show="cfg.shared" class="font-medium" style="color:var(--text-primary)">Shared screen: choose who handles the food for every action</span>
  <span x-show="cfg.displayOnly" class="font-medium" style="color:var(--text-primary)">Display only</span>
  <span class="ml-auto">Source: portal records only (never Quinos)</span>
</div>
