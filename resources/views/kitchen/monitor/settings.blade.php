@extends('layouts.app')

@php
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $src = ['default' => ['Default (config)', 'bg-gray-100 text-gray-600 ring-gray-300'], 'system' => ['System setting', 'bg-green-50 text-green-700 ring-green-200'],
    'station' => ['Station override', 'bg-sky-50 text-sky-700 ring-sky-200'],
    'legacy_system' => ['System (former preparation switch)', 'bg-green-50 text-green-700 ring-green-200'],
    'legacy_station' => ['Station (former preparation switch)', 'bg-sky-50 text-sky-700 ring-sky-200']];
  $legacy = \App\Services\Kitchen\Monitor\KitchenSettings::LEGACY;
  $stationKeys = collect($definitions)->filter(fn ($d) => $d[4])->keys()->reject(fn ($k) => in_array($k, $legacy, true))->values();
  // Switches (unit 0/1) are chosen by name, not typed as numbers.
  $switchLabels = ['monitor.track_preparation' => [1 => 'Track preparation (Preparing, Ready)', 0 => 'Acknowledgement only'],
    'monitor.screen_receipts' => [1 => 'Record screen receipts', 0 => 'Off'],
    // Phase 6C.2B: the station operating mode (observation only is the conservative default).
    'monitor.operating_mode' => \App\Services\Kitchen\Monitor\KitchenSettings::MODE_LABELS];
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Monitor settings" icon="sliders" :back="route('kitchen.monitor')" back-label="Live Kitchen Monitor"
    subtitle="Acknowledgement thresholds, refresh and configuration freshness. Every change needs a reason and is recorded. Nothing here changes Quinos or printers." />

  @if ($errors->any())
    <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</div>
  @endif

  <x-kitchen.section title="System settings" hint="Apply to every station without an override. Saved values take effect on the next screen refresh and the next check run.">
    <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
      @foreach ($definitions as $key => [$label, $path, $min, $max, $perStation, $unit, $help])
        @continue(in_array($key, \App\Services\Kitchen\Monitor\KitchenSettings::STATION_ONLY, true) || in_array($key, $legacy, true))
        @php $d = $system[$key]; @endphp
        <form method="POST" action="{{ route('kitchen.monitor.settings.update') }}" class="{{ $card }} space-y-2 p-4" style="{{ $cardStyle }}">@csrf
          <input type="hidden" name="key" value="{{ $key }}">
          <input type="hidden" name="expected" value="{{ $d['value'] }}">
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
              <div class="text-sm font-medium" style="color:var(--text-primary)">{{ $label }}</div>
              <div class="text-xs" style="color:var(--text-muted)">{{ $help }}</div>
            </div>
            <span class="{{ $chip }} {{ $src[$d['source']][1] }}">{{ $src[$d['source']][0] }}</span>
          </div>
          <div class="flex flex-wrap items-end gap-2">
            <label class="{{ $unit === '0/1' || isset($switchLabels[$key]) ? 'w-56' : 'w-32' }}"><span class="sr-only">{{ $label }} ({{ $unit }})</span>
              <div class="flex items-center gap-1.5">
                @if ($unit === '0/1' || isset($switchLabels[$key]))
                  <select name="value" required class="{{ $field }}" style="{{ $fieldStyle }}">
                    @foreach (($switchLabels[$key] ?? [0 => 'Off', 1 => 'On']) as $v => $t)<option value="{{ $v }}" @selected((int) $d['value'] === $v)>{{ $t }}</option>@endforeach
                  </select>
                @else
                  <input name="value" type="number" min="{{ $min }}" max="{{ $max }}" required value="{{ $d['value'] }}" class="{{ $field }} tabular-nums" style="{{ $fieldStyle }}">
                  <span class="text-xs" style="color:var(--text-muted)">{{ $unit }}</span>
                @endif
              </div>
            </label>
            <label class="min-w-48 flex-1"><span class="sr-only">Reason</span>
              <input name="reason" required minlength="5" maxlength="255" placeholder="Reason for the change" class="{{ $field }}" style="{{ $fieldStyle }}">
            </label>
            <button class="rounded-xl bg-green-600 px-3 py-2 text-sm font-medium text-white hover:bg-green-700">Save</button>
            @if ($d['source'] === 'system')
              <button name="reset" value="1" class="rounded-xl border px-3 py-2 text-sm" style="border-color:var(--card-border); color:var(--text-muted)">Reset to default</button>
            @endif
          </div>
          <div class="text-xs" style="color:var(--text-muted)">Allowed {{ $min }}–{{ $max }} {{ $unit }}. Default from configuration: {{ (int) config($path) }} {{ $unit }}.</div>
        </form>
      @endforeach
    </div>
  </x-kitchen.section>

  <x-kitchen.section title="Station thresholds" :count="$stations->count()" hint="Optional per-station overrides, including acknowledgement-only stations. Warning must stay below overdue. Acknowledgement thresholds count from display eligibility; preparation thresholds from preparation start and stay unset (0) until a standard is approved.">
    <div class="overflow-x-auto {{ $card }}" style="{{ $cardStyle }}">
      <table class="min-w-full text-sm">
        <thead class="text-left text-xs" style="color:var(--text-muted)">
          <tr><th class="px-4 py-2 font-medium">Station</th>
            @foreach ($stationKeys as $k)<th class="px-4 py-2 font-medium">{{ $definitions[$k][0] }}</th>@endforeach
            <th class="px-4 py-2 font-medium">Staff on the station view</th></tr>
        </thead>
        <tbody>
          @forelse ($stations as $s)
            <tr class="border-t align-top" style="border-color:var(--card-border)">
              <td class="px-4 py-3">
                <div class="font-medium" style="color:var(--text-primary)">{{ $s->code }}</div>
                <div class="text-xs" style="color:var(--text-muted)">{{ $s->name }}{{ $s->active ? '' : ' · inactive' }}</div>
              </td>
              @foreach ($stationKeys as $k)
                @php $v = $stationValues[$s->id][$k]; @endphp
                <td class="px-4 py-3">
                  <form method="POST" action="{{ route('kitchen.monitor.settings.update') }}" class="space-y-1.5">@csrf
                    <input type="hidden" name="key" value="{{ $k }}"><input type="hidden" name="station_id" value="{{ $s->id }}">
                    <input type="hidden" name="expected" value="{{ $v['value'] }}">
                    <div class="flex items-center gap-1.5">
                      @if ($definitions[$k][5] === '0/1' || isset($switchLabels[$k]))
                        <select name="value" required class="{{ $field }} w-44 min-w-32" style="{{ $fieldStyle }}" aria-label="{{ $definitions[$k][0] }} for {{ $s->code }}">
                          @foreach (($switchLabels[$k] ?? [0 => 'Off', 1 => 'On']) as $sv => $st)<option value="{{ $sv }}" @selected((int) $v['value'] === $sv)>{{ $st }}</option>@endforeach
                        </select>
                      @else
                        <input name="value" type="number" min="{{ $definitions[$k][2] }}" max="{{ $definitions[$k][3] }}" required value="{{ $v['value'] }}"
                          class="{{ $field }} w-24 min-w-20 tabular-nums" style="{{ $fieldStyle }}" aria-label="{{ $definitions[$k][0] }} for {{ $s->code }}">
                      @endif
                      <span class="{{ $chip }} {{ $src[$v['source']][1] }}">{{ in_array($v['source'], ['station', 'legacy_station'], true) ? 'override' : 'inherited' }}</span>
                    </div>
                    <input name="reason" required minlength="5" maxlength="255" placeholder="Reason" class="{{ $field }}" style="{{ $fieldStyle }}" aria-label="Reason">
                    <div class="flex gap-1.5">
                      <button class="rounded-lg bg-green-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-green-700">Save</button>
                      @if ($v['source'] === 'station')
                        <button name="reset" value="1" class="rounded-lg border px-2.5 py-1 text-xs" style="border-color:var(--card-border); color:var(--text-muted)">Remove override</button>
                      @endif
                    </div>
                  </form>
                </td>
              @endforeach
              <td class="px-4 py-3">
                <ul class="space-y-1">
                  @forelse ($staff->get($s->id, collect()) as $a)
                    <li class="flex items-center gap-2">
                      <span style="color:var(--text-primary)">{{ $a->staff?->name ?? 'staff #' . $a->staff_user_id }}</span>
                      <form method="POST" action="{{ route('kitchen.monitor.staff.remove', [$s->id, $a->id]) }}">@csrf
                        <button class="text-xs underline" style="color:var(--text-muted)" aria-label="Remove {{ $a->staff?->name }} from {{ $s->code }}">remove</button>
                      </form>
                    </li>
                  @empty
                    <li class="text-xs" style="color:var(--text-muted)">Nobody assigned.</li>
                  @endforelse
                </ul>
                @if ($candidates->isNotEmpty())
                  <form method="POST" action="{{ route('kitchen.monitor.staff.store', $s->id) }}" class="mt-2 flex gap-1.5">@csrf
                    <select name="staff_user_id" required class="{{ $field }} py-1 text-xs" style="{{ $fieldStyle }}" aria-label="Staff to assign to {{ $s->code }}">
                      <option value="">Assign staff…</option>
                      @foreach ($candidates as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach
                    </select>
                    <button class="rounded-lg border px-2.5 py-1 text-xs" style="border-color:var(--card-border); color:var(--text-primary)">Assign</button>
                  </form>
                @endif
              </td>
            </tr>
          @empty
            <tr><td colspan="4" class="px-4 py-6 text-center text-sm" style="color:var(--text-muted)">No stations yet. Create them under Stations.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <p class="mt-2 text-xs" style="color:var(--text-muted)">The assign list shows only staff who already hold kitchen.monitor.station. Assignment never grants a permission:
      staff with kitchen.monitor.all see every station without assignment.</p>
  </x-kitchen.section>

  <x-kitchen.section title="Change history" :count="$changes->count()" hint="The latest 30 setting changes. Older values are kept; nothing is deleted.">
    <div class="overflow-x-auto {{ $card }}" style="{{ $cardStyle }}">
      <table class="min-w-full text-sm">
        <thead class="text-left text-xs" style="color:var(--text-muted)">
          <tr><th class="px-4 py-2 font-medium">When</th><th class="px-4 py-2 font-medium">Setting</th><th class="px-4 py-2 font-medium">Scope</th>
            <th class="px-4 py-2 font-medium">Old → new</th><th class="px-4 py-2 font-medium">By</th><th class="px-4 py-2 font-medium">Reason</th></tr>
        </thead>
        <tbody>
          @forelse ($changes as $c)
            <tr class="border-t" style="border-color:var(--card-border); color:var(--text-primary)">
              <td class="whitespace-nowrap px-4 py-2 tabular-nums">{{ $c->created_at?->format('Y-m-d H:i') }}</td>
              <td class="px-4 py-2">{{ $definitions[$c->key][0] ?? ($c->key === \App\Services\Kitchen\Routing\PrinterClassification::KEY ? 'Printer classification' : $c->key) }}</td>
              <td class="px-4 py-2">{{ $c->scope === 'station' ? 'Station ' . ($stations->firstWhere('id', $c->scope_id)?->code ?? '#' . $c->scope_id) : ($c->scope === 'printer' ? 'Printer #' . $c->scope_id : 'System') }}</td>
              <td class="whitespace-nowrap px-4 py-2 tabular-nums">{{ $c->old_value ?? 'default' }} → {{ $c->new_value ?? 'default' }}</td>
              <td class="px-4 py-2">{{ $c->actor?->name ?? 'staff #' . $c->actor_id }}</td>
              <td class="px-4 py-2">{{ $c->reason }}</td>
            </tr>
          @empty
            <tr><td colspan="6" class="px-4 py-6 text-center text-sm" style="color:var(--text-muted)">No changes yet: every value is the configuration default.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </x-kitchen.section>
</div>
@endsection
