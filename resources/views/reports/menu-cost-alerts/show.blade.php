@extends('layouts.app')

@php
  use App\Models\MenuCostAlert;
  use App\Models\MenuCostAlertDelivery;
  use App\Services\MenuCost\MenuCostAlertService as Svc;
  use App\Services\MenuCost\MenuCostEvaluator as Ev;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $btn = 'inline-flex items-center justify-center gap-1.5 rounded-xl border px-3 py-1.5 text-sm font-medium transition hover:bg-gray-50 active:scale-95';
  $btnStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $field = 'w-full rounded-xl px-3 py-2 text-sm outline-none transition focus:ring-2 focus:ring-green-100';
  $fieldStyle = 'background:var(--content-bg);color:var(--text-primary);border:1px solid var(--card-border)';
  $sevStyle = [
    'critical' => 'bg-red-50 text-red-700 ring-red-200', 'high' => 'bg-orange-50 text-orange-700 ring-orange-200',
    'warning' => 'bg-amber-50 text-amber-700 ring-amber-200', 'data_issue' => 'bg-gray-100 text-gray-600 ring-gray-300',
    'ok' => 'bg-green-50 text-green-700 ring-green-200',
  ];
  $deliveryStyle = [
    'draft' => 'bg-gray-100 text-gray-600 ring-gray-300', 'queued' => 'bg-blue-50 text-blue-700 ring-blue-200', 'sending' => 'bg-blue-50 text-blue-700 ring-blue-200',
    'sent' => 'bg-green-50 text-green-700 ring-green-200', 'accepted' => 'bg-green-50 text-green-700 ring-green-200',
    'partial' => 'bg-amber-50 text-amber-700 ring-amber-200', 'failed' => 'bg-red-50 text-red-700 ring-red-200',
  ];
  $tz = config('app.timezone');
  $withSales = $alert->period_from !== null;
  $failed = $alert->deliveries->where('status', 'failed')->count();
  $unknown = $alert->deliveries->filter(fn ($d) => $d->status === 'failed' && str_starts_with((string) $d->last_error, \App\Services\MenuCost\MenuCostAlertDispatcher::UNKNOWN))->count();
  $retryable = $failed - $unknown;
  $wf = $alert->workflow_status;
@endphp

