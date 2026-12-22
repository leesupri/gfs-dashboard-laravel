@extends('layouts.app')

@php
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $outcome = [
    'excluded' => ['Will be excluded', 'bg-amber-50 text-amber-700 ring-amber-200'],
    'kept_by_override' => ['Kept by override', 'bg-sky-50 text-sky-700 ring-sky-200'],
    'already_excluded' => ['Already excluded', 'bg-gray-100 text-gray-600 ring-gray-300'],
  ];
  $c = $p['counts'];
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Category rule preview" icon="sliders" :back="route('kitchen.rules')" back-label="Exception rules"
    subtitle="Category #{{ $p['category_id'] }}{{ $p['category_name'] ? ' · ' . $p['category_name'] : ' (name not collected yet)' }} — every item now in the category is listed. Nothing is changed until you apply." />

  @if ($p['existing_rule'])
    <div class="rounded-2xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">An active rule already excludes this category (rule #{{ $p['existing_rule']['id'] }}: {{ $p['existing_rule']['reason'] }}).</div>
  @endif

  <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
    @foreach ([['Items in category', $c['total']], ['Would be excluded', $c['excluded']], ['…with kitchen or paper routing', $c['routed']], ['Kept by overrides', $c['kept_by_override']]] as [$label, $n])
      <div class="{{ $card }} px-4 py-3" style="{{ $cardStyle }}">
        <div class="text-[11px]" style="color:var(--text-muted)">{{ $label }}</div>
        <div class="text-xl font-semibold tabular-nums" style="color:var(--text-primary)">{{ $n }}</div>
      </div>
    @endforeach
  </div>

  @if ($c['routed'] > 0)
    <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
      {{ $c['routed'] }} item(s) in this category have Kitchen Display or paper routing. Excluding them stops the portal from raising
      "expected kitchen record not observed" for items that Quinos does send to the kitchen. Add an override for any item that is prepared.
    </div>
  @endif

  <x-kitchen.section title="Affected items" :count="$c['total']" hint="Current item routing snapshots. Items that join the category later will be excluded too.">
    <div class="-mx-4 overflow-x-auto sm:-mx-5">
      <table class="min-w-full text-sm">
        <thead><tr class="text-left text-[11px] uppercase tracking-wide" style="color:var(--text-muted)">
          <th class="px-4 py-2 sm:px-5">Item</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Kitchen Display</th><th class="px-3 py-2">Printer slots</th><th class="px-3 py-2 sm:pr-5">Outcome</th>
        </tr></thead>
        <tbody>
          @forelse ($p['items'] as $i)
            <tr class="border-t" style="border-color:var(--card-border)">
              <td class="px-4 py-2 sm:px-5"><span class="font-mono text-xs" style="color:var(--text-muted)">#{{ $i['id'] }}</span> <span style="color:var(--text-primary)">{{ $i['name'] }}</span>
                @if ($i['modifier'])<span class="ml-1 text-[11px]" style="color:var(--text-muted)">modifier</span>@endif</td>
              <td class="whitespace-nowrap px-3 py-2 text-xs" style="color:var(--text-muted)">{{ $i['active'] ? 'active' : 'inactive' }}{{ $i['sales'] ? '' : ' · not for sale' }}</td>
              <td class="px-3 py-2 font-mono text-xs" style="color:var(--text-primary)">{{ $i['kds'] === [] ? '—' : '#' . implode(', #', $i['kds']) }}</td>
              <td class="px-3 py-2 font-mono text-xs" style="color:var(--text-primary)">{{ $i['slots'] === [] ? 'none' : '#' . implode(', #', $i['slots']) }}</td>
              <td class="px-3 py-2 sm:pr-5">
                <span class="{{ $chip }} {{ $outcome[$i['outcome']][1] }}">{{ $outcome[$i['outcome']][0] }}</span>
                @if ($i['routed'] && $i['outcome'] === 'excluded')<span class="{{ $chip }} ml-1 bg-red-50 text-red-700 ring-red-200">routed</span>@endif
                @if ($i['existing'])<div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">rule #{{ $i['existing']['id'] }}: {{ $i['existing']['reason'] }}</div>@endif
                @if ($i['override'])<div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">override #{{ $i['override']['id'] }}: {{ $i['override']['reason'] }}</div>@endif
              </td>
            </tr>
          @empty
            <tr><td colspan="5" class="px-4 py-6 text-center text-sm sm:px-5" style="color:var(--text-muted)">No item is currently in category #{{ $p['category_id'] }}. A rule would affect only items added later.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </x-kitchen.section>

  @if ($p['open_exceptions'] !== [])
    <p class="text-xs" style="color:var(--text-muted)">Open configuration exception(s) for this category:
      @foreach ($p['open_exceptions'] as $e)<a class="font-mono underline" href="{{ route('kitchen.exceptions.show', $e['id']) }}">{{ $e['reference'] }}</a>@if (! $loop->last), @endif @endforeach.
      After the rule is applied, the next check run clears them only while they are still Open; decisions already taken are kept.</p>
  @endif

  @if (! $p['existing_rule'])
    <form method="POST" action="{{ route('kitchen.rules.store') }}" class="{{ $card }} flex flex-col gap-3 p-5 sm:flex-row sm:items-end" style="{{ $cardStyle }}">@csrf
      <input type="hidden" name="match_type" value="category_id"><input type="hidden" name="match_value" value="{{ $p['category_id'] }}">
      <input type="hidden" name="effect" value="exclude"><input type="hidden" name="preview_hash" value="{{ $p['hash'] }}">
      <div class="flex-1"><label for="kp-reason" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Reason (required)</label>
        <input id="kp-reason" name="reason" required minlength="5" maxlength="255" value="{{ old('reason', $reason) }}" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
      <button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Apply category rule ({{ $c['excluded'] }} item(s))</button>
    </form>
  @endif
</div>
@endsection
