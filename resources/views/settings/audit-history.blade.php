@extends('layouts.app')

{{--
  Phase 6E.3A (D-RM05-3): staff audit history. Read-only. One entry per row (not a wide table): the details of an
  entry vary from one line to a list of permissions, and a row reads the same at 390 px and 1440 px.
  Separate records, linked but never mixed: page visits (Page Activity Log), Quinos activity (Activity Log report),
  Kitchen evidence (Kitchen pages) and the application log (Log Viewer).
--}}
@section('content')
@php
  $field = 'min-h-[44px] w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm transition focus:border-green-400 focus:outline-none focus:ring-2 focus:ring-green-100';
  $label = 'mb-1 block text-xs font-semibold' ;
  $who = fn (?array $p) => $p === null ? null : trim($p['name'] . ($p['username'] !== '' ? ' (' . $p['username'] . ')' : ''));
@endphp
<div x-data="{ filtersOpen: {{ $filtered ? 'true' : 'false' }} }" class="space-y-6">

  {{-- Page header --}}
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div class="max-w-2xl">
      <h1 class="text-xl font-semibold sm:text-2xl" style="color:var(--text-primary)">Audit History</h1>
      <p class="mt-1 text-sm" style="color:var(--text-secondary)">
        Changes made in the portal: staff accounts, passwords, permissions, and audited actions in Kitchen, menu cost alerts, report cache and stock counts. Read-only.
      </p>
      @if(($currentStaffUser ?? null)?->hasAccess('settings.pageLog'))
        <p class="mt-1 text-xs" style="color:var(--text-muted)">
          Page visits are kept separately in the <a href="{{ route('settings.pageLog') }}" class="font-semibold text-green-700 underline-offset-2 hover:underline">Page Activity Log</a>.
        </p>
      @endif
    </div>
    <button type="button" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen.toString()" aria-controls="audit-filters"
      class="inline-flex min-h-[44px] items-center gap-1.5 rounded-xl px-4 py-2 text-sm font-medium text-white transition active:scale-95"
      :class="filtersOpen ? 'bg-green-700' : 'bg-green-600 hover:bg-green-700'">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2a1 1 0 01-.293.707L13 13.414V19a1 1 0 01-.553.894l-4 2A1 1 0 017 21v-7.586L3.293 6.707A1 1 0 013 6V4z"/>
      </svg>
      <span x-text="filtersOpen ? 'Hide filters' : 'Filters'">Filters</span>
    </button>
  </div>

  {{-- Filters --}}
  <div id="audit-filters" x-show="filtersOpen" x-cloak>
    <form method="GET" action="{{ route('settings.auditHistory') }}" class="gfs-card p-5">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div>
          <label for="ah-from" class="{{ $label }}" style="color:var(--text-secondary)">From</label>
          <input id="ah-from" type="date" name="from" value="{{ $filters['from'] }}" class="{{ $field }}">
        </div>
        <div>
          <label for="ah-to" class="{{ $label }}" style="color:var(--text-secondary)">To</label>
          <input id="ah-to" type="date" name="to" value="{{ $filters['to'] }}" class="{{ $field }}">
        </div>
        <div>
          <label for="ah-actor" class="{{ $label }}" style="color:var(--text-secondary)">Changed by</label>
          <select id="ah-actor" name="actor" class="{{ $field }}">
            <option value="">Anyone</option>
            @foreach($staff as $s)
              <option value="{{ $s->id }}" @selected($filters['actor'] === $s->id)>{{ $s->name }} ({{ $s->username }}){{ $s->is_active ? '' : ', inactive' }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="ah-target" class="{{ $label }}" style="color:var(--text-secondary)">Staff account changed</label>
          <select id="ah-target" name="target" class="{{ $field }}">
            <option value="">Any account</option>
            @foreach($staff as $s)
              <option value="{{ $s->id }}" @selected($filters['target'] === $s->id)>{{ $s->name }} ({{ $s->username }}){{ $s->is_active ? '' : ', inactive' }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="ah-module" class="{{ $label }}" style="color:var(--text-secondary)">Module</label>
          <select id="ah-module" name="module" class="{{ $field }}">
            <option value="">All modules</option>
            @foreach($modules as $key => $name)
              <option value="{{ $key }}" @selected($filters['module'] === $key)>{{ $name }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="ah-event" class="{{ $label }}" style="color:var(--text-secondary)">Event</label>
          <select id="ah-event" name="event" class="{{ $field }}">
            <option value="">All events</option>
            @foreach($events as $key => $name)
              <option value="{{ $key }}" @selected($filters['event'] === $key)>{{ $name }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="ah-outcome" class="{{ $label }}" style="color:var(--text-secondary)">Outcome</label>
          <select id="ah-outcome" name="outcome" class="{{ $field }}">
            <option value="" @selected($filters['outcome'] === '')>Done and refused</option>
            <option value="done" @selected($filters['outcome'] === 'done')>Done</option>
            <option value="refused" @selected($filters['outcome'] === 'refused')>Refused</option>
          </select>
        </div>
        <div>
          <label for="ah-q" class="{{ $label }}" style="color:var(--text-secondary)">Search</label>
          <input id="ah-q" type="search" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="Event, staff name or detail" class="{{ $field }}">
        </div>
      </div>
      <div class="mt-4 flex flex-wrap items-center justify-end gap-2 border-t border-gray-100 pt-4">
        <a href="{{ route('settings.auditHistory') }}"
          class="inline-flex min-h-[44px] items-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50 active:bg-gray-100"
          style="color:var(--text-secondary)">Clear filters</a>
        <button type="submit"
          class="inline-flex min-h-[44px] items-center rounded-xl bg-green-600 px-5 py-2 text-sm font-semibold text-white transition hover:bg-green-700 active:scale-95">
          Apply filters
        </button>
      </div>
    </form>
  </div>

  {{-- Period line: what the list below covers --}}
  <p class="text-sm" style="color:var(--text-secondary)">
    {{ \Carbon\Carbon::parse($filters['from'])->format('d M Y') }} to {{ \Carbon\Carbon::parse($filters['to'])->format('d M Y') }}, newest first.
    @if($filtered) Filters applied. @endif
  </p>

  {{-- Entries --}}
  <div class="gfs-card overflow-hidden">
    @if($entries->isEmpty())
      <div class="flex flex-col items-center justify-center gap-2 px-6 py-16 text-center">
        <x-nav-icon name="archive" class="h-10 w-10 text-gray-300" :plain="true" />
        <p class="text-sm font-semibold" style="color:var(--text-primary)">No audit entries match these filters.</p>
        <p class="text-sm" style="color:var(--text-secondary)">Try a longer period, or clear the filters.</p>
      </div>
    @else
      <ol class="divide-y" style="border-color:var(--card-border)" aria-label="Audit entries">
        @foreach($entries as $e)
          <li class="grid gap-x-6 gap-y-2 px-5 py-4 lg:grid-cols-[11rem_minmax(0,1fr)_minmax(0,1.4fr)]">
            {{-- When and outcome --}}
            <div class="flex flex-wrap items-center gap-2 lg:block">
              @if($e['at'])
                <p class="text-sm font-medium tabular-nums" style="color:var(--text-primary)">
                  <time datetime="{{ $e['at']->toIso8601String() }}">{{ $e['at']->format('d M Y') }}</time>
                </p>
                <p class="text-xs tabular-nums" style="color:var(--text-muted)">{{ $e['at']->format('H:i:s') }} WIB</p>
              @endif
              <span class="mt-1 inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-bold {{ $e['refused'] ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700' }}">
                <span aria-hidden="true">{{ $e['refused'] ? '✕' : '✓' }}</span>{{ $e['refused'] ? 'Refused' : 'Done' }}
              </span>
            </div>

            {{-- What and who --}}
            <div class="min-w-0">
              <p class="text-xs font-semibold" style="color:var(--text-muted)">{{ $e['module'] }}</p>
              <p class="text-sm font-semibold" style="color:var(--text-primary)">{{ $e['event'] }}</p>
              <dl class="mt-1 space-y-0.5 text-xs" style="color:var(--text-secondary)">
                <div class="flex flex-wrap gap-x-1"><dt>By</dt><dd class="break-words font-medium" style="color:var(--text-primary)">{{ $who($e['actor']) ?? 'Console or scheduled task' }}</dd></div>
                @if($e['target'])
                  <div class="flex flex-wrap gap-x-1"><dt>Account</dt><dd class="break-words font-medium" style="color:var(--text-primary)">{{ $who($e['target']) }}{{ $e['target']['deleted'] ? ', deleted' : '' }}</dd></div>
                @endif
              </dl>
            </div>

            {{-- Details --}}
            <div class="min-w-0 text-xs" style="color:var(--text-secondary)">
              @if($e['details'] !== [])
                <dl class="space-y-1">
                  @foreach($e['details'] as $d)
                    <div class="grid grid-cols-[minmax(0,9rem)_minmax(0,1fr)] gap-x-3">
                      <dt style="color:var(--text-muted)">{{ $d['label'] }}</dt>
                      <dd class="break-words" style="color:var(--text-primary)">{{ $d['value'] }}</dd>
                    </div>
                  @endforeach
                </dl>
              @elseif(($e['text'] ?? '') !== '')
                <p class="break-words leading-relaxed" style="color:var(--text-primary)">{{ $e['text'] }}</p>
              @else
                <p style="color:var(--text-muted)">No details recorded.</p>
              @endif
            </div>
          </li>
        @endforeach
      </ol>

      @if($rows->hasPages())
        <nav class="flex items-center justify-between gap-3 border-t px-5 py-4" style="border-color:var(--card-border); background:var(--content-bg)" aria-label="Audit history pages">
          @if($rows->onFirstPage())
            <span class="inline-flex min-h-[44px] items-center rounded-xl border border-gray-200 px-4 text-sm cursor-not-allowed" style="color:var(--text-muted)" aria-disabled="true">Newer entries</span>
          @else
            <a href="{{ $rows->previousPageUrl() }}" class="inline-flex min-h-[44px] items-center rounded-xl border border-gray-200 bg-white px-4 text-sm font-medium transition hover:bg-gray-50 active:bg-gray-100" style="color:var(--text-secondary)">Newer entries</a>
          @endif
          <span class="text-xs" style="color:var(--text-muted)">Page {{ $rows->currentPage() }}</span>
          @if($rows->hasMorePages())
            <a href="{{ $rows->nextPageUrl() }}" class="inline-flex min-h-[44px] items-center rounded-xl border border-gray-200 bg-white px-4 text-sm font-medium transition hover:bg-gray-50 active:bg-gray-100" style="color:var(--text-secondary)">Older entries</a>
          @else
            <span class="inline-flex min-h-[44px] items-center rounded-xl border border-gray-200 px-4 text-sm cursor-not-allowed" style="color:var(--text-muted)" aria-disabled="true">Older entries</span>
          @endif
        </nav>
      @endif
    @endif
  </div>
</div>
@endsection
