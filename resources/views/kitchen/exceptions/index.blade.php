@extends('layouts.app')

@php
  use App\Http\Controllers\Kitchen\ExceptionController as C;
  use App\Services\Kitchen\Exceptions\ExceptionCatalogue as Cat;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $codes = collect(Cat::filterCodes())->mapWithKeys(fn ($c) => [$c => Cat::title($c)])->all();
  $keep = array_filter(\Illuminate\Support\Arr::except($f, ['queue']));
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Exception Centre" icon="alert"
    subtitle="System-detected exceptions and staff reports, grouped, assigned and decided. Local snapshots only; nothing here reaches Quinos or a printer.">
    @if ($currentStaffUser->hasAccess('kitchen.exceptions.rules'))
      <a href="{{ route('kitchen.rules') }}" class="inline-flex items-center rounded-xl border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Rules</a>
    @endif
    @if ($currentStaffUser->hasAccess('kitchen.incidents.create'))
      <a href="{{ route('kitchen.incidents.create') }}" class="inline-flex items-center rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Report an incident</a>
    @endif
  </x-kitchen.page-head>

  @include('kitchen.investigation._find')

  {{-- Queues --}}
  <nav class="-mx-1 flex gap-1.5 overflow-x-auto px-1 pb-1" aria-label="Exception queues">
    @foreach (C::QUEUES as $q => $label)
      <a href="{{ route('kitchen.exceptions', ['queue' => $q] + $keep) }}" @if ($f['queue'] === $q) aria-current="page" @endif
        class="inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium transition {{ $f['queue'] === $q ? 'border-green-600 bg-green-600 text-white' : 'bg-white hover:bg-gray-50' }}"
        style="{{ $f['queue'] === $q ? '' : 'border-color:var(--card-border); color:var(--text-secondary)' }}">
        {{ $label }}<span class="tabular-nums {{ $f['queue'] === $q ? 'text-white' : '' }}" style="{{ $f['queue'] === $q ? '' : 'color:var(--text-muted)' }}">{{ number_format($counts[$q]) }}</span>
      </a>
    @endforeach
  </nav>

  {{-- Filters --}}
  <form method="GET" class="{{ $card }} grid grid-cols-2 gap-3 p-4 sm:grid-cols-4 lg:grid-cols-8" style="{{ $cardStyle }}">
    <input type="hidden" name="queue" value="{{ $f['queue'] }}">
    <div class="col-span-2">
      <label for="kx-q" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Search</label>
      <input id="kx-q" name="q" value="{{ $f['q'] }}" placeholder="Reference, bill or title" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div class="col-span-2">
      <label for="kx-code" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Exception type</label>
      <select id="kx-code" name="code" class="{{ $field }}" style="{{ $fieldStyle }}">
        <option value="">All types</option>
        @foreach ($codes as $k => $v)<option value="{{ $k }}" @selected($f['code'] === $k)>{{ $v }}</option>@endforeach
      </select>
    </div>
    <div>
      <label for="kx-sev" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Severity</label>
      <select id="kx-sev" name="severity" class="{{ $field }}" style="{{ $fieldStyle }}">
        <option value="">All</option>
        @foreach (Cat::SEVERITIES as $k => $v)<option value="{{ $k }}" @selected($f['severity'] === $k)>{{ $v }}</option>@endforeach
      </select>
    </div>
    <div>
      <label for="kx-origin" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Origin</label>
      <select id="kx-origin" name="origin" class="{{ $field }}" style="{{ $fieldStyle }}">
        <option value="">All</option>
        @foreach (Cat::ORIGINS as $k => $v)<option value="{{ $k }}" @selected($f['origin'] === $k)>{{ $v }}</option>@endforeach
      </select>
    </div>
    <div>
      <label for="kx-station" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Station</label>
      <input id="kx-station" name="station" value="{{ $f['station'] }}" placeholder="e.g. KITCHEN" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div>
      <label for="kx-terminal" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">POS terminal</label>
      <input id="kx-terminal" name="terminal" value="{{ $f['terminal'] }}" placeholder="exact name" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div>
      <label for="kx-from" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">From</label>
      <input id="kx-from" type="date" name="from" value="{{ $f['from'] }}" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <div>
      <label for="kx-to" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">To</label>
      <input id="kx-to" type="date" name="to" value="{{ $f['to'] }}" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    <label class="col-span-2 flex items-center gap-2 self-end text-xs sm:col-span-2" style="color:var(--text-secondary)">
      <input type="checkbox" name="grouped" value="1" @checked($f['grouped']) class="rounded border-gray-300 text-green-600 focus:ring-green-500"> Also list exceptions grouped under a burst
    </label>
    <div class="col-span-2 flex items-end justify-end gap-2 sm:col-span-4 lg:col-span-4">
      <a href="{{ route('kitchen.exceptions', ['queue' => $f['queue']]) }}" class="rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Clear</a>
      <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Apply filters</button>
    </div>
  </form>

  @if ($parentCase)
    <div class="rounded-xl border border-blue-200 bg-blue-50 px-4 py-2.5 text-sm text-blue-700">
      Showing the exceptions grouped under <a href="{{ route('kitchen.exceptions.show', $parentCase->id) }}" class="font-semibold underline">{{ $parentCase->reference }}</a>: {{ $parentCase->title }}.
      Each keeps its own status. <a href="{{ route('kitchen.exceptions', ['queue' => $f['queue']]) }}" class="underline">Show all</a>
    </div>
  @endif

  @if ($list->isEmpty())
    <div class="{{ $card }} p-14 text-center" style="{{ $cardStyle }}">
      <p class="text-sm font-medium" style="color:var(--text-secondary)">No exceptions{{ array_filter($keep) ? ' match these filters' : ' in this queue' }}.</p>
      <p class="mt-1 text-xs" style="color:var(--text-muted)">Exceptions come from the integrity checks over local snapshots (kitchen:check) and from staff incident reports.</p>
    </div>
  @else
    <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="border-b text-[11px] font-medium" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
              <th class="px-4 py-2.5 text-left">Exception</th>
              <th class="px-3 py-2.5 text-left">Severity</th>
              <th class="px-3 py-2.5 text-left">Status</th>
              <th class="hidden px-3 py-2.5 text-left md:table-cell">Station · terminal</th>
              <th class="px-3 py-2.5 text-right">Seen</th>
              <th class="hidden px-3 py-2.5 text-left sm:table-cell">Last observed</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($list as $e)
              <tr class="border-b align-top transition-colors last:border-b-0 hover:bg-gray-50/60" style="border-color:var(--card-border)">
                <td class="max-w-[28rem] px-4 py-3">
                  <a href="{{ route('kitchen.exceptions.show', $e->id) }}" class="font-mono text-xs font-semibold text-green-700 hover:underline">{{ $e->reference }}</a>
                  @if ($e->quinos_sales_id)<span class="ml-1 whitespace-nowrap font-mono text-[11px]" style="color:var(--text-muted)">bill {{ $e->quinos_sales_id }}</span>@endif
                  <div class="mt-0.5 text-sm" style="color:var(--text-primary)">{{ $e->title }}</div>
                  <div class="mt-0.5 flex flex-wrap gap-x-2 text-[11px]" style="color:var(--text-muted)">
                    <span>{{ Cat::ORIGINS[$e->origin] ?? $e->origin }}</span>
                    @if ($e->children_count)<a href="{{ route('kitchen.exceptions', ['parent' => $e->id, 'queue' => 'all']) }}" class="font-medium text-green-700 hover:underline">{{ $e->children_count }} grouped</a>@endif
                    @if ($e->parent)<span>in <a href="{{ route('kitchen.exceptions.show', $e->parent->id) }}" class="hover:underline">{{ $e->parent->reference }}</a></span>@endif
                    @if ($e->recurred_at && ! $e->recurrence_reviewed)<span class="font-medium text-orange-700">recurred {{ $e->recurred_at->format('d M H:i') }}</span>@endif
                    @if ($e->condition_cleared_at && in_array($e->status, Cat::ACTIVE, true))<span class="text-teal-700">condition no longer holds</span>@endif
                  </div>
                  @if (isset($directPayment[$e->id]))
                    {{-- Phase 6E.2 (Part D): an annotation; the row keeps its status, severity and count --}}
                    <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
                      <span class="k-badge bg-blue-50 text-blue-700 ring-blue-200" title="{{ \App\Services\Kitchen\Exceptions\DirectPaymentPattern::HINT }}"><span aria-hidden="true">◆</span>{{ \App\Services\Kitchen\Exceptions\DirectPaymentPattern::LABEL }}</span>
                      @if ($directPayment[$e->id]['of'] > 1)<span class="text-[11px]" style="color:var(--text-secondary)">{{ $directPayment[$e->id]['findings'] }} of {{ $directPayment[$e->id]['of'] }} grouped findings</span>@endif
                    </div>
                  @endif
                </td>
                <td class="px-3 py-3"><x-kitchen.severity :severity="$e->severity" /></td>
                <td class="px-3 py-3">
                  <x-kitchen.status :status="$e->status" />
                  <x-kitchen.provisional :code="$e->code" :status="$e->status" />
                  @if ($e->assignee)<div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">→ {{ $e->assignee->name }}</div>@endif
                </td>
                <td class="hidden px-3 py-3 text-xs md:table-cell" style="color:var(--text-secondary)">{{ $e->station ?? '—' }}<div class="text-[11px]" style="color:var(--text-muted)">{{ $e->terminal ?? '' }}</div></td>
                <td class="px-3 py-3 text-right text-xs tabular-nums" style="color:var(--text-secondary)" title="Observations">{{ number_format($e->observation_count) }}×</td>
                <td class="hidden whitespace-nowrap px-3 py-3 text-xs sm:table-cell" style="color:var(--text-secondary)">{{ $e->last_observed_at->format('d M H:i') }}<div class="text-[11px]" style="color:var(--text-muted)">first {{ $e->first_observed_at->format('d M H:i') }}</div></td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
    @if ($list->hasPages())<div>{{ $list->links() }}</div>@endif
  @endif
</div>
@endsection
