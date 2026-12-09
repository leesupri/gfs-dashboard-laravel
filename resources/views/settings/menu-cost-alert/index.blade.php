@extends('layouts.app')

@php
  use App\Models\MenuCostPolicy;
  $input = 'w-full rounded-xl px-3 py-2 text-sm outline-none transition focus:ring-2 focus:ring-green-100';
  $inputStyle = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)';
  $label = 'mb-1 block text-xs font-semibold';
  $help = 'mt-1 text-xs';
  // Switches by purpose. Everything is off by default.
  $switchGroups = [
    'E-mail delivery' => [
      'email_enabled'      => ['E-mail delivery (master switch)', 'When off, NO menu cost e-mail is sent: manual sends, scheduled alerts, retries and reminders. Alerts are still created and kept as drafts.', 'master'],
      'auto_retry_enabled' => ['Automatic retries of failed e-mails', 'Retry failed recipients automatically, up to the delivery attempts set below. A delivery whose outcome is unknown is never retried automatically.'],
    ],
    'Automatic detection' => [
      'auto_enabled'         => ['Automatic detection', 'Look for new cost issues after each daily calculation. Choose which issues below.', 'master'],
      'notify_new_flagged'   => ['Newly flagged items', 'Items that newly reach the warning or high-cost threshold.', 'sub'],
      'notify_new_critical'  => ['Newly critical items', 'Items whose recipe cost newly exceeds the selling price.', 'sub'],
      'notify_cost_increase' => ['Significant cost increases', 'Recipe cost up by the increase threshold since the last verified snapshot (needs snapshots).', 'sub'],
    ],
    'Scheduled digests' => [
      'daily_digest'  => ['Daily digest', 'All flagged items, to groups marked "daily".'],
      'weekly_digest' => ['Weekly management digest', 'To groups marked "weekly".'],
    ],
    'Cost snapshots and reminders' => [
      'snapshots_enabled' => ['Daily cost snapshots', 'Store the recipe cost of each sales item once a day (needed for "cost increased").'],
      'reminders_enabled' => ['Reminders', 'Once a day, unresolved alerts older than the reminder age, to groups marked "daily".'],
      'require_eod'       => ['Daily run waits for End of Day', 'Recommended: the daily run starts only after today\'s EOD is closed in Quinos.'],
    ],
  ];
  $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
@endphp

