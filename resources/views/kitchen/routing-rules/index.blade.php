@extends('layouts.app')

@php
  use App\Services\Kitchen\Routing\RoutingDiagnostics as RD;
  use App\Models\Kitchen\RoutingRule;
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $btn = 'rounded-xl border bg-white px-3 py-1.5 text-sm font-medium transition hover:bg-gray-50';
  $btnStyle = 'border-color:var(--card-border); color:var(--text-primary)';
  $chip = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset';
  $actionChip = ['station' => 'bg-green-50 text-green-700 ring-green-200', 'add' => 'bg-green-50 text-green-700 ring-green-200', 'exclude' => 'bg-gray-100 text-gray-700 ring-gray-300',
      'follow_parent' => 'bg-sky-50 text-sky-700 ring-sky-200', 'instruction' => 'bg-sky-50 text-sky-700 ring-sky-200'];
  $hasDraft = $draft->isNotEmpty();
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Routing rules" icon="route"
    subtitle="Item and category rules on top of the station printer mapping. Portal configuration only: Quinos, its printers and its item routing are never changed." />

  @include('kitchen.routing._nav', ['active' => 'rules'])

  <p class="rounded-xl border bg-white px-4 py-2.5 text-xs" style="border-color:var(--card-border); color:var(--text-secondary)">
    The most specific rules win: an item rule over a category rule, a rule for one printer over a rule for any printer, and a rule for one order type over any order type.
    Every rule at the winning level applies, so one item can go to several stations; an exclusion together with a station rule is a conflict and the line is left unresolved for review. Without a rule, the printer's station assignment applies.
    A rule is used only when the kitchen record is linked to its sales line (that is how the item and its category are known); a record is never classified by its description.
    Rules apply to records sent after they are applied; work already created keeps its station.
  </p>

  <div class="grid grid-cols-1 gap-5 xl:grid-cols-3">
    <div class="space-y-5 xl:col-span-2">
      <x-kitchen.section title="Draft changes" :count="$draft->count()" hint="No effect until applied.">
        @forelse ($draft as $r)
          <div class="flex flex-col gap-2 border-b py-2.5 first:pt-0 last:border-b-0 sm:flex-row sm:items-start sm:justify-between" style="border-color:var(--card-border)">
            <div class="min-w-0">
              <span class="{{ $chip }} {{ $r->state === 'draft' ? 'bg-green-50 text-green-700 ring-green-200' : 'bg-red-50 text-red-700 ring-red-200' }}">{{ $r->state === 'draft' ? 'Add' : 'End' }}</span>
              <span class="ml-1 text-sm" style="color:var(--text-primary)">{{ $r->label() }}</span>
              <div class="text-[11px]" style="color:var(--text-muted)">#{{ $r->id }} · {{ $r->reason }} · {{ $r->creator->name ?? '—' }}</div>
            </div>
            @if ($canManage)
              <form method="POST" action="{{ route('kitchen.routing-rules.remove', $r->id) }}" class="flex shrink-0 items-center gap-2">@csrf
                <input type="hidden" name="version" value="{{ $r->version }}">
                <label for="rr-why-{{ $r->id }}" class="sr-only">Reason</label>
                <input id="rr-why-{{ $r->id }}" name="reason" required minlength="5" maxlength="500" placeholder="Reason" class="{{ $field }} w-36" style="{{ $fieldStyle }}">
                <button class="{{ $btn }}" style="{{ $btnStyle }}">{{ $r->state === 'draft' ? 'Discard' : 'Keep in force' }}</button>
              </form>
            @endif
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No draft changes.</p>
        @endforelse
        @if ($canManage && $hasDraft)
          <div class="mt-3 flex justify-end border-t pt-3" style="border-color:var(--card-border)">
            <a href="{{ route('kitchen.routing-rules.preview') }}" class="rounded-xl bg-green-600 px-4 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-green-700">Review and apply…</a>
          </div>
        @endif
      </x-kitchen.section>

      <x-kitchen.section title="Rules in force" :count="$inForce->count()">
        @forelse ($inForce as $r)
          <div class="flex flex-col gap-2 border-b py-2.5 first:pt-0 last:border-b-0 sm:flex-row sm:items-start sm:justify-between" style="border-color:var(--card-border)">
            <div class="min-w-0">
              <span class="{{ $chip }} {{ $actionChip[$r->action] ?? '' }}">{{ $actions[$r->action][0] ?? $r->action }}</span>
              <span class="ml-1 text-sm" style="color:var(--text-primary)">{{ $r->label() }}</span>
              <div class="text-[11px]" style="color:var(--text-muted)">#{{ $r->id }} · since {{ $r->valid_from?->format('d M Y H:i') }} · {{ $r->reason }}
                @if ($r->action === 'station' && $r->station?->status !== 'active')<span class="text-amber-700">· station not active: the printer mapping applies</span>@endif
                @if ($r->end_pending)<span class="text-red-700">· end drafted</span>@endif</div>
            </div>
            @if ($canManage && ! $r->end_pending)
              <form method="POST" action="{{ route('kitchen.routing-rules.remove', $r->id) }}" class="flex shrink-0 items-center gap-2">@csrf
                <input type="hidden" name="version" value="{{ $r->version }}">
                <label for="rr-end-{{ $r->id }}" class="sr-only">Reason</label>
                <input id="rr-end-{{ $r->id }}" name="reason" required minlength="5" maxlength="500" placeholder="Reason" class="{{ $field }} w-36" style="{{ $fieldStyle }}">
                <button class="{{ $btn }}" style="{{ $btnStyle }}">Draft end</button>
              </form>
            @endif
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No rule is in force. Kitchen records follow their printer's station assignment.</p>
        @endforelse
      </x-kitchen.section>

      @if ($canManage)
        <form method="POST" action="{{ route('kitchen.routing-rules.store') }}" class="{{ $card }} grid grid-cols-1 gap-3 p-5 sm:grid-cols-2" style="{{ $cardStyle }}">@csrf
          <div class="sm:col-span-2"><h2 class="text-sm font-semibold" style="color:var(--text-primary)">Add a rule to the draft</h2>
            <p class="text-[11px]" style="color:var(--text-muted)">Items, categories and printers as last observed in Quinos, chosen by their Quinos id.</p></div>
          <div><label for="rr-scope" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Applies to</label>
            <select id="rr-scope" name="scope" class="{{ $field }}" style="{{ $fieldStyle }}">
              <option value="category" @selected(old('scope', 'category') === 'category')>A category</option>
              <option value="item" @selected(old('scope') === 'item')>One item (overrides its category)</option>
            </select></div>
          <div><label for="rr-category" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Category (when a category)</label>
            <select id="rr-category" name="category" class="{{ $field }}" style="{{ $fieldStyle }}">
              <option value="">—</option>
              @foreach ($categories as $id => $name)<option value="{{ $id }}" @selected((string) old('category') === (string) $id)>#{{ $id }} {{ $name }}</option>@endforeach
            </select></div>
          <div><label for="rr-item" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Item id (when one item)</label>
            <input id="rr-item" name="item" type="number" min="1" value="{{ old('item') }}" inputmode="numeric" class="{{ $field }}" style="{{ $fieldStyle }}">
            <p class="mt-1 text-[11px]" style="color:var(--text-muted)">Find an id with the item search on this page.</p></div>
          <div><label for="rr-printer" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Printer</label>
            <select id="rr-printer" name="printer" class="{{ $field }}" style="{{ $fieldStyle }}">
              <option value="">Any printer of the line</option>
              @foreach ($printers as $id => $p)<option value="{{ $id }}" @selected((string) old('printer') === (string) $id)>#{{ $id }} {{ RD::visible($p->name) }} — {{ $p->kitchen_display ? 'Kitchen Display' : 'paper only' }}</option>@endforeach
            </select></div>
          <div><label for="rr-action" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Action</label>
            <select id="rr-action" name="action" class="{{ $field }}" style="{{ $fieldStyle }}">
              @foreach ($actions as $k => [$al, $ah])<option value="{{ $k }}" title="{{ $ah }}" @selected(old('action') === $k)>{{ $al }}</option>@endforeach
            </select></div>
          <div><label for="rr-station" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Station (when the action names one)</label>
            <select id="rr-station" name="station" class="{{ $field }}" style="{{ $fieldStyle }}">
              <option value="">—</option>
              @foreach ($stations as $s)<option value="{{ $s->id }}" @selected((string) old('station') === (string) $s->id)>{{ $s->name }} ({{ $s->code }}){{ $s->status === 'draft' ? ' — draft station' : '' }}</option>@endforeach
            </select></div>
          <div><label for="rr-resp" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Responsibility at the station</label>
            <select id="rr-resp" name="responsibility" class="{{ $field }}" style="{{ $fieldStyle }}" @disabled(! $extended)>
              @foreach ($responsibilities as $k => [$rl, $rh])<option value="{{ $k }}" title="{{ $rh }}" @selected(old('responsibility', 'preparation') === $k)>{{ $rl }}</option>@endforeach
            </select>
            @unless ($extended)<p class="mt-1 text-[11px]" style="color:var(--text-muted)">Information only needs the routing responsibility migration (2027_01_02_000001); until then every rule is preparation.</p>@endunless</div>
          <div><label for="rr-type" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Order type (optional)</label>
            <input id="rr-type" name="order_type" maxlength="40" list="rr-types" value="{{ old('order_type') }}" placeholder="Any order type" class="{{ $field }}" style="{{ $fieldStyle }}" @disabled(! $extended)>
            <datalist id="rr-types">@foreach ($orderTypes as $ot)<option value="{{ $ot }}">@endforeach</datalist>
            <p class="mt-1 text-[11px]" style="color:var(--text-muted)">As recorded on the Quinos kitchen order. Lines without a recorded order type never match it.</p></div>
          <div class="sm:col-span-2"><label for="rr-reason" class="mb-1 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
            <input id="rr-reason" name="reason" required minlength="5" maxlength="500" value="{{ old('reason') }}" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
          <dl class="grid grid-cols-1 gap-1 text-[11px] sm:col-span-2 sm:grid-cols-2" style="color:var(--text-muted)">
            @foreach ($actions as $k => [$al, $ah])<div><dt class="inline font-medium">{{ $al }}:</dt> <dd class="inline">{{ $ah }}</dd></div>@endforeach
            @foreach ($responsibilities as $k => [$rl, $rh])<div><dt class="inline font-medium">{{ $rl }}:</dt> <dd class="inline">{{ $rh }}</dd></div>@endforeach
            <div class="sm:col-span-2"><dt class="inline font-medium">Priority:</dt> <dd class="inline">an item rule over a category rule, then one printer over any printer, then one order type over any. Every rule at the winning priority applies; an exclusion together with a station rule is a conflict and leaves the line unresolved.</dd></div>
          </dl>
          <div class="flex justify-end sm:col-span-2"><button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Add to draft</button></div>
        </form>
      @endif

      <x-kitchen.section title="Rule history" :count="$past->count()" hint="Ended rules stay in force for the kitchen records sent while they applied.">
        @forelse ($past as $r)
          <div class="border-b py-2 text-sm first:pt-0 last:border-b-0" style="border-color:var(--card-border)">
            <span style="color:var(--text-primary)">{{ $r->label() }}</span>
            <span class="text-[11px]" style="color:var(--text-muted)">#{{ $r->id }} ·
              {{ $r->state === 'discarded' ? 'draft discarded, never in force' : $r->valid_from?->format('d M Y H:i') . ' – ' . $r->valid_to?->format('d M Y H:i') }}</span>
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No earlier rules.</p>
        @endforelse
      </x-kitchen.section>
    </div>

    <div class="space-y-5">
      <x-kitchen.section title="Find an item id">
        <form method="GET" action="{{ route('kitchen.routing-rules') }}" class="flex gap-2">
          <label for="rr-q" class="sr-only">Item name or id</label>
          <input id="rr-q" name="item_q" value="{{ $itemQuery }}" minlength="2" maxlength="80" placeholder="Name or id" class="{{ $field }}" style="{{ $fieldStyle }}">
          <button class="{{ $btn }}" style="{{ $btnStyle }}">Search</button>
        </form>
        @if ($itemQuery !== '')
          <ul class="mt-2 space-y-1 text-sm">
            @forelse ($found as $i)
              <li><span class="font-mono" style="color:var(--text-primary)">#{{ $i->quinos_item_id }}</span> <span style="color:var(--text-primary)">{{ $i->name }}</span>
                <span class="text-[11px]" style="color:var(--text-muted)">{{ $i->category_id ? 'category #' . $i->category_id . (isset($categories[$i->category_id]) ? ' ' . $categories[$i->category_id] : '') : 'no category' }}{{ $i->is_modifier ? ' · modifier' : '' }}</span></li>
            @empty
              <li class="text-[11px]" style="color:var(--text-muted)">No current item matches.</li>
            @endforelse
          </ul>
        @endif
      </x-kitchen.section>

      <x-kitchen.section title="Legacy printers" :count="count($legacy)" hint="Classified on the printer page. Their historical records are kept as they were.">
        @forelse ($legacy as $id => $p)
          <div class="py-1 text-sm"><a href="{{ route('kitchen.printers.show', $id) }}" class="font-mono hover:underline" style="color:var(--text-primary)">{{ RD::visible($p->name) }}</a>
            <span class="text-[11px]" style="color:var(--text-muted)">#{{ $id }} · legacy route, creates no station work</span></div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No printer is classified legacy.</p>
        @endforelse
      </x-kitchen.section>

      <x-kitchen.section title="Rule audit" :count="$events->total()" hint="Append-only.">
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
