{{--
  Grouped report checkboxes (name="reports[]").
  @param array      $reports   App\Services\ReportMailer::REPORTS
  @param array|null $allowed   keys to show (null = all)
  @param array      $selected  keys to pre-check
  @param string     $undatedHint text under reports that ignore the dates
--}}
@php
  $groups = collect($reports)
    ->when($allowed !== null, fn ($c) => $c->only($allowed))
    ->groupBy('group', true);
@endphp
<div class="space-y-4">
  @foreach($groups as $groupName => $items)
    <fieldset>
      <legend class="mb-2 flex w-full items-center justify-between">
        <span class="text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">{{ $groupName }}</span>
        <span class="text-xs normal-case" style="color:var(--text-muted)">
          <button type="button" class="hover:text-green-600"
            @click="$el.closest('fieldset').querySelectorAll('input[type=checkbox]').forEach(c => c.checked = true)">All</button>
          ·
          <button type="button" class="hover:text-green-600"
            @click="$el.closest('fieldset').querySelectorAll('input[type=checkbox]').forEach(c => c.checked = false)">None</button>
        </span>
      </legend>
      <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
        @foreach($items as $key => $r)
          <label class="flex cursor-pointer items-start gap-3 rounded-xl px-3 py-2.5 transition hover:bg-gray-50"
            style="border:1px solid var(--card-border)">
            <input type="checkbox" name="reports[]" value="{{ $key }}" class="mt-0.5 h-4 w-4 accent-green-600"
              @checked(in_array($key, $selected, true))>
            <span>
              <span class="block text-sm font-medium" style="color:var(--text-primary)">{{ $r['label'] }}</span>
              @unless($r['dated'])
                <span class="block text-xs" style="color:var(--text-muted)">{{ empty($r['optionalDates']) ? $undatedHint : 'Full current list, dates not used' }}</span>
              @endunless
            </span>
          </label>
        @endforeach
      </div>
    </fieldset>
  @endforeach
</div>
