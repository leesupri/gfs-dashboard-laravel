@php
  // Recovery status chip. Recovery status is separate from kitchen acknowledgement, preparation, physical printing and incident resolution.
  $tone = [
    'requested' => 'bg-sky-50 text-sky-800 ring-sky-200', 'under_review' => 'bg-indigo-50 text-indigo-800 ring-indigo-200',
    'rejected' => 'bg-gray-100 text-gray-600 ring-gray-300', 'authorised' => 'bg-green-50 text-green-800 ring-green-200',
    'document_generated' => 'bg-green-50 text-green-800 ring-green-200', 'handed_off' => 'bg-amber-50 text-amber-800 ring-amber-200',
    'outcome_unknown' => 'bg-orange-50 text-orange-800 ring-orange-200', 'receipt_reported' => 'bg-teal-50 text-teal-800 ring-teal-200',
    'superseded' => 'bg-red-50 text-red-700 ring-red-200', 'closed' => 'bg-gray-100 text-gray-600 ring-gray-300',
  ][$status] ?? 'bg-gray-100 text-gray-600 ring-gray-300';
@endphp
<span class="inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $tone }}">{{ \App\Services\Kitchen\Recovery\RecoveryService::STATUSES[$status] ?? $status }}</span>
