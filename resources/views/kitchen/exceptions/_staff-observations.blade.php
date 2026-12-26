{{--
  Phase 6E.4B.1 (Part B): staff observations, shared by the exception, incident and Order Investigation pages.
  Expects: $obs (StaffObservations::panel), $action (the form URL), $fmt (time formatter); optional $recoveryHref, the
  anchor of the page's own Recovery section, passed only when that section is on the page.
  A report is a statement: it is listed apart from the technical evidence and changes nothing else.
--}}
@php
  use App\Services\Kitchen\Exceptions\StaffObservations as SO;
  $obsField = 'w-full min-h-11 rounded-xl border bg-white px-3 py-2 text-sm transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20 sm:min-h-9';
  $obsFieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $rows = $obs['rows'] ?? collect();
  $outcome = $obs['outcome'] ?? null;
  $tone = ['conflict' => 'border-amber-300 bg-amber-50 text-amber-800', 'unknown' => 'border-gray-200 bg-gray-50 text-gray-700',
    'none' => 'border-gray-200 bg-gray-50 text-gray-700', 'reported' => 'border-gray-200 bg-gray-50 text-gray-700'];
  $obsErrors = $errors->getBag('default');
  $obsFailed = $obsErrors->hasAny(['kind', 'note', 'source_order_id', 'station_id', 'sales_line_snapshot_id', 'request_id']);
