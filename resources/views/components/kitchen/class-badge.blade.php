@props(['class' => 'confirmed'])
@php
  $styles = [
    'confirmed' => 'bg-green-50 text-green-700 ring-green-200', 'inferred' => 'bg-blue-50 text-blue-700 ring-blue-200',
    'uncertain' => 'bg-amber-50 text-amber-700 ring-amber-200', 'outside_coverage' => 'bg-gray-100 text-gray-700 ring-gray-300',
    'unavailable' => 'bg-violet-50 text-violet-700 ring-violet-200',
  ];
  $marks = ['confirmed' => '●', 'inferred' => '◆', 'uncertain' => '?', 'outside_coverage' => '○', 'unavailable' => '—'];
  [$label, $help] = \App\Services\Kitchen\Exceptions\ExceptionCatalogue::EVIDENCE_CLASSES[$class] ?? [$class, ''];
@endphp
<span {{ $attributes->merge(['class' => 'inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ' . ($styles[$class] ?? $styles['outside_coverage'])]) }} title="{{ $help }}"><span aria-hidden="true">{{ $marks[$class] ?? '' }}</span>{{ $label }}</span>
