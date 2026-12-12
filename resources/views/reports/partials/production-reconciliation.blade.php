{{--
  Cost reconciliation with its completeness (Production Summary and Production Detail).
  $rec: object from ProductionReport::reconciliation() or ::totals(); $status: ProductionLine::reconciliation(); $scope: text.
  A total is only called complete when no line in it lacks a usable cost; otherwise both totals are lower bounds
  and the difference is not a check.
--}}
@php
  $rpx = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', '.');
  $tone = match ($status['status']) {
      'agrees'     => ['border-green-200 bg-green-50 text-green-800', 'Totals agree within tolerance'],
      'incomplete' => ['border-amber-200 bg-amber-50 text-amber-800', 'Totals incomplete'],
      'differs'    => ['border-amber-200 bg-amber-50 text-amber-800', 'Totals differ'],
      default      => ['border-gray-200 bg-gray-50 text-gray-700', 'Nothing to reconcile'],
  };
  $count = fn ($v) => number_format((int) $v, 0, ',', '.');
@endphp
<div class="gfs-card p-5">
  <h2 class="text-sm font-bold" style="color:var(--text-primary)">Cost reconciliation</h2>
  <p class="mt-1 text-xs" style="color:var(--text-muted)">{{ $scope }}</p>
  <dl class="mt-3 grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
    <div>
      <dt class="text-[11px]" style="color:var(--text-muted)">Output value (recorded)</dt>
      <dd class="font-semibold tabular-nums" style="color:var(--text-primary)">Rp {{ $rpx($rec->output_value) }}</dd>
      <dd class="text-[11px] {{ $status['outputComplete'] ? '' : 'font-semibold text-amber-700' }}" style="{{ $status['outputComplete'] ? 'color:var(--text-muted)' : '' }}">{{ $status['outputComplete'] ? 'complete' : 'incomplete' }}</dd>
    </div>
    <div>
      <dt class="text-[11px]" style="color:var(--text-muted)">Ingredient cost (recalculated)</dt>
      <dd class="font-semibold tabular-nums" style="color:var(--text-primary)">Rp {{ $rpx($rec->input_cost) }}</dd>
      <dd class="text-[11px] {{ $status['ingredientComplete'] ? '' : 'font-semibold text-amber-700' }}" style="{{ $status['ingredientComplete'] ? 'color:var(--text-muted)' : '' }}">{{ $status['ingredientComplete'] ? 'estimate at current conversions' : 'incomplete estimate' }}</dd>
    </div>
    <div>
      <dt class="text-[11px]" style="color:var(--text-muted)">Difference</dt>
      <dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $status['status'] === 'incomplete' ? 'not comparable' : 'Rp ' . $rpx($status['difference']) }}</dd>
    </div>
  </dl>
  <div class="mt-3 rounded-xl border px-3 py-2 text-xs leading-relaxed {{ $tone[0] }}" role="status">
    <strong>{{ $tone[1] }}.</strong> {{ $status['message'] }}
  </div>
  <dl class="mt-3 grid grid-cols-2 gap-2 text-[11px] sm:grid-cols-4" style="color:var(--text-secondary)">
    <div><dt>Invalid conversion</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $count($rec->uncosted_lines) }} line(s)</dd></div>
    <div><dt>No usable recorded cost</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $count($rec->missing_cost_lines) }} line(s)</dd></div>
    <div><dt>Estimated (current conversion)</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $count($rec->estimated_lines) }} line(s)</dd></div>
    <div><dt>Products without ingredients</dt><dd class="font-semibold tabular-nums" style="color:var(--text-primary)">{{ $count($rec->childless_outputs ?? 0) }} line(s)</dd></div>
  </dl>
</div>
