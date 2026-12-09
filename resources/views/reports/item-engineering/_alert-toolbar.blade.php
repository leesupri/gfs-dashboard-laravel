{{-- Selection toolbar and the cost alert modal (inside the gfsCostAlerts component). --}}
@php $flaggedCount = count($alerting['flagged']); @endphp
<div class="flex flex-wrap items-center gap-2 rounded-2xl border bg-white px-4 py-2.5 shadow-sm" style="border-color:var(--card-border); box-shadow:var(--card-shadow)" role="toolbar" aria-label="Cost alert selection">
  <span class="text-xs font-medium" style="color:var(--text-primary)">
    <span x-text="selected.length">0</span> selected
  </span>
  <span class="hidden text-xs sm:inline" style="color:var(--text-muted)">·</span>
  <button type="button" @click="selectPage()" class="rounded-lg border px-2.5 py-1 text-xs transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">
    Select page ({{ $rows->count() }})
  </button>
  <button type="button" @click="selectFlagged()" @disabled($flaggedCount === 0)
    class="rounded-lg border px-2.5 py-1 text-xs transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50" style="border-color:var(--card-border); color:var(--text-secondary)"
    title="Every item in these filtered results (all {{ $rows->lastPage() }} {{ \Illuminate\Support\Str::plural('page', $rows->lastPage()) }}) at or above its alert warning threshold, high, critical or with a data issue (the Cost % target filter is not used here)">
    Select all flagged ({{ $flaggedCount }}, all pages)
  </button>
  <button type="button" @click="clear()" x-show="selected.length" x-cloak class="rounded-lg px-2.5 py-1 text-xs transition hover:bg-gray-50" style="color:var(--text-muted)">Clear selection</button>
  <div class="ml-auto flex items-center gap-2">
    <span x-show="tooMany" x-cloak class="text-xs text-red-600">At most {{ \App\Services\MenuCost\MenuCostAlertService::MAX_ITEMS }} items per alert</span>
    <button type="button" @click="openAlert(selected)" :disabled="selected.length === 0 || tooMany"
      class="inline-flex items-center gap-1.5 rounded-xl bg-green-600 px-3.5 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50">
      <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
      Batch cost alert
    </button>
  </div>
</div>

