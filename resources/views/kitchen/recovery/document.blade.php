@php
  use App\Services\Kitchen\Monitor\Quantity as Q;
  // Recovery ticket (phase5-implementation.md, 8). Standalone thermal page; the existing receipt layout
  // (layouts/thermal.blade.php) is not used or changed. Renders the frozen authorised document, or a marked
  // PREVIEW of the current evidence. No script sends anything to a printer: when physical printing is
  // enabled for supervised use, a person opens the browser print dialog with the button; otherwise there
  // is no print button at all.
  $mm = (int) $width;
  $bodyMm = $mm === 58 ? 50 : 72;
  $font = $mm === 58 ? '10px' : '11.5px';
  $count = count($pages);
  $send = $doc['send'] ?? [];
  $ref = $doc['reference'] ?? 'PREVIEW';
  $tm = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m H:i:s') : '—';
  $statusText = ['pending' => 'not acknowledged', 'acknowledged' => 'acknowledged, not started', 'preparing' => 'in preparation', 'ready' => 'marked ready'];
@endphp
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>{{ $preview ? 'Preview' : $ref }} · recovery ticket {{ $mm }} mm</title>
  <style>
    @page { size: {{ $mm }}mm auto; margin: 3mm 3mm; }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: 'Courier New', Courier, monospace; font-size: {{ $font }}; line-height: 1.35; color: #000; background: #fff; width: {{ $bodyMm }}mm; margin: 0 auto; }
    .page { padding: 1mm 0 2mm; break-after: page; page-break-after: always; position: relative; }
    .page:last-child { break-after: auto; page-break-after: auto; }
    .dup { border: 2px solid #000; text-align: center; font-weight: 700; padding: 1mm 0.5mm; margin-bottom: 1.5mm; }
    .dup .big { font-size: 1.35em; letter-spacing: 0.04em; }
    .ref { font-weight: 700; font-size: 1.15em; text-align: center; }
    .muted { font-size: 0.9em; }
    .rule { border-top: 1px dashed #000; margin: 1.5mm 0; }
    .kv { display: flex; justify-content: space-between; gap: 2mm; }
    .kv span:last-child { text-align: right; }
    .item { margin: 1.2mm 0; break-inside: avoid; page-break-inside: avoid; }
    .item .name { font-weight: 700; font-size: 1.15em; overflow-wrap: anywhere; }
    .sub { padding-left: 4mm; overflow-wrap: anywhere; }
    .warn { font-weight: 700; }
    .foot { margin-top: 2mm; border-top: 2px solid #000; padding-top: 1mm; text-align: center; font-weight: 700; font-size: 0.9em; }
    .watermark { border: 2px dashed #000; padding: 1mm; text-align: center; font-weight: 700; margin-bottom: 1.5mm; }
    @media screen {
      html { background: #e5e7eb; min-height: 100vh; padding: 64px 0 32px; }
      body { width: {{ $mm }}mm; padding: 4mm {{ $mm === 58 ? 4 : 4 }}mm; background: #fff; border: 1px solid #ccc; box-shadow: 0 4px 24px rgba(0,0,0,.15); border-radius: 4px; }
      .page + .page { border-top: 3px double #999; margin-top: 4mm; padding-top: 4mm; }
      .page::before { content: 'page ' attr(data-page); position: absolute; right: -2mm; top: -3mm; font: 10px ui-sans-serif, system-ui, sans-serif; color: #6b7280; }
      .page + .page::before { top: 0; }
      /* Phase 6E.4: 44 px preview controls; the chosen width is forest with a heavier edge and weight, not colour alone. */
      .toolbar { position: fixed; top: 0; left: 0; right: 0; min-height: 60px; background: #1F2A1F; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 8px 16px; z-index: 10; font: 13px ui-sans-serif, system-ui, sans-serif; color: rgba(255,255,255,.85); }
      .toolbar a, .toolbar button { display: inline-flex; align-items: center; min-height: 44px; color: #fff; background: rgba(255,255,255,.1); border: 1px solid rgba(255,255,255,.3); border-radius: 10px; padding: 0 14px; text-decoration: none; font: inherit; font-size: 14px; cursor: pointer; }
      .toolbar a[aria-current] { background: #30553A; border: 2px solid #A8C38E; font-weight: 700; }
      .toolbar a:focus-visible, .toolbar button:focus-visible { outline: 3px solid #A8C38E; outline-offset: 2px; }
      .toolbar .note { margin-right: auto; max-width: 52ch; }
    }
    @media print { .toolbar { display: none !important; } }
  </style>
</head>
<body>
  <div class="toolbar" role="region" aria-label="Recovery document controls">
    <span class="note">
      @if ($preview) PREVIEW of the current evidence — not authorised, not for printing.
      @elseif ($printable) Supervised printing: open the print dialog yourself. Completing it is not evidence that paper came out.
      @else Physical printing is disabled: this document is rendered only (simulated handoff). @endif
    </span>
    @foreach ([58, 80] as $w)
      <a href="{{ request()->fullUrlWithQuery(['width' => $w]) }}" @if ($w === $mm) aria-current="true" @endif>{{ $w }} mm</a>
    @endforeach
    @if ($printable)<button type="button" onclick="window.print()">Open print dialog</button>@endif
  </div>

  @foreach ($pages as $p => $items)
    <section class="page" data-page="{{ $p + 1 }} of {{ $count }}" aria-label="Page {{ $p + 1 }} of {{ $count }}">
      @if ($preview)<div class="watermark">PREVIEW · NOT AUTHORISED<br>DO NOT USE</div>@endif
      <div class="dup"><div class="big">REPRINT / DUPLICATE</div><div>NOT A NEW ORDER</div></div>
      <div class="ref">{{ $ref }}</div>
      <div class="muted" style="text-align:center">Recovery copy{{ ! empty($doc['copy_number']) ? ' #' . $doc['copy_number'] : '' }}{{ ! empty($doc['is_repeat']) ? ' · REPEAT' : '' }} · page {{ $p + 1 }}/{{ $count }}</div>
      <div class="rule"></div>
      <div class="kv"><span>Station</span><span><strong>{{ $doc['station']['code'] ?? '—' }}</strong></span></div>
      <div class="kv"><span>Table</span><span><strong>{{ $send['table_at_send'] ?? '—' }}</strong>@if (! empty($send['table_now']) && $send['table_now'] !== ($send['table_at_send'] ?? null)) → {{ $send['table_now'] }}@endif</span></div>
      @if ($p === 0)
        <div class="kv"><span>Order no.</span><span>{{ $send['order_no'] ?? '—' }}</span></div>
        <div class="kv"><span>Bill</span><span>{{ $send['bill_at_send'] ?? '—' }}@if (! empty($send['bill_now'])) → {{ $send['bill_now'] }}@endif</span></div>
        @if (! empty($send['invoice']))<div class="kv"><span>Invoice</span><span>{{ $send['invoice'] }}</span></div>@endif
        <div class="kv"><span>Original send</span><span>KO {{ $send['quinos_kitchen_order_id'] ?? '—' }}@if (! empty($send['send_seq'])) · {{ $send['send_seq'] }}/{{ $send['send_count'] }}@endif</span></div>
        <div class="kv"><span>Sent (POS clock)</span><span>{{ $tm($send['sent_at'] ?? null) }}</span></div>
        @if (! empty($send['pax']) || ! empty($send['type']))<div class="kv"><span>{{ $send['type'] ?? '' }}</span><span>{{ ! empty($send['pax']) ? 'Pax ' . $send['pax'] : '' }}</span></div>@endif
      @else
        <div class="muted">continued from page {{ $p }} · original send KO {{ $send['quinos_kitchen_order_id'] ?? '—' }}</div>
      @endif
      <div class="rule"></div>

      @forelse ($items as $it)
        <div class="item">
          <div class="name">{{ Q::show($it['quantity_active']) }} x {{ $it['description'] }}</div>
          @foreach ($it['modifiers'] ?? [] as $m)<div class="sub">- {{ $m }}</div>@endforeach
          @foreach ($it['followers'] ?? [] as $f)
            <div class="sub">{{ $f['role'] === 'instruction' ? '~ ' . $f['description'] : '+ ' . Q::show($f['quantity_active']) . ' x ' . $f['description'] }}</div>
            @foreach ($f['modifiers'] ?? [] as $m)<div class="sub" style="padding-left:8mm">- {{ $m }}</div>@endforeach
          @endforeach
          <div class="sub muted">sent {{ Q::show($it['quantity_sent']) }} · active {{ Q::show($it['quantity_active']) }}@if (! empty($it['partially_cancelled'])) <span class="warn">(part cancelled in Quinos)</span>@endif</div>
          <div class="sub muted">recorded: {{ Q::show($it['qty_started']) }} started, {{ Q::show($it['qty_ready']) }} ready ({{ $statusText[$it['status']] ?? $it['status'] }})</div>
        </div>
      @empty
        <div class="muted">No lines selected.</div>
      @endforelse

      @if ($p === $count - 1)
        <div class="rule"></div>
        <div class="muted">Check with the station what still has to be made. This copy does not say how many portions to cook.</div>
        <div class="rule"></div>
        <div class="kv"><span>Reason</span><span>{{ \App\Services\Kitchen\Recovery\RecoveryService::REASONS[$doc['reason_code'] ?? ''] ?? '—' }}</span></div>
        @if (! empty($doc['reason']))<div class="sub muted" style="padding-left:0">{{ $doc['reason'] }}</div>@endif
        <div class="kv"><span>Requested</span><span>{{ $doc['requested_by'] ?? '—' }} {{ $tm($doc['requested_at'] ?? null) }}</span></div>
        <div class="kv"><span>Authorised</span><span>{{ $doc['authorised_by'] ?? ($preview ? 'NOT AUTHORISED' : '—') }} {{ $tm($doc['authorised_at'] ?? null) }}</span></div>
        <div class="kv"><span>Destination</span><span>{{ $doc['destination']['code'] ?? '—' }} (station at send)</span></div>
      @endif
      <div class="foot">REPRINT / DUPLICATE · NOT A NEW ORDER<br>{{ $ref }} · {{ $p + 1 }}/{{ $count }}</div>
    </section>
  @endforeach
</body>
</html>
