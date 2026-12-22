@props(['title', 'id' => null, 'count' => null, 'hint' => null])
<section @if ($id) id="{{ $id }}" @endif {{ $attributes->merge(['class' => 'rounded-2xl border bg-white shadow-sm']) }} style="border-color:var(--card-border); box-shadow:var(--card-shadow)">
  <header class="flex flex-wrap items-baseline justify-between gap-2 border-b px-4 py-3 sm:px-5" style="border-color:var(--card-border)">
    <h2 class="text-sm font-semibold" style="color:var(--text-primary)">{{ $title }}@if ($count !== null) <span class="ml-1 text-xs font-normal tabular-nums" style="color:var(--text-muted)">{{ $count }}</span>@endif</h2>
    @if ($hint)<p class="text-[11px]" style="color:var(--text-muted)">{{ $hint }}</p>@endif
  </header>
  <div class="px-4 py-3 sm:px-5">{{ $slot }}</div>
</section>
