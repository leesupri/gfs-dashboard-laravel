@props(['status' => 'open'])
@php
  $styles = [
    'open' => 'bg-blue-50 text-blue-700 ring-blue-200', 'investigating' => 'bg-amber-50 text-amber-700 ring-amber-200',
    'confirmed' => 'bg-orange-50 text-orange-700 ring-orange-200', 'rejected' => 'bg-gray-100 text-gray-600 ring-gray-300',
    'resolved' => 'bg-green-50 text-green-700 ring-green-200', 'auto_cleared' => 'bg-teal-50 text-teal-700 ring-teal-200',
  ];
@endphp
<span {{ $attributes->merge(['class' => 'inline-flex shrink-0 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ' . ($styles[$status] ?? $styles['rejected'])]) }}>{{ \App\Services\Kitchen\Exceptions\ExceptionCatalogue::STATUSES[$status] ?? $status }}</span>