@endphp
<x-kitchen.section id="staff-observations" title="Staff observations" :count="$rows->count()"
  hint="What staff reported. A report is a statement, not evidence: it resolves nothing, confirms no printing and starts no reprint.">
  @if (! ($obs['ready'] ?? false))
    <p class="text-sm" style="color:var(--text-muted)">Staff observations are not available in this database yet: migration 2027_01_03_000001 is not applied.</p>
  @else
    @if ($outcome)
      <div class="mb-3 rounded-xl border px-3 py-2 text-sm {{ $tone[$outcome['state']] ?? $tone['none'] }}" @if ($outcome['state'] === 'conflict') role="status" @endif>
        <span class="font-semibold">Staff-reported outcome:</span> {{ $outcome['label'] }}.
        <span class="block text-xs sm:inline">{{ $outcome['detail'] }}</span>
      </div>
    @endif

    @if ($rows->isNotEmpty())
      <ol class="divide-y text-sm" style="border-color:var(--card-border)">
        @foreach ($rows as $o)
          @php $conflict = isset($obs['conflicts'][(int) $o->id]); @endphp
          <li id="staff-observation-{{ $o->id }}" class="py-2.5 first:pt-0 last:pb-0" style="border-color:var(--card-border)">
            <div class="flex flex-wrap items-center gap-1.5">
              <span class="font-medium" style="color:var(--text-primary)">{{ SO::label($o->kind) }}</span>
              <span class="k-badge bg-gray-100 text-gray-700 ring-gray-300" title="{{ SO::EVIDENCE_LABEL }}">Reported by staff</span>
              @if ($conflict)<span class="k-badge bg-amber-50 text-amber-800 ring-amber-200"><span aria-hidden="true">≠</span>Disagrees with another report</span>@endif
            </div>
            <div class="mt-0.5 text-xs" style="color:var(--text-secondary)">
              {{ implode(' · ', array_filter([$o->item_label, $o->station_label ? 'Station ' . $o->station_label : null, $o->quinos_kitchen_order_id ? 'Kitchen order ' . $o->quinos_kitchen_order_id : null])) ?: 'Whole bill' }}
              @if (count($obs['bills'] ?? []) > 1) · bill {{ $o->quinos_sales_id }}@endif
            </div>
            @if ($o->note)<p class="mt-1 whitespace-pre-line text-sm" style="color:var(--text-primary)">{{ $o->note }}</p>@endif
            <div class="mt-0.5 text-xs" style="color:var(--text-muted)">
              {{ $o->recorder->name ?? 'staff #' . $o->recorded_by }} · {{ $fmt($o->recorded_at) }} ·
              {{ ['exception' => 'recorded on', 'incident' => 'recorded on incident', 'investigation' => 'recorded on Order Investigation'][$o->context] ?? $o->context }}@if ($o->exception_id && isset($obs['refs'][(int) $o->exception_id])) <a href="{{ route('kitchen.exceptions.show', $o->exception_id) }}" class="inline-flex min-h-11 items-center underline sm:min-h-0">{{ $obs['refs'][(int) $o->exception_id] }}</a>@endif
            </div>
          </li>
        @endforeach
      </ol>
    @else
      <p class="text-sm" style="color:var(--text-muted)">No staff observation yet.@if ($obs['can_record'] ?? false) Record what the station or the floor team reported below.@endif</p>
    @endif
    @if (($obs['hidden'] ?? 0) > 0)
      <p class="mt-2 text-xs" style="color:var(--text-muted)">{{ $obs['hidden'] }} observation(s) about stations outside your access are not shown.</p>
    @endif

    @if ($obs['can_record'] ?? false)
      <form method="POST" action="{{ $action }}" class="mt-4 space-y-3 border-t pt-3" style="border-color:var(--card-border)" data-observation-form>
        @csrf
        <input type="hidden" name="request_id" value="so-{{ \Illuminate\Support\Str::uuid() }}">
        @if ($obsFailed)
          <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" id="obs-errors">
            <span class="font-semibold">Not recorded.</span> @foreach (['kind', 'note', 'source_order_id', 'station_id', 'sales_line_snapshot_id', 'request_id'] as $k)@if ($obsErrors->has($k)) {{ $obsErrors->first($k) }}@endif @endforeach
          </div>
        @endif
        <fieldset @if ($obsErrors->has('kind')) aria-invalid="true" aria-describedby="obs-errors" @endif>
          <legend class="mb-1.5 text-xs font-medium" style="color:var(--text-muted)">What did staff report?</legend>
          <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
            @foreach (SO::KINDS as $k => [$label])
              <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-xl border px-3 py-2 text-sm hover:bg-gray-50 has-checked:border-green-600 has-checked:bg-green-50" style="border-color:var(--card-border); color:var(--text-primary)">
                <input type="radio" name="kind" value="{{ $k }}" required @checked(old('kind') === $k) class="h-4 w-4 shrink-0 accent-green-700">
                <span>{{ $label }}</span>
              </label>
            @endforeach
          </div>
        </fieldset>
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
          <div>
            <label for="obs-item-{{ $obs['context'] }}" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Item</label>
            <select id="obs-item-{{ $obs['context'] }}" name="sales_line_snapshot_id" class="{{ $obsField }}" style="{{ $obsFieldStyle }}">
              <option value="">Whole bill</option>
              @foreach ($obs['options']['items'] as $id => $label)<option value="{{ $id }}" @selected((int) old('sales_line_snapshot_id', $obs['defaults']['sales_line_snapshot_id'] ?? 0) === (int) $id)>{{ $label }}</option>@endforeach
            </select>
          </div>
          <div>
            <label for="obs-station-{{ $obs['context'] }}" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Station</label>
            <select id="obs-station-{{ $obs['context'] }}" name="station_id" class="{{ $obsField }}" style="{{ $obsFieldStyle }}">
              <option value="">Not known</option>
              @foreach ($obs['options']['stations'] as $id => $label)<option value="{{ $id }}" @selected((int) old('station_id', $obs['defaults']['station_id'] ?? 0) === (int) $id)>{{ $label }}</option>@endforeach
            </select>
          </div>
          <div>
            <label for="obs-send-{{ $obs['context'] }}" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Kitchen order</label>
            <select id="obs-send-{{ $obs['context'] }}" name="source_order_id" class="{{ $obsField }}" style="{{ $obsFieldStyle }}">
              <option value="">{{ $obs['options']['sends'] === [] ? 'None observed' : 'Not known' }}</option>
              @foreach ($obs['options']['sends'] as $id => $label)<option value="{{ $id }}" @selected((int) old('source_order_id', $obs['defaults']['source_order_id'] ?? 0) === (int) $id)>{{ $label }}</option>@endforeach
            </select>
          </div>
        </div>
        <div>
          <label for="obs-note-{{ $obs['context'] }}" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Note (optional)</label>
          <textarea id="obs-note-{{ $obs['context'] }}" name="note" rows="2" maxlength="{{ SO::NOTE_MAX }}" class="{{ $obsField }}" style="{{ $obsFieldStyle }}"
            placeholder="What was checked and what was reported">{{ old('note') }}</textarea>
        </div>
        <p class="text-xs" style="color:var(--text-muted)">Recorded with your account and the time. "Reprint requested" only records the request:
          a copy is sent through the Recovery Centre and its checks.@if (($obs['recovery'] ?? false) && ($recoveryHref ?? null)) <a href="{{ $recoveryHref }}" class="underline">Go to Recovery on this page</a>@endif</p>
        <div class="flex justify-end">
          <button type="submit" class="inline-flex min-h-11 items-center justify-center gap-1.5 rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95 disabled:cursor-not-allowed disabled:opacity-60 sm:min-h-9">Record observation</button>
        </div>
      </form>
      <script>
        // A second click while the first submission is on its way is ignored (the server also stores a repeat only once).
        document.querySelectorAll('form[data-observation-form]').forEach(function (f) {
          f.addEventListener('submit', function () { var b = f.querySelector('button[type=submit]'); if (b) { b.disabled = true; b.textContent = 'Recording…'; } });
        });
      </script>
    @endif
  @endif
</x-kitchen.section>
