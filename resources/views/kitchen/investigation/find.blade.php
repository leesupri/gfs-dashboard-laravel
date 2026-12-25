@extends('layouts.app')

{{-- Phase 6E.2 (Part E): Find bill results. Reached only when the reference matched no bill, or more than one way. --}}
@php
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Find a bill" icon="search" :back="route('kitchen.investigation')" back-label="Order Investigation"
    subtitle="Exact references only. Bills with a local snapshot, invoices, kitchen order numbers and exception references are searched." />

  @include('kitchen.investigation._find', ['value' => $q, 'fid' => 'find-bill-again'])

  @if ($rows === [])
    <div class="{{ $card }} p-8 text-center" style="{{ $cardStyle }}" role="status">
      <p class="text-sm font-medium" style="color:var(--text-primary)">No bill found for “{{ $q }}”.</p>
      <p class="mt-1 text-sm" style="color:var(--text-secondary)">Check the number, or use the
        <a href="{{ route('kitchen.investigation') }}" class="font-medium text-green-700 underline">full search</a> to search by table, item or date.</p>
    </div>
  @else
    <section aria-labelledby="find-results" class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
      <h2 id="find-results" class="border-b px-4 py-3 text-sm font-semibold" style="border-color:var(--card-border); color:var(--text-primary)">
        “{{ $q }}” matches {{ count($rows) }} bills. Choose one.
      </h2>
      @if ($truncated)<p class="border-b px-4 py-2 text-sm text-amber-800" style="border-color:var(--card-border)">More bills match than are listed. Use the full search with a date range.</p>@endif
      <ul>
        @foreach ($rows as $row)
          @php $b = $row['bill']; @endphp
          <li class="border-b last:border-b-0" style="border-color:var(--card-border)">
            <a href="{{ route('kitchen.investigation.show', $row['sales_id']) }}" class="flex min-h-11 flex-wrap items-baseline gap-x-3 gap-y-0.5 px-4 py-3 transition-colors hover:bg-gray-50">
              <span class="font-mono text-sm font-semibold text-green-700">#{{ $row['sales_id'] }}</span>
              <span class="text-sm" style="color:var(--text-primary)">matched as {{ mb_strtolower(implode(', ', $via[$row['sales_id']] ?? [])) }}</span>
              <span class="basis-full text-xs sm:basis-auto" style="color:var(--text-secondary)">
                {{ $b?->table_name ? 'Table ' . $b->table_name : 'No bill snapshot' }}{{ $b?->source_opened_at ? ' · opened ' . $b->source_opened_at->format('d M Y H:i') : '' }}{{ $b?->quinos_invoice_id ? ' · invoice ' . $b->quinos_invoice_id : '' }} · {{ $row['lines'] }} lines · {{ $row['kitchen_orders'] }} kitchen orders{{ $row['exceptions'] ? ' · ' . $row['exceptions'] . ' open exceptions' : '' }}
              </span>
            </a>
          </li>
        @endforeach
      </ul>
    </section>
  @endif
</div>
@endsection
