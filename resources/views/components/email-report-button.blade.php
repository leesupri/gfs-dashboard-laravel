{{--
  "Email" button + popup for a report page. Emails the same file the Export button downloads,
  using the page's current filters. Usage: <x-email-report-button report="summarySales" />
  (keys: App\Services\ReportMailer::REPORTS)
--}}
@props(['report'])

@php
  $def       = \App\Services\ReportMailer::REPORTS[$report] ?? null;
  $staffUser = $currentStaffUser ?? null;
  $canEmail  = $def && $staffUser && $staffUser->hasAccess('reports.email') && $staffUser->hasAccess($def['permission']);
@endphp

@if($canEmail)
@php
  $isMine   = old('_email_report') === $report;
  $openNow  = $isMine && $errors->any();
  $start    = $isMine ? old('start') : request('start', now()->toDateString());
  $end      = $isMine ? old('end')   : request('end',   now()->toDateString());
  $to       = $isMine ? old('recipients') : ($staffUser->email ?? '');
  $note     = $isMine ? old('note') : '';
  $params   = collect(request()->query())->except(['start', 'end', 'page', 'export'])->filter(fn ($v) => is_scalar($v) && $v !== '');
  $optDates = !$def['dated'] && !empty($def['optionalDates']);
  $optStart = $isMine ? old('params.start') : request('start', '');
  $optEnd   = $isMine ? old('params.end')   : request('end', '');
  $field    = 'w-full rounded-xl px-3 py-2 text-sm outline-none transition focus:ring-2 focus:ring-green-100';
  $fieldCss = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)';
@endphp
<div x-data="{ open: {{ $openNow ? 'true' : 'false' }}, sending: false }" class="inline-flex">
  <button type="button" @click="open = true"
    class="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium transition hover:bg-gray-50"
    style="color:var(--text-primary)" title="Email this report as an attachment">
    <svg class="h-4 w-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
      <path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
    </svg>
    Email
  </button>

  <template x-teleport="body">
    <div x-show="open" x-cloak @keydown.escape.window="open = false"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
      x-transition:enter="transition ease-gfs duration-300" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
      x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
      <form method="POST" action="{{ route('reports.email.send') }}" @click.outside="open = false"
        @submit="sending = true"
        x-show="open"
        x-transition:enter="transition ease-gfs duration-300"
        x-transition:enter-start="opacity-0 translate-y-2 scale-[0.98]" x-transition:enter-end="opacity-100 translate-y-0 scale-100"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-[0.98]"
        class="gfs-card w-full max-w-md space-y-4 p-6 text-left">
        @csrf
        <input type="hidden" name="_email_report" value="{{ $report }}">
        <input type="hidden" name="reports[]" value="{{ $report }}">
        @foreach($params as $k => $v)
          <input type="hidden" name="params[{{ $k }}]" value="{{ $v }}">
        @endforeach

        <div>
          <h3 class="font-semibold" style="color:var(--text-primary)">Email {{ $def['label'] }}</h3>
          <p class="mt-0.5 text-xs" style="color:var(--text-muted)">
            Sends the export file as an attachment{{ $params->isNotEmpty() ? ', with the filters currently applied on this page' : '' }}.
          </p>
        </div>

        @if($openNow)
          <div class="rounded-xl bg-red-50 px-3 py-2 text-xs text-red-600">
            @foreach($errors->all() as $err)<div>{{ $err }}</div>@endforeach
          </div>
        @endif

        @if($def['dated'])
          <div class="grid grid-cols-2 gap-3">
            <label class="block">
              <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">From</span>
              <input type="date" name="start" value="{{ $start }}" required class="{{ $field }}" style="{{ $fieldCss }}">
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">To</span>
              <input type="date" name="end" value="{{ $end }}" required class="{{ $field }}" style="{{ $fieldCss }}">
            </label>
          </div>
        @else
          <input type="hidden" name="start" value="{{ now()->toDateString() }}">
          <input type="hidden" name="end" value="{{ now()->toDateString() }}">
          @if($optDates)
            <div>
              <div class="grid grid-cols-2 gap-3">
                <label class="block">
                  <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Saved / Updated From</span>
                  <input type="date" name="params[start]" value="{{ $optStart }}" class="{{ $field }}" style="{{ $fieldCss }}">
                </label>
                <label class="block">
                  <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">To</span>
                  <input type="date" name="params[end]" value="{{ $optEnd }}" class="{{ $field }}" style="{{ $fieldCss }}">
                </label>
              </div>
              <p class="mt-1 text-xs" style="color:var(--text-muted)">Optional. Leave both empty to send the full list.</p>
            </div>
          @endif
        @endif

        <label class="block">
          <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Send to</span>
          <input type="text" name="recipients" value="{{ $to }}" required
            placeholder="manager@example.com, owner@example.com"
            class="{{ $field }}" style="{{ $fieldCss }}">
          <span class="mt-1 block text-xs" style="color:var(--text-muted)">Separate several addresses with commas.</span>
        </label>

        <label class="block">
          <span class="mb-1 block text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Message (optional)</span>
          <textarea name="note" rows="2" maxlength="1000" class="{{ $field }}" style="{{ $fieldCss }}">{{ $note }}</textarea>
        </label>

        <div class="flex justify-end gap-2 pt-1">
          <button type="button" @click="open = false"
            class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50"
            style="color:var(--text-secondary)">Cancel</button>
          <button type="submit" :disabled="sending"
            class="inline-flex items-center gap-2 rounded-xl bg-green-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-green-700 disabled:opacity-60">
            <span x-text="sending ? 'Sending…' : 'Send'">Send</span>
          </button>
        </div>
      </form>
    </div>
  </template>
</div>
@endif