@section('content')
<div class="space-y-5">
  @foreach (['success' => 'border-green-200 bg-green-50 text-green-800', 'error' => 'border-red-200 bg-red-50 text-red-700'] as $k => $cls)
    @if (session($k))<div class="rounded-xl border px-4 py-2.5 text-sm {{ $cls }}">{{ session($k) }}</div>@endif
  @endforeach
  @if ($errors->any())<div class="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-700">{{ $errors->first() }}</div>@endif

  {{-- Header --}}
  <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
    <div>
      <a href="{{ route('reports.menuCostAlerts') }}" class="text-xs hover:underline" style="color:var(--text-muted)">← Menu Cost Alerts</a>
      <h1 class="mt-1 font-mono text-lg font-semibold" style="color:var(--text-primary)">{{ $alert->reference }}</h1>
      <p class="mt-0.5 text-sm" style="color:var(--text-secondary)">{{ $alert->subject }}</p>
      <div class="mt-2 flex flex-wrap items-center gap-1.5">
        <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $sevStyle[$alert->severity] ?? '' }}">{{ MenuCostAlert::SEVERITIES[$alert->severity] ?? $alert->severity }}</span>
        <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $deliveryStyle[$alert->delivery_status] ?? '' }}" title="Notification status">Delivery: {{ MenuCostAlert::DELIVERY[$alert->delivery_status] }}</span>
        <span class="inline-flex rounded-full bg-white px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset ring-gray-300" style="color:var(--text-secondary)" title="Investigation status">Status: {{ MenuCostAlert::WORKFLOW[$wf] }}</span>
        <span class="text-[11px]" style="color:var(--text-muted)">{{ MenuCostAlert::TYPES[$alert->type] ?? $alert->type }}</span>
      </div>
    </div>
    <a href="{{ route('reports.menuCostAlerts.email', $alert) }}" target="_blank" rel="noopener" class="{{ $btn }}" style="{{ $btnStyle }}">View e-mail</a>
  </div>

  <div class="grid gap-5 lg:grid-cols-3">
    {{-- Facts --}}
    <div class="{{ $card }} p-5 lg:col-span-2" style="{{ $cardStyle }}">
      <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
        @foreach ([
          ['Created', $alert->created_at->timezone($tz)->format('d M Y, H:i') . ' WIB'],
          ['Sender', $alert->source === 'schedule' ? 'System (scheduled)' : ($alert->sender->name ?? $alert->sender_name)],
          ['Reporting period', $withSales ? $alert->period_from->format('d M Y') . ' – ' . $alert->period_to->format('d M Y') : 'None (costs only)'],
          ['Recipe costing calculated', $alert->calculated_at?->timezone($tz)->format('d M Y, H:i') . ' WIB'],
          ['Price / cost basis', 'Price ' . $alert->price_level . ' · ' . (\App\Services\Reports\ItemEngineeringReport::BASES[$alert->cost_basis] ?? $alert->cost_basis)],
          ['Classified within', $alert->scope === 'all' ? 'All listed items' : 'Each category'],
          ['Sent', $alert->send_count ? $alert->send_count . '× · last ' . $alert->last_sent_at?->timezone($tz)->format('d M Y, H:i') : 'Not sent'],
          ['Assigned to', $alert->assignee->name ?? '—'],
          ['Acknowledged', $alert->acknowledged_at ? ($alert->acknowledger->name ?? '?') . ', ' . $alert->acknowledged_at->timezone($tz)->format('d M Y, H:i') : '—'],
          [$wf === 'dismissed' ? 'Dismissed' : 'Resolved', $alert->resolved_at ? ($alert->resolver->name ?? '?') . ', ' . $alert->resolved_at->timezone($tz)->format('d M Y, H:i') : '—'],
        ] as [$k, $v])
          <div class="flex justify-between gap-3 border-b pb-1.5 sm:block sm:border-0 sm:pb-0" style="border-color:var(--card-border)">
            <dt class="text-xs" style="color:var(--text-muted)">{{ $k }}</dt>
            <dd class="font-medium" style="color:var(--text-primary)">{{ $v }}</dd>
          </div>
        @endforeach
      </dl>
      @if ($alert->notes)
        <div class="mt-4 rounded-xl px-3 py-2 text-sm" style="background:var(--content-bg); color:var(--text-primary)"><span class="text-xs" style="color:var(--text-muted)">Sender notes</span><br>{!! nl2br(e($alert->notes)) !!}</div>
      @endif
      @if ($alert->resolution_notes)
        <div class="mt-3 rounded-xl px-3 py-2 text-sm" style="background:var(--content-bg); color:var(--text-primary)"><span class="text-xs" style="color:var(--text-muted)">Resolution notes</span><br>{!! nl2br(e($alert->resolution_notes)) !!}</div>
      @endif
    </div>

    {{-- Actions --}}
    <div class="{{ $card }} space-y-4 p-5" style="{{ $cardStyle }}">
      @if ($canSend)
        <div class="space-y-2">
          <h2 class="text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Delivery</h2>
          @unless ($emailEnabled)
            <p class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800" role="status">E-mail delivery is switched off by an administrator. Nothing can be sent, retried or resent until it is switched on in Settings → Menu Cost Alerts.</p>
          @endunless
          @if ($alert->delivery_status === 'draft')
            @php
              $groupEmails = $groups->mapWithKeys(fn ($g) => [$g->id => $g->addresses()])->all();
              $preChosen = collect($alert->recipients)->pluck('group_id')->map(fn ($id) => (int) $id)->filter(fn ($id) => isset($groupEmails[$id]))->values()->all();
            @endphp
            <form method="POST" action="{{ route('reports.menuCostAlerts.sendAlert', $alert) }}" class="space-y-2" @submit="busy = true"
              x-data="{ sure: false, busy: false, off: @js(!$emailEnabled), emails: @js($groupEmails), chosen: @js($preChosen),
                get unique() { return [...new Set(this.chosen.flatMap(id => this.emails[id] || []))].sort(); } }">
              @csrf
              @forelse ($groups as $g)
                <label class="flex items-center gap-2 text-sm" style="color:var(--text-primary)"><input type="checkbox" name="groups[]" value="{{ $g->id }}" x-model.number="chosen" class="h-4 w-4 rounded border-gray-300 text-green-600"> {{ $g->name }} <span class="text-xs" style="color:var(--text-muted)">({{ count($g->addresses()) }})</span></label>
              @empty
                <p class="text-xs" style="color:var(--text-muted)">No recipient group has addresses yet.</p>
              @endforelse
              <div x-show="unique.length" class="rounded-lg px-2.5 py-1.5 text-[11px]" style="background:var(--content-bg);color:var(--text-secondary)">
                <span class="font-semibold" x-text="'Final recipients (' + unique.length + ', each once)'"></span>
                <ul class="mt-0.5 max-h-28 overflow-y-auto break-all"><template x-for="e in unique" :key="e"><li x-text="e"></li></template></ul>
              </div>
              <label class="flex items-center gap-2 text-xs" style="color:var(--text-secondary)"><input type="checkbox" name="confirm" value="1" x-model="sure" class="h-4 w-4 rounded border-gray-300 text-green-600"> I confirm sending this alert</label>
              <button type="submit" :disabled="!sure || busy || off" class="w-full rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-green-700 disabled:opacity-50" x-text="busy ? 'Sending…' : 'Send draft'">Send draft</button>
            </form>
          @else
            @if ($retryable)
              <form method="POST" action="{{ route('reports.menuCostAlerts.retry', $alert) }}" x-data="{ busy: false, off: @js(!$emailEnabled) }" @submit="busy = true">@csrf
                <button type="submit" :disabled="busy || off" class="{{ $btn }} w-full disabled:opacity-50" style="{{ $btnStyle }}">Retry {{ $retryable }} failed recipient(s)</button>
              </form>
              <p class="text-[11px]" style="color:var(--text-muted)">Recipients already accepted are not sent again.</p>
            @endif
            @if ($unknown)
              <p class="text-[11px] text-amber-700">{{ $unknown }} delivery outcome(s) unknown (the sending process stopped). They may have arrived, so they are not retried; check with the recipient and use Resend only if needed.</p>
            @endif
            <form method="POST" action="{{ route('reports.menuCostAlerts.resend', $alert) }}" x-data="{ sure: false, busy: false, off: @js(!$emailEnabled) }" @submit="busy = true" class="space-y-2">@csrf
              <label class="flex items-center gap-2 text-xs" style="color:var(--text-secondary)"><input type="checkbox" name="confirm" value="1" x-model="sure" class="h-4 w-4 rounded border-gray-300 text-green-600"> Send again to all {{ $alert->deliveries->count() }} recipient(s)</label>
              <button type="submit" :disabled="!sure || busy || off" class="{{ $btn }} w-full disabled:opacity-50" style="{{ $btnStyle }}">Resend</button>
            </form>
          @endif
        </div>
      @endif

      @if ($canManage)
        <div class="space-y-2 {{ $canSend ? 'border-t pt-4' : '' }}" style="border-color:var(--card-border)" x-data="{ next: '' }">
          <h2 class="text-xs font-semibold uppercase tracking-wider" style="color:var(--text-muted)">Follow-up</h2>
          <form method="POST" action="{{ route('reports.menuCostAlerts.status', $alert) }}" class="space-y-2">
            @csrf
            <select name="status" x-model="next" class="{{ $field }}" style="{{ $fieldStyle }}" required aria-label="New status">
              <option value="">Change status…</option>
              @if ($wf === 'open')<option value="acknowledged">Acknowledge</option>@endif
              @if (in_array($wf, ['open', 'acknowledged'], true))<option value="under_review">Under review</option>@endif
              @if ($alert->isUnresolved())<option value="resolved">Resolve</option><option value="dismissed">Dismiss</option>@endif
              @if (!$alert->isUnresolved())<option value="open">Reopen</option>@endif
            </select>
            <textarea name="notes" rows="2" maxlength="2000" aria-label="Status notes" :required="['resolved', 'dismissed'].includes(next)"
              :placeholder="['resolved', 'dismissed'].includes(next) ? 'What was found and done (required)' : 'Notes (optional)'"
              class="{{ $field }}" style="{{ $fieldStyle }}"></textarea>
            <button type="submit" :disabled="!next" class="{{ $btn }} w-full disabled:opacity-50" style="{{ $btnStyle }}">Save status</button>
          </form>
          <form method="POST" action="{{ route('reports.menuCostAlerts.assign', $alert) }}" class="flex gap-2">
            @csrf
            <select name="staff_id" class="{{ $field }}" style="{{ $fieldStyle }}" aria-label="Assign to">
              <option value="">Unassigned</option>
              @foreach ($assignees as $s)<option value="{{ $s->id }}" @selected($alert->assigned_staff_id === $s->id)>{{ $s->name }}</option>@endforeach
            </select>
            <button type="submit" class="{{ $btn }}" style="{{ $btnStyle }}">Assign</button>
          </form>
        </div>
      @endif

      @if (!$canSend && !$canManage)
        <p class="text-xs" style="color:var(--text-muted)">You can view this alert. Sending and follow-up need extra permissions.</p>
      @endif
    </div>
  </div>

  {{-- Items (immutable snapshot) --}}
  <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
    <div class="flex flex-wrap items-baseline justify-between gap-2 border-b px-5 py-3" style="border-color:var(--card-border)">
      <h2 class="text-sm font-semibold" style="color:var(--text-primary)">Items at alert time ({{ $alert->items->count() }})</h2>
      <p class="text-[11px]" style="color:var(--text-muted)">Stored when the alert was created; later Quinos changes do not alter it. Recipe cost = current calculated recipe cost then, not historical COGS.</p>
    </div>
    <div class="overflow-x-auto">
      <table class="min-w-full text-sm">
        <thead>
          <tr class="border-b text-[11px] font-medium" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
            <th class="px-4 py-2.5 text-left min-w-[11rem]">Item</th>
            <th class="px-3 py-2.5 text-right">Price</th>
            <th class="px-3 py-2.5 text-right whitespace-nowrap">Recipe cost</th>
            <th class="px-3 py-2.5 text-right">Cost %</th>
            <th class="px-3 py-2.5 text-right">Margin</th>
            @if ($withSales)
              <th class="px-3 py-2.5 text-right">Qty</th>
              <th class="px-3 py-2.5 text-right whitespace-nowrap">Contrib. / unit</th>
              <th class="px-3 py-2.5 text-right whitespace-nowrap" title="Unit cost Quinos recorded on the sales lines (average in the period)">Cost at sale</th>
            @endif
            <th class="px-3 py-2.5 text-left">Alert thresholds</th>
            <th class="px-4 py-2.5 text-left">Why</th>
          </tr>
        </thead>
        <tbody>
          @foreach ($alert->items as $i)
            <tr class="border-b last:border-b-0 align-top" style="border-color:var(--card-border)">
              <td class="px-4 py-3">
                <div class="font-medium" style="color:var(--text-primary)">{{ $i->item_name }}</div>
                <div class="text-[11px]" style="color:var(--text-muted)"><span class="font-mono">{{ $i->item_code }}</span> · {{ $i->department }} / {{ $i->category ?: 'No category' }}@if($i->class) · {{ Svc::classLabel($i->class) }}@endif</div>
                <span class="mt-1 inline-flex rounded-full px-1.5 text-[10px] font-medium ring-1 ring-inset {{ $sevStyle[$i->severity] ?? '' }}">{{ MenuCostAlert::SEVERITIES[$i->severity] ?? $i->severity }}</span>
              </td>
              <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap" style="color:var(--text-primary)">{{ $num($i->price) }}<div class="text-[10px] {{ $i->price_source === 'price1_fallback' ? 'text-amber-600' : '' }}" @if($i->price_source !== 'price1_fallback') style="color:var(--text-muted)" @endif>{{ Svc::priceSourceLabel($i->price_source) }}</div></td>
              <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap" style="color:var(--text-primary)">
                {{ Svc::costText($i->cost, $i->complete) }}
                <div class="text-[10px] {{ $i->complete ? '' : 'text-amber-600' }}" @if($i->complete) style="color:var(--text-muted)" @endif title="{{ Ev::costSourceLabel($i->cost_source) }}">{{ Svc::costSourceShort($i->cost_source) }}</div>
                @if (isset($i->previous['cost_change_pct']))
                  <div class="text-[10px] {{ $i->previous['cost_change_pct'] > 0 ? 'text-red-600' : 'text-green-700' }}">{{ $i->previous['cost_change_pct'] > 0 ? '+' : '' }}{{ $pct($i->previous['cost_change_pct']) }} vs {{ $num($i->previous['previous']['cost'] ?? null, 0) }}</div>
                @endif
              </td>
              <td class="px-3 py-3 text-right tabular-nums font-medium {{ $i->severity === 'critical' ? 'text-red-600' : '' }}">{{ $i->complete ? $pct($i->cost_pct) : '—' }}</td>
              <td class="px-3 py-3 text-right tabular-nums {{ $i->complete && $i->margin < 0 ? 'text-red-600' : '' }}">{{ $i->complete ? $num($i->margin) : '—' }}</td>
              @if ($withSales)
                <td class="px-3 py-3 text-right tabular-nums">{{ $num($i->qty, 0) }}</td>
                <td class="px-3 py-3 text-right tabular-nums">{{ $i->complete ? $num($i->cm_unit) : '—' }}</td>
                <td class="px-3 py-3 text-right tabular-nums" style="color:var(--text-muted)">{{ $num($i->cost_at_sale, 0) }}</td>
              @endif
              <td class="px-3 py-3 whitespace-nowrap text-xs" style="color:var(--text-secondary)">{{ Svc::thresholdLabel($i->thresholds) }}<div class="text-[10px]" style="color:var(--text-muted)">{{ $i->thresholds['source']['warning'] ?? '' }}</div></td>
              <td class="px-4 py-3 text-xs" style="color:var(--text-secondary)">
                {{ collect($i->reasons)->reject(fn ($r) => $r === 'negative_margin')->map(fn ($r) => Ev::reasonLabel($r))->implode('; ') ?: 'Below alert thresholds' }}
                @if (!empty($i->previous['ingredients']))
                  <div class="mt-1 text-[11px]" style="color:var(--text-muted)">Cost drivers per portion:
                    @foreach ($i->previous['ingredients'] as $d){{ $loop->first ? '' : ', ' }}{{ $d['name'] }} {{ $d['delta'] > 0 ? '+' : '' }}{{ $num($d['delta'], 2) }}@endforeach
                  </div>
                @endif
                @if (!$i->complete && ($evidence = Ev::evidence(['ingredients' => $i->ingredients, 'reasons' => $i->reasons])))
                  <div class="mt-1.5 text-[11px]">
                    <span class="font-medium text-amber-700">Full cost cannot be verified{{ (float) $i->cost <= 0 ? '' : ($i->cost_source === 'recipe_incomplete' ? ' (partial cost ' . $num($i->cost, 2) . ' is a lower bound)' : ' (' . $num($i->cost, 2) . ' is a reference cost, not a recipe cost)') }}:</span>
                    <ul class="mt-0.5 space-y-0.5" style="color:var(--text-muted)">
                      @foreach ($evidence as $e)<li class="break-words">{{ Ev::evidenceText($e, $i->item_name) }}</li>@endforeach
                    </ul>
                  </div>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>

  <div class="grid gap-5 lg:grid-cols-2">
    {{-- Deliveries --}}
    <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
      <div class="border-b px-5 py-3" style="border-color:var(--card-border)">
        <h2 class="text-sm font-semibold" style="color:var(--text-primary)">Recipients</h2>
        <p class="text-[11px]" style="color:var(--text-muted)">"Accepted" = accepted by the mail server; it is not proof that the message reached the inbox.</p>
      </div>
      @if ($alert->deliveries->isEmpty())
        <p class="px-5 py-4 text-sm" style="color:var(--text-muted)">{{ $alert->delivery_status === 'draft' ? 'Draft: not sent yet.' : 'No recipients.' }}
          @if (!empty($alert->recipients)) Chosen groups: {{ collect($alert->recipients)->pluck('name')->implode(', ') }}. @endif</p>
      @else
        <ul class="divide-y text-sm" style="border-color:var(--card-border)">
          @foreach ($alert->deliveries as $d)
            <li class="flex flex-wrap items-start justify-between gap-2 px-5 py-2.5">
              <div class="min-w-0">
                <div class="truncate" style="color:var(--text-primary)">{{ $d->recipient }}</div>
                <div class="text-[11px]" style="color:var(--text-muted)">{{ $d->group_name }} · {{ $d->attempts }} attempt(s){{ $d->last_attempt_at ? ' · last ' . $d->last_attempt_at->timezone($tz)->format('d M H:i') : '' }}{{ $d->next_attempt_at ? ' · retry ' . $d->next_attempt_at->timezone($tz)->format('H:i') : '' }}</div>
                @if ($d->last_error)<div class="text-[11px] text-red-600">{{ $d->last_error }}</div>@endif
              </div>
              <span class="inline-flex shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $deliveryStyle[$d->status] ?? '' }}">{{ MenuCostAlertDelivery::STATUSES[$d->status] ?? $d->status }}</span>
            </li>
          @endforeach
        </ul>
      @endif
    </div>

    {{-- Timeline --}}
    <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
      <div class="border-b px-5 py-3" style="border-color:var(--card-border)"><h2 class="text-sm font-semibold" style="color:var(--text-primary)">History</h2></div>
      <ul class="space-y-2.5 px-5 py-4 text-sm">
        @forelse ($timeline as $t)
          <li>
            <div style="color:var(--text-primary)">{{ \Illuminate\Support\Str::after($t->description, $alert->reference . ': ') }}</div>
            <div class="text-[11px]" style="color:var(--text-muted)">{{ $actors[$t->actor_staff_user_id] ?? 'System' }} · {{ $t->created_at->timezone($tz)->format('d M Y, H:i') }}</div>
          </li>
        @empty
          <li class="text-sm" style="color:var(--text-muted)">No entries.</li>
        @endforelse
      </ul>
    </div>
  </div>

  @if (count($history))
    <div class="{{ $card }} overflow-hidden" style="{{ $cardStyle }}">
      <div class="border-b px-5 py-3" style="border-color:var(--card-border)">
        <h2 class="text-sm font-semibold" style="color:var(--text-primary)">Cost history of {{ $alert->items->first()->item_name }}</h2>
        <p class="text-[11px]" style="color:var(--text-muted)">Verified recipe-cost snapshots (newest first). Incomplete calculations are listed but never compared.</p>
      </div>
      <div class="overflow-x-auto">
        <table class="min-w-full text-xs">
          <thead><tr class="border-b" style="background:var(--content-bg); border-color:var(--card-border); color:var(--text-muted)">
            <th class="px-4 py-2 text-left">Calculated</th><th class="px-3 py-2 text-left">Basis</th><th class="px-3 py-2 text-right">Price</th><th class="px-3 py-2 text-right">Cost</th><th class="px-3 py-2 text-right">Cost %</th><th class="px-3 py-2 text-right">Margin</th><th class="px-3 py-2 text-left">State</th>
          </tr></thead>
          <tbody>
            @foreach ($history as $h)
              <tr class="border-b last:border-b-0" style="border-color:var(--card-border)">
                <td class="px-4 py-2" style="color:var(--text-primary)">{{ $h->calculated_at->timezone($tz)->format('d M Y, H:i') }}</td>
                <td class="px-3 py-2" style="color:var(--text-secondary)">P{{ $h->price_level }} · {{ $h->cost_basis }}</td>
                <td class="px-3 py-2 text-right tabular-nums">{{ $num($h->price) }}</td>
                <td class="px-3 py-2 text-right tabular-nums">{{ $h->complete ? $num($h->cost, 2) : 'n/a' }}</td>
                <td class="px-3 py-2 text-right tabular-nums">{{ $h->complete ? $pct($h->cost_pct) : '—' }}</td>
                <td class="px-3 py-2 text-right tabular-nums">{{ $h->complete ? $num($h->margin) : '—' }}</td>
                <td class="px-3 py-2">{{ $h->complete ? (MenuCostAlert::SEVERITIES[$h->severity] ?? $h->severity) : 'Incomplete' }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
  @endif
</div>
@endsection
