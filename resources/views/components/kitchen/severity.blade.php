@props(['severity' => 'info'])
@php
  $styles = ['error' => 'bg-red-50 text-red-700 ring-red-200', 'warning' => 'bg-amber-50 text-amber-700 ring-amber-200',
    'review' => 'bg-indigo-50 text-indigo-700 ring-indigo-200', 'info' => 'bg-gray-100 text-gray-600 ring-gray-300'];
@endphp
<span {{ $attributes->merge(['class' => 'inline-flex shrink-0 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ' . ($styles[$severity] ?? $styles['info'])]) }}>{{ \App\Services\Kitchen\Exceptions\ExceptionCatalogue::SEVERITIES[$severity] ?? $severity }}</span>
