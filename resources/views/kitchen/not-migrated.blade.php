@extends('layouts.app')

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head :title="$title" icon="pot" subtitle="Kitchen Operations" />
  <div class="rounded-2xl border bg-white p-8 text-center shadow-sm" style="border-color:var(--card-border); box-shadow:var(--card-shadow)">
    <p class="text-sm font-medium" style="color:var(--text-primary)">The Kitchen Operations tables are not in this database yet.</p>
    <p class="mt-1 text-xs" style="color:var(--text-muted)">Development: <span class="font-mono">php artisan migrate --database=mysql --path=database/migrations/kitchen</span>. Nothing on this page reads Quinos.</p>
  </div>
</div>
@endsection