@section('content')
<div class="mx-auto max-w-4xl space-y-6 px-4 py-6">
  <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
    <div>
      <h1 class="text-xl font-bold" style="color:var(--text-primary)">Menu Cost Alert Settings</h1>
      <p class="mt-1 text-sm" style="color:var(--text-secondary)">Cost thresholds for Menu Engineering alerts and the optional automatic schedule. Separate from the Daily Cost Alert.</p>
    </div>
    @if ($canRecipients)
      <a href="{{ route('settings.menuCostAlert.recipients') }}" class="text-sm font-medium text-green-700 hover:underline">Recipient groups →</a>
    @endif
  </div>

  @foreach (['success' => 'border-green-200 bg-green-50 text-green-800', 'error' => 'border-red-200 bg-red-50 text-red-700'] as $k => $cls)
    @if (session($k))<div class="rounded-xl border px-4 py-2.5 text-sm {{ $cls }}">{{ session($k) }}</div>@endif
  @endforeach
  @if ($errors->any())
    <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-700">
      @foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach
    </div>
  @endif

  <form action="{{ route('settings.menuCostAlert.update') }}" method="POST" class="space-y-6">
    @csrf
    @method('PUT')

    <div class="gfs-card p-6">
      <h2 class="mb-1 text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">Global default thresholds</h2>
      <p class="mb-3 text-xs" style="color:var(--text-muted)">Used unless a department, category or item below sets its own (priority: item › category › department › global). Critical = recipe cost above the selling price. Items with a missing recipe or ingredient cost are always "data issue".</p>
      <div class="mb-4 rounded-xl px-3 py-2.5 text-xs leading-relaxed" style="background:var(--content-bg); color:var(--text-secondary)">
        <strong style="color:var(--text-primary)">Report target ≠ alert thresholds.</strong>
        The <em>Cost % target</em> filter on the Menu Engineering page (35 % unless changed there) only colours the cost % column and counts "Above target"; it never creates or changes an alert.
        The thresholds here decide alert <em>severity</em>: warning at or above the warning %, high at or above the high %, critical when the recipe cost is above the selling price.
        Cost % is compared at one decimal, as displayed (44,96 % shows as 45,0 % and counts as 45 %).
      </div>
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        @foreach ([['warning_pct', 'Warning (%)', 'Cost % at or above this is a warning.'], ['high_pct', 'High cost (%)', 'At or above this is high. Must be above the warning threshold.'], ['increase_pct', 'Cost increase warning (%)', 'Recipe cost rise vs the last verified snapshot.']] as [$k, $l, $h])
          <div>
            <label for="mc-{{ $k }}" class="{{ $label }}" style="color:var(--text-secondary)">{{ $l }}</label>
            <input id="mc-{{ $k }}" type="number" name="{{ $k }}" value="{{ old($k, $s[$k] + 0) }}" step="0.1" min="0.5" max="1000" required class="{{ $input }}" style="{{ $inputStyle }}">
            <p class="{{ $help }}" style="color:var(--text-muted)">{{ $h }}</p>
          </div>
        @endforeach
      </div>
    </div>

    <div class="gfs-card p-6">
      <h2 class="mb-1 text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">E-mail and automatic alerts</h2>
      <p class="mb-4 text-xs" style="color:var(--text-muted)">
        All off by default. The scheduler checks every 10 minutes; the calculation only runs in the report-cache processing windows for heavy work
        (pre-open, or after End of Day), takes the single background slot and stops when Quinos is slow or busy. It reuses one calculation for snapshots, detections and digests.
      </p>
      @unless ($s['email_enabled'])
        <p class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800" role="status">E-mail delivery is off: no menu cost e-mail is sent. Alerts can still be created and saved as drafts.</p>
      @endunless
      <div class="space-y-5">
        @foreach ($switchGroups as $groupName => $toggles)
          <fieldset>
            <legend class="mb-2 text-xs font-semibold" style="color:var(--text-secondary)">{{ $groupName }}</legend>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              @foreach ($toggles as $k => $t)
                @php [$l, $h] = $t; $kind = $t[2] ?? null; @endphp
                <label for="mc-{{ $k }}" class="flex items-start gap-3 rounded-xl border p-3 {{ $kind === 'master' ? 'sm:col-span-2' : '' }} {{ $kind === 'sub' ? 'sm:ml-4' : '' }}" style="border-color:var(--card-border)">
                  <input id="mc-{{ $k }}" type="checkbox" name="{{ $k }}" value="1" @checked(old($k, $s[$k])) class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300 text-green-600 focus:ring-green-500">
                  <span class="min-w-0"><span class="block text-sm font-medium" style="color:var(--text-primary)">{{ $l }}</span><span class="block text-xs" style="color:var(--text-muted)">{{ $h }}</span></span>
                </label>
              @endforeach
            </div>
          </fieldset>
        @endforeach
      </div>
      <div class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
        <div>
          <label for="mc-daily_time" class="{{ $label }}" style="color:var(--text-secondary)">Daily time (WIB)</label>
          <input id="mc-daily_time" type="time" name="daily_time" value="{{ old('daily_time', $s['daily_time']) }}" required class="{{ $input }}" style="{{ $inputStyle }}">
        </div>
        <div>
          <label for="mc-weekly_day" class="{{ $label }}" style="color:var(--text-secondary)">Weekly day</label>
          <select id="mc-weekly_day" name="weekly_day" class="{{ $input }}" style="{{ $inputStyle }}">
            @foreach ($days as $n => $d)<option value="{{ $n }}" @selected((int) old('weekly_day', $s['weekly_day']) === $n)>{{ $d }}</option>@endforeach
          </select>
        </div>
        <div>
          <label for="mc-weekly_time" class="{{ $label }}" style="color:var(--text-secondary)">Weekly time (WIB)</label>
          <input id="mc-weekly_time" type="time" name="weekly_time" value="{{ old('weekly_time', $s['weekly_time']) }}" required class="{{ $input }}" style="{{ $inputStyle }}">
        </div>
        @foreach ([
          ['digest_period_days', 'Sales period (days)', 1, 31], ['digest_max_items', 'Items per digest', 10, 300],
          ['reminder_days', 'Remind after (days)', 1, 60], ['cooldown_hours', 'Repeat cooldown (h)', 1, 720],
          ['significant_change_pct', 'Significant change (%)', 0.5, 1000], ['max_delivery_attempts', 'Delivery attempts', 1, 10],
          ['snapshot_retention_days', 'Keep snapshots (days)', 14, 1095], ['snapshot_max_per_item', 'Snapshots per item', 5, 1000],
        ] as [$k, $l, $min, $max])
          <div>
            <label for="mc-{{ $k }}" class="{{ $label }}" style="color:var(--text-secondary)">{{ $l }}</label>
            <input id="mc-{{ $k }}" type="number" name="{{ $k }}" value="{{ old($k, $s[$k] + 0) }}" min="{{ $min }}" max="{{ $max }}" step="{{ is_float($s[$k]) ? '0.1' : '1' }}" required class="{{ $input }}" style="{{ $inputStyle }}">
          </div>
        @endforeach
      </div>
      <p class="mt-3 text-xs" style="color:var(--text-muted)">
        An unchanged issue is never re-sent automatically. It is sent again only when it reappears after clearing, crosses a new threshold, gets more severe,
        or its cost moves by the significant change and the cooldown has passed.
      </p>
      @if ($lastRun)
        <p class="mt-3 rounded-xl px-3 py-2 text-xs" style="background:var(--content-bg); color:var(--text-secondary)">
          Last automatic run: <strong>{{ $lastRun['status'] ?? '?' }}</strong> · {{ isset($lastRun['at']) ? \Carbon\Carbon::parse($lastRun['at'])->timezone(config('app.timezone'))->format('d M Y, H:i') : '' }} — {{ $lastRun['message'] ?? '' }}
        </p>
      @endif
    </div>

    <div class="flex justify-end">
      <button type="submit" class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold text-white transition-all hover:-translate-y-0.5 active:scale-95" style="background:linear-gradient(135deg,#527C42,#30553A); box-shadow:0 4px 16px rgba(168,195,142,0.25)">Save settings</button>
    </div>
  </form>

  {{-- Overrides --}}
  <div class="gfs-card p-6" x-data="{ scope: '{{ old('scope', 'category') }}' }">
    <h2 class="mb-1 text-sm font-semibold uppercase tracking-wider" style="color:var(--text-secondary)">Department, category and item thresholds</h2>
    <p class="mb-4 text-xs" style="color:var(--text-muted)">Leave a field empty to inherit it. An item threshold beats its category, which beats its department.</p>

    @if ($policies->isNotEmpty())
      <div class="mb-5 overflow-x-auto rounded-xl border" style="border-color:var(--card-border)">
        <table class="min-w-full text-sm">
          <thead><tr class="border-b text-[11px]" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
            <th class="px-3 py-2 text-left">Applies to</th><th class="px-3 py-2 text-right">Warning</th><th class="px-3 py-2 text-right">High</th><th class="px-3 py-2 text-right">Increase</th><th class="px-3 py-2"></th>
          </tr></thead>
          <tbody>
            @foreach ($policies as $p)
              <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
                <td class="px-3 py-2" style="color:var(--text-primary)"><span class="text-xs" style="color:var(--text-muted)">{{ MenuCostPolicy::SCOPES[$p->scope] }}</span> {{ $p->scope_name }}</td>
                @foreach (['warning_pct', 'high_pct', 'increase_pct'] as $k)
                  <td class="px-3 py-2 text-right tabular-nums" style="color:var(--text-primary)">{{ $p->{$k} === null ? 'inherit' : number_format($p->{$k}, 1, ',', '.') . '%' }}</td>
                @endforeach
                <td class="px-3 py-2 text-right">
                  <form method="POST" action="{{ route('settings.menuCostAlert.policy.destroy', $p) }}" onsubmit="return confirm('Remove these thresholds? The item(s) will inherit again.')">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-xs text-red-600 hover:underline">Remove</button>
                  </form>
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif

    @if ($quinosError)
      <p class="mb-3 text-xs text-amber-700">Departments and categories could not be read from Quinos right now; item thresholds can still be added by code.</p>
    @endif
    <form method="POST" action="{{ route('settings.menuCostAlert.policy.store') }}" class="grid grid-cols-2 gap-3 sm:grid-cols-6">
      @csrf
      <div>
        <label for="mp-scope" class="{{ $label }}" style="color:var(--text-secondary)">Scope</label>
        <select id="mp-scope" name="scope" x-model="scope" class="{{ $input }}" style="{{ $inputStyle }}">
          @foreach (MenuCostPolicy::SCOPES as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
        </select>
      </div>
      <div class="sm:col-span-2">
        <label class="{{ $label }}" style="color:var(--text-secondary)">Which</label>
        <select name="department_id" x-show="scope === 'department'" :disabled="scope !== 'department'" class="{{ $input }}" style="{{ $inputStyle }}" aria-label="Department">
          @foreach ($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
        </select>
        <select name="category_id" x-show="scope === 'category'" :disabled="scope !== 'category'" class="{{ $input }}" style="{{ $inputStyle }}" aria-label="Category">
          @foreach ($categories->groupBy(fn ($c) => $c->department ?: 'No department') as $dept => $cats)
            <optgroup label="{{ $dept }}">@foreach ($cats as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</optgroup>
          @endforeach
        </select>
        <input type="text" name="item_code" x-show="scope === 'item'" x-cloak :disabled="scope !== 'item'" value="{{ old('item_code') }}" placeholder="Item code" class="{{ $input }}" style="{{ $inputStyle }}" aria-label="Item code">
      </div>
      @foreach ([['warning_pct', 'Warning %'], ['high_pct', 'High %'], ['increase_pct', 'Increase %']] as [$k, $l])
        <div>
          <label for="mp-{{ $k }}" class="{{ $label }}" style="color:var(--text-secondary)">{{ $l }}</label>
          <input id="mp-{{ $k }}" type="number" name="{{ $k }}" value="{{ old($k) }}" step="0.1" min="0.5" max="1000" placeholder="inherit" class="{{ $input }}" style="{{ $inputStyle }}">
        </div>
      @endforeach
      <div class="col-span-2 flex justify-end sm:col-span-6">
        <button type="submit" class="rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Save thresholds</button>
      </div>
    </form>
  </div>

  <p class="text-xs" style="color:var(--text-muted)">Changes on this page are recorded in the audit log. See docs/menu-cost-alerts.md.</p>
</div>
@endsection
