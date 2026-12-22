@extends('layouts.app')

@php
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head :title="$table . ' #' . $row['id']" icon="database" :back="url()->previous()" back-label="Back"
    subtitle="Raw local snapshot row, as stored by the collector in the application database. Viewing it is audited." />
  <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
    <div class="overflow-x-auto">
      <table class="min-w-full text-sm">
        <tbody>
          @foreach ($row as $column => $value)
            <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
              <th scope="row" class="w-56 px-4 py-2 text-left align-top font-mono text-xs font-medium" style="color:var(--text-muted)">{{ $column }}</th>
              <td class="break-all px-4 py-2 font-mono text-xs" style="color:var(--text-primary)">{{ $value === null ? 'NULL' : (is_bool($value) ? ($value ? 'true' : 'false') : $value) }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>
  @if ($history->isNotEmpty())
    <x-kitchen.section title="Change history" :count="$history->count()" hint="Differences between successive snapshots, at their observation time.">
      <ul class="space-y-1 font-mono text-xs" style="color:var(--text-secondary)">
        @foreach ($history as $h)
          <li>{{ $h->observed_at?->format('d M Y H:i:s') }} · {{ $h->field }}: {{ $h->old_value ?? 'NULL' }} → {{ $h->new_value ?? 'NULL' }}</li>
        @endforeach
      </ul>
    </x-kitchen.section>
  @endif
</div>
@endsection
