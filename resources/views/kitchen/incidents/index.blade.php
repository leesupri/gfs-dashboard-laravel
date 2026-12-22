@extends('layouts.app')

@php
  use App\Services\Kitchen\Exceptions\ExceptionCatalogue as Cat;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Incident Reports" icon="clipboard"
    :subtitle="$all ? 'Operational problems reported by staff. A report is a statement; related records are suggested, never attached automatically.' : 'The incidents you reported.'">
    @if ($canReport)
      <a href="{{ route('kitchen.incidents.create') }}" class="inline-flex items-center rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Report an incident</a>
    @endif
  </x-kitchen.page-head>

  <form method="GET" class="{{ $card }} grid grid-cols-2 gap-3 p-4 sm:grid-cols-4" style="{{ $cardStyle }}">
    <div>
      <label for="in-status" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Status</label>
      <select id="in-status" name="status" class="{{ $field }}" style="{{ $fieldStyle }}">
        <option value="">All</option>
        @foreach (Cat::STATUSES as $k => $v)<option value="{{ $k }}" @selected($f['status'] === $k)>{{ $v }}</option>@endforeach
      </select>
    </div>
    <div>
      <label for="in-cat" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Category</label>
      <select id="in-cat" name="category" class="{{ $field }}" style="{{ $fieldStyle }}">
        <option value="">All</option>
        @foreach (Cat::INCIDENT_CATEGORIES as $k => $v)<option value="{{ $k }}" @selected($f['category'] === $k)>{{ $v }}</option>@endforeach
      </select>
    </div>
    @if ($all)
      <label class="flex items-center gap-2 self-end pb-2 text-xs" style="color:var(--text-secondary)">
        <input type="checkbox" name="mine" value="1" @checked($f['mine']) class="rounded border-gray-300 text-green-600 focus:ring-green-500"> Reported by me
      </label>
    @endif
    <div class="col-span-2 flex items-end justify-end gap-2 {{ $all ? 'sm:col-span-1' : 'sm:col-span-2' }}">
      <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Apply</button>
    </div>
  </form>

  @if ($list->isEmpty())
    <div class="{{ $card }} p-12 text-center" style="{{ $cardStyle }}"><p class="text-sm" style="color:var(--text-muted)">No incident reports{{ array_filter($f) ? ' match these filters' : ' yet' }}.</p></div>
  @else
    <div class="{{ $card }} divide-y overflow-hidden" style="{{ $cardStyle }}">
      @foreach ($list as $e)
        <a href="{{ route('kitchen.exceptions.show', $e->id) }}" class="flex flex-col gap-1.5 px-4 py-3 transition-colors hover:bg-gray-50/60 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2"><span class="font-mono text-xs font-semibold text-green-700">{{ $e->reference }}</span><span class="text-sm" style="color:var(--text-primary)">{{ $e->title }}</span></div>
            <div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">{{ $e->reporter->name ?? '—' }} · {{ $e->reported_at?->format('d M Y H:i') }} · incident {{ $e->incident_from?->format('d M H:i') }}–{{ $e->incident_to?->format('H:i') }}
              @if ($e->pending_suggestions) · {{ $e->pending_suggestions }} suggestion(s) to review @endif</div>
          </div>
          <div class="flex shrink-0 items-center gap-1.5">
            <x-kitchen.status :status="$e->status" />
            @if ($e->assignee)<span class="text-[11px]" style="color:var(--text-muted)">→ {{ $e->assignee->name }}</span>@endif
          </div>
        </a>
      @endforeach
    </div>
    @if ($list->hasPages())<div>{{ $list->links() }}</div>@endif
  @endif
</div>
@endsection
