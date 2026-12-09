@extends('layouts.app')

@php
  use App\Models\MenuCostAlert;
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $sevStyle = [
    'critical' => 'bg-red-50 text-red-700 ring-red-200', 'high' => 'bg-orange-50 text-orange-700 ring-orange-200',
    'warning' => 'bg-amber-50 text-amber-700 ring-amber-200', 'data_issue' => 'bg-gray-100 text-gray-600 ring-gray-300',
    'ok' => 'bg-green-50 text-green-700 ring-green-200',
  ];
  $deliveryStyle = [
    'draft' => 'bg-gray-100 text-gray-600 ring-gray-300', 'queued' => 'bg-blue-50 text-blue-700 ring-blue-200',
    'sent' => 'bg-green-50 text-green-700 ring-green-200', 'partial' => 'bg-amber-50 text-amber-700 ring-amber-200',
    'failed' => 'bg-red-50 text-red-700 ring-red-200',
  ];
  $workflowStyle = [
    'open' => 'bg-blue-50 text-blue-700 ring-blue-200', 'acknowledged' => 'bg-indigo-50 text-indigo-700 ring-indigo-200',
    'under_review' => 'bg-amber-50 text-amber-700 ring-amber-200', 'resolved' => 'bg-green-50 text-green-700 ring-green-200',
    'dismissed' => 'bg-gray-100 text-gray-600 ring-gray-300',
  ];
  $tz = config('app.timezone');
  $unresolved = collect($counts)->only(MenuCostAlert::UNRESOLVED)->sum();
@endphp

