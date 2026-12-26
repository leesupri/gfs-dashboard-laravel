@extends('layouts.app')

@section('content')
<div class="space-y-4" x-data="kitchenService(@js($cfg))">
  <x-kitchen.page-head title="Pass collection" icon="list"
    subtitle="Ready food at the pass, what was collected and what remains. Portal records only: collection and service are staff actions, never inferred from payment, time or Quinos.">
    <a href="{{ route('kitchen.expo.collection', ['display' => 1]) }}" class="inline-flex min-h-11 items-center sm:min-h-9 rounded-xl bg-green-600 px-3 text-sm font-medium text-white hover:bg-green-700">Full-screen display</a>
    <a href="{{ route('kitchen.service') }}" class="inline-flex min-h-11 items-center sm:min-h-9 rounded-xl border bg-white px-3 text-sm" style="border-color:var(--card-border); color:var(--text-primary)">Runner page</a>
  </x-kitchen.page-head>
  @unless ($allStations)
    <p class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
      Your view: {{ $stations->pluck('code')->implode(', ') ?: 'no station assigned' }}. Items also prepared at other stations are counted, never described.
    </p>
  @endunless
  @include('kitchen.service._collection', ['big' => false])
</div>
@endsection
