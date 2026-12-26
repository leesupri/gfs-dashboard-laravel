<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ ($title ?? 'Print') . ' — ' . config('brand.name') }}</title>
  @include('partials.favicon')
  <style>
    /* ── Thermal paper: 80mm ───────────────────────────── */
    @page {
      size: 80mm auto;
      margin: 4mm 3mm;
    }

    * { box-sizing: border-box; margin: 0; padding: 0; }

    /* Phase 6E.4 print pass: thermal type is set in CSS px for 72 mm of print width. It stays below the 12 px screen
       minimum on purpose (about 42 Courier characters per line at 11 px); every line is solid black when printed. */
    body {
      font-family: 'Courier New', Courier, monospace;
      font-size: 11px;
      line-height: 1.5;
      color: #000;
      background: #fff;
      width: 72mm;
      margin: 0 auto;
    }

    /* ── Screen preview wrapper ─────────────────────────── */
    @media screen {
      html { background: #e5e7eb; min-height: 100vh; padding: 60px 0 32px; }
      body {
        width: 80mm;
        margin: 0 auto;
        padding: 5mm 4mm;
        background: #fff;
        border: 1px solid #ccc;
        box-shadow: 0 4px 24px rgba(0,0,0,0.15);
        border-radius: 4px;
      }
    }

    /* ── Screen toolbar ─────────────────────────────────── */
    .thermal-toolbar {
      position: fixed;
      top: 0; left: 0; right: 0;
      height: 56px;
      background: #1F2A1F;
      border-bottom: 1px solid rgba(255,255,255,0.1);
      display: flex;
      align-items: center;
      padding: 0 16px;
      gap: 8px;
      z-index: 1000;
    }
    /* Toolbar ink on #1F2A1F: white 85 % about 11:1; the print button is forest #30553A with a light edge, white text 8.45:1. */
    .thermal-toolbar span {
      color: rgba(255,255,255,0.85);
      font-family: ui-sans-serif, system-ui, sans-serif;
      font-size: 13px;
      margin-right: auto;
      min-width: 0;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
    .btn-print, .btn-back {
      min-height: 44px;
      border-radius: 10px;
      font-size: 14px;
      cursor: pointer;
      font-family: ui-sans-serif, system-ui, sans-serif;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      flex-shrink: 0;
    }
    .btn-print {
      background: #30553A;
      color: #fff;
      border: 1px solid rgba(255,255,255,0.35);
      padding: 0 18px;
      font-weight: 600;
    }
    .btn-print:hover { background: #284A31; }
    .btn-back {
      background: rgba(255,255,255,0.1);
      color: #fff;
      border: 1px solid rgba(255,255,255,0.3);
      padding: 0 14px;
    }
    .btn-back:hover { background: rgba(255,255,255,0.18); }
    .btn-print:focus-visible, .btn-back:focus-visible { outline: 3px solid #A8C38E; outline-offset: 2px; }

    @media print {
      .thermal-toolbar { display: none !important; }
      html { background: #fff !important; padding: 0 !important; }
      body { border: none !important; box-shadow: none !important; border-radius: 0 !important; padding: 0 !important; }
      /* Black and white: a thermal head drops light greys and colours, so every glyph prints solid black. */
      body, body * { color: #000 !important; }
    }

    /* ── Thermal elements ───────────────────────────────── */
    .t-logo     { text-align: center; margin-bottom: 3mm; }
    .t-logo img { max-width: 50mm; max-height: 18mm; object-fit: contain; }

    .t-biz  { text-align: center; font-size: 14px; font-weight: bold; letter-spacing: .5px; }
    .t-sub  { text-align: center; font-size: 10px; color: #333; margin-top: 1px; }

    .t-title {
      text-align: center;
      font-size: 12px;
      font-weight: bold;
      text-transform: uppercase;
      letter-spacing: 1px;
      margin: 2mm 0 1mm;
    }
    .t-range { text-align: center; font-size: 10px; color: #333; }

    .t-divider      { border: none; border-top: 1px dashed #000; margin: 2mm 0; }
    .t-divider-solid{ border: none; border-top: 1px solid #000;  margin: 2mm 0; }

    table   { width: 100%; border-collapse: collapse; }
    td, th  { font-size: 11px; padding: 0.5px 0; vertical-align: top; overflow-wrap: anywhere; }
    .r      { text-align: right; white-space: nowrap; }
    .c      { text-align: center; }
    .bold   { font-weight: bold; }
    .small  { font-size: 10px; }
    .indent { padding-left: 3mm; }

    /* Amounts never wrap or shrink; a long label wraps instead. */
    .kpi-row { display: flex; justify-content: space-between; gap: 2mm; margin: 0.5mm 0; font-size: 11px; }
    .kpi-row > span:first-child { min-width: 0; overflow-wrap: anywhere; }
    .kpi-row .kpi-val { font-weight: bold; white-space: nowrap; flex-shrink: 0; text-align: right; }
    .kpi-row.total    { font-size: 12px; font-weight: bold; border-top: 1px solid #000; padding-top: 1mm; margin-top: 1mm; }

    .t-footer {
      text-align: center;
      font-size: 10px;
      color: #333;
      margin-top: 3mm;
    }
    .t-printed {
      text-align: right;
      font-size: 10px;
      color: #333;
      margin-top: 2mm;
    }
  </style>
  @stack('styles')
</head>
<body>

  {{-- Toolbar (screen only) --}}
  <div class="thermal-toolbar" role="region" aria-label="Print preview controls">
    <span>{{ $title ?? 'Print Preview' }} — {{ $dateRange ?? '' }}</span>
    <button type="button" class="btn-back" onclick="history.back()">
      Back
    </button>
    <button type="button" class="btn-print" onclick="window.print()">
      Open print dialog
    </button>
  </div>

  {{-- Logo --}}
  @if(!empty($logo))
    <div class="t-logo"><img src="{{ $logo }}" alt="Logo"></div>
  @endif

  <div class="t-biz">Gundaling Farmstead</div>
  <div class="t-sub">{{ config('brand.name') }}</div>

  <h1 class="t-title">{{ $title ?? '' }}</h1>
  <div class="t-range">{{ $dateRange ?? '' }}</div>

  <hr class="t-divider-solid">

  @yield('content')

  <hr class="t-divider">
  <div class="t-footer">
    Gundaling Farmstead &mdash; Internal Use Only
  </div>
  <div class="t-printed">Printed: {{ now()->format('d/m/Y H:i') }}</div>

  <script>
    @php
      $cutStation = $station ?? null;
      if (!$cutStation && request()->filled('station')) {
          $cutStation = \App\Models\PrinterStation::find((int) request('station'));
      }
      $cutUrl = ($cutStation && $cutStation->is_auto_cut && $cutStation->ip_address)
                ? route('print.cut', $cutStation)
                : null;
    @endphp

    @if(request()->boolean('autoprint'))
      window.addEventListener('load', function () {
        setTimeout(function () { window.print(); }, 400);
      });
    @endif

    @if($cutUrl)
      window.addEventListener('afterprint', function () {
        fetch('{{ $cutUrl }}', {
          method: 'POST',
          headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'Accept': 'application/json'
          }
        }).catch(function () {});
      });
    @endif
  </script>
  @include('partials.session-guard')
</body>
</html>
