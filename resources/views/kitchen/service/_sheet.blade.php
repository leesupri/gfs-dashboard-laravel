{{--
  Action sheet (Phase 6B): the confirmation summary before anything is saved. One request, all or nothing;
  quantities never above what is available; the server checks everything again.
--}}
<template x-if="sheet">
  <div class="fixed inset-0 z-[70] flex items-end justify-center bg-black/40 sm:items-center" @keydown.escape.window="close()" @click.self="close()">
    <div id="ks-sheet" tabindex="-1" role="dialog" aria-modal="true" :aria-label="label(sheet.action)"
      class="max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-t-3xl border bg-white p-4 shadow-xl outline-none sm:rounded-3xl"
      style="border-color:var(--card-border); color:var(--text-primary); padding-bottom:max(1rem, var(--gfs-safe-b, 0px))">
      <header class="mb-3 flex items-start gap-2">
        <div class="min-w-0">
          <h2 class="text-lg font-semibold" x-text="label(sheet.action) + (sheet.bulk ? ' · ' + sheet.items.length + ' items' : '')"></h2>
          <p class="text-xs" style="color:var(--text-muted)">Check before saving. Nothing is sent to Quinos or printed.</p>
        </div>
        <button type="button" class="ml-auto min-h-11 min-w-11 rounded-xl border bg-white text-lg" style="border-color:var(--card-border)" @click="close()" aria-label="Close">✕</button>
      </header>

      <ul class="divide-y" style="border-color:var(--card-border)">
        <template x-for="it in sheet.items" :key="it.line">
          <li class="py-2.5">
            <div class="flex items-start gap-2">
              <div class="min-w-0 flex-1">
                <div class="font-semibold" x-text="it.description"></div>
                <div class="text-xs" style="color:var(--text-muted)" x-text="'Table ' + it.table + (it.order ? ' · order ' + it.order : '')"></div>
                <div x-show="it.modifiers && it.modifiers.length" class="text-xs" x-text="(it.modifiers || []).map((m) => '· ' + m).join(' ')"></div>
                <div x-show="it.instructions && it.instructions.length" class="text-xs italic" x-text="'“' + (it.instructions || []).join('; ') + '”'"></div>
                <div x-show="it.cancellation" class="text-xs font-medium text-red-800">✕ Cancellation recorded on this item</div>
              </div>
              <template x-if="it.max !== null">
                <div class="flex shrink-0 items-center gap-1" role="group" :aria-label="'Quantity for ' + it.description">
                  <button type="button" class="min-h-11 min-w-11 rounded-xl border bg-white text-lg font-semibold" style="border-color:var(--card-border)"
                    @click="it.quantity = Math.max(Math.min(1, it.max), Math.round((Number(it.quantity) - 1) * 1000) / 1000)" aria-label="One less">−</button>
                  <input type="number" inputmode="decimal" step="any" min="0" :max="it.max" x-model.number="it.quantity"
                    class="h-11 w-20 rounded-xl border bg-white text-center text-lg tabular-nums" style="border-color:var(--card-border); color:var(--text-primary)" :aria-label="'Portions of ' + it.description">
                  <button type="button" class="min-h-11 min-w-11 rounded-xl border bg-white text-lg font-semibold" style="border-color:var(--card-border)"
                    @click="it.quantity = Math.min(it.max, Math.round((Number(it.quantity) + 1) * 1000) / 1000)" aria-label="One more">+</button>
                </div>
              </template>
            </div>
            <div x-show="it.max !== null" class="mt-1 text-xs" style="color:var(--text-muted)" x-text="'Available: ' + qty(it.max)"></div>
            <div x-show="it.changed" class="mt-1 text-xs font-semibold text-amber-800">Changed since you opened this: check the quantity again.</div>
            <div x-show="resultText(it.line)" class="mt-1 text-sm font-medium text-red-800" x-text="resultText(it.line)"></div>
            {{-- After a table change: the table it was served at, named for this item (never a bare checkbox) --}}
            <template x-if="it.needDest">
              <div class="mt-2 rounded-xl border border-amber-200 bg-amber-50 p-2 text-sm text-amber-900">
                <template x-if="it.destFree">
                  <label class="block"><span class="font-medium">Served at table</span>
                    <input type="text" maxlength="40" x-model="it.destTable" class="mt-1 min-h-11 w-full rounded-lg border bg-white px-3 text-base" style="border-color:var(--card-border); color:var(--text-primary)">
                  </label>
                </template>
                <label class="mt-1 flex min-h-11 items-start gap-2"><input type="checkbox" class="mt-0.5 h-5 w-5" x-model="it.destConfirmed">
                  <span x-text="it.destFree ? 'Supervisor: I record that it was served at the table named (the bill movement is uncertain; reason required).' : 'Served at table ' + it.destTable + ' (the bill moved there after collection).'"></span></label>
              </div>
            </template>
          </li>
        </template>
      </ul>
      <p x-show="sheet.bulk" class="mt-2 text-sm font-medium" x-text="'Total: ' + qty(sheetTotal()) + ' portion(s) across ' + sheet.items.length + ' items. All are saved together, or none.'"></p>

      {{-- Shared screen: the person handling the food (never the shared account) --}}
      <template x-if="needsHandler()">
        <div class="mt-3">
          <label for="ks-handler" class="text-sm font-medium">Who is handling the food?</label>
          <select id="ks-handler" x-model="handlerId" class="mt-1 min-h-12 w-full rounded-xl border bg-white px-3 text-base" style="border-color:var(--card-border); color:var(--text-primary)">
            <option value="">Choose a staff member</option>
            <template x-for="h in handlers()" :key="h.id"><option :value="String(h.id)" x-text="h.name"></option></template>
          </select>
          <p class="mt-1 text-xs" style="color:var(--text-muted)">Recorded as selected on a shared screen (not verified). Only staff with this permission who are assigned to the item's station(s) are listed.</p>
        </div>
      </template>

      <template x-if="sheet.action === 'return'">
        <div class="mt-3">
          <label for="ks-kind" class="text-sm font-medium">Why is it returned?</label>
          <select id="ks-kind" x-model="sheet.kind" class="mt-1 min-h-12 w-full rounded-xl border bg-white px-3 text-base" style="border-color:var(--card-border); color:var(--text-primary)">
            <option value="">Choose a reason</option>
            <template x-for="(text, key) in cfg.returnReasons" :key="key"><option :value="key" x-text="text"></option></template>
          </select>
          <p class="mt-1 text-xs" style="color:var(--text-muted)">Returned food is not delivered again until someone at the pass confirms it.</p>
        </div>
      </template>
      <template x-if="sheet.action === 'problem'">
        <div class="mt-3">
          <label for="ks-problem" class="text-sm font-medium">What is the problem?</label>
          <select id="ks-problem" x-model="sheet.kind" class="mt-1 min-h-12 w-full rounded-xl border bg-white px-3 text-base" style="border-color:var(--card-border); color:var(--text-primary)">
            <option value="">Choose</option>
            <template x-for="(text, key) in cfg.problemKinds" :key="key"><option :value="key" x-text="text"></option></template>
          </select>
        </div>
      </template>
      <template x-if="needsReason() || sheet.action === 'return' || sheet.action === 'problem' || sheet.action === 'serve_direct' || sheet.items.some((it) => it.destFree)">
        <div class="mt-3">
          <label for="ks-reason" class="text-sm font-medium" x-text="needsReason() || (sheet.action === 'return' && sheet.kind === 'other') ? 'Reason (required)' : 'Note (optional)'"></label>
          <textarea id="ks-reason" x-model="sheet.reason" rows="2" maxlength="255" class="mt-1 w-full rounded-xl border bg-white px-3 py-2 text-base" style="border-color:var(--card-border); color:var(--text-primary)"></textarea>
        </div>
      </template>
      {{-- Collection stale: no normal collection. Food that already left the pass is recorded as provisional, for a supervisor. --}}
      <template x-if="sheet.offerTaken && (sheet.action === 'collect' || sheet.action === 'serve_direct')">
        <label class="mt-3 flex min-h-11 items-start gap-2 rounded-xl border border-amber-300 bg-amber-50 p-2 text-sm text-amber-900">
          <input type="checkbox" class="mt-0.5 h-5 w-5" x-model="sheet.alreadyTaken">
          <span>Collection from Quinos is stale, so new collection is blocked. Tick only if the food <strong>has already left the pass</strong>: it is recorded as PROVISIONAL with your note, and a supervisor checks it against Quinos.</span>
        </label>
      </template>
      <template x-if="sheet.action === 'resolve'">
        <label class="mt-3 flex min-h-11 items-start gap-2 text-sm"><input type="checkbox" class="mt-1 h-5 w-5" x-model="sheet.settle"> <span x-text="confirmText('settle_excess') + ' (needed when a cancellation came after collection or service)'"></span></label>
      </template>

      {{-- Explicit confirmations the server asks for: recorded on the event --}}
      <template x-for="k in sheet.needConfirm" :key="k">
        <label class="mt-3 flex min-h-11 items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-2 text-sm text-amber-900">
          <input type="checkbox" class="mt-0.5 h-5 w-5" x-model="sheet.confirm[k]"> <span x-text="confirmText(k)"></span>
        </label>
      </template>

      <div x-show="sheet.error" class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert" x-text="sheet.error"></div>
      <div class="mt-4 flex gap-2">
        <button type="button" class="min-h-12 flex-1 rounded-xl border bg-white px-4 text-base" style="border-color:var(--card-border)" @click="close()">Cancel</button>
        <button type="button" class="min-h-12 flex-[2] rounded-xl bg-green-600 px-4 text-base font-semibold text-white disabled:opacity-50" :disabled="!canSubmit()" @click="submit()"
          x-text="sheet.busy ? 'Saving…' : label(sheet.action) + (sheet.items.length && sheet.items[0].max !== null ? ' · ' + qty(sheetTotal()) : '')"></button>
      </div>
    </div>
  </div>
</template>
