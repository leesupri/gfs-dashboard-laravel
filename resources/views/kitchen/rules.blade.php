@extends('layouts.app')

@php
  $card = 'rounded-2xl border bg-white shadow-sm';
  $cardStyle = 'border-color:var(--card-border); box-shadow:var(--card-shadow)';
  $field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm outline-none transition focus:border-green-500 focus:ring-2 focus:ring-green-500/20';
  $fieldStyle = 'border-color:var(--card-border); color:var(--text-primary)';
@endphp

@section('content')
<div class="space-y-5">
  <x-kitchen.page-head title="Exception rules" icon="sliders" :back="route('kitchen.exceptions')" back-label="Exception Centre"
    subtitle="Items that are intentionally never prepared are skipped by the 'expected kitchen record not observed' check. Each rule is a supervisor decision, recorded with its reason." />

  <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
    <div class="space-y-5 lg:col-span-2">
      <x-kitchen.section title="No-preparation rules" :count="$rules->total()">
        @forelse ($rules as $r)
          <div class="flex flex-col gap-2 border-b py-2.5 first:pt-0 last:border-b-0 sm:flex-row sm:items-center sm:justify-between" style="border-color:var(--card-border)">
            <div>
              @php $include = ($r->effect ?? 'exclude') === 'include'; @endphp
              <div class="flex flex-wrap items-center gap-1.5 text-sm" style="color:var(--text-primary)">
                <span class="font-mono text-xs" style="color:var(--text-muted)">{{ ['item_id' => 'item id', 'category_id' => 'category id', 'description_prefix' => 'description starts with'][$r->match_type] ?? $r->match_type }}</span> {{ $r->match_type === 'category_id' ? \App\Models\Kitchen\CategorySnapshot::label((int) $r->match_value, $categoryNames) : $r->match_value }}
                @if ($include)<span class="rounded-full bg-sky-50 px-2 py-0.5 text-[11px] font-medium text-sky-700 ring-1 ring-inset ring-sky-200">override: kept expected</span>
                @elseif ($r->match_type === 'category_id')<span class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700 ring-1 ring-inset ring-amber-200">whole category excluded</span>@endif
              </div>
              <div class="text-[11px]" style="color:var(--text-muted)">{{ $r->reason }} · {{ $r->creator->name ?? '—' }} · {{ $r->created_at?->format('d M Y') }}{{ $r->active ? '' : ' · deactivated ' . $r->deactivated_at?->format('d M Y') }}</div>
            </div>
            @if ($r->active)
              <form method="POST" action="{{ route('kitchen.rules.deactivate', $r->id) }}">@csrf
                <button class="rounded-xl border bg-white px-3 py-1.5 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Deactivate</button></form>
            @else
              <span class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] text-gray-600">inactive</span>
            @endif
          </div>
        @empty
          <p class="text-sm" style="color:var(--text-muted)">No rules yet. Every routed item is expected at its Kitchen Display. No item is ever excluded automatically.</p>
        @endforelse
        @if ($rules->hasPages())<div class="mt-2">{{ $rules->links() }}</div>@endif
      </x-kitchen.section>

      <form method="POST" action="{{ route('kitchen.rules.store') }}" class="{{ $card }} grid grid-cols-1 gap-3 p-5 sm:grid-cols-3" style="{{ $cardStyle }}">@csrf
        <div>
          <label for="kr-type" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Match</label>
          <select id="kr-type" name="match_type" class="{{ $field }}" style="{{ $fieldStyle }}">
            <option value="item_id">Quinos item id</option><option value="description_prefix">Description starts with</option>
          </select>
        </div>
        <div>
          <label for="kr-value" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Value</label>
          <input id="kr-value" name="match_value" required maxlength="120" value="{{ old('match_value') }}" class="{{ $field }}" style="{{ $fieldStyle }}">
        </div>
        <div>
          <label for="kr-reason" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
          <input id="kr-reason" name="reason" required minlength="5" maxlength="255" value="{{ old('reason') }}" class="{{ $field }}" style="{{ $fieldStyle }}">
        </div>
        <div class="flex justify-end sm:col-span-3"><button class="rounded-xl bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Add rule</button></div>
      </form>

      @if ($categories)
        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
          <form method="GET" action="{{ route('kitchen.rules.preview') }}" class="{{ $card }} space-y-3 p-5" style="{{ $cardStyle }}">
            <div>
              <h2 class="text-sm font-semibold" style="color:var(--text-primary)">Exclude a whole category</h2>
              <p class="mt-0.5 text-[11px]" style="color:var(--text-muted)">You review every affected item before the rule is applied. Items added to the category later are excluded too.</p>
            </div>
            <div><label for="kc-cat" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Quinos category</label>
              @if ($categoryNames)
                <select id="kc-cat" name="category_id" required class="{{ $field }}" style="{{ $fieldStyle }}">
                  <option value="">Choose a category…</option>
                  @foreach ($categoryNames as $cid => $cname)<option value="{{ $cid }}">{{ \App\Models\Kitchen\CategorySnapshot::label($cid, $categoryNames) }}</option>@endforeach
                </select>
              @else
                <input id="kc-cat" name="category_id" required inputmode="numeric" pattern="\d+" class="{{ $field }} font-mono" style="{{ $fieldStyle }}" placeholder="Category id (names not collected yet)">
              @endif
            </div>
            <div><label for="kc-reason" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
              <input id="kc-reason" name="reason" required minlength="5" maxlength="255" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
            <div class="flex justify-end"><button class="rounded-xl border bg-white px-4 py-2 text-sm font-medium transition hover:bg-gray-50" style="border-color:var(--card-border); color:var(--text-primary)">Preview affected items</button></div>
          </form>

          <form method="POST" action="{{ route('kitchen.rules.store') }}" class="{{ $card }} space-y-3 p-5" style="{{ $cardStyle }}">@csrf
            <input type="hidden" name="match_type" value="item_id"><input type="hidden" name="effect" value="include">
            <div>
              <h2 class="text-sm font-semibold" style="color:var(--text-primary)">Keep one item expected (override)</h2>
              <p class="mt-0.5 text-[11px]" style="color:var(--text-muted)">The item stays expected at its Kitchen Display even though its category, or a description rule, excludes it.</p>
            </div>
            <div><label for="ko-item" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Quinos item id</label>
              <input id="ko-item" name="match_value" required inputmode="numeric" pattern="\d+" class="{{ $field }} font-mono" style="{{ $fieldStyle }}"></div>
            <div><label for="ko-reason" class="mb-1.5 block text-xs font-medium" style="color:var(--text-muted)">Reason</label>
              <input id="ko-reason" name="reason" required minlength="5" maxlength="255" class="{{ $field }}" style="{{ $fieldStyle }}"></div>
            <div class="flex justify-end"><button class="rounded-xl bg-green-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-green-700 active:scale-95">Add override</button></div>
          </form>
        </div>
      @endif
    </div>

    <x-kitchen.section title="Detection settings" hint="From config/kitchen.php. The configuration evidence settings can be changed on the Monitor settings page.">
      <dl class="space-y-2 text-sm">
        @foreach ($settings as $k => $v)
          <div><dt class="text-[11px]" style="color:var(--text-muted)">{{ $k }}</dt><dd style="color:var(--text-primary)">{{ $v }}</dd></div>
        @endforeach
      </dl>
    </x-kitchen.section>
  </div>
</div>
@endsection
