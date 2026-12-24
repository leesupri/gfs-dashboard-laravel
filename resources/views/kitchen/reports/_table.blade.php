{{-- One report table. The main table ($t['main']) is sorted and paged on the server; the others sort in place
     (kitchenReportTable). Every cell carries its sort value; an unavailable value sorts last. --}}
@php
  $main = ! empty($t['main']);
  $sortOf = function ($v) {
      if (is_array($v)) { $v = array_key_exists('sort', $v) ? $v['sort'] : ($v['text'] ?? null); }
      return is_bool($v) ? (int) $v : (is_scalar($v) ? (string) $v : '');
  };
  $numeric = ['int', 'qty', 'pct', 'dur', 'id'];
  $sortUrl = fn ($key) => route('kitchen.reports.show', [$report] + $req->toQuery(false, ['sort' => $key,
      'dir' => ($t['sort'] ?? null) === $key && ($t['dir'] ?? 'desc') === 'desc' ? 'asc' : 'desc', 'page' => null]));
  $pageUrl = fn ($p) => route('kitchen.reports.show', [$report] + $req->toQuery(true, ['page' => $p > 1 ? $p : null]));
@endphp
<x-kitchen.section :title="$t['title']" :id="'table-' . $t['id']" :count="$main ? number_format($t['total']) : (count($t['rows']) ?: null)" :hint="$t['hint'] ?? null" data-report-table="{{ $t['id'] }}">
  @if ($t['rows'] === [])
    <div class="flex items-center gap-2 py-3 text-xs" style="color:var(--text-muted)" data-empty>
      <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M20 13V7a2 2 0 00-2-2H6a2 2 0 00-2 2v6m16 0v4a2 2 0 01-2 2H6a2 2 0 01-2-2v-4m16 0h-3.6a1 1 0 00-.9.55l-.6 1.2a1 1 0 01-.9.55h-4a1 1 0 01-.9-.55l-.6-1.2a1 1 0 00-.9-.55H4"/></svg>
      {{ $t['empty'] ?? 'Nothing to show for this selection.' }}
    </div>
  @else
    <div class="relative -mx-4 overflow-x-auto px-4 sm:-mx-5 sm:px-5" @unless ($main) x-data="kitchenReportTable" @endunless tabindex="0" role="region" aria-label="{{ $t['title'] }}">
      <table class="w-full min-w-max text-left text-xs" style="color:var(--text-secondary)">
        <thead>
          <tr style="color:var(--text-muted)">
            @foreach ($t['columns'] as $i => $c)
              @php
                $right = in_array($c['format'], $numeric, true) || $c['format'] === 'links';
                $sortable = ($c['sort'] ?? true) && $c['format'] !== 'links';
                $active = $main && ($t['sort'] ?? null) === $c['key'];
              @endphp
              <th scope="col" class="whitespace-nowrap py-1.5 pr-3 font-medium {{ $right ? 'text-right' : '' }}"
                @if ($main && $sortable) aria-sort="{{ $active ? ($t['dir'] === 'asc' ? 'ascending' : 'descending') : 'none' }}" @elseif (! $main && $sortable) :aria-sort="ariaSort({{ $i }})" @endif>
                @if ($main && $sortable)
                  <a href="{{ $sortUrl($c['key']) }}#table-{{ $t['id'] }}" @click="loading = true" class="inline-flex items-center gap-1 hover:underline {{ $active ? 'font-semibold' : '' }}" style="{{ $active ? 'color:var(--text-primary)' : '' }}">
                    {{ $c['label'] }}@if ($active)<span aria-hidden="true">{{ $t['dir'] === 'asc' ? '▲' : '▼' }}</span>@endif
                  </a>
                @elseif ($sortable)
                  <button type="button" @click="sort({{ $i }})" class="inline-flex items-center gap-1 hover:underline">
                    {{ $c['label'] }}<span aria-hidden="true" x-text="col === {{ $i }} ? (dir === 1 ? '▲' : '▼') : ''"></span>
                  </button>
                @else
                  @if ($c['label'] === '' || $c['label'] === null)<span class="sr-only">Links</span>@else{{ $c['label'] }}@endif
                @endif
              </th>
            @endforeach
          </tr>
        </thead>
        <tbody>
          @foreach ($t['rows'] as $row)
            <tr class="border-t align-top" style="border-color:var(--card-border)">
              @foreach ($t['columns'] as $c)
                @php $v = $row[$c['key']] ?? null; @endphp
                <td class="py-1.5 pr-3 {{ in_array($c['format'], $numeric, true) ? 'text-right tabular-nums whitespace-nowrap' : ($c['format'] === 'links' ? 'text-right' : '') }} {{ $c['format'] === 'text' || $c['format'] === 'cell' ? 'max-w-[28rem] break-words' : '' }}"
                  data-sort="{{ $sortOf($v) }}">@include('kitchen.reports._cell', ['v' => $v, 'format' => $c['format']])</td>
              @endforeach
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
  @if ($main && ($t['pages'] ?? 1) > 1)
    <nav class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t pt-3 text-xs" style="border-color:var(--card-border); color:var(--text-muted)" aria-label="{{ $t['title'] }} pages">
      <span class="tabular-nums">Rows {{ number_format(($t['page'] - 1) * $t['per_page'] + 1) }}–{{ number_format(min($t['total'], $t['page'] * $t['per_page'])) }} of {{ number_format($t['total']) }}</span>
      <span class="flex items-center gap-1.5">
        @if ($t['page'] > 1)
          <a href="{{ $pageUrl(1) }}#table-{{ $t['id'] }}" @click="loading = true" class="rounded-lg border border-gray-200 bg-white px-2.5 py-1 hover:bg-gray-50" style="color:var(--text-secondary)" aria-label="First page">«</a>
          <a href="{{ $pageUrl($t['page'] - 1) }}#table-{{ $t['id'] }}" @click="loading = true" class="rounded-lg border border-gray-200 bg-white px-2.5 py-1 hover:bg-gray-50" style="color:var(--text-secondary)" rel="prev">Previous</a>
        @endif
        <span class="px-1 tabular-nums" aria-current="page">Page {{ $t['page'] }} of {{ $t['pages'] }}</span>
        @if ($t['page'] < $t['pages'])
          <a href="{{ $pageUrl($t['page'] + 1) }}#table-{{ $t['id'] }}" @click="loading = true" class="rounded-lg border border-gray-200 bg-white px-2.5 py-1 hover:bg-gray-50" style="color:var(--text-secondary)" rel="next">Next</a>
          <a href="{{ $pageUrl($t['pages']) }}#table-{{ $t['id'] }}" @click="loading = true" class="rounded-lg border border-gray-200 bg-white px-2.5 py-1 hover:bg-gray-50" style="color:var(--text-secondary)" aria-label="Last page">»</a>
        @endif
      </span>
    </nav>
  @endif
</x-kitchen.section>
