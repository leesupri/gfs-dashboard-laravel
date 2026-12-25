@props(['ev', 'raw' => false, 'compact' => false])
{{-- One finding's evidence: class, source, source time and observation time (exception-management.md, 4.2).
     Phase 6E.2: .k-ev (app.css) replaces the utility list repeated on every instance; times share one span. --}}
@php
  $fmt = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->format('d M H:i:s') : null;
  $src = $fmt($ev['source_at'] ?? null);
  $obs = $fmt($ev['observed_at'] ?? null);
@endphp
<div {{ $attributes->merge(['class' => 'k-ev']) }}>
  <x-kitchen.class-badge :class="$ev['class']" />
  <span class="font-mono" style="color:var(--text-secondary)">{{ $ev['source'] }}</span>
  @if ($ev['rule'] ?? null)<span class="font-mono">· {{ $ev['rule'] }}</span>@endif
  <span>· source {{ $src ?? 'n/a' }} · observed {{ $obs ?? 'n/a' }}</span>
  @if ($raw && ($ev['raw'] ?? null))
    <a href="{{ route('kitchen.investigation.raw', ['type' => $ev['raw'][0], 'id' => $ev['raw'][1]]) }}" class="font-medium text-green-700 hover:underline">raw</a>
  @endif
  @if (! $compact && ($ev['note'] ?? null))<span class="basis-full" style="color:var(--text-secondary)">{{ $ev['note'] }}</span>@endif
</div>
