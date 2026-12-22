@extends('layouts.app')

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Live Kitchen Monitor" icon="grid" subtitle="Kitchen Operations" />
  <div class="rounded-2xl border bg-white p-8 text-center shadow-sm" style="border-color:var(--card-border); box-shadow:var(--card-shadow)">
    <p class="text-sm font-medium" style="color:var(--text-primary)">You are not assigned to any active kitchen station.</p>
    <p class="mt-1 text-xs" style="color:var(--text-muted)">A supervisor with the monitor configuration permission assigns staff to stations under Monitor settings.</p>
  </div>
</div>
@endsection
