{{-- One report table cell. $v is the value, $format the column format. Null is never shown as zero: a number that is
     null reads "Not available"; a text that is null reads "—" (not recorded). --}}
@php
  $dur = function ($s) {
      $s = (int) round($s);
      if ($s < 60) { return $s . ' s'; }
      if ($s < 3600) { return intdiv($s, 60) . ' min ' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT) . ' s'; }
      return intdiv($s, 3600) . ' h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . ' min';
  };
  $tones = ['ok' => 'bg-green-50 text-green-800 ring-green-200', 'warn' => 'bg-amber-50 text-amber-800 ring-amber-200', 'bad' => 'bg-red-50 text-red-700 ring-red-200',
    'idle' => 'bg-gray-100 text-gray-600 ring-gray-200'];
  $na = '<span class="text-[11px] italic" style="color:var(--text-muted)">Not available</span>';
  $isArr = is_array($v);
@endphp
@switch($format)
  @case('int')
    {!! $v === null ? $na : e(number_format((int) $v)) !!}
    @break
  @case('id')
    {{-- an identifier (bill, invoice): plain digits, never grouped like a count --}}
    {!! $v === null ? '<span style="color:var(--text-muted)">—</span>' : e((string) $v) !!}
    @break
  @case('qty')
    {!! $v === null ? $na : e(\App\Services\Kitchen\Monitor\Quantity::show($v)) !!}
    @break
  @case('pct')
    {!! $v === null ? $na : e(rtrim(rtrim(number_format($v * 100, 1), '0'), '.') . '%') !!}
    @break
  @case('dur')
    {!! $v === null ? $na : e($dur($v)) !!}
    @break
  @case('badge')
    @if ($v === null)<span style="color:var(--text-muted)">—</span>
    @else<span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 {{ $tones[$v['tone'] ?? 'idle'] ?? $tones['idle'] }}">{{ $v['text'] }}</span>@endif
    @break
  @case('links')
    <span class="flex flex-wrap justify-end gap-x-2 gap-y-1 whitespace-nowrap">
      @foreach ($v ?? [] as $l)<a href="{{ $l['url'] }}" class="text-[11px] font-medium text-green-700 hover:underline">{{ $l['text'] }}</a>@endforeach
    </span>
    @break
  @case('reasons')
    @if (($v ?? []) === [])<span style="color:var(--text-muted)">—</span>
    @else<span class="text-[11px]">{{ collect($v)->map(fn ($n, $k) => str_replace('_', ' ', $k) . ' ' . $n)->implode(', ') }}</span>@endif
    @break
  @default
    {{-- text, or a cell {text, url?, tone?} --}}
    @if ($v === null || $v === '')<span style="color:var(--text-muted)" title="Not recorded">—</span>
    @elseif ($isArr && ! empty($v['url']))<a href="{{ $v['url'] }}" class="font-medium text-green-700 hover:underline">{{ $v['text'] }}</a>
    @elseif ($isArr)<span class="{{ ($v['tone'] ?? null) === 'bad' ? 'font-medium text-red-700' : (($v['tone'] ?? null) === 'warn' ? 'text-amber-800' : (($v['tone'] ?? null) === 'idle' ? 'italic' : '')) }}" @if (($v['tone'] ?? null) === 'idle') style="color:var(--text-muted)" @endif>{{ $v['text'] }}</span>
    @else{{ $v }}@endif
@endswitch
