{{--
  Configured vs effective (adaptive) classification of one report.
  Expects: $c (ReportCacheAdaptive::classify() + cooldown, or null), $weight (configured weight), $warn, $bad.
--}}
@php
  $tip = $c && $c['typical_ms'] !== null
      ? 'Typically ' . number_format($c['typical_ms'] / 1000, 1) . ' s over the last ' . $c['samples'] . ' measured calculations'
      : 'Not enough measured calculations yet; configured class used';
@endphp
<span title="{{ $tip }}">{{ $weight }}@if($c && $c['elevated']) → <span class="font-semibold" style="color:var(--text-primary)"><span class="inline-block h-1.5 w-1.5 rounded-full align-middle" style="background:{{ $warn }}" aria-hidden="true"></span> {{ $c['effective'] }} (measured)</span>@endif</span>
@if($c && !empty($c['cooldown']))
  · <span class="font-semibold" style="color:var(--text-primary)"><span class="inline-block h-1.5 w-1.5 rounded-full align-middle" style="background:{{ $bad }}" aria-hidden="true"></span> cooling down until {{ date('H:i', $c['cooldown']['until']) }}</span>
@endif