<template x-teleport="body">
  <div x-show="modal" x-cloak @keydown.escape.window="close()"
    class="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-0 sm:items-center sm:p-4"
    x-transition:enter="transition ease-gfs duration-300" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
    role="dialog" aria-modal="true" aria-labelledby="mca-title">
    <div @click.outside="close()" x-show="modal"
      x-transition:enter="transition ease-gfs duration-300" x-transition:enter-start="opacity-0 translate-y-3 scale-[0.98]" x-transition:enter-end="opacity-100 translate-y-0 scale-100"
      x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-[0.98]"
      class="gfs-card flex max-h-[92vh] w-full max-w-4xl flex-col overflow-hidden rounded-t-2xl sm:rounded-2xl">

      <div class="flex items-start justify-between gap-3 border-b px-5 py-4" style="border-color:var(--card-border)">
        <div>
          <h3 id="mca-title" class="font-semibold" style="color:var(--text-primary)"
            x-text="step === 'done' ? 'Cost alert saved' : (preview && preview.type === 'single' ? 'Send cost alert' : 'Batch cost alert')">Cost alert</h3>
          <p class="mt-0.5 text-xs" style="color:var(--text-muted)" x-show="preview && step !== 'done'" x-text="preview ? 'Subject: ' + preview.subject : ''"></p>
        </div>
        <button type="button" @click="close()" class="rounded-lg p-1 transition hover:bg-gray-100" aria-label="Close" style="color:var(--text-muted)">
          <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
      </div>

      <div class="flex-1 overflow-y-auto px-5 py-4">
        <div x-show="step === 'loading'" class="flex items-center gap-2 py-8 text-sm" style="color:var(--text-muted)">
          <span class="h-4 w-4 animate-spin rounded-full border-2 border-green-600 border-t-transparent" aria-hidden="true"></span>
          Calculating the selected items with the current filters…
        </div>

        <div x-show="error" x-cloak class="mb-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" x-text="error"></div>

        <template x-if="preview && ['preview', 'confirm', 'sending'].includes(step)">
          <div class="space-y-4">
            <div x-show="preview.missing > 0" class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
              x-text="preview.missing + ' selected item(s) are not in the current results and were left out.'"></div>
            <div x-show="preview.open.length" class="rounded-xl border border-blue-200 bg-blue-50 px-3 py-2 text-xs text-blue-800"
              x-text="'Already in unresolved alert(s): ' + preview.open.join(', ') + '. A new alert is still possible.'"></div>

            <div x-show="preview.canSend && !preview.emailEnabled" role="status" class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
              E-mail delivery is switched off by an administrator (Settings → Menu Cost Alerts), so this alert cannot be sent now. Save it as a draft; it can be sent from its alert page later.
            </div>

            <div x-html="preview.html"></div>

            <div x-show="step === 'preview'" class="grid gap-4 sm:grid-cols-2">
              <div>
                <p class="mb-1.5 text-xs font-semibold" style="color:var(--text-secondary)">Recipients</p>
                <template x-if="preview.groups.length === 0">
                  <p class="text-xs" style="color:var(--text-muted)">No recipient group has addresses yet. An administrator sets them in Settings → Menu Cost Alerts → Recipients. You can still save a draft.</p>
                </template>
                <div class="space-y-1.5">
                  <template x-for="g in preview.groups" :key="g.id">
                    <label class="flex items-center gap-2 text-sm" style="color:var(--text-primary)">
                      <input type="checkbox" class="h-4 w-4 rounded border-gray-300 text-green-600 focus:ring-green-500" :value="g.id" x-model.number="groups">
                      <span x-text="g.name"></span>
                      <span class="text-xs" style="color:var(--text-muted)" x-text="'(' + g.count + ' address' + (g.count === 1 ? '' : 'es') + ')'"></span>
                    </label>
                  </template>
                </div>
              </div>
              <div>
                <label for="mca-notes" class="mb-1.5 block text-xs font-semibold" style="color:var(--text-secondary)">Notes (optional)</label>
                <textarea id="mca-notes" x-model="notes" rows="4" maxlength="2000" placeholder="What should the recipients check?"
                  class="w-full rounded-xl px-3 py-2 text-sm outline-none transition focus:ring-2 focus:ring-green-100"
                  style="background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)"></textarea>
              </div>
            </div>

            <div x-show="step === 'confirm' || step === 'sending'" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
              <p class="font-semibold">Send this alert now?</p>
              <p class="mt-1 text-xs">To <span x-text="chosenNames()"></span> — <span x-text="chosenCount()"></span> unique address(es). The alert and its figures are stored and the send is logged.</p>
              <p class="mt-1.5 text-[11px] font-semibold">Final recipients</p>
              <ul class="mt-0.5 max-h-32 overflow-y-auto break-all text-xs" aria-label="Final recipient addresses">
                <template x-for="e in chosenEmails()" :key="e"><li x-text="e"></li></template>
              </ul>
              <p x-show="duplicateCount() > 0" class="mt-1 text-[11px]" x-text="duplicateCount() + ' address(es) appear in more than one chosen group; each receives one e-mail.'"></p>
            </div>
          </div>
        </template>

        <template x-if="step === 'done' && result">
          <div class="space-y-3 py-4 text-sm" style="color:var(--text-primary)">
            <p x-text="result.message"></p>
            <p class="text-xs" style="color:var(--text-muted)">"Sent" means the mail server accepted the message; it is not proof that it reached each inbox.</p>
            <a :href="result.url" class="inline-flex items-center gap-1.5 rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-green-700">Open alert <span x-text="result.reference"></span></a>
          </div>
        </template>
      </div>

      <div x-show="preview && ['preview', 'confirm', 'sending'].includes(step)" class="flex flex-wrap items-center justify-end gap-2 border-t px-5 py-3" style="border-color:var(--card-border)">
        <template x-if="step === 'preview'">
          <div class="flex flex-wrap items-center justify-end gap-2">
            <button type="button" @click="close()" class="rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Cancel</button>
            <button type="button" @click="submit('draft')" :disabled="busy" class="rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Save draft</button>
            <button type="button" x-show="preview.canSend" @click="step = 'confirm'" :disabled="groups.length === 0 || !preview.emailEnabled"
              class="rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50">Review &amp; send</button>
          </div>
        </template>
        <template x-if="step === 'confirm' || step === 'sending'">
          <div class="flex flex-wrap items-center justify-end gap-2">
            <button type="button" @click="step = 'preview'" :disabled="step === 'sending'" class="rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Back</button>
            <button type="button" @click="submit('send')" :disabled="step === 'sending'"
              class="inline-flex items-center gap-2 rounded-xl bg-red-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-red-700 active:scale-95 disabled:opacity-60">
              <span x-show="step === 'sending'" class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-white border-t-transparent" aria-hidden="true"></span>
              <span x-text="step === 'sending' ? 'Sending…' : 'Send now'"></span>
            </button>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>
