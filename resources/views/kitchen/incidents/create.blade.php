@extends('layouts.app')

@php
  use App\Services\Kitchen\Exceptions\ExceptionCatalogue as Cat;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $label = 'mb-1.5 block text-xs font-medium';
@endphp

@section('content')
<div class="mx-auto max-w-3xl space-y-5">
  <x-kitchen.page-head title="Report an incident" icon="clipboard" :back="route('kitchen.incidents')" back-label="Incident Reports"
    subtitle="Record what you saw. Your report is kept as your statement, separate from the system's evidence. Related records will be suggested for review." />

  @if ($errors->any())
    <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-700">
      @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
    </div>
  @endif

  <form method="POST" action="{{ route('kitchen.incidents.store') }}" class="{{ $card }} space-y-4 p-5" style="{{ $cardStyle }}">
    @csrf
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
      <div class="sm:col-span-2">
        <label for="ki-cat" class="{{ $label }}" style="color:var(--text-muted)">Incident category <span class="text-red-600">*</span></label>
        <select id="ki-cat" name="category" required class="{{ $field }}" style="{{ $fieldStyle }}">
          <option value="">Choose…</option>
          @foreach (Cat::INCIDENT_CATEGORIES as $k => $v)<option value="{{ $k }}" @selected(old('category') === $k)>{{ $v }}</option>@endforeach
        </select>
      </div>
      <div>
        <label for="ki-table" class="{{ $label }}" style="color:var(--text-muted)">Table</label>
        <input id="ki-table" name="table_ref" value="{{ old('table_ref') }}" maxlength="60" placeholder="e.g. HALL A1" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>
      <div>
        <label for="ki-bill" class="{{ $label }}" style="color:var(--text-muted)">Bill number</label>
        <input id="ki-bill" name="bill_ref" value="{{ old('bill_ref', request('bill_ref')) }}" maxlength="60" inputmode="numeric" placeholder="e.g. 185028" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>
      <div>
        <label for="ki-item" class="{{ $label }}" style="color:var(--text-muted)">Item</label>
        <input id="ki-item" name="item_ref" value="{{ old('item_ref') }}" maxlength="120" placeholder="e.g. Nasi Goreng" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>
      <div>
        <label for="ki-station" class="{{ $label }}" style="color:var(--text-muted)">Station</label>
        <input id="ki-station" name="station" value="{{ old('station') }}" maxlength="120" list="ki-stations" placeholder="e.g. Kitchen" class="{{ $field }}" style="{{ $fieldStyle }}">
        <datalist id="ki-stations">@foreach ($stations as $s)<option value="{{ $s }}">@endforeach</datalist>
      </div>
      <div>
        <label for="ki-from" class="{{ $label }}" style="color:var(--text-muted)">Around, from <span class="text-red-600">*</span></label>
        <input id="ki-from" type="datetime-local" name="incident_from" required value="{{ old('incident_from', $defaultFrom) }}" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>
      <div>
        <label for="ki-to" class="{{ $label }}" style="color:var(--text-muted)">to <span class="text-red-600">*</span></label>
        <input id="ki-to" type="datetime-local" name="incident_to" required value="{{ old('incident_to', $defaultTo) }}" class="{{ $field }}" style="{{ $fieldStyle }}">
      </div>
      <div class="sm:col-span-2">
        <label for="ki-desc" class="{{ $label }}" style="color:var(--text-muted)">Incident description <span class="text-red-600">*</span></label>
        <textarea id="ki-desc" name="description" rows="5" required minlength="5" maxlength="2000" class="{{ $field }}" style="{{ $fieldStyle }}"
          placeholder="What happened, who noticed it, what was done. Names as given; never PINs or cards.">{{ old('description') }}</textarea>
      </div>
    </div>
    <p class="text-xs" style="color:var(--text-muted)">Give at least one of table, bill, item or station. Times are estimates; the window may be up to 24 hours.</p>
    <div class="flex justify-end gap-2">
      <a href="{{ route('kitchen.incidents') }}" class="inline-flex items-center rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Cancel</a>
      <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Submit report</button>
    </div>
  </form>
</div>
@endsection