@section('content')
<div class="space-y-5">
  <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
    <div>
      <div class="flex items-center gap-2.5">
        <div class="flex h-8 w-8 items-center justify-center rounded-xl bg-green-600 shadow-sm">
          <svg class="h-4 w-4 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
        </div>
        <h1 class="text-lg font-semibold" style="color:var(--text-primary)">Menu Cost Alerts</h1>
      </div>
      <p class="mt-1 ml-10.5 text-xs" style="color:var(--text-muted)">Alerts sent from Menu Engineering and by the schedule, with their stored figures and follow-up.</p>
    </div>
    @if (($currentStaffUser ?? null)?->hasAccess('reports.itemEngineering'))
      <a href="{{ route('reports.itemEngineering') }}" class="inline-flex items-center gap-2 rounded-xl border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Menu Engineering →</a>
    @endif
  </div>

  <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-6">
    @foreach (['unresolved' => ['Unresolved', $unresolved]] + collect(MenuCostAlert::WORKFLOW)->map(fn ($l, $k) => [$l, $counts[$k] ?? 0])->all() as $k => [$l, $n])
      <a href="{{ route('reports.menuCostAlerts', $f['workflow'] === $k ? [] : ['workflow' => $k]) }}"
        class="{{ $card }} p-3.5 transition hover:shadow-md {{ $f['workflow'] === $k ? 'ring-2 ring-green-500' : '' }}" style="{{ $cardStyle }}">
        <div class="text-[11px] font-medium" style="color:var(--text-muted)">{{ $l }}</div>
        <div class="mt-1 text-lg font-semibold tabular-nums" style="color:var(--text-primary)">{{ $num($n) }}</div>
      </a>
    @endforeach
  </div>

  <form method="GET" class="{{ $card }} grid grid-cols-2 gap-3 p-4 sm:grid-cols-3 lg:grid-cols-6" style="{{ $cardStyle }}">
    <div class="col-span-2">
      <label for="mca-q" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Search</label>
      <input id="mca-q" type="text" name="q" value="{{ $f['q'] }}" placeholder="Reference, item or code" class="{{ $field }}" style="{{ $fieldStyle }}">
    </div>
    @foreach ([['workflow', 'Status', ['unresolved' => 'Unresolved'] + MenuCostAlert::WORKFLOW], ['delivery', 'Delivery', MenuCostAlert::DELIVERY], ['severity', 'Severity', MenuCostAlert::SEVERITIES], ['type', 'Type', MenuCostAlert::TYPES]] as [$name, $lbl, $opts])
      <div>
        <label for="mca-{{ $name }}" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">{{ $lbl }}</label>
        <select id="mca-{{ $name }}" name="{{ $name }}" class="{{ $field }}" style="{{ $fieldStyle }}">
          <option value="">All</option>
          @foreach ($opts as $k => $v)<option value="{{ $k }}" @selected($f[$name] === $k)>{{ $v }}</option>@endforeach
        </select>
      </div>
    @endforeach
    <div class="col-span-2 flex items-end justify-end gap-2 sm:col-span-3 lg:col-span-6">
      <a href="{{ route('reports.menuCostAlerts') }}" class="rounded-xl border px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-secondary)">Clear</a>
      <button type="submit" class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Apply filters</button>
    </div>
  </form>

  @if ($alerts->isEmpty())
    <div class="{{ $card }} p-14 text-center" style="{{ $cardStyle }}">
      <p class="text-sm font-medium" style="color:var(--text-secondary)">No cost alerts{{ array_filter($f) ? ' match these filters' : ' yet' }}.</p>
      <p class="mt-1 text-xs" style="color:var(--text-muted)">Create one from Menu Engineering: tick items and choose "Batch cost alert", or use "Alert" on a row.</p>
    </div>
  @else
    <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="border-b text-[11px] font-medium" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
              <th class="px-4 py-2.5 text-left">Reference</th>
              <th class="px-3 py-2.5 text-left">Severity</th>
              <th class="px-3 py-2.5 text-left">Items</th>
              <th class="px-3 py-2.5 text-left">Period</th>
              <th class="px-3 py-2.5 text-left">Delivery</th>
              <th class="px-3 py-2.5 text-left">Status</th>
              <th class="px-3 py-2.5 text-left">Sender</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($alerts as $a)
              <tr class="border-b last:border-b-0 transition-colors hover:bg-gray-50/60" style="border-color:var(--card-border)">
                <td class="px-4 py-3">
                  <a href="{{ route('reports.menuCostAlerts.show', $a) }}" class="font-mono text-xs font-semibold text-green-700 hover:underline">{{ $a->reference }}</a>
                  <div class="text-[11px]" style="color:var(--text-muted)">{{ MenuCostAlert::TYPES[$a->type] ?? $a->type }} · {{ $a->created_at->timezone($tz)->format('d M Y, H:i') }}</div>
                </td>
                <td class="px-3 py-3"><span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $sevStyle[$a->severity] ?? '' }}">{{ MenuCostAlert::SEVERITIES[$a->severity] ?? $a->severity }}</span></td>
                <td class="px-3 py-3 text-xs" style="color:var(--text-primary)">{{ \Illuminate\Support\Str::limit(\Illuminate\Support\Str::after($a->subject, ' · '), 60) }}<div class="text-[11px]" style="color:var(--text-muted)">{{ $num($a->item_count) }} item(s)</div></td>
                <td class="px-3 py-3 whitespace-nowrap text-xs" style="color:var(--text-secondary)">{{ $a->period_from ? $a->period_from->format('d M') . ' – ' . $a->period_to->format('d M Y') : '—' }}</td>
                <td class="px-3 py-3"><span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $deliveryStyle[$a->delivery_status] ?? '' }}">{{ MenuCostAlert::DELIVERY[$a->delivery_status] ?? $a->delivery_status }}</span></td>
                <td class="px-3 py-3">
                  <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $workflowStyle[$a->workflow_status] ?? '' }}">{{ MenuCostAlert::WORKFLOW[$a->workflow_status] ?? $a->workflow_status }}</span>
                  @if ($a->assignee)<div class="mt-0.5 text-[11px]" style="color:var(--text-muted)">→ {{ $a->assignee->name }}</div>@endif
                </td>
                <td class="px-3 py-3 text-xs" style="color:var(--text-secondary)">{{ $a->source === 'schedule' ? 'System' : ($a->sender->name ?? $a->sender_name) }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
    @if ($alerts->hasPages())
      <div>{{ $alerts->links() }}</div>
    @endif
  @endif
</div>
@endsection
