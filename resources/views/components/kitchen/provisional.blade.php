@props(['code', 'status'])
@php
  // phase5-implementation.md 1.1: an open finding that depends on current Quinos evidence is provisional while collection is stale.
  $provisional = in_array($code, \App\Services\Kitchen\Monitor\WorkflowChecker::SOURCE_CODES, true)
      && in_array($status, \App\Services\Kitchen\Exceptions\ExceptionCatalogue::ACTIVE, true)
      && once(fn () => \App\Services\Kitchen\Monitor\WorkflowChecker::sourceStale(now()->format('Y-m-d H:i:s')));
@endphp
@if ($provisional)
  <span class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 ring-1 ring-amber-200"
    title="This finding depends on current Quinos evidence. Collection is not current, so it is neither confirmed nor cleared until collection resumes.">Provisional: Quinos evidence not current</span>
@endif
