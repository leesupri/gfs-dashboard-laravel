@extends('layouts.app')

@php
  use App\Services\Kitchen\Routing\RoutingDiagnostics as RD;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $btn = 'rounded-xl border bg-white px-3 py-1.5 text-sm font-medium transition hover:bg-gray-50';
  $btnStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $statusStyle = ['active' => 'bg-green-50 text-green-700 ring-green-200', 'draft' => 'bg-amber-50 text-amber-700 ring-amber-200', 'inactive' => 'bg-gray-100 text-gray-600 ring-gray-300'];
  $draft = $rows->filter(fn ($r) => $r->state === 'draft' || ($r->state === 'applied' && $r->end_pending));
  $inForce = $rows->filter(fn ($r) => $r->state === 'applied');
  $past = $rows->filter(fn ($r) => in_array($r->state, ['ended', 'discarded'], true));
  $pLabel = function ($r) use ($printers) {
      $cur = $printers[(int) $r->quinos_printer_id] ?? null;
      return ['name' => RD::visible($r->quinos_printer_name), 'renamed' => $cur && $cur->name !== $r->quinos_printer_name ? RD::visible($cur->name) : null,
          'kds' => $cur?->kitchen_display, 'active' => $cur?->active, 'gone' => $cur === null || $cur->observed_to !== null];
  };
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head :title="$station->name" icon="layers" :back="route('kitchen.stations')" back-label="Stations"
    :subtitle="$station->code . ' · ' . ($kinds[$station->kind] ?? $station->kind) . ($station->published_at ? ' · published ' . $station->published_at->format('d M Y H:i') : ' · not published yet')">
    <span class="{{ $chip }} {{ $statusStyle[$station->status] ?? '' }}">{{ \App\Models\Kitchen\Station::STATUSES[$station->status] ?? $station->status }}</span>
  </x-kitchen.page-head>

  <p class="rounded-xl border bg-white px-4 py-2.5 text-xs" style="border-color:var(--card-border); color:var(--text-secondary)">
    Portal configuration only. Applying a draft changes which station kitchen records belong to in this dashboard, from that moment on. It does not change Quinos, its printers, item routing or any existing exception.
  </p>

  <div class="grid grid-cols-1 gap-5 xl:grid-cols-3">
    <div class="space-y-5 xl:col-span-2">
      <x-kitchen.section title="Draft changes" :count="$draft->count()" hint="No effect until applied.">
        @forelse ($draft as $r)
          @php $l = $pLabel($r); @endphp
          <div class="flex flex-col gap-2 border-b py-2.5 first:pt-0 last:border-b-0 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
            <div>
              <span class="{{ $chip }} {{ $r->state === 'draft' ? 'bg-green-50 text-green-700 ring-green-200' : 'bg-red-50 text-red-700 ring-red-200' }}">{{ $r->state === 'draft' ? 'Add' : 'Remove' }}</span>
              <span class="ml-1 font-mono text-sm" style="color:var(--text-primary)">{{ $l['name'] }}</span>
              <span class="text-[11px]" style="color:var(--text-muted)">#{{ $r->quinos_printer_id }} · {{ $roles[$r->role][0] ?? $r->role }}{{ $l['kds'] ? ' · Kitchen Display' : ' · paper only' }}{{ $l['active'] === false ? ' · inactive' : '' }}</span>
              @if ($r->note)<div class="text-[11px]" style="color:var(--text-muted)">{{ $r->note }}</div>@endif
            </div>
            @if ($canManage && $r->state === 'draft')
              <form method="POST" action="{{ route('kitchen.stations.printers.remove', [$station->id, $r->id]) }}">@csrf<input type="hidden" name="version" value="{{ $station->version }}">
                <button class="{{ $btn }}" style="{{ $btnStyle }}">Discard</button></form>
            @endif
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No draft changes.</p>
        @endforelse
        @if ($canManage && ($hasDraft || $station->status === 'draft'))
          <div class="mt-3 flex flex-wrap justify-end gap-2 border-t pt-3" style="border-color:var(--card-border)">
            @if ($hasDraft)
              <form method="POST" action="{{ route('kitchen.stations.discard', $station->id) }}">@csrf<input type="hidden" name="version" value="{{ $station->version }}">
                <button class="{{ $btn }}" style="{{ $btnStyle }}">Discard draft</button></form>
            @endif
            @if ($station->status !== 'inactive')
              <a href="{{ route('kitchen.stations.preview', $station->id) }}" class="rounded-xl bg-green-600 px-4 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-green-700">Review and apply…</a>
            @endif
          </div>
        @endif
      </x-kitchen.section>

      <x-kitchen.section title="Printers in force" :count="$inForce->count()">
        @forelse ($inForce as $r)
          @php $l = $pLabel($r); @endphp
          <div class="flex flex-col gap-2 border-b py-2.5 first:pt-0 last:border-b-0 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
            <div>
              <a href="{{ route('kitchen.printers.show', $r->quinos_printer_id) }}" class="font-mono text-sm hover:underline" style="color:var(--text-primary)">{{ $l['name'] }}</a>
              <span class="text-[11px]" style="color:var(--text-muted)">#{{ $r->quinos_printer_id }} · {{ $roles[$r->role][0] ?? $r->role }} · since {{ $r->valid_from?->format('d M Y H:i') }}</span>
              <div class="flex flex-wrap gap-1 text-[11px]">
                @if ($l['renamed'])<span class="text-amber-700">Renamed in Quinos: now "{{ $l['renamed'] }}"</span>@endif
                @if ($l['gone'])<span class="text-red-700">No longer in the Quinos configuration</span>@endif
                @if ($l['active'] === false)<span class="text-amber-700">Inactive in Quinos{{ $l['kds'] ? ' (still receives kitchen records)' : '' }}</span>@endif
                @if ($r->role === 'prepare' && $l['kds'] === false)<span class="text-amber-700">Not a Kitchen Display printer: produces no kitchen records</span>@endif
                @if ($r->end_pending)<span class="text-red-700">Removal drafted</span>@endif
              </div>
            </div>
            @if ($canManage && ! $r->end_pending)
              <form method="POST" action="{{ route('kitchen.stations.printers.remove', [$station->id, $r->id]) }}">@csrf<input type="hidden" name="version" value="{{ $station->version }}">
                <button class="{{ $btn }}" style="{{ $btnStyle }}">Draft removal</button></form>
            @endif
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No printer is assigned in force. Kitchen records are not attributed to this station.</p>
        @endforelse
      </x-kitchen.section>

      @if ($canManage && $station->status !== 'inactive')
        <form method="POST" action="{{ route('kitchen.stations.printers.store', $station->id) }}" class="{{ $card }} grid grid-cols-1 gap-3 p-5 sm:grid-cols-2 lg:grid-cols-4" style="{{ $cardStyle }}">@csrf
          <input type="hidden" name="version" value="{{ $station->version }}">
          <div class="sm:col-span-2 lg:col-span-4"><h2 class="text-sm font-semibold" style="color:var(--text-primary)">Add a printer to the draft</h2>
            <p class="text-[11px]" style="color:var(--text-muted)">Printers as last observed in Quinos. Several printers can feed one station.</p></div>
          <div class="sm:col-span-2"><label for="sp-printer" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Printer</label>
            <select id="sp-printer" name="printer" required class="{{ $field }}" style="{{ $fieldStyle }}">
              @foreach ($present as $id => $p)<option value="{{ $id }}">#{{ $id }} {{ RD::visible($p->name) }} — {{ $p->kitchen_display ? 'Kitchen Display' : 'paper only' }}{{ $p->active ? '' : ', inactive' }}</option>@endforeach
            </select></div>
          <div><label for="sp-role" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Role</label>
            <select id="sp-role" name="role" class="{{ $field }}" style="{{ $fieldStyle }}">@foreach ($roles as $k => [$rl, $rh])<option value="{{ $k }}" title="{{ $rh }}">{{ $rl }}</option>@endforeach</select></div>
          <div><label for="sp-note" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Note</label>
            <input id="sp-note" name="note" maxlength="255" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
          <dl class="grid grid-cols-1 gap-1 text-[11px] sm:col-span-2 sm:grid-cols-2 lg:col-span-3" style="color:var(--text-muted)">
            @foreach ($roles as $k => [$rl, $rh])<div><dt class="inline font-medium">{{ $rl }}:</dt> <dd class="inline">{{ $rh }}</dd></div>@endforeach
          </dl>
          <div class="flex items-end justify-end"><button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Add to draft</button></div>
        </form>
      @endif

      <x-kitchen.section title="Assignment history" :count="$past->count()" hint="Ended assignments stay in force for the kitchen records sent while they applied.">
        @forelse ($past as $r)
          <div class="border-b py-2 text-sm first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
            <span class="font-mono" style="color:var(--text-primary)">{{ RD::visible($r->quinos_printer_name) }}</span>
            <span class="text-[11px]" style="color:var(--text-muted)">#{{ $r->quinos_printer_id }} · {{ $roles[$r->role][0] ?? $r->role }} ·
              {{ $r->state === 'discarded' ? 'draft discarded, never in force' : $r->valid_from?->format('d M Y H:i') . ' – ' . $r->valid_to?->format('d M Y H:i') }}</span>
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No earlier assignments.</p>
        @endforelse
      </x-kitchen.section>
    </div>

    <div class="space-y-5">
      @if ($canManage)
        <form method="POST" action="{{ route('kitchen.stations.update', $station->id) }}" class="{{ $card }} space-y-3 p-5" style="{{ $cardStyle }}">@csrf
          <input type="hidden" name="version" value="{{ $station->version }}">
          <h2 class="text-sm font-semibold" style="color:var(--text-primary)">Details</h2>
          <div><label for="es-code" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Code</label>
            <input id="es-code" name="code" required maxlength="40" value="{{ old('code', $station->code) }}" @readonly($station->published_at !== null) class="{{ $field }} font-mono" style="{{ $fieldStyle }}">
            @if ($station->published_at)<p class="mt-1 text-[11px]" style="color:var(--text-muted)">Fixed: the station is published.</p>@endif</div>
          <div><label for="es-name" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Name</label>
            <input id="es-name" name="name" required minlength="2" maxlength="120" value="{{ old('name', $station->name) }}" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
          <div><label for="es-desc" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Description</label>
            <textarea id="es-desc" name="description" rows="3" maxlength="500" class="{{ $field }}" style="{{ $fieldStyle }}">{{ old('description', $station->description) }}</textarea></div>
          <div class="grid grid-cols-2 gap-3">
            <div><label for="es-kind" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Kind</label>
              <select id="es-kind" name="kind" class="{{ $field }}" style="{{ $fieldStyle }}">@foreach ($kinds as $k => $kl)<option value="{{ $k }}" @selected($station->kind === $k)>{{ $kl }}</option>@endforeach</select></div>
            <div><label for="es-sort" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Sort order</label>
              <input id="es-sort" name="sort_order" type="number" min="0" max="9999" value="{{ old('sort_order', $station->sort_order) }}" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
          </div>
          <div class="flex justify-end"><button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Save details</button></div>
        </form>

        @if ($station->status !== 'draft')
          <form method="POST" action="{{ route('kitchen.stations.status', $station->id) }}" class="{{ $card }} space-y-3 p-5" style="{{ $cardStyle }}">@csrf
            <input type="hidden" name="version" value="{{ $station->version }}">
            <input type="hidden" name="status" value="{{ $station->status === 'active' ? 'inactive' : 'active' }}">
            <h2 class="text-sm font-semibold" style="color:var(--text-primary)">{{ $station->status === 'active' ? 'Deactivate' : 'Reactivate' }}</h2>
            <p class="text-[11px]" style="color:var(--text-muted)">{{ $station->status === 'active' ? 'Ends every assignment in force now and discards the draft. Earlier kitchen records keep their station.' : 'Reactivates the station without printers; assign them again in a draft.' }}</p>
            <div><label for="ss-reason" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
              <input id="ss-reason" name="reason" required minlength="5" maxlength="255" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
            <div class="flex justify-end"><button class="{{ $btn }}" style="{{ $btnStyle }}">{{ $station->status === 'active' ? 'Deactivate station' : 'Reactivate station' }}</button></div>
          </form>
        @endif
      @else
        <x-kitchen.section title="Details">
          <p class="text-sm" style="color:var(--text-secondary)">{{ $station->description ?: 'No description.' }}</p>
          <p class="mt-2 text-[11px]" style="color:var(--text-muted)">Created by {{ $station->creator->name ?? '—' }} · {{ $station->created_at?->format('d M Y') }}</p>
        </x-kitchen.section>
      @endif

      <x-kitchen.section title="Configuration audit" :count="$events->total()" hint="Append-only.">
        @forelse ($events as $e)
          <div class="border-b py-2 first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
            <div class="text-sm" style="color:var(--text-primary)">{{ $e->summary }}</div>
            <div class="text-[11px]" style="color:var(--text-muted)">{{ str_replace('_', ' ', $e->event) }} · {{ $e->actor->name ?? 'system' }} · {{ $e->created_at?->format('d M Y H:i:s') }}</div>
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No changes recorded.</p>
        @endforelse
        @if ($events->hasPages())<div class="mt-2">{{ $events->links() }}</div>@endif
      </x-kitchen.section>
    </div>
  </div>
</div>
@endsection
